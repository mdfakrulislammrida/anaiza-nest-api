<?php

namespace App\Support\Courier;

use App\Models\CourierEvent;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * "Received back": a person says a returned parcel is in the shop's hands, line by line, how many pieces came back and how many of those are
 * damaged. Only then does stock go back: what came back and is not damaged, to the same stock the order took it from (a variant with its own
 * stock count, otherwise the product). Nothing else happens here: no money, no refund, no courier charge, no email.
 *
 *  - A pre-order line took no stock when it was ordered, so it puts none back; what came back is noted, for the owner to count by hand.
 *  - A line whose product has since been deleted cannot go back into stock; what came back is noted.
 *  - It is done once. A second press is refused, so stock is never put back twice.
 */
final class ReturnReceipt
{
    /**
     * @param  array<int, array{received?: int|string|null, damaged?: int|string|null}>  $lines  by order item id
     * @return array{restocked: int, damaged: int, notes: list<string>}
     */
    public static function receive(Order $order, array $lines, ?User $by = null, ?string $note = null): array
    {
        return DB::transaction(function () use ($order, $lines, $by, $note): array {
            $row = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($row->isLegacy()) {
                throw new InvalidArgumentException('An order brought over from the old site is history only.');
            }

            if ($row->status !== 'returned') {
                throw new InvalidArgumentException('Only a Returned order can be received back.');
            }

            if ($row->return_received_at !== null) {
                throw new InvalidArgumentException('This order was already received back, so its stock is not put back again.');
            }

            $summary = ['restocked' => 0, 'damaged' => 0, 'notes' => []];
            $parts = [];

            foreach ($row->items()->orderBy('id')->get() as $item) {
                $received = self::count($lines[$item->id]['received'] ?? 0);
                $damaged = self::count($lines[$item->id]['damaged'] ?? 0);

                if ($received > $item->quantity) {
                    throw new InvalidArgumentException("{$item->product_name}: {$received} received, but the order had {$item->quantity}.");
                }

                if ($damaged > $received) {
                    throw new InvalidArgumentException("{$item->product_name}: {$damaged} damaged, but only {$received} received.");
                }

                $good = $received - $damaged;
                $item->forceFill(['received_back_qty' => $received, 'damaged_qty' => $damaged])->saveQuietly();
                $summary['damaged'] += $damaged;

                $label = $item->product_name.($item->variant_name ? " ({$item->variant_name}: {$item->variant_value})" : '');
                $parts[] = "{$label}: {$received} of {$item->quantity} back".($damaged > 0 ? ", {$damaged} damaged" : '');

                if ($good === 0) {
                    continue;
                }

                $where = self::restock($item, $good);

                if ($where === null) {
                    $summary['notes'][] = $item->is_preorder
                        ? "{$label}: a pre-order line took no stock, so {$good} was not put back. Count it in by hand if it is now stock."
                        : "{$label}: the product no longer exists, so {$good} could not be put back into stock.";
                } else {
                    $summary['restocked'] += $good;
                    $parts[count($parts) - 1] .= ", {$good} put back into {$where} stock";
                }
            }

            $row->forceFill(['return_received_at' => now(), 'return_received_by' => $by?->id])->saveQuietly();

            CourierEvent::query()->create([
                'order_id' => $row->id,
                'courier' => (string) ($row->courier ?? 'manual'),
                'source' => 'admin',
                'event_type' => 'return_received',
                'user_id' => $by?->id,
                'status' => $row->courier_status,
                'summary' => mb_substr('Received back'.($by ? ' by '.$by->name : '').': '.implode('; ', $parts).'.'
                    .($summary['notes'] !== [] ? ' '.implode(' ', $summary['notes']) : '')
                    .(filled($note) ? ' Note: '.trim((string) $note) : ''), 0, 480),
            ]);

            return $summary;
        });
    }

    /** Puts pieces back where the order took them from. Returns "product" or "variant", or null when nothing could be put back. */
    private static function restock(OrderItem $item, int $quantity): ?string
    {
        if ($item->is_preorder) {
            return null;
        }

        $product = Product::query()->lockForUpdate()->find($item->product_id);

        if ($product === null) {
            return null;
        }

        // The line records its variant by name and value; one with its own stock count is a separate pool (as when the order took it).
        $variant = filled($item->variant_name)
            ? ProductVariant::query()->lockForUpdate()->where('product_id', $product->id)->where('name', $item->variant_name)->where('value', $item->variant_value)->first()
            : null;

        if ($variant !== null && $variant->stock_quantity !== null) {
            $variant->increment('stock_quantity', $quantity);

            return 'variant';
        }

        $product->increment('stock_quantity', $quantity);

        return 'product';
    }

    private static function count(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        if (! is_numeric($value) || (int) $value != $value || (int) $value < 0) {
            throw new InvalidArgumentException('Quantities must be whole numbers, 0 or more.');
        }

        return (int) $value;
    }
}
