<?php

use App\Http\Controllers\Auth\DevLoginController;
use App\Http\Middleware\EnforceInstallerGate;
use App\Models\User;
use Illuminate\Http\Request;
use Tests\Concerns\RendersAuthenticatedPages;

uses(RendersAuthenticatedPages::class);

describe('DevLoginController', function () {
    it('404s in local env on loopback unless dev login is explicitly enabled', function () {
        EnforceInstallerGate::fake(true);
        $this->app['env'] = 'local';
        config(['clockwork.dev_login_enabled' => false]);
        User::factory()->create();

        $this->withServerVariables([
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'localhost',
        ])->get(route('dev-login'))->assertNotFound();
        $this->assertGuest();

        $this->app['env'] = 'testing';
    });

    it('404s when APP_ENV is not local', function () {
        $this->get(route('dev-login'))->assertNotFound();
    });

    it('404s in local env when no active user exists', function () {
        // Setting env to local turns off Application::runningUnitTests(), which
        // would otherwise make EnforceInstallerGate treat every test as installed.
        // Without a sentinel + active user, the gate 302s to /install before
        // DevLoginController runs — that is the CI 302 this test kept hitting.
        EnforceInstallerGate::fake(true);
        $this->app['env'] = 'local';
        config(['clockwork.dev_login_enabled' => true]);
        User::factory()->create();
        User::query()->update(['revoked_at' => now()]);

        $this->withServerVariables([
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'localhost',
        ])->get(route('dev-login'))->assertNotFound();

        $this->app['env'] = 'testing';
    });

    it('logs in the first active user on loopback when APP_ENV is local', function () {
        EnforceInstallerGate::fake(true);
        $this->app['env'] = 'local';
        config(['clockwork.dev_login_enabled' => true]);
        $this->mockIssueCounterZero();

        $user = User::factory()->create(['email' => 'dev@example.com']);
        User::factory()->create()->forceFill(['revoked_at' => now()])->save();

        $response = $this->withServerVariables([
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'localhost',
        ])->get(route('dev-login'));

        $response->assertRedirect(route('settings.companion.index'));
        $this->assertAuthenticatedAs($user);

        $this->app['env'] = 'testing';
    });

    it('ignores an external redirect query on loopback local login', function () {
        EnforceInstallerGate::fake(true);
        $this->app['env'] = 'local';
        config(['clockwork.dev_login_enabled' => true]);
        $this->mockIssueCounterZero();
        User::factory()->create();

        $response = $this->withServerVariables([
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'localhost',
        ])->get(route('dev-login', ['redirect' => 'https://evil.example/phish']));

        $response->assertRedirect(route('settings.companion.index'));

        $this->app['env'] = 'testing';
    });

    it('ignores an encoded protocol-relative redirect on loopback local login', function () {
        EnforceInstallerGate::fake(true);
        $this->app['env'] = 'local';
        config(['clockwork.dev_login_enabled' => true]);
        $this->mockIssueCounterZero();
        User::factory()->create();

        $response = $this->withServerVariables([
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'localhost',
        ])->get(route('dev-login', ['redirect' => '/%2f%2fevil.example/phish']));

        $response->assertRedirect(route('settings.companion.index'));

        $this->app['env'] = 'testing';
    });

    it('does not treat a public host as loopback', function () {
        $request = Request::create('http://clockwork.example/dev-login', 'GET', server: [
            'REMOTE_ADDR' => '203.0.113.10',
            'HTTP_HOST' => 'clockwork.example',
        ]);

        expect(DevLoginController::isLoopbackRequest($request))->toBeFalse();
    });

    it('accepts localhost on 127.0.0.1', function () {
        $request = Request::create('http://localhost/dev-login', 'GET', server: [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'localhost',
        ]);

        expect(DevLoginController::isLoopbackRequest($request))->toBeTrue();
    });

    it('rejects proxied requests carrying X-Forwarded-For', function () {
        $request = Request::create('http://localhost/dev-login', 'GET', server: [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'localhost',
            'HTTP_X_FORWARDED_FOR' => '192.168.1.100',
        ]);

        expect(DevLoginController::isLoopbackRequest($request))->toBeFalse();
    });

    it('rejects proxied requests carrying X-Forwarded-Host', function () {
        $request = Request::create('http://localhost/dev-login', 'GET', server: [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'localhost',
            'HTTP_X_FORWARDED_HOST' => 'lan.example.com',
        ]);

        expect(DevLoginController::isLoopbackRequest($request))->toBeFalse();
    });
});
