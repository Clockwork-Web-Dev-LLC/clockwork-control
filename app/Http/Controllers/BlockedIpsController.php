<?php

namespace App\Http\Controllers;

use App\Models\ActionLog;
use App\Models\BlockedIp;
use App\Models\Server;
use App\Services\ActionLog\ActionLogger;
use App\Services\Chat\ChatNotifier;
use App\Services\Fail2ban\Fail2banClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Modules\ExploitShield\Services\ExploitShieldManager;

class BlockedIpsController extends Controller
{
    /**
     * Assemble the data array used by the Bans → Active tab. Returns an array
     * (NOT a View) — BansController is the only renderer; the legacy
     * /blocked-ips GET URL is now a 301 redirect closure in routes/web.php.
     *
     * @return array<string, mixed>
     */
    public function assembleData(Request $request): array
    {
        $q = trim((string) $request->query('q', ''));

        $active = BlockedIp::query()
            ->with(['server', 'site'])
            ->active()
            ->when($q !== '', function ($query) use ($q) {
                $like = '%'.$q.'%';
                $query->where(function ($w) use ($like) {
                    $w->where('ip', 'like', $like)
                        ->orWhere('reason', 'like', $like)
                        ->orWhereHas('server', fn ($s) => $s->where('name', 'like', $like));
                });
            })
            ->orderByDesc('banned_at')
            ->paginate(50)
            ->withQueryString();

        $recent = BlockedIp::query()
            ->with(['server', 'site'])
            ->whereNotNull('unbanned_at')
            ->orderByDesc('unbanned_at')
            ->limit(20)
            ->get();

        return [
            'active' => $active,
            'recent' => $recent,
            'q' => $q,
        ];
    }

    public function ban(Request $request, Server $server, Fail2banClient $client, ChatNotifier $chat, ActionLogger $logger): RedirectResponse
    {
        $validated = $request->validate([
            'ip' => ['required', 'string', 'ip'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $result = $client->banIp($server, $validated['ip']);

        if (! $result['ok']) {
            $logger->record(
                actionType: ActionLog::TYPE_MANUAL_BAN,
                summary: "Manual ban failed for {$validated['ip']} on {$server->name}.",
                server: $server,
                target: $validated['ip'],
                ok: false,
                error: $result['message'].' — '.$result['output'],
            );

            return back()->withInput()->with('status_error', $result['message'].' — '.$result['output']);
        }

        $blocked = BlockedIp::create([
            'ip' => $validated['ip'],
            'server_id' => $server->id,
            'site_id' => null,
            'source' => BlockedIp::SOURCE_MANUAL,
            'reason' => ($validated['reason'] ?? null) ?: 'Manual ban from dashboard',
            'llm_verdict' => null,
            'llm_reasoning' => null,
            'decision' => BlockedIp::DECISION_APPROVED,
            'decided_by' => 'manual',
            'banned_at' => $bannedAt = Carbon::now(),
            'expires_at' => Fail2banClient::banExpiresAt($bannedAt),
            'unbanned_at' => null,
        ]);

        $chat->ipBlocked($blocked);

        $logger->record(
            actionType: ActionLog::TYPE_MANUAL_BAN,
            summary: "Banned {$validated['ip']} on {$server->name}.",
            server: $server,
            target: $validated['ip'],
            details: ['reason' => $validated['reason'] ?? null],
        );

        return back()->with('status', "Banned {$validated['ip']} on {$server->name}.");
    }

    public function unban(BlockedIp $blockedIp, Fail2banClient $client, ActionLogger $logger): RedirectResponse
    {
        // Exploit Shield bans are applied fleet-wide, not just on the row's
        // own server; only the manager knows every server to release.
        if ($blockedIp->source === BlockedIp::SOURCE_EXPLOIT_SHIELD) {
            $result = app(ExploitShieldManager::class)->unban($blockedIp);

            return back()->with($result['ok'] ? 'status' : 'status_error', $result['message']);
        }

        $server = $blockedIp->server ?: $blockedIp->site?->server;

        // fail2ban holds one ban per IP per server. If another active row
        // still needs it on this server, lifting it would lift that ban too,
        // so only this row is closed.
        if ($server && BlockedIp::coveredByOtherActiveBan($blockedIp->ip, $server, [$blockedIp->id], $this->exploitShieldFleetWide())) {
            $blockedIp->update(['server_id' => $server->id, 'unbanned_at' => Carbon::now()]);

            $logger->record(
                actionType: ActionLog::TYPE_MANUAL_UNBAN,
                summary: "Closed ban row for {$blockedIp->ip} on {$server->name}; the IP stays banned there by another active ban.",
                site: $blockedIp->site,
                server: $server,
                target: $blockedIp->ip,
            );

            return back()->with('status', "Closed this ban for {$blockedIp->ip}, but it is still banned on {$server->name} by another active ban. Lift that one too to unblock it.");
        }

        if ($server) {
            $result = $client->unbanIp($server, $blockedIp->ip);

            if (! $result['ok']) {
                $logger->record(
                    actionType: ActionLog::TYPE_MANUAL_UNBAN,
                    summary: "Unban failed for {$blockedIp->ip} on {$server->name}.",
                    site: $blockedIp->site,
                    server: $server,
                    target: $blockedIp->ip,
                    ok: false,
                    error: $result['message'].' — '.$result['output'],
                );

                return back()->with('status_error', $result['message'].' — '.$result['output']);
            }
        }

        $blockedIp->update([
            'server_id' => $server ? $server->id : $blockedIp->server_id,
            'unbanned_at' => Carbon::now(),
        ]);

        $logger->record(
            actionType: ActionLog::TYPE_MANUAL_UNBAN,
            summary: $server
                ? "Unbanned {$blockedIp->ip} on {$server->name}."
                : "Unbanned {$blockedIp->ip}.",
            site: $blockedIp->site,
            server: $server,
            target: $blockedIp->ip,
        );

        return back()->with('status', "Unbanned {$blockedIp->ip}.");
    }

    private function exploitShieldFleetWide(): bool
    {
        return ! class_exists(ExploitShieldManager::class) || app(ExploitShieldManager::class)->isFleetWide();
    }
}
