---
title: Companion secret rotation
section: Runbooks
order: 60
updated: 2026-11-12
author: Aaron Reimann
tags: [runbook, companion, secrets, security, pressable]
tracks: [app/Console/Commands/RotateCompanionSecret.php, app/Services/Companion/ClockworkCompanionClient.php, app/Services/Companion/CompanionInstaller.php]
---

Companion uses a per-site HMAC-SHA256 secret for every signed REST call. Rotating it is a one-command operation per site (or `--all`). When and why to rotate, and how to recover when something goes sideways.

The rotation flow itself (`POST /secret/rotate` over HTTPS) is host-agnostic — it works identically for Pressable sites, no special-casing needed. The **recovery** commands below aren't: they use `clockwork:install-companion`, the SSH installer. For a Pressable site, swap that for `clockwork:install-companion-pressable --site=<domain>` — see [Integrations → Pressable](/docs/integrations/pressable) for that installer's bootstrap-then-rotate secret handling, which is relevant background if you're rotating a Pressable site's secret for suspected-compromise reasons.

## When to rotate

- **Quarterly cadence.** Hygiene. Set a calendar reminder.
- **Laptop loss / theft.** The local copy of the encrypted DB went with it. Rotate everything.
- **Contractor offboarding** if the contractor had access to the laptop.
- **Suspicious HMAC failures** in the site's audit log (wp-admin → **Clockwork** menu → Security / Activity). 30+ failures from one IP in a short window means someone's probing.
- **Untrusted plugin added to a site.** WordPress plugins run in the same process as Companion; a malicious plugin could read `wp_options` and exfiltrate the secret. Rotate to invalidate any exfiltrated copy.

## How

```bash
# Single site:
php artisan clockwork:rotate-companion-secret --site=42

# Single site by domain:
php artisan clockwork:rotate-companion-secret --site=example.com

# Whole fleet:
php artisan clockwork:rotate-companion-secret --all

# Preview:
php artisan clockwork:rotate-companion-secret --all --dry-run
```

The flow:

1. Clockwork signs `POST /secret/rotate` to the site **with the OLD secret**. It's sent once — never retried after a timeout, never re-sent through the `?rest_route=` fallback — because a retry with the old secret would throw the new one away.
2. Companion generates a NEW 256-bit secret and returns it. **Current Companion/Renegade releases rotate in two phases:** the new secret is stored as *pending* while the old one stays valid, and the plugin returns it only once it's stored (`500 rotate_failed` otherwise).
3. Clockwork checks the format — it must be exactly **64 lowercase hex characters**, or it's refused and not stored — then persists it into `sites.companion_secret` (encrypted at rest) in the same DB transaction that records the rotation in `action_logs` (`companion_secret_rotated`).
4. Clockwork makes one signed call with the NEW secret. That promotes it on the site and retires the old one.

**The site page's "rotate secret" button** (`POST /sites/{site}/contact-form/rotate-secret`, admin-only) is a different path: it *reinstalls* Companion with a freshly generated secret. It goes through the same guard as an install — the `companion.excluded_domain_suffixes` policy and the site's own provider installer, so a View-Only provider is refused and a Pressable site isn't sent an SSH attempt — and every attempt, success or not, is logged as `companion_secret_rotated`.

**TLS:** rotation over HTTP is **refused** while a site's "Verify TLS certificate" switch is off (`tls_verification_disabled`) — the new secret would otherwise travel over a connection anyone in the middle could read. Fix the certificate, or re-enable verification, first. See [Security model](/docs/architecture/security-model).

## What can go wrong

### The site uses constant-mode

If the site has `CLOCKWORK_COMPANION_SECRET` defined in `wp-config.php`, the rotation route returns **409 `secret_pinned`** and is skipped. Constant-mode sites are operator-managed: edit `wp-config.php` to a new value, then re-run `clockwork:install-companion <site>` to push the new secret to Clockwork's DB.

This is by design — operators who pinned the secret to a constant did so to keep it out of DB backups + plugin SQL injection blast radius. We honor that.

### Mid-flight failure

With a two-phase plugin, losing the response is harmless: the site still accepts the old secret, which Control still holds, and the pending one is simply replaced by the next rotation. If the confirming call (step 4) fails, the new secret is already stored in Control and the site promotes it on its next successful signed call.

With an **older** plugin that switched immediately, Clockwork losing the response after Companion rotated leaves them disagreeing: every subsequent call 401s with `invalid_signature`.

Recovery:

```bash
php artisan clockwork:install-companion --site=<id>            # SpinupWP
php artisan clockwork:install-companion-pressable --site=<id>  # Pressable
```

The installer regenerates a fresh secret end-to-end — pushes to Companion, mirrors to Clockwork. The race window is tiny, the recovery is straightforward.

### Brief overlap window

The installer path (`installOrUpdate($site, rotateSecret: true)`) overwrites the secret in place over SSH (the secret travels on stdin, and any pending secret is cleared). The old secret is dead the moment the upsert succeeds, so **any in-flight call signed with the old secret will 401.** Acceptable because it's user-initiated — run it, then retry. The HTTP rotation above has no such window on two-phase plugins.

### Clock drift > 5 minutes

Every Companion call 401s with `stale_timestamp`. This isn't a rotation issue, but it surfaces during testing-after-rotation. Fix the clock first — `sudo systemctl restart systemd-timesyncd` on Linux; on macOS, System Settings → General → Date & Time should always be on.

## Verify after rotation

```bash
php artisan tinker --execute="
  \$site = App\Models\Site::where('domain','example.com')->first();
  dump((new App\Services\Companion\ClockworkCompanionClient(\$site))->health());
"
```

Should return `200 OK` with a JSON health payload. If it 401s, the rotation didn't complete cleanly — fall back to the install recovery above.

## Bulk rotation

`--all` iterates every site with `companion_installed=true`. Constant-mode sites count as **skipped** (409); everything else that didn't rotate — an older Companion without the route (404), TLS verification off, a malformed secret, a 5xx, a transport error — counts as **failed**, and the command exits non-zero if anything failed. Failures don't abort the loop — each site is independent.

The audit log (`/maintenance-history` filtered by `companion_secret_rotated`) shows the full result set.

## What rotation does NOT do

- **Doesn't change the WP-side audit log.** The `wp_clockwork_auth_failures` table is untouched. If you rotated because of suspicious failures, those failure rows stay (intentionally — they're the evidence).
- **Doesn't invalidate active SSO nonces.** Those expire on their own 60-second TTL.
- **Doesn't re-install the plugin.** Just swaps the secret. If the plugin itself is suspect, run `clockwork:install-companion` (SpinupWP) or `clockwork:install-companion-pressable` (Pressable) to refresh the source.
