<?php

use App\Models\Site;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\ClientManagement\Models\Client;
use Modules\Seo\Clients\ClientList;
use Modules\Seo\Models\GoogleConnection;
use Modules\Seo\Models\SiteProfile;
use Tests\Fixtures\GoogleOAuthFixtures;

beforeEach(function () {
    mockIssueCounterZero();
    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-11-11 18:00:00', 'UTC'));
    $this->user = User::factory()->admin()->create();
});

/** @param array<string, mixed> $profile @param array<string, mixed> $site */
function seoListClient(string $domain, array $profile = [], array $site = []): SiteProfile
{
    $site = Site::factory()->create($site + ['domain' => $domain, 'seo_indexable' => true]);

    return SiteProfile::create($profile + [
        'site_id' => $site->id,
        'gsc_site_url' => "https://www.{$domain}/",
        'is_enabled' => true,
        'last_gsc_synced_at' => now(),
    ]);
}

function seoListRow(string $html, SiteProfile $profile): string
{
    $row = substr($html, strpos($html, 'data-client-row="'.$profile->site_id.'"'));

    return substr($row, 0, strpos($row, '</tr>'));
}

describe('with Google disconnected', function () {
    it('shows one banner, and rows wait for the connection instead of reading Sync error', function () {
        $client = seoListClient('acme.example', ['last_sync_error' => 'No Google connection.']);

        $html = $this->actingAs($this->user)->get(route('seo.clients.index'))
            ->assertOk()
            ->assertSee('data-google-blocker="missing"', false)
            ->assertSee('so no client can sync')
            ->assertSee('Connect on Settings.')
            ->getContent();

        expect(substr_count($html, 'data-google-blocker='))->toBe(1)
            ->and(seoListRow($html, $client))
            ->toContain('Waiting for Google connection')
            ->not->toContain('Sync error');
    });

    it('says the connection was revoked and how to fix it', function () {
        GoogleOAuthFixtures::connection(['status' => GoogleConnection::STATUS_REVOKED]);
        $client = seoListClient('acme.example');

        $html = $this->actingAs($this->user)->get(route('seo.clients.index'))
            ->assertOk()
            ->assertSee('data-google-revoked', false)
            ->assertSee('Reconnect on Settings.')
            ->getContent();

        expect(seoListRow($html, $client))->toContain('Waiting for Google connection');
    });

    it('tells someone who is not an admin to ask one', function () {
        seoListClient('acme.example');

        $this->actingAs(User::factory()->operator()->create())->get(route('seo.clients.index'))
            ->assertOk()
            ->assertSee('Ask an admin to connect it')
            ->assertDontSee('Connect on Settings.');
    });

    it('shows no banner before there are any clients: the checklist covers it', function () {
        $this->actingAs($this->user)->get(route('seo.clients.index'))
            ->assertOk()
            ->assertDontSee('data-google-blocker=', false);
    });
});

describe('with Google connected', function () {
    beforeEach(fn () => GoogleOAuthFixtures::connection());

    it('shows no banner', function () {
        seoListClient('acme.example');

        $this->actingAs($this->user)->get(route('seo.clients.index'))
            ->assertOk()
            ->assertDontSee('data-google-blocker=', false);
    });

    it('puts the sync error under the pill, cut short, with all of it in the tooltip', function () {
        $error = 'Search Console: 403 User does not have sufficient permission for site https://www.acme.example/. See also the profile page for details.';
        $client = seoListClient('acme.example', ['last_sync_error' => $error]);

        $row = seoListRow($this->actingAs($this->user)->get(route('seo.clients.index'))->getContent(), $client);

        expect($row)->toContain('Sync error')
            ->toContain('data-state="sync_error"')
            ->toContain(e(Str::limit($error, ClientList::REASON_LENGTH)))
            ->toContain('title="'.e($error).'"');
    });

    it('says what a client that is not set up is missing', function () {
        $client = seoListClient('acme.example', ['gsc_site_url' => null, 'last_gsc_synced_at' => null]);

        $row = seoListRow($this->actingAs($this->user)->get(route('seo.clients.index'))->getContent(), $client);

        expect($row)->toContain('Not set up')
            ->toContain('No Search Console property')
            ->toContain('No GA4 ID');
    });

    it('marks each setup item done or missing and links it to the profile', function () {
        $client = seoListClient('acme.example', ['brand_terms' => 'acme', 'competitors' => []]);

        $row = seoListRow($this->actingAs($this->user)->get(route('seo.clients.index'))->getContent(), $client);

        expect($row)
            ->toMatch('/data-setup-item="gsc" data-done="1"/')
            ->toMatch('/data-setup-item="ga4" data-done="0"/')
            ->toMatch('/data-setup-item="brand" data-done="1"/')
            ->toMatch('/data-setup-item="competitors" data-done="0"/')
            ->toContain('title="No GA4 ID"')
            ->toContain(route('seo.sites.profile', $client->site_id));
    });

    it('flags a client whose own site is blocking search engines', function () {
        $blocked = seoListClient('blocked.example', [], ['seo_indexable' => false, 'seo_monitoring_enabled' => true]);
        $fine = seoListClient('fine.example');

        $html = $this->actingAs($this->user)->get(route('seo.clients.index'))->getContent();

        expect(seoListRow($html, $blocked))->toContain('data-blocking-search')->toContain('Blocking search')
            ->and(seoListRow($html, $fine))->not->toContain('data-blocking-search');
    });

    it('shows the organisation name, never a contact person', function () {
        $withCompany = seoListClient('acme.example');
        $withCompany->site->forceFill(['client_id' => Client::factory()->create(['name' => 'Jane Doe', 'company_name' => 'Acme Corp'])->id])->save();
        $personOnly = seoListClient('bolt.example');
        $personOnly->site->forceFill(['client_id' => Client::factory()->create(['name' => 'John Roe', 'company_name' => null])->id])->save();

        $html = $this->actingAs($this->user)->get(route('seo.clients.index'))
            ->assertOk()
            ->assertSee('Acme Corp')
            ->assertDontSee('Jane Doe')
            ->assertDontSee('John Roe')
            ->getContent();

        expect(seoListRow($html, $personOnly))->not->toContain('data-client-name');
    });

    it('sorts clients needing attention first, then by clicks', function () {
        $small = seoListClient('small.example');
        $big = seoListClient('big.example');
        $broken = seoListClient('broken.example', ['last_sync_error' => 'Quota exceeded.']);
        $unset = seoListClient('unset.example', ['gsc_site_url' => null, 'last_gsc_synced_at' => null]);
        $blocked = seoListClient('blocked.example', [], ['seo_indexable' => false, 'seo_monitoring_enabled' => true]);
        DB::table('seo_gsc_daily')->insert([
            ['site_id' => $small->site_id, 'date' => '2026-10-15', 'segment' => 'all', 'clicks' => 10, 'impressions' => 100],
            ['site_id' => $big->site_id, 'date' => '2026-10-15', 'segment' => 'all', 'clicks' => 900, 'impressions' => 9000],
            ['site_id' => $broken->site_id, 'date' => '2026-10-15', 'segment' => 'all', 'clicks' => 5, 'impressions' => 50],
        ]);

        $domains = app(ClientList::class)->rows(GoogleConnection::current())->map(fn (array $r) => $r['site']->domain)->all();

        expect($domains)->toBe(['broken.example', 'blocked.example', 'unset.example', 'big.example', 'small.example']);
    });

    it('opens the client from the row and keeps the other pages in a menu', function () {
        $client = seoListClient('acme.example');

        $row = seoListRow($this->actingAs($this->user)->get(route('seo.clients.index'))->getContent(), $client);

        expect($row)->toContain('data-href="'.route('seo.sites.show', $client->site_id).'"')
            ->toContain('data-row-menu')
            ->toContain(route('seo.sites.rankings', $client->site_id))
            ->toContain(route('seo.sites.profile', $client->site_id))
            ->not->toContain('btn-pill-nav');
    });
});
