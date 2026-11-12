---
title: Bad IP ban recovery
section: Runbooks
order: 40
updated: 2026-11-12
author: Aaron Reimann
tags: [runbook, bans, fail2ban, recovery, pressable, exploit-shield]
tracks: [app/Http/Controllers/BlockedIpsController.php, app/Console/Commands/SweepCfBans.php, app/Console/Commands/RefreshFail2banIgnoreip.php, app/Console/Commands/CleanFailedProvision.php, modules/ExploitShield/src/Services/ExploitShieldManager.php, app/Services/Fail2ban/IgnoreIpListBuilder.php]
---

You banned an IP that turned out to be legitimate (a client's office, a search engine, your own VPN). Or fail2ban blocked half of Cloudflare and sites are 521-flapping. Recovery path.

None of this applies to Pressable sites — there's no fail2ban, no bans queue, and the Bans tab is hidden entirely for them (structural gap, not a missing feature — see [Integrations → Pressable](/docs/integrations/pressable)). If a Pressable site is getting hammered, Pressable's own Defensive Mode (edge-cache) is the nearest equivalent lever, not this runbook.

## 1. Single IP, single site

Open `/sites/{id}/bans`. Find the row, click **Unban** (admin-only). Behind the scenes:

- `sudo -n fail2ban-client set clockwork unbanip <ip>` runs over SSH on the row's server.
- `unbanned_at = now()` is set on the local `BlockedIp` row.
- The row stays visible in History so the audit trail is intact.

fail2ban holds one ban per IP per server. If **another** active ban row still covers the same IP on that server, the firewall entry is left alone and only this row is closed — the message tells you so. Lift the other row too.

## 2. All bans on one site

`/sites/{id}/bans` → **Unban all on this site**. Same mechanism, batched. Useful if you've discovered the site's ingest was misconfigured (e.g. recording CF edges as `REMOTE_ADDR`) and you need to clear the slate before fixing the cause.

## 3. Single IP, fleet-wide

There's no single "unban everywhere" button. `/bans/active` → search the IP → **Unban** each row (admin-only). Rows are per server, so an IP banned on three servers is three rows.

**Exploit Shield bans are the exception:** one row covers every server it was applied to (fleet-wide mode). Unbanning it — from `/bans/active` or **Settings → Exploit Shield** — releases the IP on every server. If any server fails, the row stays active and the message lists which ones, so you can retry.

Exploit Shield also switches **itself** to observe-only when it hits its hourly ban cap; if you're here because of a burst of Exploit Shield bans, check that page first. See [Exploit Shield](/docs/features/exploit-shield).

## 4. Mass-unban every CF edge ever banned

This is the one that resolves a 521-flap incident.

```bash
# Dry run first — see what would change:
php artisan clockwork:sweep-cf-bans --dry-run

# Live:
php artisan clockwork:sweep-cf-bans
```

The sweep iterates every active row in `blocked_ips`, asks `CloudflareDetector::isCloudflareIp()` per IP, and where it matches: SSH-issues `fail2ban-client unban`, marks `unbanned_at = now()` locally.

The first time we ran this, it cleared 440 bans across 15 servers. Reversible — anything that's actually a real attacker will get re-banned on the next 4 lockouts (now from the right IP, thanks to the nginx CF-real-IP snippet).

## 5. Control banned itself

If Control's own address got banned (lockouts reported "from" Control, or an Exploit Shield match on traffic that came through it), every SSH call to that server times out. Unban from the server console (`sudo fail2ban-client set clockwork unbanip <ip>`), then set `CLOCKWORK_CONTROL_EGRESS_IPS` in `.env` (comma-separated IPs/CIDRs) and run `clockwork:refresh-fail2ban-ignoreip` so it's in every jail's `ignoreip` and on Control's own never-ban list.

## 6. Make sure it stays fixed

To stop an innocent IP being banned again: for Exploit Shield, add it to the Exploit Shield whitelist; for lockout-driven bans, add it to Gatekeeper's ignore lists (`/settings/gatekeeper`) so the site stops reporting it.

If you just swept CF edges, run the two refresh commands to make sure preventive defenses are current on every server:

```bash
# Refresh fail2ban's ignoreip list (CF v4+v6 + fleet IPs + Control egress IPs):
php artisan clockwork:refresh-fail2ban-ignoreip

# Push the nginx CF-Connecting-IP snippet (so future LLAR/Wordfence lockouts
# attribute to the real visitor, not the CF edge):
php artisan clockwork:refresh-cloudflare-real-ip
```

Both are idempotent and skip reload when content is unchanged. They run weekly via the scheduler, but a one-off manual run is fine after a recovery.

## 7. fail2ban itself is broken

Symptoms: bans don't take effect, `fail2ban-client status clockwork` returns "no such jail," or the daemon won't start.

Most common cause: a server provisioned before the `<HOST>`-in-filter fix. fail2ban ≥1.0 rejects any `failregex` lacking a `<HOST>` capture group, even one designed to never match. The next `reload clockwork` triggers re-validation, which unloads the jail.

Fix: re-run the refresh, which rewrites both the jail file AND the filter file:

```bash
php artisan clockwork:refresh-fail2ban-ignoreip --server=<name>
```

If the jail still doesn't come back: SSH in, `sudo systemctl restart fail2ban`, then re-check.

## 8. Provisioning broke `sudo` on the box

Symptom: every privileged operation on a server starts failing. SSH still works, but `sudo` says the sudoers file is malformed.

Cause: the v0 provisioner had a bug that wrote the SSH password into `/etc/sudoers.d/clockwork`. Sudo then can't parse the file, and refuses to grant any privileges.

Recovery:

```bash
php artisan clockwork:clean-failed-provision <name|hostname|id>
```

Prints a recovery script. Paste it into SpinupWP's **Run a Custom Script** feature (executes as root, bypassing the broken sudo). The script removes the bad sudoers file, the filter, the jail, then restarts fail2ban. Refresh the server page in the app and re-run **Provision fail2ban**.

## When you can't unban

- **The server is unreachable over SSH.** Fix that first — see [Server is red](/docs/runbooks/server-red).
- **fail2ban jail isn't loaded** — see step 7.
- **SSH refuses with a host-key mismatch.** The server was rebuilt or re-keyed. Verify the fingerprint on the server and run `php artisan clockwork:ssh-accept-host-key <server id>` — see [SSH + fail2ban](/docs/integrations/ssh-and-fail2ban#host-key-pinning).
- **The IP isn't actually banned anywhere.** Local `blocked_ips` might be wrong. Try `sudo fail2ban-client banned` on the server directly to confirm.

## After

- Add an `action_log` note at `/maintenance-history` describing what was unbanned and why.
- If the cause was systemic (a misconfigured ingest, a CF edge IP issue), document the fix in this runbook so next time someone finds it in 30 seconds.
