<?php

namespace Modules\Seo\Services;

use App\Models\Site;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Modules\Seo\Models\SiteProfile;
use Modules\Seo\Research\DomainResearch;

/**
 * How current each block of stored data is, in one short line a person can
 * read at a glance: "Search Console through Nov 30 · synced 2 h ago".
 *
 * Reads stored dates only. It never calls Google or DataForSEO.
 */
class Freshness
{
    /** A Google sync runs nightly; older than this and something is stuck. */
    private const GOOGLE_STALE_HOURS = 48;

    /** "just now", "12 min ago", "2 h ago", "3 d ago", then the date. */
    public static function ago(?CarbonInterface $at): ?string
    {
        if ($at === null) {
            return null;
        }

        $seconds = max(0, (int) $at->diffInSeconds(now(), false));

        return match (true) {
            $seconds < 90 => 'just now',
            $seconds < 3600 => intdiv($seconds, 60).' min ago',
            $seconds < 86400 => intdiv($seconds, 3600).' h ago',
            $seconds < 14 * 86400 => intdiv($seconds, 86400).' d ago',
            default => 'on '.self::day($at),
        };
    }

    /** "Nov 30", with the year once it isn't this year. */
    public static function day(CarbonInterface|string|null $date): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }

        $date = $date instanceof CarbonInterface ? $date : CarbonImmutable::parse($date);

        return $date->format($date->year === now()->year ? 'M j' : 'M j, Y');
    }

    /**
     * Search Console and GA4, whichever the profile has.
     *
     * @return list<array{source: string, text: string, stale: bool}>
     */
    public function google(?SiteProfile $profile): array
    {
        if ($profile === null) {
            return [];
        }

        $lines = [];
        if ($profile->hasGsc()) {
            $lines[] = $this->synced('gsc', 'Search Console', DB::table('seo_gsc_daily')->where('site_id', $profile->site_id)->max('date'), $profile->last_gsc_synced_at);
        }
        if ($profile->hasGa4()) {
            $lines[] = $this->synced('ga4', 'GA4', DB::table('seo_ga4_daily')->where('site_id', $profile->site_id)->max('date'), $profile->last_ga4_synced_at);
        }

        return $lines;
    }

    /** @return list<array{source: string, text: string, stale: bool}> */
    public function searchConsole(?SiteProfile $profile): array
    {
        return array_values(array_filter($this->google($profile), fn (array $line) => $line['source'] === 'gsc'));
    }

    /** @return list<array{source: string, text: string, stale: bool}> */
    public function rankings(Site $site): array
    {
        $row = DB::table('seo_rank_checks')->where('site_id', $site->id)->selectRaw('MAX(checked_on) AS day, MAX(created_at) AS at')->first();

        return [$this->asOf('rankings', 'Positions', $row->day ?? null, $row->at ?? null, 'checked', 'No position has been checked yet')];
    }

    /** @return list<array{source: string, text: string, stale: bool}> */
    public function aiVisibility(Site $site): array
    {
        $row = DB::table('seo_ai_checks')->where('site_id', $site->id)->selectRaw('MAX(checked_on) AS day, MAX(created_at) AS at')->first();

        return [$this->asOf('ai_visibility', 'AI answers', $row->day ?? null, $row->at ?? null, 'asked', 'No AI answer is stored yet')];
    }

    /** @return list<array{source: string, text: string, stale: bool}> */
    public function siteAudit(?CarbonInterface $finishedAt): array
    {
        return [$this->asOf('site_audit', 'Crawl', $finishedAt?->toDateString(), $finishedAt, 'finished', 'No crawl has finished yet')];
    }

    /** @return list<array{source: string, text: string, stale: bool}> */
    public function research(Site $site): array
    {
        return [$this->monthly('research', 'Ranking keyword counts', 'seo_domain_snapshots', $site, 'No count is stored for this client yet')];
    }

    /** @return list<array{source: string, text: string, stale: bool}> */
    public function backlinks(Site $site): array
    {
        return [$this->monthly('backlinks', 'Backlink totals', 'seo_backlink_snapshots', $site, 'No totals are stored for this client yet')];
    }

    /** @return list<array{source: string, text: string, stale: bool}> */
    public function keywordMap(?CarbonInterface $createdAt, ?CarbonInterface $changedAt): array
    {
        if ($createdAt === null) {
            return [];
        }

        $text = 'Map created '.self::day($createdAt);
        if ($changedAt !== null && $changedAt->greaterThan($createdAt->copy()->addMinute())) {
            $text .= ' · last changed '.self::ago($changedAt);
        }

        return [['source' => 'keyword_map', 'text' => $text, 'stale' => false]];
    }

    /** @return array{source: string, text: string, stale: bool} */
    private function synced(string $source, string $label, ?string $through, ?CarbonInterface $syncedAt): array
    {
        if ($syncedAt === null) {
            return ['source' => $source, 'text' => "{$label}: not synced yet", 'stale' => false];
        }

        $text = $through !== null ? "{$label} through ".self::day($through) : "{$label}: no data stored";

        return [
            'source' => $source,
            'text' => $text.' · synced '.self::ago($syncedAt),
            'stale' => $syncedAt->diffInHours(now()) >= self::GOOGLE_STALE_HOURS,
        ];
    }

    /** @return array{source: string, text: string, stale: bool} */
    private function asOf(string $source, string $label, ?string $day, CarbonInterface|string|null $at, string $verb, string $none): array
    {
        if ($day === null) {
            return ['source' => $source, 'text' => $none, 'stale' => false];
        }

        $at = $at === null || $at instanceof CarbonInterface ? $at : CarbonImmutable::parse($at);
        $ago = self::ago($at);

        return [
            'source' => $source,
            'text' => "{$label} as of ".self::day($day).($ago !== null && ! str_starts_with($ago, 'on ') ? " · {$verb} {$ago}" : ''),
            'stale' => false,
        ];
    }

    /** @return array{source: string, text: string, stale: bool} */
    private function monthly(string $source, string $label, string $table, Site $site, string $none): array
    {
        $row = DB::table($table)->where('domain', DomainResearch::domain($site->domain))->selectRaw('MAX(month) AS month, MAX(fetched_at) AS at')->first();
        if (($row->month ?? null) === null) {
            return ['source' => $source, 'text' => $none, 'stale' => false];
        }

        $ago = self::ago($row->at !== null ? CarbonImmutable::parse($row->at) : null);

        return [
            'source' => $source,
            'text' => "{$label} for ".CarbonImmutable::parse($row->month)->format('M Y').($ago !== null ? ' · bought '.$ago : ''),
            'stale' => false,
        ];
    }
}
