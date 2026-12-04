# glpi-oncall: notes for coding agents

On-call rotations, P1 escalation engine, and automated shift handover plugin for GLPI 11 and 12 (`plugin/`, PHP >= 8.2, namespace `GlpiPlugin\Oncall`, plugin key `oncall`).

`CLAUDE.md` is the repository rulebook; every rule in it applies to any agent working here.

## Essentials

- Code, comments, docs, and commit messages in **English**.
- Keep `plugin/setup.php` and all external dispatchers (`glpi-realtime`, `glpi-chatbridge`, `glpi-warroom`, `glpi-hive`, n8n webhooks) strictly **fail-open** so GLPI never blocks on on-call or paging errors.
- Every secret stored in GLPI config MUST be listed in `GlpiPlugin\Oncall\Config::SECURED_KEYS` and registered via `Hooks::SECURED_CONFIGS`.
- Never send unredacted ticket/incident text to `glpi-hive` (`ai:jobs`): `HandoverReport::redactSecrets()` / `redactArray()` must run before dispatch.
- Every bug fix comes with a regression test in `plugin/tests/*_test.php`.
- Pin all GitHub Actions in `.github/workflows/` to full commit SHAs with a version comment.
- Verify locally before committing:
  - `find plugin -name '*.php' -print0 | xargs -0 -n1 php -l`
  - `for t in plugin/tests/*_test.php; do php "$t"; done`
