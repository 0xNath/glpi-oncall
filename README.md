# glpi-oncall

[![CI](https://github.com/0xNath/glpi-oncall/actions/workflows/ci.yml/badge.svg)](https://github.com/0xNath/glpi-oncall/actions/workflows/ci.yml)
[![GLPI](https://img.shields.io/badge/GLPI-11%20%7C%2012-blue)](https://glpi-project.org/)
[![PHP](https://img.shields.io/badge/PHP-%3E%3D%208.2-777bb4)](https://www.php.net/)
[![License: GPL-3.0-or-later](https://img.shields.io/badge/License-GPL--3.0--or--later-green.svg)](LICENSE)

**On-call rotations, P1 escalation engine, and automated shift handover plugin for GLPI 11 & 12.**

Designed to work standalone in GLPI and integrate fail-open with [`glpi-realtime`](https://github.com/0xNath/glpi-realtime), `glpi-warroom`, `glpi-chatbridge`, `glpi-hive`, and [n8n](https://n8n.io/) (SMS/voice paging).

## Screenshots (GLPI 12)

| On-Call Schedule & Fatigue/Fairness Dashboard (`front/schedule.php`) | Plugin Configuration (`front/config.form.php`) |
|---|---|
| ![GLPI 12 On-Call Schedule with active responders, escalation policy, fairness KPIs and 7-day timeline](docs/img/schedule.png) | ![GLPI 12 On-Call plugin configuration](docs/img/config.png) |

## Features

- **Rotations & Overrides** (`Schedule`, `Rotation`, `Override`)
  - Daily and weekly on-call rotations per GLPI group and entity with IANA timezone & DST-safe handoff boundaries.
  - Temporary overrides (shift swaps, sick leave, manual overrides) with deterministic precedence (`priority` -> `createdAt` -> `id`) and half-open `[start, end)` intervals.
  - Holiday calendar with optional dedicated holiday primary/secondary coverage.
  - Deterministic `Schedule::whoIsOnCall(int $groupId, int $timestamp)` resolution for both primary and secondary responders.
- **P1 Escalation Engine** (`EscalationPolicy`, `EscalationEngine`)
  - Multi-step escalation policies (e.g. `L1 Primary -> wait 10 min -> L2 Secondary -> wait 15 min -> L3 Duty Manager`).
  - Triggered by unacknowledged P1 GLPI tickets or `glpi-warroom` incidents.
  - Acknowledgment or resolution immediately halts further escalation steps.
  - Fail-open dispatch to `glpi-realtime`, `glpi-chatbridge`, and **HMAC-SHA256 signed n8n webhooks** (`X-Oncall-Timestamp` + `X-Oncall-Signature: sha256=...`) for SMS/voice paging.
- **Automated Shift Handover Report** (`HandoverReport`)
  - Summarizes outgoing/incoming responders, active P1 tickets, unresolved escalations, and open `glpi-warroom` incidents in Markdown and JSON.
  - Optional AI briefing via `glpi-hive` (`ai:jobs`) with **mandatory secret redaction** (tokens, passwords, private keys, JWTs, URL credentials) before any payload leaves GLPI.
- **RFC 5545 iCalendar (`.ics`) Exporter** (`IcalExporter`)
  - Standards-compliant `VCALENDAR` / `VEVENT` feeds for personal or team schedules/rotations (UTC timestamps, CRLF endings, UTF-8-safe 75-octet folding, RFC 5545 text escaping, deterministic `UID`s, DST-safe transitions) compatible with Outlook, Thunderbird, Nextcloud, Google Calendar, and Apple Calendar.
- **Follow-the-Sun Multi-Timezone Scheduler** (`FollowTheSunScheduler`)
  - Chains regional schedules/rotations (e.g. EMEA `Europe/Paris`, AMER `America/New_York`, APAC `Asia/Tokyo`) across local business hours with exact 24/7 continuity validation and uncovered gap-minute detection.
- **On-Call Fatigue & Fairness Analyzer** (`FatigueAnalyzer`)
  - Tracks night pages (22:00–07:00), weekend hours, consecutive on-call days, and back-to-back shifts to compute a deterministic fatigue score (`healthy`, `watch`, `burnout_risk`), Jain's fairness index, and shift-swap recommendations.
- **Native GLPI 11 & 12 Tabler UI** (`front/schedule.php`, `front/config.form.php`)
  - "Who is on call right now" hero card (Primary, Backup, Escalation policy), weekly/monthly rotation timeline with override & holiday badges, Fatigue/Fairness KPI cards, 1-click `.ics` download, and Shift Handover Markdown export.
  - Strict CSP (`script-src 'self'`, `style-src 'self'`, zero inline scripts/styles/handlers).
- **GLPI 11 & 12 Security**
  - Fail-open `setup.php` and hook handlers, guarded `Hooks::CSRF_COMPLIANT` and GLPI 12 CSRF helpers.
  - Secrets encrypted at rest via `Hooks::SECURED_CONFIGS`.
  - HTTPS-only n8n webhook URL validation and constant-time HMAC signature verification (`hash_equals`).

## Quick Start

```php
<?php

use GlpiPlugin\Oncall\EscalationEngine;
use GlpiPlugin\Oncall\EscalationPolicy;
use GlpiPlugin\Oncall\Rotation;
use GlpiPlugin\Oncall\Schedule;

$schedule = new Schedule(id: 1, name: 'Core SRE', groupId: 42, entityId: 0, timezone: 'Europe/Paris');
$schedule->addRotation(new Rotation(
    id: 1,
    scheduleId: 1,
    tier: Rotation::TIER_PRIMARY,
    cadence: Rotation::CADENCE_WEEKLY,
    intervalLength: 1,
    handoffDayOfWeek: 1, // Monday
    handoffHour: 9,
    handoffMinute: 0,
    timezone: 'Europe/Paris',
    startTimestamp: strtotime('2026-01-05 09:00:00 Europe/Paris'),
    members: [101, 102, 103],
));
Schedule::register($schedule);

$oncall = Schedule::whoIsOnCall(42, time());
// $oncall['primary']['user_id'], $oncall['secondary']['user_id']
```

## Running Tests Locally

```bash
find plugin -name '*.php' -print0 | xargs -0 -n1 php -l
for t in plugin/tests/*_test.php; do php "$t"; done
```

## Documentation

- [Architecture](docs/architecture.md)
- [Security Model](docs/security.md)
- [Integrations (`glpi-realtime`, `glpi-warroom`, `glpi-chatbridge`, `glpi-hive`, n8n)](docs/integrations.md)
- [Roadmap](docs/roadmap.md)
- [Changelog](CHANGELOG.md)

## License

GNU General Public License v3.0 or later ([LICENSE](LICENSE)).
