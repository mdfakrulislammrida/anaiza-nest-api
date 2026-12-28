<?php

namespace App\Support\Dashboard;

use App\Models\AbandonedCheckout;
use App\Models\Order;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Campaigns, coupons and carts won back. */
final class MarketingFigures
{
    /**
     * Orders per campaign tag. This is the shop's own count: what ad platforms claim comes beside it later.
     *
     * @return list<array{source: string, campaign: string, orders: int, revenue: int, average: ?int}>
     */
    public static function campaigns(PeriodOrders $orders, int $show = 25): array
    {
        return $orders->rows
            ->groupBy(fn (object $order): string => json_encode([(string) ($order->utm_source ?: 'Direct or unknown'), (string) ($order->utm_campaign ?: 'No campaign')]))
            ->map(function (Collection $group, string $key): array {
                [$source, $campaign] = json_decode($key);
                $sales = $group->filter(PeriodOrders::isSale(...));

                return [
                    'source' => $source,
                    'campaign' => $campaign,
                    'orders' => $group->count(),
                    'revenue' => PeriodOrders::sum($sales),
                    'average' => $sales->isEmpty() ? null : (int) round(PeriodOrders::sum($sales) / $sales->count()),
                ];
            })
            ->sortBy([['revenue', 'desc'], ['orders', 'desc'], ['source', 'asc']])->take($show)->values()->all();
    }

    /** @return list<array{code: string, orders: int, discount: int, revenue: int}> */
    public static function coupons(PeriodOrders $orders, int $show = 10): array
    {
        return $orders->kept()->filter(fn (object $order): bool => filled($order->coupon_code))
            ->groupBy(fn (object $order): string => mb_strtoupper((string) $order->coupon_code))
            ->map(fn (Collection $group, string $code): array => [
                'code' => $code,
                'orders' => $group->count(),
                'discount' => (int) $group->sum(fn (object $order): int => (int) $order->discount_amount),
                'revenue' => PeriodOrders::sum($group->filter(PeriodOrders::isSale(...))),
            ])
            ->sortBy([['orders', 'desc'], ['code', 'asc']])->take($show)->values()->all();
    }

    /**
     * Carts left by people we can reach, by the day they were started. Recovered means they ordered after a reminder.
     *
     * @return array{left: int, recovered: int, rate: ?float, revenue: int, no_contact: int}
     */
    public static function recovery(DashboardRange $range): array
    {
        $checkouts = AbandonedCheckout::query()->whereBetween('first_activity_at', [$range->start, $range->end]);
        $left = (clone $checkouts)->where('status', '!=', AbandonedCheckout::STATUS_ORDERED)->count();
        $recovered = (clone $checkouts)->where('status', AbandonedCheckout::STATUS_RECOVERED);

        return [
            'left' => $left,
            'recovered' => $count = (clone $recovered)->count(),
            'rate' => Show::share($count, $left),
            'revenue' => (int) Order::query()->whereIn('id', (clone $recovered)->whereNotNull('order_id')->select('order_id'))
                ->whereIn('status', PeriodOrders::SALE_STATUSES)->whereNull('courier_returned_at')->sum('total'),
            'no_contact' => (int) DB::table('checkout_daily_counts')->whereIn('stage', ['cart', 'checkout_started', 'contact_filled'])
                ->whereBetween('day', [$range->from, $range->to])->sum('visitors'),
        ];
    }
}
