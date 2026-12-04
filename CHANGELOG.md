# Changelog

All notable changes to `glpi-oncall` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.2.0] - 2026-12-04

### Added

- **RFC 5545 iCalendar (`.ics`) Exporter** (`IcalExporter`): generates RFC 5545 `VCALENDAR` / `VEVENT` feeds for any user or team schedule/rotation with UTC `DTSTART`/`DTEND`/`DTSTAMP`, strict CRLF (`\r\n`) line endings, UTF-8-safe 75-octet line folding, escaped `SUMMARY`/`DESCRIPTION`, deterministic `UID`s, and DST-safe boundary transitions.
- **Follow-the-Sun Multi-Timezone Scheduler** (`FollowTheSunScheduler`): chains regional rotations/schedules (e.g. EMEA `Europe/Paris`, AMER `America/New_York`, APAC `Asia/Tokyo`) with exact UTC interval sweep-line 24/7 continuity validation, uncovered gap-minute detection (including DST mismatch gaps), and overlap priority tie-breaking.
- **On-Call Fatigue & Fairness Analyzer** (`FatigueAnalyzer`): evaluates night pages (22:00–07:00 local time), weekend hours, consecutive on-call days, and back-to-back shifts per responder to compute a deterministic fatigue risk score (`healthy`, `watch`, `burnout_risk`), Jain's team fairness index, and actionable shift-swap recommendations.
- **Native GLPI 11 & 12 Tabler Schedule & Config UI** (`front/config.form.php`, `front/schedule.php`, `public/css/oncall.css`, `public/js/oncall.js`):
  - Full plugin configuration form with guarded GLPI 12 CSRF helpers and preserved `Hooks::SECURED_CONFIGS` secrets.
  - Schedule dashboard featuring a "Who is on call right now" hero card (Primary, Backup, Escalation policy), weekly/monthly rotation timeline table with override & holiday badges, Fatigue/Fairness KPI cards, 1-click `.ics` download, and Shift Handover Markdown export/copy.
  - Strict CSP compliant (`script-src 'self'`, `style-src 'self'`, zero inline `<script>`, `<style>`, `style=`, or inline event handlers).
- Unit test suites `plugin/tests/ical_exporter_test.php`, `plugin/tests/follow_the_sun_test.php`, and `plugin/tests/fatigue_analyzer_test.php`.

## [0.1.0] - 2026-12-03

### Added

- GLPI 11 & 12 plugin scaffold (`plugin/setup.php`, `plugin/hook.php`, `plugin/sql/install.sql`, `plugin/src/Config.php`) with fail-open initialization and `Hooks::SECURED_CONFIGS` registration.
- Deterministic daily/weekly on-call rotations (`Rotation`), temporary overrides (`Override`), holiday calendar, and `Schedule::whoIsOnCall(groupId, timestamp)` resolution (`Schedule`) with timezone and DST-safe boundary math.
- Multi-step P1 escalation policies (`EscalationPolicy`) and engine (`EscalationEngine`) supporting P1 tickets and `glpi-warroom` incidents, acknowledgment/resolution halt, fail-open `glpi-realtime` and `glpi-chatbridge` dispatch, and HMAC-SHA256 signed n8n webhook delivery.
- Automated shift handover report generator (`HandoverReport`) with Markdown/JSON output, secret redaction, and optional fail-open `glpi-hive` (`ai:jobs`) enrichment.
- Comprehensive standalone PHP unit test suite (`plugin/tests/*_test.php`) and GitHub Actions CI matrix (PHP 8.2, 8.3, 8.4) with SHA-pinned actions.
- Documentation covering architecture, security, ecosystem integrations, and roadmap.
