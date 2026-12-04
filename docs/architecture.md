# Architecture

`glpi-oncall` is structured as a standalone, zero-external-dependency PHP 8.2+ GLPI plugin under `plugin/src/` (`GlpiPlugin\Oncall`).

## Core Components

```text
+-------------------------------------------------------------------+
|                         GLPI 11 / 12 Core                         |
|  Ticket Hooks (fail-open)  |  Cron / CLI  |  Hooks::SECURED_CONFIGS|
+-------------+-----------------------+--------------------+--------+
              |                       |                    |
              v                       v                    v
+-----------------------+   +--------------------+   +--------------+
| Schedule / Rotation / |<--| EscalationEngine & |-->| HandoverReport|
| Override / Holidays   |   | EscalationPolicy   |   | (+ redaction)|
+-----------------------+   +---------+----------+   +------+-------+
                                      |                     |
         +----------------------------+--------------+      |
         | (fail-open)                | (fail-open)  |      | (fail-open)
         v                            v              v      v
   glpi-realtime               glpi-chatbridge   n8n HTTPS  glpi-hive
   (WS live events)            (chat alerts)     (HMAC-256) (ai:jobs)
```

## 1. Schedule Resolution (`Schedule`, `Rotation`, `Override`)

- **Rotations (`Rotation`)**: Daily or weekly schedules anchored to an IANA timezone and local handoff `(dayOfWeek, hour, minute)`. Shift index computation uses exact UTC calendar-day arithmetic on local dates so Daylight Saving Time (23-hour and 25-hour days) never drifts handoff times.
- **Overrides (`Override`)**: Half-open `[startTimestamp, endTimestamp)` intervals for swaps, sick leave, holiday coverage, or manual overrides. Overlapping overrides are resolved deterministically by `(priority DESC, createdAt DESC, id DESC)`.
- **Holiday Calendar (`Schedule::addHoliday`)**: Local `Y-m-d` dates in the schedule's timezone with optional dedicated primary/secondary responders.
- **Precedence**:
  1. Active explicit `Override` matching `(timestamp, tier)`
  2. Holiday calendar responder for that tier (if configured)
  3. Active `Rotation` for that tier

## 2. P1 Escalation Engine (`EscalationPolicy`, `EscalationEngine`)

- Tracks incident lifecycles keyed by `incident_key` (e.g. `ticket:1234` or `warroom:55`).
- Advances unacknowledged incidents across ordered policy steps (`L1 Primary -> wait X min -> L2 Secondary -> wait Y min -> Duty Manager`).
- `acknowledge()` and `resolve()` immediately clear `next_step_at` and prevent any further paging.
- Every outbound channel (`glpi-realtime`, `glpi-chatbridge`, `n8n`) is isolated in a `try/catch (\Throwable)` block so a single channel outage never blocks escalation state progression or other channels.

## 3. Shift Handover (`HandoverReport`)

- Captures outgoing and incoming responders for `[shiftStart, shiftEnd)`, active P1 tickets, unresolved escalations, and open `glpi-warroom` incidents.
- Exports both structured JSON and Markdown.
- Optionally enqueues a redacted briefing job to `glpi-hive` (`ai:jobs`).
