<?php

namespace Tests\Feature\Dashboard;

use App\Filament\Pages\Dashboard;
use App\Models\Role;
use App\Models\User;
use Closure;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AdminRecords;
use Tests\Support\DashboardRecords;
use Tests\TestCase;

class DashboardPageTest extends TestCase
{
    use DashboardRecords;
    use RefreshDatabase;

    private const FAILED = 'could not be read just now';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(self::utc('2026-12-28 11:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function admin(): void
    {
        $this->actingAs(User::factory()->create(['role_id' => null]));
    }

    private function records(): void
    {
        $product = AdminRecords::product(['name' => 'Lotus <b>set</b>', 'stock_quantity' => 3]);
        $this->placed('2026-12-20 12:00', 1234, ['courier' => 'steadfast', 'courier_booked_at' => now()->subDays(6), 'delivered_at' => now()->subDays(4), 'ship_district' => 'Dhaka', 'ship_thana' => 'Mirpur', 'utm_source' => 'facebook', 'utm_campaign' => '<script>alert(1)</script>', 'coupon_code' => 'WELCOME10', 'discount_amount' => 50], product: $product);
        DB::table('product_daily_counts')->insert(['product_id' => $product->id, 'day' => '2026-12-20', 'views' => 60, 'add_to_carts' => 4]);
        DB::table('search_daily_counts')->insert(['day' => '2026-12-27', 'term' => '<i>mug</i>', 'searches' => 4, 'zero_results' => 4]);
    }

    /** @return array<string, array{string, string}> */
    public static function tabs(): array
    {
        return [
            'overview' => ['overview', '৳1,234'],
            'traffic' => ['traffic', 'Where orders come from'],
            'seo' => ['seo', 'Search Console'],
            'sales' => ['sales', 'When orders come in'],
            'delivery' => ['delivery', 'Steadfast'],
            'products' => ['products', 'Lotus &lt;b&gt;set&lt;/b&gt;'],
            'marketing' => ['marketing', '&lt;script&gt;alert(1)&lt;/script&gt;'],
        ];
    }

    #[DataProvider('tabs')]
    public function test_every_tab_shows_its_figures_with_text_made_safe(string $tab, string $sees): void
    {
        $this->admin();
        $this->records();

        $this->get('/admin?tab='.$tab)->assertOk()->assertSee($sees, false)
            ->assertDontSee(self::FAILED)->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('<i>mug</i>', false);
    }

    #[DataProvider('tabs')]
    public function test_every_tab_works_in_an_empty_shop(string $tab): void
    {
        $this->admin();

        $this->get('/admin?tab='.$tab)->assertOk()->assertDontSee(self::FAILED)->assertSee('Nothing needs you right now.');
    }

    public function test_staff_with_a_role_see_a_welcome_and_no_figure_whatever_their_permissions(): void
    {
        $this->records();
        $role = Role::create(['name' => 'Manager', 'slug' => 'manager', 'permissions' => array_keys(Role::PERMISSIONS)]);
        $this->actingAs(User::factory()->create(['role_id' => $role->id, 'name' => 'Rima']));

        foreach (array_keys(Dashboard::TABS) as $tab) {
            $this->get('/admin?tab='.$tab)->assertOk()->assertSee('Welcome, Rima')->assertDontSee('1,234')->assertDontSee('Website performance')->assertDontSee('Needs attention');
        }

        Livewire::test(Dashboard::class)->call('openTab', 'sales')->call('choose', '7d')->assertSee('Welcome, Rima')->assertDontSee('1,234')->assertDontSee('Lifetime');
    }

    public function test_the_colours_follow_the_admin_theme_and_none_is_forced(): void
    {
        $this->admin();
        $html = $this->get('/admin')->assertOk()->getContent();
        $css = view('filament.dashboard.styles')->render();

        $this->assertStringContainsString($css, $html);
        $this->assertSame(1, preg_match('/^ {4}\.wpd \{([^}]*)\}/m', $css, $light));
        $this->assertSame(1, preg_match('/^ {4}\.dark \.wpd \{([^}]*)\}/m', $css, $dark));
        $this->assertStringContainsString('color-scheme: light', $light[1]);
        $this->assertStringContainsString('color-scheme: dark', $dark[1]);

        // Every colour that changes has both versions; the gold accent is one and the same.
        $names = fn (string $block): array => collect(preg_match_all('/(--[a-z-]+):/', $block, $found) ? $found[1] : [])->sort()->values()->all();
        $this->assertSame($names($light[1]), collect([...$names($dark[1]), '--gold'])->sort()->values()->all());
        $this->assertStringContainsString('--gold: #F5A524', $light[1]);

        // Light, dark and system are all on offer, and the page takes no side.
        $this->assertStringContainsString("localStorage.getItem('theme') ?? 'system'", $html);
        $this->assertStringContainsString('fi-theme-switcher', $html);
    }

    public function test_the_page_uses_the_whole_width_and_other_pages_keep_theirs(): void
    {
        $this->admin();
        $main = fn (string $path): string => preg_match('/<main\s+class="([^"]*)"/', $this->get($path)->assertOk()->getContent(), $found) ? $found[1] : '';

        $this->assertStringContainsString('max-w-full', $main('/admin'));
        $this->assertStringContainsString('max-w-7xl', $main('/admin/orders'));
    }

    public function test_the_menu_folds_to_icons_on_a_desktop_and_every_item_has_one(): void
    {
        $this->admin();
        $panel = Filament::getPanel('admin');

        $this->assertTrue($panel->isSidebarCollapsibleOnDesktop());
        $this->assertFalse($panel->isSidebarFullyCollapsibleOnDesktop());

        foreach (['/admin', '/admin/orders'] as $path) {
            $this->get($path)->assertOk()->assertSee('Collapse sidebar')->assertSee('Expand sidebar');
        }

        $items = collect(Filament::getNavigation())->flatMap(fn (NavigationGroup $group) => $group->getItems());
        $this->assertGreaterThan(30, $items->count());

        foreach ($items as $item) {
            $this->assertNotEmpty($item->getIcon(), $item->getLabel().' would be an empty space in the folded menu');
        }
    }

    public function test_a_visitor_is_sent_to_sign_in(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');
    }

    public function test_dates_and_tabs_can_be_changed(): void
    {
        $this->admin();
        $this->placed('2026-12-28 09:00', 1111);
        $this->placed('2026-12-01 09:00', 2222);

        $revenue = fn (string $shown): Closure => fn (array $data): bool => $data['cards'][1]['value'] === $shown;

        Livewire::test(Dashboard::class)
            ->assertViewHas('data', $revenue('৳3,333'))
            ->call('choose', 'today')->assertViewHas('data', $revenue('৳1,111'))->assertSee('yesterday by this time')
            ->call('choose', 'custom')->assertSet('from', '2026-11-29')->assertSet('to', '2026-12-28')
            ->set('to', '2026-12-02')->assertViewHas('data', $revenue('৳2,222'))->assertSee('29 Nov – 2 Dec 2026')
            ->call('openTab', 'delivery')->assertSee('By courier');
    }

    /** @return array<string, array{string}> */
    public static function oddAddresses(): array
    {
        return [
            'unknown tab' => ['?tab=../../etc'],
            'unknown range' => ['?range=forever'],
            'broken dates' => ['?range=custom&from=abc&to=%27'],
            'a list where text belongs' => ['?tab[]=sales&range[]=7d'],
        ];
    }

    #[DataProvider('oddAddresses')]
    public function test_an_odd_address_falls_back(string $query): void
    {
        $this->admin();

        $this->get('/admin'.$query)->assertOk()->assertSee('Website performance')->assertDontSee(self::FAILED);
    }

    public function test_figures_that_cannot_be_read_do_not_take_the_admin_down(): void
    {
        $this->admin();
        // As on the first request after an update, before the migration has run.
        Schema::drop('product_daily_counts');

        $this->get('/admin?tab=products')->assertOk()->assertSee(self::FAILED);
        $this->get('/admin')->assertOk()->assertSee('Website orders');
    }

    public function test_nothing_outside_the_shop_is_called(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $this->admin();
        $this->records();

        foreach (array_keys(Dashboard::TABS) as $tab) {
            $this->get('/admin?tab='.$tab)->assertOk();
        }

        Http::assertNothingSent();
    }

    public function test_the_number_of_queries_does_not_grow_with_the_orders(): void
    {
        $this->admin();
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            foreach (array_keys(Dashboard::TABS) as $tab) {
                $this->get('/admin?tab='.$tab)->assertOk();
            }

            return count(DB::getQueryLog());
        };

        $this->records();
        $few = $count();
        $product = AdminRecords::product(['name' => 'Second', 'slug' => 'second']);
        foreach (range(1, 25) as $n) {
            $this->placed('2026-12-20 12:00', 500, ['ship_district' => 'Dhaka', 'utm_source' => 'facebook'], product: $product);
        }

        $this->assertLessThanOrEqual($few + 6, $count());
    }
}
