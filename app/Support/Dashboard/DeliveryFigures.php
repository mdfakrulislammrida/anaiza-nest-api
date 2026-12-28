<?php

namespace App\Support\Dashboard;

use App\Models\CourierSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What became of the parcels. The delivered and returned rates are shares of the parcels that have FINISHED (delivered + returned): an order still on its way
 * is not a failure, and counting it as one would make every recent week look bad.
 */
final class DeliveryFigures
{
    /** An area needs this many finished parcels before its return rate means anything. */
    public const AREA_NEEDS = 10;

    /** Areas are judged over at least this many days, whatever range is chosen: a week has too few parcels in one thana. */
    public const AREA_DAYS = 90;

    /**
     * @return array{delivered: int, returned: int, cancelled: int, open: int, total: int, delivered_rate: ?float, returned_rate: ?float, cancelled_rate: ?float, days: ?float, days_dhaka: ?float, lost: int}
     */
    public static function outcomes(PeriodOrders $orders): array
    {
        $count = self::tally($orders->rows);
        $dhaka = $orders->rows->filter(fn (object $order): bool => mb_strtolower((string) PeriodOrders::district($order)) === 'dhaka');

        return $count + [
            'cancelled_rate' => Show::share($count['cancelled'], $count['total']),
            'days' => self::averageDays($orders->rows),
            'days_dhaka' => self::averageDays($dhaka),
            'lost' => $count['returned'] * (int) config('dashboard.return_cost'),
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function couriers(PeriodOrders $orders): array
    {
        return $orders->rows
            ->groupBy(fn (object $order): string => self::courier($order) ?? '')
            ->reject(fn (Collection $group, string $name): bool => $name === '')
            ->map(fn (Collection $group, string $name): array => ['name' => $name, 'days' => self::averageDays($group)] + self::tally($group))
            ->sortByDesc('total')->values()->all();
    }

    /**
     * The thanas parcels come back from most.
     *
     * @return list<array{area: string, rate: float, returned: int, finished: int}>
     */
    public static function returnAreas(DashboardRange $range, int $show = 5): array
    {
        return PeriodOrders::in(self::areaRange($range))->rows
            ->filter(fn (object $order): bool => PeriodOrders::thana($order) !== null)
            ->groupBy(fn (object $order): string => implode(', ', array_filter([PeriodOrders::thana($order), PeriodOrders::district($order)])))
            ->map(function (Collection $group, string $area): array {
                $count = self::tally($group);

                return ['area' => $area, 'rate' => (float) $count['returned_rate'], 'returned' => $count['returned'], 'finished' => $count['delivered'] + $count['returned']];
            })
            ->filter(fn (array $row): bool => $row['finished'] >= self::AREA_NEEDS && $row['returned'] > 0)
            ->sortBy([['rate', 'desc'], ['finished', 'desc']])->take($show)->values()->all();
    }

    /** The chosen range when it is long enough, else the last 90 days up to its end. */
    public static function areaRange(DashboardRange $range): DashboardRange
    {
        return $range->length() >= self::AREA_DAYS
            ? $range
            : DashboardRange::make('custom', Carbon::parse($range->to)->subDays(self::AREA_DAYS - 1)->toDateString(), $range->to);
    }

    /** @return array{listed: int, added: int, refused: int} */
    public static function blocked(DashboardRange $range): array
    {
        return [
            'listed' => DB::table('blocked_contacts')->count(),
            'added' => DB::table('blocked_contacts')->whereBetween('created_at', [$range->start, $range->end])->count(),
            'refused' => (int) DB::table('shop_daily_counts')->where('metric', ShopCounts::BLOCKED_ORDER)->whereBetween('day', [$range->from, $range->to])->sum('total'),
        ];
    }

    /**
     * @param  Collection<int, object>  $orders
     * @return array{delivered: int, returned: int, cancelled: int, open: int, total: int, delivered_rate: ?float, returned_rate: ?float}
     */
    private static function tally(Collection $orders): array
    {
        $returned = $orders->filter(PeriodOrders::isReturned(...))->count();
        $left = $orders->reject(PeriodOrders::isReturned(...));
        $delivered = $left->where('status', 'delivered')->count();
        $cancelled = $left->where('status', 'cancelled')->count();

        return [
            'delivered' => $delivered,
            'returned' => $returned,
            'cancelled' => $cancelled,
            'open' => $orders->count() - $delivered - $returned - $cancelled,
            'total' => $orders->count(),
            'delivered_rate' => Show::share($delivered, $delivered + $returned),
            'returned_rate' => Show::share($returned, $delivered + $returned),
        ];
    }

    /**
     * From booking to delivery, in days. An order whose delivery was only noticed later ("catch_up") carries the day we noticed, so it is left out.
     *
     * @param  Collection<int, object>  $orders
     */
    private static function averageDays(Collection $orders): ?float
    {
        $days = $orders
            ->filter(fn (object $order): bool => $order->status === 'delivered' && ! PeriodOrders::isReturned($order) && $order->courier_booked_at !== null
                && $order->delivered_at !== null && $order->review_request_status !== 'catch_up' && $order->delivered_at >= $order->courier_booked_at)
            ->map(fn (object $order): float => Carbon::parse($order->courier_booked_at)->diffInSeconds(Carbon::parse($order->delivered_at)) / 86400);

        return $days->isEmpty() ? null : (float) $days->avg();
    }

    /** The courier an order was booked with; one only typed in by hand is matched by name, and anything else is "Other". */
    private static function courier(object $order): ?string
    {
        if (filled($order->courier)) {
            return CourierSetting::COURIERS[$order->courier] ?? ucfirst((string) $order->courier);
        }

        if (blank($order->courier_name)) {
            return null;
        }

        foreach (CourierSetting::COURIERS as $key => $label) {
            if (str_contains(mb_strtolower((string) $order->courier_name), $key)) {
                return $label;
            }
        }

        return 'Other';
    }
}
