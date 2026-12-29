<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\AuthorizesResourceAccess;
use App\Filament\Resources\OrderResource\Pages;
use App\Filament\Resources\OrderResource\RelationManagers;
use App\Filament\Support\ConversionActions;
use App\Filament\Support\CourierActions;
use App\Filament\Support\GiftCardActions;
use App\Filament\Support\MobileCards;
use App\Filament\Support\PaymentActions;
use App\Filament\Support\PlacedFilter;
use App\Filament\Support\PreorderActions;
use App\Models\BlockedContact;
use App\Models\CourierSetting;
use App\Models\Order;
use App\Models\ReviewRequestSetting;
use App\Models\ShippingZone;
use App\Models\User;
use App\Support\Contact;
use App\Support\Dhaka;
use App\Support\Reviews\ReviewRequests;
use App\Support\WalletPayments;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

class OrderResource extends Resource
{
    use AuthorizesResourceAccess;

    protected static ?string $model = Order::class;

    protected static ?string $navigationIcon = 'heroicon-o-shopping-cart';

    protected static ?string $navigationGroup = 'Sales';

    protected static string $permissionKey = 'orders.manage';

    public const STATUSES = [
        // An order for something not yet in stock, to be fulfilled later. Set by a person only; it sits before Pending in the flow.
        'preorder' => 'Pre-order',
        'pending' => 'Pending',
        'processing' => 'Processing',
        'shipped' => 'Shipped',
        'delivered' => 'Delivered',
        'cancelled' => 'Cancelled',
        // Set by a person, or by a courier reporting the parcel is coming back (Pathao Return, paid_return). Its stock waits for "Received back".
        'returned' => 'Returned',
    ];

    public const PAYMENT_METHODS = [
        'cod' => 'Cash on Delivery',
        'bkash' => 'bKash',
        'nagad' => 'Nagad',
        'rocket' => 'Rocket',
        'card' => 'Card',
    ];

    public const PAYMENT_STATUSES = WalletPayments::STATUSES;

    /** The status as the lists show it: a return waiting for "Received back" says so, and so does one received back. */
    public static function statusLabel(Order $order): string
    {
        if ($order->awaitingReturnReceipt()) {
            return 'Returned – not yet received';
        }

        if ($order->status === 'returned' && $order->return_received_at !== null) {
            return 'Returned – received back';
        }

        return self::STATUSES[$order->status] ?? $order->status;
    }

    public static function getNavigationBadge(): ?string
    {
        $waiting = Order::query()->where('payment_status', WalletPayments::AWAITING)->count();

        return $waiting > 0 ? (string) $waiting : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Payment to verify';
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Select::make('customer_id')
                    ->relationship('customer', 'name')
                    ->searchable()
                    ->preload()
                    ->required(),
                Forms\Components\Select::make('status')
                    ->options(self::STATUSES)
                    ->default('pending')
                    ->required(),
                Forms\Components\Placeholder::make('placed_on')
                    ->label('Placed on')
                    ->content(fn (?Order $record): string => Dhaka::format($record?->created_at).' (Dhaka time)')
                    ->visible(fn (?Order $record): bool => $record !== null),
                Forms\Components\Placeholder::make('order_times')
                    ->label('Times')
                    ->content(fn (?Order $record): HtmlString => self::timesHtml($record))
                    ->visible(fn (?Order $record): bool => $record !== null && self::times($record) !== []),
                Forms\Components\TextInput::make('courier_name')
                    ->label('Courier')
                    ->maxLength(100)
                    ->helperText('Shown in the "Order shipped" email and on the Track order page.'),
                Forms\Components\TextInput::make('tracking_number')
                    ->label('Tracking number')
                    ->maxLength(100),
                Forms\Components\Select::make('payment_method')
                    ->label('Payment Method')
                    ->options(self::PAYMENT_METHODS)
                    ->required(),
                Forms\Components\TextInput::make('subtotal')
                    ->label('Subtotal (BDT)')
                    ->required()
                    ->numeric()
                    ->minValue(0)
                    ->suffix('৳'),
                Forms\Components\Select::make('shipping_zone_id')
                    ->label('Shipping Zone')
                    ->relationship('shippingZone', 'name')
                    ->searchable()
                    ->preload()
                    ->live()
                    ->afterStateUpdated(function (?string $state, Forms\Set $set) {
                        if ($state && $zone = ShippingZone::find($state)) {
                            $set('delivery_fee', $zone->delivery_fee);
                        }
                    }),
                Forms\Components\TextInput::make('delivery_fee')
                    ->label('Delivery Fee (BDT)')
                    ->required()
                    ->numeric()
                    ->minValue(0)
                    ->suffix('৳'),
                Forms\Components\TextInput::make('total')
                    ->label('Total (BDT)')
                    ->required()
                    ->numeric()
                    ->minValue(0)
                    ->suffix('৳'),
                Forms\Components\TextInput::make('discount_amount')
                    ->label('Coupon discount (BDT)')
                    ->helperText(fn (?Order $record): string => $record?->coupon_code ? 'Code '.$record->coupon_code.'. Set by the shop when the order was placed.' : 'No coupon was used.')
                    ->numeric()
                    ->suffix('৳')
                    ->disabled()
                    ->dehydrated(false),
                Forms\Components\Section::make('Delivery details')
                    ->description('Who this order is for and where it goes, as the customer typed it when they ordered. It is kept on the order, so a later order never changes it. Correct it here if the customer asks.')
                    ->schema([
                        Forms\Components\TextInput::make('ship_name')->label('Name')->maxLength(255),
                        Forms\Components\TextInput::make('ship_phone')->label('Phone')->maxLength(30),
                        Forms\Components\TextInput::make('ship_email')->label('Email')->email()->maxLength(255),
                        Forms\Components\TextInput::make('ship_address')->label('Street address')->maxLength(500),
                        Forms\Components\TextInput::make('ship_thana')->label('Thana / area')->maxLength(60),
                        Forms\Components\TextInput::make('ship_district')->label('District')->maxLength(60),
                        Forms\Components\TextInput::make('ship_division')->label('Division')->maxLength(60),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
                Forms\Components\Textarea::make('gift_note')
                    ->label('Order notes')
                    ->columnSpanFull(),
                Forms\Components\Section::make('Payment')
                    ->description('Wallet payments are checked by hand: find the transaction ID in your bKash, Nagad or Rocket app, then use Mark verified or Mark failed at the top of this page. The status cannot be edited any other way.')
                    ->schema([
                        Forms\Components\TextInput::make('payment_status')
                            ->label('Payment status')
                            ->formatStateUsing(fn (?string $state): string => self::PAYMENT_STATUSES[$state] ?? (string) $state)
                            ->disabled()
                            ->dehydrated(false),
                        Forms\Components\TextInput::make('payment_sender_number')
                            ->label('Paid from')
                            ->disabled()
                            ->dehydrated(false),
                        Forms\Components\TextInput::make('payment_trx_id')
                            ->label('Transaction ID')
                            ->disabled()
                            ->dehydrated(false),
                        Forms\Components\Placeholder::make('payment_decision')
                            ->label('Decided')
                            ->content(fn (?Order $record): string => $record?->payment_verified_at
                                ? $record->payment_verified_at->timezone('Asia/Dhaka')->format('j M Y, g:i A').' by '.($record->verifiedBy?->name ?? 'a former admin')
                                : 'Not yet')
                            ->visible(fn (?Order $record): bool => $record !== null),
                        Forms\Components\Textarea::make('payment_note')
                            ->label('Payment note')
                            ->rows(2)
                            ->disabled()
                            ->dehydrated(false)
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->visible(fn (?Order $record): bool => $record !== null && $record->payment_method !== 'cod'),
                Forms\Components\Section::make('Courier')
                    ->description('Use Send to courier at the top of this page. The courier\'s reports are checked every 15 minutes and, for Steadfast, arrive by webhook; the history is below.')
                    ->schema([
                        Forms\Components\Placeholder::make('courier_summary')
                            ->hiddenLabel()
                            ->content(fn (?Order $record): HtmlString => self::courierSummary($record)),
                    ])
                    ->visible(fn (?Order $record): bool => $record !== null)
                    ->columnSpanFull(),
                Forms\Components\Toggle::make('is_gift')
                    ->label('This is a gift')
                    ->helperText('Ticked by the customer at checkout. Free, and it never changes the price.')
                    ->live(),
                Forms\Components\Textarea::make('gift_message')
                    ->label('Gift message')
                    ->rows(3)
                    ->maxLength(200)
                    ->live(debounce: 500)
                    ->helperText(fn (?string $state): string => mb_strlen($state ?? '').'/200 characters. This is what the gift card below prints (save the order after changing it).')
                    ->visible(fn (Forms\Get $get): bool => (bool) $get('is_gift'))
                    ->columnSpanFull(),
                GiftCardActions::section(),

                Forms\Components\Section::make('Marketing Attribution')
                    ->description('Captured from the checkout URL\'s UTM parameters at the time the order was placed -- read-only. Below them: whether the shop\'s server told Meta and TikTok about the sale.')
                    ->schema([
                        Forms\Components\Placeholder::make('purchase_sends')
                            ->label('Purchase sent to ad platforms')
                            ->content(fn (?Order $record): HtmlString => ConversionActions::summary($record))
                            ->visible(fn (?Order $record): bool => $record !== null)
                            ->columnSpanFull(),
                        Forms\Components\TextInput::make('landing_slug')
                            ->label('Landing page')
                            ->formatStateUsing(fn (?string $state): ?string => $state ? '/lp/'.$state : null)
                            ->placeholder('Not from a landing page')
                            ->disabled(),
                        Forms\Components\TextInput::make('utm_source')
                            ->label('Source')
                            ->disabled(),
                        Forms\Components\TextInput::make('utm_medium')
                            ->label('Medium')
                            ->disabled(),
                        Forms\Components\TextInput::make('utm_campaign')
                            ->label('Campaign')
                            ->disabled(),
                        Forms\Components\TextInput::make('utm_content')
                            ->label('Content')
                            ->disabled(),
                        Forms\Components\TextInput::make('utm_term')
                            ->label('Term')
                            ->disabled(),
                    ])
                    ->columns(2)
                    ->collapsed(fn (?Order $record): bool => ! ConversionActions::needsAttention($record))
                    ->columnSpanFull(),
            ]);
    }

    /**
     * What an order shows as a card on a phone: the number and time, the status, who it is for and their phone, how it is paid, the courier, the total.
     * (From 768 px up the table's own columns show instead.)
     *
     * @return list<array<string, mixed>>
     */
    public static function phoneCard(Order $order): array
    {
        $recipient = $order->recipient();
        $statusColor = match ($order->status) {
            'preorder' => 'preorder',
            'processing' => 'warning',
            'shipped' => 'info',
            'delivered' => 'success',
            'cancelled', 'returned' => 'danger',
            default => 'gray',
        };
        $paymentColor = match ($order->payment_status) {
            WalletPayments::AWAITING => 'warning',
            'verified' => 'success',
            'failed' => 'danger',
            default => 'gray',
        };
        $courier = $order->courier_booked_at === null
            ? 'Not sent to a courier'
            : trim((CourierSetting::COURIERS[$order->courier] ?? ucfirst((string) $order->courier)).' · '.($order->courier_status_text ?: 'Booked'));

        return [
            ['left' => [MobileCards::text('#'.$order->number(), ['strong' => true]), MobileCards::text(Dhaka::format($order->created_at), ['muted' => true])],
                'right' => [MobileCards::badge(self::statusLabel($order), $statusColor)]],
            ['left' => [MobileCards::text($recipient['name'] ?: '—', ['wrap' => true]), MobileCards::text($recipient['phone'], ['muted' => true])]],
            ['left' => [MobileCards::badge(self::PAYMENT_STATUSES[$order->payment_status] ?? (string) $order->payment_status, $paymentColor), MobileCards::text($courier, ['muted' => true, 'wrap' => true])],
                'right' => [MobileCards::text(MobileCards::taka($order->total), ['strong' => true])]],
        ];
    }

    /**
     * The times the order already carries, each only when it exists. The shop keeps no status history, so nothing is invented (there is no
     * "shipped" or "cancelled" time to show, only these). In Dhaka time.
     *
     * @return array<string, string>
     */
    public static function times(Order $order): array
    {
        $times = [
            'Placed' => $order->created_at,
            'Payment verified' => $order->payment_verified_at,
            'Sent to courier' => $order->courier_booked_at,
            'Delivered' => $order->delivered_at,
            'Cash collected' => $order->cod_collected_at,
            'Returned or cancelled by the courier' => $order->courier_returned_at,
            'Returned' => $order->returned_at,
            'Received back' => $order->return_received_at,
        ];

        return collect($times)->filter()->map(fn ($time): string => Dhaka::format($time))->all();
    }

    public static function timesHtml(?Order $order): HtmlString
    {
        if ($order === null) {
            return new HtmlString('');
        }

        $html = '<dl style="display:grid;grid-template-columns:max-content 1fr;gap:4px 16px">';
        foreach (self::times($order) as $label => $time) {
            $html .= '<dt style="color:#6b7280">'.e($label).'</dt><dd>'.e($time).'</dd>';
        }

        return new HtmlString($html.'</dl>');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns(MobileCards::columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('Order #')
                    ->sortable(),
                // When it was placed, in Dhaka time (the table keeps UTC; see AdminPanelProvider::boot).
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Placed')
                    ->dateTime()
                    ->sortable(),
                Tables\Columns\TextColumn::make('ship_name')
                    ->label('Customer')
                    ->state(fn (Order $record): ?string => $record->recipient()['name'])
                    ->searchable(['ship_name'])
                    ->placeholder('—')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state, Order $record): string => self::statusLabel($record))
                    // What a courier asks someone to look at (on hold, pickup cancelled or failed, partly delivered), under the status.
                    ->description(fn (Order $record): ?string => Order::COURIER_FLAGS[$record->courier_flag] ?? null)
                    ->color(fn (string $state): string => match ($state) {
                        'preorder' => 'preorder',
                        'pending' => 'gray',
                        'processing' => 'warning',
                        'shipped' => 'info',
                        'delivered' => 'success',
                        'cancelled', 'returned' => 'danger',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('source')
                    ->label('Origin')
                    ->badge()
                    ->color('info')
                    ->state(fn (Order $record): ?string => $record->isLegacy() ? 'Legacy' : null)
                    ->tooltip(fn (Order $record): ?string => $record->isLegacy() ? 'Brought over from the old site. History only: no emails, no courier, no review request.' : null),
                Tables\Columns\TextColumn::make('legacy_order_id')
                    ->label('Old order #')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('payment_status')
                    ->label('Payment')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => self::PAYMENT_STATUSES[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => match ($state) {
                        WalletPayments::AWAITING => 'warning',
                        'verified' => 'success',
                        'failed' => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),
                Tables\Columns\TextColumn::make('payment_trx_id')
                    ->label('Transaction ID')
                    ->searchable()
                    ->placeholder('—')
                    ->toggleable(),
                Tables\Columns\TextColumn::make('courier')
                    ->label('Courier')
                    ->formatStateUsing(fn (?string $state): string => CourierSetting::COURIERS[$state] ?? '')
                    ->description(fn (Order $record): ?string => $record->courier_booked_at === null ? null : ($record->courier_status_text ?: 'Booked'))
                    ->placeholder('Not sent')
                    ->badge()
                    ->color(fn (Order $record): string => $record->courier_returned_at !== null ? 'danger' : ($record->courier_booked_at !== null ? 'info' : 'gray'))
                    ->toggleable(),
                Tables\Columns\IconColumn::make('is_gift')
                    ->label('Gift')
                    ->boolean()
                    ->trueIcon('heroicon-o-gift')
                    ->falseIcon('')
                    ->trueColor('warning'),
                Tables\Columns\TextColumn::make('payment_method')
                    ->formatStateUsing(fn (string $state): string => self::PAYMENT_METHODS[$state] ?? $state)
                    ->badge(),
                Tables\Columns\TextColumn::make('landing_slug')
                    ->label('Landing page')
                    ->formatStateUsing(fn (?string $state): ?string => $state ? '/lp/'.$state : null)
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('utm_source')
                    ->label('UTM Source')
                    ->placeholder('Direct/organic')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('utm_medium')
                    ->label('UTM Medium')
                    ->placeholder('—')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('utm_campaign')
                    ->label('UTM Campaign')
                    ->placeholder('—')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('coupon_code')
                    ->label('Coupon')
                    ->placeholder('—')
                    ->description(fn (Order $record): ?string => $record->discount_amount > 0 ? '−৳'.number_format($record->discount_amount) : null)
                    ->searchable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('review_request')
                    ->label('Review asked')
                    ->state(fn (Order $record): string => match (true) {
                        $record->review_request_sent_at !== null => 'Email '.$record->review_request_sent_at->timezone('Asia/Dhaka')->format('j M'),
                        $record->review_whatsapp_clicked_at !== null => 'WhatsApp '.$record->review_whatsapp_clicked_at->timezone('Asia/Dhaka')->format('j M'),
                        default => '—',
                    })
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('shippingZone.name')
                    ->label('Shipping Zone')
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('total')
                    ->formatStateUsing(fn (int $state): string => '৳'.number_format($state))
                    ->sortable(),
                Tables\Columns\TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ], fn (Order $order): array => self::phoneCard($order)))
            ->filters([
                PlacedFilter::make(),
                Tables\Filters\SelectFilter::make('status')
                    ->options(self::STATUSES),
                GiftCardActions::filter(),
                Tables\Filters\TernaryFilter::make('is_preorder')
                    ->label('Pre-order orders')
                    ->placeholder('All orders')
                    ->trueLabel('Pre-orders only')
                    ->falseLabel('Without pre-orders'),
                Tables\Filters\SelectFilter::make('origin')
                    ->label('Origin')
                    ->options(['legacy' => 'Legacy (old site)', 'shop' => 'Made on this shop'])
                    ->query(fn ($query, array $data) => match ($data['value'] ?? null) {
                        'legacy' => $query->where('source', Order::SOURCE_LEGACY),
                        'shop' => $query->notLegacy(),
                        default => $query,
                    }),
                Tables\Filters\SelectFilter::make('payment_status')
                    ->label('Payment')
                    ->options(self::PAYMENT_STATUSES),
                Tables\Filters\SelectFilter::make('courier_state')
                    ->label('Courier')
                    ->options(['not_sent' => 'Not sent to a courier', 'booked' => 'Booked', 'returned' => 'Returned or cancelled by the courier', 'failed' => 'Booking failed'])
                    ->query(fn ($query, array $data) => match ($data['value'] ?? null) {
                        'not_sent' => $query->whereNull('courier_booked_at'),
                        'booked' => $query->whereNotNull('courier_booked_at'),
                        'returned' => $query->whereNotNull('courier_returned_at'),
                        'failed' => $query->whereNull('courier_booked_at')->whereNotNull('courier_last_error'),
                        default => $query,
                    }),
                // The Needs attention lines open the list with one of these.
                Tables\Filters\SelectFilter::make('attention')
                    ->label('Needs a look')
                    ->options(['not_received' => 'Returned – not yet received'] + Order::COURIER_FLAGS)
                    ->query(fn ($query, array $data) => match ($data['value'] ?? null) {
                        'not_received' => $query->awaitingReturnReceipt(),
                        'on_hold', 'pickup_problem', 'partial' => $query->courierFlagged($data['value']),
                        default => $query,
                    }),
                Tables\Filters\SelectFilter::make('payment_method')
                    ->label('Payment Method')
                    ->options(self::PAYMENT_METHODS),
                Tables\Filters\Filter::make('review_request_due')
                    ->label('Review request due')
                    ->toggle()
                    ->query(fn ($query) => ReviewRequests::scopeAwaiting($query, ReviewRequestSetting::current())),
                Tables\Filters\SelectFilter::make('landing_slug')
                    ->label('Landing page')
                    ->options(fn (): array => Order::query()
                        ->whereNotNull('landing_slug')
                        ->distinct()
                        ->orderBy('landing_slug')
                        ->pluck('landing_slug', 'landing_slug')
                        ->map(fn (string $slug): string => '/lp/'.$slug)
                        ->all()),
                Tables\Filters\SelectFilter::make('utm_source')
                    ->label('UTM Source')
                    ->options(fn (): array => Order::query()
                        ->whereNotNull('utm_source')
                        ->distinct()
                        ->orderBy('utm_source')
                        ->pluck('utm_source', 'utm_source')
                        ->all()),
                Tables\Filters\SelectFilter::make('utm_campaign')
                    ->label('UTM Campaign')
                    ->options(fn (): array => Order::query()
                        ->whereNotNull('utm_campaign')
                        ->distinct()
                        ->orderBy('utm_campaign')
                        ->pluck('utm_campaign', 'utm_campaign')
                        ->all()),
            ])
            // The same actions as ever in a line; on a phone one "Actions" menu holds them (MobileCards::actions).
            ->actions(MobileCards::actions(fn (): array => [
                Tables\Actions\EditAction::make(),
                CourierActions::send(Tables\Actions\Action::class),
                PaymentActions::verify(Tables\Actions\Action::class),
                PaymentActions::fail(Tables\Actions\Action::class),
                GiftCardActions::download(Tables\Actions\Action::class),
                PreorderActions::markReady(Tables\Actions\Action::class),
                PreorderActions::contact(Tables\Actions\Action::class),
                self::whatsappReviewAction(Tables\Actions\Action::class),
                self::blockPhoneAction(Tables\Actions\Action::class),
            ]))
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\BulkAction::make('changeStatus')
                        ->label('Change status')
                        ->icon('heroicon-o-arrow-path')
                        ->form([
                            Forms\Components\Select::make('status')
                                ->options(self::STATUSES)
                                ->required()
                                ->native(false)
                                ->helperText('Moving orders to Shipped, Delivered or Cancelled sends each customer that email, once per order.'),
                        ])
                        // Saved one order at a time, so each order's status email fires exactly as it does from its own page.
                        ->action(fn (Collection $records, array $data) => $records->each(fn (Order $order) => $order->update(['status' => $data['status']])))
                        ->deselectRecordsAfterCompletion(),
                    PreorderActions::markReadyBulk(),
                    GiftCardActions::bulk(),
                    CourierActions::bulk(Tables\Actions\BulkAction::class),
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    /** What the order page says about its courier booking, in plain words. */
    public static function courierSummary(?Order $order): HtmlString
    {
        if ($order === null || $order->courier_booked_at === null) {
            $html = '<p>Not sent to a courier yet.</p>';

            if ($order?->courier_last_error) {
                $html .= '<p style="color:#b91c1c;font-weight:600">The last try failed: '.e($order->courier_last_error).'</p><p>Nothing was saved from it. Use Send to courier to try again.</p>';
            }

            return new HtmlString($html);
        }

        $by = $order->courier_booked_by ? User::query()->find($order->courier_booked_by)?->name : null;
        $when = fn ($time): string => $time?->timezone('Asia/Dhaka')->format('j M Y, g:i A') ?? '—';
        $name = CourierSetting::COURIERS[$order->courier] ?? $order->courier;

        $rows = [
            'Booked' => e($name.', '.$when($order->courier_booked_at).($by ? ', by '.$by : ' (automatic)')),
            'Consignment' => e($order->courier_consignment_id ?: 'not received: open it in the courier\'s panel'),
            'Tracking code' => e($order->courier_tracking_code ?: '—').($order->courier_tracking_url ? ' &middot; <a href="'.e($order->courier_tracking_url).'" target="_blank" rel="noopener" style="text-decoration:underline">Open the courier\'s page</a>' : ''),
            'Courier says' => e(($order->courier_status_text ?: '—').($order->courier_status ? ' ('.$order->courier_status.')' : '')).', last checked '.e($when($order->courier_synced_at)),
            'Cash to collect' => e('৳'.number_format((int) $order->cod_amount_sent)).($order->cod_collected_at ? ', <strong>collected</strong> '.e($when($order->cod_collected_at)) : ''),
        ];

        $html = '<dl style="display:grid;grid-template-columns:max-content 1fr;gap:4px 16px">';
        foreach ($rows as $label => $value) {
            $html .= '<dt style="color:#6b7280">'.e($label).'</dt><dd>'.$value.'</dd>';
        }
        $html .= '</dl>';

        if ($order->courier_returned_at) {
            $html .= '<p style="color:#b91c1c;font-weight:600;margin-top:8px">Returned or cancelled by the courier ('.e($when($order->courier_returned_at)).').</p><p>Stock and refunds are not changed automatically: that is your decision.'
                .($order->awaitingReturnReceipt() ? ' Press "Received back" when the parcel is in your hands; only then does its stock go back.' : '').'</p>';
        }

        if ($order->courier_flag !== null && isset(Order::COURIER_FLAGS[$order->courier_flag])) {
            $html .= '<p style="color:#b45309;font-weight:600;margin-top:8px">'.e(Order::COURIER_FLAGS[$order->courier_flag]).' ('.e($when($order->courier_flag_at)).'). Nothing else was changed.</p>';
        }

        if ($order->courier_last_error) {
            $html .= '<p style="color:#b45309;margin-top:8px">'.e($order->courier_last_error).'</p>';
        }

        return new HtmlString($html);
    }

    /**
     * "Send WhatsApp review request": opens WhatsApp with the message and the review links ready (the click is recorded by
     * the shop). It is only offered for a delivered order with a phone number, while WhatsApp requests are switched on.
     *
     * @param  class-string<Tables\Actions\Action|Action>  $action
     */
    public static function whatsappReviewAction(string $action): Tables\Actions\Action|Action
    {
        return $action::make('whatsappReview')
            ->label('Send WhatsApp review request')
            ->icon('heroicon-o-chat-bubble-left-right')
            ->color('success')
            ->url(fn (?Order $record = null): ?string => $record ? route('orders.whatsapp-review', $record) : null)
            ->openUrlInNewTab()
            ->visible(fn (?Order $record = null): bool => $record !== null
                && $record->status === 'delivered'
                && filled($record->recipient()['phone'])
                && ReviewRequestSetting::current()->whatsapp_enabled);
    }

    /**
     * "Block this phone": no more online orders from this number (a fake or repeat cash on delivery order). The order itself
     * is left as it is.
     *
     * @param  class-string<Tables\Actions\Action|Action>  $action
     */
    public static function blockPhoneAction(string $action): Tables\Actions\Action|Action
    {
        return $action::make('blockPhone')
            ->label('Block this phone')
            ->icon('heroicon-o-no-symbol')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Block this phone number?')
            ->modalDescription('No further online orders will be taken from this number. Orders already placed are not touched. You can undo it under Sales > Blocked buyers.')
            ->visible(fn (?Order $record = null): bool => $record !== null
                && filled($record->recipient()['phone'])
                && Contact::phone((string) $record->recipient()['phone']) !== null)
            ->action(function (Order $record): void {
                $block = BlockedContact::query()->firstOrCreate(
                    ['kind' => BlockedContact::PHONE, 'value' => BlockedContact::normalise(BlockedContact::PHONE, (string) $record->recipient()['phone'])],
                    ['note' => 'From order #'.$record->id, 'created_by' => Auth::id()],
                );

                Notification::make()->success()
                    ->title($block->wasRecentlyCreated ? 'This phone number is blocked' : 'This phone number was already blocked')
                    ->send();
            });
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\ItemsRelationManager::class,
            RelationManagers\CourierEventsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrders::route('/'),
            'create' => Pages\CreateOrder::route('/create'),
            'edit' => Pages\EditOrder::route('/{record}/edit'),
        ];
    }
}
