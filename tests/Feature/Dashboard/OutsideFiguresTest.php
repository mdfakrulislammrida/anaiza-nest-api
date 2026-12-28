<?php

namespace Tests\Feature\Dashboard;

use App\Filament\Pages\Dashboard;
use App\Livewire\LiveVisitors;
use App\Livewire\LoadVisits;
use App\Models\Role;
use App\Models\User;
use App\Support\Dashboard\BehaviourFigures;
use App\Support\Dashboard\DashboardRange;
use App\Support\Dashboard\LiveFigures;
use App\Support\Dashboard\NeedsAttention;
use App\Support\Dashboard\Show;
use App\Support\Dashboard\Sources\Clarity;
use App\Support\Dashboard\Sources\GoogleAccount;
use App\Support\Dashboard\Sources\PagePath;
use App\Support\Dashboard\Sources\Snapshots;
use App\Support\Dashboard\VisitFigures;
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

/** Google Analytics and Microsoft Clarity on the dashboard: what is asked, what is made of the answers, and that nothing breaks without one. */
class OutsideFiguresTest extends TestCase
{
    use DashboardRecords;
    use FakeSources;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['dashboard.google_key_file' => null, 'dashboard.ga4_property' => null, 'dashboard.clarity_token' => null]);
        Carbon::setTestNow(self::utc('2026-12-28 11:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->removeKeyFile();

        parent::tearDown();
    }

    private function admin(): void
    {
        $this->actingAs(User::factory()->create(['role_id' => null]));
    }

    /** @return list<Request> */
    private function sentTo(string $part): array
    {
        return Http::recorded(fn (Request $request): bool => str_contains($request->url(), $part))->map(fn (array $pair): Request => $pair[0])->values()->all();
    }

    // ---- Google Analytics

    public function test_google_is_signed_in_to_with_the_key_and_asked_read_only_for_dhaka_days(): void
    {
        $this->connectGoogle();
        $this->fakeSources();

        $this->artisan('dashboard:sync')->assertSuccessful();

        $tokens = $this->sentTo('oauth2.googleapis.com');
        $this->assertCount(1, $tokens, 'one token serves every call, and the address in the key file is not used');
        $this->assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $tokens[0]['grant_type']);
        [$head, $claims, $signature] = explode('.', $tokens[0]['assertion']);
        $decode = fn (string $part): string => base64_decode(strtr($part, '-_', '+/'));
        $this->assertSame(1, openssl_verify("{$head}.{$claims}", $decode($signature), openssl_pkey_get_details(openssl_pkey_get_private(self::privateKey()))['key'], OPENSSL_ALGO_SHA256));
        $this->assertSame([
            'iss' => 'reader@example.test', 'scope' => 'https://www.googleapis.com/auth/analytics.readonly', 'aud' => 'https://oauth2.googleapis.com/token', 'iat' => now()->timestamp, 'exp' => now()->timestamp + 3600,
        ], json_decode($decode($claims), true));

        $calls = $this->sentTo(':batchRunReports');
        $this->assertCount(3, $calls);
        $this->assertSame('https://analyticsdata.googleapis.com/v1beta/properties/123456:batchRunReports', $calls[0]->url());
        $this->assertSame(['Bearer '.self::GOOGLE_TOKEN], $calls[0]->header('Authorization'));

        $dates = fn (Request $call): array => array_map(fn (array $d): array => array_values($d), $call['requests'][0]['dateRanges']);
        $this->assertSame([['now', '2026-12-28', '2026-12-28']], $dates($calls[0]));
        // Google is hours behind, so the change is measured over the days that are complete.
        $this->assertSame([['now', '2026-12-22', '2026-12-28'], ['part', '2026-12-22', '2026-12-27'], ['before', '2026-12-15', '2026-12-20']], $dates($calls[1]));
        $this->assertLessThanOrEqual(5, count($calls[1]['requests']), 'Google takes five reports in a batch');
    }

    public function test_the_visits_are_worked_out_and_shown(): void
    {
        $this->admin();
        $this->connectGoogle();
        $this->fakeSources();
        $this->placed('2026-12-20 12:00', 1000);
        $this->artisan('dashboard:sync');

        $figures = VisitFigures::in(DashboardRange::make('30d'))['figures'];

        $this->assertSame(1800, $figures['people']['value']);
        $this->assertSame('▲ 12%', $figures['people']['change']['text'], '1,680 on the full days against 1,500');
        $this->assertSame('▼ 20%', $figures['sessions']['change']['text']);
        $this->assertSame(50.0, $figures['engaged']['value']);
        $this->assertSame('2m 14s', Show::time($figures['time']['value']));
        $this->assertSame(['Paid Social', 'Organic Search', 'Email <b>x</b>'], array_column($figures['channels'], 'name'));
        $this->assertSame(['▲ 20%', '▼ 18%', '▼ 100%'], array_map(fn (array $c): string => $c['change']['text'], $figures['channels']), 'no row for the full days is 0, not today\'s figure');
        $this->assertSame([1800, 900, 300, 120], array_column($figures['funnel']['steps'], 'count'));
        $this->assertSame('Viewed a product', $figures['funnel']['worst']['from']);
        $this->assertSame(['Mobile' => 80.0, 'Desktop' => 20.0], $figures['devices']);
        // With and without the last slash is one page: 800 sessions, (500 × 60 + 300 × 220) / 800 seconds.
        $this->assertSame(['path' => '/product/lotus-set', 'sessions' => 800, 'engaged' => 400, 'time' => 120], $figures['landing'][0]);

        $this->get('/admin?tab=traffic')->assertOk()->assertSee('Where visitors come from')->assertSee('2,400')->assertSee('Biggest drop')->assertSee('/product/lotus-set')
            ->assertSee('Email &lt;b&gt;x&lt;/b&gt;', false)->assertDontSee('Email <b>x</b>', false)->assertSee('updated 11:00 am')->assertDontSee('Stale');
        $this->get('/admin')->assertOk()->assertSee('Visitors')->assertSee('1,800')->assertSee('Conversion rate');
    }

    public function test_dates_that_are_over_are_compared_whole_and_an_empty_period_is_zero(): void
    {
        $this->connectGoogle();
        $empty = fn (Request $request) => Http::response(['reports' => array_fill(0, 5, ['metadata' => ['timeZone' => 'Asia/Dhaka']])]);
        $this->fakeSources(['reports' => $empty]);
        $range = DashboardRange::make('custom', '2026-12-01', '2026-12-10');

        $this->assertTrue(VisitFigures::refresh($range));

        $dates = $this->sentTo(':batchRunReports')[0]['requests'][0]['dateRanges'];
        $this->assertSame([['now', '2026-12-01', '2026-12-10'], ['before', '2026-11-21', '2026-11-30']], array_map(fn (array $d): array => array_values($d), $dates));
        $figures = VisitFigures::in($range)['figures'];
        $this->assertSame([0, null, []], [$figures['sessions']['value'], $figures['engaged']['value'], $figures['channels']]);
    }

    public function test_custom_dates_are_fetched_after_the_page_is_open_and_then_kept(): void
    {
        $this->admin();
        $this->connectGoogle();
        $this->fakeSources();
        $address = '/admin?tab=traffic&range=custom&from=2026-12-01&to=2026-12-10';

        $this->get($address)->assertOk()->assertSee('Getting the visits of these dates')->assertSee('Where orders come from');
        Http::assertNothingSent();

        $component = Livewire::test(LoadVisits::class, ['range' => 'custom', 'from' => '2026-12-01', 'to' => '2026-12-10']);
        $component->call('load')->assertDispatched('visits-loaded');
        $component->call('load');
        $this->assertCount(1, $this->sentTo(':batchRunReports'));

        $this->get($address)->assertOk()->assertDontSee('Getting the visits')->assertSee('Where visitors come from');

        // Days later: the dates are over, so what is saved is not "stale", but a look refreshes it.
        Carbon::setTestNow(now()->addDays(3));
        $this->get($address)->assertDontSee('Stale');
    }

    public function test_the_usual_ranges_of_yesterday_are_not_shown_as_today(): void
    {
        $this->connectGoogle();
        $this->fakeSources();
        Carbon::setTestNow(self::utc('2026-12-28 23:50'));
        $this->artisan('dashboard:sync');
        Carbon::setTestNow(self::utc('2026-12-29 00:05'));

        $today = VisitFigures::in(DashboardRange::make('today'));

        $this->assertNull($today['figures']);
        $this->assertTrue($today['loading']);
    }

    // ---- live visitors

    public function test_live_visitors_are_asked_only_by_an_open_dashboard_and_once_for_everyone(): void
    {
        $this->admin();
        $this->connectGoogle();
        $this->fakeSources();

        $this->artisan('dashboard:sync');
        $this->get('/admin')->assertOk()->assertSee('Live · …');
        $this->assertCount(0, $this->sentTo(':runRealtimeReport'));

        Livewire::test(LiveVisitors::class, ['panel' => true])->call('refresh')->assertSee('42')->assertSee('186 page views')->assertSee('Mobile 81%')->assertSee('Dhaka 28')
            ->assertSee('Lotus <b>set</b>')->assertDontSee('Lotus <b>set</b>', false)->assertDontSee('Anaiza Nest');
        $minutes = LiveFigures::now()['figures']['minutes'];
        $this->assertCount(30, $minutes);
        $this->assertEquals([50, 100, 0], [$minutes[29], $minutes[26], $minutes[0]], 'this minute is last, three minutes ago was the busiest');
        Livewire::test(LiveVisitors::class)->call('refresh')->assertSee('Live · 42 in 30 min');
        $this->assertCount(5, $this->sentTo(':runRealtimeReport'), 'five parts, asked once');

        Carbon::setTestNow(now()->addSeconds(30));
        Livewire::test(LiveVisitors::class)->call('refresh');
        $this->assertCount(10, $this->sentTo(':runRealtimeReport'));
    }

    public function test_the_live_count_survives_a_missing_part_and_says_when_it_is_old(): void
    {
        $this->admin();
        $this->connectGoogle();
        $down = false;
        $this->fakeSources(['live' => function (Request $request) use (&$down) {
            $dimension = $request->data()['dimensions'][0]['name'] ?? null;

            return $down ? Http::response([], 503) : ($dimension === 'minutesAgo' ? Http::response(['error' => ['message' => 'no such dimension']], 400) : Http::response(self::realtime($request)));
        }]);
        Livewire::test(LiveVisitors::class, ['panel' => true])->call('refresh')->assertSee('42')->assertDontSee('wpd-minutes');

        $down = true;
        Carbon::setTestNow(now()->addMinutes(5));
        Livewire::test(LiveVisitors::class, ['panel' => true])->call('refresh')->assertSee('42')->assertSee('Stale')->assertSee('Google Analytics has a problem on its side');

        Carbon::setTestNow(now()->addHour());
        Livewire::test(LiveVisitors::class, ['panel' => true])->call('refresh')->assertDontSee('42');
        Livewire::test(LiveVisitors::class)->assertSee('Live count not available');
    }

    public function test_no_connection_at_all_gives_a_reason_and_not_an_error(): void
    {
        $this->admin();
        $this->connectGoogle();
        $this->fakeSources(['live' => fn () => throw new ConnectionException('cURL error 28')]);

        Livewire::test(LiveVisitors::class, ['panel' => true])->call('refresh')->assertOk()->assertSee('Google Analytics could not be reached')->assertDontSee('cURL');
        Livewire::test(LiveVisitors::class)->assertSee('Live count not available');
    }

    // ---- Clarity

    public function test_clarity_is_asked_once_a_day_and_every_day_is_kept(): void
    {
        $this->connectClarity();
        $this->fakeSources();

        Carbon::setTestNow(self::utc('2026-12-28 00:00'));
        $this->artisan('dashboard:sync');
        foreach (['00:15', '12:00', '23:45'] as $time) {
            Carbon::setTestNow(self::utc("2026-12-28 {$time}"));
            $this->artisan('dashboard:sync')->expectsOutput('Microsoft Clarity: already read today.');
        }
        $this->assertCount(2, $calls = $this->sentTo('clarity.ms'));
        $this->assertSame('https://www.clarity.ms/export-data/api/v1/project-live-insights?numOfDays=1', $calls[0]->url());
        $this->assertSame('https://www.clarity.ms/export-data/api/v1/project-live-insights?numOfDays=1&dimension1=URL', $calls[1]->url());
        $this->assertSame(['Bearer '.self::CLARITY_TOKEN], $calls[0]->header('Authorization'));

        Carbon::setTestNow(self::utc('2026-12-29 00:00'));
        $this->artisan('dashboard:sync');

        $figures = BehaviourFigures::in(DashboardRange::make('7d'))['figures'];
        $this->assertSame('2 days, 27 Dec – 28 Dec', $figures['days'], 'the 24 hours before midnight are the day before');
        $this->assertSame([800, 74.0, 54.4, 2.5, 4.25, 6.0], [$figures['sessions'], $figures['active'], $figures['scroll'], $figures['rage'], $figures['dead'], $figures['back']]);
        // 10% of 60 and 5% of 40, on each of two days; the address with campaign tags is the same page.
        $this->assertSame([['path' => '/checkout', 'visits' => 16], ['path' => 'Home', 'visits' => 6]], $figures['rage_pages']);
    }

    public function test_the_first_day_shows_at_once_and_scroll_depth_joins_the_landing_pages(): void
    {
        $this->admin();
        $this->connectGoogle();
        $this->connectClarity();
        $this->fakeSources();
        $this->artisan('dashboard:sync');

        $behaviour = BehaviourFigures::in(DashboardRange::make('today'));
        $this->assertSame('27 Dec', $behaviour['figures']['days'], 'asked at 11:00: most of those 24 hours are yesterday');
        $this->assertSame(60.0, $behaviour['scroll']['/checkout'], '(60 × 80 + 40 × 30) / 100');
        $this->get('/admin?tab=traffic')->assertOk()->assertSee('How people behave')->assertSee('1m 14s')->assertSee('rage clicks in 8 visits')->assertSee('48%');
        $this->assertStringNotContainsString('01711111111', (string) DB::table('dashboard_snapshots')->pluck('data')->implode(' '), 'an address is kept without its query');
    }

    public function test_clarity_answers_with_other_capitals_numbers_and_nulls_are_understood(): void
    {
        $this->connectClarity();
        $this->fakeSources(['clarity' => Http::response([
            ['metricName' => 'Traffic', 'information' => [['totalSessionCount' => 0, 'distinctUserCount' => 0, 'url' => null]]],
            ['metricName' => 'ScrollDepth', 'information' => [['averageScrollDepth' => null]]],
        ])]);

        $this->assertTrue(BehaviourFigures::refresh());
        $figures = BehaviourFigures::in(DashboardRange::make('7d'))['figures'];

        $this->assertSame([0, null, null, null, []], [$figures['sessions'], $figures['scroll'], $figures['rage'], $figures['active'], $figures['rage_pages']]);
    }

    public function test_clarity_is_never_asked_more_than_eight_times_in_a_day_whatever_happens(): void
    {
        $this->connectClarity();
        $this->fakeSources(['clarity' => Http::response(['message' => 'broken'], 500)]);

        foreach (range(0, 23 * 4) as $quarter) {
            Carbon::setTestNow(self::utc('2026-12-28 00:00')->addMinutes(15 * $quarter));
            $this->artisan('dashboard:sync');
        }
        foreach (range(1, 5) as $try) {
            $this->artisan('dashboard:sync --force');
            $this->artisan('dashboard:check');
        }

        $this->assertCount(Clarity::CALLS_A_DAY, $this->sentTo('clarity.ms'));
        $this->assertLessThan(10, Clarity::CALLS_A_DAY);
    }

    // ---- alerts

    public function test_falling_traffic_and_rage_clicks_need_attention(): void
    {
        $this->admin();
        $this->connectGoogle();
        $this->connectClarity();
        $this->fakeSources();
        $this->artisan('dashboard:sync');

        $texts = array_column(NeedsAttention::all(), 'text');
        $this->assertSame(['Visits to the site ▼ 20% this week', 'Traffic from Google search ▼ 18% this week', '/checkout: rage clicks in 8 visits this week'], $texts);

        // Old figures raise no alarm.
        Carbon::setTestNow(now()->addDays(2));
        $this->assertSame([], NeedsAttention::all());
    }

    // ---- when something is wrong

    /** @return array<string, array{Closure, string}> */
    public static function troubles(): array
    {
        $secret = fn (int $status): Closure => fn () => Http::response(['error' => ['message' => 'Something about the project', 'status' => 'X']], $status);

        return [
            'no permission' => [$secret(403), 'Google Analytics does not let this account read the property (403)'],
            'refused' => [$secret(401), 'Google Analytics refused the key (401)'],
            'too many' => [$secret(429), 'Google Analytics says there were too many requests (429)'],
            'down' => [$secret(503), 'Google Analytics has a problem on its side (503)'],
            'timeout' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out for https://analyticsdata.googleapis.com'), 'Google Analytics could not be reached'],
            'not json' => [fn () => Http::response('<html>'), 'Google Analytics sent an answer that could not be read'],
            'another shape' => [fn () => Http::response(['reports' => [['rows' => [['metricValues' => [['value' => '1']]]]], [], [], [], []]]), 'Google Analytics sent an answer that could not be read'],
        ];
    }

    #[DataProvider('troubles')]
    public function test_a_service_that_fails_leaves_the_last_figures_and_says_so(Closure $trouble, string $says): void
    {
        $this->admin();
        $this->connectGoogle();
        $now = null;
        $asked = 0;
        $this->fakeSources(['reports' => function (Request $request) use (&$now, &$asked) {
            $asked++;

            return $now === null ? Http::response(self::reports($request)) : $now($request);
        }]);
        $this->artisan('dashboard:sync')->assertSuccessful();

        $now = $trouble;
        Carbon::setTestNow(now()->addMinutes(50));
        $this->artisan('dashboard:sync')->assertSuccessful();

        $this->assertSame(3 + 1, $asked, 'one failure ends the run, it is not repeated for every range');
        $this->get('/admin?tab=traffic&range=today')->assertOk()->assertSee('1,800')->assertSee('Stale')->assertSee('updated 11:00 am')->assertSee($says);
        $this->get('/admin')->assertOk()->assertSee('Website orders');
    }

    public function test_a_service_that_has_never_worked_says_why_and_is_tried_again(): void
    {
        $this->admin();
        $this->connectGoogle();
        $this->fakeSources(['token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Invalid JWT Signature.'], 400)]);

        $this->artisan('dashboard:sync')->assertSuccessful();

        $this->get('/admin?tab=traffic&range=today')->assertOk()->assertSee('Google sign-in did not accept the key file (400)')->assertSee('Where orders come from');
        Carbon::setTestNow(now()->addMinutes(2));
        $this->get('/admin?tab=traffic&range=today')->assertSee('Getting the visits of these dates');
    }

    public function test_the_log_gets_a_reason_once_and_no_secret_is_ever_written_or_shown(): void
    {
        $this->admin();
        $this->connectGoogle();
        $this->connectClarity();
        $said = [];
        Log::listen(function ($message) use (&$said): void {
            $said[] = $message->message.json_encode($message->context);
        });
        $this->fakeSources(['reports' => Http::response(['error' => ['message' => 'Denied']], 403), 'clarity' => Http::response(['message' => 'Denied'], 401)]);

        foreach (range(0, 3) as $hour) {
            Carbon::setTestNow(self::utc('2026-12-28 11:00')->addHours($hour));
            $this->artisan('dashboard:sync');
        }
        Artisan::call('dashboard:check');
        $everything = implode("\n", [...$said, Artisan::output(), $this->get('/admin?tab=traffic&range=today')->getContent(), DB::table('dashboard_snapshots')->get()->toJson()]);

        $this->assertCount(2, $said, 'a line for each reason, not for each try');
        $this->assertStringContainsString('Microsoft Clarity refused the key (401)', $everything);
        foreach ([self::GOOGLE_TOKEN, self::CLARITY_TOKEN, 'PRIVATE KEY', 'reader@example.test', (string) config('dashboard.google_key_file')] as $secret) {
            $this->assertStringNotContainsString($secret, $everything);
        }
    }

    public function test_the_kept_token_is_encrypted_and_a_refused_one_is_forgotten(): void
    {
        $this->connectGoogle();
        $refuse = false;
        $this->fakeSources(['reports' => function (Request $request) use (&$refuse) {
            return $refuse ? Http::response([], 401) : Http::response(self::reports($request));
        }]);
        $kept = [];
        Cache::partialMock()->shouldReceive('put')->andReturnUsing(function ($name, $value) use (&$kept): bool {
            $kept[$name] = $value;

            return true;
        });

        GoogleAccount::token();

        $this->assertCount(1, $kept);
        $this->assertStringNotContainsString(self::GOOGLE_TOKEN, serialize($kept));
        Cache::clearResolvedInstances();
        $this->app->forgetInstance('cache');

        $this->assertTrue(VisitFigures::refresh(DashboardRange::make('today')));
        $signIns = count($this->sentTo('oauth2'));
        $refuse = true;
        VisitFigures::refresh(DashboardRange::make('7d'));
        $refuse = false;
        $this->assertTrue(VisitFigures::refresh(DashboardRange::make('30d')));
        $this->assertCount($signIns + 1, $this->sentTo('oauth2'));
    }

    // ---- who, and when nothing is connected

    public function test_staff_with_a_role_get_no_figure_from_the_small_components_either(): void
    {
        $this->connectGoogle();
        $this->fakeSources();
        $this->admin();
        Livewire::test(LiveVisitors::class, ['panel' => true])->call('refresh')->assertSee('42');
        $role = Role::create(['name' => 'Manager', 'slug' => 'manager', 'permissions' => array_keys(Role::PERMISSIONS)]);
        $asked = count($this->sentTo('google'));
        Carbon::setTestNow(now()->addMinute());

        $this->actingAs(User::factory()->create(['role_id' => $role->id]));
        Livewire::test(LiveVisitors::class, ['panel' => true])->call('refresh')->assertDontSee('42');
        Livewire::test(LoadVisits::class, ['range' => 'today'])->call('load')->assertNotDispatched('visits-loaded');
        $this->get('/admin?tab=traffic')->assertDontSee('wpd-live')->assertDontSee('Traffic');
        $this->assertCount($asked, $this->sentTo('google'));
    }

    public function test_without_keys_nothing_is_asked_and_the_page_says_not_connected(): void
    {
        $this->admin();
        $this->fakeSources();

        $this->artisan('dashboard:sync')->expectsOutput('Google Analytics: not connected.')->expectsOutput('Microsoft Clarity: not connected.')->assertSuccessful();
        $this->artisan('dashboard:check')->expectsOutputToContain('CLARITY_API_TOKEN is not set')->assertSuccessful();
        $this->get('/admin')->assertOk()->assertSee('Not connected yet')->assertDontSee('wpd-live"', false);
        $this->get('/admin?tab=traffic')->assertOk()->assertSee('Not connected yet');

        Http::assertNothingSent();
    }

    public function test_the_page_works_before_the_new_table_exists(): void
    {
        $this->admin();
        $this->connectGoogle();
        $this->connectClarity();
        $this->fakeSources();
        Schema::drop('dashboard_snapshots');

        $this->get('/admin')->assertOk()->assertSee('Website orders')->assertSee('Nothing needs you right now.');
        $this->get('/admin?tab=traffic')->assertOk()->assertSee('Where orders come from')->assertSee('could not be read just now');
        Livewire::test(LiveVisitors::class)->call('refresh')->assertOk();
    }

    // ---- the commands

    public function test_the_check_tries_every_connection_and_says_what_it_found(): void
    {
        $this->connectGoogle();
        $this->connectClarity();
        $this->fakeSources();

        $this->artisan('dashboard:check')
            ->expectsOutputToContain('2,400 sessions in the last 7 days')->expectsOutputToContain('42 people in the last 30 minutes')
            ->expectsOutputToContain('400 visits in the last 24 hours (call 1 of 8')->expectsOutput('All good.')->assertSuccessful();
        $this->assertSame(0, DB::table('dashboard_snapshots')->where('source', 'ga4')->count(), 'it only looks');
    }

    public function test_the_check_explains_a_wrong_property_a_missing_file_and_an_open_one(): void
    {
        $this->connectGoogle();
        $this->fakeSources();

        config(['dashboard.ga4_property' => 'G-ABC123']);
        $this->artisan('dashboard:check')->expectsOutputToContain('It is not the "G-..." ID')->assertFailed();

        chmod((string) $this->keyFile, 0644);
        config(['dashboard.ga4_property' => 'properties/123456']);
        $this->artisan('dashboard:check')->expectsOutputToContain('chmod 600')->assertSuccessful();

        config(['dashboard.google_key_file' => '/nowhere/key.json']);
        $this->artisan('dashboard:check')->expectsOutputToContain('The Google key file was not found')->assertFailed();
    }

    public function test_old_saved_figures_are_tidied_and_recent_ones_stay(): void
    {
        foreach (['2024-01-01', '2026-12-27', 'last', 'calls'] as $name) {
            Snapshots::save('clarity', $name, []);
        }
        Snapshots::save('ga4', '30d', []);
        Snapshots::save('ga4', 'custom:2026-01-01:2026-01-02', []);
        Carbon::setTestNow(now()->addDays(8));
        Snapshots::save('ga4', 'custom:2026-12-01:2026-12-02', []);

        $this->artisan('system:tidy')->assertSuccessful();

        $this->assertSame(['2026-12-27', '30d', 'calls', 'custom:2026-12-01:2026-12-02', 'last'], DB::table('dashboard_snapshots')->orderBy('name')->pluck('name')->all());
    }

    public function test_one_page_has_one_name(): void
    {
        $this->assertSame('/', PagePath::of('https://anaizanest.com?fbclid=x'));
        $this->assertSame('/shop', PagePath::of('/shop/#top'));
        $this->assertSame('/product/rose-cup', PagePath::of('https://anaizanest.com/product/?utm_source=a&slug=rose-cup&x=1'));
        $this->assertSame('/order-confirmation', PagePath::of('/order-confirmation?token=secret'));
        $this->assertSame('Unknown', PagePath::of('(not set)'));
    }

    public function test_with_every_key_set_the_page_still_asks_nothing_while_it_is_made(): void
    {
        $this->admin();
        $this->connectGoogle();
        $this->connectClarity();
        $this->fakeSources();

        foreach (array_keys(Dashboard::TABS) as $tab) {
            foreach (['today', '7d', '30d', 'custom'] as $range) {
                $this->get("/admin?tab={$tab}&range={$range}&from=2026-12-01&to=2026-12-02")->assertOk();
            }
        }

        Http::assertNothingSent();
    }
}
