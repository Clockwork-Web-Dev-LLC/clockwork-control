<?php

namespace Tests\Feature\Companion;

use App\Console\Commands\CompanionTlsCheck;
use App\Models\ActionLog;
use App\Models\Site;
use App\Models\User;
use App\Services\Companion\ClockworkCompanionClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/*
|--------------------------------------------------------------------------
| TLS certificate verification on Companion calls
|--------------------------------------------------------------------------
|
| The request signature authenticates Control to the site. Nothing
| authenticates the site's response to Control except its TLS certificate,
| and those responses carry credentials (a rotated secret, SSO login links).
| Verification is therefore on by default, with a per-site exemption for an
| origin whose certificate chain is incomplete.
*/

function tlsCheckedCompanionSite(array $attributes = []): Site
{
    return Site::factory()->create(array_merge([
        'domain' => 'tls-site.example',
        'companion_installed' => true,
        'companion_secret' => 'test-secret',
    ], $attributes));
}

/**
 * Record the Guzzle `verify` option of every request the Http client sends.
 *
 * @return \ArrayObject<int, mixed>
 */
function captureTlsVerifyOption(): \ArrayObject
{
    $seen = new \ArrayObject;
    Http::globalMiddleware(fn (callable $handler) => function ($request, array $options) use ($handler, $seen) {
        $seen->append($options['verify'] ?? 'unset');

        return $handler($request, $options);
    });

    return $seen;
}

describe('ClockworkCompanionClient TLS verification', function () {
    it('verifies certificates by default', function () {
        expect(config('clockwork.companion.verify_tls'))->toBeTrue();
        expect((new ClockworkCompanionClient(tlsCheckedCompanionSite()))->verifiesTls())->toBeTrue();
    });

    it('sends verify=true on a signed request by default', function () {
        $seen = captureTlsVerifyOption();
        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        (new ClockworkCompanionClient(tlsCheckedCompanionSite()))->health();

        expect($seen->getArrayCopy())->toBe([true]);
    });

    it('sends verify=false only for a site that has been exempted', function () {
        $seen = captureTlsVerifyOption();
        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        (new ClockworkCompanionClient(tlsCheckedCompanionSite(['companion_tls_verify' => false])))->health();

        expect($seen->getArrayCopy())->toBe([false]);
    });

    it('treats the fleet-wide setting as an override that switches every site off', function () {
        config(['clockwork.companion.verify_tls' => false]);

        expect((new ClockworkCompanionClient(tlsCheckedCompanionSite()))->verifiesTls())->toBeFalse();
    });

    it('refuses to mint an SSO link over an unverified connection, without sending anything', function () {
        Http::fake(['*' => Http::response(['url' => 'https://tls-site.example/?clockwork_sso=x'], 200)]);

        $client = new ClockworkCompanionClient(tlsCheckedCompanionSite(['companion_tls_verify' => false]));

        expect(fn () => $client->generateSsoLink('admin'))
            ->toThrow(\RuntimeException::class, 'TLS certificate verification is turned off');
        Http::assertNothingSent();
    });

    it('refuses to rotate the secret over an unverified connection, without sending anything', function () {
        Http::fake(['*' => Http::response(['secret' => str_repeat('a', 64)], 200)]);

        $result = (new ClockworkCompanionClient(tlsCheckedCompanionSite(['companion_tls_verify' => false])))->rotateSecret();

        expect($result['ok'])->toBeFalse();
        expect($result['error_code'])->toBe('tls_verification_disabled');
        Http::assertNothingSent();
    });

    it('still mints SSO links and rotates secrets for a verified site', function () {
        Http::fake([
            '*/sso/magic-link*' => Http::response(['url' => 'https://tls-site.example/?clockwork_sso=x', 'expires_at' => 'soon'], 200),
            '*/secret/rotate*' => Http::response(['secret' => str_repeat('a', 64), 'rotated_at' => 'now'], 200),
        ]);
        $client = new ClockworkCompanionClient(tlsCheckedCompanionSite());

        expect($client->generateSsoLink('admin')['url'])->toContain('clockwork_sso');
        expect($client->rotateSecret()['ok'])->toBeTrue();
    });
});

describe('per-site TLS verification switch', function () {
    it('lets an admin turn verification off and on, and logs both', function () {
        $site = tlsCheckedCompanionSite();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->patch(route('sites.companion.tls-verify', $site), ['verify' => 0])
            ->assertRedirect();
        expect($site->fresh()->companion_tls_verify)->toBeFalse();

        $this->actingAs($admin)
            ->patch(route('sites.companion.tls-verify', $site), ['verify' => 1])
            ->assertRedirect();
        expect($site->fresh()->companion_tls_verify)->toBeTrue();

        $targets = ActionLog::query()
            ->where('site_id', $site->id)
            ->where('action_type', ActionLog::TYPE_COMPANION_TLS_VERIFY_TOGGLED)
            ->orderBy('id')
            ->pluck('target')
            ->all();
        expect($targets)->toBe(['off', 'on']);
    });

    it('does not let a non-admin change it', function () {
        $site = tlsCheckedCompanionSite();

        $this->actingAs(User::factory()->operator()->create())
            ->patch(route('sites.companion.tls-verify', $site), ['verify' => 0])
            ->assertForbidden();

        expect($site->fresh()->companion_tls_verify)->toBeTrue();
    });

    it('never mirrors the toggle to the site itself', function () {
        expect(ActionLog::LOCAL_ONLY_TYPES)->toContain(ActionLog::TYPE_COMPANION_TLS_VERIFY_TOGGLED);
    });
});

describe('clockwork:companion-tls-check', function () {
    $certError = 'cURL error 60: SSL certificate problem: unable to get local issuer certificate for https://tls-site.example/';

    it('recognises certificate failures and nothing else as certificate failures', function () use ($certError) {
        expect(CompanionTlsCheck::isCertificateError($certError))->toBeTrue();
        expect(CompanionTlsCheck::isCertificateError('cURL error 51: SSL: no alternative certificate subject name matches target host name'))->toBeTrue();
        expect(CompanionTlsCheck::isCertificateError('cURL error 28: Operation timed out after 15001 milliseconds'))->toBeFalse();
        expect(CompanionTlsCheck::isCertificateError('cURL error 6: Could not resolve host: tls-site.example'))->toBeFalse();
        expect(CompanionTlsCheck::isCertificateError('cURL error 35: OpenSSL SSL_connect: Connection reset by peer'))->toBeFalse();
    });

    it('passes when every certificate validates', function () {
        $site = tlsCheckedCompanionSite();
        Http::fake(['*' => Http::response('', 200)]);

        $this->artisan('clockwork:companion-tls-check')->assertSuccessful();

        expect($site->fresh()->companion_tls_verify)->toBeTrue();
    });

    it('fails, and changes nothing, when a verified site has an invalid certificate', function () use ($certError) {
        $site = tlsCheckedCompanionSite();
        Http::fake(fn () => throw new ConnectionException($certError));

        $this->artisan('clockwork:companion-tls-check')
            ->assertFailed()
            ->expectsOutputToContain('fail validation with verification on');

        expect($site->fresh()->companion_tls_verify)->toBeTrue();
    });

    it('exempts failing sites with --disable-failing and logs it', function () use ($certError) {
        $site = tlsCheckedCompanionSite();
        Http::fake(fn () => throw new ConnectionException($certError));

        $this->artisan('clockwork:companion-tls-check', ['--disable-failing' => true])->assertSuccessful();

        expect($site->fresh()->companion_tls_verify)->toBeFalse();
        expect(ActionLog::query()
            ->where('site_id', $site->id)
            ->where('action_type', ActionLog::TYPE_COMPANION_TLS_VERIFY_TOGGLED)
            ->where('target', 'off')
            ->exists())->toBeTrue();
    });

    it('never exempts a site it merely could not reach', function () {
        $site = tlsCheckedCompanionSite();
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out after 15001 milliseconds'));

        $this->artisan('clockwork:companion-tls-check', ['--disable-failing' => true])->assertSuccessful();

        expect($site->fresh()->companion_tls_verify)->toBeTrue();
    });

    it('re-enables an exempted site whose certificate now validates, only with --enable-passing', function () {
        $site = tlsCheckedCompanionSite(['companion_tls_verify' => false]);
        Http::fake(['*' => Http::response('', 200)]);

        $this->artisan('clockwork:companion-tls-check')->assertSuccessful();
        expect($site->fresh()->companion_tls_verify)->toBeFalse();

        $this->artisan('clockwork:companion-tls-check', ['--enable-passing' => true])->assertSuccessful();
        expect($site->fresh()->companion_tls_verify)->toBeTrue();
    });
});
