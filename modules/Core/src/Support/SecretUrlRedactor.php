<?php

namespace Modules\Core\Support;

/**
 * Removes a secret-bearing URL (a chat webhook, whose path IS the
 * credential) from text before it is logged, stored or shown. HTTP client
 * exception messages quote the full request URL, so logging
 * `$e->getMessage()` verbatim writes the webhook into the log.
 */
final class SecretUrlRedactor
{
    public static function redact(string $text, ?string $secretUrl): string
    {
        $secretUrl = trim((string) $secretUrl);
        if ($secretUrl === '') {
            return $text;
        }

        $scheme = (string) (parse_url($secretUrl, PHP_URL_SCHEME) ?: 'https');
        $host = (string) (parse_url($secretUrl, PHP_URL_HOST) ?: 'webhook');
        $replacement = "{$scheme}://{$host}/[redacted]";

        return str_replace([$secretUrl, rawurlencode($secretUrl)], $replacement, $text);
    }
}
