<?php

namespace Tests\Feature\Api;

use App\Filament\Pages\ManageMarketingSettings;
use App\Models\Category;
use App\Models\MarketingSetting;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Room for OpenAI Ads: an order keeps oppref, obref and the shop page it came from, and the admin keeps the OpenAI settings. Nothing is sent.
 */
class OpenAiFieldsTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'sk-openai-secret-token-ABCD1234';

    private const PAGE = 'https://anaizanest.com/checkout?utm_source=chatgpt&oppref=abc123';

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Http::fake();
    }

    private function order(array $extra = []): Order
    {
        static $n = 0;
        $n++;
        $category = Category::firstOrCreate(['slug' => 'tea-sets'], ['name' => 'Tea Sets']);
        $product = Product::create(['category_id' => $category->id, 'name' => "Product {$n}", 'slug' => "product-{$n}", 'price' => 1000, 'stock_quantity' => 10, 'sku' => "OAI-{$n}", 'is_active' => true]);

        $this->postJson('/api/orders', $extra + [
            'customer_name' => 'Test Buyer', 'customer_phone' => sprintf('017100%05d', $n), 'customer_address' => 'House 12, Road 5',
            'division' => 'Dhaka', 'district' => 'Dhaka', 'thana' => 'Banani', 'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated();

        return Order::query()->latest('id')->first();
    }

    public function test_with_marketing_consent_the_references_and_the_page_are_saved(): void
    {
        $order = $this->order(['marketing_consent' => true, 'oppref' => 'oppref-value-123', 'obref' => 'obref-value-456', 'source_url' => self::PAGE]);

        $this->assertSame('oppref-value-123', $order->oppref);
        $this->assertSame('obref-value-456', $order->obref);
        // The address is kept as it came, its query string (and the oppref in it) included.
        $this->assertSame(self::PAGE, $order->source_url);
    }

    public function test_without_marketing_consent_the_references_are_not_saved_but_the_page_is(): void
    {
        $order = $this->order(['marketing_consent' => false, 'oppref' => 'oppref-value-123', 'obref' => 'obref-value-456', 'source_url' => self::PAGE]);

        $this->assertNull($order->oppref);
        $this->assertNull($order->obref);
        // The page is kept, without the click id that was in its address.
        $this->assertSame('https://anaizanest.com/checkout?utm_source=chatgpt', $order->source_url);

        // The same when the field is not sent at all.
        $this->assertNull($this->order(['oppref' => 'oppref-value-123'])->oppref);
    }

    public function test_without_consent_the_click_ids_are_taken_out_of_the_page_address(): void
    {
        foreach ([
            'https://anaizanest.com/p/x?oppref=ABC&utm_source=a' => 'https://anaizanest.com/p/x?utm_source=a',
            'https://anaizanest.com/p/x?oppref=ABC' => 'https://anaizanest.com/p/x',
            // Every one of them, the others left in their order.
            'https://anaizanest.com/p/x?utm_source=a&obref=1&fbclid=2&utm_medium=b&gclid=3&ttclid=4&msclkid=5&page=2' => 'https://anaizanest.com/p/x?utm_source=a&utm_medium=b&page=2',
            // A name written another way is the same name; a #fragment stays.
            'https://anaizanest.com/p/x?OPPREF=ABC&opp%72ef=DEF#top' => 'https://anaizanest.com/p/x#top',
        ] as $sent => $kept) {
            $this->assertSame($kept, $this->order(['marketing_consent' => false, 'source_url' => $sent])->source_url, $sent);
        }

        // A box that was never ticked is no consent either.
        $this->assertSame('https://anaizanest.com/p/x', $this->order(['source_url' => 'https://anaizanest.com/p/x?oppref=ABC'])->source_url);
    }

    public function test_an_address_with_no_click_id_is_not_changed(): void
    {
        foreach ([
            'https://anaizanest.com/p/x',
            'https://anaizanest.com/p/x?utm_source=a&utm_campaign=Eid+Sale%202026',
            'https://anaizanest.com/p/x?',
            'https://anaizanest.com/p/x?a=1&&b=2#oppref=ABC',
            'https://anaizanest.com/p/oppref?note=oppref',
        ] as $url) {
            $this->assertSame($url, $this->order(['marketing_consent' => false, 'source_url' => $url])->source_url, $url);
        }
    }

    public function test_with_consent_the_page_address_is_kept_whole(): void
    {
        $url = 'https://anaizanest.com/p/x?oppref=ABC&fbclid=2&gclid=3&utm_source=a';

        $this->assertSame($url, $this->order(['marketing_consent' => true, 'source_url' => $url])->source_url);
    }

    public function test_an_order_without_any_of_them_works_as_before(): void
    {
        $order = $this->order(['marketing_consent' => true]);

        $this->assertNull($order->oppref);
        $this->assertNull($order->obref);
        $this->assertNull($order->source_url);
        $this->assertSame('cod', $order->payment_method);
        $this->assertSame(1000, $order->subtotal);
    }

    public function test_only_the_shops_own_address_is_kept_as_the_source(): void
    {
        foreach ([
            'https://evil.example.com/checkout',
            'http://anaizanest.com/checkout',
            'https://anaizanest.com.evil.example/checkout',
            'https://anaizanest.community/',
            'https://www.anaizanest.com/checkout',
            'javascript:alert(1)',
        ] as $url) {
            $this->assertNull($this->order(['source_url' => $url])->source_url, $url);
        }

        foreach (['https://anaizanest.com', 'https://anaizanest.com/', 'https://anaizanest.com?x=1'] as $url) {
            $this->assertSame($url, $this->order(['source_url' => $url])->source_url, $url);
        }
    }

    public function test_spaces_and_control_characters_are_removed_and_a_bad_value_never_stops_an_order(): void
    {
        $order = $this->order(['marketing_consent' => true, 'oppref' => "  opp\x00ref-1\r\n ", 'obref' => "\tob-2\x07 ", 'source_url' => " https://anaizanest.com/checkout\n"]);

        $this->assertSame('oppref-1', $order->oppref);
        $this->assertSame('ob-2', $order->obref);
        $this->assertSame('https://anaizanest.com/checkout', $order->source_url);

        // Too long, or not text at all: the order is placed, the value is left out.
        $order = $this->order([
            'marketing_consent' => true,
            'oppref' => str_repeat('a', 513),
            'obref' => ['not', 'text'],
            'source_url' => 'https://anaizanest.com/'.str_repeat('a', 2048),
        ]);
        $this->assertNull($order->oppref);
        $this->assertNull($order->obref);
        $this->assertNull($order->source_url);

        $this->assertSame(512, strlen((string) $this->order(['marketing_consent' => true, 'oppref' => str_repeat('a', 512)])->oppref));
    }

    public function test_nothing_is_sent_to_openai_while_it_is_switched_off(): void
    {
        MarketingSetting::query()->firstOrCreate([])->update(['openai_pixel_id' => 'px-1', 'openai_capi_access_token' => self::TOKEN, 'openai_capi_enabled' => false]);

        $this->order(['marketing_consent' => true, 'oppref' => 'oppref-value-123']);

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'openai'));
    }

    public function test_the_settings_start_off_in_test_mode_and_are_never_in_the_public_answer(): void
    {
        $settings = MarketingSetting::query()->firstOrCreate([]);

        $this->assertFalse($settings->fresh()->openai_capi_enabled);
        $this->assertTrue($settings->fresh()->openai_validate_only);

        $settings->update(['openai_pixel_id' => 'px-1', 'openai_capi_access_token' => self::TOKEN]);

        $body = $this->getJson('/api/marketing-settings')->assertOk()->getContent();
        $this->assertStringNotContainsString(self::TOKEN, $body);
        $this->assertStringNotContainsString('openai', $body);
        $this->assertArrayNotHasKey('openai_capi_access_token', $settings->fresh()->toArray());
    }

    public function test_the_admin_saves_the_token_encrypted_and_never_shows_it_again(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role_id' => null]));

        Livewire::test(ManageMarketingSettings::class)
            ->assertSee('OpenAI Ads')
            ->fillForm(['openai_pixel_id' => ' px-123 ', 'openai_capi_access_token' => self::TOKEN, 'openai_capi_enabled' => true, 'openai_validate_only' => false])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertFormSet(['openai_capi_access_token' => null])
            ->assertDontSee(self::TOKEN);

        $row = MarketingSetting::query()->first();
        $this->assertSame('px-123', $row->openai_pixel_id);
        $this->assertSame(self::TOKEN, $row->openai_capi_access_token);
        $this->assertTrue($row->openai_capi_enabled);
        $this->assertFalse($row->openai_validate_only);
        // Encrypted in the database.
        $stored = DB::table('marketing_settings')->value('openai_capi_access_token');
        $this->assertNotSame(self::TOKEN, $stored);
        $this->assertStringNotContainsString('sk-openai', $stored);

        // Opening the page again shows no token, and saving with the box blank keeps it.
        Livewire::test(ManageMarketingSettings::class)
            ->assertFormSet(['openai_capi_access_token' => null])
            ->assertDontSee(self::TOKEN)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(self::TOKEN, MarketingSetting::query()->first()->openai_capi_access_token);
    }
}
