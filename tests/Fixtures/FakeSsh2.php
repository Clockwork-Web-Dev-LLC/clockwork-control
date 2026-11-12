<?php

namespace Tests\Fixtures;

use phpseclib3\Net\SSH2;

/**
 * An SSH2 session that never touches the network. Records every exec'd
 * command string and everything written to stdin, so a test can prove what
 * a remote process would (and would not) see in its argv.
 *
 * $responder(string $command, string $stdin): string produces each
 * command's output; it runs when the output is first read, after any stdin
 * has been written, the same order phpseclib uses.
 */
class FakeSsh2 extends SSH2
{
    /** @var list<string> */
    public array $commands = [];

    /** @var list<string> */
    public array $stdinWrites = [];

    /** @var list<int|float> */
    public array $timeouts = [];

    /** @var list<array<string, mixed>> */
    public array $preferredAlgorithms = [];

    public int $logins = 0;

    public bool $eofSent = false;

    public bool $disconnected = false;

    public bool $timesOut = false;

    /** Host key reported once login() has run (simulates a reconnect to another server). */
    public ?string $hostKeyAfterLogin = null;

    private ?string $pendingOutput = null;

    private string $currentStdin = '';

    private bool $privileged = false;

    /** @var callable(string, string): string */
    private $responder;

    public function __construct(
        ?callable $responder = null,
        public string $hostKey = '',
        public bool $loginSucceeds = true,
    ) {
        parent::__construct('192.0.2.10');
        $this->responder = $responder ?? static fn (): string => '';
        if ($this->hostKey === '') {
            $this->hostKey = self::hostKeyLine('ssh-ed25519', str_repeat("\x01", 32));
        }
    }

    /** "<type> <base64 blob>" as phpseclib's getServerPublicHostKey() returns it. */
    public static function hostKeyLine(string $type, string $keyMaterial): string
    {
        $blob = pack('N', strlen($type)).$type.pack('N', strlen($keyMaterial)).$keyMaterial;

        return $type.' '.base64_encode($blob);
    }

    public function getServerPublicHostKey()
    {
        return $this->logins > 0 && $this->hostKeyAfterLogin !== null ? $this->hostKeyAfterLogin : $this->hostKey;
    }

    public function setPreferredAlgorithms(array $methods)
    {
        $this->preferredAlgorithms[] = $methods;
    }

    public function login($username, ...$args)
    {
        $this->logins++;

        return $this->loginSucceeds;
    }

    public function setTimeout($timeout)
    {
        $this->timeouts[] = $timeout;
        parent::setTimeout($timeout);
    }

    public function exec($command, $callback = null)
    {
        $this->commands[] = $command;
        $this->currentStdin = '';

        if ($callback === false) {
            $this->privileged = true;
            $this->pendingOutput = null;

            return true;
        }

        $this->privileged = false;

        return ($this->responder)($command, '');
    }

    public function write($cmd, $channel = null)
    {
        $this->stdinWrites[] = $cmd;
        $this->currentStdin .= $cmd;
    }

    public function sendEOF($channel = null)
    {
        $this->eofSent = true;
    }

    public function read($expect = '', $mode = self::READ_SIMPLE, $channel = null)
    {
        if (! $this->privileged) {
            return true;
        }
        if ($this->pendingOutput === null) {
            $this->pendingOutput = ($this->responder)((string) end($this->commands), $this->currentStdin);
            if ($this->pendingOutput !== '') {
                return $this->pendingOutput;
            }
        }
        $this->privileged = false;

        return true;
    }

    public function isTimeout()
    {
        return $this->timesOut;
    }

    public function getExitStatus()
    {
        return 0;
    }

    public function disconnect()
    {
        $this->disconnected = true;
    }

    public function __destruct() {}
}
