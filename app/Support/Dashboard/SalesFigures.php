<?php

namespace App\Support\Dashboard;

use App\Filament\Resources\OrderResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Who buys, when, from where and how they pay. */
final class SalesFigures
{
    /** The shop's week starts on Saturday. Keys are Carbon's day numbers. */
    private const WEEK = [6 => 'Sat', 0 => 'Sun', 1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri'];

    /** Fewer orders than this say nothing about a "busiest time". */
    public const BUSIEST_NEEDS = 10;

    /**
     * Customers who ordered in the period: new when their first order ever is in it, returning when they had ordered before. The first order may be one
     * brought over from the old site. Cancelled orders do not count either way.
     *
     * @return array{new: int, returning: int}
     */
    public static function newAndReturning(PeriodOrders $orders): array
    {
        $buyers = $orders->kept()->pluck('customer_id')->unique();

        if ($buyers->isEmpty()) {
            return ['new' => 0, 'returning' => 0];
        }

        $earlier = DB::table('orders')
            ->where('status', '!=', 'cancelled')
            ->where('created_at', '<', $orders->range->start)
            ->whereIn('customer_id', fn ($query) => $query->select('customer_id')->from('orders')->whereBetween('created_at', [$orders->range->start, $orders->range->end]))
            ->distinct()->pluck('customer_id')->flip();

        $returning = $buyers->filter(fn ($id): bool => $earlier->has($id))->count();

        return ['new' => $buyers->count() - $returning, 'returning' => $returning];
    }

    /**
     * Over all time, orders from the old site included: how many customers came back, and what a customer is worth.
     *
     * @return array{customers: int, repeat: int, repeat_rate: ?float, value: ?int}
     */
    public static function lifetime(): array
    {
        $sale = "status in ('processing', 'shipped', 'delivered') and courier_returned_at is null";

        $perCustomer = DB::table('orders')->where('status', '!=', 'cancelled')->groupBy('customer_id')
            ->selectRaw("customer_id, count(*) as orders_count, sum(case when {$sale} then 1 else 0 end) as sales_count, sum(case when {$sale} then total else 0 end) as spent");

        $row = DB::query()->fromSub($perCustomer, 'c')->selectRaw(
            'count(*) as customers, sum(case when orders_count > 1 then 1 else 0 end) as repeats, sum(case when sales_count > 0 then 1 else 0 end) as payers, sum(spent) as spent'
        )->first();

        return [
            'customers' => (int) $row->customers,
            'repeat' => (int) $row->repeats,
            'repeat_rate' => Show::share((int) $row->repeats, (int) $row->customers),
            'value' => (int) $row->payers > 0 ? (int) round($row->spent / $row->payers) : null,
        ];
    }

    public static function itemsPerOrder(PeriodOrders $orders): ?float
    {
        $kept = $orders->kept();

        if ($kept->isEmpty()) {
            return null;
        }

        $quantities = self::quantities($orders->range);

        return $kept->sum(fn (object $order): int => (int) ($quantities[$order->id] ?? 0)) / $kept->count();
    }

    /**
     * Orders by weekday and two-hour slot, Dhaka time.
     *
     * @return array{hours: list<string>, rows: list<array{day: string, cells: list<array{count: int, strength: float, title: string}>}>, busiest: ?string}
     */
    public static function heatmap(PeriodOrders $orders): array
    {
        $counts = [];

        foreach ($orders->rows as $order) {
            $at = PeriodOrders::placedAt($order);
            $slot = intdiv($at->hour, 2);
            $counts[$at->dayOfWeek][$slot] = ($counts[$at->dayOfWeek][$slot] ?? 0) + 1;
        }

        $most = $counts === [] ? 0 : max(array_map('max', $counts));
        $rows = [];
        $busiest = null;

        foreach (self::WEEK as $number => $day) {
            $cells = [];

            for ($slot = 0; $slot < 12; $slot++) {
                $count = $counts[$number][$slot] ?? 0;
                $when = "{$day} ".self::hour($slot * 2).'–'.self::hour($slot * 2 + 2);
                $cells[] = ['count' => $count, 'strength' => $most > 0 ? $count / $most : 0.0, 'title' => $when.': '.Show::plural($count, 'order')];

                if ($busiest === null && $count === $most && $orders->count() >= self::BUSIEST_NEEDS) {
                    $busiest = $when.' ('.Show::plural($count, 'order').')';
                }
            }

            $rows[] = ['day' => $day, 'cells' => $cells];
        }

        return ['hours' => array_map(fn (int $slot): string => self::hour($slot * 2), range(0, 11)), 'rows' => $rows, 'busiest' => $busiest];
    }

    /**
     * Orders by district, the busiest first; the rest together.
     *
     * @return list<array{name: string, orders: int, revenue: int, width: float}>
     */
    public static function districts(PeriodOrders $orders, int $show = 7): array
    {
        $groups = $orders->rows->groupBy(fn (object $order): string => PeriodOrders::district($order) ?? 'Not given')
            ->map(fn (Collection $group, string $name): array => ['name' => $name, 'orders' => $group->count(), 'revenue' => PeriodOrders::sum($group->filter(PeriodOrders::isSale(...)))])
            ->sortBy([['orders', 'desc'], ['name', 'asc']])->values();

        $top = $groups->take($show);
        $rest = $groups->skip($show);

        if ($rest->isNotEmpty()) {
            $top->push(['name' => Show::plural($rest->count(), 'other'), 'orders' => $rest->sum('orders'), 'revenue' => $rest->sum('revenue')]);
        }

        $most = max(1, (int) $top->max('orders'));

        return $top->map(fn (array $row): array => $row + ['width' => $row['orders'] / $most * 100])->values()->all();
    }

    /** @return list<array{method: string, label: string, orders: int, share: float}> */
    public static function payments(PeriodOrders $orders): array
    {
        $total = max(1, $orders->count());

        return $orders->rows->groupBy('payment_method')
            ->map(fn (Collection $group, string $method): array => [
                'method' => $method,
                'label' => OrderResource::PAYMENT_METHODS[$method] ?? ucfirst($method),
                'orders' => $group->count(),
                'share' => $group->count() / $total * 100,
            ])->sortByDesc('orders')->values()->all();
    }

    /**
     * How many visits to the checkout became an order. The storefront counts each visitor who opens the checkout without contact details, once a visit. Someone
     * whose details were already filled in is not in that count, so it can fall short of the orders: then there is no honest rate to show.
     *
     * @return array{started: int, orders: int, rate: ?float}
     */
    public static function checkoutConversion(PeriodOrders $orders): array
    {
        $started = (int) DB::table('checkout_daily_counts')->where('stage', 'checkout_started')
            ->whereBetween('day', [$orders->range->from, $orders->range->to])->sum('visitors');
        $placed = $orders->count();

        return ['started' => $started, 'orders' => $placed, 'rate' => $started >= $placed ? Show::share($placed, $started) : null];
    }

    /** @return Collection<int, int> pieces per order id */
    private static function quantities(DashboardRange $range): Collection
    {
        return DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereBetween('orders.created_at', [$range->start, $range->end])
            ->groupBy('order_items.order_id')->selectRaw('order_items.order_id as id, sum(order_items.quantity) as pieces')
            ->pluck('pieces', 'id');
    }

    /** 0 -> "12a", 14 -> "2p" */
    private static function hour(int $hour): string
    {
        return Carbon::createFromTime($hour % 24)->format('g').($hour % 24 < 12 ? 'a' : 'p');
    }
}
