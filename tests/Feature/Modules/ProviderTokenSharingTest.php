<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Modules\Azure\AzureClient;
use Modules\Cloudways\CloudwaysClient;
use Tests\Fixtures\AzureFixtures;

it('reuses one Azure token across client instances', function () {
    config([
        'clockwork.azure.tenant_id' => 'test-tenant',
        'clockwork.azure.client_id' => 'test-client',
        'clockwork.azure.client_secret' => 'test-secret',
        'clockwork.azure.subscription_id' => 'test-sub',
    ]);
    Http::fake(['login.microsoftonline.com/*' => Http::response(AzureFixtures::oauthToken())]);

    expect((new AzureClient)->token())->toBe('fake-azure-bearer-token')
        ->and((new AzureClient)->token())->toBe('fake-azure-bearer-token');

    expect(count(Http::recorded(fn (Request $r) => str_contains($r->url(), 'oauth2'))))->toBe(1);
});

it('reuses one Cloudways token across client instances, but not across credentials', function () {
    Http::fake(['*oauth/access_token' => Http::response(['access_token' => 'cw-token', 'expires_in' => 3600])]);

    (new CloudwaysClient(apiKey: 'k1', email: 'ops@example.com'))->token();
    (new CloudwaysClient(apiKey: 'k1', email: 'ops@example.com'))->token();
    (new CloudwaysClient(apiKey: 'k2', email: 'ops@example.com'))->token();

    expect(count(Http::recorded()))->toBe(2);
});
