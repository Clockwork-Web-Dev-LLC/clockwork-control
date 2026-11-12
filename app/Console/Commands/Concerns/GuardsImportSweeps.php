<?php

namespace App\Console\Commands\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Protects the "null every tracking id the provider no longer lists" sweep
 * that the hosting imports run after each listing.
 *
 * The sweep treats absence from the listing as deletion. A provider answering
 * HTTP 200 with an empty or truncated listing (missing `data`, pagination
 * that stops early) would otherwise detach every site, or the tail of the
 * fleet, in one run. So the sweep is skipped when the listing is empty, and
 * when it would detach more than a configured share of the tracked rows.
 * Large legitimate removals are then left for an operator to confirm.
 */
trait GuardsImportSweeps
{
    /**
     * Null $column on every row of $query whose value is not in $liveIds,
     * unless that looks like a broken listing. Returns the number of rows
     * nulled (0 when the sweep was refused).
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query  rows that currently carry the tracking id
     * @param  list<string>  $liveIds
     */
    protected function guardedSweep(Builder $query, string $column, array $liveIds, string $label): int
    {
        if ($liveIds === []) {
            $this->warn("  Not detaching any {$label}: the provider listed none, which is treated as a broken response.");

            return 0;
        }

        $tracked = (clone $query)->count();
        $stale = (clone $query)->whereNotIn($column, $liveIds);
        $toNull = (clone $stale)->count();

        if ($toNull === 0) {
            return 0;
        }

        $maxFraction = (float) config('clockwork.imports.sweep_max_fraction', 0.25);
        $minRows = (int) config('clockwork.imports.sweep_min_rows', 3);

        if ($toNull > $minRows && $toNull > $tracked * $maxFraction) {
            $this->error(sprintf(
                '  Not detaching %d of %d %s: more than %d%% are missing from the listing, which looks like a truncated response. '
                .'If they really were removed, raise clockwork.imports.sweep_max_fraction for one run.',
                $toNull,
                $tracked,
                $label,
                (int) round($maxFraction * 100),
            ));

            return 0;
        }

        return $stale->update([$column => null, 'updated_at' => now()]);
    }
}
