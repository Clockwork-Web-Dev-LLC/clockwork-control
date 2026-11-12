---
title: SSH + fail2ban
section: Integrations
order: 120
updated: 2026-11-12
author: Aaron Reimann
tags: [integrations, ssh, fail2ban, security, bans, pressable]
tracks: [app/Services/Ssh/**, app/Services/Fail2ban/**, app/Http/Controllers/ServerProvisionController.php, app/Console/Commands/ProcessPendingBans.php, app/Console/Commands/RefreshFail2banIgnoreip.php, app/Console/Commands/SweepCfBans.php, app/Console/Commands/SshAcceptHostKey.php, app/Console/Commands/CleanFailedProvision.php, app/Services/Sites/SiteMySqlClient.php]
---

SSH is the substrate — for SpinupWP and the other servers we manage directly. Every SpinupWP server we manage is reached over SSH; fail2ban is the bans executor running on the other end. They're paired here because we never use fail2ban over anything but SSH and we never use SSH without leaning on fail2ban for the actual blocking.

**Everything on this page needs a server we can SSH into** (SpinupWP and other self-managed VPSes). Pressable has no SSH and no fail2ban equivalent — not "not built yet," but structurally absent from its API surface. See [Integrations → Pressable](/docs/integrations/pressable) for what fills the gaps this page's mechanisms leave for that provider (a direct TLS probe for SSL, an async command API for anything that needs code execution, and nothing at all for inbound IP blocking).

## Why we use them

Pre-Companion, every WordPress data point came from `ssh + mysql + grep + wp-cli` against the live server. With Companion, more goes through HTTPS — but the substrate is still SSH for everything privileged: tailing nginx logs, running `wp-cli`, pushing fail2ban config, queueing apt-get upgrades, scheduling reboots.

For bans specifically, fail2ban handles iptables, persistence across reboots, and TTL. The jail's `bantime` is 24 hours, and since `fail2ban-client set clockwork banip` takes no per-ban duration, every ban row Control writes records `expires_at` = ban time + 24h (`Fail2banClient::banExpiresAt()`), so the app's idea of "active" matches what the firewall is actually doing. We never push iptables rules directly — letting fail2ban manage state means our `blocked_ips` table is a mirror, not a source of truth, and the on-server jail is the authoritative state.

Every `BlockedIp::create()` — manual ban, single review-queue approval, the batch bulk-approve in `clockwork:process-pending-bans`, and the two auto-ban paths in `pull-llar-lockouts`/`pull-wordfence-blocks` — fires `ChatNotifier::ipBlocked()` right after the row is created, alerting Mattermost/Slack with the IP and whether it was auto- or human-decided. See [Integrations → Mattermost](/docs/integrations/mattermost)'s `ipBlocked` event.

## Setup

### SSH

1. Generate an ed25519 keypair on the agency laptop. Add the public key to `~clockwork-deploy/.ssh/authorized_keys` on every managed server (SpinupWP supports SSH keys via the dashboard).
2. Set in `.env`:

   ```
   CLOCKWORK_DEFAULT_SSH_USER=clockwork-deploy   # default is empty: set per server otherwise
   CLOCKWORK_DEFAULT_SSH_PORT=22
   CLOCKWORK_SSH_KEY_PATH=/Users/you/.ssh/clockwork_ed25519
   CLOCKWORK_SSH_KEY_PASSPHRASE=    # if the key is protected
   ```

3. Per-server credentials (key OR password) live in encrypted columns on `servers`. The "Test SSH" button on the server detail page verifies them. The SSH password is never rendered back into the credentials form.

### Host-key pinning

`SshClient` reads and checks the server's host key **before** logging in:

- **First successful connection:** the key's type and SHA256 fingerprint are recorded on the server (`ssh_host_key_fingerprint`, `ssh_host_key_type`, `ssh_host_key_pinned_at`). Servers that existed before this release pin on their next connection after the deploy.
- **Every later connection:** if the server presents a different key, Control refuses to authenticate — no password or key is sent — and the error names the server and both fingerprints. The key is re-checked after login too, and the ciphers on which phpseclib would silently reconnect and replay credentials are excluded.
- **A rebuilt or re-keyed server** therefore stops working until you accept the new key. Check the fingerprint on the server itself (`ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub`), then:

  ```bash
  php artisan clockwork:ssh-accept-host-key 42                              # interactive: shows pinned vs presented, asks
  php artisan clockwork:ssh-accept-host-key 42 --fingerprint=SHA256:abc…    # non-interactive; must match what the server presents
  php artisan clockwork:ssh-accept-host-key 42 --forget                     # clear the pin; next connection pins whatever it sees
  ```

  The argument is the server **id**. Every accept/forget is written to the action log (`ssh_host_key_accepted`).

This is trust-on-first-use: it protects against a key changing later, not against a man-in-the-middle on the very first connection.

### fail2ban

A server can't ban anything until you click **Provision fail2ban** on its detail page once. The button POSTs to `/servers/{id}/provision/fail2ban`, handled by `ServerProvisionController::fail2ban()`, which bails immediately with a 422 if the server has neither `ssh_password` nor `ssh_private_key` on record (see [Features → Servers → Credentials](/docs/features/servers) for how those get set), otherwise delegates straight to `Fail2banProvisioner::provision()` over SSH:

1. Detects whether `sudo` is NOPASSWD or needs the SSH password (`sudo -S`).
2. Installs `fail2ban` via `apt-get` if missing.
3. Writes `/etc/fail2ban/filter.d/clockwork.conf` (regex containing `<HOST>` so the daemon doesn't reject it).
4. Writes `/etc/fail2ban/jail.d/clockwork.local` with `iptables-allports[name=clockwork]` and the **live `ignoreip` list** (CF v4+v6, every fleet server's public address — DNS-named servers resolved to their A/AAAA records — Control's egress IPs from `CLOCKWORK_CONTROL_EGRESS_IPS`, and loopback).
5. Writes `/etc/sudoers.d/clockwork` (validated with `visudo -cf` first) granting NOPASSWD on **only** the `fail2ban-client` subcommands Control uses: `status`, `status clockwork`, `reload clockwork`, `get clockwork ignoreip`, `set clockwork banip *`, `set clockwork unbanip *`. An unrestricted `NOPASSWD: /usr/bin/fail2ban-client` amounts to root (fail2ban can be told to run actions), so it's narrowed. Servers provisioned before this change get the narrowed file the next time provisioning runs: the "already provisioned" quick path now compares the installed file with the current one and replaces it (after `visudo -c`) when it differs. After this, ban operations don't need the SSH password.
6. Restarts fail2ban and verifies the jail loaded.

On success: `clockwork_jail_provisioned_at = now()` and the full output goes to `last_provision_log`.

## Auth precedence (SSH)

`App\Services\Ssh\SshClient` (phpseclib3) tries in order:

1. Per-server stored key (`servers.ssh_private_key`, encrypted)
2. Local default key (`CLOCKWORK_SSH_KEY_PATH`)
3. Per-server password (`servers.ssh_password`, encrypted)

The SSH user is per server (`servers.ssh_user`); `CLOCKWORK_DEFAULT_SSH_USER` (default empty) only pre-fills new servers. Use a non-root user — it gets NOPASSWD on the narrowed `fail2ban-client` subcommands only.

## Commands we run over SSH

A non-exhaustive sample of what we run remotely:

- `tail -n1000 /var/log/nginx/access.log` — log tailing.
- `wp plugin list --format=json` — plugin inventory.
- `wp core verify-checksums` — security checksums.
- `mysql --defaults-file=...` — Gatekeeper `clockwork_lockouts` / Wordfence direct-DB fallback pulls (when Companion REST fails).
- `sudo -n fail2ban-client set clockwork banip <ip>` — bans.
- `sudo apt-get update && apt-get -y upgrade` — system updates queue.
- `sudo shutdown -r +1` — scheduled reboot (the `+1` lets the SSH command return cleanly).

`sudo` precedence:

- `fail2ban-client` is NOPASSWD via `/etc/sudoers.d/clockwork`.
- Other privileged commands go through `SshClient::execPrivileged()` / `runPrivileged()`: the script tries `sudo -n` first, and otherwise reads the SSH password **from stdin** and feeds it to `sudo -S`. The password never appears in the remote command line. (It used to be passed as `CW_SUDO_PW=<pw> bash -c …`, which put it in `/proc/<pid>/cmdline` where any other user on the box — every site user on a shared server — could read it for the whole run.)
- The same stdin channel carries other secrets: site MySQL credentials, the Companion secret during installs, and new `wp-config.php` contents. (Control's own DB password for its local backup download now goes in `mysqldump`'s environment, not its command line — that one never touches SSH.)
- `wp-config.php` is read only **as the site user** (never first as the sudo-capable SSH user), and the resolved file must be inside the site's WordPress directory or be the `wp-config.php` one level above it, so a tenant's symlinks can't pull another site's config in. Site users with dots in their name are accepted; an invalid one fails closed instead of running as root.
- Writes keep a `0600` dot-named backup only for the duration of the write. Older versions left a permanent, often world-readable `wp-config.php.clockwork-bak` in the docroot — a copy of DB credentials and salts the web server would serve as text. `clockwork:remove-wp-config-backups [--server=]` lists them (dry run); add `--delete` to remove them fleet-wide.

> **Live acceptance test owed.** The stdin password path and host-key pinning were verified against a fake SSH connection only. Before using them fleet-wide, run one server update, one wp-config read and one fail2ban provision against a single real server.

## Files

- `app/Services/Ssh/SshClient.php` — the main client.
- `app/Services/Ssh/SshCommandRunner.php` — thin `Modules\Core\Contracts\SiteCommandRunner` adapter over `SshClient::exec()`, used by `SpinupWpHostingProvider::commandRunner()` (part of the modularization roadmap's HostingProvider abstraction; `modules/Pressable/src/PressableApiCommandRunner.php` is the equivalent for Pressable).
- `app/Services/Sites/SiteMySqlClient.php` — executes remote MySQL queries and pings via `SshClient` with safe temporary credential files; used for direct-DB fallbacks (Gatekeeper lockouts and Wordfence blocks pullers).
- `app/Services/Ssh/CredentialFeedParser.php` — paste-from-vault flow.
- `app/Services/Fail2ban/Fail2banProvisioner.php`
- `app/Services/Fail2ban/Fail2banClient.php` — `banIp`, `unbanIp`, `unbanIps`, `status`.
- `app/Services/Fail2ban/IgnoreIpListBuilder.php` — produces the `ignoreip` directive from CF + fleet IPs.
- `app/Services/Fail2ban/IgnoreIpMatcher.php` — in-app mirror checked at ingest + execution boundaries.
- Config: `config/clockwork.php` → `ssh` key.

## Scheduled jobs that depend on this

| Cadence | Command |
|---|---|
| every minute | `clockwork:process-pending-bans` — claim and drain `queued_for_ban` → `fail2ban-client banip` over SSH. |
| every minute | `clockwork:process-server-updates` — drain queued apt upgrades. |
| every 5 min | `clockwork:tail-nginx-logs` — pull new lines, inode-tracked. |
| every 15 min | `clockwork:pull-llar-lockouts` / `pull-wordfence-blocks` — Companion REST first, direct-DB fallback when it fails. |
| Sun 05:30 UTC | `clockwork:refresh-fail2ban-ignoreip` — refresh CF + fleet + egress IPs in every jail. |
| Sun 05:45 UTC | `clockwork:refresh-cloudflare-real-ip` — push the nginx CF-Connecting-IP snippet (the snippet in place before the run is backed up each time it changes, and restored if `nginx -t` fails). |

## Recovery

If provisioning fails halfway and breaks `sudo` on a server, run:

```bash
php artisan clockwork:clean-failed-provision <name|hostname|id>
```

Prints a recovery script to paste into SpinupWP's "Run a Custom Script" feature (which executes as root, bypassing the broken sudo). The script removes the bad sudoers file, the filter, the jail, then restarts fail2ban. Refresh the server page in the app and re-run "Provision fail2ban."

## Gotchas

- **The `do_sudo` + outer-pipe footgun.** Never attach a heredoc, pipe, or stdin redirect to a sudo wrapper that internally pipes the password to `sudo -S`. The wrapper discards your stdin and replaces it with the password — your heredoc content gets the password written into it. The v0 provisioner did this and **wrote the SSH password into `/etc/sudoers.d/clockwork`**, breaking all sudo on the box. Always: write to `mktemp -d` first, then `do_sudo cp $STAGE/foo /etc/...`. The current provisioner uses this pattern; the recovery script (`clockwork:clean-failed-provision`) cleans up after a hit.
- **fail2ban filter must contain `<HOST>`.** fail2ban ≥1.0 rejects any `failregex` lacking a `<HOST>` capture group, even when the regex is designed to never match. We use `^__CLOCKWORK_NEVER_MATCHES__ <HOST>$` — literal prefix guarantees nothing matches; `<HOST>` satisfies the validation.
- **Refresh rewrites both jail file AND filter file.** Otherwise legacy servers from before the `<HOST>` fix get unloaded on the next refresh.
- **Don't whitelist all of DigitalOcean.** Attackers rent DO droplets too. Only IPs we own.
- **`tcpdump` and `iptables -L` for ban diagnosis** require sudo; our SSH user has NOPASSWD only on `fail2ban-client`. Use `fail2ban-client banned` instead.
- **Always end the password with a newline** when feeding sudo's stdin (`printf '%s\n'` or `echo`) — a bare `printf %s` makes sudo wait on EOF, and `wp` then exits silently with empty output. `SshClient` handles this for you; it only matters if you hand-roll a command.
