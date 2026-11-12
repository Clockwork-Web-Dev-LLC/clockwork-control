<?php

namespace App\Console\Commands;

use App\Models\ServerMetric;
use Illuminate\Console\Command;

class PruneServerMetrics extends Command
{
    protected $signature = 'clockwork:prune-server-metrics {--days=90 : Retention window in days}';

    protected $description = 'Delete server_metrics rows older than the retention window (default 90 days).';

    public function handle(): int
    {
        // Clamped like PruneScheduledJobRuns: --days=0 or a non-numeric value
        // (which (int) turns into 0) would otherwise set the cutoff to now and
        // delete every row.
        $raw = (string) $this->option('days');
        if (! ctype_digit($raw) || (int) $raw < 1) {
            $this->error("--days must be a whole number of at least 1 (got '{$raw}'). Nothing deleted.");

            return self::FAILURE;
        }
        $days = (int) $raw;
        $cutoff = now()->subDays($days);

        $deleted = ServerMetric::where('recorded_at', '<', $cutoff)->delete();

        $this->info("Pruned {$deleted} row(s) older than {$days} days (before {$cutoff->toDateTimeString()}).");

        return self::SUCCESS;
    }
}
