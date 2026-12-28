<?php

namespace Tests\Support;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Carbon;

/** Orders for the dashboard tests: placed at a given Dhaka time, with only the facts a test is about. */
trait DashboardRecords
{
    /** @param  array<string, mixed>  $facts */
    protected function placed(string $dhakaTime, int $total = 1000, array $facts = [], ?Customer $customer = null, ?Product $product = null, int $quantity = 1): Order
    {
        $customer ??= AdminRecords::customer(['phone' => '017'.random_int(10000000, 99999999)]);

        $order = Order::withoutEvents(fn (): Order => Order::create([
            'customer_id' => $customer->id, 'status' => 'delivered', 'subtotal' => $total, 'delivery_fee' => 0, 'total' => $total,
            'payment_method' => 'cod', 'payment_status' => 'cod',
        ]));

        $order->forceFill(['created_at' => self::utc($dhakaTime)] + $facts)->saveQuietly();
        $order->items()->create(['product_id' => $product?->id, 'product_name' => $product->name ?? 'Tea set', 'quantity' => $quantity, 'price' => $total]);

        return $order;
    }

    protected static function utc(string $dhakaTime): Carbon
    {
        return Carbon::parse($dhakaTime, 'Asia/Dhaka')->utc();
    }
}
