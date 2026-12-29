<?php

namespace Tests\Feature\Courier;

use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\EditOrder;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Mail\ShopAlertMail;
use App\Mail\TransactionalMail;
use App\Models\Category;
use App\Models\CourierEvent;
use App\Models\CourierSetting;
use App\Models\CourierStatusMap;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\Courier\CourierEffectPreview;
use App\Support\Courier\CourierStatusApplier;
use App\Support\Courier\PathaoStatusPreset;
use App\Support\Courier\ReturnReceipt;
use App\Support\Dashboard\NeedsAttention;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\Support\CourierFixtures;
use Tests\TestCase;

/**
 * Pathao returns and holds (December 2026): Return and paid_return make the order Returned at once, stock goes back only with "Received back",
 * holds and pickup problems are flags, nothing records cash or a charge, nothing moves an order back from Delivered, and every change is in the
 * order's history with the courier status that caused it. Every courier answer is faked; nothing is sent.
 */
class PathaoReturnsTest extends TestCase
{
    use CourierFixtures;
    use RefreshDatabase;

    private Product $mug;

    private Product $bowl;

    private ProductVariant $square;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shop();
        $this->pathao();
        Mail::fake();
        CourierStatusMap::query()->where('courier', 'pathao')->update(['armed' => true]);

        $category = Category::create(['name' => 'Tea Sets', 'slug' => 'tea-sets']);
        $this->mug = Product::create(['category_id' => $category->id, 'name' => 'Glazed mug', 'slug' => 'mug', 'price' => 1000, 'stock_quantity' => 10, 'sku' => 'MUG', 'is_active' => true]);
        $this->bowl = Product::create(['category_id' => $category->id, 'name' => 'Ceramic bowl', 'slug' => 'bowl', 'price' => 1500, 'stock_quantity' => 4, 'sku' => 'BOWL', 'is_active' => true]);
        $this->square = ProductVariant::create(['product_id' => $this->bowl->id, 'name' => 'Shape', 'value' => 'Square', 'stock_quantity' => 2]);
    }

    /** A Pathao parcel on its way: two mugs and one square bowl. */
    private function parcel(string $orderStatus = 'shipped', string $courierStatus = 'In_Transit'): Order
    {
        $order = $this->booked($this->codOrder(['status' => $orderStatus, 'total' => 3580]), 'pathao', [
            'courier_consignment_id' => 'DL'.random_int(100000, 999999), 'courier_status' => $courierStatus, 'courier_status_text' => 'In transit', 'courier_status_rank' => 30,
        ]);
        $order->items()->delete();
        $order->items()->create(['product_id' => $this->mug->id, 'product_name' => 'Glazed mug', 'quantity' => 2, 'price' => 1000]);
        $order->items()->create(['product_id' => $this->bowl->id, 'product_name' => 'Ceramic bowl', 'quantity' => 1, 'price' => 1500, 'variant_name' => 'Shape', 'variant_value' => 'Square']);

        return $order->fresh();
    }

    private function says(Order $order, string $status, string $source = 'poll'): string
    {
        return CourierStatusApplier::apply($order, 'pathao', $status, $source);
    }

    /** @return list<string> */
    private function history(Order $order): array
    {
        return CourierEvent::query()->where('order_id', $order->id)->orderBy('id')->pluck('summary')->all();
    }

    private function nothingAboutMoney(Order $order): void
    {
        $order->refresh();
        $this->assertNull($order->cod_collected_at, 'no cash recorded');
        $this->assertNull($order->cod_collected_amount, 'no amount recorded');
        $this->assertSame('cod', $order->payment_status);
        $this->assertNull($order->courier_final_at, 'not final, so a later report still counts');
    }

    public function test_the_migration_only_adds_and_goes_down_and_up_again(): void
    {
        $migration = require database_path('migrations/2026_12_30_100000_add_courier_returns_and_holds.php');
        $columns = ['orders' => ['returned_at', 'return_received_at', 'return_received_by', 'courier_flag', 'courier_flag_at'], 'order_items' => ['received_back_qty', 'damaged_qty']];
        $rows = CourierStatusMap::query()->count();
        $stored = $this->parcel();
        $stored->forceFill(['courier_status' => 'Return', 'courier_effect_status' => null])->saveQuietly();
        $delivered = $this->parcel('delivered');
        $delivered->forceFill(['courier_status' => 'Return', 'courier_final_at' => now()])->saveQuietly();
        $transit = $this->parcel();

        $migration->down();
        foreach ($columns as $table => $names) {
            $this->assertFalse(Schema::hasColumns($table, $names), $table);
        }
        $this->assertTrue(Schema::hasColumn('orders', 'courier_returned_at'), 'the older columns stay');

        $migration->up();
        foreach ($columns as $table => $names) {
            $this->assertTrue(Schema::hasColumns($table, $names), $table);
        }
        $this->assertSame($rows, CourierStatusMap::query()->count(), 'seeding again adds no second row');
        $this->assertSame('held:return', $stored->fresh()->courier_effect_status, 'an open parcel already holding Return is held for the owner');
        $this->assertNull($delivered->fresh()->courier_effect_status, 'a final parcel is not touched');
        $this->assertNull($transit->fresh()->courier_effect_status, 'another status is not touched');
        $this->assertSame('shipped', $stored->fresh()->status, 'the migration changes no order status');

        $migration->down();
        $this->assertNull($stored->fresh()->courier_effect_status, 'rolling back clears the mark');
        $migration->up();
    }

    public function test_no_courier_status_ever_records_cash_even_if_its_row_says_so(): void
    {
        // A row ticked by hand in the database before this release, Steadfast or Pathao: the order is delivered and final, and no cash is recorded.
        CourierStatusMap::query()->whereIn('status_key', ['delivered'])->update(['marks_cod_collected' => true]);
        $order = $this->parcel();

        CourierStatusApplier::apply($order, 'pathao', 'Delivered', 'poll');

        $order->refresh();
        $this->assertSame('delivered', $order->status);
        $this->assertNotNull($order->courier_final_at);
        $this->assertNull($order->cod_collected_at);
        $this->assertNull($order->cod_collected_amount);
        $this->assertSame(0, CourierEvent::query()->where('event_type', 'cod_collected')->count());
        $this->assertFalse(CourierStatusApplier::plan($order, CourierStatusMap::lookup('steadfast', 'delivered'))['cash']);

        // The migration turns the column off on every row, and the presets never turn it on.
        $migration = require database_path('migrations/2026_12_30_100000_add_courier_returns_and_holds.php');
        $migration->down();
        $migration->up();
        $this->assertSame(0, CourierStatusMap::query()->where('marks_cod_collected', true)->count());
        $this->assertSame([], array_filter(array_column(PathaoStatusPreset::rows(), 'cod')));
    }

    // ---- the status rows

    public function test_the_eight_statuses_get_their_meaning_and_none_records_cash_or_is_final(): void
    {
        $expected = [
            'Return' => ['return', 95], 'paid_return' => ['return', 96], 'On_Hold' => ['hold', null], 'Pickup_On_Hold' => ['hold', null],
            'Partial_Delivery' => ['partial', 90], 'Pickup_Cancelled' => ['pickup_problem', null], 'Pickup_Failed' => ['pickup_problem', null],
            'On_the_way_to_Delivery Hub' => ['shipped', 30],
        ];

        foreach ($expected as $status => [$effect, $rank]) {
            $row = CourierStatusMap::lookup('pathao', $status);
            $this->assertNotNull($row, $status);
            $this->assertSame($effect, $row->effect, $status);
            $this->assertSame($rank, $row->rank, $status);
            $this->assertFalse($row->is_final, $status);
            $this->assertFalse($row->marks_cod_collected, $status);
            $this->assertStringNotContainsString('Unknown', $row->stage, $status);
        }

        // Spellings as they arrive land on the same rows.
        $this->assertSame(CourierStatusMap::lookup('pathao', 'Return')->id, CourierStatusMap::lookup('pathao', 'return')->id);
        $this->assertSame(CourierStatusMap::lookup('pathao', 'paid_return')->id, CourierStatusMap::lookup('pathao', 'Paid_Return')->id);
        $this->assertSame(CourierStatusMap::lookup('pathao', 'On_the_way_to_Delivery Hub')->id, CourierStatusMap::lookup('pathao', 'On_the_way_to_Delivery_Hub')->id);
    }

    public function test_seeding_fills_the_unknown_rows_seen_live_keeps_edited_ones_and_follows_the_arm_state(): void
    {
        CourierStatusMap::query()->where('courier', 'pathao')->whereIn('status_key', ['return', 'paid_return', 'on_hold'])->delete();
        // As the live table is: seen many times, still "Unknown status".
        CourierStatusMap::noteSeen('pathao', 'Return');
        CourierStatusMap::noteSeen('pathao', 'paid_return');
        CourierStatusMap::query()->create(['courier' => 'pathao', 'courier_status' => 'On_Hold', 'stage' => 'Wait and see', 'effect' => 'none', 'is_final' => false, 'marks_cod_collected' => false, 'rank' => 50]);

        PathaoStatusPreset::seed();

        $this->assertSame('return', CourierStatusMap::lookup('pathao', 'Return')->effect);
        $this->assertTrue(CourierStatusMap::lookup('pathao', 'Return')->armed, 'the Pathao rows were armed, so these are too');
        $this->assertSame(1, CourierStatusMap::lookup('pathao', 'Return')->seen_count, 'the sightings are kept');
        $this->assertSame('Wait and see', CourierStatusMap::lookup('pathao', 'On_Hold')->stage, 'a row someone edited is left alone');

        // Not armed yet: the new rows wait too.
        CourierStatusMap::query()->where('courier', 'pathao')->update(['armed' => false]);
        CourierStatusMap::query()->where('courier', 'pathao')->where('status_key', 'pickup_failed')->delete();
        PathaoStatusPreset::seed();
        $this->assertFalse(CourierStatusMap::lookup('pathao', 'Pickup_Failed')->armed);
    }

    // ---- Return and paid_return

    public function test_return_makes_the_order_returned_without_stock_money_or_a_customer_email(): void
    {
        $order = $this->parcel();

        $this->assertSame('applied', $this->says($order, 'Return'));

        $order->refresh();
        $this->assertSame('returned', $order->status);
        $this->assertNotNull($order->returned_at);
        $this->assertNotNull($order->courier_returned_at);
        $this->assertNull($order->return_received_at);
        $this->assertTrue($order->awaitingReturnReceipt());
        $this->assertSame('Returned – not yet received', OrderResource::statusLabel($order));
        $this->assertSame(10, $this->mug->fresh()->stock_quantity, 'stock is not put back');
        $this->assertSame(2, $this->square->fresh()->stock_quantity);
        $this->nothingAboutMoney($order);
        $this->afterResponse();
        Mail::assertNotSent(TransactionalMail::class);
        Mail::assertSent(ShopAlertMail::class, fn (ShopAlertMail $mail): bool => str_contains(implode(' ', $mail->lines), 'press "Received back"'));

        $history = implode("\n", $this->history($order));
        $this->assertStringContainsString('moved the order from Shipped to Returned (courier status "Return")', $history);
        $this->assertStringContainsString('Stock was not put back and no money was recorded', $history);
    }

    public function test_paid_return_does_the_same_and_never_records_the_delivery_charge_as_cash(): void
    {
        foreach (['pending', 'processing', 'shipped'] as $status) {
            $order = $this->parcel($status);

            $this->says($order, 'paid_return');

            $this->assertSame('returned', $order->fresh()->status, $status);
            $this->nothingAboutMoney($order);
            $this->assertStringContainsString('(courier status "paid_return")', implode("\n", $this->history($order)));
        }

        $this->afterResponse();
        Mail::assertNotSent(TransactionalMail::class);
    }

    public function test_return_after_paid_return_or_again_changes_nothing_more(): void
    {
        $order = $this->parcel();
        $this->says($order, 'Return');
        $events = CourierEvent::query()->count();

        $this->says($order->fresh(), 'Return');

        $this->assertSame($events, CourierEvent::query()->count());
        $this->assertSame('returned', $order->fresh()->status);
    }

    public function test_a_delivered_order_is_never_moved_back_by_a_return(): void
    {
        $order = $this->parcel('delivered', 'Delivered');
        $order->forceFill(['courier_status_rank' => 100])->saveQuietly();

        $this->says($order, 'Return');

        $this->assertSame('delivered', $order->fresh()->status);
        $this->assertNull($order->fresh()->returned_at);
        $this->assertStringContainsString('earlier than', implode("\n", $this->history($order)), 'a lower rank than Delivered is ignored');

        // Even where the rank would not stop it, the order stays Delivered and the history says why.
        $other = $this->parcel('delivered');
        $this->says($other, 'Return');
        $this->assertSame('delivered', $other->fresh()->status);
        $this->assertStringContainsString('but the order is Delivered, so it was left as it is', implode("\n", $this->history($other)));
    }

    public function test_a_cancelled_order_stays_cancelled(): void
    {
        $order = $this->parcel('cancelled');

        $this->says($order, 'Return');

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertFalse($order->fresh()->awaitingReturnReceipt());
    }

    public function test_switched_off_status_updates_change_nothing(): void
    {
        CourierSetting::current()->update(['status_sync_enabled' => false]);
        $order = $this->parcel();

        $this->assertSame('recorded', $this->says($order, 'Return'));

        $this->assertSame('shipped', $order->fresh()->status);
    }

    // ---- holds, pickup problems, partial delivery, the delivery hub

    public function test_on_hold_flags_the_order_and_changes_nothing_else_until_a_later_status_clears_it(): void
    {
        foreach (['On_Hold', 'Pickup_On_Hold'] as $status) {
            $order = $this->parcel();

            $this->says($order, $status);

            $order->refresh();
            $this->assertSame('shipped', $order->status, $status);
            $this->assertSame('on_hold', $order->courier_flag);
            $this->assertNotNull($order->courier_flag_at);
            $this->assertSame(30, $order->courier_status_rank, 'a hold does not move the parcel\'s place');
            $this->nothingAboutMoney($order);
            $this->assertStringContainsString('flagged the order: On hold (courier status "'.$status.'")', implode("\n", $this->history($order)));

            $this->says($order, 'Received_at_Last_Mile_HUB');
            $this->assertNull($order->fresh()->courier_flag, 'a later status clears it');
            $this->assertStringContainsString('cleared the flag "On hold"', implode("\n", $this->history($order)));
        }
    }

    public function test_a_hold_after_out_for_delivery_is_not_taken_as_going_backwards(): void
    {
        $order = $this->parcel('shipped', 'Assigned_for_Delivery');
        $order->forceFill(['courier_status_rank' => 45])->saveQuietly();

        $this->assertSame('applied', $this->says($order, 'On_Hold'));
        $this->assertSame('on_hold', $order->fresh()->courier_flag);
    }

    public function test_pickup_cancelled_or_failed_is_flagged(): void
    {
        foreach (['Pickup_Cancelled', 'Pickup_Failed'] as $status) {
            $order = $this->parcel('processing', 'Pickup_Requested');

            $this->says($order, $status);

            $this->assertSame('processing', $order->fresh()->status, $status);
            $this->assertSame('pickup_problem', $order->fresh()->courier_flag);
            $this->nothingAboutMoney($order);
        }
    }

    public function test_partial_delivery_is_flagged_and_the_owner_is_told(): void
    {
        $order = $this->parcel();

        $this->says($order, 'Partial_Delivery');

        $this->assertSame('shipped', $order->fresh()->status);
        $this->assertSame('partial', $order->fresh()->courier_flag);
        $this->nothingAboutMoney($order);
        $this->afterResponse();
        Mail::assertSent(ShopAlertMail::class);
    }

    public function test_on_the_way_to_the_delivery_hub_is_in_transit(): void
    {
        $order = $this->parcel('processing', 'Pickup_Requested');

        $this->says($order, 'On_the_way_to_Delivery Hub');

        $this->assertSame('shipped', $order->fresh()->status);
        $this->assertSame('In transit', $order->fresh()->courier_status_text);
    }

    // ---- Received back

    public function test_received_back_puts_back_only_what_came_back_undamaged_where_it_was_taken_from(): void
    {
        $order = $this->parcel();
        $this->says($order, 'Return');
        [$mugs, $bowl] = $order->items()->orderBy('id')->get()->all();
        $admin = $this->admin();

        $result = ReturnReceipt::receive($order->fresh(), [$mugs->id => ['received' => 2, 'damaged' => 1], $bowl->id => ['received' => 1, 'damaged' => 0]], $admin, 'Box crushed');

        $this->assertSame(['restocked' => 2, 'damaged' => 1, 'notes' => []], $result);
        $this->assertSame(11, $this->mug->fresh()->stock_quantity, 'one mug back, one damaged');
        $this->assertSame(3, $this->square->fresh()->stock_quantity, 'the variant with its own stock gets its piece back');
        $this->assertSame(4, $this->bowl->fresh()->stock_quantity, 'not the product');

        $order->refresh();
        $this->assertNotNull($order->return_received_at);
        $this->assertSame($admin->id, $order->return_received_by);
        $this->assertFalse($order->awaitingReturnReceipt());
        $this->assertSame('Returned – received back', OrderResource::statusLabel($order));
        $this->assertSame([2, 1], [$mugs->fresh()->received_back_qty, $mugs->fresh()->damaged_qty]);
        $this->nothingAboutMoney($order);

        $line = CourierEvent::query()->where('order_id', $order->id)->where('event_type', 'return_received')->sole();
        $this->assertSame($admin->id, $line->user_id);
        $this->assertStringContainsString('Glazed mug: 2 of 2 back, 1 damaged, 1 put back into product stock', $line->summary);
        $this->assertStringContainsString('Note: Box crushed', $line->summary);
    }

    public function test_received_back_happens_once_only_on_a_returned_order_with_sensible_numbers(): void
    {
        $order = $this->parcel();
        $items = $order->items()->orderBy('id')->pluck('id')->all();

        try {
            ReturnReceipt::receive($order, []);
            $this->fail('a shipped order cannot be received back');
        } catch (InvalidArgumentException) {
        }

        $this->says($order, 'Return');

        foreach ([[$items[0] => ['received' => 3]], [$items[0] => ['received' => 1, 'damaged' => 2]], [$items[0] => ['received' => -1]], [$items[0] => ['received' => 'two']]] as $bad) {
            try {
                ReturnReceipt::receive($order->fresh(), $bad);
                $this->fail('refused: '.json_encode($bad));
            } catch (InvalidArgumentException) {
                $this->assertSame(10, $this->mug->fresh()->stock_quantity);
                $this->assertNull($order->fresh()->return_received_at, 'nothing half-done');
            }
        }

        ReturnReceipt::receive($order->fresh(), [$items[0] => ['received' => 2]]);
        $this->assertSame(12, $this->mug->fresh()->stock_quantity);

        $this->expectException(InvalidArgumentException::class);
        ReturnReceipt::receive($order->fresh(), [$items[0] => ['received' => 2]]);
    }

    public function test_a_pre_order_line_or_a_deleted_product_puts_nothing_back_and_says_so(): void
    {
        $order = $this->parcel();
        [$mugs, $bowl] = $order->items()->orderBy('id')->get()->all();
        $mugs->forceFill(['is_preorder' => true])->saveQuietly();
        $bowl->forceFill(['product_id' => null])->saveQuietly();
        $this->says($order, 'Return');

        $result = ReturnReceipt::receive($order->fresh(), [$mugs->id => ['received' => 2], $bowl->id => ['received' => 1]]);

        $this->assertSame(0, $result['restocked']);
        $this->assertCount(2, $result['notes']);
        $this->assertSame(10, $this->mug->fresh()->stock_quantity);
        $this->assertSame(2, $this->square->fresh()->stock_quantity);
    }

    public function test_a_return_set_by_hand_also_waits_for_received_back_but_older_returns_are_left_alone(): void
    {
        $order = $this->parcel();
        $order->update(['status' => 'returned']);
        $this->assertTrue($order->fresh()->awaitingReturnReceipt());

        $old = $this->parcel();
        $old->forceFill(['status' => 'returned'])->saveQuietly();
        $this->assertFalse($old->fresh()->awaitingReturnReceipt(), 'returned before this was built: no returned_at, not listed');
    }

    // ---- what people see

    public function test_needs_attention_and_the_orders_list_show_returns_holds_and_pickup_problems(): void
    {
        $this->says($this->parcel(), 'Return');
        $this->says($this->parcel(), 'paid_return');
        $this->says($this->parcel(), 'On_Hold');
        $this->says($this->parcel('processing', 'Pickup_Requested'), 'Pickup_Failed');
        $this->says($this->parcel(), 'Partial_Delivery');

        $lines = array_column(NeedsAttention::all(), 'text');
        $this->assertContains('2 returned orders not yet received back', $lines);
        $this->assertContains('1 order on hold', $lines);
        $this->assertContains('1 order with the pickup cancelled or failed', $lines);
        $this->assertContains('1 order partly delivered', $lines);

        $url = collect(NeedsAttention::all())->firstWhere('text', '2 returned orders not yet received back')['url'];
        $this->assertStringContainsString('tableFilters', urldecode($url));
        $this->assertStringContainsString('not_received', $url);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin());
        $waiting = Order::query()->awaitingReturnReceipt()->get();
        $held = Order::query()->courierFlagged('on_hold')->get();

        Livewire::test(ListOrders::class)
            ->filterTable('attention', 'not_received')
            ->assertCanSeeTableRecords($waiting)
            ->assertCanNotSeeTableRecords($held)
            ->assertSee('Returned – not yet received');

        Livewire::test(ListOrders::class)
            ->filterTable('attention', 'on_hold')
            ->assertCanSeeTableRecords($held)
            ->assertSee('On hold');
    }

    public function test_the_received_back_button_on_the_order_page(): void
    {
        $order = $this->parcel();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin());

        Livewire::test(EditOrder::class, ['record' => $order->getRouteKey()])->assertActionHidden('receiveReturn');

        $this->says($order, 'Return');
        [$mugs, $bowl] = $order->items()->orderBy('id')->pluck('id')->all();

        Livewire::test(EditOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionVisible('receiveReturn')
            ->mountAction('receiveReturn')
            ->setActionData(['lines' => [$mugs => ['received' => 1, 'damaged' => 0], $bowl => ['received' => 0, 'damaged' => 0]]])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Received back');

        $this->assertSame(11, $this->mug->fresh()->stock_quantity);
        $this->assertSame(2, $this->square->fresh()->stock_quantity);

        Livewire::test(EditOrder::class, ['record' => $order->getRouteKey()])->assertActionHidden('receiveReturn');
    }

    // ---- the orders that already got Return

    public function test_the_dry_run_lists_only_the_old_returns_and_apply_changes_only_them(): void
    {
        $returned = $this->parcel();
        $returned->forceFill(['courier_status' => 'Return', 'courier_status_text' => 'Unknown status', 'courier_effect_status' => 'held:return'])->saveQuietly();
        $paid = $this->parcel('processing');
        $paid->forceFill(['courier_status' => 'paid_return', 'courier_status_text' => 'Unknown status', 'courier_effect_status' => 'held:paid_return'])->saveQuietly();
        $delivered = $this->parcel('delivered');
        $delivered->forceFill(['courier_status' => 'Return', 'courier_effect_status' => 'held:return'])->saveQuietly();
        $transit = $this->parcel('processing', 'In_Transit');

        // As the migration left them: held. The next status check repeats the same news and changes nothing.
        $this->assertSame('unchanged', $this->says($returned, 'Return'));
        $this->assertSame('shipped', $returned->fresh()->status);
        $this->assertSame('unchanged', CourierStatusApplier::apply($paid, 'pathao', 'paid_return', 'webhook'));
        $this->assertSame('processing', $paid->fresh()->status);

        $this->artisan('couriers:preview-effects', ['--only' => 'Return,paid_return'])
            ->expectsOutputToContain('Nothing was changed')
            ->assertSuccessful();
        $this->assertSame('shipped', $returned->fresh()->status, 'a dry run writes nothing');
        $this->assertSame('processing', $transit->fresh()->status);

        $this->artisan('couriers:preview-effects', ['--only' => 'Return,paid_return', '--apply' => true])
            ->expectsConfirmation('Change these 3 order(s) now?', 'yes')
            ->assertSuccessful();

        $this->assertSame('returned', $returned->fresh()->status);
        $this->assertSame('Coming back to you', $returned->fresh()->courier_status_text, 'the stored status takes its new meaning');
        $this->assertSame('returned', $paid->fresh()->status);
        $this->assertSame('delivered', $delivered->fresh()->status, 'never moved back from Delivered');
        $this->assertSame('processing', $transit->fresh()->status, 'other statuses are not touched by --only');
        $this->nothingAboutMoney($returned);
        $this->afterResponse();
        Mail::assertNotSent(TransactionalMail::class);
        $this->assertSame(10, $this->mug->fresh()->stock_quantity);
    }

    /**
     * The live site after the first deploy (30 December 2026): Return and paid_return had been stored while they still meant "nothing", so every
     * parcel holding them was already marked worked out (courier_effect_status = the status) and the migration held none of them. The dry run
     * listed nothing. The counts here are the live ones.
     *
     * @return array<string, list<Order>>
     */
    private function liveState(): array
    {
        $groups = [
            'Return' => ['cancelled' => 1, 'delivered' => 2, 'returned' => 22, 'shipped' => 9],
            'paid_return' => ['returned' => 11, 'shipped' => 11],
        ];
        $orders = [];

        foreach ($groups as $status => $byOrderStatus) {
            foreach ($byOrderStatus as $orderStatus => $count) {
                foreach (range(1, $count) as $n) {
                    $order = $this->parcel('shipped', $status);
                    // Set as the live rows are: the order status by hand long ago (no returned_at), the status stored days ago, worked out.
                    $order->forceFill([
                        'status' => $orderStatus,
                        'courier_effect_status' => CourierStatusMap::normalise($status),
                        'courier_status_text' => 'Coming back to you',
                        'courier_status_rank' => $status === 'Return' ? 95 : 96,
                        'courier_booked_at' => now()->subDays(10),
                        'delivered_at' => $orderStatus === 'delivered' ? now()->subDays(5) : null,
                    ])->saveQuietly();
                    $orders["{$orderStatus}/{$status}"][] = $order->fresh();
                }
            }
        }

        return $orders;
    }

    public function test_the_live_state_after_the_first_deploy_is_listed_by_the_dry_run_and_applied_exactly(): void
    {
        $orders = $this->liveState();
        $shipped = array_merge($orders['shipped/Return'], $orders['shipped/paid_return']);
        $delivered = $orders['delivered/Return'];
        $leftAlone = array_merge($orders['returned/Return'], $orders['returned/paid_return'], $orders['cancelled/Return']);
        $this->assertCount(20, $shipped);
        $this->assertCount(33 + 1, $leftAlone);

        // The status check and the webhook repeat the same news: nothing changes by itself.
        $this->assertSame('unchanged', $this->says($shipped[0], 'Return'));
        $this->assertSame('unchanged', CourierStatusApplier::apply($orders['shipped/paid_return'][0], 'pathao', 'paid_return', 'webhook'));
        $this->assertSame('unchanged', $this->says($delivered[0], 'Return'));
        $this->assertSame('shipped', $shipped[0]->fresh()->status);
        $this->assertNull($delivered[0]->fresh()->courier_returned_at);

        $snapshot = fn (array $list): array => array_map(fn (Order $order): array => $order->fresh()->getAttributes(), $list);
        $everything = $snapshot(Order::query()->orderBy('id')->get()->all());
        $alone = $snapshot($leftAlone);

        // The dry run: the 20 Shipped become Returned, the 2 Delivered are only flagged, nothing else; and nothing is written.
        $this->artisan('couriers:preview-effects', ['--only' => 'Return,paid_return'])
            ->expectsOutputToContain('22 order(s) would change.')
            ->expectsOutputToContain('Nothing was changed')
            ->assertSuccessful();
        $this->assertSame($everything, $snapshot(Order::query()->orderBy('id')->get()->all()), 'the dry run writes nothing');

        $rows = collect(CourierEffectPreview::rows(false, ['return', 'paid_return']))->keyBy(fn (array $row): int => $row['order']->id);
        $this->assertCount(22, $rows);
        foreach ($shipped as $order) {
            $this->assertSame('returned', $rows[$order->id]['new_status'], "#{$order->id}");
            $this->assertFalse($rows[$order->id]['cash']);
        }
        foreach ($delivered as $order) {
            $this->assertSame('unchanged (flagged returned)', $rows[$order->id]['new_status']);
        }
        foreach ($leftAlone as $order) {
            $this->assertFalse($rows->has($order->id), "#{$order->id} is not listed");
        }
        // Without --only the old rule stands: nothing that was worked out is listed again.
        $this->assertSame([], CourierEffectPreview::rows());

        $this->artisan('couriers:preview-effects', ['--only' => 'Return,paid_return', '--apply' => true])
            ->expectsConfirmation('Change these 22 order(s) now?', 'yes')
            ->expectsOutputToContain('22 order(s) changed.')
            ->assertSuccessful();
        $this->afterResponse();

        foreach ($shipped as $order) {
            $order->refresh();
            $this->assertSame('returned', $order->status, "#{$order->id}");
            $this->assertNotNull($order->returned_at);
            $this->assertNotNull($order->courier_returned_at);
            $this->assertTrue($order->awaitingReturnReceipt());
            $this->assertNull($order->cod_collected_at);
        }
        $this->assertStringContainsString('moved the order from Shipped to Returned (courier status "paid_return")', implode("\n", $this->history($orders['shipped/paid_return'][0])));

        foreach ($delivered as $order) {
            $order->refresh();
            $this->assertSame('delivered', $order->status, 'never moved back from Delivered');
            $this->assertNotNull($order->courier_returned_at, 'only flagged');
            $this->assertNull($order->returned_at);
            $this->assertStringContainsString('flagged the order "Returned or cancelled by the courier" (courier status "Return"). The order is Delivered, so it was left as it is.', implode("\n", $this->history($order)));
        }

        $this->assertSame($alone, $snapshot($leftAlone), 'the 33 already Returned and the 1 Cancelled are exactly as they were');

        // No customer email, no owner email per order for this catch-up, no stock, no cash.
        Mail::assertNotSent(TransactionalMail::class);
        Mail::assertNotSent(ShopAlertMail::class);
        $this->assertSame(10, $this->mug->fresh()->stock_quantity);
        $this->assertSame(0, CourierEvent::query()->where('event_type', 'cod_collected')->count());

        // Done once: a second dry run finds nothing, and the status check still changes nothing.
        $this->artisan('couriers:preview-effects', ['--only' => 'Return,paid_return'])
            ->expectsOutputToContain('No order would change')
            ->assertSuccessful();
        $this->assertSame('unchanged', $this->says($shipped[1]->fresh(), 'Return'));
        $this->assertSame('returned', $shipped[1]->fresh()->status);
    }
}
