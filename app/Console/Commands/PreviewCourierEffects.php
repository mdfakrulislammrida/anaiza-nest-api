<?php

namespace App\Console\Commands;

use App\Models\CourierStatusMap;
use App\Support\Courier\CourierEffectPreview;
use App\Support\Courier\CourierStatusApplier;
use Illuminate\Console\Command;

class PreviewCourierEffects extends Command
{
    protected $signature = 'couriers:preview-effects
        {--apply : Make the changes listed (asks first). Without it nothing is written.}
        {--notify : With --apply, also send the customer emails for old news (more than 24 hours old). Normally none is sent.}
        {--only= : Only orders whose courier status is one of these, comma separated (for example: Return,paid_return), worked out again under the current mapping}';

    protected $description = 'List the orders the courier status mapping would change (a dry run), or change them with --apply';

    public function handle(): int
    {
        // --only: just the orders with one of these courier statuses (any spelling), so one kind of status can be looked at and applied on its own.
        // Those are worked out again under today's mapping, even where they were worked out back when the status still meant nothing.
        $only = array_values(array_filter(array_map(fn (string $status): string => CourierStatusMap::normalise($status), explode(',', (string) $this->option('only')))));
        $rows = CourierEffectPreview::rows((bool) $this->option('notify'), $only);

        if ($only !== []) {
            $rows = array_values(array_filter($rows, fn (array $row): bool => in_array(CourierStatusMap::normalise($row['courier_status']), $only, true)));
        }

        if ($rows === []) {
            $this->info('No order would change under the current mapping.');

            return self::SUCCESS;
        }

        $this->table(
            ['Order', 'Courier', 'Consignment', 'Courier status', 'Order now', 'Order would become', 'Cash recorded', 'Email', 'SMS', 'Armed'],
            array_map(fn (array $row): array => [
                $row['number'], $row['courier'], $row['consignment'], $row['courier_status'], $row['status'], $row['new_status'],
                $row['cash'] ? 'yes' : 'no', $row['email'], $row['sms'], $row['armed'] ? 'yes' : 'no (acts only when armed)',
            ], $rows),
        );
        $this->line(count($rows).' order(s) would change.');

        if (! $this->option('apply')) {
            $this->line('Nothing was changed. Run with --apply to make these changes (it asks first).');

            return self::SUCCESS;
        }

        if (! $this->confirm('Change these '.count($rows).' order(s) now?')) {
            $this->line('Nothing was changed.');

            return self::SUCCESS;
        }

        $done = 0;

        foreach ($rows as $row) {
            try {
                CourierStatusApplier::apply($row['order'], $row['courier'], $row['courier_status'], 'preview', null, true, (bool) $this->option('notify'));
                $done++;
            } catch (\Throwable $e) {
                $this->error('Order '.$row['number'].' could not be changed ('.get_class($e).').');
            }
        }

        $this->info("{$done} order(s) changed.");

        return self::SUCCESS;
    }
}
