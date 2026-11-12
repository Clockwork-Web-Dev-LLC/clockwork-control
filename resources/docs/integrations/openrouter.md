---
title: OpenRouter (AiRemedy Cloud LLM Engine)
section: Integrations
order: 112
updated: 2026-11-12
author: Aaron Reimann
tags: [integrations, ai, openrouter, llm, claude, airemedy, self-healing, diagnostics]
tracks: [modules/AiRemedy/src/Services/OpenRouterClient.php, modules/AiRemedy/src/Services/ServerTelemetryCollector.php, modules/AiRemedy/src/Services/AiRemedyTriager.php, modules/AiRemedy/src/Services/ServerSiteContext.php, config/clockwork.php]
---

OpenRouter serves as the unified cloud LLM gateway powering [AiRemedy](/docs/features/ai-remedy), Clockwork Control's autonomous server diagnostic and self-healing engine. Through OpenRouter, Clockwork leverages frontier reasoning models—by default **Anthropic Claude Sonnet 4.5**, with Claude Haiku 4.5, Claude Sonnet 4, GPT-4o, GPT-4o Mini, and DeepSeek-V3 selectable in AiRemedy Settings—to analyze raw SSH telemetry snapshots, determine root causes of performance spikes, and synthesize safe bash remediation commands.

## Why We Use OpenRouter

Rather than pinning Clockwork Control to a single proprietary SDK or provider account:
1. **Model Flexibility**: Switch between Claude Sonnet 4.5 (the default), Claude Haiku 4.5, GPT-4o, and cost-effective open-weights models without changing application code.
2. **Unified Billing & Rate Limits**: One prepaid balance covers all upstream AI providers with no individual enterprise contracts or tier minimums.
3. **Sub-Penny Precision Tracking**: Every diagnostic run tracks actual input and output tokens consumed, recording the exact cost (typically $0.004 to $0.012 per incident) directly in the audit log.
4. **Fallback & Reliability**: OpenRouter provides automated routing and failover across model providers if upstream APIs experience degraded performance.

---

## Configuration & Setup

### 1. Obtain an API Key
Generate an API key in your [OpenRouter Dashboard](https://openrouter.ai/keys).

### 2. Configure Credentials
The API key lives only in `.env` — never in the database. You can configure it via:
- **Fleet Setup Checklist** (`/setup`): Click the gear icon on the AiRemedy card to open the limits and credentials modal.
- **Dedicated Limits & Credentials Hub** (`/settings/integrations/ai-remedy/limits`): Configure `.env` credentials, vendor rate limits, and client connection tunables.
- **AiRemedy Settings** (`/ai-remedy/settings`): Input your API key directly on the module configuration page.
- **Direct `.env` edit**: Add `OPENROUTER_API_KEY=sk-or-v1-...` to your root `.env` file.

Saving via any UI interface writes atomically to `.env` using `EnvCredentialManager` and `OpenRouterClient::setApiKey()`, purging any legacy database records.

### 3. Choose a Model
The model is picked in **AiRemedy Settings** and stored as the `clockwork.ai_remedy.model` setting; it defaults to `anthropic/claude-sonnet-4.5` (`OpenRouterClient::DEFAULT_MODEL`). There is no env var for the model. The API endpoint (`https://openrouter.ai/api/v1/chat/completions`) and timeouts (30s for diagnosis, 10s for the connection test) are fixed in `OpenRouterClient`.

---

## Exactly what we send

Every diagnosis is one `POST https://openrouter.ai/api/v1/chat/completions` with your key as a bearer token, fixed `HTTP-Referer` / `X-Title` headers naming Clockwork Control, the chosen model, `temperature: 0.1`, JSON response format, and two messages: a fixed system prompt (rules for the model) and a user message with the incident data.

**Server spike** (`diagnoseServerSpike`): the trigger reason plus the telemetry snapshot — server id and hostname, uptime, load average, core count, memory and disk usage, top CPU/memory processes (user, PID, CPU %, memory %, full command line), service states, up to ~1,500 characters of recent nginx error-log lines, a redacted raw-output excerpt (≤ 4,000 chars), and the server's WordPress sites (**domain**, **site user**, **WordPress path**) so the model can propose real paths.

**Site downtime** (`diagnoseSiteDowntime`): the **domain**, HTTP status, response time, probe error, site user and path, the server's name, hostname, provider, vCPUs and memory, and the SSH diagnostics.

**Before sending**, `ServerTelemetryCollector::sanitizeOutput()` redacts passwords and tokens in command lines and logs (bearer tokens, `-p…`/`--password …`/`--dbpass=` style flags, `mysql`/`sshpass -p`, `*_PASS`/`*_PWD`/`*_SECRET`/`*_TOKEN` env assignments, `curl -u user:pass`, `Authorization` headers, `user:pass@` URLs, password-reset keys, `sk-…` API keys, PEM private keys) — before truncation, so a cut can't leave half a secret unmatched. Invalid UTF-8 is replaced rather than letting the encoder drop the whole telemetry.

All incident data sits inside one `<untrusted_telemetry_XXXX>` block with a **random per-request suffix**; angle brackets in the data are escaped, so nothing in a log line or process name can close the block and talk to the model as instructions.

**Not sent:** your OpenRouter key aside, no Control credentials, SSH passwords, Companion secrets, or client contact data. **Sent on purpose:** hostnames, site domains and site users. Whether that's acceptable is your call — if not, leave AiRemedy disabled.

The connection test sends a one-line prompt to `meta-llama/llama-3.2-1b-instruct` and nothing about your fleet.

---

## Diagnostic Check & Health Verification

AiRemedy registers an official diagnostic check (`AiRemedyCheck`) with Clockwork's system diagnostics suite:
- Open **Diagnostics** (`/diagnostics`) to see whether the OpenRouter key is configured; the check is contributed via `AiRemedyServiceProvider::diagnosticCheck()`.
- On **AiRemedy Settings**, click **[Test Connection]** (`POST /ai-remedy/test-connection`) or test from the limits modal on `/setup` / `/settings/integrations` (`POST /settings/integrations/ai-remedy/test`) to send a tiny completion request (`meta-llama/llama-3.2-1b-instruct`) through OpenRouter and confirm the key works.

---

## Security, Rate Limiting & Safety Guardrails

Because AiRemedy issues SSH commands and interacts with external AI APIs, strict security guardrails are enforced:

1. **Authentication & Session Revocation**:
   All AiRemedy routes are protected by the `['web', 'auth', 'active']` middleware pipeline, and everything that spends tokens or touches a server (settings, test connection, simulate, diagnose, execute, hide/delete runs) is additionally **admin-only**. Operators can read the incident log, run pages and accuracy report, and record verdicts.
2. **Abuse & Cost Rate Limiting**:
   Costly endpoints are throttled via Laravel's rate limiter:
   - `POST /ai-remedy/test-connection`: 10 requests / minute
   - `POST /ai-remedy/simulate`: 10 requests / minute
   - `POST /ai-remedy/servers/{server}/diagnose`: 15 requests / minute
   - `POST /ai-remedy/runs/{run}/execute`: 10 requests / minute
3. **Vendor Limits & Operator Tunables (`ServiceRateLimitRegistry`)**:
   OpenRouter is registered in `ServiceRateLimitRegistry` with vendor default limits:
   - Standard Rate Limit: 200 requests / minute (varies by tier and downstream provider).
   - Monitored response headers: `X-RateLimit-Limit`, `X-RateLimit-Remaining`, `X-RateLimit-Reset`.
   - Default operator tunables: 45s HTTP timeout, concurrency of 2, 100ms pacing delay, 2 retry attempts.
   - Configurable at `/settings/integrations/ai-remedy/limits` and within the `/setup` checklist modal.
4. **Command Safety Guard**:
   Every command proposed by OpenRouter is validated against `CommandSafetyGuard`. Destructive operations (e.g. `rm -rf`, raw disk formatting, dropping databases, altering firewall rules) are categorized as **Tier 3 (Prohibited)** or **Unfixable** and are permanently blocked from execution.
5. **SSH Non-Zero Exit Code Handling**:
   The execution engine checks `$session->getExitStatus()`. If any bash command exits with code 1 or fails (such as an unmet `sudo` password prompt), the incident transitions to `STATUS_FAILED` rather than generating false-positive resolutions.
6. **Real-Time Chat Alerts**:
   Outcomes from OpenRouter diagnostics are instantly broadcast to Slack and Mattermost channels via `ai_remedy_triaged` and `ai_remedy_executed` chat webhook events.

---

## Files & Implementation

- `modules/AiRemedy/src/Services/OpenRouterClient.php` — HTTP client handling OpenRouter payload formatting, token tracking, and error handling.
- `modules/AiRemedy/src/AiRemedyCheck.php` — Diagnostics check implementation registered in `AiRemedyServiceProvider`.
- `modules/AiRemedy/src/Services/AiRemedyTriager.php` — Orchestrates read-only SSH telemetry probes and LLM prompting.
- `modules/AiRemedy/src/Services/RemedyExecutor.php` — SSH execution engine with exit-status validation.
- `app/Support/ServiceRateLimitRegistry.php` — Official vendor rate limits, fleet impact projections, and default connection tunables for OpenRouter.
- `app/Support/EnvCredentialManager.php` — Direct `.env` key mapping for `OPENROUTER_API_KEY`.
- `config/clockwork.php` → `ai_remedy.openrouter_api_key` (reads `OPENROUTER_API_KEY`).
