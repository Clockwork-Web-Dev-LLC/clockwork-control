<?php

use App\Models\Server;
use App\Models\User;
use App\Services\Servers\ServerUpdater;
use App\Services\Ssh\SshClient;
use Tests\Fixtures\FakeSsh2;

/*
| A reboot time must be a real time of day. The bulk queue and both
| ServerUpdater reboot paths used to accept any \d{1,2}:\d{2}, so 99:99
| reached shutdown(8) on the server.
*/

it('rejects an impossible reboot time when bulk-queueing updates', function (string $time) {
    $server = Server::factory()->create(['clockwork_jail_provisioned_at' => now(), 'update_status' => null]);

    $this->actingAs(User::factory()->create())
        ->post(route('operations.server-updates.queueBulk'), [
            'server_ids' => [$server->id],
            'reboot_at' => $time,
        ])
        ->assertSessionHasErrors('reboot_at');

    expect($server->fresh()->update_status)->toBeNull();
})->with(['99:99', '24:00', '12:60']);

it('refuses to schedule a reboot at an impossible time without connecting', function () {
    $this->mock(SshClient::class)->shouldNotReceive('connect');

    $result = app(ServerUpdater::class)->reboot(Server::factory()->create(), '99:99');

    expect($result['ok'])->toBeFalse()
        ->and($result['message'])->toContain('Invalid time format');
});

it('never passes an impossible reboot time to the update script', function () {
    $session = new FakeSsh2;
    $this->mock(SshClient::class)->shouldReceive('connect')->andReturn($session);

    app(ServerUpdater::class)->update(Server::factory()->create(['ssh_password' => 'pw-fixture']), '99:99');

    expect(implode("\n", array_merge($session->commands, $session->stdinWrites)))->not->toContain('99:99');
});

it('still accepts a valid reboot time', function () {
    expect(preg_match(ServerUpdater::REBOOT_TIME_PATTERN, '03:00'))->toBe(1)
        ->and(preg_match(ServerUpdater::REBOOT_TIME_PATTERN, '23:59'))->toBe(1)
        ->and(preg_match(ServerUpdater::REBOOT_TIME_PATTERN, '7:05'))->toBe(1);
});
