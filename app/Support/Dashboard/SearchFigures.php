<?php

namespace App\Support\Dashboard;

use App\Support\Dashboard\Sources\SearchAccount;
use App\Support\Dashboard\Sources\SearchConsole;
use App\Support\Dashboard\Sources\Snapshots;
use App\Support\Dashboard\Sources\SourceFailed;
use App\Support\Dhaka;
use Illuminate\Support\Carbon;

/**
 * Google search, from Search Console: the search terms and pages of a range, and which of the shop's pages Google has. Google finishes its days some two or three days
 * later, so a range ends on the last finished day and the page says which that is.
 */
final class SearchFigures
{
    private const SOURCE = 'gsc';

    private const SERVICE = 'Search Console';

    /** Asked again after six hours: a finished day can appear at any time of day. */
    public const EVERY = 6 * 3600;

    private const FRESH = 26 * 3600;

    /** The row with what is known of each page. */
    private const INDEX = 'index';

    private const INDEX_FRESH = 5 * 86400;

    /** Each page is looked up again after three days. Google allows 2,000 pages a day; at most 20 every 15 minutes stays under that whatever happens. */
    private const RECHECK = 3 * 86400;

    private const AT_ONCE = 5;

    private const IN_ONE_RUN = 20;

    /** With less time than this left, the next run goes on. */
    private const BATCH_SECONDS = 15;

    public static function connected(): bool
    {
        return SearchAccount::configured() && SearchAccount::connection() !== null;
    }

    public static function ranges(): SavedRanges
    {
        return new SavedRanges(self::SOURCE, self::connected(...), SearchConsole::period(...), self::EVERY, ownDates: true);
    }

    /** Today has nothing in Search Console yet: then the newest seven days it has. */
    public static function range(DashboardRange $range): DashboardRange
    {
        return $range->key === 'today' ? DashboardRange::make('7d') : $range;
    }

    /** @return array{setup: bool, connected: bool, ended: bool, loading: bool, by: ?string, expires: ?string, source: ?Source, figures: ?array<string, mixed>, index: ?array<string, mixed>} */
    public static function in(DashboardRange $range): array
    {
        $connection = SearchAccount::configured() ? SearchAccount::connection() : null;

        if ($connection === null) {
            return ['setup' => SearchAccount::configured(), 'connected' => false, 'ended' => false, 'loading' => false, 'by' => null, 'expires' => null, 'source' => null, 'figures' => null, 'index' => null];
        }

        $range = self::range($range);
        $saved = self::ranges()->saved($range);
        $date = fn (?Carbon $time): ?string => $time === null ? null : Dhaka::at($time)->format('j M Y');

        return [
            'setup' => true,
            'connected' => true,
            'ended' => $connection->ended_at !== null,
            'loading' => $connection->ended_at === null && self::ranges()->loading($range),
            'by' => $date($connection->connected_at).($connection->connected_by ? ' by '.$connection->connected_by : ''),
            'expires' => $date($connection->expires_at),
            'source' => Source::of(self::SERVICE, $saved, $range->key === 'custom' && $range->to <= DashboardRange::shift(Dhaka::day(), -7) ? PHP_INT_MAX : self::FRESH),
            'figures' => $saved->data === null ? null : self::figures($saved->data),
            'index' => self::index(),
        ];
    }

    /** @return list<array{text: string, tab: string}> */
    public static function alerts(): array
    {
        $connection = SearchAccount::configured() ? SearchAccount::connection() : null;

        return match (true) {
            $connection === null => [],
            $connection->ended_at !== null => [['text' => 'Search Console needs connecting again', 'tab' => 'seo']],
            $connection->expires_at !== null => [['text' => 'Search Console disconnects on '.Dhaka::at($connection->expires_at)->format('j M'), 'tab' => 'seo']],
            default => [],
        };
    }

    /**
     * Look up the pages whose turn it is, a few at a time, until the time is up. What is found is kept after every few, so nothing is asked twice.
     *
     * @return ?int how many were looked up; null when it failed
     */
    public static function refreshIndex(float $until, int $most = self::IN_ONE_RUN): ?int
    {
        if (! Snapshots::claim(self::SOURCE, self::INDEX, 600)) {
            return 0;
        }

        $kept = Snapshots::get(self::SOURCE, self::INDEX)->data ?? [];
        $done = 0;

        try {
            if (($kept['listed'] ?? 0) < now()->subDay()->timestamp) {
                $known = $kept['pages'] ?? [];
                // A page that left the sitemap is forgotten, a new one waits for its turn.
                $kept = ['listed' => now()->timestamp, 'pages' => collect(SearchConsole::sitemap())->mapWithKeys(fn (string $address): array => [$address => $known[$address] ?? ['tried' => 0]])->all()];
                Snapshots::save(self::SOURCE, self::INDEX, $kept);
            }

            $turn = collect($kept['pages'])->filter(fn (array $page): bool => $page['tried'] < now()->subSeconds(self::RECHECK)->timestamp)->sortBy('tried')->keys()->take($most);

            foreach ($turn->chunk(self::AT_ONCE) as $some) {
                if (microtime(true) + self::BATCH_SECONDS > $until) {
                    break;
                }

                $found = SearchConsole::inspect($some->values()->all());
                $failed = array_filter($found, fn (array|SourceFailed $page): bool => $page instanceof SourceFailed);

                // One page that Google cannot look up is passed over; when none works, something is wrong.
                if (count($failed) === count($found)) {
                    throw reset($failed);
                }

                foreach ($found as $address => $page) {
                    $kept['pages'][$address] = ['tried' => now()->timestamp] + ($page instanceof SourceFailed ? $kept['pages'][$address] : $page);
                }

                Snapshots::save(self::SOURCE, self::INDEX, $kept);
                $done += $some->count();
            }

            return $done;
        } catch (SourceFailed $why) {
            Snapshots::fail(self::SOURCE, self::INDEX, $why);

            return null;
        }
    }

    /** @return array{source: Source, total: int, known: int, indexed: int, missing: list<array{state: string, count: int, pages: list<string>}>} */
    private static function index(): array
    {
        $saved = Snapshots::get(self::SOURCE, self::INDEX);
        $pages = collect($saved->data['pages'] ?? []);
        $known = $pages->filter(fn (array $page): bool => isset($page['verdict']));
        $missing = $known->reject(fn (array $page): bool => $page['verdict'] === 'PASS');

        return [
            'source' => Source::of(self::SERVICE, $saved, self::INDEX_FRESH),
            'total' => $pages->count(),
            'known' => $known->count(),
            'indexed' => $known->count() - $missing->count(),
            'missing' => $missing->keys()->groupBy(fn (string $address): string => $missing[$address]['state'] ?: 'Not indexed')
                ->map(fn ($addresses, string $state): array => ['state' => $state, 'count' => $addresses->count(), 'pages' => $addresses->take(5)->map(fn (string $address): string => Sources\PagePath::label(Sources\PagePath::of($address)))->values()->all()])
                ->sortByDesc('count')->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function figures(array $data): array
    {
        $now = $data['now'];
        $before = $data['before'];
        $day = fn (string $date): string => Carbon::parse($date)->format('j M');
        $change = fn (string $name, bool $points = false): ?array => $before === null || $now === null ? null : Show::change($now[$name], $before[$name], $points);

        return [
            // null: Google has not finished any of these days yet.
            'days' => $now === null ? null : ($data['first'] === $data['last'] ? $day($data['last']) : $day($data['first']).' – '.$day($data['last'])),
            'clicks' => ['value' => $now['clicks'] ?? null, 'change' => $change('clicks')],
            'shown' => ['value' => $now['shown'] ?? null, 'change' => $change('shown')],
            'rate' => ['value' => $now['rate'] ?? null, 'change' => $change('rate', true)],
            'position' => ['value' => $now['position'] ?? null, 'change' => self::places($now['position'] ?? null, $before['position'] ?? null)],
            'terms' => $data['terms'],
            'almost' => $data['almost'],
            'pages' => $data['pages'],
        ];
    }

    /**
     * Place 5 is better than place 8, so up is a smaller number.
     *
     * @return array{text: string, tone: string}|null
     */
    private static function places(?float $now, ?float $before): ?array
    {
        if ($now === null || $before === null) {
            return null;
        }

        $better = round($before - $now, 1);

        return $better == 0
            ? ['text' => 'No change', 'tone' => 'muted']
            : ['text' => ($better > 0 ? '▲ ' : '▼ ').number_format(abs($better), 1).(abs($better) == 1 ? ' place' : ' places'), 'tone' => $better > 0 ? 'good' : 'bad'];
    }

    /** Page 1 is places 1 to 10. */
    public static function tone(?float $position): string
    {
        return match (true) {
            $position === null => 'muted',
            $position <= 3 => 'good',
            $position <= 10 => 'warn',
            default => 'bad',
        };
    }
}
