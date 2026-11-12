<?php

use App\Installer\InstallerEnvWriter;
use App\Support\EnvCredentialManager;
use App\Support\EnvFileWriter;

/*
| .env writes replace the file in one step (temp file + rename) under one
| lock for the whole read-modify-write, so concurrent saves do not drop each
| other's keys and a reader never sees a half-written file.
*/

function atomicEnvTempDir(): string
{
    $dir = sys_get_temp_dir().'/clockwork-env-atomic-'.bin2hex(random_bytes(4));
    mkdir($dir, 0700);

    return $dir;
}

function atomicEnvCleanup(string $dir): void
{
    foreach (glob($dir.'/{,.}*', GLOB_BRACE) ?: [] as $file) {
        if (is_file($file) || is_link($file)) {
            @unlink($file);
        }
    }
    @rmdir($dir);
}

// Both writers also update the running process (putenv, $_ENV, $_SERVER and
// config) so the change is live at once. Laravel's env() reads $_SERVER and
// $_ENV before getenv(), so clearing only putenv() left a Hetzner token
// visible to every later test in the same process, which then made real
// requests to the Hetzner API.
afterEach(function () {
    foreach (['CLOCKWORK_HETZNER_TOKEN', 'A', 'APP_NAME'] as $key) {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
    }
    config(['clockwork.hetzner.token' => null]);
});

it('replaces .env with a new file instead of truncating it in place, for both writers', function (string $writer) {
    $dir = atomicEnvTempDir();
    $path = $dir.'/.env';
    file_put_contents($path, "APP_NAME=Testing\nCLOCKWORK_HETZNER_TOKEN=old\n");
    $inodeBefore = fileinode($path);
    // A reader that opened the file before the save keeps reading the old,
    // complete contents rather than a truncated one.
    $openBefore = fopen($path, 'r');

    $ok = $writer === 'credentials'
        ? (new EnvCredentialManager($path))->writeEnv('CLOCKWORK_HETZNER_TOKEN', 'new value')
        : (new InstallerEnvWriter($path))->writeMany(['CLOCKWORK_HETZNER_TOKEN' => 'new value']);

    clearstatcache();
    expect($ok)->toBeTrue();
    expect(fileinode($path))->not->toBe($inodeBefore);
    expect(stream_get_contents($openBefore))->toBe("APP_NAME=Testing\nCLOCKWORK_HETZNER_TOKEN=old\n");
    expect(file_get_contents($path))->toBe("APP_NAME=Testing\nCLOCKWORK_HETZNER_TOKEN=\"new value\"\n");
    expect(fileperms($path) & 0777)->toBe(0600);
    expect(glob($dir.'/.env.tmp.*'))->toBe([]);

    fclose($openBefore);
    // The writers also set $_ENV/$_SERVER; clear all three, or every later
    // test in this process sees a Hetzner token configured.
    putenv('CLOCKWORK_HETZNER_TOKEN');
    unset($_ENV['CLOCKWORK_HETZNER_TOKEN'], $_SERVER['CLOCKWORK_HETZNER_TOKEN']);
    atomicEnvCleanup($dir);
})->with(['credentials', 'installer']);

it('removes a key the same way', function () {
    $dir = atomicEnvTempDir();
    $path = $dir.'/.env';
    file_put_contents($path, "A=1\nCLOCKWORK_HETZNER_TOKEN=old\n");
    $inodeBefore = fileinode($path);

    expect((new EnvCredentialManager($path))->removeEnv('CLOCKWORK_HETZNER_TOKEN'))->toBeTrue();

    clearstatcache();
    expect(fileinode($path))->not->toBe($inodeBefore);
    expect(file_get_contents($path))->toBe("A=1\nCLOCKWORK_HETZNER_TOKEN=\n");
    expect((new EnvCredentialManager($path))->removeEnv('NOT_PRESENT'))->toBeTrue();

    atomicEnvCleanup($dir);
});

it('writes through a symlinked .env to the shared file instead of replacing the link', function () {
    $dir = atomicEnvTempDir();
    file_put_contents($dir.'/shared.env', "A=1\n");
    symlink($dir.'/shared.env', $dir.'/.env');

    expect(EnvFileWriter::update($dir.'/.env', fn (string $c) => $c."B=2\n"))->toBeTrue();

    expect(is_link($dir.'/.env'))->toBeTrue();
    expect(file_get_contents($dir.'/shared.env'))->toBe("A=1\nB=2\n");

    atomicEnvCleanup($dir);
});

it('leaves the file untouched when the change is abandoned', function () {
    $dir = atomicEnvTempDir();
    file_put_contents($dir.'/.env', "A=1\n");

    expect(EnvFileWriter::update($dir.'/.env', fn () => null))->toBeFalse();
    expect(file_get_contents($dir.'/.env'))->toBe("A=1\n");

    atomicEnvCleanup($dir);
});

it('does not lose updates when several processes save at once', function () {
    $dir = atomicEnvTempDir();
    $path = $dir.'/.env';
    file_put_contents($path, "A=1\n");

    $autoload = base_path('vendor/autoload.php');
    $processes = [];
    foreach (range(1, 6) as $i) {
        // Each child reads, waits long enough for the others to read the
        // same contents, then appends its own key.
        $code = sprintf(
            'require %s; App\Support\EnvFileWriter::update(%s, function ($c) { usleep(150000); return $c . "KEY_%d=%d\n"; });',
            var_export($autoload, true),
            var_export($path, true),
            $i,
            $i,
        );
        $processes[] = proc_open([PHP_BINARY, '-r', $code], [], $pipes);
    }
    foreach ($processes as $process) {
        proc_close($process);
    }

    $contents = file_get_contents($path);
    foreach (range(1, 6) as $i) {
        expect($contents)->toContain("KEY_{$i}={$i}\n");
    }

    atomicEnvCleanup($dir);
});
