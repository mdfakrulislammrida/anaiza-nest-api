<?php

namespace Tests\Support;

use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Google and Clarity as they answer, for the dashboard tests: a throwaway key file, and answers in their own shapes. */
trait FakeSources
{
    protected const CLARITY_TOKEN = 'clarity-secret-token';

    protected const GOOGLE_TOKEN = 'google-access-token';

    private static ?string $privateKey = null;

    private ?string $keyFile = null;

    protected static function privateKey(): string
    {
        if (self::$privateKey === null) {
            openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $pem);
            self::$privateKey = $pem;
        }

        return self::$privateKey;
    }

    protected function connectGoogle(): void
    {
        $this->keyFile ??= (string) tempnam(sys_get_temp_dir(), 'key');
        file_put_contents($this->keyFile, json_encode([
            'type' => 'service_account', 'client_email' => 'reader@example.test', 'private_key' => self::privateKey(), 'private_key_id' => 'key-1', 'token_uri' => 'https://elsewhere.test/token',
        ]));
        chmod($this->keyFile, 0600);
        config(['dashboard.google_key_file' => $this->keyFile, 'dashboard.ga4_property' => '123456']);
    }

    protected function connectClarity(): void
    {
        config(['dashboard.clarity_token' => self::CLARITY_TOKEN]);
    }

    protected function removeKeyFile(): void
    {
        if ($this->keyFile !== null && is_file($this->keyFile)) {
            unlink($this->keyFile);
        }
    }

    /** @param  array<string, mixed>  $instead  'token', 'reports', 'live' or 'clarity' => another answer (or a closure) */
    protected function fakeSources(array $instead = []): void
    {
        $answer = fn (string $name, Closure $usual): Closure => fn (Request $request) => match (true) {
            ! array_key_exists($name, $instead) => $usual($request),
            $instead[$name] instanceof Closure => $instead[$name]($request),
            default => $instead[$name],
        };

        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/token' => $answer('token', fn () => Http::response(['access_token' => self::GOOGLE_TOKEN, 'expires_in' => 3599, 'token_type' => 'Bearer'])),
            'analyticsdata.googleapis.com/v1beta/properties/*:batchRunReports' => $answer('reports', fn (Request $request) => Http::response(self::reports($request))),
            'analyticsdata.googleapis.com/v1beta/properties/*:runRealtimeReport' => $answer('live', fn (Request $request) => Http::response(self::realtime($request))),
            'www.clarity.ms/*' => $answer('clarity', fn (Request $request) => Http::response(self::clarity(str_contains($request->url(), 'dimension1=URL')))),
        ]);
    }

    /**
     * @param  list<string>  $dimensions
     * @param  list<string>  $metrics
     * @param  list<array{0: list<string>, 1: list<string|int|float>}>  $rows
     * @return array<string, mixed>
     */
    protected static function report(array $dimensions, array $metrics, array $rows): array
    {
        $values = fn (array $list): array => array_map(fn ($value): array => ['value' => (string) $value], $list);

        return [
            'dimensionHeaders' => array_map(fn (string $name): array => ['name' => $name], $dimensions),
            'metricHeaders' => array_map(fn (string $name): array => ['name' => $name, 'type' => 'TYPE_INTEGER'], $metrics),
            'rows' => array_map(fn (array $row): array => array_filter(['dimensionValues' => $values($row[0]), 'metricValues' => $values($row[1])]), $rows),
            'rowCount' => count($rows),
            'metadata' => ['currencyCode' => 'BDT', 'timeZone' => 'Asia/Dhaka'],
        ];
    }

    /** @return array<string, mixed> */
    protected static function reports(Request $request): array
    {
        $names = array_column($request->data()['requests'][0]['dateRanges'], 'name');
        // With one period Google leaves the "dateRange" column out.
        $by = fn (array $dimensions): array => count($names) > 1 ? [...$dimensions, 'dateRange'] : $dimensions;
        $dated = function (array $dimension, array $figures) use ($names): array {
            $rows = [];
            foreach ($names as $name) {
                if (isset($figures[$name])) {
                    $rows[] = [count($names) > 1 ? [...$dimension, $name] : $dimension, $figures[$name]];
                }
            }

            return $rows;
        };

        return ['kind' => 'analyticsData#batchRunReports', 'reports' => [
            self::report($by([]), ['activeUsers', 'newUsers', 'sessions', 'engagedSessions', 'screenPageViews', 'averageSessionDuration'], $dated([], [
                'now' => [1800, 1500, 2400, 1200, 9000, 134.4], 'part' => [1680, 1400, 2200, 1100, 8000, 130], 'before' => [1500, 1400, 2750, 1100, 8000, 130],
            ])),
            self::report($by(['sessionDefaultChannelGroup']), ['sessions', 'engagedSessions'], [
                ...$dated(['Paid Social'], ['now' => [1300, 520], 'part' => [1200, 500], 'before' => [1000, 400]]),
                ...$dated(['Organic Search'], ['now' => [820, 600], 'part' => [820, 600], 'before' => [1000, 700]]),
                ...$dated(['Email <b>x</b>'], ['now' => [280, 80], 'before' => [100, 40]]),
            ]),
            self::report(['eventName'], ['activeUsers'], [[['view_item'], [900]], [['add_to_cart'], [300]], [['begin_checkout'], [120]]]),
            self::report(['deviceCategory'], ['sessions'], [[['mobile'], [1920]], [['desktop'], [480]]]),
            self::report(['landingPage'], ['sessions', 'engagedSessions', 'averageSessionDuration'], [
                [['/'], [600, 300, 100]], [['/product/lotus-set/'], [500, 300, 60]], [['/product/lotus-set'], [300, 100, 220]], [['(not set)'], [20, 0, 0]],
            ]),
        ]];
    }

    /** @return array<string, mixed> */
    protected static function realtime(Request $request): array
    {
        $dimension = $request->data()['dimensions'][0]['name'] ?? null;

        return match ($dimension) {
            null => self::report([], ['activeUsers', 'screenPageViews'], [[[], [42, 186]]]),
            'minutesAgo' => self::report(['minutesAgo'], ['activeUsers'], [[['00'], [6]], [['03'], [12]]]),
            'unifiedScreenName' => self::report(['unifiedScreenName'], ['activeUsers'], [[['Lotus <b>set</b> | Anaiza Nest'], [11]], [['(not set)'], [3]]]),
            'deviceCategory' => self::report(['deviceCategory'], ['activeUsers'], [[['mobile'], [34]], [['desktop'], [8]]]),
            'city' => self::report(['city'], ['activeUsers'], [[['Dhaka'], [28]], [['(not set)'], [2]]]),
        };
    }

    /**
     * Numbers as text and capitals as in Microsoft's own example.
     *
     * @return list<array<string, mixed>>
     */
    protected static function clarity(bool $byPage): array
    {
        $metric = fn (string $name, array $lines): array => ['metricName' => $name, 'information' => $lines];
        $signal = fn (string $name, array $share): array => $metric($name, array_map(fn (array $line): array => array_filter([
            'sessionsCount' => (string) $line[1], 'sessionsWithMetricPercentage' => $line[2], 'sessionsWithoutMetricPercentage' => 100 - $line[2], 'pagesViews' => '9', 'subTotal' => '3', 'Url' => $line[0],
        ], fn ($value) => $value !== null), $share));

        if (! $byPage) {
            return [
                $metric('DeadClickCount', []),
                $signal('RageClickCount', [[null, 400, 2.5]]),
                $signal('DeadClickCount', [[null, 400, 4.25]]),
                $signal('QuickbackClick', [[null, 400, 6]]),
                $metric('ScrollDepth', [['averageScrollDepth' => 54.4]]),
                $metric('EngagementTime', [['totalTime' => '180', 'activeTime' => '74']]),
                $metric('Traffic', [['totalSessionCount' => '400', 'totalBotSessionCount' => '15', 'distantUserCount' => '350', 'PagesPerSessionPercentage' => 2.5]]),
            ];
        }

        $home = 'https://anaizanest.com/';
        $checkout = 'https://anaizanest.com/checkout/';
        $tagged = 'https://anaizanest.com/checkout/?utm_source=facebook&phone=01711111111';

        return [
            $signal('RageClickCount', [[$home, 300, 1], [$checkout, 60, 10], [$tagged, 40, 5]]),
            $metric('ScrollDepth', [['averageScrollDepth' => 48, 'Url' => $home], ['averageScrollDepth' => 80, 'Url' => $checkout], ['averageScrollDepth' => 30, 'Url' => $tagged]]),
            $metric('Traffic', [['totalSessionCount' => '300', 'Url' => $home], ['totalSessionCount' => '60', 'Url' => $checkout], ['totalSessionCount' => '40', 'Url' => $tagged]]),
        ];
    }
}
