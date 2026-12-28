<?php

namespace App\Support\Dashboard;

use App\Models\Product;
use App\Support\Dhaka;
use Illuminate\Support\Facades\DB;

/**
 * The shop's own daily counts: product views, adds to cart, site searches and refused orders. A number per Dhaka day, with nothing about who it was.
 */
final class ShopCounts
{
    public const VIEW = 'product_view';

    public const ADD_TO_CART = 'add_to_cart';

    public const SEARCH = 'search';

    public const EVENTS = [self::VIEW, self::ADD_TO_CART, self::SEARCH];

    public const BLOCKED_ORDER = 'blocked_order';

    /** The address is public, so a script could invent terms: past this many different ones in a day, new ones are not kept. */
    public const MAX_TERMS_PER_DAY = 500;

    public const MAX_TERM_LENGTH = 80;

    /** Days the counts are kept (a custom range can look back a year, and compares with the year before). */
    public const KEEP_DAYS = 800;

    public static function product(int $productId, string $event): void
    {
        if (! Product::query()->whereKey($productId)->where('is_active', true)->exists()) {
            return;
        }

        $day = Dhaka::day();
        $column = $event === self::ADD_TO_CART ? 'add_to_carts' : 'views';

        // The day is kept as plain text (2026-12-28), so the one row per product per day is found exactly.
        DB::table('product_daily_counts')->insertOrIgnore(['product_id' => $productId, 'day' => $day, 'views' => 0, 'add_to_carts' => 0]);
        DB::table('product_daily_counts')->where('product_id', $productId)->where('day', $day)->increment($column);
    }

    public static function search(string $term, bool $foundNothing): void
    {
        $term = self::cleanTerm($term);

        if ($term === null) {
            return;
        }

        $day = Dhaka::day();
        $row = DB::table('search_daily_counts')->where('day', $day)->where('term', $term);

        if (! (clone $row)->exists()) {
            if (DB::table('search_daily_counts')->where('day', $day)->count() >= self::MAX_TERMS_PER_DAY) {
                return;
            }

            DB::table('search_daily_counts')->insertOrIgnore(['day' => $day, 'term' => $term, 'searches' => 0, 'zero_results' => 0]);
        }

        $row->incrementEach(['searches' => 1, 'zero_results' => $foundNothing ? 1 : 0]);
    }

    /**
     * A search as it is counted: lower case, single spaces. Null when there is nothing to count, or when it may be someone's own detail typed in the
     * wrong box: an email address, or eight or more digits (the storefront's isTrackableSearch has the same rule).
     */
    public static function cleanTerm(?string $term): ?string
    {
        $term = mb_strtolower(trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', (string) $term)));

        if ($term === '' || str_contains($term, '@') || preg_match('/\p{Nd}{8,}/u', (string) preg_replace('/[\s\-+().]/u', '', $term)) === 1) {
            return null;
        }

        return rtrim(mb_substr($term, 0, self::MAX_TERM_LENGTH));
    }

    public static function bump(string $metric): void
    {
        $day = Dhaka::day();

        DB::table('shop_daily_counts')->insertOrIgnore(['day' => $day, 'metric' => $metric, 'total' => 0]);
        DB::table('shop_daily_counts')->where('day', $day)->where('metric', $metric)->increment('total');
    }

    /** Forget counts older than KEEP_DAYS. */
    public static function prune(): int
    {
        $before = Dhaka::day(now()->subDays(self::KEEP_DAYS));

        return collect(['product_daily_counts', 'search_daily_counts', 'shop_daily_counts'])
            ->sum(fn (string $table): int => DB::table($table)->where('day', '<', $before)->delete());
    }
}
