<?php

namespace App\Support\Dashboard;

use App\Support\Dashboard\Sources\MetaAds;
use App\Support\Utm;
use Illuminate\Support\Collection;

/**
 * What the Meta ads cost and what they brought. The main return is worked out from the shop's own orders: an order belongs to a campaign when its utm_campaign is the
 * campaign's name or number. What Meta itself claims stands beside it. Meta gives spend in the ad account's currency; META_ADS_BDT_RATE makes it taka.
 */
final class AdFigures
{
    private const SOURCE = 'meta';

    public const EVERY = 3600;

    private const FRESH = 2.5 * 3600;

    /** Taka back for each taka spent: green from the first, red below the second. */
    private const RETURNS = [5.0, 2.0];

    /** A campaign that spent this much in a week and brought back less is pointed out. */
    private const ALERT_SPEND = 1000;

    /** Where Meta shows ads, as it is written in utm_source. */
    private const META = '/\b(fb|facebook|ig|insta|instagram|meta|an|msg|messenger|threads)\b/';

    /** Another platform may have a campaign of the same name. */
    private const OTHERS = '/google|bing|tiktok|pinterest|linkedin|youtube|\byt\b|snap|mail|newsletter|openai|chatgpt/';

    public static function ranges(): SavedRanges
    {
        return new SavedRanges(self::SOURCE, MetaAds::configured(...), MetaAds::campaigns(...), self::EVERY);
    }

    /** @return array{connected: bool, loading: bool, source: ?Source, figures: ?array<string, mixed>} */
    public static function in(PeriodOrders $orders): array
    {
        if (! MetaAds::configured()) {
            return ['connected' => false, 'loading' => false, 'source' => null, 'figures' => null];
        }

        $range = $orders->range;
        $saved = self::ranges()->saved($range);

        return [
            'connected' => true,
            'loading' => self::ranges()->loading($range),
            // Meta still moves purchases of the last weeks about, so only dates well past are finished.
            'source' => Source::of('Meta Ads', $saved, $range->key === 'custom' && ! $range->endsToday() ? PHP_INT_MAX : (int) self::FRESH),
            'figures' => $saved->data === null ? null : self::figures($saved->data, $orders),
        ];
    }

    /**
     * How many orders carry the name or number of one of these campaigns.
     *
     * @param  array{currency: ?string, campaigns: list<array<string, mixed>>}  $data
     */
    public static function matched(array $data, PeriodOrders $orders): int
    {
        return self::figures($data, $orders)['orders'];
    }

    /** @return list<array{text: string, tab: string}> */
    public static function alerts(): array
    {
        $range = DashboardRange::make('7d');

        if (! MetaAds::configured() || ($saved = self::ranges()->saved($range))->data === null || $saved->olderThan((int) self::FRESH)) {
            return [];
        }

        $figures = self::figures($saved->data, PeriodOrders::in($range));

        // When not one order carries a campaign's name the tags are missing, and that says nothing about the ads.
        if ($figures['rate'] === null || $figures['orders'] === 0) {
            return [];
        }

        return collect($figures['campaigns'])->filter(fn (array $row): bool => $row['taka'] >= self::ALERT_SPEND && $row['revenue'] < $row['taka'])
            ->sortByDesc(fn (array $row): int => $row['taka'] - $row['revenue'])->take(1)
            ->map(fn (array $row): array => ['text' => 'Ad “'.$row['name'].'”: '.Show::taka($row['taka']).' spent, '.Show::taka($row['revenue']).' back this week', 'tab' => 'marketing'])
            ->values()->all();
    }

    /**
     * @param  array{currency: ?string, campaigns: list<array<string, mixed>>}  $data
     * @return array<string, mixed>
     */
    private static function figures(array $data, PeriodOrders $orders): array
    {
        $currency = $data['currency'] ?? 'USD';
        $rate = $currency === 'BDT' ? 1.0 : ((float) config('dashboard.meta_rate') > 0 ? (float) config('dashboard.meta_rate') : null);

        // Two campaigns with one name cannot be told apart in an order, so they are one line.
        $campaigns = collect($data['campaigns'])->groupBy(fn (array $campaign): string => self::plain($campaign['name']));
        $ids = $campaigns->flatMap(fn (Collection $same, string|int $name): array => $same->mapWithKeys(fn (array $campaign): array => ['#'.$campaign['id'] => (string) $name])->all());
        $of = function (object $order) use ($campaigns, $ids): ?string {
            $tag = self::plain((string) $order->utm_campaign);

            return match (true) {
                $tag === '' => null,
                $ids->has('#'.$tag) => $ids['#'.$tag],
                $campaigns->has($tag) && preg_match(self::OTHERS, mb_strtolower((string) $order->utm_source)) !== 1 => $tag,
                default => null,
            };
        };

        $kept = $orders->kept();
        $matched = $kept->groupBy(fn (object $order): string => $of($order) ?? '');
        $other = $matched->pull('', collect())->filter(fn (object $order): bool => Channels::of($order) === 'Paid social' && preg_match(self::META, str_replace('_', ' ', mb_strtolower((string) $order->utm_source))) === 1);
        $all = $matched->flatten(1);
        $line = fn (float $spend, Collection $own, float $purchases, float $value): array => self::line($spend, $rate, $own, $purchases, $value);

        return [
            'currency' => $currency,
            'rate' => $rate,
            'orders' => $all->count(),
            'total' => $line((float) $campaigns->flatten(1)->sum('spend'), $all, (float) $campaigns->flatten(1)->sum('purchases'), (float) $campaigns->flatten(1)->sum('value')),
            'new' => $all->isEmpty() ? null : SalesFigures::newAndReturning($orders->only($all)),
            'campaigns' => $campaigns->map(fn (Collection $same, string|int $name): array => ['name' => $same->first()['name'] ?: 'No name', 'clicks' => (int) $same->sum('clicks')]
                + $line((float) $same->sum('spend'), $matched->get($name, collect()), (float) $same->sum('purchases'), (float) $same->sum('value')))
                ->sortBy([['spend', 'desc'], ['name', 'asc']])->take(30)->values()->all(),
            'other' => ['orders' => $other->count(), 'revenue' => PeriodOrders::sum($other->filter(PeriodOrders::isSale(...)))],
        ];
    }

    /**
     * @param  Collection<int, object>  $orders
     * @return array{spend: float, taka: ?int, orders: int, revenue: int, return: ?float, cost: ?int, meta_orders: int, meta_return: ?float}
     */
    private static function line(float $spend, ?float $rate, Collection $orders, float $purchases, float $value): array
    {
        $taka = $rate === null ? null : $spend * $rate;
        $revenue = PeriodOrders::sum($orders->filter(PeriodOrders::isSale(...)));

        return [
            'spend' => $spend,
            'taka' => $taka === null ? null : (int) round($taka),
            'orders' => $orders->count(),
            'revenue' => $revenue,
            'return' => $taka > 0 ? $revenue / $taka : null,
            'cost' => $taka !== null && $orders->isNotEmpty() ? (int) round($taka / $orders->count()) : null,
            'meta_orders' => (int) round($purchases),
            // Both in the account's currency, so no rate is needed.
            'meta_return' => $spend > 0 ? $value / $spend : null,
        ];
    }

    public static function tone(?float $return): string
    {
        return match (true) {
            $return === null => 'muted',
            $return >= self::RETURNS[0] => 'good',
            $return >= self::RETURNS[1] => 'warn',
            default => 'bad',
        };
    }

    /** A campaign's name as the shop keeps it on an order (App\Support\Utm), whatever its capitals. */
    private static function plain(string $name): string
    {
        return mb_strtolower((string) Utm::clean($name));
    }
}
