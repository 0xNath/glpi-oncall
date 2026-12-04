<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Oncall\FollowTheSunScheduler;
use GlpiPlugin\Oncall\IcalExporter;
use GlpiPlugin\Oncall\Rotation;
use GlpiPlugin\Oncall\Schedule;

$runner = new TestRunner();

$makeRegionalSchedule = static function (int $id, string $name, string $tz, int $primaryUser, int $secondaryUser): Schedule {
    $anchor = strtotime('2026-01-05 00:00:00 ' . $tz);
    $sched = new Schedule(id: $id, name: $name, groupId: $id, timezone: $tz);
    $sched->addRotation(new Rotation(
        id: $id * 10 + 1,
        scheduleId: $id,
        tier: Rotation::TIER_PRIMARY,
        cadence: Rotation::CADENCE_WEEKLY,
        intervalLength: 1,
        handoffDayOfWeek: 1,
        handoffHour: 0,
        handoffMinute: 0,
        timezone: $tz,
        startTimestamp: $anchor,
        members: [$primaryUser],
    ));
    $sched->addRotation(new Rotation(
        id: $id * 10 + 2,
        scheduleId: $id,
        tier: Rotation::TIER_SECONDARY,
        cadence: Rotation::CADENCE_WEEKLY,
        intervalLength: 1,
        handoffDayOfWeek: 1,
        handoffHour: 0,
        handoffMinute: 0,
        timezone: $tz,
        startTimestamp: $anchor,
        members: [$secondaryUser],
    ));
    return $sched;
};

$runner->test('3-region Follow-the-Sun (EMEA + AMER + APAC) achieves 100% 24/7 continuity with zero gaps', static function () use ($makeRegionalSchedule): void {
    // In winter (Jan 2026):
    // Europe/Paris (UTC+1): 08:00-17:00 CET  => 07:00-16:00 UTC
    // America/New_York (UTC-5): 09:00-19:00 EST => 14:00-24:00 UTC (overlaps 14-16 UTC with EMEA)
    // Asia/Tokyo (UTC+9): 09:00-17:00 JST => 00:00-08:00 UTC (overlaps 07-08 UTC with EMEA)
    $fts = (new FollowTheSunScheduler('Global SRE 24/7'))
        ->addRegion('EMEA', 'Europe/Paris', 8, 0, 17, 0, $makeRegionalSchedule(1, 'EMEA', 'Europe/Paris', 101, 102))
        ->addRegion('AMER', 'America/New_York', 9, 0, 19, 0, $makeRegionalSchedule(2, 'AMER', 'America/New_York', 201, 202))
        ->addRegion('APAC', 'Asia/Tokyo', 9, 0, 17, 0, $makeRegionalSchedule(3, 'APAC', 'Asia/Tokyo', 301, 302));

    $rangeStart = strtotime('2026-01-05 00:00:00 UTC');
    $rangeEnd = strtotime('2026-01-08 00:00:00 UTC'); // 72 hours

    $report = $fts->validateContinuity($rangeStart, $rangeEnd);

    assertTrue($report['is_continuous'], 'Global FTS must have zero coverage gaps');
    assertSame(0, $report['total_gap_minutes']);
    assertSame(4320, $report['total_minutes']);
    assertSame(4320, $report['covered_minutes']);
    assertSame(100.0, $report['coverage_percent']);
    assertSame([], $report['gaps']);
    assertTrue($report['overlap_minutes'] > 0, 'Handoff overlaps should be tracked');

    // Verify point-in-time resolution in each region
    $apacHit = $fts->resolveAt(strtotime('2026-01-05 03:00:00 UTC')); // 12:00 Tokyo
    assertTrue($apacHit['covered']);
    assertSame('APAC', $apacHit['region']);
    assertSame(301, $apacHit['primary_user_id']);
    assertSame(302, $apacHit['secondary_user_id']);

    $emeaHit = $fts->resolveAt(strtotime('2026-01-05 10:00:00 UTC')); // 11:00 Paris
    assertTrue($emeaHit['covered']);
    assertSame('EMEA', $emeaHit['region']);
    assertSame(101, $emeaHit['primary_user_id']);

    $amerHit = $fts->resolveAt(strtotime('2026-01-05 18:00:00 UTC')); // 13:00 New York
    assertTrue($amerHit['covered']);
    assertSame('AMER', $amerHit['region']);
    assertSame(201, $amerHit['primary_user_id']);
});

$runner->test('Detects uncovered gap minutes accurately when regional hours leave a hole', static function () use ($makeRegionalSchedule): void {
    // EMEA: 09:00-17:00 UTC (Europe/London in Jan)
    // AMER: 14:00-22:00 UTC (America/New_York 09:00-17:00 EST)
    // Missing: 22:00-09:00 UTC = 11 hours = 660 minutes per day!
    $fts = (new FollowTheSunScheduler('Partial Coverage'))
        ->addRegion('EMEA', 'Europe/London', 9, 0, 17, 0, $makeRegionalSchedule(1, 'EMEA', 'Europe/London', 101, 102))
        ->addRegion('AMER', 'America/New_York', 9, 0, 17, 0, $makeRegionalSchedule(2, 'AMER', 'America/New_York', 201, 202));

    $start = strtotime('2026-01-05 00:00:00 UTC');
    $end = strtotime('2026-01-06 00:00:00 UTC');

    $report = $fts->validateContinuity($start, $end);
    assertFalse($report['is_continuous']);
    assertSame(660, $report['total_gap_minutes']);
    assertSame(780, $report['covered_minutes']);
    assertSame(2, count($report['gaps']), 'Expect 00:00-09:00 UTC (540m) and 22:00-24:00 UTC (120m) gaps');
    assertSame(540, $report['gaps'][0]['duration_minutes']);
    assertSame(120, $report['gaps'][1]['duration_minutes']);

    $gapLookup = $fts->resolveAt(strtotime('2026-01-05 03:00:00 UTC'));
    assertFalse($gapLookup['covered']);
    assertSame('gap', $gapLookup['source']);
    assertSame(null, $gapLookup['primary_user_id']);
});

$runner->test('Detects DST-induced coverage gap when US springs forward before Europe', static function () use ($makeRegionalSchedule): void {
    // Tightly abutted winter schedule (zero buffer):
    // APAC Asia/Tokyo (UTC+9, no DST): 09:00-17:00 JST => 00:00-08:00 UTC
    // EMEA Europe/Paris (UTC+1 in early March): 09:00-17:00 CET => 08:00-16:00 UTC
    // AMER America/New_York: 11:00-19:00 EST (UTC-5) => 16:00-24:00 UTC
    // On 2026-03-08 US springs forward to EDT (UTC-4), so 11:00-19:00 EDT => 15:00-23:00 UTC,
    // leaving a 60-minute gap at 23:00-24:00 UTC!
    $fts = (new FollowTheSunScheduler('Tight DST Test'))
        ->addRegion('APAC', 'Asia/Tokyo', 9, 0, 17, 0, $makeRegionalSchedule(3, 'APAC', 'Asia/Tokyo', 301, 302))
        ->addRegion('EMEA', 'Europe/Paris', 9, 0, 17, 0, $makeRegionalSchedule(1, 'EMEA', 'Europe/Paris', 101, 102))
        ->addRegion('AMER', 'America/New_York', 11, 0, 19, 0, $makeRegionalSchedule(2, 'AMER', 'America/New_York', 201, 202));

    // Before US DST (2026-03-05): continuous!
    $beforeDst = $fts->validateContinuity(
        strtotime('2026-03-05 00:00:00 UTC'),
        strtotime('2026-03-06 00:00:00 UTC')
    );
    assertTrue($beforeDst['is_continuous']);
    assertSame(0, $beforeDst['total_gap_minutes']);

    // After US DST, before EU DST (2026-03-10): 60-minute gap at 23:00-24:00 UTC!
    $duringDstMismatch = $fts->validateContinuity(
        strtotime('2026-03-10 00:00:00 UTC'),
        strtotime('2026-03-11 00:00:00 UTC')
    );
    assertFalse($duringDstMismatch['is_continuous']);
    assertSame(60, $duringDstMismatch['total_gap_minutes']);
});

$runner->test('Overlap priority tie-breaking and IcalExporter shift bridge', static function () use ($makeRegionalSchedule): void {
    $fts = (new FollowTheSunScheduler('Priority Overlap'))
        ->addRegion('EMEA', 'UTC', 8, 0, 16, 0, $makeRegionalSchedule(1, 'EMEA', 'UTC', 101, 102), [1, 2, 3, 4, 5, 6, 7], priority: 5)
        ->addRegion('AMER', 'UTC', 14, 0, 22, 0, $makeRegionalSchedule(2, 'AMER', 'UTC', 201, 202), [1, 2, 3, 4, 5, 6, 7], priority: 10);

    // At 15:00 UTC both overlap; AMER has higher priority (10 > 5)
    $atOverlap = $fts->resolveAt(strtotime('2026-01-05 15:00:00 UTC'));
    assertSame('AMER', $atOverlap['region']);
    assertSame(201, $atOverlap['primary_user_id']);
    assertSame(['AMER', 'EMEA'], $atOverlap['overlapping_regions']);

    $shifts = $fts->toShiftList(
        strtotime('2026-01-05 08:00:00 UTC'),
        strtotime('2026-01-05 22:00:00 UTC')
    );
    assertSame(2, count($shifts));
    $ics = (new IcalExporter())->exportShifts($shifts, 'Priority Overlap', 'UTC', [101 => 'Alice', 201 => 'Bob'], strtotime('2026-01-05 08:00:00 UTC'));
    assertSame(2, substr_count($ics, "BEGIN:VEVENT\r\n"));
});

$runner->finish('follow_the_sun_test');
