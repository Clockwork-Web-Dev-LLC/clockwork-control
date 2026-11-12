<?php

use App\Models\Server;
use App\Models\User;
use App\Services\Ssh\SshClient;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RendersAuthenticatedPages;

uses(RendersAuthenticatedPages::class);

/*
|--------------------------------------------------------------------------
| ServerCredentialsController
|--------------------------------------------------------------------------
|
| ssh_password / ssh_private_key are `encrypted` casts on Server (see
| app/Models/Server.php). Every "persists" assertion below reads the raw DB
| column via DB::table('servers') (bypassing the cast) to confirm the
| stored value is NOT the plaintext, in addition to asserting the decrypted
| value read back through the model is correct.
|
| SshClient is a real network/SSH client (phpseclib3 under the hood) — every
| action that still calls it (test() and the single-server update() verify)
| mocks it here. Fleet-wide bulkUpdate()/feedApply() only persist credentials.
*/

beforeEach(function () {
    $this->mockIssueCounterZero();
});

it('requires authentication', function () {
    $this->get(route('servers.credentials.bulk'))->assertRedirect(route('login'));
});

describe('bulk (GET /servers/credentials)', function () {
    it('renders the bulk credentials page listing non-ignored servers', function () {
        Server::factory()->create(['name' => 'web-test1.example.com', 'is_ignored' => false]);
        Server::factory()->create(['name' => 'ignored-box.example.com', 'is_ignored' => true]);

        $response = $this->actingAs(User::factory()->create())->get(route('servers.credentials.bulk'));

        $response->assertOk();
        $response->assertSee('web-test1.example.com');
        $response->assertDontSee('ignored-box.example.com');
        // Operations workspace: dedicated operations tabs must render.
        $response->assertSee('Capacity')->assertSee('SSH Credentials')->assertDontSee('Fleet & Branding');
    });
});

describe('bulkUpdate (POST /servers/credentials)', function () {
    it('sets the password on each server, defaults the SSH user, and persists the password encrypted', function () {
        $server = Server::factory()->create(['ssh_user' => '', 'ssh_password' => null]);

        $response = $this->actingAs(User::factory()->create())->post(route('servers.credentials.bulkUpdate'), [
            'passwords' => [
                $server->id => 'super-secret-pw-1',
            ],
        ]);

        $response->assertRedirect(route('servers.credentials.bulk'));
        $response->assertSessionHas('status', function ($status) {
            return str_contains($status, 'Updated SSH credentials on 1 server(s)');
        });

        $fresh = $server->fresh();
        expect($fresh->ssh_password)->toBe('super-secret-pw-1');
        expect($fresh->ssh_user)->toBe((string) config('clockwork.ssh.default_user'));

        $rawPassword = DB::table('servers')->where('id', $server->id)->value('ssh_password');
        expect($rawPassword)->not->toBe('super-secret-pw-1');
        expect($rawPassword)->not->toBeNull();
    });

    it('saves the password without a live SSH verify so a fleet submit cannot time out', function () {
        $server = Server::factory()->create(['ssh_user' => 'clockwork-deploy']);

        $response = $this->actingAs(User::factory()->create())->post(route('servers.credentials.bulkUpdate'), [
            'passwords' => [$server->id => 'another-pw'],
        ]);

        $response->assertSessionHas('status', function ($status) {
            return str_contains($status, 'Updated SSH credentials on 1 server(s)');
        });
        expect($server->fresh()->ssh_password)->toBe('another-pw');
    });

    it('skips servers with an empty or missing password entry', function () {
        $server = Server::factory()->create(['ssh_password' => null]);

        $response = $this->actingAs(User::factory()->create())->post(route('servers.credentials.bulkUpdate'), [
            'passwords' => [$server->id => ''],
        ]);

        $response->assertSessionHas('status', 'No passwords submitted.');
        expect($server->fresh()->ssh_password)->toBeNull();
    });
});

describe('edit (GET /servers/{server}/edit)', function () {
    it('renders the credentials edit form for the server', function () {
        $server = Server::factory()->create(['name' => 'web-test2.example.com']);

        $response = $this->actingAs(User::factory()->create())->get(route('servers.credentials.edit', $server));

        $response->assertOk();
        $response->assertSee($server->hostname);
    });

    it('never echoes the stored password into the edit form', function () {
        $server = Server::factory()->create([
            'name' => 'secret-test.example.com',
            'ssh_password' => 'super-secret-password-123',
        ]);

        $response = $this->actingAs(User::factory()->create())->get(route('servers.credentials.edit', $server));

        $response->assertOk();
        $response->assertDontSee('super-secret-password-123', false);
        $response->assertSee('Password stored');
        $response->assertSee('leave empty to keep');
    });
});

describe('secrets in flashed old input', function () {
    it('does not flash the SSH password back to the session when validation fails', function () {
        $server = Server::factory()->create();

        $this->actingAs(User::factory()->create())
            ->from(route('servers.credentials.edit', $server))
            ->patch(route('servers.credentials.update', $server), [
                'ssh_user' => 'not a valid user!',
                'ssh_port' => 22,
                'ssh_password' => 'typed-secret-value',
            ])
            ->assertSessionHasErrors('ssh_user');

        expect(session('_old_input'))->toHaveKey('ssh_port')
            ->not->toHaveKey('ssh_password');
    });

    it('strips run-time secret field names a static list cannot name', function () {
        $server = Server::factory()->create();

        // Any failing validation flashes all input; these names stand in for
        // the integration forms' generated field names.
        $this->actingAs(User::factory()->create())
            ->from(route('servers.credentials.edit', $server))
            ->patch(route('servers.credentials.update', $server), [
                'ssh_user' => '',
                'ssh_port' => 22,
                'cred_api_token' => 'tok-1',
                'value_digitalocean_token' => 'tok-2',
                'passwords' => [$server->id => 'pw-3'],
                'webhook_secret' => 'sec-4',
                'uptime_require_keyword' => 'Welcome',
            ]);

        $old = session('_old_input');
        expect($old)->toHaveKey('uptime_require_keyword')
            ->not->toHaveKey('cred_api_token')
            ->not->toHaveKey('value_digitalocean_token')
            ->not->toHaveKey('passwords')
            ->not->toHaveKey('webhook_secret');
    });
});

describe('update (PATCH /servers/{server}/credentials)', function () {
    it('keeps the stored password and its age when the password field is left blank', function () {
        $updatedAt = now()->subDays(120)->startOfSecond();
        $server = Server::factory()->create([
            'ssh_user' => 'clockwork-deploy',
            'ssh_port' => 22,
            'ssh_password' => 'old-password',
            'ssh_password_updated_at' => $updatedAt,
        ]);
        $this->mock(SshClient::class)->shouldReceive('test')->andReturn(['ok' => true, 'message' => 'ok']);

        $this->actingAs(User::factory()->create())
            ->patch(route('servers.credentials.update', $server), [
                'ssh_user' => 'clockwork-deploy',
                'ssh_port' => 2222,
                'ssh_password' => '',
            ])
            ->assertRedirect();

        $fresh = $server->fresh();
        expect($fresh->ssh_password)->toBe('old-password');
        expect($fresh->ssh_port)->toBe(2222);
        expect($fresh->ssh_password_updated_at->equalTo($updatedAt))->toBeTrue();
    });

    it('does not restart the password-age clock when the same password is resubmitted', function () {
        $updatedAt = now()->subDays(120)->startOfSecond();
        $server = Server::factory()->create([
            'ssh_password' => 'old-password',
            'ssh_password_updated_at' => $updatedAt,
        ]);
        $this->mock(SshClient::class)->shouldReceive('test')->andReturn(['ok' => true, 'message' => 'ok']);

        $this->actingAs(User::factory()->create())
            ->patch(route('servers.credentials.update', $server), [
                'ssh_user' => $server->ssh_user ?: 'root',
                'ssh_port' => $server->ssh_port ?: 22,
                'ssh_password' => 'old-password',
            ]);

        expect($server->fresh()->ssh_password_updated_at->equalTo($updatedAt))->toBeTrue();
    });

    it('updates user/port/password, verifies over SSH, and persists the password encrypted', function () {
        $server = Server::factory()->create([
            'ssh_user' => 'clockwork-deploy',
            'ssh_port' => 22,
            'ssh_password' => 'old-password',
        ]);

        $this->mock(SshClient::class)
            ->shouldReceive('test')
            ->once()
            ->withArgs(fn (Server $s) => $s->is($server))
            ->andReturn(['ok' => true, 'message' => 'Connected.']);

        $response = $this->actingAs(User::factory()->create())->patch(route('servers.credentials.update', $server), [
            'ssh_user' => 'deploy',
            'ssh_port' => 2222,
            'ssh_password' => 'new-strong-password',
        ]);

        $response->assertRedirect(route('servers.show', $server));
        $response->assertSessionHas('status', 'Credentials updated. SSH verified.');

        $fresh = $server->fresh();
        expect($fresh->ssh_user)->toBe('deploy');
        expect($fresh->ssh_port)->toBe(2222);
        expect($fresh->ssh_password)->toBe('new-strong-password');

        $rawPassword = DB::table('servers')->where('id', $server->id)->value('ssh_password');
        expect($rawPassword)->not->toBe('new-strong-password');
    });

    it('flashes status_error (not status) when the SSH test fails, even though credentials still saved', function () {
        $server = Server::factory()->create([
            'ssh_user' => 'clockwork-deploy',
            'ssh_port' => 22,
            'ssh_password' => 'old-password',
        ]);

        $this->mock(SshClient::class)
            ->shouldReceive('test')
            ->once()
            ->withArgs(fn (Server $s) => $s->is($server))
            ->andReturn(['ok' => false, 'message' => 'password rejected (server may have PasswordAuthentication disabled)']);

        $response = $this->actingAs(User::factory()->create())->patch(route('servers.credentials.update', $server), [
            'ssh_user' => 'deploy',
            'ssh_port' => 2222,
            'ssh_password' => 'new-strong-password',
        ]);

        $response->assertRedirect(route('servers.show', $server));
        $response->assertSessionHas('status_error', 'Credentials updated. SSH test failed: password rejected (server may have PasswordAuthentication disabled)');
        $response->assertSessionMissing('status');

        // The password is still saved even though the test failed — this
        // flash is reporting SSH reachability, not whether the save itself
        // succeeded.
        expect($server->fresh()->ssh_password)->toBe('new-strong-password');
    });

    it('clears the stored password when clear_password is set, without calling SSH', function () {
        $server = Server::factory()->create([
            'ssh_user' => 'clockwork-deploy',
            'ssh_port' => 22,
            'ssh_password' => 'old-password',
        ]);

        $this->mock(SshClient::class)->shouldNotReceive('test');

        $response = $this->actingAs(User::factory()->create())->patch(route('servers.credentials.update', $server), [
            'ssh_user' => 'clockwork-deploy',
            'ssh_port' => 22,
            'clear_password' => true,
        ]);

        $response->assertSessionHas('status', 'Credentials updated.');
        expect($server->fresh()->ssh_password)->toBeNull();
    });

    it('rejects the update when ssh_user is missing', function () {
        $server = Server::factory()->create(['ssh_user' => 'clockwork-deploy', 'ssh_port' => 22]);

        $this->mock(SshClient::class)->shouldNotReceive('test');

        $response = $this->actingAs(User::factory()->create())->patch(route('servers.credentials.update', $server), [
            'ssh_port' => 22,
        ]);

        $response->assertSessionHasErrors('ssh_user');
        expect($server->fresh()->ssh_user)->toBe('clockwork-deploy');
    });

    it('rejects the update when ssh_port is out of range', function () {
        $server = Server::factory()->create(['ssh_user' => 'clockwork-deploy', 'ssh_port' => 22]);

        $this->mock(SshClient::class)->shouldNotReceive('test');

        $response = $this->actingAs(User::factory()->create())->patch(route('servers.credentials.update', $server), [
            'ssh_user' => 'clockwork-deploy',
            'ssh_port' => 70000,
        ]);

        $response->assertSessionHasErrors('ssh_port');
        expect($server->fresh()->ssh_port)->toBe(22);
    });
});

describe('test (POST /servers/{server}/test)', function () {
    it('returns the SshClient::test() result as JSON', function () {
        $server = Server::factory()->create();

        $this->mock(SshClient::class)
            ->shouldReceive('test')
            ->once()
            ->withArgs(fn (Server $s) => $s->is($server))
            ->andReturn(['ok' => true, 'message' => 'Connected as clockwork-deploy on web-test1.', 'whoami' => 'clockwork-deploy']);

        $response = $this->actingAs(User::factory()->create())->post(route('servers.test', $server));

        $response->assertOk();
        $response->assertJson([
            'ok' => true,
            'message' => 'Connected as clockwork-deploy on web-test1.',
            'whoami' => 'clockwork-deploy',
        ]);
    });
});

describe('feed (GET /servers/credentials/feed)', function () {
    it('renders the empty feed-paste form', function () {
        $response = $this->actingAs(User::factory()->create())->get(route('servers.credentials.feed'));

        $response->assertOk();
        $response->assertSee('Paste credentials feed');
    });
});

describe('feedParse (POST /servers/credentials/feed)', function () {
    it('parses a feed block and matches it to an existing server by hostname', function () {
        $server = Server::factory()->create([
            'name' => 'srv50.example.com',
            'hostname' => '198.51.100.50',
            'ssh_user' => 'deploy',
        ]);

        $feed = <<<'FEED'
        srv50.example.com
        198.51.100.50
        ssh deploy@198.51.100.50
        pasted-password-value
        FEED;

        $response = $this->actingAs(User::factory()->create())->post(route('servers.credentials.feedParse'), [
            'feed' => $feed,
        ]);

        $response->assertOk();
        $response->assertSee('srv50.example.com');
        $response->assertSee('Matched');

        // feedParse() only parses + previews — it must not touch the DB.
        expect($server->fresh()->ssh_password)->toBeNull();
    });

    it('fails validation when the feed field is missing', function () {
        $this->actingAs(User::factory()->create())->post(route('servers.credentials.feedParse'), [])
            ->assertSessionHasErrors('feed');
    });
});

describe('feedApply (POST /servers/credentials/feed/apply)', function () {
    it('applies a matched entry to an existing server and persists the password encrypted', function () {
        $server = Server::factory()->create([
            'ssh_user' => 'clockwork-deploy',
            'ssh_port' => 22,
            'ssh_password' => null,
        ]);

        $response = $this->actingAs(User::factory()->create())->post(route('servers.credentials.feedApply'), [
            'entries' => [
                [
                    'apply' => '1',
                    'server_id' => $server->id,
                    'password' => 'feed-applied-password',
                    'user' => 'clockwork-deploy',
                    'port' => 22,
                ],
            ],
        ]);

        $response->assertRedirect(route('servers.credentials.bulk'));
        $response->assertSessionHas('status', function ($status) {
            return str_contains($status, 'Updated credentials on 1 server(s)');
        });

        $fresh = $server->fresh();
        expect($fresh->ssh_password)->toBe('feed-applied-password');

        $rawPassword = DB::table('servers')->where('id', $server->id)->value('ssh_password');
        expect($rawPassword)->not->toBe('feed-applied-password');
    });

    it('creates a new server for an unmatched entry without a live SSH verify', function () {
        $response = $this->actingAs(User::factory()->create())->post(route('servers.credentials.feedApply'), [
            'entries' => [
                [
                    'apply' => '1',
                    'name' => 'web-test9.example.com',
                    'ip' => '203.0.113.99',
                    'user' => 'clockwork-deploy',
                    'port' => 22,
                    'password' => 'brand-new-password',
                ],
            ],
        ]);

        $response->assertSessionHas('status', function ($status) {
            return str_contains($status, 'Created 1 new server(s)');
        });

        $created = Server::query()->where('hostname', '203.0.113.99')->firstOrFail();
        expect($created->name)->toBe('web-test9.example.com');
        expect($created->ssh_password)->toBe('brand-new-password');
        expect($created->status)->toBe(Server::STATUS_UNKNOWN);
    });

    it('skips an unmatched entry missing required create fields, never creating a server or calling SSH', function () {
        $this->mock(SshClient::class)->shouldNotReceive('test');

        $response = $this->actingAs(User::factory()->create())->post(route('servers.credentials.feedApply'), [
            'entries' => [
                [
                    'apply' => '1',
                    'name' => '',
                    'ip' => '203.0.113.100',
                    'user' => 'clockwork-deploy',
                ],
            ],
        ]);

        $response->assertSessionHas('status', 'No changes. Skipped 1.');
        expect(Server::query()->where('hostname', '203.0.113.100')->exists())->toBeFalse();
    });
});

it('encrypts the session payload unless SESSION_ENCRYPT turns it off', function () {
    expect(config('session.encrypt'))->toBeTrue();
});
