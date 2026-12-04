<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Oncall\FatigueAnalyzer;
use GlpiPlugin\Oncall\Rotation;
use GlpiPlugin\Oncall\Schedule;

$runner = new TestRunner();

$runner->test('Classifies healthy, watch, and burnout_risk responders deterministically', static function (): void {
    $analyzer = new FatigueAnalyzer('Europe/Paris');

    // User 101 (Healthy): single 24h weekday shift, 0 night pages, 0 weekend hours
    // User 102 (Watch): 72h Thu-Sun shift (48h weekend), 3 night pages, 4 consecutive days
    // User 103 (Burnout): 8 consecutive days with back-to-back shifts, 48h weekend, 6 night pages
    $shifts = [
        // User 101: Mon 09:00 -> Tue 09:00 (24h)
        [
            'user_id' => 101,
            'start'   => strtotime('2026-01-05 09:00:00 Europe/Paris'),
            'end'     => strtotime('2026-01-06 09:00:00 Europe/Paris'),
        ],
        // User 102: Fri 09:00 -> Mon 09:00 (72h, includes full Sat+Sun = 48h weekend)
        [
            'user_id' => 102,
            'start'   => strtotime('2026-01-09 09:00:00 Europe/Paris'),
            'end'     => strtotime('2026-01-12 09:00:00 Europe/Paris'),
        ],
        // User 103: back-to-back shifts spanning 8 consecutive days (Jan 12 .. Jan 19)
        [
            'user_id' => 103,
            'start'   => strtotime('2026-01-12 09:00:00 Europe/Paris'),
            'end'     => strtotime('2026-01-16 09:00:00 Europe/Paris'),
        ],
        [
            'user_id' => 103,
            'start'   => strtotime('2026-01-16 11:00:00 Europe/Paris'), // 2h rest (< 12h minRestHours) => back-to-back!
            'end'     => strtotime('2026-01-19 21:00:00 Europe/Paris'),
        ],
    ];

    $pages = [
        // User 102: 3 night pages (23:30, 02:15, 04:00)
        ['user_id' => 102, 'timestamp' => strtotime('2026-01-09 23:30:00 Europe/Paris')],
        ['user_id' => 102, 'timestamp' => strtotime('2026-01-10 02:15:00 Europe/Paris')],
        ['user_id' => 102, 'timestamp' => strtotime('2026-01-11 04:00:00 Europe/Paris')],
        // User 103: 6 night pages + 1 daytime page
        ['user_id' => 103, 'timestamp' => strtotime('2026-01-12 22:30:00 Europe/Paris')],
        ['user_id' => 103, 'timestamp' => strtotime('2026-01-13 01:00:00 Europe/Paris')],
        ['user_id' => 103, 'timestamp' => strtotime('2026-01-14 03:45:00 Europe/Paris')],
        ['user_id' => 103, 'timestamp' => strtotime('2026-01-15 06:59:00 Europe/Paris')],
        ['user_id' => 103, 'timestamp' => strtotime('2026-01-17 00:10:00 Europe/Paris')],
        ['user_id' => 103, 'timestamp' => strtotime('2026-01-18 23:00:00 Europe/Paris')],
        ['user_id' => 103, 'timestamp' => strtotime('2026-01-18 14:00:00 Europe/Paris')], // daytime
    ];

    $report = $analyzer->analyze($shifts, $pages, [101 => 'Alice', 102 => 'Bob', 103 => 'Clara']);

    assertSame(3, $report['team_summary']['responder_count']);
    assertSame(1, $report['team_summary']['healthy_count']);
    assertSame(1, $report['team_summary']['watch_count']);
    assertSame(1, $report['team_summary']['burnout_risk_count']);
    assertSame(9, $report['team_summary']['total_night_pages']);

    // Sorted highest fatigue first: Clara (103), Bob (102), Alice (101)
    $clara = $report['responders'][0];
    $bob = $report['responders'][1];
    $alice = $report['responders'][2];

    assertSame(103, $clara['user_id']);
    assertSame(FatigueAnalyzer::RISK_BURNOUT, $clara['risk_level']);
    assertTrue($clara['fatigue_score'] >= FatigueAnalyzer::BURNOUT_THRESHOLD);
    assertSame(6, $clara['night_pages']);
    assertSame(7, $clara['total_pages']);
    assertSame(1, $clara['back_to_back_shifts']);
    assertSame(8, $clara['max_consecutive_days']);
    assertSame(48.0, $clara['weekend_hours']);

    assertSame(102, $bob['user_id']);
    assertSame(FatigueAnalyzer::RISK_WATCH, $bob['risk_level']);
    assertTrue($bob['fatigue_score'] >= FatigueAnalyzer::WATCH_THRESHOLD && $bob['fatigue_score'] < FatigueAnalyzer::BURNOUT_THRESHOLD);
    assertSame(3, $bob['night_pages']);
    assertSame(48.0, $bob['weekend_hours']);

    assertSame(101, $alice['user_id']);
    assertSame(FatigueAnalyzer::RISK_HEALTHY, $alice['risk_level']);
    assertTrue($alice['fatigue_score'] < FatigueAnalyzer::WATCH_THRESHOLD);
    assertSame(0.0, $alice['weekend_hours']);
    assertSame(0, $alice['night_pages']);

    // Recommendations must suggest swapping from Clara (high priority) and Bob (medium priority) to Alice
    assertTrue(count($report['recommendations']) >= 2, 'Should recommend swaps for both burnout and watch responders');
    assertSame(103, $report['recommendations'][0]['from_user_id']);
    assertSame(101, $report['recommendations'][0]['to_user_id']);
    assertSame('high', $report['recommendations'][0]['priority']);
    assertSame(102, $report['recommendations'][1]['from_user_id']);
    assertSame(101, $report['recommendations'][1]['to_user_id']);
    assertSame('medium', $report['recommendations'][1]['priority']);
});

$runner->test('Night boundary check (22:00-07:00 local time) is exact', static function (): void {
    $analyzer = new FatigueAnalyzer('Europe/Paris');

    assertFalse($analyzer->isNightTimestamp(strtotime('2026-01-05 21:59:59 Europe/Paris')));
    assertTrue($analyzer->isNightTimestamp(strtotime('2026-01-05 22:00:00 Europe/Paris')));
    assertTrue($analyzer->isNightTimestamp(strtotime('2026-01-06 03:30:00 Europe/Paris')));
    assertTrue($analyzer->isNightTimestamp(strtotime('2026-01-06 06:59:59 Europe/Paris')));
    assertFalse($analyzer->isNightTimestamp(strtotime('2026-01-06 07:00:00 Europe/Paris')));
});

$runner->test('Fairness index equals 1.0 for balanced rotation and drops for skewed load', static function (): void {
    $analyzer = new FatigueAnalyzer('UTC');

    $balanced = $analyzer->analyze([
        ['user_id' => 1, 'start' => strtotime('2026-01-05 09:00:00 UTC'), 'end' => strtotime('2026-01-06 09:00:00 UTC')],
        ['user_id' => 2, 'start' => strtotime('2026-01-06 09:00:00 UTC'), 'end' => strtotime('2026-01-07 09:00:00 UTC')],
        ['user_id' => 3, 'start' => strtotime('2026-01-07 09:00:00 UTC'), 'end' => strtotime('2026-01-08 09:00:00 UTC')],
    ]);

    assertSame(1.0, $balanced['fairness_index']);
    assertSame([], $balanced['recommendations']);

    $skewed = $analyzer->analyze(
        [
            ['user_id' => 1, 'start' => strtotime('2026-01-05 09:00:00 UTC'), 'end' => strtotime('2026-01-12 09:00:00 UTC')],
        ],
        [],
        [1 => 'Overloaded', 2 => 'Fresh', 3 => 'Available'],
        [1, 2, 3]
    );

    assertTrue($skewed['fairness_index'] < 0.5, 'Skewed 1-of-3 load must yield low fairness index');
    assertTrue(count($skewed['recommendations']) >= 1);
});

$runner->test('extractShiftsFromSchedule feeds FatigueAnalyzer seamlessly', static function (): void {
    $start = strtotime('2026-01-05 09:00:00 UTC');
    $end = strtotime('2026-01-09 09:00:00 UTC');

    $schedule = new Schedule(id: 1, name: 'Ops', groupId: 1, timezone: 'UTC');
    $schedule->addRotation(new Rotation(
        id: 1,
        scheduleId: 1,
        tier: Rotation::TIER_PRIMARY,
        cadence: Rotation::CADENCE_DAILY,
        intervalLength: 1,
        handoffDayOfWeek: 1,
        handoffHour: 9,
        handoffMinute: 0,
        timezone: 'UTC',
        startTimestamp: $start,
        members: [10, 20],
    ));

    $shifts = FatigueAnalyzer::extractShiftsFromSchedule($schedule, $start, $end);
    assertSame(4, count($shifts));

    $report = (new FatigueAnalyzer('UTC'))->analyze($shifts);
    assertSame(2, $report['team_summary']['responder_count']);
    assertSame(1.0, $report['fairness_index']);
});

$runner->finish('fatigue_analyzer_test');
