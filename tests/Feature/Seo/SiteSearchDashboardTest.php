<?php

use App\Models\Site;
use App\Models\SiteUptimeEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\Seo\Models\Annotation;
use Modules\Seo\Models\SiteProfile;
use Modules\Seo\Services\ClientOverview;
use Modules\Seo\Services\SearchNumbers;

beforeEach(function () {
    mockIssueCounterZero();
    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-11-06 12:00:00', 'UTC'));
    $this->user = User::factory()->operator()->create();
    $this->site = Site::factory()->create(['domain' => 'acme.com']);
    $this->profile = SiteProfile::query()->create(['site_id' => $this->site->id, 'gsc_site_url' => 'https://www.acme.com/', 'is_enabled' => true]);
});

it('renders the same numbers SearchNumbers returns, showing a suppressed comparison as "not comparable", never 0', function () {
    foreach ([['2026-09-15', 30, 600, 7.0], ['2025-09-15', 10, 100, 20.0]] as [$date, $clicks, $impressions, $position]) {
        DB::table('seo_gsc_daily')->insert(['site_id' => $this->site->id, 'date' => $date, 'segment' => 'all', 'clicks' => $clicks, 'impressions' => $impressions, 'ctr' => 0, 'position' => $position]);
        DB::table('seo_gsc_months')->insert(['site_id' => $this->site->id, 'month' => substr($date, 0, 8).'01', 'is_final' => true]);
    }

    $response = $this->actingAs($this->user)->get(route('seo.sites.show', [$this->site, 'month' => '2026-09']));

    $response->assertOk();
    $numbers = $response->viewData('numbers');
    expect($numbers)->toBe(app(SearchNumbers::class)->month($this->profile->fresh('site'), CarbonImmutable::parse('2026-09-01')))
        ->and($numbers['gsc']['position']['yoy_comparable'])->toBeFalse();

    $response->assertSee('not comparable')
        ->assertSeeInOrder(['Clicks', '30', '—', '—', '10', '+200%'], false);
    Http::assertNothingSent();
});

it('sends a site without a profile to set one up', function () {
    $other = Site::factory()->create();

    $this->actingAs($this->user)->get(route('seo.sites.show', $other))
        ->assertRedirect(route('seo.sites.profile', $other));
});

describe('overview', function () {
    /** One stored Search Console day, and its month marked synced. */
    function overviewDay(int $siteId, string $date, int $clicks, int $impressions, float $position = 8.0, bool $final = true): void
    {
        DB::table('seo_gsc_daily')->insert(['site_id' => $siteId, 'date' => $date, 'segment' => 'all', 'clicks' => $clicks, 'impressions' => $impressions, 'ctr' => 0, 'position' => $position]);
        DB::table('seo_gsc_months')->insertOrIgnore(['site_id' => $siteId, 'month' => substr($date, 0, 8).'01', 'is_final' => $final]);
    }

    function overviewRow(int $siteId, string $month, string $dimension, string $value, int $clicks): void
    {
        DB::table('seo_gsc_month_rows')->insert([
            'site_id' => $siteId, 'month' => $month, 'dimension' => $dimension,
            'page' => $dimension === 'page' ? $value : null, 'query' => $dimension === 'query' ? $value : null,
            'row_hash' => sha1($dimension.$value.$month), 'is_branded' => false,
            'clicks' => $clicks, 'impressions' => $clicks * 10, 'position' => 5,
        ]);
    }

    function overviewTile(string $html, string $key): string
    {
        $tile = substr($html, strpos($html, 'data-tile="'.$key.'"'));

        return substr($tile, 0, strpos($tile, '</dl>'));
    }

    it('renders for a new client with no data: dashes, never zeros, and says why', function () {
        $html = $this->actingAs($this->user)->get(route('seo.sites.show', $this->site))
            ->assertOk()
            ->assertSee('data-overview-empty', false)
            ->assertSee('data-month-state="not_synced"', false)
            ->assertSee('data-chart-empty', false)
            ->assertDontSee('data-daily-chart', false)
            ->assertSee('No page rows are stored')
            ->assertSee('data-overview-table', false)
            ->getContent();

        foreach (['clicks', 'impressions', 'ctr', 'position', 'nonbranded_clicks', 'organic_sessions', 'key_events'] as $key) {
            expect(overviewTile($html, $key))->toContain('—')->not->toMatch('/data-tile-value>\s*0/');
        }
        Http::assertNothingSent();
    });

    it('shows the tiles with both comparisons', function () {
        overviewDay($this->site->id, '2026-10-10', 120, 2400);
        overviewDay($this->site->id, '2026-09-10', 100, 2000);

        $html = $this->actingAs($this->user)->get(route('seo.sites.show', [$this->site, 'month' => '2026-10']))->assertOk()->getContent();

        expect(overviewTile($html, 'clicks'))->toContain('120')->toContain('+20%')
            ->and(overviewTile($html, 'impressions'))->toContain('2,400')
            ->and(overviewTile($html, 'ctr'))->toContain('5%');
    });

    it('marks a provisional month on the tiles that have a value', function () {
        // Travelled to 2026-11-06: November is still filling in.
        overviewDay($this->site->id, '2026-11-03', 40, 900, final: false);

        $html = $this->actingAs($this->user)->get(route('seo.sites.show', [$this->site, 'month' => '2026-11']))
            ->assertOk()
            ->assertSee('data-month-state="provisional"', false)
            ->getContent();

        expect(overviewTile($html, 'clicks'))->toContain('provisional')
            ->and(overviewTile($html, 'organic_sessions'))->not->toContain('provisional');
    });

    it('says "not comparable" on the position tile across the September 2025 change, never a number', function () {
        overviewDay($this->site->id, '2026-09-15', 30, 600, 7.0);
        overviewDay($this->site->id, '2025-09-15', 10, 100, 20.0);

        $html = $this->actingAs($this->user)->get(route('seo.sites.show', [$this->site, 'month' => '2026-09']))->assertOk()->getContent();

        expect(overviewTile($html, 'position'))->toMatch('/data-tile-yoy>not comparable</')
            ->and(overviewTile($html, 'clicks'))->toMatch('/data-tile-yoy>\+200%</');
    });

    it('treats a better (lower) position as good news', function () {
        overviewDay($this->site->id, '2026-10-10', 100, 1000, 6.0);
        overviewDay($this->site->id, '2026-09-10', 100, 1000, 9.0);

        $html = $this->actingAs($this->user)->get(route('seo.sites.show', [$this->site, 'month' => '2026-10']))->getContent();

        expect(overviewTile($html, 'position'))->toMatch('/color-status-green\)\]" data-tile-previous>-3/');
    });

    it('charts the last 90 days from stored rows, with annotations and outages', function () {
        overviewDay($this->site->id, '2026-11-04', 50, 1000);
        overviewDay($this->site->id, '2026-10-20', 70, 1400);
        Annotation::query()->create(['site_id' => $this->site->id, 'starts_on' => '2026-10-01', 'ends_on' => '2026-10-01', 'kind' => Annotation::KIND_NOTE, 'label' => 'Site relaunched']);
        SiteUptimeEvent::query()->create(['site_id' => $this->site->id, 'event_type' => 'down', 'event_at' => '2026-10-12 03:00:00']);
        SiteUptimeEvent::query()->create(['site_id' => $this->site->id, 'event_type' => 'up', 'event_at' => '2026-10-13 09:00:00']);

        $response = $this->actingAs($this->user)->get(route('seo.sites.show', $this->site))
            ->assertOk()
            ->assertSee('data-daily-chart', false)
            ->assertSee('data-days="90"', false)
            ->assertSee('Site relaunched')
            ->assertSee('data-outage', false)
            ->assertSee('Site down');

        $daily = $response->viewData('daily');
        expect($daily['end'])->toBe('2026-11-04')
            ->and($daily['start'])->toBe('2026-08-07')
            ->and(collect($daily['days'])->firstWhere('date', '2026-10-20')['clicks'])->toBe(70)
            // A day with no stored row is unknown, not zero.
            ->and(collect($daily['days'])->firstWhere('date', '2026-10-21')['clicks'])->toBeNull()
            ->and($daily['outages'])->toBe([['down_on' => '2026-10-12', 'up_on' => '2026-10-13']]);
        Http::assertNothingSent();
    });

    it('lists top pages and queries, and the biggest drops first', function () {
        overviewDay($this->site->id, '2026-10-10', 100, 1000);
        overviewDay($this->site->id, '2026-09-10', 100, 1000);
        overviewRow($this->site->id, '2026-10-01', 'page', 'https://www.acme.com/services/', 60);
        overviewRow($this->site->id, '2026-10-01', 'page', 'https://www.acme.com/about/', 5);
        overviewRow($this->site->id, '2026-09-01', 'page', 'https://www.acme.com/services/', 40);
        overviewRow($this->site->id, '2026-09-01', 'page', 'https://www.acme.com/about/', 30);
        overviewRow($this->site->id, '2026-09-01', 'page', 'https://www.acme.com/gone/', 12);
        overviewRow($this->site->id, '2026-10-01', 'query', 'emergency plumber', 25);

        $response = $this->actingAs($this->user)->get(route('seo.sites.show', [$this->site, 'month' => '2026-10']))
            ->assertOk()
            ->assertSeeInOrder(['Top pages', '/services/', '+20', 'Biggest drops', '/about/', '-25', '/gone/', '-12'])
            ->assertSee('emergency plumber');

        expect(array_column($response->viewData('movers')['page_drops'], 'change'))->toBe([-25, -12]);
    });

    it('does not call an unsynced month a drop', function () {
        overviewDay($this->site->id, '2026-10-10', 100, 1000);
        overviewRow($this->site->id, '2026-10-01', 'page', 'https://www.acme.com/services/', 60);

        $this->actingAs($this->user)->get(route('seo.sites.show', [$this->site, 'month' => '2026-10']))
            ->assertOk()
            ->assertSee('there is nothing to compare with');
    });

    it('adds key events up, and leaves the total unknown when one of them is', function () {
        $overview = app(ClientOverview::class);
        $metric = fn (?int $value, ?int $previous) => ['value' => $value, 'previous' => $previous, 'previous_comparable' => true, 'yoy' => null, 'yoy_comparable' => true];

        expect($overview->keyEvents(['a' => $metric(3, 2), 'b' => $metric(4, 2)]))
            ->toMatchArray(['value' => 7, 'previous' => 4, 'previous_change_pct' => 75.0, 'yoy' => null, 'yoy_change' => null])
            ->and($overview->keyEvents(['a' => $metric(3, 2), 'b' => $metric(null, 2)])['value'])->toBeNull();
    });

    it('keeps the full table, folded, for report copy-paste', function () {
        overviewDay($this->site->id, '2026-10-10', 100, 1000);

        $html = $this->actingAs($this->user)->get(route('seo.sites.show', [$this->site, 'month' => '2026-10']))->getContent();

        expect($html)->toMatch('/<details[^>]*data-overview-table/')
            ->toContain('data-search-numbers')
            ->toContain('data-caveats');
    });
});
