<?php

namespace App\Services\Sites;

/**
 * The one check for "is this a system user name we can hand to `sudo -u`".
 *
 * Matches what Linux useradd accepts by default and what the hosting panels
 * the importers read from create: a letter or underscore first, then letters,
 * digits, `_`, `-` or `.`, at most 32 characters. Dots matter: some panels
 * derive the user from the domain. A leading `-` (option injection) and
 * anything shell-special are rejected. Callers must refuse to act when this
 * fails rather than fall back to running as another user.
 */
final class SiteUserName
{
    public static function isValid(?string $user): bool
    {
        return $user !== null && preg_match('/^[a-z_][a-z0-9_.-]{0,31}$/i', $user) === 1;
    }
}
