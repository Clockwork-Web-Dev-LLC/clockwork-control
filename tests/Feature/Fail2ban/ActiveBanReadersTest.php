<?php

use App\Models\BlockedIp;
use App\Models\Site;
use App\Models\User;
use App\Services\Stats\WeirdStatsAggregator;
use Illuminate\Support\Facades\View;

/*
| fail2ban releases a ban on its own when the jail bantime runs out, so a
| row that was never unbanned but is past expires_at no longer blocks
| anyone. Every "currently banned" count must go through BlockedIp::active().
*/

/**
 * One active, one expired and one lifted ban on a fresh site.
 */
function seedActiveBanReaderRows(): Site
{
    $site = Site::factory()->create();
    BlockedIp::factory()->create(['site_id' => $site->id, 'server_id' => $site->server_id, 'ip' => '192.0.2.10']);
    BlockedIp::factory()->expired()->create(['site_id' => $site->id, 'server_id' => $site->server_id, 'ip' => '192.0.2.11']);
    BlockedIp::factory()->unbanned()->create(['site_id' => $site->id, 'server_id' => $site->server_id, 'ip' => '192.0.2.12']);

    return $site;
}

it('counts only bans still in force in the site header and bans tab', function () {
    $site = seedActiveBanReaderRows();

    $response = $this->actingAs(User::factory()->create())
        ->get(route('sites.show', ['site' => $site, 'tab' => 'bans']))
        ->assertOk()
        ->assertViewHas('bansCount', 1);

    expect($response->viewData('bannedIps')->pluck('ip')->all())->toBe(['192.0.2.10']);
});

it('counts only bans still in force in the nav badge', function () {
    seedActiveBanReaderRows();

    // The badge is shared by a layouts.app view composer; a second composer
    // registered after it sees what it set.
    $seen = null;
    View::composer('layouts.app', function ($view) use (&$seen) {
        $seen = $view->getData()['activeBansCount'] ?? null;
    });

    $this->actingAs(User::factory()->create())
        ->get(route('issues.index'))
        ->assertOk();

    expect($seen)->toBe(1);
});

it('counts only bans still in force in the Weird Stats tile', function () {
    seedActiveBanReaderRows();

    expect(app(WeirdStatsAggregator::class)->summaryTiles()['active_bans'])->toBe(1);
});
