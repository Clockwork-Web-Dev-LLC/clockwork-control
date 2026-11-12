<?php

namespace App\Services\Ssh;

use App\Models\Server;
use App\Support\EnvCredentialManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Modules\Core\Support\SshHostKey;
use Modules\Core\Support\SshHostKeyMismatch;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SSH2;
use RuntimeException;

class SshClient
{
    /**
     * All nullable and ??=-defaulted from config(), same pattern as every
     * other API client — a bare `new SshClient()` behaves exactly as before
     * (still .env-only); a container-resolved instance can be given
     * DB-backed values via IntegrationServiceProvider.
     */
    public function __construct(
        protected ?int $connectTimeout = null,
        protected ?int $execTimeout = null,
        protected ?float $preflightTimeout = null,
        protected ?string $defaultKeyPath = null,
        protected ?string $defaultKeyPassphrase = null,
    ) {
        $this->connectTimeout ??= (int) config('clockwork.ssh.connect_timeout', 10);
        $this->execTimeout ??= (int) config('clockwork.ssh.exec_timeout', 30);
        $this->preflightTimeout ??= (float) config('clockwork.ssh.preflight_timeout', 2);
        $this->defaultKeyPath ??= (string) config('clockwork.ssh.default_key_path');
        $this->defaultKeyPassphrase ??= (string) config('clockwork.ssh.default_key_passphrase');
    }

    /**
     * Open an authenticated SSH session.
     *
     * Auth precedence:
     *   1. Per-server stored private key (if any).
     *   2. Local default key file (config: clockwork.ssh.default_key_path) — typical SpinupWP setup.
     *   3. Per-server stored password (rare — most SpinupWP boxes have PasswordAuthentication off).
     *
     * Throws on connect or auth failure with a message that lists which methods were tried.
     */
    public function connect(Server $server): SSH2
    {
        $methodsTried = [];
        $errors = [];

        if ($server->hostname === '' || $server->ssh_user === '') {
            throw new RuntimeException("Server #{$server->id} is missing hostname or ssh_user.");
        }

        if (
            preg_match('/[\r\n\0\s]/', $server->hostname)
            || str_contains($server->hostname, '://')
            || (
                filter_var($server->hostname, FILTER_VALIDATE_IP) === false
                && ! preg_match('/^[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?$/i', $server->hostname)
            )
        ) {
            throw new RuntimeException("Server #{$server->id} has an invalid hostname.");
        }

        $ssh = $this->openUnauthenticated($server);
        $this->verifyHostKey($server, $ssh);

        // Try per-server key.
        if ($server->ssh_private_key !== null && $server->ssh_private_key !== '') {
            $methodsTried[] = 'per-server key';
            $loggedIn = false;
            try {
                $key = PublicKeyLoader::load($server->ssh_private_key);
                $loggedIn = $ssh->login($server->ssh_user, $key);
                if (! $loggedIn) {
                    $errors[] = 'per-server key rejected';
                }
            } catch (\Throwable $e) {
                $errors[] = 'per-server key load failed: '.$e->getMessage();
            }
            if ($loggedIn) {
                $this->afterLogin($server, $ssh);

                return $ssh;
            }
        }

        // Try default local key.
        $defaultKey = $this->loadDefaultKey($errors);
        if ($defaultKey !== null) {
            $methodsTried[] = 'default key ('.$this->defaultKeyPath.')';
            if ($ssh->login($server->ssh_user, $defaultKey)) {
                $this->afterLogin($server, $ssh);

                return $ssh;
            }
            $errors[] = 'default key rejected by server';
        }

        // Try password.
        if ($server->ssh_password !== null && $server->ssh_password !== '') {
            $methodsTried[] = 'password';
            if ($ssh->login($server->ssh_user, $server->ssh_password)) {
                $this->afterLogin($server, $ssh);

                return $ssh;
            }
            $errors[] = 'password rejected (server may have PasswordAuthentication disabled)';
        }

        $tried = $methodsTried === [] ? 'no auth methods configured' : implode(' → ', $methodsTried);
        $detail = $errors === [] ? '' : ' Details: '.implode(' | ', $errors);

        throw new RuntimeException(
            "SSH login failed for {$server->ssh_user}@{$server->hostname}:{$server->ssh_port}. "
            ."Tried: {$tried}.{$detail}"
        );
    }

    /**
     * Run a single command and return stdout. Optional $timeoutSeconds extends
     * the per-read timeout for slow commands (e.g. wp core verify-checksums
     * has to SHA256 every WordPress core file and routinely exceeds the
     * 30-second default on small VPSes).
     */
    public function exec(Server $server, string $command, ?int $timeoutSeconds = null): string
    {
        $ssh = $this->connect($server);

        if ($timeoutSeconds !== null && $timeoutSeconds > 0) {
            $ssh->setTimeout($timeoutSeconds);
        }

        $output = $ssh->exec($command);

        $ssh->disconnect();

        return is_string($output) ? $output : '';
    }

    /**
     * Like exec(), but a command that runs out of time throws
     * SshCommandTimedOut instead of returning the output so far as if it had
     * finished, and a command phpseclib couldn't run at all throws too. For
     * callers that read "no output" as "nothing found".
     *
     * @throws SshCommandTimedOut
     * @throws RuntimeException
     */
    public function execChecked(Server $server, string $command, ?int $timeoutSeconds = null): string
    {
        $ssh = $this->connect($server);

        if ($timeoutSeconds !== null && $timeoutSeconds > 0) {
            $ssh->setTimeout($timeoutSeconds);
        }

        try {
            $output = $ssh->exec($command);
            $timedOut = $ssh->isTimeout();
        } finally {
            $ssh->disconnect();
        }

        if ($timedOut) {
            throw new SshCommandTimedOut('SSH command timed out after '.($timeoutSeconds ?? 'the default').'s.');
        }
        if (! is_string($output)) {
            throw new RuntimeException('SSH command could not be run.');
        }

        return $output;
    }

    /**
     * Lightweight connection test. Returns the username the server reports back
     * along with which auth method actually succeeded.
     *
     * @return array{ok: bool, message: string, whoami?: string, hostname?: string, auth?: string}
     */
    public function test(Server $server): array
    {
        $defaultKeyPath = $this->defaultKeyPath;
        $hasAnyAuth = $server->ssh_password
            || $server->ssh_private_key
            || ($defaultKeyPath !== '' && is_readable($defaultKeyPath));

        if (! $hasAnyAuth) {
            return [
                'ok' => false,
                'message' => 'No SSH credentials configured (no per-server key/password and no default key path).',
            ];
        }

        try {
            $ssh = $this->connect($server);
            $whoami = trim((string) $ssh->exec('whoami'));
            $hostname = trim((string) $ssh->exec('hostname'));
            $ssh->disconnect();

            $expected = $server->ssh_user;
            if ($whoami !== $expected) {
                return [
                    'ok' => false,
                    'message' => "Connected, but whoami returned '{$whoami}' (expected '{$expected}').",
                    'whoami' => $whoami,
                    'hostname' => $hostname,
                ];
            }

            return [
                'ok' => true,
                'message' => "Connected as {$whoami} on {$hostname}.",
                'whoami' => $whoami,
                'hostname' => $hostname,
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Run a script that needs the stored sudo password, as `bash -c`, and
     * return its combined output.
     *
     * The password is written to the remote process's stdin after the exec
     * request, never put in the command string: sshd runs the exec string as
     * `$SHELL -c "<string>"`, so anything in it sits in /proc/<pid>/cmdline,
     * readable by every local user (including each tenant's PHP) for as long
     * as the command runs. The script starts with `IFS= read -r CW_SUDO_PW`,
     * so `$CW_SUDO_PW` is an ordinary, unexported shell variable inside it and
     * reaches sudo through `printf`/`echo`, which are bash builtins and so
     * never appear in a process list either. $stdin (if any) follows the
     * password line for the script to read; then stdin is closed, so nothing
     * in the script can block waiting on it.
     *
     * A server whose SSH user needs no password gets an empty line; scripts
     * already try `sudo -n` first.
     */
    public function execPrivileged(Server $server, string $script, ?int $timeoutSeconds = null, bool $throwOnTimeout = false, string $stdin = ''): string
    {
        $ssh = $this->connect($server);

        try {
            return self::runPrivileged($ssh, $server->ssh_password, $script, $timeoutSeconds ?? (int) $this->execTimeout, $throwOnTimeout, $stdin);
        } finally {
            $ssh->disconnect();
        }
    }

    /**
     * Run `bash -c $script` with $stdin as its standard input, for data that
     * must not appear on a command line (database credentials, secrets).
     */
    public function execWithStdin(Server $server, string $script, string $stdin, ?int $timeoutSeconds = null, bool $throwOnTimeout = false): string
    {
        $ssh = $this->connect($server);

        try {
            return self::runWithStdin($ssh, 'bash -c '.escapeshellarg($script), $stdin, $timeoutSeconds ?? (int) $this->execTimeout, $throwOnTimeout);
        } finally {
            $ssh->disconnect();
        }
    }

    /**
     * execPrivileged() on a session the caller already holds (callers that
     * run several commands, or set their own timeout, on one connection).
     * Static so it works the same on any session, including test doubles.
     *
     * $timeoutSeconds is the whole run's budget, as with SSH2::exec(): when
     * it runs out the output so far is returned (or SshCommandTimedOut is
     * thrown when $throwOnTimeout is set).
     *
     * @throws SshCommandTimedOut
     * @throws RuntimeException when the command could not be started
     */
    public static function runPrivileged(SSH2 $ssh, ?string $sudoPassword, string $script, int $timeoutSeconds, bool $throwOnTimeout = false, string $stdin = ''): string
    {
        return self::runWithStdin(
            $ssh,
            'bash -c '.escapeshellarg(self::privilegedPreamble()."\n".$script),
            ((string) $sudoPassword)."\n".$stdin,
            $timeoutSeconds,
            $throwOnTimeout,
        );
    }

    /**
     * Exec $command on the session, write $stdin to it, close stdin, and
     * collect the output within $timeoutSeconds overall.
     *
     * @throws SshCommandTimedOut
     * @throws RuntimeException when the command could not be started
     */
    public static function runWithStdin(SSH2 $ssh, string $command, string $stdin, int $timeoutSeconds, bool $throwOnTimeout = false): string
    {
        // The session may be shared with later plain exec() calls (callers
        // run several commands on one connection). read() below shrinks the
        // session timeout to whatever is left of this command's budget, so
        // put the caller's timeout back afterwards; otherwise the next
        // exec() inherits a few seconds, is cut short, and phpseclib (which
        // never resets the exit status) reports the previous command's.
        $previousTimeout = $ssh->getTimeout();

        try {
            $deadline = microtime(true) + max(1, $timeoutSeconds);
            $ssh->setTimeout(max(1, $timeoutSeconds));

            // false = open the channel and send the exec request, but leave the
            // reading to us, so stdin can be written first.
            if ($ssh->exec($command, false) === false) {
                throw new RuntimeException('SSH command could not be run.');
            }

            if ($stdin !== '') {
                $ssh->write($stdin, SSH2::CHANNEL_EXEC);
            }
            $ssh->sendEOF(SSH2::CHANNEL_EXEC);

            $output = '';
            $timedOut = false;
            while (true) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0) {
                    $timedOut = true;
                    break;
                }
                // read() restarts its timer on every call; give it only what is
                // left of the overall budget.
                $ssh->setTimeout($remaining);
                $chunk = $ssh->read('', SSH2::READ_NEXT, SSH2::CHANNEL_EXEC);
                if (is_string($chunk)) {
                    $output .= $chunk;

                    continue;
                }
                // true = channel closed, or the read timed out.
                $timedOut = $ssh->isTimeout();
                break;
            }
        } finally {
            $ssh->setTimeout($previousTimeout);
        }

        if ($timedOut && $throwOnTimeout) {
            throw new SshCommandTimedOut('SSH command timed out after '.$timeoutSeconds.'s.');
        }

        return $output;
    }

    /**
     * Shell snippet (for a privileged script) that runs $command as $user
     * with the script's remaining stdin as the command's stdin.
     *
     * When sudo needs no password it hands its stdin straight to the
     * command; when it does, it reads exactly one line (byte by byte) for the
     * password and the command gets the rest. Asking `sudo -n` first keeps
     * the password line out of the command's input either way. $command is
     * inserted as-is and must already be shell-quoted.
     */
    public static function asUserWithStdin(string $user, string $command): string
    {
        $u = escapeshellarg($user);

        return "if sudo -n -u {$u} true 2>/dev/null; then sudo -n -u {$u} {$command}; "
            ."else { printf '%s\\n' \"\$CW_SUDO_PW\"; cat; } | sudo -S -p '' -u {$u} {$command}; fi";
    }

    /**
     * First line of every privileged script: merge stderr into stdout (the
     * output callers parse always included both), then take the password
     * from stdin.
     * `|| CW_SUDO_PW=` keeps a script running under `set -e` when stdin is
     * already at EOF.
     */
    public static function privilegedPreamble(): string
    {
        return 'exec 2>&1; IFS= read -r CW_SUDO_PW || CW_SUDO_PW=';
    }

    /**
     * Connect (TCP pre-flight + key exchange) without authenticating.
     */
    protected function openUnauthenticated(Server $server): SSH2
    {
        $port = $server->ssh_port ?: 22;

        // TCP pre-flight: when a server has been deleted at the cloud
        // provider (or firewalled into oblivion), phpseclib's connect can
        // still hang far past its $connectTimeout because the OS keeps
        // retrying the SYN against a black-holed route. PHP's
        // max_execution_time then kills the whole request before the
        // try/catch upstream can recover. A short fsockopen probe fails
        // fast in that case (~2s) and lets the upstream catch run.
        $this->preflight($server, $port);

        $ssh = $this->newSession($server->hostname, $port, (int) $this->connectTimeout);
        $ssh->setTimeout((int) $this->execTimeout);
        SshHostKey::configureSession($ssh, $server->ssh_host_key_type);

        return $ssh;
    }

    protected function preflight(Server $server, int $port): void
    {
        $preflightTimeout = $this->preflightTimeout;
        $preflight = @fsockopen($server->hostname, $port, $errno, $errstr, $preflightTimeout);
        if ($preflight === false) {
            throw new RuntimeException(
                "Cannot reach {$server->ssh_user}@{$server->hostname}:{$port} — TCP connect failed in {$preflightTimeout}s ({$errstr}). Server may be deleted, firewalled, or down."
            );
        }
        fclose($preflight);
    }

    protected function newSession(string $host, int $port, int $connectTimeout): SSH2
    {
        return new SSH2($host, $port, $connectTimeout);
    }

    /**
     * The host key this server is presenting right now, without logging in.
     * Used to show an admin what they are about to accept.
     */
    public function fetchHostKey(Server $server): SshHostKey
    {
        $ssh = $this->openUnauthenticated($server);

        try {
            return SshHostKey::presentedBy($ssh);
        } finally {
            $ssh->disconnect();
        }
    }

    /**
     * Trust on first use: a server with no recorded host key is pinned after
     * its first successful login (afterLogin); one with a recorded key must
     * present that same key before any credential is sent. A rebuilt server
     * is accepted again with `clockwork:ssh-accept-host-key`.
     */
    protected function verifyHostKey(Server $server, SSH2 $ssh): SshHostKey
    {
        $presented = SshHostKey::presentedBy($ssh);

        $pinned = $server->ssh_host_key_fingerprint;
        if ($pinned !== null && $pinned !== '' && ! $presented->matches($pinned)) {
            $ssh->disconnect();

            Log::warning('ssh.host_key_mismatch', [
                'server_id' => $server->id,
                'host' => $server->hostname,
                'pinned' => $pinned,
                'presented' => $presented->fingerprint,
            ]);

            throw new SshHostKeyMismatch(
                "SSH host key for server #{$server->id} ({$server->name}, {$server->hostname}) has changed: "
                ."expected {$server->ssh_host_key_type} {$pinned}, server presented {$presented->describe()}. "
                .'No credentials were sent. If the server was rebuilt or re-keyed, accept the new key with '
                ."`php artisan clockwork:ssh-accept-host-key {$server->id}`; otherwise treat this as a possible interception.",
                $pinned,
                $presented->fingerprint,
            );
        }

        return $presented;
    }

    protected function afterLogin(Server $server, SSH2 $ssh): void
    {
        // Belt and braces next to the cipher restriction in
        // SshHostKey::configureSession(): if phpseclib did reconnect during
        // login, the key it now reports must still be the pinned one.
        $presented = $this->verifyHostKey($server, $ssh);

        if ($server->ssh_host_key_fingerprint === null || $server->ssh_host_key_fingerprint === '') {
            $now = Carbon::now();
            $pinned = Server::query()
                ->whereKey($server->id)
                ->whereNull('ssh_host_key_fingerprint')
                ->update([
                    'ssh_host_key_fingerprint' => $presented->fingerprint,
                    'ssh_host_key_type' => $presented->type,
                    'ssh_host_key_pinned_at' => $now,
                ]);

            if ($pinned > 0) {
                Log::info('ssh.host_key_pinned', [
                    'server_id' => $server->id,
                    'host' => $server->hostname,
                    'fingerprint' => $presented->fingerprint,
                ]);
            }

            $server->ssh_host_key_fingerprint = $presented->fingerprint;
            $server->ssh_host_key_type = $presented->type;
            $server->ssh_host_key_pinned_at = $now;
            $server->syncOriginalAttributes(['ssh_host_key_fingerprint', 'ssh_host_key_type', 'ssh_host_key_pinned_at']);
        }

        $this->markOk($server);
    }

    protected function markOk(Server $server): void
    {
        // Cheap timestamp-only update — no events, no log spam.
        Server::query()
            ->whereKey($server->id)
            ->update(['last_ssh_ok_at' => Carbon::now()]);
    }

    protected function loadDefaultKey(array &$errors): mixed
    {
        $path = $this->defaultKeyPath;

        if ($path === '') {
            return null;
        }

        if (! EnvCredentialManager::isSafeSshKeyPath($path) || is_link($path) || ! is_file($path)) {
            $errors[] = "default key path rejected or not a regular file: {$path}";

            return null;
        }

        if (! is_readable($path)) {
            $errors[] = "default key path not readable: {$path}";

            return null;
        }

        try {
            $contents = file_get_contents($path);
            if ($contents === false) {
                $errors[] = "could not read default key: {$path}";

                return null;
            }

            $passphrase = $this->defaultKeyPassphrase;

            return $passphrase !== ''
                ? PublicKeyLoader::load($contents, $passphrase)
                : PublicKeyLoader::load($contents);
        } catch (\Throwable $e) {
            $errors[] = "default key load failed: {$e->getMessage()}";

            return null;
        }
    }
}
