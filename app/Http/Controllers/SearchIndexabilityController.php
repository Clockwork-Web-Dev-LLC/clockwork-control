<?php

namespace App\Http\Controllers;

use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

/**
 * Monitoring → Search indexability: every monitored site and whether search
 * engines may index it. A fleet health check, next to uptime. It reads the
 * `seo_*` columns the indexability watchdog writes and fetches nothing.
 *
 * It used to be the SEO module's landing page; the SEO section is now about
 * SEO clients only.
 */
class SearchIndexabilityController extends Controller
{
    public function __invoke(): View
    {
        // hostMonitored() leaves out staging-tagged servers, which the
        // watchdog never probes, so every row here is a production site.
        $sites = Site::query()
            ->where('is_inactive', false)
            ->hostMonitored()
            ->with('server')
            ->orderBy('domain')
            ->get()
            ->sortBy(fn (Site $s) => $this->attentionRank($s))
            ->values();

        $monitored = $sites->where('seo_monitoring_enabled', true);

        return view('monitoring.indexability', [
            'sites' => $sites,
            'totals' => [
                'sites' => $sites->count(),
                'indexable' => $monitored->where('seo_indexable', true)->whereNotNull('seo_checked_at')->count(),
                'blocking' => $monitored->where('seo_indexable', false)->count(),
                'unchecked' => $monitored->whereNull('seo_checked_at')->count(),
                'disabled' => $sites->count() - $monitored->count(),
            ],
            'seoClientSiteIds' => $this->seoClientSiteIds($sites->pluck('id')->all()),
        ]);
    }

    private function attentionRank(Site $site): int
    {
        return match (true) {
            ! $site->seo_monitoring_enabled => 3,
            ! $site->seo_indexable => 0,
            $site->seo_checked_at === null => 1,
            default => 2,
        };
    }

    /**
     * Sites that are SEO clients, so their row can link to the client's SEO
     * pages. Empty when the SEO module is off: core never needs it.
     *
     * @param  list<int>  $siteIds
     * @return array<int, bool>
     */
    private function seoClientSiteIds(array $siteIds): array
    {
        if ($siteIds === [] || ! Route::has('seo.sites.show') || ! Schema::hasTable('seo_site_profiles')) {
            return [];
        }

        return DB::table('seo_site_profiles')
            ->whereIn('site_id', $siteIds)
            ->pluck('site_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();
    }
}
