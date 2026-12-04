# Ecosystem Integrations

All integrations are optional and strictly **fail-open**: `glpi-oncall` operates standalone if any sibling plugin or external service is absent or temporarily unavailable.

## 1. `glpi-realtime`

When `realtime_enabled` is active and `GlpiPlugin\Realtime\EventBus` is present, `EscalationEngine` publishes live events:

- `oncall.escalation.triggered`
- `oncall.escalation.step`
- `oncall.escalation.acknowledged`

This allows GLPI dashboards and war room views to update escalation badges in real time without polling.

## 2. `glpi-warroom`

`EscalationEngine::trigger()` accepts `source => 'warroom'` alongside `source => 'ticket'`. Open war room incidents can also be passed into `HandoverReport::generate()` so incoming on-call responders see active war rooms and their incident commanders.

## 3. `glpi-chatbridge`

When `chatbridge_enabled` is active, escalation triggers, step promotions, and acknowledgments are posted to the configured `chatbridge_channel` (default `incidents-p1`) via `GlpiPlugin\Chatbridge\Notifier`.

## 4. n8n (SMS / Voice Paging)

Configure `n8n_webhook_url` (HTTPS required) and `n8n_webhook_secret`. On each escalation step targeting `n8n`, `EscalationEngine` sends a signed `POST` JSON payload.

In n8n, verify the request before triggering Twilio / OVH SMS / voice call nodes:

1. Read headers `x-oncall-timestamp` and `x-oncall-signature`.
2. Reject if `abs(now - timestamp) > 300`.
3. Compute `sha256=` + `HMAC_SHA256(secret, timestamp + "." + rawBody)` and compare in constant time.

## 5. `glpi-hive` (`ai:jobs`)

When `hive_enabled` is turned on, `HandoverReport::generate()` enqueues a redacted `oncall.handover.summary` job on the configured queue (`ai:jobs` by default). If `glpi-hive` is unavailable or throws an error, the handover report is still generated without the AI summary section (`hive_enriched = false`).
