<?php

namespace App\Console\Commands;

use App\Models\ActionLog;
use App\Models\Site;
use App\Services\ActionLog\ActionLogger;
use App\Services\Companion\ClockworkCompanionClient;
use App\Support\SsrfGuard;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Reports which Companion sites would fail TLS certificate validation, so
 * verification can be on for the fleet without silently cutting off the few
 * origins that serve an incomplete certificate chain.
 *
 * It makes one unsigned HEAD request to each site's home URL with validation
 * forced on. No credentials or signed requests are sent.
 *
 *   php artisan clockwork:companion-tls-check
 *       List every site and whether its certificate validates.
 *   php artisan clockwork:companion-tls-check --disable-failing
 *       Also exempt the sites that fail (sites.companion_tls_verify = false).
 *       SSO and HTTP secret rotation stay unavailable for an exempted site.
 *   php artisan clockwork:companion-tls-check --enable-passing
 *       Also re-enable verification on exempted sites that now validate.
 *
 * A site that could not be reached at all is reported as "unreachable" and
 * never changed: a timeout says nothing about its certificate.
 */
class CompanionTlsCheck extends Command
{
    public const RESULT_VALID = 'valid';

    public const RESULT_INVALID = 'invalid';

    public const RESULT_UNREACHABLE = 'unreachable';

    protected $signature = 'clockwork:companion-tls-check
        {--site= : Limit to one site (id or domain)}
        {--disable-failing : Turn verification off for sites whose certificate fails validation}
        {--enable-passing : Turn verification back on for exempted sites whose certificate now validates}';

    protected $description = 'Check which Companion sites pass TLS certificate validation';

    public function handle(ActionLogger $logger): int
    {
        if (! (bool) config('clockwork.companion.verify_tls', true)) {
            $this->warn('CLOCKWORK_COMPANION_VERIFY_TLS is false: certificate validation is off for every site, whatever the per-site switch says.');
        }

        $sites = Site::query()
            ->where('companion_installed', true)
            ->when($this->option('site'), function ($query, $needle) {
                $query->where(function ($q) use ($needle) {
                    $q->where('domain', (string) $needle);
                    if (ctype_digit((string) $needle)) {
                        $q->orWhere('id', (int) $needle);
                    }
                });
            })
            ->orderBy('domain')
            ->get();

        if ($sites->isEmpty()) {
            $this->info('No Companion sites matched.');

            return self::SUCCESS;
        }

        $rows = [];
        $wouldBreak = 0;

        foreach ($sites as $site) {
            [$result, $detail] = $this->probe($site);
            $verifying = (bool) ($site->companion_tls_verify ?? true);
            $action = '';

            if ($result === self::RESULT_INVALID && $verifying) {
                if ($this->option('disable-failing')) {
                    $this->setVerify($site, false, $detail, $logger);
                    $action = 'verification turned OFF';
                } else {
                    $wouldBreak++;
                    $action = 'Companion calls will fail';
                }
            } elseif ($result === self::RESULT_VALID && ! $verifying) {
                if ($this->option('enable-passing')) {
                    $this->setVerify($site, true, 'certificate validates', $logger);
                    $action = 'verification turned ON';
                } else {
                    $action = 'can be re-enabled';
                }
            }

            $rows[] = [$site->domain, $result, $verifying ? 'on' : 'off', $action, $detail];
        }

        $this->table(['Site', 'Certificate', 'Verify', 'Action', 'Detail'], $rows);

        if ($wouldBreak > 0) {
            $this->error("{$wouldBreak} site(s) fail validation with verification on. Fix their certificate chain, or re-run with --disable-failing to exempt them.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @return array{0: string, 1: string} result and a short detail
     */
    private function probe(Site $site): array
    {
        $url = 'https://'.$site->domain.'/';

        try {
            SsrfGuard::assertPublic($url);

            Http::timeout(15)
                ->withUserAgent(ClockworkCompanionClient::USER_AGENT)
                ->withOptions(['verify' => true, 'allow_redirects' => false])
                ->head($url);

            return [self::RESULT_VALID, ''];
        } catch (ConnectionException $e) {
            $message = $e->getMessage();
            if (self::isCertificateError($message)) {
                return [self::RESULT_INVALID, self::shorten($message)];
            }

            return [self::RESULT_UNREACHABLE, self::shorten($message)];
        } catch (Throwable $e) {
            return [self::RESULT_UNREACHABLE, self::shorten($e->getMessage())];
        }
    }

    /**
     * cURL reports certificate validation failures as error 60 (chain not
     * trusted), 51 (hostname mismatch), or 77 / 58 / 83 (CA bundle or
     * certificate problems). A handshake that failed for another reason,
     * a timeout, or a DNS failure is not evidence about the certificate.
     */
    public static function isCertificateError(string $message): bool
    {
        return preg_match('/cURL error (60|51|58|77|83)\b/i', $message) === 1
            || preg_match('/SSL certificate problem|certificate verify failed|no alternative certificate subject name matches/i', $message) === 1;
    }

    private function setVerify(Site $site, bool $verify, string $reason, ActionLogger $logger): void
    {
        $site->forceFill(['companion_tls_verify' => $verify])->save();

        $logger->record(
            actionType: ActionLog::TYPE_COMPANION_TLS_VERIFY_TOGGLED,
            summary: sprintf(
                'Turned %s TLS certificate verification for Companion calls to %s (clockwork:companion-tls-check).',
                $verify ? 'on' : 'off',
                $site->domain,
            ),
            site: $site,
            target: $verify ? 'on' : 'off',
            details: ['reason' => $reason, 'source' => 'clockwork:companion-tls-check'],
        );
    }

    private static function shorten(string $message): string
    {
        $message = trim((string) preg_replace('/\s+/', ' ', $message));
        // Guzzle appends "for <url>"; the site column already says which site.
        $message = (string) preg_replace('/ \(see https:\/\/curl\.haxx\.se[^)]*\)/', '', $message);

        return mb_strimwidth($message, 0, 110, '…');
    }
}
