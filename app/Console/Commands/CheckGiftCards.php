<?php

namespace App\Console\Commands;

use App\Filament\Support\GiftCardActions;
use App\Models\Order;
use App\Support\GiftCard\GiftCard;
use App\Support\GiftCard\GiftCardRenderer;
use Illuminate\Console\Command;

/**
 * Read-only: makes the gift card of every order that has a gift message, into a temporary file that is deleted straight away, and reports how many
 * worked, which did not fit on one card (or had characters the card fonts cannot print) and which failed. Nothing in the database is changed and
 * the messages themselves are never printed or logged; only order numbers are.
 */
class CheckGiftCards extends Command
{
    protected $signature = 'giftcards:check';

    protected $description = 'Make the gift card of every order with a gift message (read-only) and report any that are too long or fail';

    public function handle(GiftCardRenderer $renderer): int
    {
        $rendered = 0;
        $warned = [];
        $failed = [];
        $withEmoji = 0;
        $emojiWhole = 0;

        GiftCardActions::scope(Order::query())->orderBy('id')->chunkById(100, function ($orders) use ($renderer, &$rendered, &$warned, &$failed, &$withEmoji, &$emojiWhole): void {
            foreach ($orders as $order) {
                $card = GiftCard::forOrder($order);

                if ($card === null) {
                    continue;
                }

                $file = tempnam(sys_get_temp_dir(), 'giftcard-');

                try {
                    $result = $renderer->render([$card]);
                    file_put_contents($file, $result['pdf']);

                    if (filesize($file) < 1000 || ! str_starts_with((string) file_get_contents($file, false, null, 0, 5), '%PDF-')) {
                        throw new \RuntimeException('not a PDF');
                    }

                    $rendered++;
                    $layout = $result['layouts'][0];

                    // A note "has emoji" when the card drew one or had to leave a symbol out; it is whole when nothing was left out.
                    if ($layout->emoji !== [] || $layout->leftOut !== []) {
                        $withEmoji++;
                        if ($layout->leftOut === []) {
                            $emojiWhole++;
                        }
                    }

                    if ($layout->tooLong) {
                        $warned[] = $order->number().' (too long)';
                    } elseif ($layout->leftOut !== []) {
                        $warned[] = $order->number().' ('.count($layout->leftOut).' symbol(s) left out)';
                    }
                } catch (\Throwable $e) {
                    $failed[] = $order->number().' ('.$e::class.')';
                } finally {
                    @unlink($file);
                }
            }
        });

        $this->info("Gift cards made: {$rendered}");
        $this->line("With emoji: {$withEmoji}, of which every emoji printed: {$emojiWhole}");
        $this->line('Not shown whole (too long, or a symbol left out): '.count($warned).($warned === [] ? '' : ' -> '.implode(', ', $warned)));
        $this->line('Failed: '.count($failed).($failed === [] ? '' : ' -> '.implode(', ', $failed)));

        if ($rendered === 0 && $failed === []) {
            $this->line('No order has a gift message yet.');
        }

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }
}
