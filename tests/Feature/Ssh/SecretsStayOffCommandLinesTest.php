<?php

use App\Models\Server;
use App\Models\Site;
use App\Services\Servers\ConsoleAccessProvisioner;
use App\Services\Servers\DropletAgentProvisioner;
use App\Services\Servers\LiveServerLoad;
use App\Services\Servers\ServerUpdater;
use App\Services\Sites\SiteMySqlClient;
use App\Services\Ssh\SshClient;
use Tests\Fixtures\FakeSsh2;

/*
| Anything in an SSH exec string ends up in the remote shell's argv, which
| every local user (each tenant's PHP included) can read from /proc. These
| tests pin that secrets travel on stdin instead.
*/

function secretsServer(): Server
{
    return Server::factory()->create(['ssh_password' => 'sudo-pass-fixture', 'name' => 'web-1']);
}

it('session-based privileged callers never put the sudo password in the command', function (Closure $call) {
    $server = secretsServer();
    $session = new FakeSsh2(fn () => "STATUS: provisioned\nSTATUS: reboot-scheduled\nSTATUS: cancel-issued\n");
    test()->mock(SshClient::class)->shouldReceive('connect')->andReturn($session);

    $call($server);

    expect($session->commands)->not->toBeEmpty();
    foreach ($session->commands as $command) {
        expect($command)->not->toContain('sudo-pass-fixture');
    }
    expect($session->stdinWrites)->each->toStartWith("sudo-pass-fixture\n");
})->with([
    'reboot' => [fn (Server $s) => app(ServerUpdater::class)->reboot($s, '03:00')],
    'cancel reboot' => [fn (Server $s) => app(ServerUpdater::class)->cancelReboot($s)],
    'droplet agent' => [fn (Server $s) => app(DropletAgentProvisioner::class)->provision($s)],
    'droplet agent restart' => [fn (Server $s) => app(DropletAgentProvisioner::class)->restart($s)],
    'console access' => [fn (Server $s) => app(ConsoleAccessProvisioner::class)->provision($s)],
    'live load' => [fn (Server $s) => app(LiveServerLoad::class)->snapshot($s, 0)],
]);

it('sends MySQL credentials to the remote shell on stdin, not in the command', function () {
    $server = secretsServer();
    $site = Site::factory()->create([
        'server_id' => $server->id,
        'db_name' => 'wp_db',
        'db_user' => 'db_user_name',
        'db_password' => 'p@ss"word\\x',
        'db_host' => 'localhost',
    ]);

    $captured = [];
    test()->mock(SshClient::class)->shouldReceive('execWithStdin')->once()
        ->andReturnUsing(function (Server $s, string $script, string $stdin) use (&$captured) {
            $captured = compact('script', 'stdin');

            return "v\n8.0.36\n__CLOCKWORK_MYSQL_EXIT__:0\n";
        });

    $rows = app(SiteMySqlClient::class)->query($site, 'SELECT VERSION() AS v');

    expect($rows)->toBe([['v' => '8.0.36']])
        ->and($captured['script'])->not->toContain('db_user_name')
        ->not->toContain('p@ss')
        ->not->toContain(base64_encode('[client]'))
        ->and($captured['stdin'])->toContain('user="db_user_name"')
        ->toContain('password="p@ss\\"word\\\\x"');
});

it('never shows its own probe, the sudo password or common credential shapes in the live process list', function () {
    $server = secretsServer();
    $ps = implode("\n", [
        'clockwork-deploy 1001 50.0 1.0 00:01 bash bash -c exec 2>&1; IFS= read -r CW_SUDO_PW || CW_SUDO_PW=',
        'backup 1002 40.0 2.0 01:00 mysqldump mysqldump -u root -phunter3 --all-databases',
        'tenant 1003 30.0 2.0 01:00 php php job.php --password=s3cret TOKEN=abc https://user:pa55@example.com/x',
        'tenant 1004 20.0 2.0 01:00 php php leak.php sudo-pass-fixture',
        'www-data 1005 10.0 2.0 01:00 php-fpm php-fpm: pool example',
    ]);
    $session = new FakeSsh2(fn () => "===CORES===\n1\n===LOADAVG===\n1 1 1 1/1 1\n===TOP===\n{$ps}\n===MYSQL===\n(sudo not available for mysql)\n===END===\n");
    test()->mock(SshClient::class)->shouldReceive('connect')->andReturn($session);

    $top = app(LiveServerLoad::class)->snapshot($server, 0)['top'];
    $all = json_encode($top);

    expect(array_column($top, 'pid'))->toBe([1002, 1003, 1005])
        ->and($all)->not->toContain('CW_SUDO_PW')
        ->not->toContain('sudo-pass-fixture')
        ->not->toContain('hunter3')
        ->not->toContain('s3cret')
        ->not->toContain('TOKEN=abc')
        ->not->toContain('pa55');
});
