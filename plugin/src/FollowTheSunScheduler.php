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

namespace GlpiPlugin\Oncall;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Follow-the-Sun multi-timezone scheduler chaining regional rotations/schedules
 * (e.g. EMEA, AMER, APAC) with exact DST-aware 24/7 continuity validation.
 */
final class FollowTheSunScheduler
{
    /**
     * @var list<array{
     *   region: string,
     *   timezone: string,
     *   tz: DateTimeZone,
     *   start_hour: int,
     *   start_minute: int,
     *   end_hour: int,
     *   end_minute: int,
     *   days_of_week: list<int>,
     *   schedule: ?Schedule,
     *   rotation: ?Rotation,
     *   priority: int,
     *   order: int
     * }>
     */
    private array $regions = [];

    public function __construct(
        public readonly string $name = 'Global Follow-the-Sun',
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('FollowTheSunScheduler name must not be empty');
        }
    }

    /**
     * Register a regional coverage leg backed by either a Schedule or a Rotation.
     *
     * @param list<int> $daysOfWeek ISO-8601 days (1 = Mon .. 7 = Sun); default all 7 days
     */
    public function addRegion(
        string $region,
        string $timezone,
        int $startHour,
        int $startMinute,
        int $endHour,
        int $endMinute,
        Schedule|Rotation $source,
        array $daysOfWeek = [1, 2, 3, 4, 5, 6, 7],
        int $priority = 0,
    ): self {
        if (trim($region) === '') {
            throw new InvalidArgumentException('Region name must not be empty');
        }
        if ($startHour < 0 || $startHour > 23 || $endHour < 0 || $endHour > 24) {
            throw new InvalidArgumentException('Invalid startHour or endHour');
        }
        if ($startMinute < 0 || $startMinute > 59 || $endMinute < 0 || $endMinute > 59) {
            throw new InvalidArgumentException('Invalid startMinute or endMinute');
        }
        if ($endHour === 24 && $endMinute !== 0) {
            throw new InvalidArgumentException('endMinute must be 0 when endHour is 24');
        }
        if ($startHour === $endHour && $startMinute === $endMinute) {
            throw new InvalidArgumentException('Regional coverage window start and end must differ');
        }
        if ($daysOfWeek === []) {
            throw new InvalidArgumentException('daysOfWeek must not be empty');
        }

        $normalizedDays = [];
        foreach ($daysOfWeek as $day) {
            if (!is_int($day) || $day < 1 || $day > 7) {
                throw new InvalidArgumentException('daysOfWeek values must be integers between 1 (Mon) and 7 (Sun)');
            }
            $normalizedDays[$day] = $day;
        }
        ksort($normalizedDays);

        $tz = new DateTimeZone($timezone);

        $this->regions[] = [
            'region'       => $region,
            'timezone'     => $timezone,
            'tz'           => $tz,
            'start_hour'   => $startHour,
            'start_minute' => $startMinute,
            'end_hour'     => $endHour,
            'end_minute'   => $endMinute,
            'days_of_week' => array_values($normalizedDays),
            'schedule'     => $source instanceof Schedule ? $source : null,
            'rotation'     => $source instanceof Rotation ? $source : null,
            'priority'     => $priority,
            'order'        => count($this->regions),
        ];

        return $this;
    }

    /**
     * Return registered region metadata.
     *
     * @return list<array{region: string, timezone: string, start: string, end: string, days_of_week: list<int>, priority: int}>
     */
    public function getRegions(): array
    {
        $out = [];
        foreach ($this->regions as $r) {
            $out[] = [
                'region'       => $r['region'],
                'timezone'     => $r['timezone'],
                'start'        => sprintf('%02d:%02d', $r['start_hour'], $r['start_minute']),
                'end'          => sprintf('%02d:%02d', $r['end_hour'], $r['end_minute']),
                'days_of_week' => $r['days_of_week'],
                'priority'     => $r['priority'],
            ];
        }
        return $out;
    }

    /**
     * Resolve which region and responder(s) are on call at a given Unix timestamp.
     *
     * @return array{
     *   timestamp: int,
     *   covered: bool,
     *   region: ?string,
     *   timezone: ?string,
     *   primary_user_id: ?int,
     *   secondary_user_id: ?int,
     *   source: string,
     *   overlapping_regions: list<string>
     * }
     */
    public function resolveAt(int $timestamp): array
    {
        $active = [];
        foreach ($this->regions as $leg) {
            if ($this->legCoversTimestamp($leg, $timestamp)) {
                $active[] = $leg;
            }
        }

        if ($active === []) {
            return [
                'timestamp'           => $timestamp,
                'covered'             => false,
                'region'              => null,
                'timezone'            => null,
                'primary_user_id'     => null,
                'secondary_user_id'   => null,
                'source'              => 'gap',
                'overlapping_regions' => [],
            ];
        }

        usort($active, static function (array $a, array $b): int {
            if ($a['priority'] !== $b['priority']) {
                return $b['priority'] <=> $a['priority'];
            }
            return $a['order'] <=> $b['order'];
        });

        $winner = $active[0];
        $resolved = $this->resolveLegResponders($winner, $timestamp);

        return [
            'timestamp'           => $timestamp,
            'covered'             => $resolved['primary_user_id'] !== null,
            'region'              => $winner['region'],
            'timezone'            => $winner['timezone'],
            'primary_user_id'     => $resolved['primary_user_id'],
            'secondary_user_id'   => $resolved['secondary_user_id'],
            'source'              => $resolved['source'],
            'overlapping_regions' => array_map(static fn (array $r): string => $r['region'], $active),
        ];
    }

    /**
     * Validate 24/7 continuity across [rangeStart, rangeEnd) using an exact UTC interval sweep-line.
     *
     * Automatically detects uncovered gap minutes, regional handoff overlaps, and DST-induced gaps.
     *
     * @return array{
     *   name: string,
     *   range_start: int,
     *   range_end: int,
     *   is_continuous: bool,
     *   total_minutes: int,
     *   covered_minutes: int,
     *   total_gap_minutes: int,
     *   overlap_minutes: int,
     *   coverage_percent: float,
     *   gaps: list<array{start: int, end: int, duration_minutes: int}>,
     *   overlaps: list<array{start: int, end: int, duration_minutes: int, regions: list<string>}>,
     *   timeline: list<array{
     *     start: int,
     *     end: int,
     *     region: ?string,
     *     timezone: ?string,
     *     primary_user_id: ?int,
     *     secondary_user_id: ?int,
     *     covered: bool
     *   }>
     * }
     */
    public function validateContinuity(int $rangeStart, int $rangeEnd): array
    {
        if ($rangeEnd <= $rangeStart) {
            throw new InvalidArgumentException('rangeEnd must be strictly greater than rangeStart');
        }

        $boundaries = [$rangeStart => true, $rangeEnd => true];
        /** @var list<array{leg: array<string, mixed>, start: int, end: int}> $intervals */
        $intervals = [];

        foreach ($this->regions as $leg) {
            foreach ($this->expandLegIntervals($leg, $rangeStart, $rangeEnd) as $iv) {
                $intervals[] = ['leg' => $leg, 'start' => $iv['start'], 'end' => $iv['end']];
                $boundaries[$iv['start']] = true;
                $boundaries[$iv['end']] = true;
            }
        }

        // Also include rotation handoff boundaries inside the range so timeline splits when responders change
        foreach ($this->regions as $leg) {
            $rotations = [];
            if ($leg['schedule'] !== null) {
                $rotations = array_values($leg['schedule']->getRotations());
            } elseif ($leg['rotation'] !== null) {
                $rotations = [$leg['rotation']];
            }
            foreach ($rotations as $rotation) {
                $cursor = $rangeStart;
                $safety = 0;
                while ($cursor < $rangeEnd && $safety < 10000) {
                    $safety++;
                    $win = $rotation->currentShiftWindow($cursor);
                    if ($win['start'] > $rangeStart && $win['start'] < $rangeEnd) {
                        $boundaries[$win['start']] = true;
                    }
                    if ($win['end'] > $rangeStart && $win['end'] < $rangeEnd) {
                        $boundaries[$win['end']] = true;
                    }
                    if ($win['end'] <= $cursor) {
                        break;
                    }
                    $cursor = $win['end'];
                }
            }
        }

        $sorted = array_keys($boundaries);
        sort($sorted, SORT_NUMERIC);

        $totalSeconds = $rangeEnd - $rangeStart;
        $coveredSeconds = 0;
        $gapSeconds = 0;
        $overlapSeconds = 0;

        $gaps = [];
        $overlaps = [];
        $timeline = [];

        $count = count($sorted);
        for ($i = 0; $i < $count - 1; $i++) {
            $t0 = $sorted[$i];
            $t1 = $sorted[$i + 1];
            if ($t1 <= $t0) {
                continue;
            }
            $dur = $t1 - $t0;

            $activeLegs = [];
            foreach ($intervals as $item) {
                if ($item['start'] <= $t0 && $item['end'] >= $t1) {
                    $activeLegs[] = $item['leg'];
                }
            }

            if ($activeLegs === []) {
                $gapSeconds += $dur;
                $this->appendMergedGap($gaps, $t0, $t1);
                $this->appendMergedTimeline($timeline, [
                    'start'             => $t0,
                    'end'               => $t1,
                    'region'            => null,
                    'timezone'          => null,
                    'primary_user_id'   => null,
                    'secondary_user_id' => null,
                    'covered'           => false,
                ]);
                continue;
            }

            usort($activeLegs, static function (array $a, array $b): int {
                if ($a['priority'] !== $b['priority']) {
                    return $b['priority'] <=> $a['priority'];
                }
                return $a['order'] <=> $b['order'];
            });

            $coveredSeconds += $dur;
            if (count($activeLegs) > 1) {
                $overlapSeconds += $dur;
                $regionNames = array_values(array_unique(array_map(
                    static fn (array $r): string => $r['region'],
                    $activeLegs
                )));
                $this->appendMergedOverlap($overlaps, $t0, $t1, $regionNames);
            }

            $winner = $activeLegs[0];
            $responders = $this->resolveLegResponders($winner, $t0);
            $this->appendMergedTimeline($timeline, [
                'start'             => $t0,
                'end'               => $t1,
                'region'            => $winner['region'],
                'timezone'          => $winner['timezone'],
                'primary_user_id'   => $responders['primary_user_id'],
                'secondary_user_id' => $responders['secondary_user_id'],
                'covered'           => $responders['primary_user_id'] !== null,
            ]);
        }

        return [
            'name'              => $this->name,
            'range_start'       => $rangeStart,
            'range_end'         => $rangeEnd,
            'is_continuous'     => $gapSeconds === 0,
            'total_minutes'     => (int) round($totalSeconds / 60),
            'covered_minutes'   => (int) round($coveredSeconds / 60),
            'total_gap_minutes' => $gapSeconds === 0 ? 0 : (int) ceil($gapSeconds / 60),
            'overlap_minutes'   => (int) round($overlapSeconds / 60),
            'coverage_percent'  => $totalSeconds > 0 ? round(($coveredSeconds / $totalSeconds) * 100, 2) : 0.0,
            'gaps'              => $gaps,
            'overlaps'          => $overlaps,
            'timeline'          => $timeline,
        ];
    }

    /**
     * Export covered timeline segments as shift records suitable for IcalExporter::exportShifts() or FatigueAnalyzer.
     *
     * @return list<array{start: int, end: int, user_id: int, tier: string, region: ?string, source: string}>
     */
    public function toShiftList(int $rangeStart, int $rangeEnd): array
    {
        $report = $this->validateContinuity($rangeStart, $rangeEnd);
        $shifts = [];
        foreach ($report['timeline'] as $entry) {
            if ($entry['covered'] && $entry['primary_user_id'] !== null) {
                $shifts[] = [
                    'start'   => $entry['start'],
                    'end'     => $entry['end'],
                    'user_id' => $entry['primary_user_id'],
                    'tier'    => Rotation::TIER_PRIMARY,
                    'region'  => $entry['region'],
                    'source'  => 'follow_the_sun',
                ];
            }
        }
        return $shifts;
    }

    /**
     * Expand a regional leg's local business-hour windows overlapping [rangeStart, rangeEnd) into UTC intervals.
     *
     * @param array<string, mixed> $leg
     * @return list<array{start: int, end: int}>
     */
    private function expandLegIntervals(array $leg, int $rangeStart, int $rangeEnd): array
    {
        /** @var DateTimeZone $tz */
        $tz = $leg['tz'];
        $startLocal = (new DateTimeImmutable('@' . $rangeStart))->setTimezone($tz)->modify('-1 day');
        $endLocal = (new DateTimeImmutable('@' . $rangeEnd))->setTimezone($tz)->modify('+1 day');

        $cursorDate = new DateTimeImmutable($startLocal->format('Y-m-d') . ' 00:00:00', new DateTimeZone('UTC'));
        $lastDate = new DateTimeImmutable($endLocal->format('Y-m-d') . ' 00:00:00', new DateTimeZone('UTC'));

        $isOvernight = ($leg['end_hour'] * 60 + $leg['end_minute']) <= ($leg['start_hour'] * 60 + $leg['start_minute']);
        $intervals = [];

        while ($cursorDate <= $lastDate) {
            $ymd = $cursorDate->format('Y-m-d');
            $dayStartLocal = new DateTimeImmutable($ymd . ' 00:00:00', $tz);
            $dow = (int) $dayStartLocal->format('N');

            if (in_array($dow, $leg['days_of_week'], true)) {
                $winStart = (new DateTimeImmutable(
                    sprintf('%s %02d:%02d:00', $ymd, $leg['start_hour'], $leg['start_minute']),
                    $tz
                ))->getTimestamp();

                if ($leg['end_hour'] === 24 && $leg['end_minute'] === 0) {
                    $nextYmd = $cursorDate->modify('+1 day')->format('Y-m-d');
                    $winEnd = (new DateTimeImmutable($nextYmd . ' 00:00:00', $tz))->getTimestamp();
                } elseif ($isOvernight) {
                    $nextYmd = $cursorDate->modify('+1 day')->format('Y-m-d');
                    $winEnd = (new DateTimeImmutable(
                        sprintf('%s %02d:%02d:00', $nextYmd, $leg['end_hour'], $leg['end_minute']),
                        $tz
                    ))->getTimestamp();
                } else {
                    $winEnd = (new DateTimeImmutable(
                        sprintf('%s %02d:%02d:00', $ymd, $leg['end_hour'], $leg['end_minute']),
                        $tz
                    ))->getTimestamp();
                }

                $clippedStart = max($rangeStart, $winStart);
                $clippedEnd = min($rangeEnd, $winEnd);
                if ($clippedEnd > $clippedStart) {
                    $intervals[] = ['start' => $clippedStart, 'end' => $clippedEnd];
                }
            }

            $cursorDate = $cursorDate->modify('+1 day');
        }

        return $intervals;
    }

    /**
     * @param array<string, mixed> $leg
     */
    private function legCoversTimestamp(array $leg, int $timestamp): bool
    {
        foreach ($this->expandLegIntervals($leg, $timestamp, $timestamp + 1) as $iv) {
            if ($iv['start'] <= $timestamp && $timestamp < $iv['end']) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $leg
     * @return array{primary_user_id: ?int, secondary_user_id: ?int, source: string}
     */
    private function resolveLegResponders(array $leg, int $timestamp): array
    {
        if ($leg['schedule'] instanceof Schedule) {
            $res = $leg['schedule']->resolveAt($timestamp);
            return [
                'primary_user_id'   => $res['primary']['user_id'],
                'secondary_user_id' => $res['secondary']['user_id'],
                'source'            => (string) $res['primary']['source'],
            ];
        }

        if ($leg['rotation'] instanceof Rotation) {
            $uid = $leg['rotation']->resolveMemberAt($timestamp);
            return [
                'primary_user_id'   => $leg['rotation']->tier === Rotation::TIER_PRIMARY ? $uid : null,
                'secondary_user_id' => $leg['rotation']->tier === Rotation::TIER_SECONDARY ? $uid : null,
                'source'            => 'rotation',
            ];
        }

        return [
            'primary_user_id'   => null,
            'secondary_user_id' => null,
            'source'            => 'none',
        ];
    }

    /**
     * @param list<array{start: int, end: int, duration_minutes: int}> $gaps
     */
    private function appendMergedGap(array &$gaps, int $start, int $end): void
    {
        $lastIdx = count($gaps) - 1;
        if ($lastIdx >= 0 && $gaps[$lastIdx]['end'] === $start) {
            $gaps[$lastIdx]['end'] = $end;
            $gaps[$lastIdx]['duration_minutes'] = (int) ceil(($gaps[$lastIdx]['end'] - $gaps[$lastIdx]['start']) / 60);
            return;
        }
        $gaps[] = [
            'start'            => $start,
            'end'              => $end,
            'duration_minutes' => (int) ceil(($end - $start) / 60),
        ];
    }

    /**
     * @param list<array{start: int, end: int, duration_minutes: int, regions: list<string>}> $overlaps
     * @param list<string> $regions
     */
    private function appendMergedOverlap(array &$overlaps, int $start, int $end, array $regions): void
    {
        $lastIdx = count($overlaps) - 1;
        if ($lastIdx >= 0 && $overlaps[$lastIdx]['end'] === $start && $overlaps[$lastIdx]['regions'] === $regions) {
            $overlaps[$lastIdx]['end'] = $end;
            $overlaps[$lastIdx]['duration_minutes'] = (int) round(($overlaps[$lastIdx]['end'] - $overlaps[$lastIdx]['start']) / 60);
            return;
        }
        $overlaps[] = [
            'start'            => $start,
            'end'              => $end,
            'duration_minutes' => (int) round(($end - $start) / 60),
            'regions'          => $regions,
        ];
    }

    /**
     * @param list<array{
     *   start: int,
     *   end: int,
     *   region: ?string,
     *   timezone: ?string,
     *   primary_user_id: ?int,
     *   secondary_user_id: ?int,
     *   covered: bool
     * }> $timeline
     * @param array{
     *   start: int,
     *   end: int,
     *   region: ?string,
     *   timezone: ?string,
     *   primary_user_id: ?int,
     *   secondary_user_id: ?int,
     *   covered: bool
     * } $entry
     */
    private function appendMergedTimeline(array &$timeline, array $entry): void
    {
        $lastIdx = count($timeline) - 1;
        if (
            $lastIdx >= 0
            && $timeline[$lastIdx]['end'] === $entry['start']
            && $timeline[$lastIdx]['region'] === $entry['region']
            && $timeline[$lastIdx]['primary_user_id'] === $entry['primary_user_id']
            && $timeline[$lastIdx]['secondary_user_id'] === $entry['secondary_user_id']
            && $timeline[$lastIdx]['covered'] === $entry['covered']
        ) {
            $timeline[$lastIdx]['end'] = $entry['end'];
            return;
        }
        $timeline[] = $entry;
    }
}
