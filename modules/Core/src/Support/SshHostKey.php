<?php

namespace Modules\Core\Support;

use phpseclib3\Net\SSH2;
use RuntimeException;

/**
 * The public host key an SSH server presented, reduced to what is needed to
 * recognise the same server again: its key type and an OpenSSH-style SHA256
 * fingerprint (the same string `ssh-keygen -lf` prints, so an operator can
 * compare it with what the server itself reports).
 */
final class SshHostKey
{
    public function __construct(
        public readonly string $type,
        public readonly string $fingerprint,
    ) {}

    /**
     * Read the host key from a session, connecting first if needed. This must
     * happen before any login(): phpseclib only checks the server's signature
     * over the key exchange when the host key is asked for, and a password
     * sent before that check goes to whoever answered the connection.
     *
     * @throws RuntimeException when the server's signature does not verify or the key is unreadable
     */
    public static function presentedBy(SSH2 $ssh): self
    {
        $raw = $ssh->getServerPublicHostKey();

        if (! is_string($raw) || ! str_contains($raw, ' ')) {
            throw new RuntimeException('The SSH server did not present a host key that could be verified.');
        }

        // "<signature algorithm> <base64 key blob>". The algorithm is how this
        // session was signed (rsa-sha2-256, rsa-sha2-512 and ssh-rsa are all
        // the same RSA key), so identify the key by the blob alone.
        $blob = base64_decode(explode(' ', $raw, 2)[1], true);
        if ($blob === false || strlen($blob) < 5) {
            throw new RuntimeException('The SSH server presented an unreadable host key.');
        }

        $typeLength = unpack('N', substr($blob, 0, 4))[1];
        $type = substr($blob, 4, $typeLength);
        if ($typeLength < 1 || $typeLength > 64 || strlen($type) !== $typeLength || ! preg_match('/^[A-Za-z0-9@._-]+$/', $type)) {
            throw new RuntimeException('The SSH server presented an unreadable host key.');
        }

        return new self($type, self::fingerprintOf($blob));
    }

    public static function fingerprintOf(string $blob): string
    {
        return 'SHA256:'.rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }

    /**
     * Set a session's algorithm preferences before it connects.
     *
     * Asks the server for the kind of host key that was pinned. Servers hold
     * several host keys (RSA, ECDSA, Ed25519) and hand over whichever the
     * client lists first, so without this a change in the library's default
     * order, or a server gaining a new key type, would look like a changed
     * key on every pinned server at once.
     *
     * Also leaves out the three ciphers (arcfour256, aes192-ctr, aes256-ctr)
     * for which phpseclib silently reconnects and replays the login when the
     * first encrypted packet looks malformed: it never re-checks the server's
     * signature on that second connection, so anyone able to corrupt one
     * packet could have the credentials replayed to a server that merely
     * quotes the right public key. Every other cipher OpenSSH offers
     * (chacha20-poly1305, AES-GCM, aes128-ctr) is still available.
     */
    public static function configureSession(SSH2 $ssh, ?string $pinnedType): void
    {
        $supportedHostKeys = SSH2::getSupportedHostKeyAlgorithms();
        $hostKeys = $supportedHostKeys;
        if ($pinnedType !== null && $pinnedType !== '') {
            $wanted = $pinnedType === 'ssh-rsa' ? ['rsa-sha2-256', 'rsa-sha2-512', 'ssh-rsa'] : [$pinnedType];
            $first = array_values(array_intersect($wanted, $supportedHostKeys));
            $hostKeys = array_merge($first, array_values(array_diff($supportedHostKeys, $first)));
        }

        $crypt = array_values(array_diff(
            SSH2::getSupportedEncryptionAlgorithms(),
            ['arcfour256', 'aes192-ctr', 'aes256-ctr'],
        ));

        $ssh->setPreferredAlgorithms([
            'hostkey' => $hostKeys,
            'client_to_server' => ['crypt' => $crypt],
            'server_to_client' => ['crypt' => $crypt],
        ]);
    }

    public function matches(?string $pinnedFingerprint): bool
    {
        return $pinnedFingerprint !== null && hash_equals($pinnedFingerprint, $this->fingerprint);
    }

    public function describe(): string
    {
        return $this->type.' '.$this->fingerprint;
    }
}
