<?php

namespace Modules\Seo\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Services\Diagnostics\CheckResult;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Seo\Diagnostics\GoogleConnectionCheck;
use Modules\Seo\Google\ConnectionState;
use Modules\Seo\Google\GoogleOAuth;
use Modules\Seo\Google\GoogleOAuthException;
use Modules\Seo\Google\GoogleTokenProvider;
use Modules\Seo\Jobs\RefreshGooglePropertiesJob;
use Modules\Seo\Models\GoogleConnection;
use Modules\Seo\Support\SeoSettings;

/**
 * Connect, reconnect, test and disconnect the agency Google connection.
 * Admin only. Connect once as the shared agency account; every reconnect issues a new refresh
 * token and Google silently drops the oldest past 100 per client, so don't
 * reconnect casually.
 */
class GoogleConnectionController extends Controller
{
    private const STATE_KEY = 'seo.google.oauth_state';

    public function __construct(
        private readonly GoogleOAuth $oauth,
        private readonly GoogleTokenProvider $tokens,
        private readonly SeoSettings $settings,
    ) {}

    public function connect(Request $request): RedirectResponse
    {
        if (! $this->oauth->isConfigured()) {
            return $this->failed('not_configured');
        }

        $state = Str::random(40);
        $request->session()->put(self::STATE_KEY, $state);

        return redirect()->away($this->oauth->authorizationUrl($state, $this->settings->loginHint()));
    }

    public function callback(Request $request): RedirectResponse
    {
        $expected = (string) $request->session()->pull(self::STATE_KEY, '');
        $state = (string) $request->query('state', '');

        if ($expected === '' || ! hash_equals($expected, $state)) {
            return $this->failed('state_mismatch');
        }

        if ($request->filled('error')) {
            return $this->failed(
                Str::limit((string) $request->query('error'), 100, ''),
                $request->filled('error_description') ? Str::limit((string) $request->query('error_description'), 300) : null,
            );
        }

        try {
            $token = $this->oauth->exchangeCode((string) $request->query('code', ''));
        } catch (GoogleOAuthException $e) {
            return $this->failed($e->errorCode ?? 'unknown', $e->getMessage());
        }

        if (! is_string($token['refresh_token']) || $token['refresh_token'] === '') {
            return $this->failed('no_refresh_token');
        }

        $scopes = array_values(array_filter(explode(' ', $token['scope'])));
        $missing = array_diff(['https://www.googleapis.com/auth/webmasters.readonly', 'https://www.googleapis.com/auth/analytics.readonly'], $scopes);

        $connection = GoogleConnection::current() ?? new GoogleConnection;
        $connection->forceFill([
            'account_email' => $this->oauth->userEmail($token['access_token']),
            'scopes' => $scopes,
            'refresh_token' => $token['refresh_token'],
            'status' => GoogleConnection::STATUS_ACTIVE,
            'last_refreshed_at' => now(),
            'last_error' => null,
            'last_error_at' => null,
            'connected_by_user_id' => $request->user()?->id,
        ])->save();

        $this->tokens->forget($connection);
        $this->tokens->remember($connection, $token['access_token'], $token['expires_in']);
        $this->settings->forgetConnectFailure();

        RefreshGooglePropertiesJob::dispatch();

        Log::info('seo.google.connected', ['account' => $connection->account_email, 'user_id' => $request->user()?->id]);

        $redirect = redirect()->route('seo.settings')
            ->with('status', 'Google connected as '.($connection->account_email ?? 'an unknown account').'. Loading its Search Console properties.');

        if ($missing !== []) {
            // Connected, but half blind: keep the reason on the card until
            // a Connect grants everything.
            $this->settings->rememberConnectFailure('missing_scopes', 'Not granted: '.implode(', ', array_map(fn (string $s) => Str::after($s, 'auth/'), $missing)));

            return $redirect->with('warning', 'Google did not grant every permission. Untick nothing on the consent screen and Connect again.');
        }

        return $redirect;
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $connection = GoogleConnection::current();

        if ($connection !== null) {
            $this->oauth->revoke($connection->refresh_token);
            $this->tokens->forget($connection);
            // Deleting the row (not marking it revoked) stops the nightly
            // schedule without failing it; stored search data stays.
            $connection->delete();

            $this->settings->forgetConnectFailure();

            Log::info('seo.google.disconnected', ['account' => $connection->account_email, 'user_id' => $request->user()?->id]);
        }

        return redirect()->route('seo.settings')->with('status', 'Google disconnected. Stored search data is kept.');
    }

    public function test(GoogleConnectionCheck $check): RedirectResponse
    {
        $result = $check->run();
        $message = $result->summary.($result->detail ? ' ('.Str::limit($result->detail, 200).')' : '');

        if ($result->status === CheckResult::STATUS_OK) {
            return $this->settingsPage()->with('status', $message);
        }

        // A known cause (an API that isn't enabled, say) gets its fix too.
        $why = ConnectionState::explain(null, $result->detail, $this->oauth->redirectUri());

        return $this->settingsPage()->with('error', $why['code'] === 'unknown' ? $message : $message.' '.$why['fix']);
    }

    /**
     * A Connect that didn't work: flash the reason and the fix, and keep
     * both so the card still shows them on the next visit.
     */
    private function failed(string $code, ?string $detail = null): RedirectResponse
    {
        $this->settings->rememberConnectFailure($code, $detail);
        $why = ConnectionState::explain($code, $detail, $this->oauth->redirectUri());

        Log::warning('seo.google.connect_failed', ['code' => $why['code']]);

        return $this->settingsPage()->with('error', $why['title'].'. '.$why['fix']);
    }

    private function settingsPage(): RedirectResponse
    {
        return redirect()->route('seo.settings');
    }
}
