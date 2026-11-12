<?php

namespace Tests\Feature\Console;

use App\Models\ActionLog;
use App\Models\Site;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
|--------------------------------------------------------------------------
| Behavioral coverage for clockwork:rotate-companion-secret
|--------------------------------------------------------------------------
|
| Unlike InstallCompanion/InstallLlar, this command instantiates
| ClockworkCompanionClient directly with `new` rather than resolving it
| through the container — so it can't be swapped out with $this->mock().
| The real mockable boundary is the HTTP call itself, faked here exactly
| like ClockworkCompanionClient's own signing tests
| (tests/Feature/Companion/CompanionHmacAuthTest.php) do it. This is real
| data-mutation behavior (sites.companion_secret + action_logs), so these
| assert actual DB state rather than just "didn't throw".
*/

const ROTATED_SECRET_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const ROTATED_SECRET_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

describe('clockwork:rotate-companion-secret — argument validation', function () {
    it('fails when neither --site nor --all is given', function () {
        $this->artisan('clockwork:rotate-companion-secret')->assertFailed();
    });

    it('warns and exits successfully when no Companion-installed site matches', function () {
        $this->artisan('clockwork:rotate-companion-secret', ['--site' => 'nope.example'])
            ->assertSuccessful()
            ->expectsOutputToContain('No matching Companion-installed sites.');
    });
});

describe('clockwork:rotate-companion-secret — successful rotation', function () {
    it('persists the new secret and records an ok action log entry', function () {
        $site = Site::factory()->withCompanionInstalled()->create(['companion_secret' => 'old-secret-value']);
        $oldSecret = $site->companion_secret;

        Http::fake([
            "https://{$site->domain}/wp-json/clockwork/v1/secret/rotate*" => Http::response(
                ['secret' => ROTATED_SECRET_B, 'rotated_at' => now()->toIso8601String()],
                200,
                ['Content-Type' => 'application/json'],
            ),
            "https://{$site->domain}/wp-json/clockwork/v1/action-log/append*" => Http::response(['ok' => true], 200),
            "https://{$site->domain}/wp-json/clockwork/v1/health*" => Http::response(['ok' => true], 200),
        ]);

        $this->artisan('clockwork:rotate-companion-secret', ['--site' => $site->domain])
            ->assertSuccessful();

        $site->refresh();
        expect($site->companion_secret)->toBe(ROTATED_SECRET_B)
            ->and($site->companion_secret)->not->toBe($oldSecret);

        $log = ActionLog::query()
            ->where('site_id', $site->id)
            ->where('action_type', ActionLog::TYPE_COMPANION_SECRET_ROTATED)
            ->first();
        expect($log)->not->toBeNull()->and($log->ok)->toBeTrue();
    });

    it('--all rotates every Companion-installed site', function () {
        $siteA = Site::factory()->withCompanionInstalled()->create();
        $siteB = Site::factory()->withCompanionInstalled()->create();
        $notInstalled = Site::factory()->create(['companion_installed' => false, 'companion_secret' => null]);

        Http::fake([
            '*/wp-json/clockwork/v1/secret/rotate' => Http::response(
                ['secret' => ROTATED_SECRET_A, 'rotated_at' => now()->toIso8601String()],
                200,
                ['Content-Type' => 'application/json'],
            ),
            '*/wp-json/clockwork/v1/action-log/append' => Http::response(['ok' => true], 200),
            '*/wp-json/clockwork/v1/health*' => Http::response(['ok' => true], 200),
        ]);

        $this->artisan('clockwork:rotate-companion-secret', ['--all' => true])
            ->assertSuccessful()
            ->expectsOutputToContain('Rotated: 2');

        expect($siteA->refresh()->companion_secret)->toBe(ROTATED_SECRET_A)
            ->and($siteB->refresh()->companion_secret)->toBe(ROTATED_SECRET_A)
            ->and($notInstalled->refresh()->companion_secret)->toBeNull();
    });
});

describe('clockwork:rotate-companion-secret — secret_pinned (409)', function () {
    it('counts a pinned site as skipped, leaves its secret untouched and exits SUCCESS', function () {
        $site = Site::factory()->withCompanionInstalled()->create(['companion_secret' => 'pinned-secret']);

        Http::fake([
            "https://{$site->domain}/wp-json/clockwork/v1/secret/rotate*" => Http::response(
                ['code' => 'secret_pinned', 'message' => 'Secret is pinned via wp-config.php constant.'],
                409,
                ['Content-Type' => 'application/json'],
            ),
        ]);

        $this->artisan('clockwork:rotate-companion-secret', ['--site' => $site->domain])
            ->assertSuccessful()
            ->expectsOutputToContain('Skipped: 1 | Failed: 0');

        expect($site->refresh()->companion_secret)->toBe('pinned-secret');
        expect(ActionLog::query()->where('site_id', $site->id)->where('action_type', ActionLog::TYPE_COMPANION_SECRET_ROTATED)->count())->toBe(0);
    });
});

describe('clockwork:rotate-companion-secret — what the site returns', function () {
    it('refuses to store a secret in a format the plugin never generates, and exits FAILURE', function (mixed $returned) {
        $site = Site::factory()->withCompanionInstalled()->create(['companion_secret' => 'old-secret-value']);

        Http::fake([
            "https://{$site->domain}/wp-json/clockwork/v1/secret/rotate*" => Http::response(['ok' => true, 'secret' => $returned], 200),
        ]);

        $this->artisan('clockwork:rotate-companion-secret', ['--site' => $site->domain])
            ->assertFailed()
            ->expectsOutputToContain('invalid_secret_format');

        expect($site->refresh()->companion_secret)->toBe('old-secret-value');
    })->with([
        'too short' => ['abc123'],
        'upper case' => [strtoupper(ROTATED_SECRET_B)],
        'trailing newline' => [ROTATED_SECRET_B."\n"],
        'not a string' => [['nested' => true]],
        'empty' => [''],
    ]);

    it('stores a pending secret, then signs one call with it so the site promotes it', function () {
        $site = Site::factory()->withCompanionInstalled()->create(['companion_secret' => 'old-secret-value']);

        Http::fake([
            "https://{$site->domain}/wp-json/clockwork/v1/secret/rotate*" => Http::response(
                ['ok' => true, 'secret' => ROTATED_SECRET_B, 'rotated_at' => now()->toIso8601String(), 'pending' => true],
                200,
            ),
            "https://{$site->domain}/wp-json/clockwork/v1/health*" => Http::response(['ok' => true], 200),
        ]);

        $this->artisan('clockwork:rotate-companion-secret', ['--site' => $site->domain])
            ->assertSuccessful()
            ->expectsOutputToContain('Rotated: 1');

        expect($site->refresh()->companion_secret)->toBe(ROTATED_SECRET_B);

        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), '/health')) {
                return false;
            }
            $timestamp = $request->header('X-Clockwork-Timestamp')[0];
            $expected = hash_hmac('sha256', "GET\n/wp-json/clockwork/v1/health\n{$timestamp}\n", ROTATED_SECRET_B);

            return $request->header('X-Clockwork-Signature')[0] === $expected;
        });
    });

    it('counts an older Companion without the route (404) as failed', function () {
        $site = Site::factory()->withCompanionInstalled()->create(['companion_secret' => 'old-secret-value']);

        Http::fake([
            '*' => Http::response(['code' => 'rest_no_route', 'message' => 'No route was found.'], 404),
        ]);

        $this->artisan('clockwork:rotate-companion-secret', ['--site' => $site->domain])
            ->assertFailed()
            ->expectsOutputToContain('rest_no_route');

        expect($site->refresh()->companion_secret)->toBe('old-secret-value');
    });

    it('sends the rotation once, even when the 2xx answer is an HTML page', function () {
        $site = Site::factory()->withCompanionInstalled()->create(['companion_secret' => 'old-secret-value']);

        Http::fake(['*' => Http::response('<!DOCTYPE html><html><body>Home</body></html>', 200, ['Content-Type' => 'text/html'])]);

        $this->artisan('clockwork:rotate-companion-secret', ['--site' => $site->domain])->assertFailed();

        Http::assertSentCount(1);
        expect($site->refresh()->companion_secret)->toBe('old-secret-value');
    });
});

describe('clockwork:rotate-companion-secret — transport failure', function () {
    it('leaves the stored secret untouched and exits FAILURE', function () {
        $site = Site::factory()->withCompanionInstalled()->create(['companion_secret' => 'still-old-secret']);

        Http::fake(function () {
            throw new ConnectionException('Connection timed out');
        });

        $this->artisan('clockwork:rotate-companion-secret', ['--site' => $site->domain])
            ->assertFailed();

        expect($site->refresh()->companion_secret)->toBe('still-old-secret');
        expect(ActionLog::query()->where('site_id', $site->id)->count())->toBe(0);
    });
});

describe('clockwork:rotate-companion-secret — --dry-run', function () {
    it('never calls Companion and never mutates the stored secret', function () {
        $site = Site::factory()->withCompanionInstalled()->create(['companion_secret' => 'untouched-secret']);

        Http::fake();

        $this->artisan('clockwork:rotate-companion-secret', ['--site' => $site->domain, '--dry-run' => true])
            ->assertSuccessful()
            ->expectsOutputToContain('Rotated: 1');

        expect($site->refresh()->companion_secret)->toBe('untouched-secret');
        Http::assertNothingSent();
    });
});
