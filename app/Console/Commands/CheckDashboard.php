<?php

namespace App\Console\Commands;

use App\Support\Dashboard\AdFigures;
use App\Support\Dashboard\DashboardRange;
use App\Support\Dashboard\PeriodOrders;
use App\Support\Dashboard\Sources\Clarity;
use App\Support\Dashboard\Sources\GoogleAccount;
use App\Support\Dashboard\Sources\GoogleAnalytics;
use App\Support\Dashboard\Sources\MetaAds;
use App\Support\Dashboard\Sources\PageSpeed;
use App\Support\Dashboard\Sources\SearchAccount;
use App\Support\Dashboard\Sources\SearchConsole;
use App\Support\Dashboard\Sources\SourceFailed;
use App\Support\Dashboard\SpeedFigures;
use App\Support\Dhaka;
use Closure;
use Illuminate\Console\Command;

/** Tries each connection of the dashboard once, for the person who has just added a key. Says what is wrong and what to do, never what the key is. */
class CheckDashboard extends Command
{
    protected $signature = 'dashboard:check';

    protected $description = 'Try the website dashboard\'s connections (Google Analytics, Clarity, Search Console, PageSpeed, Meta Ads). Only reads; never prints a key.';

    private bool $failed = false;

    public function handle(): int
    {
        $this->failed = false;

        if (GoogleAccount::configured() || filled(config('dashboard.ga4_property'))) {
            $this->google();
        } else {
            $this->missing('Google Analytics', 'GOOGLE_DASHBOARD_KEY_FILE and GA4_PROPERTY_ID');
        }

        if (Clarity::configured()) {
            $this->clarity();
        } else {
            $this->missing('Microsoft Clarity', 'CLARITY_API_TOKEN');
        }

        $this->searchConsole();

        if (PageSpeed::configured()) {
            $this->pageSpeed();
        } else {
            $this->missing('PageSpeed', 'PAGESPEED_API_KEY');
        }

        if (MetaAds::configured()) {
            $this->meta();
        } else {
            $this->missing('Meta Ads', filled(config('dashboard.meta_token')) ? 'META_AD_ACCOUNT_ID' : 'META_ADS_ACCESS_TOKEN');
        }

        $this->newLine();
        $this->line($this->failed ? 'Something needs fixing, see above. The dashboard itself keeps working.' : 'All good.');

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    private function google(): void
    {
        if (! GoogleAnalytics::configured()) {
            $this->missing('Google Analytics', GoogleAccount::configured() ? 'GA4_PROPERTY_ID' : 'GOOGLE_DASHBOARD_KEY_FILE');

            return;
        }

        $signedIn = $this->try('Google key file', function (): string {
            GoogleAccount::key();

            return 'found and readable';
        }) && $this->try('Google sign-in', function (): string {
            GoogleAccount::forget();
            GoogleAccount::token();

            return 'accepted';
        });

        $this->keyFileIsPrivate();

        if (! $signedIn) {
            return;
        }

        $this->try('Google Analytics', function (): string {
            $data = GoogleAnalytics::period(DashboardRange::make('7d'));

            if ($data['zone'] !== null && $data['zone'] !== Dhaka::ZONE) {
                $this->warn("  Note: the property's time zone is {$data['zone']}, not ".Dhaka::ZONE.', so its days start at another hour than the shop\'s.');
            }

            return number_format($data['totals']['now']['sessions']).' sessions in the last 7 days';
        });

        $this->try('Live visitors', function (): string {
            $live = GoogleAnalytics::live();
            $missing = array_keys(array_filter($live, is_null(...)));

            if ($missing !== []) {
                throw new SourceFailed('Google gave the number of people but not: '.implode(', ', $missing));
            }

            return number_format($live['people']).' people in the last 30 minutes';
        });
    }

    private function clarity(): void
    {
        $this->try('Microsoft Clarity', function (): string {
            $totals = Clarity::totals();
            $missing = $totals['sessions'] > 0 ? array_keys(array_filter($totals, is_null(...))) : [];

            if ($missing !== []) {
                $this->warn('  Note: Clarity gave no figure for: '.implode(', ', $missing).'. Those show a dash.');
            }

            return number_format($totals['sessions']).' visits in the last 24 hours (call '.count(Clarity::callsMade()).' of '.Clarity::CALLS_A_DAY.' in 24 hours)';
        });
    }

    private function searchConsole(): void
    {
        if (! SearchAccount::configured()) {
            $missing = array_keys(array_filter(['GSC_SITE_URL' => 'search_property', 'GSC_OAUTH_CLIENT_ID' => 'search_client_id', 'GSC_OAUTH_CLIENT_SECRET' => 'search_client_secret'], fn (string $key): bool => blank(config('dashboard.'.$key))));
            $this->missing('Search Console', implode(' and ', $missing));
            $this->line('  The redirect address for the OAuth client in Google Cloud is '.SearchAccount::callbackUrl());

            return;
        }

        $connection = SearchAccount::connection();

        if ($connection === null) {
            if ($this->try('Search Console', fn (): string => 'keys are set for '.SearchConsole::property())) {
                $this->line('  Now sign in: Admin > Dashboard > SEO > Connect Search Console. The redirect address in Google Cloud must be exactly '.SearchAccount::callbackUrl());
            }

            return;
        }

        $this->try('Search Console', function (): string {
            SearchAccount::forget();
            $level = SearchConsole::permission(SearchAccount::token());
            $found = SearchConsole::period(DashboardRange::make('7d'));

            return number_format($found['now']['clicks'] ?? 0)." clicks from Google, {$found['first']} to {$found['last']} (access: {$level})";
        });

        if ($connection->expires_at !== null && $connection->ended_at === null) {
            $this->warn('  Google ends this connection on '.Dhaka::readable($connection->expires_at).': the app in Google Cloud is still "Testing". Publish it, then connect again.');
        }
    }

    private function pageSpeed(): void
    {
        $address = SpeedFigures::addresses()[0];
        $this->line("PageSpeed: testing {$address}, this can take a minute ...");

        $this->try('PageSpeed', function () use ($address): string {
            $found = PageSpeed::mobile($address);

            return 'score '.($found['score'] ?? '-').' on a phone, '.($found['people'] === null ? 'too few visitors for real figures' : 'with figures of real visitors');
        });
    }

    private function meta(): void
    {
        $this->try('Meta Ads', function (): string {
            $account = MetaAds::account();
            $range = DashboardRange::make('7d');
            $found = MetaAds::campaigns($range);
            $spend = array_sum(array_column($found['campaigns'], 'spend'));

            if ($account['currency'] !== 'BDT' && config('dashboard.meta_rate') <= 0) {
                $this->warn('  META_ADS_BDT_RATE is not set: spend shows in '.$account['currency'].' only, and the return on it cannot be worked out.');
            }

            if ($account['zone'] !== null && $account['zone'] !== Dhaka::ZONE) {
                $this->warn("  Note: the ad account's time zone is {$account['zone']}, not ".Dhaka::ZONE.', so its days start at another hour than the shop\'s.');
            }

            if ($spend > 0 && AdFigures::matched($found, PeriodOrders::in($range)) === 0) {
                $this->warn('  No order of the last 7 days carries a campaign\'s name or number in utm_campaign. Add utm_campaign={{campaign.name}} to the ads\' URL parameters.');
            }

            return count($found['campaigns']).' campaigns, '.number_format($spend, 2).' '.$account['currency'].' spent in the last 7 days';
        });
    }

    /** Works, but others on the server could read the key, or a browser could fetch it. */
    private function keyFileIsPrivate(): void
    {
        $file = realpath((string) config('dashboard.google_key_file'));

        if ($file === false) {
            return;
        }

        if (str_contains($file, '/public_html/') || str_starts_with($file, (string) realpath(base_path()).'/')) {
            $this->warn('  Move the key file: it is inside a website or project folder. Keep it in a folder of its own beside them.');
        }

        if ((fileperms($file) & 0o077) !== 0) {
            $this->warn('  Other users of the server may be able to read the key file. Run "chmod 600" on it.');
        }
    }

    /** @param  Closure(): string  $test */
    private function try(string $what, Closure $test): bool
    {
        try {
            $this->line(str_pad($what, 20).'OK    '.$test());

            return true;
        } catch (SourceFailed $why) {
            $this->failed = true;
            $this->line(str_pad($what, 20).'FAILED  '.$why->getMessage().'.');

            if ($why->detail !== '') {
                $this->line('  It said: '.$why->detail);
            }

            return false;
        }
    }

    private function missing(string $what, string $keys): void
    {
        $this->line(str_pad($what, 20)."not connected: {$keys} is not set in .env (after changing .env, run \"php artisan optimize:clear\").");
    }
}
