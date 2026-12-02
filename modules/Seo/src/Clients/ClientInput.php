<?php

namespace Modules\Seo\Clients;

/**
 * Tidies what a person types or pastes into the Add client form.
 */
class ClientInput
{
    /** Second-level labels that are part of the suffix, as in example.co.uk. */
    private const SUFFIX_LABELS = ['co', 'com', 'org', 'net', 'gov', 'ac', 'edu'];

    /**
     * The GA4 property number from whatever was pasted: the bare number,
     * "properties/123456789", or a GA4 address such as
     * analytics.google.com/analytics/web/#/p123456789/reports/... Returns
     * null for blank input and false when no property number can be found.
     */
    public static function ga4PropertyId(?string $input): string|false|null
    {
        $input = trim((string) $input);
        if ($input === '') {
            return null;
        }

        if (preg_match('/^(?:properties\/)?(\d{4,20})$/', $input, $m) === 1) {
            return $m[1];
        }

        // GA4 addresses carry the property as "p123456789", after the
        // account ("a12345p123456789") or on its own path segment.
        if (preg_match('/^https?:\/\//i', $input) === 1
            && preg_match('/(?:[\/#]|\ba\d+)p(\d{4,20})(?:[\/?&#]|$)/', $input, $m) === 1) {
            return $m[1];
        }

        return false;
    }

    /**
     * Brand terms guessed from a domain, for the person to edit:
     * "acme-plumbing.com" gives "acme plumbing, acme". Empty when the domain
     * gives nothing to go on.
     */
    public static function brandSuggestion(string $domain): string
    {
        $labels = explode('.', mb_strtolower(trim($domain)));
        if ($labels[0] === 'www') {
            array_shift($labels);
        }
        array_pop($labels);
        if (count($labels) > 1 && in_array(end($labels), self::SUFFIX_LABELS, true)) {
            array_pop($labels);
        }

        $name = (string) end($labels);
        $words = array_values(array_filter(explode('-', $name), fn (string $w) => $w !== ''));
        if ($words === []) {
            return '';
        }

        $terms = [implode(' ', $words)];
        // The first word alone is usually how people search for the brand,
        // unless it is too short to mean anything.
        if (count($words) > 1 && mb_strlen($words[0]) >= 3) {
            $terms[] = $words[0];
        }

        return implode(', ', $terms);
    }
}
