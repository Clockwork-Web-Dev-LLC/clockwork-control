<?php

use App\Models\Server;
use App\Models\Site;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Modules\Core\InstalledModule;
use Modules\Core\ModuleStateResolver;
use Modules\Seo\Models\SiteProfile;
use Tests\Concerns\RendersAuthenticatedPages;

uses(RendersAuthenticatedPages::class);

beforeEach(function () {
    $this->mockIssueCounterZero();

    $this->server = Server::factory()->create(['is_ignored' => false]);
    $this->stagingServer = Server::factory()->create(['is_ignored' => false]);
    $this->stagingServer->tags()->attach(Tag::create(['name' => 'Staging', 'slug' => 'staging']));
});

it('redirects to login when unauthenticated', function () {
    $this->get(route('monitoring.indexability'))->assertRedirect(route('login'));
});

it('lists blocking production sites ahead of indexable ones with fleet totals', function () {
    Site::factory()->create([
        'server_id' => $this->server->id,
        'domain' => 'aaa-healthy.example',
        'seo_indexable' => true,
        'seo_checked_at' => now(),
    ]);
    Site::factory()->create([
        'server_id' => $this->server->id,
        'domain' => 'zzz-blocked.example',
        'seo_indexable' => false,
        'seo_blocked_reason' => 'meta_noindex',
        'seo_checked_at' => now(),
    ]);
    Site::factory()->create([
        'server_id' => $this->server->id,
        'domain' => 'mmm-new.example',
        'seo_indexable' => true,
        'seo_checked_at' => null,
    ]);
    Site::factory()->create([
        'server_id' => $this->server->id,
        'domain' => 'bbb-off.example',
        'seo_monitoring_enabled' => false,
    ]);

    $response = $this->actingAs(User::factory()->create())->get(route('monitoring.indexability'));

    $response->assertOk();
    $response->assertSeeInOrder(['zzz-blocked.example', 'mmm-new.example', 'aaa-healthy.example', 'bbb-off.example']);
    $response->assertSee('Blocking Search Engines');
    $response->assertSee('Meta noindex');
    $response->assertSee('Not checked yet');
    expect($response->viewData('totals'))->toMatchArray([
        'sites' => 4,
        'indexable' => 1,
        'blocking' => 1,
        'unchecked' => 1,
        'disabled' => 1,
    ]);
});

it('leaves out inactive sites and sites on staging servers', function () {
    Site::factory()->create([
        'server_id' => $this->server->id,
        'domain' => 'retired.example',
        'is_inactive' => true,
    ]);
    Site::factory()->create([
        'server_id' => $this->stagingServer->id,
        'domain' => 'staging-clone.example',
        'seo_indexable' => false,
    ]);

    $this->actingAs(User::factory()->create())
        ->get(route('monitoring.indexability'))
        ->assertOk()
        ->assertDontSee('retired.example')
        ->assertDontSee('staging-clone.example');
});

it('is a tab on the Monitoring page', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('monitoring.index'))
        ->assertOk()
        ->assertSee(route('monitoring.indexability'), false)
        ->assertSee('Search indexability');
});

it('links SEO clients to their SEO pages without calling anything', function () {
    Http::preventStrayRequests();
    $client = Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'client.example']);
    $other = Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'other.example']);
    SiteProfile::query()->create(['site_id' => $client->id, 'is_enabled' => true]);

    $this->actingAs(User::factory()->create())
        ->get(route('monitoring.indexability'))
        ->assertOk()
        ->assertSee(route('seo.sites.show', $client), false)
        ->assertDontSee(route('seo.sites.show', $other), false);
});

it('still works, without the SEO column, when the SEO module is off', function () {
    InstalledModule::updateOrCreate(
        ['module_id' => 'seo'],
        ['name' => 'SEO', 'enabled' => false, 'source' => 'bundled', 'status' => 'active']
    );
    app(ModuleStateResolver::class)->flush();
    Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'plain.example']);

    $this->actingAs(User::factory()->create())
        ->get(route('monitoring.indexability'))
        ->assertOk()
        ->assertSee('plain.example');
});
