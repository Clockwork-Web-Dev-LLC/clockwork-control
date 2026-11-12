<?php

namespace App\Support;

/**
 * Read-modify-write of a .env file that cannot lose or tear an update.
 *
 * file_put_contents(LOCK_EX) truncates the file in place and only locks the
 * write, not the read before it: two saves at once each read the old file
 * and the second write drops the first's change, a request booting during
 * the write reads a half-written .env (APP_KEY, DB credentials missing), and
 * a full disk leaves it truncated. Here the whole read-modify-write runs
 * under one exclusive lock on a sidecar file, and the new contents go to a
 * temporary file in the same directory that is flushed and then renamed
 * over the target — so a reader sees either the old file or the new one.
 */
final class EnvFileWriter
{
    /**
     * @param  callable(string): ?string  $mutate  receives the current contents, returns the new contents, or null to abort without writing
     * @param  ?string  $seedPath  copied in as the starting contents when the target does not exist yet
     */
    public static function update(string $path, callable $mutate, ?string $seedPath = null): bool
    {
        // Zero-downtime deploys often symlink .env to a shared copy; renaming
        // over the link would replace it with a release-local file, so write
        // to the file it points at.
        if (is_link($path)) {
            $resolved = realpath($path);
            if ($resolved === false) {
                return false;
            }
            $path = $resolved;
        }

        $dir = dirname($path);
        $lock = @fopen($path.'.lock', 'c');
        if ($lock === false) {
            return false;
        }

        try {
            if (! flock($lock, LOCK_EX)) {
                return false;
            }

            if (is_file($path)) {
                $current = file_get_contents($path);
            } elseif ($seedPath !== null && is_file($seedPath)) {
                $current = file_get_contents($seedPath);
            } else {
                $current = '';
            }
            if ($current === false) {
                return false;
            }

            $new = $mutate($current);
            if ($new === null) {
                return false;
            }

            $tmp = @tempnam($dir, '.env.tmp.');
            if ($tmp === false) {
                return false;
            }

            try {
                @chmod($tmp, 0600);
                $handle = @fopen($tmp, 'wb');
                if ($handle === false) {
                    return false;
                }
                $written = fwrite($handle, $new);
                $flushed = fflush($handle) && (! function_exists('fsync') || fsync($handle));
                fclose($handle);

                if ($written !== strlen($new) || ! $flushed) {
                    return false;
                }

                if (! @rename($tmp, $path)) {
                    return false;
                }
                $tmp = null;
            } finally {
                if ($tmp !== null) {
                    @unlink($tmp);
                }
            }

            @chmod($path, 0600);

            return true;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
