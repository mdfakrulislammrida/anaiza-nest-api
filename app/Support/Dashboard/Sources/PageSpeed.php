<?php

namespace App\Support\Dashboard\Sources;

use Throwable;

/** Google PageSpeed Insights: how fast a page is on a phone, in Google's own test and, when enough people visit it, for real visitors. */
final class PageSpeed
{
    private const SERVICE = 'PageSpeed Insights';

    private const URL = 'https://pagespeedonline.googleapis.com/pagespeedonline/v5/runPagespeed';

    /** Google loads the page itself on a slow phone, which takes a while. Only `dashboard:speed` and `dashboard:check` ever wait for it. */
    public const TIMEOUT = 55;

    public static function configured(): bool
    {
        return filled(config('dashboard.pagespeed_key'));
    }

    /**
     * Times in milliseconds. "people" is what real visitors had over the last 28 days, for the page or (site: true) for the whole site; null when too few came.
     *
     * @return array{score: ?float, lcp: ?float, cls: ?float, people: ?array{site: bool, lcp: ?float, cls: ?float, inp: ?float}}
     */
    public static function mobile(string $address): array
    {
        $answer = Outside::answer(self::SERVICE, rescue(
            fn () => Outside::request()->timeout(self::TIMEOUT)
                // The key is limited to the server's IPv4 address; a header keeps it out of every address that could be logged.
                ->withOptions(['force_ip_resolve' => 'v4'])->withHeaders(['X-Goog-Api-Key' => (string) config('dashboard.pagespeed_key')])
                ->get(self::URL, ['url' => $address, 'strategy' => 'mobile', 'category' => 'performance']),
            fn (Throwable $error) => $error, report: false,
        ), [400 => self::SERVICE.' could not test the page', 403 => self::SERVICE.' refused the key']);

        $test = $answer['lighthouseResult'] ?? null;

        if (! is_array($test)) {
            throw new SourceFailed(self::SERVICE.' sent an answer that could not be read');
        }

        $number = fn (mixed $value): ?float => is_numeric($value) ? (float) $value : null;
        $score = $number($test['categories']['performance']['score'] ?? null);
        $metrics = $answer['loadingExperience']['metrics'] ?? [];
        $people = fn (string $name): ?float => $number($metrics[$name]['percentile'] ?? null);
        $shift = $people('CUMULATIVE_LAYOUT_SHIFT_SCORE');

        return [
            'score' => $score === null ? null : round($score * 100),
            'lcp' => $number($test['audits']['largest-contentful-paint']['numericValue'] ?? null),
            'cls' => $number($test['audits']['cumulative-layout-shift']['numericValue'] ?? null),
            'people' => $metrics === [] ? null : [
                'site' => (bool) ($answer['loadingExperience']['origin_fallback'] ?? false),
                'lcp' => $people('LARGEST_CONTENTFUL_PAINT_MS'),
                // Google writes a shift of 0.05 as 5.
                'cls' => $shift === null ? null : $shift / 100,
                'inp' => $people('INTERACTION_TO_NEXT_PAINT'),
            ],
        ];
    }
}
