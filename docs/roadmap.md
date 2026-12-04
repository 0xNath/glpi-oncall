# Roadmap

## v0.1.0 (Current)

- Core rotation engine (daily/weekly, IANA timezone & DST-safe handoff math)
- Overrides (swaps, sick leave, holiday calendar, deterministic precedence)
- Multi-step P1 escalation engine (`L1 -> L2 -> Duty Manager`) with acknowledgment halt
- Fail-open integrations (`glpi-realtime`, `glpi-chatbridge`, `glpi-warroom`, `glpi-hive`, signed n8n webhooks)
- Shift handover report generator (Markdown + JSON) with secret redaction
- Standalone PHP unit test suite and GitHub Actions CI (PHP 8.2 / 8.3 / 8.4)

## v0.2.0 (Planned)

- GLPI admin UI pages (`front/schedule.php`, `front/config.form.php`) and Twig templates
- GLPI `CronTask` runner for automatic escalation ticks and scheduled shift handovers
- Persistent MariaDB repositories backed by `plugin/sql/install.sql`
- iCalendar (`.ics`) export for on-call schedules

## v0.3.0 (Planned)

- Multi-layer schedules (business hours vs. after-hours follow-the-sun layers)
- Escalation SLA analytics (MTTA / MTTR per group and entity)
- End-to-end integration tests against live GLPI 11 & 12 containers
