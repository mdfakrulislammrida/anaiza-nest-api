<?php

use App\Models\CourierStatusMap;
use App\Support\Courier\CourierStatusApplier;
use App\Support\Courier\PathaoStatusPreset;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Returned parcels and parcels on hold (add-only; nothing existing is changed or removed):
     *  - orders.returned_at: when the order became Returned (a courier's return, or by hand). Empty for older orders, which are left as they are.
     *  - orders.return_received_at / return_received_by: when someone pressed "Received back" (the parcel is in the shop's hands), and who.
     *    Until then the order reads "Returned – not yet received".
     *  - orders.courier_flag / courier_flag_at: what a courier status asks someone to look at, without changing the order: on_hold,
     *    pickup_problem (pickup cancelled or failed) or partial (partly delivered).
     *  - order_items.received_back_qty / damaged_qty: what came back for each line, and how much of it was damaged (not put back into stock).
     *
     * Every courier status row stops recording cash collected (courier_status_maps.marks_cod_collected = false): no courier status records cash,
     * a COD amount or a courier charge any more.
     *
     * Then the Pathao statuses seen often but still "Unknown" are given their meaning (rows someone has edited are left as they are), and the open
     * Pathao parcels that already hold one of them get orders.courier_effect_status = "held:<status>": the status check leaves them alone, and the owner
     * applies them with couriers:preview-effects --only=... --apply when ready. Nothing else on an order is written. Rolling back clears those marks.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('returned_at')->nullable();
            $table->timestamp('return_received_at')->nullable();
            $table->unsignedBigInteger('return_received_by')->nullable();
            $table->string('courier_flag', 30)->nullable();
            $table->timestamp('courier_flag_at')->nullable();
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedInteger('received_back_qty')->nullable();
            $table->unsignedInteger('damaged_qty')->nullable();
        });

        // No courier status records cash collected any more (Steadfast and Pathao "Delivered" did). The code ignores the column whatever it says;
        // this keeps Settings > Courier statuses honest. Not undone by rolling back: tick it again by hand only if the old code is back.
        DB::table('courier_status_maps')->where('marks_cod_collected', true)->update(['marks_cod_collected' => false]);

        PathaoStatusPreset::seed();

        // Parcels that already hold one of these statuses are NOT changed by the next status check: they are marked "held", listed by
        // `php artisan couriers:preview-effects --only=Return,paid_return` and changed only by its --apply. A new status reported later is acted on as usual.
        DB::table('orders')
            ->where('courier', 'pathao')->whereNull('courier_final_at')->whereNotNull('courier_status')
            ->orderBy('id')
            ->chunkById(500, function ($orders): void {
                foreach ($orders as $order) {
                    $key = CourierStatusMap::normalise($order->courier_status);

                    if (in_array($key, self::NEW_STATUSES, true) && $order->courier_effect_status !== $key) {
                        DB::table('orders')->where('id', $order->id)->update(['courier_effect_status' => CourierStatusApplier::HELD_PREFIX.$key]);
                    }
                }
            });
    }

    /** The statuses given a meaning here, as status keys. */
    private const NEW_STATUSES = ['return', 'paid_return', 'on_hold', 'pickup_on_hold', 'partial_delivery', 'pickup_cancelled', 'pickup_failed', 'on_the_way_to_delivery_hub'];

    public function down(): void
    {
        DB::table('orders')->where('courier_effect_status', 'like', CourierStatusApplier::HELD_PREFIX.'%')->update(['courier_effect_status' => null]);

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['received_back_qty', 'damaged_qty']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['returned_at', 'return_received_at', 'return_received_by', 'courier_flag', 'courier_flag_at']);
        });
    }
};
