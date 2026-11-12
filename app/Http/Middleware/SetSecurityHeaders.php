<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline browser security headers for every page in the `web` group.
 *
 * Deliberately not set:
 *  - CSP `script-src`: the UI relies on inline Alpine handlers and inline
 *    scripts, which a script-src without 'unsafe-inline' would break.
 *  - CSP `form-action`: the Companion SSO launch form posts to Control,
 *    which answers with a redirect to the client's site, and browsers
 *    enforce form-action on that redirect too.
 *
 * A response that already carries one of these headers keeps its own value
 * (the public report page sends a stricter Referrer-Policy, the email
 * preview its own sandboxing CSP); for CSP only the missing
 * frame-ancestors directive is added.
 */
class SetSecurityHeaders
{
    public const PERMISSIONS_POLICY = 'accelerometer=(), autoplay=(), camera=(), display-capture=(), geolocation=(), gyroscope=(), magnetometer=(), microphone=(), midi=(), payment=(), usb=(), browsing-topics=()';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;

        $defaults = [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Permissions-Policy' => self::PERMISSIONS_POLICY,
        ];
        foreach ($defaults as $name => $value) {
            if (! $headers->has($name)) {
                $headers->set($name, $value);
            }
        }

        $csp = (string) $headers->get('Content-Security-Policy', '');
        if ($csp === '') {
            $headers->set('Content-Security-Policy', "frame-ancestors 'self'");
        } elseif (! str_contains($csp, 'frame-ancestors')) {
            $headers->set('Content-Security-Policy', rtrim($csp, '; ')."; frame-ancestors 'self'");
        }

        // Only over HTTPS: a Strict-Transport-Security header received over
        // plain HTTP is ignored anyway, and local http:// installs must not
        // be told to insist on TLS.
        if ($request->isSecure() && ! $headers->has('Strict-Transport-Security')) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        $headers->remove('X-Powered-By');
        if (! headers_sent()) {
            header_remove('X-Powered-By');
        }

        return $response;
    }
}
