<?php

use App\Services\Companion\CompanionTarballBuilder;
use Modules\Core\Support\SshConnector;
use Modules\Kinsta\KinstaClient;
use Modules\Kinsta\KinstaCompanionInstaller;
use Modules\WPEngine\WPEngineCompanionInstaller;
use phpseclib3\Net\SSH2;

/*
| The Kinsta and WP Engine installers build shell scripts that run over SSH in
| the environment user's login directory. These tests capture the scripts the
| installers send and check the two properties that matter: the relative
| WordPress path is made absolute before the script changes directory, and the
| secret write is not failed by a cache-flush error.
*/

/**
 * @return array{0: SshConnector, 1: ArrayObject<int, string>}
 */
function managedHostRecordingConnector(): array
{
    $sent = new ArrayObject;
    $connector = Mockery::mock(SshConnector::class);
    $connector->shouldReceive('exec')->andReturnUsing(function ($ssh, string $cmd) use ($sent) {
        $sent[] = $cmd;
        if (str_contains($cmd, 'printf %s')) {
            return '';
        }

        $sentinel = preg_match('/echo "(__[A-Z_]+__):\$\?"/', $cmd, $m) ? $m[1] : '__NONE__';

        return (str_contains($cmd, 'config get table_prefix') ? 'wp_' : 'OK')."\n{$sentinel}:0";
    });

    return [$connector, $sent];
}

function managedHostInstallers(SshConnector $connector): array
{
    return [
        'kinsta' => [new KinstaCompanionInstaller($connector, Mockery::mock(CompanionTarballBuilder::class), Mockery::mock(KinstaClient::class), 'pw'), 'public'],
        'wpengine' => [new WPEngineCompanionInstaller($connector, Mockery::mock(CompanionTarballBuilder::class), 'key', null), 'sites/example'],
    ];
}

it('resolves the relative WordPress path before changing into the plugins directory', function (string $which) {
    [$connector, $sent] = managedHostRecordingConnector();
    [$installer, $wpPath] = managedHostInstallers($connector)[$which];

    $method = new ReflectionMethod($installer, 'extractOnRemote');
    $method->invoke($installer, Mockery::mock(SSH2::class), $wpPath, base64_encode('x'));

    $script = collect($sent)->first(fn (string $c) => str_contains($c, 'plugin activate'));
    expect($script)->not->toBeNull();

    $resolve = strpos($script, 'WP_PATH="$(cd "$WP_PATH" && pwd -P)"');
    $cd = strpos($script, 'cd "$PLUGINS"');
    expect($resolve)->not->toBeFalse()
        ->and($cd)->not->toBeFalse()
        ->and($resolve)->toBeLessThan($cd);
})->with(['kinsta', 'wpengine']);

it('does not fail the secret write when only the cache flush fails', function (string $which) {
    [$connector, $sent] = managedHostRecordingConnector();
    [$installer, $wpPath] = managedHostInstallers($connector)[$which];

    $method = new ReflectionMethod($installer, 'pushSecret');
    $method->invoke($installer, Mockery::mock(SSH2::class), $wpPath, str_repeat('ab', 32));

    $write = collect($sent)->first(fn (string $c) => str_contains($c, 'db query'));
    expect($write)->toContain('cache flush > /dev/null 2>&1 || true; } && echo OK');
})->with(['kinsta', 'wpengine']);
