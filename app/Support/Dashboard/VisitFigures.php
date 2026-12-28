<?php

namespace App\Support\Dashboard;

use App\Support\Dashboard\Sources\GoogleAnalytics;
use App\Support\Dashboard\Sources\Snapshot;
use App\Support\Dashboard\Sources\Snapshots;
use App\Support\Dashboard\Sources\SourceFailed;

/**
 * Visits, from Google Analytics. The page only ever reads what is saved: `dashboard:sync` refreshes the usual ranges every 15 minutes, and custom dates (or a range
 * that has nothing saved yet) are fetched by the LoadVisits component after the page is open.
 */
final class VisitFigures
{
    private const SOURCE = 'ga4';

    /** Older than this and the panel says the figures are stale: three missed refreshes. */
    private const FRESH = 45 * 60;

    /** Custom dates are asked for again after this, when someone looks. */
    private const CUSTOM_TTL = 15 * 60;

    /** After a try, how long the page waits before it tries again by itself. */
    private const RETRY = 60;

    /** A channel needs this many sessions the week before for a drop to mean something. */
    private const DROP_NEEDS = 50;

    /** An alert from this fall up, in percent. */
    private const DROP = 15;

    public const FUNNEL_NAMES = ['view_item' => 'Viewed a product', 'add_to_cart' => 'Added to cart', 'begin_checkout' => 'Began checkout'];

    private const COLOURS = [
        'Paid Social' => '#F5A524', 'Paid Search' => '#FB7185', 'Paid Shopping' => '#FB7185', 'Organic Search' => '#4ADE80', 'Organic Shopping' => '#4ADE80',
        'Organic Social' => '#C084FC', 'Direct' => '#60A5FA', 'Referral' => '#2DD4BF', 'Email' => '#F472B6',
    ];

    /**
     * Ask Google for a range and keep the answer. At most once per $wait seconds for the same range, whoever asks.
     *
     * @return bool false when it was tried and failed
     */
    public static function refresh(DashboardRange $range, int $wait = self::RETRY): bool
    {
        $name = self::name($range);

        if (! Snapshots::claim(self::SOURCE, $name, $wait)) {
            return true;
        }

        try {
            Snapshots::save(self::SOURCE, $name, ['from' => $range->from, 'to' => $range->to] + GoogleAnalytics::period($range));

            return true;
        } catch (SourceFailed $why) {
            Snapshots::fail(self::SOURCE, $name, $why);

            return false;
        }
    }

    /** Should the open page fetch this range itself? */
    public static function wanted(DashboardRange $range): bool
    {
        if (! GoogleAnalytics::configured()) {
            return false;
        }

        $saved = self::saved($range);

        return ! $saved->triedWithin(self::RETRY) && ($saved->data === null || ($range->key === 'custom' && $saved->olderThan(self::CUSTOM_TTL)));
    }

    /** Tried a moment ago with no answer yet, good or bad: someone else's request is still on its way. */
    public static function waiting(DashboardRange $range): bool
    {
        $saved = self::saved($range);

        return $saved->data === null && $saved->error === null && $saved->triedWithin(self::RETRY);
    }

    /**
     * @return array{connected: bool, loading: bool, source: ?Source, figures: ?array<string, mixed>}
     */
    public static function in(DashboardRange $range): array
    {
        if (! GoogleAnalytics::configured()) {
            return ['connected' => false, 'loading' => false, 'source' => null, 'figures' => null];
        }

        $saved = self::saved($range);

        return [
            'connected' => true,
            'loading' => self::wanted($range) || self::waiting($range),
            // Dates that are over do not change any more.
            'source' => Source::of('Google Analytics', $saved, $range->key === 'custom' && ! $range->endsToday() ? PHP_INT_MAX : self::FRESH),
            'figures' => $saved->data === null ? null : self::figures($saved->data),
        ];
    }

    /** @return list<array{text: string, tab: string}> */
    public static function alerts(): array
    {
        $range = DashboardRange::make('7d');

        if (! GoogleAnalytics::configured() || ($saved = self::saved($range))->data === null || $saved->olderThan(self::FRESH)) {
            return [];
        }

        $data = $saved->data;
        $search = $data['channels']['Organic Search'] ?? [];
        $drops = [
            'Visits to the site' => self::drop($data['totals']['part']['sessions'] ?? 0, $data['totals']['before']['sessions'] ?? 0),
            'Traffic from Google search' => self::drop($search['part']['sessions'] ?? 0, $search['before']['sessions'] ?? 0),
        ];

        return collect($drops)->filter()->map(fn (int $drop, string $what): array => ['text' => "{$what} ▼ {$drop}% this week", 'tab' => 'traffic'])->values()->all();
    }

    private static function drop(float $now, float $before): ?int
    {
        $drop = $before >= self::DROP_NEEDS ? (int) round(($before - $now) / $before * 100) : 0;

        return $drop >= self::DROP ? $drop : null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function figures(array $data): array
    {
        $now = $data['totals']['now'];
        $before = $data['totals']['before'] ?? null;
        // What "before" is matched with: only the days that are complete, see GoogleAnalytics::period().
        $like = $data['totals']['part'] ?? $now;
        $share = fn (array $totals): ?float => Show::share($totals['engaged'], $totals['sessions']);

        $change = fn (string $name): ?array => $before === null ? null : Show::change($like[$name], $before[$name]);
        $figure = fn (string $name): array => ['value' => (int) $now[$name], 'change' => $change($name)];

        return [
            'people' => $figure('users'),
            'new' => $figure('new'),
            'sessions' => $figure('sessions'),
            'views' => $figure('views'),
            'engaged' => ['value' => $share($now), 'change' => $before === null ? null : Show::change($share($like), $share($before), points: true)],
            'time' => ['value' => $now['sessions'] > 0 ? $now['time'] : null, 'change' => $change('time')],
            'channels' => self::channels($data['channels'], $now['sessions'], isset($data['totals']['part']) ? 'part' : 'now'),
            'funnel' => self::funnel((int) $now['users'], $data['funnel']),
            'devices' => self::shares($data['devices']),
            'landing' => $data['landing'],
        ];
    }

    /**
     * @param  array<string, array<string, array<string, float>>>  $channels
     * @return list<array{name: string, colour: string, sessions: int, share: float, engaged: ?float, change: ?array{text: string, tone: string}}>
     */
    private static function channels(array $channels, float $all, string $like): array
    {
        return collect($channels)->map(function (array $dates, string $name) use ($all, $like): array {
            $now = $dates['now'] ?? ['sessions' => 0, 'engaged' => 0];

            return [
                'name' => $name === '(not set)' ? 'Unknown' : $name,
                'colour' => self::COLOURS[$name] ?? '#A1A1AA',
                'sessions' => (int) $now['sessions'],
                'share' => (float) Show::share($now['sessions'], $all),
                'engaged' => Show::share($now['engaged'], $now['sessions']),
                // From so few visits a percentage would only alarm.
                'change' => ($dates['before']['sessions'] ?? 0) >= 10 ? Show::change($dates[$like]['sessions'] ?? 0, $dates['before']['sessions']) : null,
            ];
        })->where('sessions', '>', 0)->sortByDesc('sessions')->values()->all();
    }

    /**
     * People, step by step, and where most of them leave.
     *
     * @param  array<string, int>  $counts
     * @return array{steps: list<array{step: string, count: int, width: float, of_previous: ?float}>, worst: ?array{from: string, to: string, left: float}}
     */
    private static function funnel(int $people, array $counts): array
    {
        $steps = [['step' => 'Visitors', 'count' => $people, 'width' => 100.0, 'of_previous' => null]];
        $worst = null;

        foreach (self::FUNNEL_NAMES as $event => $name) {
            $last = $steps[array_key_last($steps)];
            $kept = Show::share($counts[$event] ?? 0, $last['count']);
            $steps[] = ['step' => $name, 'count' => $counts[$event] ?? 0, 'width' => min(100, (float) Show::share($counts[$event] ?? 0, $people)), 'of_previous' => $kept];

            if ($last['step'] !== 'Visitors' && $last['count'] >= 20 && $kept !== null && $kept < 100 && ($worst === null || 100 - $kept > $worst['left'])) {
                $worst = ['from' => $last['step'], 'to' => $name, 'left' => 100 - $kept];
            }
        }

        return ['steps' => $steps, 'worst' => $worst];
    }

    /**
     * @param  array<string, int>  $counts
     * @return array<string, float> name => percent, largest first
     */
    public static function shares(array $counts): array
    {
        $all = array_sum($counts);

        return collect($counts)->sortDesc()->mapWithKeys(fn (int $count, string $name): array => [ucfirst($name) => (float) Show::share($count, $all)])->all();
    }

    /** Saved figures of other days (just after midnight, before the first refresh) are not this range's. */
    private static function saved(DashboardRange $range): Snapshot
    {
        $saved = Snapshots::get(self::SOURCE, self::name($range));

        return $saved->data === null || ([$saved->data['from'] ?? null, $saved->data['to'] ?? null] === [$range->from, $range->to])
            ? $saved
            : new Snapshot(null, null, $saved->error === null ? null : $saved->triedAt, $saved->error);
    }

    private static function name(DashboardRange $range): string
    {
        return $range->key === 'custom' ? "custom:{$range->from}:{$range->to}" : $range->key;
    }
}
