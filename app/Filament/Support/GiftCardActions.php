<?php

namespace App\Filament\Support;

use App\Models\Order;
use App\Support\GiftCard\GiftCard;
use App\Support\GiftCard\GiftCardRenderer;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Tables;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The gift-note card in the admin: the preview on the order page, the download buttons, the "Has gift note" filter and the bulk download.
 * Every card is made from the stored gift message when it is asked for; nothing is written to the order. The old "Print gift note" page is gone:
 * its address now sends to the card (GiftNoteController), so the card is the only look a gift note has.
 */
final class GiftCardActions
{
    public static function hasCard(?Order $order): bool
    {
        return $order !== null && GiftCard::forOrder($order) !== null;
    }

    /** "Download card (PDF)" on the order page or a table row. */
    public static function download(string $class): mixed
    {
        return $class::make('downloadGiftCard')
            ->label('Download gift card')
            ->icon('heroicon-o-gift')
            ->color('gray')
            ->url(fn (Order $record): string => route('orders.gift-card', ['order' => $record, 'download' => 1]))
            ->visible(fn (Order $record): bool => self::hasCard($record));
    }

    /** One A6 PDF with a card per page, in the order the table shows; orders without a gift message are skipped and counted. */
    public static function bulk(): Tables\Actions\BulkAction
    {
        return Tables\Actions\BulkAction::make('downloadGiftCards')
            ->label('Download gift cards (PDF)')
            ->icon('heroicon-o-gift')
            ->action(function (Collection $records): ?StreamedResponse {
                $cards = [];
                $skipped = 0;

                foreach ($records as $order) {
                    $card = GiftCard::forOrder($order);
                    $card === null ? $skipped++ : $cards[] = $card;
                }

                $skippedText = $skipped === 0 ? '' : ($skipped === 1 ? '1 order had no gift message and was skipped.' : "{$skipped} orders had no gift message and were skipped.");

                if ($cards === []) {
                    Notification::make()->title('No gift cards to make')->body($skippedText ?: 'None of these orders has a gift message.')->warning()->send();

                    return null;
                }

                try {
                    $result = app(GiftCardRenderer::class)->render($cards);
                } catch (\Throwable $e) {
                    Log::warning('Gift cards could not be made.', ['orders' => $records->count(), 'error' => $e::class]);
                    Notification::make()->title('The gift cards could not be made')->body('Try again with fewer orders, or open each order.')->danger()->send();

                    return null;
                }

                $tooLong = collect($result['layouts'])->filter(fn ($layout) => $layout->warning() !== null)->count();
                $body = trim(implode(' ', array_filter([
                    count($cards) === 1 ? '1 card.' : count($cards).' cards, one per page.',
                    $skippedText,
                    $tooLong > 0 ? "{$tooLong} card(s) could not show the whole message; open those orders to see why." : '',
                ])));

                Notification::make()->title('Gift cards ready')->body($body)->success()->send();

                $pdf = $result['pdf'];

                return response()->streamDownload(fn () => print ($pdf), GiftCardRenderer::bulkFilename(), [
                    'Content-Type' => 'application/pdf',
                    'Cache-Control' => 'private, no-store',
                ]);
            })
            ->deselectRecordsAfterCompletion();
    }

    public static function filter(): Tables\Filters\Filter
    {
        return Tables\Filters\Filter::make('has_gift_note')
            ->label('Has gift note')
            ->toggle()
            ->query(fn (Builder $query): Builder => self::scope($query));
    }

    /** Orders that get a card: marked as a gift, with a message that is not blank. */
    public static function scope(Builder $query): Builder
    {
        return $query->where('is_gift', true)->whereNotNull('gift_message')->whereRaw("trim(gift_message) <> ''");
    }

    /** The "Gift note card" section on the order page: the card as it prints, a warning if the message does not fit, and the download button. */
    public static function section(): Forms\Components\Section
    {
        return Forms\Components\Section::make('Gift note card')
            ->description('The customer\'s gift message on the Anaiza Nest card (A6), ready to print and put in the gift box. It shows the saved message: save the order after changing it.')
            ->schema([
                Forms\Components\Placeholder::make('gift_card_preview')
                    ->hiddenLabel()
                    ->content(fn (?Order $record): HtmlString => self::preview($record)),
            ])
            ->headerActions([
                Forms\Components\Actions\Action::make('downloadGiftCardPdf')
                    ->label('Download card (PDF)')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->url(fn (?Order $record): ?string => $record ? route('orders.gift-card', ['order' => $record, 'download' => 1]) : null),
            ])
            ->visible(fn (?Order $record): bool => self::hasCard($record))
            ->collapsible()
            ->columnSpanFull();
    }

    public static function preview(?Order $order): HtmlString
    {
        $card = $order ? GiftCard::forOrder($order) : null;

        if ($card === null) {
            return new HtmlString('<p>No gift message on this order.</p>');
        }

        $warning = null;
        $size = null;

        try {
            // How the card lays out depends only on the message and the From name, so it is worked out once per pair (their hash is the key, not the text).
            $key = 'giftcard-layout:v2:'.hash('sha256', $card->message."\0".$card->from);
            [$size, $warning] = Cache::remember($key, now()->addDay(), function () use ($card): array {
                $layout = app(GiftCardRenderer::class)->layout($card);

                return [$layout->fontSize, $layout->warning()];
            });
        } catch (\Throwable $e) {
            Log::warning('Gift card preview could not be laid out.', ['order' => $order->number(), 'error' => $e::class]);
            $warning = 'The card could not be made just now. Try the download button again in a moment.';
        }

        $src = e(route('orders.gift-card', ['order' => $order]).'#toolbar=0&navpanes=0&view=Fit');
        $html = '<div style="display:flex;flex-wrap:wrap;gap:16px;align-items:flex-start">'
            .'<iframe src="'.$src.'" title="Gift note card" loading="lazy" style="width:262px;height:370px;border:1px solid #e5e0d6;border-radius:4px;background:#f6f1e7"></iframe>'
            .'<div style="flex:1;min-width:200px;font-size:14px;line-height:1.5">';

        if ($warning !== null) {
            $html .= '<p style="color:#b45309;font-weight:600;margin:0 0 8px">'.e($warning).'</p>';
        }

        if ($size !== null) {
            $html .= '<p style="margin:0">Printed at '.e(rtrim(rtrim(number_format($size, 1), '0'), '.')).' pt on A6 (105 x 148 mm). Print at 100% ("actual size"), no scaling.</p>';
        }

        return new HtmlString($html.'</div></div>');
    }
}
