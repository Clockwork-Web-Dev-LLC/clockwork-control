<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Services\ActionLog\ActionLogger;
use App\Services\Ssh\SshClient;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Accept the SSH host key a server is presenting now, replacing the pinned
 * one. Needed after a server is rebuilt or its host keys are regenerated:
 * until then SshClient refuses to log in to it.
 *
 * Shows the pinned and presented fingerprints and only writes when the
 * operator confirms, either interactively or by passing the fingerprint they
 * checked out of band (`ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub`
 * on the server's console) as --fingerprint. Every change is written to the
 * action log and the application log.
 */
class SshAcceptHostKey extends Command
{
    protected $signature = 'clockwork:ssh-accept-host-key
        {server : Server id}
        {--fingerprint= : The SHA256:... fingerprint you verified on the server itself; required with --no-interaction}
        {--forget : Clear the pinned key instead, so the next connection pins whatever it sees}';

    protected $description = 'Accept a changed SSH host key for one server (logged).';

    public function handle(SshClient $ssh, ActionLogger $logger): int
    {
        $server = Server::query()->find((int) $this->argument('server'));
        if ($server === null) {
            $this->error('No server with id='.$this->argument('server').'.');

            return self::FAILURE;
        }

        $old = $server->ssh_host_key_fingerprint;
        $this->line("Server #{$server->id} {$server->name} ({$server->hostname})");
        $this->line('Pinned:    '.($old !== null ? "{$server->ssh_host_key_type} {$old}" : '(none)'));

        if ($this->option('forget')) {
            if (! $this->input->isInteractive() || ! $this->confirm('Clear the pinned key? The next connection will trust whatever key it is shown.')) {
                if (! $this->input->isInteractive()) {
                    $this->error('--forget needs an interactive confirmation.');
                }

                return self::FAILURE;
            }

            $this->store($server, null, null, $old, $logger);
            $this->info('Pinned key cleared.');

            return self::SUCCESS;
        }

        try {
            $presented = $ssh->fetchHostKey($server);
        } catch (\Throwable $e) {
            $this->error('Could not read the host key: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->line("Presented: {$presented->describe()}");

        if ($presented->matches($old)) {
            $this->info('The server is presenting the pinned key; nothing to do.');

            return self::SUCCESS;
        }

        $expected = $this->option('fingerprint');
        if (is_string($expected) && $expected !== '') {
            if (! $presented->matches($expected)) {
                $this->error("The server is presenting {$presented->fingerprint}, not {$expected}. Nothing changed.");

                return self::FAILURE;
            }
        } elseif (! $this->input->isInteractive()) {
            $this->error('Pass --fingerprint=<the fingerprint you verified on the server> to accept a key non-interactively.');

            return self::FAILURE;
        } elseif (! $this->confirm('Have you checked this fingerprint on the server itself, and do you want to trust it?')) {
            $this->line('Nothing changed.');

            return self::FAILURE;
        }

        $this->store($server, $presented->fingerprint, $presented->type, $old, $logger);
        $this->info('New host key accepted.');

        return self::SUCCESS;
    }

    private function store(Server $server, ?string $fingerprint, ?string $type, ?string $old, ActionLogger $logger): void
    {
        Server::query()->whereKey($server->id)->update([
            'ssh_host_key_fingerprint' => $fingerprint,
            'ssh_host_key_type' => $type,
            'ssh_host_key_pinned_at' => $fingerprint !== null ? Carbon::now() : null,
        ]);

        Log::warning('ssh.host_key_accepted', [
            'server_id' => $server->id,
            'host' => $server->hostname,
            'old' => $old,
            'new' => $fingerprint,
        ]);

        $logger->record(
            actionType: 'ssh_host_key_accepted',
            summary: $fingerprint !== null
                ? "Accepted new SSH host key for {$server->name}: {$fingerprint}"
                : "Cleared pinned SSH host key for {$server->name}",
            server: $server,
            target: $server->hostname,
            details: ['old' => $old, 'new' => $fingerprint, 'type' => $type],
            actor: 'manual',
        );
    }
}
