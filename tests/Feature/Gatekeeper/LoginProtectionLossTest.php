<?php

namespace Tests\Feature\Gatekeeper;

use App\Models\Site;
use App\Models\User;
use App\Services\Chat\ChatNotifier;
use App\Services\Gatekeeper\GatekeeperSettingsPusher;
use App\Support\IssueCategoryConfig;
use App\Support\IssueCounter;
use App\Support\Settings;
use Illuminate\Support\Facades\Log;

/*
|--------------------------------------------------------------------------
| Login protection lost
|--------------------------------------------------------------------------
|
| A site Control means to protect with Gatekeeper, whose Companion no
| longer advertises the `gatekeeper` capability, and with no other login
| limiter active, has nothing stopping password guessing. The nightly push
| skips it, so this state must be detected and reported, not inferred.
*/

/**
 * A site that has lost login protection: Gatekeeper on by override, the
 * capability gone, and no other limiter.
 */
function lostProtectionSite(array $attrs = []): Site
{
    return Site::factory()->create(array_merge([
        'is_wordpress' => true,
        'companion_installed' => true,
        'companion_secret' => 'test-secret',
        'companion_version' => '9.0.0',
        'companion_capabilities' => ['plugins'],
        'gatekeeper_settings' => ['enabled' => true],
        'llar_enabled' => false,
        'wordfence_enabled' => false,
        'companion_snapshot' => ['plugins' => ['plugins' => []]],
    ], $attrs));
}

describe('Site::withLostLoginProtection()', function () {
    it('flags a site meant to run Gatekeeper whose plugin no longer advertises it', function () {
        $site = lostProtectionSite();

        expect(Site::withLostLoginProtection()->pluck('id')->all())->toBe([$site->id]);
    });

    it('does not flag a site that still advertises the gatekeeper capability', function () {
        lostProtectionSite(['companion_capabilities' => ['gatekeeper', 'plugins']]);

        expect(Site::withLostLoginProtection())->toBeEmpty();
    });

    it('does not flag a site where Gatekeeper is not wanted', function () {
        lostProtectionSite(['gatekeeper_settings' => ['enabled' => false]]);
        lostProtectionSite(['gatekeeper_settings' => null]);

        expect(Site::withLostLoginProtection())->toBeEmpty();
    });

    it('flags an inheriting Companion site once the fleet default turns Gatekeeper on', function () {
        $site = lostProtectionSite(['gatekeeper_settings' => null]);
        app(Settings::class)->put('gatekeeper.enabled', true);

        expect(Site::withLostLoginProtection()->pluck('id')->all())->toBe([$site->id]);
    });

    it('flags a site with Gatekeeper switched on for it whose Companion is gone', function () {
        $site = lostProtectionSite(['companion_installed' => false]);

        expect(Site::withLostLoginProtection()->pluck('id')->all())->toBe([$site->id]);
    });

    it('does not flag a site where LLAR or Wordfence is active', function () {
        lostProtectionSite(['llar_enabled' => true]);
        lostProtectionSite(['wordfence_enabled' => true]);

        expect(Site::withLostLoginProtection())->toBeEmpty();
    });

    it('does not flag a site whose Companion snapshot shows another active login limiter', function () {
        lostProtectionSite(['companion_snapshot' => ['plugins' => ['plugins' => [
            ['slug' => 'loginizer/loginizer.php', 'active' => true],
        ]]]]);

        expect(Site::withLostLoginProtection())->toBeEmpty();
    });

    it('still flags a site where the limiter plugin is installed but inactive', function () {
        $site = lostProtectionSite(['companion_snapshot' => ['plugins' => ['plugins' => [
            ['slug' => 'limit-login-attempts-reloaded/limit-login-attempts-reloaded.php', 'active' => false],
        ]]]]);

        expect(Site::withLostLoginProtection()->pluck('id')->all())->toBe([$site->id]);
    });
});

describe('clockwork:detect-login-protection-loss', function () {
    it('alerts once when a site loses protection, then stays quiet', function () {
        $site = lostProtectionSite();

        $this->mock(ChatNotifier::class, function ($mock) use ($site) {
            $mock->shouldReceive('loginProtectionLost')
                ->once()
                ->withArgs(fn (Site $s, string $reason) => $s->is($site) && str_contains($reason, 'gatekeeper capability'))
                ->andReturn(true);
            $mock->shouldReceive('loginProtectionRestored')->never();
        });

        $this->artisan('clockwork:detect-login-protection-loss')->assertSuccessful();
        expect($site->refresh()->login_protection_lost_at)->not->toBeNull();

        $this->artisan('clockwork:detect-login-protection-loss')->assertSuccessful();
    });

    it('sends a recovery alert and clears the state when protection returns', function () {
        $site = lostProtectionSite(['login_protection_lost_at' => now()->subDays(2)]);
        $site->forceFill(['companion_capabilities' => ['gatekeeper', 'plugins']])->save();

        $this->mock(ChatNotifier::class, function ($mock) use ($site) {
            $mock->shouldReceive('loginProtectionLost')->never();
            $mock->shouldReceive('loginProtectionRestored')
                ->once()
                ->withArgs(fn (Site $s, string $reason, ?int $seconds) => $s->is($site)
                    && $reason === 'Gatekeeper is running again.'
                    && $seconds >= 2 * 86400)
                ->andReturn(true);
        });

        $this->artisan('clockwork:detect-login-protection-loss')->assertSuccessful();

        expect($site->refresh()->login_protection_lost_at)->toBeNull();
    });

    it('changes nothing in dry-run mode', function () {
        $site = lostProtectionSite();

        $this->mock(ChatNotifier::class, function ($mock) {
            $mock->shouldReceive('loginProtectionLost')->never();
            $mock->shouldReceive('loginProtectionRestored')->never();
        });

        $this->artisan('clockwork:detect-login-protection-loss --dry-run')->assertSuccessful();

        expect($site->refresh()->login_protection_lost_at)->toBeNull();
    });
});

describe('Issues: login_protection_lost', function () {
    it('counts lost sites at the pressing level by default', function () {
        expect(app(IssueCategoryConfig::class)->getLevel('login_protection_lost'))
            ->toBe(IssueCategoryConfig::LEVEL_PRESSING);

        lostProtectionSite();
        lostProtectionSite(['companion_capabilities' => ['gatekeeper']]);

        // The factory servers raise other categories too, so measure this
        // one by muting it.
        $with = app(IssueCounter::class)->total();
        app(IssueCategoryConfig::class)->setLevel('login_protection_lost', IssueCategoryConfig::LEVEL_OFF);

        expect($with - app(IssueCounter::class)->total())->toBe(1);
    });
});

describe('Issues page: login_protection_lost', function () {
    it('renders the card with each lost site', function () {
        lostProtectionSite(['domain' => 'unprotected.example']);

        $this->actingAs(User::factory()->create())
            ->get(route('issues.index'))
            ->assertOk()
            ->assertSee('section-login_protection_lost')
            ->assertSee('unprotected.example');
    });
});

describe('Gatekeeper push reports sites it cannot reach', function () {
    it('names each site skipped for a missing capability and logs them', function () {
        Log::spy();
        lostProtectionSite(['domain' => 'nocap.example']);

        $this->mock(GatekeeperSettingsPusher::class, function ($mock) {
            $mock->shouldNotReceive('maybePush');
        });

        $this->artisan('clockwork:push-gatekeeper-settings')
            ->assertSuccessful()
            ->expectsOutputToContain('nocap.example skipped')
            ->expectsOutputToContain('0 synced, 1 skipped (capability missing)');

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx = []) => $msg === 'gatekeeper.push_skipped_missing_capability'
                && ($ctx['sites'] ?? null) === ['nocap.example'])
            ->once();
    });

    it('logs when maybePush is asked to push to a site without the capability', function () {
        Log::spy();
        $site = lostProtectionSite(['domain' => 'nocap2.example']);

        expect(app(GatekeeperSettingsPusher::class)->maybePush($site))->toBeFalse();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx = []) => $msg === 'gatekeeper.push_skipped_missing_capability'
                && ($ctx['domain'] ?? null) === 'nocap2.example')
            ->once();
    });
});
