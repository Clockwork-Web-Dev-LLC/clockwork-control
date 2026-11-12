<?php

use App\Models\ActionLog;
use App\Models\Server;
use App\Services\Ssh\SshClient;
use App\Services\Ssh\SshCommandTimedOut;
use Modules\Core\Support\SshAuthenticationFailed;
use Modules\Core\Support\SshConnector;
use Modules\Core\Support\SshHostKey;
use Modules\Core\Support\SshHostKeyMismatch;
use phpseclib3\Net\SSH2;
use Tests\Fixtures\FakeSsh2;

/*
| SshClient's host-key pinning and its stdin-delivered sudo password, run
| against FakeSsh2 (no network). The pre-flight and session factory are
| overridden; everything else is the real SshClient.
*/

function sshClientOverFake(FakeSsh2 $fake): SshClient
{
    return new class($fake) extends SshClient
    {
        public function __construct(private FakeSsh2 $fake)
        {
            parent::__construct(10, 30, 1.0, '', '');
        }

        protected function preflight(Server $server, int $port): void {}

        protected function newSession(string $host, int $port, int $connectTimeout): SSH2
        {
            return $this->fake;
        }
    };
}

function sshPinServer(array $overrides = []): Server
{
    return Server::factory()->create(array_merge([
        'hostname' => '192.0.2.10',
        'ssh_user' => 'clockwork-deploy',
        'ssh_password' => 'pw-sudo-$(id)-\'"',
        'ssh_private_key' => null,
    ], $overrides));
}

describe('host key pinning', function () {
    it('pins the presented key on the first successful login', function () {
        $server = sshPinServer();
        $fake = new FakeSsh2;

        sshClientOverFake($fake)->connect($server);

        $expected = SshHostKey::fingerprintOf(base64_decode(explode(' ', $fake->hostKey)[1]));
        $server->refresh();
        expect($server->ssh_host_key_fingerprint)->toBe($expected)
            ->and($server->ssh_host_key_type)->toBe('ssh-ed25519')
            ->and($server->ssh_host_key_pinned_at)->not->toBeNull();
    });

    it('does not pin anything when login fails', function () {
        $server = sshPinServer();
        $fake = new FakeSsh2(loginSucceeds: false);

        expect(fn () => sshClientOverFake($fake)->connect($server))->toThrow(RuntimeException::class, 'SSH login failed');
        expect($server->refresh()->ssh_host_key_fingerprint)->toBeNull();
    });

    it('keeps connecting while the server presents the pinned key', function () {
        $server = sshPinServer();
        sshClientOverFake(new FakeSsh2)->connect($server);

        $second = new FakeSsh2;
        sshClientOverFake($second)->connect($server->fresh());

        expect($second->logins)->toBeGreaterThan(0);
    });

    it('refuses a changed key before sending any credential, naming both fingerprints and the server', function () {
        $server = sshPinServer(['name' => 'web-1']);
        sshClientOverFake(new FakeSsh2)->connect($server);
        $pinned = $server->refresh()->ssh_host_key_fingerprint;

        $impostor = new FakeSsh2(hostKey: FakeSsh2::hostKeyLine('ssh-ed25519', str_repeat("\x02", 32)));
        $presented = SshHostKey::presentedBy($impostor)->fingerprint;

        try {
            sshClientOverFake($impostor)->connect($server);
            $this->fail('expected a host key mismatch');
        } catch (SshHostKeyMismatch $e) {
            expect($e->getMessage())->toContain('web-1')
                ->toContain((string) $pinned)
                ->toContain($presented)
                ->and($e->pinnedFingerprint)->toBe($pinned)
                ->and($e->presentedFingerprint)->toBe($presented);
        }

        expect($impostor->logins)->toBe(0)
            ->and($impostor->disconnected)->toBeTrue()
            ->and($server->refresh()->ssh_host_key_fingerprint)->toBe($pinned);
    });

    it('refuses a session whose key changed during login (phpseclib reconnect)', function () {
        $server = sshPinServer();
        sshClientOverFake(new FakeSsh2)->connect($server);

        $fake = new FakeSsh2;
        $fake->hostKeyAfterLogin = FakeSsh2::hostKeyLine('ssh-ed25519', str_repeat("\x03", 32));

        expect(fn () => sshClientOverFake($fake)->connect($server->fresh()))->toThrow(SshHostKeyMismatch::class);
    });

    it('asks for the pinned key type first and drops the ciphers phpseclib reconnects on', function () {
        $server = sshPinServer();
        $server->forceFill(['ssh_host_key_type' => 'ssh-rsa'])->saveQuietly();
        $fake = new FakeSsh2(hostKey: FakeSsh2::hostKeyLine('ssh-rsa', str_repeat("\x04", 64)));

        sshClientOverFake($fake)->connect($server);

        $prefs = $fake->preferredAlgorithms[0];
        expect($prefs['hostkey'][0])->toBe('rsa-sha2-256')
            ->and($prefs['client_to_server']['crypt'])->not->toContain('aes256-ctr')
            ->and($prefs['server_to_client']['crypt'])->not->toContain('aes192-ctr')
            ->and($prefs['server_to_client']['crypt'])->toContain('aes128-ctr');
    });

    it('identifies an RSA key the same whichever rsa signature algorithm the session used', function () {
        $blob = base64_decode(explode(' ', FakeSsh2::hostKeyLine('ssh-rsa', 'k'))[1]);
        $a = SshHostKey::presentedBy(new FakeSsh2(hostKey: 'rsa-sha2-512 '.base64_encode($blob)));
        $b = SshHostKey::presentedBy(new FakeSsh2(hostKey: 'ssh-rsa '.base64_encode($blob)));

        expect($a->fingerprint)->toBe($b->fingerprint)->and($a->type)->toBe('ssh-rsa');
    });

    it('refuses to continue when the server signature could not be verified', function () {
        $fake = new FakeSsh2;
        $fake->hostKey = '';
        $fake = new class extends FakeSsh2
        {
            public function getServerPublicHostKey()
            {
                return false;
            }
        };

        expect(fn () => sshClientOverFake($fake)->connect(sshPinServer()))->toThrow(RuntimeException::class, 'host key');
        expect($fake->logins)->toBe(0);
    });

    it('SshConnector refuses a host whose key differs from the pinned fingerprint', function () {
        $fake = new FakeSsh2;
        $connector = new class($fake) extends SshConnector
        {
            public function __construct(private FakeSsh2 $fake) {}

            protected function newSession(string $host, int $port, int $connectTimeout): SSH2
            {
                return $this->fake;
            }
        };

        // Pre-flight needs a listening socket; use a local one.
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($listener, false), ':'), 1);

        expect(fn () => $connector->connect('127.0.0.1', $port, 'user', password: 'secret', pinnedHostKeyFingerprint: 'SHA256:not-this-one'))
            ->toThrow(SshHostKeyMismatch::class);
        expect($fake->logins)->toBe(0);

        fclose($listener);
    });

    it('SshConnector reports a rejected login as SshAuthenticationFailed, distinct from other failures', function () {
        $fake = new FakeSsh2(loginSucceeds: false);
        $connector = new class($fake) extends SshConnector
        {
            public function __construct(private FakeSsh2 $fake) {}

            protected function newSession(string $host, int $port, int $connectTimeout): SSH2
            {
                return $this->fake;
            }
        };

        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($listener, false), ':'), 1);

        expect(fn () => $connector->connect('127.0.0.1', $port, 'user', password: 'wrong'))
            ->toThrow(SshAuthenticationFailed::class, 'password rejected');
        // No credentials at all is a caller problem, not a rejection.
        expect(fn () => $connector->connect('127.0.0.1', $port, 'user'))
            ->toThrow(fn (RuntimeException $e) => expect($e)->not->toBeInstanceOf(SshAuthenticationFailed::class));

        fclose($listener);
    });
});

describe('privileged exec', function () {
    it('sends the sudo password on stdin and never in the command string', function () {
        $server = sshPinServer();
        $fake = new FakeSsh2(fn (string $cmd, string $stdin) => "ran\n");

        $out = sshClientOverFake($fake)->execPrivileged($server, 'printf "%s\n" "$CW_SUDO_PW" | sudo -S -p "" true; echo done');

        expect($out)->toBe("ran\n");
        $command = end($fake->commands);
        expect($command)->not->toContain('pw-sudo')
            ->not->toContain(base64_encode((string) $server->ssh_password))
            ->toStartWith('bash -c ')
            ->toContain('IFS= read -r CW_SUDO_PW');
        expect($fake->stdinWrites)->toBe([$server->ssh_password."\n"])
            ->and($fake->eofSent)->toBeTrue()
            ->and($fake->disconnected)->toBeTrue();
    });

    it('runs the script with the password readable as $CW_SUDO_PW in a real shell', function () {
        // Executes the exact command string SshClient would send, locally,
        // feeding stdin the way sshd would. Proves the preamble works in bash
        // and that the password reaches the script without being in argv.
        $server = sshPinServer();
        $fake = new FakeSsh2(function (string $cmd, string $stdin) {
            $proc = proc_open(['/bin/sh', '-c', $cmd], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            fwrite($pipes[0], $stdin);
            fclose($pipes[0]);
            $out = stream_get_contents($pipes[1]);
            proc_close($proc);

            return $out;
        });

        $out = sshClientOverFake($fake)->execPrivileged($server, 'set -e; printf "[%s]" "$CW_SUDO_PW"; if [ -t 0 ] || read -r extra; then echo " stdin-open"; else echo " stdin-closed"; fi');

        expect($out)->toBe('['.$server->ssh_password.'] stdin-closed'."\n");
    });

    it('sends an empty line when no password is stored', function () {
        $server = sshPinServer(['ssh_password' => null, 'passwordless_sudo' => true]);
        $fake = new FakeSsh2;

        // passwordless servers still need some auth method to log in with
        $client = new class($fake) extends SshClient
        {
            public function __construct(private FakeSsh2 $fake)
            {
                parent::__construct(10, 30, 1.0, '', '');
            }

            public function connect(Server $server): SSH2
            {
                return $this->fake;
            }
        };
        $client->execPrivileged($server, 'true');

        expect($fake->stdinWrites)->toBe(["\n"]);
    });

    it('throws on timeout when asked to, and returns partial output otherwise', function () {
        $fake = new FakeSsh2(fn () => 'partial');
        $fake->timesOut = true;

        expect(SshClient::runPrivileged($fake, 'pw', 'sleep 999', 5))->toBe('partial');
        expect(fn () => SshClient::runPrivileged($fake, 'pw', 'sleep 999', 5, true))->toThrow(SshCommandTimedOut::class);
    });

    it('puts the session timeout back afterwards so later commands on the session keep theirs', function () {
        $fake = new FakeSsh2(fn () => "done\n");
        $fake->setTimeout(30);

        SshClient::runWithStdin($fake, 'cat', 'data', 5);
        expect($fake->getTimeout())->toBe(30);

        // Also when the command times out and the caller asked for an exception.
        $fake->timesOut = true;
        expect(fn () => SshClient::runPrivileged($fake, 'pw', 'sleep 999', 5, true))->toThrow(SshCommandTimedOut::class);
        expect($fake->getTimeout())->toBe(30);
    });
});

describe('clockwork:ssh-accept-host-key', function () {
    function acceptHostKeyClientReturning(SshHostKey $key): void
    {
        test()->mock(SshClient::class)->shouldReceive('fetchHostKey')->andReturn($key);
    }

    it('replaces the pinned key only when the given fingerprint matches what the server presents, and logs it', function () {
        $server = sshPinServer();
        $server->forceFill(['ssh_host_key_fingerprint' => 'SHA256:old', 'ssh_host_key_type' => 'ssh-ed25519'])->saveQuietly();
        acceptHostKeyClientReturning(new SshHostKey('ssh-ed25519', 'SHA256:new'));

        $this->artisan('clockwork:ssh-accept-host-key', ['server' => $server->id, '--fingerprint' => 'SHA256:other', '--no-interaction' => true])
            ->assertFailed();
        expect($server->refresh()->ssh_host_key_fingerprint)->toBe('SHA256:old');

        $this->artisan('clockwork:ssh-accept-host-key', ['server' => $server->id, '--fingerprint' => 'SHA256:new', '--no-interaction' => true])
            ->assertSuccessful();
        expect($server->refresh()->ssh_host_key_fingerprint)->toBe('SHA256:new');

        $log = ActionLog::query()->where('action_type', 'ssh_host_key_accepted')->sole();
        expect($log->details)->toMatchArray(['old' => 'SHA256:old', 'new' => 'SHA256:new']);
    });

    it('refuses to accept non-interactively without a fingerprint', function () {
        $server = sshPinServer();
        $server->forceFill(['ssh_host_key_fingerprint' => 'SHA256:old'])->saveQuietly();
        acceptHostKeyClientReturning(new SshHostKey('ssh-ed25519', 'SHA256:new'));

        $this->artisan('clockwork:ssh-accept-host-key', ['server' => $server->id, '--no-interaction' => true])->assertFailed();
        expect($server->refresh()->ssh_host_key_fingerprint)->toBe('SHA256:old');
    });
});
