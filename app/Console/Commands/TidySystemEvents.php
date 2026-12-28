<?php

namespace App\Console\Commands;

use App\Support\Dashboard\ShopCounts;
use App\Support\Dashboard\Sources\Snapshots;
use App\Support\Dhaka;
use App\Support\System\SystemEvents;
use Illuminate\Console\Command;

class TidySystemEvents extends Command
{
    protected $signature = 'system:tidy {--days=90 : how many days of notes to keep}';

    protected $description = 'Remove old system notes (failed emails, failed backups) and daily counts over two years old, and saved dashboard figures nobody needs any more.';

    public function handle(): int
    {
        $removed = SystemEvents::prune(max(7, (int) $this->option('days')));

        $this->line("Removed {$removed} old system note(s).");
        $this->line('Removed '.ShopCounts::prune().' old daily count(s).');
        $this->line('Removed '.Snapshots::prune(Dhaka::day(now()->subDays(ShopCounts::KEEP_DAYS))).' old saved figure(s) of the dashboard.');

        return self::SUCCESS;
    }
}
