<?php

use App\Models\Site;
use App\Services\Companion\CompanionInstaller;
use App\Services\Companion\CompanionTarballBuilder;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Modules\Pressable\PressableClient;
use Modules\Pressable\PressableCommandRunner;
use Modules\Pressable\PressableCompanionInstaller;

/*
|--------------------------------------------------------------------------
| PressableCompanionInstaller::pushBootstrapSecret() — command-boundary
| coverage
|--------------------------------------------------------------------------
|
| Mirrors CompanionInstallerPushSecretTest.php (the SSH-transport twin) —
| this class's own internals are otherwise fully mocked wherever it's used
| (see InstallCompanionPressableTest.php's docblock). Regression coverage
| for the same real bug, found live 2026-09-03 on centerclient.example: the
| SQL upsert and the cache flush used to be chained with `&&` into one
| command, so a `wp cache flush` failure failed the whole secret push even
| though the SQL write had already succeeded — reported as "Pressable
| command failed (exit 1): Success: Query succeeded. Rows affected: 1",
| which misleadingly looks like the successful step failed.
*/

function pushBootstrapSecretHarness(MockInterface $runner): array
{
    $installer = new PressableCompanionInstaller(
        $runner,
        Mockery::mock(CompanionTarballBuilder::class),
        Mockery::mock(PressableClient::class),
    );

    $method = new ReflectionMethod(PressableCompanionInstaller::class, 'pushBootstrapSecret');
    $method->setAccessible(true);

    return [$installer, $method];
}

it('does not chain cache flush into the same command as the SQL upsert', function () {
    $runner = Mockery::mock(PressableCommandRunner::class);

    $runner->shouldReceive('runOrFail')
        ->withArgs(fn ($psId, string $cmd) => str_contains($cmd, 'config get table_prefix'))
        ->andReturn('wp_');

    $runner->shouldReceive('run')
        ->withArgs(fn ($psId, string $cmd) => str_contains($cmd, 'db query') && ! str_contains($cmd, 'cache flush'))
        ->andReturn(['ok' => true, 'exit' => 0, 'output' => 'Success: Query succeeded. Rows affected: 1']);

    $runner->shouldReceive('runOrFail')
        ->once()
        ->withArgs(fn ($psId, string $cmd) => str_contains($cmd, 'cache flush') && ! str_contains($cmd, 'db query'))
        ->andReturn('');

    [$installer, $method] = pushBootstrapSecretHarness($runner);

    expect($method->invoke($installer, '12345', str_repeat('ab', 32)))->toBeTrue();
});

it('clears a pending rotation secret in the same db query as the bootstrap secret write', function () {
    $runner = Mockery::mock(PressableCommandRunner::class);
    $writes = new ArrayObject;

    $runner->shouldReceive('runOrFail')
        ->withArgs(fn ($psId, string $cmd) => str_contains($cmd, 'config get table_prefix'))
        ->andReturn('wpx_');
    $runner->shouldReceive('run')
        ->withArgs(fn ($psId, string $cmd) => str_contains($cmd, 'db query'))
        ->andReturnUsing(function ($psId, string $cmd) use ($writes) {
            // Undo escapeshellarg()'s quoting to look at the SQL itself.
            $writes[] = str_replace("'\\''", "'", $cmd);

            return ['ok' => true, 'exit' => 0, 'output' => 'Success: Query succeeded. Rows affected: 1'];
        });
    $runner->shouldReceive('runOrFail')
        ->withArgs(fn ($psId, string $cmd) => str_contains($cmd, 'cache flush'))
        ->andReturn('');

    [$installer, $method] = pushBootstrapSecretHarness($runner);
    $secret = str_repeat('cd', 32);

    expect($method->invoke($installer, '12345', $secret))->toBeTrue()
        ->and($writes)->toHaveCount(1)
        ->and($writes[0])->toContain("VALUES ('clockwork_companion_secret', '{$secret}', 'no')")
        ->and($writes[0])->toContain("DELETE FROM `wpx_options` WHERE option_name = 'clockwork_companion_secret_pending'")
        ->and($writes[0])->toContain('START TRANSACTION;')
        ->and($writes[0])->toContain('COMMIT;');
});

it('does not fail the secret push when only the cache flush fails', function () {
    $runner = Mockery::mock(PressableCommandRunner::class);

    $runner->shouldReceive('runOrFail')
        ->withArgs(fn ($psId, string $cmd) => str_contains($cmd, 'config get table_prefix'))
        ->andReturn('wp_');

    $runner->shouldReceive('run')
        ->withArgs(fn ($psId, string $cmd) => str_contains($cmd, 'db query'))
        ->andReturn(['ok' => true, 'exit' => 0, 'output' => 'Success: Query succeeded. Rows affected: 1']);

    // The cache flush fails on its own — no active object cache, say —
    // and the failure must not propagate out of pushBootstrapSecret().
    $runner->shouldReceive('runOrFail')
        ->withArgs(fn ($psId, string $cmd) => str_contains($cmd, 'cache flush'))
        ->andThrow(new RuntimeException('Pressable command failed (exit 1): Error: cache flush failed.'));

    [$installer, $method] = pushBootstrapSecretHarness($runner);

    expect($method->invoke($installer, '12345', str_repeat('ab', 32)))->toBeTrue();
});

it('extracts Companion into wp-content/plugins/clockwork-companion, cleans up legacy mu-plugins, and activates on Pressable', function () {
    $runner = Mockery::mock(PressableCommandRunner::class);

    $runner->shouldReceive('runOrFail')
        ->once()
        ->withArgs(function ($psId, string $cmd): bool {
            return $psId === '12345'
                && str_contains($cmd, '/srv/htdocs/wp-content/plugins')
                && str_contains($cmd, 'clockwork-companion/clockwork-companion.php')
                && str_contains($cmd, 'rm -f \'/srv/htdocs/wp-content/mu-plugins\'/clockwork-companion.php')
                && str_contains($cmd, 'wp --skip-plugins --skip-themes plugin activate clockwork-companion');
        })
        ->andReturn('swapped');

    $installer = new PressableCompanionInstaller(
        $runner,
        Mockery::mock(CompanionTarballBuilder::class),
        Mockery::mock(PressableClient::class),
    );

    $method = new ReflectionMethod(PressableCompanionInstaller::class, 'extract');
    $method->setAccessible(true);

    $method->invoke($installer, '12345', '/srv/htdocs/wp-content/mu-plugins/.cw-stage-abc');
});

it('reports an unconfirmed (timed-out) secret write instead of failing or claiming success', function () {
    $runner = Mockery::mock(PressableCommandRunner::class);
    $runner->shouldReceive('runOrFail')
        ->withArgs(fn ($psId, string $cmd) => str_contains($cmd, 'config get table_prefix'))
        ->andReturn('wp_');
    $runner->shouldReceive('run')
        ->withArgs(fn ($psId, string $cmd) => str_contains($cmd, 'db query'))
        ->andReturn(['ok' => false, 'exit' => null, 'output' => 'Timed out after 120s waiting for the activity-log entry. The command may still complete.']);

    [$installer, $method] = pushBootstrapSecretHarness($runner);

    expect($method->invoke($installer, '12345', str_repeat('ab', 32)))->toBeFalse();
});

/**
 * Drives a full PressableCompanionInstaller::installOrUpdate() against a
 * scripted command runner and a faked site whose /health accepts only the
 * secrets in $accepted (a reference: tests add to it as the site "learns"
 * secrets). Returns [installer, captured bootstrap secret holder].
 *
 * @param  array{db_write?: array{ok: bool, exit: ?int, output: string}}  $script
 */
function pressableInstallHarness(ArrayObject $accepted, ArrayObject $captured, array $script = []): PressableCompanionInstaller
{
    $tarball = base64_encode('plugin-source');

    $tarballs = Mockery::mock(CompanionTarballBuilder::class);
    $tarballs->shouldReceive('acquire')->andReturn($tarball);

    $runner = Mockery::mock(PressableCommandRunner::class);
    $runner->shouldReceive('submit')->andReturnNull();
    $runner->shouldReceive('runOrFail')->andReturnUsing(function ($psId, string $cmd) {
        return match (true) {
            str_contains($cmd, 'config get table_prefix') => 'wp_',
            str_contains($cmd, 'plugin activate') => 'swapped',
            default => 'made',
        };
    });
    $runner->shouldReceive('run')->andReturnUsing(function ($psId, string $cmd) use ($tarball, $captured, $accepted, $script) {
        if (str_contains($cmd, 'sha256sum')) {
            return ['ok' => true, 'exit' => 0, 'output' => hash('sha256', $tarball).'  plugin.b64'];
        }
        if (str_contains($cmd, 'db query') && preg_match('/\b([0-9a-f]{64})\b/', $cmd, $m)) {
            $captured['bootstrap'] = $m[1];
            $result = $script['db_write'] ?? ['ok' => true, 'exit' => 0, 'output' => 'Success'];
            if ($result['ok'] || ($script['lands_anyway'] ?? false)) {
                $accepted[] = $m[1];
            }

            return $result;
        }

        return ['ok' => true, 'exit' => 0, 'output' => ''];
    });

    $client = Mockery::mock(PressableClient::class);
    $client->shouldReceive('purgeEdgeCache')->andReturnNull();

    return new PressableCompanionInstaller($runner, $tarballs, $client);
}

/** Fake the site: /health and /secret/rotate answer only for an accepted secret. */
function pressableFakeCompanionSite(string $domain, ArrayObject $accepted, ArrayObject $rotated, bool $healthWorks = true): void
{
    Http::fake(function ($request) use ($domain, $accepted, $rotated, $healthWorks) {
        $url = $request->url();
        if (! str_contains($url, $domain)) {
            return Http::response([], 404);
        }
        $ts = $request->header('X-Clockwork-Timestamp')[0] ?? '';
        $sig = $request->header('X-Clockwork-Signature')[0] ?? '';
        $path = (string) parse_url($url, PHP_URL_PATH);
        $signedWith = null;
        foreach ($accepted as $secret) {
            if (hash_equals(hash_hmac('sha256', $request->method()."\n".$path."\n".$ts."\n".$request->body(), $secret), $sig)) {
                $signedWith = $secret;
            }
        }
        if ($signedWith === null) {
            return Http::response(['code' => 'bad_signature'], 401);
        }
        if (str_ends_with($path, '/health')) {
            $rotated['health_secrets'][] = $signedWith;

            return $healthWorks ? Http::response(['ok' => true, 'version' => '1.50.0', 'capabilities' => []], 200) : Http::response('oops', 500);
        }
        if (str_ends_with($path, '/secret/rotate')) {
            $new = str_repeat('c', 64);
            $accepted[] = $new;
            $rotated['new'] = $new;

            return Http::response(['secret' => $new, 'pending' => true, 'rotated_at' => now()->toIso8601String()], 200);
        }

        return Http::response([], 404);
    });
}

it('rotates the logged bootstrap secret away and confirms the new one on the site', function () {
    $site = Site::factory()->pressable()->create(['domain' => 'press-install.example.com', 'is_wordpress' => true]);
    $accepted = new ArrayObject;
    $captured = new ArrayObject;
    $rotated = new ArrayObject(['health_secrets' => []]);
    pressableFakeCompanionSite('press-install.example.com', $accepted, $rotated);

    $result = pressableInstallHarness($accepted, $captured)->installOrUpdate($site);

    expect($result['result'])->toBe(CompanionInstaller::RESULT_INSTALLED)
        ->and($result['message'])->not->toContain('WARNING')
        ->and($site->fresh()->companion_secret)->toBe(str_repeat('c', 64))
        // The confirming call was signed with the rotated secret.
        ->and(end($rotated['health_secrets']))->toBe(str_repeat('c', 64));
});

it('keeps the bootstrap secret when its write timed out but the site picked it up', function () {
    config(['clockwork.pressable.secret_reconcile_attempts' => 2, 'clockwork.pressable.secret_reconcile_interval_seconds' => 0]);
    $site = Site::factory()->pressable()->create(['domain' => 'press-timeout.example.com', 'is_wordpress' => true]);
    $accepted = new ArrayObject;
    $captured = new ArrayObject;
    $rotated = new ArrayObject(['health_secrets' => []]);
    pressableFakeCompanionSite('press-timeout.example.com', $accepted, $rotated);

    $result = pressableInstallHarness($accepted, $captured, [
        'db_write' => ['ok' => false, 'exit' => null, 'output' => 'Timed out after 120s waiting for the activity-log entry.'],
        'lands_anyway' => true,
    ])->installOrUpdate($site);

    expect($result['result'])->toBe(CompanionInstaller::RESULT_INSTALLED)
        ->and($site->fresh()->companion_secret)->toBe(str_repeat('c', 64));
});

it('stores the bootstrap secret, and says so, when a timed-out write has not landed and nothing else works', function () {
    config(['clockwork.pressable.secret_reconcile_attempts' => 2, 'clockwork.pressable.secret_reconcile_interval_seconds' => 0]);
    $site = Site::factory()->pressable()->create(['domain' => 'press-lost.example.com', 'is_wordpress' => true]);
    $accepted = new ArrayObject;
    $captured = new ArrayObject;
    $rotated = new ArrayObject(['health_secrets' => []]);
    pressableFakeCompanionSite('press-lost.example.com', $accepted, $rotated);

    $result = pressableInstallHarness($accepted, $captured, [
        'db_write' => ['ok' => false, 'exit' => null, 'output' => 'Timed out after 120s waiting for the activity-log entry.'],
    ])->installOrUpdate($site);

    expect($result['result'])->toBe(CompanionInstaller::RESULT_FAILED)
        ->and($result['message'])->toContain('timed out')
        ->and($site->fresh()->companion_secret)->toBe($captured['bootstrap']);
});

it('warns and still tries to retire the bootstrap secret when /health fails after install', function () {
    $site = Site::factory()->pressable()->create(['domain' => 'press-unhealthy.example.com', 'is_wordpress' => true]);
    $accepted = new ArrayObject;
    $captured = new ArrayObject;
    $rotated = new ArrayObject(['health_secrets' => []]);
    pressableFakeCompanionSite('press-unhealthy.example.com', $accepted, $rotated, healthWorks: false);

    $result = pressableInstallHarness($accepted, $captured)->installOrUpdate($site);

    expect($result['result'])->toBe(CompanionInstaller::RESULT_FAILED)
        ->and($result['message'])->toContain('/health probe failed')
        ->and($result['message'])->toContain('WARNING')
        ->and($rotated['new'] ?? null)->toBe(str_repeat('c', 64))
        ->and($site->fresh()->companion_secret)->toBe(str_repeat('c', 64));
});
