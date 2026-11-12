<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Modules\Core\InstalledModule;
use Modules\Core\ModuleStateResolver;

function disableModuleForScanTest(string $id): void
{
    InstalledModule::updateOrCreate(['module_id' => $id], ['name' => $id, 'enabled' => false, 'status' => 'active']);
    app(ModuleStateResolver::class)->flush();
}

it('does not run Sucuri scans while the Sucuri module is disabled', function () {
    Http::fake();
    Site::factory()->create(['domain' => 'sucuri-off.example.com']);
    disableModuleForScanTest('sucuri');

    $this->artisan('clockwork:scan-sitecheck')->assertSuccessful()->expectsOutputToContain('disabled');

    Http::assertNothingSent();
});

it('does not spend GTmetrix credits while the GTmetrix module is disabled', function () {
    config(['clockwork.gtmetrix.api_key' => 'gt-key', 'clockwork.psi.api_key' => '']);
    Http::fake();
    Site::factory()->create(['domain' => 'gt-off.example.com', 'care_plan_enabled' => true]);
    disableModuleForScanTest('gtmetrix');

    $this->artisan('clockwork:run-performance-scans', ['--site' => 'gt-off.example.com'])->assertFailed();

    Http::assertNothingSent();
});

it('does not memoize a failed module-state read', function () {
    $resolver = new class extends ModuleStateResolver
    {
        public int $reads = 0;

        protected function loadState(): ?array
        {
            $this->reads++;

            return $this->reads === 1 ? null : ['feedback' => false];
        }
    };

    expect($resolver->isEnabled('feedback'))->toBeTrue()   // DB unreachable: fail open once
        ->and($resolver->isEnabled('feedback'))->toBeFalse(); // re-read, real state
});

it('asks queue workers to restart when a module is toggled', function () {
    Cache::forget('illuminate:queue:restart');
    InstalledModule::updateOrCreate(['module_id' => 'feedback'], ['name' => 'Feedback', 'enabled' => true, 'status' => 'active']);

    $this->actingAs(User::factory()->create())
        ->postJson(route('settings.modules.toggle'), ['module' => 'feedback', 'enabled' => false])
        ->assertOk();

    expect(Cache::get('illuminate:queue:restart'))->not->toBeNull();
});
