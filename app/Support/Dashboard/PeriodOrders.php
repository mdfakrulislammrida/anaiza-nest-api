<?php

namespace App\Support\Dashboard;

use App\Models\Order;
use App\Support\Dhaka;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The orders placed on this shop in a period, read once, and the rules every dashboard figure uses:
 *
 *  - Orders brought over from the old site are left out (they only count towards repeat customers and lifetime value, see SalesFigures).
 *  - A SALE is an order that is Processing, Shipped or Delivered and that the courier has not returned. Revenue is the total of sales, delivery fee included.
 *  - RETURNED is an order marked Returned, or one the courier returned, whatever its status still says.
 *  - PLACED AND KEPT is any order that was not cancelled: what "bought" means in a funnel, where a cash order still Pending counts.
 */
final class PeriodOrders
{
    public const SALE_STATUSES = ['processing', 'shipped', 'delivered'];

    /** @param  Collection<int, object>  $rows */
    private function __construct(public readonly DashboardRange $range, public readonly Collection $rows) {}

    public static function in(DashboardRange $range): self
    {
        $rows = DB::table('orders')
            ->leftJoin('customers', 'customers.id', '=', 'orders.customer_id')
            ->where(fn ($query) => $query->whereNull('orders.source')->orWhere('orders.source', '!=', Order::SOURCE_LEGACY))
            ->whereBetween('orders.created_at', [$range->start, $range->end])
            ->orderBy('orders.id')
            ->get([
                'orders.id', 'orders.customer_id', 'orders.status', 'orders.total', 'orders.payment_method', 'orders.created_at', 'orders.delivered_at',
                'orders.courier', 'orders.courier_name', 'orders.courier_booked_at', 'orders.courier_returned_at', 'orders.review_request_status',
                'orders.utm_source', 'orders.utm_medium', 'orders.utm_campaign', 'orders.gclid', 'orders.ttclid', 'orders.fbclid', 'orders.oppref',
                'orders.coupon_code', 'orders.discount_amount', 'orders.ship_district', 'orders.ship_thana',
                'customers.district as customer_district', 'customers.thana as customer_thana',
            ]);

        return new self($range, $rows);
    }

    /**
     * The same period with only these orders in it.
     *
     * @param  Collection<int, object>  $rows
     */
    public function only(Collection $rows): self
    {
        return new self($this->range, $rows->values());
    }

    public static function isReturned(object $order): bool
    {
        return $order->status === 'returned' || $order->courier_returned_at !== null;
    }

    public static function isSale(object $order): bool
    {
        return in_array($order->status, self::SALE_STATUSES, true) && $order->courier_returned_at === null;
    }

    /** Where an order goes: what was typed at checkout, or for an order without it the customer's. */
    public static function district(object $order): ?string
    {
        return self::text($order->ship_district) ?? self::text($order->customer_district);
    }

    public static function thana(object $order): ?string
    {
        return self::text($order->ship_thana) ?? self::text($order->customer_thana);
    }

    public static function placedAt(object $order): Carbon
    {
        return Carbon::parse($order->created_at, config('app.timezone'))->timezone(Dhaka::ZONE);
    }

    public function count(): int
    {
        return $this->rows->count();
    }

    /** @return Collection<int, object> */
    public function sales(): Collection
    {
        return $this->rows->filter(fn (object $order): bool => self::isSale($order))->values();
    }

    /** @return Collection<int, object> */
    public function kept(): Collection
    {
        return $this->rows->filter(fn (object $order): bool => $order->status !== 'cancelled')->values();
    }

    public function revenue(): int
    {
        return self::sum($this->sales());
    }

    public function averageOrder(): ?int
    {
        $sales = $this->sales();

        return $sales->isEmpty() ? null : (int) round(self::sum($sales) / $sales->count());
    }

    /** @param  Collection<int, object>  $orders */
    public static function sum(Collection $orders): int
    {
        return (int) $orders->sum(fn (object $order): int => (int) $order->total);
    }

    private static function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
