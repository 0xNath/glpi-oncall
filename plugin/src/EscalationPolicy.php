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
 * Multi-step P1 escalation policy (e.g. L1 primary -> wait X min -> L2 secondary -> wait Y min -> Duty Manager).
 */
final class EscalationPolicy
{
    public const TARGET_PRIMARY = 'primary';
    public const TARGET_SECONDARY = 'secondary';
    public const TARGET_DUTY_MANAGER = 'duty_manager';
    public const TARGET_USER = 'user';

    public const CHANNEL_REALTIME = 'realtime';
    public const CHANNEL_CHATBRIDGE = 'chatbridge';
    public const CHANNEL_N8N = 'n8n';

    /**
     * @var list<array{
     *   level: int,
     *   name: string,
     *   target: string,
     *   wait_minutes: int,
     *   channels: list<string>,
     *   user_id: ?int
     * }>
     */
    private array $steps;

    /**
     * @param list<array{
     *   level?: int,
     *   name?: string,
     *   target: string,
     *   wait_minutes: int,
     *   channels?: list<string>,
     *   user_id?: ?int
     * }> $steps
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly int $groupId,
        array $steps,
        public readonly int $entityId = 0,
        public readonly int $maxRepeats = 0,
    ) {
        if ($groupId <= 0) {
            throw new InvalidArgumentException('EscalationPolicy groupId must be a positive integer');
        }
        if ($steps === []) {
            throw new InvalidArgumentException('EscalationPolicy must define at least one step');
        }
        if ($maxRepeats < 0) {
            throw new InvalidArgumentException('maxRepeats must be >= 0');
        }

        $validTargets = [
            self::TARGET_PRIMARY,
            self::TARGET_SECONDARY,
            self::TARGET_DUTY_MANAGER,
            self::TARGET_USER,
        ];
        $validChannels = [
            self::CHANNEL_REALTIME,
            self::CHANNEL_CHATBRIDGE,
            self::CHANNEL_N8N,
        ];

        $normalized = [];
        foreach (array_values($steps) as $idx => $step) {
            $target = $step['target'] ?? '';
            if (!in_array($target, $validTargets, true)) {
                throw new InvalidArgumentException("Invalid escalation target: {$target}");
            }
            $waitMinutes = (int) ($step['wait_minutes'] ?? 0);
            if ($waitMinutes < 0) {
                throw new InvalidArgumentException('wait_minutes must be >= 0');
            }
            $userId = isset($step['user_id']) ? (int) $step['user_id'] : null;
            if (in_array($target, [self::TARGET_DUTY_MANAGER, self::TARGET_USER], true) && ($userId === null || $userId <= 0)) {
                throw new InvalidArgumentException("Target '{$target}' requires a positive user_id");
            }
            $channels = $step['channels'] ?? [self::CHANNEL_REALTIME, self::CHANNEL_CHATBRIDGE, self::CHANNEL_N8N];
            foreach ($channels as $ch) {
                if (!in_array($ch, $validChannels, true)) {
                    throw new InvalidArgumentException("Invalid escalation channel: {$ch}");
                }
            }

            $normalized[] = [
                'level'        => (int) ($step['level'] ?? ($idx + 1)),
                'name'         => (string) ($step['name'] ?? ('L' . ($idx + 1) . ' ' . $target)),
                'target'       => $target,
                'wait_minutes' => $waitMinutes,
                'channels'     => array_values($channels),
                'user_id'      => $userId,
            ];
        }

        $this->steps = $normalized;
    }

    /**
     * Convenience factory for the standard 3-tier P1 escalation policy:
     * L1 primary (immediate) -> wait $l2WaitMinutes -> L2 secondary -> wait $managerWaitMinutes -> Duty Manager.
     */
    public static function defaultP1Policy(
        int $id,
        int $groupId,
        int $dutyManagerUserId,
        int $l2WaitMinutes = 10,
        int $managerWaitMinutes = 15,
        int $entityId = 0,
    ): self {
        return new self(
            id: $id,
            name: 'Default P1 Escalation',
            groupId: $groupId,
            entityId: $entityId,
            steps: [
                [
                    'level'        => 1,
                    'name'         => 'L1 Primary On-Call',
                    'target'       => self::TARGET_PRIMARY,
                    'wait_minutes' => 0,
                    'channels'     => [self::CHANNEL_REALTIME, self::CHANNEL_CHATBRIDGE, self::CHANNEL_N8N],
                ],
                [
                    'level'        => 2,
                    'name'         => 'L2 Secondary On-Call',
                    'target'       => self::TARGET_SECONDARY,
                    'wait_minutes' => $l2WaitMinutes,
                    'channels'     => [self::CHANNEL_REALTIME, self::CHANNEL_CHATBRIDGE, self::CHANNEL_N8N],
                ],
                [
                    'level'        => 3,
                    'name'         => 'L3 Duty Manager',
                    'target'       => self::TARGET_DUTY_MANAGER,
                    'wait_minutes' => $managerWaitMinutes,
                    'user_id'      => $dutyManagerUserId,
                    'channels'     => [self::CHANNEL_REALTIME, self::CHANNEL_CHATBRIDGE, self::CHANNEL_N8N],
                ],
            ],
        );
    }

    /**
     * @return list<array{
     *   level: int,
     *   name: string,
     *   target: string,
     *   wait_minutes: int,
     *   channels: list<string>,
     *   user_id: ?int
     * }>
     */
    public function getSteps(): array
    {
        return $this->steps;
    }

    /**
     * @return array{
     *   level: int,
     *   name: string,
     *   target: string,
     *   wait_minutes: int,
     *   channels: list<string>,
     *   user_id: ?int
     * }|null
     */
    public function getStep(int $index): ?array
    {
        return $this->steps[$index] ?? null;
    }

    public function stepCount(): int
    {
        return count($this->steps);
    }
}
