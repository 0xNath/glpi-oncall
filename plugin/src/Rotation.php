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
 * Deterministic daily/weekly on-call rotation with timezone & DST-safe handoff boundaries.
 */
final class Rotation
{
    public const TIER_PRIMARY = 'primary';
    public const TIER_SECONDARY = 'secondary';

    public const CADENCE_DAILY = 'daily';
    public const CADENCE_WEEKLY = 'weekly';

    /** @var list<int> */
    private array $members;

    private DateTimeZone $tz;

    /**
     * @param list<int> $members Ordered list of GLPI user IDs (non-empty)
     */
    public function __construct(
        public readonly int $id,
        public readonly int $scheduleId,
        public readonly string $tier,
        public readonly string $cadence,
        public readonly int $intervalLength,
        public readonly int $handoffDayOfWeek, // ISO-8601: 1 (Mon) .. 7 (Sun)
        public readonly int $handoffHour,      // 0 .. 23
        public readonly int $handoffMinute,    // 0 .. 59
        public readonly string $timezone,
        public readonly int $startTimestamp,
        array $members,
    ) {
        if (!in_array($tier, [self::TIER_PRIMARY, self::TIER_SECONDARY], true)) {
            throw new InvalidArgumentException("Invalid rotation tier: {$tier}");
        }
        if (!in_array($cadence, [self::CADENCE_DAILY, self::CADENCE_WEEKLY], true)) {
            throw new InvalidArgumentException("Invalid rotation cadence: {$cadence}");
        }
        if ($intervalLength < 1) {
            throw new InvalidArgumentException('intervalLength must be >= 1');
        }
        if ($handoffDayOfWeek < 1 || $handoffDayOfWeek > 7) {
            throw new InvalidArgumentException('handoffDayOfWeek must be between 1 (Mon) and 7 (Sun)');
        }
        if ($handoffHour < 0 || $handoffHour > 23) {
            throw new InvalidArgumentException('handoffHour must be between 0 and 23');
        }
        if ($handoffMinute < 0 || $handoffMinute > 59) {
            throw new InvalidArgumentException('handoffMinute must be between 0 and 59');
        }
        if ($members === []) {
            throw new InvalidArgumentException('Rotation must contain at least one member');
        }

        $normalized = [];
        foreach ($members as $member) {
            if (!is_int($member) || $member <= 0) {
                throw new InvalidArgumentException('Rotation member IDs must be positive integers');
            }
            $normalized[] = $member;
        }
        $this->members = $normalized;
        $this->tz = new DateTimeZone($timezone);
    }

    /**
     * @return list<int>
     */
    public function getMembers(): array
    {
        return $this->members;
    }

    /**
     * Resolve which user ID is on call at the given Unix timestamp.
     */
    public function resolveMemberAt(int $timestamp): int
    {
        $shiftIndex = $this->shiftIndexAt($timestamp);
        $count = count($this->members);
        $memberIndex = (($shiftIndex % $count) + $count) % $count;
        return $this->members[$memberIndex];
    }

    /**
     * Return the current shift window [start, end) containing $timestamp.
     *
     * @return array{start: int, end: int, shift_index: int, user_id: int}
     */
    public function currentShiftWindow(int $timestamp): array
    {
        $shiftIndex = $this->shiftIndexAt($timestamp);
        $periodDays = $this->periodDays();
        $anchorDate = $this->anchorLocalDate();

        $startDate = $this->addCalendarDays($anchorDate, $shiftIndex * $periodDays);
        $endDate = $this->addCalendarDays($anchorDate, ($shiftIndex + 1) * $periodDays);

        return [
            'start'       => $this->localHandoffTimestamp($startDate),
            'end'         => $this->localHandoffTimestamp($endDate),
            'shift_index' => $shiftIndex,
            'user_id'     => $this->resolveMemberAt($timestamp),
        ];
    }

    /**
     * Return the Unix timestamp of the next handoff strictly after $timestamp.
     */
    public function nextHandoffAfter(int $timestamp): int
    {
        return $this->currentShiftWindow($timestamp)['end'];
    }

    /**
     * Compute the signed integer shift index at $timestamp relative to the anchor handoff.
     */
    public function shiftIndexAt(int $timestamp): int
    {
        $anchorDate = $this->anchorLocalDate();
        $targetLocal = (new DateTimeImmutable('@' . $timestamp))->setTimezone($this->tz);
        $targetDate = $targetLocal->format('Y-m-d');

        $daysDiff = self::calendarDayDiff($anchorDate, $targetDate);

        $handoffTime = sprintf('%02d%02d00', $this->handoffHour, $this->handoffMinute);
        if ($targetLocal->format('His') < $handoffTime) {
            $daysDiff -= 1;
        }

        return self::floorDiv($daysDiff, $this->periodDays());
    }

    private function periodDays(): int
    {
        return $this->cadence === self::CADENCE_WEEKLY
            ? 7 * $this->intervalLength
            : $this->intervalLength;
    }

    /**
     * Compute the anchor local date (Y-m-d) aligned to the handoff boundary on or before startTimestamp.
     */
    private function anchorLocalDate(): string
    {
        $startLocal = (new DateTimeImmutable('@' . $this->startTimestamp))->setTimezone($this->tz);
        $date = $startLocal->format('Y-m-d');
        $handoffTime = sprintf('%02d%02d00', $this->handoffHour, $this->handoffMinute);

        if ($this->cadence === self::CADENCE_DAILY) {
            if ($startLocal->format('His') < $handoffTime) {
                $date = $this->addCalendarDays($date, -1);
            }
            return $date;
        }

        // Weekly cadence: align to the most recent handoffDayOfWeek on or before startTimestamp.
        $currentDow = (int) $startLocal->format('N');
        $daysBack = ($currentDow - $this->handoffDayOfWeek + 7) % 7;
        if ($daysBack === 0 && $startLocal->format('His') < $handoffTime) {
            $daysBack = 7;
        }

        return $this->addCalendarDays($date, -$daysBack);
    }

    private function addCalendarDays(string $ymd, int $days): string
    {
        $dt = new DateTimeImmutable($ymd . ' 00:00:00', new DateTimeZone('UTC'));
        $sign = $days >= 0 ? '+' : '';
        return $dt->modify("{$sign}{$days} days")->format('Y-m-d');
    }

    private function localHandoffTimestamp(string $ymd): int
    {
        $spec = sprintf('%s %02d:%02d:00', $ymd, $this->handoffHour, $this->handoffMinute);
        return (new DateTimeImmutable($spec, $this->tz))->getTimestamp();
    }

    /**
     * Exact calendar day difference ($toYmd - $fromYmd), immune to DST length variations.
     */
    private static function calendarDayDiff(string $fromYmd, string $toYmd): int
    {
        $from = (new DateTimeImmutable($fromYmd . ' 00:00:00', new DateTimeZone('UTC')))->getTimestamp();
        $to = (new DateTimeImmutable($toYmd . ' 00:00:00', new DateTimeZone('UTC')))->getTimestamp();
        return intdiv($to - $from, 86400);
    }

    /**
     * Mathematical floor division for positive divisor.
     */
    private static function floorDiv(int $dividend, int $divisor): int
    {
        $q = intdiv($dividend, $divisor);
        $r = $dividend % $divisor;
        if ($r < 0) {
            $q -= 1;
        }
        return $q;
    }
}
