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
 * On-call schedule per GLPI group & entity combining rotations, overrides, and holiday calendar.
 */
final class Schedule
{
    /** @var array<int, self> In-memory schedule registry keyed by groupId */
    private static array $registry = [];

    /** @var array<string, Rotation> Keyed by tier ('primary' | 'secondary') */
    private array $rotations = [];

    /** @var list<Override> */
    private array $overrides = [];

    /** @var array<string, array{name: string, primary_user_id: ?int, secondary_user_id: ?int}> Keyed by 'Y-m-d' */
    private array $holidays = [];

    private DateTimeZone $tz;

    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly int $groupId,
        public readonly int $entityId = 0,
        public readonly string $timezone = 'UTC',
    ) {
        if ($groupId <= 0) {
            throw new InvalidArgumentException('Schedule groupId must be a positive integer');
        }
        $this->tz = new DateTimeZone($timezone);
    }

    public static function register(self $schedule): void
    {
        self::$registry[$schedule->groupId] = $schedule;
    }

    public static function clearRegistry(): void
    {
        self::$registry = [];
    }

    public static function findByGroup(int $groupId): ?self
    {
        return self::$registry[$groupId] ?? null;
    }

    /**
     * Return all schedules registered in memory.
     *
     * @return array<int, self>
     */
    public static function allRegistered(): array
    {
        return self::$registry;
    }

    /**
     * Deterministic lookup of who is on call (primary + secondary) for a GLPI group at a timestamp.
     *
     * @return array{
     *   group_id: int,
     *   entity_id: int,
     *   schedule_id: ?int,
     *   timestamp: int,
     *   timezone: string,
     *   is_holiday: bool,
     *   holiday_name: ?string,
     *   primary: array{user_id: ?int, source: string, override_id: ?int, reason: ?string},
     *   secondary: array{user_id: ?int, source: string, override_id: ?int, reason: ?string}
     * }
     */
    public static function whoIsOnCall(int $groupId, int $timestamp): array
    {
        $schedule = self::findByGroup($groupId);
        if ($schedule === null) {
            return [
                'group_id'     => $groupId,
                'entity_id'    => 0,
                'schedule_id'  => null,
                'timestamp'    => $timestamp,
                'timezone'     => 'UTC',
                'is_holiday'   => false,
                'holiday_name' => null,
                'primary'      => ['user_id' => null, 'source' => 'none', 'override_id' => null, 'reason' => null],
                'secondary'    => ['user_id' => null, 'source' => 'none', 'override_id' => null, 'reason' => null],
            ];
        }

        return $schedule->resolveAt($timestamp);
    }

    public function addRotation(Rotation $rotation): self
    {
        $this->rotations[$rotation->tier] = $rotation;
        return $this;
    }

    public function getRotation(string $tier): ?Rotation
    {
        return $this->rotations[$tier] ?? null;
    }

    /**
     * @return array<string, Rotation>
     */
    public function getRotations(): array
    {
        return $this->rotations;
    }

    public function addOverride(Override $override): self
    {
        $this->overrides[] = $override;
        return $this;
    }

    /**
     * @return list<Override>
     */
    public function getOverrides(): array
    {
        return $this->overrides;
    }

    /**
     * @return array<string, array{name: string, primary_user_id: ?int, secondary_user_id: ?int}>
     */
    public function getHolidays(): array
    {
        return $this->holidays;
    }

    /**
     * Add a calendar holiday (Y-m-d in the schedule's timezone) with optional dedicated coverage.
     */
    public function addHoliday(
        string $dateYmd,
        string $name = 'Holiday',
        ?int $primaryUserId = null,
        ?int $secondaryUserId = null,
    ): self {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateYmd)) {
            throw new InvalidArgumentException("Invalid holiday date format (expected Y-m-d): {$dateYmd}");
        }
        $this->holidays[$dateYmd] = [
            'name'              => $name,
            'primary_user_id'   => $primaryUserId,
            'secondary_user_id' => $secondaryUserId,
        ];
        return $this;
    }

    public function isHoliday(int $timestamp): bool
    {
        return $this->holidayEntryAt($timestamp) !== null;
    }

    /**
     * Resolve primary and secondary on-call responders at $timestamp.
     *
     * Precedence per tier:
     * 1. Active explicit Override (highest priority, latest createdAt, highest id)
     * 2. Holiday calendar responder (when $timestamp falls on a holiday with a configured tier user)
     * 3. Active Rotation for the tier
     *
     * @return array{
     *   group_id: int,
     *   entity_id: int,
     *   schedule_id: int,
     *   timestamp: int,
     *   timezone: string,
     *   is_holiday: bool,
     *   holiday_name: ?string,
     *   primary: array{user_id: ?int, source: string, override_id: ?int, reason: ?string},
     *   secondary: array{user_id: ?int, source: string, override_id: ?int, reason: ?string}
     * }
     */
    public function resolveAt(int $timestamp): array
    {
        $holiday = $this->holidayEntryAt($timestamp);

        return [
            'group_id'     => $this->groupId,
            'entity_id'    => $this->entityId,
            'schedule_id'  => $this->id,
            'timestamp'    => $timestamp,
            'timezone'     => $this->timezone,
            'is_holiday'   => $holiday !== null,
            'holiday_name' => $holiday['name'] ?? null,
            'primary'      => $this->resolveTier(Rotation::TIER_PRIMARY, $timestamp, $holiday),
            'secondary'    => $this->resolveTier(Rotation::TIER_SECONDARY, $timestamp, $holiday),
        ];
    }

    /**
     * Return the current primary rotation shift window, or null if no primary rotation exists.
     *
     * @return array{start: int, end: int, shift_index: int, user_id: int}|null
     */
    public function currentPrimaryShiftWindow(int $timestamp): ?array
    {
        $primary = $this->rotations[Rotation::TIER_PRIMARY] ?? null;
        return $primary?->currentShiftWindow($timestamp);
    }

    /**
     * @param array{name: string, primary_user_id: ?int, secondary_user_id: ?int}|null $holiday
     * @return array{user_id: ?int, source: string, override_id: ?int, reason: ?string}
     */
    private function resolveTier(string $tier, int $timestamp, ?array $holiday): array
    {
        $override = Override::resolveWinner($this->overrides, $timestamp, $tier);
        if ($override !== null) {
            return [
                'user_id'     => $override->userId,
                'source'      => 'override',
                'override_id' => $override->id,
                'reason'      => $override->reason,
            ];
        }

        if ($holiday !== null) {
            $holidayKey = $tier === Rotation::TIER_PRIMARY ? 'primary_user_id' : 'secondary_user_id';
            $holidayUser = $holiday[$holidayKey];
            if ($holidayUser !== null) {
                return [
                    'user_id'     => $holidayUser,
                    'source'      => 'holiday',
                    'override_id' => null,
                    'reason'      => $holiday['name'],
                ];
            }
        }

        $rotation = $this->rotations[$tier] ?? null;
        if ($rotation !== null) {
            return [
                'user_id'     => $rotation->resolveMemberAt($timestamp),
                'source'      => 'rotation',
                'override_id' => null,
                'reason'      => null,
            ];
        }

        return [
            'user_id'     => null,
            'source'      => 'none',
            'override_id' => null,
            'reason'      => null,
        ];
    }

    /**
     * @return array{name: string, primary_user_id: ?int, secondary_user_id: ?int}|null
     */
    private function holidayEntryAt(int $timestamp): ?array
    {
        $localDate = (new DateTimeImmutable('@' . $timestamp))
            ->setTimezone($this->tz)
            ->format('Y-m-d');
        return $this->holidays[$localDate] ?? null;
    }
}
