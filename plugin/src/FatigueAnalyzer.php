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
 * Deterministic On-Call Fatigue & Fairness Analyzer.
 *
 * Evaluates shift history and off-hours paging load per responder:
 * - Night pages (22:00-07:00 local time)
 * - Weekend hours (Saturday & Sunday local time)
 * - Consecutive on-call calendar days
 * - Back-to-back shifts (gap below minimum rest threshold)
 *
 * Produces a 0-100 fatigue risk score (healthy / watch / burnout_risk),
 * Jain's fairness index across the team, and actionable shift-swap recommendations.
 */
final class FatigueAnalyzer
{
    public const RISK_HEALTHY = 'healthy';
    public const RISK_WATCH = 'watch';
    public const RISK_BURNOUT = 'burnout_risk';

    public const WATCH_THRESHOLD = 40;
    public const BURNOUT_THRESHOLD = 70;

    public const NIGHT_START_HOUR = 22;
    public const NIGHT_END_HOUR = 7;

    public const DEFAULT_MIN_REST_HOURS = 12;

    private DateTimeZone $tz;

    public function __construct(
        public readonly string $timezone = 'UTC',
        public readonly int $minRestHours = self::DEFAULT_MIN_REST_HOURS,
    ) {
        if ($minRestHours < 1) {
            throw new InvalidArgumentException('minRestHours must be >= 1');
        }
        $this->tz = new DateTimeZone($timezone);
    }

    /**
     * Extract shift records from a Schedule over [rangeStart, rangeEnd) for fatigue analysis.
     *
     * @return list<array{user_id: int, start: int, end: int, tier: string}>
     */
    public static function extractShiftsFromSchedule(
        Schedule $schedule,
        int $rangeStart,
        int $rangeEnd,
        string $tier = Rotation::TIER_PRIMARY,
    ): array {
        $exporter = new IcalExporter();
        $segments = $exporter->collectScheduleSegments($schedule, $rangeStart, $rangeEnd, [$tier]);
        $shifts = [];
        foreach ($segments as $seg) {
            $shifts[] = [
                'user_id' => $seg['user_id'],
                'start'   => $seg['start'],
                'end'     => $seg['end'],
                'tier'    => $seg['tier'],
            ];
        }
        return $shifts;
    }

    /**
     * Analyze shift history and paging events across all responders.
     *
     * @param list<array{user_id: int, start: int, end: int, tier?: string}> $shifts
     * @param list<array{user_id: int, timestamp: int, severity?: string, incident_key?: string}> $pages
     * @param array<int, string> $userNames Optional map of user_id => display name
     * @param list<int> $rosterUserIds Optional full team roster (includes responders with 0 shifts for fairness)
     *
     * @return array{
     *   timezone: string,
     *   min_rest_hours: int,
     *   responders: list<array{
     *     user_id: int,
     *     label: string,
     *     shift_count: int,
     *     total_shift_hours: float,
     *     night_hours: float,
     *     weekend_hours: float,
     *     total_pages: int,
     *     night_pages: int,
     *     max_consecutive_days: int,
     *     back_to_back_shifts: int,
     *     fatigue_score: int,
     *     risk_level: string
     *   }>,
     *   fairness_index: float,
     *   team_summary: array{
     *     responder_count: int,
     *     healthy_count: int,
     *     watch_count: int,
     *     burnout_risk_count: int,
     *     average_fatigue_score: float,
     *     average_shift_hours: float,
     *     total_night_pages: int
     *   },
     *   recommendations: list<array{
     *     from_user_id: int,
     *     from_label: string,
     *     from_fatigue_score: int,
     *     from_risk_level: string,
     *     to_user_id: int,
     *     to_label: string,
     *     to_fatigue_score: int,
     *     to_risk_level: string,
     *     suggested_hours_to_swap: float,
     *     priority: string,
     *     reason: string
     *   }>
     * }
     */
    public function analyze(
        array $shifts,
        array $pages = [],
        array $userNames = [],
        array $rosterUserIds = [],
    ): array {
        /** @var array<int, list<array{start: int, end: int, tier: string}>> $shiftsByUser */
        $shiftsByUser = [];
        /** @var array<int, list<array{timestamp: int, severity: string}>> $pagesByUser */
        $pagesByUser = [];

        foreach ($rosterUserIds as $uid) {
            if (is_int($uid) && $uid > 0) {
                $shiftsByUser[$uid] = [];
                $pagesByUser[$uid] = [];
            }
        }

        foreach ($shifts as $shift) {
            $uid = (int) $shift['user_id'];
            $start = (int) $shift['start'];
            $end = (int) $shift['end'];
            if ($uid <= 0 || $end <= $start) {
                continue;
            }
            $shiftsByUser[$uid] ??= [];
            $pagesByUser[$uid] ??= [];
            $shiftsByUser[$uid][] = [
                'start' => $start,
                'end'   => $end,
                'tier'  => (string) ($shift['tier'] ?? Rotation::TIER_PRIMARY),
            ];
        }

        foreach ($pages as $page) {
            $uid = (int) $page['user_id'];
            $ts = (int) $page['timestamp'];
            if ($uid <= 0) {
                continue;
            }
            $shiftsByUser[$uid] ??= [];
            $pagesByUser[$uid] ??= [];
            $pagesByUser[$uid][] = [
                'timestamp' => $ts,
                'severity'  => (string) ($page['severity'] ?? 'P1'),
            ];
        }

        $userIds = array_keys($shiftsByUser);
        sort($userIds, SORT_NUMERIC);

        $responders = [];
        $healthyCount = 0;
        $watchCount = 0;
        $burnoutCount = 0;
        $sumFatigue = 0;
        $sumHours = 0.0;
        $totalNightPages = 0;
        $loadVector = [];

        foreach ($userIds as $uid) {
            $userShifts = $shiftsByUser[$uid];
            usort($userShifts, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

            $totalSeconds = 0;
            $nightSeconds = 0;
            $weekendSeconds = 0;
            /** @var array<string, true> $activeDates */
            $activeDates = [];
            $backToBack = 0;
            $minRestSeconds = $this->minRestHours * 3600;

            $prevEnd = null;
            foreach ($userShifts as $s) {
                $totalSeconds += ($s['end'] - $s['start']);
                $nightSeconds += $this->calculateNightSeconds($s['start'], $s['end']);
                $weekendSeconds += $this->calculateWeekendSeconds($s['start'], $s['end']);
                foreach ($this->extractLocalDates($s['start'], $s['end']) as $ymd) {
                    $activeDates[$ymd] = true;
                }

                if ($prevEnd !== null) {
                    $gap = $s['start'] - $prevEnd;
                    if ($gap < $minRestSeconds) {
                        $backToBack++;
                    }
                }
                $prevEnd = $prevEnd === null ? $s['end'] : max($prevEnd, $s['end']);
            }

            $userPages = $pagesByUser[$uid];
            $totalPages = count($userPages);
            $nightPages = 0;
            foreach ($userPages as $p) {
                if ($this->isNightTimestamp($p['timestamp'])) {
                    $nightPages++;
                }
            }

            $maxConsecutiveDays = $this->calculateMaxConsecutiveDays(array_keys($activeDates));
            $totalShiftHours = round($totalSeconds / 3600, 2);
            $nightHours = round($nightSeconds / 3600, 2);
            $weekendHours = round($weekendSeconds / 3600, 2);

            $score = $this->computeFatigueScore(
                $totalShiftHours,
                $weekendHours,
                $totalPages,
                $nightPages,
                $maxConsecutiveDays,
                $backToBack
            );
            $risk = self::classifyRisk($score);

            if ($risk === self::RISK_HEALTHY) {
                $healthyCount++;
            } elseif ($risk === self::RISK_WATCH) {
                $watchCount++;
            } else {
                $burnoutCount++;
            }

            $sumFatigue += $score;
            $sumHours += $totalShiftHours;
            $totalNightPages += $nightPages;
            $loadVector[] = $totalShiftHours + ($nightPages * 4.0) + ($weekendHours * 0.5);

            $responders[] = [
                'user_id'              => $uid,
                'label'                => $userNames[$uid] ?? "User #{$uid}",
                'shift_count'          => count($userShifts),
                'total_shift_hours'    => $totalShiftHours,
                'night_hours'          => $nightHours,
                'weekend_hours'        => $weekendHours,
                'total_pages'          => $totalPages,
                'night_pages'          => $nightPages,
                'max_consecutive_days' => $maxConsecutiveDays,
                'back_to_back_shifts'  => $backToBack,
                'fatigue_score'        => $score,
                'risk_level'           => $risk,
            ];
        }

        // Sort responders by highest fatigue score first, then highest hours, then user_id asc
        usort($responders, static function (array $a, array $b): int {
            if ($a['fatigue_score'] !== $b['fatigue_score']) {
                return $b['fatigue_score'] <=> $a['fatigue_score'];
            }
            if ($a['total_shift_hours'] !== $b['total_shift_hours']) {
                return $b['total_shift_hours'] <=> $a['total_shift_hours'];
            }
            return $a['user_id'] <=> $b['user_id'];
        });

        $responderCount = count($responders);
        $avgHours = $responderCount > 0 ? round($sumHours / $responderCount, 2) : 0.0;
        $avgFatigue = $responderCount > 0 ? round($sumFatigue / $responderCount, 2) : 0.0;
        $fairnessIndex = self::computeJainsFairnessIndex($loadVector);
        $recommendations = $this->buildRecommendations($responders, $avgHours);

        return [
            'timezone'        => $this->timezone,
            'min_rest_hours'  => $this->minRestHours,
            'responders'      => $responders,
            'fairness_index'  => $fairnessIndex,
            'team_summary'    => [
                'responder_count'       => $responderCount,
                'healthy_count'         => $healthyCount,
                'watch_count'           => $watchCount,
                'burnout_risk_count'    => $burnoutCount,
                'average_fatigue_score' => $avgFatigue,
                'average_shift_hours'   => $avgHours,
                'total_night_pages'     => $totalNightPages,
            ],
            'recommendations' => $recommendations,
        ];
    }

    /**
     * Classify a numeric fatigue score (0-100) into a deterministic risk level.
     */
    public static function classifyRisk(int $score): string
    {
        if ($score >= self::BURNOUT_THRESHOLD) {
            return self::RISK_BURNOUT;
        }
        if ($score >= self::WATCH_THRESHOLD) {
            return self::RISK_WATCH;
        }
        return self::RISK_HEALTHY;
    }

    /**
     * Check whether a timestamp falls during local night hours (22:00-07:00).
     */
    public function isNightTimestamp(int $timestamp): bool
    {
        $hour = (int) (new DateTimeImmutable('@' . $timestamp))
            ->setTimezone($this->tz)
            ->format('G');
        return $hour >= self::NIGHT_START_HOUR || $hour < self::NIGHT_END_HOUR;
    }

    private function computeFatigueScore(
        float $totalShiftHours,
        float $weekendHours,
        int $totalPages,
        int $nightPages,
        int $maxConsecutiveDays,
        int $backToBackShifts,
    ): int {
        $dayPages = max(0, $totalPages - $nightPages);

        $nightPagePts = min(35.0, $nightPages * 7.0);
        $dayPagePts = min(10.0, $dayPages * 1.5);
        $weekendPts = min(20.0, $weekendHours * 0.5);
        $consecutivePts = min(20.0, max(0, $maxConsecutiveDays - 3) * 4.0);
        $backToBackPts = min(20.0, $backToBackShifts * 10.0);
        $heavyLoadPts = min(15.0, max(0.0, ($totalShiftHours - 48.0) * 0.25));

        $raw = (int) round($nightPagePts + $dayPagePts + $weekendPts + $consecutivePts + $backToBackPts + $heavyLoadPts);
        return max(0, min(100, $raw));
    }

    /**
     * Exact seconds of [start, end) falling inside local 22:00-07:00 windows.
     */
    private function calculateNightSeconds(int $start, int $end): int
    {
        $startLocal = (new DateTimeImmutable('@' . $start))->setTimezone($this->tz)->modify('-1 day');
        $endLocal = (new DateTimeImmutable('@' . $end))->setTimezone($this->tz)->modify('+1 day');

        $cursor = new DateTimeImmutable($startLocal->format('Y-m-d') . ' 00:00:00', new DateTimeZone('UTC'));
        $last = new DateTimeImmutable($endLocal->format('Y-m-d') . ' 00:00:00', new DateTimeZone('UTC'));

        $seconds = 0;
        while ($cursor <= $last) {
            $ymd = $cursor->format('Y-m-d');
            $nextYmd = $cursor->modify('+1 day')->format('Y-m-d');

            $nightStart = (new DateTimeImmutable(
                sprintf('%s %02d:00:00', $ymd, self::NIGHT_START_HOUR),
                $this->tz
            ))->getTimestamp();
            $nightEnd = (new DateTimeImmutable(
                sprintf('%s %02d:00:00', $nextYmd, self::NIGHT_END_HOUR),
                $this->tz
            ))->getTimestamp();

            $overlap = min($end, $nightEnd) - max($start, $nightStart);
            if ($overlap > 0) {
                $seconds += $overlap;
            }

            $cursor = $cursor->modify('+1 day');
        }

        return $seconds;
    }

    /**
     * Exact seconds of [start, end) falling on local Saturday (6) or Sunday (7).
     */
    private function calculateWeekendSeconds(int $start, int $end): int
    {
        $startLocal = (new DateTimeImmutable('@' . $start))->setTimezone($this->tz);
        $endLocal = (new DateTimeImmutable('@' . ($end - 1)))->setTimezone($this->tz);

        $cursor = new DateTimeImmutable($startLocal->format('Y-m-d') . ' 00:00:00', new DateTimeZone('UTC'));
        $last = new DateTimeImmutable($endLocal->format('Y-m-d') . ' 00:00:00', new DateTimeZone('UTC'));

        $seconds = 0;
        while ($cursor <= $last) {
            $ymd = $cursor->format('Y-m-d');
            $dayStart = new DateTimeImmutable($ymd . ' 00:00:00', $this->tz);
            $dow = (int) $dayStart->format('N');

            if ($dow === 6 || $dow === 7) {
                $nextYmd = $cursor->modify('+1 day')->format('Y-m-d');
                $dayEnd = new DateTimeImmutable($nextYmd . ' 00:00:00', $this->tz);
                $overlap = min($end, $dayEnd->getTimestamp()) - max($start, $dayStart->getTimestamp());
                if ($overlap > 0) {
                    $seconds += $overlap;
                }
            }

            $cursor = $cursor->modify('+1 day');
        }

        return $seconds;
    }

    /**
     * Return all local calendar dates (Y-m-d) touched by [start, end).
     *
     * @return list<string>
     */
    private function extractLocalDates(int $start, int $end): array
    {
        $startYmd = (new DateTimeImmutable('@' . $start))->setTimezone($this->tz)->format('Y-m-d');
        $endYmd = (new DateTimeImmutable('@' . ($end - 1)))->setTimezone($this->tz)->format('Y-m-d');

        $cursor = new DateTimeImmutable($startYmd . ' 00:00:00', new DateTimeZone('UTC'));
        $last = new DateTimeImmutable($endYmd . ' 00:00:00', new DateTimeZone('UTC'));

        $dates = [];
        while ($cursor <= $last) {
            $dates[] = $cursor->format('Y-m-d');
            $cursor = $cursor->modify('+1 day');
        }
        return $dates;
    }

    /**
     * @param list<string> $datesYmd
     */
    private function calculateMaxConsecutiveDays(array $datesYmd): int
    {
        if ($datesYmd === []) {
            return 0;
        }
        sort($datesYmd);
        $maxStreak = 1;
        $streak = 1;
        $utc = new DateTimeZone('UTC');
        $prevTs = (new DateTimeImmutable($datesYmd[0] . ' 00:00:00', $utc))->getTimestamp();

        $count = count($datesYmd);
        for ($i = 1; $i < $count; $i++) {
            $curTs = (new DateTimeImmutable($datesYmd[$i] . ' 00:00:00', $utc))->getTimestamp();
            if (($curTs - $prevTs) === 86400) {
                $streak++;
                if ($streak > $maxStreak) {
                    $maxStreak = $streak;
                }
            } else {
                $streak = 1;
            }
            $prevTs = $curTs;
        }

        return $maxStreak;
    }

    /**
     * Jain's fairness index: (sum x_i)^2 / (n * sum x_i^2), in [0, 1]. Returns 1.0 if all loads are equal or zero.
     *
     * @param list<float> $values
     */
    private static function computeJainsFairnessIndex(array $values): float
    {
        $n = count($values);
        if ($n <= 1) {
            return 1.0;
        }
        $sum = 0.0;
        $sumSq = 0.0;
        foreach ($values as $v) {
            $sum += $v;
            $sumSq += ($v * $v);
        }
        if ($sumSq <= 0.0) {
            return 1.0;
        }
        return round(($sum * $sum) / ($n * $sumSq), 4);
    }

    /**
     * Generate deterministic shift-swap recommendations from fatigued/overloaded responders to healthy peers.
     *
     * @param list<array{
     *   user_id: int,
     *   label: string,
     *   shift_count: int,
     *   total_shift_hours: float,
     *   night_hours: float,
     *   weekend_hours: float,
     *   total_pages: int,
     *   night_pages: int,
     *   max_consecutive_days: int,
     *   back_to_back_shifts: int,
     *   fatigue_score: int,
     *   risk_level: string
     * }> $responders
     * @return list<array{
     *   from_user_id: int,
     *   from_label: string,
     *   from_fatigue_score: int,
     *   from_risk_level: string,
     *   to_user_id: int,
     *   to_label: string,
     *   to_fatigue_score: int,
     *   to_risk_level: string,
     *   suggested_hours_to_swap: float,
     *   priority: string,
     *   reason: string
     * }>
     */
    private function buildRecommendations(array $responders, float $avgHours): array
    {
        if (count($responders) < 2) {
            return [];
        }

        $candidatesToReceive = array_values(array_filter(
            $responders,
            static fn (array $r): bool => $r['risk_level'] === self::RISK_HEALTHY
        ));
        usort($candidatesToReceive, static function (array $a, array $b): int {
            if ($a['fatigue_score'] !== $b['fatigue_score']) {
                return $a['fatigue_score'] <=> $b['fatigue_score'];
            }
            if ($a['total_shift_hours'] !== $b['total_shift_hours']) {
                return $a['total_shift_hours'] <=> $b['total_shift_hours'];
            }
            return $a['user_id'] <=> $b['user_id'];
        });

        if ($candidatesToReceive === []) {
            return [];
        }

        $minScore = $candidatesToReceive[0]['fatigue_score'];
        $recommendations = [];
        $receiverIdx = 0;
        $receiverCount = count($candidatesToReceive);

        foreach ($responders as $overloaded) {
            $needsRelief = $overloaded['risk_level'] !== self::RISK_HEALTHY
                || ($overloaded['fatigue_score'] - $minScore) >= 25
                || ($overloaded['total_shift_hours'] - $avgHours) >= 16.0;

            if (!$needsRelief) {
                continue;
            }

            // Pick next available healthy receiver distinct from overloaded responder
            $receiver = null;
            for ($attempt = 0; $attempt < $receiverCount; $attempt++) {
                $cand = $candidatesToReceive[($receiverIdx + $attempt) % $receiverCount];
                if ($cand['user_id'] !== $overloaded['user_id'] && $cand['fatigue_score'] < $overloaded['fatigue_score']) {
                    $receiver = $cand;
                    $receiverIdx = ($receiverIdx + $attempt + 1) % $receiverCount;
                    break;
                }
            }
            if ($receiver === null) {
                continue;
            }

            $hoursGap = max(8.0, round(($overloaded['total_shift_hours'] - $receiver['total_shift_hours']) / 2, 1));
            $reasons = [];
            if ($overloaded['risk_level'] === self::RISK_BURNOUT) {
                $reasons[] = "burnout risk (score {$overloaded['fatigue_score']}/100)";
            } elseif ($overloaded['risk_level'] === self::RISK_WATCH) {
                $reasons[] = "elevated fatigue (score {$overloaded['fatigue_score']}/100)";
            }
            if ($overloaded['night_pages'] >= 3) {
                $reasons[] = "{$overloaded['night_pages']} night pages";
            }
            if ($overloaded['back_to_back_shifts'] > 0) {
                $reasons[] = "{$overloaded['back_to_back_shifts']} back-to-back shift(s)";
            }
            if ($overloaded['max_consecutive_days'] >= 5) {
                $reasons[] = "{$overloaded['max_consecutive_days']} consecutive days";
            }
            if ($reasons === []) {
                $reasons[] = sprintf(
                    'imbalanced load (%.1fh vs %.1fh)',
                    $overloaded['total_shift_hours'],
                    $receiver['total_shift_hours']
                );
            }

            $priority = match ($overloaded['risk_level']) {
                self::RISK_BURNOUT => 'high',
                self::RISK_WATCH   => 'medium',
                default            => 'low',
            };

            $recommendations[] = [
                'from_user_id'            => $overloaded['user_id'],
                'from_label'              => $overloaded['label'],
                'from_fatigue_score'      => $overloaded['fatigue_score'],
                'from_risk_level'         => $overloaded['risk_level'],
                'to_user_id'              => $receiver['user_id'],
                'to_label'                => $receiver['label'],
                'to_fatigue_score'        => $receiver['fatigue_score'],
                'to_risk_level'           => $receiver['risk_level'],
                'suggested_hours_to_swap' => $hoursGap,
                'priority'                => $priority,
                'reason'                  => 'Swap ~' . $hoursGap . 'h from ' . $overloaded['label'] . ' to ' . $receiver['label'] . ': ' . implode(', ', $reasons) . '.',
            ];
        }

        return $recommendations;
    }
}
