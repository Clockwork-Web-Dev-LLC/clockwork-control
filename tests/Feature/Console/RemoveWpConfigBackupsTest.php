<?php

use App\Models\Server;
use App\Models\Site;
use App\Services\Ssh\SshClient;

function wpBackupSweepServer(): Server
{
    $server = Server::factory()->create(['ssh_password' => 'sudo-pass', 'name' => 'web-1']);
    Site::factory()->create(['server_id' => $server->id, 'wp_path' => '/sites/a.example.com/files']);

    return $server;
}

it('lists backups without deleting them by default', function () {
    wpBackupSweepServer();
    $script = null;
    $this->mock(SshClient::class)->shouldReceive('execPrivileged')->once()
        ->andReturnUsing(function ($server, string $s) use (&$script) {
            $script = $s;

            return "FOUND /sites/a.example.com/files/wp-config.php.clockwork-bak\n";
        });

    $this->artisan('clockwork:remove-wp-config-backups')
        ->expectsOutputToContain('found /sites/a.example.com/files/wp-config.php.clockwork-bak')
        ->expectsOutputToContain('Found 1 backup file (dry run')
        ->assertSuccessful();

    expect($script)->not->toContain('-delete')
        ->toContain("'/sites/a.example.com/files' '/sites/a.example.com'")
        ->toContain("-name 'wp-config.php.clockwork-bak'")
        ->toContain('-type f');
});

it('deletes only with --delete', function () {
    wpBackupSweepServer();
    $script = null;
    $this->mock(SshClient::class)->shouldReceive('execPrivileged')->once()
        ->andReturnUsing(function ($server, string $s) use (&$script) {
            $script = $s;

            return "FOUND /sites/a.example.com/files/wp-config.php.clockwork-bak\n";
        });

    $this->artisan('clockwork:remove-wp-config-backups', ['--delete' => true])
        ->expectsOutputToContain('Deleted 1 backup file.')
        ->assertSuccessful();

    expect($script)->toContain('-print -delete');
});

it('reports a server it could not reach and exits with failure', function () {
    wpBackupSweepServer();
    $this->mock(SshClient::class)->shouldReceive('execPrivileged')->andThrow(new RuntimeException('TCP connect failed'));

    $this->artisan('clockwork:remove-wp-config-backups')->assertFailed();
});
