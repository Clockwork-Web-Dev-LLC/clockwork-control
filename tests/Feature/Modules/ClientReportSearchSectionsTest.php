<?php

use App\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\ClientReports\Mail\ClientReportMail;
use Modules\ClientReports\Models\ClientReport;
use Modules\ClientReports\Services\ClientReportCompiler;
use Modules\ClientReports\Services\SearchReportSections;
use Modules\ClientReports\Support\ReportSections;
use Modules\ClientReports\Support\SearchReportFormat;
use Modules\Seo\Models\RankCheck;
use Modules\Seo\Models\SiteProfile;
use Modules\Seo\Models\TrackedKeyword;

/*
|--------------------------------------------------------------------------
| SEO and Google Analytics sections of a client report
|--------------------------------------------------------------------------
|
| Both read the SEO module's stored Search Console, GA4 and rank data for
| the month the report covers. A site with no SEO profile has neither
| section, and a month that hasn't synced is hidden, never shown as zeros.
*/

beforeEach(function () {
    Http::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00:00', 'UTC'));
    $this->site = Site::factory()->create(['domain' => 'www.search-example.com']);
});

function searchProfile(Site $site, array $overrides = []): SiteProfile
{
    return SiteProfile::query()->create(array_replace([
        'site_id' => $site->id, 'gsc_site_url' => 'https://www.search-example.com/', 'ga4_property_id' => '1',
        'brand_terms' => 'acme', 'brand_regex' => '(?i)(acme)', 'is_enabled' => true,
        'key_events' => ['generate_lead'],
    ], $overrides));
}

function searchMonth(int $siteId, string $month, int $clicks, int $impressions, float $position): void
{
    foreach (['01', '15'] as $day) {
        DB::table('seo_gsc_daily')->insert(['site_id' => $siteId, 'date' => "{$month}-{$day}", 'segment' => 'all', 'clicks' => $clicks / 2, 'impressions' => $impressions / 2, 'ctr' => 0, 'position' => $position]);
    }
    DB::table('seo_gsc_months')->insert(['site_id' => $siteId, 'month' => "{$month}-01", 'is_final' => true]);
    DB::table('seo_gsc_month_rows')->insert([
        ['site_id' => $siteId, 'month' => "{$month}-01", 'dimension' => 'query', 'query' => 'acme widgets', 'page' => null, 'row_hash' => sha1($month.'q1'), 'clicks' => (int) ($clicks * 0.6), 'impressions' => 400],
        ['site_id' => $siteId, 'month' => "{$month}-01", 'dimension' => 'page', 'query' => null, 'page' => 'https://www.search-example.com/services/', 'row_hash' => sha1($month.'p1'), 'clicks' => (int) ($clicks * 0.7), 'impressions' => 500],
    ]);
}

function analyticsMonth(int $siteId, string $month, int $organic, int $direct): void
{
    DB::table('seo_ga4_months')->insert([
        ['site_id' => $siteId, 'month' => "{$month}-01", 'channel_group' => 'Organic Search', 'sessions' => $organic, 'engaged_sessions' => (int) ($organic / 2), 'key_events' => 2, 'is_final' => true],
        ['site_id' => $siteId, 'month' => "{$month}-01", 'channel_group' => 'Direct', 'sessions' => $direct, 'engaged_sessions' => (int) ($direct / 2), 'key_events' => 0, 'is_final' => true],
    ]);
    DB::table('seo_ga4_key_event_months')->insert(['site_id' => $siteId, 'month' => "{$month}-01", 'event_name' => 'generate_lead', 'key_events' => 3, 'event_count' => 3, 'is_final' => true]);
}

function trackKeyword(Site $site, string $keyword, array $checks): TrackedKeyword
{
    $tracked = TrackedKeyword::query()->create([
        'site_id' => $site->id, 'keyword' => $keyword, 'device' => 'desktop', 'location_code' => 2840,
        'language_code' => 'en', 'location_key' => '2840', 'is_active' => true,
    ]);
    foreach ($checks as $date => $position) {
        RankCheck::query()->create([
            'tracked_keyword_id' => $tracked->id, 'site_id' => $site->id, 'checked_on' => $date,
            'position' => $position, 'depth' => 100,
        ]);
    }

    return $tracked;
}

function compileSearch(Site $site, ?array $sections = ['seo', 'analytics']): array
{
    return app(ClientReportCompiler::class)->compile($site, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'), null, $sections);
}

it('compiles Search Console numbers, top searches and keyword movement for the month', function () {
    searchProfile($this->site);
    searchMonth($this->site->id, '2026-10', 120, 3000, 8.0);
    searchMonth($this->site->id, '2026-09', 100, 2500, 9.0);
    trackKeyword($this->site, 'widgets near me', ['2026-09-25' => 9, '2026-10-28' => 4]);
    trackKeyword($this->site, 'blue widgets', ['2026-09-25' => null, '2026-10-28' => 18]);
    trackKeyword($this->site, 'red widgets', ['2026-10-28' => 2]);

    $seo = compileSearch($this->site)['seo'];

    expect($seo['status'])->toBe('ok')
        ->and($seo['month'])->toBe('2026-10')
        ->and($seo['clicks'])->toMatchArray(['value' => 120, 'previous' => 100, 'change_pct' => 20.0])
        ->and($seo['position']['value'])->toBe(8.0)
        ->and($seo['top_queries'][0]['query'])->toBe('acme widgets')
        ->and(collect($seo['keywords']['rows'])->pluck('keyword')->all())->toBe(['red widgets', 'widgets near me', 'blue widgets'])
        ->and(collect($seo['keywords']['rows'])->firstWhere('keyword', 'widgets near me'))->toMatchArray(['position' => 4, 'previous_position' => 9, 'change' => 5])
        ->and(collect($seo['keywords']['rows'])->firstWhere('keyword', 'blue widgets')['movement'])->toBe('entered')
        ->and(collect($seo['keywords']['rows'])->firstWhere('keyword', 'red widgets')['movement'])->toBe('new')
        ->and($seo['keywords']['summary'])->toBe(['tracked' => 3, 'top3' => 1, 'top10' => 2, 'improved' => 2, 'declined' => 0]);
});

it('ignores keyword checks from after the period', function () {
    searchProfile($this->site);
    trackKeyword($this->site, 'widgets near me', ['2026-10-20' => 6, '2026-11-05' => 1]);

    $row = compileSearch($this->site)['seo']['keywords']['rows'][0];

    expect($row['position'])->toBe(6)->and($row['checked_on'])->toBe('2026-10-20');
});

it('compiles GA4 sessions, channels, key events, a 12-month trend and top pages', function () {
    searchProfile($this->site);
    searchMonth($this->site->id, '2026-10', 120, 3000, 8.0);
    analyticsMonth($this->site->id, '2026-10', 300, 200);
    analyticsMonth($this->site->id, '2026-09', 250, 150);

    $ga = compileSearch($this->site)['analytics'];

    expect($ga['status'])->toBe('ok')
        ->and($ga['sessions'])->toBe(['value' => 500, 'previous' => 400, 'previous_change_pct' => 25.0])
        ->and($ga['organic_sessions']['value'])->toBe(300)
        ->and($ga['channels'][0]['channel'])->toBe('Organic Search')
        ->and($ga['key_events'][0])->toMatchArray(['event' => 'generate_lead', 'value' => 3.0])
        ->and($ga['trend'])->toHaveCount(12)
        ->and(end($ga['trend']))->toMatchArray(['month' => '2026-10', 'organic_sessions' => 300])
        ->and($ga['trend'][0]['organic_sessions'])->toBeNull()
        ->and($ga['top_pages'][0])->toMatchArray(['path' => '/services/', 'clicks' => 84]);
});

it('leaves both sections out for a site with no SEO profile', function () {
    $data = compileSearch($this->site);

    expect($data['seo'])->toBe(['status' => 'not_set_up'])
        ->and($data['analytics'])->toBe(['status' => 'not_set_up'])
        ->and(ReportSections::visibility($data))->toMatchArray(['seo' => false, 'analytics' => false])
        ->and(ReportSections::hiddenNotes($data)['seo'])->toContain('no Search Console property under Google data');
});

it('hides a month that has not synced instead of showing zeros', function () {
    searchProfile($this->site);

    $data = compileSearch($this->site);

    expect($data['seo']['status'])->toBe('no_data')
        ->and($data['analytics']['status'])->toBe('no_data')
        ->and(ReportSections::visibility($data))->toMatchArray(['seo' => false, 'analytics' => false]);
});

it('has no Analytics section for a profile without a GA4 property', function () {
    searchProfile($this->site, ['ga4_property_id' => null]);
    searchMonth($this->site->id, '2026-10', 120, 3000, 8.0);

    $data = compileSearch($this->site);

    expect($data['seo']['status'])->toBe('ok')->and($data['analytics']['status'])->toBe('not_set_up');
});

it('compiles neither section when the template leaves them out', function () {
    searchProfile($this->site);

    expect(compileSearch($this->site, ['updates']))->not->toHaveKeys(['seo', 'analytics']);
});

it('shows both sections in the email, its text part and the printable preview', function () {
    searchProfile($this->site);
    searchMonth($this->site->id, '2026-10', 120, 3000, 8.0);
    searchMonth($this->site->id, '2026-09', 100, 2500, 9.0);
    analyticsMonth($this->site->id, '2026-10', 300, 200);
    analyticsMonth($this->site->id, '2026-09', 250, 150);
    trackKeyword($this->site, 'widgets near me', ['2026-09-25' => 9, '2026-10-28' => 4]);

    $data = compileSearch($this->site, null);
    $report = ClientReport::create([
        'site_id' => $this->site->id, 'title' => 'October report', 'status' => 'generated',
        'period_start' => Carbon::parse('2026-10-01'), 'period_end' => Carbon::parse('2026-10-31'),
        'sections_data' => $data,
    ]);

    $mail = new ClientReportMail($report);
    $content = $mail->content();
    $html = $mail->render();
    $text = view($content->text, $content->with)->render();
    $preview = view('client-reports::reports.show', ['report' => $report, 'isOperatorPreview' => false])->render();

    expect($html)->toContain('>SEO<')->toContain('Google Analytics')->toContain('widgets near me')->toContain('/services/')
        ->and($text)->toContain('SEO (October 2026)')->toContain('GOOGLE ANALYTICS (October 2026)')->toContain('widgets near me: 4 (▲ 5)')
        ->and($preview)->toContain('Keyword rankings')->toContain('Visits from Google Search, last 12 months')->toContain('Top pages from Google Search');
});

it('formats changes, positions and the chart bars', function () {
    expect(SearchReportFormat::change(['change_pct' => 20.0]))->toBe(['text' => '+20%', 'tone' => 'up'])
        ->and(SearchReportFormat::change(['change' => -1.2], lowerIsBetter: true, absolute: true))->toBe(['text' => '-1.2', 'tone' => 'up'])
        ->and(SearchReportFormat::position(null))->toBe('Not in top 100')
        ->and(SearchReportFormat::eventLabel('generate_lead'))->toBe('Generate lead')
        ->and(SearchReportSections::path('https://www.search-example.com/'))->toBe('/')
        ->and(SearchReportFormat::bars([['month' => '2026-09', 'organic_sessions' => 50], ['month' => '2026-10', 'organic_sessions' => 100], ['month' => '2026-11', 'organic_sessions' => null]]))
        ->toBe([
            ['month' => '2026-09', 'label' => 'Sep', 'value' => 50, 'height' => 50],
            ['month' => '2026-10', 'label' => 'Oct', 'value' => 100, 'height' => 100],
            ['month' => '2026-11', 'label' => 'Nov', 'value' => null, 'height' => null],
        ]);
});
