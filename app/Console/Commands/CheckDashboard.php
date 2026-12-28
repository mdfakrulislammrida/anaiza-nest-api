<?php

namespace App\Console\Commands;

use App\Support\Dashboard\DashboardRange;
use App\Support\Dashboard\Sources\Clarity;
use App\Support\Dashboard\Sources\GoogleAccount;
use App\Support\Dashboard\Sources\GoogleAnalytics;
use App\Support\Dashboard\Sources\SourceFailed;
use App\Support\Dhaka;
use Closure;
use Illuminate\Console\Command;

/** Tries each connection of the dashboard once, for the person who has just added a key. Says what is wrong and what to do, never what the key is. */
class CheckDashboard extends Command
{
    protected $signature = 'dashboard:check';

    protected $description = 'Try the website dashboard\'s connections (Google Analytics, Microsoft Clarity). Only reads; never prints a key.';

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
