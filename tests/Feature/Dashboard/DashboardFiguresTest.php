<?php

namespace Tests\Feature\Dashboard;

use App\Models\AbandonedCheckout;
use App\Models\BlockedContact;
use App\Models\Order;
use App\Support\Dashboard\Channels;
use App\Support\Dashboard\DashboardRange;
use App\Support\Dashboard\DeliveryFigures;
use App\Support\Dashboard\MarketingFigures;
use App\Support\Dashboard\NeedsAttention;
use App\Support\Dashboard\PeriodOrders;
use App\Support\Dashboard\ProductFigures;
use App\Support\Dashboard\SalesFigures;
use App\Support\Dashboard\ShopCounts;
use App\Support\Dashboard\Show;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AdminRecords;
use Tests\Support\DashboardRecords;
use Tests\TestCase;

class DashboardFiguresTest extends TestCase
{
    use DashboardRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Monday 28 December 2026, 11:00 in Dhaka.
        Carbon::setTestNow(self::utc('2026-12-28 11:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ---- Dates

    public function test_ranges_are_dhaka_calendar_days(): void
    {
        $today = DashboardRange::make('today');
        $this->assertSame('2026-12-27 18:00:00', $today->start->toDateTimeString());
        $this->assertSame('2026-12-28 05:00:00', $today->end->toDateTimeString());

        $week = DashboardRange::make('7d');
        $this->assertSame(['2026-12-22', '2026-12-28', 7], [$week->from, $week->to, $week->length()]);
        $this->assertSame(['2026-11-29', 30], [DashboardRange::make('30d')->from, DashboardRange::make('30d')->length()]);
    }

    public function test_today_is_compared_with_yesterday_up_to_the_same_time(): void
    {
        $this->placed('2026-12-28 09:00');
        $this->placed('2026-12-27 10:59');
        $this->placed('2026-12-27 11:01');
        $this->placed('2026-12-26 23:59');

        $today = DashboardRange::make('today');

        $this->assertSame(1, PeriodOrders::in($today)->count());
        $this->assertSame(1, PeriodOrders::in($today->previous())->count());
    }

    public function test_an_order_just_after_midnight_in_dhaka_belongs_to_the_new_day(): void
    {
        $this->placed('2026-12-28 00:00');
        $this->placed('2026-12-27 23:59');

        $this->assertSame(1, PeriodOrders::in(DashboardRange::make('today'))->count());
        $this->assertSame(1, PeriodOrders::in(DashboardRange::make('custom', '2026-12-27', '2026-12-27'))->count());
    }

    /** @return array<string, array{?string, ?string, string, string}> */
    public static function customDates(): array
    {
        return [
            'as chosen' => ['2026-12-01', '2026-12-10', '2026-12-01', '2026-12-10'],
            'the wrong way round' => ['2026-12-10', '2026-12-01', '2026-12-01', '2026-12-10'],
            'into the future' => ['2026-12-20', '2027-03-01', '2026-12-20', '2026-12-28'],
            'all in the future' => ['2027-02-01', '2027-03-01', '2026-12-28', '2026-12-28'],
            'too long' => ['2020-01-01', '2026-12-28', '2025-12-28', '2026-12-28'],
            'not a date' => ["2026-02-31' or 1=1", '2026-12-10', '2026-11-29', '2026-12-28'],
            'a day that does not exist' => ['2026-02-31', '2026-12-10', '2026-11-29', '2026-12-28'],
            'missing' => [null, null, '2026-11-29', '2026-12-28'],
        ];
    }

    #[DataProvider('customDates')]
    public function test_custom_dates_always_become_a_usable_range(?string $from, ?string $to, string $first, string $last): void
    {
        $range = DashboardRange::make('custom', $from, $to);

        $this->assertSame([$first, $last], [$range->from, $range->to]);
        $this->assertLessThanOrEqual(DashboardRange::MAX_DAYS, $range->length());
    }

    // ---- Revenue

    public function test_revenue_is_processing_shipped_and_delivered_less_what_the_courier_returned(): void
    {
        $this->placed('2026-12-20 12:00', 1000, ['status' => 'processing']);
        $this->placed('2026-12-20 12:00', 2000, ['status' => 'shipped']);
        $this->placed('2026-12-20 12:00', 3000, ['status' => 'delivered']);
        $this->placed('2026-12-20 12:00', 10000, ['status' => 'shipped', 'courier_returned_at' => now()]);
        foreach (['pending', 'preorder', 'cancelled', 'returned'] as $status) {
            $this->placed('2026-12-20 12:00', 10000, ['status' => $status]);
        }
        $this->placed('2026-12-20 12:00', 10000, ['source' => Order::SOURCE_LEGACY]);

        $orders = PeriodOrders::in(DashboardRange::make('30d'));

        $this->assertSame(8, $orders->count());
        $this->assertSame(6000, $orders->revenue());
        $this->assertSame(2000, $orders->averageOrder());
    }

    public function test_a_change_is_never_made_up(): void
    {
        $this->assertSame(['text' => '▲ 50%', 'tone' => 'good'], Show::change(150, 100));
        $this->assertSame(['text' => '▼ 2.5 pts', 'tone' => 'bad'], Show::change(87.5, 90.0, points: true));
        $this->assertSame('No change', Show::change(10, 10)['text']);
        $this->assertNull(Show::change(10, 0));
        $this->assertNull(Show::change(null, 10));
        $this->assertSame('—', Show::percent(Show::share(0, 0)));
    }

    // ---- Customers

    public function test_new_returning_repeat_and_lifetime_value_know_the_orders_from_the_old_site(): void
    {
        $old = AdminRecords::customer(['phone' => '01710000001']);
        $new = AdminRecords::customer(['phone' => '01710000002']);
        $twice = AdminRecords::customer(['phone' => '01710000003']);
        $gone = AdminRecords::customer(['phone' => '01710000004']);

        $this->placed('2025-03-01 12:00', 4000, ['source' => Order::SOURCE_LEGACY], $old);
        $this->placed('2026-12-20 12:00', 1000, [], $old);
        $this->placed('2026-12-20 12:00', 2000, [], $new);
        // A cancelled first try does not make someone a returning customer.
        $this->placed('2026-10-01 12:00', 9000, ['status' => 'cancelled'], $new);
        $this->placed('2026-12-10 12:00', 500, [], $twice);
        $this->placed('2026-12-20 12:00', 500, [], $twice);
        $this->placed('2026-12-20 12:00', 700, ['status' => 'cancelled'], $gone);

        $orders = PeriodOrders::in(DashboardRange::make('30d'));
        $this->assertSame(['new' => 2, 'returning' => 1], SalesFigures::newAndReturning($orders));

        $life = SalesFigures::lifetime();
        $this->assertSame(3, $life['customers']);
        $this->assertSame(2, $life['repeat']);
        $this->assertEqualsWithDelta(66.7, $life['repeat_rate'], 0.1);
        // (4000 + 1000) + 2000 + (500 + 500), over three customers.
        $this->assertSame(2667, $life['value']);
        $this->assertSame(3500 + 500, $orders->revenue());
    }

    public function test_items_per_order_leaves_out_cancelled_orders(): void
    {
        $this->placed('2026-12-20 12:00', quantity: 3);
        $this->placed('2026-12-20 12:00', quantity: 2);
        $this->placed('2026-12-20 12:00', facts: ['status' => 'cancelled'], quantity: 40);

        $this->assertEqualsWithDelta(2.5, SalesFigures::itemsPerOrder(PeriodOrders::in(DashboardRange::make('30d'))), 0.001);
    }

    public function test_the_heatmap_puts_an_order_in_its_dhaka_day_and_slot(): void
    {
        // 01:30 on Friday in Dhaka is still Thursday evening in UTC.
        $this->placed('2026-12-25 01:30');
        foreach (range(1, 9) as $n) {
            $this->placed('2026-12-24 21:15');
        }

        $heat = SalesFigures::heatmap(PeriodOrders::in(DashboardRange::make('30d')));
        $rows = collect($heat['rows'])->keyBy('day');

        $this->assertSame(['Sat', 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri'], $rows->keys()->all());
        $this->assertSame(1, $rows['Fri']['cells'][0]['count']);
        $this->assertSame(9, $rows['Thu']['cells'][10]['count']);
        $this->assertSame('Thu 8p–10p (9 orders)', $heat['busiest']);
    }

    public function test_the_busiest_time_waits_for_enough_orders(): void
    {
        $this->placed('2026-12-24 21:15');

        $this->assertNull(SalesFigures::heatmap(PeriodOrders::in(DashboardRange::make('30d')))['busiest']);
    }

    public function test_districts_come_from_the_order_then_the_customer(): void
    {
        $customer = AdminRecords::customer(['district' => 'Sylhet']);
        $this->placed('2026-12-20 12:00', 1000, ['ship_district' => 'Dhaka'], $customer);
        $this->placed('2026-12-20 12:00', 500, ['ship_district' => 'Dhaka', 'status' => 'cancelled'], $customer);
        $this->placed('2026-12-20 12:00', 700, [], $customer);
        $this->placed('2026-12-20 12:00', 300);

        $rows = collect(SalesFigures::districts(PeriodOrders::in(DashboardRange::make('30d'))))->keyBy('name');

        $this->assertSame([2, 1000], [$rows['Dhaka']['orders'], $rows['Dhaka']['revenue']]);
        $this->assertSame(1, $rows['Sylhet']['orders']);
        $this->assertSame(1, $rows['Not given']['orders']);
    }

    public function test_the_districts_after_the_first_few_are_added_together(): void
    {
        foreach (['A', 'A', 'B', 'C', 'D'] as $district) {
            $this->placed('2026-12-20 12:00', 100, ['ship_district' => $district]);
        }

        $rows = SalesFigures::districts(PeriodOrders::in(DashboardRange::make('30d')), 2);

        $this->assertSame(['A', 'B', '2 others'], array_column($rows, 'name'));
        $this->assertSame(200, $rows[2]['revenue']);
    }

    public function test_the_checkout_rate_is_not_shown_when_the_count_cannot_be_right(): void
    {
        DB::table('checkout_daily_counts')->insert(['day' => '2026-12-20', 'stage' => 'checkout_started', 'visitors' => 4]);
        $this->placed('2026-12-20 12:00');

        $this->assertEqualsWithDelta(25.0, SalesFigures::checkoutConversion(PeriodOrders::in(DashboardRange::make('30d')))['rate'], 0.01);

        DB::table('checkout_daily_counts')->update(['visitors' => 0]);
        $this->assertNull(SalesFigures::checkoutConversion(PeriodOrders::in(DashboardRange::make('30d')))['rate']);
    }

    // ---- Delivery

    public function test_delivery_rates_are_shares_of_finished_parcels_and_each_return_costs_100_taka(): void
    {
        $booked = self::utc('2026-12-10 12:00');
        foreach ([24, 72, 48] as $i => $hours) {
            $this->placed('2026-12-10 10:00', 1000, ['courier' => 'steadfast', 'courier_booked_at' => $booked, 'delivered_at' => $booked->copy()->addHours($hours), 'ship_district' => $i === 0 ? 'Dhaka' : 'Sylhet']);
        }
        // Delivered long ago and only noticed now: counts as delivered, says nothing about the time it took.
        $this->placed('2026-12-10 10:00', 1000, ['courier' => 'pathao', 'courier_booked_at' => $booked, 'delivered_at' => $booked->copy()->addDays(15), 'review_request_status' => 'catch_up']);
        $this->placed('2026-12-10 10:00', 1000, ['status' => 'shipped', 'courier' => 'pathao', 'courier_booked_at' => $booked, 'courier_returned_at' => now()]);
        $this->placed('2026-12-10 10:00', 1000, ['status' => 'shipped', 'courier' => 'pathao', 'courier_booked_at' => $booked]);
        $this->placed('2026-12-10 10:00', 1000, ['status' => 'cancelled']);
        $this->placed('2026-12-10 10:00', 1000, ['status' => 'pending']);

        $orders = PeriodOrders::in(DashboardRange::make('30d'));
        $outcome = DeliveryFigures::outcomes($orders);

        $this->assertSame([4, 1, 1, 2, 8], [$outcome['delivered'], $outcome['returned'], $outcome['cancelled'], $outcome['open'], $outcome['total']]);
        $this->assertEqualsWithDelta(80.0, $outcome['delivered_rate'], 0.01);
        $this->assertEqualsWithDelta(20.0, $outcome['returned_rate'], 0.01);
        $this->assertEqualsWithDelta(12.5, $outcome['cancelled_rate'], 0.01);
        $this->assertEqualsWithDelta(2.0, $outcome['days'], 0.01);
        $this->assertEqualsWithDelta(1.0, $outcome['days_dhaka'], 0.01);
        $this->assertSame(100, $outcome['lost']);

        config(['dashboard.return_cost' => 150]);
        $this->assertSame(150, DeliveryFigures::outcomes($orders)['lost']);

        $couriers = collect(DeliveryFigures::couriers($orders))->keyBy('name');
        $this->assertSame(['Steadfast', 'Pathao'], $couriers->keys()->all());
        $this->assertSame([3, 3, 0], [$couriers['Steadfast']['total'], $couriers['Steadfast']['delivered'], $couriers['Steadfast']['returned']]);
        $this->assertEqualsWithDelta(50.0, $couriers['Pathao']['returned_rate'], 0.01);
        $this->assertNull($couriers['Pathao']['days']);
    }

    public function test_a_courier_typed_by_hand_is_matched_by_name(): void
    {
        $this->placed('2026-12-10 10:00', 1000, ['courier_name' => 'SteadFast Courier']);
        $this->placed('2026-12-10 10:00', 1000, ['courier_name' => 'My cousin']);

        $this->assertEqualsCanonicalizing(['Steadfast', 'Other'], array_column(DeliveryFigures::couriers(PeriodOrders::in(DashboardRange::make('30d'))), 'name'));
    }

    public function test_an_area_needs_ten_finished_parcels_and_is_judged_over_ninety_days(): void
    {
        $mirpur = ['ship_district' => 'Dhaka', 'ship_thana' => 'Mirpur'];
        foreach (range(1, 8) as $n) {
            $this->placed('2026-10-15 10:00', 1000, $mirpur);
        }
        $this->placed('2026-10-15 10:00', 1000, $mirpur + ['status' => 'returned']);
        // Nine finished parcels, and one still on its way that must not make up the number.
        $this->placed('2026-12-27 10:00', 1000, $mirpur + ['status' => 'shipped']);

        $this->assertSame([], DeliveryFigures::returnAreas(DashboardRange::make('today')));

        $this->placed('2026-12-27 10:00', 1000, $mirpur + ['status' => 'shipped', 'courier_returned_at' => now()]);

        $this->assertSame([['area' => 'Mirpur, Dhaka', 'rate' => 20.0, 'returned' => 2, 'finished' => 10]], DeliveryFigures::returnAreas(DashboardRange::make('today')));
    }

    public function test_blocked_buyers(): void
    {
        BlockedContact::create(['kind' => 'phone', 'value' => '01711111111'])->forceFill(['created_at' => now()->subDays(60)])->save();
        BlockedContact::create(['kind' => 'phone', 'value' => '01722222222']);
        ShopCounts::bump(ShopCounts::BLOCKED_ORDER);
        ShopCounts::bump(ShopCounts::BLOCKED_ORDER);

        $this->assertSame(['listed' => 2, 'added' => 1, 'refused' => 2], DeliveryFigures::blocked(DashboardRange::make('7d')));
    }

    // ---- Products

    public function test_product_performance_and_its_rate(): void
    {
        $set = AdminRecords::product(['name' => 'Lotus set', 'stock_quantity' => 40]);
        $cup = AdminRecords::product(['name' => 'Quiet cup', 'stock_quantity' => 0]);
        DB::table('product_daily_counts')->insert([
            ['product_id' => $set->id, 'day' => '2026-11-01', 'views' => 500, 'add_to_carts' => 50],
            ['product_id' => $set->id, 'day' => '2026-12-20', 'views' => 100, 'add_to_carts' => 9],
            ['product_id' => $cup->id, 'day' => '2026-12-20', 'views' => 20, 'add_to_carts' => 1],
        ]);
        $this->placed('2026-12-20 12:00', product: $set, quantity: 5);
        $this->placed('2026-12-20 12:00', facts: ['status' => 'pending'], product: $set);
        $this->placed('2026-12-20 12:00', facts: ['status' => 'cancelled'], product: $set);
        $this->placed('2026-12-20 12:00', facts: ['source' => Order::SOURCE_LEGACY], product: $set);

        $rows = collect(ProductFigures::performance(DashboardRange::make('30d')))->keyBy('name');

        $this->assertSame([100, 9, 2, 'good', '40 left'], [$rows['Lotus set']['views'], $rows['Lotus set']['carts'], $rows['Lotus set']['bought'], $rows['Lotus set']['rate_tone'], $rows['Lotus set']['stock_text']]);
        $this->assertEqualsWithDelta(2.0, $rows['Lotus set']['rate'], 0.01);
        $this->assertNull($rows['Quiet cup']['rate'], '20 views are too few for a rate');
        $this->assertSame('None left', $rows['Quiet cup']['stock_text']);

        $this->assertSame([120, 10, 2], array_column(ProductFigures::funnel(DashboardRange::make('30d')), 'count'));
        // Pieces, sales only.
        $this->assertSame([['Lotus set', 5]], array_map(fn (array $row): array => [$row['name'], $row['sold']], ProductFigures::bestSellers()));
    }

    public function test_orders_from_before_the_counting_began_do_not_inflate_the_rate(): void
    {
        $set = AdminRecords::product(['name' => 'Lotus set']);
        foreach (range(1, 10) as $n) {
            $this->placed('2026-12-05 12:00', product: $set);
        }
        $range = DashboardRange::make('30d');

        $this->assertNull(ProductFigures::funnel($range));
        $this->assertNull(ProductFigures::performance($range)[0]['views']);

        DB::table('product_daily_counts')->insert(['product_id' => $set->id, 'day' => '2026-12-25', 'views' => 100, 'add_to_carts' => 5]);
        $this->placed('2026-12-26 12:00', product: $set);

        $row = ProductFigures::performance($range)[0];
        $this->assertSame(11, $row['bought']);
        $this->assertEqualsWithDelta(1.0, $row['rate'], 0.01);
        $this->assertSame([100, 5, 1], array_column(ProductFigures::funnel($range), 'count'));
        $this->assertSame('2026-12-25', ProductFigures::countedRange($range)->from);
    }

    public function test_stock_adds_the_options_that_have_their_own(): void
    {
        $product = AdminRecords::product(['stock_quantity' => 7]);
        $this->assertSame(7, ProductFigures::stock($product->load('variants')));

        $product->variants()->create(['name' => 'Colour', 'value' => 'Red', 'stock_quantity' => 3]);
        $product->variants()->create(['name' => 'Colour', 'value' => 'Blue', 'stock_quantity' => 0]);
        $this->assertSame(3, ProductFigures::stock($product->load('variants')), 'every option has its own stock, so the product number is not for sale');

        $product->variants()->create(['name' => 'Colour', 'value' => 'Green', 'stock_quantity' => null]);
        $this->assertSame(10, ProductFigures::stock($product->load('variants')));
    }

    public function test_wanted_products_are_popular_active_sold_out_and_not_pre_orders(): void
    {
        $views = fn ($product, int $count, string $day = '2026-12-27') => DB::table('product_daily_counts')->insert(['product_id' => $product->id, 'day' => $day, 'views' => $count, 'add_to_carts' => 0]);
        $views($wanted = AdminRecords::product(['name' => 'Wanted', 'stock_quantity' => 0]), 30);
        $views(AdminRecords::product(['name' => 'In stock', 'stock_quantity' => 1]), 30);
        $views(AdminRecords::product(['name' => 'Hidden', 'stock_quantity' => 0, 'is_active' => false]), 30);
        $views(AdminRecords::product(['name' => 'Pre-order', 'stock_quantity' => 0, 'is_preorder' => true]), 30);
        $views(AdminRecords::product(['name' => 'Few views', 'stock_quantity' => 0]), 9);
        $views(AdminRecords::product(['name' => 'Long ago', 'stock_quantity' => 0]), 90, '2026-12-01');

        $this->assertSame([['id' => $wanted->id, 'name' => 'Wanted', 'views' => 30]], ProductFigures::wanted());
    }

    public function test_searches_that_find_nothing_are_told_apart(): void
    {
        DB::table('search_daily_counts')->insert([
            ['day' => '2026-12-20', 'term' => 'tea set', 'searches' => 9, 'zero_results' => 0],
            ['day' => '2026-12-20', 'term' => 'mug', 'searches' => 4, 'zero_results' => 4],
            ['day' => '2026-12-21', 'term' => 'mug', 'searches' => 2, 'zero_results' => 2],
            // Used to find nothing and now does: not reported any more.
            ['day' => '2026-12-21', 'term' => 'coaster', 'searches' => 10, 'zero_results' => 3],
            ['day' => '2026-12-21', 'term' => 'typo', 'searches' => 1, 'zero_results' => 1],
        ]);
        $range = DashboardRange::make('30d');

        $this->assertSame(['coaster', 'tea set', 'mug', 'typo'], array_column(ProductFigures::searches($range)['found'], 'term'));
        $this->assertSame([['term' => 'mug', 'searches' => 6, 'nothing' => true]], ProductFigures::missing($range));
    }

    // ---- Marketing

    /** @return array<string, array{array<string, ?string>, string}> */
    public static function origins(): array
    {
        return [
            'nothing known' => [[], 'Direct or unknown'],
            'a tagged Facebook ad' => [['utm_source' => 'facebook', 'utm_medium' => 'paid', 'utm_campaign' => 'AN | SALES'], 'Paid social'],
            'a Facebook campaign with an unusual medium' => [['utm_source' => 'fb', 'utm_medium' => 'Facebook_Mobile_Feed', 'utm_campaign' => 'AN | SALES'], 'Paid social'],
            'an Instagram bio link' => [['utm_source' => 'ig', 'utm_medium' => 'social'], 'Organic social'],
            'only fbclid, which every Facebook link has' => [['fbclid' => 'abc'], 'Organic social'],
            'a TikTok click id' => [['ttclid' => 'abc'], 'Paid social'],
            'a Google Ads click id' => [['gclid' => 'abc'], 'Paid search'],
            'Google Ads by tag' => [['utm_source' => 'google', 'utm_medium' => 'cpc'], 'Paid search'],
            'ChatGPT' => [['utm_source' => 'chatgpt.com'], 'AI assistants'],
            'a newsletter' => [['utm_source' => 'newsletter', 'utm_medium' => 'email'], 'Email & cart recovery'],
            'something else' => [['utm_source' => 'leaflet'], 'Other campaigns'],
        ];
    }

    /** @param  array<string, ?string>  $facts */
    #[DataProvider('origins')]
    public function test_the_channel_of_an_order(array $facts, string $channel): void
    {
        $this->placed('2026-12-20 12:00', 1000, $facts);

        $rows = Channels::table(PeriodOrders::in(DashboardRange::make('30d')));
        $this->assertSame([$channel, 1, 1000], [$rows[0]['name'], $rows[0]['orders'], $rows[0]['revenue']]);
        $this->assertEqualsWithDelta(100.0, $rows[0]['share'], 0.01);
    }

    public function test_campaigns_coupons_and_recovered_carts(): void
    {
        $tag = ['utm_source' => 'facebook', 'utm_campaign' => 'AN | SALES'];
        $this->placed('2026-12-20 12:00', 1000, $tag + ['coupon_code' => 'WELCOME10', 'discount_amount' => 100]);
        $this->placed('2026-12-20 12:00', 3000, $tag + ['coupon_code' => 'welcome10', 'discount_amount' => 300]);
        $this->placed('2026-12-20 12:00', 5000, $tag + ['status' => 'cancelled', 'coupon_code' => 'WELCOME10', 'discount_amount' => 500]);
        $won = $this->placed('2026-12-21 12:00', 2000);

        foreach ([['open', null], ['recovered', $won->id], ['ordered', null]] as $n => [$status, $order]) {
            AbandonedCheckout::create(['session_token' => 'sess-dashboard-00000'.$n, 'email' => "a{$n}@example.com", 'stage' => 'cart', 'first_activity_at' => now()->subDay(), 'last_activity_at' => now(), 'status' => $status, 'order_id' => $order]);
        }

        $range = DashboardRange::make('30d');
        $orders = PeriodOrders::in($range);

        $this->assertSame(['source' => 'facebook', 'campaign' => 'AN | SALES', 'orders' => 3, 'revenue' => 4000, 'average' => 2000], MarketingFigures::campaigns($orders)[0]);
        $this->assertSame([['code' => 'WELCOME10', 'orders' => 2, 'discount' => 400, 'revenue' => 4000]], MarketingFigures::coupons($orders));

        $recovery = MarketingFigures::recovery($range);
        $this->assertSame([2, 1, 2000], [$recovery['left'], $recovery['recovered'], $recovery['revenue']]);
        $this->assertContains('Email & cart recovery', array_column(Channels::table($orders), 'name'));
    }

    // ---- Needs attention

    public function test_a_quiet_shop_needs_nothing(): void
    {
        $this->assertSame([], NeedsAttention::all());
    }

    public function test_what_needs_attention(): void
    {
        $this->placed('2026-12-20 12:00', 1000, ['payment_method' => 'bkash', 'payment_status' => 'awaiting_verification', 'status' => 'pending']);
        $this->placed('2026-12-20 12:00', 1000, ['payment_method' => 'bkash', 'payment_status' => 'awaiting_verification', 'status' => 'cancelled']);
        foreach (range(1, 10) as $n) {
            $this->placed('2026-12-10 10:00', 1000, ['ship_district' => 'Dhaka', 'ship_thana' => 'Mirpur', 'status' => $n <= 2 ? 'returned' : 'delivered']);
        }
        DB::table('product_daily_counts')->insert(['product_id' => AdminRecords::product(['stock_quantity' => 0])->id, 'day' => '2026-12-27', 'views' => 30, 'add_to_carts' => 0]);
        DB::table('search_daily_counts')->insert(['day' => '2026-12-27', 'term' => 'mug', 'searches' => 4, 'zero_results' => 4]);

        $this->assertSame([
            '1 payment waiting to be verified',
            'Return rate 20% in Mirpur, Dhaka',
            '1 popular product out of stock',
            '“mug” searched 4 times this week, nothing found',
        ], array_column(NeedsAttention::all(), 'text'));
    }
}
