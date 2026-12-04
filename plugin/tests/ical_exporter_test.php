<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Oncall\IcalExporter;
use GlpiPlugin\Oncall\Override;
use GlpiPlugin\Oncall\Rotation;
use GlpiPlugin\Oncall\Schedule;

$runner = new TestRunner();

$runner->test('RFC 5545 basic calendar structure, CRLF endings, and UTC timestamps', static function (): void {
    $start = strtotime('2026-01-05 09:00:00 UTC');
    $end = strtotime('2026-01-08 09:00:00 UTC');

    $schedule = new Schedule(id: 1, name: 'Core SRE', groupId: 10, entityId: 0, timezone: 'UTC');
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
        members: [101, 102, 103],
    ));

    $exporter = new IcalExporter();
    $ics = $exporter->exportSchedule(
        schedule: $schedule,
        rangeStart: $start,
        rangeEnd: $end,
        userNames: [101 => 'Alice', 102 => 'Bob', 103 => 'Clara'],
        tiers: [Rotation::TIER_PRIMARY],
        dtstamp: $start,
    );

    assertContains("BEGIN:VCALENDAR\r\n", $ics);
    assertContains("VERSION:2.0\r\n", $ics);
    assertContains("END:VCALENDAR\r\n", $ics);
    assertSame(3, substr_count($ics, "BEGIN:VEVENT\r\n"), '3 daily shifts should produce 3 VEVENT blocks');
    assertContains("DTSTART:20260105T090000Z\r\n", $ics);
    assertContains("DTEND:20260106T090000Z\r\n", $ics);
    assertContains("DTSTAMP:20260105T090000Z\r\n", $ics);

    // Strictly CRLF: removing all \r\n must leave zero bare \n or \r
    $withoutCrlf = str_replace("\r\n", '', $ics);
    assertFalse(str_contains($withoutCrlf, "\n"), 'Output must not contain bare LF');
    assertFalse(str_contains($withoutCrlf, "\r"), 'Output must not contain bare CR');
});

$runner->test('RFC 5545 75-octet line folding is UTF-8 safe and reversible', static function (): void {
    // Mix of ASCII and multi-byte UTF-8 characters (é, —, 日本語)
    $longLine = 'SUMMARY:' . str_repeat('Équipe Réseau — 監視担当 ', 8);
    $folded = IcalExporter::foldLine($longLine);

    $lines = explode("\r\n", $folded);
    assertTrue(count($lines) > 1, 'Long line must be folded into multiple lines');

    foreach ($lines as $idx => $line) {
        assertTrue(strlen($line) <= 75, "Line {$idx} exceeds 75 octets: " . strlen($line));
        assertTrue(mb_check_encoding($line, 'UTF-8'), "Line {$idx} must remain valid UTF-8");
        if ($idx > 0) {
            assertSame(' ', $line[0], "Continuation line {$idx} must start with a single space");
        }
    }

    // Unfolding per RFC 5545 §3.1 (remove CRLF + single space) must exactly restore the original line
    $unfolded = str_replace("\r\n ", '', $folded);
    assertSame($longLine, $unfolded);
});

$runner->test('RFC 5545 TEXT escaping handles backslash, semicolon, comma, and newlines', static function (): void {
    $raw = "Escalation; Team A, Ops\\Core\nLine 2\r\nLine 3";
    $escaped = IcalExporter::escapeText($raw);
    assertSame('Escalation\\; Team A\\, Ops\\\\Core\\nLine 2\\nLine 3', $escaped);
});

$runner->test('Deterministic UIDs across repeated exports', static function (): void {
    $start = strtotime('2026-02-02 09:00:00 UTC');
    $end = strtotime('2026-02-09 09:00:00 UTC');

    $schedule = new Schedule(id: 7, name: 'Platform', groupId: 20, timezone: 'UTC');
    $schedule->addRotation(new Rotation(
        id: 1,
        scheduleId: 7,
        tier: Rotation::TIER_PRIMARY,
        cadence: Rotation::CADENCE_WEEKLY,
        intervalLength: 1,
        handoffDayOfWeek: 1,
        handoffHour: 9,
        handoffMinute: 0,
        timezone: 'UTC',
        startTimestamp: $start,
        members: [10, 20],
    ));

    $exporter = new IcalExporter();
    $ics1 = $exporter->exportSchedule($schedule, $start, $end, [10 => 'Alice'], null, [Rotation::TIER_PRIMARY], 1700000000);
    $ics2 = $exporter->exportSchedule($schedule, $start, $end, [10 => 'Alice'], null, [Rotation::TIER_PRIMARY], 1700000000);

    assertSame($ics1, $ics2, 'Repeated exports with same dtstamp must be byte-identical');
    assertContains('UID:oncall-schedule-7-primary-' . $start . '-u10-', $ics1);
});

$runner->test('User filtering and override/holiday splitting in Schedule export', static function (): void {
    $start = strtotime('2026-07-13 00:00:00 Europe/Paris');
    $end = strtotime('2026-07-16 00:00:00 Europe/Paris');

    $schedule = new Schedule(id: 3, name: 'FR SRE', groupId: 30, timezone: 'Europe/Paris');
    $schedule->addRotation(new Rotation(
        id: 1,
        scheduleId: 3,
        tier: Rotation::TIER_PRIMARY,
        cadence: Rotation::CADENCE_WEEKLY,
        intervalLength: 1,
        handoffDayOfWeek: 1,
        handoffHour: 0,
        handoffMinute: 0,
        timezone: 'Europe/Paris',
        startTimestamp: $start,
        members: [101],
    ));
    // Holiday on July 14th covered by user 900
    $schedule->addHoliday('2026-07-14', 'Bastille Day', 900, null);
    // Override on July 15th 08:00-18:00 by user 202
    $schedule->addOverride(new Override(
        id: 55,
        scheduleId: 3,
        tier: Override::TIER_PRIMARY,
        userId: 202,
        startTimestamp: strtotime('2026-07-15 08:00:00 Europe/Paris'),
        endTimestamp: strtotime('2026-07-15 18:00:00 Europe/Paris'),
        reason: Override::REASON_SWAP,
    ));

    $exporter = new IcalExporter();
    $allSegments = $exporter->collectScheduleSegments($schedule, $start, $end, [Rotation::TIER_PRIMARY]);
    // Segments: Jul 13 (101), Jul 14 (900 holiday), Jul 15 00-08 (101), Jul 15 08-18 (202 override), Jul 15 18-24 (101)
    assertSame(5, count($allSegments));
    assertSame('holiday', $allSegments[1]['source']);
    assertSame(900, $allSegments[1]['user_id']);
    assertSame('override', $allSegments[3]['source']);
    assertSame(202, $allSegments[3]['user_id']);

    // Filter to user 202 only
    $icsUser202 = $exporter->exportSchedule($schedule, $start, $end, [202 => 'Bob'], 202, [Rotation::TIER_PRIMARY], $start);
    assertSame(1, substr_count($icsUser202, "BEGIN:VEVENT\r\n"));
    assertContains('(Override)', str_replace("\r\n ", '', $icsUser202));
});

$runner->test('DST spring-forward (23h) and fall-back (25h) transitions export exact UTC DTSTART/DTEND', static function (): void {
    // Europe/Paris springs forward on 2026-03-29 at 02:00 CET -> 03:00 CEST
    $springStart = strtotime('2026-03-28 09:00:00 Europe/Paris'); // 08:00Z
    $springEnd = strtotime('2026-03-30 09:00:00 Europe/Paris');   // 07:00Z
    $rotSpring = new Rotation(
        id: 11,
        scheduleId: 1,
        tier: Rotation::TIER_PRIMARY,
        cadence: Rotation::CADENCE_DAILY,
        intervalLength: 1,
        handoffDayOfWeek: 1,
        handoffHour: 9,
        handoffMinute: 0,
        timezone: 'Europe/Paris',
        startTimestamp: $springStart,
        members: [101, 102],
    );

    $exporter = new IcalExporter();
    $icsSpring = $exporter->exportRotation($rotSpring, 'Paris DST Spring', $springStart, $springEnd, [101 => 'Alice', 102 => 'Bob'], null, $springStart);
    // First shift: 2026-03-28 08:00Z -> 2026-03-29 07:00Z (23 hours!)
    assertContains("DTSTART:20260328T080000Z\r\n", $icsSpring);
    assertContains("DTEND:20260329T070000Z\r\n", $icsSpring);

    // Europe/Paris falls back on 2026-10-25 at 03:00 CEST -> 02:00 CET
    $fallStart = strtotime('2026-10-24 09:00:00 Europe/Paris'); // 07:00Z
    $fallEnd = strtotime('2026-10-26 09:00:00 Europe/Paris');   // 08:00Z
    $rotFall = new Rotation(
        id: 12,
        scheduleId: 1,
        tier: Rotation::TIER_PRIMARY,
        cadence: Rotation::CADENCE_DAILY,
        intervalLength: 1,
        handoffDayOfWeek: 1,
        handoffHour: 9,
        handoffMinute: 0,
        timezone: 'Europe/Paris',
        startTimestamp: $fallStart,
        members: [101, 102],
    );

    $icsFall = $exporter->exportRotation($rotFall, 'Paris DST Fall', $fallStart, $fallEnd, [101 => 'Alice', 102 => 'Bob'], null, $fallStart);
    // First shift: 2026-10-24 07:00Z -> 2026-10-25 08:00Z (25 hours!)
    assertContains("DTSTART:20261024T070000Z\r\n", $icsFall);
    assertContains("DTEND:20261025T080000Z\r\n", $icsFall);
});

$runner->test('exportShifts produces valid events with region tags', static function (): void {
    $t0 = strtotime('2026-01-05 08:00:00 UTC');
    $t1 = strtotime('2026-01-05 16:00:00 UTC');
    $exporter = new IcalExporter();

    $ics = $exporter->exportShifts(
        [
            ['start' => $t0, 'end' => $t1, 'user_id' => 501, 'tier' => 'primary', 'region' => 'EMEA'],
        ],
        'Global FTS',
        'UTC',
        [501 => 'Alice'],
        $t0
    );

    $unfolded = str_replace("\r\n ", '', $ics);
    assertContains('SUMMARY:[On-Call EMEA Primary] Alice', $unfolded);
    assertContains('CATEGORIES:GLPI-ONCALL,PRIMARY,EMEA', $unfolded);
});

$runner->finish('ical_exporter_test');
