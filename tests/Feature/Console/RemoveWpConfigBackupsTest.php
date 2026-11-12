<?php

use App\Console\Commands\RemoveWpConfigBackups;
use App\Models\Server;
use App\Models\Site;
use App\Services\Ssh\SshClient;
use Symfony\Component\Process\Process;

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

it('does not report the newline sudo prints after reading a password as an error', function () {
    // Runs the real generated script in a local shell. The stub sudo, like
    // the real `sudo -S`, prints a bare newline on stderr after reading the
    // password; the script folds stderr into its output.
    $root = sys_get_temp_dir().'/wpbak-'.bin2hex(random_bytes(4));
    mkdir("{$root}/site", 0700, true);
    mkdir("{$root}/bin", 0700);
    touch("{$root}/site/wp-config.php.clockwork-bak");
    file_put_contents("{$root}/bin/sudo", "#!/bin/sh\n[ \"\$1\" = \"-n\" ] && exit 1\nread -r _pw\necho >&2\nshift 3\nexec \"\$@\"\n");
    chmod("{$root}/bin/sudo", 0700);

    $method = new ReflectionMethod(RemoveWpConfigBackups::class, 'buildScript');
    $script = $method->invoke(app(RemoveWpConfigBackups::class), ["{$root}/site"], false);

    $process = new Process(
        ['bash', '-c', $script],
        null,
        ['PATH' => "{$root}/bin:".getenv('PATH'), 'CW_SUDO_PW' => 'secret'],
    );
    $process->run();
    $output = $process->getOutput();

    exec('rm -rf '.escapeshellarg($root));

    expect($output)->toContain("FOUND {$root}/site/wp-config.php.clockwork-bak")
        ->and($output)->not->toContain('ERROR');
});
