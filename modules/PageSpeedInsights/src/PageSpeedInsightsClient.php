<?php

namespace Modules\PageSpeedInsights;

use App\Models\Site;
use App\Models\SitePerformanceScan;
use App\Services\Performance\PerformanceScanResult;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Google PageSpeed Insights v5 wrapper. Free with API key from Google Cloud
 * Console; default quota is 25k req/day, rate-limited around 240/min — way
 * more headroom than ~150 sites/day needs.
 *
 * Endpoint:
 *   GET https://www.googleapis.com/pagespeedonline/v5/runPagespeed
 *       ?url=...&strategy=mobile|desktop&key=KEY
 *       &category=performance&category=accessibility&category=best-practices&category=seo
 *
 * Repeating `category=` is required — `http_build_query` bracket arrays
 * (`category[0]=...`) are ignored by PSI v5. One request is one Lighthouse
 * run and one quota unit; extra categories are not extra HTTP calls.
 *
 * The response is the full Lighthouse JSON. We pluck Performance, Accessibility,
 * Best Practices, and SEO category scores plus the five scoring audits (LCP,
 * FCP, TBT, SI, CLS) and total byte weight + network request count. We don't
 * store the raw response — Lighthouse payloads are 200KB+ each. If we ever
 * need the raw audit detail, we can re-run the scan.
 */
class PageSpeedInsightsClient
{
    public function __construct(
        protected ?string $apiKey = null,
        protected ?int $timeout = null,
    ) {
        $this->apiKey ??= (string) config('clockwork.psi.api_key', '');
        $this->timeout ??= (int) config('clockwork.psi.timeout', 90);
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '';
    }

    /**
     * Run PSI against the site's primary domain (https://) and return a VO.
     * Failures collapse into status='failed' with the cause captured in error.
     */
    public function scanSite(Site $site, string $strategy = SitePerformanceScan::STRATEGY_MOBILE): PerformanceScanResult
    {
        $url = 'https://'.$site->domain.'/';
        $started = (int) (microtime(true) * 1000);

        if (! $this->isConfigured()) {
            return new PerformanceScanResult(
                site: $site,
                status: SitePerformanceScan::STATUS_FAILED,
                strategy: $strategy,
                pageUrl: $url,
                error: 'CLOCKWORK_PSI_API_KEY not configured',
                elapsedMs: 0,
            );
        }

        try {
            // PSI is a slow API — Lighthouse takes 20-60s on a real page.
            // We run sequentially, one site at a time, so the 90s timeout is
            // generous. retry(2) covers the occasional transient timeout.
            // The key goes in a header, not the query string: a connection
            // error's message carries the full request URL, and that message
            // is stored on the scan row and in the action log.
            $query = http_build_query([
                'url' => $url,
                'strategy' => $strategy,
            ]);
            $categories = ['performance', 'accessibility', 'best-practices', 'seo'];
            $catQuery = implode('&', array_map(fn ($c) => 'category='.urlencode($c), $categories));
            $requestUrl = "https://www.googleapis.com/pagespeedonline/v5/runPagespeed?{$query}&{$catQuery}";

            $response = Http::timeout($this->timeout)
                ->retry(2, 2_000, throw: false)
                ->acceptJson()
                ->withHeaders(['X-goog-api-key' => (string) $this->apiKey])
                ->get($requestUrl);

            $elapsedMs = (int) (microtime(true) * 1000) - $started;

            if ($response->failed()) {
                $body = $response->json('error.message') ?? $response->body();

                return new PerformanceScanResult(
                    site: $site,
                    status: SitePerformanceScan::STATUS_FAILED,
                    strategy: $strategy,
                    pageUrl: $url,
                    error: substr(self::redact("PSI HTTP {$response->status()}: {$body}"), 0, 480),
                    elapsedMs: $elapsedMs,
                );
            }

            $payload = $response->json();
            if (! is_array($payload)) {
                return new PerformanceScanResult(
                    site: $site,
                    status: SitePerformanceScan::STATUS_FAILED,
                    strategy: $strategy,
                    pageUrl: $url,
                    error: 'PSI returned non-JSON body',
                    elapsedMs: $elapsedMs,
                );
            }

            return $this->parse($site, $strategy, $url, $payload, $elapsedMs);
        } catch (Throwable $e) {
            return new PerformanceScanResult(
                site: $site,
                status: SitePerformanceScan::STATUS_FAILED,
                strategy: $strategy,
                pageUrl: $url,
                error: substr(self::redact('PSI exception: '.$e->getMessage()), 0, 480),
                elapsedMs: (int) (microtime(true) * 1000) - $started,
            );
        }
    }

    /**
     * Strip anything that looks like an API key from text that will be
     * stored or shown (a `key=` query parameter, or a Google API key).
     */
    public static function redact(string $text): string
    {
        $text = preg_replace('/([?&]key=)[^&\s"\']+/i', '$1[redacted]', $text) ?? $text;

        return preg_replace('/AIza[0-9A-Za-z_\-]{20,}/', '[redacted]', $text) ?? $text;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function parse(Site $site, string $strategy, string $url, array $payload, int $elapsedMs): PerformanceScanResult
    {
        $score = data_get($payload, 'lighthouseResult.categories.performance.score');
        if (! is_numeric($score)) {
            return new PerformanceScanResult(
                site: $site,
                status: SitePerformanceScan::STATUS_FAILED,
                strategy: $strategy,
                pageUrl: $url,
                error: 'PSI response missing Performance category score',
                elapsedMs: $elapsedMs,
            );
        }

        $accScore = data_get($payload, 'lighthouseResult.categories.accessibility.score');
        $accessibilityScore = is_numeric($accScore) ? (int) round((float) $accScore * 100) : null;

        $bpScore = data_get($payload, 'lighthouseResult.categories.best-practices.score');
        $bestPracticesScore = is_numeric($bpScore) ? (int) round((float) $bpScore * 100) : null;

        $seoScore = data_get($payload, 'lighthouseResult.categories.seo.score');
        $seoScore = is_numeric($seoScore) ? (int) round((float) $seoScore * 100) : null;

        $audits = data_get($payload, 'lighthouseResult.audits', []);

        $lcpMs = $this->numericMs($audits, 'largest-contentful-paint');
        $fcpMs = $this->numericMs($audits, 'first-contentful-paint');
        $tbtMs = $this->numericMs($audits, 'total-blocking-time');
        $siMs = $this->numericMs($audits, 'speed-index');
        $cls = data_get($audits, 'cumulative-layout-shift.numericValue');
        $clsX1000 = is_numeric($cls) ? (int) round((float) $cls * 1000) : null;

        $pageWeight = data_get($audits, 'total-byte-weight.numericValue');
        $networkItems = data_get($audits, 'network-requests.details.items', []);
        $requestCount = is_array($networkItems) ? count($networkItems) : null;

        return new PerformanceScanResult(
            site: $site,
            status: SitePerformanceScan::STATUS_OK,
            strategy: $strategy,
            performanceScore: (int) round((float) $score * 100),
            accessibilityScore: $accessibilityScore,
            bestPracticesScore: $bestPracticesScore,
            seoScore: $seoScore,
            lcpMs: $lcpMs,
            fcpMs: $fcpMs,
            tbtMs: $tbtMs,
            siMs: $siMs,
            clsX1000: $clsX1000,
            pageWeightBytes: is_numeric($pageWeight) ? (int) $pageWeight : null,
            requestCount: $requestCount,
            pageUrl: $url,
            region: 'google',
            elapsedMs: $elapsedMs,
        );
    }

    /**
     * @param  array<string, mixed>  $audits
     */
    private function numericMs(array $audits, string $key): ?int
    {
        $v = data_get($audits, $key.'.numericValue');

        return is_numeric($v) ? (int) round((float) $v) : null;
    }
}
