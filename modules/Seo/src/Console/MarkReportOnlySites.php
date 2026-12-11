<?php

namespace Modules\Seo\Console;

use Illuminate\Console\Command;
use Modules\Seo\Models\SiteProfile;
use Modules\Seo\Services\SiteProfileService;

/**
 * One-off clean-up: takes sites that were added as SEO clients only to get
 * Google data into their client report back off the SEO client list. Only
 * the flag changes. Each profile, its properties, its stored history and
 * its nightly sync stay, so the reports keep their Google data.
 */
class MarkReportOnlySites extends Command
{
    protected $signature = 'clockwork:seo-mark-report-only
        {sites* : Control site IDs to take off the SEO client list}
        {--dry-run : Show what would change without saving}';

    protected $description = 'Take sites off the SEO client list while keeping their Google data syncing for client reports';

    public function handle(SiteProfileService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $changed = $unchanged = $missing = 0;

        foreach (array_unique((array) $this->argument('sites')) as $input) {
            $input = trim((string) $input);
            if (! ctype_digit($input)) {
                $this->error("{$input}: not a site ID. Pass the numeric IDs from Control.");
                $missing++;

                continue;
            }

            $profile = SiteProfile::query()->with('site')->where('site_id', (int) $input)->first();
            if ($profile === null) {
                $this->error("{$input}: no SEO profile for this site ID.");
                $missing++;

                continue;
            }

            $label = $input.' ('.($profile->site->domain ?? 'site removed').')';

            if (! $profile->is_seo_client) {
                $this->line("{$label}: already not an SEO client.");
                $unchanged++;

                continue;
            }

            if (! $dryRun) {
                $service->setSeoClient($profile, false);
            }
            $this->info("{$label}: ".($dryRun ? 'would be taken' : 'taken').' off the SEO client list.');
            $changed++;
        }

        $this->line(sprintf(
            '%s%d changed, %d already done, %d not found. Profiles, history and the nightly Google sync were left as they are.',
            $dryRun ? 'Dry run: ' : '', $changed, $unchanged, $missing,
        ));

        return $missing === 0 ? self::SUCCESS : self::FAILURE;
    }
}
