<?php

namespace App\Services\Updates;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Tells whether an installed theme or plugin is the one an update would
 * install.
 *
 * WordPress asks wordpress.org about every installed theme and plugin by
 * folder name (slug). A custom theme or private plugin whose folder shares
 * its name with an unrelated directory entry is offered that entry's
 * releases as "updates", and applying one replaces the custom code
 * wholesale. That is how the nightly loop once overwrote a custom child
 * theme with an unrelated wordpress.org theme of the same folder name and
 * took the site down.
 *
 * Themes, in order:
 *   1. wordpress.org lists a theme with this slug: the installed theme must
 *      carry the same name (case, punctuation, entities and a trailing
 *      "Theme" ignored). Another name means a different theme.
 *   2. A child theme never gets updates of its own, so one is always
 *      refused. The snapshot has no parent field today (themes.items
 *      carries name, slug, version, new_version, active, auto_update,
 *      update_available), so a "template"/"parent" field is honoured when a
 *      Companion sends one, and otherwise a name with the word "child" in it
 *      marks a child theme.
 *   3. Not listed (a premium theme's own updater makes the offer): allowed.
 *   4. The directory could not be reached: held for tonight (unverified).
 *      Letting it through is what overwrote the custom theme.
 *
 * Plugins carry less in the snapshot (slug "folder/file.php", name,
 * version, new_version — no author, Update URI or package source), and
 * wordpress.org plugin names carry taglines and edition words, so only
 * strong evidence refuses one: the folder is listed, the version on offer
 * is exactly wordpress.org's current release (so the offer really comes
 * from the directory, not the plugin's own updater), and the two names have
 * no significant word in common. Unreachable directory: unverified, as for
 * themes. Not listed: allowed.
 *
 * Directory answers are kept for the life of the instance, so one nightly
 * run asks about each slug once however many sites have it. After a few
 * unreachable answers in a row the directory is treated as down for the
 * rest of the instance, so a wordpress.org outage can't stall a run (or a
 * page request) on hundreds of timeouts.
 */
class ThemeIdentityGuard
{
    /**
     * plugin_update_jobs.reason_code of an update skipped because the
     * installed item is not the one on offer. Held until an operator acts.
     */
    public const REASON_CODE = 'identity_mismatch';

    /**
     * plugin_update_jobs.reason_code of an update skipped for tonight only
     * because wordpress.org could not be asked. Retried the next night.
     */
    public const REASON_CODE_UNVERIFIED = 'identity_unverified';

    public const DIRECTORY_URL = 'https://api.wordpress.org/themes/info/1.2/';

    public const PLUGIN_DIRECTORY_URL = 'https://api.wordpress.org/plugins/info/1.2/';

    private const TIMEOUT_SECONDS = 8;

    /** Unreachable answers in a row before the directory counts as down. */
    private const UNKNOWN_TRIP_COUNT = 3;

    private const LISTED = 'listed';

    private const NOT_LISTED = 'not_listed';

    private const UNKNOWN = 'unknown';

    /** Words too generic to tie a plugin name to a directory listing. */
    private const GENERIC_WORDS = [
        'the', 'and', 'for', 'with', 'from', 'your', 'plugin', 'plugins', 'wordpress',
        'lite', 'pro', 'premium', 'free', 'addon', 'addons', 'extension', 'extensions',
        'theme', 'themes', 'by',
    ];

    /** @var array<string, array{status: string, name: ?string, version: ?string}> */
    private array $listings = [];

    private int $consecutiveUnknown = 0;

    /**
     * Why updating this item must not happen now, or null when it looks like
     * the item on offer.
     *
     * @param  string  $kind  plugin_update_jobs.target_kind ('theme' or 'plugin'); others pass
     * @param  array<string, mixed>  $item  one companion_snapshot themes.items / plugins.plugins entry
     * @return ?array{code: string, reason: string} code is REASON_CODE or REASON_CODE_UNVERIFIED
     */
    public function assess(string $kind, array $item): ?array
    {
        return match ($kind) {
            'theme' => $this->assessTheme($item),
            'plugin' => $this->assessPlugin($item),
            default => null,
        };
    }

    /**
     * Theme-only shorthand for assess(): the reason text, or null.
     *
     * @param  array<string, mixed>  $theme  one companion_snapshot themes.items entry
     */
    public function mismatchReason(array $theme): ?string
    {
        return $this->assessTheme($theme)['reason'] ?? null;
    }

    /**
     * @param  array<string, mixed>  $theme
     * @return ?array{code: string, reason: string}
     */
    private function assessTheme(array $theme): ?array
    {
        $slug = trim((string) ($theme['slug'] ?? ''));
        if ($slug === '') {
            return null;
        }

        $name = self::displayName($theme['name'] ?? '');
        $installed = $name !== '' ? "\"{$name}\"" : 'with no name';
        $offered = trim((string) ($theme['new_version'] ?? ''));
        $offeredLabel = $offered !== '' ? $offered : 'the offered';

        $listing = $this->listing('theme', $slug);
        if ($listing['status'] === self::LISTED) {
            $listedName = self::displayName($listing['name'] ?? '');
            if (self::sameName($name, $listedName)) {
                return null;
            }

            return self::mismatch(sprintf(
                'The installed theme is %s, but the wordpress.org theme in the folder "%s" is "%s"%s. Updating to %s would replace the installed theme with that unrelated theme.',
                $installed,
                $slug,
                $listedName,
                $listing['version'] ? " (latest {$listing['version']})" : '',
                $offeredLabel,
            ));
        }

        $parent = trim((string) ($theme['template'] ?? $theme['parent'] ?? ''));
        if ($parent !== '' && $parent !== $slug) {
            return self::mismatch(sprintf(
                'The installed theme %s is a child theme of "%s". A child theme gets no updates of its own, so the %s package is a different theme that shares the folder name "%s".',
                $installed,
                $parent,
                $offeredLabel,
                $slug,
            ));
        }

        if (preg_match('/\bchild\b/i', $name) === 1) {
            return self::mismatch(sprintf(
                'The installed theme %s is named as a child theme. A child theme gets no updates of its own, so the %s package is most likely a different theme that shares the folder name "%s".',
                $installed,
                $offeredLabel,
                $slug,
            ));
        }

        if ($listing['status'] === self::UNKNOWN) {
            return self::unverified(sprintf(
                'wordpress.org could not be asked whether the theme folder "%s" belongs to an unrelated directory theme, so the update to %s was not applied. It will be checked again next time.',
                $slug,
                $offeredLabel,
            ));
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $plugin
     * @return ?array{code: string, reason: string}
     */
    private function assessPlugin(array $plugin): ?array
    {
        $path = trim((string) ($plugin['slug'] ?? ''));
        if ($path === '') {
            return null;
        }

        // "folder/file.php" → "folder"; a single-file plugin "file.php" → "file".
        $slug = str_contains($path, '/') ? (string) strstr($path, '/', true) : (string) preg_replace('/\.php$/i', '', $path);
        if ($slug === '') {
            return null;
        }

        $name = self::displayName($plugin['name'] ?? '');
        $offered = trim((string) ($plugin['new_version'] ?? ''));
        $offeredLabel = $offered !== '' ? $offered : 'the offered';

        $listing = $this->listing('plugin', $slug);

        if ($listing['status'] === self::UNKNOWN) {
            return self::unverified(sprintf(
                'wordpress.org could not be asked whether the plugin folder "%s" belongs to an unrelated directory plugin, so the update to %s was not applied. It will be checked again next time.',
                $slug,
                $offeredLabel,
            ));
        }

        if ($listing['status'] !== self::LISTED) {
            return null;
        }

        $listedVersion = trim((string) ($listing['version'] ?? ''));
        if ($offered === '' || $listedVersion === '' || ! self::sameVersion($offered, $listedVersion)) {
            // The offer doesn't come from the directory listing (a premium
            // plugin's own updater, or a stale transient): no collision.
            return null;
        }

        $listedName = self::displayName($listing['name'] ?? '');
        if ($name === '' || self::namesOverlap($name, $listedName)) {
            return null;
        }

        return self::mismatch(sprintf(
            'The installed plugin is "%s", but the wordpress.org plugin in the folder "%s" is "%s" (latest %s), and that is the release on offer. Updating would replace the installed plugin with that unrelated plugin.',
            $name,
            $slug,
            $listedName,
            $listedVersion,
        ));
    }

    /**
     * @return array{code: string, reason: string}
     */
    private static function mismatch(string $reason): array
    {
        return ['code' => self::REASON_CODE, 'reason' => $reason];
    }

    /**
     * @return array{code: string, reason: string}
     */
    private static function unverified(string $reason): array
    {
        return ['code' => self::REASON_CODE_UNVERIFIED, 'reason' => $reason];
    }

    /**
     * Lenient plugin name match: the same name, one containing the other, or
     * a shared significant word. "Wordfence Security" matches "Wordfence
     * Security – Firewall, Malware Scan, and Login Security", and
     * "UpdraftPlus - Backup/Restore" matches "UpdraftPlus: WP Backup &
     * Migration Plugin"; "Acme Client Portal" does not match "Portal Kit".
     */
    public static function namesOverlap(string $a, string $b): bool
    {
        if (self::sameName($a, $b)) {
            return true;
        }

        $compact = fn (string $n): string => (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(self::displayName($n)));
        $ca = $compact($a);
        $cb = $compact($b);
        if ($ca !== '' && $cb !== '' && (str_contains($ca, $cb) || str_contains($cb, $ca))) {
            return true;
        }

        $words = function (string $n): array {
            $parts = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(self::displayName($n))) ?: [];

            return array_values(array_filter(
                $parts,
                fn (string $w) => mb_strlen($w) >= 3 && ! in_array($w, self::GENERIC_WORDS, true),
            ));
        };

        return array_intersect($words($a), $words($b)) !== [];
    }

    /** "1.2" and "1.2.0" are the same release. */
    private static function sameVersion(string $a, string $b): bool
    {
        $trim = fn (string $v): string => (string) preg_replace('/(\.0+)+$/', '', trim($v));

        return $trim($a) === $trim($b);
    }

    /**
     * Names compared the way a directory slug is derived from a theme name:
     * entities decoded, lower case, a trailing word "theme" and everything
     * but letters and digits dropped. "Twenty Twenty-Four" and
     * "twenty twenty four" match; "Studio Child Theme" and "Studio" don't.
     */
    public static function sameName(string $a, string $b): bool
    {
        $normalize = function (string $name): string {
            $n = mb_strtolower(self::displayName($name));
            $n = (string) preg_replace('/\s+theme\s*$/u', '', $n);

            return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $n);
        };

        $na = $normalize($a);

        return $na !== '' && $na === $normalize($b);
    }

    private static function displayName(mixed $name): string
    {
        return trim(html_entity_decode((string) $name, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * @return array{status: string, name: ?string, version: ?string}
     */
    private function listing(string $kind, string $slug): array
    {
        $key = $kind.':'.$slug;
        if (isset($this->listings[$key])) {
            return $this->listings[$key];
        }

        if ($this->consecutiveUnknown >= self::UNKNOWN_TRIP_COUNT) {
            return ['status' => self::UNKNOWN, 'name' => null, 'version' => null];
        }

        $listing = $this->fetchListing($kind, $slug);
        $this->consecutiveUnknown = $listing['status'] === self::UNKNOWN ? $this->consecutiveUnknown + 1 : 0;

        return $this->listings[$key] = $listing;
    }

    /**
     * wordpress.org answers an unknown slug with an error body (usually with
     * HTTP 404), so the body decides, not the status code alone.
     *
     * @return array{status: string, name: ?string, version: ?string}
     */
    private function fetchListing(string $kind, string $slug): array
    {
        $unknown = ['status' => self::UNKNOWN, 'name' => null, 'version' => null];

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->retry(2, 500, function (Throwable $exception): bool {
                    return $exception instanceof ConnectionException
                        || ($exception instanceof RequestException && $exception->response->serverError());
                }, throw: false)
                ->withHeaders(['User-Agent' => 'Clockwork-Monitoring/1.0 (+update-identity-check)'])
                ->get($kind === 'plugin' ? self::PLUGIN_DIRECTORY_URL : self::DIRECTORY_URL, [
                    'action' => $kind === 'plugin' ? 'plugin_information' : 'theme_information',
                    'request' => ['slug' => $slug],
                ]);
        } catch (Throwable) {
            return $unknown;
        }

        if ($response->serverError()) {
            return $unknown;
        }

        $body = $response->json();
        if (is_array($body) && isset($body['error'])) {
            return ['status' => self::NOT_LISTED, 'name' => null, 'version' => null];
        }

        if ($response->successful() && is_array($body) && is_string($body['name'] ?? null) && trim($body['name']) !== '') {
            return [
                'status' => self::LISTED,
                'name' => $body['name'],
                'version' => is_scalar($body['version'] ?? null) ? (string) $body['version'] : null,
            ];
        }

        if ($response->status() === 404) {
            return ['status' => self::NOT_LISTED, 'name' => null, 'version' => null];
        }

        return $unknown;
    }
}
