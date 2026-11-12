<?php

use App\Models\Site;
use App\Models\User;

it('drops catch-all and malformed CIDRs from per-site Gatekeeper overrides', function () {
    $site = Site::factory()->create(['gatekeeper_settings' => null]);

    $this->actingAs(User::factory()->create())
        ->patch(route('sites.gatekeeper.update', $site), [
            'enabled' => '1',
            'threshold' => 5,
            'ignore_cidrs' => "0.0.0.0/0\n::/0\nnot-a-cidr/16\n10.0.0.0/4\n192.0.2.0/24\n2001:db8::/32\n198.51.100.7/abc",
        ])
        ->assertRedirect();

    expect($site->fresh()->gatekeeper_settings['ignore_cidrs'])->toBe(['192.0.2.0/24', '2001:db8::/32']);
});
