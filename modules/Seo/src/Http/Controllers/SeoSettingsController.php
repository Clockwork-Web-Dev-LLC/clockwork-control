<?php

namespace Modules\Seo\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Modules\Seo\Ai\AiEngines;
use Modules\Seo\Ai\AiVisibilitySettings;
use Modules\Seo\Audit\SiteAuditSettings;
use Modules\Seo\DataForSeo\BudgetGuard;
use Modules\Seo\DataForSeo\DataForSeoClient;
use Modules\Seo\DataForSeo\Pricing;
use Modules\Seo\Google\ConnectionState;
use Modules\Seo\Google\GoogleOAuth;
use Modules\Seo\Mcp\Support\AuditLog;
use Modules\Seo\Models\AiPrompt;
use Modules\Seo\Models\GoogleConnection;
use Modules\Seo\Models\GoogleProperty;
use Modules\Seo\Models\SiteProfile;
use Modules\Seo\Models\TrackedKeyword;
use Modules\Seo\Ranks\RankSettings;
use Modules\Seo\Support\SeoSettings;

class SeoSettingsController extends Controller
{
    public function index(GoogleOAuth $oauth, SeoSettings $settings, DataForSeoClient $dataForSeo, BudgetGuard $budget, RankSettings $rankSettings, SiteAuditSettings $auditSettings, AiVisibilitySettings $aiSettings): View
    {
        $connection = GoogleConnection::current();

        return view('seo::settings', [
            'connection' => $connection,
            'connectionState' => ConnectionState::describe($connection, $settings->connectFailure(), $oauth->redirectUri()),
            'apis' => [
                'Search Console API' => ConnectionState::SEARCH_CONSOLE_API_URL,
                'Google Analytics Data API' => ConnectionState::ANALYTICS_DATA_API_URL,
            ],
            'clientSource' => $oauth->clientSource(),
            'isConfigured' => $oauth->isConfigured(),
            'redirectUri' => $oauth->redirectUri(),
            'loginHint' => $settings->loginHint(),
            'finalAfterDays' => $settings->finalAfterDays(),
            'aiReferrerRegex' => $settings->aiReferrerRegex(),
            'defaultAiReferrerRegex' => SeoSettings::DEFAULT_AI_REFERRER_REGEX,
            'gscPropertyCount' => $connection
                ? GoogleProperty::query()->where('connection_id', $connection->id)->where('kind', GoogleProperty::KIND_GSC)->count()
                : 0,
            'profileCount' => SiteProfile::query()->count(),
            // Read from the ledger only: opening this page never calls DataForSEO.
            'dataForSeo' => [
                'configured' => $dataForSeo->isConfigured(),
                'sandbox' => $dataForSeo->usesSandbox(),
                'features' => $budget->summary(),
                'spent' => $budget->spentThisMonth(),
                'totalCap' => $budget->totalCap(),
                'personAllowance' => $budget->personAllowance(),
            ],
            'aiVisibility' => [
                'frequency' => $aiSettings->frequency(),
                'active' => $aiSettings->engines(),
                'engines' => array_map(fn (array $e) => ['label' => $e[0], 'price' => $e[3]], AiEngines::ALL),
                'prompts' => $prompts = AiPrompt::query()->where('is_active', true)->count(),
                'estimate' => $aiSettings->monthlyEstimate($prompts),
            ],
            'siteAudit' => [
                'frequency' => $auditSettings->frequency(),
                'max_pages' => $auditSettings->maxPages(),
                'javascript' => $auditSettings->javascript(),
                'caps' => SiteAuditController::capPrices($auditSettings->javascript()),
            ],
            'rankTracking' => [
                'frequency' => $rankSettings->frequency(),
                'depth' => $rankSettings->depth(),
                'depths' => array_combine(RankSettings::DEPTHS, array_map(fn (int $d) => Pricing::serp($d), RankSettings::DEPTHS)),
                'keywords' => $tracked = TrackedKeyword::query()->where('is_active', true)->count(),
                'estimate' => $rankSettings->monthlyEstimate($tracked),
            ],
        ]);
    }

    public function update(Request $request, SeoSettings $settings, AuditLog $audit): RedirectResponse
    {
        $validated = $request->validate([
            'login_hint' => ['nullable', 'email', 'max:191'],
            'final_after_days' => ['required', 'integer', 'min:2', 'max:15'],
            'ai_referrer_regex' => ['nullable', 'string', 'max:4096'],
        ]);

        $current = fn () => ['login_hint' => $settings->loginHint(), 'final_after_days' => $settings->finalAfterDays(), 'ai_referrer_regex' => $settings->aiReferrerRegex()];
        $before = $current();
        $settings->save([
            'login_hint' => $validated['login_hint'] ?? null,
            'final_after_days' => (int) $validated['final_after_days'],
            'ai_referrer_regex' => $validated['ai_referrer_regex'] ?? null,
        ]);

        $audit->page(AuditLog::SETTINGS_UPDATED, $request->user(), null, 'Changed the SEO sync settings.', AuditLog::diff($before, $current()));

        return redirect()->route('seo.settings')->with('status', 'SEO settings saved.');
    }
}
