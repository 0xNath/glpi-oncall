<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Oncall\Rotation;
use GlpiPlugin\Oncall\Schedule;

$runner = new TestRunner();

$runner->test('weekly rotation resolves exact handoff boundary in UTC', static function (): void {
    // Anchor: Monday 2026-01-05 09:00:00 UTC
    $anchor = strtotime('2026-01-05 09:00:00 UTC');
    $rot = new Rotation(
        id: 1,
        scheduleId: 1,
        tier: Rotation::TIER_PRIMARY,
        cadence: Rotation::CADENCE_WEEKLY,
        intervalLength: 1,
        handoffDayOfWeek: 1,
        handoffHour: 9,
        handoffMinute: 0,
        timezone: 'UTC',
        startTimestamp: $anchor,
        members: [101, 102, 103],
    );

    // At anchor -> user 101
    assertSame(101, $rot->resolveMemberAt($anchor));
    // 1 second before next Monday 09:00 -> still 101
    assertSame(101, $rot->resolveMemberAt(strtotime('2026-01-12 08:59:59 UTC')));
    // Exact next Monday 09:00 -> 102
    assertSame(102, $rot->resolveMemberAt(strtotime('2026-01-12 09:00:00 UTC')));
    // Week 3 -> 103
    assertSame(103, $rot->resolveMemberAt(strtotime('2026-01-19 09:00:00 UTC')));
    // Week 4 wraps back to 101
    assertSame(101, $rot->resolveMemberAt(strtotime('2026-01-26 09:00:00 UTC')));
    // 1 second before anchor -> wraps backwards cleanly to 103
    assertSame(103, $rot->resolveMemberAt($anchor - 1));
});

$runner->test('daily rotation handles DST spring-forward and fall-back in Europe/Paris', static function (): void {
    // 2026-03-29 is Europe/Paris spring-forward (02:00 -> 03:00, 23-hour day)
    // 2026-10-25 is Europe/Paris fall-back (03:00 -> 02:00, 25-hour day)
    $anchor = strtotime('2026-03-28 09:00:00 Europe/Paris');
    $rot = new Rotation(
        id: 2,
        scheduleId: 1,
        tier: Rotation::TIER_PRIMARY,
        cadence: Rotation::CADENCE_DAILY,
        intervalLength: 1,
        handoffDayOfWeek: 1,
        handoffHour: 9,
        handoffMinute: 0,
        timezone: 'Europe/Paris',
        startTimestamp: $anchor,
        members: [10, 20, 30],
    );

    assertSame(10, $rot->resolveMemberAt(strtotime('2026-03-28 09:00:00 Europe/Paris')));
    // Still 10 at 08:59:59 CEST on spring-forward day (only 22h59m59s elapsed!)
    assertSame(10, $rot->resolveMemberAt(strtotime('2026-03-29 08:59:59 Europe/Paris')));
    // Handoff happens at exact local 09:00:00 CEST
    assertSame(20, $rot->resolveMemberAt(strtotime('2026-03-29 09:00:00 Europe/Paris')));
    assertSame(30, $rot->resolveMemberAt(strtotime('2026-03-30 09:00:00 Europe/Paris')));

    // Next handoff from 2026-03-28 12:00 CET must be 2026-03-29 09:00 CEST
    assertSame(
        strtotime('2026-03-29 09:00:00 Europe/Paris'),
        $rot->nextHandoffAfter(strtotime('2026-03-28 12:00:00 Europe/Paris'))
    );

    // Fall-back day: 2026-10-25 (25-hour day)
    $beforeFall = strtotime('2026-10-25 08:59:59 Europe/Paris');
    $atFall = strtotime('2026-10-25 09:00:00 Europe/Paris');
    assertTrue($rot->resolveMemberAt($beforeFall) !== $rot->resolveMemberAt($atFall), 'Handoff must occur at 09:00 CET on fall-back day');
    assertSame($atFall, $rot->nextHandoffAfter($beforeFall));
});

$runner->test('Schedule::whoIsOnCall resolves primary and secondary deterministically', static function (): void {
    Schedule::clearRegistry();

    $anchor = strtotime('2026-01-05 09:00:00 UTC');
    $schedule = new Schedule(id: 10, name: 'Infra SRE', groupId: 42, entityId: 3, timezone: 'UTC');
    $schedule
        ->addRotation(new Rotation(1, 10, Rotation::TIER_PRIMARY, Rotation::CADENCE_WEEKLY, 1, 1, 9, 0, 'UTC', $anchor, [101, 102]))
        ->addRotation(new Rotation(2, 10, Rotation::TIER_SECONDARY, Rotation::CADENCE_WEEKLY, 1, 1, 9, 0, 'UTC', $anchor, [201, 202]));
    Schedule::register($schedule);

    $week1 = Schedule::whoIsOnCall(42, strtotime('2026-01-07 14:00:00 UTC'));
    assertSame(101, $week1['primary']['user_id']);
    assertSame('rotation', $week1['primary']['source']);
    assertSame(201, $week1['secondary']['user_id']);
    assertSame('rotation', $week1['secondary']['source']);
    assertSame(3, $week1['entity_id']);

    $week2 = Schedule::whoIsOnCall(42, strtotime('2026-01-12 09:00:00 UTC'));
    assertSame(102, $week2['primary']['user_id']);
    assertSame(202, $week2['secondary']['user_id']);

    // Unknown group returns clean empty resolution
    $unknown = Schedule::whoIsOnCall(999, $anchor);
    assertSame(null, $unknown['primary']['user_id']);
    assertSame('none', $unknown['primary']['source']);
});

$runner->finish('rotation_test');
