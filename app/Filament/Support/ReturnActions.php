<?php

namespace App\Filament\Support;

use App\Models\Order;
use App\Support\Courier\ReturnReceipt;
use Filament\Forms\Components\Fieldset;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/**
 * "Received back": the one way a returned order's stock goes back. A person counts what came back, line by line, and how much of it is damaged;
 * only what came back undamaged is put back into stock. Nothing about money changes (see ReturnReceipt).
 *
 * @template TAction of \Filament\Actions\Action|\Filament\Tables\Actions\Action
 */
final class ReturnActions
{
    /**
     * @param  class-string<TAction>  $actionClass
     * @return TAction
     */
    public static function receive(string $actionClass)
    {
        return $actionClass::make('receiveReturn')
            ->label('Received back')
            ->icon('heroicon-o-archive-box-arrow-down')
            ->color('warning')
            ->visible(fn (?Order $record = null): bool => $record !== null && $record->status === 'returned' && $record->return_received_at === null && ! $record->isLegacy())
            ->modalHeading('Received back')
            ->modalDescription('Count what is in your hands. Only pieces that came back and are not damaged go back into stock. No money, refund or courier charge is recorded. This can be done once.')
            ->modalSubmitActionLabel('Put back into stock')
            ->form(fn (?Order $record = null): array => $record === null ? [] : [
                ...$record->items()->orderBy('id')->get()->map(fn ($item) => Fieldset::make($item->product_name.($item->variant_name ? " ({$item->variant_name}: {$item->variant_value})" : '').' × '.$item->quantity)
                    ->schema([
                        TextInput::make("lines.{$item->id}.received")
                            ->label('Came back')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue($item->quantity)
                            ->default($item->quantity)
                            ->required()
                            ->live(onBlur: true),
                        TextInput::make("lines.{$item->id}.damaged")
                            ->label('Of these, damaged (not put back)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(fn (Get $get): int => max(0, (int) $get("lines.{$item->id}.received")))
                            ->default(0)
                            ->required(),
                        ...($item->is_preorder ? [Placeholder::make("lines.{$item->id}.preorder")->hiddenLabel()->content('A pre-order line took no stock when it was ordered, so it puts none back. Count it in by hand if it is now stock.')->columnSpanFull()] : []),
                    ])
                    ->columns(2))->all(),
                Textarea::make('note')->label('Note (optional)')->rows(2)->maxLength(300),
            ])
            ->action(function (Order $record, array $data): void {
                try {
                    $result = ReturnReceipt::receive($record, $data['lines'] ?? [], Auth::user(), $data['note'] ?? null);
                } catch (InvalidArgumentException $e) {
                    Notification::make()->danger()->title('Not received back')->body($e->getMessage())->send();

                    return;
                }

                Notification::make()->success()->title('Received back')
                    ->body($result['restocked'].' piece(s) put back into stock'.($result['damaged'] > 0 ? ', '.$result['damaged'].' damaged (not put back)' : '').'.'
                        .($result['notes'] !== [] ? ' '.implode(' ', $result['notes']) : ''))
                    ->send();
            });
    }
}
