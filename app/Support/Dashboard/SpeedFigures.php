<?php

namespace App\Support\Dashboard;

use App\Support\Dashboard\Sources\PagePath;
use App\Support\Dashboard\Sources\PageSpeed;
use App\Support\Dashboard\Sources\SearchConsole;
use App\Support\Dashboard\Sources\Snapshots;
use App\Support\Dashboard\Sources\SourceFailed;
use App\Support\Dhaka;

/** How fast the shop is on a phone, from Google PageSpeed: a few pages, once a day each. */
final class SpeedFigures
{
    private const SOURCE = 'psi';

    private const FRESH = 50 * 3600;

    private const RETRY = 3300;

    private const PAGES = 4;

    /** Google's own limits: [good up to, poor above]. Times in milliseconds. */
    private const LIMITS = ['lcp' => [2500, 4000], 'cls' => [0.1, 0.25], 'inp' => [200, 500]];

    /**
     * The pages to test: PAGESPEED_URLS, or else the homepage, the shop page and the product most visits start on.
     *
     * @return list<string>
     */
    public static function addresses(): array
    {
        $site = SearchConsole::siteUrl();
        $chosen = array_values(array_filter(array_map(trim(...), explode(',', (string) config('dashboard.pagespeed_urls'))), fn (string $address): bool => preg_match('#^https?://#', $address) === 1));

        if ($chosen === []) {
            $busiest = collect(Snapshots::get('ga4', '30d')->data['landing'] ?? [])->pluck('path')->first(fn (string $path): bool => preg_match('#^/product/[a-z0-9-]+$#', $path) === 1);
            $chosen = array_filter([$site.'/', $site.'/shop', $busiest === null ? null : $site.$busiest]);
        }

        return array_slice(array_values(array_unique($chosen)), 0, self::PAGES);
    }

    /** The first page that was not tested yet today, with its place in the list. */
    public static function due(): ?int
    {
        foreach (self::addresses() as $place => $address) {
            $saved = Snapshots::get(self::SOURCE, self::name($place));

            if (! $saved->triedWithin(self::RETRY) && ($saved->fetchedAt === null || Dhaka::day($saved->fetchedAt) !== Dhaka::day())) {
                return $place;
            }
        }

        return null;
    }

    /** @return bool false when it was tried and failed */
    public static function refresh(int $place, int $wait = self::RETRY): bool
    {
        $address = self::addresses()[$place] ?? null;

        if ($address === null || ! Snapshots::claim(self::SOURCE, self::name($place), $wait)) {
            return true;
        }

        try {
            Snapshots::save(self::SOURCE, self::name($place), ['page' => PagePath::label(PagePath::of($address))] + PageSpeed::mobile($address));

            return true;
        } catch (SourceFailed $why) {
            Snapshots::fail(self::SOURCE, self::name($place), $why);

            return false;
        }
    }

    /** @return array{connected: bool, pages: list<array<string, mixed>>, problem: ?string} */
    public static function all(): array
    {
        if (! PageSpeed::configured()) {
            return ['connected' => false, 'pages' => [], 'problem' => null];
        }

        $saved = collect(array_keys(self::addresses()))->map(fn (int $place) => Snapshots::get(self::SOURCE, self::name($place)));

        return [
            'connected' => true,
            'pages' => $saved->filter(fn ($page): bool => $page->data !== null)->map(fn ($page): array => ['source' => Source::of('PageSpeed', $page, self::FRESH)] + self::page($page->data))->values()->all(),
            'problem' => $saved->pluck('error')->filter()->first(),
        ];
    }

    /**
     * What real visitors had counts more than a test; without enough visitors the test is shown.
     *
     * @param  array<string, mixed>  $data
     * @return array{page: string, from: string, figures: list<array{label: string, value: string, tone: string}>}
     */
    private static function page(array $data): array
    {
        $people = $data['people'];
        $lcp = $people['lcp'] ?? $data['lcp'];
        $cls = $people['cls'] ?? $data['cls'];
        $inp = $people['inp'] ?? null;
        $score = $data['score'];
        $tone = fn (string $name, ?float $value): string => match (true) {
            $value === null => 'muted',
            $value <= self::LIMITS[$name][0] => 'good',
            $value <= self::LIMITS[$name][1] => 'warn',
            default => 'bad',
        };

        return [
            'page' => $data['page'],
            'from' => match (true) {
                $people === null => 'Google\'s test',
                $people['site'] => 'Real visitors, whole site',
                default => 'Real visitors',
            },
            'figures' => [
                ['label' => 'Score', 'value' => Show::number($score), 'tone' => match (true) {
                    $score === null => 'muted', $score >= 90 => 'good', $score >= 50 => 'warn', default => 'bad'
                }],
                ['label' => 'Load (LCP)', 'value' => $lcp === null ? Show::NONE : number_format($lcp / 1000, 1).' s', 'tone' => $tone('lcp', $lcp)],
                ['label' => 'Shift (CLS)', 'value' => Show::number($cls, 2), 'tone' => $tone('cls', $cls)],
                ['label' => 'Response (INP)', 'value' => $inp === null ? Show::NONE : number_format($inp).' ms', 'tone' => $tone('inp', $inp)],
            ],
        ];
    }

    private static function name(int $place): string
    {
        return 'page'.($place + 1);
    }
}
