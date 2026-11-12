<?php

namespace App\Services\Uptime;

/**
 * Inspects an already-fetched homepage body for white-screens and PHP/WP
 * fatals that still return HTTP 200. Does not issue HTTP itself.
 *
 * Error signatures are matched by the shape of the real error output, not
 * by the words alone: a homepage listing a post titled "Fixing 'Allowed
 * memory size exhausted'" is a working site, and reporting it down on
 * every probe (with no way out but disabling monitoring) is worse than
 * useless.
 *   - PHP fatal / parse errors are only recognised with PHP's own trailer:
 *     " in /path/file.php on line N", " in /path/file.php:N" (uncaught
 *     exceptions) or a "Stack trace:" line. Memory-exhausted and
 *     execution-time errors are PHP fatals and carry the same trailer.
 *   - WordPress's "There has been a critical error on this website." only
 *     counts on a wp_die() error page (id="error-page" / wp-die-message) or
 *     a page with almost no other text.
 *
 * The per-site "skip body check" flag skips both the length check and the
 * signatures; only an explicitly configured required keyword still applies.
 */
class HomepageBodyCheck
{
    public const MIN_VISIBLE_CHARS = 50;

    public const BODY_SAMPLE_BYTES = 65536;

    /** Visible text at or below this is a bare error page, not a content page. */
    private const BARE_PAGE_MAX_CHARS = 600;

    private const WP_CRITICAL_ERROR = 'There has been a critical error';

    /**
     * PHP's error line: the label, the message, then where it happened.
     * HTML error display wraps the label and the location in <b>.
     */
    private const PHP_ERROR_PATTERN = '~(?:<b>)?(Fatal error|Parse error)(?:</b>)?:\s(?:(?!<br|\n\n).){1,1000}?(?:\son line\s(?:<b>)?\d+|\.php(?:</b>)?:\d+|Stack trace:)~is';

    /**
     * @param  bool  $skipBodyChecks  the site's "skip body check" flag: no
     *                                length check and no error signatures
     * @return string|null Failure reason, or null when the body looks fine.
     */
    public function evaluate(?string $body, ?string $requireKeyword = null, bool $skipBodyChecks = false): ?string
    {
        $raw = (string) $body;

        if (! $skipBodyChecks) {
            $sample = mb_substr($raw, 0, self::BODY_SAMPLE_BYTES);
            $visible = trim(html_entity_decode(strip_tags($sample), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            if ($visible === '' || mb_strlen($visible) < self::MIN_VISIBLE_CHARS) {
                return 'Homepage body too short (possible white screen)';
            }

            if (preg_match(self::PHP_ERROR_PATTERN, $sample, $m) === 1) {
                return 'Homepage contains error signature: '.ucfirst(strtolower($m[1])).':';
            }

            $isWpDiePage = str_contains($sample, 'id="error-page"') || str_contains($sample, 'wp-die-message');
            if (stripos($visible, self::WP_CRITICAL_ERROR) !== false
                && ($isWpDiePage || mb_strlen($visible) <= self::BARE_PAGE_MAX_CHARS)) {
                return 'Homepage contains error signature: '.self::WP_CRITICAL_ERROR;
            }
        }

        $keyword = trim((string) $requireKeyword);
        if ($keyword !== '' && mb_stripos($raw, $keyword) === false) {
            return 'Homepage missing required keyword';
        }

        return null;
    }
}
