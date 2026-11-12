<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps secrets out of the "old input" Laravel flashes to the session when a
 * form fails validation (or a controller calls withInput()).
 *
 * The exception handler's dontFlash list (bootstrap/app.php) only matches
 * exact field names, but several forms build their secret field names at
 * run time (`cred_{field}`, `value_{integration}_{key}`, `passwords[{id}]`)
 * and controllers that call withInput() themselves bypass that list
 * entirely. Anything flashed sits in the session store and is echoed back
 * into the next page's HTML by old(), so this strips every key that looks
 * secret-bearing after the request has run, whichever path flashed it.
 */
class ScrubSecretsFromOldInput
{
    /**
     * Top-level input names (case-insensitive regexes) never kept as old input.
     */
    public const PATTERNS = [
        '/password/i',
        '/secret/i',
        '/token/i',
        '/api_?key/i',
        '/(^|_)key$/i',
        '/^cred_/i',
        '/^clear_cred_/i',
        '/^value_/i',
        '/^credentials$/i',
        '/^feed$/i',
        '/^entries$/i',
        '/passphrase/i',
        '/private/i',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->hasSession()) {
            return $response;
        }

        $session = $request->session();
        $old = $session->get('_old_input');

        if (is_array($old) && $old !== []) {
            $scrubbed = array_filter(
                $old,
                fn ($key) => ! self::isSecretKey((string) $key),
                ARRAY_FILTER_USE_KEY,
            );

            if (count($scrubbed) !== count($old)) {
                $session->put('_old_input', $scrubbed);
            }
        }

        return $response;
    }

    public static function isSecretKey(string $key): bool
    {
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $key) === 1) {
                return true;
            }
        }

        return false;
    }
}
