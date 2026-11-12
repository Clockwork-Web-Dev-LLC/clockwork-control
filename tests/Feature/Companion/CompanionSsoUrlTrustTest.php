<?php

namespace Tests\Feature\Companion;

use App\Models\ActionLog;
use App\Models\Site;
use App\Models\User;
use App\Services\Companion\ClockworkCompanionClient;
use App\Support\Settings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
|--------------------------------------------------------------------------
| SSO login links: which URL is followed, and as whom
|--------------------------------------------------------------------------
|
| The login URL is part of the site's response, so the site chooses it.
| Control only ever follows a URL it rebuilt itself, on a host it has on
| record for that site. The wp-admin update fallback additionally logs in as
| a WordPress administrator, and must only ever pick an agency account.
*/

function ssoTrustSite(array $attributes = []): Site
{
    return Site::factory()->create(array_merge([
        'domain' => 'sso-site.example',
        'companion_installed' => true,
        'companion_secret' => 'test-secret',
        'companion_snapshot' => ['admins' => ['admins' => [['login' => 'siteadmin']]]],
    ], $attributes));
}

/**
 * Fake a Renegade site whose REST plugin update fails the way a
 * write-protected host does, so updatePlugin() reaches for wp-admin.
 *
 * @param  list<array{login: string, email: string}>  $admins
 * @return \ArrayObject<int, string> logins an SSO link was minted for
 */
function fakeWriteProtectedRenegadeSite(array $admins): \ArrayObject
{
    $minted = new \ArrayObject;
    $pluginListCalls = 0;

    Http::fake(function (Request $request) use ($admins, $minted, &$pluginListCalls) {
        $url = $request->url();

        if (str_contains($url, '/plugins/update')) {
            return Http::response(['ok' => false, 'slug' => 'sample/sample.php', 'error' => 'upgrade_failed', 'messages' => ['Could not copy file.']], 200);
        }
        if (str_contains($url, '/sso/magic-link')) {
            $minted->append((string) ($request->data()['user_login'] ?? ''));

            return Http::response(['url' => 'https://sso-site.example/?clockwork_sso=abc123', 'expires_at' => 'soon'], 200);
        }
        if (str_contains($url, '/admins')) {
            return Http::response(['ok' => true, 'admins' => $admins], 200);
        }
        if (str_contains($url, 'clockwork_sso=')) {
            return Http::response('<html><script>var x = {"ajax_nonce":"abcdef0123"};</script></html>', 200, ['Content-Type' => 'text/html']);
        }
        if (str_contains($url, 'admin-ajax.php')) {
            return Http::response(['success' => true], 200);
        }
        if (str_contains($url, '/plugins')) {
            $pluginListCalls++;

            return Http::response(['ok' => true, 'plugins' => [[
                'slug' => 'sample/sample.php',
                'version' => $pluginListCalls === 1 ? '1.0.0' : '1.1.0',
                'active' => true,
            ]]], 200);
        }

        return Http::response(['ok' => true], 200);
    });

    return $minted;
}

describe('ClockworkCompanionClient::trustedSsoUrl', function () {
    it('rebuilds a link on the site domain, with or without www, and drops the fragment', function () {
        $client = new ClockworkCompanionClient(ssoTrustSite());

        expect($client->trustedSsoUrl('https://sso-site.example/?clockwork_sso=abc'))->toBe('https://sso-site.example/?clockwork_sso=abc');
        expect($client->trustedSsoUrl('HTTPS://WWW.SSO-Site.example:443/sub/?clockwork_sso=abc#frag'))->toBe('https://www.sso-site.example/sub/?clockwork_sso=abc');
        expect($client->trustedSsoUrl('https://sso-site.example?clockwork_sso=abc'))->toBe('https://sso-site.example/?clockwork_sso=abc');
    });

    it('refuses a URL a browser would send somewhere else than parse_url() says', function (string $url) {
        $client = new ClockworkCompanionClient(ssoTrustSite());

        expect(fn () => $client->trustedSsoUrl($url))->toThrow(\RuntimeException::class);
    })->with([
        'backslash before userinfo' => ['https://evil.example\\@sso-site.example/x'],
        'backslash in path' => ['https://sso-site.example/\\evil.example'],
        'tab inside the host' => ["https://sso-site.exa\tmple/"],
        'newline' => ["https://sso-site.example/\n"],
        'leading space' => [' https://sso-site.example/'],
        'userinfo' => ['https://sso-site.example@evil.example/'],
        'userinfo naming the site' => ['https://evil.example@sso-site.example/'],
        'plain http' => ['http://sso-site.example/?clockwork_sso=abc'],
        'javascript scheme' => ['javascript://sso-site.example/%0aalert(1)'],
        'scheme-relative' => ['//sso-site.example/'],
        'another port' => ['https://sso-site.example:8443/'],
        'another host' => ['https://evil.example/?clockwork_sso=abc'],
        'lookalike suffix' => ['https://sso-site.example.evil.example/'],
        'empty' => [''],
    ]);

    it('accepts the domain of a site row consolidated into this one, and nothing the site merely claims', function () {
        $site = ssoTrustSite();
        Site::factory()->create(['domain' => 'cms.alias.example', 'consolidated_into_site_id' => $site->id]);
        $client = new ClockworkCompanionClient($site);

        expect($client->trustedSsoUrl('https://cms.alias.example/?clockwork_sso=abc'))->toBe('https://cms.alias.example/?clockwork_sso=abc');
        expect(fn () => $client->trustedSsoUrl('https://staging.other.example/?clockwork_sso=abc'))
            ->toThrow(\RuntimeException::class, 'staging.other.example');
    });

    it('makes generateSsoLink() return the rebuilt URL or throw', function () {
        $site = ssoTrustSite();
        Http::fake(['*' => Http::sequence()
            ->push(['url' => 'https://sso-site.example/?clockwork_sso=abc#x', 'expires_at' => 'soon'], 200)
            ->push(['url' => 'https://evil.example\\@sso-site.example/', 'expires_at' => 'soon'], 200)]);
        $client = new ClockworkCompanionClient($site);

        expect($client->generateSsoLink('siteadmin')['url'])->toBe('https://sso-site.example/?clockwork_sso=abc');
        expect(fn () => $client->generateSsoLink('siteadmin'))->toThrow(\RuntimeException::class, 'untrusted SSO URL');
    });
});

describe('SSO launch from the site page', function () {
    it('does not redirect the operator to a URL that only parses as the site', function () {
        $site = ssoTrustSite();
        Http::fake(['*' => Http::response(['url' => 'https://evil.example\\@sso-site.example/?clockwork_sso=abc', 'expires_at' => 'soon'], 200)]);

        $response = $this->actingAs(User::factory()->create())
            ->from('/sites')
            ->post(route('sites.companion.sso', $site));

        $response->assertRedirect('/sites');
        $response->assertSessionHas('status_error');
        expect(session('status_error'))->toContain('untrusted SSO URL');

        $log = ActionLog::query()->where('site_id', $site->id)->where('action_type', ActionLog::TYPE_SSO_LOGIN)->first();
        expect($log)->not->toBeNull()->and($log->ok)->toBeFalse();
    });

    it('redirects to the rebuilt URL, never the returned string', function () {
        $site = ssoTrustSite();
        Http::fake(['*' => Http::response(['url' => 'https://WWW.sso-site.example/?clockwork_sso=abc#frag', 'expires_at' => 'soon'], 200)]);

        $this->actingAs(User::factory()->create())
            ->post(route('sites.companion.sso', $site))
            ->assertRedirect('https://www.sso-site.example/?clockwork_sso=abc');
    });
});

describe('wp-admin update fallback account choice', function () {
    it('logs in as the agency administrator even when a client administrator is listed first', function () {
        app(Settings::class)->put('companion.branding.unlock_hub_domain', 'agency.example');
        $site = ssoTrustSite(['companion_variant' => 'renegade']);
        $minted = fakeWriteProtectedRenegadeSite([
            ['login' => 'client-owner', 'email' => 'jane.doe@client.example'],
            ['login' => 'agency-ops', 'email' => 'ops@agency.example'],
            ['login' => 'agency-mail', 'email' => 'dev@mail.agency.example'],
        ]);

        $result = (new ClockworkCompanionClient($site))->updatePlugin('sample/sample.php');

        expect($result['ok'])->toBeTrue();
        expect($result['after_version'])->toBe('1.1.0');
        expect($minted->getArrayCopy())->toBe(['agency-ops']);
    });

    it('does not fall back to a client administrator when the site has no agency account', function () {
        app(Settings::class)->put('companion.branding.unlock_hub_domain', 'agency.example');
        $site = ssoTrustSite(['companion_variant' => 'renegade']);
        $minted = fakeWriteProtectedRenegadeSite([
            ['login' => 'client-owner', 'email' => 'jane.doe@client.example'],
            ['login' => 'lookalike', 'email' => 'someone@notagency.example'],
        ]);

        $result = (new ClockworkCompanionClient($site))->updatePlugin('sample/sample.php');

        expect($minted->count())->toBe(0);
        expect($result['ok'])->toBeFalse();
        expect(implode("\n", $result['messages']))
            ->toContain('Could not copy file.')
            ->toContain('no administrator on sso-site.example has an @agency.example email address');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'admin-ajax.php'));
    });

    it('refuses to pick an account when the agency domain setting is not a domain', function () {
        app(Settings::class)->put('companion.branding.unlock_hub_domain', 'not a domain');
        $site = ssoTrustSite(['companion_variant' => 'renegade']);
        $minted = fakeWriteProtectedRenegadeSite([
            ['login' => 'client-owner', 'email' => 'jane.doe@client.example'],
        ]);

        $result = (new ClockworkCompanionClient($site))->updatePlugin('sample/sample.php');

        expect($minted->count())->toBe(0);
        expect(implode("\n", $result['messages']))->toContain('no agency domain is configured');
    });
});
