<?php

use App\Models\Site;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Modules\Mcp\Servers\ClockworkServer;
use Modules\Seo\Audit\SiteAuditRunner;
use Modules\Seo\Google\AnalyticsAdminClient;
use Modules\Seo\Google\GoogleOAuth;
use Modules\Seo\Google\PropertyDiscovery;
use Modules\Seo\Google\SearchConsoleClient;
use Modules\Seo\Mcp\Tools\SeoListSites;
use Modules\Seo\Models\GoogleProperty;
use Modules\Seo\Models\SiteProfile;
use Modules\Seo\Models\TrackedKeyword;
use Modules\Seo\Ranks\RankTracker;
use Modules\Seo\Setup\SetupChecklist;
use Tests\Fixtures\DataForSeoFixtures;
use Tests\Fixtures\GoogleOAuthFixtures;
use Tests\Fixtures\SearchConsoleFixtures;
use Tests\Fixtures\SeoStoredData;

/*
|--------------------------------------------------------------------------
| SEO clients and report-only profiles
|--------------------------------------------------------------------------
|
| A profile makes the nightly Google sync run for a site. Only a profile
| with is_seo_client set is an SEO client. A care-plan site that only wants
| Google data in its client report has a profile with the flag off: it
| syncs, but it is not on the client list and is not rank tracked or crawled.
*/

beforeEach(function () {
    mockIssueCounterZero();
    Http::preventStrayRequests();
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-11 18:00:00', 'UTC'));
    $this->admin = User::factory()->admin()->create();
    $this->client = SeoStoredData::profile('seo-client.example');
    $this->careOnly = SeoStoredData::profile('care-plan.example', ['is_seo_client' => false]);
});

it('treats every profile as an SEO client unless it says otherwise', function () {
    $site = Site::factory()->create(['domain' => 'existing.example']);
    // What a row written before the column existed looks like: no value given.
    DB::table('seo_site_profiles')->insert(['site_id' => $site->id, 'is_enabled' => true]);

    expect(SiteProfile::query()->where('site_id', $site->id)->sole()->is_seo_client)->toBeTrue()
        ->and((new SiteProfile)->is_seo_client)->toBeTrue()
        ->and($this->careOnly->fresh()->is_seo_client)->toBeFalse();
});

it('lists only SEO clients on /seo/clients', function () {
    $this->actingAs($this->admin)->get(route('seo.clients.index'))
        ->assertOk()
        ->assertSee('seo-client.example')
        ->assertDontSee('care-plan.example')
        ->assertSee('1 client ·', false);
});

it('leaves report-only sites out of the SEO overview links and the first-client setup step', function () {
    // The overview lists sites Control watches: put both on a provider that has no server.
    Site::query()->update(['hosting_provider' => Site::HOSTING_PROVIDER_PRESSABLE, 'server_id' => null]);

    $this->actingAs($this->admin)->get(route('seo.index'))
        ->assertOk()
        ->assertSee('care-plan.example')
        // "Numbers" for the SEO client; the report-only site only gets "Set up".
        ->assertSee('href="'.route('seo.sites.show', $this->client->site_id).'"', false)
        ->assertDontSee('href="'.route('seo.sites.show', $this->careOnly->site_id).'"', false);

    $this->client->delete();
    $step = collect(app(SetupChecklist::class)->steps())->firstWhere('key', 'first_client');

    expect($step['done'])->toBeFalse();
});

it('offers a report-only site in the add-client picker and adds it without a second profile or losing history', function () {
    SeoStoredData::gscMonth($this->careOnly->site_id, '2026-10', 100, 2000, 8.0);
    SeoStoredData::ga4Month($this->careOnly->site_id, '2026-10');
    $rows = fn () => [DB::table('seo_gsc_daily')->count(), DB::table('seo_gsc_months')->count(), DB::table('seo_ga4_months')->count()];
    $before = $rows();

    $this->actingAs($this->admin)->get(route('seo.clients.create'))
        ->assertOk()
        ->assertSee('care-plan.example')
        ->assertDontSee('seo-client.example');

    $this->actingAs($this->admin)->post(route('seo.clients.store'), ['domain' => 'care-plan.example'])
        ->assertRedirect(route('seo.sites.profile', $this->careOnly->site_id))
        ->assertSessionHas('status');

    $profile = SiteProfile::query()->where('site_id', $this->careOnly->site_id)->sole();
    expect($profile->is_seo_client)->toBeTrue()
        ->and($profile->id)->toBe($this->careOnly->id)
        ->and($profile->gsc_site_url)->toBe('https://www.care-plan.example/')
        ->and($rows())->toBe($before);

    // Flipping the flag is not a property change: nothing is re-pulled.
    Queue::assertNothingPushed();
});

it('flips the flag both ways from the profile page without deleting history or stopping the sync', function () {
    foreach ([$this->client, $this->careOnly] as $profile) {
        SeoStoredData::gscMonth($profile->site_id, '2026-10', 100, 2000, 8.0);
        SeoStoredData::ga4Month($profile->site_id, '2026-10');
    }
    $snapshot = fn () => [
        DB::table('seo_gsc_daily')->orderBy('id')->get()->toArray(),
        DB::table('seo_gsc_month_rows')->count(),
        DB::table('seo_gsc_months')->orderBy('id')->get()->toArray(),
        DB::table('seo_ga4_months')->orderBy('id')->get()->toArray(),
        DB::table('seo_ga4_key_event_months')->count(),
        SiteProfile::query()->orderBy('id')->get(['id', 'gsc_site_url', 'ga4_property_id', 'is_enabled', 'history_starts_on', 'brand_terms'])->toArray(),
    ];
    $before = $snapshot();

    // An SEO client is taken off the list...
    $this->actingAs($this->admin)->delete(route('seo.sites.seo-client.destroy', $this->client->site_id))
        ->assertRedirect(route('seo.sites.profile', $this->client->site_id));
    // ...and a report-only site becomes one.
    $this->actingAs($this->admin)->post(route('seo.sites.seo-client.store', $this->careOnly->site_id))
        ->assertRedirect(route('seo.sites.profile', $this->careOnly->site_id));

    expect($this->client->fresh()->is_seo_client)->toBeFalse()
        ->and($this->careOnly->fresh()->is_seo_client)->toBeTrue()
        ->and($snapshot())->toEqual($before);

    $this->actingAs($this->admin)->get(route('seo.clients.index'))
        ->assertSee('care-plan.example')
        ->assertDontSee('seo-client.example');

    // And back again.
    $this->actingAs($this->admin)->post(route('seo.sites.seo-client.store', $this->client->site_id));
    $this->actingAs($this->admin)->delete(route('seo.sites.seo-client.destroy', $this->careOnly->site_id));

    expect($this->client->fresh()->is_seo_client)->toBeTrue()
        ->and($this->careOnly->fresh()->is_seo_client)->toBeFalse()
        ->and($snapshot())->toEqual($before);

    Queue::assertNothingPushed();
});

it('only lets an admin change who is an SEO client', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->delete(route('seo.sites.seo-client.destroy', $this->client->site_id))->assertForbidden();
    $this->actingAs($operator)->post(route('seo.sites.seo-client.store', $this->careOnly->site_id))->assertForbidden();

    expect($this->client->fresh()->is_seo_client)->toBeTrue()
        ->and($this->careOnly->fresh()->is_seo_client)->toBeFalse();
});

it('says on the profile page that a report-only site is not an SEO client, and saving the page keeps it that way', function () {
    $this->actingAs($this->admin)->get(route('seo.sites.profile', $this->careOnly->site_id))
        ->assertOk()
        ->assertSee('Not an SEO client.')
        ->assertSee('Make it an SEO client')
        ->assertDontSee('Remove from SEO clients');

    $this->actingAs($this->admin)->get(route('seo.sites.profile', $this->client->site_id))
        ->assertOk()
        ->assertDontSee('Not an SEO client.')
        ->assertSee('Remove from SEO clients');

    $this->actingAs($this->admin)->put(route('seo.sites.profile.update', $this->careOnly->site_id), [
        'gsc_site_url' => 'https://www.care-plan.example/', 'ga4_property_id' => '123456', 'brand_terms' => 'acme',
        'report_notes' => 'Short and plain.', 'is_enabled' => '1',
    ])->assertSessionHasNoErrors();

    expect($this->careOnly->fresh()->is_seo_client)->toBeFalse()
        ->and($this->careOnly->fresh()->report_notes)->toBe('Short and plain.');
});

it('syncs Google data nightly for both kinds of profile', function () {
    Queue::fake();
    GoogleOAuthFixtures::configureClient();
    GoogleOAuthFixtures::connection();
    SiteProfile::query()->update(['history_starts_on' => '2026-09-01']);
    SearchConsoleFixtures::fakeGoogle();
    Sleep::fake();

    $this->artisan('clockwork:seo-sync-google')->assertSuccessful();

    expect(DB::table('seo_gsc_daily')->where('site_id', $this->careOnly->site_id)->count())->toBeGreaterThan(0)
        ->and(DB::table('seo_gsc_daily')->where('site_id', $this->client->site_id)->count())->toBeGreaterThan(0)
        ->and(DB::table('seo_ga4_months')->where('site_id', $this->careOnly->site_id)->count())->toBeGreaterThan(0);
});

it('never spends DataForSEO money on a report-only site', function () {
    config(['clockwork.seo.dataforseo_login' => 'api-login', 'clockwork.seo.dataforseo_password' => 'api-password-canary']);
    foreach ([$this->client, $this->careOnly] as $profile) {
        TrackedKeyword::query()->create([
            'site_id' => $profile->site_id, 'keyword' => 'widgets', 'device' => 'desktop', 'location_code' => 2840,
            'language_code' => 'en', 'location_key' => '2840', 'is_active' => true,
        ]);
    }
    Http::fake([
        '*/on_page/task_post' => Http::response(DataForSeoFixtures::created(['crawl-1'], 0.075)),
        '*/serp/google/organic/task_post' => Http::response(DataForSeoFixtures::created(['rank-1'])),
    ]);

    // One crawl and one rank check: the SEO client's. Nothing for the report-only site.
    expect(app(SiteAuditRunner::class)->startDue())->toMatchArray(['due' => 1, 'started' => 1]);
    app(RankTracker::class)->postDue();

    expect(DB::table('seo_site_audits')->pluck('site_id')->all())->toBe([$this->client->site_id])
        ->and(TrackedKeyword::query()->whereNotNull('last_posted_on')->pluck('site_id')->all())->toBe([$this->client->site_id]);
});

it('lists only SEO clients to Claude, but still finds a report-only site by name', function () {
    $tool = function (array $arguments): array {
        $response = ClockworkServer::actingAs($this->admin)->tool(SeoListSites::class, $arguments)->assertOk();
        $content = (fn () => $this->response->toArray()['result']['structuredContent'])->call($response);

        return array_column($content['rows'], 1);
    };

    expect($tool([]))->toBe(['seo-client.example'])
        ->and($tool(['site' => 'care-plan.example']))->toBe(['care-plan.example']);
});

describe('clockwork:seo-mark-report-only', function () {
    it('takes the given site IDs off the SEO client list and keeps their profiles and history', function () {
        $second = SeoStoredData::profile('second-care-plan.example');
        SeoStoredData::gscMonth($second->site_id, '2026-10', 100, 2000, 8.0);
        $days = DB::table('seo_gsc_daily')->count();

        $this->artisan('clockwork:seo-mark-report-only', ['sites' => [$second->site_id, $this->careOnly->site_id]])
            ->expectsOutputToContain('1 changed, 1 already done, 0 not found')
            ->assertSuccessful();

        expect($second->fresh()->is_seo_client)->toBeFalse()
            ->and($second->fresh()->is_enabled)->toBeTrue()
            ->and($second->fresh()->gsc_site_url)->toBe('https://www.second-care-plan.example/')
            ->and($this->client->fresh()->is_seo_client)->toBeTrue()
            ->and(DB::table('seo_gsc_daily')->count())->toBe($days);
    });

    it('changes nothing on a dry run, and fails on an ID it cannot find', function () {
        $this->artisan('clockwork:seo-mark-report-only', ['sites' => [$this->client->site_id], '--dry-run' => true])
            ->expectsOutputToContain('would be taken off the SEO client list')
            ->assertSuccessful();
        expect($this->client->fresh()->is_seo_client)->toBeTrue();

        $this->artisan('clockwork:seo-mark-report-only', ['sites' => [999999, 'care-plan.example', $this->client->site_id]])
            ->expectsOutputToContain('1 changed, 0 already done, 2 not found')
            ->assertFailed();
        expect($this->client->fresh()->is_seo_client)->toBeFalse();
    });
});

describe('GA4 property list', function () {
    beforeEach(function () {
        GoogleOAuthFixtures::configureClient();
        $this->connection = GoogleOAuthFixtures::connection();
    });

    it('stores the GA4 properties the Admin API lists, across pages, next to the Search Console ones', function () {
        Http::fake([
            GoogleOAuth::TOKEN_URL => Http::response(GoogleOAuthFixtures::refresh()),
            SearchConsoleClient::BASE_URL.'/sites' => Http::response(SearchConsoleFixtures::sites('https://www.care-plan.example/')),
            AnalyticsAdminClient::BASE_URL.'/accountSummaries?pageSize=200' => Http::response(SearchConsoleFixtures::accountSummaries([111111 => 'Care plan website'], 'Acme Corp', 'next')),
            AnalyticsAdminClient::BASE_URL.'/accountSummaries?pageSize=200&pageToken=next' => Http::response(SearchConsoleFixtures::accountSummaries([222222 => 'Example Agency'], 'Example Agency')),
        ]);

        expect(app(PropertyDiscovery::class)->refresh($this->connection))->toBe(1);

        expect(GoogleProperty::query()->where('kind', GoogleProperty::KIND_GA4)->orderBy('property')->pluck('display_name', 'property')->all())->toBe([
            '111111' => 'Care plan website (Acme Corp)',
            // An account and property with the same name are not repeated.
            '222222' => 'Example Agency',
        ])->and(GoogleProperty::query()->where('kind', GoogleProperty::KIND_GSC)->count())->toBe(1);
    });

    it('still refreshes Search Console when the Admin API is not enabled, leaving GA4 IDs to be typed', function () {
        GoogleProperty::query()->create(['connection_id' => $this->connection->id, 'kind' => GoogleProperty::KIND_GA4, 'property' => '111111', 'display_name' => 'Care plan website', 'last_seen_at' => now()->subDay()]);
        Http::fake([
            GoogleOAuth::TOKEN_URL => Http::response(GoogleOAuthFixtures::refresh()),
            SearchConsoleClient::BASE_URL.'/sites' => Http::response(SearchConsoleFixtures::sites('https://www.care-plan.example/')),
            AnalyticsAdminClient::BASE_URL.'/*' => Http::response(['error' => ['code' => 403, 'status' => 'PERMISSION_DENIED', 'message' => 'Google Analytics Admin API has not been used in project 1 before or it is disabled.']], 403),
        ]);

        expect(app(PropertyDiscovery::class)->refresh($this->connection))->toBe(1)
            // The list from an earlier, working refresh is kept.
            ->and(GoogleProperty::query()->where('kind', GoogleProperty::KIND_GA4)->pluck('property')->all())->toBe(['111111']);
    });

    it('offers the stored GA4 properties on the SEO profile page', function () {
        GoogleProperty::query()->create(['connection_id' => $this->connection->id, 'kind' => GoogleProperty::KIND_GA4, 'property' => '111111', 'display_name' => 'Care plan website (Acme Corp)', 'last_seen_at' => now()]);

        $this->actingAs($this->admin)->get(route('seo.sites.profile', $this->client->site_id))
            ->assertOk()
            ->assertSee('<option value="111111">Care plan website (Acme Corp)</option>', false);

        Http::assertNothingSent();
    });
});
