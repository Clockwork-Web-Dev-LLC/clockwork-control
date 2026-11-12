<?php

use App\Models\Server;
use App\Models\ServerMetric;
use App\Services\Chat\ChatNotifier;
use App\Services\CloudProvider\CloudProviderRegistry;
use Illuminate\Support\Facades\Http;
use Modules\Core\Contracts\ReportsInstanceStates;
use Modules\DigitalOcean\DigitalOceanCloudProvider;
use Modules\Vultr\VultrCloudProvider;
use Tests\Fixtures\FakeCloudProviderForPollServersTest;

/**
 * A cloud-provider double that also reports instance states.
 *
 * @param  array<string, string>|null  $states
 */
function pollStateProvider(?array $states): FakeCloudProviderForPollServersTest
{
    return new class('vultr', ['cpu_pct' => 5.0, 'memory_pct' => null, 'disk_pct' => null, 'load_1' => null], $states) extends FakeCloudProviderForPollServersTest implements ReportsInstanceStates
    {
        public function __construct(string $id, array $metrics, private readonly ?array $states)
        {
            parent::__construct($id, $metrics);
        }

        public function instanceStates(): ?array
        {
            return $this->states;
        }
    };
}

function pollStateRegistry(FakeCloudProviderForPollServersTest $provider): void
{
    test()->mock(CloudProviderRegistry::class, function ($mock) use ($provider) {
        $mock->shouldReceive('all')->andReturn([$provider]);
        $mock->shouldReceive('resolve')->andReturn($provider);
    });
}

describe('clockwork:poll-servers instance states', function () {
    it('alerts once when an instance is suspended at the provider, and again when it runs', function () {
        $server = Server::factory()->create(['name' => 'web-a', 'provider' => 'vultr', 'provider_id' => 'inst-1', 'status' => Server::STATUS_GREEN]);
        $messages = new ArrayObject;
        $chat = Mockery::mock(ChatNotifier::class);
        $chat->shouldReceive('send')->andReturnUsing(function (string $m) use ($messages) {
            $messages[] = $m;

            return true;
        });
        app()->instance(ChatNotifier::class, $chat);

        pollStateRegistry(pollStateProvider(['inst-1' => ReportsInstanceStates::STATE_SUSPENDED]));
        $this->artisan('clockwork:poll-servers')->assertSuccessful();
        $this->artisan('clockwork:poll-servers')->assertSuccessful();

        expect($server->fresh()->status)->toBe(Server::STATUS_UNKNOWN)
            ->and($server->fresh()->provider_state)->toBe('suspended')
            ->and(ServerMetric::count())->toBe(0)
            ->and($messages)->toHaveCount(1)
            ->and($messages[0])->toContain('suspended');

        pollStateRegistry(pollStateProvider(['inst-1' => ReportsInstanceStates::STATE_RUNNING]));
        $this->artisan('clockwork:poll-servers')->assertSuccessful();

        expect($server->fresh()->provider_state)->toBeNull()
            ->and($messages)->toHaveCount(2)
            ->and($messages[1])->toContain('running again');
    });
});

it('maps Vultr instance status, power and lock state', function () {
    config(['clockwork.vultr.api_key' => 'test-key']);
    Http::fake([
        'api.vultr.com/v2/instances*' => Http::response(['instances' => [
            ['id' => 'a', 'status' => 'active', 'power_status' => 'running', 'server_status' => 'ok'],
            ['id' => 'b', 'status' => 'suspended', 'power_status' => 'running', 'server_status' => 'ok'],
            ['id' => 'c', 'status' => 'active', 'power_status' => 'stopped', 'server_status' => 'ok'],
            ['id' => 'd', 'status' => 'active', 'power_status' => 'running', 'server_status' => 'locked'],
            ['id' => 'e', 'status' => 'pending', 'power_status' => 'running', 'server_status' => 'installingbooting'],
        ], 'meta' => ['links' => ['next' => '']]], 200),
    ]);

    expect(app(VultrCloudProvider::class)->instanceStates())->toBe([
        'a' => 'running', 'b' => 'suspended', 'c' => 'off', 'd' => 'locked', 'e' => 'transitional',
    ]);
});

it('treats an empty instance listing as unknown rather than every server deleted', function () {
    config(['clockwork.vultr.api_key' => 'test-key', 'clockwork.digitalocean.token' => 'do-token']);
    Http::fake([
        'api.vultr.com/v2/instances*' => Http::response(['instances' => [], 'meta' => ['links' => ['next' => '']]], 200),
        'api.digitalocean.com/v2/droplets*' => Http::response(['droplets' => [], 'links' => [], 'meta' => ['total' => 0]], 200),
    ]);

    expect(app(VultrCloudProvider::class)->aliveProviderIds())->toBeNull()
        ->and(app(VultrCloudProvider::class)->instanceStates())->toBeNull()
        ->and(app(DigitalOceanCloudProvider::class)->aliveProviderIds())->toBeNull();
});
