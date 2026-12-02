<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\Seo\DataForSeo\BudgetGuard;
use Modules\Seo\DataForSeo\Feature;
use Modules\Seo\DataForSeo\PriceTag;
use Modules\Seo\Models\SiteProfile;

beforeEach(function () {
    mockIssueCounterZero();
    Http::preventStrayRequests();
    config(['clockwork.seo.dataforseo_login' => 'api-login', 'clockwork.seo.dataforseo_password' => 'api-password']);
    $this->admin = User::factory()->admin()->create();
    $this->site = Site::factory()->create(['domain' => 'acme.example']);
    SiteProfile::create(['site_id' => $this->site->id, 'is_enabled' => true, 'competitors' => ['rival.example']]);
});

function seoSpend(string $feature, float $usd, ?int $userId = null): void
{
    DB::table('seo_api_usage')->insert([
        'provider' => 'dataforseo', 'feature' => $feature, 'endpoint' => '/x', 'tasks' => 1,
        'cost_usd' => $usd, 'status' => 'ok', 'user_id' => $userId, 'created_at' => now(),
    ]);
}

/** Every priced button on a page: [label text, price text, title, data-priced]. */
function seoPricedButtons(string $html): array
{
    preg_match_all('/<button type="submit"[^>]*title="([^"]*)" data-priced="([^"]*)">(.*?)<span[^>]*data-price>·\s*(.*?)<\/span>/s', $html, $m, PREG_SET_ORDER);

    return array_map(fn (array $b) => [
        'label' => trim(strip_tags($b[3])), 'price' => html_entity_decode(trim($b[4])), 'title' => html_entity_decode($b[1]), 'feature' => $b[2],
    ], $m);
}

it('writes prices the same way everywhere', function (float $usd, string $kind, ?string $unit, string $expected) {
    expect(PriceTag::tag($usd, $kind, $unit))->toBe($expected);
})->with([
    [0.04, 'about', null, '≈ $0.04'],
    [0.012, 'about', null, '≈ $0.012'],
    [1.5, 'about', null, '≈ $1.50'],
    [0.6, 'up_to', null, 'up to $0.60'],
    [0.0026, 'about', 'a keyword a month', '≈ $0.0026 a keyword a month'],
    [0.0, 'about', null, 'Free'],
]);

it('says what is left of the caps on hover, and the personal allowance only to non-admins', function () {
    app(BudgetGuard::class)->save(['caps' => [Feature::RESEARCH => 5], 'total_cap' => 50, 'person_allowance' => 2]);
    $operator = User::factory()->operator()->create();
    seoSpend(Feature::RESEARCH, 1.25, $operator->id);
    seoSpend(Feature::BACKLINKS, 3);

    $forAdmin = app(PriceTag::class)->forUser($this->admin)->hint(Feature::RESEARCH, 0.012);
    expect($forAdmin)->toContain('$3.75 left of its $5.00 cap this month')
        ->toContain('All DataForSEO: $45.75 left of $50.00')
        ->not->toContain('allowance')->not->toContain('refused');

    $forOperator = app(PriceTag::class)->forUser($operator);
    expect($forOperator->hint(Feature::RESEARCH, 0.012))->toContain('Your allowance: $0.75 left of $2.00')
        ->and($forOperator->hint(Feature::RESEARCH, 1.0))->toContain('will be refused')
        ->and($forOperator->hint(null))->toContain('Spends nothing');
});

it('puts the price in the label of every paid button on the client pages', function (string $route, string $feature, array $expected) {
    seoSpend($feature, 1);
    $buttons = collect(seoPricedButtons($this->actingAs($this->admin)->get(route($route, $this->site))->assertOk()->getContent()));

    foreach ($expected as $label => $pricePattern) {
        $button = $buttons->firstWhere('label', $label);
        expect($button)->not->toBeNull("No priced button labelled \"{$label}\" on {$route}")
            ->and($button['price'])->toMatch($pricePattern)
            ->and($button['feature'])->toBe($feature)
            ->and($button['title'])->toContain(Feature::label($feature))->toContain('left of its');
    }
})->with([
    'rankings' => ['seo.sites.rankings', Feature::RANK_TRACKING, ['Track these keywords' => '/^≈ \$\d+\.\d{2,4} a keyword a month$/']],
    'ai visibility' => ['seo.sites.ai-visibility', Feature::AI_VISIBILITY, ['Track these prompts' => '/^≈ \$\d+\.\d{2,4} a prompt a month$/']],
    'research' => ['seo.sites.research', Feature::RESEARCH, ['Count' => '/^≈ \$\d+\.\d{2,4}$/', 'Buy list' => '/^≈ \$\d+\.\d{2,4}$/', 'Find competitors' => '/^≈ \$\d+\.\d{2,4}$/']],
    'backlinks' => ['seo.sites.backlinks', Feature::BACKLINKS, ['Pull the list' => '/^up to \$\d+\.\d{2,4}$/']],
    'site audit' => ['seo.sites.site-audit', Feature::SITE_AUDIT, ['Crawl now' => '/^up to \$\d+\.\d{2,4}$/']],
    'keyword ideas' => ['seo.sites.keywords', Feature::RESEARCH, ['Buy ideas' => '/^≈ \$\d+\.\d{2,4}$/']],
]);

it('marks the free actions as free, so nobody wonders', function (string $route, string $label) {
    $buttons = collect(seoPricedButtons($this->actingAs($this->admin)->get(route($route, $this->site))->assertOk()->getContent()));

    expect($buttons->firstWhere('label', $label))->toMatchArray(['price' => 'Free', 'feature' => 'free'])
        ->and($buttons->firstWhere('label', $label)['title'])->toContain('Spends nothing');
})->with([
    'keyword lookup' => ['seo.sites.keywords', 'Look up'],
    'page audit' => ['seo.sites.page-audit', 'Audit'],
]);

it('leaves no price written in brackets on a button', function (string $route) {
    $html = $this->actingAs($this->admin)->get(route($route, $this->site))->assertOk()->getContent();
    preg_match_all('/<button[^>]*>(.*?)<\/button>/s', $html, $m);

    foreach ($m[1] as $inner) {
        expect(strip_tags($inner))->not->toMatch('/\(\s*(about |up to )?\$\d/');
    }
})->with(['seo.sites.rankings', 'seo.sites.keywords', 'seo.sites.research', 'seo.sites.backlinks', 'seo.sites.site-audit', 'seo.sites.ai-visibility', 'seo.sites.keyword-map']);
