<?php

namespace Modules\AiRemedy\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Modules\AiRemedy\Models\AiRemedyRun;

class ExpireUnreviewedRuns extends Command
{
    protected $signature = 'clockwork:ai-remedy-expire-unreviewed';

    protected $description = 'Auto-mark unreviewed Copilot and held Auto-Heal incidents older than 24 hours as expired, and fail runs stuck executing';

    public function handle(): int
    {
        $cutoff = Carbon::now()->subHours(24);

        $expiredCount = AiRemedyRun::query()
            ->whereIn('actor', AiRemedyRun::REVIEWABLE_ACTORS)
            ->whereIn('status', [AiRemedyRun::STATUS_ANALYZED, AiRemedyRun::STATUS_PENDING])
            ->where('started_at', '<=', $cutoff)
            ->update([
                'status' => AiRemedyRun::STATUS_EXPIRED,
            ]);

        $this->info("Expired {$expiredCount} unreviewed run(s).");

        // A run is claimed as `executing` before its commands run and only
        // leaves that state when the executor finishes. If the worker dies in
        // between, nothing else moves it on, and the log can't delete it.
        $stuck = AiRemedyRun::query()
            ->where('status', AiRemedyRun::STATUS_EXECUTING)
            ->where('updated_at', '<=', Carbon::now()->subMinutes(AiRemedyRun::STALE_EXECUTING_MINUTES))
            ->get(['id', 'server_id']);

        foreach ($stuck as $run) {
            $updated = AiRemedyRun::query()
                ->whereKey($run->id)
                ->where('status', AiRemedyRun::STATUS_EXECUTING)
                ->update([
                    'status' => AiRemedyRun::STATUS_FAILED,
                    'completed_at' => Carbon::now(),
                    'error_message' => 'Execution never finished (the worker stopped or timed out). Some commands may have run: check the server before running a new fix.',
                ]);

            if ($updated > 0) {
                Log::warning('ai_remedy.stuck_execution_reaped', ['run_id' => $run->id, 'server_id' => $run->server_id]);
            }
        }

        $this->info("Marked {$stuck->count()} stuck executing run(s) as failed.");

        return self::SUCCESS;
    }
}
