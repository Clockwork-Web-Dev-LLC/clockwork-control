<?php

use App\Http\Controllers\InstallerController;
use App\Http\Middleware\EnforceInstallerGate;
use Illuminate\Support\Facades\Schema;

/*
 * With storage/installed missing and the database unreachable the gate
 * cannot tell an installed app from a fresh checkout, so it must not hand
 * the unauthenticated installer to whoever asks first.
 */

function installerFailClosedBreakDatabase(): void
{
    // Every query the gate makes goes through Schema::hasTable first; make
    // it fail the way a refused MySQL connection does.
    Schema::shouldReceive('hasTable')->andThrow(new RuntimeException('SQLSTATE[HY000] [2002] Connection refused'));
}

beforeEach(function () {
    EnforceInstallerGate::fake(null);
    EnforceInstallerGate::$ignoreUnitTestBypass = true;
    @unlink(EnforceInstallerGate::sentinelPath());
    @unlink(EnforceInstallerGate::reopenTokenPath());
});

afterEach(function () {
    EnforceInstallerGate::$ignoreUnitTestBypass = false;
    EnforceInstallerGate::fake(null);
    @unlink(EnforceInstallerGate::sentinelPath());
});

it('keeps the installer locked when an installed app loses its database', function () {
    config(['database.connections.mysql.password' => 'configured-db-password']);
    installerFailClosedBreakDatabase();

    expect(EnforceInstallerGate::databaseState())->toBe(EnforceInstallerGate::DB_UNREACHABLE);

    $this->get('/install')->assertStatus(503)->assertSee('cannot reach its database');
    $this->get('/install/database')->assertStatus(503);
    $this->get('/login')->assertStatus(503);
    expect(file_exists(EnforceInstallerGate::sentinelPath()))->toBeFalse();
});

it('still opens the installer for a fresh checkout whose database is not set up yet', function () {
    config(['database.connections.mysql.password' => '', 'session.driver' => 'array', 'cache.default' => 'array']);
    installerFailClosedBreakDatabase();

    $this->get('/install')->assertOk();
});

it('lets an operator who reopened the installer from the CLI through', function () {
    config(['database.connections.mysql.password' => 'configured-db-password']);
    installerFailClosedBreakDatabase();
    file_put_contents(EnforceInstallerGate::reopenTokenPath(), 'reopen-token-for-tests');

    try {
        $this->get('/install?reopen_token=reopen-token-for-tests')->assertOk();
    } finally {
        @unlink(EnforceInstallerGate::reopenTokenPath());
    }
});

describe('installer secrets', function () {
    beforeEach(function () {
        EnforceInstallerGate::$ignoreUnitTestBypass = false;
        EnforceInstallerGate::fake(false);
    });

    it('never echoes the stored Google client secret', function () {
        config(['services.google.client_id' => 'id-123.apps.example', 'services.google.client_secret' => 'GOCSPX-stored-secret-value']);

        $this->get(route('install.google'))
            ->assertOk()
            ->assertDontSee('GOCSPX-stored-secret-value')
            ->assertSee('Currently set');
    });

    it('keeps the stored Google secret when the field is left blank', function () {
        config(['services.google.client_secret' => 'GOCSPX-stored-secret-value']);

        $this->post(route('install.google.save'), ['client_id' => 'id-123.apps.example', 'client_secret' => ''])
            ->assertRedirect(route('install.admin'));

        expect(session('install.wizard.google.client_secret'))->toBe('GOCSPX-stored-secret-value');
    });

    it('keeps the existing mail and database passwords when re-run with blank fields', function () {
        config([
            'mail.mailers.smtp.password' => 'existing-mail-password',
            'database.connections.mysql.password' => 'existing-db-password',
        ]);

        $this->get(route('install.mail'))->assertOk()->assertDontSee('existing-mail-password');

        $this->post(route('install.mail.save'), [
            'mailer' => 'smtp',
            'host' => 'smtp.example.com',
            'port' => 587,
            'username' => 'mailer',
            'password' => '',
            'from_address' => 'noreply@example.com',
            'from_name' => 'Acme Corp',
        ])->assertRedirect(route('install.google'));
        expect(session('install.wizard.mail.password'))->toBe('existing-mail-password');

        $this->get(route('install.database'))->assertOk()->assertDontSee('existing-db-password');

        $this->post(route('install.database.save'), [
            'host' => '127.0.0.1',
            'port' => 3306,
            'database' => 'clockwork',
            'username' => 'clockwork',
            'password' => '',
        ])->assertRedirect(route('install.app'));
        expect(session('install.wizard.database.password'))->toBe('existing-db-password');
    });

    it('checks for the PHP version composer.json requires', function () {
        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true);
        preg_match('/(\d+\.\d+)/', (string) $composer['require']['php'], $m);

        expect(InstallerController::MIN_PHP_VERSION)->toStartWith($m[1].'.');
    });
});
