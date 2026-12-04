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

use InvalidArgumentException;

/**
 * Temporary on-call override (shift swap, sick leave, holiday coverage, manual override).
 *
 * Active window is half-open: [startTimestamp, endTimestamp).
 */
final class Override
{
    public const TIER_PRIMARY = 'primary';
    public const TIER_SECONDARY = 'secondary';
    public const TIER_BOTH = 'both';

    public const REASON_SWAP = 'swap';
    public const REASON_SICK_LEAVE = 'sick_leave';
    public const REASON_HOLIDAY = 'holiday';
    public const REASON_MANUAL = 'manual';

    public function __construct(
        public readonly int $id,
        public readonly int $scheduleId,
        public readonly string $tier,
        public readonly int $userId,
        public readonly int $startTimestamp,
        public readonly int $endTimestamp,
        public readonly string $reason = self::REASON_SWAP,
        public readonly int $priority = 10,
        public readonly int $createdAt = 0,
        public readonly ?int $replacedUserId = null,
    ) {
        if (!in_array($tier, [self::TIER_PRIMARY, self::TIER_SECONDARY, self::TIER_BOTH], true)) {
            throw new InvalidArgumentException("Invalid override tier: {$tier}");
        }
        if ($userId <= 0) {
            throw new InvalidArgumentException('Override userId must be a positive integer');
        }
        if ($endTimestamp <= $startTimestamp) {
            throw new InvalidArgumentException('Override endTimestamp must be strictly greater than startTimestamp');
        }
        if (!in_array($reason, [self::REASON_SWAP, self::REASON_SICK_LEAVE, self::REASON_HOLIDAY, self::REASON_MANUAL], true)) {
            throw new InvalidArgumentException("Invalid override reason: {$reason}");
        }
    }

    /**
     * Whether this override applies to the given timestamp and tier.
     */
    public function appliesAt(int $timestamp, string $tier): bool
    {
        if ($timestamp < $this->startTimestamp || $timestamp >= $this->endTimestamp) {
            return false;
        }
        return $this->tier === self::TIER_BOTH || $this->tier === $tier;
    }

    /**
     * Deterministically pick the winning override among candidates for a timestamp and tier.
     *
     * Precedence:
     * 1. Higher `priority`
     * 2. More recent `createdAt`
     * 3. Higher `id`
     *
     * @param list<self> $overrides
     */
    public static function resolveWinner(array $overrides, int $timestamp, string $tier): ?self
    {
        $winner = null;
        foreach ($overrides as $candidate) {
            if (!$candidate->appliesAt($timestamp, $tier)) {
                continue;
            }
            if ($winner === null || self::outranks($candidate, $winner)) {
                $winner = $candidate;
            }
        }
        return $winner;
    }

    private static function outranks(self $a, self $b): bool
    {
        if ($a->priority !== $b->priority) {
            return $a->priority > $b->priority;
        }
        if ($a->createdAt !== $b->createdAt) {
            return $a->createdAt > $b->createdAt;
        }
        return $a->id > $b->id;
    }
}
