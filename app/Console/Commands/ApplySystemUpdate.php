<?php

namespace App\Console\Commands;

use App\Services\Updates\SystemUpdateService;
use Illuminate\Console\Command;

class ApplySystemUpdate extends Command
{
    protected $signature = 'clockwork:self-update
        {--force : Bypass confirmation prompt}
        {--target= : Version to install, e.g. 1.13.0 (default: the release found by the last update check)}';

    protected $description = 'Operator-triggered command to apply the latest updates to Clockwork Control Core.';

    public function handle(SystemUpdateService $updateService): int
    {
        $this->info('Clockwork Control Self-Update');
        $this->line('Checking preflight requirements...');

        $gitInfo = $updateService->getGitInfo();
        if ($gitInfo['is_git'] && ! $gitInfo['is_clean']) {
            $this->error('Aborted: Working copy has uncommitted changes. Please commit or stash your changes before updating.');

            return self::FAILURE;
        }

        // Name the release up front and install exactly that one, the same
        // way the Updates page does, rather than whatever is newest when
        // the update starts.
        $target = trim((string) $this->option('target'));
        if ($target === '') {
            $info = $updateService->checkForUpdates(force: false);
            $target = ! empty($info['has_update']) ? (string) ($info['latest_version'] ?? '') : '';
        }
        if ($target === '' && $gitInfo['is_git']) {
            $this->error('No release to update to is known. Run clockwork:check-updates --force, or pass --target=<version>.');

            return self::FAILURE;
        }
        if ($target !== '' && ! preg_match(SystemUpdateService::VERSION_PATTERN, $target)) {
            $this->error("Not a release version: {$target}");

            return self::FAILURE;
        }

        $what = $target !== '' ? 'to v'.ltrim($target, 'v') : '';
        if (! $this->option('force')) {
            if (! $this->confirm(trim("Are you sure you want to update Clockwork Control {$what}").'? This will install that release, run database migrations, and optimize caches.', true)) {
                $this->line('Update cancelled by operator.');

                return self::SUCCESS;
            }
        }

        $this->newLine();
        $this->info('Starting update sequence...');

        $result = $updateService->applyUpdate($target !== '' ? $target : null);

        foreach ($result['steps'] ?? [] as $step) {
            $status = $step['success'] ? '<fg=green>✓</>' : '<fg=red>✗</>';
            $this->line("  {$status} {$step['step']}");
            if (! empty($step['output']) && ($this->output->isVerbose() || ! $step['success'])) {
                $this->line("    <fg=gray>{$step['output']}</>");
            }
        }

        $this->newLine();

        if ($result['success']) {
            $this->info('✓ Clockwork Control updated successfully!');

            return self::SUCCESS;
        }

        $this->error('Update failed: '.($result['error'] ?? 'Unknown error occurred.'));

        return self::FAILURE;
    }
}
