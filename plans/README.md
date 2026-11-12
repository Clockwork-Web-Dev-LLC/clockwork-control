# Roadmap plans

Researched implementation plans for Clockwork Control. **Most of what's indexed here has shipped**:
the installer, the theme system, SemVer releases (tagged since v1.x; `v1.12.4` is the latest tag as of
2026-11-12), backup relay generalization, domain expiration, SEO indexability, Client Reports templates
and scheduling, Glacier restore + closed-plugin audit + CISA KEV, Clockwork Renegade, and AiRemedy (the
LLM auto-heal idea, built on OpenRouter rather than a local model). Each entry below carries a status
line; where a plan file's own notes disagree with the code, the code wins. This index is a map, not a
backlog.

## Current focus: SEO module

- [`seo-suite-overview.md`](./seo-suite-overview.md): **start here.** A short map of the whole SEO
  suite: the parts and what is built, how data flows, what depends on what, the build order, cost,
  and what each install has to supply (its own Google OAuth client and DataForSEO login).
- [`seo-dataforseo-full-scope.md`](./seo-dataforseo-full-scope.md): the research behind the suite.
  Per feature: the DataForSEO APIs, prices with their sources, what it can't do, cost scenarios, a
  build outline and risks. Prices are unconfirmed until a test call per endpoint.
- [`seo-semrush-replacement.md`](./seo-semrush-replacement.md): the original long plan for growing
  `modules/Seo` so an agency can move off a paid suite such as Semrush, with Claude as the main
  consumer. Nightly Search Console + GA4 sync through one shared agency Google connection, a
  DataForSEO driver and a keyword map in Control, all reachable from Claude through one MCP server
  (`laravel/mcp`) in `modules/Mcp` that other modules can add tools to, with per-user OAuth through
  Passport. Its scope was later widened by the overview above, which wins where they differ.

- [`installer.md`](./installer.md) — a slick, guided web setup wizard (`/install`) covering the
  pre-auth gap (DB setup, `.env`/`APP_KEY`, migrations, first-admin-user) that today only exists as
  manual CLI steps. Deliberately NOT built as a `modules/` package — see the plan for why.
  **Shipped** (`app/Installer/`, `InstallerController`, `routes/install.php`; see
  `resources/docs/getting-started/installation.md`).
- [`theme-system.md`](./theme-system.md) — dark/light + PHPStorm-style named color schemes for the
  admin backend, built on Tailwind v4's CSS-variable model (`[data-theme]` attribute + override
  blocks), reusing an already-staged-but-unused `--color-surface-dark` token. **Shipped**
  (`resources/docs/reference/theme-system.md`).
- [`backup-relay-generalization.md`](./backup-relay-generalization.md) — generalizing "Backup relay
  (Pressable → S3 Glacier)" beyond one hosting provider and beyond the original agency's private
  external-droplet dependency, while keeping that droplet working unmodified through the migration.
  **Shipped** (`modules/BackupRelay`).
- [`versioning-release-cadence.md`](./versioning-release-cadence.md) — SemVer policy + a batched
  (not daily) release cadence, wiring up the self-update system (`/settings/updates`) that already
  exists in this codebase. **Shipped** — releases are tagged and published by
  `.github/workflows/release.yml`; the procedure lives in `RELEASING.md`.

---

## Feature Roadmap & Candidate Modules (2026-09-05 Research)

- [`feature-roadmap-board.md`](./feature-roadmap-board.md) — **Live Feature Roadmap & Kanban Board**, tracking
  candidate features, free public APIs, and ecosystem integrations across 5 research domains.
- [`module-submission-workflow.md`](./module-submission-workflow.md) — Architecture and implementation plan
  for the community module submission flow, intake forms, automated feed validation, and in-app directory UX.
- [`archive/rdap-domain-expiration.md`](./archive/rdap-domain-expiration.md) — (archived) Automated domain expiration & registrar tracking (superseded)
  via the free ICANN RDAP bootstrap API (`rdap.org`), with multi-tier warnings (30/14/7 days).
- [`archive/accidental-noindex-watchdog.md`](./archive/accidental-noindex-watchdog.md) — (archived) Sentinel monitoring production sites for
  accidental `noindex` meta tags, `X-Robots-Tag` headers, and `robots.txt` blockers after launch.

---

## Research assessment & follow-on research (2026-09-05, Claude)

- [`gemini-research-assessment.md`](./gemini-research-assessment.md) — Verifies every API/technical claim
  in the three files above against live sources and this codebase's actual state. Most APIs are real;
  about half the plans have a factual error (wrong URL, wrong response field, an undisclosed rate limit)
  worth fixing before building. Also surfaces independent findings Gemini's research didn't cover — the
  best one: this app already fetches real-user performance + accessibility data on every PageSpeed
  Insights call and discards most of it (near-zero-effort win). Includes a recommended build order across
  everything in this directory.
- [`llm-auto-heal.md`](./llm-auto-heal.md) — Deep research into using a local LLM (LM Studio + Gemma 4 or
  similar) to diagnose and auto-remediate problems on customer servers, potentially as a premium tier.
  Covers: what self-healing already exists in this codebase (more than expected), why a bespoke
  tool-calling loop beats MCP for this specific use case (but a separate read-only `laravel/mcp` server
  is a good, lower-risk idea; the MCP host in `seo-semrush-replacement.md` is where its fleet tools
  would go), model/quantization recommendations, a tiered-autonomy safety architecture
  (rule-based → LLM-assisted-with-human-approval → opt-in trusted auto-execute), six concrete playbook
  candidates ranked by safety, and an honest business-case assessment against the RMM/AI-SRE market.
  **Superseded by what shipped:** the AiRemedy module (`modules/AiRemedy`) implements the tiered-autonomy
  idea using OpenRouter, not a local LLM. No local-model (LM Studio) feature exists.

---

## Client Reports follow-up (2026-09-07, Claude)

- [`client-reports-templates-scheduling.md`](./client-reports-templates-scheduling.md) — finished
  the Client Reports module's then-inert scheduling feature and added Templates (named, reusable
  subsets of report sections). **Shipped**: schedules, templates and review are live
  (`modules/ClientReports`), `clockwork:send-client-reports` is on the scheduler, and reports are
  monthly-only as of 2026-11. See `resources/docs/features/client-reports.md`.

## Final, ready-to-build plans (2026-09-06, Claude)

The two features from the research above worth building next — corrected, and rewritten to exactly
match this codebase's existing SSL-cert-tracking conventions (confirmed file-by-file: state machine
shape, migration split, Blade section/table/recheck-button structure, `IssueCounter`/`IssuesController`
sync contract) rather than the module structure Gemini's original drafts proposed.

- [`domain-expiration-tracking.md`](./domain-expiration-tracking.md) — **Shipped.** Supersedes
  [`archive/rdap-domain-expiration.md`](./archive/rdap-domain-expiration.md). Corrections: `app/Services/Domains/` not `modules/DomainExpiration`;
  3-state (green/yellow/red) not 4; `jeremykendall/php-domain-parser` instead of hand-rolled root-domain
  regex; rdap.org's 10-req/10-sec rate limit called out explicitly; exact `IssueCounter`/Blade
  integration steps spelled out.
- [`seo-indexability-watchdog.md`](./seo-indexability-watchdog.md) — **Shipped.** Supersedes
  [`archive/accidental-noindex-watchdog.md`](./archive/accidental-noindex-watchdog.md). Corrections: piggybacks on the existing 5-minute uptime probe instead
  of adding a redundant 6-hourly fetch; the WordPress-side `blog_public` signal is scoped as real,
  separate Companion-repo work rather than something already available; `bopoda/robots-txt-parser`
  (verified to correctly implement Allow/Disallow precedence) instead of hand-rolled parsing; a real DOM
  parser (`DOMDocument`/`DOMXPath`) instead of regex for the meta-tag check.

---

## Next cycle (2026-09-11)

- [`next-cycle-restore-closed-plugins-eol.md`](./next-cycle-restore-closed-plugins-eol.md) — operator-confirm Glacier restore for custom sites (two-step stage/apply, fail-closed), then WP.org closed-plugin audit + CISA KEV badges, then PHP EOL on `/capacity`. **Shipped** (restore flow, `clockwork:refresh-closed-plugins`,
  `clockwork:refresh-cisa-kev`). Implementation brief for Claude. Board items like DNSBL, Green Web, Safe Updates, and new host modules are explicitly out of scope.
- [`gemini-implementation-restore-closed-plugins-eol.md`](./gemini-implementation-restore-closed-plugins-eol.md) — the Gemini-ready build plan for the file above, written after verifying both repos' actual state (2026-09-11): most of Workstream 1A is already committed; locks the open design decisions (per-archive sha256 sidecars, ignore-user-abort + polled status instead of WP-cron, current-prefix-only SQL import, copy-over file apply, `BackgroundArtisan`-driven Control flow) and maps every step to real files, conventions, schedule slots, and tests.

## Clockwork Renegade (2026-09-12)

- [`clockwork-renegade.md`](./clockwork-renegade.md) — **Built** (separate `clockwork-renegade` repo).
  One deviation from the plan: Renegade updates itself from **GitHub Releases** (an `Update URI` header
  and a self-updater that verifies the release sha256), not wordpress.org's updater. Supersedes
  [`archive/companion-self-update.md`](./archive/companion-self-update.md) (see that file's header for
  why). A genuinely new, GPL-2.0-or-later plugin — **Clockwork Renegade** — built for actual submission
  to the wordpress.org plugin directory, targeting standalone/unmanaged sites (custom hosting, WP
  Engine, Kinsta). Scoped to what a ManageWP-Worker-style "connects to a central dashboard" plugin can
  contain under wordpress.org's guidelines: a full route-by-route keep/cut table against Companion's
  current REST surface, with exactly one hard cut (`CodeSnippetRoute` — confirmed unrestricted remote
  `eval()`, not carried over at all). (The plan said wordpress.org's own updater would be the whole story;
  see the status note above.) Covers the clean (non-fork-looking) repo setup, the activation/uninstall/
  i18n/nonce/escaping work Companion never needed as a private mu-plugin, `readme.txt` + disclosure
  requirements, the SVN release pipeline, and the much smaller Control-side change (pairing/variant
  detection only). Clockwork Companion itself is now a regular plugin too (no longer an mu-plugin).

