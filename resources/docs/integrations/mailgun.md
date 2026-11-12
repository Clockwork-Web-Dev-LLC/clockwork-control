---
title: Mailgun
section: Integrations
order: 70
updated: 2026-11-12
author: Aaron Reimann
tags: [integrations, mailgun, email, notifications]
tracks: [config/mail.php, config/services.php, app/Mail/**, modules/ClientReports/src/Mail/**, modules/EmailAuth/src/Mail/**]
---

Mailgun handles outbound email. Default driver in dev is `log` (writes to `storage/logs/laravel.log`); production flips to `mailgun`. Nothing in Control is Mailgun-specific — every mail goes through Laravel's mail facade, so any Laravel mailer (SMTP, SES, …) works too; Mailgun is just what we run.

## What sends email

- **Client reports** — the monthly client report (`Modules\ClientReports\Mail\ClientReportMail`). See [Features → Client reports](/docs/features/client-reports).
- **Email-auth notices** — `Modules\EmailAuth\Mail\EmailAuthClientNotice`, sent as **one message per recipient** (not one message with everybody on it). See [Features → Email auth](/docs/features/email-auth).
- **Client alert contacts** — `SiteDownClientMail` / `SiteUpClientMail` for subscribers with email alerts on. See [Integrations → Twilio](/docs/integrations/twilio).
- **Operator alerts mailbox** (`CLOCKWORK_ALERTS_EMAIL`) — the nightly update summary (`NightlyUpdateSummaryMail`), the SMS on-call fallback, and pages withheld by the SMS storm breaker.
- **Vulnerability reports** — `SiteVulnerabilityReportMail`.

Contact-form alerts are chat-only (see [Features → Contact form testing](/docs/features/contact-form-testing)); the old contact-form mailables and the monthly "forms were tested N times" summary command are gone.

## Setup

1. In Mailgun: Sending → Domains. Use a real subdomain (`mg.your-domain.com`), not the sandbox.
2. **Set SPF + DKIM on the sending domain BEFORE going live.** Bounces from a fresh sender will tank deliverability fleet-wide.
3. The Symfony Mailgun transport (`symfony/mailgun-mailer` + `symfony/http-client`) is already in `composer.json` — nothing extra to install.
4. Set in `.env`:

   ```
   MAIL_MAILER=mailgun
   MAILGUN_DOMAIN=mg.your-domain.com
   MAILGUN_SECRET=key-XXXX
   MAILGUN_ENDPOINT=api.mailgun.net   # or api.eu.mailgun.net for the EU region
   MAIL_FROM_ADDRESS=alerts@your-domain.com
   MAIL_FROM_NAME=Clockwork
   ```

5. Test by triggering any mailable from tinker, or send a client report preview to yourself.

## Auth

Mailgun API key (`MAILGUN_SECRET`). Used by Symfony's Mailgun transport via Laravel's mail facade.

## Endpoints we call

The Symfony transport handles the wire format. We don't open-code Mailgun calls anywhere.

## Files

- `config/mail.php` — driver + from address.
- `config/services.php` → `mailgun` — domain, secret, endpoint.
- `app/Mail/*.php`, `modules/ClientReports/src/Mail/`, `modules/EmailAuth/src/Mail/` — the mailable classes listed above.

## Scheduled jobs that send mail

Nothing is scheduled *for* Mailgun; mail is a side effect of other jobs — mainly the monthly client-report run (see [Reference → Scheduled jobs](/docs/reference/scheduled-jobs)), the weekly email-auth check (Mondays 04:00 UTC), and the nightly update summary (06:15 ET).

## Dev mode

`MAIL_MAILER=log` writes the rendered email to `storage/logs/laravel.log` instead of sending. That's the default — useful for previewing layouts without hitting Mailgun.

## Gotchas

- **No SPF/DKIM = bounces tank fleet deliverability.** Configure both before flipping `MAIL_MAILER=mailgun`.
- **EU vs US Mailgun region** — `MAILGUN_ENDPOINT` differs (`api.eu.mailgun.net` vs `api.mailgun.net`). Match the region the domain was created in or every send 401s.
- **`MAIL_FROM_ADDRESS` must be on a domain Mailgun controls.** A bare `gmail.com` from address gets rejected — even with valid Mailgun creds.
