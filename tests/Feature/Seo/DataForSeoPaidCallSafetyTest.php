<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\Seo\DataForSeo\DataForSeoClient;
use Modules\Seo\DataForSeo\Feature;
use Modules\Seo\Jobs\SyncSiteGoogleDataJob;
use Modules\Seo\Models\ApiUsage;
use Modules\Seo\Services\GoogleSyncService;
use Tests\Fixtures\DataForSeoFixtures;

beforeEach(function () {
    Http::preventStrayRequests();
    config(['clockwork.seo.dataforseo_login' => 'api-login', 'clockwork.seo.dataforseo_password' => 'api-password']);
    $this->client = app(DataForSeoClient::class);
});

it('never retries a paid call that got a server error', function () {
    Http::fake([DataForSeoFixtures::API => Http::response('upstream hiccup', 502)]);

    $result = $this->client->post('/v3/test/live', [['keywords' => ['plumber']]], Feature::KEYWORDS, 0.02);

    expect($result->ok)->toBeFalse();
    Http::assertSentCount(1);
    expect(ApiUsage::query()->sole()->cost_usd)->toBe(0.0);
});

it('counts a paid call with no answer at its estimate, because it may have been charged', function () {
    Http::fake([DataForSeoFixtures::API => fn () => throw new ConnectionException('cURL error 28: timed out')]);

    $result = $this->client->post('/v3/test/live', [['keywords' => ['plumber']]], Feature::KEYWORDS, 0.05);

    expect($result->ok)->toBeFalse();
    $row = ApiUsage::query()->sole();
    expect($row->cost_usd)->toBe(0.05)
        ->and($row->status)->toBe('error')
        ->and($row->error)->toContain('may have been charged');
});

it('re-queues a brand terms re-pull when a sync for the site is already running', function () {
    Queue::fake();
    $lock = Cache::lock(SyncSiteGoogleDataJob::lockKey(42), 60);
    $lock->get();

    (new SyncSiteGoogleDataJob(42, false, '2025-07-01'))->handle(app(GoogleSyncService::class));

    Queue::assertPushed(SyncSiteGoogleDataJob::class, fn ($job) => $job->siteId === 42 && $job->repullNonbrandedFrom === '2025-07-01');
    $lock->release();
});

it('drops a plain sync when one is already running', function () {
    Queue::fake();
    $lock = Cache::lock(SyncSiteGoogleDataJob::lockKey(43), 60);
    $lock->get();

    (new SyncSiteGoogleDataJob(43))->handle(app(GoogleSyncService::class));

    Queue::assertNothingPushed();
    $lock->release();
});
