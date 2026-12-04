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
use GlpiPlugin\Oncall\FatigueAnalyzer;
use GlpiPlugin\Oncall\HandoverReport;
use GlpiPlugin\Oncall\IcalExporter;
use GlpiPlugin\Oncall\Override;
use GlpiPlugin\Oncall\Rotation;
use GlpiPlugin\Oncall\Schedule;

if (class_exists(\Session::class) && method_exists(\Session::class, 'checkLoginUser')) {
    \Session::checkLoginUser();
}

$escape = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$now = time();
$view = (string) ($_GET['view'] ?? 'week');
if (!in_array($view, ['week', 'month'], true)) {
    $view = 'week';
}
$rangeDays = $view === 'month' ? 30 : 7;
$defaultTz = (string) Config::get('default_timezone', 'UTC');
if (!in_array($defaultTz, timezone_identifiers_list(), true)) {
    $defaultTz = 'UTC';
}

/**
 * Hydrate the active Schedule and optional escalation policy steps from GLPI DB,
 * falling back to registered in-memory schedules or a read-only preview schedule.
 *
 * @return array{
 *   schedule: Schedule,
 *   user_names: array<int, string>,
 *   policy_name: string,
 *   policy_steps: list<array{label: string, wait_minutes: int}>,
 *   is_preview: bool
 * }
 */
$loadScheduleContext = static function () use ($now, $defaultTz): array {
    global $DB;

    $userNames = [];
    $policyName = 'Default P1 Escalation';
    $policySteps = [
        ['label' => 'L1 Primary On-Call', 'wait_minutes' => 10],
        ['label' => 'L2 Backup Secondary', 'wait_minutes' => 15],
        ['label' => 'L3 Duty Manager', 'wait_minutes' => 0],
    ];

    if (isset($DB) && is_object($DB) && method_exists($DB, 'tableExists') && $DB->tableExists('glpi_plugin_oncall_schedules')) {
        try {
            $schedIter = $DB->request([
                'FROM'  => 'glpi_plugin_oncall_schedules',
                'WHERE' => ['is_active' => 1],
                'ORDER' => 'id ASC',
                'LIMIT' => 1,
            ]);
            foreach ($schedIter as $row) {
                $tz = (string) ($row['timezone'] ?? $defaultTz);
                if (!in_array($tz, timezone_identifiers_list(), true)) {
                    $tz = 'UTC';
                }
                $schedule = new Schedule(
                    id: (int) $row['id'],
                    name: (string) ($row['name'] ?: 'Primary On-Call'),
                    groupId: max(1, (int) ($row['groups_id'] ?? 1)),
                    entityId: (int) ($row['entities_id'] ?? 0),
                    timezone: $tz,
                );

                $memberIds = [];
                if ($DB->tableExists('glpi_plugin_oncall_rotations')) {
                    $rotIter = $DB->request([
                        'FROM'  => 'glpi_plugin_oncall_rotations',
                        'WHERE' => ['schedules_id' => $schedule->id],
                    ]);
                    foreach ($rotIter as $rRow) {
                        $members = json_decode((string) ($rRow['members_json'] ?? '[]'), true);
                        if (!is_array($members) || $members === []) {
                            continue;
                        }
                        $intMembers = array_values(array_filter(array_map('intval', $members), static fn (int $u): bool => $u > 0));
                        if ($intMembers === []) {
                            continue;
                        }
                        $memberIds = array_merge($memberIds, $intMembers);
                        $rTz = (string) ($rRow['timezone'] ?? $tz);
                        if (!in_array($rTz, timezone_identifiers_list(), true)) {
                            $rTz = $tz;
                        }
                        $schedule->addRotation(new Rotation(
                            id: (int) $rRow['id'],
                            scheduleId: $schedule->id,
                            tier: (string) ($rRow['tier'] ?? Rotation::TIER_PRIMARY),
                            cadence: (string) ($rRow['cadence'] ?? Rotation::CADENCE_WEEKLY),
                            intervalLength: max(1, (int) ($rRow['interval_length'] ?? 1)),
                            handoffDayOfWeek: max(1, min(7, (int) ($rRow['handoff_day_of_week'] ?? 1))),
                            handoffHour: max(0, min(23, (int) ($rRow['handoff_hour'] ?? 9))),
                            handoffMinute: max(0, min(59, (int) ($rRow['handoff_minute'] ?? 0))),
                            timezone: $rTz,
                            startTimestamp: (int) ($rRow['start_timestamp'] ?? $now),
                            members: $intMembers,
                        ));
                    }
                }

                if ($DB->tableExists('glpi_plugin_oncall_overrides')) {
                    $ovIter = $DB->request([
                        'FROM'  => 'glpi_plugin_oncall_overrides',
                        'WHERE' => ['schedules_id' => $schedule->id],
                    ]);
                    foreach ($ovIter as $oRow) {
                        $uid = (int) ($oRow['users_id'] ?? 0);
                        $sTs = (int) ($oRow['start_timestamp'] ?? 0);
                        $eTs = (int) ($oRow['end_timestamp'] ?? 0);
                        if ($uid <= 0 || $eTs <= $sTs) {
                            continue;
                        }
                        $memberIds[] = $uid;
                        $schedule->addOverride(new Override(
                            id: (int) $oRow['id'],
                            scheduleId: $schedule->id,
                            tier: (string) ($oRow['tier'] ?? Override::TIER_PRIMARY),
                            userId: $uid,
                            startTimestamp: $sTs,
                            endTimestamp: $eTs,
                            reason: (string) ($oRow['reason'] ?? Override::REASON_SWAP),
                            priority: (int) ($oRow['priority'] ?? 10),
                            createdAt: (int) ($oRow['created_at'] ?? 0),
                            replacedUserId: isset($oRow['replaced_users_id']) ? (int) $oRow['replaced_users_id'] : null,
                        ));
                    }
                }

                if ($DB->tableExists('glpi_plugin_oncall_holidays')) {
                    $holIter = $DB->request([
                        'FROM'  => 'glpi_plugin_oncall_holidays',
                        'WHERE' => ['schedules_id' => $schedule->id],
                    ]);
                    foreach ($holIter as $hRow) {
                        $dateYmd = (string) ($hRow['holiday_date'] ?? '');
                        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateYmd) !== 1) {
                            continue;
                        }
                        $pUid = isset($hRow['primary_users_id']) && (int) $hRow['primary_users_id'] > 0 ? (int) $hRow['primary_users_id'] : null;
                        $sUid = isset($hRow['secondary_users_id']) && (int) $hRow['secondary_users_id'] > 0 ? (int) $hRow['secondary_users_id'] : null;
                        if ($pUid !== null) {
                            $memberIds[] = $pUid;
                        }
                        if ($sUid !== null) {
                            $memberIds[] = $sUid;
                        }
                        $schedule->addHoliday($dateYmd, (string) ($hRow['name'] ?: 'Holiday'), $pUid, $sUid);
                    }
                }

                if ($DB->tableExists('glpi_plugin_oncall_policies')) {
                    $polIter = $DB->request([
                        'FROM'  => 'glpi_plugin_oncall_policies',
                        'WHERE' => ['groups_id' => $schedule->groupId, 'is_active' => 1],
                        'LIMIT' => 1,
                    ]);
                    foreach ($polIter as $pRow) {
                        $policyName = (string) ($pRow['name'] ?: $policyName);
                        $decodedSteps = json_decode((string) ($pRow['steps_json'] ?? '[]'), true);
                        if (is_array($decodedSteps) && $decodedSteps !== []) {
                            $policySteps = [];
                            foreach ($decodedSteps as $idx => $st) {
                                $policySteps[] = [
                                    'label'        => (string) ($st['label'] ?? ('L' . ($idx + 1) . ' ' . ucfirst((string) ($st['target'] ?? 'responder')))),
                                    'wait_minutes' => (int) ($st['wait_minutes'] ?? 0),
                                ];
                            }
                        }
                    }
                }

                $uniqueIds = array_values(array_unique($memberIds));
                if ($uniqueIds !== [] && $DB->tableExists('glpi_users')) {
                    $uIter = $DB->request([
                        'SELECT' => ['id', 'name', 'firstname', 'realname'],
                        'FROM'   => 'glpi_users',
                        'WHERE'  => ['id' => $uniqueIds],
                    ]);
                    foreach ($uIter as $uRow) {
                        $full = trim(((string) ($uRow['firstname'] ?? '')) . ' ' . ((string) ($uRow['realname'] ?? '')));
                        $userNames[(int) $uRow['id']] = $full !== '' ? $full : (string) ($uRow['name'] ?? ('User #' . (int) $uRow['id']));
                    }
                }

                return [
                    'schedule'     => $schedule,
                    'user_names'   => $userNames,
                    'policy_name'  => $policyName,
                    'policy_steps' => $policySteps,
                    'is_preview'   => false,
                ];
            }
        } catch (\Throwable) {
            // Fail-open to registered or preview schedule
        }
    }

    $registered = Schedule::allRegistered();
    if ($registered !== []) {
        $first = reset($registered);
        return [
            'schedule'     => $first,
            'user_names'   => $userNames,
            'policy_name'  => $policyName,
            'policy_steps' => $policySteps,
            'is_preview'   => false,
        ];
    }

    // Read-only preview schedule when no database schedules have been created yet
    $anchor = strtotime('monday this week 09:00:00 ' . $defaultTz) ?: ($now - 86400);
    $preview = new Schedule(id: 1, name: 'Core SRE On-Call', groupId: 1, entityId: 0, timezone: $defaultTz);
    $preview->addRotation(new Rotation(
        id: 1,
        scheduleId: 1,
        tier: Rotation::TIER_PRIMARY,
        cadence: Rotation::CADENCE_DAILY,
        intervalLength: 1,
        handoffDayOfWeek: 1,
        handoffHour: 9,
        handoffMinute: 0,
        timezone: $defaultTz,
        startTimestamp: $anchor,
        members: [101, 102, 103],
    ));
    $preview->addRotation(new Rotation(
        id: 2,
        scheduleId: 1,
        tier: Rotation::TIER_SECONDARY,
        cadence: Rotation::CADENCE_DAILY,
        intervalLength: 1,
        handoffDayOfWeek: 1,
        handoffHour: 9,
        handoffMinute: 0,
        timezone: $defaultTz,
        startTimestamp: $anchor,
        members: [102, 103, 101],
    ));

    return [
        'schedule'     => $preview,
        'user_names'   => [101 => 'Alice Martin', 102 => 'Bob Leroy', 103 => 'Clara Chen'],
        'policy_name'  => $policyName,
        'policy_steps' => $policySteps,
        'is_preview'   => true,
    ];
};

$ctx = $loadScheduleContext();
/** @var Schedule $schedule */
$schedule = $ctx['schedule'];
$userNames = $ctx['user_names'];
$policyName = $ctx['policy_name'];
$policySteps = $ctx['policy_steps'];
$isPreview = $ctx['is_preview'];

$tz = new \DateTimeZone($schedule->timezone);
$rangeStart = (new \DateTimeImmutable('@' . $now))->setTimezone($tz)->setTime(0, 0, 0)->getTimestamp();
$rangeEnd = $rangeStart + ($rangeDays * 86400);

$exporter = new IcalExporter();

// Handle 1-click RFC 5545 .ics export
$action = (string) ($_GET['action'] ?? '');
if ($action === 'export_ics') {
    $filterUserId = isset($_GET['user_id']) && (int) $_GET['user_id'] > 0 ? (int) $_GET['user_id'] : null;
    $ics = $exporter->exportSchedule($schedule, $rangeStart, $rangeEnd, $userNames, $filterUserId);
    if (!headers_sent()) {
        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: attachment; filename="glpi-oncall-schedule-' . $schedule->id . '.ics"');
        header('X-Content-Type-Options: nosniff');
    }
    echo $ics;
    exit;
}

// Compute current shift handover Markdown
$lookbackHours = max(1, (int) Config::get('handover_lookback_hours', 24));
$handoverReport = HandoverReport::generate(
    schedule: $schedule,
    shiftStart: $now - ($lookbackHours * 3600),
    shiftEnd: $now,
    userNames: $userNames,
);
$handoverMarkdown = $handoverReport->toMarkdown();

if ($action === 'export_handover') {
    if (!headers_sent()) {
        header('Content-Type: text/markdown; charset=utf-8');
        header('Content-Disposition: attachment; filename="glpi-oncall-handover-' . gmdate('Ymd-His', $now) . '.md"');
        header('X-Content-Type-Options: nosniff');
    }
    echo $handoverMarkdown;
    exit;
}

$currentStatus = $schedule->resolveAt($now);
$currentWindow = $schedule->currentPrimaryShiftWindow($now);
$primarySegments = $exporter->collectScheduleSegments($schedule, $rangeStart, $rangeEnd, [Rotation::TIER_PRIMARY]);

// Fatigue & Fairness analysis across the visible window
$rosterIds = [];
foreach ($schedule->getRotations() as $rot) {
    $rosterIds = array_merge($rosterIds, $rot->getMembers());
}
$rosterIds = array_values(array_unique($rosterIds));

$fatigueAnalyzer = new FatigueAnalyzer($schedule->timezone);
$fatigueShifts = FatigueAnalyzer::extractShiftsFromSchedule($schedule, $rangeStart, $rangeEnd, Rotation::TIER_PRIMARY);
$fatigueReport = $fatigueAnalyzer->analyze($fatigueShifts, [], $userNames, $rosterIds);

$formatName = static function (?int $uid) use ($userNames): string {
    if ($uid === null) {
        return 'Unassigned';
    }
    return $userNames[$uid] ?? "User #{$uid}";
};

$formatLocalTime = static function (int $ts) use ($tz): string {
    return (new \DateTimeImmutable('@' . $ts))->setTimezone($tz)->format('D Y-m-d H:i T');
};

$widthClassForScore = static function (int $score): string {
    $bucket = (int) (round(max(0, min(100, $score)) / 10) * 10);
    return 'oncall-width-' . $bucket;
};

if (class_exists(\Html::class) && method_exists(\Html::class, 'header')) {
    \Html::header(
        'On-Call Schedule — ' . $schedule->name,
        $_SERVER['PHP_SELF'] ?? '',
        'helpdesk',
        'plugins'
    );
}
?>
<link rel="stylesheet" href="../public/css/oncall.css">
<div class="container-fluid oncall-page">
    <div class="page-header d-print-none mb-3">
        <div class="row align-items-center">
            <div class="col">
                <div class="page-pretitle">GLPI On-Call · <?= $escape($schedule->timezone) ?></div>
                <h2 class="page-title">
                    <i class="ti ti-calendar-time me-2"></i><?= $escape($schedule->name) ?>
                </h2>
            </div>
            <div class="col-auto ms-auto d-print-none">
                <div class="btn-list">
                    <div class="btn-group" role="group" aria-label="Schedule range">
                        <a href="schedule.php?view=week" class="btn <?= $view === 'week' ? 'btn-primary' : 'btn-outline-secondary' ?>">
                            <i class="ti ti-calendar-week me-1"></i>Weekly
                        </a>
                        <a href="schedule.php?view=month" class="btn <?= $view === 'month' ? 'btn-primary' : 'btn-outline-secondary' ?>">
                            <i class="ti ti-calendar-month me-1"></i>Monthly
                        </a>
                    </div>
                    <a href="schedule.php?action=export_ics&amp;view=<?= $escape($view) ?>" class="btn btn-outline-primary">
                        <i class="ti ti-calendar-down me-1"></i>Export .ics
                    </a>
                    <a href="schedule.php?action=export_handover" class="btn btn-outline-secondary">
                        <i class="ti ti-file-download me-1"></i>Handover .md
                    </a>
                    <a href="config.form.php" class="btn btn-outline-secondary">
                        <i class="ti ti-settings me-1"></i>Config
                    </a>
                </div>
            </div>
        </div>
    </div>

    <?php if ($isPreview): ?>
        <div class="alert alert-info mb-3" role="alert">
            <div class="d-flex">
                <div><i class="ti ti-info-circle me-2"></i></div>
                <div>Showing preview rotation data because no active schedule rows are stored in <code>glpi_plugin_oncall_schedules</code> yet.</div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Who is on call right now — Hero Card -->
    <div class="card oncall-hero-card mb-3">
        <div class="card-header">
            <h3 class="card-title">
                <i class="ti ti-phone-call me-2 text-primary"></i>Who is on call right now
            </h3>
            <div class="card-actions">
                <?php if ($currentStatus['is_holiday']): ?>
                    <span class="badge bg-yellow-lt me-1">
                        <i class="ti ti-confetti me-1"></i>Holiday: <?= $escape((string) $currentStatus['holiday_name']) ?>
                    </span>
                <?php endif; ?>
                <?php if ($currentStatus['primary']['source'] === 'override'): ?>
                    <span class="badge bg-azure-lt">
                        <i class="ti ti-arrows-exchange me-1"></i>Override active
                    </span>
                <?php else: ?>
                    <span class="badge bg-green-lt">
                        <i class="ti ti-circle-check me-1"></i>Active · <?= $escape($formatLocalTime($now)) ?>
                    </span>
                <?php endif; ?>
            </div>
        </div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-4">
                    <div class="oncall-responder-box">
                        <div class="oncall-responder-tier">
                            <i class="ti ti-shield-check me-1 text-primary"></i>Primary Responder
                        </div>
                        <div class="oncall-responder-name">
                            <?= $escape($formatName($currentStatus['primary']['user_id'])) ?>
                        </div>
                        <div class="mt-2">
                            <span class="badge bg-blue-lt"><?= $escape(ucfirst($currentStatus['primary']['source'])) ?></span>
                            <?php if ($currentWindow !== null): ?>
                                <div class="text-muted small mt-2">
                                    Shift ends: <?= $escape($formatLocalTime($currentWindow['end'])) ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="col-md-4">
                    <div class="oncall-responder-box">
                        <div class="oncall-responder-tier">
                            <i class="ti ti-user-shield me-1 text-secondary"></i>Backup (Secondary)
                        </div>
                        <div class="oncall-responder-name">
                            <?= $escape($formatName($currentStatus['secondary']['user_id'])) ?>
                        </div>
                        <div class="mt-2">
                            <span class="badge bg-secondary-lt"><?= $escape(ucfirst($currentStatus['secondary']['source'])) ?></span>
                        </div>
                    </div>
                </div>

                <div class="col-md-4">
                    <div class="oncall-responder-box">
                        <div class="oncall-responder-tier">
                            <i class="ti ti-stairs-up me-1 text-warning"></i>Escalation Policy · <?= $escape($policyName) ?>
                        </div>
                        <div class="oncall-escalation-steps mt-2">
                            <?php foreach ($policySteps as $idx => $step): ?>
                                <?php if ($idx > 0): ?>
                                    <i class="ti ti-arrow-right text-muted"></i>
                                <?php endif; ?>
                                <span class="oncall-escalation-step">
                                    <strong><?= $escape($step['label']) ?></strong>
                                    <?php if ($step['wait_minutes'] > 0): ?>
                                        <span class="text-muted">(<?= (int) $step['wait_minutes'] ?>m)</span>
                                    <?php endif; ?>
                                </span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Fatigue & Fairness KPI Cards -->
    <div class="row row-cards mb-3">
        <div class="col-sm-6 col-lg-3">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex align-items-center mb-1">
                        <div class="subheader">Team Fairness Index</div>
                        <i class="ti ti-scale ms-auto text-primary"></i>
                    </div>
                    <div class="oncall-kpi-value"><?= $escape(number_format($fatigueReport['fairness_index'] * 100, 1)) ?>%</div>
                    <div class="text-muted small mt-1">Jain's load balance across <?= (int) $fatigueReport['team_summary']['responder_count'] ?> responders</div>
                </div>
            </div>
        </div>

        <div class="col-sm-6 col-lg-3">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex align-items-center mb-1">
                        <div class="subheader">Healthy Responders</div>
                        <i class="ti ti-heart-check ms-auto text-success"></i>
                    </div>
                    <div class="oncall-kpi-value text-success"><?= (int) $fatigueReport['team_summary']['healthy_count'] ?></div>
                    <div class="text-muted small mt-1">Fatigue score &lt; <?= FatigueAnalyzer::WATCH_THRESHOLD ?>/100</div>
                </div>
            </div>
        </div>

        <div class="col-sm-6 col-lg-3">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex align-items-center mb-1">
                        <div class="subheader">Watch / Burnout Risk</div>
                        <i class="ti ti-flame ms-auto text-warning"></i>
                    </div>
                    <div class="oncall-kpi-value">
                        <span class="text-warning"><?= (int) $fatigueReport['team_summary']['watch_count'] ?></span>
                        /
                        <span class="text-danger"><?= (int) $fatigueReport['team_summary']['burnout_risk_count'] ?></span>
                    </div>
                    <div class="text-muted small mt-1">Avg fatigue: <?= $escape((string) $fatigueReport['team_summary']['average_fatigue_score']) ?>/100</div>
                </div>
            </div>
        </div>

        <div class="col-sm-6 col-lg-3">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex align-items-center mb-1">
                        <div class="subheader">Night Pages (22:00–07:00)</div>
                        <i class="ti ti-moon-stars ms-auto text-indigo"></i>
                    </div>
                    <div class="oncall-kpi-value"><?= (int) $fatigueReport['team_summary']['total_night_pages'] ?></div>
                    <div class="text-muted small mt-1">Avg shift load: <?= $escape((string) $fatigueReport['team_summary']['average_shift_hours']) ?>h</div>
                </div>
            </div>
        </div>
    </div>

    <!-- Rotation Timeline Table -->
    <div class="card mb-3">
        <div class="card-header">
            <h3 class="card-title">
                <i class="ti ti-timeline me-2"></i><?= $view === 'month' ? '30-Day' : '7-Day' ?> Rotation Timeline
            </h3>
            <div class="card-actions">
                <input
                    type="search"
                    class="form-control form-control-sm"
                    placeholder="Filter responder or badge..."
                    aria-label="Filter timeline"
                    data-oncall-filter="timeline"
                >
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-vcenter card-table">
                <thead>
                    <tr>
                        <th>Shift Start</th>
                        <th>Shift End</th>
                        <th>Primary Responder</th>
                        <th>Backup (Secondary)</th>
                        <th>Coverage Badges</th>
                        <th class="text-end">Personal .ics</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($primarySegments === []): ?>
                        <tr>
                            <td colspan="6" class="text-center text-muted py-4">No scheduled shifts in this window.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($primarySegments as $seg): ?>
                            <?php
                            $resolvedAtStart = $schedule->resolveAt($seg['start']);
                            $primaryName = $formatName($seg['user_id']);
                            $secondaryName = $formatName($resolvedAtStart['secondary']['user_id']);
                            $isCurrent = $seg['start'] <= $now && $now < $seg['end'];
                            $isHoliday = $resolvedAtStart['is_holiday'];
                            $isOverride = $seg['source'] === 'override';
                            $rowClasses = ['oncall-timeline-row'];
                            if ($isCurrent) {
                                $rowClasses[] = 'is-current';
                            }
                            if ($isOverride) {
                                $rowClasses[] = 'is-override';
                            } elseif ($isHoliday) {
                                $rowClasses[] = 'is-holiday';
                            }
                            $searchTokens = implode(' ', array_filter([
                                $primaryName,
                                $secondaryName,
                                $seg['source'],
                                $isHoliday ? ('holiday ' . (string) $resolvedAtStart['holiday_name']) : '',
                                (string) ($seg['reason'] ?? ''),
                            ]));
                            ?>
                            <tr class="<?= $escape(implode(' ', $rowClasses)) ?>" data-oncall-timeline-row="1" data-oncall-search="<?= $escape($searchTokens) ?>">
                                <td>
                                    <?= $escape($formatLocalTime($seg['start'])) ?>
                                    <?php if ($isCurrent): ?>
                                        <span class="badge bg-primary-lt ms-1">Now</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= $escape($formatLocalTime($seg['end'])) ?></td>
                                <td class="fw-semibold"><?= $escape($primaryName) ?></td>
                                <td class="text-muted"><?= $escape($secondaryName) ?></td>
                                <td>
                                    <?php if ($isOverride): ?>
                                        <span class="badge bg-azure-lt">
                                            <i class="ti ti-arrows-exchange me-1"></i>Override<?= $seg['reason'] ? ': ' . $escape($seg['reason']) : '' ?>
                                        </span>
                                    <?php elseif ($seg['source'] === 'holiday'): ?>
                                        <span class="badge bg-yellow-lt">
                                            <i class="ti ti-confetti me-1"></i>Holiday: <?= $escape((string) ($seg['reason'] ?? 'Holiday')) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary-lt">Rotation</span>
                                    <?php endif; ?>
                                    <?php if ($isHoliday && $seg['source'] !== 'holiday'): ?>
                                        <span class="badge bg-yellow-lt ms-1">
                                            <i class="ti ti-confetti me-1"></i><?= $escape((string) $resolvedAtStart['holiday_name']) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <a href="schedule.php?action=export_ics&amp;view=<?= $escape($view) ?>&amp;user_id=<?= (int) $seg['user_id'] ?>" class="btn btn-sm btn-outline-primary">
                                        <i class="ti ti-calendar-plus me-1"></i>.ics
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Responder Fatigue & Recommendations -->
    <div class="row row-cards mb-3">
        <div class="col-lg-7">
            <div class="card">
                <div class="card-header">
                    <h3 class="card-title"><i class="ti ti-activity-heartbeat me-2"></i>Responder Fatigue Breakdown</h3>
                </div>
                <div class="table-responsive">
                    <table class="table table-vcenter card-table">
                        <thead>
                            <tr>
                                <th>Responder</th>
                                <th>Hours (Wknd)</th>
                                <th>Consecutive Days</th>
                                <th>Fatigue Score</th>
                                <th>Risk</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($fatigueReport['responders'] as $r): ?>
                                <?php
                                $riskClass = match ($r['risk_level']) {
                                    FatigueAnalyzer::RISK_BURNOUT => 'is-burnout',
                                    FatigueAnalyzer::RISK_WATCH   => 'is-watch',
                                    default                       => 'is-healthy',
                                };
                                $badgeClass = match ($r['risk_level']) {
                                    FatigueAnalyzer::RISK_BURNOUT => 'bg-red-lt',
                                    FatigueAnalyzer::RISK_WATCH   => 'bg-orange-lt',
                                    default                       => 'bg-green-lt',
                                };
                                $riskLabel = match ($r['risk_level']) {
                                    FatigueAnalyzer::RISK_BURNOUT => 'Burnout risk',
                                    FatigueAnalyzer::RISK_WATCH   => 'Watch',
                                    default                       => 'Healthy',
                                };
                                ?>
                                <tr>
                                    <td class="fw-semibold"><?= $escape($r['label']) ?></td>
                                    <td><?= $escape((string) $r['total_shift_hours']) ?>h <span class="text-muted">(<?= $escape((string) $r['weekend_hours']) ?>h)</span></td>
                                    <td><?= (int) $r['max_consecutive_days'] ?>d</td>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <div class="oncall-fatigue-bar">
                                                <div class="oncall-fatigue-bar-fill <?= $riskClass ?> <?= $widthClassForScore($r['fatigue_score']) ?>"></div>
                                            </div>
                                            <span class="small text-muted"><?= (int) $r['fatigue_score'] ?>/100</span>
                                        </div>
                                    </td>
                                    <td><span class="badge <?= $badgeClass ?>"><?= $escape($riskLabel) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-lg-5">
            <div class="card">
                <div class="card-header">
                    <h3 class="card-title"><i class="ti ti-arrows-shuffle me-2"></i>Shift-Swap Recommendations</h3>
                </div>
                <div class="card-body">
                    <?php if ($fatigueReport['recommendations'] === []): ?>
                        <div class="text-muted">
                            <i class="ti ti-circle-check text-success me-1"></i>Rotation load is balanced — no shift swaps recommended.
                        </div>
                    <?php else: ?>
                        <ul class="list-group list-group-flush">
                            <?php foreach ($fatigueReport['recommendations'] as $rec): ?>
                                <li class="list-group-item px-0">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <strong><?= $escape($rec['from_label']) ?> &rarr; <?= $escape($rec['to_label']) ?></strong>
                                        <span class="badge <?= $rec['priority'] === 'high' ? 'bg-red-lt' : 'bg-orange-lt' ?>">
                                            <?= $escape(strtoupper($rec['priority'])) ?>
                                        </span>
                                    </div>
                                    <div class="text-muted small"><?= $escape($rec['reason']) ?></div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Shift Handover Markdown Export Card -->
    <div class="card">
        <div class="card-header">
            <h3 class="card-title"><i class="ti ti-markdown me-2"></i>Shift Handover Markdown Export</h3>
            <div class="card-actions">
                <button type="button" class="btn btn-sm btn-outline-secondary me-1" data-oncall-action="toggle-handover" aria-expanded="true">
                    <i class="ti ti-eye me-1"></i>Toggle Preview
                </button>
                <button type="button" class="btn btn-sm btn-outline-primary me-1 oncall-copy-feedback" data-oncall-action="copy-handover">
                    <i class="ti ti-copy me-1"></i><span data-oncall-copy-label="1">Copy Markdown</span>
                </button>
                <a href="schedule.php?action=export_handover" class="btn btn-sm btn-primary">
                    <i class="ti ti-download me-1"></i>Download .md
                </a>
            </div>
        </div>
        <div class="card-body" data-oncall-handover-panel="1">
            <pre class="oncall-handover-preview mb-0" data-oncall-handover-source="1"><?= $escape($handoverMarkdown) ?></pre>
        </div>
    </div>
</div>
<script src="../public/js/oncall.js" defer></script>
<?php
if (class_exists(\Html::class) && method_exists(\Html::class, 'footer')) {
    \Html::footer();
}
