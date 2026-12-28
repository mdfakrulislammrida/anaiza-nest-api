<?php

namespace App\Console\Commands;

use App\Support\Dashboard\Sources\PageSpeed;
use App\Support\Dashboard\SpeedFigures;
use Illuminate\Console\Command;

/**
 * Has Google test how fast the shop is on a phone: one page per run, each page once a day. A task of its own because Google takes up to a minute for a page,
 * longer than `dashboard:sync` may work.
 */
class SpeedDashboard extends Command
{
    protected $signature = 'dashboard:speed {--all : test every page now, also when it was tested today}';

    protected $description = 'Refresh the website dashboard\'s page speed from Google PageSpeed (the next page that was not tested today).';

    public function handle(): int
    {
        if (! PageSpeed::configured()) {
            $this->line('PageSpeed: not connected.');

            return self::SUCCESS;
        }

        $due = SpeedFigures::due();
        $places = $this->option('all') ? array_keys(SpeedFigures::addresses()) : ($due === null ? [] : [$due]);

        if ($places === []) {
            $this->line('PageSpeed: every page was tested today, or tried less than an hour ago.');
        }

        foreach ($places as $place) {
            $worked = $this->option('all') ? SpeedFigures::refresh($place, 0) : SpeedFigures::refresh($place);
            $this->line('PageSpeed, '.SpeedFigures::addresses()[$place].': '.($worked ? 'tested.' : 'could not be tested. "php artisan dashboard:check" says why.'));
        }

        return self::SUCCESS;
    }
}
