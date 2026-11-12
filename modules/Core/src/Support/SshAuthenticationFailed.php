<?php

namespace Modules\Core\Support;

use RuntimeException;

/**
 * The SSH server answered and refused the credentials it was given.
 *
 * Kept distinct from other connect failures (TCP timeout, dropped
 * connection, host-key problems) because callers react differently: only a
 * real rejection means the credential itself is wrong. A caller that would
 * replace a credential on failure must catch this and nothing broader, or a
 * network blip would rotate a working password.
 */
class SshAuthenticationFailed extends RuntimeException {}
