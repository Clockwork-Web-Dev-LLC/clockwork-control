<?php

namespace App\Services\HostingProvider;

use App\Models\Site;
use Illuminate\Support\Facades\Log;
use Modules\Core\Contracts\HostingProvider;
use Modules\Core\ModuleRegistry;

/**
 * Resolves Site::hosting_provider to its HostingProvider adapter.
 *
 * Every registered provider (SpinupWp, Pressable, WPEngine, Kinsta,
 * Cloudways, GridPane) is module-sourced via ModuleRegistry, which only
 * collects a module's contribution when that module is actually enabled
 * (ModuleServiceProvider::register() gates on enabled() before registering
 * anything). all() is therefore already "enabled hosting providers only" —
 * callers that need to show operators only the providers they've actually
 * turned on (e.g. SitesController's provider tabs/filter) can use it
 * directly rather than re-deriving enablement themselves.
 *
 * A value with no registered provider (a disabled module whose sites are
 * still in the DB) resolves to UnavailableHostingProvider, which supports
 * no capability — callers skip the site rather than misroute or crash.
 * ModuleDirectoryController::toggle() refuses to disable a hosting module
 * while it still has active sites, so this is the fallback, not the norm.
 */
class HostingProviderRegistry
{
    /** @var array<string, true> providers already logged as unavailable */
    private array $warned = [];

    public function __construct(private readonly ModuleRegistry $modules) {}

    public function resolve(string $hostingProvider): HostingProvider
    {
        if ($hostingProvider === Site::HOSTING_PROVIDER_CUSTOM) {
            return app(CustomHostingProvider::class);
        }

        foreach ($this->modules->hostingProviders() as $provider) {
            if ($provider->id() === $hostingProvider) {
                return $provider;
            }
        }

        // A disabled (or removed) hosting module whose sites are still in the
        // database. Throwing here used to abort whole fleet-wide commands and
        // pages at the first such site; an inert stand-in lets every
        // capability-gated caller skip it instead.
        if (! isset($this->warned[$hostingProvider])) {
            $this->warned[$hostingProvider] = true;
            Log::warning('hosting_provider.unavailable', ['hosting_provider' => $hostingProvider]);
        }

        return new UnavailableHostingProvider($hostingProvider);
    }

    /**
     * @return list<HostingProvider>
     */
    public function all(): array
    {
        $providers = $this->modules->hostingProviders();
        $providers[] = app(CustomHostingProvider::class);

        return $providers;
    }
}
