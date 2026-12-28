<?php

namespace App\Support\Dashboard\Sources;

use App\Support\Dashboard\DashboardRange;
use Illuminate\Http\Client\Response;
use Throwable;

/** Meta's Marketing API: what each campaign cost and what Meta says it brought. Only reads (a token with ads_read). */
final class MetaAds
{
    private const SERVICE = 'Meta Ads';

    /** One purchase is listed under several names; the first of these that is there counts, never their sum. */
    private const PURCHASE = ['omni_purchase', 'purchase', 'offsite_conversion.fb_pixel_purchase'];

    private const PER_PAGE = 200;

    private const MOST_PAGES = 5;

    public static function configured(): bool
    {
        return filled(config('dashboard.meta_token')) && filled(config('dashboard.meta_account'));
    }

    /**
     * The campaigns that were shown in these days (days of the ad account's time zone). Money is in the account's currency.
     *
     * @return array{currency: ?string, campaigns: list<array{id: string, name: string, spend: float, shown: int, clicks: int, purchases: float, value: float}>}
     */
    public static function campaigns(DashboardRange $range): array
    {
        $campaigns = [];
        $currency = null;
        $after = null;

        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $answer = self::ask('/insights', array_filter([
                'level' => 'campaign',
                'fields' => 'campaign_id,campaign_name,account_currency,spend,impressions,inline_link_clicks,actions,action_values',
                'time_range' => json_encode(['since' => $range->from, 'until' => $range->to]),
                'limit' => self::PER_PAGE,
                'after' => $after,
            ]));

            if (! is_array($answer['data'] ?? null)) {
                throw new SourceFailed(self::SERVICE.' sent an answer that could not be read');
            }

            foreach ($answer['data'] as $row) {
                $currency ??= $row['account_currency'] ?? null;
                $campaigns[] = [
                    'id' => (string) ($row['campaign_id'] ?? ''), 'name' => (string) ($row['campaign_name'] ?? ''), 'spend' => (float) ($row['spend'] ?? 0),
                    'shown' => (int) ($row['impressions'] ?? 0), 'clicks' => (int) ($row['inline_link_clicks'] ?? 0),
                    'purchases' => self::purchase($row['actions'] ?? []), 'value' => self::purchase($row['action_values'] ?? []),
                ];
            }

            // Not Meta's ready-made "next" address: that one has the token in it.
            $after = isset($answer['paging']['next']) ? ($answer['paging']['cursors']['after'] ?? null) : null;

            if ($after === null) {
                break;
            }
        }

        return ['currency' => $currency, 'campaigns' => $campaigns];
    }

    /** @return array{currency: ?string, zone: ?string} */
    public static function account(): array
    {
        $answer = self::ask('', ['fields' => 'currency,timezone_name']);

        return ['currency' => $answer['currency'] ?? null, 'zone' => $answer['timezone_name'] ?? null];
    }

    /** @param  array<array<string, mixed>>  $list */
    private static function purchase(array $list): float
    {
        $values = array_column($list, 'value', 'action_type');

        foreach (self::PURCHASE as $name) {
            if (is_numeric($values[$name] ?? null)) {
                return (float) $values[$name];
            }
        }

        return 0.0;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<mixed>
     */
    private static function ask(string $path, array $query): array
    {
        $account = preg_replace('/^act_/', '', trim((string) config('dashboard.meta_account')));

        if (preg_match('/^\d{4,25}$/', (string) $account) !== 1) {
            throw new SourceFailed('The Meta ad account ID is not right', 'META_AD_ACCOUNT_ID is "act_" and the numbers from Ads Manager.');
        }

        $response = rescue(
            fn () => Outside::request()->withToken((string) config('dashboard.meta_token'))->get('https://graph.facebook.com/'.config('services.meta.graph_version').'/act_'.$account.$path, $query),
            fn (Throwable $error) => $error, report: false,
        );

        // Meta answers 400 to almost everything; its own code says what it is.
        $reason = $response instanceof Response ? match ((int) $response->json('error.code')) {
            190 => self::SERVICE.' refused the token',
            10, 200, 294 => self::SERVICE.' does not let this token read the ad account',
            4, 17, 32, 613, 80000, 80004 => self::SERVICE.' says there were too many requests',
            default => null,
        } : null;

        return Outside::answer(self::SERVICE, $response, $reason === null ? [] : [$response->status() => $reason]);
    }
}
