<?php

namespace App\Support\Dashboard\Sources;

use App\Support\Dashboard\DashboardRange;
use App\Support\Dhaka;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Google Search Console: what people searched, the pages they were shown, and whether a page is in Google. Only reads. */
final class SearchConsole
{
    private const SERVICE = 'Search Console';

    private const SITES = 'https://searchconsole.googleapis.com/webmasters/v3/sites';

    private const INSPECT = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';

    /** Google gives at most 5,000 search terms here; the dashboard keeps the few it shows. */
    private const ROWS = 5000;

    private const TERMS = 15;

    private const PAGES = 10;

    /** "Almost on page 1": shown at these places, at least so many times. */
    public const ALMOST = [8, 20];

    private const ALMOST_NEEDS = 10;

    /** Looking one page up can take Google some seconds. */
    private const INSPECT_TIMEOUT = 15;

    private const SITEMAP_PAGES = 1000;

    /** What the signed-in account may do with the property; without any right a SourceFailed. */
    public static function permission(string $token): string
    {
        $answer = self::understood(rescue(fn () => Outside::request()->withToken($token)->get(self::site()), fn (Throwable $error) => $error, report: false), [404 => self::noAccess()]);
        // Written "siteOwner" by the service and "SITE_OWNER" in its description.
        $level = str_replace(['site', '_'], '', strtolower((string) ($answer['permissionLevel'] ?? '')));

        if ($level === '' || str_contains($level, 'unverified')) {
            throw new SourceFailed(self::noAccess());
        }

        return $level;
    }

    /**
     * Google finishes a day some two or three days later, so a period ends on the last finished day: "7 days" are the newest seven it has, as in Search Console itself.
     * "before" is the same number of days just before; null when Google has none of them.
     *
     * @return array{first: ?string, last: ?string, now: ?array<string, float>, before: ?array<string, float>, terms: list<array<string, mixed>>, almost: list<array<string, mixed>>, pages: list<array<string, mixed>>}
     */
    public static function period(DashboardRange $range): array
    {
        $length = $range->length();
        $custom = $range->key === 'custom';
        $today = Dhaka::day();
        $token = SearchAccount::token();
        $url = self::site().'/searchAnalytics/query';
        $body = fn (string $from, string $to, string $by, int $rows): array => ['startDate' => $from, 'endDate' => $to, 'dimensions' => [$by], 'rowLimit' => $rows, 'dataState' => 'final'];

        $since = $custom ? DashboardRange::shift($range->from, -$length) : DashboardRange::shift($today, -2 * $length - 9);
        $days = collect(self::rows(rescue(fn () => Outside::request()->withToken($token)->post($url, $body($since, $range->to, 'date', 1000)), fn (Throwable $error) => $error, report: false)))->keyBy('key');

        // The newest day with a row is the newest finished one. Dates well in the past are finished, also when nothing was shown on the last of them.
        $newest = $days->keys()->max() ?? DashboardRange::shift($today, -3);
        $last = $custom && $range->to <= DashboardRange::shift($today, -7) ? $range->to : min($newest, $range->to);
        $first = $custom ? $range->from : DashboardRange::shift($last, 1 - $length);

        if ($first > $last) {
            return ['first' => null, 'last' => null, 'now' => null, 'before' => null, 'terms' => [], 'almost' => [], 'pages' => []];
        }

        $length = DashboardRange::daysBetween($first, $last);
        $sum = fn (string $from, string $to): array => self::together($days->filter(fn (array $row, string $day): bool => $day >= $from && $day <= $to)->values()->all());
        $before = $sum(DashboardRange::shift($first, -$length), DashboardRange::shift($first, -1));

        $lists = Http::pool(fn (Pool $pool): array => [
            Outside::request($pool->as('terms'))->withToken($token)->post($url, $body($first, $last, 'query', self::ROWS)),
            Outside::request($pool->as('pages'))->withToken($token)->post($url, $body($first, $last, 'page', 200)),
        ]);
        $terms = collect(self::rows($lists['terms'] ?? null));
        $pages = collect(self::rows($lists['pages'] ?? null))->groupBy(fn (array $row): string => PagePath::of($row['key']))->map(fn ($same, string $path): array => ['path' => $path] + self::together($same->all()));
        $order = [['clicks', 'desc'], ['shown', 'desc']];
        $named = fn (array $row): array => ['term' => mb_substr($row['key'], 0, 200)] + self::together([$row]);

        return [
            'first' => $first,
            'last' => $last,
            'now' => $sum($first, $last),
            'before' => $before['shown'] > 0 ? $before : null,
            'terms' => $terms->sortBy($order)->take(self::TERMS)->map($named)->values()->all(),
            'almost' => $terms->filter(fn (array $row): bool => $row['position'] >= self::ALMOST[0] && $row['position'] <= self::ALMOST[1] && $row['shown'] >= self::ALMOST_NEEDS)
                ->sortByDesc('shown')->take(10)->map($named)->values()->all(),
            'pages' => $pages->sortBy($order)->take(self::PAGES)->values()->all(),
        ];
    }

    /**
     * Whether Google has these pages. A page that could not be looked up has the reason instead.
     *
     * @param  list<string>  $addresses
     * @return array<string, array{verdict: string, state: string}|SourceFailed>
     */
    public static function inspect(array $addresses): array
    {
        $token = SearchAccount::token();
        $answers = Http::pool(fn (Pool $pool): array => array_map(
            fn (string $address) => Outside::request($pool->as($address))->timeout(self::INSPECT_TIMEOUT)->withToken($token)->post(self::INSPECT, ['inspectionUrl' => $address, 'siteUrl' => self::property()]),
            $addresses,
        ));

        $found = [];

        foreach ($addresses as $address) {
            try {
                $result = self::understood($answers[$address] ?? null)['inspectionResult']['indexStatusResult'] ?? null;
                $found[$address] = is_string($result['verdict'] ?? null)
                    ? ['verdict' => $result['verdict'], 'state' => mb_substr((string) ($result['coverageState'] ?? ''), 0, 120)]
                    : new SourceFailed(self::SERVICE.' sent an answer that could not be read');
            } catch (SourceFailed $why) {
                $found[$address] = $why;
            }
        }

        return $found;
    }

    /**
     * The pages the shop itself asks Google to list: the addresses in its live sitemap, as they are written there.
     *
     * @return list<string>
     */
    public static function sitemap(): array
    {
        $response = rescue(fn () => Outside::request()->accept('application/xml')->get(self::siteUrl().'/sitemap.xml'), fn (Throwable $error) => $error, report: false);

        if (! $response instanceof Response) {
            throw Outside::unreachable('The shop\'s sitemap', $response instanceof Throwable ? $response : null);
        }

        // Only the addresses are wanted, so the file is searched and never run through an XML reader.
        preg_match_all('#<loc>\s*([^<\s]+)\s*</loc>#', $response->successful() ? $response->body() : '', $found);
        $addresses = array_filter(array_map(fn (string $text): string => html_entity_decode($text, ENT_QUOTES | ENT_XML1), $found[1]), fn (string $address): bool => str_starts_with($address.'/', self::siteUrl().'/'));

        if ($addresses === []) {
            throw new SourceFailed("The shop's sitemap could not be read ({$response->status()})");
        }

        return array_slice(array_values(array_unique($addresses)), 0, self::SITEMAP_PAGES);
    }

    /** The shop's own address, without a last slash. */
    public static function siteUrl(): string
    {
        $property = trim((string) config('dashboard.search_property'));

        return rtrim(preg_match('#^https?://#', $property) === 1 ? $property : (string) config('app.frontend_url'), '/');
    }

    /** As Search Console writes it: an address property ends in a slash. */
    public static function property(): string
    {
        $property = trim((string) config('dashboard.search_property'));

        if (preg_match('#^(https?://[^\s]+|sc-domain:[^\s/]+)$#', $property) !== 1) {
            throw new SourceFailed('The Search Console property is not right', 'GSC_SITE_URL is the property as Search Console shows it, for example https://example.com/ with the last slash.');
        }

        return str_starts_with($property, 'http') ? rtrim($property, '/').'/' : $property;
    }

    /**
     * Several rows as one: the click rate and the place weigh by how often each was shown.
     *
     * @param  array<array<string, mixed>>  $rows
     * @return array{clicks: float, shown: float, rate: ?float, position: ?float}
     */
    private static function together(array $rows): array
    {
        $rows = collect($rows);
        $clicks = (float) $rows->sum('clicks');
        $shown = (float) $rows->sum('shown');

        return [
            'clicks' => $clicks,
            'shown' => $shown,
            'rate' => $shown > 0 ? $clicks / $shown * 100 : null,
            'position' => $shown > 0 ? $rows->sum(fn (array $row): float => $row['position'] * $row['shown']) / $shown : null,
        ];
    }

    /** @return list<array{key: string, clicks: float, shown: float, position: float}> */
    private static function rows(mixed $response): array
    {
        $rows = [];

        // No "rows" at all is Google's way of saying there are none.
        foreach (self::understood($response)['rows'] ?? [] as $row) {
            if (! is_string($row['keys'][0] ?? null) || ! is_numeric($row['clicks'] ?? null) || ! is_numeric($row['impressions'] ?? null) || ! is_numeric($row['position'] ?? null)) {
                throw new SourceFailed(self::SERVICE.' sent an answer that could not be read');
            }

            $rows[] = ['key' => $row['keys'][0], 'clicks' => (float) $row['clicks'], 'shown' => (float) $row['impressions'], 'position' => (float) $row['position']];
        }

        return $rows;
    }

    private static function site(): string
    {
        return self::SITES.'/'.rawurlencode(self::property());
    }

    /**
     * @param  array<int, string>  $reasons
     * @return array<mixed>
     */
    private static function understood(mixed $response, array $reasons = []): array
    {
        if ($response instanceof Response && $response->status() === 401) {
            SearchAccount::forget();
        }

        return Outside::answer(self::SERVICE, $response, $reasons + [403 => self::noAccess()]);
    }

    private static function noAccess(): string
    {
        return 'This Google account cannot read '.self::property().' in Search Console';
    }
}
