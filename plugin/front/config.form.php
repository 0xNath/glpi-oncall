<?php

/**
 * -------------------------------------------------------------------------
 * glpi-oncall - On-call rotations, P1 escalations & shift handover for GLPI
 * -------------------------------------------------------------------------
 *
 * LICENSE: GPL-3.0-or-later
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

$glpiIncludes = dirname(__DIR__, 3) . '/inc/includes.php';
if (is_file($glpiIncludes)) {
    include $glpiIncludes;
}

use GlpiPlugin\Oncall\Config;

if (class_exists(\Session::class) && method_exists(\Session::class, 'checkRight')) {
    \Session::checkRight('config', defined('UPDATE') ? UPDATE : 2);
}

$escape = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$current = Config::all();
$errors = [];
$saved = false;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['oncall_save_config'])) {
    if (class_exists(\Session::class) && method_exists(\Session::class, 'checkCSRF')) {
        \Session::checkCSRF($_POST);
    }

    $timezone = trim((string) ($_POST['default_timezone'] ?? 'UTC'));
    if ($timezone === '' || !in_array($timezone, timezone_identifiers_list(), true)) {
        $errors[] = 'Invalid IANA timezone identifier.';
    }

    $p1Threshold = (int) ($_POST['p1_priority_threshold'] ?? 5);
    if ($p1Threshold < 1 || $p1Threshold > 6) {
        $errors[] = 'P1 priority threshold must be between 1 and 6.';
    }

    $lookbackHours = (int) ($_POST['handover_lookback_hours'] ?? 24);
    if ($lookbackHours < 1 || $lookbackHours > 168) {
        $errors[] = 'Handover lookback hours must be between 1 and 168.';
    }

    $n8nUrl = trim((string) ($_POST['n8n_webhook_url'] ?? ''));
    if ($n8nUrl !== '' && !str_starts_with(strtolower($n8nUrl), 'https://')) {
        $errors[] = 'n8n webhook URL must use HTTPS (https://...).';
    }

    $n8nTimeout = (int) ($_POST['n8n_timeout_seconds'] ?? 5);
    if ($n8nTimeout < 1 || $n8nTimeout > 30) {
        $errors[] = 'n8n timeout must be between 1 and 30 seconds.';
    }

    $chatChannel = trim((string) ($_POST['chatbridge_channel'] ?? 'incidents-p1'));
    if ($chatChannel === '') {
        $chatChannel = 'incidents-p1';
    }

    $hiveQueue = trim((string) ($_POST['hive_queue_key'] ?? 'ai:jobs'));
    if ($hiveQueue === '') {
        $hiveQueue = 'ai:jobs';
    }

    if ($errors === []) {
        $payload = [
            'default_timezone'        => $timezone,
            'p1_priority_threshold'   => $p1Threshold,
            'handover_lookback_hours' => $lookbackHours,
            'realtime_enabled'        => isset($_POST['realtime_enabled']) ? 1 : 0,
            'chatbridge_enabled'      => isset($_POST['chatbridge_enabled']) ? 1 : 0,
            'chatbridge_channel'      => $chatChannel,
            'warroom_enabled'         => isset($_POST['warroom_enabled']) ? 1 : 0,
            'n8n_webhook_url'         => $n8nUrl,
            'n8n_timeout_seconds'     => $n8nTimeout,
            'hive_enabled'            => isset($_POST['hive_enabled']) ? 1 : 0,
            'hive_queue_key'          => $hiveQueue,
            'hive_redact_secrets'     => isset($_POST['hive_redact_secrets']) ? 1 : 0,
        ];

        // Secured keys: only overwrite when a new secret is entered or explicit clear is checked.
        foreach (Config::SECURED_KEYS as $secretKey) {
            $clearFlag = isset($_POST['clear_' . $secretKey]);
            $newSecret = (string) ($_POST[$secretKey] ?? '');
            if ($clearFlag) {
                $payload[$secretKey] = '';
            } elseif ($newSecret !== '') {
                $payload[$secretKey] = $newSecret;
            }
        }

        if (class_exists(\Config::class) && method_exists(\Config::class, 'setConfigurationValues')) {
            \Config::setConfigurationValues(Config::CONTEXT, $payload);
        }
        $current = array_merge($current, $payload);
        $saved = true;
    }
}

$csrfToken = (class_exists(\Session::class) && method_exists(\Session::class, 'getNewCSRFToken'))
    ? (string) \Session::getNewCSRFToken()
    : '';

$commonTimezones = [
    'UTC',
    'Europe/Paris',
    'Europe/London',
    'Europe/Berlin',
    'America/New_York',
    'America/Chicago',
    'America/Los_Angeles',
    'Asia/Tokyo',
    'Asia/Singapore',
    'Australia/Sydney',
];
if (!in_array((string) $current['default_timezone'], $commonTimezones, true)) {
    array_unshift($commonTimezones, (string) $current['default_timezone']);
}

if (class_exists(\Html::class) && method_exists(\Html::class, 'header')) {
    \Html::header(
        'On-Call Rotations & P1 Escalation',
        $_SERVER['PHP_SELF'] ?? '',
        'config',
        'plugins'
    );
}
?>
<link rel="stylesheet" href="../public/css/oncall.css">
<div class="container-fluid oncall-page">
    <div class="page-header d-print-none mb-3">
        <div class="row align-items-center">
            <div class="col">
                <div class="page-pretitle">GLPI On-Call Plugin</div>
                <h2 class="page-title">
                    <i class="ti ti-settings me-2"></i>On-Call Configuration
                </h2>
            </div>
            <div class="col-auto ms-auto d-print-none">
                <a href="schedule.php" class="btn btn-primary">
                    <i class="ti ti-calendar-time me-1"></i>Open On-Call Schedule
                </a>
            </div>
        </div>
    </div>

    <?php if ($saved): ?>
        <div class="alert alert-success alert-dismissible" role="alert">
            <div class="d-flex">
                <div><i class="ti ti-check me-2"></i></div>
                <div>Configuration saved successfully. Secrets are encrypted at rest via GLPI secured configs.</div>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($errors !== []): ?>
        <div class="alert alert-danger" role="alert">
            <h4 class="alert-title"><i class="ti ti-alert-triangle me-1"></i>Validation error</h4>
            <ul class="mb-0">
                <?php foreach ($errors as $err): ?>
                    <li><?= $escape($err) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="post" action="config.form.php" autocomplete="off">
        <?php if ($csrfToken !== ''): ?>
            <input type="hidden" name="_glpi_csrf_token" value="<?= $escape($csrfToken) ?>">
        <?php endif; ?>
        <input type="hidden" name="oncall_save_config" value="1">

        <div class="row row-cards">
            <div class="col-lg-6">
                <div class="card">
                    <div class="card-header">
                        <h3 class="card-title"><i class="ti ti-clock me-2"></i>General &amp; Escalation Defaults</h3>
                    </div>
                    <div class="card-body">
                        <div class="mb-3">
                            <label class="form-label" for="oncall-default-timezone">Default IANA Timezone</label>
                            <select class="form-select" id="oncall-default-timezone" name="default_timezone">
                                <?php foreach ($commonTimezones as $tz): ?>
                                    <option value="<?= $escape($tz) ?>"<?= $tz === (string) $current['default_timezone'] ? ' selected' : '' ?>>
                                        <?= $escape($tz) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <small class="form-hint">Used for default rotations, fatigue night hours (22:00–07:00), and handover timestamps.</small>
                        </div>

                        <div class="mb-3">
                            <label class="form-label" for="oncall-p1-threshold">P1 Priority Threshold (1–6)</label>
                            <input
                                type="number"
                                class="form-control"
                                id="oncall-p1-threshold"
                                name="p1_priority_threshold"
                                min="1"
                                max="6"
                                value="<?= (int) $current['p1_priority_threshold'] ?>"
                            >
                            <small class="form-hint">Tickets at or above this GLPI priority trigger the P1 escalation engine (default: 5 = Very High / Major).</small>
                        </div>

                        <div class="mb-0">
                            <label class="form-label" for="oncall-handover-lookback">Handover Lookback Window (hours)</label>
                            <input
                                type="number"
                                class="form-control"
                                id="oncall-handover-lookback"
                                name="handover_lookback_hours"
                                min="1"
                                max="168"
                                value="<?= (int) $current['handover_lookback_hours'] ?>"
                            >
                            <small class="form-hint">Hours included in automated shift handover reports.</small>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-lg-6">
                <div class="card">
                    <div class="card-header">
                        <h3 class="card-title"><i class="ti ti-bell-ringing me-2"></i>n8n Paging Webhook (HMAC-SHA256)</h3>
                    </div>
                    <div class="card-body">
                        <div class="mb-3">
                            <label class="form-label" for="oncall-n8n-url">n8n Webhook URL (HTTPS only)</label>
                            <input
                                type="url"
                                class="form-control"
                                id="oncall-n8n-url"
                                name="n8n_webhook_url"
                                placeholder="https://n8n.example.org/webhook/glpi-oncall"
                                value="<?= $escape((string) $current['n8n_webhook_url']) ?>"
                            >
                            <small class="form-hint">Signed with <code>X-Oncall-Timestamp</code> and <code>X-Oncall-Signature: sha256=...</code>.</small>
                        </div>

                        <div class="mb-3">
                            <label class="form-label" for="oncall-n8n-secret">
                                HMAC Signing Secret
                                <?php if ((string) $current['n8n_webhook_secret'] !== ''): ?>
                                    <span class="badge bg-green-lt ms-1">Configured</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary-lt ms-1">Not set</span>
                                <?php endif; ?>
                            </label>
                            <input
                                type="password"
                                class="form-control"
                                id="oncall-n8n-secret"
                                name="n8n_webhook_secret"
                                placeholder="Leave blank to keep existing secret"
                                value=""
                            >
                            <label class="form-check mt-2">
                                <input class="form-check-input" type="checkbox" name="clear_n8n_webhook_secret" value="1" data-oncall-clear-secret="n8n_webhook_secret">
                                <span class="form-check-label">Clear stored HMAC secret</span>
                            </label>
                        </div>

                        <div class="mb-0">
                            <label class="form-label" for="oncall-n8n-timeout">Webhook Timeout (seconds)</label>
                            <input
                                type="number"
                                class="form-control"
                                id="oncall-n8n-timeout"
                                name="n8n_timeout_seconds"
                                min="1"
                                max="30"
                                value="<?= (int) $current['n8n_timeout_seconds'] ?>"
                            >
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-lg-6">
                <div class="card">
                    <div class="card-header">
                        <h3 class="card-title"><i class="ti ti-plug-connected me-2"></i>GLPI Ecosystem Bridges</h3>
                    </div>
                    <div class="card-body">
                        <div class="mb-3">
                            <label class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="realtime_enabled" value="1"<?= (int) $current['realtime_enabled'] === 1 ? ' checked' : '' ?>>
                                <span class="form-check-label">Enable <code>glpi-realtime</code> live escalation broadcasts</span>
                            </label>
                        </div>

                        <div class="mb-3">
                            <label class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="warroom_enabled" value="1"<?= (int) $current['warroom_enabled'] === 1 ? ' checked' : '' ?>>
                                <span class="form-check-label">Enable <code>glpi-warroom</code> P1 incident linking</span>
                            </label>
                        </div>

                        <div class="mb-3">
                            <label class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="chatbridge_enabled" value="1"<?= (int) $current['chatbridge_enabled'] === 1 ? ' checked' : '' ?>>
                                <span class="form-check-label">Enable <code>glpi-chatbridge</code> alert notifications</span>
                            </label>
                        </div>

                        <div class="mb-3">
                            <label class="form-label" for="oncall-chatbridge-channel">ChatBridge Channel</label>
                            <input
                                type="text"
                                class="form-control"
                                id="oncall-chatbridge-channel"
                                name="chatbridge_channel"
                                value="<?= $escape((string) $current['chatbridge_channel']) ?>"
                            >
                        </div>

                        <div class="mb-0">
                            <label class="form-label" for="oncall-chatbridge-token">
                                ChatBridge Token
                                <?php if ((string) $current['chatbridge_token'] !== ''): ?>
                                    <span class="badge bg-green-lt ms-1">Configured</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary-lt ms-1">Not set</span>
                                <?php endif; ?>
                            </label>
                            <input
                                type="password"
                                class="form-control"
                                id="oncall-chatbridge-token"
                                name="chatbridge_token"
                                placeholder="Leave blank to keep existing token"
                                value=""
                            >
                            <label class="form-check mt-2">
                                <input class="form-check-input" type="checkbox" name="clear_chatbridge_token" value="1" data-oncall-clear-secret="chatbridge_token">
                                <span class="form-check-label">Clear stored ChatBridge token</span>
                            </label>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-lg-6">
                <div class="card">
                    <div class="card-header">
                        <h3 class="card-title"><i class="ti ti-sparkles me-2"></i>glpi-hive AI Handover Enrichment</h3>
                    </div>
                    <div class="card-body">
                        <div class="mb-3">
                            <label class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="hive_enabled" value="1"<?= (int) $current['hive_enabled'] === 1 ? ' checked' : '' ?>>
                                <span class="form-check-label">Enable optional <code>glpi-hive</code> handover summary generation</span>
                            </label>
                        </div>

                        <div class="mb-3">
                            <label class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="hive_redact_secrets" value="1"<?= (int) $current['hive_redact_secrets'] === 1 ? ' checked' : '' ?>>
                                <span class="form-check-label">Mandatory secret redaction before AI dispatch (recommended)</span>
                            </label>
                        </div>

                        <div class="mb-3">
                            <label class="form-label" for="oncall-hive-queue">Hive Queue Key</label>
                            <input
                                type="text"
                                class="form-control"
                                id="oncall-hive-queue"
                                name="hive_queue_key"
                                value="<?= $escape((string) $current['hive_queue_key']) ?>"
                            >
                        </div>

                        <div class="mb-0">
                            <label class="form-label" for="oncall-hive-token">
                                Hive API Token
                                <?php if ((string) $current['hive_api_token'] !== ''): ?>
                                    <span class="badge bg-green-lt ms-1">Configured</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary-lt ms-1">Not set</span>
                                <?php endif; ?>
                            </label>
                            <input
                                type="password"
                                class="form-control"
                                id="oncall-hive-token"
                                name="hive_api_token"
                                placeholder="Leave blank to keep existing token"
                                value=""
                            >
                            <label class="form-check mt-2">
                                <input class="form-check-input" type="checkbox" name="clear_hive_api_token" value="1" data-oncall-clear-secret="hive_api_token">
                                <span class="form-check-label">Clear stored Hive API token</span>
                            </label>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="mt-3 d-flex justify-content-end gap-2">
            <a href="schedule.php" class="btn btn-outline-secondary">
                <i class="ti ti-calendar-time me-1"></i>Schedule View
            </a>
            <button type="submit" class="btn btn-primary">
                <i class="ti ti-device-floppy me-1"></i>Save Configuration
            </button>
        </div>
    </form>
</div>
<script src="../public/js/oncall.js" defer></script>
<?php
if (class_exists(\Html::class) && method_exists(\Html::class, 'footer')) {
    \Html::footer();
}
