<?php

use App\Models\Site;
use App\Models\User;
use App\Services\Updates\SystemUpdateService;
use App\Support\IssueCounter;
use App\Support\Settings;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\RendersAuthenticatedPages;

uses(RendersAuthenticatedPages::class);

/*
|--------------------------------------------------------------------------
| SystemUpdatesController — Settings → Updates
|--------------------------------------------------------------------------
|
| Tests for the WordPress-style operator-triggered update center:
| - Core updates check against upstream GitHub Releases API
| - Up to date vs Update available states
| - Pre-update safety recommendations (DB backup prompt)
| - Companion plugin fleet rollout breakdown
| - Operator-triggered Check Again and Apply Update actions
*/

beforeEach(function () {
    Cache::flush();
});

/**
 * The release the Updates page showed: applyUpdate() updates to exactly
 * this tag rather than to the branch head.
 */
function sysUpdateSeedRelease(string $tag = 'v9.9.9'): void
{
    Cache::put(SystemUpdateService::CACHE_KEY_RELEASE, [
        'version' => ltrim($tag, 'v'),
        'tag' => $tag,
        'has_update' => true,
        'name' => 'Version '.ltrim($tag, 'v'),
        'notes' => '',
        'published_at' => null,
        'html_url' => null,
    ], 600);
}

it('redirects unauthenticated requests to login', function () {
    sysUpdateSeedRelease();
    $this->get(route('settings.updates.index'))->assertRedirect(route('login'));
    $this->post(route('settings.updates.check'))->assertRedirect(route('login'));
    $this->post(route('settings.updates.apply'))->assertRedirect(route('login'));
});

it('renders the updates page when up to date', function () {
    Http::fake([
        '*' => Http::response([
            'tag_name' => 'v1.0.0',
            'name' => 'Version 1.0.0',
            'body' => 'Initial release.',
            'published_at' => now()->toIso8601String(),
            'html_url' => 'https://github.com/Clockwork-Web-Dev-LLC/clockwork-control/releases/tag/v1.0.0',
        ], 200),
    ]);

    $this->mockIssueCounterZero();

    $response = $this->actingAs(User::factory()->create())
        ->get(route('settings.updates.index'));

    $response->assertOk()
        ->assertSee('Clockwork Updates')
        ->assertSee('Check Again')
        ->assertSee('You have the latest version of Clockwork Control.')
        ->assertSee('Clockwork Control Core')
        ->assertSee('Clockwork Companion Plugin (Fleet)')
        ->assertSee('Module Directory Catalog');
});

it('renders update available banner and changelog when a newer version exists', function () {
    Http::fake([
        '*' => Http::response([
            'tag_name' => 'v2.0.0',
            'name' => 'Clockwork Control 2.0.0 Release',
            'body' => 'Exciting new features and fleet security enhancements.',
            'published_at' => now()->toIso8601String(),
            'html_url' => 'https://github.com/Clockwork-Web-Dev-LLC/clockwork-control/releases/tag/v2.0.0',
        ], 200),
    ]);

    $this->mockIssueCounterZero();

    $response = $this->actingAs(User::factory()->create())
        ->get(route('settings.updates.index'));

    $response->assertOk()
        ->assertSee('An updated version of Clockwork Control is available!')
        ->assertSee('v2.0.0')
        ->assertSee('Clockwork Control 2.0.0 Release')
        ->assertSee('Exciting new features and fleet security enhancements.')
        ->assertSee('Update to v2.0.0')
        ->assertSee('Before updating, please ensure you have downloaded a database backup.');
});

it('handles operator-triggered check again action', function () {
    Http::fake([
        '*' => Http::response([
            'tag_name' => 'v2.1.0',
            'name' => 'Clockwork Control 2.1.0',
            'body' => 'Speed and bug fixes.',
            'published_at' => now()->toIso8601String(),
            'html_url' => 'https://github.com/Clockwork-Web-Dev-LLC/clockwork-control/releases/tag/v2.1.0',
        ], 200),
    ]);

    $this->mockIssueCounterZero();

    $response = $this->actingAs(User::factory()->create())
        ->post(route('settings.updates.check'));

    $response->assertRedirect(route('settings.updates.index'))
        ->assertSessionHas('status_update_available');
});

it('handles operator-triggered check again when up to date', function () {
    Http::fake([
        '*' => Http::response([
            'tag_name' => 'v1.0.0',
            'name' => 'Clockwork Control 1.0.0',
            'body' => 'Current.',
            'published_at' => now()->toIso8601String(),
            'html_url' => 'https://github.com/Clockwork-Web-Dev-LLC/clockwork-control/releases/tag/v1.0.0',
        ], 200),
    ]);

    $this->mockIssueCounterZero();

    $response = $this->actingAs(User::factory()->create())
        ->post(route('settings.updates.check'));

    $response->assertRedirect(route('settings.updates.index'))
        ->assertSessionHas('status_update_ok');
});

it('handles operator-triggered apply update action safely', function () {
    sysUpdateSeedRelease();
    // Process::fake() is load-bearing here, not decoration: without it this
    // test would run a real `git pull` and `composer install` against
    // whatever checkout `./vendor/bin/pest` happens to run in.
    Process::fake();

    $this->mockIssueCounterZero();

    $response = $this->actingAs(User::factory()->create())
        ->post(route('settings.updates.apply'));

    $response->assertRedirect(route('settings.updates.index'));
    expect(session()->has('status_update_ok') || session()->has('status_update_error'))->toBeTrue();

    Process::assertRan(fn ($process) => is_array($process->command) && str($process->command[0] ?? '')->contains('git'));
    Process::assertRan(fn ($process) => is_array($process->command) && str($process->command[0] ?? '')->contains('composer'));
});

it('forbids operators from applying a system update', function () {
    Process::fake();

    $this->actingAs(User::factory()->operator()->create())
        ->post(route('settings.updates.apply'))
        ->assertForbidden();
});

it('forwards HOME/COMPOSER_HOME to the git and composer subprocesses regardless of the ambient environment', function () {
    sysUpdateSeedRelease();
    // Regression coverage: `php artisan serve` run without --no-reload
    // strips almost every env var (including HOME) from its worker
    // process to support hot-reload-on-.env-change, leaving Composer with
    // nowhere to write its cache/config and this step failing — purely as
    // an artifact of which dev server happens to be in front of PHP.
    Process::fake();

    $this->mockIssueCounterZero();

    $this->actingAs(User::factory()->create())
        ->post(route('settings.updates.apply'));

    Process::assertRan(function ($process) {
        if (! is_array($process->command) || ! str($process->command[0] ?? '')->contains('git')) {
            return false;
        }

        return ! empty($process->environment['HOME']) && ! empty($process->environment['COMPOSER_HOME']);
    });

    Process::assertRan(function ($process) {
        if (! is_array($process->command) || ! str($process->command[0] ?? '')->contains('composer')) {
            return false;
        }

        return ! empty($process->environment['HOME']) && ! empty($process->environment['COMPOSER_HOME']);
    });
});

it('falls back to a Clockwork-owned directory when HOME/COMPOSER_HOME are entirely unset', function () {
    sysUpdateSeedRelease();
    // Proves the actual bug scenario, not just that *some* ambient HOME
    // gets threaded through: with both unset (exactly what an unpatched
    // `php artisan serve` worker sees), the fallback must still produce a
    // real, writable, non-empty path rather than leaving Composer stranded.
    $originalHome = getenv('HOME');
    $originalComposerHome = getenv('COMPOSER_HOME');
    putenv('HOME');
    putenv('COMPOSER_HOME');

    try {
        Process::fake();
        $this->mockIssueCounterZero();

        $this->actingAs(User::factory()->create())
            ->post(route('settings.updates.apply'));

        Process::assertRan(function ($process) {
            if (! is_array($process->command) || ! str($process->command[0] ?? '')->contains('composer')) {
                return false;
            }

            return ($process->environment['HOME'] ?? '') === storage_path('app/subprocess-home')
                && ($process->environment['COMPOSER_HOME'] ?? '') === storage_path('app/subprocess-home').'/composer';
        });

        expect(is_dir(storage_path('app/subprocess-home')))->toBeTrue();
    } finally {
        $originalHome === false ? putenv('HOME') : putenv("HOME={$originalHome}");
        $originalComposerHome === false ? putenv('COMPOSER_HOME') : putenv("COMPOSER_HOME={$originalComposerHome}");
    }
});

it('aborts the apply action without touching git or composer when the working copy is dirty', function () {
    sysUpdateSeedRelease();
    // Fake everything and forbid strays: a partial fake lets unmatched commands
    // run for real, so if the dirty check ever misfires this would otherwise
    // execute a real `composer install --no-dev` against the test checkout.
    Process::preventStrayProcesses();
    Process::fake([
        'git status --porcelain' => Process::result(' M app/Foo.php'),
        '*' => Process::result(''),
    ]);

    $this->mockIssueCounterZero();

    $response = $this->actingAs(User::factory()->create())
        ->post(route('settings.updates.apply'));

    $response->assertRedirect(route('settings.updates.index'))
        ->assertSessionHas('status_update_error');

    Process::assertNotRan(fn ($process) => is_array($process->command) && str($process->command[0] ?? '')->contains('composer'));
});

it('displays companion plugin fleet breakdown properly', function () {
    Http::fake();
    $this->mockIssueCounterZero();

    $bundledVer = ltrim((string) config('clockwork.companion.version', '1.33.0'), 'v');

    Site::factory()->create([
        'companion_installed' => true,
        'companion_version' => $bundledVer,
    ]);

    Site::factory()->create([
        'companion_installed' => true,
        'companion_version' => '1.28.0',
    ]);

    $response = $this->actingAs(User::factory()->create())
        ->get(route('settings.updates.index'));

    $response->assertOk()
        ->assertSee('Clockwork Companion Plugin (Fleet)')
        ->assertSee('v'.$bundledVer)
        ->assertSee('Older Version Pending');
});

it('tracks Renegade sites against the Renegade version, not Companion', function () {
    Http::fake();
    $this->mockIssueCounterZero();

    config(['clockwork.companion.version' => '1.41.0', 'clockwork.renegade.version' => '1.1.0']);

    Site::factory()->create(['companion_installed' => true, 'companion_version' => '1.41.0', 'companion_variant' => 'companion']);
    Site::factory()->create(['companion_installed' => true, 'companion_version' => '1.1.0', 'companion_variant' => 'renegade']);
    Site::factory()->create(['companion_installed' => true, 'companion_version' => '1.0.4', 'companion_variant' => 'renegade']);

    $status = app(SystemUpdateService::class)->getCompanionFleetStatus();

    expect($status['installed_sites'])->toBe(1)
        ->and($status['needs_update'])->toBe(0)
        ->and($status['renegade']['installed_sites'])->toBe(2)
        ->and($status['renegade']['up_to_date'])->toBe(1)
        ->and($status['renegade']['needs_update'])->toBe(1);

    $this->actingAs(User::factory()->create())
        ->get(route('settings.updates.index'))
        ->assertOk()
        ->assertSee('Clockwork Renegade Plugin (Fleet)')
        ->assertSee('Bundled Renegade')
        ->assertSee('v1.1.0');
});

it('enriches subprocess PATH with Homebrew, Herd, Composer, and Node paths', function () {
    $env = app(SystemUpdateService::class)->subprocessEnv();

    expect($env)->toHaveKeys(['HOME', 'COMPOSER_HOME', 'PATH'])
        ->and($env['PATH'])->toContain('/opt/homebrew/bin')
        ->and($env['PATH'])->toContain('/opt/homebrew/sbin')
        ->and($env['PATH'])->toContain('/usr/local/bin')
        ->and($env['PATH'])->toContain('/usr/local/sbin')
        ->and($env['PATH'])->toContain('.config/herd/bin')
        ->and($env['PATH'])->toContain('.composer/vendor/bin')
        ->and($env['PATH'])->toContain('.nvm/current/bin')
        ->and($env['PATH'])->toContain('.volta/bin')
        ->and($env['PATH'])->toContain('.asdf/shims')
        ->and($env['PATH'])->toContain('.bun/bin');
});

it('skips composer install when composer.json and composer.lock have not changed', function () {
    sysUpdateSeedRelease();
    $revParseCount = 0;
    Process::fake(function ($process) use (&$revParseCount) {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        if (str_contains($cmd, 'git rev-parse HEAD')) {
            $revParseCount++;

            return Process::result($revParseCount === 1 ? 'commit_aaa' : 'commit_bbb');
        }

        if (str_contains($cmd, 'git diff')) {
            return Process::result('');
        }

        return Process::result('');
    });

    $this->mockIssueCounterZero();

    $response = $this->actingAs(User::factory()->create())
        ->post(route('settings.updates.apply'));

    $response->assertRedirect(route('settings.updates.index'));

    Process::assertRan(fn ($p) => is_array($p->command) && str($p->command[0] ?? '')->contains('git') && ($p->command[1] ?? '') === 'merge');
    Process::assertNotRan(fn ($p) => is_array($p->command) && str($p->command[0] ?? '')->contains('composer'));

    $service = app(SystemUpdateService::class);
    $lastResult = $service->getLastApplyResult();
    expect($lastResult)->not->toBeNull()
        ->and($lastResult['success'])->toBeTrue();

    $composerStep = collect($lastResult['steps'])->firstWhere('step', 'Installing updated dependencies (composer install --no-dev)');
    expect($composerStep)->not->toBeNull()
        ->and($composerStep['output'])->toContain('No dependency changes in this update; skipping composer install.');
});

it('runs composer install when composer.lock changes in git pull', function () {
    sysUpdateSeedRelease();
    $revParseCount = 0;
    Process::fake(function ($process) use (&$revParseCount) {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        if (str_contains($cmd, 'git rev-parse HEAD')) {
            $revParseCount++;

            return Process::result($revParseCount === 1 ? 'commit_aaa' : 'commit_bbb');
        }

        if (str_contains($cmd, 'git diff')) {
            return Process::result("composer.lock\n");
        }

        if (str_contains($cmd, 'composer')) {
            return Process::result('Installing dependencies from lock file');
        }

        return Process::result('');
    });

    $this->mockIssueCounterZero();

    $this->actingAs(User::factory()->create())
        ->post(route('settings.updates.apply'));

    Process::assertRan(fn ($p) => is_array($p->command) && str($p->command[0] ?? '')->contains('composer'));

    $lastResult = app(SystemUpdateService::class)->getLastApplyResult();
    expect($lastResult['success'])->toBeTrue();
});

it('automatically rolls back git working copy when composer install fails', function () {
    sysUpdateSeedRelease();
    $revParseCount = 0;
    Process::fake(function ($process) use (&$revParseCount) {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        if (str_contains($cmd, 'git rev-parse HEAD')) {
            $revParseCount++;

            return Process::result($revParseCount === 1 ? 'commit_before_pull' : 'commit_after_pull');
        }

        if (str_contains($cmd, 'git diff')) {
            return Process::result("composer.lock\n");
        }

        if (str_contains($cmd, 'composer')) {
            return Process::result(output: '', errorOutput: 'composer: command not found', exitCode: 127);
        }

        if (str_contains($cmd, 'git reset --hard')) {
            return Process::result('HEAD is now at commit_before_pull');
        }

        return Process::result('');
    });

    $this->mockIssueCounterZero();

    $response = $this->actingAs(User::factory()->create())
        ->post(route('settings.updates.apply'));

    $response->assertRedirect(route('settings.updates.index'))
        ->assertSessionHas('status_update_error');

    Process::assertRan(function ($p) {
        $cmd = is_array($p->command) ? implode(' ', $p->command) : (string) $p->command;

        return str_contains($cmd, 'git reset --hard commit_before_pull');
    });

    $lastResult = app(SystemUpdateService::class)->getLastApplyResult();
    expect($lastResult)->not->toBeNull()
        ->and($lastResult['success'])->toBeFalse()
        ->and($lastResult['error'])->toContain('Composer install failed')
        ->and($lastResult['error'])->toContain('Codebase was automatically rolled back to commit_before_pull');
});

it('automatically rolls back git working copy when migrations fail', function () {
    sysUpdateSeedRelease();
    $revParseCount = 0;
    Process::fake(function ($process) use (&$revParseCount) {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        if (str_contains($cmd, 'git rev-parse HEAD')) {
            $revParseCount++;

            return Process::result($revParseCount === 1 ? 'commit_before_pull' : 'commit_after_pull');
        }

        if (str_contains($cmd, 'git diff')) {
            return Process::result('');
        }

        if (str_contains($cmd, 'git reset --hard')) {
            return Process::result('HEAD is now at commit_before_pull');
        }

        return Process::result('');
    });

    Artisan::shouldReceive('call')
        ->with('migrate', ['--force' => true])
        ->once()
        ->andReturn(1);

    Artisan::shouldReceive('output')
        ->andReturn('SQLSTATE[42S01]: Base table or view already exists');

    Artisan::shouldReceive('call')
        ->with('optimize:clear')
        ->andReturn(0);

    $this->mockIssueCounterZero();

    $response = $this->actingAs(User::factory()->create())
        ->post(route('settings.updates.apply'));

    $response->assertRedirect(route('settings.updates.index'))
        ->assertSessionHas('status_update_error');

    Process::assertRan(function ($p) {
        $cmd = is_array($p->command) ? implode(' ', $p->command) : (string) $p->command;

        return str_contains($cmd, 'git reset --hard commit_before_pull');
    });

    $lastResult = app(SystemUpdateService::class)->getLastApplyResult();
    expect($lastResult)->not->toBeNull()
        ->and($lastResult['success'])->toBeFalse()
        ->and($lastResult['error'])->toContain('Migration failed')
        ->and($lastResult['error'])->toContain('Codebase was automatically rolled back to commit_before_pull');
});

it('displays the last update execution log panel on the updates page', function () {
    Http::fake();
    $this->mockIssueCounterZero();

    $settings = app(Settings::class);
    $settings->put(SystemUpdateService::SETTING_LAST_APPLY_RESULT, [
        'success' => false,
        'applied_at' => '2026-09-09T14:30:00+00:00',
        'version' => '1.5.5',
        'from_commit' => 'a1b2c3d',
        'to_commit' => 'e4f5g6h',
        'error' => 'Composer install failed: command not found. Codebase was automatically rolled back to a1b2c3d.',
        'steps' => [
            [
                'step' => 'Pulling latest updates from git (origin/main)',
                'success' => true,
                'output' => 'Fast-forward',
            ],
            [
                'step' => 'Installing updated dependencies (composer install --no-dev)',
                'success' => false,
                'output' => 'composer: command not found. Codebase was automatically rolled back to a1b2c3d.',
            ],
        ],
    ]);

    $response = $this->actingAs(User::factory()->create())
        ->get(route('settings.updates.index'));

    $response->assertOk()
        ->assertSee('Last Update Execution Log')
        ->assertSee('failed')
        ->assertSee('Composer install failed: command not found')
        ->assertSee('Codebase was automatically rolled back to a1b2c3d')
        ->assertSee('Pulling latest updates from git (origin/main)');
});

it('renders authenticated pages without 500 error even if IssueCounter throws an exception', function () {
    Http::fake();

    $this->partialMock(IssueCounter::class, function ($mock) {
        $mock->shouldReceive('total')->andThrow(new QueryException(
            'mysql',
            'select * from sites',
            [],
            new Exception("SQLSTATE[42S22]: Column not found: 1054 Unknown column 'sites.uptime_maintenance_since' in 'where clause'")
        ));
    });

    $response = $this->actingAs(User::factory()->create())
        ->get(route('settings.updates.index'));

    $response->assertOk()
        ->assertSee('Clockwork Updates');
});

it('brackets update execution in maintenance mode (down and up)', function () {
    sysUpdateSeedRelease();
    Artisan::spy();

    Process::fake(function ($process) {
        return Process::result('');
    });

    $this->mockIssueCounterZero();

    $this->actingAs(User::factory()->create())
        ->post(route('settings.updates.apply'));

    Artisan::shouldHaveReceived('call')
        ->with('down', ['--retry' => 15, '--refresh' => 15])
        ->once();

    Artisan::shouldHaveReceived('call')
        ->with('up')
        ->once();
});

it('runs npm install when package.json changes in git pull', function () {
    sysUpdateSeedRelease();
    $revParseCount = 0;
    Process::fake(function ($process) use (&$revParseCount) {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        if (str_contains($cmd, 'git rev-parse HEAD')) {
            $revParseCount++;

            return Process::result($revParseCount === 1 ? 'commit_before' : 'commit_after');
        }

        if (str_contains($cmd, 'npm --version')) {
            return Process::result("10.8.2\n");
        }

        if (str_contains($cmd, 'git diff') && str_contains($cmd, 'resources/css')) {
            return Process::result("resources/css/app.css\n");
        }

        if (str_contains($cmd, 'git diff') && str_contains($cmd, 'package.json')) {
            return Process::result("package.json\n");
        }

        if (str_contains($cmd, 'npm install')) {
            return Process::result('added 5 packages');
        }

        if (str_contains($cmd, 'npm run build')) {
            return Process::result('vite build complete');
        }

        return Process::result('');
    });

    $this->mockIssueCounterZero();

    $this->actingAs(User::factory()->create())
        ->post(route('settings.updates.apply'));

    Process::assertRan(fn ($p) => is_array($p->command) && str($p->command[0] ?? '')->contains('npm') && ($p->command[1] ?? '') === 'install');
    Process::assertRan(fn ($p) => is_array($p->command) && str($p->command[0] ?? '')->contains('npm') && ($p->command[1] ?? '') === 'run' && ($p->command[2] ?? '') === 'build');

    $lastResult = app(SystemUpdateService::class)->getLastApplyResult();
    expect($lastResult['success'])->toBeTrue();
});

it('automatically rolls back git working copy when npm build fails', function () {
    sysUpdateSeedRelease();
    $revParseCount = 0;
    Process::fake(function ($process) use (&$revParseCount) {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        if (str_contains($cmd, 'git rev-parse HEAD')) {
            $revParseCount++;

            return Process::result($revParseCount === 1 ? 'commit_before_pull' : 'commit_after_pull');
        }

        if (str_contains($cmd, 'npm --version')) {
            return Process::result("10.8.2\n");
        }

        if (str_contains($cmd, 'git diff') && str_contains($cmd, 'resources/css')) {
            return Process::result("resources/css/app.css\n");
        }

        if (str_contains($cmd, 'git diff') && str_contains($cmd, 'package.json')) {
            return Process::result('');
        }

        if (str_contains($cmd, 'npm run build')) {
            return Process::result(output: '', errorOutput: 'vite: syntax error', exitCode: 1);
        }

        if (str_contains($cmd, 'git reset --hard')) {
            return Process::result('HEAD is now at commit_before_pull');
        }

        return Process::result('');
    });

    $this->mockIssueCounterZero();

    $response = $this->actingAs(User::factory()->create())
        ->post(route('settings.updates.apply'));

    $response->assertRedirect(route('settings.updates.index'))
        ->assertSessionHas('status_update_error');

    Process::assertRan(function ($p) {
        $cmd = is_array($p->command) ? implode(' ', $p->command) : (string) $p->command;

        return str_contains($cmd, 'git reset --hard commit_before_pull');
    });

    $lastResult = app(SystemUpdateService::class)->getLastApplyResult();
    expect($lastResult)->not->toBeNull()
        ->and($lastResult['success'])->toBeFalse()
        ->and($lastResult['error'])->toContain('Frontend asset build failed')
        ->and($lastResult['error'])->toContain('Codebase was automatically rolled back to commit_before_pull');
});

it('records notice step when npm is not installed in the environment', function () {
    sysUpdateSeedRelease();
    Process::fake(function ($process) {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        if (str_contains($cmd, 'npm --version')) {
            return Process::result(output: '', errorOutput: 'npm: command not found', exitCode: 127);
        }

        return Process::result('');
    });

    $this->mockIssueCounterZero();

    $this->actingAs(User::factory()->create())
        ->post(route('settings.updates.apply'));

    $lastResult = app(SystemUpdateService::class)->getLastApplyResult();
    expect($lastResult)->not->toBeNull()
        ->and($lastResult['success'])->toBeTrue();

    $buildStep = collect($lastResult['steps'])->firstWhere('step', 'Building frontend production assets (npm run build)');
    expect($buildStep)->not->toBeNull()
        ->and($buildStep['output'])->toContain('Node.js / npm not detected in environment; skipped asset build.');
});

it('updates to the release tag the page showed, not the branch head', function () {
    sysUpdateSeedRelease('v9.9.9');
    Process::fake();

    app(SystemUpdateService::class)->applyUpdate();

    Process::assertRan(fn ($p) => is_array($p->command) && $p->command === ['git', 'fetch', '--no-tags', 'origin', 'refs/tags/v9.9.9:refs/tags/v9.9.9']);
    Process::assertRan(fn ($p) => is_array($p->command) && $p->command === ['git', 'merge', '--ff-only', 'refs/tags/v9.9.9']);
    Process::assertNotRan(fn ($p) => is_array($p->command) && ($p->command[1] ?? '') === 'pull');
});

it('refuses to update when no release is known, without touching git', function () {
    Process::fake();

    $result = app(SystemUpdateService::class)->applyUpdate();

    expect($result['success'])->toBeFalse()->and($result['error'])->toContain('Check again');
    Process::assertNotRan(fn ($p) => is_array($p->command) && in_array($p->command[1] ?? '', ['fetch', 'merge', 'pull'], true));
});

it('refuses a second update while one is running', function () {
    sysUpdateSeedRelease();
    Process::fake();
    $held = Cache::lock('clockwork.system_updates.apply', 60);
    $held->get();

    try {
        $result = app(SystemUpdateService::class)->applyUpdate();
    } finally {
        $held->release();
    }

    expect($result['success'])->toBeFalse()->and($result['error'])->toContain('already running');
    Process::assertNothingRan();
});

it('rolls back migrations this run applied before resetting the code, and reinstalls dependencies', function () {
    sysUpdateSeedRelease();
    $order = [];
    $revParseCount = 0;
    Process::fake(function ($process) use (&$revParseCount, &$order) {
        $cmd = implode(' ', (array) $process->command);
        if (str_contains($cmd, 'git rev-parse HEAD')) {
            return Process::result(++$revParseCount === 1 ? 'commit_before' : 'commit_after');
        }
        if (str_contains($cmd, 'git diff')) {
            return Process::result("composer.lock\n");
        }
        if (str_contains($cmd, 'git reset --hard') || str_contains($cmd, 'composer install')) {
            $order[] = $cmd;
        }

        return Process::result('');
    });

    Artisan::shouldReceive('call')->with('down', Mockery::any())->andReturn(0);
    Artisan::shouldReceive('call')->with('up')->andReturn(0);
    Artisan::shouldReceive('call')->with('optimize:clear')->andReturn(0);
    Artisan::shouldReceive('call')->with('migrate', ['--force' => true])->once()->andReturnUsing(function () {
        DB::table('migrations')->insert(['migration' => '2099_01_01_000000_half_applied', 'batch' => 999]);

        return 1;
    });
    Artisan::shouldReceive('call')->with('migrate:rollback', ['--step' => 1, '--force' => true])->once()->andReturnUsing(function () use (&$order) {
        $order[] = 'migrate:rollback';

        return 0;
    });
    Artisan::shouldReceive('output')->andReturn('boom');

    $result = app(SystemUpdateService::class)->applyUpdate();

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toContain('Rolled back migrations: 2099_01_01_000000_half_applied')
        ->and($result['error'])->toContain('rolled back to commit_before')
        ->and($result['error'])->toContain('Dependencies reinstalled');
    // composer install (update) -> migrate fails -> migrate:rollback -> git reset -> composer install (old)
    expect(array_slice($order, 1))->toBe(['migrate:rollback', 'git reset --hard commit_before', 'composer install --no-dev --optimize-autoloader']);
});

it('leaves the code at the new version when the migrations cannot be rolled back', function () {
    sysUpdateSeedRelease();
    $revParseCount = 0;
    Process::fake(function ($process) use (&$revParseCount) {
        $cmd = implode(' ', (array) $process->command);
        if (str_contains($cmd, 'git rev-parse HEAD')) {
            return Process::result(++$revParseCount === 1 ? 'commit_before' : 'commit_after');
        }

        return Process::result('');
    });

    Artisan::shouldReceive('call')->with('down', Mockery::any())->andReturn(0);
    Artisan::shouldReceive('call')->with('up')->andReturn(0);
    Artisan::shouldReceive('call')->with('migrate', ['--force' => true])->andReturnUsing(function () {
        DB::table('migrations')->insert(['migration' => '2099_01_01_000000_half_applied', 'batch' => 999]);

        return 1;
    });
    Artisan::shouldReceive('call')->with('migrate:rollback', Mockery::any())->andReturn(1);
    Artisan::shouldReceive('output')->andReturn('boom');

    $result = app(SystemUpdateService::class)->applyUpdate();

    expect($result['error'])->toContain('could not be rolled back')->toContain('left at the new version');
    Process::assertNotRan(fn ($p) => str_contains(implode(' ', (array) $p->command), 'git reset'));
});
