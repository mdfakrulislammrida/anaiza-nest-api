<?php

namespace App\Support\Dashboard;

use App\Support\Dashboard\Sources\GoogleAnalytics;
use App\Support\Dashboard\Sources\Snapshots;
use App\Support\Dashboard\Sources\SourceFailed;

/**
 * The people on the site in the last 30 minutes. Asked only while a dashboard is open, at most once every 30 seconds however many are: they all read the same answer.
 */
final class LiveFigures
{
    private const SOURCE = 'ga4';

    private const NAME = 'live';

    public const EVERY = 30;

    /** From here the panel says the figures are old, and later still it stops showing them: they are no longer "live". */
    private const FRESH = 120;

    private const GONE = 30 * 60;

    public static function refresh(): void
    {
        // A second of slack, so a page that asks exactly every 30 seconds is not a moment too early every other time.
        if (! GoogleAnalytics::configured() || ! Snapshots::claim(self::SOURCE, self::NAME, self::EVERY - 1)) {
            return;
        }

        try {
            Snapshots::save(self::SOURCE, self::NAME, GoogleAnalytics::live());
        } catch (SourceFailed $why) {
            Snapshots::fail(self::SOURCE, self::NAME, $why);
        }
    }

    /** @return array{source: Source, figures: ?array<string, mixed>} */
    public static function now(): array
    {
        $saved = Snapshots::get(self::SOURCE, self::NAME);

        return [
            'source' => Source::of('Google Analytics', $saved, self::FRESH),
            'figures' => $saved->data === null || $saved->olderThan(self::GONE) ? null : self::figures($saved->data),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function figures(array $data): array
    {
        $most = max([1, ...array_values($data['minutes'] ?? [])]);
        $pages = collect($data['pages'] ?? [])->mapWithKeys(fn (int $people, string $title): array => [self::title($title) => $people]);

        return [
            'people' => $data['people'],
            'views' => $data['views'],
            // The oldest minute first, a gap where nobody was there.
            'minutes' => $data['minutes'] === null ? null : array_map(fn (int $ago): float => ($data['minutes'][$ago] ?? 0) / $most * 100, range(29, 0)),
            'pages' => $data['pages'] === null ? null : $pages->map(fn (int $people, string $title): array => ['title' => $title, 'people' => $people, 'width' => $people / max(1, $pages->max()) * 100])->values()->all(),
            'devices' => VisitFigures::shares($data['devices'] ?? []),
            'cities' => collect($data['cities'] ?? [])->mapWithKeys(fn (int $people, string $city): array => [self::known($city) => $people])->all(),
        ];
    }

    /** The shop's own name is at the end of every title. */
    private static function title(string $title): string
    {
        return self::known(trim((string) preg_replace('/\s+[|–—-]\s+Anaiza Nest\s*$/iu', '', $title)));
    }

    private static function known(string $name): string
    {
        return $name === '' || $name === '(not set)' ? 'Unknown' : $name;
    }
}
