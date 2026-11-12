<?php

namespace Modules\Core;

use Throwable;

/**
 * Resolves whether a module is enabled at runtime.
 *
 * Reads the installed_modules table and memoizes the map for a short time
 * (STATE_TTL_SECONDS), so a long-running process — a queue worker, the
 * scheduler — notices a module being switched on or off without a restart.
 * If the table does not exist (pre-migration / fresh install) or a module
 * row is absent, it fails open (returns true) so existing installations and
 * test runs are unaffected. A failed read is NOT memoized: a process that
 * starts while the database is briefly unreachable would otherwise treat
 * every disabled module as enabled for its whole lifetime.
 */
class ModuleStateResolver
{
    /** How long a successfully read state map is reused before re-reading. */
    public const STATE_TTL_SECONDS = 60;

    /** @var array<string, bool>|null */
    protected ?array $state = null;

    protected ?float $loadedAt = null;

    public function isEnabled(string $moduleId): bool
    {
        if ($this->state === null
            || $this->loadedAt === null
            || microtime(true) - $this->loadedAt > self::STATE_TTL_SECONDS) {
            $loaded = $this->loadState();
            if ($loaded === null) {
                // Fail open for this call only; try again next time.
                return $this->state[$moduleId] ?? true;
            }
            $this->state = $loaded;
            $this->loadedAt = microtime(true);
        }

        return $this->state[$moduleId] ?? true;
    }

    /**
     * Clear the memoized state cache (useful in tests or after updating modules).
     */
    public function flush(): void
    {
        $this->state = null;
        $this->loadedAt = null;
    }

    /**
     * @return array<string, bool>|null
     */
    protected function loadState(): ?array
    {
        if (! app()->bound('db')) {
            return null;
        }

        try {
            return app('db')->table('installed_modules')
                ->pluck('enabled', 'module_id')
                ->mapWithKeys(fn ($enabled, $id) => [(string) $id => (bool) $enabled])
                ->all();
        } catch (Throwable) {
            return null;
        }
    }
}
