<?php

namespace Modules\Core\Support;

use RuntimeException;

/**
 * The server answering on a host's SSH port is not presenting the host key
 * that was recorded for it. Thrown before any credential is sent. Either the
 * server was rebuilt or re-keyed (an admin accepts the new key with
 * `clockwork:ssh-accept-host-key`), or something else is answering on that
 * address.
 */
class SshHostKeyMismatch extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $pinnedFingerprint,
        public readonly string $presentedFingerprint,
    ) {
        parent::__construct($message);
    }
}
