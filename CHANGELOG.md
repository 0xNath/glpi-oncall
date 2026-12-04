# Changelog

All notable changes to `glpi-oncall` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.1.0] - 2026-12-03

### Added

- GLPI 11 & 12 plugin scaffold (`plugin/setup.php`, `plugin/hook.php`, `plugin/sql/install.sql`, `plugin/src/Config.php`) with fail-open initialization and `Hooks::SECURED_CONFIGS` registration.
- Deterministic daily/weekly on-call rotations (`Rotation`), temporary overrides (`Override`), holiday calendar, and `Schedule::whoIsOnCall(groupId, timestamp)` resolution (`Schedule`) with timezone and DST-safe boundary math.
- Multi-step P1 escalation policies (`EscalationPolicy`) and engine (`EscalationEngine`) supporting P1 tickets and `glpi-warroom` incidents, acknowledgment/resolution halt, fail-open `glpi-realtime` and `glpi-chatbridge` dispatch, and HMAC-SHA256 signed n8n webhook delivery.
- Automated shift handover report generator (`HandoverReport`) with Markdown/JSON output, secret redaction, and optional fail-open `glpi-hive` (`ai:jobs`) enrichment.
- Comprehensive standalone PHP unit test suite (`plugin/tests/*_test.php`) and GitHub Actions CI matrix (PHP 8.2, 8.3, 8.4) with SHA-pinned actions.
- Documentation covering architecture, security, ecosystem integrations, and roadmap.
