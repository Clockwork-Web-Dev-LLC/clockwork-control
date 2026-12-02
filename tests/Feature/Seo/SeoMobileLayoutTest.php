<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Modules\Seo\Models\SiteProfile;

/**
 * Small-screen rules for the SEO pages: a table scrolls sideways inside its
 * own card, never the page, and the client tab groups wrap.
 */
it('keeps every SEO table inside a horizontal scroller', function () {
    $views = glob(base_path('modules/Seo/resources/views/{,*/}*.blade.php'), GLOB_BRACE);
    expect($views)->not->toBeEmpty();

    foreach ($views as $path) {
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        foreach ($lines as $number => $line) {
            if (! str_contains($line, '<table')) {
                continue;
            }
            // The nearest non-blank line above the table opens its scroller.
            $above = '';
            for ($i = $number - 1; $i >= 0 && trim($above) === ''; $i--) {
                $above = $lines[$i];
            }
            expect(str_contains($above, 'overflow-x-auto'))->toBeTrue(basename($path).':'.($number + 1).' has a table outside a scroller');
        }
    }
});

it('scrolls the clients table inside its card and wraps the client tab groups', function () {
    mockIssueCounterZero();
    Http::preventStrayRequests();
    $user = User::factory()->operator()->create();
    $site = Site::factory()->create(['domain' => 'acme.example']);
    SiteProfile::create(['site_id' => $site->id, 'is_enabled' => true]);

    $clients = $this->actingAs($user)->get(route('seo.clients.index'))->assertOk()->getContent();
    // "relative" keeps the header's screen-reader-only label from widening the page.
    expect($clients)->toMatch('/<div class="overflow-x-auto relative" data-table-scroll>\s*<table[^>]*data-clients-table/');

    $this->actingAs($user)->get(route('seo.sites.rankings', $site))->assertOk()
        ->assertSee('class="cw-tab-bar seo-tab-groups"', false);

    expect(file_get_contents(resource_path('css/app.css')))
        ->toContain('.cw-tab-bar.seo-tab-groups')
        ->toMatch('/\.cw-tab-bar\.seo-tab-groups \{\s*flex-wrap: wrap;/');
});
