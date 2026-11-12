<?php

use App\Services\Gatekeeper\GatekeeperSettingsPusher;
use App\Support\Settings;

/*
| The lockout page's unlock link has no built-in destination: it comes from
| configuration or the Gatekeeper settings, and with neither the plugin is
| told not to render it.
*/

it('has no built-in unlock URL and turns the unlock link off when none is configured', function () {
    config()->set('clockwork.gatekeeper.unlock_url', '');

    $payload = app(GatekeeperSettingsPusher::class)->buildPayload();

    expect($payload['unlock_url'])->toBe('')
        ->and($payload['show_unlock_link'])->toBeFalse();
});

it('uses the configured default unlock URL', function () {
    config()->set('clockwork.gatekeeper.unlock_url', 'https://help.example.com/unlock');

    $payload = app(GatekeeperSettingsPusher::class)->buildPayload();

    expect($payload['unlock_url'])->toBe('https://help.example.com/unlock')
        ->and($payload['show_unlock_link'])->toBeTrue();
});

it('prefers the URL saved on the Gatekeeper settings page', function () {
    config()->set('clockwork.gatekeeper.unlock_url', 'https://help.example.com/unlock');
    app(Settings::class)->put('gatekeeper.unlock_url', 'https://support.example.org/unlock');

    expect(app(GatekeeperSettingsPusher::class)->buildPayload()['unlock_url'])->toBe('https://support.example.org/unlock');
});
