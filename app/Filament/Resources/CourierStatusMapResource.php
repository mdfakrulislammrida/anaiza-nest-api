<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\AuthorizesResourceAccess;
use App\Filament\Resources\CourierStatusMapResource\Pages;
use App\Filament\Support\MobileCards;
use App\Models\CourierSetting;
use App\Models\CourierStatusMap;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * What each status a courier reports means for an order, in one table you can read and change. A status we have not seen
 * before is added here, as "Unknown status", the first time it arrives.
 */
class CourierStatusMapResource extends Resource
{
    use AuthorizesResourceAccess;

    protected static ?string $model = CourierStatusMap::class;

    protected static ?string $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static ?string $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'Courier statuses';

    protected static ?string $modelLabel = 'courier status';

    protected static ?string $slug = 'courier-statuses';

    protected static string $permissionKey = 'integration_settings.manage';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('courier')->options(CourierSetting::COURIERS)->required()->native(false),
            Forms\Components\TextInput::make('courier_status')
                ->label('Status as the courier writes it')
                ->required()->maxLength(120)
                ->unique(ignoreRecord: true, modifyRuleUsing: fn ($rule, Forms\Get $get) => $rule->where('courier', $get('courier'))),
            Forms\Components\TextInput::make('stage')
                ->label('What it means (shown on the order, and to the customer in plain words)')
                ->required()->maxLength(80)
                ->helperText('For example Picked up, On its way, Delivered, On hold.'),
            Forms\Components\Select::make('effect')
                ->label('What it does to the order')
                ->options(CourierStatusMap::EFFECTS)
                ->required()->native(false)->default('none')
                ->helperText('Delivered only works on a status marked Final. Returned or cancelled flags the order and tells you; it never puts stock back and never refunds.'),
            Forms\Components\Toggle::make('is_final')
                ->label('Final: the parcel will not change after this')
                ->helperText('Checking stops after a final status. Mark only the courier\'s own confirmed endings, never a rider\'s word that is still waiting for approval.'),
            Forms\Components\Toggle::make('marks_cod_collected')
                ->label('The cash on delivery was collected')
                // Kept for the record only: no courier status records cash collected (December 2026), so this cannot be switched on.
                ->disabled()
                ->dehydrated(false)
                ->helperText('Off for every status: a courier status never records cash, a COD amount or a courier charge. Record money yourself.'),
            Forms\Components\Toggle::make('armed')
                ->label('Acts on orders')
                ->default(true)
                ->helperText('Off: the status is shown on the order with its meaning, but changes nothing. The ready-made Pathao statuses start off; use Arm Pathao statuses once you have looked at the orders they would change (php artisan couriers:preview-effects).'),
            Forms\Components\TextInput::make('rank')
                ->label('Order of events (higher is later)')
                ->numeric()->minValue(0)->maxValue(1000)
                ->helperText('A report with a lower number than the one on the order is ignored, so a parcel never goes backwards. Leave blank to keep the current position.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return MobileCards::phone($table
            ->defaultSort('rank')
            ->paginated([25, 50])
            ->columns([
                Tables\Columns\TextColumn::make('courier')->formatStateUsing(fn (string $state): string => CourierSetting::COURIERS[$state] ?? $state)->sortable(),
                Tables\Columns\TextColumn::make('courier_status')->label('Status')->searchable()->fontFamily('mono'),
                Tables\Columns\TextColumn::make('stage')->label('Means')->wrap(),
                Tables\Columns\TextColumn::make('effect')->formatStateUsing(fn (string $state): string => CourierStatusMap::EFFECTS[$state] ?? $state)->badge()->color(fn (string $state): string => match ($state) {
                    'delivered' => 'success',
                    'returned', 'return' => 'danger',
                    'partial', 'hold', 'pickup_problem' => 'warning',
                    default => 'gray',
                }),
                Tables\Columns\IconColumn::make('is_final')->label('Final')->boolean(),
                Tables\Columns\IconColumn::make('marks_cod_collected')->label('Cash')->boolean(),
                Tables\Columns\IconColumn::make('armed')->label('Acts')->boolean()->tooltip('Off: shown on the order, changes nothing'),
                Tables\Columns\TextColumn::make('rank')->sortable()->placeholder('—'),
                Tables\Columns\TextColumn::make('seen_count')->label('Seen')->sortable(),
                Tables\Columns\TextColumn::make('last_seen_at')->label('Last seen')->since()->placeholder('never'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('courier')->options(CourierSetting::COURIERS),
                Tables\Filters\Filter::make('unmapped')->label('Not mapped yet')->toggle()->query(fn ($query) => $query->where('stage', 'like', 'Unknown status%')),
            ])
            ->actions(MobileCards::actions(fn (): array => [Tables\Actions\EditAction::make()]))
            ->emptyStateHeading('No statuses yet')
            ->emptyStateDescription('Statuses appear here as the couriers report them.'), fn ($record): array => [
                ['left' => [MobileCards::text(CourierSetting::COURIERS[$record->courier] ?? $record->courier, ['strong' => true]), MobileCards::text($record->courier_status, ['muted' => true, 'wrap' => true])], 'right' => [MobileCards::badge(CourierStatusMap::EFFECTS[$record->effect] ?? $record->effect, match ($record->effect) {
                    'delivered' => 'success', 'returned', 'return' => 'danger', 'partial', 'hold', 'pickup_problem' => 'warning', default => 'gray'
                })]],
                ['left' => [MobileCards::text($record->stage, ['wrap' => true])]],
                ['left' => array_values(array_filter([$record->is_final ? MobileCards::badge('Final', 'gray') : null, $record->marks_cod_collected ? MobileCards::badge('Cash collected', 'gray') : null, MobileCards::badge($record->armed ? 'Acts on orders' : 'Not armed', $record->armed ? 'success' : 'warning')])), 'right' => [MobileCards::text('Seen '.$record->seen_count, ['muted' => true])]],
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageCourierStatusMaps::route('/')];
    }
}
