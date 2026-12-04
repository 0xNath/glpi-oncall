# CLAUDE.md — glpi-oncall

## Project overview

`glpi-oncall` is a GLPI 11 & 12 plugin (PHP >= 8.2, key `oncall`, namespace `GlpiPlugin\Oncall`, license `GPL-3.0-or-later`) providing:

1. **Rotations & Overrides** (`plugin/src/Schedule.php`, `Rotation.php`, `Override.php`) — deterministic daily/weekly on-call schedules per GLPI group & entity, temporary overrides (swaps, sick leave, holiday coverage), holiday calendar, and `Schedule::whoIsOnCall($groupId, $timestamp)`.
2. **P1 Escalation Engine** (`plugin/src/EscalationPolicy.php`, `EscalationEngine.php`) — multi-step escalation (L1 primary -> wait X min -> L2 secondary -> wait Y min -> Duty Manager) for P1 tickets and `glpi-warroom` incidents, dispatching fail-open via `glpi-realtime`, `glpi-chatbridge`, and HMAC-SHA256 signed n8n webhooks.
3. **Shift Handover Report** (`plugin/src/HandoverReport.php`) — structured shift handover summaries (active P1s, unresolved escalations, open warroom incidents), optionally enriched via `glpi-hive` (`ai:jobs`) with mandatory secret redaction.

## Engineering rules

- **Strict types**: every PHP file begins with `declare(strict_types=1);`.
- **Fail-open**: `plugin_init_oncall()`, hooks, and all external integrations must catch `\Throwable`, log, and never break GLPI request handling.
- **Secured config**: all secrets (`n8n_webhook_secret`, `chatbridge_token`, `hive_api_token`) are registered under `Hooks::SECURED_CONFIGS`.
- **Webhook security**: n8n webhooks require `https://`, sign `"{$timestamp}.{$body}"` with HMAC-SHA256 (`X-Oncall-Timestamp`, `X-Oncall-Signature: sha256=...`), and verify with `hash_equals` + replay tolerance.
- **CI pinning**: all GitHub Actions are pinned to full commit SHAs.
- **Verification**: run `php -l` on all PHP files and execute every `plugin/tests/*_test.php` before committing or tagging.
