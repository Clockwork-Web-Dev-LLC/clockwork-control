<?php

use App\Models\Server;
use App\Models\Site;
use App\Services\Sites\WpConfigConstantInjector;
use App\Services\Sites\WpConfigExtractor;
use App\Services\Ssh\SshClient;

/*
| The wp-config read and write scripts, run for real in a local shell
| against a temp directory (the SSH user is the site user here, so no sudo
| is involved). GNU `chmod --reference` is shimmed when the local chmod
| lacks it (macOS).
*/

function wpLocalRun(string $command, string $stdin = ''): string
{
    $shim = sys_get_temp_dir().'/cw-chmod-shim';
    if (! is_dir($shim)) {
        @mkdir($shim);
        file_put_contents($shim.'/chmod', <<<'SH'
#!/bin/sh
case "$1" in --reference=*)
  ref=${1#--reference=}; shift; [ "$1" = "--" ] && shift
  mode=$(stat -c %a "$ref" 2>/dev/null || stat -f %Lp "$ref"); exec /bin/chmod "$mode" "$@";;
esac
exec /bin/chmod "$@"
SH);
        chmod($shim.'/chmod', 0755);
    }

    $proc = proc_open(['/bin/sh', '-c', $command], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => $shim.':/usr/bin:/bin']);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    proc_close($proc);

    return $out;
}

function wpLocalSsh(): SshClient
{
    return new class extends SshClient
    {
        public function __construct()
        {
            parent::__construct(1, 1, 1.0, '', '');
        }

        public function exec(Server $server, string $command, ?int $timeoutSeconds = null): string
        {
            return wpLocalRun($command);
        }

        public function execWithStdin(Server $server, string $script, string $stdin, ?int $timeoutSeconds = null, bool $throwOnTimeout = false): string
        {
            return wpLocalRun('bash -c '.escapeshellarg($script), $stdin);
        }
    };
}

function wpLocalSite(string $root): Site
{
    $user = get_current_user();
    $server = Server::factory()->create(['ssh_user' => $user, 'ssh_password' => null]);

    return Site::factory()->create([
        'server_id' => $server->id,
        'site_user' => $user,
        'wp_path' => $root.'/files',
        'domain' => 'local-shell.example.com',
    ]);
}

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/cw-wpconfig-'.bin2hex(random_bytes(4));
    mkdir($this->root.'/files', 0755, true);
    file_put_contents($this->root.'/files/wp-config.php', "<?php\ndefine( 'DB_PASSWORD', 'pw' );\nrequire_once ABSPATH . 'wp-settings.php';\n");
    chmod($this->root.'/files/wp-config.php', 0640);
    // A backup left behind by an older version of the injector.
    file_put_contents($this->root.'/files/wp-config.php.clockwork-bak', 'old copy');
});

afterEach(function () {
    exec('rm -rf '.escapeshellarg($this->root));
});

it('injects the constant, keeps the mode, and leaves no backup or temp file behind', function () {
    $site = wpLocalSite($this->root);
    $ssh = wpLocalSsh();
    $injector = new WpConfigConstantInjector($ssh, new WpConfigExtractor($ssh));

    expect($injector->ensureDefined($site, 'CLOCKWORK_TEST_FLAG', true))->toBeTrue();

    $contents = file_get_contents($this->root.'/files/wp-config.php');
    expect($contents)->toContain("define('CLOCKWORK_TEST_FLAG', true);")
        ->and(substr(sprintf('%o', fileperms($this->root.'/files/wp-config.php')), -4))->toBe('0640')
        ->and(array_values(array_diff(scandir($this->root.'/files'), ['.', '..'])))->toBe(['wp-config.php']);

    // Idempotent second run.
    expect($injector->ensureDefined($site, 'CLOCKWORK_TEST_FLAG', true))->toBeFalse();
});

it('reads a wp-config.php symlinked one level up, but refuses one pointing elsewhere', function () {
    $site = wpLocalSite($this->root);
    $extractor = new WpConfigExtractor(wpLocalSsh());

    rename($this->root.'/files/wp-config.php', $this->root.'/wp-config.php');
    symlink('../wp-config.php', $this->root.'/files/wp-config.php');
    expect($extractor->readWpConfig($site, $this->root.'/files/wp-config.php'))->toContain("'DB_PASSWORD'");

    $other = $this->root.'-other';
    mkdir($other);
    file_put_contents($other.'/wp-config.php', "<?php define('DB_PASSWORD', 'someone-else');");
    unlink($this->root.'/files/wp-config.php');
    symlink($other.'/wp-config.php', $this->root.'/files/wp-config.php');

    try {
        expect(fn () => $extractor->readWpConfig($site, $this->root.'/files/wp-config.php'))
            ->toThrow(RuntimeException::class, 'outside the site');
    } finally {
        exec('rm -rf '.escapeshellarg($other));
    }
});
