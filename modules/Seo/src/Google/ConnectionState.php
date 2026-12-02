<?php

namespace Modules\Seo\Google;

use Modules\Seo\Models\GoogleConnection;

/**
 * What the Google connection card on SEO → Settings says: one of four
 * states, and when something is wrong, the reason and the fix in plain words.
 */
class ConnectionState
{
    public const NOT_CONNECTED = 'not_connected';

    public const CONNECTED = 'connected';

    public const REVOKED = 'revoked';

    public const ERROR = 'error';

    public const SEARCH_CONSOLE_API_URL = 'https://console.cloud.google.com/apis/library/searchconsole.googleapis.com';

    public const ANALYTICS_DATA_API_URL = 'https://console.cloud.google.com/apis/library/analyticsdata.googleapis.com';

    public const CREDENTIALS_URL = 'https://console.cloud.google.com/apis/credentials';

    /**
     * @param  ?array{code: ?string, detail: ?string, at: ?string}  $connectFailure  the last failed Connect, if the one since didn't succeed
     * @return array{state: string, label: string, pill: string, problem: ?array{code: string, title: string, fix: string, detail: ?string, at: ?string}}
     */
    public static function describe(?GoogleConnection $connection, ?array $connectFailure, string $redirectUri): array
    {
        $failed = $connectFailure !== null
            ? self::explain($connectFailure['code'] ?? null, $connectFailure['detail'] ?? null, $redirectUri) + ['at' => $connectFailure['at'] ?? null]
            : null;

        if ($connection === null) {
            return $failed !== null
                ? ['state' => self::ERROR, 'label' => 'Error', 'pill' => 'status-red', 'problem' => $failed]
                : ['state' => self::NOT_CONNECTED, 'label' => 'Not connected', 'pill' => 'status-unknown', 'problem' => null];
        }

        if ($connection->isRevoked()) {
            return [
                'state' => self::REVOKED,
                'label' => 'Revoked',
                'pill' => 'status-red',
                'problem' => $failed ?? self::explain('invalid_grant', $connection->last_error, $redirectUri)
                    + ['at' => $connection->last_error_at?->toIso8601String()],
            ];
        }

        // A reconnect that failed leaves the working connection in place:
        // say so, but it is still connected.
        $working = $connection->isActive() && blank($connection->last_error);
        if ($working) {
            return [
                'state' => self::CONNECTED,
                'label' => 'Connected as '.($connection->account_email ?? 'an unknown account'),
                'pill' => 'status-green',
                'problem' => $failed,
            ];
        }

        return [
            'state' => self::ERROR,
            'label' => 'Error',
            'pill' => 'status-red',
            'problem' => $failed ?? self::explain(null, $connection->last_error, $redirectUri)
                + ['at' => $connection->last_error_at?->toIso8601String()],
        ];
    }

    /**
     * Google's error code (or, failing that, its error text) to a reason and
     * a fix a person can act on.
     *
     * @return array{code: string, title: string, fix: string, detail: ?string}
     */
    public static function explain(?string $code, ?string $detail, string $redirectUri): array
    {
        $detail = $detail !== null && trim($detail) !== '' ? trim($detail) : null;
        $haystack = mb_strtolower((string) $code.' '.(string) $detail);
        $has = fn (string ...$needles): bool => array_any($needles, fn (string $n) => str_contains($haystack, $n));

        [$code, $title, $fix] = match (true) {
            $has('redirect_uri_mismatch') => [
                'redirect_uri_mismatch',
                'Google doesn\'t know this redirect URI',
                "Open the OAuth client in Google Cloud → Credentials and add {$redirectUri} under Authorized redirect URIs, exactly as written (https, no trailing slash). Then Connect again.",
            ],
            $has('access_denied') => [
                'access_denied',
                'The sign-in was cancelled or refused',
                'Press Connect again and choose Allow, leaving every permission ticked. If Google refuses the account itself, the OAuth consent screen is set to Internal for a different Workspace, or is still in Testing and this account isn\'t a test user.',
            ],
            $has('accessnotconfigured', 'service_disabled', 'has not been used in project', 'it is disabled', 'api_not_enabled') => [
                'api_not_enabled',
                'A Google API isn\'t enabled',
                'In the Google Cloud project that owns the OAuth client, enable both the Search Console API and the Google Analytics Data API (links below). Wait a minute, then press Test connection.',
            ],
            $has('invalid_client', 'unauthorized_client', 'deleted_client') => [
                'invalid_client',
                'Google rejected the OAuth client',
                'The client ID or secret on Settings → Integrations (SEO) is wrong, or the client was deleted. Copy both again from Google Cloud → Credentials, save, then Connect again.',
            ],
            $has('no_refresh_token') => [
                'no_refresh_token',
                'Google didn\'t return a refresh token',
                'Remove Clockwork\'s access at myaccount.google.com/permissions for this account, then Connect again. Google only hands out a refresh token on a fresh consent.',
            ],
            $has('missing_scopes') => [
                'missing_scopes',
                'Google didn\'t grant every permission',
                'Connect again and leave both boxes ticked on the consent screen: Search Console and Analytics, both read-only.',
            ],
            $has('state_mismatch') => [
                'state_mismatch',
                'The sign-in could not be verified',
                'The request expired or didn\'t start on this page. Press Connect again and finish the sign-in in the same browser tab.',
            ],
            $has('not_configured') => [
                'not_configured',
                'No Google OAuth client is set',
                'Add the client ID and secret under SEO on Settings → Integrations, then Connect.',
            ],
            $has('invalid_grant', 'expired or revoked') => [
                'invalid_grant',
                'Google no longer accepts this connection',
                'The account\'s access was removed, its password changed, or the token went unused for six months. Press Reconnect and sign in as the same shared account.',
            ],
            $has('could not reach google', 'connection', 'timed out', 'timeout') => [
                'connection',
                'Control couldn\'t reach Google',
                'This is usually a brief network problem on Control\'s side. Try again in a minute.',
            ],
            default => [
                $code !== null && $code !== '' ? $code : 'unknown',
                'Google returned an error',
                'Press Test connection for the current state. If it keeps failing, Reconnect as the shared account.',
            ],
        };

        return ['code' => $code, 'title' => $title, 'fix' => $fix, 'detail' => $detail];
    }
}
