<?php

namespace App\Services\Companion;

use App\Support\SsrfGuard;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Builds/acquires the Companion mu-plugin tarball. Extracted out of
 * CompanionInstaller (SSH transport) so PressableCompanionInstaller (async
 * command-execution transport) can share the exact same source-of-truth
 * logic without duplicating it — the tarball itself is transport-agnostic;
 * only how it gets onto the remote host differs.
 *
 * Source modes, in order of precedence:
 *   - dist_url:        fetch a published tarball, verify the configured sha256
 *   - local_path:      tar the release allow-list from a checkout
 *   - release_zip_url: fetch the GitHub release zip, verify it (see
 *                      fetchReleaseZipBytes()), tar its allow-list
 */
class CompanionTarballBuilder
{
    /**
     * What a Companion build ships, besides the loader — the same list as
     * the plugin's own bin/build-release-zip.sh. Everything else in a
     * developer checkout (tests/, bin/, .github/, .githooks/, dist/*.zip,
     * composer files, stray notes) stays out of every site's web-reachable
     * plugin directory.
     */
    public const COMPANION_RELEASE_ENTRIES = ['LICENSE', 'README.md', 'CHANGELOG.md', 'src', 'assets'];

    /**
     * Renegade's release contents besides the loader, from its
     * bin/build-release-zip.sh.
     */
    public const RENEGADE_RELEASE_ENTRIES = ['readme.txt', 'uninstall.php', 'LICENSE', 'src', 'assets', 'languages'];

    /**
     * Call $add(absolutePath, relativePath) for every file the release
     * allow-list names under $root. Symlinks are skipped (a link in a
     * checkout could point anywhere on this machine), as are macOS
     * metadata files.
     *
     * @param  list<string>  $entries
     * @param  callable(string, string): void  $add
     */
    private function eachReleaseFile(string $root, array $entries, callable $add): void
    {
        $root = rtrim($root, '/');

        foreach ($entries as $entry) {
            $path = $root.'/'.$entry;
            if (is_link($path)) {
                continue;
            }
            if (is_file($path)) {
                $add($path, $entry);

                continue;
            }
            if (! is_dir($path)) {
                continue;
            }

            $iter = new \RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                    static function (\SplFileInfo $current): bool {
                        $name = $current->getFilename();

                        return ! $current->isLink() && ! str_starts_with($name, '._') && $name !== '.DS_Store';
                    }
                )
            );

            foreach ($iter as $item) {
                /** @var \SplFileInfo $item */
                if ($item->isFile()) {
                    $add($item->getPathname(), substr($item->getPathname(), strlen($root) + 1));
                }
            }
        }
    }

    /**
     * Returns base64-encoded tar.gz of the plugin source, shaped so that
     * `tar -xzf - -C wp-content/mu-plugins/` lays down exactly:
     *   clockwork-companion.php
     *   clockwork-companion/{COMPANION_RELEASE_ENTRIES that exist}
     */
    public function acquire(): string
    {
        $distUrl = (string) config('clockwork.companion.dist_url');

        if ($distUrl !== '') {
            return $this->acquireFromDistUrl($distUrl);
        }

        $localPath = (string) config('clockwork.companion.local_path');
        if ($localPath !== '' && is_dir($localPath)) {
            return $this->acquireFromLocalPath($localPath);
        }

        $releaseZipUrl = trim((string) config('clockwork.companion.release_zip_url'));
        if ($releaseZipUrl !== '') {
            return $this->acquireFromReleaseZipUrl($releaseZipUrl);
        }

        return $this->acquireFromLocalPath($localPath);
    }

    /**
     * Fetch a published tarball over HTTPS, verify its sha256 against the
     * configured expected hash, and return base64-encoded bytes ready for
     * the push path.
     *
     * **Why this matters.** In local_path mode (default for dev), every
     * install/upgrade tars whatever is currently sitting at
     * `~/Projects/clockwork-companion/` and pushes it to all sites. If the
     * agency laptop is compromised, an attacker who modifies that directory
     * can ship malicious code to every site on the next install. dist_url
     * mode shifts the trust boundary to a hosted artifact: only signed,
     * checksummed published tarballs ever reach a site.
     *
     * **Format.** The published artifact is the SAME tar.gz produced by
     * `clockwork:build-companion-tarball` — i.e. when extracted at
     * `wp-content/mu-plugins/`, it lays down `clockwork-companion.php` +
     * `clockwork-companion/`. No zip → tar repacking step.
     *
     * **Hash source.** `CLOCKWORK_COMPANION_DIST_SHA256` is REQUIRED when
     * `CLOCKWORK_COMPANION_DIST_URL` is set. We refuse to deploy without a
     * verified hash — that would defeat the entire point of dist_url mode.
     */
    private function acquireFromDistUrl(string $url): string
    {
        $expectedHash = trim((string) config('clockwork.companion.dist_sha256'));
        if ($expectedHash === '') {
            throw new RuntimeException(
                'CLOCKWORK_COMPANION_DIST_URL is set but CLOCKWORK_COMPANION_DIST_SHA256 is empty — '
                .'refusing to deploy without a verified hash. Run `clockwork:build-companion-tarball` to '
                .'produce a fresh artifact + hash, then set both env vars.'
            );
        }

        if (! str_starts_with(strtolower($url), 'https://')) {
            throw new RuntimeException("Companion dist URL must use HTTPS: {$url}");
        }
        SsrfGuard::assertPublic($url);

        $response = Http::timeout(60)
            ->withOptions([
                'allow_redirects' => [
                    'max' => 5,
                    'strict' => true,
                    'protocols' => ['https'],
                    'on_redirect' => SsrfGuard::onRedirect(),
                ],
            ])
            ->get($url);
        if ($response->failed()) {
            throw new RuntimeException("Companion dist URL fetch failed: HTTP {$response->status()} from {$url}");
        }

        $bytes = $response->body();
        $actualHash = hash('sha256', $bytes);
        if (! hash_equals($expectedHash, $actualHash)) {
            throw new RuntimeException(
                'Companion dist tarball sha256 mismatch (refusing to deploy unverified source). '
                ."Expected {$expectedHash}, got {$actualHash}. The artifact at {$url} may have been "
                .'tampered with, or the env var is stale relative to a fresh publish.'
            );
        }

        return base64_encode($bytes);
    }

    private function acquireFromLocalPath(string $localPath): string
    {
        return base64_encode($this->buildLocalTarballBytes($localPath));
    }

    /**
     * Build the canonical Companion tarball from a local source directory and
     * return the raw bytes.
     *
     * Used by:
     *   - acquireFromLocalPath (dev install path, returns base64-of-this)
     *   - clockwork:build-companion-tarball (publish workflow, writes raw +
     *     sha256 to disk)
     *
     * The tarball is shaped so `tar -xzf - -C wp-content/mu-plugins/` produces:
     *   wp-content/mu-plugins/clockwork-companion.php   (loader)
     *   wp-content/mu-plugins/clockwork-companion/      (rest of source)
     */
    public function buildLocalTarballBytes(string $localPath): string
    {
        if ($localPath === '' || ! is_dir($localPath)) {
            throw new RuntimeException("Local plugin source not found at {$localPath}. Set CLOCKWORK_COMPANION_LOCAL_PATH or publish a dist URL.");
        }

        $loader = $localPath.'/clockwork-companion.php';
        if (! is_file($loader)) {
            throw new RuntimeException("Loader not found at {$loader}.");
        }

        // Stage the canonical mu-plugins layout in a temp dir, then tar it.
        $stage = sys_get_temp_dir().'/clockwork-companion-stage-'.Str::random(8);
        $sub = $stage.'/clockwork-companion';
        if (! mkdir($sub, 0755, true)) {
            throw new RuntimeException("Could not create staging dir {$sub}.");
        }

        try {
            copy($loader, $stage.'/clockwork-companion.php');

            $this->eachReleaseFile($localPath, self::COMPANION_RELEASE_ENTRIES, static function (string $from, string $relative) use ($sub): void {
                $target = $sub.'/'.$relative;
                if (! is_dir(dirname($target))) {
                    mkdir(dirname($target), 0755, true);
                }
                copy($from, $target);
            });
            $tarPath = $stage.'.tgz';
            // Run tar from stage dir so paths inside the archive are relative
            // (./clockwork-companion.php, ./clockwork-companion/...).
            // COPYFILE_DISABLE=1 stops macOS bsdtar from inserting AppleDouble
            // sidecar entries ('._foo') for files with extended attributes —
            // those would extract as real files on the Linux remote and pollute
            // mu-plugins/. --no-xattrs ensures no Apple extended attributes/pax
            // headers are included that trigger warnings in GNU tar.
            $cmd = sprintf('COPYFILE_DISABLE=1 tar --no-xattrs -czf %s -C %s .', escapeshellarg($tarPath), escapeshellarg($stage));
            exec($cmd, $out, $code);
            if ($code !== 0) {
                throw new RuntimeException('Local tar failed: '.implode("\n", $out));
            }

            $bytes = file_get_contents($tarPath);
            if ($bytes === false) {
                throw new RuntimeException("Could not read tarball at {$tarPath}.");
            }

            return $bytes;
        } finally {
            $this->rmTree($stage);
            @unlink($stage.'.tgz');
        }
    }

    private function rmTree(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }
        $iter = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iter as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($path);
    }

    /**
     * Build a standard WordPress plugin .zip package (clockwork-companion/...)
     * suitable for direct upload via wp-admin -> Plugins -> Add New -> Upload Plugin.
     */
    public function buildPluginZipBytes(?string $localPath = null): string
    {
        $localPath = $localPath ?: (string) config('clockwork.companion.local_path');
        if ($localPath === '' || ! is_dir($localPath)) {
            $releaseUrl = trim((string) config('clockwork.companion.release_zip_url'));
            if ($releaseUrl !== '') {
                return $this->fetchReleaseZipBytes($releaseUrl, 'Companion', 'clockwork.companion.release_zip_sha256');
            }

            throw new RuntimeException("Local plugin source not found at {$localPath}. Set CLOCKWORK_COMPANION_LOCAL_PATH.");
        }

        $loader = $localPath.'/clockwork-companion.php';
        if (! is_file($loader)) {
            throw new RuntimeException("Loader not found at {$loader}.");
        }

        $zipFile = sys_get_temp_dir().'/clockwork-companion-'.Str::random(8).'.zip';
        $zip = new \ZipArchive;
        if ($zip->open($zipFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Could not create zip file at {$zipFile}.");
        }

        // Add main loader as clockwork-companion/clockwork-companion.php
        $zip->addFile($loader, 'clockwork-companion/clockwork-companion.php');

        $this->eachReleaseFile($localPath, self::COMPANION_RELEASE_ENTRIES, static function (string $from, string $relative) use ($zip): void {
            $zip->addFile($from, 'clockwork-companion/'.$relative);
        });
        $zip->close();
        $bytes = file_get_contents($zipFile);
        @unlink($zipFile);

        if ($bytes === false) {
            throw new RuntimeException("Failed to read generated zip file from {$zipFile}.");
        }

        return $bytes;
    }

    /**
     * Build a standard WordPress plugin .zip package (clockwork-renegade/...)
     * suitable for direct upload via wp-admin -> Plugins -> Add New -> Upload Plugin.
     */
    public function buildRenegadeZipBytes(?string $localPath = null): string
    {
        $localPath = $localPath ?: (string) config('clockwork.renegade.local_path');
        if ($localPath === '' || ! is_dir($localPath)) {
            $releaseUrl = trim((string) config('clockwork.renegade.release_zip_url'));
            if ($releaseUrl !== '') {
                return $this->fetchReleaseZipBytes($releaseUrl, 'Renegade', 'clockwork.renegade.release_zip_sha256');
            }

            throw new RuntimeException("Local Renegade plugin source not found at {$localPath}. Set CLOCKWORK_RENEGADE_LOCAL_PATH.");
        }

        $loader = $localPath.'/clockwork-renegade.php';
        if (! is_file($loader)) {
            throw new RuntimeException("Renegade loader not found at {$loader}.");
        }

        $zipFile = sys_get_temp_dir().'/clockwork-renegade-'.Str::random(8).'.zip';
        $zip = new \ZipArchive;
        if ($zip->open($zipFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Could not create zip file at {$zipFile}.");
        }

        $zip->addFile($loader, 'clockwork-renegade/clockwork-renegade.php');

        $this->eachReleaseFile($localPath, self::RENEGADE_RELEASE_ENTRIES, static function (string $from, string $relative) use ($zip): void {
            $zip->addFile($from, 'clockwork-renegade/'.$relative);
        });
        $zip->close();
        $bytes = file_get_contents($zipFile);
        @unlink($zipFile);

        if ($bytes === false) {
            throw new RuntimeException("Failed to read generated zip file from {$zipFile}.");
        }

        return $bytes;
    }

    /**
     * Fetch a published WordPress plugin .zip package from GitHub Releases when
     * no local source repository checkout exists on disk (e.g. self-hosted
     * Clockwork Control instances), and verify it before anything is built
     * from it — these bytes are pushed to every site in the fleet.
     *
     * Verification, strongest first:
     *   1. A pinned hash ($pinConfigKey, e.g. CLOCKWORK_COMPANION_RELEASE_ZIP_SHA256)
     *      must match. This is the only check that holds if the release
     *      itself is replaced, since a pin is set out of band.
     *   2. Otherwise the release's `<zip>.sha256` sidecar (both plugins'
     *      release workflows publish one) must be present and match. It
     *      comes from the same place as the zip, so it catches corruption,
     *      truncation and a swapped asset, not a compromised release.
     *   3. With neither, the download is refused unless
     *      clockwork.companion.release_zip_require_checksum is false.
     */
    private function fetchReleaseZipBytes(string $url, string $label, string $pinConfigKey): string
    {
        if (! str_starts_with(strtolower($url), 'https://')) {
            throw new RuntimeException("{$label} release zip URL must use HTTPS: {$url}");
        }
        SsrfGuard::assertPublic($url);

        $response = Http::timeout(60)
            ->withOptions([
                'allow_redirects' => [
                    'max' => 5,
                    'strict' => true,
                    'protocols' => ['https'],
                    'on_redirect' => SsrfGuard::onRedirect(),
                ],
            ])
            ->get($url);
        if ($response->failed()) {
            throw new RuntimeException("{$label} release zip fetch failed: HTTP {$response->status()} from {$url}");
        }

        $bytes = $response->body();
        if (! str_starts_with($bytes, "PK\x03\x04")) {
            throw new RuntimeException("{$label} release zip from {$url} is not a valid ZIP archive.");
        }

        $actual = hash('sha256', $bytes);
        $pinned = strtolower(trim((string) config($pinConfigKey)));

        if ($pinned !== '') {
            if (! hash_equals($pinned, $actual)) {
                throw new RuntimeException(
                    "{$label} release zip sha256 mismatch against the pinned hash (refusing to deploy). Expected {$pinned}, got {$actual} from {$url}."
                );
            }

            return $bytes;
        }

        $published = $this->fetchPublishedSha256($url, $label);
        if ($published !== null) {
            if (! hash_equals($published, $actual)) {
                throw new RuntimeException(
                    "{$label} release zip sha256 mismatch against the release's .sha256 file (refusing to deploy). Expected {$published}, got {$actual} from {$url}."
                );
            }

            return $bytes;
        }

        if ((bool) config('clockwork.companion.release_zip_require_checksum', true)) {
            throw new RuntimeException(
                "{$label} release zip from {$url} has no published .sha256 and no pinned hash is configured — refusing to deploy unverified code. "
                ."Pin one with {$this->pinEnvName($pinConfigKey)}, or set CLOCKWORK_RELEASE_ZIP_REQUIRE_CHECKSUM=false to accept it unverified."
            );
        }

        Log::warning('companion.release_zip_unverified', ['label' => $label, 'url' => $url, 'sha256' => $actual]);

        return $bytes;
    }

    /**
     * The hash in the release's `<zip>.sha256` asset (`sha256sum` format:
     * "<hex>  <name>"), or null when the release has none (404). Any other
     * failure throws: an unreachable or unreadable checksum is not the same
     * as a release that never published one.
     */
    private function fetchPublishedSha256(string $zipUrl, string $label): ?string
    {
        $queryAt = strpos($zipUrl, '?');
        $sidecarUrl = $queryAt === false
            ? $zipUrl.'.sha256'
            : substr($zipUrl, 0, $queryAt).'.sha256'.substr($zipUrl, $queryAt);

        SsrfGuard::assertPublic($sidecarUrl);
        $response = Http::timeout(30)
            ->withOptions([
                'allow_redirects' => [
                    'max' => 5,
                    'strict' => true,
                    'protocols' => ['https'],
                    'on_redirect' => SsrfGuard::onRedirect(),
                ],
            ])
            ->get($sidecarUrl);

        if ($response->status() === 404) {
            return null;
        }
        if ($response->failed()) {
            throw new RuntimeException("{$label} release checksum fetch failed: HTTP {$response->status()} from {$sidecarUrl}");
        }
        if (preg_match('/^\s*([0-9a-fA-F]{64})\b/', $response->body(), $m) !== 1) {
            throw new RuntimeException("{$label} release checksum at {$sidecarUrl} is not a sha256 line.");
        }

        return strtolower($m[1]);
    }

    private function pinEnvName(string $configKey): string
    {
        return str_starts_with($configKey, 'clockwork.renegade.')
            ? 'CLOCKWORK_RENEGADE_RELEASE_ZIP_SHA256'
            : 'CLOCKWORK_COMPANION_RELEASE_ZIP_SHA256';
    }

    /**
     * Acquire the canonical Companion tarball by downloading the latest
     * GitHub Release .zip, extracting its `clockwork-companion/` folder to a
     * temporary directory, and building the tarball from it.
     */
    private function acquireFromReleaseZipUrl(string $url): string
    {
        $zipBytes = $this->fetchReleaseZipBytes($url, 'Companion', 'clockwork.companion.release_zip_sha256');
        $tmpZip = sys_get_temp_dir().'/clockwork-companion-release-'.Str::random(8).'.zip';
        $extractDir = sys_get_temp_dir().'/clockwork-companion-extract-'.Str::random(8);

        if (file_put_contents($tmpZip, $zipBytes) === false) {
            throw new RuntimeException("Could not write temporary release zip to {$tmpZip}.");
        }

        $zip = new \ZipArchive;
        if ($zip->open($tmpZip) !== true) {
            @unlink($tmpZip);
            throw new RuntimeException("Could not open Companion release zip at {$tmpZip}.");
        }

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = (string) $zip->getNameIndex($i);
                if (
                    $entryName === ''
                    || str_contains($entryName, "\0")
                    || str_contains($entryName, '\\')
                    || str_starts_with($entryName, '/')
                    || in_array('..', explode('/', $entryName), true)
                ) {
                    throw new RuntimeException("Unsafe path in Companion release zip: {$entryName}");
                }

                $opsys = 0;
                $extAttr = 0;
                if ($zip->getExternalAttributesIndex($i, $opsys, $extAttr, \ZipArchive::FL_UNCHANGED)) {
                    $unixMode = ($extAttr >> 16) & 0xFFFF;
                    if (($unixMode & 0170000) === 0120000) {
                        throw new RuntimeException("Refusing symlink entry in Companion release zip: {$entryName}");
                    }
                }
            }

            if (! mkdir($extractDir, 0755, true) || ! $zip->extractTo($extractDir)) {
                throw new RuntimeException("Could not extract Companion release zip to {$extractDir}.");
            }
            $zip->close();

            $sourceRoot = is_dir($extractDir.'/clockwork-companion')
                ? $extractDir.'/clockwork-companion'
                : $extractDir;

            return base64_encode($this->buildLocalTarballBytes($sourceRoot));
        } finally {
            @unlink($tmpZip);
            $this->rmTree($extractDir);
        }
    }
}
