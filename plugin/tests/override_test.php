<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Oncall\Override;
use GlpiPlugin\Oncall\Rotation;
use GlpiPlugin\Oncall\Schedule;

$runner = new TestRunner();

$runner->test('override takes precedence over rotation and respects half-open [start, end)', static function (): void {
    $anchor = strtotime('2026-01-05 09:00:00 UTC');
    $schedule = new Schedule(id: 1, name: 'Core SRE', groupId: 7, entityId: 0, timezone: 'UTC');
    $schedule
        ->addRotation(new Rotation(1, 1, Rotation::TIER_PRIMARY, Rotation::CADENCE_WEEKLY, 1, 1, 9, 0, 'UTC', $anchor, [101, 102]))
        ->addRotation(new Rotation(2, 1, Rotation::TIER_SECONDARY, Rotation::CADENCE_WEEKLY, 1, 1, 9, 0, 'UTC', $anchor, [201, 202]));

    $ovStart = strtotime('2026-01-06 00:00:00 UTC');
    $ovEnd = strtotime('2026-01-07 00:00:00 UTC');
    $schedule->addOverride(new Override(
        id: 10,
        scheduleId: 1,
        tier: Override::TIER_PRIMARY,
        userId: 555,
        startTimestamp: $ovStart,
        endTimestamp: $ovEnd,
        reason: Override::REASON_SICK_LEAVE,
        priority: 10,
        createdAt: 1000,
        replacedUserId: 101,
    ));

    // 1 second before override -> rotation
    $before = $schedule->resolveAt($ovStart - 1);
    assertSame(101, $before['primary']['user_id']);
    assertSame('rotation', $before['primary']['source']);

    // At start -> override wins for primary, secondary stays on rotation
    $atStart = $schedule->resolveAt($ovStart);
    assertSame(555, $atStart['primary']['user_id']);
    assertSame('override', $atStart['primary']['source']);
    assertSame('sick_leave', $atStart['primary']['reason']);
    assertSame(201, $atStart['secondary']['user_id']);
    assertSame('rotation', $atStart['secondary']['source']);

    // At exact end -> half-open, back to rotation
    $atEnd = $schedule->resolveAt($ovEnd);
    assertSame(101, $atEnd['primary']['user_id']);
    assertSame('rotation', $atEnd['primary']['source']);
});

$runner->test('overlapping overrides resolve by priority, then createdAt, then id', static function (): void {
    $start = strtotime('2026-02-01 00:00:00 UTC');
    $end = strtotime('2026-02-02 00:00:00 UTC');
    $mid = strtotime('2026-02-01 12:00:00 UTC');

    $low = new Override(1, 1, Override::TIER_PRIMARY, 101, $start, $end, Override::REASON_SWAP, priority: 10, createdAt: 500);
    $high = new Override(2, 1, Override::TIER_PRIMARY, 202, $start, $end, Override::REASON_SICK_LEAVE, priority: 20, createdAt: 400);
    $newerSamePrio = new Override(3, 1, Override::TIER_PRIMARY, 303, $start, $end, Override::REASON_MANUAL, priority: 20, createdAt: 600);
    $higherIdTie = new Override(4, 1, Override::TIER_PRIMARY, 404, $start, $end, Override::REASON_MANUAL, priority: 20, createdAt: 600);

    assertSame(202, Override::resolveWinner([$low, $high], $mid, Override::TIER_PRIMARY)?->userId);
    assertSame(303, Override::resolveWinner([$low, $high, $newerSamePrio], $mid, Override::TIER_PRIMARY)?->userId);
    assertSame(404, Override::resolveWinner([$low, $high, $newerSamePrio, $higherIdTie], $mid, Override::TIER_PRIMARY)?->userId);
});

$runner->test('holiday calendar overrides rotation, and explicit override beats holiday', static function (): void {
    $anchor = strtotime('2026-07-13 09:00:00 Europe/Paris');
    $schedule = new Schedule(id: 2, name: 'France Ops', groupId: 8, entityId: 0, timezone: 'Europe/Paris');
    $schedule
        ->addRotation(new Rotation(1, 2, Rotation::TIER_PRIMARY, Rotation::CADENCE_WEEKLY, 1, 1, 9, 0, 'Europe/Paris', $anchor, [101, 102]))
        ->addRotation(new Rotation(2, 2, Rotation::TIER_SECONDARY, Rotation::CADENCE_WEEKLY, 1, 1, 9, 0, 'Europe/Paris', $anchor, [201, 202]))
        ->addHoliday('2026-07-14', 'Bastille Day', primaryUserId: 701, secondaryUserId: 702);

    $bastilleMorning = strtotime('2026-07-14 10:00:00 Europe/Paris');
    $res = $schedule->resolveAt($bastilleMorning);
    assertTrue($res['is_holiday']);
    assertSame('Bastille Day', $res['holiday_name']);
    assertSame(701, $res['primary']['user_id']);
    assertSame('holiday', $res['primary']['source']);
    assertSame(702, $res['secondary']['user_id']);
    assertSame('holiday', $res['secondary']['source']);

    // Now add an explicit TIER_BOTH override for part of the holiday -> beats holiday
    $schedule->addOverride(new Override(
        id: 99,
        scheduleId: 2,
        tier: Override::TIER_BOTH,
        userId: 888,
        startTimestamp: strtotime('2026-07-14 08:00:00 Europe/Paris'),
        endTimestamp: strtotime('2026-07-14 14:00:00 Europe/Paris'),
        reason: Override::REASON_HOLIDAY,
        priority: 50,
        createdAt: 1000,
    ));

    $resOverride = $schedule->resolveAt($bastilleMorning);
    assertSame(888, $resOverride['primary']['user_id']);
    assertSame('override', $resOverride['primary']['source']);
    assertSame(888, $resOverride['secondary']['user_id']);
    assertSame('override', $resOverride['secondary']['source']);
});

$runner->finish('override_test');
