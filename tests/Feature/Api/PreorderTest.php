<?php

namespace Tests\Feature\Api;

use App\Filament\Resources\OrderResource\Pages\EditOrder;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Support\PreorderActions;
use App\Mail\OrderConfirmationMail;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentSetting;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SiteSetting;
use App\Models\SystemEvent;
use App\Models\User;
use App\Support\Feeds\FeedBuilder;
use App\Support\Preorder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class PreorderTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Cache::flush();
        SiteSetting::create(['site_name' => 'Anaiza Nest', 'feed_storefront_url' => 'https://shop.example.test']);
        PaymentSetting::create(['bkash_number' => '01711111111', 'nagad_number' => '01722222222', 'rocket_number' => null]);
        $this->category = Category::create(['name' => 'Tea Sets', 'slug' => 'tea-sets']);
    }

    private function product(array $over = []): Product
    {
        static $n = 0;
        $n++;

        return Product::create($over + [
            'category_id' => $this->category->id, 'name' => "Product {$n}", 'slug' => "product-{$n}", 'price' => 1000,
            'stock_quantity' => 0, 'sku' => "SKU-{$n}", 'is_active' => true,
        ]);
    }

    private function preorder(array $over = []): Product
    {
        return $this->product($over + ['is_preorder' => true, 'preorder_expected_date' => '2026-12-15', 'preorder_note' => 'Made to order.']);
    }

    private function payload(array $items, array $over = []): array
    {
        return $over + [
            'customer_name' => 'Fakrul Islam', 'customer_phone' => '01710000000', 'customer_address' => 'House 12, Road 5',
            'division' => 'Dhaka', 'district' => 'Dhaka', 'thana' => 'Banani', 'payment_method' => 'cod',
            'items' => array_map(fn ($line) => is_array($line) ? $line : ['product_id' => $line->id, 'quantity' => 1], $items),
        ];
    }

    private function line(Product $product, int $quantity = 1, ?int $variantId = null): array
    {
        return ['product_id' => $product->id, 'quantity' => $quantity] + ($variantId ? ['variant_id' => $variantId] : []);
    }

    private function admin(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role_id' => null, 'name' => 'Owner']));
    }

    // ---- ordering

    public function test_a_pre_order_product_can_be_ordered_at_stock_0_and_stock_stays_0(): void
    {
        $product = $this->preorder();

        $response = $this->postJson('/api/orders', $this->payload([$this->line($product, 2)]))->assertCreated();

        $this->assertSame('preorder', $response->json('data.status'));
        $this->assertSame('Pre-order', $response->json('data.status_label'));
        $this->assertTrue($response->json('data.is_preorder'));
        $this->assertSame('2026-12-15', $response->json('data.preorder_expected_date'));
        $this->assertSame('Made to order.', $response->json('data.preorder_note'));
        $this->assertSame(2000, $response->json('data.subtotal'), 'the server priced it');
        $this->assertSame(0, $product->fresh()->stock_quantity, 'nothing was taken from stock');

        $order = Order::latest('id')->first();
        $this->assertTrue((bool) $order->items->first()->is_preorder);
        $this->assertSame('cod', $order->payment_method);
    }

    public function test_a_normal_sold_out_product_is_still_refused(): void
    {
        $product = $this->product(['stock_quantity' => 0]);

        $this->postJson('/api/orders', $this->payload([$product]))->assertStatus(422)->assertJsonValidationErrors('items');
        $this->assertSame(0, Order::count());
    }

    public function test_a_flagged_product_with_stock_sells_normally_and_takes_stock(): void
    {
        $product = $this->preorder(['stock_quantity' => 5]);

        $this->postJson('/api/orders', $this->payload([$this->line($product, 2)]))->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.is_preorder', false);
        $this->assertSame(3, $product->fresh()->stock_quantity);
    }

    public function test_a_pre_order_is_cash_on_delivery_only_and_wallet_payment_is_refused_by_the_server(): void
    {
        $product = $this->preorder();

        $this->postJson('/api/orders', $this->payload([$product], ['payment_method' => 'bkash', 'payment_sender_number' => '01733333333', 'payment_trx_id' => '9AB7C2D1XY']))
            ->assertStatus(422)->assertJsonValidationErrors('payment_method');
        $this->assertSame(0, Order::count());
        $this->assertStringContainsString('cash on delivery', $this->postJson('/api/orders', $this->payload([$product], ['payment_method' => 'nagad', 'payment_sender_number' => '01733333333', 'payment_trx_id' => '8AB7C2D1XY']))->json('errors.payment_method.0'));
    }

    public function test_pre_order_and_ready_to_ship_items_are_never_mixed(): void
    {
        $pre = $this->preorder();
        $normal = $this->product(['stock_quantity' => 5]);

        $response = $this->postJson('/api/orders', $this->payload([$pre, $normal]))->assertStatus(422)->assertJsonValidationErrors('items');
        $this->assertSame(Preorder::MIXED_CART, $response->json('errors.items.0'));
        $this->assertSame(0, Order::count());
        $this->assertSame(5, $normal->fresh()->stock_quantity, 'nothing changed');
    }

    public function test_two_pre_order_products_can_be_in_one_order(): void
    {
        $a = $this->preorder(['preorder_expected_date' => '2026-12-10']);
        $b = $this->preorder(['preorder_expected_date' => '2026-12-20']);

        $response = $this->postJson('/api/orders', $this->payload([$a, $b]))->assertCreated();
        $this->assertSame('2026-12-20', $response->json('data.preorder_expected_date'), 'the customer waits for the later one');
    }

    public function test_the_limit_is_enforced_and_a_full_pre_order_says_so(): void
    {
        $product = $this->preorder(['preorder_limit' => 3]);

        $this->postJson('/api/orders', $this->payload([$this->line($product, 2)]))->assertCreated();
        $this->assertSame(1, Preorder::remaining($product->fresh()));

        $over = $this->postJson('/api/orders', $this->payload([$this->line($product, 2)]))->assertStatus(422);
        $this->assertSame('Only 1 left to pre-order for '.$product->name.'.', $over->json('errors.items.0'));

        $this->postJson('/api/orders', $this->payload([$this->line($product, 1)]))->assertCreated();
        $full = $this->postJson('/api/orders', $this->payload([$this->line($product, 1)]))->assertStatus(422);
        $this->assertSame("Pre-orders for {$product->name} are full.", $full->json('errors.items.0'));
        $this->assertSame(3, (int) OrderItem::where('product_id', $product->id)->sum('quantity'), 'never more than the limit');
    }

    public function test_one_cart_cannot_beat_the_limit_by_splitting_a_product_across_lines_or_options(): void
    {
        $product = $this->preorder(['preorder_limit' => 3]);
        $one = ProductVariant::create(['product_id' => $product->id, 'name' => 'Colour', 'value' => 'Blue', 'stock_quantity' => null, 'sku' => $product->sku.'-B']);
        $two = ProductVariant::create(['product_id' => $product->id, 'name' => 'Colour', 'value' => 'Green', 'stock_quantity' => null, 'sku' => $product->sku.'-G']);

        $this->postJson('/api/orders', $this->payload([$this->line($product, 2, $one->id), $this->line($product, 2, $two->id)]))->assertStatus(422);
        $this->assertSame(0, Order::count());
    }

    public function test_two_orders_arriving_one_after_the_other_for_the_last_unit_give_it_to_one(): void
    {
        $product = $this->preorder(['preorder_limit' => 1]);
        $statuses = [
            $this->postJson('/api/orders', $this->payload([$product], ['customer_phone' => '01711111111']))->status(),
            $this->postJson('/api/orders', $this->payload([$product], ['customer_phone' => '01722222222']))->status(),
        ];

        sort($statuses);
        $this->assertSame([201, 422], $statuses);
        $this->assertSame(1, Order::count());
    }

    public function test_the_expected_date_is_copied_onto_the_order_and_editing_the_product_later_changes_nothing(): void
    {
        $product = $this->preorder();
        $id = $this->postJson('/api/orders', $this->payload([$product]))->assertCreated()->json('data.id');

        $product->update(['preorder_expected_date' => '2027-02-01', 'preorder_note' => 'Delayed.']);

        $order = Order::find($id);
        $this->assertSame('2026-12-15', $order->preorder_expected_date->toDateString());
        $this->assertSame('Made to order.', $order->preorder_note);
        $this->assertSame('2026-12-15', $order->items->first()->preorder_expected_date->toDateString());
    }

    public function test_a_normal_order_is_exactly_as_before(): void
    {
        $product = $this->product(['stock_quantity' => 10, 'price' => 1000, 'sale_price' => 700]);

        $response = $this->postJson('/api/orders', $this->payload([$this->line($product, 2)]))->assertCreated();

        $this->assertSame('pending', $response->json('data.status'));
        $this->assertFalse($response->json('data.is_preorder'));
        $this->assertNull($response->json('data.preorder_expected_date'));
        $this->assertSame(1400, $response->json('data.subtotal'));
        $this->assertSame(1480, $response->json('data.total'));
        $this->assertSame(8, $product->fresh()->stock_quantity);
        $this->assertFalse((bool) Order::first()->items->first()->is_preorder);
    }

    // ---- the answers

    public function test_the_product_answers_carry_the_pre_order_fields_and_normal_products_carry_nulls(): void
    {
        $pre = $this->preorder(['preorder_limit' => 5]);
        $normal = $this->product(['stock_quantity' => 3]);

        $one = $this->getJson('/api/products/'.$pre->slug)->assertOk()->json('data');
        $this->assertTrue($one['is_preorder']);
        $this->assertSame('2026-12-15', $one['preorder_expected_date']);
        $this->assertSame('Made to order.', $one['preorder_note']);
        $this->assertSame(5, $one['preorder_remaining']);

        $other = $this->getJson('/api/products/'.$normal->slug)->assertOk()->json('data');
        $this->assertFalse($other['is_preorder']);
        $this->assertNull($other['preorder_expected_date']);
        $this->assertNull($other['preorder_note']);
        $this->assertNull($other['preorder_remaining']);
        $this->assertSame(3, $other['stock_quantity']);
        $this->assertSame(1000, $other['price']);
    }

    public function test_the_list_filters_pre_orders_and_remaining_follows_open_orders(): void
    {
        $pre = $this->preorder(['preorder_limit' => 4]);
        $this->product(['stock_quantity' => 3]);
        $this->postJson('/api/orders', $this->payload([$this->line($pre, 3)]))->assertCreated();

        $list = $this->getJson('/api/products?preorder=1')->assertOk();
        $this->assertCount(1, $list->json('data'));
        $this->assertSame(1, $list->json('data.0.preorder_remaining'));
        $this->assertCount(2, $this->getJson('/api/products')->json('data'));
    }

    public function test_an_option_with_its_own_stock_is_not_a_pre_order_while_the_product_is(): void
    {
        $pre = $this->preorder();
        ProductVariant::create(['product_id' => $pre->id, 'name' => 'Colour', 'value' => 'Blue', 'stock_quantity' => 4, 'sku' => $pre->sku.'-B']);
        ProductVariant::create(['product_id' => $pre->id, 'name' => 'Colour', 'value' => 'Green', 'stock_quantity' => 0, 'sku' => $pre->sku.'-G']);

        $variants = collect($this->getJson('/api/products/'.$pre->slug)->json('data.variants'))->keyBy('value');
        $this->assertFalse($variants['Blue']['is_preorder']);
        $this->assertTrue($variants['Green']['is_preorder']);
    }

    // ---- the owner's actions

    public function test_mark_ready_moves_the_order_on_notes_who_and_when_frees_its_units_and_touches_no_stock(): void
    {
        $this->admin();
        $pre = $this->preorder(['preorder_limit' => 3]);
        $this->postJson('/api/orders', $this->payload([$this->line($pre, 2)]))->assertCreated();
        $order = Order::first();
        $this->assertSame(1, Preorder::remaining($pre->fresh()));

        Livewire::test(EditOrder::class, ['record' => $order->getRouteKey()])->callAction('markPreorderReady');

        $this->assertSame('processing', $order->fresh()->status);
        $this->assertSame(3, Preorder::remaining($pre->fresh()), 'its units are free again');
        $this->assertSame(0, $pre->fresh()->stock_quantity, 'stock is not touched');
        $event = SystemEvent::where('type', 'preorder_ready')->first();
        $this->assertNotNull($event);
        $this->assertStringContainsString('Owner', $event->message);
        $this->assertStringContainsString('#'.$order->id, $event->message);
        Mail::assertNothingSent();
    }

    public function test_mark_ready_is_only_for_a_waiting_pre_order(): void
    {
        $this->admin();
        $normal = $this->product(['stock_quantity' => 3]);
        $this->postJson('/api/orders', $this->payload([$normal]))->assertCreated();

        Livewire::test(EditOrder::class, ['record' => Order::first()->getRouteKey()])->assertActionHidden('markPreorderReady');
    }

    public function test_the_bulk_action_marks_only_waiting_pre_orders_ready(): void
    {
        $this->admin();
        $pre = $this->preorder();
        $normal = $this->product(['stock_quantity' => 3]);
        $this->postJson('/api/orders', $this->payload([$pre], ['customer_phone' => '01711111111']))->assertCreated();
        $this->postJson('/api/orders', $this->payload([$normal], ['customer_phone' => '01722222222']))->assertCreated();

        Livewire::test(ListOrders::class)->callTableBulkAction('markPreordersReady', Order::all());

        $this->assertSame(['pending', 'processing'], Order::orderBy('id')->pluck('status')->sort()->values()->all());
    }

    public function test_cancel_frees_the_units_and_does_not_restock(): void
    {
        $this->admin();
        $pre = $this->preorder(['preorder_limit' => 2]);
        $this->postJson('/api/orders', $this->payload([$this->line($pre, 2)]))->assertCreated();
        $this->assertSame(0, Preorder::remaining($pre->fresh()));

        Livewire::test(EditOrder::class, ['record' => Order::first()->getRouteKey()])->callAction('cancelPreorder');

        $this->assertSame('cancelled', Order::first()->status);
        $this->assertSame(2, Preorder::remaining($pre->fresh()));
        $this->assertSame(0, $pre->fresh()->stock_quantity, 'it never took stock, so nothing is given back');
        $this->assertNotNull(SystemEvent::where('type', 'preorder_cancelled')->first());
    }

    public function test_contact_customer_offers_the_text_and_a_whatsapp_link_and_sends_nothing(): void
    {
        $this->admin();
        $pre = $this->preorder(['name' => 'Peacock tea set']);
        $this->postJson('/api/orders', $this->payload([$this->line($pre, 2)]))->assertCreated();
        $order = Order::first();

        $message = PreorderActions::message($order);
        $this->assertStringContainsString('your pre-order of 2 x Peacock tea set has arrived', $message);
        $this->assertStringContainsString('cash on delivery', $message);
        $this->assertStringContainsString('Fakrul Islam', $message);

        $link = PreorderActions::whatsappLink($order);
        $this->assertStringStartsWith('https://wa.me/8801710000000?text=', $link);
        $this->assertSame($message, rawurldecode(substr($link, strlen('https://wa.me/8801710000000?text='))));

        Livewire::test(EditOrder::class, ['record' => $order->getRouteKey()])->mountAction('contactPreorderCustomer')->assertSee('Open WhatsApp with this message');
        Mail::assertNothingSent();
    }

    public function test_the_orders_list_filters_pre_orders(): void
    {
        $this->admin();
        $pre = $this->preorder();
        $normal = $this->product(['stock_quantity' => 3]);
        $this->postJson('/api/orders', $this->payload([$pre], ['customer_phone' => '01711111111']))->assertCreated();
        $this->postJson('/api/orders', $this->payload([$normal], ['customer_phone' => '01722222222']))->assertCreated();
        [$preOrder, $normalOrder] = [Order::where('is_preorder', true)->first(), Order::where('is_preorder', false)->first()];

        Livewire::test(ListOrders::class)
            ->filterTable('is_preorder', true)->assertCanSeeTableRecords([$preOrder])->assertCanNotSeeTableRecords([$normalOrder])
            ->filterTable('is_preorder', false)->assertCanSeeTableRecords([$normalOrder])->assertCanNotSeeTableRecords([$preOrder]);
    }

    // ---- the product form

    public function test_the_form_refuses_pre_order_while_there_is_stock_and_takes_it_at_zero(): void
    {
        $this->admin();
        $product = $this->product(['stock_quantity' => 4]);

        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm(['is_preorder' => true, 'stock_quantity' => 4])->call('save')->assertHasFormErrors(['is_preorder']);

        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm(['is_preorder' => true, 'stock_quantity' => 0, 'preorder_expected_date' => '2026-12-15', 'preorder_limit' => 10, 'preorder_note' => 'Made to order.'])
            ->call('save')->assertHasNoFormErrors();

        $product->refresh();
        $this->assertTrue($product->is_preorder);
        $this->assertSame(10, $product->preorder_limit);
        $this->assertSame('2026-12-15', $product->preorder_expected_date->toDateString());
    }

    public function test_the_limit_must_be_at_least_one_and_the_note_is_short(): void
    {
        $this->admin();
        $product = $this->product();

        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm(['is_preorder' => true, 'preorder_limit' => 0])->call('save')->assertHasFormErrors(['preorder_limit']);
        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm(['is_preorder' => true, 'preorder_note' => str_repeat('a', 201)])->call('save')->assertHasFormErrors(['preorder_note']);
    }

    // ---- feeds and the email

    public function test_the_feeds_say_preorder_with_the_date_and_keep_a_pre_order_product_when_sold_out_products_are_left_out(): void
    {
        $site = SiteSetting::first();
        $site->feedToken();
        $site->update(['feeds_include_out_of_stock' => false]);
        $pre = $this->preorder(['sku' => 'PRE-1', 'summary' => 'A tea set.']);
        $this->product(['sku' => 'OUT-1', 'summary' => 'Sold out.']);
        $this->product(['sku' => 'IN-1', 'stock_quantity' => 3, 'summary' => 'In stock.']);

        $items = collect((new FeedBuilder($site->fresh()))->build()['items'])->keyBy('id');

        $this->assertTrue($items->has('PRE-1'));
        $this->assertFalse($items->has('OUT-1'), 'an ordinary sold-out product is still left out');
        $this->assertTrue($items['PRE-1']['preorder']);
        $this->assertSame('2026-12-15T00:00:00+06:00', $items['PRE-1']['availability_date']);
        $this->assertFalse($items['IN-1']['preorder']);

        $meta = $this->get('/feeds/meta.csv?token='.$site->fresh()->feed_token)->assertOk()->getContent();
        $this->assertStringContainsString('preorder', $meta);
        $google = $this->get('/feeds/google.xml?token='.$site->fresh()->feed_token)->assertOk()->getContent();
        $this->assertStringContainsString('<g:availability>preorder</g:availability>', $google);
        $this->assertStringContainsString('<g:availability_date>2026-12-15T00:00:00+06:00</g:availability_date>', $google);
        $this->assertStringContainsString('<g:availability>in_stock</g:availability>', $google);
        $this->assertSame(1, substr_count($google, 'PRE-1</g:id>'), 'one item for the product');
        $this->assertNotNull($pre);
    }

    public function test_the_confirmation_email_says_it_is_a_pre_order_with_the_expected_date_and_a_normal_one_does_not(): void
    {
        $pre = $this->preorder();
        $normal = $this->product(['stock_quantity' => 3]);
        $this->postJson('/api/orders', $this->payload([$pre], ['customer_phone' => '01711111111']))->assertCreated();
        $this->postJson('/api/orders', $this->payload([$normal], ['customer_phone' => '01722222222']))->assertCreated();

        $html = fn (Order $order): string => view('emails.blocks.details', ['order' => $order, 'phone' => ''])->render();

        $text = $html(Order::where('is_preorder', true)->first());
        $this->assertStringContainsString('This is a pre-order.', $text);
        $this->assertStringContainsString('expected around 15 December 2026', $text);
        $this->assertStringContainsString('not a promise', $text);
        $this->assertStringContainsString('cash on delivery', $text);
        $this->assertStringNotContainsString('This is a pre-order.', $html(Order::where('is_preorder', false)->first()));
        // The real mailable, as the customer gets it.
        $mail = new OrderConfirmationMail(Order::where('is_preorder', true)->first(), SiteSetting::first());
        $mail->assertSeeInHtml('This is a pre-order.');
        $mail->assertSeeInHtml('expected around 15 December 2026');
        (new OrderConfirmationMail(Order::where('is_preorder', false)->first(), SiteSetting::first()))->assertDontSeeInHtml('This is a pre-order.');
    }
}
