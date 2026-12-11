<?php

namespace Modules\Seo\Google;

use Illuminate\Support\Facades\Log;
use Modules\Seo\Models\GoogleConnection;
use Modules\Seo\Models\GoogleProperty;

/**
 * Copies the Search Console and GA4 properties the connection can see into
 * seo_google_properties, so the pages that pick one can offer them without
 * calling Google. Properties that disappear keep their old last_seen_at,
 * which those pages flag.
 *
 * The GA4 list is a convenience: it comes from the Analytics Admin API,
 * which a Google Cloud project may not have enabled. When that call fails
 * the stored GA4 list is left alone, the property ID can still be typed, and
 * the Search Console result is what refresh() reports.
 */
class PropertyDiscovery
{
    public function __construct(
        private readonly SearchConsoleClient $searchConsole,
        private readonly AnalyticsAdminClient $analyticsAdmin,
    ) {}

    /** @return GoogleApiResult|int the Search Console error, or how many Search Console properties were seen */
    public function refresh(GoogleConnection $connection): GoogleApiResult|int
    {
        $result = $this->searchConsole->listSites($connection);
        if (! $result->ok) {
            return $result;
        }

        $now = now();
        $seen = 0;

        foreach ((array) ($result->json['siteEntry'] ?? []) as $entry) {
            $siteUrl = is_array($entry) ? ($entry['siteUrl'] ?? null) : null;
            if (! is_string($siteUrl) || $siteUrl === '') {
                continue;
            }

            GoogleProperty::query()->updateOrCreate(
                ['connection_id' => $connection->id, 'kind' => GoogleProperty::KIND_GSC, 'property' => $siteUrl],
                [
                    'display_name' => $siteUrl,
                    'permission_level' => is_string($entry['permissionLevel'] ?? null) ? $entry['permissionLevel'] : null,
                    'last_seen_at' => $now,
                ],
            );
            $seen++;
        }

        $this->refreshGa4($connection);

        return $seen;
    }

    /** @return GoogleApiResult|int the error, or how many GA4 properties were seen */
    public function refreshGa4(GoogleConnection $connection): GoogleApiResult|int
    {
        $properties = $this->analyticsAdmin->properties($connection);
        if ($properties instanceof GoogleApiResult) {
            Log::info('seo.google.ga4_properties_unavailable', ['status' => $properties->status, 'error' => $properties->error]);

            return $properties;
        }

        $now = now();

        foreach ($properties as $property) {
            GoogleProperty::query()->updateOrCreate(
                ['connection_id' => $connection->id, 'kind' => GoogleProperty::KIND_GA4, 'property' => $property['id']],
                [
                    'display_name' => mb_substr($property['account'] !== null && $property['account'] !== $property['name']
                        ? "{$property['name']} ({$property['account']})"
                        : $property['name'], 0, 255),
                    'permission_level' => null,
                    'last_seen_at' => $now,
                ],
            );
        }

        return count($properties);
    }
}
