<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

class EnforceInstallerGate
{
    /**
     * Test isolation fake for installation state.
     */
    public static ?bool $fakeInstalled = null;

    /**
     * When true during unit tests, allows testing real file-based and auto-heal gate behavior.
     */
    public static bool $ignoreUnitTestBypass = false;

    /**
     * Override installation state during tests.
     */
    public static function fake(?bool $installed = true): void
    {
        static::$fakeInstalled = $installed;
    }

    public static ?string $customSentinelPath = null;

    /**
     * Get the sentinel path that marks the installation as complete.
     */
    public static function sentinelPath(): string
    {
        if (static::$customSentinelPath !== null) {
            return static::$customSentinelPath;
        }

        if (app()->runningUnitTests()) {
            $token = getenv('TEST_TOKEN') ?: '1';

            return storage_path("installed_test_{$token}");
        }

        return storage_path('installed');
    }

    /**
     * Path of the one-time token file `clockwork:installer:reopen` writes to
     * reopen the installer on an installed app.
     *
     * Under parallel tests every worker shares one storage directory, so the
     * file is per worker (as with sentinelPath()): otherwise a test that
     * reopens the installer in one worker makes every installer request in
     * the others demand a reopen token.
     */
    public static function reopenTokenPath(): string
    {
        if (app()->runningUnitTests()) {
            $token = getenv('TEST_TOKEN') ?: '1';

            return storage_path("installer_reopened_test_{$token}");
        }

        return storage_path('installer_reopened');
    }

    /**
     * Determine whether Clockwork Control has completed initial installation.
     */
    public static function isInstalled(): bool
    {
        if (static::$fakeInstalled !== null) {
            return static::$fakeInstalled;
        }

        if (app()->runningUnitTests() && ! static::$ignoreUnitTestBypass) {
            return true;
        }

        return file_exists(static::sentinelPath());
    }

    public const DB_POPULATED = 'populated';

    public const DB_EMPTY = 'empty';

    public const DB_UNREACHABLE = 'unreachable';

    /**
     * Check if the database contains existing active user accounts.
     */
    public static function hasExistingDatabase(): bool
    {
        return static::databaseState() === self::DB_POPULATED;
    }

    /**
     * Whether the configured database has active users (populated), is
     * reachable without them (empty — a fresh install), or could not be
     * queried at all (unreachable).
     */
    public static function databaseState(): string
    {
        if (empty(config('app.key'))) {
            return self::DB_EMPTY;
        }

        try {
            return Schema::hasTable('users') && User::query()->whereNull('revoked_at')->exists()
                ? self::DB_POPULATED
                : self::DB_EMPTY;
        } catch (\Throwable) {
            return self::DB_UNREACHABLE;
        }
    }

    /**
     * True when the environment has been configured past a fresh checkout,
     * so it should be treated as installed even when the sentinel file is
     * gone and the database cannot be reached to prove it. A fresh checkout
     * runs on .env.example: file sessions and cache, and an empty
     * DB_PASSWORD. The web installer switches sessions and cache to the
     * database, and a real MySQL install has a password.
     */
    public static function environmentLooksInstalled(): bool
    {
        return config('session.driver') === 'database'
            || config('cache.default') === 'database'
            || (string) config('database.connections.mysql.password', '') !== '';
    }

    /**
     * Write the sentinel file to mark the installation as complete.
     *
     * @param  array<string, mixed>  $data
     */
    public static function writeSentinel(array $data = []): void
    {
        $payload = array_merge([
            'installed_at' => now()->toIso8601String(),
            'version' => config('clockwork.version', '1.1.0'),
        ], $data);

        file_put_contents(
            static::sentinelPath(),
            json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
    }

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $isInstalled = static::isInstalled();

        if ($isInstalled) {
            // Allow the post-install celebration once — the installer writes the
            // sentinel then redirects here. Subsequent visits 404 like every
            // other installer route.
            if ($request->is('install/done') && $request->session()->has('install.just_installed')) {
                return $next($request);
            }

            // Hard 404 on any installer route once installed — eliminates replay or bookmark probing.
            if ($request->is('install') || $request->is('install/*')) {
                abort(404);
            }

            return $next($request);
        }

        // Auto-heal / unlock for existing installations:
        // If the database already has active users and the operator has not explicitly
        // reopened the installer via the CLI sentinel (storage/installer_reopened),
        // automatically seal the gate with the sentinel and deny unauthenticated access
        // to the installer wizard.
        $reopened = file_exists(static::reopenTokenPath());
        $databaseState = static::$fakeInstalled === null ? static::databaseState() : self::DB_EMPTY;

        if (
            static::$fakeInstalled === null &&
            $databaseState === self::DB_POPULATED &&
            ! $reopened
        ) {
            static::writeSentinel([
                'auto_healed' => true,
            ]);

            // Resealed installation: installer routes must 404
            if ($request->is('install') || $request->is('install/*')) {
                abort(404);
            }

            return $next($request);
        }

        // Fail closed: with storage/installed missing and the database down we
        // cannot tell an installed app from a fresh one, and opening the
        // unauthenticated installer on an installed app would let anyone
        // re-point it at their own database and admin account. Only an
        // environment that still looks like a fresh checkout gets the
        // installer; an operator can always reopen it from the CLI.
        if ($databaseState === self::DB_UNREACHABLE && static::environmentLooksInstalled() && ! $reopened) {
            return response()->view('install.error', [
                'message' => 'Clockwork Control cannot reach its database. The installer stays locked while the '
                    .'database is unavailable; restore the database connection, or run '
                    .'`php artisan clockwork:installer:reopen` on the server to reinstall deliberately.',
            ], 503);
        }

        // If reopened via CLI (`clockwork:installer:reopen`), enforce the one-time
        // reopen token stored in `storage/installer_reopened` so unauthenticated
        // internet scanners cannot hijack `/install` during maintenance.
        $reopenPath = static::reopenTokenPath();
        if (file_exists($reopenPath)) {
            $expectedToken = trim((string) @file_get_contents($reopenPath));
            if ($expectedToken !== '' && ($request->is('install') || $request->is('install/*'))) {
                $givenToken = (string) $request->query('reopen_token', '');
                if ($givenToken !== '' && hash_equals($expectedToken, $givenToken)) {
                    $request->session()->put('install.reopen_verified', $expectedToken);
                }

                $verifiedToken = (string) $request->session()->get('install.reopen_verified', '');
                if ($verifiedToken === '' || ! hash_equals($expectedToken, $verifiedToken)) {
                    abort(403, 'A valid installer reopen token is required.');
                }
            }
        }

        // Pre-installation gate: allow installer wizard, health check, and static assets.
        if (
            $request->is('install') ||
            $request->is('install/*') ||
            $request->is('up') ||
            $request->is('build/*') ||
            $request->is('favicon.ico')
        ) {
            return $next($request);
        }

        return redirect()->route('install.welcome');
    }
}
