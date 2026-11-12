<?php

namespace App\Services\Screenshots;

use App\Models\Site;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class SiteScreenshotService
{
    /**
     * Known MD5 hash of Automattic mShots 'still generating' default placeholder image (8,737 bytes).
     */
    public const MSHOTS_PLACEHOLDER_MD5 = 'e89e34619e53928489a0c703c761cd58';

    /**
     * Screenshots live on the private disk and are served through the
     * authenticated `sites.screenshot` route. On the public disk they were
     * reachable by anyone at the guessable /storage/screenshots/{id}.jpg,
     * which listed the fleet's client sites to the internet.
     */
    public const DISK = 'local';

    /** Directory, on both disks, that holds one screenshot per site. */
    public const DIRECTORY = 'screenshots';

    /**
     * Capture or refresh the homepage screenshot for a given site.
     * Fetches from Automattic's mShots service and caches the resulting JPEG on the private disk.
     */
    public function capture(Site $site, bool $force = false): bool
    {
        // Don't re-capture if we already captured within the last 7 days unless forced
        if (! $force
            && $site->screenshot_captured_at
            && $site->screenshot_captured_at->isAfter(now()->subDays(7))
            && $this->storedPath($site) !== null) {
            return true;
        }

        try {
            $targetUrl = 'https://'.$site->domain;
            $mshotsUrl = 'https://s0.wp.com/mshots/v1/'.rawurlencode($targetUrl).'?w=800';

            $response = Http::timeout(15)
                ->withHeaders([
                    'User-Agent' => 'ClockworkControl/1.3.0 (+https://clockworkcontrol.com)',
                ])
                ->get($mshotsUrl);

            if (! $response->successful()) {
                Log::warning("Failed to fetch mShots screenshot for site {$site->domain}", [
                    'status' => $response->status(),
                ]);

                return false;
            }

            $effectiveUri = (string) ($response->effectiveUri() ?? '');
            if (str_contains($effectiveUri, '/mshots/v1/default') || str_ends_with($effectiveUri, '/default')) {
                Log::info("mShots returned default placeholder for site {$site->domain} (still generating)");

                return false;
            }

            $body = $response->body();
            // Validate that we received non-empty binary image content and not the known Automattic placeholder image
            if (strlen($body) < 100 || md5($body) === self::MSHOTS_PLACEHOLDER_MD5) {
                Log::info("mShots screenshot rejected for site {$site->domain} (empty body or known placeholder hash)");

                return false;
            }

            $filename = self::DIRECTORY."/{$site->id}.jpg";
            Storage::disk(self::DISK)->put($filename, $body);
            Storage::disk('public')->delete($filename);

            $site->update([
                'screenshot_path' => $filename,
                'screenshot_captured_at' => now(),
            ]);

            return true;
        } catch (Throwable $e) {
            Log::warning("Exception capturing screenshot for {$site->domain}: ".$e->getMessage());

            return false;
        }
    }

    /**
     * The site's screenshot path on the private disk, or null when there is
     * none. A screenshot still sitting on the public disk from before
     * screenshots were made private is moved across (and the public copy
     * deleted) the first time it is looked up.
     */
    public function storedPath(Site $site): ?string
    {
        $path = $site->screenshot_path;
        if (! is_string($path) || $path === '' || str_contains($path, '..')) {
            return null;
        }

        $private = Storage::disk(self::DISK);
        if ($private->exists($path)) {
            return $path;
        }

        return $this->moveToPrivate($path) ? $path : null;
    }

    /**
     * Move one file from the public disk to the same path on the private
     * disk and delete the public copy. When the private disk already has the
     * file (a newer capture), only the public copy is deleted. False when
     * there is no public copy or the private write failed.
     */
    public function moveToPrivate(string $path): bool
    {
        $public = Storage::disk('public');
        if (! $public->exists($path)) {
            return false;
        }

        $private = Storage::disk(self::DISK);
        if (! $private->exists($path)) {
            $bytes = $public->get($path);
            if ($bytes === null || ! $private->put($path, $bytes)) {
                return false;
            }
        }

        return $public->delete($path);
    }
}
