<?php

use App\Models\Server;
use App\Models\Site;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Modules\Core\InstalledModule;
use Modules\Core\ModuleStateResolver;
use Tests\Concerns\RendersAuthenticatedPages;

uses(RendersAuthenticatedPages::class);

beforeEach(function () {
    $this->mockIssueCounterZero();

    $this->server = Server::factory()->create(['is_ignored' => false]);
    $this->stagingServer = Server::factory()->create(['is_ignored' => false]);
    $this->stagingServer->tags()->attach(Tag::create(['name' => 'Staging', 'slug' => 'staging']));
});

describe('GET /seo', function () {
    it('redirects to login when unauthenticated', function () {
        $this->get(route('seo.index'))->assertRedirect(route('login'));
    });

    it('lands on the Clients page, so old links and bookmarks keep working', function () {
        $this->actingAs(User::factory()->create())
            ->get('/seo')
            ->assertRedirect(route('seo.clients.index'));
    });

    it('has Clients and Settings tabs and no Overview tab', function () {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('seo.clients.index'))
            ->assertOk()
            ->assertSeeInOrder(['aria-label="SEO sections"', 'Clients', 'Settings'], false)
            ->assertDontSee('Overview');
    });
});

it('adds an SEO link to the gear menu', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('settings.diagnostics.index'))
        ->assertOk()
        ->assertSee(route('seo.clients.index'), false);
});

it('drops the nav link when the module is disabled', function () {
    InstalledModule::updateOrCreate(
        ['module_id' => 'seo'],
        ['name' => 'SEO', 'enabled' => false, 'source' => 'bundled', 'status' => 'active']
    );
    app(ModuleStateResolver::class)->flush();

    $this->actingAs(User::factory()->create())
        ->get(route('settings.diagnostics.index'))
        ->assertOk()
        ->assertDontSee(route('seo.clients.index'), false);
});

it('renders the profile page without calling Google', function () {
    Http::preventStrayRequests();
    $site = Site::factory()->create(['server_id' => $this->server->id]);

    $this->actingAs(User::factory()->create())->get(route('seo.sites.profile', $site))->assertOk();
});
