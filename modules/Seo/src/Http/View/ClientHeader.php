<?php

namespace Modules\Seo\Http\View;

use App\Models\Site;
use Illuminate\View\View;
use Modules\Seo\Clients\ClientList;
use Modules\Seo\DataForSeo\DataForSeoClient;
use Modules\Seo\Models\GoogleConnection;
use Modules\Seo\Models\SiteProfile;

/**
 * Gives every client page's header and tabs (seo::sites._tabs) the same
 * facts, so no page's controller has to: the client's status and why, its
 * organisation name, when it last synced, and whether the paid data source
 * is set up. Reads stored rows only.
 */
class ClientHeader
{
    public function __construct(
        private readonly ClientList $clients,
        private readonly DataForSeoClient $dataForSeo,
    ) {}

    public function compose(View $view): void
    {
        $site = $view->getData()['site'] ?? null;
        if (! $site instanceof Site) {
            return;
        }

        $profile = SiteProfile::query()->with('site.client')->where('site_id', $site->id)->first();
        $connection = GoogleConnection::current();

        $view->with('clientHeader', [
            'profile' => $profile,
            'status' => $profile !== null ? $this->clients->status($profile, $this->clients->googleState($connection)) : null,
            'client_name' => $profile !== null ? $this->clients->clientName($profile) : null,
            'last_sync' => $profile !== null
                ? collect([$profile->last_gsc_synced_at, $profile->last_ga4_synced_at])->filter()->max()
                : null,
            'can_sync' => $profile !== null && $profile->is_enabled && ($profile->hasGsc() || $profile->hasGa4())
                && $connection !== null && ! $connection->isRevoked(),
            'blocking' => (bool) $site->seo_monitoring_enabled && ! $site->seo_indexable,
            'dataforseo' => $this->dataForSeo->isConfigured(),
        ]);
    }
}
