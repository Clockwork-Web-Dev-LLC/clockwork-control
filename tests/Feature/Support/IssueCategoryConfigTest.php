<?php

use App\Models\Server;
use App\Services\Scheduler\SchedulerHeartbeat;
use App\Support\IssueCategoryConfig;
use App\Support\IssueCounter;
use App\Support\Settings;

describe('IssueCategoryConfig', function () {
    it('provides defaults for all 25 fleet issue categories', function () {
        $config = app(IssueCategoryConfig::class);
        $defaults = $config->defaults();

        expect($defaults)->toBeArray()
            ->toHaveCount(25)
            ->toHaveKeys([
                'down_sites',
                'scheduler_stale',
                'malware',
                'companion_malware',
                'tampering',
                'health',
                'forms_failing',
                'stuck_maintenance',
                'seo-indexability',
                'ssl',
                'hot',
                'domain-expiration',
                'reboot',
                'patches',
                'cf',
                'no_ssh',
                'no_jail',
                'no_db',
                'no_companion',
                'orphans',
                'plugins_outdated',
                'plugins_closed',
                'wp_admins',
                'login_protection_lost',
                'provider_state',
            ]);

        // Verify sensible emergency defaults vs pressing vs routine defaults
        expect($defaults['down_sites'])->toBe(IssueCategoryConfig::LEVEL_EMERGENCY);
        expect($defaults['scheduler_stale'])->toBe(IssueCategoryConfig::LEVEL_EMERGENCY);
        expect($defaults['malware'])->toBe(IssueCategoryConfig::LEVEL_EMERGENCY);
        expect($defaults['health'])->toBe(IssueCategoryConfig::LEVEL_EMERGENCY);

        expect($defaults['hot'])->toBe(IssueCategoryConfig::LEVEL_PRESSING);
        expect($defaults['domain-expiration'])->toBe(IssueCategoryConfig::LEVEL_PRESSING);
        expect($defaults['reboot'])->toBe(IssueCategoryConfig::LEVEL_PRESSING);
        expect($defaults['seo-indexability'])->toBe(IssueCategoryConfig::LEVEL_PRESSING);

        expect($defaults['plugins_outdated'])->toBe(IssueCategoryConfig::LEVEL_NOT_PRESSING);
        expect($defaults['patches'])->toBe(IssueCategoryConfig::LEVEL_NOT_PRESSING);
        expect($defaults['wp_admins'])->toBe(IssueCategoryConfig::LEVEL_NOT_PRESSING);
    });

    it('retrieves effective levels with normalization', function () {
        $config = app(IssueCategoryConfig::class);

        expect($config->getLevel('domain-expiration'))->toBe(IssueCategoryConfig::LEVEL_PRESSING);
        expect($config->getLevel('domain_expiration'))->toBe(IssueCategoryConfig::LEVEL_PRESSING);

        expect($config->getLevel('seo-indexability'))->toBe(IssueCategoryConfig::LEVEL_PRESSING);
        expect($config->getLevel('seo_indexability'))->toBe(IssueCategoryConfig::LEVEL_PRESSING);

        expect($config->isEmergency('down_sites'))->toBeTrue();
        expect($config->isPressing('hot'))->toBeTrue();
        expect($config->isNotPressing('plugins_outdated'))->toBeTrue();
        expect($config->isOff('plugins_outdated'))->toBeFalse();
        expect($config->isUrgent('down_sites'))->toBeTrue();
        expect($config->isUrgent('hot'))->toBeTrue();
        expect($config->isUrgent('plugins_outdated'))->toBeFalse();
    });

    it('persists and updates individual category levels', function () {
        $config = app(IssueCategoryConfig::class);

        $config->setLevel('plugins_outdated', IssueCategoryConfig::LEVEL_OFF);
        expect($config->getLevel('plugins_outdated'))->toBe(IssueCategoryConfig::LEVEL_OFF);
        expect($config->isOff('plugins_outdated'))->toBeTrue();

        $config->setLevel('plugins_outdated', IssueCategoryConfig::LEVEL_EMERGENCY);
        expect($config->getLevel('plugins_outdated'))->toBe(IssueCategoryConfig::LEVEL_EMERGENCY);
        expect($config->isEmergency('plugins_outdated'))->toBeTrue();

        $config->setLevel('plugins_outdated', IssueCategoryConfig::LEVEL_PRESSING);
        expect($config->getLevel('plugins_outdated'))->toBe(IssueCategoryConfig::LEVEL_PRESSING);
        expect($config->isPressing('plugins_outdated'))->toBeTrue();
    });

    it('throws exception on invalid level in setLevel', function () {
        $config = app(IssueCategoryConfig::class);
        $config->setLevel('plugins_outdated', 'bogus_level');
    })->throws(InvalidArgumentException::class);

    it('supports bulk saving and resetting to defaults', function () {
        $config = app(IssueCategoryConfig::class);

        $config->saveLevels([
            'plugins_outdated' => IssueCategoryConfig::LEVEL_OFF,
            'plugins_closed' => IssueCategoryConfig::LEVEL_EMERGENCY,
            'hot' => IssueCategoryConfig::LEVEL_NOT_PRESSING,
        ]);

        expect($config->isOff('plugins_outdated'))->toBeTrue();
        expect($config->isEmergency('plugins_closed'))->toBeTrue();
        expect($config->isNotPressing('hot'))->toBeTrue();

        $config->resetToDefaults();

        expect($config->getLevel('plugins_outdated'))->toBe(IssueCategoryConfig::LEVEL_NOT_PRESSING);
        expect($config->getLevel('plugins_closed'))->toBe(IssueCategoryConfig::LEVEL_PRESSING);
        expect($config->getLevel('hot'))->toBe(IssueCategoryConfig::LEVEL_PRESSING);
    });

    it('integrates with IssueCounter to calculate urgent vs all totals', function () {
        $counter = app(IssueCounter::class);
        $config = app(IssueCategoryConfig::class);

        // Reset config
        $config->resetToDefaults();

        // Stale scheduler is EMERGENCY by default
        app(Settings::class)->put(
            SchedulerHeartbeat::SETTING_HEARTBEAT_AT,
            now()->subMinutes(12)->toIso8601String()
        );

        // Reboot required is PRESSING by default
        Server::factory()->create([
            'is_ignored' => false,
            'reboot_required' => true,
        ]);

        $urgentTotal = $counter->total(); // default: urgent (emergency + pressing)
        $emergencyTotal = $counter->emergencyTotal();
        $pressingTotal = $counter->pressingTotal();
        $allTotal = $counter->total('all'); // all enabled (emergency + pressing + not_pressing)

        expect($urgentTotal)->toBeGreaterThanOrEqual(2);
        expect($emergencyTotal)->toBeGreaterThanOrEqual(1);
        expect($pressingTotal)->toBeGreaterThanOrEqual(1);
        expect($allTotal)->toBeGreaterThanOrEqual($urgentTotal);

        // Now turn OFF reboot category completely
        $config->setLevel('reboot', IssueCategoryConfig::LEVEL_OFF);
        $urgentAfterMute = $counter->total();
        expect($urgentAfterMute)->toBe($urgentTotal - 1);

        // Now turn OFF scheduler_stale
        $config->setLevel('scheduler_stale', IssueCategoryConfig::LEVEL_OFF);
        $urgentAfterBothMuted = $counter->total();
        expect($urgentAfterBothMuted)->toBe($urgentAfterMute - 1);
    });
});
