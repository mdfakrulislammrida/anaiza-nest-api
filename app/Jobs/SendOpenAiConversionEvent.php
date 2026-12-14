<?php

namespace App\Jobs;

use App\Models\MarketingSetting;
use App\Models\Order;
use App\Support\ConversionApiHasher;
use App\Support\ConversionAttempts;
use App\Support\ConversionEvents;
use App\Support\MatchData;
use App\Support\OpenAiAttribution;
use App\Support\Redact;
use App\Support\System\SystemEvents;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sends a server-side "order_created" event to OpenAI's Conversions API, so a sale is still counted when the OpenAI pixel is blocked. It shares its
 * event id (order-<number>) with the pixel's own event (the pixel runs in the GTM container), and OpenAI keeps the first one it receives.
 *
 * Built like SendMetaConversionEvent: it runs right after the response that caused it (there is no queue worker on the host), with short HTTP timeouts,
 * never throws, writes every try to conversion_attempts (platform "openai"), and a failure that could work next time is repeated by `conversions:retry`
 * (10 minutes, 30 minutes, 2 hours, within 24 hours). It does nothing at all while "Send Purchase to OpenAI" is off in Marketing Settings.
 *
 * In test mode (Marketing Settings > "Test mode (validate only)", on by default) the body says validate_only and OpenAI only checks the event: the try
 * is written down as "validated", never as "sent", so the same order can still be sent for real later.
 *
 * Fields, from OpenAI's documentation (developers.openai.com/ads/conversions-api): POST https://bzr.openai.com/v1/events?pid=<pixel id>, Bearer token,
 * { events: [...], validate_only }. The user's hashed email, phone and external id are lists of SHA-256 strings; obref and oppref go as they came.
 * The access token is never written to a log, an error message or the attempts table. Log lines carry only the order, the event id and the status:
 *   OpenAI Purchase sent. / validated. / failed. / skipped, ... .
 */
class SendOpenAiConversionEvent
{
    use Dispatchable, InteractsWithQueue, SerializesModels;

    public const CONNECT_TIMEOUT = 3;

    public const TIMEOUT = 8;

    /** OpenAI takes an event no older than this many days. */
    public const MAX_AGE_DAYS = 7;

    public function __construct(
        public Order $order,
        // Not used (OpenAI is not sent the visitor's address): kept so every platform's job is built the same way.
        public ?string $clientIp = null,
        public ?string $clientUserAgent = null,
        // A unix time to report the sale at. Null means when the order was placed.
        public ?int $eventTime = null,
        // auto (the first try), retry (the scheduled task) or manual (Send again on the order page).
        public string $trigger = 'auto',
    ) {}

    public function handle(): void
    {
        $settings = MarketingSetting::query()->first();

        // Off means off: nothing is sent, written down or logged.
        if ($settings === null || ! $settings->openai_capi_enabled) {
            return;
        }

        $eventId = "order-{$this->order->id}";
        $context = ['order_id' => $this->order->id, 'event_id' => $eventId];
        $eventTime = $this->eventTime ?? ConversionEvents::eventTime($this->order);

        // A sale OpenAI has counted is never sent again.
        if (ConversionAttempts::latest($this->order, 'openai')?->status === 'sent') {
            Log::info('OpenAI Purchase skipped, already sent.', $context);

            return;
        }

        if (! $settings->openai_pixel_id || ! $settings->openai_capi_access_token) {
            Log::info('OpenAI Purchase skipped, not set up.', $context);
            ConversionAttempts::record($this->order, 'openai', $this->trigger, 'skipped', null, 'no pixel id or access token in Marketing Settings', false, $eventTime);
            ConversionEvents::settle($this->order);

            return;
        }

        // The same rule as Meta: a visitor who may not be reported to ad platforms is never sent.
        if (! ConversionEvents::allowed((bool) $this->order->marketing_consent)) {
            Log::info('OpenAI Purchase skipped, no marketing consent.', $context);
            ConversionAttempts::record($this->order, 'openai', $this->trigger, 'skipped', null, 'the visitor did not allow marketing cookies', false, $eventTime);
            ConversionEvents::settle($this->order);

            return;
        }

        if ($eventTime < now()->subDays(self::MAX_AGE_DAYS)->timestamp) {
            Log::info('OpenAI Purchase skipped, too old.', $context);
            ConversionAttempts::record($this->order, 'openai', $this->trigger, 'skipped', null, 'older than 7 days: OpenAI does not take it', false, $eventTime);
            ConversionEvents::settle($this->order);

            return;
        }

        $validateOnly = (bool) $settings->openai_validate_only;
        $token = (string) $settings->openai_capi_access_token;

        try {
            $response = Http::withToken($token)->acceptJson()->asJson()->connectTimeout(self::CONNECT_TIMEOUT)->timeout(self::TIMEOUT)
                ->post(self::endpoint().'?pid='.rawurlencode((string) $settings->openai_pixel_id), $this->payload($eventId, $eventTime, $validateOnly));

            if ($response->successful()) {
                if ($validateOnly) {
                    Log::info('OpenAI Purchase validated.', $context + ['status' => $response->status()]);
                    ConversionAttempts::record($this->order, 'openai', $this->trigger, 'validated', $response->status(), null, false, $eventTime);
                } else {
                    Log::info('OpenAI Purchase sent.', $context + ['status' => $response->status()]);
                    ConversionAttempts::record($this->order, 'openai', $this->trigger, 'sent', $response->status(), null, false, $eventTime);
                    $this->forgetAdClick();
                }
            } else {
                $body = $response->json() ?? [];
                $raw = trim(mb_substr((string) $response->body(), 0, 200));
                $message = (string) ($body['error']['message'] ?? $body['message'] ?? ($raw !== '' ? $raw : 'OpenAI replied without accepting the event.'));
                $this->failed($context, $eventTime, $response->status(), "HTTP {$response->status()}. ".Redact::secrets($message, [$token]), ConversionAttempts::retryable($response->status()), 'http');
            }
        } catch (\Throwable $e) {
            $this->failed($context, $eventTime, null, 'no answer. '.Redact::secrets($e->getMessage(), [$token]), true, $e::class);
        }

        ConversionEvents::settle($this->order);
    }

    public static function endpoint(): string
    {
        return (string) (config('services.openai_ads.endpoint') ?: 'https://bzr.openai.com/v1/events');
    }

    /**
     * The request body. Amounts are in the currency's smaller unit (taka x 100), the same value Meta gets: the items total after any discount, without delivery.
     *
     * @return array<string, mixed>
     */
    private function payload(string $eventId, int $eventTime, bool $validateOnly): array
    {
        $this->order->loadMissing(['customer', 'items']);
        $customer = (object) $this->order->recipient();

        $user = array_filter([
            'emails_sha256' => ($email = ConversionApiHasher::email($customer->email)) ? [$email] : null,
            'phone_numbers_sha256' => ($phone = ConversionApiHasher::phoneForOpenAi($customer->phone)) ? [$phone] : null,
            // The visitor's id as the browser hashed it, passed on as it arrived (never hashed again).
            'external_ids_sha256' => ($externalId = MatchData::externalId($this->order->external_id)) ? [$externalId] : null,
            'obref' => OpenAiAttribution::obref($this->order->obref),
        ]);

        $event = array_filter([
            'id' => $eventId,
            'type' => 'order_created',
            'timestamp_ms' => $eventTime * 1000,
            'action_source' => 'web',
            'source_url' => OpenAiAttribution::sourceUrl($this->order->source_url) ?? OpenAiAttribution::SHOP.'/order-confirmation/',
            // Passed on exactly as it came; the field is left out when there is none.
            'oppref' => OpenAiAttribution::oppref($this->order->oppref),
            'user' => $user === [] ? null : $user,
            'data' => [
                'type' => 'contents',
                'amount' => (int) round(ConversionEvents::purchaseValue($this->order) * 100),
                'currency' => 'BDT',
                'contents' => $this->order->items->map(fn ($item) => [
                    // The ids the catalog feed uses (the SKU, else the product id).
                    'id' => $item->sku ?: (string) $item->product_id,
                    'name' => $item->product_name,
                    'quantity' => (int) $item->quantity,
                    'amount' => (int) round(((float) $item->price) * 100),
                ])->values()->all(),
            ],
        ], fn ($part) => $part !== null);

        return ['events' => [$event], 'validate_only' => $validateOnly];
    }

    /** The ad click is only needed to send the sale: once OpenAI has it, the order forgets it. */
    private function forgetAdClick(): void
    {
        $blank = ['oppref' => null, 'obref' => null];

        Order::query()->whereKey($this->order->id)->update($blank);
        $this->order->forceFill($blank)->syncOriginal();
    }

    /**
     * One failed try: written down, logged (the order, the event, the status and the kind of failure, never a token), and when nothing will try again by
     * itself, put in Settings > System health.
     *
     * @param  array<string, mixed>  $context
     */
    private function failed(array $context, int $eventTime, ?int $status, string $error, bool $retryable, string $errorType): void
    {
        $attempt = ConversionAttempts::record($this->order, 'openai', $this->trigger, 'failed', $status, $error, $retryable, $eventTime);
        $again = $attempt?->next_retry_at !== null;

        Log::error('OpenAI Purchase failed.', $context + ['status' => $status, 'error_type' => $errorType, 'attempt' => $attempt?->attempt, 'will_retry' => $again]);

        if (! $again) {
            SystemEvents::record('capi_failed', "OpenAI Purchase for order #{$this->order->id}: {$error}");
        }
    }
}
