<?php

namespace App\Console\Commands;

use App\Support\Dashboard\AdFigures;
use App\Support\Dashboard\BehaviourFigures;
use App\Support\Dashboard\DashboardRange;
use App\Support\Dashboard\SavedRanges;
use App\Support\Dashboard\SearchFigures;
use App\Support\Dashboard\Sources\Clarity;
use App\Support\Dashboard\Sources\GoogleAnalytics;
use App\Support\Dashboard\Sources\MetaAds;
use App\Support\Dashboard\Sources\SearchAccount;
use App\Support\Dashboard\VisitFigures;
use App\Support\System\TaskBudget;
use Illuminate\Console\Command;

/**
 * Keeps the dashboard's outside figures fresh, so the page never has to wait for them. A service that fails is left alone until the next run; the page shows the last
 * good figures and says so.
 */
class SyncDashboard extends Command
{
    protected $signature = 'dashboard:sync {--force : also ask again for what was tried a moment ago}';

    protected $description = 'Refresh the website dashboard\'s figures from Google Analytics, Microsoft Clarity, Meta Ads and Search Console (only what is due).';

    public function handle(): int
    {
        $until = TaskBudget::until();
        $force = (bool) $this->option('force');

        if (! GoogleAnalytics::configured()) {
            $this->line('Google Analytics: not connected.');
        } else {
            foreach (['today', '7d', '30d'] as $range) {
                // Under the 15 minutes between two runs, so a run is never "too early"; a failure is not repeated within one run.
                if (microtime(true) >= $until || ! $this->tell("Google Analytics, {$range}", VisitFigures::refresh(DashboardRange::make($range), $force ? 0 : 600))) {
                    break;
                }
            }
        }

        if (! Clarity::configured()) {
            $this->line('Microsoft Clarity: not connected.');
        } elseif (! BehaviourFigures::due()) {
            $this->line('Microsoft Clarity: already read today.');
        } elseif (microtime(true) + 2 * Clarity::TIMEOUT <= $until + 5) {
            // Only with time for its two calls; otherwise the next run does it.
            $this->tell('Microsoft Clarity', $force ? BehaviourFigures::refresh(0) : BehaviourFigures::refresh());
        }

        if (! MetaAds::configured()) {
            $this->line('Meta Ads: not connected.');
        } else {
            $this->ranges('Meta Ads', AdFigures::ranges(), ['today', '7d', '30d'], AdFigures::EVERY, 600, $until, $force);
        }

        $connection = SearchAccount::configured() ? SearchAccount::connection() : null;

        if ($connection === null) {
            $this->line('Search Console: not connected.');
        } elseif ($connection->ended_at !== null) {
            $this->line('Search Console: the connection has ended. Connect again on the dashboard\'s SEO tab.');
        } elseif ($this->ranges('Search Console', SearchFigures::ranges(), ['7d', '30d'], SearchFigures::EVERY, 3300, $until, $force)) {
            // Last, because it takes whatever time is left.
            $looked = SearchFigures::refreshIndex($until);
            $this->line('Search Console, pages in Google: '.($looked === null ? 'could not be read. "php artisan dashboard:check" says why.' : $looked.' looked up.'));
        }

        return self::SUCCESS;
    }

    /**
     * The usual ranges of a service that is not asked at every run.
     *
     * @param  list<string>  $names
     * @return bool false when it failed; then the rest waits for the next run too
     */
    private function ranges(string $service, SavedRanges $ranges, array $names, int $every, int $wait, float $until, bool $force): bool
    {
        foreach ($names as $name) {
            $range = DashboardRange::make($name);

            // A little under the full time, or a run a second early would put it off to the next one.
            if (! $force && ! $ranges->due($range, $every - 300)) {
                continue;
            }

            if (microtime(true) >= $until || ! $this->tell("{$service}, {$name}", $ranges->refresh($range, $force ? 0 : $wait))) {
                return false;
            }
        }

        return true;
    }

    private function tell(string $what, bool $worked): bool
    {
        $this->line($what.': '.($worked ? 'up to date.' : 'could not be read. "php artisan dashboard:check" says why.'));

        return $worked;
    }
}
