<?php

namespace Modules\Seo\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Site;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Modules\Seo\Clients\ClientCreator;
use Modules\Seo\Clients\ClientInput;
use Modules\Seo\Clients\ClientList;
use Modules\Seo\Models\GoogleConnection;
use Modules\Seo\Models\GoogleProperty;
use Modules\Seo\Models\SiteProfile;
use Modules\Seo\Setup\SetupChecklist;

/**
 * SEO clients: the sites that have an SEO profile. One page to see them
 * all, and one form to add a new one from nothing but a domain.
 *
 * Adding a client does not need the site to be on a server Control manages
 * or to run WordPress: a site that isn't in Control yet is created as a
 * plain monitored site.
 */
class SeoClientsController extends Controller
{
    /** The most lines a bulk add takes in one go. */
    public const BULK_LIMIT = 50;

    /** Common DataForSEO country codes, for the market picker. Any other code can be typed. */
    public const COUNTRIES = [
        2840 => 'United States',
        2124 => 'Canada',
        2826 => 'United Kingdom',
        2036 => 'Australia',
        2554 => 'New Zealand',
        2372 => 'Ireland',
    ];

    public function index(Request $request, SetupChecklist $checklist, ClientList $list): View
    {
        $connection = GoogleConnection::current();
        $steps = $checklist->steps();
        $setupComplete = $checklist->complete();
        // Once the required steps are done the checklist gets out of the
        // way; the header's Setup link brings it back.
        $setupReopened = $setupComplete && $request->boolean('setup');

        return view('seo::clients.index', [
            'rows' => $list->rows($connection),
            'month' => $list->month(),
            'googleState' => $list->googleState($connection),
            'steps' => $steps,
            'setupComplete' => $setupComplete,
            'showSetup' => ! $setupComplete || $setupReopened,
            'setupReopened' => $setupReopened,
            'setupOptionalLeft' => count(array_filter($steps, fn (array $step) => $step['optional'] && ! $step['done'])),
            'connection' => $connection,
        ]);
    }

    public function create(ClientCreator $creator): View
    {
        $connection = GoogleConnection::current();

        return view('seo::clients.create', [
            'connection' => $connection,
            'properties' => $connection !== null
                ? GoogleProperty::query()
                    ->where('connection_id', $connection->id)
                    ->where('kind', GoogleProperty::KIND_GSC)
                    ->orderBy('property')
                    ->get()
                : collect(),
            // Sites already in Control that aren't SEO clients yet.
            'existingSites' => Site::query()
                ->where('is_inactive', false)
                ->whereNotIn('id', SiteProfile::query()->select('site_id'))
                ->orderBy('domain')
                ->get(['id', 'domain']),
            'clients' => $creator->clientsEnabled() ? $this->clientOptions() : collect(),
            'countries' => self::COUNTRIES,
            'bulkResults' => session('seo_bulk_results'),
        ]);
    }

    public function store(Request $request, ClientCreator $creator): RedirectResponse
    {
        $validated = $request->validate([
            'domain' => ['required', 'string', 'max:255'],
            'client_id' => ['nullable', 'integer'],
            'gsc_site_url' => ['nullable', 'string', 'max:255'],
            // A pasted GA4 address is longer than the number; ClientInput pulls the number out.
            'ga4_property_id' => ['nullable', 'string', 'max:2048'],
            'brand_terms' => ['nullable', 'string', 'max:2048'],
            'compare_yoy' => ['nullable', 'boolean'],
            'market_location_code' => ['nullable', 'integer', 'min:1', 'max:99999999'],
            'market_language_code' => ['nullable', 'string', 'regex:/^[a-z]{2}(-[A-Za-z]{2,4})?$/'],
            'market_city' => ['nullable', 'string', 'max:191'],
        ], [
            'market_language_code.regex' => 'Use a language code such as en or es.',
        ]);

        $result = $creator->add(['compare_yoy' => $request->boolean('compare_yoy')] + $validated, $request->user());

        return match ($result['outcome']) {
            ClientCreator::INVALID => back()->withInput()->withErrors([(string) $result['field'] => $result['message']]),
            ClientCreator::EXISTS => redirect()->route('seo.sites.profile', $result['site'])
                ->with('warning', $result['message'].' This is its profile.'),
            default => redirect()->route('seo.clients.index')->with('status', $result['message']),
        };
    }

    /**
     * Several clients at once: one per line, "domain, GA4 ID, brand terms".
     * Only the domain is needed. Each line is checked exactly as the form
     * checks one client, and a bad line never stops the others.
     */
    public function bulk(Request $request, ClientCreator $creator): RedirectResponse
    {
        $validated = $request->validate([
            'lines' => ['required', 'string', 'max:20000'],
        ], ['lines.required' => 'Paste at least one line.']);

        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $validated['lines']) ?: []), fn (string $l) => $l !== ''));
        if (count($lines) > self::BULK_LIMIT) {
            return back()->withInput()->withErrors(['lines' => 'Add '.self::BULK_LIMIT.' clients at most in one go. You pasted '.count($lines).'.']);
        }

        $results = [];
        foreach ($lines as $number => $line) {
            // Brand terms are themselves comma separated, so only the first
            // two commas split fields.
            $parts = array_map('trim', explode(',', $line, 3));
            $result = $creator->add([
                'domain' => $parts[0],
                'ga4_property_id' => $parts[1] ?? null,
                'brand_terms' => $parts[2] ?? null,
            ], $request->user());

            $results[] = [
                'line' => $number + 1,
                'input' => Str::limit($line, 120),
                'outcome' => $result['outcome'],
                'domain' => $result['domain'],
                'site_id' => $result['site']?->id,
                'message' => $result['message'],
            ];
        }

        $added = count(array_filter($results, fn (array $r) => $r['outcome'] === ClientCreator::ADDED));

        return redirect()->route('seo.clients.create')
            ->with('seo_bulk_results', $results)
            ->with($added > 0 ? 'status' : 'warning', $added.' of '.count($results).' '.Str::plural('line', count($results)).' added as SEO clients. See the list below.');
    }

    /** Brand terms guessed from a domain, for the form to offer. */
    public function brandSuggestion(Request $request): JsonResponse
    {
        $domain = self::normalizeDomain((string) $request->query('domain', ''));

        return response()->json(['brand_terms' => $domain !== null ? ClientInput::brandSuggestion($domain) : '']);
    }

    /**
     * Client records for the picker: organisations first, A to Z, then the
     * records that only have a contact's name, A to Z.
     *
     * @return Collection<int, array{id: int, label: string, detail: ?string}>
     */
    private function clientOptions(): Collection
    {
        return DB::table('clients')->get(['id', 'name', 'company_name'])
            ->map(function (object $c): array {
                $company = trim((string) $c->company_name);

                return [
                    'id' => (int) $c->id,
                    'label' => $company !== '' ? $company : trim((string) $c->name),
                    'detail' => $company !== '' ? trim((string) $c->name) : null,
                    'organisation' => $company !== '',
                ];
            })
            ->sort(fn (array $a, array $b) => [! $a['organisation'], mb_strtolower($a['label'])] <=> [! $b['organisation'], mb_strtolower($b['label'])])
            ->map(fn (array $c) => ['id' => $c['id'], 'label' => $c['label'], 'detail' => $c['detail']])
            ->values();
    }

    /** "https://www.Example.com/page" to "example.com"; null when it isn't a domain. */
    public static function normalizeDomain(string $input): ?string
    {
        $domain = mb_strtolower(trim($input));
        $domain = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $domain) ?? $domain;
        $domain = explode('/', $domain)[0];
        $domain = explode(':', $domain)[0];
        $domain = preg_replace('/^www\./', '', $domain) ?? $domain;

        return preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain) === 1 ? $domain : null;
    }
}
