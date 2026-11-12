<?php

namespace App\Services\HostingProvider;

use App\Models\Site;
use Modules\Core\Contracts\BackupRelayAdapter;
use Modules\Core\Contracts\CompanionInstaller;
use Modules\Core\Contracts\HostingProvider;
use Modules\Core\Contracts\SiteCommandRunner;

/**
 * Stands in for a hosting provider whose module is disabled (or was removed)
 * while sites recorded under it still exist. It supports nothing and offers
 * no runner or installer, so every capability-gated caller simply skips the
 * site instead of an exception aborting a whole fleet-wide command or page.
 */
class UnavailableHostingProvider implements HostingProvider
{
    public function __construct(private readonly string $hostingProvider) {}

    public function id(): string
    {
        return $this->hostingProvider;
    }

    public function label(): string
    {
        return ucfirst($this->hostingProvider).' (module disabled)';
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function supports(string $capability): bool
    {
        return false;
    }

    public function commandRunner(): ?SiteCommandRunner
    {
        return null;
    }

    public function companionInstaller(): ?CompanionInstaller
    {
        return null;
    }

    public function backupRelayAdapter(): ?BackupRelayAdapter
    {
        return null;
    }

    public function panelUrl(Site $site): ?string
    {
        return null;
    }
}
