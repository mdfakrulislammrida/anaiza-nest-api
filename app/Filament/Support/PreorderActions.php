<?php

namespace App\Filament\Support;

use App\Models\Order;
use App\Support\Preorder;
use App\Support\System\SystemEvents;
use App\Support\WhatsApp;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Actions\BulkAction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

/**
 * What the owner does with a pre-order, by hand: mark it ready when the goods have arrived, contact the customer (nothing is sent automatically: the owner
 * copies the text or opens WhatsApp), or cancel it (its units are free again). Marking ready moves the order to Processing and notes who and when in the system
 * event log; it does NOT touch stock (the owner sets the product's stock by hand when the goods arrive, as for any delivery).
 *
 * @template TAction of \Filament\Actions\Action|\Filament\Tables\Actions\Action
 */
final class PreorderActions
{
    /** Still waiting for the goods: the only orders these actions apply to. */
    public static function waiting(?Order $order): bool
    {
        return $order !== null && $order->is_preorder && $order->status === Preorder::STATUS;
    }

    /**
     * @param  class-string<TAction>  $actionClass
     * @return TAction
     */
    public static function markReady(string $actionClass)
    {
        return $actionClass::make('markPreorderReady')
            ->label('Mark ready')
            ->icon('heroicon-o-check-badge')
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('Mark this pre-order as ready?')
            ->modalDescription(self::readyText())
            ->modalSubmitActionLabel('Mark ready')
            ->visible(fn (?Order $record = null): bool => self::waiting($record))
            ->action(function (Order $record): void {
                self::ready($record);

                Notification::make()->success()->title('Marked ready')->body('The order is now Processing. Nothing was sent to the customer: use "Contact customer".')->send();
            });
    }

    public static function markReadyBulk()
    {
        return BulkAction::make('markPreordersReady')
            ->label('Mark ready (pre-orders)')
            ->icon('heroicon-o-check-badge')
            ->requiresConfirmation()
            ->modalHeading('Mark the selected pre-orders as ready?')
            ->modalDescription(self::readyText())
            ->modalSubmitActionLabel('Mark ready')
            ->action(function (Collection $records): void {
                $done = 0;

                foreach ($records as $order) {
                    if (self::waiting($order)) {
                        self::ready($order);
                        $done++;
                    }
                }

                Notification::make()->success()->title($done.' pre-order'.($done === 1 ? '' : 's').' marked ready')
                    ->body($done < $records->count() ? ($records->count() - $done).' selected order(s) were not waiting pre-orders and were left alone.' : 'Nothing was sent to the customers.')
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * "Contact customer": the text to send and a WhatsApp link with it filled in. Nothing is sent from here.
     *
     * @param  class-string<TAction>  $actionClass
     * @return TAction
     */
    public static function contact(string $actionClass)
    {
        return $actionClass::make('contactPreorderCustomer')
            ->label('Contact customer')
            ->icon('heroicon-o-chat-bubble-left-right')
            ->color('success')
            ->modalHeading('Contact the customer about this pre-order')
            ->modalDescription('Nothing is sent from here. Copy the text, or open WhatsApp with it ready to send.')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->form(fn (Order $record): array => [
                Textarea::make('message')
                    ->label('Message (select and copy)')
                    ->default(self::message($record))
                    ->rows(6)
                    ->readOnly()
                    ->dehydrated(false)
                    ->extraInputAttributes(['onclick' => 'this.select()']),
                Placeholder::make('link')
                    ->label('')
                    ->content(fn (): HtmlString => ($link = self::whatsappLink($record)) !== null
                        ? new HtmlString('<a href="'.e($link).'" target="_blank" rel="noopener" style="font-weight:600;text-decoration:underline">Open WhatsApp with this message</a>')
                        : new HtmlString('<span>This order has no phone number the shop can use for WhatsApp.</span>')),
            ])
            ->visible(fn (?Order $record = null): bool => $record !== null && $record->is_preorder);
    }

    /**
     * @param  class-string<TAction>  $actionClass
     * @return TAction
     */
    public static function cancel(string $actionClass)
    {
        return $actionClass::make('cancelPreorder')
            ->label('Cancel pre-order')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Cancel this pre-order?')
            ->modalDescription('The order is cancelled and its units can be pre-ordered again. As with any cancelled order, the customer receives the "cancelled" email.')
            ->modalSubmitActionLabel('Cancel the pre-order')
            ->visible(fn (?Order $record = null): bool => self::waiting($record))
            ->action(function (Order $record): void {
                $record->update(['status' => 'cancelled']);
                SystemEvents::record('preorder_cancelled', 'Pre-order #'.$record->id.' cancelled by '.self::who().'.', 'info');

                Notification::make()->success()->title('Pre-order cancelled')->send();
            });
    }

    /** The text for the customer. Plain and warm; it names the goods, says it is cash on delivery, and promises nothing it cannot keep. */
    public static function message(Order $order): string
    {
        $order->loadMissing('items');
        $recipient = $order->recipient();
        $name = trim((string) ($recipient['name'] ?? ''));
        $goods = $order->items->where('is_preorder', true)->map(fn ($line): string => $line->quantity > 1 ? "{$line->quantity} x {$line->product_name}" : $line->product_name)->implode(', ');
        $total = '৳'.number_format((int) $order->total);

        return 'Hello'.($name !== '' ? " {$name}" : '').", this is Anaiza Nest. Good news: your pre-order of {$goods} has arrived. "
            ."We will deliver it to you and you pay cash on delivery ({$total} in all, delivery included). May we confirm a good time to send it?";
    }

    public static function whatsappLink(Order $order): ?string
    {
        return WhatsApp::link($order->recipient()['phone'] ?? null, self::message($order));
    }

    private static function ready(Order $order): void
    {
        $order->update(['status' => Preorder::READY_STATUS]);
        SystemEvents::record('preorder_ready', 'Pre-order #'.$order->id.' marked ready by '.self::who().' on '.now()->format('j M Y H:i').'.', 'info');
    }

    private static function who(): string
    {
        return Auth::user()?->name ?: 'an admin';
    }

    private static function readyText(): string
    {
        return 'The order moves to Processing so it can be handled and sent. Nothing is sent to the customer (use "Contact customer"). Stock is not changed: when the goods arrive, set the product\'s stock by hand, leaving out the units already pre-ordered.';
    }
}
