<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Modules\Azure\AzureClient;
use Modules\Azure\AzureCloudProvider;
use Tests\Fixtures\AzureFixtures;

beforeEach(function () {
    config([
        'clockwork.azure.tenant_id' => 'test-tenant',
        'clockwork.azure.client_id' => 'test-client',
        'clockwork.azure.client_secret' => 'test-secret',
        'clockwork.azure.subscription_id' => 'test-sub',
    ]);
});

function azureVm(string $group, string $name): array
{
    return [
        'id' => "/subscriptions/test-sub/resourceGroups/{$group}/providers/Microsoft.Compute/virtualMachines/{$name}",
        'name' => $name,
        'properties' => ['hardwareProfile' => ['vmSize' => 'Standard_B2s']],
    ];
}

function azurePip(string $ip, string $group, string $nic): array
{
    return ['properties' => [
        'ipAddress' => $ip,
        'ipConfiguration' => ['id' => "/subscriptions/test-sub/resourceGroups/{$group}/providers/Microsoft.Network/networkInterfaces/{$nic}/ipConfigurations/ipconfig1"],
    ]];
}

it('keeps api-version and the skip token when following nextLink', function () {
    $next = 'https://management.azure.com/subscriptions/test-sub/providers/Microsoft.Compute/virtualMachines?api-version=2024-03-01&%24skiptoken=PAGE2';
    Http::fake(function (Request $request) use ($next) {
        $url = $request->url();
        if (str_contains($url, 'oauth2')) {
            return Http::response(AzureFixtures::oauthToken());
        }
        if (str_contains($url, 'skiptoken=PAGE2')) {
            return Http::response(['value' => [azureVm('rg-b', 'web2')]]);
        }
        if (str_contains($url, 'virtualMachines')) {
            return Http::response(['value' => [azureVm('rg-a', 'web1')], 'nextLink' => $next]);
        }

        return Http::response(['value' => []]);
    });

    $vms = app(AzureClient::class)->virtualMachines();

    expect(array_column($vms, 'name'))->toBe(['web1', 'web2']);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'skiptoken=PAGE2') && str_contains($r->url(), 'api-version=2024-03-01'));
});

it('matches same-named VMs in different resource groups to the right IP', function () {
    Http::fake(function (Request $request) {
        $url = $request->url();
        if (str_contains($url, 'oauth2')) {
            return Http::response(AzureFixtures::oauthToken());
        }
        if (str_contains($url, 'virtualMachines')) {
            return Http::response(['value' => [azureVm('rg-prod', 'web'), azureVm('rg-staging', 'web')]]);
        }
        if (str_contains($url, 'publicIPAddresses')) {
            return Http::response(['value' => [
                azurePip('203.0.113.10', 'rg-prod', 'web-nic'),
                azurePip('203.0.113.20', 'rg-staging', 'web-nic'),
            ]]);
        }

        return Http::response([], 404);
    });

    $byIp = app(AzureCloudProvider::class)->instancesByIp();

    expect($byIp['203.0.113.10']['id'])->toContain('/resourceGroups/rg-prod/')
        ->and($byIp['203.0.113.20']['id'])->toContain('/resourceGroups/rg-staging/');
});
