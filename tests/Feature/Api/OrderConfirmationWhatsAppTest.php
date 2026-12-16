<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Support\OrderConfirmationWhatsApp;
use App\Support\System\ShopAlerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The WhatsApp message the team sends to confirm a new order (nothing is sent by these tests: the message and the link are only built). */
class OrderConfirmationWhatsAppTest extends TestCase
{
    use RefreshDatabase;

    /** An order of two products, one with a variant and both with a picture: none of that may show in the message. */
    private function order(array $over = []): Order
    {
        $category = Category::create(['name' => 'Tea Sets', 'slug' => 'tea-sets']);
        $customer = Customer::create(['name' => 'Yeasin Arafath', 'phone' => '01712345678', 'password' => 'x']);
        $order = Order::create($over + [
            'customer_id' => $customer->id, 'status' => 'pending', 'subtotal' => 5020, 'delivery_fee' => 80, 'total' => 5100, 'payment_method' => 'cod',
            'ship_name' => 'Yeasin Arafath', 'ship_phone' => '01712345678',
        ]);

        foreach (['Glazed mug', 'Ceramic bowl'] as $i => $name) {
            $product = Product::create(['category_id' => $category->id, 'name' => $name, 'slug' => "p-{$i}", 'price' => 1000, 'stock_quantity' => 50, 'sku' => "W-{$i}", 'is_active' => true]);
            $product->images()->create(['url' => "products/{$i}.jpg", 'sort_order' => 0]);
            $order->items()->create([
                'product_id' => $product->id, 'product_name' => $name, 'quantity' => 2, 'price' => 1000,
                'variant_name' => $i === 1 ? 'Shape' : null, 'variant_value' => $i === 1 ? 'Square' : null,
            ]);
        }

        return $order->fresh();
    }

    public function test_the_message_reads_exactly_as_the_owners_template(): void
    {
        $order = $this->order();

        $expected = implode("\n", [
            '*Hello Yeasin Arafath, this is Anaiza Nest.*',
            '',
            "We have received your order #{$order->id} (৳5,100).",
            '',
            '*May we confirm this order for you?*',
            '',
            '*Note:* We kindly ask you to check the product with the delivery person present. Once it has been received, we will not be able to accept any complain.',
            '',
            'Thank you for your understanding, and for trusting us.',
        ]);

        $this->assertSame($expected, OrderConfirmationWhatsApp::message($order));

        // The link: the same number rule and shape as before, and the text comes back exactly.
        $link = OrderConfirmationWhatsApp::link($order);
        $this->assertStringStartsWith('https://wa.me/8801712345678?text=', $link);
        $this->assertSame($expected, rawurldecode(substr($link, strpos($link, '?text=') + 6)));
        $this->assertStringContainsString('%0A', $link);
        $this->assertStringContainsString('%E0%A7%B3', $link);
        $this->assertStringNotContainsString(' ', $link);

        // And it is what the new-order email's button opens.
        $this->assertSame($link, ShopAlerts::newOrderMail($order->load(['customer', 'items']))->links['Confirm with the customer on WhatsApp']);
    }

    public function test_the_products_are_not_listed(): void
    {
        $message = OrderConfirmationWhatsApp::message($this->order());

        foreach (['Photo:', '•', '×', 'http', ' more', 'Glazed mug', 'Ceramic bowl', 'Shape', 'Square', 'Sir', 'accept a complaint', 'accept any complaint'] as $gone) {
            $this->assertStringNotContainsString($gone, $message);
        }
        $this->assertStringContainsString('accept any complain.', $message);
    }

    public function test_a_name_with_formatting_characters_does_not_break_the_bold(): void
    {
        $message = OrderConfirmationWhatsApp::message($this->order(['ship_name' => '*Ali* _the_ ~great~ `one`']));

        $this->assertStringStartsWith("*Hello Ali the great one, this is Anaiza Nest.*\n", $message);
        // Exactly the three bold parts: two stars each.
        $this->assertSame(6, substr_count($message, '*'));
        $this->assertStringContainsString("\n*May we confirm this order for you?*\n", $message);
        $this->assertStringContainsString("\n*Note:* We kindly", $message);
    }

    public function test_a_gift_note_and_order_note_never_reach_the_message(): void
    {
        $message = OrderConfirmationWhatsApp::message($this->order(['is_gift' => true, 'gift_message' => 'Surprise! Happy birthday', 'gift_note' => 'Do not ring the bell']));

        $this->assertStringNotContainsString('Surprise', $message);
        $this->assertStringNotContainsString('bell', $message);
        $this->assertStringNotContainsStringIgnoringCase('gift', $message);
    }

    public function test_no_number_means_no_link(): void
    {
        $order = $this->order(['ship_phone' => null]);
        $order->customer->update(['phone' => '12']);

        $this->assertNull(OrderConfirmationWhatsApp::link($order->fresh()));
    }
}
