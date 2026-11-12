<?php

use App\Models\NginxLogCursor;
use App\Models\Server;
use App\Models\Site;
use App\Models\ThreatLog;
use App\Services\Logs\NginxLogTailer;
use App\Services\Ssh\SshClient;

/*
| SpinupWP moved per-site nginx logs from /sites/{domain}/logs/ to
| /var/log/spinupwp/{domain}/ (0640 www-data:{site user}). The tailer must
| find either, read the new one through sudo, and not re-ingest a log that
| merely moved.
*/

function nltPathsSite(): Site
{
    $server = Server::factory()->create(['ssh_password' => 'fixture-sudo-password', 'last_ssh_ok_at' => now()]);

    return Site::factory()->spinupwp()->create(['server_id' => $server->id, 'domain' => 'shop.example.com']);
}

function nltAccessLine(string $ip = '203.0.113.9', string $path = '/'): string
{
    return $ip.' - - [12/Nov/2026:16:30:00 +0000] "GET '.$path.' HTTP/1.1" 200 512 "-" "Mozilla/5.0"'."\n";
}

it('looks in the current SpinupWP log directory first, then the old one', function () {
    $site = nltPathsSite();

    expect(app(NginxLogTailer::class)->candidatePaths($site))->toBe([
        '/var/log/spinupwp/shop.example.com/access.log',
        '/sites/shop.example.com/logs/access.log',
    ]);

    // A site served from another site's folder: same folder, both layouts.
    $site->nginx_access_log_path = '/sites/main.example.com/logs/access.log';
    expect(app(NginxLogTailer::class)->candidatePaths($site))->toBe([
        '/var/log/spinupwp/main.example.com/access.log',
        '/sites/main.example.com/logs/access.log',
    ]);

    // A path outside the SpinupWP layout is used as it is.
    $site->nginx_access_log_path = '/custom/access.log';
    expect(app(NginxLogTailer::class)->candidatePaths($site))->toBe(['/custom/access.log']);
});

it('reads the log from the current SpinupWP location, through the privileged runner', function () {
    $site = nltPathsSite();
    $line = nltAccessLine();
    $scripts = [];

    $ssh = $this->mock(SshClient::class);
    $ssh->shouldNotReceive('exec');
    $ssh->shouldReceive('execPrivileged')->twice()
        ->andReturnUsing(function ($server, string $script) use (&$scripts, $line) {
            $scripts[] = $script;

            return count($scripts) === 1
                ? 'LOG 4242 '.strlen($line)." /var/log/spinupwp/shop.example.com/access.log\n"
                : $line;
        });

    $result = app(NginxLogTailer::class)->tail($site);

    expect($result['log_path'])->toBe('/var/log/spinupwp/shop.example.com/access.log')
        ->and($result['inserted'])->toBe(1)
        ->and($scripts[0])->toContain("'/var/log/spinupwp/shop.example.com/access.log' '/sites/shop.example.com/logs/access.log'")
        ->and($scripts[1])->toContain("tail -c +1 '/var/log/spinupwp/shop.example.com/access.log'")
        ->and($scripts[0].$scripts[1])->not->toContain('fixture-sudo-password');

    $cursor = NginxLogCursor::query()->where('site_id', $site->id)->first();
    expect($cursor->log_path)->toBe('/var/log/spinupwp/shop.example.com/access.log')
        ->and($cursor->inode)->toBe(4242)
        ->and($cursor->offset)->toBe(strlen($line));
});

it('continues from the old cursor when the log moved with its inode, instead of re-reading it', function () {
    $site = nltPathsSite();
    $already = str_repeat(nltAccessLine('198.51.100.1'), 3);
    $new = nltAccessLine('203.0.113.77', '/new');
    NginxLogCursor::create([
        'site_id' => $site->id,
        'log_path' => '/sites/shop.example.com/logs/access.log',
        'inode' => 4242,
        'offset' => strlen($already),
        'last_read_at' => now()->subHours(4),
    ]);
    $scripts = [];

    $this->mock(SshClient::class)->shouldReceive('execPrivileged')->twice()
        ->andReturnUsing(function ($server, string $script) use (&$scripts, $already, $new) {
            $scripts[] = $script;

            return count($scripts) === 1
                ? 'LOG 4242 '.strlen($already.$new)." /var/log/spinupwp/shop.example.com/access.log\n"
                : $new;
        });

    $result = app(NginxLogTailer::class)->tail($site);

    expect($scripts[1])->toContain('tail -c +'.(strlen($already) + 1).' ')
        ->and($result['inserted'])->toBe(1)
        ->and(ThreatLog::query()->where('ip', '198.51.100.1')->count())->toBe(0);
});

it('starts from the top when the log at the new path is a different file', function () {
    $site = nltPathsSite();
    NginxLogCursor::create([
        'site_id' => $site->id,
        'log_path' => '/sites/shop.example.com/logs/access.log',
        'inode' => 1111,
        'offset' => 999,
        'last_read_at' => now()->subHours(4),
    ]);
    $line = nltAccessLine();
    $scripts = [];

    $this->mock(SshClient::class)->shouldReceive('execPrivileged')->twice()
        ->andReturnUsing(function ($server, string $script) use (&$scripts, $line) {
            $scripts[] = $script;

            return count($scripts) === 1 ? 'LOG 4242 '.strlen($line)." /var/log/spinupwp/shop.example.com/access.log\n" : $line;
        });

    app(NginxLogTailer::class)->tail($site);

    expect($scripts[1])->toContain('tail -c +1 ');
});

it('names every path it tried when no log exists', function () {
    $site = nltPathsSite();
    $this->mock(SshClient::class)->shouldReceive('execPrivileged')->once()->andReturn("NOLOG\n");

    expect(fn () => app(NginxLogTailer::class)->tail($site))->toThrow(
        RuntimeException::class,
        'Cannot stat log at /var/log/spinupwp/shop.example.com/access.log or /sites/shop.example.com/logs/access.log',
    );
});

it('ignores a LOG line for a path it did not ask about', function () {
    $site = nltPathsSite();
    $this->mock(SshClient::class)->shouldReceive('execPrivileged')->once()->andReturn("LOG 1 10 /etc/shadow\n");

    expect(fn () => app(NginxLogTailer::class)->tail($site))->toThrow(RuntimeException::class);
});
