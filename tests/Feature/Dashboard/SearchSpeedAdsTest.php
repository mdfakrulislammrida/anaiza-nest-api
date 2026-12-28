<?php

namespace Tests\Feature\Dashboard;

use App\Filament\Pages\Dashboard;
use App\Livewire\LoadVisits;
use App\Models\DashboardConnection;
use App\Models\Role;
use App\Models\User;
use App\Support\Dashboard\AdFigures;
use App\Support\Dashboard\DashboardRange;
use App\Support\Dashboard\NeedsAttention;
use App\Support\Dashboard\PeriodOrders;
use App\Support\Dashboard\SearchFigures;
use App\Support\Dashboard\Sources\SearchAccount;
use App\Support\Dashboard\Sources\Snapshots;
use App\Support\Dashboard\SpeedFigures;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\DashboardRecords;
use Tests\Support\FakeSources;
use Tests\TestCase;

/** Search Console (connected with a button), PageSpeed and Meta Ads on the dashboard. */
class SearchSpeedAdsTest extends TestCase
{
    use DashboardRecords;
    use FakeSources;
    use RefreshDatabase;

    private const CALLBACK = '/admin/search-console/callback';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'http://localhost', 'dashboard.google_key_file' => null, 'dashboard.ga4_property' => null, 'dashboard.clarity_token' => null, 'dashboard.search_property' => null,
            'dashboard.search_client_id' => null, 'dashboard.search_client_secret' => null, 'dashboard.pagespeed_key' => null, 'dashboard.pagespeed_urls' => null, 'dashboard.meta_token' => null, 'dashboard.meta_account' => null, 'dashboard.meta_rate' => 0.0]);
        Carbon::setTestNow(self::utc('2026-12-28 11:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function admin(): User
    {
        $this->actingAs($user = User::factory()->create(['role_id' => null, 'name' => 'Owner']));

        return $user;
    }

    private function staff(): void
    {
        $role = Role::create(['name' => 'Manager', 'slug' => 'manager', 'permissions' => array_keys(Role::PERMISSIONS)]);
        $this->actingAs(User::factory()->create(['role_id' => $role->id]));
    }

    /** @return list<Request> */
    private function sentTo(string $part): array
    {
        return Http::recorded(fn (Request $request): bool => str_contains($request->url(), $part))->map(fn (array $pair): Request => $pair[0])->values()->all();
    }

    /** Presses the button. @return array<string, string> what Google is told */
    private function press(): array
    {
        $address = Livewire::test(Dashboard::class)->call('connectSearchConsole')->effects['redirect'];
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $address);
        parse_str((string) parse_url($address, PHP_URL_QUERY), $told);

        return $told;
    }

    // ---- connecting

    public function test_connecting_asks_google_for_reading_only_and_keeps_the_secret_encrypted(): void
    {
        $this->admin();
        $this->setUpSearch();
        $this->fakeSources();
        $this->get('/admin?tab=seo')->assertOk()->assertSee('Connect Search Console')->assertDontSee('Disconnect');

        $told = $this->press();
        $this->assertSame(['client-1', 'http://localhost'.self::CALLBACK, 'code', SearchAccount::SCOPE, 'offline', 'S256'],
            [$told['client_id'], $told['redirect_uri'], $told['response_type'], $told['scope'], $told['access_type'], $told['code_challenge_method']]);
        $this->assertStringContainsString('consent', $told['prompt']);
        Http::assertNothingSent();

        $this->get(self::CALLBACK.'?code=one-time&state='.$told['state'])->assertRedirect(Dashboard::getUrl(['tab' => 'seo']));

        $exchange = $this->sentTo('/token')[0];
        $this->assertSame(['one-time', 'http://localhost'.self::CALLBACK], [$exchange['code'], $exchange['redirect_uri']]);
        $this->assertSame($told['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $exchange['code_verifier'], true)), '+/', '-_'), '='));
        $this->assertSame('https://searchconsole.googleapis.com/webmasters/v3/sites/https%3A%2F%2Fanaizanest.com%2F', $this->sentTo('/sites/')[0]->url());

        $row = DB::table('dashboard_connections')->sole();
        $this->assertStringNotContainsString(self::REFRESH_TOKEN, json_encode($row));
        $this->assertSame([self::REFRESH_TOKEN, 'Owner', null, null], [($kept = SearchAccount::connection())->secret, $kept->connected_by, $kept->expires_at, $kept->ended_at]);
        $this->assertStringNotContainsString(self::REFRESH_TOKEN, $kept->toJson());
        $this->get('/admin?tab=seo')->assertSee('Disconnect')->assertSee('connected 28 Dec 2026 by Owner')->assertSee('Getting these dates from Search Console');
    }

    public function test_a_way_back_that_was_not_begun_here_is_refused(): void
    {
        $this->admin();
        $this->setUpSearch();
        $this->fakeSources();

        $this->get(self::CALLBACK.'?code=x&state=')->assertRedirect();
        $this->get(self::CALLBACK.'?code=x&state=guess')->assertRedirect();
        $this->get(self::CALLBACK.'?code[]=x&state[]=guess')->assertRedirect();

        // A wrong state uses the sign-in up, and so does time.
        $state = $this->press()['state'];
        $this->get(self::CALLBACK.'?code=x&state=wrong')->assertRedirect();
        $this->get(self::CALLBACK.'?code=x&state='.$state)->assertRedirect();
        $state = $this->press()['state'];
        Carbon::setTestNow(now()->addMinutes(16));
        $this->get(self::CALLBACK.'?code=x&state='.$state)->assertRedirect();
        // Another admin in the same browser is another person.
        $state = $this->press()['state'];
        $this->admin();
        $this->get(self::CALLBACK.'?code=x&state='.$state)->assertRedirect();

        Http::assertNothingSent();
        $this->assertNull(SearchAccount::connection());
    }

    public function test_only_full_admins_can_connect_come_back_or_disconnect(): void
    {
        $this->connectSearch();
        $this->fakeSources();

        $this->get(self::CALLBACK.'?code=x&state=y')->assertRedirect(route('filament.admin.auth.login'));
        $this->staff();
        $this->get(self::CALLBACK.'?code=x&state=y')->assertForbidden();
        Livewire::test(Dashboard::class)->call('connectSearchConsole')->assertForbidden();
        Livewire::test(Dashboard::class)->call('disconnectSearchConsole')->assertForbidden();
        $this->get('/admin?tab=seo')->assertDontSee('Search Console');

        $this->assertNotNull(SearchAccount::connection());
        Http::assertNothingSent();
    }

    /** @return array<string, array{array<string, Closure>, string, bool}> what Google answers, what is said, whether the permission is given back */
    public static function refusals(): array
    {
        $token = ['access_token' => self::GOOGLE_TOKEN, 'scope' => SearchAccount::SCOPE, 'refresh_token' => self::REFRESH_TOKEN];

        return [
            'box not ticked' => [['refresh' => fn () => Http::response(['scope' => 'openid'] + $token)], 'Reading Search Console was not allowed', true],
            'nothing lasting' => [['refresh' => fn () => Http::response(array_diff_key($token, ['refresh_token' => 1]))], 'Google gave no lasting permission', false],
            'another account' => [['site' => fn () => Http::response(['error' => ['message' => 'User does not have sufficient permission']], 403)], 'This Google account cannot read https://anaizanest.com/', true],
            'not verified' => [['site' => fn () => Http::response(['permissionLevel' => 'siteUnverifiedUser'])], 'This Google account cannot read https://anaizanest.com/', true],
            'wrong secret' => [['refresh' => fn () => Http::response(['error' => 'invalid_client', 'error_description' => 'Unauthorized'], 401)], 'Google does not accept the client ID and secret (401)', false],
            'google away' => [['refresh' => fn () => throw new ConnectionException('cURL error 28')], 'Google sign-in could not be reached', false],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_sign_in_that_cannot_be_used_is_not_kept_and_says_why(array $answers, string $says, bool $givenBack): void
    {
        $this->admin();
        $this->setUpSearch();
        $this->fakeSources($answers);

        $this->get(self::CALLBACK.'?code=x&state='.$this->press()['state'])->assertRedirect();

        $this->assertNull(SearchAccount::connection());
        $this->assertStringContainsString($says, json_encode(session('filament.notifications'), JSON_UNESCAPED_SLASHES));
        $this->assertCount($givenBack ? 1 : 0, $this->sentTo('/revoke'));
    }

    public function test_saying_no_at_google_changes_nothing(): void
    {
        $this->admin();
        $this->connectSearch();
        $this->fakeSources();

        $this->get(self::CALLBACK.'?error=access_denied&state='.$this->press()['state'])->assertRedirect();

        $this->assertNotNull(SearchAccount::connection());
        $this->assertStringContainsString('Google was not given permission', json_encode(session('filament.notifications')));
        Http::assertNothingSent();
    }

    public function test_the_admin_opened_at_another_address_is_told_so_instead_of_failing_later(): void
    {
        $this->admin();
        $this->setUpSearch();
        config(['app.url' => 'https://api.example.test']);

        Livewire::test(Dashboard::class)->call('connectSearchConsole')->assertNoRedirect()->assertNotified('Open the admin at its own address first');
    }

    public function test_an_app_still_in_testing_is_pointed_out_before_google_ends_it(): void
    {
        $this->admin();
        $this->setUpSearch();
        $this->fakeSources(['refresh' => Http::response(['access_token' => self::GOOGLE_TOKEN, 'scope' => SearchAccount::SCOPE, 'refresh_token' => self::REFRESH_TOKEN, 'refresh_token_expires_in' => 604799])]);

        $this->get(self::CALLBACK.'?code=x&state='.$this->press()['state']);

        $this->get('/admin?tab=seo')->assertSee('Google will end this connection on 4 Jan 2027')->assertSee('Search Console disconnects on 4 Jan');
        $this->artisan('dashboard:check')->expectsOutputToContain('Publish it, then connect again')->assertSuccessful();
    }

    public function test_disconnecting_ends_it_at_google_and_removes_everything_here(): void
    {
        $this->admin();
        $this->connectSearch();
        $this->fakeSources();
        $this->artisan('dashboard:sync');
        $this->assertGreaterThan(0, DB::table('dashboard_snapshots')->where('source', 'gsc')->count());

        Livewire::test(Dashboard::class, ['tab' => 'seo'])->call('disconnectSearchConsole')->assertNotified('Search Console is disconnected');

        $this->assertSame(self::REFRESH_TOKEN, $this->sentTo('/revoke')[0]['token']);
        $this->assertSame([0, 0], [DB::table('dashboard_connections')->count(), DB::table('dashboard_snapshots')->where('source', 'gsc')->count()]);
        $this->assertNull(Cache::get('dashboard:search-console'));
    }

    public function test_disconnecting_works_here_even_when_google_does_not_answer(): void
    {
        $this->admin();
        $this->connectSearch();
        $this->fakeSources(['revoke' => fn () => throw new ConnectionException('down')]);

        Livewire::test(Dashboard::class)->call('disconnectSearchConsole')->assertNotified('Search Console is disconnected here');

        $this->assertNull(SearchAccount::connection());
    }

    public function test_a_connection_that_google_ended_is_noticed_once_and_asks_to_connect_again(): void
    {
        $this->admin();
        $this->connectSearch();
        $ended = false;
        $this->fakeSources(['refresh' => function () use (&$ended) {
            return $ended ? Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400) : Http::response(['access_token' => self::GOOGLE_TOKEN]);
        }]);
        $this->artisan('dashboard:sync');

        $ended = true;
        Carbon::setTestNow(now()->addHours(7));
        $this->artisan('dashboard:sync')->assertSuccessful();
        $asked = count($this->sentTo('/token'));
        Carbon::setTestNow(now()->addHours(2));
        $this->artisan('dashboard:sync')->expectsOutputToContain('the connection has ended')->assertSuccessful();

        $this->assertCount($asked, $this->sentTo('/token'), 'Google is not asked again');
        $this->assertContains('Search Console needs connecting again', array_column(NeedsAttention::all(), 'text'));
        $this->get('/admin?tab=seo&range=7d')->assertOk()->assertSee('Google has ended the connection')->assertSee('Connect Search Console')->assertSee('gift box dhaka');
        $this->artisan('dashboard:check')->expectsOutputToContain('The connection to Search Console has ended')->assertFailed();
    }

    public function test_a_changed_application_key_means_connecting_again_and_not_an_error(): void
    {
        $this->admin();
        $this->connectSearch();
        DB::table('dashboard_connections')->update(['secret' => 'not readable']);
        $this->fakeSources();

        $this->artisan('dashboard:sync')->assertSuccessful();

        $this->get('/admin?tab=seo')->assertOk()->assertSee('Google has ended the connection');
        Http::assertNothingSent();
    }

    // ---- what Search Console says

    public function test_search_figures_end_on_the_last_finished_day_and_compare_the_same_length(): void
    {
        $this->admin();
        $this->connectSearch();
        $this->fakeSources();
        $this->artisan('dashboard:sync')->assertSuccessful();

        $query = collect($this->sentTo('searchAnalytics'))->first(fn (Request $request): bool => $request['dimensions'] === ['query']);
        $this->assertSame(['2026-12-19', '2026-12-25', 'final'], [$query['startDate'], $query['endDate'], $query['dataState']]);
        $this->assertSame(['Bearer '.self::GOOGLE_TOKEN], $query->header('Authorization'));

        $figures = SearchFigures::in(DashboardRange::make('7d'))['figures'];
        $this->assertSame('19 Dec – 25 Dec', $figures['days']);
        $this->assertEquals([70, 700, 10.0, 6.0], [$figures['clicks']['value'], $figures['shown']['value'], $figures['rate']['value'], $figures['position']['value']]);
        $this->assertSame(['▲ 100%', '▲ 2.0 places', 'good'], [$figures['clicks']['change']['text'], $figures['position']['change']['text'], $figures['position']['change']['tone']]);
        $this->assertSame(['gift box dhaka'], array_column($figures['almost'], 'term'), 'not 7.9, not 24, and not one shown four times');
        // One page under two addresses is one line, its place weighed by how often each was shown.
        $this->assertEquals([['path' => '/', 'clicks' => 25, 'shown' => 500, 'rate' => 5.0, 'position' => 6.0], ['path' => '/product/lotus-set', 'clicks' => 18, 'shown' => 300, 'rate' => 6.0, 'position' => 4.0]], $figures['pages']);

        $this->get('/admin?tab=seo&range=7d')->assertOk()->assertSee('tea set <b>')->assertDontSee('tea set <b>', false)->assertSee('#11.6')->assertSee('shown 790 times')->assertSee('19 Dec – 25 Dec');
        $this->get('/admin?tab=seo&range=today')->assertOk()->assertSee('Google has nothing of today yet')->assertSee('gift box dhaka');
        $this->get('/admin?range=7d')->assertSee('Google clicks');
        $this->get('/admin?range=today')->assertDontSee('Google clicks');
    }

    public function test_custom_dates_are_fetched_after_the_page_and_cut_to_the_finished_days(): void
    {
        $this->admin();
        $this->connectSearch();
        $this->fakeSources();
        $address = '/admin?tab=seo&range=custom&from=2026-12-22&to=2026-12-28';

        $this->get($address)->assertOk()->assertSee('Getting these dates from Search Console');
        Http::assertNothingSent();
        Livewire::test(LoadVisits::class, ['what' => 'search', 'range' => 'custom', 'from' => '2026-12-22', 'to' => '2026-12-28'])->call('load')->assertDispatched('visits-loaded');
        $this->get($address)->assertSee('22 Dec – 25 Dec')->assertDontSee('Getting these dates');

        // Days Google has not finished at all.
        Livewire::test(LoadVisits::class, ['what' => 'search', 'range' => 'custom', 'from' => '2026-12-27', 'to' => '2026-12-28'])->call('load');
        $this->get('/admin?tab=seo&range=custom&from=2026-12-27&to=2026-12-28')->assertOk()->assertSee('Google has not finished these days yet');
    }

    public function test_search_console_is_asked_every_six_hours_not_at_every_run(): void
    {
        $this->connectSearch();
        $this->fakeSources();
        $this->artisan('dashboard:sync');
        $asked = count($this->sentTo('searchAnalytics'));
        $this->assertSame(6, $asked, 'three questions for each of two ranges');

        foreach (range(1, 23) as $quarter) {
            Carbon::setTestNow(now()->addMinutes(15));
            $this->artisan('dashboard:sync');
        }
        $this->assertCount($asked, $this->sentTo('searchAnalytics'));
        Carbon::setTestNow(now()->addMinutes(15));
        $this->artisan('dashboard:sync');
        $this->assertCount(2 * $asked, $this->sentTo('searchAnalytics'));
    }

    // ---- pages in Google

    public function test_every_page_of_the_sitemap_is_looked_up_and_again_after_three_days(): void
    {
        $this->admin();
        $this->connectSearch();
        $this->fakeSources();
        $this->artisan('dashboard:sync')->expectsOutputToContain('4 looked up');

        $this->assertSame(['https://anaizanest.com/', 'https://anaizanest.com/'], [$this->sentTo('index:inspect')[0]['inspectionUrl'], $this->sentTo('index:inspect')[0]['siteUrl']]);
        $this->assertStringNotContainsString('elsewhere', json_encode(array_map(fn (Request $request) => $request->data(), $this->sentTo('index:inspect'))));
        $index = SearchFigures::in(DashboardRange::make('7d'))['index'];
        $this->assertSame([4, 4, 3], [$index['total'], $index['known'], $index['indexed']]);
        $this->assertSame([['state' => 'Discovered - currently not indexed', 'count' => 1, 'pages' => ['/product/new-cup']]], $index['missing']);
        $this->get('/admin?tab=seo')->assertSee('Discovered - currently not indexed · 1 page');

        Carbon::setTestNow(now()->addDays(2));
        $this->artisan('dashboard:sync');
        $this->assertCount(4, $this->sentTo('index:inspect'));
        Carbon::setTestNow(now()->addDays(2));
        $this->artisan('dashboard:sync');
        $this->assertCount(8, $this->sentTo('index:inspect'));
    }

    public function test_looking_up_pages_stays_far_under_what_google_allows_and_keeps_what_it_has(): void
    {
        $this->connectSearch();
        $broken = false;
        $this->fakeSources([
            'sitemap' => Http::response(self::sitemap(array_map(fn (int $n): string => "product/p{$n}", range(1, 1500)))),
            'inspect' => function (Request $request) use (&$broken) {
                return $broken ? Http::response(['error' => ['message' => 'Quota exceeded']], 429) : (str_ends_with($request['inspectionUrl'], '/p3') ? Http::response([], 500) : Http::response(['inspectionResult' => ['indexStatusResult' => ['verdict' => 'PASS']]]));
            },
        ]);

        $this->assertSame(20, SearchFigures::refreshIndex(microtime(true) + 40));
        $this->assertSame(0, SearchFigures::refreshIndex(microtime(true) + 40), 'one run at a time');
        $index = SearchFigures::in(DashboardRange::make('7d'))['index'];
        $this->assertSame([1000, 19], [$index['total'], $index['known']], 'one page Google cannot look up is passed over');
        $this->assertLessThan(2000, 20 * 24 * 4);

        Carbon::setTestNow(now()->addMinutes(15));
        $this->assertSame(0, SearchFigures::refreshIndex(microtime(true) + 5), 'no time left: the next run goes on');
        Carbon::setTestNow(now()->addMinutes(15));
        $broken = true;
        $this->assertNull(SearchFigures::refreshIndex(microtime(true) + 40));
        $index = SearchFigures::in(DashboardRange::make('7d'))['index'];
        $this->assertSame(19, $index['known']);
        $this->assertStringContainsString('too many requests', $index['source']->problem);
    }

    // ---- page speed

    public function test_speed_is_measured_for_one_page_a_run_and_each_page_once_a_day(): void
    {
        $this->admin();
        $this->connectSpeed();
        Snapshots::save('ga4', '30d', ['landing' => [['path' => '/'], ['path' => '/product/lotus-set']]]);
        $this->fakeSources();
        $this->assertSame(['https://anaizanest.com/', 'https://anaizanest.com/shop', 'https://anaizanest.com/product/lotus-set'], SpeedFigures::addresses());

        foreach (range(1, 10) as $hour) {
            $this->artisan('dashboard:speed')->assertSuccessful();
            $this->assertCount(min($hour, 3), $this->sentTo('pagespeedonline'));
            Carbon::setTestNow(now()->addHour());
        }

        $request = $this->sentTo('pagespeedonline')[0];
        $this->assertSame([self::SPEED_KEY], $request->header('X-Goog-Api-Key'));
        $this->assertStringNotContainsString(self::SPEED_KEY, $request->url());
        $this->assertStringContainsString('strategy=mobile', $request->url());

        $page = SpeedFigures::all()['pages'][0];
        $this->assertSame('Real visitors', $page['from']);
        $this->assertSame([['84', 'warn'], ['2.1 s', 'good'], ['0.05', 'good'], ['240 ms', 'warn']], array_map(fn (array $figure): array => [$figure['value'], $figure['tone']], $page['figures']));
        $this->get('/admin?tab=seo')->assertOk()->assertSee('Load (LCP)')->assertSee('2.1 s');
    }

    public function test_without_enough_visitors_googles_own_test_is_shown_and_a_failure_keeps_it(): void
    {
        $this->admin();
        $this->connectSpeed();
        config(['dashboard.pagespeed_urls' => ' https://anaizanest.com/ , nonsense, ']);
        $down = false;
        $this->fakeSources(['speed' => function () use (&$down) {
            return $down ? Http::response(['error' => ['message' => 'The provided API key has an IP address restriction. The originating IP address of the call (203.0.113.9) violates this restriction.']], 403) : Http::response(self::speed(null));
        }]);
        $this->artisan('dashboard:speed');

        $page = SpeedFigures::all()['pages'][0];
        $this->assertSame(['Google\'s test', '4.4 s', '–'], [$page['from'], $page['figures'][1]['value'], str_replace('—', '–', $page['figures'][3]['value'])]);

        $down = true;
        Carbon::setTestNow(now()->addDays(3));
        $this->artisan('dashboard:speed')->assertSuccessful();
        $this->get('/admin?tab=seo')->assertOk()->assertSee('4.4 s')->assertSee('Stale')->assertSee('PageSpeed Insights refused the key (403)');
        $this->artisan('dashboard:check')->expectsOutputToContain('203.0.113.9')->assertFailed();
    }

    // ---- Meta ads

    public function test_the_return_on_ads_is_the_shops_own_with_metas_beside_it(): void
    {
        $this->admin();
        $this->connectMeta();
        $this->fakeSources();
        $this->artisan('dashboard:sync')->assertSuccessful();

        $sales = ['utm_source' => 'facebook', 'utm_medium' => 'paid'];
        $this->placed('2026-12-27 10:00', 3000, ['utm_campaign' => 'an | sales | broad'] + $sales);
        $this->placed('2026-12-27 11:00', 3000, ['utm_campaign' => '111222333'] + $sales);
        $this->placed('2026-12-27 12:00', 900, ['utm_campaign' => 'AN | SALES | Broad', 'status' => 'cancelled'] + $sales);
        $this->placed('2026-12-27 12:00', 700, ['utm_campaign' => 'AN | SALES | Broad', 'status' => 'pending'] + $sales);
        // The same name on another platform, a tag that matches nothing, and an order with no tag.
        $this->placed('2026-12-27 13:00', 5000, ['utm_campaign' => 'AN | SALES | Broad', 'utm_source' => 'google', 'utm_medium' => 'cpc']);
        $this->placed('2026-12-27 13:00', 800, ['utm_campaign' => 'Old name', 'utm_source' => 'ig', 'utm_medium' => 'paid']);
        $this->placed('2026-12-27 13:00', 400);

        $ad = AdFigures::in(PeriodOrders::in(DashboardRange::make('7d')))['figures'];
        $broad = $ad['campaigns'][0];
        $this->assertSame(['AN | SALES | Broad', 1200, 3, 6000, 5.0, 400, 6], [$broad['name'], $broad['taka'], $broad['orders'], $broad['revenue'], $broad['return'], $broad['cost'], $broad['meta_orders']]);
        $this->assertEqualsWithDelta(8.0, $broad['meta_return'], 0.001, 'Meta\'s purchases are counted under one name, not added up');
        $this->assertSame([0, 0.0, null], [$ad['campaigns'][1]['orders'], $ad['campaigns'][1]['return'], $ad['campaigns'][1]['cost']]);
        $this->assertSame([15.5, 1860, 3], [$ad['total']['spend'], $ad['total']['taka'], $ad['total']['orders']]);
        $this->assertSame(['orders' => 1, 'revenue' => 800], $ad['other']);
        $this->assertSame(['new' => 3, 'returning' => 0], $ad['new']);

        $this->get('/admin?tab=marketing&range=7d')->assertOk()->assertSee('৳1,860')->assertSee('$15.50')->assertSee('5.0×')->assertSee('Meta says 5.2×')->assertSee('Winter <b>')->assertDontSee('Winter <b>', false)
            ->assertSee('utm_campaign={{campaign.name}}')->assertSee('Orders by campaign (UTM)');
    }

    public function test_meta_is_asked_read_only_with_the_token_out_of_the_address_and_every_page_of_the_answer(): void
    {
        $this->connectMeta();
        $row = ['campaign_id' => '1', 'campaign_name' => 'A', 'spend' => '1', 'account_currency' => 'USD'];
        $this->fakeSources(['meta' => fn (Request $request) => str_contains($request->url(), 'after=NEXT')
            ? Http::response(['data' => [['campaign_id' => '2', 'campaign_name' => 'B'] + $row]])
            : Http::response(['data' => [$row], 'paging' => ['cursors' => ['after' => 'NEXT'], 'next' => 'https://graph.facebook.com/x?access_token=secret']])]);

        AdFigures::ranges()->refresh(DashboardRange::make('7d'));

        $this->assertCount(2, $asked = $this->sentTo('graph.facebook.com'));
        foreach ($asked as $request) {
            $this->assertSame(['GET', ['Bearer '.self::META_TOKEN]], [$request->method(), $request->header('Authorization')]);
            $this->assertStringNotContainsString(self::META_TOKEN, $request->url());
        }
        $this->assertStringContainsString('/act_12345678/insights', $asked[0]->url());
        $this->assertSame(['since' => '2026-12-22', 'until' => '2026-12-28'], json_decode($asked[0]['time_range'], true));
        $this->assertCount(2, AdFigures::in(PeriodOrders::in(DashboardRange::make('7d')))['figures']['campaigns']);
    }

    public function test_without_a_rate_spend_shows_in_dollars_and_no_return_is_made_up(): void
    {
        $this->admin();
        $this->connectMeta(0);
        $this->fakeSources();
        $this->artisan('dashboard:sync');
        $this->placed('2026-12-27 10:00', 3000, ['utm_campaign' => '111222333', 'utm_source' => 'facebook']);

        $this->get('/admin?tab=marketing&range=7d')->assertOk()->assertSee('$15.50')->assertSee('Set META_ADS_BDT_RATE')->assertDontSee('5.0×');
        $this->assertSame([], AdFigures::alerts());
        $this->artisan('dashboard:check')->expectsOutputToContain('META_ADS_BDT_RATE is not set')->assertSuccessful();
    }

    public function test_a_campaign_that_loses_money_needs_attention_but_not_when_tags_are_missing(): void
    {
        $this->connectMeta(1000);
        $this->fakeSources();
        $this->artisan('dashboard:sync');
        $this->assertSame([], AdFigures::alerts(), 'no order carries a campaign: that says nothing about the ads');

        $this->placed('2026-12-27 10:00', 3000, ['utm_campaign' => '111222333', 'utm_source' => 'facebook']);
        $this->assertSame('Ad “AN | SALES | Broad”: ৳10,000 spent, ৳3,000 back this week', AdFigures::alerts()[0]['text']);
    }

    public function test_meta_is_asked_hourly(): void
    {
        $this->connectMeta();
        $this->fakeSources();

        foreach (range(0, 7) as $quarter) {
            Carbon::setTestNow(self::utc('2026-12-28 11:00')->addMinutes(15 * $quarter));
            $this->artisan('dashboard:sync');
        }

        $this->assertCount(6, $this->sentTo('graph.facebook.com'), 'three ranges, twice in two hours');
    }

    // ---- when something is wrong

    /** @return array<string, array{Closure, string}> */
    public static function metaTroubles(): array
    {
        $says = fn (int $code, int $status = 400): Closure => fn () => Http::response(['error' => ['message' => 'Malformed access token '.str_repeat('EAAB1', 20), 'code' => $code]], $status);

        return [
            'token' => [$says(190), 'Meta Ads refused the token (400)'],
            'rights' => [$says(200, 403), 'Meta Ads does not let this token read the ad account (403)'],
            'too many' => [$says(17), 'Meta Ads says there were too many requests (400)'],
            'down' => [fn () => Http::response('', 502), 'Meta Ads has a problem on its side (502)'],
            'away' => [fn () => throw new ConnectionException('cURL error 28'), 'Meta Ads could not be reached'],
            'not json' => [fn () => Http::response('<html>'), 'Meta Ads sent an answer that could not be read'],
        ];
    }

    #[DataProvider('metaTroubles')]
    public function test_when_meta_fails_the_last_figures_stay(Closure $trouble, string $says): void
    {
        $this->admin();
        $this->connectMeta();
        $now = null;
        $this->fakeSources(['meta' => function (Request $request) use (&$now) {
            return $now === null ? Http::response(self::meta($request)) : $now($request);
        }]);
        $this->artisan('dashboard:sync');
        $now = $trouble;
        Carbon::setTestNow(now()->addHours(3));
        $this->artisan('dashboard:sync')->assertSuccessful();

        $this->get('/admin?tab=marketing&range=today')->assertOk()->assertSee('৳1,860')->assertSee('Stale')->assertSee($says);
        $this->artisan('dashboard:check')->doesntExpectOutputToContain('EAAB1')->assertFailed();
    }

    public function test_no_secret_is_ever_written_or_shown(): void
    {
        $this->admin();
        $this->connectSearch();
        $this->connectSpeed();
        $this->connectMeta();
        $said = [];
        Log::listen(function ($message) use (&$said): void {
            $said[] = $message->message.json_encode($message->context);
        });
        $refuse = fn (Request $request) => Http::response(['error' => ['message' => 'No: '.json_encode($request->headers()).$request->body()]], 403);
        $this->fakeSources(['search' => $refuse, 'site' => $refuse, 'speed' => $refuse, 'meta' => fn () => Http::response(['error' => ['message' => 'no', 'code' => 190]], 400)]);

        foreach (['dashboard:sync', 'dashboard:speed', 'dashboard:check'] as $command) {
            Artisan::call($command);
            $said[] = Artisan::output();
        }
        foreach (['seo', 'marketing', 'overview'] as $tab) {
            $said[] = $this->get("/admin?tab={$tab}&range=7d")->assertOk()->getContent();
        }
        $everything = implode("\n", [...$said, DB::table('dashboard_snapshots')->get()->toJson(), DB::table('dashboard_connections')->get()->toJson(), DB::table('cache')->get()->toJson()]);

        $this->assertStringContainsString('cannot read https://anaizanest.com/', $everything);
        foreach ([self::REFRESH_TOKEN, self::CLIENT_SECRET, self::META_TOKEN] as $secret) {
            $this->assertStringNotContainsString($secret, $everything);
        }
    }

    public function test_without_keys_nothing_is_asked_and_the_tabs_say_so(): void
    {
        $this->admin();
        $this->fakeSources();

        foreach (['dashboard:sync', 'dashboard:speed'] as $command) {
            $this->artisan($command)->assertSuccessful();
        }
        $this->artisan('dashboard:check')->expectsOutputToContain('GSC_SITE_URL and GSC_OAUTH_CLIENT_ID and GSC_OAUTH_CLIENT_SECRET is not set')->expectsOutputToContain('http://localhost'.self::CALLBACK)
            ->expectsOutputToContain('PAGESPEED_API_KEY is not set')->expectsOutputToContain('META_ADS_ACCESS_TOKEN is not set')->assertSuccessful();
        $this->get('/admin?tab=seo')->assertOk()->assertSee('Not connected yet')->assertSee('http://localhost'.self::CALLBACK)->assertDontSee('wire:click="connectSearchConsole"', false);
        $this->get('/admin?tab=marketing')->assertOk()->assertSee('Not connected yet');

        Http::assertNothingSent();
    }

    public function test_the_page_works_before_the_new_table_exists(): void
    {
        $this->admin();
        $this->setUpSearch();
        $this->fakeSources();
        Schema::drop('dashboard_connections');

        $this->get('/admin')->assertOk()->assertSee('Website orders')->assertSee('Nothing needs you right now.');
        $this->get('/admin?tab=seo')->assertOk()->assertSee('could not be read just now');
    }

    public function test_the_check_says_what_works(): void
    {
        $this->connectSearch();
        $this->connectSpeed();
        $this->connectMeta();
        $this->fakeSources();

        $this->artisan('dashboard:check')->expectsOutputToContain('70 clicks from Google, 2026-12-19 to 2026-12-25 (access: owner)')->expectsOutputToContain('score 84 on a phone')
            ->expectsOutputToContain('2 campaigns, 15.50 USD spent')->expectsOutputToContain('No order of the last 7 days carries')->expectsOutput('All good.')->assertSuccessful();
        $this->assertSame(0, DB::table('dashboard_snapshots')->count(), 'it only looks');

        DashboardConnection::query()->delete();
        $this->artisan('dashboard:check')->expectsOutputToContain('Now sign in: Admin > Dashboard > SEO')->assertSuccessful();
    }

    public function test_the_open_page_asks_nothing_by_itself_and_staff_cannot_make_it(): void
    {
        $this->admin();
        $this->connectSearch();
        $this->connectSpeed();
        $this->connectMeta();
        $this->fakeSources();

        foreach (['overview', 'seo', 'marketing'] as $tab) {
            foreach (['today', '7d', '30d', 'custom'] as $range) {
                $this->get("/admin?tab={$tab}&range={$range}&from=2026-12-01&to=2026-12-02")->assertOk();
            }
        }
        $this->staff();
        foreach (['search', 'ads'] as $what) {
            Livewire::test(LoadVisits::class, ['what' => $what, 'range' => '7d'])->call('load')->assertNotDispatched('visits-loaded');
        }

        Http::assertNothingSent();
    }
}
