<?php

use App\Models\Site;
use App\Services\HostingProvider\UnavailableHostingProvider;
use Modules\Core\Contracts\HostingProvider;

it('degrades to an inert provider when a site\'s hosting module is not registered', function () {
    $site = Site::factory()->make(['hosting_provider' => 'retiredhost']);

    $host = $site->host();

    expect($host)->toBeInstanceOf(UnavailableHostingProvider::class)
        ->and($host->supports(HostingProvider::CAP_PERFORMANCE_SCAN))->toBeFalse()
        ->and($host->supports(HostingProvider::CAP_COMPANION))->toBeFalse()
        ->and($host->commandRunner())->toBeNull()
        ->and($host->label())->toContain('module disabled');
});

it('does not abort the performance-scan run on a site whose hosting module is disabled', function () {
    Site::factory()->create([
        'hosting_provider' => 'retiredhost',
        'care_plan_enabled' => true,
        'is_wordpress' => true,
    ]);

    $this->artisan('clockwork:run-performance-scans', ['--host-reports' => true])
        ->assertSuccessful();
});
