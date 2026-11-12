<?php

use App\Models\AppSetting;
use App\Models\Site;
use Illuminate\Support\Facades\Crypt;
use Modules\Core\Support\SshAuthenticationFailed;
use Modules\Core\Support\SshConnector;
use Modules\Kinsta\KinstaClient;
use Modules\Kinsta\KinstaSshCommandRunner;
use phpseclib3\Net\SSH2;

/**
 * @return array{0: KinstaClient, 1: ArrayObject<string, int>}
 */
function kinstaPasswordClientDouble(): array
{
    $calls = new ArrayObject(['generate' => 0, 'status' => 0]);
    $client = Mockery::mock(KinstaClient::class);
    $client->shouldReceive('sshConnectionInfo')->andReturn(['host' => '203.0.113.5', 'port' => 22, 'username' => 'envuser']);
    $client->shouldReceive('setSshStatus')->andReturnUsing(function () use ($calls) {
        $calls['status']++;
    });
    $client->shouldReceive('generateSshPassword')->andReturnUsing(function () use ($calls) {
        $calls['generate']++;

        return 'generated-'.$calls['generate'];
    });

    return [$client, $calls];
}

function kinstaPasswordConnector(ArrayObject $passwordsUsed, ?string $rejects = null, ?Throwable $failsWith = null, ?Closure $onReject = null): SshConnector
{
    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('disconnect');

    $connector = Mockery::mock(SshConnector::class);
    $connector->shouldReceive('connect')->andReturnUsing(function (...$args) use ($passwordsUsed, $rejects, $failsWith, $onReject, $ssh) {
        $password = $args['password'] ?? $args[5] ?? null;
        $passwordsUsed[] = $password;
        if ($failsWith !== null) {
            throw $failsWith;
        }
        if ($rejects !== null && $password === $rejects) {
            if ($onReject !== null) {
                $onReject();
            }

            throw new SshAuthenticationFailed('SSH login failed. Details: password rejected by server');
        }

        return $ssh;
    });
    $connector->shouldReceive('exec')->andReturn('ok');

    return $connector;
}

it('generates one SSH password per environment and keeps it, instead of rotating it on every command', function () {
    [$client, $calls] = kinstaPasswordClientDouble();
    $used = new ArrayObject;
    $runner = new KinstaSshCommandRunner(kinstaPasswordConnector($used), $client, null);
    $site = Site::factory()->make(['kinsta_environment_id' => 'env-abc']);

    $runner->run($site, 'wp core version');
    $runner->run($site, 'wp plugin list');
    $runner->run($site, 'wp theme list');

    expect($calls['generate'])->toBe(1)
        ->and($used->getArrayCopy())->toBe(['generated-1', 'generated-1', 'generated-1']);

    // Stored encrypted, never in plain text.
    $stored = AppSetting::where('key', 'kinsta.ssh_password.env-abc')->value('value');
    expect($stored['password'])->not->toBe('generated-1');
});

it('regenerates once when the kept password stops working', function () {
    [$client, $calls] = kinstaPasswordClientDouble();
    $used = new ArrayObject;
    $site = Site::factory()->make(['kinsta_environment_id' => 'env-abc']);

    (new KinstaSshCommandRunner(kinstaPasswordConnector($used), $client, null))->run($site, 'true');
    // Someone reset the password in MyKinsta; the kept one is now rejected.
    (new KinstaSshCommandRunner(kinstaPasswordConnector($used, rejects: 'generated-1'), $client, null))->run($site, 'true');

    expect($calls['generate'])->toBe(2)
        ->and($used->getArrayCopy())->toBe(['generated-1', 'generated-1', 'generated-2']);
});

it('uses a configured password and never touches the environment password', function () {
    [$client, $calls] = kinstaPasswordClientDouble();
    $used = new ArrayObject;

    (new KinstaSshCommandRunner(kinstaPasswordConnector($used), $client, 'operator-set'))
        ->run(Site::factory()->make(['kinsta_environment_id' => 'env-abc']), 'true');

    expect($calls['generate'])->toBe(0)->and($calls['status'])->toBe(0)
        ->and($used->getArrayCopy())->toBe(['operator-set']);
});

it('keeps the password when the connection fails for a reason other than a rejected login', function () {
    [$client, $calls] = kinstaPasswordClientDouble();
    $used = new ArrayObject;
    $site = Site::factory()->make(['kinsta_environment_id' => 'env-abc']);

    (new KinstaSshCommandRunner(kinstaPasswordConnector($used), $client, null))->run($site, 'true');

    $timeout = new RuntimeException('Cannot reach envuser@203.0.113.5:22 — TCP connect failed in 2s (Operation timed out).');
    expect(fn () => (new KinstaSshCommandRunner(kinstaPasswordConnector($used, failsWith: $timeout), $client, null))->run($site, 'true'))
        ->toThrow(RuntimeException::class, 'TCP connect failed');

    // No regeneration, and the kept password is still the one in use.
    expect($calls['generate'])->toBe(1)
        ->and($used->getArrayCopy())->toBe(['generated-1', 'generated-1']);
    (new KinstaSshCommandRunner(kinstaPasswordConnector($used), $client, null))->run($site, 'true');
    expect($used->getArrayCopy())->toBe(['generated-1', 'generated-1', 'generated-1']);
});

it('reuses a password another job regenerated instead of generating a second one', function () {
    [$client, $calls] = kinstaPasswordClientDouble();
    $used = new ArrayObject;
    $site = Site::factory()->make(['kinsta_environment_id' => 'env-abc']);

    (new KinstaSshCommandRunner(kinstaPasswordConnector($used), $client, null))->run($site, 'true');

    // While this job's login with the old password is being rejected, a
    // concurrent job has already regenerated and kept a new one.
    $otherJob = function () {
        AppSetting::query()->updateOrCreate(
            ['key' => 'kinsta.ssh_password.env-abc'],
            ['value' => ['password' => Crypt::encryptString('from-other-job'), 'generated_at' => now()->toIso8601String()]],
        );
    };
    (new KinstaSshCommandRunner(kinstaPasswordConnector($used, rejects: 'generated-1', onReject: $otherJob), $client, null))->run($site, 'true');

    expect($calls['generate'])->toBe(1)
        ->and($used->getArrayCopy())->toBe(['generated-1', 'generated-1', 'from-other-job']);
});
