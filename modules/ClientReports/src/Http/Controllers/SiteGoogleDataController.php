<?php

namespace Modules\ClientReports\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Site;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Modules\ClientReports\Models\ClientReportSchedule;
use Modules\Core\ModuleStateResolver;
use Modules\Seo\Jobs\RefreshGooglePropertiesJob;
use Modules\Seo\Jobs\SyncSiteGoogleDataJob;
use Modules\Seo\Mcp\Support\AuditLog;
use Modules\Seo\Models\GoogleConnection;
use Modules\Seo\Models\GoogleProperty;
use Modules\Seo\Models\SiteProfile;
use Modules\Seo\Services\SiteProfileService;

/**
 * /client-reports/sites/{site}/google-data: which Search Console and GA4
 * properties a site's report reads, for any site, SEO client or not.
 *
 * It owns no data of its own. Saving creates or updates the site's SEO
 * profile through SiteProfileService, marked as not an SEO client, and the
 * SEO module's one Google connection and nightly sync do the rest. A site
 * that is an SEO client is shown read-only: its profile page is the one
 * place its properties change. Like the profile page, this never calls
 * Google itself; the property lists come from seo_google_properties.
 */
class SiteGoogleDataController extends Controller
{
    public function show(Site $site, ModuleStateResolver $modules): View
    {
        $seoEnabled = $modules->isEnabled('seo');
        $connection = $seoEnabled ? GoogleConnection::current() : null;
        $profile = $seoEnabled ? SiteProfile::query()->firstOrNew(['site_id' => $site->id]) : new SiteProfile(['site_id' => $site->id]);

        $properties = fn (string $kind) => $connection === null ? collect() : GoogleProperty::query()
            ->where('connection_id', $connection->id)
            ->where('kind', $kind)
            ->orderBy($kind === GoogleProperty::KIND_GA4 ? 'display_name' : 'property')
            ->get();

        $gsc = $properties(GoogleProperty::KIND_GSC);
        $suggested = self::suggestedProperties($site->domain);

        return view('client-reports::google-data.show', [
            'site' => $site,
            'seoEnabled' => $seoEnabled,
            'connection' => $connection,
            'profile' => $profile,
            'schedule' => ClientReportSchedule::query()->where('site_id', $site->id)->first(),
            'gscProperties' => $gsc,
            'ga4Properties' => $properties(GoogleProperty::KIND_GA4),
            'suggested' => $suggested,
            // Preselected for a site with nothing chosen yet. A domain
            // property is never guessed: the URL-prefix one is the usual pick.
            'suggestedProperty' => $gsc->pluck('property')->first(fn ($p) => in_array($p, $suggested, true) && ! str_starts_with($p, 'sc-domain:')),
        ]);
    }

    public function update(Request $request, Site $site, SiteProfileService $service, ModuleStateResolver $modules, AuditLog $audit): RedirectResponse
    {
        if (! $modules->isEnabled('seo')) {
            return back()->with('status_error', 'Turn on the SEO module first: it holds the Google connection and runs the sync.');
        }

        $validated = $request->validate([
            'gsc_site_url' => ['nullable', 'string', 'max:255'],
            'ga4_property_id' => ['nullable', 'string', 'max:64', 'regex:/^(properties\/)?\d+$/'],
            'ga4_property_id_typed' => ['nullable', 'string', 'max:64', 'regex:/^(properties\/)?\d+$/'],
            'confirm_purge' => ['nullable', 'boolean'],
        ], [
            'ga4_property_id.regex' => 'The GA4 property ID is the number from GA4 Admin → Property details, e.g. 123456789.',
            'ga4_property_id_typed.regex' => 'The GA4 property ID is the number from GA4 Admin → Property details, e.g. 123456789.',
        ]);

        $profile = SiteProfile::query()->where('site_id', $site->id)->first();

        if ($profile?->is_seo_client) {
            return back()->with('status_error', "{$site->domain} is an SEO client, so its Google properties are changed on its SEO profile.");
        }

        $gsc = self::blank($validated['gsc_site_url'] ?? null);
        // A typed ID wins over the picker, so a property the list doesn't show can still be set.
        $ga4 = self::blank(preg_replace('/^properties\//', '', (string) (self::blank($validated['ga4_property_id_typed'] ?? null) ?? $validated['ga4_property_id'] ?? '')));

        $properties = [
            'gsc_site_url' => $gsc,
            'gsc_permission_level' => $gsc !== null
                ? GoogleProperty::query()->where('kind', GoogleProperty::KIND_GSC)->where('property', $gsc)->value('permission_level')
                : null,
            'ga4_property_id' => $ga4,
            'ga4_property_name' => $ga4 !== null
                ? GoogleProperty::query()->where('kind', GoogleProperty::KIND_GA4)->where('property', $ga4)->value('display_name')
                : null,
        ];

        $before = $profile !== null ? ['gsc_site_url' => $profile->gsc_site_url, 'ga4_property_id' => $profile->ga4_property_id] : [];
        $changesProperty = $profile !== null && ($gsc !== $profile->gsc_site_url || $ga4 !== $profile->ga4_property_id);

        if ($changesProperty && ! $request->boolean('confirm_purge')) {
            return back()->withInput()->withErrors([
                'confirm_purge' => 'Changing a property deletes this site\'s stored history for it and re-pulls 16 months. Tick the confirmation box and save again.',
            ]);
        }

        $result = $service->saveReportData($site, $properties, $request->user()?->id);

        $changes = AuditLog::diff($before, ['gsc_site_url' => $gsc, 'ga4_property_id' => $ga4]);
        if ($changes !== []) {
            $audit->page(AuditLog::PROFILE_UPDATED, $request->user(), $site->domain, "Set the Google data for {$site->domain}'s client report: ".implode(', ', array_keys($changes)).'.', $changes);
        }

        $message = match (true) {
            $gsc === null && $ga4 === null => 'Saved. No Search Console or GA4 property is set, so this site\'s report has no Google data.',
            GoogleConnection::current() === null => 'Saved. Nothing syncs until an admin connects Google on SEO → Settings.',
            $result['created'] => 'Saved. Pulling 16 months of history in the background; give it a few minutes.',
            $result['gsc_purged'] || $result['ga4_purged'] => 'Saved. Old history for the changed property was deleted and 16 months are being re-pulled.',
            default => 'Saved.',
        };

        return redirect()->route('client-reports.sites.google-data', $site)->with('status', $message);
    }

    public function sync(Site $site, ModuleStateResolver $modules): RedirectResponse
    {
        $profile = $modules->isEnabled('seo') ? SiteProfile::query()->where('site_id', $site->id)->first() : null;

        if ($profile === null || ! $profile->is_enabled || (! $profile->hasGsc() && ! $profile->hasGa4())) {
            return back()->with('status_error', 'Choose a Search Console or GA4 property for this site first.');
        }
        if (GoogleConnection::current() === null) {
            return back()->with('status_error', 'Google isn\'t connected yet. An admin can connect it on SEO → Settings.');
        }

        SyncSiteGoogleDataJob::dispatch($site->id);

        return back()->with('status', 'Sync queued. Numbers update in a few minutes.');
    }

    public function refreshProperties(Site $site, ModuleStateResolver $modules): RedirectResponse
    {
        if (! $modules->isEnabled('seo') || GoogleConnection::current() === null) {
            return back()->with('status_error', 'Google isn\'t connected yet. An admin can connect it on SEO → Settings.');
        }

        RefreshGooglePropertiesJob::dispatch();

        return back()->with('status', 'Refreshing the Search Console and GA4 property lists. Reload in a minute.');
    }

    /** @return list<string> */
    private static function suggestedProperties(string $domain): array
    {
        $bare = preg_replace('/^www\./i', '', strtolower($domain)) ?? $domain;

        return ["https://www.{$bare}/", "https://{$bare}/", "sc-domain:{$bare}"];
    }

    private static function blank(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
