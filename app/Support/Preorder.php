<?php

namespace App\Support;

use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Carbon;

/**
 * The rules of a pre-order, in one place (checkout, the API answers, the feeds and the admin all read them).
 *
 * A product that is switched to "Pre-order" can be ordered while it has no stock; the order is paid in cash on delivery, is kept apart from ready-to-ship
 * items, is limited to the number of units the owner allows, and never touches stock. The owner marks it ready by hand.
 */
final class Preorder
{
    /** The order status of a pre-order that has been placed (set at checkout; the owner moves it on with "Mark ready"). */
    public const STATUS = 'preorder';

    /** Where "Mark ready" sends the order: the normal state an order is in once it is being handled. */
    public const READY_STATUS = 'processing';

    /** The only way a pre-order is paid. */
    public const PAYMENT = 'cod';

    public const MIXED_CART = 'Pre-orders and items that are ready to ship are checked out separately. Please order them one after the other.';

    public const COD_ONLY = 'Pre-orders are paid in cash on delivery, when they arrive. No advance is taken.';

    /**
     * Whether this product (or this variant of it) is a pre-order right now: the switch is on and there is no stock to sell. A flagged product that has stock
     * again behaves like any other product.
     */
    public static function applies(Product $product, ?ProductVariant $variant = null): bool
    {
        $stock = $variant?->effective_stock ?? $product->stock_quantity;

        return (bool) $product->is_preorder && (int) $stock <= 0;
    }

    /**
     * Units of a product pre-ordered and still waiting (their orders are still "Pre-order"). A cancelled order, or one the owner marked ready, no longer counts.
     */
    public static function openUnits(int $productId): int
    {
        return (int) OrderItem::query()
            ->where('product_id', $productId)
            ->where('is_preorder', true)
            ->whereHas('order', fn ($order) => $order->where('status', self::STATUS))
            ->sum('quantity');
    }

    /** How many more can be pre-ordered; null when the product has no limit. Never below 0. */
    public static function remaining(Product $product, ?int $openUnits = null): ?int
    {
        if ($product->preorder_limit === null) {
            return null;
        }

        return max(0, (int) $product->preorder_limit - ($openUnits ?? self::openUnits($product->id)));
    }

    /** "15 December 2026", or null. */
    public static function dateText(mixed $date): ?string
    {
        return $date ? Carbon::parse($date)->format('j F Y') : null;
    }
}
