<?php

use App\Models\Site;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\ClientManagement\Models\Client;
use Modules\Seo\DataForSeo\BudgetGuard;
use Modules\Seo\Jobs\SyncSiteGoogleDataJob;
use Modules\Seo\Models\ApiUsage;
use Modules\Seo\Models\KeywordIdeaPull;
use Modules\Seo\Models\KeywordMetric;
use Modules\Seo\Models\PageAudit;
use Modules\Seo\Models\SiteProfile;
use Tests\Fixtures\DataForSeoFixtures;
use Tests\Fixtures\GoogleOAuthFixtures;

beforeEach(function () {
    mockIssueCounterZero();
    Http::preventStrayRequests();
    config(['clockwork.seo.dataforseo_login' => 'api-login', 'clockwork.seo.dataforseo_password' => 'api-password-canary']);
    $this->travelTo(CarbonImmutable::parse('2026-11-11 18:00:00', 'UTC'));
    $this->user = User::factory()->operator()->create();
    $this->site = Site::factory()->create(['domain' => 'acme.com']);
    SiteProfile::create(['site_id' => $this->site->id, 'is_enabled' => true, 'gsc_site_url' => 'https://www.acme.com/']);
});

describe('client header and tabs', function () {
    it('shows the six groups on every client page, and the open group\'s pages under them', function () {
        Http::fake();
        // Route => the other pages in its group, which get a second row.
        $pages = [
            'seo.sites.show' => [],
            'seo.sites.rankings' => ['seo.sites.ai-visibility'],
            'seo.sites.ai-visibility' => ['seo.sites.rankings'],
            'seo.sites.keyword-map' => ['seo.sites.page-audit'],
            'seo.sites.page-audit' => ['seo.sites.keyword-map'],
            'seo.sites.keywords' => ['seo.sites.research', 'seo.sites.backlinks'],
            'seo.sites.research' => ['seo.sites.keywords', 'seo.sites.backlinks'],
            'seo.sites.backlinks' => ['seo.sites.keywords', 'seo.sites.research'],
            'seo.sites.site-audit' => [],
            'seo.sites.profile' => [],
        ];
        // Each group's tab opens its first page.
        $groups = ['Overview' => 'seo.sites.show', 'Visibility' => 'seo.sites.rankings', 'Content' => 'seo.sites.keyword-map', 'Research' => 'seo.sites.keywords', 'Technical' => 'seo.sites.site-audit', 'Settings' => 'seo.sites.profile'];

        foreach ($pages as $name => $siblings) {
            $response = $this->actingAs($this->user)->get(route($name, $this->site))->assertOk()->assertSee('data-site-tabs', false);
            foreach ($groups as $label => $first) {
                $response->assertSee('data-tab-group="'.$label.'"', false)->assertSee('href="'.route($first, $this->site).'"', false);
            }
            foreach ($siblings as $sibling) {
                $response->assertSee('href="'.route($sibling, $this->site).'"', false);
            }
            $siblings === []
                ? $response->assertDontSee('data-site-subtabs', false)
                : $response->assertSee('data-site-subtabs', false);
        }
        Http::assertNothingSent();
    });

    it('keeps every page at the address it had', function () {
        expect(route('seo.sites.show', $this->site, false))->toBe("/seo/sites/{$this->site->id}")
            ->and(route('seo.sites.rankings', $this->site, false))->toBe("/seo/sites/{$this->site->id}/rankings")
            ->and(route('seo.sites.profile', $this->site, false))->toBe("/seo/sites/{$this->site->id}/profile");
    });

    it('puts the domain, organisation, status, last sync and Sync now above the tabs', function () {
        Http::fake();
        GoogleOAuthFixtures::connection();
        $this->site->forceFill(['client_id' => Client::factory()->create(['name' => 'Jane Doe', 'company_name' => 'Acme Corp'])->id])->save();
        SiteProfile::query()->where('site_id', $this->site->id)->update(['last_gsc_synced_at' => now()->subHours(2)]);

        foreach (['seo.sites.show', 'seo.sites.rankings', 'seo.sites.profile'] as $name) {
            $this->actingAs($this->user)->get(route($name, $this->site))
                ->assertOk()
                ->assertSee('data-client-header', false)
                ->assertSee('data-client-status="ok"', false)
                ->assertSee('Acme Corp')
                ->assertDontSee('Jane Doe')
                ->assertSee('Last sync 2 hours ago')
                ->assertSee('data-sync-now', false);
        }
    });

    it('explains itself in the header instead of offering a sync that cannot run', function () {
        Http::fake();
        // No Google connection.
        $this->actingAs($this->user)->get(route('seo.sites.rankings', $this->site))
            ->assertOk()
            ->assertSee('data-client-status="waiting_for_google"', false)
            ->assertSee('Waiting for Google connection')
            ->assertDontSee('data-sync-now', false);
    });

    it('queues a sync from any client page and comes back to it', function () {
        Queue::fake();
        GoogleOAuthFixtures::connection();

        $this->actingAs($this->user)->from(route('seo.sites.rankings', $this->site))
            ->post(route('seo.sites.sync', $this->site))
            ->assertRedirect(route('seo.sites.rankings', $this->site))
            ->assertSessionHas('status');

        Queue::assertPushed(SyncSiteGoogleDataJob::class);
    });

    it('shows a friendly, priced empty state where DataForSEO is not set up', function (string $name) {
        Http::fake();
        config(['clockwork.seo.dataforseo_login' => null, 'clockwork.seo.dataforseo_password' => null]);

        $this->actingAs($this->user)->get(route($name, $this->site))
            ->assertOk()
            ->assertSee('data-needs-dataforseo', false)
            ->assertSee('pay-as-you-go')
            ->assertSee('$')
            ->assertSee('Ask an admin to set it up');

        $this->actingAs(User::factory()->admin()->create())->get(route($name, $this->site))
            ->assertSee(route('seo.settings').'#dataforseo', false);
        Http::assertNothingSent();
    })->with(['seo.sites.rankings', 'seo.sites.ai-visibility', 'seo.sites.keywords', 'seo.sites.research', 'seo.sites.backlinks', 'seo.sites.site-audit']);

    it('shows no such state on the free pages or once it is set up', function () {
        Http::fake();
        config(['clockwork.seo.dataforseo_login' => null, 'clockwork.seo.dataforseo_password' => null]);
        foreach (['seo.sites.show', 'seo.sites.page-audit', 'seo.sites.profile'] as $name) {
            $this->actingAs($this->user)->get(route($name, $this->site))->assertOk()->assertDontSee('data-needs-dataforseo', false);
        }

        config(['clockwork.seo.dataforseo_login' => 'login@example.com', 'clockwork.seo.dataforseo_password' => 'api-password']);
        $this->actingAs($this->user)->get(route('seo.sites.rankings', $this->site))->assertOk()->assertDontSee('data-needs-dataforseo', false);
    });
});

describe('keywords page', function () {
    it('shows stored figures, prices the rest, and spends nothing on a lookup', function () {
        Http::fake();
        KeywordMetric::create(['keyword' => 'drain cleaning', 'market_key' => '2840-en', 'provider' => 'dataforseo', 'volume' => 720, 'cpc' => 8.4, 'difficulty' => 22, 'intent' => 'commercial', 'fetched_at' => now()]);

        $this->actingAs($this->user)->post(route('seo.sites.keywords.lookup', $this->site), ['keywords' => "Drain Cleaning\nleak repair\nsite:acme.com"])
            ->assertOk()
            ->assertSee('720')->assertSee('Easy')
            ->assertSee('Not bought yet')
            ->assertSeeInOrder(['Buy the 1 missing', '≈ $0.012'])
            ->assertSee('contains a symbol or search operator');

        Http::assertNothingSent();
        expect(ApiUsage::count())->toBe(0);
    });

    it('buys only the missing keywords and shows them', function () {
        KeywordMetric::create(['keyword' => 'drain cleaning', 'market_key' => '2840-en', 'provider' => 'dataforseo', 'volume' => 720, 'fetched_at' => now()]);
        Http::fake(['*/keyword_overview/live' => Http::response(DataForSeoFixtures::envelope([DataForSeoFixtures::task('ov', [['items' => [
            ['keyword' => 'leak repair', 'keyword_info' => ['search_volume' => 1900, 'cpc' => 5.5], 'keyword_properties' => ['keyword_difficulty' => 41], 'search_intent_info' => ['main_intent' => 'commercial']],
        ]]], 0.01212)]))]);

        $this->actingAs($this->user)->post(route('seo.sites.keywords.buy', $this->site), ['keywords' => "drain cleaning\nleak repair"])
            ->assertOk()->assertSee('Bought figures for 1 keywords for $0.0121')->assertSee('1,900');

        Http::assertSent(fn ($r) => $r->data()[0]['keywords'] === ['leak repair']);
        expect(ApiUsage::query()->sole()->user_id)->toBe($this->user->id);
    });

    it('refuses to buy past the cap', function () {
        Http::fake();
        app(BudgetGuard::class)->save(['caps' => ['keywords' => 0]]);

        $this->actingAs($this->user)->post(route('seo.sites.keywords.buy', $this->site), ['keywords' => 'leak repair'])
            ->assertRedirect(route('seo.sites.keywords', $this->site))->assertSessionHas('warning');
        Http::assertNothingSent();
    });

    it('buys an idea list and opens it', function () {
        Http::fake(['*/keyword_suggestions/live' => Http::response(DataForSeoFixtures::envelope([DataForSeoFixtures::task('ks', [['total_count' => 2, 'items' => [
            ['keyword' => 'drain cleaning cost', 'keyword_info' => ['search_volume' => 480], 'keyword_properties' => ['keyword_difficulty' => 12]],
            ['keyword' => 'drain cleaning near me', 'keyword_info' => ['search_volume' => 8100], 'keyword_properties' => ['keyword_difficulty' => 55]],
        ]]], 0.0122)]))]);

        $this->actingAs($this->user)->post(route('seo.sites.keywords.ideas', $this->site), ['seeds' => "a\nb", 'mode' => 'suggestions', 'limit' => 100])
            ->assertSessionHasErrors('seeds');
        Http::assertNothingSent();

        $this->actingAs($this->user)->post(route('seo.sites.keywords.ideas', $this->site), ['seeds' => 'Drain Cleaning', 'mode' => 'suggestions', 'limit' => 100])
            ->assertRedirect(route('seo.sites.keywords', [$this->site, 'list' => KeywordIdeaPull::query()->sole()->id]))
            ->assertSessionHas('status', fn (string $m) => str_contains($m, 'Bought 2 ideas'));

        $html = $this->actingAs($this->user)->get(route('seo.sites.keywords', [$this->site, 'list' => KeywordIdeaPull::query()->sole()->id]))
            ->assertOk()->assertSee('drain cleaning near me')->assertSee('8,100')->getContent();
        // Most volume first.
        expect(strpos($html, 'drain cleaning near me'))->toBeLessThan(strpos($html, 'drain cleaning cost'));
    });
});

describe('page audit page', function () {
    it('audits pages typed as paths and shows a blocked page as unknown', function () {
        Http::fake([
            'https://acme.com/services' => Http::response('<html><head><title>Drain Cleaning in Austin | Acme Plumbing Co</title></head><body><h1>Drains</h1><p>one two three</p></body></html>', 200, ['Content-Type' => 'text/html']),
            'https://acme.com/blocked' => Http::response('no', 403),
        ]);

        $this->actingAs($this->user)->post(route('seo.sites.page-audit.run', $this->site), ['urls' => "/services\nacme.com/blocked"])
            ->assertRedirect(route('seo.sites.page-audit', $this->site))
            ->assertSessionHas('warning', fn (string $m) => str_contains($m, 'Read 1 of 2 pages'));

        $this->actingAs($this->user)->get(route('seo.sites.page-audit', $this->site))
            ->assertOk()
            ->assertSee('Drain Cleaning in Austin | Acme Plumbing Co')
            ->assertSee('None found')
            ->assertSee('Blocked')
            ->assertSee('unknown, not empty');
        expect(PageAudit::count())->toBe(2);
    });

    it('refuses other sites and more than five pages without fetching', function () {
        Http::fake();

        $this->actingAs($this->user)->post(route('seo.sites.page-audit.run', $this->site), ['urls' => 'https://evil.com/'])->assertSessionHasErrors('urls');
        $this->actingAs($this->user)->post(route('seo.sites.page-audit.run', $this->site), ['urls' => '/1 /2 /3 /4 /5 /6'])->assertSessionHasErrors('urls');

        Http::assertNothingSent();
        expect(PageAudit::count())->toBe(0);
    });
});
