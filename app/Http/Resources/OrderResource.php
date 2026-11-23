<?php

namespace App\Http\Resources;

use App\Filament\Resources\OrderResource as AdminOrderResource;
use App\Support\Courier\CustomerStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

class OrderResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            // The number the customer knows: the old site's for an order brought over from it.
            'order_number' => $this->resource->number(),
            'is_legacy' => $this->resource->isLegacy(),
            'status' => $this->status,
            // The same words the admin uses ("Pre-order", "Processing"...), so no code ever has to be shown to a customer.
            // A pre-order: paid on delivery, with the date the customer was told when they ordered ("expected around"), not a promise.
            'is_preorder' => (bool) $this->is_preorder,
            'preorder_expected_date' => $this->preorder_expected_date?->toDateString(),
            'preorder_note' => $this->preorder_note,
            'status_label' => AdminOrderResource::STATUSES[$this->status] ?? ucfirst(str_replace('_', ' ', (string) $this->status)),
            'payment_method' => $this->payment_method,
            // cod, awaiting_verification, verified or failed. The sender number, transaction ID and the
            // admin's note stay inside the admin.
            'payment_status' => $this->payment_status,
            // Set by the shop when the order ships; null until then.
            'courier_name' => $this->courier_name,
            'tracking_number' => $this->tracking_number,
            // The courier's own tracking page, when the shop has set one up, and a plain sentence about where the parcel is.
            'tracking_url' => $this->courier_tracking_url,
            'delivery_update' => CustomerStatus::text($this->resource),
            'subtotal' => $this->subtotal,
            'delivery_fee' => $this->delivery_fee,
            // What a coupon took off, and the code. Zero and null when none was used.
            'discount_amount' => (int) $this->discount_amount,
            'coupon_code' => $this->coupon_code,
            'total' => $this->total,
            'gift_note' => $this->gift_note,
            'is_gift' => (bool) $this->is_gift,
            'gift_message' => $this->is_gift ? $this->gift_message : null,
            'created_at' => $this->created_at,
            // Where to download this order's invoice (PDF): a signed link, good for 7 days, handed out only to someone who has just placed the order or who proved
            // the phone number on the Track order page. Open it with a plain GET; an error comes back as JSON.
            'invoice_url' => URL::temporarySignedRoute('api.orders.invoice', now()->addDays(7), ['order' => $this->id]),
            // Who it is for and where it goes, as typed when the order was placed (never a later order's details).
            'customer' => [
                'id' => $this->customer->id,
                'name' => $this->resource->recipient()['name'],
                'email' => $this->resource->recipient()['email'],
                'phone' => $this->resource->recipient()['phone'],
                'address' => $this->resource->recipient()['address'],
                'division' => $this->resource->recipient()['division'],
                'district' => $this->resource->recipient()['district'],
                'thana' => $this->resource->recipient()['thana'],
            ],
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product_name' => $item->product_name,
                'quantity' => $item->quantity,
                'price' => $item->price,
                'variant_name' => $item->variant_name,
                'variant_value' => $item->variant_value,
                'sku' => $item->sku,
            ])),
        ];
    }
}
