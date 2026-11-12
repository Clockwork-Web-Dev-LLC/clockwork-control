<?php

namespace Modules\ClientReports;

use Illuminate\Console\Scheduling\Schedule;
use Modules\ClientReports\Console\Commands\ImportReportRecipients;
use Modules\ClientReports\Console\Commands\RecompileHeldClientReports;
use Modules\ClientReports\Console\Commands\SendScheduledClientReports;
use Modules\Core\ModuleManifest;
use Modules\Core\ModuleServiceProvider;
use Modules\Core\NavItem;

class ClientReportsServiceProvider extends ModuleServiceProvider
{
    /** How long a daily report run's overlap lock lasts if the run dies without releasing it. */
    public const RUN_LOCK_MINUTES = 180;

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'client-reports');

        if ($this->enabled()) {
            $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        }

        $this->commands([
            SendScheduledClientReports::class,
            ImportReportRecipients::class,
            RecompileHeldClientReports::class,
        ]);
    }

    public function scheduledTasks(Schedule $schedule): void
    {
        if (! $this->enabled()) {
            return;
        }

        // The overlap lock expires well before the next day's run. With the
        // default 24-hour expiry, a run killed mid-way (deploy, OOM) left its
        // lock behind and the next morning's retry was skipped as "still
        // running", so a missed 1st stayed missed. A run takes minutes.
        $schedule->command('clockwork:send-client-reports')
            ->dailyAt('06:00')
            ->withoutOverlapping(self::RUN_LOCK_MINUTES)
            ->onOneServer();
    }

    public function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            id: 'client_reports',
            name: 'Client Reports',
            description: 'Automated executive client reporting aggregating updates, uptime, security, backups, performance, and forms into white-labeled reports.',
            status: ModuleManifest::STATUS_VERIFIED,
            statusNote: 'Verified and active for client monthly/weekly maintenance reporting.',
        );
    }

    public function navItems(): array
    {
        if (! $this->enabled()) {
            return [];
        }

        return [
            new NavItem(
                label: 'Client reports',
                icon: 'fa-solid fa-file-lines',
                route: 'client-reports.index',
            ),
        ];
    }
}
