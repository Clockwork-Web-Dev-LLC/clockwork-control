<?php

use App\Models\User;
use App\Services\Updates\SystemUpdateService;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\RendersAuthenticatedPages;

uses(RendersAuthenticatedPages::class);

/*
| The Updates page and clockwork:self-update install exactly the release
| they showed the operator, not whatever the update service would fall back
| to when the update starts.
*/

it('posts the version the Updates page displayed', function () {
    $this->mockIssueCounterZero();
    Cache::put(SystemUpdateService::CACHE_KEY_RELEASE, [
        'version' => '9.9.9', 'tag' => 'v9.9.9', 'has_update' => true,
        'name' => null, 'notes' => '', 'published_at' => null, 'html_url' => null,
    ], 600);

    $this->actingAs(User::factory()->create())
        ->get(route('settings.updates.index'))
        ->assertOk()
        ->assertSee('<input type="hidden" name="version" value="9.9.9">', false);
});

it('installs the version posted by the Updates page', function () {
    $this->mock(SystemUpdateService::class, function ($mock) {
        $mock->shouldReceive('applyUpdate')->once()->with('9.9.9')->andReturn(['success' => true, 'steps' => []]);
    });

    $this->actingAs(User::factory()->create())
        ->post(route('settings.updates.apply'), ['version' => '9.9.9'])
        ->assertRedirect(route('settings.updates.index'))
        ->assertSessionHas('status_update_ok');
});

it('rejects a posted version that is not a release version', function () {
    $this->mock(SystemUpdateService::class, function ($mock) {
        $mock->shouldNotReceive('applyUpdate');
    });

    $this->actingAs(User::factory()->create())
        ->post(route('settings.updates.apply'), ['version' => 'main; rm -rf /'])
        ->assertSessionHasErrors('version');
});

it('self-update installs the release the last check found', function () {
    $this->mock(SystemUpdateService::class, function ($mock) {
        $mock->shouldReceive('getGitInfo')->andReturn(['is_git' => true, 'is_clean' => true]);
        $mock->shouldReceive('checkForUpdates')->with(false)->andReturn(['has_update' => true, 'latest_version' => '9.9.9']);
        $mock->shouldReceive('applyUpdate')->once()->with('9.9.9')->andReturn(['success' => true, 'steps' => []]);
    });

    $this->artisan('clockwork:self-update --force')->assertSuccessful();
});

it('self-update installs the version given with --target', function () {
    $this->mock(SystemUpdateService::class, function ($mock) {
        $mock->shouldReceive('getGitInfo')->andReturn(['is_git' => true, 'is_clean' => true]);
        $mock->shouldNotReceive('checkForUpdates');
        $mock->shouldReceive('applyUpdate')->once()->with('1.2.3')->andReturn(['success' => true, 'steps' => []]);
    });

    $this->artisan('clockwork:self-update --force --target=1.2.3')->assertSuccessful();
});

it('self-update refuses when no release is known on a git install', function () {
    $this->mock(SystemUpdateService::class, function ($mock) {
        $mock->shouldReceive('getGitInfo')->andReturn(['is_git' => true, 'is_clean' => true]);
        $mock->shouldReceive('checkForUpdates')->andReturn(['has_update' => false, 'latest_version' => '1.0.0']);
        $mock->shouldNotReceive('applyUpdate');
    });

    $this->artisan('clockwork:self-update --force')->assertFailed();
});
