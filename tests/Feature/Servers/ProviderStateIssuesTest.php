<?php

use App\Models\Server;
use App\Models\User;
use App\Support\IssueCategoryConfig;
use App\Support\IssueCounter;

/*
| clockwork:poll-servers records servers.provider_state when the cloud
| provider reports an instance off, suspended or locked. Those servers are
| status=unknown, not red, so they need their own Issues card.
*/

it('counts servers whose instance is off, suspended or locked as an emergency', function () {
    expect(app(IssueCategoryConfig::class)->getLevel('provider_state'))
        ->toBe(IssueCategoryConfig::LEVEL_EMERGENCY);

    Server::factory()->create(['provider_state' => 'suspended', 'status' => Server::STATUS_UNKNOWN]);
    Server::factory()->create(['provider_state' => 'off', 'status' => Server::STATUS_UNKNOWN]);
    Server::factory()->create(['provider_state' => null]);
    Server::factory()->create(['provider_state' => 'locked', 'is_ignored' => true]);

    // Factory servers raise other categories too (no SSH yet), so measure
    // this one by muting it.
    $with = app(IssueCounter::class)->total();
    app(IssueCategoryConfig::class)->setLevel('provider_state', IssueCategoryConfig::LEVEL_OFF);

    expect($with - app(IssueCounter::class)->total())->toBe(2);
});

it('lists them on the Issues page', function () {
    Server::factory()->create(['name' => 'suspended-box', 'provider_state' => 'suspended', 'status' => Server::STATUS_UNKNOWN]);

    $this->actingAs(User::factory()->create())
        ->get(route('issues.index'))
        ->assertOk()
        ->assertSee('section-provider_state')
        ->assertSee('suspended-box');
});

it('treats a server with a GridPane id as GridPane whatever its cloud provider', function () {
    $server = Server::factory()->create([
        'provider' => Server::PROVIDER_DIGITALOCEAN,
        'gridpane_server_id' => '4242',
    ]);

    expect($server->isGridPane())->toBeTrue()
        ->and(Server::factory()->create(['provider' => Server::PROVIDER_DIGITALOCEAN])->isGridPane())->toBeFalse();
});
