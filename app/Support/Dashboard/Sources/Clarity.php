<?php

namespace App\Support\Dashboard\Sources;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * Microsoft Clarity's Data Export: how people behaved in the last 24 hours, for the whole site and page by page. Microsoft allows 10 calls a day for the project and
 * only looks back 3 days, so this is asked once a day (two calls) and each day is kept.
 */
final class Clarity
{
    private const SERVICE = 'Microsoft Clarity';

    private const URL = 'https://www.clarity.ms/export-data/api/v1/project-live-insights';

    /** Two fewer than Microsoft allows, over any 24 hours; a failed call counts too. */
    public const CALLS_A_DAY = 8;

    /** A little longer than the others: it is only ever asked by the scheduled task. */
    public const TIMEOUT = 12;

    private const PAGES = 100;

    /** Our name => Microsoft's. */
    private const SIGNALS = ['rage' => 'rageclickcount', 'dead' => 'deadclickcount', 'back' => 'quickbackclick'];

    public static function configured(): bool
    {
        return filled(config('dashboard.clarity_token'));
    }

    /** @return array{totals: array<string, ?float>, pages: list<array<string, mixed>>} */
    public static function lastDay(): array
    {
        return ['totals' => self::totals(), 'pages' => self::pages()];
    }

    /**
     * rage, dead and back are the number of visits it happened in; scroll is in percent, active in seconds a visit. Null: Clarity did not say.
     *
     * @return array{sessions: float, scroll: ?float, active: ?float, rage: ?float, dead: ?float, back: ?float}
     */
    public static function totals(): array
    {
        $metrics = self::ask();
        $first = fn (string $metric): array => $metrics[$metric][0] ?? [];

        return ['sessions' => self::number($first('traffic'), 'totalsessioncount') ?? 0.0] + self::behaviour($first);
    }

    /** @return list<array{path: string, sessions: float, scroll: ?float, active: ?float, rage: ?float, dead: ?float, back: ?float}> */
    private static function pages(): array
    {
        $rows = [];

        foreach (self::ask('URL') as $metric => $lines) {
            foreach ($lines as $line) {
                if (is_string($line['url'] ?? null) && $line['url'] !== '') {
                    $rows[$line['url']][$metric] = $line;
                }
            }
        }

        // One page has many addresses (campaign tags, click ids): they are added up under its path.
        return collect($rows)
            ->map(function (array $metrics, string $url): array {
                $first = fn (string $metric): array => $metrics[$metric] ?? [];

                return ['path' => PagePath::of($url), 'sessions' => self::number($first('traffic'), 'totalsessioncount') ?? 0.0] + self::behaviour($first);
            })
            ->groupBy('path')
            ->map(fn ($same, string $path): array => ['path' => $path] + self::together($same->all()))
            ->sortBy([['rage', 'desc'], ['sessions', 'desc']])->take(self::PAGES)->values()->all();
    }

    /**
     * Several pages, or several days, as one: visits are added up, the averages weigh by visits.
     *
     * @param  array<array<string, mixed>>  $parts
     * @return array{sessions: float, scroll: ?float, active: ?float, rage: ?float, dead: ?float, back: ?float}
     */
    public static function together(array $parts): array
    {
        $parts = collect($parts);
        $sum = fn (string $name): ?float => ($known = $parts->whereNotNull($name))->isEmpty() ? null : (float) $known->sum($name);
        $average = function (string $name) use ($parts): ?float {
            $known = $parts->whereNotNull($name)->where('sessions', '>', 0);

            return $known->isEmpty() ? null : $known->sum(fn (array $part): float => $part[$name] * $part['sessions']) / $known->sum('sessions');
        };

        return ['sessions' => (float) $parts->sum('sessions'), 'scroll' => $average('scroll'), 'active' => $average('active'), 'rage' => $sum('rage'), 'dead' => $sum('dead'), 'back' => $sum('back')];
    }

    /**
     * @param  callable(string): array<string, mixed>  $line  the line of a metric
     * @return array{scroll: ?float, active: ?float, rage: ?float, dead: ?float, back: ?float}
     */
    private static function behaviour(callable $line): array
    {
        $signals = array_map(function (string $metric) use ($line): ?float {
            $visits = self::number($line($metric), 'sessionscount');
            $percent = self::number($line($metric), 'sessionswithmetricpercentage');

            return $visits === null || $percent === null ? null : round($visits * $percent / 100, 2);
        }, self::SIGNALS);

        return ['scroll' => self::number($line('scrolldepth'), 'averagescrolldepth'), 'active' => self::number($line('engagementtime'), 'activetime')] + $signals;
    }

    /**
     * Microsoft's list as metric => lines, with every name in small letters: its own examples and its answers do not agree on capitals, nor on whether a number is text.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private static function ask(?string $by = null): array
    {
        self::countCall();

        $answer = Outside::answer(self::SERVICE, rescue(
            fn () => Outside::request()->timeout(self::TIMEOUT)->withToken((string) config('dashboard.clarity_token'))->get(self::URL, array_filter(['numOfDays' => 1, 'dimension1' => $by])),
            fn (Throwable $error) => $error, report: false,
        ), [429 => self::SERVICE.' says today\'s 10 calls are used up']);

        $metrics = [];

        foreach ($answer as $metric) {
            if (is_array($metric) && is_string($metric['metricName'] ?? null) && is_array($metric['information'] ?? null)) {
                $name = strtolower((string) preg_replace('/[^a-z]/i', '', $metric['metricName']));
                $metrics[$name] = array_values(array_map(fn (array $line): array => array_change_key_case($line), array_filter($metric['information'], is_array(...))));
            }
        }

        if (! isset($metrics['traffic'])) {
            throw new SourceFailed(self::SERVICE.' sent an answer that could not be read');
        }

        return $metrics;
    }

    /** @param  array<string, mixed>  $line */
    private static function number(array $line, string $name): ?float
    {
        return is_numeric($line[$name] ?? null) ? (float) $line[$name] : null;
    }

    private static function countCall(): void
    {
        $calls = self::callsMade();

        if (count($calls) >= self::CALLS_A_DAY) {
            throw new SourceFailed('Today\'s calls to '.self::SERVICE.' are used up', 'The shop makes at most '.self::CALLS_A_DAY.' in 24 hours; Microsoft allows 10.');
        }

        Snapshots::save('clarity', 'calls', [...$calls, now()->timestamp]);
    }

    /** @return list<int> the moments of the calls in the last 24 hours */
    public static function callsMade(): array
    {
        $since = Carbon::now()->subDay()->timestamp;

        return array_values(array_filter(Snapshots::get('clarity', 'calls')->data ?? [], fn (mixed $time): bool => is_int($time) && $time > $since));
    }
}
