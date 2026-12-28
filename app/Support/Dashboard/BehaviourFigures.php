<?php

namespace App\Support\Dashboard;

use App\Support\Dashboard\Sources\Clarity;
use App\Support\Dashboard\Sources\PagePath;
use App\Support\Dashboard\Sources\Snapshot;
use App\Support\Dashboard\Sources\Snapshots;
use App\Support\Dashboard\Sources\SourceFailed;
use App\Support\Dhaka;
use Illuminate\Support\Carbon;

/**
 * How people behave on the site, from Microsoft Clarity. It is asked once a day, just after midnight in Dhaka, about the 24 hours before; each day is kept, so there is
 * history from the day the token was added and none from before.
 */
final class BehaviourFigures
{
    private const SOURCE = 'clarity';

    /** The row that remembers the last time, whatever the day. */
    private const LAST = 'last';

    private const FRESH = 36 * 3600;

    private const RETRY = 3300;

    /** Rage clicks in this many visits to one page in a week are worth a look. */
    private const RAGE_ALERT = 5;

    public static function due(): bool
    {
        $last = Snapshots::get(self::SOURCE, self::LAST);

        return Clarity::configured() && ($last->fetchedAt === null || Dhaka::day($last->fetchedAt) !== Dhaka::day());
    }

    /** @return bool false when it was tried and failed */
    public static function refresh(int $wait = self::RETRY): bool
    {
        if (! self::due() || ! Snapshots::claim(self::SOURCE, self::LAST, $wait)) {
            return true;
        }

        try {
            // The 24 hours belong to the day most of them are in: asked at 00:15, that is yesterday.
            $day = Dhaka::day(now()->subHours(12));
            Snapshots::save(self::SOURCE, $day, Clarity::lastDay());
            Snapshots::save(self::SOURCE, self::LAST, ['day' => $day]);

            return true;
        } catch (SourceFailed $why) {
            Snapshots::fail(self::SOURCE, self::LAST, $why);

            return false;
        }
    }

    /** @return array{connected: bool, source: ?Source, figures: ?array<string, mixed>, scroll: array<string, float>} */
    public static function in(DashboardRange $range): array
    {
        if (! Clarity::configured()) {
            return ['connected' => false, 'source' => null, 'figures' => null, 'scroll' => []];
        }

        $days = self::days($range);
        $pages = self::pages($days);

        return [
            'connected' => true,
            'source' => Source::of('Microsoft Clarity', Snapshots::get(self::SOURCE, self::LAST), self::FRESH),
            'figures' => $days === [] ? null : self::figures($days, $pages),
            'scroll' => collect($pages)->whereNotNull('scroll')->pluck('scroll', 'path')->all(),
        ];
    }

    /** @return list<array{text: string, tab: string}> */
    public static function alerts(): array
    {
        if (! Clarity::configured() || Snapshots::get(self::SOURCE, self::LAST)->olderThan(self::FRESH)) {
            return [];
        }

        return collect(self::pages(self::days(DashboardRange::last(7), exact: true)))
            ->filter(fn (array $page): bool => round((float) $page['rage']) >= self::RAGE_ALERT)->sortByDesc('rage')->take(1)
            ->map(fn (array $page): array => ['text' => PagePath::label($page['path']).': rage clicks in '.Show::plural((int) round($page['rage']), 'visit').' this week', 'tab' => 'traffic'])
            ->values()->all();
    }

    /**
     * The saved days of a range. Today has none of its own, so a range without one shows the newest day before its end.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function days(DashboardRange $range, bool $exact = false): array
    {
        $days = Snapshots::between(self::SOURCE, $range->from, $range->to);

        if ($days === [] && ! $exact && $range->endsToday() && ($day = Snapshots::latestDay(self::SOURCE, $range->to)) !== null) {
            $days = Snapshots::between(self::SOURCE, $day, $day);
        }

        return array_filter(array_map(fn (Snapshot $saved): ?array => $saved->data, $days));
    }

    /**
     * @param  array<string, array<string, mixed>>  $days
     * @return list<array<string, mixed>>
     */
    private static function pages(array $days): array
    {
        return collect($days)->flatMap(fn (array $day): array => $day['pages'])->groupBy('path')
            ->map(fn ($same, string $path): array => ['path' => $path] + Clarity::together($same->all()))->values()->all();
    }

    /**
     * @param  non-empty-array<string, array<string, mixed>>  $days
     * @param  list<array<string, mixed>>  $pages
     * @return array<string, mixed>
     */
    private static function figures(array $days, array $pages): array
    {
        $all = Clarity::together(array_column($days, 'totals'));
        $rate = fn (string $signal): ?float => $all[$signal] === null ? null : Show::share($all[$signal], $all['sessions']);
        $date = fn (string $day): string => Carbon::parse($day)->format('j M');
        $names = array_keys($days);

        return [
            'days' => count($days) === 1 ? $date($names[0]) : count($days).' days, '.$date($names[0]).' – '.$date($names[count($names) - 1]),
            'sessions' => (int) $all['sessions'],
            // An hour a visit is not a reading time; better a dash than a wrong figure.
            'active' => $all['active'] !== null && $all['active'] <= 3600 ? $all['active'] : null,
            'scroll' => $all['scroll'],
            'rage' => $rate('rage'),
            'dead' => $rate('dead'),
            'back' => $rate('back'),
            'rage_pages' => collect($pages)->map(fn (array $page): array => ['path' => PagePath::label($page['path']), 'visits' => (int) round((float) $page['rage'])])
                ->where('visits', '>', 0)->sortByDesc('visits')->take(5)->values()->all(),
        ];
    }
}
