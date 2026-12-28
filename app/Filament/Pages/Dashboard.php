<?php

namespace App\Filament\Pages;

use App\Models\Order;
use App\Support\Dashboard\AdFigures;
use App\Support\Dashboard\BehaviourFigures;
use App\Support\Dashboard\Channels;
use App\Support\Dashboard\DashboardRange;
use App\Support\Dashboard\DeliveryFigures;
use App\Support\Dashboard\MarketingFigures;
use App\Support\Dashboard\NeedsAttention;
use App\Support\Dashboard\PeriodOrders;
use App\Support\Dashboard\ProductFigures;
use App\Support\Dashboard\SalesFigures;
use App\Support\Dashboard\SearchFigures;
use App\Support\Dashboard\Show;
use App\Support\Dashboard\Sources\GoogleAnalytics;
use App\Support\Dashboard\Sources\SearchAccount;
use App\Support\Dashboard\SpeedFigures;
use App\Support\Dashboard\VisitFigures;
use App\Support\Dhaka;
use Closure;
use Filament\Notifications\Notification;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Support\Enums\MaxWidth;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

/**
 * The first page of the admin. A full admin (a user with no role) sees how the website is doing; anyone else sees a plain welcome, with no figure of any kind.
 *
 * Only the open tab is worked out. A tab that cannot be read says so and the rest of the admin carries on (the tables may not exist yet on the first request
 * after an update). Nothing outside the shop is ever asked while the page is made: the figures of outside services are read from what `dashboard:sync` saved, and what is not saved yet
 * is fetched afterwards by the small components LiveVisitors and LoadVisits. The figures are in App\Support\Dashboard; docs/dashboard.md says what each one means.
 */
class Dashboard extends BaseDashboard
{
    public const TABS = [
        'overview' => 'Overview',
        'traffic' => 'Traffic',
        'seo' => 'SEO',
        'sales' => 'Sales & customers',
        'delivery' => 'Delivery & COD',
        'products' => 'Products',
        'marketing' => 'Marketing',
    ];

    private const LATE = 'Google is a few hours behind';

    protected static string $view = 'filament.pages.dashboard';

    // These come from the address bar, where anything can be typed (even a list, hence no type here): see settle().
    #[Url(except: 'overview')]
    public $tab = 'overview';

    #[Url(except: DashboardRange::DEFAULT)]
    public $range = DashboardRange::DEFAULT;

    #[Url(except: '')]
    public $from = '';

    #[Url(except: '')]
    public $to = '';

    public static function showsFigures(): bool
    {
        return Auth::user()?->isSuperAdmin() ?? false;
    }

    /** The page has a heading of its own. */
    public function getHeading(): string
    {
        return '';
    }

    /** The whole width beside the menu; the other pages keep the admin's usual width. */
    public function getMaxContentWidth(): MaxWidth
    {
        return MaxWidth::Full;
    }

    public function getWidgets(): array
    {
        return [];
    }

    public function openTab(string $tab): void
    {
        $this->tab = isset(self::TABS[$tab]) ? $tab : 'overview';
    }

    public function choose(string $range): void
    {
        $this->range = isset(DashboardRange::OPTIONS[$range]) ? $range : DashboardRange::DEFAULT;

        if ($this->range === 'custom') {
            $this->settle();
            // Starts from the last 30 days, or from the dates typed before.
            $start = DashboardRange::make('custom', $this->from, $this->to);
            [$this->from, $this->to] = [$start->from, $start->to];
        }
    }

    /** LoadVisits has fetched the dates that were missing: show them. */
    #[On('visits-loaded')]
    public function visitsLoaded(): void {}

    /** To Google's page, where the admin allows reading Search Console; SearchConsoleController takes it from there. */
    public function connectSearchConsole(): void
    {
        abort_unless(self::showsFigures(), 403);

        if (! SearchAccount::configured()) {
            return;
        }

        // Google comes back to the address in APP_URL. Opened at another one, the admin would not be signed in there.
        $home = SearchAccount::callbackUrl();

        if (parse_url($home, PHP_URL_HOST) !== request()->getHost()) {
            Notification::make()->warning()->title('Open the admin at its own address first')->body(e('Use '.Str::before($home, '/search-console').' and press Connect there.'))->persistent()->send();

            return;
        }

        $this->redirect(SearchAccount::begin());
    }

    public function disconnectSearchConsole(): void
    {
        abort_unless(self::showsFigures(), 403);

        if (SearchAccount::disconnect()) {
            Notification::make()->success()->title('Search Console is disconnected')->send();

            return;
        }

        Notification::make()->warning()->title('Search Console is disconnected here')
            ->body('Google could not be told. To end it there too, remove the app in your Google Account under Security, third-party connections.')->persistent()->send();
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        if (! self::showsFigures()) {
            return ['figures' => false, 'name' => (string) Auth::user()?->name];
        }

        $this->settle();
        $range = DashboardRange::make($this->range, $this->from, $this->to);
        $tab = $this->tab;

        return [
            'figures' => true,
            'live' => GoogleAnalytics::configured(),
            'current' => $range,
            'active' => $tab,
            'alerts' => self::read(fn (): array => NeedsAttention::all()),
            'data' => self::read(fn (): array => match ($tab) {
                'overview' => $this->overview($range),
                'traffic' => $this->traffic($range),
                'seo' => [
                    'search' => self::read(fn (): array => SearchFigures::in($range)),
                    'speed' => self::read(fn (): array => SpeedFigures::all()),
                    'callback' => SearchAccount::callbackUrl(),
                ],
                'sales' => $this->sales($range),
                'delivery' => $this->delivery($range),
                'products' => [
                    'funnel' => ProductFigures::funnel($range),
                    'products' => ProductFigures::performance($range),
                    'counted' => ProductFigures::countedRange($range),
                    'searches' => ProductFigures::searches($range),
                    'wanted' => ProductFigures::wanted(),
                    'best' => ProductFigures::bestSellers(),
                ],
                'marketing' => $this->marketing($range),
            }),
            'updated' => Dhaka::now()->format('g:i a'),
        ];
    }

    /** Anything that is not a tab, a range or a piece of text becomes the default. */
    private function settle(): void
    {
        $this->tab = is_string($this->tab) && isset(self::TABS[$this->tab]) ? $this->tab : 'overview';
        $this->range = is_string($this->range) && isset(DashboardRange::OPTIONS[$this->range]) ? $this->range : DashboardRange::DEFAULT;
        $this->from = is_string($this->from) ? $this->from : '';
        $this->to = is_string($this->to) ? $this->to : '';
    }

    /** @return array<string, mixed> */
    private function traffic(DashboardRange $range): array
    {
        $orders = PeriodOrders::in($range);

        return [
            'channels' => Channels::table($orders),
            'orders' => $orders->kept()->count(),
            'visits' => self::read(fn (): array => VisitFigures::in($range)),
            'behaviour' => self::read(fn (): array => BehaviourFigures::in($range)),
        ];
    }

    /** @return array<string, mixed> */
    private function overview(DashboardRange $range): array
    {
        $now = PeriodOrders::in($range);
        $before = PeriodOrders::in($range->previous());
        $buyers = SalesFigures::newAndReturning($now);
        $buyersBefore = SalesFigures::newAndReturning($before);
        $checkout = SalesFigures::checkoutConversion($now);
        $delivery = DeliveryFigures::outcomes($now);
        $all = Order::query()->notLegacy();
        $visits = self::read(fn (): array => VisitFigures::in($range));
        $seen = $visits['figures'] ?? null;
        // Search Console has nothing of today yet.
        $search = $range->key === 'today' ? null : (self::read(fn (): array => SearchFigures::in($range))['figures'] ?? null);

        return [
            'visits' => $visits,
            'cards' => [
                ...($seen === null ? [] : [
                    self::card('Visitors', Show::number($seen['people']['value']), $seen['people']['change'], self::LATE),
                    self::card('Sessions', Show::number($seen['sessions']['value']), $seen['sessions']['change'], self::LATE),
                    // Google is hours behind today's orders, so for today alone this would be far too high.
                    self::card('Conversion rate', $range->key === 'today' ? Show::NONE : Show::percent(Show::share($now->kept()->count(), $seen['sessions']['value']), 1), note: $range->key === 'today' ? self::LATE : 'Orders ÷ sessions'),
                ]),
                ...(($search['days'] ?? null) === null ? [] : [self::card('Google clicks', Show::number($search['clicks']['value']), $search['clicks']['change'], $search['days'])]),
                self::card('Website orders', Show::number($now->count()), Show::change($now->count(), $before->count())),
                self::card('Revenue', Show::taka($now->revenue()), Show::change($now->revenue(), $before->revenue())),
                self::card('Avg. order value', Show::taka($now->averageOrder()), Show::change($now->averageOrder(), $before->averageOrder())),
                self::card('Checkout → order', Show::percent($checkout['rate'], 1), Show::change($checkout['rate'], SalesFigures::checkoutConversion($before)['rate'], points: true), $checkout['rate'] === null ? 'Not enough counted visits' : null),
                self::card('New customers', Show::number($buyers['new']), Show::change($buyers['new'], $buyersBefore['new'])),
                self::card('Returning customers', Show::number($buyers['returning']), Show::change($buyers['returning'], $buyersBefore['returning'])),
                self::card('Delivery success', Show::percent($delivery['delivered_rate']), Show::change($delivery['delivered_rate'], DeliveryFigures::outcomes($before)['delivered_rate'], points: true), $delivery['delivered_rate'] === null ? 'No parcel finished yet' : null),
            ],
            'channels' => Channels::table($now),
            'all_time' => [
                'orders' => (clone $all)->count(),
                'revenue' => (int) (clone $all)->whereIn('status', PeriodOrders::SALE_STATUSES)->whereNull('courier_returned_at')->sum('total'),
                'imported' => Order::query()->where('source', Order::SOURCE_LEGACY)->count(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function sales(DashboardRange $range): array
    {
        $orders = PeriodOrders::in($range);
        $before = PeriodOrders::in($range->previous());
        $buyers = SalesFigures::newAndReturning($orders);
        $all = $buyers['new'] + $buyers['returning'];
        $life = SalesFigures::lifetime();
        $checkout = SalesFigures::checkoutConversion($orders);

        return [
            'cards' => [
                self::card('Avg. order value', Show::taka($orders->averageOrder()), Show::change($orders->averageOrder(), $before->averageOrder())),
                self::card('New customers', Show::number($buyers['new']), note: $all > 0 ? Show::percent(Show::share($buyers['new'], $all)).' of buyers' : null),
                self::card('Returning customers', Show::number($buyers['returning']), note: $all > 0 ? Show::percent(Show::share($buyers['returning'], $all)).' of buyers' : null),
                self::card('Repeat rate', Show::percent($life['repeat_rate']), note: 'Ordered 2+ times, all time'),
                self::card('Customer lifetime value', Show::taka($life['value']), note: 'Avg. per customer, all time'),
                self::card('Items per order', Show::number(SalesFigures::itemsPerOrder($orders), 1)),
                self::card('Checkout → order', Show::percent($checkout['rate'], 1), note: $checkout['rate'] === null ? 'Not enough counted visits' : number_format($checkout['orders']).' orders of '.Show::plural($checkout['started'], 'checkout')),
            ],
            'heat' => SalesFigures::heatmap($orders),
            'districts' => SalesFigures::districts($orders),
            'payments' => SalesFigures::payments($orders),
        ];
    }

    /** @return array<string, mixed> */
    private function delivery(DashboardRange $range): array
    {
        $orders = PeriodOrders::in($range);
        $o = DeliveryFigures::outcomes($orders);
        $finished = $o['delivered'] + $o['returned'];

        return [
            'cards' => [
                self::card('Delivered', Show::percent($o['delivered_rate']), note: number_format($o['delivered']).' of '.Show::plural($finished, 'finished parcel'), tone: $finished > 0 ? 'good' : null),
                self::card('Returned', Show::percent($o['returned_rate']), note: Show::plural($o['returned'], 'parcel'), tone: $o['returned'] > 0 ? 'bad' : null),
                self::card('Cancelled before delivery', Show::percent($o['cancelled_rate']), note: number_format($o['cancelled']).' of '.Show::plural($o['total'], 'order'), tone: $o['cancelled'] > 0 ? 'warn' : null),
                self::card('Still open', Show::number($o['open']), note: 'Not delivered, returned or cancelled'),
                self::card('Avg. delivery time', $o['days'] === null ? Show::NONE : Show::number($o['days'], 1).' days', note: $o['days_dhaka'] === null ? 'From booking to delivery' : 'Dhaka '.Show::number($o['days_dhaka'], 1).' days'),
                self::card('Money lost on returns', Show::taka($o['lost']), note: Show::plural($o['returned'], 'parcel').' × '.Show::taka((int) config('dashboard.return_cost')), tone: $o['lost'] > 0 ? 'bad' : null),
            ],
            'couriers' => DeliveryFigures::couriers($orders),
            'areas' => DeliveryFigures::returnAreas($range),
            'areas_range' => DeliveryFigures::areaRange($range),
            'blocked' => DeliveryFigures::blocked($range),
        ];
    }

    /** @return array<string, mixed> */
    private function marketing(DashboardRange $range): array
    {
        $orders = PeriodOrders::in($range);

        return [
            'ads' => self::read(fn (): array => AdFigures::in($orders)),
            'campaigns' => MarketingFigures::campaigns($orders),
            'coupons' => MarketingFigures::coupons($orders),
            'recovery' => MarketingFigures::recovery($range),
        ];
    }

    /**
     * @param  array{text: string, tone: string}|null  $change
     * @return array{label: string, value: string, note: ?string, note_tone: string, tone: ?string}
     */
    private static function card(string $label, string $value, ?array $change = null, ?string $note = null, ?string $tone = null): array
    {
        return ['label' => $label, 'value' => $value, 'note' => $change['text'] ?? $note, 'note_tone' => $change['tone'] ?? 'muted', 'tone' => $tone];
    }

    /**
     * @param  Closure(): array<mixed>  $figures
     * @return array<mixed>|null null when they could not be read
     */
    private static function read(Closure $figures): ?array
    {
        return rescue($figures, null);
    }
}
