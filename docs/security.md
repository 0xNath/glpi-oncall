# Security Model

## 1. Secrets at Rest (`Hooks::SECURED_CONFIGS`)

All sensitive plugin settings are declared in `GlpiPlugin\Oncall\Config::SECURED_KEYS` and registered with GLPI's `Hooks::SECURED_CONFIGS` in `plugin/setup.php`:

- `n8n_webhook_secret`
- `chatbridge_token`
- `hive_api_token`

GLPI encrypts these keys transparently at rest using its instance key.

## 2. Fail-Open Execution

`plugin_init_oncall()`, `plugin_oncall_item_add()`, `plugin_oncall_item_update()`, and all outbound dispatchers wrap execution in `try / catch (\Throwable)`. Errors are logged via `error_log` and recorded in escalation history, ensuring GLPI ticket workflows remain available even if paging or AI services are unreachable.

## 3. Signed n8n Webhooks (HMAC-SHA256)

Every outgoing n8n webhook request includes:

- `X-Oncall-Event`: event name (e.g. `oncall.escalation.triggered`)
- `X-Oncall-Timestamp`: Unix epoch seconds
- `X-Oncall-Signature`: `sha256=<hex>` computed over `"{$timestamp}.{$rawJsonBody}"`

Verification (`EscalationEngine::verifyWebhookSignature()`) uses:

- Constant-time comparison (`hash_equals`) to prevent timing attacks.
- Configurable replay protection window (default `300` seconds).
- Strict HTTPS scheme enforcement (`EscalationEngine::validateWebhookUrl()`) with `CURLOPT_FOLLOWLOCATION => false` and `CURLOPT_PROTOCOLS => CURLPROTO_HTTPS` to mitigate SSRF and redirect-based downgrade attacks.

## 4. Mandatory Secret Redaction for `glpi-hive`

Before dispatching shift handover context to `glpi-hive` (`ai:jobs`), `HandoverReport::redactArray()` and `HandoverReport::redactSecrets()` scrub:

- PEM private key blocks
- `Authorization: Bearer|Basic|Token ...` headers and standalone Bearer tokens
- Credentials embedded in URLs (`scheme://user:pass@host`)
- Known API token prefixes (`ghp_`, `gho_`, `github_pat_`, `sk-`, `AKIA`, `xox*`)
- JWTs (`eyJ...`)
- Key/value secret fields (`password`, `secret`, `api_key`, `access_token`, `webhook_secret`, `private_key`, etc.)

Redaction is enabled by default (`hive_redact_secrets = 1`) and also applied to returned AI summaries.
