<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Oncall\Config;
use GlpiPlugin\Oncall\HandoverReport;
use GlpiPlugin\Oncall\Rotation;
use GlpiPlugin\Oncall\Schedule;

$runner = new TestRunner();

$runner->test('generates structured shift handover report in Markdown and JSON', static function (): void {
    Config::setMemoryOverride(['hive_enabled' => 0]);

    $shiftStart = strtotime('2026-01-05 09:00:00 UTC');
    $shiftEnd = strtotime('2026-01-12 09:00:00 UTC');

    $schedule = new Schedule(1, 'Core SRE', groupId: 42, entityId: 0, timezone: 'UTC');
    $schedule
        ->addRotation(new Rotation(1, 1, Rotation::TIER_PRIMARY, Rotation::CADENCE_WEEKLY, 1, 1, 9, 0, 'UTC', $shiftStart, [101, 102]))
        ->addRotation(new Rotation(2, 1, Rotation::TIER_SECONDARY, Rotation::CADENCE_WEEKLY, 1, 1, 9, 0, 'UTC', $shiftStart, [201, 202]));

    $report = HandoverReport::generate(
        schedule: $schedule,
        shiftStart: $shiftStart,
        shiftEnd: $shiftEnd,
        activeP1Tickets: [
            ['id' => 501, 'title' => 'Primary replica lag > 30s', 'status' => 'assigned'],
        ],
        unresolvedEscalations: [
            ['incident_key' => 'ticket:501', 'status' => 'escalating', 'current_step' => 1, 'title' => 'Primary replica lag > 30s'],
        ],
        openWarroomIncidents: [
            ['id' => 12, 'severity' => 'P1', 'title' => 'EU-West ingress degradation', 'commander' => 'Alice'],
        ],
        userNames: [101 => 'Alice', 102 => 'Bob', 201 => 'Charlie', 202 => 'Dana'],
    );

    $arr = $report->toArray();
    assertSame(101, $arr['outgoing_primary']['user_id']);
    assertSame('Alice', $arr['outgoing_primary']['label']);
    assertSame(102, $arr['incoming_primary']['user_id']);
    assertSame('Bob', $arr['incoming_primary']['label']);
    assertSame(1, $arr['metrics']['active_p1_count']);
    assertSame(1, $arr['metrics']['unresolved_escalations_count']);
    assertSame(1, $arr['metrics']['open_warroom_count']);
    assertFalse($arr['hive_enriched']);

    $md = $report->toMarkdown();
    assertContains('# Shift Handover Report — Core SRE', $md);
    assertContains('Outgoing Primary:** Alice', $md);
    assertContains('Incoming Primary:** Bob', $md);
    assertContains('**#501** [assigned] Primary replica lag > 30s', $md);
    assertContains('**WR-12** [P1] EU-West ingress degradation', $md);

    $json = $report->toJson();
    assertTrue(json_decode($json, true, 512, JSON_THROW_ON_ERROR)['schedule_name'] === 'Core SRE');

    Config::setMemoryOverride(null);
});

$runner->test('glpi-hive enrichment redacts secrets before dispatching to ai:jobs', static function (): void {
    Config::setMemoryOverride([
        'hive_enabled'        => 1,
        'hive_queue_key'      => 'ai:jobs',
        'hive_redact_secrets' => 1,
    ]);

    $shiftStart = strtotime('2026-01-05 09:00:00 UTC');
    $shiftEnd = strtotime('2026-01-12 09:00:00 UTC');
    $schedule = new Schedule(1, 'Core SRE', groupId: 42, entityId: 0, timezone: 'UTC');
    $schedule->addRotation(new Rotation(1, 1, Rotation::TIER_PRIMARY, Rotation::CADENCE_WEEKLY, 1, 1, 9, 0, 'UTC', $shiftStart, [101, 102]));

    $capturedQueue = null;
    $capturedJob = null;

    $secretTicketTitle = 'Auth failed with Bearer eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NSJ9.signature123456 '
        . 'and password=SuperSecret99! url https://admin:DbPass123@db.internal/app '
        . 'token ghp_1234567890abcdef1234567890abcdef';

    $report = HandoverReport::generate(
        schedule: $schedule,
        shiftStart: $shiftStart,
        shiftEnd: $shiftEnd,
        activeP1Tickets: [
            [
                'id'           => 600,
                'title'        => $secretTicketTitle,
                'api_key'      => 'sk-live-abcdef1234567890abcdef',
                'status'       => 'open',
            ],
        ],
        hiveDispatcher: static function (string $queueKey, array $job) use (&$capturedQueue, &$capturedJob): string {
            $capturedQueue = $queueKey;
            $capturedJob = $job;
            return 'Shift had 1 active P1 related to auth token failures; monitor replica lag.';
        },
    );

    assertSame('ai:jobs', $capturedQueue);
    assertSame('oncall.handover.summary', $capturedJob['job_type']);
    assertTrue($capturedJob['redacted'] === true);

    $serializedJob = json_encode($capturedJob, JSON_THROW_ON_ERROR);
    assertNotContains('SuperSecret99!', $serializedJob, 'Password must be redacted');
    assertNotContains('DbPass123', $serializedJob, 'URL password must be redacted');
    assertNotContains('ghp_1234567890abcdef1234567890abcdef', $serializedJob, 'GitHub token must be redacted');
    assertNotContains('sk-live-abcdef1234567890abcdef', $serializedJob, 'API key must be redacted');
    assertNotContains('eyJhbGciOiJIUzI1NiJ9', $serializedJob, 'JWT must be redacted');
    assertContains('[REDACTED]', $serializedJob);

    $arr = $report->toArray();
    assertTrue($arr['hive_enriched']);
    assertContains('AI Handover Brief (glpi-hive)', $report->toMarkdown());

    Config::setMemoryOverride(null);
});

$runner->test('handover generation fails open when glpi-hive throws an error', static function (): void {
    Config::setMemoryOverride([
        'hive_enabled'        => 1,
        'hive_queue_key'      => 'ai:jobs',
        'hive_redact_secrets' => 1,
    ]);

    $shiftStart = strtotime('2026-01-05 09:00:00 UTC');
    $shiftEnd = strtotime('2026-01-12 09:00:00 UTC');
    $schedule = new Schedule(1, 'Core SRE', groupId: 42, entityId: 0, timezone: 'UTC');
    $schedule->addRotation(new Rotation(1, 1, Rotation::TIER_PRIMARY, Rotation::CADENCE_WEEKLY, 1, 1, 9, 0, 'UTC', $shiftStart, [101, 102]));

    $report = HandoverReport::generate(
        schedule: $schedule,
        shiftStart: $shiftStart,
        shiftEnd: $shiftEnd,
        hiveDispatcher: static function (): string {
            throw new RuntimeException('glpi-hive queue unreachable');
        },
    );

    $arr = $report->toArray();
    assertFalse($arr['hive_enriched']);
    assertSame('glpi-hive queue unreachable', $arr['hive_error']);
    assertContains('# Shift Handover Report — Core SRE', $report->toMarkdown());

    Config::setMemoryOverride(null);
});

$runner->finish('handover_test');
