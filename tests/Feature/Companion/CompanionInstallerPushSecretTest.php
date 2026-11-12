<?php

use App\Models\Server;
use App\Models\Site;
use App\Services\Companion\CompanionInstaller;
use App\Services\Companion\CompanionTarballBuilder;
use App\Services\Ssh\SshClient;
use Illuminate\Support\Facades\Cache;
use Mockery\MockInterface;

/*
|--------------------------------------------------------------------------
| CompanionInstaller::pushSecret() — SSH command-boundary coverage
|--------------------------------------------------------------------------
|
| Every other Companion-install test mocks CompanionInstaller wholesale
| (see InstallCompanionTest.php's docblock) — this is the one place its
| actual wp-cli command construction is exercised, via reflection since
| pushSecret() is private. Regression coverage for a real bug found live
| 2026-09-03: the SQL upsert and the cache flush used to be chained with
| `&&` into one command, so a `wp cache flush` failure (seen on a site
| with no active object cache) failed the whole secret push even though
| the SQL write had already succeeded — and its own error was invisible,
| swallowed into /dev/null behind the db query's unrelated success text.
*/

function pushSecretHarness(MockInterface $ssh): array
{
    $server = Server::factory()->create(['ssh_password' => 'sudo-pw']);
    $site = Site::factory()->for($server, 'server')->create([
        'site_user' => 'siteuser',
        'table_prefix' => 'wp_',
    ]);

    $installer = new CompanionInstaller($ssh, Mockery::mock(CompanionTarballBuilder::class));

    $method = new ReflectionMethod(CompanionInstaller::class, 'pushSecret');
    $method->setAccessible(true);

    return [$installer, $method, $site];
}

function sentinelOutput(string $output, int $exit): string
{
    return $output."\n__CLOCKWORK_COMPANION_EXIT__:{$exit}";
}

it('does not chain cache flush into the same command as the SQL upsert', function () {
    $ssh = Mockery::mock(SshClient::class);

    $ssh->shouldReceive('execPrivileged')
        ->withArgs(fn (Server $server, string $cmd, ...$rest) => str_contains($cmd, 'option get clockwork_companion_secret'))
        ->andReturn(sentinelOutput('mismatched-secret', 0));

    $ssh->shouldReceive('execPrivileged')
        ->withArgs(fn (Server $server, string $cmd, ...$rest) => str_contains($cmd, 'config get table_prefix'))
        ->andReturn(sentinelOutput('wp_', 0));

    $ssh->shouldReceive('execPrivileged')
        ->withArgs(fn (Server $server, string $cmd, ...$rest) => str_contains($cmd, 'db query') && ! str_contains($cmd, 'cache flush'))
        ->andReturn(sentinelOutput('Success: Query succeeded. Rows affected: 1
OK: secret upserted', 0));

    $ssh->shouldReceive('execPrivileged')
        ->once()
        ->withArgs(fn (Server $server, string $cmd, ...$rest) => str_contains($cmd, 'cache flush') && ! str_contains($cmd, 'db query'))
        ->andReturn(sentinelOutput('', 0));

    [$installer, $method, $site] = pushSecretHarness($ssh);

    $result = $method->invoke($installer, $site, '/sites/example.com/files', 'the-real-secret');

    expect($result['exit'])->toBe(0)
        ->and($result['output'])->toContain('OK: secret upserted');
});

it('does not fail the secret push when only the cache flush fails', function () {
    $ssh = Mockery::mock(SshClient::class);

    $ssh->shouldReceive('execPrivileged')
        ->withArgs(fn (Server $server, string $cmd, ...$rest) => str_contains($cmd, 'option get clockwork_companion_secret'))
        ->andReturn(sentinelOutput('mismatched-secret', 0));

    $ssh->shouldReceive('execPrivileged')
        ->withArgs(fn (Server $server, string $cmd, ...$rest) => str_contains($cmd, 'config get table_prefix'))
        ->andReturn(sentinelOutput('wp_', 0));

    $ssh->shouldReceive('execPrivileged')
        ->withArgs(fn (Server $server, string $cmd, ...$rest) => str_contains($cmd, 'db query'))
        ->andReturn(sentinelOutput('Success: Query succeeded. Rows affected: 1
OK: secret upserted', 0));

    // The cache flush fails on its own — no active object cache, say —
    // and the failure must not propagate to the overall result.
    $ssh->shouldReceive('execPrivileged')
        ->withArgs(fn (Server $server, string $cmd, ...$rest) => str_contains($cmd, 'cache flush'))
        ->andReturn(sentinelOutput('Error: cache flush failed.', 1));

    [$installer, $method, $site] = pushSecretHarness($ssh);

    $result = $method->invoke($installer, $site, '/sites/example.com/files', 'the-real-secret');

    expect($result['exit'])->toBe(0)
        ->and($result['output'])->toContain('OK: secret upserted');
});

it('extracts Companion into wp-content/plugins/clockwork-companion, cleans up legacy mu-plugins, and activates the plugin', function () {
    $ssh = Mockery::mock(SshClient::class);
    $server = Server::factory()->create(['ssh_password' => 'sudo-pw']);
    $site = Site::factory()->for($server, 'server')->create([
        'site_user' => 'siteuser',
        'table_prefix' => 'wp_',
    ]);

    // 1) Base64 chunk upload to /tmp
    $ssh->shouldReceive('exec')
        ->once()
        ->withArgs(fn (Server $s, string $cmd, ...$rest) => str_starts_with($cmd, 'printf %s '))
        ->andReturn('');

    // 2) Extract script into wp-content/plugins + legacy mu-plugins cleanup + wp plugin activate,
    //    in a per-run stage directory, with room for two wp-cli boots.
    $ssh->shouldReceive('execPrivileged')
        ->once()
        ->withArgs(function (Server $s, string $cmd, ...$rest): bool {
            return ($rest[0] ?? null) === 120
                && str_contains($cmd, 'WP_PATH=')
                && str_contains($cmd, '/sites/example.com/files')
                && str_contains($cmd, 'PLUGINS="$WP_PATH/wp-content/plugins"')
                && str_contains($cmd, 'MU="$WP_PATH/wp-content/mu-plugins"')
                && preg_match('/STAGE=\.clockwork-stage-[0-9a-f]{12}\n/', $cmd) === 1
                && str_contains($cmd, 'rm -rf "$STAGE"')
                && str_contains($cmd, 'mv "$STAGE/clockwork-companion.php" "$STAGE/clockwork-companion/clockwork-companion.php"')
                && str_contains($cmd, 'rm -f "$MU/clockwork-companion.php"')
                && str_contains($cmd, 'plugin activate clockwork-companion');
        })
        ->andReturn(sentinelOutput('OK: companion staged at /sites/example.com/files/wp-content/plugins/clockwork-companion', 0));

    // 3) Cleanup of /tmp staging file
    $ssh->shouldReceive('exec')
        ->once()
        ->withArgs(fn (Server $s, string $cmd, ...$rest) => str_starts_with($cmd, 'rm -f '))
        ->andReturn('');

    $installer = new CompanionInstaller($ssh, Mockery::mock(CompanionTarballBuilder::class));
    $method = new ReflectionMethod(CompanionInstaller::class, 'extractOnRemote');
    $method->setAccessible(true);

    $result = $method->invoke($installer, $site, '/sites/example.com/files', base64_encode('fake-tarball'));

    expect($result['exit'])->toBe(0)
        ->and($result['output'])->toContain('wp-content/plugins/clockwork-companion');
});

it('single-quotes shell metacharacters in wpPath during extractOnRemote', function () {
    $ssh = Mockery::mock(SshClient::class);
    $server = Server::factory()->create(['ssh_password' => 'sudo-pw', 'ssh_user' => 'siteuser']);
    $site = Site::factory()->for($server, 'server')->create([
        'site_user' => 'siteuser',
        'table_prefix' => 'wp_',
    ]);

    $maliciousWpPath = '/sites/example.com/$(touch /tmp/pwned)/"quoted"';

    $ssh->shouldReceive('exec')
        ->once()
        ->withArgs(fn (Server $s, string $cmd) => str_starts_with($cmd, 'printf %s '))
        ->andReturn('');

    $ssh->shouldReceive('exec')
        ->once()
        ->withArgs(function (Server $s, string $cmd) use ($maliciousWpPath): bool {
            // When ssh_user === site_user, cmd is `bash -c '<script>' ...`
            // Verify WP_PATH is assigned via escapeshellarg (single-quoted), never double-quoted!
            return ! str_contains($cmd, 'PLUGINS="'.$maliciousWpPath)
                && str_contains($cmd, 'PLUGINS="$WP_PATH/wp-content/plugins"');
        })
        ->andReturn(sentinelOutput('OK: companion staged', 0));

    $ssh->shouldReceive('exec')
        ->once()
        ->withArgs(fn (Server $s, string $cmd) => str_starts_with($cmd, 'rm -f '))
        ->andReturn('');

    $installer = new CompanionInstaller($ssh, Mockery::mock(CompanionTarballBuilder::class));
    $method = new ReflectionMethod(CompanionInstaller::class, 'extractOnRemote');
    $method->setAccessible(true);

    $result = $method->invoke($installer, $site, $maliciousWpPath, base64_encode('fake-tarball'));
    expect($result['exit'])->toBe(0);
});

it('sends the secret upsert to wp db query on stdin, never on a command line, and clears the pending secret', function () {
    $ssh = Mockery::mock(SshClient::class);
    $captured = ['script' => null, 'stdin' => null];

    $ssh->shouldReceive('execPrivileged')
        ->withArgs(fn (Server $server, string $cmd, ...$rest) => str_contains($cmd, 'option get clockwork_companion_secret'))
        ->andReturn(sentinelOutput('mismatched-secret', 0));
    $ssh->shouldReceive('execPrivileged')
        ->withArgs(fn (Server $server, string $cmd, ...$rest) => str_contains($cmd, 'config get table_prefix'))
        ->andReturn(sentinelOutput('wp_', 0));
    $ssh->shouldReceive('execPrivileged')
        ->withArgs(fn (Server $server, string $cmd, ...$rest) => str_contains($cmd, 'db query'))
        ->andReturnUsing(function (Server $server, string $cmd, ?int $timeout = null, bool $throw = false, string $stdin = '') use (&$captured) {
            $captured = ['script' => $cmd, 'stdin' => $stdin];

            return sentinelOutput('OK: secret upserted', 0);
        });
    $ssh->shouldReceive('execPrivileged')
        ->withArgs(fn (Server $server, string $cmd, ...$rest) => str_contains($cmd, 'cache flush'))
        ->andReturn(sentinelOutput('', 0));

    [$installer, $method, $site] = pushSecretHarness($ssh);
    $result = $method->invoke($installer, $site, '/sites/example.com/files', 'the-real-secret');

    expect($result['exit'])->toBe(0)
        ->and($captured['script'])->not->toContain('the-real-secret')
        ->and($captured['script'])->not->toContain('sudo-pw')
        ->and($captured['stdin'])->toContain("VALUES ('clockwork_companion_secret', 'the-real-secret', 'no')")
        ->and($captured['stdin'])->toContain("DELETE FROM `wp_options` WHERE option_name = 'clockwork_companion_secret_pending'")
        ->and($captured['stdin'])->toStartWith('START TRANSACTION;')
        ->and($captured['stdin'])->toContain('COMMIT;');
});

it('still writes the secret and clears the pending one when the site already holds the same secret', function () {
    $ssh = Mockery::mock(SshClient::class);
    $stdin = null;

    // The site already reports our secret; that must not skip the write,
    // because the write is also what clears a stale pending secret.
    $ssh->shouldReceive('execPrivileged')
        ->withArgs(fn (Server $server, string $cmd, ...$rest) => str_contains($cmd, 'option get clockwork_companion_secret'))
        ->andReturn(sentinelOutput('the-real-secret', 0));
    $ssh->shouldReceive('execPrivileged')
        ->withArgs(fn (Server $server, string $cmd, ...$rest) => str_contains($cmd, 'config get table_prefix'))
        ->andReturn(sentinelOutput('wp_', 0));
    $ssh->shouldReceive('execPrivileged')
        ->once()
        ->withArgs(fn (Server $server, string $cmd, ...$rest) => str_contains($cmd, 'db query'))
        ->andReturnUsing(function (Server $server, string $cmd, ?int $timeout = null, bool $throw = false, string $in = '') use (&$stdin) {
            $stdin = $in;

            return sentinelOutput('OK: secret upserted', 0);
        });
    $ssh->shouldReceive('execPrivileged')
        ->withArgs(fn (Server $server, string $cmd, ...$rest) => str_contains($cmd, 'cache flush'))
        ->andReturn(sentinelOutput('', 0));

    [$installer, $method, $site] = pushSecretHarness($ssh);
    $result = $method->invoke($installer, $site, '/sites/example.com/files', 'the-real-secret');

    expect($result['exit'])->toBe(0)
        ->and($result['output'])->toContain('OK: secret upserted')
        ->and($stdin)->toContain("DELETE FROM `wp_options` WHERE option_name = 'clockwork_companion_secret_pending'");
});

it('refuses to start a second install for a site while one is running', function () {
    $server = Server::factory()->create(['ssh_password' => 'sudo-pw']);
    $site = Site::factory()->for($server, 'server')->create(['site_user' => 'siteuser', 'is_wordpress' => true]);

    $ssh = Mockery::mock(SshClient::class);
    $ssh->shouldNotReceive('execPrivileged');
    $ssh->shouldNotReceive('exec');
    $builder = Mockery::mock(CompanionTarballBuilder::class);
    $builder->shouldNotReceive('acquire');

    $held = Cache::lock('companion_install:'.$site->id, 60);
    expect($held->get())->toBeTrue();

    try {
        $result = (new CompanionInstaller($ssh, $builder))->installOrUpdate($site, true);
    } finally {
        $held->release();
    }

    expect($result['result'])->toBe(CompanionInstaller::RESULT_FAILED)
        ->and($result['message'])->toContain('already running');
});
