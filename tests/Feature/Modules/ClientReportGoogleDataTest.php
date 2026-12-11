<?php

use App\Models\Site;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\ClientReports\Models\ClientReportSchedule;
use Modules\ClientReports\Services\ClientReportCompiler;
use Modules\ClientReports\Support\ReportSections;
use Modules\Core\InstalledModule;
use Modules\Core\ModuleStateResolver;
use Modules\Seo\Jobs\RefreshGooglePropertiesJob;
use Modules\Seo\Jobs\SyncSiteGoogleDataJob;
use Modules\Seo\Models\GoogleProperty;
use Modules\Seo\Models\SiteProfile;
use Modules\Seo\Support\GscDates;
use Tests\Fixtures\GoogleOAuthFixtures;
use Tests\Fixtures\SeoStoredData;

/*
|--------------------------------------------------------------------------
| Google data for a care-plan site's client report
|--------------------------------------------------------------------------
|
| /client-reports/sites/{site}/google-data sets the Search Console and GA4
| properties a site's report reads, without making the site an SEO client.
| It stores them on the site's SEO profile with is_seo_client off, so the
| one Google connection and the one nightly sync serve both.
*/

beforeEach(function () {
    mockIssueCounterZero();
    // The panel never calls Google: the property lists are read from storage.
    Http::preventStrayRequests();
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00:00', 'UTC'));
    $this->admin = User::factory()->admin()->create();
    $this->site = Site::factory()->create(['domain' => 'www.care-plan.example']);
    $this->connection = GoogleOAuthFixtures::connection();

    foreach (['https://www.care-plan.example/', 'sc-domain:care-plan.example', 'https://www.other-site.example/'] as $property) {
        GoogleProperty::query()->create(['connection_id' => $this->connection->id, 'kind' => GoogleProperty::KIND_GSC, 'property' => $property, 'permission_level' => 'siteFullUser', 'last_seen_at' => now()]);
    }
});

function googleDataGa4List(int $connectionId): void
{
    foreach (['111111' => 'Care plan website (Acme Corp)', '222222' => 'Other website (Acme Corp)'] as $id => $name) {
        GoogleProperty::query()->create(['connection_id' => $connectionId, 'kind' => GoogleProperty::KIND_GA4, 'property' => $id, 'display_name' => $name, 'last_seen_at' => now()]);
    }
}

function compileGoogleSections(Site $site): array
{
    return app(ClientReportCompiler::class)->compile($site, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'), null, ['seo', 'analytics']);
}

it('requires sign-in, and only an admin can save', function () {
    $this->get(route('client-reports.sites.google-data', $this->site))->assertRedirect(route('login'));

    $operator = User::factory()->operator()->create();
    $this->actingAs($operator)->get(route('client-reports.sites.google-data', $this->site))
        ->assertOk()
        ->assertSee('Only an admin can change the Google properties.');
    $this->actingAs($operator)->put(route('client-reports.sites.google-data.update', $this->site), ['gsc_site_url' => 'https://www.care-plan.example/'])
        ->assertForbidden();

    expect(SiteProfile::count())->toBe(0);
});

it('shows the panel for a site with nothing set up, suggesting the matching Search Console property', function () {
    $this->actingAs($this->admin)->get(route('client-reports.sites.google-data', $this->site))
        ->assertOk()
        ->assertSee('Google data')
        ->assertSee('data-google-data="report-only"', false)
        ->assertSee('<option value="https://www.care-plan.example/" selected>', false)
        ->assertSee('https://www.care-plan.example/ (siteFullUser) · matches this site')
        ->assertSee('GA4 property ID')
        ->assertSee('Not set up')
        ->assertSee('does not make this site an SEO client');

    // Looking at the panel creates nothing.
    expect(SiteProfile::count())->toBe(0);
});

it('gives a care-plan site Google data without making it an SEO client', function () {
    $this->actingAs($this->admin)->put(route('client-reports.sites.google-data.update', $this->site), [
        'gsc_site_url' => 'https://www.care-plan.example/',
        'ga4_property_id' => 'properties/111111',
    ])->assertRedirect(route('client-reports.sites.google-data', $this->site))->assertSessionHas('status');

    $profile = SiteProfile::query()->where('site_id', $this->site->id)->sole();
    expect($profile->is_seo_client)->toBeFalse()
        ->and($profile->is_enabled)->toBeTrue()
        ->and($profile->gsc_site_url)->toBe('https://www.care-plan.example/')
        ->and($profile->gsc_permission_level)->toBe('siteFullUser')
        ->and($profile->ga4_property_id)->toBe('111111')
        ->and($profile->history_starts_on->toDateString())->toBe(GscDates::windowStart()->toDateString());

    // The same job the SEO profile page queues: one sync, not a second one.
    Queue::assertPushed(SyncSiteGoogleDataJob::class, fn (SyncSiteGoogleDataJob $job) => $job->siteId === $this->site->id && $job->backfill);

    $this->actingAs($this->admin)->get(route('seo.clients.index'))
        ->assertOk()
        ->assertDontSee('care-plan.example')
        ->assertSee('No SEO clients yet');
});

it('lets the GA4 property be picked from the stored list, or typed when it is not listed', function () {
    googleDataGa4List($this->connection->id);

    $this->actingAs($this->admin)->get(route('client-reports.sites.google-data', $this->site))
        ->assertOk()
        ->assertSee('<option value="111111" >Care plan website (Acme Corp) · 111111</option>', false)
        ->assertSee('Or enter a GA4 property ID');

    $this->actingAs($this->admin)->put(route('client-reports.sites.google-data.update', $this->site), [
        'gsc_site_url' => '', 'ga4_property_id' => '111111', 'ga4_property_id_typed' => '',
    ])->assertSessionHasNoErrors();

    $profile = SiteProfile::query()->where('site_id', $this->site->id)->sole();
    expect($profile->ga4_property_id)->toBe('111111')
        ->and($profile->ga4_property_name)->toBe('Care plan website (Acme Corp)')
        ->and($profile->gsc_site_url)->toBeNull();

    // A typed ID wins over the picker.
    $this->actingAs($this->admin)->put(route('client-reports.sites.google-data.update', $this->site), [
        'gsc_site_url' => '', 'ga4_property_id' => '111111', 'ga4_property_id_typed' => '987654', 'confirm_purge' => '1',
    ])->assertSessionHasNoErrors();

    expect($profile->fresh()->ga4_property_id)->toBe('987654')
        ->and($profile->fresh()->ga4_property_name)->toBeNull();

    $this->actingAs($this->admin)->put(route('client-reports.sites.google-data.update', $this->site), ['ga4_property_id' => 'UA-12345'])
        ->assertSessionHasErrors('ga4_property_id');
});

it('puts the seo and analytics sections in the report for a site that is not an SEO client', function () {
    $profile = SiteProfile::query()->create([
        'site_id' => $this->site->id, 'gsc_site_url' => 'https://www.care-plan.example/', 'ga4_property_id' => '111111',
        'is_enabled' => true, 'is_seo_client' => false,
    ]);
    SeoStoredData::gscMonth($this->site->id, '2026-10', 120, 3000, 8.0);
    SeoStoredData::gscMonth($this->site->id, '2026-09', 100, 2500, 9.0);
    SeoStoredData::row($this->site->id, '2026-10', 'query', null, 'care plan widgets', 60, 400);
    SeoStoredData::row($this->site->id, '2026-10', 'page', 'https://www.care-plan.example/services/', null, 80, 500);
    SeoStoredData::ga4Month($this->site->id, '2026-10', ['Organic Search' => 500, 'Direct' => 200]);

    $data = compileGoogleSections($this->site);

    expect($data['seo']['status'])->toBe('ok')
        ->and($data['seo']['clicks'])->toMatchArray(['value' => 120, 'previous' => 100, 'change_pct' => 20.0])
        ->and($data['seo']['top_queries'][0]['query'])->toBe('care plan widgets')
        ->and($data['analytics']['status'])->toBe('ok')
        ->and($data['analytics']['sessions']['value'])->toBe(700)
        ->and($data['analytics']['organic_sessions']['value'])->toBe(500)
        ->and($data['analytics']['top_pages'][0]['path'])->toBe('/services/')
        ->and(ReportSections::visibility($data))->toMatchArray(['seo' => true, 'analytics' => true]);

    // The sections are the same whichever kind of profile the site has.
    $profile->update(['is_seo_client' => true]);
    $asSeoClient = compileGoogleSections($this->site);

    expect($asSeoClient['seo'])->toBe($data['seo'])
        ->and($asSeoClient['analytics'])->toBe($data['analytics']);
});

it('asks before changing a property, then deletes only that property\'s history and re-pulls', function () {
    $profile = SiteProfile::query()->create([
        'site_id' => $this->site->id, 'gsc_site_url' => 'https://www.care-plan.example/', 'ga4_property_id' => '111111',
        'is_enabled' => true, 'is_seo_client' => false, 'history_starts_on' => '2026-01-01',
    ]);
    SeoStoredData::gscMonth($this->site->id, '2026-10', 120, 3000, 8.0);
    SeoStoredData::ga4Month($this->site->id, '2026-10');

    $this->actingAs($this->admin)->put(route('client-reports.sites.google-data.update', $this->site), [
        'gsc_site_url' => 'sc-domain:care-plan.example', 'ga4_property_id' => '111111',
    ])->assertSessionHasErrors('confirm_purge');

    expect($profile->fresh()->gsc_site_url)->toBe('https://www.care-plan.example/')
        ->and(DB::table('seo_gsc_daily')->count())->toBeGreaterThan(0);
    Queue::assertNothingPushed();

    $this->actingAs($this->admin)->put(route('client-reports.sites.google-data.update', $this->site), [
        'gsc_site_url' => 'sc-domain:care-plan.example', 'ga4_property_id' => '111111', 'confirm_purge' => '1',
    ])->assertSessionHasNoErrors();

    expect($profile->fresh()->gsc_site_url)->toBe('sc-domain:care-plan.example')
        ->and($profile->fresh()->is_seo_client)->toBeFalse()
        ->and(DB::table('seo_gsc_daily')->count())->toBe(0)
        ->and(DB::table('seo_ga4_months')->count())->toBeGreaterThan(0);
    Queue::assertPushed(SyncSiteGoogleDataJob::class, fn (SyncSiteGoogleDataJob $job) => $job->backfill);

    // Saving the same values again touches nothing and needs no confirmation.
    Queue::fake();
    $this->actingAs($this->admin)->put(route('client-reports.sites.google-data.update', $this->site), [
        'gsc_site_url' => 'sc-domain:care-plan.example', 'ga4_property_id' => '111111',
    ])->assertSessionHasNoErrors();
    Queue::assertNothingPushed();
});

it('shows an SEO client\'s properties read-only and sends changes to its SEO profile', function () {
    $profile = SiteProfile::query()->create([
        'site_id' => $this->site->id, 'gsc_site_url' => 'https://www.care-plan.example/', 'ga4_property_id' => '111111', 'is_enabled' => true,
    ]);

    $this->actingAs($this->admin)->get(route('client-reports.sites.google-data', $this->site))
        ->assertOk()
        ->assertSee('data-google-data="seo-client"', false)
        ->assertSee('This site is an SEO client')
        ->assertSee(route('seo.sites.profile', $this->site), false)
        ->assertDontSee('Save Google data');

    $this->actingAs($this->admin)->put(route('client-reports.sites.google-data.update', $this->site), [
        'gsc_site_url' => 'sc-domain:care-plan.example', 'confirm_purge' => '1',
    ])->assertSessionHas('status_error');

    expect($profile->fresh()->gsc_site_url)->toBe('https://www.care-plan.example/')
        ->and($profile->fresh()->is_seo_client)->toBeTrue();
});

it('queues a sync from Sync now, for any signed-in user, once a property is set', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->post(route('client-reports.sites.google-data.sync', $this->site))->assertSessionHas('status_error');
    Queue::assertNothingPushed();

    SiteProfile::query()->create(['site_id' => $this->site->id, 'gsc_site_url' => 'https://www.care-plan.example/', 'is_enabled' => true, 'is_seo_client' => false]);

    $this->actingAs($operator)->post(route('client-reports.sites.google-data.sync', $this->site))->assertSessionHas('status');
    Queue::assertPushed(SyncSiteGoogleDataJob::class, fn (SyncSiteGoogleDataJob $job) => $job->siteId === $this->site->id && ! $job->backfill);

    $this->actingAs($operator)->post(route('client-reports.sites.google-data.refresh', $this->site))->assertSessionHas('status');
    Queue::assertPushed(RefreshGooglePropertiesJob::class);
});

it('links to the panel from the schedule list and the schedule form', function () {
    $schedule = ClientReportSchedule::query()->create([
        'site_id' => $this->site->id, 'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
        'delivery_mode' => ClientReportSchedule::MODE_DRAFT, 'recipients' => ['client@example.com'], 'is_enabled' => true,
    ]);
    $url = route('client-reports.sites.google-data', $this->site);

    $this->actingAs($this->admin)->get(route('client-reports.schedules.index'))->assertOk()->assertSee($url, false);
    $this->actingAs($this->admin)->get(route('client-reports.schedules.edit', $schedule))->assertOk()->assertSee($url, false);
});

it('explains that Google data needs the SEO module when it is off', function () {
    InstalledModule::updateOrCreate(['module_id' => 'seo'], ['name' => 'seo', 'enabled' => false, 'status' => 'active']);
    app(ModuleStateResolver::class)->flush();

    $this->actingAs($this->admin)->get(route('client-reports.sites.google-data', $this->site))
        ->assertOk()
        ->assertSee('data-google-data="seo-off"', false);

    $this->actingAs($this->admin)->put(route('client-reports.sites.google-data.update', $this->site), ['gsc_site_url' => 'https://www.care-plan.example/'])
        ->assertSessionHas('status_error');

    expect(SiteProfile::count())->toBe(0);
});
