<?php

use App\Models\ContactFormTest;
use App\Models\Site;
use App\Models\User;

/*
 * Malformed input must come back as a validation answer, never a 500.
 */

beforeEach(function () {
    mockIssueCounterZero();
    $this->admin = User::factory()->admin()->create();
});

it('rejects a garbage "since" on the Companion install status poll with 422', function () {
    $site = Site::factory()->create();

    $this->actingAs($this->admin)
        ->getJson(route('sites.companion.install-status', ['site' => $site, 'since' => 'not-a-date-at-all']))
        ->assertStatus(422);

    $this->actingAs($this->admin)
        ->getJson(route('sites.companion.install-status', ['site' => $site, 'since' => now()->toIso8601String()]))
        ->assertOk()
        ->assertJsonPath('done', false);
});

it('rejects a connection key whose url is not a string without a 500', function () {
    $key = 'cw_'.base64_encode(json_encode(['url' => ['https://example.com'], 'secret' => ['x']]));

    $this->actingAs($this->admin)
        ->from(route('sites.create'))
        ->post(route('sites.store'), ['connection_key' => $key])
        ->assertRedirect(route('sites.create'))
        ->assertSessionHasErrors();
});

it('rejects array-valued enrolment fields without a 500', function () {
    $this->actingAs($this->admin)
        ->from(route('sites.create'))
        ->post(route('sites.store'), ['domain' => ['example.com'], 'companion_secret' => ['x']])
        ->assertRedirect(route('sites.create'))
        ->assertSessionHasErrors(['domain', 'companion_secret']);
});

it('rejects credential feed entries sent as a string without a 500', function () {
    $this->actingAs($this->admin)
        ->from(route('servers.credentials.feed'))
        ->post(route('servers.credentials.feedApply'), ['entries' => 'not-an-array'])
        ->assertRedirect(route('servers.credentials.feed'))
        ->assertSessionHasErrors('entries');
});

it('refuses to rename a form test onto a form ID another test on the site already uses', function () {
    $site = Site::factory()->create();
    $first = ContactFormTest::factory()->create(['site_id' => $site->id, 'form_id' => '1', 'slot' => 1]);
    $second = ContactFormTest::factory()->create(['site_id' => $site->id, 'form_id' => '2', 'slot' => 2]);

    $this->actingAs($this->admin)
        ->from(route('sites.show', ['site' => $site, 'tab' => 'forms']))
        ->patch(route('sites.forms.update', [$site, $second]), ['form_id' => '1'])
        ->assertRedirect()
        ->assertSessionHas('status_error');

    expect($second->fresh()->form_id)->toBe('2');

    // Saving a test with its own unchanged form ID still works.
    $this->actingAs($this->admin)
        ->patch(route('sites.forms.update', [$site, $first]), ['form_id' => '1', 'frequency' => 'weekly'])
        ->assertSessionHas('status');
    expect($first->fresh()->frequency)->toBe('weekly');
});
