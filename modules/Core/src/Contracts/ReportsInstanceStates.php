<?php

namespace Modules\Core\Contracts;

/**
 * Optional companion to CloudProvider for providers whose instance listing
 * says whether each instance is actually running.
 *
 * Without this, an instance that is suspended (billing), locked or powered
 * off still appears in the listing, so it counts as "alive": its metrics
 * fail and the server quietly becomes `unknown` with no alert. Providers
 * implementing this let clockwork:poll-servers tell those cases apart and
 * alert on them.
 */
interface ReportsInstanceStates
{
    public const STATE_RUNNING = 'running';

    public const STATE_OFF = 'off';

    public const STATE_SUSPENDED = 'suspended';

    public const STATE_LOCKED = 'locked';

    /** Booting, resizing, migrating, … — not a reason to alert. */
    public const STATE_TRANSITIONAL = 'transitional';

    /** States that mean the instance is not serving and someone must act. */
    public const ALERT_STATES = [self::STATE_OFF, self::STATE_SUSPENDED, self::STATE_LOCKED];

    /**
     * Every instance the account can see, keyed by provider id, mapped to
     * one of the STATE_* constants. Null when the listing could not be
     * fetched or came back empty — an empty listing is treated as "can't
     * judge this run", never as "every instance is gone".
     *
     * @return array<string, string>|null
     */
    public function instanceStates(): ?array;
}
