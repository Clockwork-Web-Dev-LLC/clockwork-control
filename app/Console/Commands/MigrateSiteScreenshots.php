<?php

namespace App\Console\Commands;

use App\Services\Screenshots\SiteScreenshotService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * One-off: move every site screenshot still on the public disk to the
 * private disk and delete the public copy.
 *
 * Screenshots used to be stored on the public disk, where anyone could
 * fetch /storage/screenshots/{id}.jpg and so enumerate the fleet's client
 * sites. New captures go to the private disk, and an old one is moved the
 * first time someone views it, but a screenshot nobody opens stays public.
 * This moves them all at once. Files are matched by the screenshot
 * directory, not by site rows, so screenshots of deleted or archived sites
 * are moved too. Dry-run unless --apply is given.
 */
class MigrateSiteScreenshots extends Command
{
    protected $signature = 'clockwork:migrate-site-screenshots
        {--apply : Move the files; without it the command only lists them}';

    protected $description = 'Move site screenshots left on the public disk to the private disk and delete the public copies.';

    public function handle(SiteScreenshotService $screenshots): int
    {
        $apply = (bool) $this->option('apply');
        $files = Storage::disk('public')->allFiles(SiteScreenshotService::DIRECTORY);

        if ($files === []) {
            $this->info('No screenshots left on the public disk.');

            return self::SUCCESS;
        }

        $moved = 0;
        $failed = 0;

        foreach ($files as $path) {
            if (! $apply) {
                $this->line("  would move {$path}");

                continue;
            }

            if ($screenshots->moveToPrivate($path)) {
                $moved++;
                $this->line("  moved {$path}");
            } else {
                $failed++;
                $this->error("  failed {$path}");
            }
        }

        if (! $apply) {
            $this->info(count($files).' screenshot(s) on the public disk. Run again with --apply to move them.');

            return self::SUCCESS;
        }

        $this->info("Moved {$moved}, failed {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
