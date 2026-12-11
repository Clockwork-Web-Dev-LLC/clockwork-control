<?php

namespace Modules\Seo\Google;

use Modules\Seo\Models\GoogleConnection;

/**
 * Google Analytics Admin API v1beta: accountSummaries.list, the one call
 * that names every GA4 property the connected account can open. It needs the
 * Admin API enabled in the Google Cloud project and takes the read-only
 * Analytics scope the connection already has.
 */
class AnalyticsAdminClient
{
    public const BASE_URL = 'https://analyticsadmin.googleapis.com/v1beta';

    public const PAGE_SIZE = 200;

    /** Hard stop on paging: 2,000 accounts is far past any agency login. */
    private const MAX_PAGES = 10;

    public function __construct(private readonly GoogleApi $api) {}

    /**
     * Every GA4 property the connection can see, across all its accounts.
     *
     * @return GoogleApiResult|list<array{id: string, name: string, account: ?string}> the error, or the properties
     */
    public function properties(GoogleConnection $connection): GoogleApiResult|array
    {
        $properties = [];
        $pageToken = null;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $result = $this->api->get($connection, self::BASE_URL.'/accountSummaries', array_filter([
                'pageSize' => self::PAGE_SIZE,
                'pageToken' => $pageToken,
            ]));

            if (! $result->ok) {
                return $result;
            }

            foreach ((array) ($result->json['accountSummaries'] ?? []) as $account) {
                if (! is_array($account)) {
                    continue;
                }
                $accountName = is_string($account['displayName'] ?? null) && $account['displayName'] !== '' ? $account['displayName'] : null;

                foreach ((array) ($account['propertySummaries'] ?? []) as $summary) {
                    $resource = is_array($summary) ? ($summary['property'] ?? null) : null;
                    if (! is_string($resource) || preg_match('/^properties\/(\d+)$/', $resource, $m) !== 1) {
                        continue;
                    }

                    $properties[] = [
                        'id' => $m[1],
                        'name' => is_string($summary['displayName'] ?? null) && $summary['displayName'] !== '' ? $summary['displayName'] : $m[1],
                        'account' => $accountName,
                    ];
                }
            }

            $pageToken = $result->json['nextPageToken'] ?? null;
            if (! is_string($pageToken) || $pageToken === '') {
                break;
            }
        }

        return $properties;
    }
}
