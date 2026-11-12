<?php

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\RendersAuthenticatedPages;

uses(RendersAuthenticatedPages::class);

describe('show (GET /login)', function () {
    it('renders the login page for a guest with active auth providers', function () {
        // LoginController only lists providers whose isConfigured() is true —
        // a registered-but-uncredentialed module (the real default state)
        // would otherwise render a button that fails when clicked.
        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-client-secret',
            'services.github.client_id' => 'test-client-id',
            'services.github.client_secret' => 'test-client-secret',
        ]);
        config([
            'services.microsoft.client_id' => 'test-client-id',
            'services.microsoft.client_secret' => 'test-client-secret',
        ]);

        $response = $this->get(route('login'));

        $response->assertOk()
            ->assertSee('Sign in with Google')
            ->assertSee('Sign in with GitHub')
            ->assertSee('Sign in with Microsoft');
    });

    it('hides a provider from the login page when it has no credentials configured', function () {
        config(['services.google.client_id' => null, 'services.google.client_secret' => null]);
        config(['services.github.client_id' => null, 'services.github.client_secret' => null]);

        $response = $this->get(route('login'));

        $response->assertOk()->assertDontSee('Sign in with Google')->assertDontSee('Sign in with GitHub');
    });

    it('redirects an already-authenticated user to the dashboard', function () {
        $this->mockIssueCounterZero();

        $response = $this->actingAs(User::factory()->create())->get(route('login'));

        $response->assertRedirect(route('dashboard'));
    });

    it('surfaces a login_denial flash message on the page', function () {
        $response = $this->withSession(['login_denial' => 'nope@example.com is not on the team.'])
            ->get(route('login'));

        $response->assertOk()->assertSee('nope@example.com is not on the team.');
    });
});

describe('logout (POST /logout)', function () {
    it('redirects unauthenticated requests away', function () {
        $response = $this->post(route('logout'));

        $response->assertRedirect(route('login'));
    });

    it('logs the user out and invalidates the session', function () {
        $this->mockIssueCounterZero();
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post(route('logout'));

        $response->assertRedirect(route('login'))
            ->assertSessionHas('login_status', 'You have been signed out.');

        $this->assertGuest();

        // A subsequent authenticated-only request should now be redirected to login.
        $followUp = $this->get(route('dashboard'));
        $followUp->assertRedirect(route('login'));
    });
});

describe('login (POST /login)', function () {
    it('authenticates an active user with valid email and password', function () {
        $this->mockIssueCounterZero();
        $user = User::factory()->create([
            'email' => 'karena@example.com',
            'password' => 'secret1234',
            'revoked_at' => null,
        ]);

        $response = $this->post(route('login.attempt'), [
            'email' => 'karena@example.com',
            'password' => 'secret1234',
        ]);

        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
        expect($user->fresh()->last_login_at)->not->toBeNull();
    });

    it('authenticates with case-insensitive and trimmed email', function () {
        $this->mockIssueCounterZero();
        $user = User::factory()->create([
            'email' => 'karena@example.com',
            'password' => 'secret1234',
            'revoked_at' => null,
        ]);

        $response = $this->post(route('login.attempt'), [
            'email' => '  KaReNa@Example.com  ',
            'password' => 'secret1234',
        ]);

        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
    });

    it('sets remember cookie when remember is checked', function () {
        $this->mockIssueCounterZero();
        $user = User::factory()->create([
            'email' => 'karena@example.com',
            'password' => 'secret1234',
            'revoked_at' => null,
        ]);

        $response = $this->post(route('login.attempt'), [
            'email' => 'karena@example.com',
            'password' => 'secret1234',
            'remember' => '1',
        ]);

        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
        $response->assertCookie(Auth::guard()->getRecallerName());
    });

    it('rejects invalid password', function () {
        User::factory()->create([
            'email' => 'karena@example.com',
            'password' => 'secret1234',
        ]);

        $response = $this->from(route('login'))->post(route('login.attempt'), [
            'email' => 'karena@example.com',
            'password' => 'wrong-password',
        ]);

        $response->assertRedirect(route('login'))
            ->assertSessionHas('login_denial', 'Invalid email or password.');
        $this->assertGuest();
    });

    it('rejects unknown email without leaking existence', function () {
        $response = $this->from(route('login'))->post(route('login.attempt'), [
            'email' => 'nobody@example.com',
            'password' => 'some-password',
        ]);

        $response->assertRedirect(route('login'))
            ->assertSessionHas('login_denial', 'Invalid email or password.');
        $this->assertGuest();
    });

    it('rejects revoked user even with valid password', function () {
        User::factory()->create([
            'email' => 'revoked@example.com',
            'password' => 'secret1234',
            'revoked_at' => now(),
        ]);

        $response = $this->from(route('login'))->post(route('login.attempt'), [
            'email' => 'revoked@example.com',
            'password' => 'secret1234',
        ]);

        // Same message as a wrong password: the login form must not reveal
        // which addresses have (revoked) accounts.
        $response->assertRedirect(route('login'))
            ->assertSessionHas('login_denial', 'Invalid email or password.');
        $this->assertGuest();
    });

    it('gives an SSO-only account the same generic failure as everyone else', function () {
        User::factory()->create([
            'email' => 'oauthonly@example.com',
            'password' => null,
            'revoked_at' => null,
        ]);

        $response = $this->from(route('login'))->post(route('login.attempt'), [
            'email' => 'oauthonly@example.com',
            'password' => 'any-password',
        ]);

        $response->assertRedirect(route('login'))
            ->assertSessionHas('login_denial', 'Invalid email or password.');
        $this->assertGuest();
    });

    it('runs a password hash check even when the email is unknown', function () {
        expect(Cache::has('auth.login.timing_hash'))->toBeFalse();

        $this->from(route('login'))->post(route('login.attempt'), [
            'email' => 'nobody@example.com',
            'password' => 'whatever-password',
        ])->assertSessionHas('login_denial', 'Invalid email or password.');

        // The unknown-address path checked the password against the
        // throwaway bcrypt hash instead of returning straight away.
        expect(Hash::info((string) Cache::get('auth.login.timing_hash'))['algoName'])->toBe('bcrypt');
    });

    it('throttles login attempts after 5 failures within one minute', function () {
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('login.attempt'), [
                'email' => 'baduser@example.com',
                'password' => 'wrongpass',
            ]);
        }

        $response = $this->post(route('login.attempt'), [
            'email' => 'baduser@example.com',
            'password' => 'wrongpass',
        ]);

        $response->assertStatus(429);
    });
});
