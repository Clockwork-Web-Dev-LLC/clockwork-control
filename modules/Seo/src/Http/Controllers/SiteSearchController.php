<?php

namespace Modules\Seo\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Modules\Seo\Models\SiteProfile;
use Modules\Seo\Services\ClientOverview;
use Modules\Seo\Services\SearchNumbers;

/**
 * /seo/sites/{site}: a client's Overview. Tiles, the daily chart and the top
 * movers sit on top of the plain read-only table of the same SearchNumbers
 * arrays Claude's tools return, which stays for report copy-paste and keeps
 * the numbers readable from the LAN if the public endpoint slips. Stored
 * data only: opening the page calls nothing.
 */
class SiteSearchController extends Controller
{
    public function show(Request $request, Site $site, SearchNumbers $numbers, ClientOverview $overview): View|RedirectResponse
    {
        $profile = SiteProfile::query()->with('site')->where('site_id', $site->id)->first();
        if ($profile === null) {
            return redirect()->route('seo.sites.profile', $site)->with('warning', 'Set up this site\'s SEO profile first.');
        }

        $available = $numbers->availableMonths($profile);
        $requested = (string) $request->query('month', '');
        $month = preg_match('/^\d{4}-\d{2}$/', $requested) === 1
            ? CarbonImmutable::createFromFormat('Y-m-d', $requested.'-01')
            : CarbonImmutable::now()->subMonthNoOverflow()->startOfMonth();

        $month = $month ?: CarbonImmutable::now()->subMonthNoOverflow()->startOfMonth();
        $monthNumbers = $numbers->month($profile, $month);

        return view('seo::sites.show', [
            'site' => $site,
            'profile' => $profile,
            'numbers' => $monthNumbers,
            'months' => $available,
            'tiles' => $overview->tiles($monthNumbers),
            'daily' => $overview->daily($profile),
            'movers' => $overview->movers($site->id, $month),
        ]);
    }
}
