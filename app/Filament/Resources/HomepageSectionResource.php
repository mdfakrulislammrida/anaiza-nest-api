<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\AuthorizesResourceAccess;
use App\Filament\Resources\HomepageSectionResource\Pages;
use App\Filament\Support\BrandVoiceNote;
use App\Models\Category;
use App\Models\HomepageSection;
use App\Models\Page;
use App\Models\Product;
use App\Support\SectionLinks;
use App\Support\SectionPictures;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class HomepageSectionResource extends Resource
{
    use AuthorizesResourceAccess;

    protected static ?string $model = HomepageSection::class;

    protected static ?string $navigationIcon = 'heroicon-o-view-columns';

    protected static ?string $navigationGroup = 'Content';

    protected static ?string $navigationLabel = 'Homepage Sections';

    protected static ?string $modelLabel = 'Homepage Section';

    protected static string $permissionKey = 'homepage_sections.manage';

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Select::make('type')
                    ->options(HomepageSection::TYPES)
                    ->required()
                    ->live()
                    // A newer section starts switched off: the storefront does not show it until its design is built.
                    ->afterStateUpdated(function (Set $set, ?string $state, string $operation): void {
                        if ($operation === 'create') {
                            $set('is_enabled', ! in_array($state, HomepageSection::SETTINGS_TYPES, true));
                        }
                    }),
                Forms\Components\TextInput::make('position')
                    ->numeric()
                    ->default(fn () => ((int) HomepageSection::max('position')) + 1)
                    ->required(),
                Forms\Components\Toggle::make('is_enabled')
                    ->label('Enabled')
                    ->default(true),
                Forms\Components\DateTimePicker::make('deal_ends_at')
                    ->label('Deal ends at (optional)')
                    ->helperText('Times are Bangladesh time. When set and still in the future, the storefront shows a live countdown to this moment. Leave blank for no countdown -- nothing is shown by default.')
                    ->timezone('Asia/Dhaka')
                    ->seconds(false)
                    ->visible(fn (Get $get): bool => $get('type') === 'hot_deals')
                    ->columnSpanFull(),
                Forms\Components\TextInput::make('custom_title')
                    ->live(onBlur: true)
                    ->label('Section title (optional)')
                    ->helperText(fn (Get $get): string => $get('type') === 'custom_html'
                        ? 'Shown as a heading above the HTML block -- leave blank for none.'
                        : 'Replaces the built-in title. Leave blank to keep the default ("Special prices", "Featured gifts", "New arrivals"...).')
                    ->maxLength(255)
                    ->visible(fn (Get $get): bool => in_array($get('type'), ['hot_deals', 'bestsellers', 'new_arrivals', 'newsletter', 'occasions', 'why_us', 'custom_html'], true))
                    ->columnSpanFull(),
                Forms\Components\TextInput::make('custom_subtitle')
                    ->live(onBlur: true)
                    ->label('Section subtitle (optional)')
                    ->helperText('The line under the title. Leave blank to keep the default.')
                    ->maxLength(255)
                    ->visible(fn (Get $get): bool => in_array($get('type'), ['hot_deals', 'bestsellers', 'new_arrivals', 'newsletter', 'occasions', 'why_us'], true))
                    ->columnSpanFull(),
                BrandVoiceNote::forFields(['custom_title' => 'Title', 'custom_subtitle' => 'Subtitle']),
                Forms\Components\Repeater::make('tiles')
                    ->label('Occasion tiles')
                    ->helperText('Shown two to a row on phones. A tile with no picture shows its label on a plain panel. Switched-off tiles and tiles with no link are not shown. Pictures are kept only when you press Save at the bottom of the page. "Add kit occasions" on the Homepage Sections list adds the seven kit occasions here, switched off.')
                    ->schema([
                        Forms\Components\TextInput::make('label')
                            ->required()
                            ->maxLength(60)
                            ->live(onBlur: true),
                        BrandVoiceNote::under('label'),
                        Forms\Components\Toggle::make('is_enabled')
                            ->label('Shown')
                            ->default(true),
                        Forms\Components\FileUpload::make('image')
                            ->label('Picture (optional)')
                            ->helperText('Any JPG, PNG or WebP. It is converted to a small WebP automatically.')
                            ->image()
                            ->disk('public')
                            ->directory('occasions')
                            ->imageEditor()
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                            ->maxSize(3072)
                            // Nothing is saved by an upload. The hint stays until Save, when the form is filled again from what was stored.
                            ->live()
                            ->hint(fn ($state): ?string => collect($state)->contains(fn ($file): bool => $file instanceof TemporaryUploadedFile) ? 'Picture uploaded: press Save to keep it.' : null)
                            ->hintColor('warning')
                            ->hintIcon('heroicon-m-exclamation-triangle')
                            ->columnSpanFull(),
                        Forms\Components\Select::make('link_type')
                            ->label('Links to')
                            ->options(SectionLinks::TYPES)
                            ->default('category')
                            ->required()
                            ->native(false)
                            ->live(),
                        Forms\Components\Select::make('link_category')
                            ->label('Category')
                            ->options(fn (): array => Category::query()->orderBy('name')->pluck('name', 'slug')->all())
                            ->searchable()
                            ->required(fn (Get $get): bool => $get('link_type') === 'category')
                            ->visible(fn (Get $get): bool => $get('link_type') === 'category'),
                        Forms\Components\Select::make('link_page')
                            ->label('Page')
                            ->options(fn (): array => Page::query()->orderBy('title')->pluck('title', 'slug')->all())
                            ->searchable()
                            ->required(fn (Get $get): bool => $get('link_type') === 'page')
                            ->visible(fn (Get $get): bool => $get('link_type') === 'page'),
                        Forms\Components\TextInput::make('custom_url')
                            ->label('URL')
                            ->helperText('A path like /shop, or a full https:// address.')
                            ->maxLength(255)
                            ->required(fn (Get $get): bool => $get('link_type') === 'custom')
                            ->visible(fn (Get $get): bool => $get('link_type') === 'custom'),
                    ])
                    ->columns(2)
                    ->reorderable()
                    ->reorderableWithButtons()
                    ->collapsed()
                    ->itemLabel(fn (array $state): ?string => filled($state['label'] ?? null) ? $state['label'].(($state['is_enabled'] ?? true) ? '' : ' (switched off)') : null)
                    ->addActionLabel('Add a tile')
                    ->visible(fn (Get $get): bool => $get('type') === 'occasions')
                    ->columnSpanFull(),
                Forms\Components\Repeater::make('reasons')
                    ->label('Reasons')
                    ->helperText('Up to five. Each is a short title (optional) and one line. Empty by default, so the section stays hidden until you add something. "Insert kit lines" on the Homepage Sections list fills in the lines from the brand kit.')
                    ->schema([
                        Forms\Components\TextInput::make('title')
                            ->label('Title (optional)')
                            ->maxLength(60)
                            ->live(onBlur: true),
                        Forms\Components\TextInput::make('line')
                            ->label('One line')
                            ->required()
                            ->maxLength(160)
                            ->live(onBlur: true),
                        BrandVoiceNote::forFields(['title' => 'Title', 'line' => 'Line']),
                    ])
                    ->columns(2)
                    ->maxItems(HomepageSection::MAX_REASONS)
                    ->reorderable()
                    ->reorderableWithButtons()
                    ->collapsed()
                    ->itemLabel(fn (array $state): ?string => filled($state['title'] ?? null) ? $state['title'] : ($state['line'] ?? null))
                    ->addActionLabel('Add a reason')
                    ->visible(fn (Get $get): bool => $get('type') === 'why_us')
                    ->columnSpanFull(),
                Forms\Components\Textarea::make('custom_html')
                    ->label('Custom HTML')
                    ->helperText('Raw HTML, rendered as-is on the homepage -- not sanitized. Only paste content you trust, since anyone with admin access could use this to inject anything.')
                    ->rows(12)
                    ->required(fn (Get $get): bool => $get('type') === 'custom_html')
                    ->visible(fn (Get $get): bool => $get('type') === 'custom_html')
                    ->columnSpanFull(),
                ...self::settingsFields(),
            ]);
    }

    /**
     * The fields of the newer sections, all kept in `settings`. Each shows only for its own type (a hidden field is not saved, so changing the type
     * drops what belonged to the old one).
     *
     * @return list<Forms\Components\Component>
     */
    private static function settingsFields(): array
    {
        $is = fn (string ...$types): \Closure => fn (Get $get): bool => in_array($get('type'), $types, true);

        return [
            Forms\Components\Section::make('Wording')
                ->description('Shown only once this section is switched on. The storefront needs a new release before it can show these newer sections at all.')
                ->schema([
                    Forms\Components\TextInput::make('settings.eyebrow')
                        ->label('Small line above the title (optional)')
                        ->maxLength(60),
                    Forms\Components\TextInput::make('settings.title')
                        ->label('Title')
                        ->maxLength(120),
                    Forms\Components\Textarea::make('settings.text')
                        ->label('Short text')
                        ->rows(3)
                        ->maxLength(fn (Get $get): int => $get('type') === 'unboxing' ? 160 : 240)
                        ->visible($is('unboxing', 'gift_finder', 'corporate'))
                        ->columnSpanFull(),
                    Forms\Components\TextInput::make('settings.button_text')
                        ->label('Button text')
                        ->maxLength(40)
                        ->visible($is('gift_finder', 'corporate')),
                    Forms\Components\TextInput::make('settings.link_text')
                        ->label('Link text (optional)')
                        ->helperText('For example: See every ritual. Shown with the link below.')
                        ->maxLength(40)
                        ->visible($is('rituals')),
                    Forms\Components\TextInput::make('settings.count')
                        ->label('How many reviews')
                        ->helperText('The newest reviews marked Featured under Testimonials, 1 to 6.')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->maxValue(HomepageSection::MAX_TESTIMONIALS)
                        ->default(3)
                        ->visible($is('testimonials')),
                    BrandVoiceNote::forFields(['settings.eyebrow' => 'Small line', 'settings.title' => 'Title', 'settings.text' => 'Short text']),
                ])
                ->columns(2)
                ->visible($is(...HomepageSection::SETTINGS_TYPES)),

            Forms\Components\Section::make('Link (optional)')
                ->description(fn (Get $get): string => $get('type') === 'corporate' ? 'Where the button goes.' : 'Where the link under the cards goes.')
                ->schema(self::linkFields('settings.', required: false))
                ->columns(2)
                ->visible($is('rituals', 'corporate')),

            Forms\Components\Repeater::make('settings.cards')
                ->label('Cards')
                ->helperText('Three to six. Each card has a picture, a short title, one line and a link.')
                ->schema([
                    Forms\Components\TextInput::make('title')
                        ->required()
                        ->maxLength(40)
                        ->live(onBlur: true),
                    Forms\Components\TextInput::make('line')
                        ->label('One line')
                        ->maxLength(70),
                    self::pictureFields('picture', 'Picture'),
                    ...self::linkFields('', required: true),
                ])
                ->columns(2)
                ->minItems(HomepageSection::MIN_CARDS)
                ->maxItems(HomepageSection::MAX_CARDS)
                ->reorderable()
                ->reorderableWithButtons()
                ->collapsed()
                ->itemLabel(fn (array $state): ?string => $state['title'] ?? null)
                ->addActionLabel('Add a card')
                ->visible($is('rituals'))
                ->columnSpanFull(),

            Forms\Components\Section::make('Pictures')
                ->description('Both pictures are needed and should be the same shape: the box closed, then the same box opened.')
                ->schema([
                    self::pictureFields('settings.closed', 'Picture, box closed', required: true, pair: 'settings.opened.image'),
                    self::pictureFields('settings.opened', 'Picture, box opened', required: true, pair: 'settings.closed.image'),
                ])
                ->visible($is('unboxing')),

            Forms\Components\Section::make('Picture')
                ->schema([self::pictureFields('settings.picture', 'Picture')])
                ->visible($is('corporate')),

            Forms\Components\Section::make('Table pictures')
                ->schema([
                    self::pictureFields('settings.desktop', 'Picture for wide screens (2:1, for example 2400 x 1200)', required: true, ratio: 2.0),
                    self::pictureFields('settings.mobile', 'Picture for phones (4:5, for example 1200 x 1500, optional)', ratio: 0.8),
                ])
                ->visible($is('shop_table')),

            Forms\Components\Repeater::make('settings.dots')
                ->label('Product dots')
                ->helperText('Up to five. Where each dot sits on the picture, in % from the left (x) and from the top (y). The phone picture can have its own positions; left blank, phones use the wide ones. A dot whose product is switched off is not shown.')
                ->schema([
                    Forms\Components\Select::make('product_id')
                        ->label('Product')
                        ->required()
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search): array => Product::query()->where('name', 'like', '%'.$search.'%')->orderBy('name')->limit(50)->pluck('name', 'id')->all())
                        ->getOptionLabelUsing(fn ($value): ?string => Product::query()->whereKey($value)->value('name'))
                        ->columnSpanFull(),
                    self::percentField('x', 'x %', required: true),
                    self::percentField('y', 'y %', required: true),
                    self::percentField('mobile_x', 'Phone x % (optional)'),
                    self::percentField('mobile_y', 'Phone y % (optional)'),
                ])
                ->columns(4)
                ->maxItems(HomepageSection::MAX_DOTS)
                ->reorderable()
                ->collapsible()
                ->addActionLabel('Add a dot')
                ->visible($is('shop_table'))
                ->columnSpanFull(),

            Forms\Components\Placeholder::make('dots_preview')
                ->label('Where the dots sit (the saved wide picture)')
                ->content(fn (?HomepageSection $record, Get $get): HtmlString => self::dotsPreview($record, $get('settings.dots')))
                ->visible($is('shop_table'))
                ->columnSpanFull(),
        ];
    }

    /**
     * The link fields shared by occasion tiles, ritual cards and a section's own link. $prefix is put in front of every field name.
     *
     * @return list<Forms\Components\Component>
     */
    private static function linkFields(string $prefix, bool $required): array
    {
        $type = fn (Get $get): ?string => $get("{$prefix}link_type");

        return [
            Forms\Components\Select::make("{$prefix}link_type")
                ->label('Links to')
                ->options(SectionLinks::TYPES)
                ->default($required ? 'category' : null)
                ->required($required)
                ->native(false)
                ->live(),
            Forms\Components\Select::make("{$prefix}link_category")
                ->label('Category')
                ->options(fn (): array => Category::query()->orderBy('name')->pluck('name', 'slug')->all())
                ->searchable()
                ->required(fn (Get $get): bool => $type($get) === 'category')
                ->visible(fn (Get $get): bool => $type($get) === 'category'),
            Forms\Components\Select::make("{$prefix}link_page")
                ->label('Page')
                ->options(fn (): array => Page::query()->orderBy('title')->pluck('title', 'slug')->all())
                ->searchable()
                ->required(fn (Get $get): bool => $type($get) === 'page')
                ->visible(fn (Get $get): bool => $type($get) === 'page'),
            Forms\Components\TextInput::make("{$prefix}custom_url")
                ->label('URL')
                ->helperText('A path like /shop, or a full https:// address.')
                ->maxLength(255)
                ->required(fn (Get $get): bool => $type($get) === 'custom')
                ->visible(fn (Get $get): bool => $type($get) === 'custom'),
        ];
    }

    /**
     * One picture with its alt text and focal point. $ratio asks for a shape (width / height); $pair names the other Unboxing picture's field.
     */
    private static function pictureFields(string $base, string $label, bool $required = false, ?float $ratio = null, ?string $pair = null): Forms\Components\Fieldset
    {
        return Forms\Components\Fieldset::make($label)
            ->schema([
                Forms\Components\FileUpload::make("{$base}.image")
                    ->hiddenLabel()
                    ->helperText('JPEG, PNG or WebP, up to 8 MB, at least 1200 px wide for a sharp picture. It is turned into WebP copies for every screen and never enlarged.')
                    ->image()
                    ->disk('public')
                    ->directory(SectionPictures::UPLOAD_DIRECTORY)
                    ->acceptedFileTypes(SectionPictures::ALLOWED_TYPES)
                    ->maxSize(SectionPictures::MAX_BYTES / 1024)
                    ->required($required)
                    ->live()
                    ->afterStateUpdated(fn ($state, Get $get) => SectionPictures::warn($state, $ratio, $pair === null ? null : $get($pair)))
                    ->hint(fn ($state): ?string => collect($state)->contains(fn ($file): bool => $file instanceof TemporaryUploadedFile) ? 'Picture uploaded: press Save to keep it.' : null)
                    ->hintColor('warning')
                    ->columnSpanFull(),
                Forms\Components\TextInput::make("{$base}.alt")
                    ->label('Alt text (optional)')
                    ->helperText('What the picture shows, in a few words. Left empty, the title is used.')
                    ->maxLength(160)
                    ->columnSpanFull(),
                self::percentField("{$base}.focal_x", 'Subject from the left, %', default: 50),
                self::percentField("{$base}.focal_y", 'Subject from the top, %', default: 50),
            ])
            ->columns(2);
    }

    private static function percentField(string $name, string $label, bool $required = false, ?int $default = null): Forms\Components\TextInput
    {
        return Forms\Components\TextInput::make($name)
            ->label($label)
            ->numeric()
            ->minValue(0)
            ->maxValue(100)
            ->default($default)
            ->required($required)
            ->live(onBlur: true);
    }

    /** The saved wide picture, small, with a numbered dot where each product sits. Nothing to draw before a picture has been saved. */
    private static function dotsPreview(?HomepageSection $record, mixed $dots): HtmlString
    {
        $picture = SectionPictures::payload($record?->settings['desktop'] ?? null);

        if ($picture === null) {
            return new HtmlString('<span style="color:#6b7280">Save the section with a wide picture to see the dots on it.</span>');
        }

        $marks = '';
        $n = 0;
        foreach (is_array($dots) ? $dots : [] as $dot) {
            if (! is_array($dot) || ! is_numeric($dot['x'] ?? null) || ! is_numeric($dot['y'] ?? null)) {
                continue;
            }
            $n++;
            $x = max(0, min(100, (float) $dot['x']));
            $y = max(0, min(100, (float) $dot['y']));
            $marks .= '<span style="position:absolute;left:'.$x.'%;top:'.$y.'%;transform:translate(-50%,-50%);width:22px;height:22px;border-radius:50%;background:#1b2a41;color:#fff;font-size:12px;line-height:22px;text-align:center;box-shadow:0 0 0 2px #fff">'.$n.'</span>';
        }

        return new HtmlString('<div style="position:relative;max-width:480px"><img src="'.e($picture['src']).'" alt="" style="display:block;width:100%;height:auto">'.$marks.'</div>');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('position')
            ->reorderable('position')
            ->columns([
                Tables\Columns\TextColumn::make('type')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => HomepageSection::TYPES[$state] ?? $state),
                Tables\Columns\TextColumn::make('custom_title')
                    ->label('Custom Title')
                    ->placeholder('—')
                    ->toggleable(),
                Tables\Columns\ToggleColumn::make('is_enabled')
                    ->label('Enabled'),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('is_enabled')
                    ->label('Enabled'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListHomepageSections::route('/'),
            'create' => Pages\CreateHomepageSection::route('/create'),
            'edit' => Pages\EditHomepageSection::route('/{record}/edit'),
        ];
    }
}
