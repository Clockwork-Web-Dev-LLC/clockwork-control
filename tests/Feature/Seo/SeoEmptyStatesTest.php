<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Modules\Seo\Models\SiteProfile;

beforeEach(function () {
    mockIssueCounterZero();
    Http::preventStrayRequests();
    config(['clockwork.seo.dataforseo_login' => 'api-login', 'clockwork.seo.dataforseo_password' => 'api-password']);
    $this->admin = User::factory()->admin()->create();
    $this->site = Site::factory()->create(['domain' => 'acme.example']);
    $this->profile = SiteProfile::create(['site_id' => $this->site->id, 'is_enabled' => true]);
});

/** The empty state with this key: its text, and where its one action goes. */
function seoEmptyState(string $html, string $key): ?array
{
    $start = strpos($html, 'data-empty-state="'.$key.'"');
    if ($start === false) {
        return null;
    }
    // Up to the next empty state on the page, or a generous stretch of markup.
    $rest = substr($html, $start + 1, 4000);
    $next = strpos($rest, 'data-empty-state="');
    $m = [1 => $next === false ? $rest : substr($rest, 0, $next)];
    $m[1] = substr($m[1], (int) strpos($m[1], '>') + 1);

    preg_match('/<a href="([^"]*)"[^>]*data-empty-action>(.*?)<\/a>/s', $m[1], $link);
    preg_match('/<form method="POST" action="([^"]*)"[^>]*data-empty-action/s', $m[1], $form);
    preg_match('/<button type="submit"[^>]*>(.*?)<span/s', $m[1], $button);

    return [
        'text' => trim(preg_replace('/\s+/', ' ', strip_tags($m[1]))),
        'href' => isset($link[1]) ? html_entity_decode($link[1]) : null,
        'post' => isset($form[1]) ? html_entity_decode($form[1]) : null,
        'action' => html_entity_decode(trim(strip_tags($link[2] ?? $button[1] ?? '')), ENT_QUOTES),
        'actions' => substr_count($m[1], 'data-empty-action'),
    ];
}

it('gives every empty client page one clear next action that leads to a form on the page', function (string $route, string $key, string $action, string $anchor) {
    $html = $this->actingAs($this->admin)->get(route($route, $this->site))->assertOk()->getContent();
    $empty = seoEmptyState($html, $key);

    expect($empty)->not->toBeNull("No empty state \"{$key}\" on {$route}")
        ->and($empty['action'])->toBe($action)
        ->and($empty['actions'])->toBe(1)
        ->and($empty['href'])->toBe('#'.$anchor)
        // The anchor is a real form on the same page.
        ->and($html)->toMatch('/<form[^>]*id="'.$anchor.'"/');
})->with([
    'rankings' => ['seo.sites.rankings', 'rankings', 'Add tracked keywords', 'track-keywords'],
    'ai visibility' => ['seo.sites.ai-visibility', 'ai-visibility', 'Add prompts', 'track-prompts'],
    'keyword map' => ['seo.sites.keyword-map', 'keyword-map', 'Import a keyword map', 'import-map'],
    'keyword ideas' => ['seo.sites.keywords', 'keyword-ideas', 'Get keyword ideas', 'keyword-ideas'],
    'page audit' => ['seo.sites.page-audit', 'page-audit', 'Audit a page', 'audit-pages'],
]);

it('offers the first crawl as a priced button where the crawl would show', function () {
    $empty = seoEmptyState($this->actingAs($this->admin)->get(route('seo.sites.site-audit', $this->site))->assertOk()->getContent(), 'site-audit');

    expect($empty['action'])->toBe('Run the first crawl')
        ->and($empty['post'])->toBe(route('seo.sites.site-audit.run', $this->site))
        ->and($empty['text'])->toContain('has not been crawled yet')->toContain('up to $');
});

it('offers the paid first step on Research and Backlinks with its price, and never runs it by itself', function () {
    $research = $this->actingAs($this->admin)->get(route('seo.sites.research', $this->site))->assertOk()->getContent();
    $top = seoEmptyState($research, 'top-keywords');
    expect($top['action'])->toBe('Buy this client\'s list')
        ->and($top['post'])->toBe(route('seo.sites.research.buy', $this->site))
        ->and($top['text'])->toContain('≈ $');

    $backlinks = seoEmptyState($this->actingAs($this->admin)->get(route('seo.sites.backlinks', $this->site))->assertOk()->getContent(), 'referring-domains');
    expect($backlinks['action'])->toBe('Pull the list')
        ->and($backlinks['post'])->toBe(route('seo.sites.backlinks.buy', $this->site))
        ->and($backlinks['text'])->toContain('up to $');

    Http::assertNothingSent();
});

it('sends a client with no competitors to the competitors form, and one with competitors to the lists', function () {
    foreach (['seo.sites.research', 'seo.sites.research.gap'] as $route) {
        $empty = seoEmptyState($this->actingAs($this->admin)->get(route($route, $this->site))->assertOk()->getContent(), 'keyword-gap-competitors');
        expect($empty['href'])->toBe(route('seo.sites.rankings', $this->site).'#competitors');
    }
    $this->actingAs($this->admin)->get(route('seo.sites.rankings', $this->site))->assertSee('id="competitors"', false);
    expect(seoEmptyState($this->actingAs($this->admin)->get(route('seo.sites.backlinks', $this->site))->getContent(), 'backlink-gap-competitors')['href'])
        ->toBe(route('seo.sites.rankings', $this->site).'#competitors');

    $this->profile->forceFill(['competitors' => ['rival.example']])->save();
    $html = $this->actingAs($this->admin)->get(route('seo.sites.research', $this->site))->assertOk()->getContent();
    expect(seoEmptyState($html, 'keyword-gap-competitors'))->toBeNull()
        ->and(seoEmptyState($html, 'keyword-gap-lists')['href'])->toBe('#research-domains')
        ->and($html)->toContain('id="research-domains"');
});

it('keeps the empty action usable but disabled when DataForSEO is not set up', function () {
    config(['clockwork.seo.dataforseo_login' => null, 'clockwork.seo.dataforseo_password' => null]);

    $html = $this->actingAs($this->admin)->get(route('seo.sites.site-audit', $this->site))->assertOk()->getContent();
    $block = substr($html, strpos($html, 'data-empty-state="site-audit"'), 2500);

    expect($block)->toMatch('/<button type="submit"[^>]*disabled/')
        ->and($html)->toContain('data-needs-dataforseo');
});
