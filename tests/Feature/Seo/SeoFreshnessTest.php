<?php

use App\Models\Site;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\Seo\Models\DomainSnapshot;
use Modules\Seo\Models\RankCheck;
use Modules\Seo\Models\SiteAudit;
use Modules\Seo\Models\SiteProfile;
use Modules\Seo\Models\TrackedKeyword;
use Modules\Seo\Ranks\TrackedKeywords;
use Modules\Seo\Services\Freshness;

beforeEach(function () {
    mockIssueCounterZero();
    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-12-02 14:00:00', 'UTC'));
    config(['clockwork.seo.dataforseo_login' => 'api-login', 'clockwork.seo.dataforseo_password' => 'api-password']);
    $this->user = User::factory()->operator()->create();
    $this->site = Site::factory()->create(['domain' => 'acme.example']);
    $this->profile = SiteProfile::create([
        'site_id' => $this->site->id, 'is_enabled' => true,
        'gsc_site_url' => 'sc-domain:acme.example', 'ga4_property_id' => '123456789',
    ]);
});

/** The freshness lines on a page, by source. */
function seoFreshness(string $html): array
{
    preg_match_all('/<span data-freshness-source="([^"]+)"([^>]*)>([^<]*)<\/span>/', $html, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as $line) {
        $out[$line[1]][] = ['text' => html_entity_decode(trim($line[3])), 'stale' => str_contains($line[2], 'data-stale')];
    }

    return $out;
}

it('says how long ago in a few characters', function (string $at, string $expected) {
    expect(Freshness::ago(CarbonImmutable::parse($at, 'UTC')))->toBe($expected);
})->with([
    ['2026-12-02 13:59:30', 'just now'],
    ['2026-12-02 13:48:00', '12 min ago'],
    ['2026-12-02 12:00:00', '2 h ago'],
    ['2026-11-29 14:00:00', '3 d ago'],
    ['2026-11-01 09:00:00', 'on Nov 1'],
    ['2025-11-01 09:00:00', 'on Nov 1, 2025'],
]);

it('says through when Search Console and GA4 run and when they were synced', function () {
    $this->profile->forceFill(['last_gsc_synced_at' => now()->subHours(2), 'last_ga4_synced_at' => now()->subMinutes(20)])->save();
    DB::table('seo_gsc_daily')->insert([
        ['site_id' => $this->site->id, 'date' => '2026-11-29', 'segment' => 'all', 'clicks' => 10, 'impressions' => 100],
        ['site_id' => $this->site->id, 'date' => '2026-11-30', 'segment' => 'all', 'clicks' => 12, 'impressions' => 110],
    ]);
    DB::table('seo_ga4_daily')->insert(['site_id' => $this->site->id, 'date' => '2026-12-01', 'dimension' => 'channel', 'value' => 'Organic Search', 'sessions' => 40]);

    $lines = seoFreshness($this->actingAs($this->user)->get(route('seo.sites.show', $this->site))->assertOk()->getContent());

    expect($lines['gsc'][0])->toBe(['text' => 'Search Console through Nov 30 · synced 2 h ago', 'stale' => false])
        ->and($lines['ga4'][0])->toBe(['text' => 'GA4 through Dec 1 · synced 20 min ago', 'stale' => false])
        // The tiles, the chart and both movers lists each carry the Search Console line.
        ->and(count($lines['gsc']))->toBe(4);
});

it('flags a Google sync that is older than it should be, and says so before the first sync', function () {
    $lines = seoFreshness($this->actingAs($this->user)->get(route('seo.sites.show', $this->site))->getContent());
    expect($lines['gsc'][0])->toBe(['text' => 'Search Console: not synced yet', 'stale' => false])
        ->and($lines['ga4'][0]['text'])->toBe('GA4: not synced yet');

    $this->profile->forceFill(['last_gsc_synced_at' => now()->subDays(4), 'ga4_property_id' => null])->save();
    DB::table('seo_gsc_daily')->insert(['site_id' => $this->site->id, 'date' => '2026-11-26', 'segment' => 'all', 'clicks' => 10, 'impressions' => 100]);

    $lines = seoFreshness($this->actingAs($this->user)->get(route('seo.sites.show', $this->site))->getContent());
    expect($lines['gsc'][0])->toBe(['text' => 'Search Console through Nov 26 · synced 4 d ago', 'stale' => true])
        ->and($lines)->not->toHaveKey('ga4');
});

it('dates the rank checks, the crawl and the research counts on their pages', function () {
    app(TrackedKeywords::class)->add($this->site, ['plumber']);
    $keyword = TrackedKeyword::query()->sole();
    RankCheck::create(['tracked_keyword_id' => $keyword->id, 'site_id' => $this->site->id, 'checked_on' => '2026-11-30', 'position' => 4, 'depth' => 30]);
    DB::table('seo_rank_checks')->update(['created_at' => now()->subDays(2)]);
    SiteAudit::create(['site_id' => $this->site->id, 'provider' => 'dataforseo', 'task_id' => 'crawl-1', 'status' => 'finished', 'max_pages' => 500, 'pages_crawled' => 12, 'started_at' => now()->subHours(6), 'finished_at' => now()->subHours(5)]);
    DomainSnapshot::create(['domain' => 'acme.example', 'market_key' => '2840-en', 'month' => '2026-11-01', 'provider' => 'dataforseo', 'keywords' => 480, 'fetched_at' => now()->subDays(26)]);

    $get = fn (string $route) => seoFreshness($this->actingAs($this->user)->get(route($route, $this->site))->assertOk()->getContent());

    expect($get('seo.sites.rankings')['rankings'][0]['text'])->toBe('Positions as of Nov 30 · checked 2 d ago')
        ->and($get('seo.sites.site-audit')['site_audit'][0]['text'])->toBe('Crawl as of Dec 2 · finished 5 h ago')
        ->and($get('seo.sites.research')['research'][0]['text'])->toBe('Ranking keyword counts for Nov 2026 · bought on Nov 6')
        ->and($get('seo.sites.backlinks')['backlinks'][0]['text'])->toBe('No totals are stored for this client yet')
        ->and($get('seo.sites.ai-visibility')['ai_visibility'][0]['text'])->toBe('No AI answer is stored yet');
});

it('never shows a date for something that has not happened', function () {
    $html = $this->actingAs($this->user)->get(route('seo.sites.rankings', $this->site))->assertOk()->getContent();

    expect(seoFreshness($html)['rankings'][0]['text'])->toBe('No position has been checked yet')
        ->and($html)->not->toContain('as of Jan 1');
});
