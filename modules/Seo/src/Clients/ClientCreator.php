<?php

namespace Modules\Seo\Clients;

use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Modules\Core\ModuleStateResolver;
use Modules\Seo\Http\Controllers\SeoClientsController;
use Modules\Seo\Keywords\Market;
use Modules\Seo\Mcp\Support\AuditLog;
use Modules\Seo\Models\GoogleConnection;
use Modules\Seo\Models\GoogleProperty;
use Modules\Seo\Models\SiteProfile;
use Modules\Seo\Services\BrandRegex;
use Modules\Seo\Services\SiteProfileService;

/**
 * Makes a site an SEO client. The Add client form and the bulk add both go
 * through here, so one client and twenty are checked and saved the same way.
 *
 * Adding a client does not need the site to be on a server Control manages
 * or to run WordPress: a site that isn't in Control yet is created as a
 * plain monitored site.
 */
class ClientCreator
{
    public const ADDED = 'added';

    public const EXISTS = 'exists';

    public const INVALID = 'invalid';

    public function __construct(
        private readonly SiteProfileService $profiles,
        private readonly ModuleStateResolver $modules,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @param  array{domain?: ?string, client_id?: mixed, gsc_site_url?: ?string, ga4_property_id?: ?string, brand_terms?: ?string, compare_yoy?: bool, market_location_code?: mixed, market_language_code?: ?string, market_city?: ?string}  $input
     * @return array{outcome: string, domain: string, site: ?Site, created_site: bool, field: ?string, message: string}
     */
    public function add(array $input, ?User $user): array
    {
        $typed = trim((string) ($input['domain'] ?? ''));
        $fail = fn (string $field, string $message): array => [
            'outcome' => self::INVALID, 'domain' => $typed, 'site' => null, 'created_site' => false, 'field' => $field, 'message' => $message,
        ];

        $domain = SeoClientsController::normalizeDomain($typed);
        if ($domain === null) {
            return $fail('domain', 'Enter a domain such as example.com.');
        }

        $ga4 = ClientInput::ga4PropertyId($input['ga4_property_id'] ?? null);
        if ($ga4 === false) {
            return $fail('ga4_property_id', 'The GA4 property ID is the number from GA4 Admin → Property details, e.g. 123456789. A pasted GA4 address works too.');
        }

        $brandTerms = $this->blank($input['brand_terms'] ?? null);
        try {
            BrandRegex::compile($brandTerms);
        } catch (InvalidArgumentException $e) {
            return $fail('brand_terms', $e->getMessage());
        }

        $site = Site::query()->whereIn('domain', [$domain, 'www.'.$domain])->orderBy('is_inactive')->first();

        if ($site !== null && SiteProfile::query()->where('site_id', $site->id)->exists()) {
            return [
                'outcome' => self::EXISTS, 'domain' => $site->domain, 'site' => $site, 'created_site' => false, 'field' => null,
                'message' => "{$site->domain} is already an SEO client.",
            ];
        }

        $created = false;
        if ($site === null) {
            // Not on a managed server and not necessarily WordPress: a
            // plain site that Control watches from the outside.
            $site = Site::create([
                'domain' => $domain,
                'hosting_provider' => Site::HOSTING_PROVIDER_CUSTOM,
                'server_id' => null,
                'is_wordpress' => false,
                'uptime_monitoring_enabled' => true,
            ]);
            $created = true;
        }

        if (! empty($input['client_id']) && $this->clientsEnabled()
            && DB::table('clients')->where('id', $input['client_id'])->exists()) {
            $site->forceFill(['client_id' => (int) $input['client_id']])->save();
        }

        $gscSiteUrl = $this->blank($input['gsc_site_url'] ?? null) ?? $this->matchingProperty($domain);

        $this->profiles->save($profile = new SiteProfile(['site_id' => $site->id]), [
            'gsc_site_url' => $gscSiteUrl,
            'gsc_permission_level' => $gscSiteUrl !== null
                ? GoogleProperty::query()->where('kind', GoogleProperty::KIND_GSC)->where('property', $gscSiteUrl)->value('permission_level')
                : null,
            'ga4_property_id' => $ga4,
            'brand_terms' => $brandTerms,
            'compare_yoy' => (bool) ($input['compare_yoy'] ?? false),
            'is_enabled' => true,
            'market_location_code' => (int) ($input['market_location_code'] ?? Market::DEFAULT_LOCATION_CODE),
            'market_language_code' => $input['market_language_code'] ?? Market::DEFAULT_LANGUAGE_CODE,
            'market_city' => $this->blank($input['market_city'] ?? null),
        ], $user?->id);

        $this->audit->page(AuditLog::PROFILE_UPDATED, $user, $site->domain, "Added {$site->domain} as an SEO client".($created ? ', and to Control as a monitored site' : '').'.', AuditLog::diff([], array_intersect_key(
            $profile->attributesToArray(),
            array_flip(['gsc_site_url', 'ga4_property_id', 'brand_terms', 'compare_yoy', 'is_enabled', 'market_location_code', 'market_language_code', 'market_city']),
        )));

        $message = "{$site->domain} added as an SEO client.";
        if ($created) {
            $message .= ' It was not in Control yet, so it was added as a monitored site.';
        }
        $message .= match (true) {
            $gscSiteUrl === null && $ga4 === null => ' No Search Console or GA4 property is set yet, so nothing will sync until one is chosen on its profile.',
            GoogleConnection::current() === null => ' Connect a Google account on SEO → Settings and the first sync will run.',
            default => ' The first sync is queued and pulls 16 months; give it a few minutes.',
        };

        return ['outcome' => self::ADDED, 'domain' => $site->domain, 'site' => $site, 'created_site' => $created, 'field' => null, 'message' => $message];
    }

    public function clientsEnabled(): bool
    {
        return $this->modules->isEnabled('client-management') && Schema::hasTable('clients');
    }

    /**
     * The Search Console property the connected account can see for this
     * domain, preferring the URL-prefix forms most reports already use.
     */
    private function matchingProperty(string $domain): ?string
    {
        $candidates = ["https://www.{$domain}/", "https://{$domain}/", "sc-domain:{$domain}", "http://www.{$domain}/", "http://{$domain}/"];

        $seen = GoogleProperty::query()
            ->where('kind', GoogleProperty::KIND_GSC)
            ->whereIn('property', $candidates)
            ->pluck('property')
            ->all();

        foreach ($candidates as $candidate) {
            if (in_array($candidate, $seen, true)) {
                return $candidate;
            }
        }

        return null;
    }

    private function blank(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
