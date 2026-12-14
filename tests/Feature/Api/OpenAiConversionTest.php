<?php

namespace Tests\Feature\Api;

use App\Filament\Support\ConversionActions;
use App\Jobs\SendMetaConversionEvent;
use App\Jobs\SendOpenAiConversionEvent;
use App\Jobs\SendTikTokConversionEvent;
use App\Models\Category;
use App\Models\ConversionAttempt;
use App\Models\CookieConsentSetting;
use App\Models\Customer;
use App\Models\MarketingSetting;
use App\Models\Order;
use App\Models\PaymentSetting;
use App\Models\Product;
use App\Models\SystemEvent;
use App\Support\ConversionApiHasher;
use App\Support\ConversionAttempts;
use App\Support\ConversionEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * The shop's own server reports the Purchase to OpenAI Ads as an order_created event. Everything is faked (Http::fake): nothing leaves the machine.
 */
class OpenAiConversionTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'sk-openai-secret-token-ABCD1234';

    private const OPPREF = 'oppref-AbC_123-unmodified';

    private const EXTERNAL = 'a3f5c0d4b1e2f60718293a4b5c6d7e8f9a0b1c2d3e4f5a6b7c8d9e0f1a2b3c4d';

    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        PaymentSetting::create(['bkash_number' => '01711111111']);
        Log::listen(function ($event): void {
            $this->logged[] = ['level' => $event->level, 'message' => $event->message, 'context' => $event->context];
        });
    }

    private function settings(array $overrides = []): MarketingSetting
    {
        $row = MarketingSetting::query()->firstOrCreate([]);
        $row->forceFill($overrides + [
            'meta_pixel_id' => '123456789012345', 'meta_capi_access_token' => 'EAAB-meta-token-ABCD1234',
            'tiktok_pixel_id' => 'TTPIXEL123', 'tiktok_events_api_access_token' => 'tiktok-token-WXYZ5678',
            'openai_pixel_id' => 'px-openai-1', 'openai_capi_access_token' => self::TOKEN, 'openai_capi_enabled' => true, 'openai_validate_only' => false,
        ])->save();

        return $row->fresh();
    }

    private function fake(int $openai = 200, mixed $body = ['ok' => true]): void
    {
        Http::fake([
            'bzr.openai.com/*' => Http::response($body, $openai),
            'graph.facebook.com/*' => Http::response(['events_received' => 1, 'fbtrace_id' => 'trace'], 200),
            'business-api.tiktok.com/*' => Http::response(['code' => 0, 'message' => 'OK', 'request_id' => 'req-1'], 200),
        ]);
    }

    /** OpenAI answers with these, one after the other (Http::fake keeps the first rule that matches, so a second fake() would not change anything). */
    private function fakeOpenAiSequence(array $answers): void
    {
        $sequence = Http::sequence();
        foreach ($answers as [$status, $body]) {
            $sequence->push($body, $status);
        }

        Http::fake([
            'bzr.openai.com/*' => $sequence,
            'graph.facebook.com/*' => Http::response(['events_received' => 1, 'fbtrace_id' => 'trace'], 200),
            'business-api.tiktok.com/*' => Http::response(['code' => 0, 'message' => 'OK', 'request_id' => 'req-1'], 200),
        ]);
    }

    private function order(array $overrides = []): Order
    {
        static $n = 0;
        $n++;
        $product = Product::first() ?? Product::create([
            'category_id' => Category::create(['name' => 'Tea Sets', 'slug' => 'tea-sets'])->id,
            'name' => 'Mug', 'slug' => 'mug', 'price' => 1850, 'stock_quantity' => 100, 'sku' => 'M-1', 'is_active' => true,
        ]);
        $customer = Customer::create(['name' => 'Nusrat Jahan', 'email' => "Nusrat{$n}@Example.test", 'phone' => '01712345678', 'password' => 'x']);

        $order = Order::create($overrides + [
            'customer_id' => $customer->id, 'status' => 'pending', 'subtotal' => 3700, 'delivery_fee' => 80, 'total' => 3780, 'payment_method' => 'cod',
            'ship_name' => 'Nusrat Jahan', 'ship_email' => "Nusrat{$n}@Example.test", 'ship_phone' => '01712345678', 'ship_district' => 'Dhaka', 'ship_division' => 'Dhaka',
            'marketing_consent' => true, 'client_ip' => '203.0.113.7', 'client_user_agent' => 'TestBrowser/1.0', 'external_id' => self::EXTERNAL,
            'oppref' => self::OPPREF, 'obref' => 'obref-XYZ-789', 'source_url' => 'https://anaizanest.com/p/mug?utm_source=chatgpt',
        ]);
        $order->items()->create(['product_id' => $product->id, 'product_name' => 'Mug', 'quantity' => 2, 'price' => 1850, 'sku' => 'M-1']);

        return $order->fresh();
    }

    private function afterResponse(): void
    {
        $this->app->terminate();
        (new \ReflectionProperty($this->app, 'terminatingCallbacks'))->setValue($this->app, []);
    }

    /** @return list<Request> */
    private function openAiRequests(): array
    {
        return Http::recorded(fn (Request $request) => str_contains($request->url(), 'bzr.openai.com'))->map(fn (array $pair) => $pair[0])->values()->all();
    }

    private function everythingWritten(): string
    {
        return json_encode([
            $this->logged,
            ConversionAttempt::query()->get()->toArray(),
            SystemEvent::query()->get()->toArray(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // ---- what is sent

    public function test_the_event_has_the_documented_shape(): void
    {
        $this->settings();
        $this->fake();
        $order = $this->order();

        ConversionEvents::sendAtPlacement($order, '203.0.113.7', 'TestBrowser/1.0');
        $this->afterResponse();

        $requests = $this->openAiRequests();
        $this->assertCount(1, $requests);
        $request = $requests[0];

        $this->assertSame('https://bzr.openai.com/v1/events?pid=px-openai-1', $request->url());
        $this->assertSame('Bearer '.self::TOKEN, $request->header('Authorization')[0]);

        $body = $request->data();
        $this->assertSame(['events', 'validate_only'], array_keys($body));
        $this->assertFalse($body['validate_only']);
        $this->assertCount(1, $body['events']);

        $event = $body['events'][0];
        $this->assertSame("order-{$order->id}", $event['id']);
        $this->assertSame('order_created', $event['type']);
        $this->assertSame($order->created_at->timestamp * 1000, $event['timestamp_ms']);
        $this->assertIsInt($event['timestamp_ms']);
        $this->assertSame('web', $event['action_source']);
        $this->assertSame('https://anaizanest.com/p/mug?utm_source=chatgpt', $event['source_url']);
        $this->assertSame(self::OPPREF, $event['oppref']);

        $this->assertSame([
            'emails_sha256' => [hash('sha256', strtolower("Nusrat{$order->id}@Example.test"))],
            'phone_numbers_sha256' => [hash('sha256', '8801712345678')],
            'external_ids_sha256' => [self::EXTERNAL],
            'obref' => 'obref-XYZ-789',
        ], $event['user']);

        // The items total without delivery (3,700), in the smaller unit, as whole numbers.
        $this->assertSame([
            'type' => 'contents',
            'amount' => 370000,
            'currency' => 'BDT',
            'contents' => [['id' => 'M-1', 'name' => 'Mug', 'quantity' => 2, 'amount' => 185000]],
        ], $event['data']);
        $this->assertIsInt($event['data']['amount']);
        $this->assertIsInt($event['data']['contents'][0]['amount']);

        // No address, browser or raw email goes to OpenAI.
        $this->assertStringNotContainsString('203.0.113.7', json_encode($body));
        $this->assertStringNotContainsString('TestBrowser', json_encode($body));
        $this->assertStringNotContainsString('example.test', strtolower(json_encode($body)));

        $this->assertSame('sent', ConversionAttempts::latest($order, 'openai')->status);
        // OpenAI has the sale: the order forgets the ad click, and the visitor's details.
        $order->refresh();
        $this->assertNull($order->oppref);
        $this->assertNull($order->obref);
        $this->assertNull($order->client_ip);
    }

    public function test_without_an_oppref_or_a_page_the_fields_are_left_out_and_the_confirmation_page_stands_in(): void
    {
        $this->settings();
        $this->fake();
        $order = $this->order(['oppref' => null, 'obref' => null, 'source_url' => null, 'external_id' => null]);

        ConversionEvents::sendAtPlacement($order, null, null);
        $this->afterResponse();

        $event = $this->openAiRequests()[0]->data()['events'][0];
        $this->assertArrayNotHasKey('oppref', $event);
        $this->assertArrayNotHasKey('obref', $event['user']);
        $this->assertArrayNotHasKey('external_ids_sha256', $event['user']);
        $this->assertSame('https://anaizanest.com/order-confirmation/', $event['source_url']);
    }

    public function test_a_phone_outside_8_to_15_digits_is_left_out_so_openai_does_not_refuse_the_event(): void
    {
        $this->settings();
        $this->fake();
        $order = $this->order(['ship_phone' => '12345']);

        ConversionEvents::sendAtPlacement($order, null, null);
        $this->afterResponse();

        // 12345 becomes 88012345 (8 digits): kept. Something longer than 15 digits is not.
        $this->assertArrayHasKey('phone_numbers_sha256', $this->openAiRequests()[0]->data()['events'][0]['user']);

        $this->assertNull(ConversionApiHasher::phoneForOpenAi('1234567890123456789'));
        $this->assertNull(ConversionApiHasher::phoneForOpenAi('abc'));
        $this->assertSame(hash('sha256', '8801712345678'), ConversionApiHasher::phoneForOpenAi('+880 1712-345678'));
    }

    // ---- when nothing is sent

    public function test_it_does_nothing_while_it_is_switched_off(): void
    {
        $this->settings(['openai_capi_enabled' => false]);
        $this->fake();
        $order = $this->order();

        ConversionEvents::sendAtPlacement($order, null, null);
        $this->afterResponse();
        (new SendOpenAiConversionEvent($order))->handle();

        $this->assertCount(0, $this->openAiRequests());
        $this->assertSame(0, ConversionAttempt::query()->where('platform', 'openai')->count());
        $this->assertSame([], array_filter($this->logged, fn (array $line) => str_contains($line['message'], 'OpenAI')));
        $this->assertArrayNotHasKey('openai', ConversionAttempts::platforms());
        $this->assertNull(ConversionAttempts::latest($order, 'openai'));
    }

    public function test_without_marketing_consent_in_opt_in_mode_nothing_goes_to_openai(): void
    {
        CookieConsentSetting::create(['enabled' => true, 'mode' => 'opt_in']);
        $this->settings();
        $this->fake();
        $order = $this->order(['marketing_consent' => false]);

        ConversionEvents::sendAtPlacement($order, null, null);
        $this->afterResponse();
        // Even when the job is started by hand (a retry, a resend), it refuses.
        (new SendOpenAiConversionEvent($order))->handle();

        $this->assertCount(0, $this->openAiRequests());
        $latest = ConversionAttempts::latest($order, 'openai');
        $this->assertSame('skipped', $latest->status);
        $this->assertStringContainsString('did not allow marketing', (string) $latest->error);
    }

    public function test_it_is_skipped_when_no_pixel_or_token_is_saved_or_the_sale_is_too_old(): void
    {
        $this->settings(['openai_pixel_id' => null]);
        $this->fake();
        $order = $this->order();

        (new SendOpenAiConversionEvent($order))->handle();
        $this->assertCount(0, $this->openAiRequests());
        $this->assertSame('skipped', ConversionAttempts::latest($order, 'openai')->status);

        $this->settings(['openai_pixel_id' => 'px-openai-1']);
        $second = $this->order();
        (new SendOpenAiConversionEvent($second, null, null, now()->subDays(8)->timestamp))->handle();
        $this->assertCount(0, $this->openAiRequests());
        $this->assertStringContainsString('older than 7 days', (string) ConversionAttempts::latest($second, 'openai')->error);
    }

    // ---- test mode

    public function test_in_test_mode_the_body_says_validate_only_and_the_try_is_not_a_sale(): void
    {
        $this->settings(['openai_validate_only' => true]);
        $this->fake();
        $order = $this->order();

        ConversionEvents::sendAtPlacement($order, null, null);
        $this->afterResponse();

        $this->assertTrue($this->openAiRequests()[0]->data()['validate_only']);
        $this->assertSame('validated', ConversionAttempts::latest($order, 'openai')->status);
        $this->assertSame('validated', ConversionAttempts::state($order, 'openai')['state']);
        $this->assertStringContainsString('not counted', ConversionAttempts::state($order, 'openai')['label']);
        // The ad click is kept (it was not a real send).
        $this->assertSame(self::OPPREF, $order->fresh()->oppref);

        // Later, with test mode off, the same order can be sent for real, and is.
        $this->assertTrue(ConversionAttempts::canResend($order->fresh()));
        $this->settings(['openai_validate_only' => false]);
        ConversionAttempt::query()->whereKey(ConversionAttempts::latest($order, 'openai')->id)->update(['created_at' => now()->subMinutes(5)]);
        $result = ConversionAttempts::resend($order->fresh());

        $this->assertTrue($result['ok'], $result['message']);
        $this->assertCount(2, $this->openAiRequests());
        $this->assertFalse($this->openAiRequests()[1]->data()['validate_only']);
        $this->assertSame('sent', ConversionAttempts::latest($order, 'openai')->status);
        $this->assertNull($order->fresh()->oppref);
    }

    // ---- never twice

    public function test_a_sale_openai_has_is_never_sent_again(): void
    {
        $this->settings();
        $this->fake();
        $order = $this->order();

        (new SendOpenAiConversionEvent($order))->handle();
        (new SendOpenAiConversionEvent($order->fresh()))->handle();
        (new SendOpenAiConversionEvent($order->fresh(), null, null, null, 'retry'))->handle();

        $this->assertCount(1, $this->openAiRequests());
        $this->assertSame(1, ConversionAttempt::query()->where('platform', 'openai')->where('status', 'sent')->count());
    }

    public function test_verifying_a_wallet_payment_twice_sends_one_openai_event(): void
    {
        $this->settings();
        $this->fake();
        $order = $this->order(['payment_method' => 'bkash', 'payment_status' => 'verified', 'conversion_sent_at' => null]);

        $this->assertTrue(ConversionEvents::sendOnVerification($order));
        $this->assertFalse(ConversionEvents::sendOnVerification($order->fresh()));
        $this->afterResponse();

        $this->assertCount(1, $this->openAiRequests());
        $this->assertSame(1, count(Http::recorded(fn (Request $request) => str_contains($request->url(), 'graph.facebook.com'))));
    }

    // ---- failures and retries

    public function test_a_server_error_is_tried_again_after_10_then_30_minutes_then_2_hours_and_then_given_up(): void
    {
        $this->settings();
        $this->fakeOpenAiSequence([[500, ['error' => ['message' => 'upstream trouble']]], [500, []], [500, []], [200, ['ok' => true]]]);
        $order = $this->order();

        (new SendOpenAiConversionEvent($order))->handle();

        $first = ConversionAttempts::latest($order, 'openai');
        $this->assertSame('failed', $first->status);
        $this->assertTrue($first->retryable);
        $this->assertSame(500, $first->http_status);
        $this->assertEqualsWithDelta(now()->addMinutes(10)->timestamp, $first->next_retry_at->timestamp, 5);
        $this->assertSame('retrying', ConversionAttempts::state($order, 'openai')['state']);

        foreach ([[11, 30], [31, 120]] as [$wait, $next]) {
            $this->travel($wait)->minutes();
            $summary = ConversionAttempts::retryDue();
            $this->assertSame(1, $summary['retried']);
            $latest = ConversionAttempts::latest($order, 'openai');
            $this->assertEqualsWithDelta(now()->addMinutes($next)->timestamp, $latest->next_retry_at->timestamp, 5);
        }

        // The third automatic try is the last: it succeeds here.
        $this->travel(121)->minutes();
        $this->assertSame(1, ConversionAttempts::retryDue()['retried']);

        $this->assertSame('sent', ConversionAttempts::latest($order, 'openai')->status);
        $this->assertCount(4, $this->openAiRequests());
        // Every try carries the same event id, so OpenAI keeps the first it gets.
        $ids = collect($this->openAiRequests())->map(fn (Request $request) => $request->data()['events'][0]['id'])->unique();
        $this->assertSame(["order-{$order->id}"], $ids->all());
    }

    public function test_a_refusal_is_not_repeated_and_reaches_system_health(): void
    {
        $this->settings();
        $this->fake(400, ['error' => ['message' => 'a list holds at most three values']]);
        $order = $this->order();

        (new SendOpenAiConversionEvent($order))->handle();

        $latest = ConversionAttempts::latest($order, 'openai');
        $this->assertSame('failed', $latest->status);
        $this->assertFalse($latest->retryable);
        $this->assertNull($latest->next_retry_at);
        $this->assertSame('failed', ConversionAttempts::state($order, 'openai')['state']);
        $this->assertSame(1, SystemEvent::query()->where('type', 'capi_failed')->where('message', 'like', 'OpenAI Purchase%')->count());
        $this->assertSame(0, ConversionAttempts::retryDue()['retried']);
    }

    public function test_no_answer_at_all_is_tried_again(): void
    {
        $this->settings();
        Http::fake(['bzr.openai.com/*' => fn () => throw new ConnectionException('timed out')]);
        $order = $this->order();

        (new SendOpenAiConversionEvent($order))->handle();

        $latest = ConversionAttempts::latest($order, 'openai');
        $this->assertSame('failed', $latest->status);
        $this->assertTrue($latest->retryable);
        $this->assertNotNull($latest->next_retry_at);
    }

    public function test_the_token_is_never_written_down_not_even_when_openai_repeats_it(): void
    {
        $this->settings();
        $this->fake(401, ['error' => ['message' => 'Invalid key '.self::TOKEN.' for this pixel']]);
        $order = $this->order();

        (new SendOpenAiConversionEvent($order))->handle();

        $this->assertNotEmpty($this->lines('OpenAI Purchase failed.'));
        $written = $this->everythingWritten();
        $this->assertStringNotContainsString(self::TOKEN, $written);
        $this->assertStringContainsString('[redacted]', (string) ConversionAttempts::latest($order, 'openai')->error);

        // A thrown error that contains it is cleaned too.
        Http::fake(['bzr.openai.com/*' => fn () => throw new ConnectionException('cannot reach, header was Bearer '.self::TOKEN)]);
        $second = $this->order();
        (new SendOpenAiConversionEvent($second))->handle();
        $this->assertStringNotContainsString(self::TOKEN, $this->everythingWritten());

        // The log lines carry the order, the event and the status, and no customer detail either.
        foreach ($this->lines('OpenAI Purchase failed.') as $line) {
            $this->assertSame(['order_id', 'event_id', 'status', 'error_type', 'attempt', 'will_retry'], array_keys($line['context']));
        }
    }

    private function lines(string $message): array
    {
        return array_values(array_filter($this->logged, fn (array $line) => $line['message'] === $message));
    }

    // ---- Meta is not touched, and the order keeps what OpenAI still needs

    public function test_meta_and_tiktok_are_sent_exactly_as_before_with_openai_on_or_off(): void
    {
        foreach ([true, false] as $on) {
            Http::preventStrayRequests();
            $this->settings(['openai_capi_enabled' => $on]);
            $this->fake();
            $order = $this->order();

            ConversionEvents::sendAtPlacement($order, '203.0.113.7', 'TestBrowser/1.0');
            $this->afterResponse();

            $meta = Http::recorded(fn (Request $request) => str_contains($request->url(), 'graph.facebook.com'))->map(fn (array $pair) => $pair[0]->data())->last();
            $this->assertSame("order-{$order->id}", $meta['data'][0]['event_id']);
            $this->assertSame(3700.0, (float) $meta['data'][0]['custom_data']['value']);
            $this->assertSame('203.0.113.7', $meta['data'][0]['user_data']['client_ip_address']);
            $this->assertSame('sent', ConversionAttempts::latest($order, 'meta')->status);
            $this->assertSame('sent', ConversionAttempts::latest($order, 'tiktok')->status);
            $this->assertSame($on, ConversionAttempts::latest($order, 'openai') !== null);
            // Everything is finished either way, so the visitor's details are forgotten, as they always were.
            $this->assertNull($order->fresh()->client_ip);
            $this->assertNull($order->fresh()->client_user_agent);
        }
    }

    public function test_the_visitor_details_are_kept_until_openai_has_been_tried_when_it_is_on(): void
    {
        $this->settings();
        $this->fake();
        $order = $this->order();

        (new SendMetaConversionEvent($order, '203.0.113.7', 'TestBrowser/1.0'))->handle();
        (new SendTikTokConversionEvent($order->fresh(), '203.0.113.7', 'TestBrowser/1.0'))->handle();

        // Meta and TikTok are done, OpenAI has not been tried: nothing is forgotten yet.
        $this->assertSame('203.0.113.7', $order->fresh()->client_ip);
        $this->assertSame(self::EXTERNAL, $order->fresh()->external_id);

        (new SendOpenAiConversionEvent($order->fresh()))->handle();

        $this->assertNull($order->fresh()->client_ip);
        $this->assertNull($order->fresh()->external_id);
        $this->assertNull($order->fresh()->oppref);
    }

    public function test_a_failed_openai_send_keeps_the_ad_click_for_the_next_try(): void
    {
        $this->settings();
        $this->fake(503);
        $order = $this->order();

        (new SendOpenAiConversionEvent($order))->handle();

        $this->assertSame(self::OPPREF, $order->fresh()->oppref);
        $this->assertSame('obref-XYZ-789', $order->fresh()->obref);
    }

    // ---- the admin

    public function test_the_order_page_says_where_the_openai_sale_stands(): void
    {
        $this->settings();
        $this->fakeOpenAiSequence([[200, ['ok' => true]], [400, ['error' => ['message' => 'refused']]]]);
        $order = $this->order();

        $this->assertStringNotContainsString('OpenAI', ConversionActions::summary($order)->toHtml());

        (new SendOpenAiConversionEvent($order))->handle();
        $this->assertStringContainsString('OpenAI Purchase: sent', ConversionActions::summary($order->fresh())->toHtml());

        $failed = $this->order();
        (new SendOpenAiConversionEvent($failed))->handle();
        $this->assertStringContainsString('OpenAI Purchase: failed', ConversionActions::summary($failed->fresh())->toHtml());
        $this->assertTrue(ConversionActions::needsAttention($failed->fresh()));
    }
}
