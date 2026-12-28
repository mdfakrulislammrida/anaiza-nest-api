<?php

namespace App\Support\Dashboard;

use App\Models\AbandonedCheckout;
use Illuminate\Support\Collection;

/**
 * Which channel brought an order, from what the order itself carries (the campaign tags and ad click ids kept at checkout). An order with neither is "Direct or
 * unknown": a visit from Google search leaves no mark on an order, so it is in there too.
 */
final class Channels
{
    /** name => colour in the chart */
    public const COLOURS = [
        'Paid social' => '#F5A524',
        'Paid search' => '#FB7185',
        'Organic social' => '#C084FC',
        'AI assistants' => '#2DD4BF',
        'Email & cart recovery' => '#F472B6',
        'Other campaigns' => '#4ADE80',
        'Direct or unknown' => '#60A5FA',
    ];

    private const SOCIAL = '/\b(fb|facebook|ig|insta|instagram|meta|an|msg|messenger|threads|tiktok|pinterest|linkedin|youtube|yt)\b/';

    private const PAID = '/(^|[^a-z])(cpc|ppc|cpm|paid|ads?|retargeting|remarketing)([^a-z]|$)|^paid/';

    private const AI = '/chatgpt|openai|perplexity|gemini|copilot|claude/';

    public static function of(object $order, bool $recovered = false): string
    {
        $source = mb_strtolower(trim((string) $order->utm_source));
        $medium = mb_strtolower(trim((string) $order->utm_medium));
        $words = str_replace('_', ' ', $source);

        return match (true) {
            $recovered, str_contains($medium, 'email'), str_contains($source, 'email'), str_contains($source, 'newsletter') => 'Email & cart recovery',
            filled($order->oppref), preg_match(self::AI, $source) === 1 => 'AI assistants',
            preg_match(self::SOCIAL, $words) === 1 => preg_match(self::PAID, $medium) === 1 || filled($order->utm_campaign) ? 'Paid social' : 'Organic social',
            filled($order->ttclid) => 'Paid social',
            filled($order->gclid), str_contains($source, 'google') && preg_match(self::PAID, $medium) === 1 => 'Paid search',
            $source !== '' => 'Other campaigns',
            // Facebook and Instagram add fbclid to every outside link, paid or not: without campaign tags it is not known to be an ad.
            filled($order->fbclid) => 'Organic social',
            default => 'Direct or unknown',
        };
    }

    /** @return list<array{name: string, colour: string, orders: int, sales: int, revenue: int, average: ?int, share: float}> */
    public static function table(PeriodOrders $orders): array
    {
        $recovered = AbandonedCheckout::query()->where('status', AbandonedCheckout::STATUS_RECOVERED)->whereNotNull('order_id')->pluck('order_id')->flip();
        $revenue = max(1, $orders->revenue());

        return $orders->rows
            ->groupBy(fn (object $order): string => self::of($order, $recovered->has($order->id)))
            ->map(function (Collection $group, string $name) use ($revenue): array {
                $sales = $group->filter(PeriodOrders::isSale(...));
                $sum = PeriodOrders::sum($sales);

                return [
                    'name' => $name,
                    'colour' => self::COLOURS[$name],
                    'orders' => $group->count(),
                    'sales' => $sales->count(),
                    'revenue' => $sum,
                    'average' => $sales->isEmpty() ? null : (int) round($sum / $sales->count()),
                    'share' => $sum / $revenue * 100,
                ];
            })
            ->sortBy([['revenue', 'desc'], ['orders', 'desc']])->values()->all();
    }
}
