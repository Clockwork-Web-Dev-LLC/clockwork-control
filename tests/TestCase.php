<?php

namespace Tests;

use App\Services\Process\DetachedShell;
use App\Support\SsrfGuard;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Process;

abstract class TestCase extends BaseTestCase
{
    /** @var array{env: array<string, mixed>, server: array<string, mixed>, getenv: array<string, string>} */
    private array $processEnvironment;

    protected function setUp(): void
    {
        // The installer and credential writers update the running process
        // (putenv, $_ENV, $_SERVER) so a saved value is live at once. In a
        // test that leaks into every later test in the same worker: a
        // written APP_URL=https://… made unrelated requests "secure", and a
        // written Hetzner token made unrelated imports call the real API.
        // Put the process environment back exactly as it was after each test.
        $this->processEnvironment = ['env' => $_ENV, 'server' => $_SERVER, 'getenv' => getenv()];

        parent::setUp();

        // Every outbound domain/IP fetch this app makes (RDAP lookups, SEO
        // robots.txt/homepage checks) resolves DNS itself first as an SSRF
        // mitigation (see App\Support\SsrfGuard) — fake it here so no
        // Feature test ever depends on real network access or a given test
        // domain actually being registered. Tests exercising the guard's
        // real rejection logic live in tests/Unit/Support/SsrfGuardTest.php,
        // which never boots the app and is unaffected by this.
        SsrfGuard::fake();

        Process::preventStrayProcesses();
        Process::fake([
            'git *' => Process::result(output: 'main', exitCode: 0),
        ]);

        // BackgroundArtisan launches detached `php artisan` jobs through a raw
        // exec() that Process::fake() can't see. Swallow them so no Feature
        // test can start a real background process; tests that assert the
        // launched command mock DetachedShell or BackgroundArtisan themselves.
        $this->instance(DetachedShell::class, new class extends DetachedShell
        {
            public function run(string $command): void {}
        });
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $before = $this->processEnvironment['getenv'];
        foreach (getenv() as $key => $value) {
            if (! array_key_exists($key, $before)) {
                putenv((string) $key);
            } elseif ($before[$key] !== $value) {
                putenv($key.'='.$before[$key]);
            }
        }
        foreach ($before as $key => $value) {
            if (getenv((string) $key) === false) {
                putenv($key.'='.$value);
            }
        }
        $_ENV = $this->processEnvironment['env'];
        $_SERVER = $this->processEnvironment['server'];
    }
}
