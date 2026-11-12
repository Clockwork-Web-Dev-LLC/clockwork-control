<?php

namespace App\Services\Updates;

use App\Models\Site;
use App\Support\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Service for managing Clockwork Control Core self-updates,
 * checking upstream GitHub releases, tracking the companion plugin
 * fleet deployment state, and safely running operator-triggered updates.
 */
class SystemUpdateService
{
    public const CACHE_KEY_RELEASE = 'clockwork.system_updates.latest_release';

    /** A release version or tag: 1.2.3, v1.2.3, 1.2.3-rc.1. */
    public const VERSION_PATTERN = '/^v?\d+(\.\d+){1,3}([-+][0-9A-Za-z.-]+)?$/';

    public const SETTING_LAST_CHECKED = 'updates.last_checked_at';

    public const SETTING_LAST_APPLY_RESULT = 'updates.last_apply_result';

    private const LOCK_KEY = 'clockwork.system_updates.apply';

    /** Longer than every step's timeout added together. */
    private const LOCK_SECONDS = 1800;

    public function __construct(
        private readonly Settings $settings,
    ) {}

    /**
     * Current installed Clockwork Control version.
     */
    public function getCurrentVersion(): string
    {
        $version = (string) config('clockwork.version', '1.1.0');

        return ltrim($version, 'v');
    }

    /**
     * Inspect local Git repository state if available.
     *
     * @return array{is_git: bool, branch: ?string, commit: ?string, is_clean: bool, commit_date: ?string}
     */
    public function getGitInfo(): array
    {
        $basePath = base_path();
        // file_exists, not is_dir: in a git worktree `.git` is a file.
        if (! file_exists($basePath.'/.git')) {
            return [
                'is_git' => false,
                'branch' => null,
                'commit' => null,
                'is_clean' => true,
                'commit_date' => null,
            ];
        }

        try {
            $branch = trim(Process::path($basePath)->run('git rev-parse --abbrev-ref HEAD')->output()) ?: 'main';
            $commit = trim(Process::path($basePath)->run('git rev-parse --short HEAD')->output()) ?: null;
            $isClean = trim(Process::path($basePath)->run('git status --porcelain')->output()) === '';
            $commitDate = trim(Process::path($basePath)->run('git log -1 --format=%cd --date=relative')->output()) ?: null;

            return [
                'is_git' => true,
                'branch' => $branch,
                'commit' => $commit,
                'is_clean' => $isClean,
                'commit_date' => $commitDate,
            ];
        } catch (Throwable $e) {
            Log::debug('Could not inspect git repository state: '.$e->getMessage());

            return [
                'is_git' => true,
                'branch' => null,
                'commit' => null,
                'is_clean' => true,
                'commit_date' => null,
            ];
        }
    }

    /**
     * Timestamp of the last time updates were checked.
     */
    public function getLastCheckedAt(): ?Carbon
    {
        $raw = $this->settings->get(self::SETTING_LAST_CHECKED);
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return Carbon::parse($raw);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Check for Clockwork Control updates against the upstream release channel.
     *
     * @param  bool  $force  If true, ignores cache and forces a fresh query.
     * @return array{
     *   current_version: string,
     *   latest_version: string,
     *   has_update: bool,
     *   release_name: ?string,
     *   release_notes: ?string,
     *   published_at: ?Carbon,
     *   checked_at: ?Carbon,
     *   html_url: ?string,
     *   channel: string,
     *   git: array,
     *   error: ?string,
     * }
     */
    public function checkForUpdates(bool $force = false): array
    {
        $currentVersion = $this->getCurrentVersion();
        $gitInfo = $this->getGitInfo();
        $channel = (string) config('clockwork.updates.channel', 'stable');
        $cacheTtl = (int) config('clockwork.updates.cache_ttl', 43200);

        if (! $force) {
            $cached = Cache::get(self::CACHE_KEY_RELEASE);
            if (is_array($cached)) {
                $lastChecked = $this->getLastCheckedAt();

                return [
                    'current_version' => $currentVersion,
                    'latest_version' => $cached['version'] ?? $currentVersion,
                    'has_update' => (bool) ($cached['has_update'] ?? false),
                    'release_name' => $cached['name'] ?? null,
                    'release_notes' => $cached['notes'] ?? null,
                    'published_at' => ! empty($cached['published_at']) ? Carbon::parse($cached['published_at']) : null,
                    'checked_at' => $lastChecked,
                    'html_url' => $cached['html_url'] ?? null,
                    'channel' => $channel,
                    'git' => $gitInfo,
                    'error' => null,
                ];
            }
        }

        $apiUrl = (string) config(
            'clockwork.updates.api_url',
            'https://api.github.com/repos/Clockwork-Web-Dev-LLC/clockwork-control/releases/latest'
        );

        $errorMsg = null;
        $latestVersion = $currentVersion;
        $hasUpdate = false;
        $releaseName = null;
        $releaseNotes = null;
        $publishedAt = null;
        $htmlUrl = null;

        try {
            $response = Http::timeout(8)
                ->withHeaders([
                    'Accept' => 'application/vnd.github.v3+json',
                    'User-Agent' => 'Clockwork-Control/'.$currentVersion,
                ])
                ->get($apiUrl);

            if ($response->successful()) {
                $data = $response->json();
                $rawTag = (string) ($data['tag_name'] ?? '');
                $latestVersion = ltrim($rawTag, 'v') ?: $currentVersion;
                $releaseName = (string) ($data['name'] ?? 'Version '.$latestVersion);
                $releaseNotes = (string) ($data['body'] ?? '');
                $htmlUrl = (string) ($data['html_url'] ?? '');

                if (! empty($data['published_at'])) {
                    $publishedAt = Carbon::parse($data['published_at']);
                }

                // If remote tag is newer than current installed version
                $hasUpdate = version_compare($latestVersion, $currentVersion, '>');

                // Store in cache
                Cache::put(self::CACHE_KEY_RELEASE, [
                    'version' => $latestVersion,
                    'tag' => $rawTag,
                    'has_update' => $hasUpdate,
                    'name' => $releaseName,
                    'notes' => $releaseNotes,
                    'published_at' => $publishedAt?->toIso8601String(),
                    'html_url' => $htmlUrl,
                ], $cacheTtl);
            } else {
                $errorMsg = 'Could not retrieve latest release from update server (HTTP '.$response->status().').';
            }
        } catch (Throwable $e) {
            Log::warning('Clockwork update check failed: '.$e->getMessage());
            $errorMsg = 'Could not reach update server. Please check your internet connection.';
        }

        $checkedAt = now();
        $this->settings->put(self::SETTING_LAST_CHECKED, $checkedAt->toIso8601String());

        return [
            'current_version' => $currentVersion,
            'latest_version' => $latestVersion,
            'has_update' => $hasUpdate,
            'release_name' => $releaseName,
            'release_notes' => $releaseNotes,
            'published_at' => $publishedAt,
            'checked_at' => $checkedAt,
            'html_url' => $htmlUrl,
            'channel' => $channel,
            'git' => $gitInfo,
            'error' => $errorMsg,
        ];
    }

    /**
     * Overview of the Companion plugin fleet rollout across client WordPress sites.
     *
     * @return array{
     *   bundled_version: string,
     *   total_sites: int,
     *   installed_sites: int,
     *   up_to_date: int,
     *   needs_update: int,
     *   uninstalled: int,
     *   versions: array<string, int>,
     *   renegade: array{bundled_version: string, total_sites: int, installed_sites: int, up_to_date: int, needs_update: int, uninstalled: int, versions: array<string, int>},
     * }
     */
    public function getCompanionFleetStatus(): array
    {
        $sites = Site::query()
            ->hostMonitored()
            ->get(['id', 'domain', 'companion_installed', 'companion_version', 'companion_variant']);

        $isRenegade = fn (Site $site): bool => $site->companion_variant === 'renegade';

        $companion = $this->fleetStatusFor(
            $sites->reject($isRenegade),
            ltrim((string) config('clockwork.companion.version', '1.34.0'), 'v'),
        );
        $renegade = $this->fleetStatusFor(
            $sites->filter($isRenegade)->where('companion_installed', true),
            ltrim((string) config('clockwork.renegade.version', '1.0.0'), 'v'),
        );

        // Top-level keys stay Companion-only (existing consumers); Renegade
        // sites are tracked against their own plugin version under `renegade`.
        return $companion + ['renegade' => $renegade];
    }

    /**
     * @param  Collection<int, Site>  $sites
     * @return array{bundled_version: string, total_sites: int, installed_sites: int, up_to_date: int, needs_update: int, uninstalled: int, versions: array<string, int>}
     */
    private function fleetStatusFor($sites, string $bundledVersion): array
    {
        $totalSites = $sites->count();
        $installedSites = $sites->where('companion_installed', true);

        $upToDate = 0;
        $needsUpdate = 0;
        $versions = [];

        foreach ($installedSites as $site) {
            $siteVer = ltrim((string) $site->companion_version, 'v');
            if ($siteVer === '') {
                $siteVer = 'unknown';
            }

            $versions[$siteVer] = ($versions[$siteVer] ?? 0) + 1;

            if ($siteVer !== 'unknown' && version_compare($siteVer, $bundledVersion, '>=')) {
                $upToDate++;
            } else {
                $needsUpdate++;
            }
        }

        return [
            'bundled_version' => $bundledVersion,
            'total_sites' => $totalSites,
            'installed_sites' => $installedSites->count(),
            'up_to_date' => $upToDate,
            'needs_update' => $needsUpdate,
            'uninstalled' => $totalSites - $installedSites->count(),
            'versions' => $versions,
        ];
    }

    /**
     * Operator-triggered execution of the application update pipeline.
     *
     * Runs preflight checks, pulls latest code via git if in git repository,
     * updates composer dependencies if changed, executes migrations with
     * rollback protection, and warms caches.
     *
     * Updates to exactly the release the UI showed ($targetVersion, or the
     * release cached by the last checkForUpdates() when none is given),
     * never to whatever the branch head happens to be. One update at a
     * time: a second request while one runs is refused.
     *
     * @return array{success: bool, steps: list<array{step: string, success: bool, output: string}>, error?: string}
     */
    public function applyUpdate(?string $targetVersion = null): array
    {
        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS);
        if (! $lock->get()) {
            return [
                'success' => false,
                'steps' => [],
                'error' => 'Another update is already running. Wait for it to finish, then check the result on this page.',
            ];
        }

        try {
            return $this->applyUpdateLocked($targetVersion);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{success: bool, steps: list<array{step: string, success: bool, output: string}>, error?: string}
     */
    private function applyUpdateLocked(?string $targetVersion): array
    {
        $basePath = base_path();
        $gitInfo = $this->getGitInfo();
        $steps = [];

        // 1. Preflight safety check
        if ($gitInfo['is_git'] && ! $gitInfo['is_clean']) {
            $err = 'Update aborted: You have uncommitted local file modifications in your repository. Please commit or stash your changes before applying an update.';
            Log::warning('system_update.aborted_dirty', ['error' => $err]);

            return [
                'success' => false,
                'steps' => [],
                'error' => $err,
            ];
        }

        $subprocessEnv = $this->subprocessEnv();
        $prePullCommit = null;
        // What this run has changed besides the checked-out code, so a
        // failure can undo it too (see rollBack()).
        $state = ['composer_ran' => false, 'build_ran' => false, 'new_migrations' => []];

        $targetTag = null;
        if ($gitInfo['is_git']) {
            $targetTag = $this->resolveTargetTag($targetVersion);
            if ($targetTag === null) {
                return [
                    'success' => false,
                    'steps' => [],
                    'error' => 'Update aborted: no release to update to is known. Use "Check again" first, then update to the release shown.',
                ];
            }
        }

        // Enter maintenance mode during the update window to prevent race conditions on live requests
        $maintenanceActive = false;
        if ($gitInfo['is_git']) {
            try {
                Artisan::call('down', [
                    '--retry' => 15,
                    '--refresh' => 15,
                ]);
                $maintenanceActive = true;
                Log::info('system_update.maintenance_enabled');
            } catch (Throwable $e) {
                Log::warning('system_update.maintenance_down_failed', ['error' => $e->getMessage()]);
            }
        }

        try {
            // 2. Fetch the release tag and fast-forward to it (if git repo).
            // A tag that is not ahead of the current commit (a diverged or
            // older checkout) fails here instead of merging or rewinding.
            if ($gitInfo['is_git']) {
                $branch = $gitInfo['branch'] ?: 'main';
                $prePullCommit = $this->getCurrentCommitHash();

                Log::info('system_update.started', [
                    'branch' => $branch,
                    'tag' => $targetTag,
                    'from_commit' => $prePullCommit,
                ]);

                $ref = 'refs/tags/'.$targetTag;
                $fetch = Process::path($basePath)->timeout(120)->env($subprocessEnv)->run(['git', 'fetch', '--no-tags', 'origin', $ref.':'.$ref]);
                $result = $fetch->successful()
                    ? Process::path($basePath)->timeout(120)->env($subprocessEnv)->run(['git', 'merge', '--ff-only', $ref])
                    : $fetch;

                $success = $result->successful();
                $pullOutput = trim($fetch->output().' '.$fetch->errorOutput().($fetch === $result ? '' : ' '.$result->output().' '.$result->errorOutput()));
                $steps[] = [
                    'step' => 'Updating to release '.$targetTag.' (git fetch + fast-forward)',
                    'success' => $success,
                    'output' => $pullOutput,
                ];

                if (! $success) {
                    Log::error('system_update.git_update_failed', ['output' => $pullOutput, 'tag' => $targetTag]);
                    $finalResult = [
                        'success' => false,
                        'steps' => $steps,
                        'error' => "Could not update to {$targetTag}: ".trim($result->errorOutput() ?: $result->output()).' Nothing was changed.',
                    ];
                    $this->persistApplyResult($finalResult, $prePullCommit);

                    return $finalResult;
                }

                Log::info('system_update.git_update_succeeded', ['output' => $pullOutput, 'tag' => $targetTag]);
            }

            $postPullCommit = $this->getCurrentCommitHash();

            // 3. Composer dependencies
            // Only run composer install if composer.json or composer.lock changed in this update.
            $needsComposer = true;
            if ($gitInfo['is_git'] && $prePullCommit && $postPullCommit && $prePullCommit !== $postPullCommit) {
                $diffCheck = Process::path($basePath)->env($subprocessEnv)->run([
                    'git', 'diff', $prePullCommit, $postPullCommit, '--name-only', '--', 'composer.json', 'composer.lock',
                ]);
                if ($diffCheck->successful() && trim($diffCheck->output()) === '') {
                    $needsComposer = false;
                }
            }

            if (! $needsComposer) {
                $steps[] = [
                    'step' => 'Installing updated dependencies (composer install --no-dev)',
                    'success' => true,
                    'output' => 'No dependency changes in this update; skipping composer install.',
                ];
                Log::info('system_update.composer_skipped', ['reason' => 'composer.json and composer.lock unchanged']);
            } else {
                Log::info('system_update.composer_started');
                $state['composer_ran'] = true;
                $composerResult = Process::path($basePath)->timeout(300)->env($subprocessEnv)->run(['composer', 'install', '--no-dev', '--optimize-autoloader']);
                $composerSuccess = $composerResult->successful();
                $composerOutput = trim($composerResult->output().' '.$composerResult->errorOutput());

                if (! $composerSuccess) {
                    Log::error('system_update.composer_failed', ['output' => $composerOutput]);

                    // Roll back working copy so disk isn't stranded on uninstalled dependencies
                    $rollbackNote = $this->rollBack($basePath, $subprocessEnv, $gitInfo['is_git'] ? $prePullCommit : null, $state);

                    $steps[] = [
                        'step' => 'Installing updated dependencies (composer install --no-dev)',
                        'success' => false,
                        'output' => $composerOutput.$rollbackNote,
                    ];

                    $finalResult = [
                        'success' => false,
                        'steps' => $steps,
                        'error' => 'Composer install failed: '.trim($composerResult->errorOutput() ?: $composerResult->output()).$rollbackNote,
                    ];
                    $this->persistApplyResult($finalResult, $prePullCommit, $postPullCommit);

                    return $finalResult;
                }

                $steps[] = [
                    'step' => 'Installing updated dependencies (composer install --no-dev)',
                    'success' => true,
                    'output' => $composerOutput,
                ];
                Log::info('system_update.composer_succeeded');
            }

            // 4. Frontend assets & npm dependencies
            $hasNpm = false;
            try {
                $npmCheck = Process::path($basePath)->env($subprocessEnv)->run(['npm', '--version']);
                $hasNpm = $npmCheck->successful() && trim($npmCheck->output()) !== '';
            } catch (Throwable) {
                $hasNpm = false;
            }

            if ($hasNpm) {
                // Check if package dependencies changed or node_modules is missing
                $needsNpmInstall = ! is_dir($basePath.'/node_modules');
                if (! $needsNpmInstall && $gitInfo['is_git'] && $prePullCommit && $postPullCommit && $prePullCommit !== $postPullCommit) {
                    $pkgDiff = Process::path($basePath)->env($subprocessEnv)->run([
                        'git', 'diff', $prePullCommit, $postPullCommit, '--name-only', '--', 'package.json', 'package-lock.json',
                    ]);
                    if ($pkgDiff->successful() && trim($pkgDiff->output()) !== '') {
                        $needsNpmInstall = true;
                    }
                }

                if ($needsNpmInstall) {
                    Log::info('system_update.npm_install_started');
                    $npmInstallResult = Process::path($basePath)->timeout(300)->env($subprocessEnv)->run(['npm', 'install', '--no-audit', '--no-fund']);
                    $npmInstallSuccess = $npmInstallResult->successful();
                    $npmInstallOutput = trim($npmInstallResult->output().' '.$npmInstallResult->errorOutput());

                    if (! $npmInstallSuccess) {
                        Log::error('system_update.npm_install_failed', ['output' => $npmInstallOutput]);

                        $rollbackNote = $this->rollBack($basePath, $subprocessEnv, $gitInfo['is_git'] ? $prePullCommit : null, $state);

                        $steps[] = [
                            'step' => 'Installing frontend dependencies (npm install)',
                            'success' => false,
                            'output' => $npmInstallOutput.$rollbackNote,
                        ];

                        $finalResult = [
                            'success' => false,
                            'steps' => $steps,
                            'error' => 'Frontend dependency install failed: '.trim($npmInstallResult->errorOutput() ?: $npmInstallResult->output()).$rollbackNote,
                        ];
                        $this->persistApplyResult($finalResult, $prePullCommit, $postPullCommit);

                        return $finalResult;
                    }

                    $steps[] = [
                        'step' => 'Installing frontend dependencies (npm install)',
                        'success' => true,
                        'output' => $npmInstallOutput ?: 'Frontend dependencies updated successfully.',
                    ];
                    Log::info('system_update.npm_install_succeeded');
                }

                // Check if frontend build is needed (manifest missing or frontend source files changed)
                $needsBuild = ! file_exists($basePath.'/public/build/manifest.json');
                if (! $needsBuild && $gitInfo['is_git'] && $prePullCommit && $postPullCommit && $prePullCommit !== $postPullCommit) {
                    $assetDiff = Process::path($basePath)->env($subprocessEnv)->run([
                        'git', 'diff', $prePullCommit, $postPullCommit, '--name-only', '--', 'resources/css', 'resources/js', 'vite.config.js', 'package.json', 'package-lock.json',
                    ]);
                    if ($assetDiff->successful() && trim($assetDiff->output()) !== '') {
                        $needsBuild = true;
                    }
                }

                if ($needsBuild) {
                    Log::info('system_update.npm_build_started');
                    $state['build_ran'] = true;
                    $buildResult = Process::path($basePath)->timeout(300)->env($subprocessEnv)->run(['npm', 'run', 'build']);
                    $buildSuccess = $buildResult->successful();
                    $buildOutput = trim($buildResult->output().' '.$buildResult->errorOutput());

                    if (! $buildSuccess) {
                        Log::error('system_update.npm_build_failed', ['output' => $buildOutput]);

                        $rollbackNote = $this->rollBack($basePath, $subprocessEnv, $gitInfo['is_git'] ? $prePullCommit : null, $state);

                        $steps[] = [
                            'step' => 'Building frontend production assets (npm run build)',
                            'success' => false,
                            'output' => $buildOutput.$rollbackNote,
                        ];

                        $finalResult = [
                            'success' => false,
                            'steps' => $steps,
                            'error' => 'Frontend asset build failed: '.trim($buildResult->errorOutput() ?: $buildResult->output()).$rollbackNote,
                        ];
                        $this->persistApplyResult($finalResult, $prePullCommit, $postPullCommit);

                        return $finalResult;
                    }

                    $steps[] = [
                        'step' => 'Building frontend production assets (npm run build)',
                        'success' => true,
                        'output' => $buildOutput ?: 'Frontend production assets compiled successfully.',
                    ];
                    Log::info('system_update.npm_build_succeeded');
                } else {
                    $steps[] = [
                        'step' => 'Building frontend production assets (npm run build)',
                        'success' => true,
                        'output' => 'No frontend asset changes in this update; compiled assets are up to date.',
                    ];
                    Log::info('system_update.npm_build_skipped', ['reason' => 'assets unchanged']);
                }
            } else {
                // npm not available
                $steps[] = [
                    'step' => 'Building frontend production assets (npm run build)',
                    'success' => true,
                    'output' => 'Notice: Node.js / npm not detected in environment; skipped asset build.',
                ];
                Log::info('system_update.npm_skipped_not_installed');
            }

            // 5. Database migrations
            $migrationsBefore = $this->appliedMigrations();
            try {
                Log::info('system_update.migrate_started');
                $exitCode = Artisan::call('migrate', ['--force' => true]);
                $migrateOutput = trim((string) Artisan::output());
                $migrateSuccess = ($exitCode === 0);

                $steps[] = [
                    'step' => 'Running database migrations (php artisan migrate --force)',
                    'success' => $migrateSuccess,
                    'output' => $migrateOutput ?: ($migrateSuccess ? 'Nothing to migrate.' : 'Migration command failed with non-zero exit code.'),
                ];

                if (! $migrateSuccess) {
                    $state['new_migrations'] = array_values(array_diff($this->appliedMigrations(), $migrationsBefore));
                    Log::error('system_update.migrate_failed', [
                        'exit_code' => $exitCode,
                        'output' => $migrateOutput,
                    ]);

                    $rollbackNote = $this->rollBack($basePath, $subprocessEnv, $gitInfo['is_git'] ? $prePullCommit : null, $state);

                    $finalResult = [
                        'success' => false,
                        'steps' => $steps,
                        'error' => 'Migration failed: '.($migrateOutput ?: 'Artisan migrate returned non-zero exit code.').$rollbackNote,
                    ];
                    $this->persistApplyResult($finalResult, $prePullCommit, $postPullCommit);

                    return $finalResult;
                }

                Log::info('system_update.migrate_succeeded', ['output' => $migrateOutput]);
            } catch (Throwable $e) {
                $state['new_migrations'] = array_values(array_diff($this->appliedMigrations(), $migrationsBefore));
                Log::error('system_update.migrate_exception', ['error' => $e->getMessage()]);

                $rollbackNote = $this->rollBack($basePath, $subprocessEnv, $gitInfo['is_git'] ? $prePullCommit : null, $state);

                $steps[] = [
                    'step' => 'Running database migrations',
                    'success' => false,
                    'output' => $e->getMessage().$rollbackNote,
                ];

                $finalResult = [
                    'success' => false,
                    'steps' => $steps,
                    'error' => 'Migration failed: '.$e->getMessage().$rollbackNote,
                ];
                $this->persistApplyResult($finalResult, $prePullCommit, $postPullCommit);

                return $finalResult;
            }

            // 6. Cache clear & optimization
            try {
                Artisan::call('optimize:clear');
                $optimizeOutput = trim((string) Artisan::output());
                $steps[] = [
                    'step' => 'Rebuilding system caches (php artisan optimize:clear)',
                    'success' => true,
                    'output' => $optimizeOutput ?: 'Caches cleared successfully.',
                ];
                Log::info('system_update.optimize_cleared');
            } catch (Throwable $e) {
                $steps[] = [
                    'step' => 'Rebuilding system caches',
                    'success' => true, // Non-fatal
                    'output' => 'Notice: '.$e->getMessage(),
                ];
                Log::warning('system_update.optimize_clear_failed', ['error' => $e->getMessage()]);
            }

            // 7. Bust update cache so status reflects the update
            Cache::forget(self::CACHE_KEY_RELEASE);
            $this->settings->put(self::SETTING_LAST_CHECKED, now()->toIso8601String());

            $finalResult = [
                'success' => true,
                'steps' => $steps,
            ];
            $this->persistApplyResult($finalResult, $prePullCommit, $postPullCommit);
            Log::info('system_update.completed', ['steps_count' => count($steps)]);

            return $finalResult;
        } finally {
            if ($maintenanceActive) {
                try {
                    Artisan::call('up');
                    Log::info('system_update.maintenance_disabled');
                } catch (Throwable $e) {
                    Log::error('system_update.maintenance_up_failed', ['error' => $e->getMessage()]);
                }
            }
        }
    }

    /**
     * The git tag to update to: the release the operator was shown. Only a
     * plain version-like tag is accepted, since it ends up in a refspec.
     */
    private function resolveTargetTag(?string $targetVersion): ?string
    {
        $cached = Cache::get(self::CACHE_KEY_RELEASE);
        $tag = null;

        if ($targetVersion !== null && $targetVersion !== '') {
            $want = ltrim($targetVersion, 'v');
            // Prefer the exact tag spelling GitHub reported for that version.
            $tag = is_array($cached) && ltrim((string) ($cached['version'] ?? ''), 'v') === $want && ! empty($cached['tag'])
                ? (string) $cached['tag']
                : 'v'.$want;
        } elseif (is_array($cached) && ! empty($cached['has_update'])) {
            $tag = (string) ($cached['tag'] ?? '') ?: 'v'.ltrim((string) ($cached['version'] ?? ''), 'v');
        }

        if ($tag === null || ! preg_match(self::VERSION_PATTERN, $tag)) {
            return null;
        }

        return $tag;
    }

    /**
     * @return list<string>
     */
    private function appliedMigrations(): array
    {
        try {
            return DB::table('migrations')->pluck('migration')->map(fn ($m) => (string) $m)->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Undo what a failed update changed, in the order that keeps code,
     * dependencies and schema consistent with each other, and say exactly
     * what state was left behind:
     *
     *  1. Roll back migrations this run applied (needs the new code's
     *     migration files, so before the code is reset). If that fails the
     *     code is NOT reset either: new code with the new schema is a
     *     working combination, old code with a newer schema may not be.
     *  2. Reset the code to the commit it was on.
     *  3. Reinstall dependencies for that commit if composer had run.
     *  4. Rebuild front-end assets if a build had run.
     *
     * @param  array{composer_ran: bool, build_ran: bool, new_migrations: list<string>}  $state
     * @param  array<string, string>  $env
     */
    private function rollBack(string $basePath, array $env, ?string $toCommit, array $state): string
    {
        if ($toCommit === null) {
            return ' No automatic rollback (not a git checkout); the installation may be partly updated.';
        }

        $note = '';

        if ($state['new_migrations'] !== []) {
            try {
                $rc = Artisan::call('migrate:rollback', ['--step' => count($state['new_migrations']), '--force' => true]);
            } catch (Throwable $e) {
                $rc = 1;
                Log::error('system_update.migrate_rollback_exception', ['error' => $e->getMessage()]);
            }
            if ($rc !== 0) {
                Log::error('system_update.migrate_rollback_failed', ['migrations' => $state['new_migrations']]);

                return ' These migrations were applied and could not be rolled back: '.implode(', ', $state['new_migrations'])
                    .'. The code was left at the new version so it matches the database; fix the failed migration and run the update again.';
            }
            $note .= ' Rolled back migrations: '.implode(', ', $state['new_migrations']).'.';
        }

        $reset = Process::path($basePath)->env($env)->run(['git', 'reset', '--hard', $toCommit]);
        if (! $reset->successful()) {
            Log::error('system_update.rollback_failed', ['error' => $reset->errorOutput()]);

            return $note.' Automatic rollback failed: '.trim($reset->errorOutput()).' The installation may be partly updated.';
        }
        $note .= " Codebase was automatically rolled back to {$toCommit}.";
        Log::warning('system_update.rolled_back', ['to_commit' => $toCommit]);

        if ($state['composer_ran']) {
            $composer = Process::path($basePath)->timeout(300)->env($env)->run(['composer', 'install', '--no-dev', '--optimize-autoloader']);
            $note .= $composer->successful()
                ? ' Dependencies reinstalled for that version.'
                : ' Dependencies could NOT be reinstalled for that version (vendor/ may not match the code): run `composer install --no-dev` by hand.';
        }

        if ($state['build_ran']) {
            $build = Process::path($basePath)->timeout(300)->env($env)->run(['npm', 'run', 'build']);
            $note .= $build->successful()
                ? ' Front-end assets rebuilt for that version.'
                : ' Front-end assets could NOT be rebuilt for that version: run `npm run build` by hand.';
        }

        try {
            Artisan::call('optimize:clear');
        } catch (Throwable) {
        }

        return $note;
    }

    /**
     * Current commit hash on disk.
     */
    public function getCurrentCommitHash(): ?string
    {
        $basePath = base_path();
        // file_exists, not is_dir: in a git worktree `.git` is a file.
        if (! file_exists($basePath.'/.git')) {
            return null;
        }

        try {
            $commit = trim(Process::path($basePath)->run(['git', 'rev-parse', 'HEAD'])->output());

            return $commit !== '' ? $commit : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Retrieve the persistent record of the last update attempt.
     *
     * @return ?array{success: bool, steps: list<array{step: string, success: bool, output: string}>, error?: string, applied_at: string, version: string, from_commit?: ?string, to_commit?: ?string}
     */
    public function getLastApplyResult(): ?array
    {
        $raw = $this->settings->get(self::SETTING_LAST_APPLY_RESULT);

        return is_array($raw) ? $raw : null;
    }

    private function persistApplyResult(array $result, ?string $fromCommit = null, ?string $toCommit = null): void
    {
        try {
            $payload = array_merge($result, [
                'applied_at' => now()->toIso8601String(),
                'version' => $this->getCurrentVersion(),
                'from_commit' => $fromCommit,
                'to_commit' => $toCommit,
            ]);
            $this->settings->put(self::SETTING_LAST_APPLY_RESULT, $payload);
        } catch (Throwable $e) {
            Log::warning('system_update.persist_result_failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * HOME/COMPOSER_HOME and augmented PATH to explicitly merge into
     * subprocesses. Ensures that composer and git can write their caches
     * and are resolved across all runtime environments (CLI, Herd, Homebrew,
     * Valet, launchd).
     *
     * @return array<string, string>
     */
    public function subprocessEnv(): array
    {
        $home = getenv('HOME') ?: null;
        $composerHome = getenv('COMPOSER_HOME') ?: null;

        $fallbackHome = storage_path('app/subprocess-home');
        if (! is_dir($fallbackHome)) {
            @mkdir($fallbackHome, 0755, recursive: true);
        }

        $effectiveHome = $home ?: $fallbackHome;
        $effectiveComposerHome = $composerHome ?: $fallbackHome.'/composer';

        $currentPath = (string) (getenv('PATH') ?: '/usr/bin:/bin:/usr/sbin:/sbin');
        $extraPaths = [
            '/opt/homebrew/bin',
            '/opt/homebrew/sbin',
            '/usr/local/bin',
            '/usr/local/sbin',
            $effectiveHome.'/.config/herd/bin',
            $effectiveHome.'/Library/Application Support/Herd/bin',
            $effectiveHome.'/.composer/vendor/bin',
            $effectiveHome.'/.nvm/current/bin',
            $effectiveHome.'/.volta/bin',
            $effectiveHome.'/.asdf/shims',
            $effectiveHome.'/.bun/bin',
        ];

        $pathSegments = explode(':', $currentPath);
        foreach ($extraPaths as $extraPath) {
            if (! in_array($extraPath, $pathSegments, true)) {
                array_unshift($pathSegments, $extraPath);
            }
        }

        return [
            'HOME' => $effectiveHome,
            'COMPOSER_HOME' => $effectiveComposerHome,
            'PATH' => implode(':', $pathSegments),
        ];
    }
}
