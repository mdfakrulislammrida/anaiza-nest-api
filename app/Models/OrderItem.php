<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'product_id',
        'product_name',
        'quantity',
        // A pre-order line (the product had no stock and was ordered on the pre-order terms), and the date the customer was told at the time.
        'is_preorder',
        'preorder_expected_date',
        'price',
        'variant_name',
        'variant_value',
        'sku',
        // The small picture of the line as it was ordered (a path under email-thumbs/ on the public disk).
        'image_path',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'is_preorder' => 'boolean',
            'preorder_expected_date' => 'date',
            'price' => 'integer',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
