<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Filament\Resources\OrderResource;
use App\Filament\Support\ConversionActions;
use App\Filament\Support\CourierActions;
use App\Filament\Support\GiftCardActions;
use App\Filament\Support\MobileCards;
use App\Filament\Support\PaymentActions;
use App\Filament\Support\PreorderActions;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditOrder extends EditRecord
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        // The same buttons in a line as ever; on a phone Send to courier, Sync now, Mark verified and Download invoice stay as full-width
        // buttons and everything else is in one "More" menu (MobileCards::pageActions).
        return MobileCards::pageActions(fn (): array => $this->allHeaderActions(), ['sendToCourier', 'syncCourierNow', 'markPaymentVerified', 'downloadInvoice']);
    }

    /** @return array<int, Actions\Action|Actions\ActionGroup> */
    private function allHeaderActions(): array
    {
        return [
            CourierActions::send(Actions\Action::class)->record($this->record)->after(fn () => $this->refreshFormData(['status'])),
            CourierActions::syncNow(Actions\Action::class)->record($this->record)->after(fn () => $this->refreshFormData(['status'])),
            PreorderActions::markReady(Actions\Action::class)->record($this->record)->after(fn () => $this->refreshFormData(['status'])),
            PreorderActions::contact(Actions\Action::class)->record($this->record),
            PreorderActions::cancel(Actions\Action::class)->record($this->record)->after(fn () => $this->refreshFormData(['status'])),
            PaymentActions::verify(Actions\Action::class)->record($this->record)->after(fn () => $this->refreshPaymentFields()),
            PaymentActions::fail(Actions\Action::class)->record($this->record)->after(fn () => $this->refreshPaymentFields()),
            ConversionActions::resend(Actions\Action::class)->record($this->record),
            OrderResource::whatsappReviewAction(Actions\Action::class)->record($this->record),
            OrderResource::blockPhoneAction(Actions\Action::class)->record($this->record),
            Actions\Action::make('downloadInvoice')
                ->label('Download invoice')
                ->icon('heroicon-o-arrow-down-tray')
                ->url(fn (): string => route('orders.invoice', $this->record))
                ->visible(fn (): bool => ! $this->record->isLegacy()),
            Actions\Action::make('printGiftNote')
                ->label('Print gift note')
                ->icon('heroicon-o-printer')
                ->url(fn (): string => route('orders.gift-note', $this->record))
                ->openUrlInNewTab()
                ->visible(fn (): bool => (bool) $this->record->is_gift),
            GiftCardActions::download(Actions\Action::class)->record($this->record),
            Actions\DeleteAction::make(),
        ];
    }

    /**
     * The read-only payment fields are form state, so they are re-read after a decision to show the new status.
     */
    private function refreshPaymentFields(): void
    {
        $this->refreshFormData(['payment_status', 'payment_note']);
    }
}
