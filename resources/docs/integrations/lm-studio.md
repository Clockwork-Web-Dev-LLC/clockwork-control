---
title: LM Studio (local LLM) — not implemented
section: Integrations
order: 110
updated: 2026-11-12
author: Aaron Reimann
tags: [integrations, ai, llm, local, lm-studio, not-implemented]
---

> **Status: not implemented.** There is no LM Studio integration in Control today. Nothing calls a local LLM, and there is no nginx-log threat analyzer. This page exists so nobody goes looking for one.

## What actually exists

Only four config keys in `config/clockwork.php` under `lm_studio`, read from `.env`:

| Env var | Default |
|---|---|
| `CLOCKWORK_LM_STUDIO_BASE_URL` | `http://localhost:1234/v1` |
| `CLOCKWORK_LM_STUDIO_MODEL` | `meta-llama-3-8b-instruct` |
| `CLOCKWORK_LM_STUDIO_API_KEY` | `lm-studio` |
| `CLOCKWORK_LM_STUDIO_TIMEOUT` | `120` |

No code reads them. Setting them changes nothing.

## What earlier docs described

Older versions of this page (and a few others) described an analyzer that sent batches of nginx access-log lines to a local LM Studio server to score them as malicious/suspicious/benign, with the verdict landing in the review queue. That analyzer was planned but never built:

- nginx log lines go into `threat_logs` (`clockwork:tail-nginx-logs`) and through [Exploit Shield](/docs/features/exploit-shield)'s fixed signatures — no LLM involved.
- The `llm_verdict` / `llm_reasoning` columns on bans and queue entries are only ever filled in by Exploit Shield (a fixed "malicious / auto-banned" note) or left empty by the lockout pulls.
- The only LLM Control talks to is [OpenRouter](/docs/integrations/openrouter), and only for [AiRemedy](/docs/features/ai-remedy) server/site diagnoses — a cloud API, not a local model.

The idea (keep raw visitor logs on your own hardware, use an OpenAI-compatible local endpoint) is still sound; see `plans/llm-auto-heal.md` for where it was last discussed. If it ever gets built, this page gets rewritten.
