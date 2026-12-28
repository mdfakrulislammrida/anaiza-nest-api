<?php

namespace Tests\Feature\Dashboard;

use App\Models\BlockedContact;
use App\Support\Dashboard\ShopCounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AdminRecords;
use Tests\TestCase;

class ShopEventsTest extends TestCase
{
    use RefreshDatabase;

    private const BROWSER = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36';

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @param  array<string, mixed>  $body */
    private function event(array $body, string $agent = self::BROWSER): TestResponse
    {
        return $this->withHeader('User-Agent', $agent)->postJson('/api/shop-events', $body);
    }

    public function test_views_and_adds_to_cart_add_up_per_dhaka_day(): void
    {
        $product = AdminRecords::product();
        // 19:00 UTC on the 27th is the 28th in Dhaka.
        Carbon::setTestNow('2026-12-27 19:00:00');

        $this->event(['type' => 'product_view', 'product_id' => $product->id])->assertNoContent();
        $this->event(['type' => 'product_view', 'product_id' => $product->id])->assertNoContent();
        $this->event(['type' => 'add_to_cart', 'product_id' => $product->id])->assertNoContent();

        $row = DB::table('product_daily_counts')->sole();
        $this->assertSame(['2026-12-28', 2, 1], [$row->day, (int) $row->views, (int) $row->add_to_carts]);
    }

    public function test_searches_are_counted_by_term_with_those_that_found_nothing(): void
    {
        $this->event(['type' => 'search', 'term' => '  Tea   SET ', 'results' => 12])->assertNoContent();
        $this->event(['type' => 'search', 'term' => 'tea set', 'results' => 0])->assertNoContent();
        $this->event(['type' => 'search', 'term' => 'tea set'])->assertNoContent();

        $row = DB::table('search_daily_counts')->sole();
        $this->assertSame(['tea set', 3, 1], [$row->term, (int) $row->searches, (int) $row->zero_results]);
    }

    /** @return array<string, array{string}> */
    public static function personal(): array
    {
        return ['email' => ['me@example.com'], 'phone' => ['01712345678'], 'phone with spaces' => ['+880 1712-345 678'], 'phone in Bangla digits' => ['০১৭১২৩৪৫৬৭৮'], 'blank' => [" \t "]];
    }

    #[DataProvider('personal')]
    public function test_a_search_that_may_be_someones_own_detail_is_never_kept(string $term): void
    {
        $this->event(['type' => 'search', 'term' => $term, 'results' => 0]);

        $this->assertSame(0, DB::table('search_daily_counts')->count());
    }

    public function test_a_long_search_is_cut_and_bangla_is_kept_whole(): void
    {
        $this->assertSame('চা সেট', ShopCounts::cleanTerm('চা  সেট'));
        $this->assertSame(ShopCounts::MAX_TERM_LENGTH, mb_strlen(ShopCounts::cleanTerm(str_repeat('ab', 90))));
    }

    public function test_invented_terms_cannot_fill_the_table(): void
    {
        $day = now('Asia/Dhaka')->toDateString();
        DB::table('search_daily_counts')->insert(array_map(fn (int $n): array => ['day' => $day, 'term' => "term {$n}", 'searches' => 1, 'zero_results' => 0], range(1, ShopCounts::MAX_TERMS_PER_DAY)));

        $this->event(['type' => 'search', 'term' => 'one more', 'results' => 1])->assertNoContent();
        $this->event(['type' => 'search', 'term' => 'term 7', 'results' => 1])->assertNoContent();

        $this->assertSame(ShopCounts::MAX_TERMS_PER_DAY, DB::table('search_daily_counts')->count());
        $this->assertSame(2, (int) DB::table('search_daily_counts')->where('term', 'term 7')->value('searches'));
    }

    public function test_bots_hidden_products_and_products_that_do_not_exist_are_not_counted(): void
    {
        $product = AdminRecords::product();
        $hidden = AdminRecords::product(['is_active' => false]);

        $this->event(['type' => 'product_view', 'product_id' => $product->id], 'Googlebot/2.1')->assertNoContent();
        $this->event(['type' => 'product_view', 'product_id' => $hidden->id])->assertNoContent();
        $this->event(['type' => 'product_view', 'product_id' => 999999])->assertNoContent();

        $this->assertSame(0, DB::table('product_daily_counts')->count());
    }

    public function test_a_report_that_makes_no_sense_is_refused(): void
    {
        $this->event(['type' => 'purchase', 'product_id' => 1])->assertUnprocessable();
        $this->event(['type' => 'product_view'])->assertUnprocessable();
        $this->event(['type' => 'search'])->assertUnprocessable();
        $this->event(['type' => 'search', 'term' => str_repeat('a', 201)])->assertUnprocessable();
    }

    public function test_a_problem_with_the_counts_never_reaches_the_visitor(): void
    {
        $product = AdminRecords::product();
        Schema::drop('product_daily_counts');

        $this->event(['type' => 'product_view', 'product_id' => $product->id])->assertNoContent();
    }

    public function test_only_totals_are_kept(): void
    {
        $columns = fn (string $table): array => array_values(array_diff(Schema::getColumnListing($table), ['id']));

        $this->assertSame(['product_id', 'day', 'views', 'add_to_carts'], $columns('product_daily_counts'));
        $this->assertSame(['day', 'term', 'searches', 'zero_results'], $columns('search_daily_counts'));
        $this->assertSame(['day', 'metric', 'total'], $columns('shop_daily_counts'));
    }

    public function test_too_many_reports_from_one_address_are_slowed_down(): void
    {
        config(['abuse.throttle_by_ip' => true]);

        foreach (range(1, 120) as $n) {
            $this->event(['type' => 'search', 'term' => 'tea']);
        }

        $this->event(['type' => 'search', 'term' => 'tea'])->assertTooManyRequests();
    }

    public function test_an_order_refused_because_the_buyer_is_blocked_is_counted_and_still_refused_if_counting_fails(): void
    {
        BlockedContact::create(['kind' => 'phone', 'value' => '01711111111']);
        $product = AdminRecords::product(['stock_quantity' => 5]);
        $order = [
            'customer_name' => 'Someone', 'customer_email' => 'someone@example.com', 'customer_phone' => '01711111111', 'customer_address' => 'House 1, Road 2',
            'division' => 'Dhaka', 'district' => 'Dhaka', 'thana' => 'Dhanmondi',
            'payment_method' => 'cod', 'shipping_zone_id' => AdminRecords::shippingZone()->id, 'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ];

        $this->postJson('/api/orders', $order)->assertUnprocessable()->assertJsonValidationErrors('customer_phone');
        $this->assertSame(1, (int) DB::table('shop_daily_counts')->where('metric', ShopCounts::BLOCKED_ORDER)->value('total'));

        Schema::drop('shop_daily_counts');
        $this->postJson('/api/orders', $order)->assertUnprocessable()->assertJsonValidationErrors('customer_phone');
    }

    public function test_old_counts_are_tidied_away(): void
    {
        $product = AdminRecords::product();
        foreach (['2020-01-01', now('Asia/Dhaka')->toDateString()] as $day) {
            DB::table('product_daily_counts')->insert(['product_id' => $product->id, 'day' => $day, 'views' => 1, 'add_to_carts' => 0]);
            DB::table('search_daily_counts')->insert(['day' => $day, 'term' => 'tea', 'searches' => 1, 'zero_results' => 0]);
            DB::table('shop_daily_counts')->insert(['day' => $day, 'metric' => 'blocked_order', 'total' => 1]);
        }

        $this->artisan('system:tidy')->assertSuccessful();

        foreach (['product_daily_counts', 'search_daily_counts', 'shop_daily_counts'] as $table) {
            $this->assertSame(1, DB::table($table)->count(), $table);
        }
    }
}
