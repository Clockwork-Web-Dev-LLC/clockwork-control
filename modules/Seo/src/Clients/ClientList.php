<?php

namespace Modules\Seo\Clients;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Seo\Models\GoogleConnection;
use Modules\Seo\Models\SiteProfile;
use Modules\Seo\Support\GscDates;

/**
 * The rows of SEO → Clients: for each client, what state it is in, why, what
 * is still missing from its setup, and last month's clicks. Reads stored rows
 * only; it never calls Google.
 */
class ClientList
{
    public const GOOGLE_OK = 'ok';

    public const GOOGLE_MISSING = 'missing';

    public const GOOGLE_REVOKED = 'revoked';

    /** How much of a sync error fits under the status pill. The tooltip has all of it. */
    public const REASON_LENGTH = 80;

    /** Whether the one agency Google connection can sync at all. */
    public function googleState(?GoogleConnection $connection): string
    {
        return match (true) {
            $connection === null => self::GOOGLE_MISSING,
            $connection->isRevoked() => self::GOOGLE_REVOKED,
            default => self::GOOGLE_OK,
        };
    }

    /** The last complete month, the one the Clicks column shows. */
    public function month(): CarbonImmutable
    {
        return GscDates::today()->startOfMonth()->subMonthNoOverflow();
    }

    /**
     * Needs attention first (sync error, blocking search, not set up), then
     * most clicks first.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(?GoogleConnection $connection): Collection
    {
        $profiles = SiteProfile::query()
            ->with('site.client')
            ->get()
            ->filter(fn (SiteProfile $p) => $p->site !== null)
            ->values();

        $month = $this->month();
        $siteIds = $profiles->pluck('site_id')->all();
        $clicks = $this->clicks($siteIds, $month);
        $previous = $this->clicks($siteIds, $month->subMonthNoOverflow());
        $google = $this->googleState($connection);

        /** @var Collection<int, array<string, mixed>> $rows */
        $rows = $profiles
            ->map(function (SiteProfile $p) use ($clicks, $previous, $google): array {
                // A month with no stored rows is unknown, never zero.
                $now = isset($clicks[$p->site_id]) ? (int) $clicks[$p->site_id] : null;
                $before = isset($previous[$p->site_id]) ? (int) $previous[$p->site_id] : null;
                $status = $this->status($p, $google);
                $blocking = (bool) $p->site->seo_monitoring_enabled && ! $p->site->seo_indexable;

                return [
                    'profile' => $p,
                    'site' => $p->site,
                    'client_name' => $this->clientName($p),
                    'status' => $status,
                    'blocking' => $blocking,
                    'setup' => $this->setup($p),
                    'clicks' => $now,
                    'change' => $now !== null && $before !== null && $before > 0
                        ? round(($now - $before) / $before * 100, 1)
                        : null,
                    'last_sync' => collect([$p->last_gsc_synced_at, $p->last_ga4_synced_at])->filter()->max(),
                    'needs_attention' => $blocking || in_array($status['state'], ['sync_error', 'not_set_up'], true),
                ];
            })
            ->sort(fn (array $a, array $b) => [! $a['needs_attention'], -($a['clicks'] ?? -1), $a['site']->domain]
                <=> [! $b['needs_attention'], -($b['clicks'] ?? -1), $b['site']->domain])
            ->values();

        return $rows;
    }

    /**
     * The pill, and the line under it that says why.
     *
     * @return array{state: string, label: string, pill: string, reason: ?string, detail: ?string}
     */
    public function status(SiteProfile $profile, string $google = self::GOOGLE_OK): array
    {
        $state = $profile->state();

        if ($state === 'not_set_up') {
            return [
                'state' => $state,
                'label' => 'Not set up',
                'pill' => 'status-unknown',
                'reason' => 'No Search Console property · No GA4 ID',
                'detail' => 'Choose a Search Console property or enter a GA4 ID on the Profile tab. Nothing syncs until one is set.',
            ];
        }

        // One broken connection is one problem, said once in the banner: a
        // row that can't sync because of it is waiting, not failing.
        if ($google !== self::GOOGLE_OK) {
            return [
                'state' => 'waiting_for_google',
                'label' => 'Waiting for Google connection',
                'pill' => 'status-unknown',
                'reason' => null,
                'detail' => $google === self::GOOGLE_REVOKED
                    ? 'The Google connection was revoked. This client syncs again once it is reconnected.'
                    : 'Google isn\'t connected. This client syncs once it is.',
            ];
        }

        if ($state === 'sync_error') {
            $error = trim((string) preg_replace('/\s+/', ' ', (string) $profile->last_sync_error));

            return [
                'state' => $state,
                'label' => 'Sync error',
                'pill' => 'status-red',
                'reason' => Str::limit($error, self::REASON_LENGTH),
                'detail' => $error,
            ];
        }

        if ($state === 'syncing') {
            return [
                'state' => $state,
                'label' => 'First sync pending',
                'pill' => 'status-yellow',
                'reason' => null,
                'detail' => 'The first sync pulls 16 months and runs in the background. Give it a few minutes.',
            ];
        }

        // Half set up still syncs; say what the other half would add.
        $missing = match (true) {
            ! $profile->hasGsc() => 'No Search Console property',
            ! $profile->hasGa4() => 'No GA4 ID',
            default => null,
        };

        return ['state' => 'ok', 'label' => 'OK', 'pill' => 'status-green', 'reason' => $missing, 'detail' => null];
    }

    /**
     * The four things a client needs for full reports.
     *
     * @return list<array{key: string, label: string, icon: string, done: bool, hint: string}>
     */
    public function setup(SiteProfile $profile): array
    {
        $item = fn (string $key, string $label, string $icon, bool $done, string $missing): array => [
            'key' => $key,
            'label' => $label,
            'icon' => $icon,
            'done' => $done,
            'hint' => $done ? $label.' set' : $missing,
        ];

        return [
            $item('gsc', 'Search Console property', 'fa-magnifying-glass', $profile->hasGsc(), 'No Search Console property'),
            $item('ga4', 'GA4 ID', 'fa-chart-simple', $profile->hasGa4(), 'No GA4 ID'),
            $item('brand', 'Brand terms', 'fa-tag', filled($profile->brand_terms), 'No brand terms, so no non-branded figures'),
            $item('competitors', 'Competitors', 'fa-users-viewfinder', ! empty($profile->competitors), 'No competitors named'),
        ];
    }

    /**
     * The organisation's name. A linked client record's `name` is often a
     * contact person, which doesn't belong on a list of sites, so without an
     * organisation name the row shows the domain only.
     */
    public function clientName(SiteProfile $profile): ?string
    {
        $company = trim((string) ($profile->site->client->company_name ?? ''));

        return $company !== '' ? $company : null;
    }

    /**
     * Google Search clicks for one month, per site, from stored daily rows.
     *
     * @param  list<int>  $siteIds
     * @return Collection<int, mixed>
     */
    private function clicks(array $siteIds, CarbonImmutable $month): Collection
    {
        return DB::table('seo_gsc_daily')
            ->whereIn('site_id', $siteIds)
            ->where('segment', 'all')
            ->whereBetween('date', [$month->toDateString(), $month->endOfMonth()->toDateString()])
            ->groupBy('site_id')
            ->selectRaw('site_id, SUM(clicks) AS clicks')
            ->pluck('clicks', 'site_id');
    }
}
