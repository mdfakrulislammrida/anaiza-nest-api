<?php

namespace App\Support\Dashboard;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SiteSetting;
use App\Support\ProductThumbnail;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** What is looked at, put in a cart, bought and searched for. Views, carts and searches are the shop's own daily counts (ShopCounts). */
final class ProductFigures
{
    /** Fewer views than this say nothing about whether a product sells. */
    public const RATE_NEEDS = 50;

    /** Views in the last 7 days that make a sold-out product "wanted". */
    public const WANTED_VIEWS = 10;

    /** Searches in the period before a term that finds nothing is worth pointing out. */
    public const MISSING_SEARCHES = 3;

    /** The first Dhaka day views were counted, or null when none has been yet. */
    public static function countedSince(): ?string
    {
        $day = DB::table('product_daily_counts')->min('day');

        return $day === null ? null : substr((string) $day, 0, 10);
    }

    /**
     * The part of the range in which views were counted, or null when there is none. Rates are worked out on these days only: orders from before the counting
     * began, set against views from after it, would give a rate that is far too high.
     */
    public static function countedRange(DashboardRange $range): ?DashboardRange
    {
        $since = self::countedSince();

        if ($since === null || $since > $range->to) {
            return null;
        }

        return $since <= $range->from ? $range : DashboardRange::make('custom', $since, $range->to);
    }

    /** @return list<array{step: string, count: int, width: float, of_previous: ?float}>|null null when nothing has been counted */
    public static function funnel(DashboardRange $range): ?array
    {
        $counted = self::countedRange($range);

        if ($counted === null) {
            return null;
        }

        $totals = DB::table('product_daily_counts')->whereBetween('day', [$counted->from, $counted->to])
            ->selectRaw('coalesce(sum(views), 0) as views, coalesce(sum(add_to_carts), 0) as carts')->first();

        $steps = [
            'Views' => (int) $totals->views,
            'Added to cart' => (int) $totals->carts,
            'Ordered' => self::boughtLines($counted)->distinct()->count('order_items.order_id'),
        ];

        $first = max(1, max($steps));
        $rows = [];
        $before = null;

        foreach ($steps as $step => $count) {
            $rows[] = ['step' => $step, 'count' => $count, 'width' => $count / $first * 100, 'of_previous' => $before === null ? null : Show::share($count, $before)];
            $before = $count;
        }

        return $rows;
    }

    /**
     * @return list<array{id: int, name: string, views: ?int, carts: ?int, bought: int, rate: ?float, rate_tone: string, stock: int, stock_text: string, stock_tone: string}>
     */
    public static function performance(DashboardRange $range, int $show = 15): array
    {
        $counted = self::countedRange($range);
        $counts = $counted === null ? collect() : DB::table('product_daily_counts')->whereBetween('day', [$counted->from, $counted->to])
            ->groupBy('product_id')->selectRaw('product_id, sum(views) as views, sum(add_to_carts) as carts')->get()->keyBy('product_id');

        $bought = self::ordersPerProduct($range);
        $boughtCounted = match (true) {
            $counted === null => collect(),
            $counted->from === $range->from => $bought,
            default => self::ordersPerProduct($counted),
        };

        $ids = $counts->keys()->merge($bought->keys())->unique()
            ->sortBy(fn ($id): array => [-(int) ($counts->get($id)?->views ?? 0), -(int) ($bought->get($id) ?? 0), (int) $id])->take($show)->values();
        $products = Product::query()->with('variants')->findMany($ids)->keyBy('id');
        $low = self::lowStock();

        return $ids->filter(fn ($id): bool => $products->has($id))->map(function ($id) use ($products, $counts, $counted, $bought, $boughtCounted, $low): array {
            $product = $products->get($id);
            $views = $counted === null ? null : (int) ($counts->get($id)?->views ?? 0);
            $rate = $views !== null && $views >= self::RATE_NEEDS ? Show::share((int) ($boughtCounted->get($id) ?? 0), $views) : null;

            return [
                'id' => (int) $id,
                'name' => $product->name,
                'views' => $views,
                'carts' => $counted === null ? null : (int) ($counts->get($id)?->carts ?? 0),
                'bought' => (int) ($bought->get($id) ?? 0),
                'rate' => $rate,
                'rate_tone' => match (true) {
                    $rate === null => 'plain',
                    $rate >= 2 => 'good',
                    $rate >= 1 => 'warn',
                    default => 'bad',
                },
            ] + self::stockCell($product, $low);
        })->values()->all();
    }

    /**
     * The five that have sold most since the shop opened.
     *
     * @return list<array{id: int, name: string, sku: ?string, sold: int, price: int, picture: ?string}>
     */
    public static function bestSellers(): array
    {
        $sold = self::soldLines()->groupBy('order_items.product_id')->selectRaw('order_items.product_id as id, sum(order_items.quantity) as sold')
            ->orderByDesc('sold')->orderBy('id')->limit(5)->pluck('sold', 'id');
        $products = Product::query()->with(['images', 'variants.image'])->findMany($sold->keys())->keyBy('id');

        return $sold->map(fn ($count, $id): array => [
            'id' => (int) $id,
            'name' => $products[$id]->name,
            'sku' => $products[$id]->sku,
            'sold' => (int) $count,
            'price' => (int) $products[$id]->price,
            'picture' => ProductThumbnail::url($products[$id]),
        ])->values()->all();
    }

    /** @return array{found: list<array{term: string, searches: int, nothing: bool}>, since: ?string} */
    public static function searches(DashboardRange $range, int $show = 10): array
    {
        $since = DB::table('search_daily_counts')->min('day');

        return [
            'found' => self::terms($range)->limit($show)->get()->map(fn (object $row): array => self::term($row))->all(),
            'since' => $since === null ? null : substr((string) $since, 0, 10),
        ];
    }

    /** @return list<array{term: string, searches: int, nothing: bool}> terms that found nothing, the most searched first */
    public static function missing(DashboardRange $range, int $show = 5): array
    {
        return self::terms($range)->havingRaw('sum(zero_results) >= ?', [self::MISSING_SEARCHES])->get()
            ->map(fn (object $row): array => self::term($row))->where('nothing', true)->take($show)->values()->all();
    }

    /**
     * Products people looked at in the last 7 days and could not buy. A pre-order can be bought, so it is not here.
     *
     * @return list<array{id: int, name: string, views: int}>
     */
    public static function wanted(int $show = 5): array
    {
        $week = DashboardRange::last(7);
        $views = DB::table('product_daily_counts')->whereBetween('day', [$week->from, $week->to])
            ->groupBy('product_id')->havingRaw('sum(views) >= ?', [self::WANTED_VIEWS])
            ->selectRaw('product_id, sum(views) as views')->orderByDesc('views')->pluck('views', 'product_id');

        return Product::query()->with('variants')->where('is_active', true)->where('is_preorder', false)->findMany($views->keys())
            ->filter(fn (Product $product): bool => self::stock($product) <= 0)
            ->map(fn (Product $product): array => ['id' => $product->id, 'name' => $product->name, 'views' => (int) $views[$product->id]])
            ->sortByDesc('views')->take($show)->values()->all();
    }

    /** Pieces that can be sold: an option with its own stock counts its own, options without share the product's. */
    public static function stock(Product $product): int
    {
        $own = $product->variants->whereNotNull('stock_quantity');
        $shared = $product->variants->isEmpty() || $own->count() < $product->variants->count();

        return ($shared ? max(0, (int) $product->stock_quantity) : 0) + (int) $own->sum(fn (ProductVariant $variant): int => max(0, (int) $variant->stock_quantity));
    }

    /** @return array{stock: int, stock_text: string, stock_tone: string} */
    private static function stockCell(Product $product, int $low): array
    {
        $stock = self::stock($product);

        return ['stock' => $stock] + match (true) {
            $stock <= 0 && $product->is_preorder => ['stock_text' => 'Pre-order', 'stock_tone' => 'plain'],
            $stock <= 0 => ['stock_text' => 'None left', 'stock_tone' => 'bad'],
            default => ['stock_text' => number_format($stock).' left', 'stock_tone' => $stock <= $low ? 'warn' : 'plain'],
        };
    }

    private static function lowStock(): int
    {
        return max(0, (int) (SiteSetting::query()->value('low_stock_threshold') ?? 5));
    }

    /** @return Collection<int, int> orders per product id */
    private static function ordersPerProduct(DashboardRange $range): Collection
    {
        return self::boughtLines($range)->whereNotNull('order_items.product_id')->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id as id, count(distinct order_items.order_id) as bought')->pluck('bought', 'id');
    }

    /** The lines of every order placed in the range and not cancelled. */
    private static function boughtLines(DashboardRange $range): Builder
    {
        return self::lines()->where('orders.status', '!=', 'cancelled')->whereBetween('orders.created_at', [$range->start, $range->end]);
    }

    /** The lines of every sale (PeriodOrders::isSale) of a product that still exists. */
    private static function soldLines(): Builder
    {
        return self::lines()->join('products', 'products.id', '=', 'order_items.product_id')
            ->whereIn('orders.status', PeriodOrders::SALE_STATUSES)->whereNull('orders.courier_returned_at');
    }

    private static function lines(): Builder
    {
        return DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where(fn ($query) => $query->whereNull('orders.source')->orWhere('orders.source', '!=', Order::SOURCE_LEGACY));
    }

    private static function terms(DashboardRange $range): Builder
    {
        return DB::table('search_daily_counts')->whereBetween('day', [$range->from, $range->to])
            ->groupBy('term')->selectRaw('term, sum(searches) as total_searches, sum(zero_results) as total_zero')
            ->orderByDesc('total_searches')->orderBy('term');
    }

    /** @return array{term: string, searches: int, nothing: bool} */
    private static function term(object $row): array
    {
        // "Finds nothing" when at least half of the searches did: a term that used to fail and now works is not reported for ever.
        return ['term' => $row->term, 'searches' => (int) $row->total_searches, 'nothing' => (int) $row->total_zero * 2 >= (int) $row->total_searches && (int) $row->total_zero > 0];
    }
}
