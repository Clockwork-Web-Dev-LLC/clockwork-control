<?php

/**
 * SAFETY NOTE — read before touching this file.
 *
 * MaintenanceController::downloadBackup() calls the raw, unqualified
 * passthru() to pipe a REAL `mysqldump ... | gzip` straight to the response
 * body. This suite must never let that reach the real global passthru()
 * (no mysqldump binary is guaranteed in CI, and even if there were, we don't
 * want a test suite shelling out to dump a real database).
 *
 * Technique (same one already proven in
 * tests/Feature/Console/EnsureQueueWorkerTest.php): PHP resolves an
 * unqualified function call inside a namespaced file by first looking for a
 * function of that name in the CURRENT namespace, falling back to the
 * global one only if none exists. MaintenanceController.php calls
 * passthru() unqualified inside `namespace App\Http\Controllers`, so
 * declaring our own App\Http\Controllers\passthru() below shadows it for
 * every call site in that class.
 *
 * index() separately runs a MySQL-only `information_schema.tables` query
 * via DB::connection()->selectOne(...) (same class of problem
 * RendersAuthenticatedPages solves for IssueCounter::total(), just not
 * wired into that trait) — sqlite (the test DB) has no information_schema,
 * so that call is mocked per-test with DB::partialMock() rather than left
 * to hit the real facade.
 */

namespace App\Http\Controllers {
    function passthru(string $command, &$result_code = null)
    {
        $GLOBALS['__maint_passthru_calls'][] = $command;
        echo $GLOBALS['__maint_passthru_output'] ?? '';
        $result_code = 0;
    }
}

namespace {

    use App\Models\ActionLog;
    use App\Models\User;
    use App\Services\Maintenance\DatabaseDumper;
    use App\Support\Settings;
    use Illuminate\Support\Facades\DB;
    use Tests\Concerns\RendersAuthenticatedPages;

    uses(RendersAuthenticatedPages::class);

    function maintResetPassthruFixtures(): void
    {
        $GLOBALS['__maint_passthru_calls'] = [];
        $GLOBALS['__maint_passthru_output'] = '';
    }

    describe('MaintenanceController', function () {
        beforeEach(function () {
            $this->mockIssueCounterZero();
            maintResetPassthruFixtures();
        });

        it('redirects guests to login for both maintenance routes', function () {
            $this->get(route('settings.maintenance.index'))->assertRedirect(route('login'));
            $this->get(route('settings.maintenance.backup'))->assertRedirect(route('login'));
        });

        it('renders the maintenance index with DB info and an approximate size', function () {
            DB::partialMock()
                ->shouldReceive('connection')
                ->andReturn(tap(Mockery::mock(), function ($conn) {
                    $conn->shouldReceive('selectOne')->once()->andReturn((object) ['total' => 52428800]); // 50MB
                }));

            $response = $this->actingAs(User::factory()->create())
                ->get(route('settings.maintenance.index'));

            $response->assertOk()
                ->assertSee('System &amp; Workspace', false)
                ->assertSee('Database Maintenance')
                ->assertSee('Database backup')
                ->assertSee('50.0 MB')
                ->assertSee('Anonymous usage telemetry')
                ->assertSee('Managed Sites')
                ->assertSee('Connected Servers')
                ->assertSee('Active Modules')
                ->assertSee('Zero-Knowledge Guarantee');
        });

        it('displays disabled telemetry banner and payload inspector when telemetry is disabled', function () {
            app(Settings::class)->put('telemetry.enabled', false);

            DB::partialMock()
                ->shouldReceive('connection')
                ->andReturn(tap(Mockery::mock(), function ($conn) {
                    $conn->shouldReceive('selectOne')->once()->andReturn((object) ['total' => 1048576]);
                }));

            $response = $this->actingAs(User::factory()->create())
                ->get(route('settings.maintenance.index'));

            $response->assertOk()
                ->assertSee('Telemetry is currently off')
                ->assertSee('Re-enable Telemetry')
                ->assertSee('sites_count_bucket')
                ->assertSee('servers_count_bucket')
                ->assertSee('modules_enabled')
                ->assertSee('module_site_count_buckets')
                ->assertSee('module_server_count_buckets')
                ->assertDontSee('hosting_provider_mix');
        });

        it('streams the gzipped dump from DatabaseDumper and logs the download', function () {
            $this->mock(DatabaseDumper::class)
                ->shouldReceive('streamGzipped')->once()
                ->andReturnUsing(function () {
                    echo "\x1f\x8b-fake-gzip-bytes";
                });

            $response = $this->actingAs(User::factory()->create())
                ->get(route('settings.maintenance.backup'));

            $response->assertOk();
            $response->assertHeader('Content-Type', 'application/gzip');
            expect($response->headers->get('Cache-Control'))->toContain('no-store');
            expect($response->headers->get('Content-Disposition'))
                ->toContain('attachment')
                ->toContain('.sql.gz');
            expect($response->streamedContent())->toBe("\x1f\x8b-fake-gzip-bytes");

            // The old shell pipeline is gone entirely.
            expect($GLOBALS['__maint_passthru_calls'])->toBe([]);

            $log = ActionLog::query()->where('action_type', ActionLog::TYPE_BACKUP_DOWNLOADED)->first();
            expect($log)->not->toBeNull()
                ->and($log->ok)->toBeTrue();
        });

        it('keeps the database password out of the dump command line', function () {
            $cmd = (new DatabaseDumper)->command([
                'username' => 'clockwork', 'host' => '127.0.0.1', 'port' => 3306,
                'database' => 'clockwork', 'password' => 'db-pass-fixture',
            ]);

            expect(implode(' ', $cmd['argv']))->not->toContain('db-pass-fixture')
                ->and($cmd['argv'][0])->toBe('mysqldump')
                ->and($cmd['env']['MYSQL_PWD'])->toBe('db-pass-fixture');
        });

        it('runs mysqldump without a shell and gzips its output in PHP', function () {
            $bin = sys_get_temp_dir().'/cw-dump-'.bin2hex(random_bytes(4));
            mkdir($bin);
            file_put_contents($bin.'/mysqldump', "#!/bin/sh\nprintf 'dump of %s with %s' \"\$8\" \"\$MYSQL_PWD\"\n");
            chmod($bin.'/mysqldump', 0755);
            $oldPath = getenv('PATH');
            putenv('PATH='.$bin.':'.$oldPath);

            try {
                ob_start();
                (new DatabaseDumper)->streamGzipped([
                    'username' => 'u', 'host' => 'h', 'port' => 1, 'database' => 'db name', 'password' => 'p w',
                ]);
                $gz = ob_get_clean();
            } finally {
                putenv('PATH='.$oldPath);
                exec('rm -rf '.escapeshellarg($bin));
            }

            expect(gzdecode($gz))->toBe('dump of db name with p w');
        });

        it('forbids operators from downloading the database backup', function () {
            $this->actingAs(User::factory()->operator()->create())
                ->get(route('settings.maintenance.backup'))
                ->assertForbidden();

            expect($GLOBALS['__maint_passthru_calls'])->toBe([]);
        });
    });

}
