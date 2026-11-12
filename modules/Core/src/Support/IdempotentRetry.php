<?php

namespace Modules\Core\Support;

use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * The `when` callback for PendingRequest::retry() used by the provider API
 * clients: retry only what is safe to send twice.
 *
 * - A 429 was rejected before processing, so any method may retry it.
 * - 5xx responses and connection errors retry only for reads (GET/HEAD). A
 *   write (create a site, reboot, rotate a key, push a backup) may already
 *   have been carried out when the response was lost or failed, and sending
 *   it again could do it twice.
 * - Other 4xx answers are never retried; they won't change on a second try.
 */
final class IdempotentRetry
{
    public static function when(): \Closure
    {
        return function (Throwable $exception, $request = null, ?string $method = null): bool {
            if ($exception instanceof RequestException && $exception->response->status() === 429) {
                return true;
            }

            if (! in_array(strtoupper((string) $method), ['GET', 'HEAD'], true)) {
                return false;
            }

            if ($exception instanceof RequestException) {
                return $exception->response->status() >= 500;
            }

            return true;
        };
    }
}
