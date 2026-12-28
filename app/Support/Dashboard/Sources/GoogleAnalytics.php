<?php

namespace App\Support\Dashboard\Sources;

use App\Support\Dashboard\DashboardRange;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Google Analytics 4: one batch of five small reports for a period, and the last 30 minutes. It only reads. Visits come from here; orders and revenue never do (a
 * bKash, Nagad or Rocket order sends Google no purchase), they are counted from the shop's own orders.
 */
final class GoogleAnalytics
{
    private const SERVICE = 'Google Analytics';

    private const URL = 'https://analyticsdata.googleapis.com/v1beta/properties/';

    /** The order the figures are asked for, and read back, in. */
    private const TOTALS = ['users' => 'activeUsers', 'new' => 'newUsers', 'sessions' => 'sessions', 'engaged' => 'engagedSessions', 'views' => 'screenPageViews', 'time' => 'averageSessionDuration'];

    public const FUNNEL = ['view_item', 'add_to_cart', 'begin_checkout'];

    private const LANDING_PAGES = 10;

    public static function configured(): bool
    {
        return GoogleAccount::configured() && filled(config('dashboard.ga4_property'));
    }

    /**
     * What a period looked like. "now" is the whole period, "before" the same length just before it. When the period ends today, Google is still some hours
     * behind, so "part" (the period up to yesterday) is what "before" is matched with, day for day; for today alone there is nothing fair to compare.
     *
     * @return array{zone: ?string, totals: array<string, array<string, float>>, channels: array<string, array<string, array<string, float>>>, funnel: array<string, int>, devices: array<string, int>, landing: list<array{path: string, sessions: int, engaged: int, time: float}>}
     */
    public static function period(DashboardRange $range): array
    {
        $dates = self::dates($range);
        $now = [$dates[0]];
        $report = fn (array $dimensions, array $metrics, array $dates, array $more = []): array => [
            'dimensions' => self::names($dimensions), 'metrics' => self::names($metrics), 'dateRanges' => $dates,
        ] + $more;

        $answer = self::ask(':batchRunReports', ['requests' => [
            $report([], array_values(self::TOTALS), $dates),
            $report(['sessionDefaultChannelGroup'], ['sessions', 'engagedSessions'], $dates, ['limit' => 100]),
            $report(['eventName'], ['activeUsers'], $now, ['dimensionFilter' => ['filter' => ['fieldName' => 'eventName', 'inListFilter' => ['values' => self::FUNNEL]]]]),
            $report(['deviceCategory'], ['sessions'], $now),
            $report(['landingPage'], ['sessions', 'engagedSessions', 'averageSessionDuration'], $now, ['orderBys' => [['metric' => ['metricName' => 'sessions'], 'desc' => true]], 'limit' => 60]),
        ]]);

        $reports = $answer['reports'] ?? null;

        if (! is_array($reports) || count($reports) !== 5) {
            throw new SourceFailed(self::SERVICE.' sent an answer that could not be read');
        }

        [$totals, $channels, $funnel, $devices, $landing] = array_map(self::rows(...), array_values($reports));

        $data = ['zone' => $reports[0]['metadata']['timeZone'] ?? null, 'totals' => [], 'channels' => [], 'funnel' => array_fill_keys(self::FUNNEL, 0), 'devices' => [], 'landing' => self::landing($landing)];

        // A period without a visit has no row at all: that is a 0, not a gap.
        foreach ($dates as $date) {
            $data['totals'][$date['name']] = array_map(fn (): float => 0.0, self::TOTALS);
        }
        foreach ($totals as $row) {
            $data['totals'][$row['dateRange'] ?? 'now'] = array_map(fn (string $metric): float => (float) ($row[$metric] ?? 0), self::TOTALS);
        }
        foreach ($channels as $row) {
            $data['channels'][(string) $row['sessionDefaultChannelGroup']][$row['dateRange'] ?? 'now'] = ['sessions' => (float) $row['sessions'], 'engaged' => (float) $row['engagedSessions']];
        }
        foreach ($funnel as $row) {
            $data['funnel'][(string) $row['eventName']] = (int) $row['activeUsers'];
        }
        foreach ($devices as $row) {
            $data['devices'][(string) $row['deviceCategory']] = (int) $row['sessions'];
        }

        return $data;
    }

    /**
     * The last 30 minutes. Each part is a call of its own, sent together; a part Google does not give is null and the others still show, but without the number of
     * people there is nothing to show.
     *
     * @return array{people: int, views: int, minutes: ?array<int, int>, pages: ?array<string, int>, devices: ?array<string, int>, cities: ?array<string, int>}
     */
    public static function live(): array
    {
        $most = ['orderBys' => [['metric' => ['metricName' => 'activeUsers'], 'desc' => true]], 'limit' => 6];
        $bodies = [
            'total' => ['metrics' => self::names(['activeUsers', 'screenPageViews'])],
            'minutes' => ['dimensions' => self::names(['minutesAgo']), 'metrics' => self::names(['activeUsers'])],
            'pages' => ['dimensions' => self::names(['unifiedScreenName']), 'metrics' => self::names(['activeUsers'])] + $most,
            'devices' => ['dimensions' => self::names(['deviceCategory']), 'metrics' => self::names(['activeUsers'])] + $most,
            'cities' => ['dimensions' => self::names(['city']), 'metrics' => self::names(['activeUsers'])] + $most,
        ];
        $url = self::url(':runRealtimeReport');
        $token = GoogleAccount::token();

        $answers = Http::pool(fn (Pool $pool): array => array_map(
            fn (string $name) => Outside::request($pool->as($name))->withToken($token)->post($url, $bodies[$name]),
            array_keys($bodies),
        ));

        $total = self::rows(self::understood($answers['total'] ?? null))[0] ?? [];
        $part = function (string $name, string $dimension) use ($answers): ?array {
            try {
                return collect(self::rows(self::understood($answers[$name] ?? null)))->mapWithKeys(fn (array $row): array => [(string) $row[$dimension] => (int) $row['activeUsers']])->all();
            } catch (SourceFailed) {
                return null;
            }
        };

        // Google writes the minutes as "00" to "29".
        $minutes = $part('minutes', 'minutesAgo');
        $minutes = $minutes === null ? null : array_combine(array_map(intval(...), array_keys($minutes)), $minutes);

        return [
            'people' => (int) ($total['activeUsers'] ?? 0),
            'views' => (int) ($total['screenPageViews'] ?? 0),
            'minutes' => $minutes,
            'pages' => $part('pages', 'unifiedScreenName'),
            'devices' => $part('devices', 'deviceCategory'),
            'cities' => $part('cities', 'city'),
        ];
    }

    /** @return list<array{name: string, startDate: string, endDate: string}> */
    private static function dates(DashboardRange $range): array
    {
        $dates = fn (string $name, string $from, string $to): array => ['name' => $name, 'startDate' => $from, 'endDate' => $to];
        $before = $range->previous();
        $now = $dates('now', $range->from, $range->to);

        if (! $range->endsToday()) {
            return [$now, $dates('before', $before->from, $before->to)];
        }

        return $range->length() === 1 ? [$now] : [$now, $dates('part', $range->from, DashboardRange::shift($range->to, -1)), $dates('before', $before->from, DashboardRange::shift($before->to, -1))];
    }

    /**
     * @param  list<array<string, string>>  $rows
     * @return list<array{path: string, sessions: int, engaged: int, time: float}>
     */
    private static function landing(array $rows): array
    {
        return collect($rows)
            // "/shop" and "/shop/" are one page.
            ->groupBy(fn (array $row): string => PagePath::of((string) $row['landingPage']))
            ->map(fn ($same, string $path): array => [
                'path' => $path,
                'sessions' => (int) $same->sum('sessions'),
                'engaged' => (int) $same->sum('engagedSessions'),
                'time' => $same->sum(fn (array $row): float => $row['sessions'] * $row['averageSessionDuration']) / max(1, $same->sum('sessions')),
            ])
            ->sortByDesc('sessions')->take(self::LANDING_PAGES)->values()->all();
    }

    /** @param  array<mixed>  $body */
    private static function ask(string $method, array $body): array
    {
        $url = self::url($method);
        $token = GoogleAccount::token();

        return self::understood(rescue(fn () => Outside::request()->withToken($token)->post($url, $body), fn (Throwable $error) => $error, report: false));
    }

    private static function url(string $method): string
    {
        $property = preg_replace('#^properties/#', '', trim((string) config('dashboard.ga4_property')));

        if (preg_match('/^\d{4,20}$/', (string) $property) !== 1) {
            throw new SourceFailed('The Google Analytics property ID is not right', 'GA4_PROPERTY_ID is only numbers. It is not the "G-..." ID.');
        }

        return self::URL.$property.$method;
    }

    /** @return array<mixed> */
    private static function understood(mixed $response): array
    {
        if ($response instanceof Response && $response->status() === 401) {
            GoogleAccount::forget();
        }

        return Outside::answer(self::SERVICE, $response, [403 => self::SERVICE.' does not let this account read the property']);
    }

    /**
     * @param  list<string>  $names
     * @return list<array{name: string}>
     */
    private static function names(array $names): array
    {
        return array_map(fn (string $name): array => ['name' => $name], $names);
    }

    /**
     * Google's rows with every value under its own name.
     *
     * @param  array<mixed>  $report
     * @return list<array<string, string>>
     */
    private static function rows(array $report): array
    {
        $names = [...array_column($report['dimensionHeaders'] ?? [], 'name'), ...array_column($report['metricHeaders'] ?? [], 'name')];
        $rows = [];

        foreach ($report['rows'] ?? [] as $row) {
            $values = [...array_column($row['dimensionValues'] ?? [], 'value'), ...array_column($row['metricValues'] ?? [], 'value')];

            if (count($values) !== count($names)) {
                throw new SourceFailed(self::SERVICE.' sent an answer that could not be read');
            }

            $rows[] = array_combine($names, $values);
        }

        return $rows;
    }
}
