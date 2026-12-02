<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\Seo\Google\ConnectionState;
use Modules\Seo\Google\GoogleOAuth;
use Modules\Seo\Models\GoogleConnection;
use Modules\Seo\Support\SeoSettings;
use Tests\Fixtures\GoogleOAuthFixtures;

beforeEach(function () {
    mockIssueCounterZero();
    Queue::fake();
    Http::preventStrayRequests();
    GoogleOAuthFixtures::configureClient();
    $this->admin = User::factory()->admin()->create();
});

function seoCallback(array $query, string $state = 's')
{
    return test()->actingAs(test()->admin)
        ->withSession(['seo.google.oauth_state' => $state])
        ->get(route('seo.google.callback', $query + ['state' => $state]));
}

describe('connection card states', function () {
    it('says Not connected before anyone connects', function () {
        $this->actingAs($this->admin)->get(route('seo.settings'))
            ->assertOk()
            ->assertSee('data-connection-state="not_connected"', false)
            ->assertSee('Not connected')
            ->assertSee('Connect Google')
            ->assertDontSee('data-connection-problem', false);
    });

    it('says who it is connected as', function () {
        GoogleOAuthFixtures::connection(['account_email' => 'systems@agency.example']);

        $this->actingAs($this->admin)->get(route('seo.settings'))
            ->assertOk()
            ->assertSee('data-connection-state="connected"', false)
            ->assertSee('Connected as systems@agency.example')
            ->assertSee('Reconnect')
            ->assertDontSee('data-connection-problem', false);
    });

    it('says Revoked with what to do', function () {
        GoogleOAuthFixtures::connection([
            'status' => GoogleConnection::STATUS_REVOKED,
            'last_error' => 'Google token request failed (HTTP 400): invalid_grant - Token has been expired or revoked.',
            'last_error_at' => now(),
        ]);

        $this->actingAs($this->admin)->get(route('seo.settings'))
            ->assertOk()
            ->assertSee('data-connection-state="revoked"', false)
            ->assertSee('Revoked')
            ->assertSee('data-connection-problem="invalid_grant"', false)
            ->assertSee('Press Reconnect and sign in as the same shared account');
    });

    it('says Error, with the fix, when the last call to Google failed', function () {
        GoogleOAuthFixtures::connection([
            'last_error' => 'Google Search Console API has not been used in project 123 before or it is disabled.',
            'last_error_at' => now(),
        ]);

        $this->actingAs($this->admin)->get(route('seo.settings'))
            ->assertOk()
            ->assertSee('data-connection-state="error"', false)
            ->assertSee('data-connection-problem="api_not_enabled"', false)
            ->assertSee('enable both the Search Console API and the Google Analytics Data API')
            ->assertSee(ConnectionState::SEARCH_CONSOLE_API_URL, false)
            ->assertSee(ConnectionState::ANALYTICS_DATA_API_URL, false);
    });
});

describe('a failed connect', function () {
    it('keeps the reason and the fix on the card after the flash is gone', function () {
        Http::fake([GoogleOAuth::TOKEN_URL => Http::response(['error' => 'redirect_uri_mismatch', 'error_description' => 'Bad Request'], 400)]);

        seoCallback(['code' => 'c'])->assertRedirect(route('seo.settings'))->assertSessionHas('error');

        expect(GoogleConnection::query()->count())->toBe(0)
            ->and(app(SeoSettings::class)->connectFailure()['code'])->toBe('redirect_uri_mismatch');

        // A fresh visit, with no flash message left.
        $this->actingAs($this->admin)->get(route('seo.settings'))
            ->assertOk()
            ->assertSee('data-connection-state="error"', false)
            ->assertSee('data-connection-problem="redirect_uri_mismatch"', false)
            ->assertSee('know this redirect URI')
            ->assertSee('under Authorized redirect URIs')
            ->assertSee(route('seo.google.callback'));
    });

    it('explains a cancelled or refused sign-in', function () {
        seoCallback(['error' => 'access_denied'])->assertSessionHas('error');

        $this->actingAs($this->admin)->get(route('seo.settings'))
            ->assertSee('data-connection-problem="access_denied"', false)
            ->assertSee('cancelled or refused')
            ->assertSee('choose Allow');
    });

    it('explains a rejected OAuth client', function () {
        Http::fake([GoogleOAuth::TOKEN_URL => Http::response(['error' => 'invalid_client', 'error_description' => 'Unauthorized'], 401)]);

        seoCallback(['code' => 'c']);

        $this->actingAs($this->admin)->get(route('seo.settings'))
            ->assertSee('data-connection-problem="invalid_client"', false)
            ->assertSee('client ID or secret');
    });

    it('explains a missing refresh token and a state that does not match', function (array $query, string $sessionState, string $code) {
        Http::fake([
            GoogleOAuth::TOKEN_URL => Http::response(GoogleOAuthFixtures::codeExchange(withRefresh: false)),
            GoogleOAuth::USERINFO_URL => Http::response(GoogleOAuthFixtures::userinfo()),
        ]);

        $this->actingAs($this->admin)
            ->withSession(['seo.google.oauth_state' => $sessionState])
            ->get(route('seo.google.callback', $query));

        $this->actingAs($this->admin)->get(route('seo.settings'))
            ->assertSee('data-connection-problem="'.$code.'"', false);
    })->with([
        'no refresh token' => [['state' => 's', 'code' => 'c'], 's', 'no_refresh_token'],
        'forged state' => [['state' => 'forged', 'code' => 'c'], 'expected', 'state_mismatch'],
    ]);

    it('never shows what Google sent as markup', function () {
        seoCallback(['error' => '<script>alert(1)</script>', 'error_description' => '<img src=x>']);

        $this->actingAs($this->admin)->get(route('seo.settings'))
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<img src=x>', false);
    });

    it('leaves a working connection connected when a reconnect fails, and says why it failed', function () {
        GoogleOAuthFixtures::connection();
        seoCallback(['error' => 'access_denied']);

        $this->actingAs($this->admin)->get(route('seo.settings'))
            ->assertSee('data-connection-state="connected"', false)
            ->assertSee('data-connection-problem="access_denied"', false);
    });

    it('is forgotten once a connect works', function () {
        seoCallback(['error' => 'access_denied']);
        Http::fake([
            GoogleOAuth::TOKEN_URL => Http::response(GoogleOAuthFixtures::codeExchange()),
            GoogleOAuth::USERINFO_URL => Http::response(GoogleOAuthFixtures::userinfo()),
        ]);

        seoCallback(['code' => 'c'])->assertSessionHas('status');

        expect(app(SeoSettings::class)->connectFailure())->toBeNull();
        $this->actingAs($this->admin)->get(route('seo.settings'))
            ->assertSee('data-connection-state="connected"', false)
            ->assertDontSee('data-connection-problem', false);
    });
});

describe('Google Cloud checklist', function () {
    it('names the SEO client, the redirect URI with a copy button, and the two APIs', function () {
        $this->actingAs($this->admin)->get(route('seo.settings'))
            ->assertOk()
            ->assertSee('data-oauth-client="seo"', false)
            ->assertSee('data-copy-redirect-uri', false)
            ->assertSee(route('seo.google.callback'))
            ->assertSee('Search Console API')
            ->assertSee('Google Analytics Data API')
            ->assertSee(ConnectionState::SEARCH_CONSOLE_API_URL, false)
            ->assertDontSee('Falling back');
    });

    it('says plainly when the sign-in client is being used instead', function () {
        config([
            'clockwork.seo.google_client_id' => null,
            'clockwork.seo.google_client_secret' => null,
            'services.google.client_id' => 'login-client.apps.googleusercontent.com',
            'services.google.client_secret' => 'login-secret',
        ]);

        $this->actingAs($this->admin)->get(route('seo.settings'))
            ->assertOk()
            ->assertSee('data-oauth-client="login"', false)
            ->assertSee('Google sign-in client')
            ->assertDontSee('Falling back');
    });

    it('says when no client is set, and offers no Connect button', function () {
        config(['clockwork.seo.google_client_id' => null, 'clockwork.seo.google_client_secret' => null, 'services.google.client_id' => null, 'services.google.client_secret' => null]);

        $this->actingAs($this->admin)->get(route('seo.settings'))
            ->assertOk()
            ->assertSee('data-oauth-client="unset"', false)
            ->assertSee('No client is set.')
            ->assertDontSee('Connect Google');
    });
});

describe('sections', function () {
    it('has an in-page nav to every section', function () {
        $html = $this->actingAs($this->admin)->get(route('seo.settings'))->assertOk()->getContent();

        foreach (['google', 'sync', 'dataforseo', 'rank-tracking', 'site-audit', 'ai-visibility'] as $id) {
            expect($html)->toContain('href="#'.$id.'"')->toContain('id="'.$id.'"');
        }
    });

    it('folds the paid sections away until DataForSEO is set up', function () {
        config(['clockwork.seo.dataforseo_login' => null, 'clockwork.seo.dataforseo_password' => null]);

        $this->actingAs($this->admin)->get(route('seo.settings'))
            ->assertOk()
            ->assertSee('data-dataforseo-collapsed', false)
            ->assertSee('data-dataforseo-sections="collapsed"', false)
            ->assertSee('Set up DataForSEO to use');
    });

    it('shows them open once it is', function () {
        config(['clockwork.seo.dataforseo_login' => 'login@example.com', 'clockwork.seo.dataforseo_password' => 'api-password']);

        $this->actingAs($this->admin)->get(route('seo.settings'))
            ->assertOk()
            ->assertDontSee('data-dataforseo-collapsed', false)
            ->assertDontSee('data-dataforseo-sections', false)
            ->assertSee('Save caps');
    });
});
