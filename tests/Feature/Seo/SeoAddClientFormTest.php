<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\ClientManagement\Models\Client;
use Modules\Seo\Clients\ClientInput;
use Modules\Seo\Http\Controllers\SeoClientsController;
use Modules\Seo\Models\GoogleConnection;
use Modules\Seo\Models\SiteProfile;

beforeEach(function () {
    mockIssueCounterZero();
    Http::preventStrayRequests();
    Queue::fake();
    $this->admin = User::factory()->admin()->create();
});

it('reads the GA4 property number out of whatever was pasted', function (?string $input, string|false|null $expected) {
    expect(ClientInput::ga4PropertyId($input))->toBe($expected);
})->with([
    'the number' => ['123456789', '123456789'],
    'with spaces' => ['  123456789 ', '123456789'],
    'properties/ form' => ['properties/123456789', '123456789'],
    'a report address' => ['https://analytics.google.com/analytics/web/#/p123456789/reports/intelligenthome', '123456789'],
    'an admin address' => ['https://analytics.google.com/analytics/web/#/a11111p123456789/admin/property/settings', '123456789'],
    'blank' => ['', null],
    'null' => [null, null],
    'a measurement ID' => ['G-ABC123XYZ', false],
    'an address with no property' => ['https://analytics.google.com/analytics/web/', false],
    'words' => ['my property', false],
]);

it('suggests brand terms from the domain', function (string $domain, string $expected) {
    expect(ClientInput::brandSuggestion($domain))->toBe($expected);
})->with([
    ['acme-plumbing.com', 'acme plumbing, acme'],
    ['www.acme.com', 'acme'],
    ['acme.co.uk', 'acme'],
    ['shop.acme-corp.example', 'acme corp, acme'],
    ['a-b.example', 'a b'],
]);

it('answers the brand suggestion for the form, and only for an admin', function () {
    $this->actingAs($this->admin)->getJson(route('seo.clients.brand-suggestion', ['domain' => 'https://www.Acme-Plumbing.com/contact']))
        ->assertOk()->assertExactJson(['brand_terms' => 'acme plumbing, acme']);
    $this->actingAs($this->admin)->getJson(route('seo.clients.brand-suggestion', ['domain' => 'not a domain']))
        ->assertOk()->assertExactJson(['brand_terms' => '']);

    $this->actingAs(User::factory()->operator()->create())
        ->getJson(route('seo.clients.brand-suggestion', ['domain' => 'acme.com']))->assertForbidden();
});

it('saves a pasted GA4 address as the property number', function () {
    $this->actingAs($this->admin)->post(route('seo.clients.store'), [
        'domain' => 'acme.com',
        'ga4_property_id' => 'https://analytics.google.com/analytics/web/#/p123456789/reports/intelligenthome',
    ])->assertRedirect(route('seo.clients.index'))->assertSessionHasNoErrors();

    expect(SiteProfile::query()->sole()->ga4_property_id)->toBe('123456789');

    $this->actingAs($this->admin)->post(route('seo.clients.store'), ['domain' => 'example.org', 'ga4_property_id' => 'G-ABC123XYZ'])
        ->assertSessionHasErrors('ga4_property_id');
    expect(SiteProfile::count())->toBe(1);
});

it('says Google is not connected next to the Search Console field instead of offering an empty list', function () {
    $html = $this->actingAs($this->admin)->get(route('seo.clients.create'))->assertOk()
        ->assertSee('data-gsc-field="no_connection"', false)
        ->assertSee('Connect Google first; you can pick the property later on the Profile tab.')
        ->assertDontSee('Automatic: match the domain')
        ->getContent();
    expect($html)->not->toContain('name="gsc_site_url"');

    $connection = GoogleConnection::create(['google_email' => 'seo@agency.example', 'refresh_token' => 'rt', 'scopes' => [], 'status' => GoogleConnection::STATUS_ACTIVE]);
    $this->actingAs($this->admin)->get(route('seo.clients.create'))->assertOk()
        ->assertSee('data-gsc-field="ready"', false)->assertSee('name="gsc_site_url"', false);

    $connection->forceFill(['status' => GoogleConnection::STATUS_REVOKED])->save();
    $this->actingAs($this->admin)->get(route('seo.clients.create'))->assertOk()
        ->assertSee('data-gsc-field="revoked"', false)->assertSee('Reconnect Google first');
});

it('offers clients in a searchable picker, organisations first, A to Z', function () {
    Client::factory()->create(['name' => 'Aaron Adams', 'company_name' => null]);
    Client::factory()->create(['name' => 'Jane Doe', 'company_name' => 'Zeta Works']);
    Client::factory()->create(['name' => 'John Roe', 'company_name' => 'acme Corp']);

    $response = $this->actingAs($this->admin)->get(route('seo.clients.create'))->assertOk()
        ->assertSee('data-client-picker', false)->assertSee('role="combobox"', false);

    expect($response->viewData('clients')->pluck('label')->all())->toBe(['acme Corp', 'Zeta Works', 'Aaron Adams'])
        ->and($response->viewData('clients')->first())->toBe(['id' => Client::query()->where('company_name', 'acme Corp')->value('id'), 'label' => 'acme Corp', 'detail' => 'John Roe']);
});

it('adds several clients from pasted lines and reports each line', function () {
    $existing = Site::factory()->create(['domain' => 'example.net']);
    SiteProfile::create(['site_id' => $existing->id, 'is_enabled' => true]);

    $this->actingAs($this->admin)->post(route('seo.clients.bulk'), [
        'lines' => "acme.com, properties/123456789, acme plumbing, acme\n\nhttps://www.example.org/\nnot a domain\nexample.net\nexample.com, G-NOPE",
    ])->assertRedirect(route('seo.clients.create'))
        ->assertSessionHas('status', fn (string $m) => str_contains($m, '2 of 5 lines added'));

    $acme = SiteProfile::query()->whereHas('site', fn ($q) => $q->where('domain', 'acme.com'))->sole();
    expect($acme->ga4_property_id)->toBe('123456789')
        ->and($acme->brand_terms)->toBe('acme plumbing, acme')
        ->and(Site::query()->where('domain', 'example.org')->exists())->toBeTrue()
        ->and(Site::query()->where('domain', 'example.com')->exists())->toBeFalse()
        ->and(SiteProfile::count())->toBe(3);

    $results = collect(session('seo_bulk_results'));
    expect($results->pluck('outcome')->all())->toBe(['added', 'added', 'invalid', 'exists', 'invalid'])
        ->and($results->pluck('line')->all())->toBe([1, 2, 3, 4, 5]);

    $this->actingAs($this->admin)->withSession(['seo_bulk_results' => $results->all()])->get(route('seo.clients.create'))
        ->assertOk()
        ->assertSee('data-bulk-results', false)
        ->assertSee('data-bulk-line="3" data-outcome="invalid"', false)
        ->assertSee('Enter a domain such as example.com.')
        ->assertSee('Already a client');
});

it('refuses too many lines at once and keeps bulk add admin-only', function () {
    $lines = implode("\n", array_map(fn (int $i) => "site{$i}.example", range(1, SeoClientsController::BULK_LIMIT + 1)));

    $this->actingAs($this->admin)->post(route('seo.clients.bulk'), ['lines' => $lines])->assertSessionHasErrors('lines');
    expect(SiteProfile::count())->toBe(0);

    $this->actingAs(User::factory()->operator()->create())->post(route('seo.clients.bulk'), ['lines' => 'acme.com'])->assertForbidden();
    expect(SiteProfile::count())->toBe(0);
});
