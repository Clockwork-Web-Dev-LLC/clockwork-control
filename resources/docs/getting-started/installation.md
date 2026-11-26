---
title: Installation & Setup
section: Getting Started
order: 15
updated: 2026-11-25
author: Aaron Reimann
tags: [getting-started, install, setup, wizard, self-hosted, linux]
tracks: [app/Installer/InstallerEnvWriter.php, app/Http/Controllers/InstallerController.php, routes/install.php, app/Http/Middleware/EnforceInstallerGate.php, app/Console/Commands/ReopenInstaller.php, resources/views/install/**, .env.example]
---

Clockwork Control provides a web-based installation wizard (`/install`) that streamlines provisioning a self-hosted instance.

## Platform & Hardware Support: Linux & macOS

> [!IMPORTANT]
> **A Mac is NOT required.** While some agency operators run Clockwork Control locally on an Apple Silicon machine (such as a Mac Mini or MacBook), Clockwork Control is built on standard PHP 8.4 and MySQL. It runs natively and identically on **Linux** (Ubuntu 22.04/24.04 LTS, Debian 12, Fedora, Rocky/AlmaLinux, or Arch Linux) on dedicated hardware, an Intel NUC / mini-PC, a Proxmox/KVM virtual machine, or a Raspberry Pi 5 on your office network.

Clockwork Control has zero proprietary Apple or macOS-specific dependencies:
- **Runtime**: PHP 8.4 or newer (`cli`, `fpm`, `pdo_mysql`, `openssl`, `mbstring`, `curl`, `xml`, `zip`, `bcmath`, `intl`) — composer.json requires `"php": "^8.4"`, so PHP 8.3 will not install
- **Database**: MySQL 8.0+ / 9.x or MariaDB 10.11+
- **Frontend Build**: Node 20+ and NPM
- **Background Engine**: Systemd timer or crontab executing `php artisan schedule:run` every minute

## Quickstart Installation

### 1. System Requirements (Linux vs macOS)

**On Linux (Ubuntu / Debian):**
```bash
sudo apt update
sudo apt install -y php8.4 php8.4-cli php8.4-fpm php8.4-mysql php8.4-mbstring \
    php8.4-xml php8.4-curl php8.4-zip php8.4-bcmath php8.4-intl mysql-server git curl
curl -sS https://getcomposer.org/installer | php && sudo mv composer.phar /usr/local/bin/composer
```

**On macOS:**
Install via [Laravel Herd](https://herd.laravel.com) (PHP 8.4 + Composer) or Homebrew (`brew install php mysql composer`).

### 2. Clone & Install Dependencies

```bash
git clone git@github.com:Clockwork-Web-Dev-LLC/clockwork-control.git
cd clockwork-control
composer install
cp .env.example .env
php artisan key:generate
npm install && npm run build
```

`.env.example` ships with an **empty** `APP_KEY` (there is no shared fallback key — a key in a public file would let anyone forge sessions), plus file sessions/cache and a sync queue so the app can boot before a database exists. `php artisan key:generate` gives you a key; the installer keeps a valid existing key and only generates one if it's missing.

### 3. Start the Application

For initial setup or development:
```bash
php artisan serve
```

### 4. Open the Web Installer

Navigate to `http://localhost:8000/install` (or your server's address). Do this before you expose the app anywhere: until it's sealed, the installer is unauthenticated by design.

---

## 24/7 Production Deployment on Linux

When hosting Clockwork Control 24/7 on a dedicated Linux server or local VM:

### 1. Scheduler (Cron or Systemd)
Clockwork Control requires the scheduler to drain logs, monitor uptime, and run security scans. Add this line to your Linux user's crontab (`crontab -e`):

```cron
* * * * * cd /var/www/clockwork-control && php artisan schedule:run >> /dev/null 2>&1
```

### 2. Nginx Web Server
Point Nginx to the `public/` directory:

```nginx
server {
    listen 80;
    server_name clockwork.local; # or your LAN IP / internal hostname
    root /var/www/clockwork-control/public;

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";

    index index.php;
    charset utf-8;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
```

### 3. Publishing it to your team

Keep the web server on loopback or your private network and publish it through a **Cloudflare Tunnel** (`cloudflared` connecting to `127.0.0.1`) rather than opening a port. The app trusts `X-Forwarded-*` headers from loopback only, so it sees the real `https://` hostname through the tunnel. Putting Cloudflare Access in front of the hostname is a cheap extra layer. Don't run the installer through a public hostname before it's sealed. See [Architecture → Security model](/docs/architecture/security-model).

---

## The installation wizard

Every step is throttled (`throttle:30,1`). The wizard keeps your answers in the session and writes nothing until the last step.

1. **Welcome & requirements** — PHP **8.4** or newer (matches composer.json), the `pdo`, `pdo_mysql`, `openssl`, `mbstring`, `fileinfo` and `curl` extensions, and writable `storage/` and `bootstrap/cache/`.
2. **Database** — MySQL / MariaDB host, port, database and credentials, with a live connection test. The password is never echoed back into the form; leave it blank to keep the one you already entered (or the current `DB_PASSWORD` on a reopened install).
3. **Application identity** — panel name, public URL (use your tunnel's `https://` hostname if you'll publish it that way) and timezone.
4. **Outbound mail (optional)** — SMTP settings with a test send, or skip to use the `log` mailer.
5. **Google sign-in (optional)** — client ID, secret and optional Workspace domain (`GOOGLE_HD`), or skip. The stored secret is never rendered back. GitHub and Microsoft sign-in are configured later, under Settings.
6. **First administrator** — email, name and a local password (min 8 characters; optional if you configured Google).
7. **Hosting providers (optional)** — tick the control panels and hosts you use: SpinupWP, Cloudways, GridPane, TurnkeyWP, Pressable, WP Engine, Kinsta. This only records your intent; you enter the API credentials afterwards in **Settings → API credentials**.
8. **Cloud infrastructure (optional)** — same for DigitalOcean, Hetzner, Vultr, Linode and Azure.
9. **Review & install** — secrets masked. You must accept the disclaimer; you can opt in or out of anonymous telemetry and set the global care-plan policy. **Install** then:
   - keeps a valid `APP_KEY` or generates one,
   - writes `.env` atomically (`APP_ENV=production`, `APP_DEBUG=false`, database sessions/cache/queue, secure cookies when the URL is `https://`),
   - runs `php artisan migrate --force` — and stops right there, without creating the admin or sealing the installer, if a migration fails,
   - adds your admin to the allowlist,
   - seals the installer by writing `storage/installed`.

Errors on installer routes are logged server-side and shown as a generic message — the visitor never sees exception text, SQL or paths.

After install, sessions are encrypted at rest (`SESSION_ENCRYPT` defaults to `true`).

---

## The installer gate, and reopening it

`EnforceInstallerGate` decides who gets `/install`:

- **Installed** (`storage/installed` exists): every installer route returns **404**.
- **Sentinel missing, database has active users**: the gate re-writes the sentinel and keeps the installer shut. (This is also what the "unlock existing installation" button does, after checking server-side that there really is one.)
- **Sentinel missing, database unreachable**: if the environment looks installed (database sessions or cache, or a DB password set), the app answers **503** with a "cannot reach its database" page instead of opening the installer. It fails closed so nobody can point a half-broken install at their own database and admin account. A genuinely fresh checkout (still on `.env.example` defaults) gets the installer as normal.

To reinstall deliberately (disaster recovery, migration):

```bash
php artisan clockwork:installer:reopen          # asks for confirmation
php artisan clockwork:installer:reopen --force  # scripts
```

This removes `storage/installed` and prints a one-time URL:

```
Navigate to /install?reopen_token=<48 hex characters> in your browser to run the wizard.
```

The token is stored in `storage/installer_reopened` (mode 0600). Without it, `/install` stays closed to everyone else even while it's reopened. Finishing the wizard deletes the token file. The reopen is recorded in the action log.
