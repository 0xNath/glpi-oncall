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
 * Automated shift handover report generator with optional glpi-hive (ai:jobs) enrichment
 * and mandatory secret redaction before any AI payload leaves GLPI.
 */
final class HandoverReport
{
    public const REDACTED = '[REDACTED]';

    /** @var array<string, mixed> */
    private array $data;

    /**
     * @param array<string, mixed> $data
     */
    private function __construct(array $data)
    {
        $this->data = $data;
    }

    /**
     * Generate a structured shift handover report for a schedule and shift window [shiftStart, shiftEnd).
     *
     * @param list<array<string, mixed>> $activeP1Tickets
     * @param list<array<string, mixed>> $unresolvedEscalations
     * @param list<array<string, mixed>> $openWarroomIncidents
     * @param array<int, string> $userNames Optional map of user_id => display name
     * @param callable|null $hiveDispatcher Optional callable fn(string $queueKey, array<string, mixed> $job): ?string
     */
    public static function generate(
        Schedule $schedule,
        int $shiftStart,
        int $shiftEnd,
        array $activeP1Tickets = [],
        array $unresolvedEscalations = [],
        array $openWarroomIncidents = [],
        array $userNames = [],
        ?callable $hiveDispatcher = null,
    ): self {
        if ($shiftEnd <= $shiftStart) {
            throw new InvalidArgumentException('shiftEnd must be strictly greater than shiftStart');
        }

        $outgoing = $schedule->resolveAt($shiftStart);
        $incoming = $schedule->resolveAt($shiftEnd);

        $data = [
            'schedule_id'            => $schedule->id,
            'schedule_name'          => $schedule->name,
            'group_id'               => $schedule->groupId,
            'entity_id'              => $schedule->entityId,
            'timezone'               => $schedule->timezone,
            'shift_start'            => $shiftStart,
            'shift_end'              => $shiftEnd,
            'outgoing_primary'       => self::formatResponder($outgoing['primary'], $userNames),
            'outgoing_secondary'     => self::formatResponder($outgoing['secondary'], $userNames),
            'incoming_primary'       => self::formatResponder($incoming['primary'], $userNames),
            'incoming_secondary'     => self::formatResponder($incoming['secondary'], $userNames),
            'active_p1_tickets'      => array_values($activeP1Tickets),
            'unresolved_escalations' => array_values($unresolvedEscalations),
            'open_warroom_incidents' => array_values($openWarroomIncidents),
            'metrics'                => [
                'active_p1_count'              => count($activeP1Tickets),
                'unresolved_escalations_count' => count($unresolvedEscalations),
                'open_warroom_count'           => count($openWarroomIncidents),
            ],
            'ai_summary'             => null,
            'hive_enriched'          => false,
            'hive_error'             => null,
        ];

        if ((bool) Config::get('hive_enabled', false)) {
            $shouldRedact = (bool) Config::get('hive_redact_secrets', true);
            $queueKey = (string) Config::get('hive_queue_key', 'ai:jobs');

            $aiContext = [
                'schedule_name'          => $data['schedule_name'],
                'shift_start'            => $shiftStart,
                'shift_end'              => $shiftEnd,
                'active_p1_tickets'      => $data['active_p1_tickets'],
                'unresolved_escalations' => $data['unresolved_escalations'],
                'open_warroom_incidents' => $data['open_warroom_incidents'],
            ];

            $sanitizedContext = $shouldRedact ? self::redactArray($aiContext) : $aiContext;

            $job = [
                'job_type'   => 'oncall.handover.summary',
                'queue'      => $queueKey,
                'created_at' => $shiftEnd,
                'redacted'   => $shouldRedact,
                'context'    => $sanitizedContext,
            ];

            try {
                $summary = null;
                if ($hiveDispatcher !== null) {
                    $summary = $hiveDispatcher($queueKey, $job);
                } elseif (class_exists('GlpiPlugin\\Hive\\JobQueue') && method_exists('GlpiPlugin\\Hive\\JobQueue', 'enqueue')) {
                    $summary = \GlpiPlugin\Hive\JobQueue::enqueue($queueKey, $job);
                }

                if (is_string($summary) && trim($summary) !== '') {
                    $data['ai_summary'] = $shouldRedact ? self::redactSecrets($summary) : $summary;
                    $data['hive_enriched'] = true;
                }
            } catch (\Throwable $e) {
                // Fail-open: handover report is always produced even if glpi-hive fails.
                $data['hive_error'] = $e->getMessage();
                if (function_exists('error_log')) {
                    error_log('[glpi-oncall] fail-open glpi-hive handover enrichment error: ' . $e->getMessage());
                }
            }
        }

        return new self($data);
    }

    /**
     * Redact sensitive tokens, credentials, private keys, and secrets from free text.
     */
    public static function redactSecrets(string $text): string
    {
        $patterns = [
            // PEM private keys
            '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----[\s\S]*?-----END [A-Z0-9 ]*PRIVATE KEY-----/' => self::REDACTED,
            // Authorization headers (Bearer / Basic / Token)
            '/(?i)(Authorization\s*:\s*(?:Bearer|Basic|Token)\s+)[^\s"\']+/' => '$1' . self::REDACTED,
            // Standalone Bearer tokens
            '/(?i)\b(Bearer\s+)[A-Za-z0-9\-._~+\/]+=*/' => '$1' . self::REDACTED,
            // URLs with embedded credentials (scheme://user:pass@host)
            '/\b([a-z][a-z0-9+.\-]*:\/\/[^\/\s:@]+:)[^@\s\/]+(@)/i' => '$1' . self::REDACTED . '$2',
            // Known token prefixes (GitHub, OpenAI/Stripe-style sk-, AWS AKIA, Slack xox*)
            '/\b(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{16,}\b/' => self::REDACTED,
            '/\bgithub_pat_[A-Za-z0-9_]{20,}\b/' => self::REDACTED,
            '/\bsk-[A-Za-z0-9_\-]{16,}\b/' => self::REDACTED,
            '/\bAKIA[0-9A-Z]{16}\b/' => self::REDACTED,
            '/\bxox[baprs]-[A-Za-z0-9\-]{10,}\b/' => self::REDACTED,
            // JWTs (header.payload.signature)
            '/\beyJ[A-Za-z0-9_\-]{10,}\.eyJ[A-Za-z0-9_\-]{10,}\.[A-Za-z0-9_\-]{10,}\b/' => self::REDACTED,
            // Key-value secret assignments (password=..., api_key: ..., webhook_secret="...")
            '/(?i)\b((?:password|passwd|pwd|secret|api[_-]?key|access[_-]?token|auth[_-]?token|webhook[_-]?secret|client[_-]?secret|private[_-]?key)\s*[:=]\s*)(?:"[^"]*"|\'[^\']*\'|[^\s,;]+)/' => '$1' . self::REDACTED,
        ];

        $result = $text;
        foreach ($patterns as $regex => $replacement) {
            $replaced = preg_replace($regex, $replacement, $result);
            if ($replaced !== null) {
                $result = $replaced;
            }
        }

        return $result;
    }

    /**
     * Recursively redact all string values (and sensitive keys) in an array before AI dispatch.
     *
     * @param array<mixed> $input
     * @return array<mixed>
     */
    public static function redactArray(array $input): array
    {
        $sensitiveKeyPattern = '/(?i)(password|passwd|secret|token|api_?key|authorization|private_?key|credential)/';
        $output = [];

        foreach ($input as $key => $value) {
            if (is_string($key) && preg_match($sensitiveKeyPattern, $key) === 1) {
                $output[$key] = self::REDACTED;
                continue;
            }
            if (is_array($value)) {
                $output[$key] = self::redactArray($value);
            } elseif (is_string($value)) {
                $output[$key] = self::redactSecrets($value);
            } else {
                $output[$key] = $value;
            }
        }

        return $output;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->data;
    }

    public function toJson(): string
    {
        return json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Render the shift handover report as structured Markdown.
     */
    public function toMarkdown(): string
    {
        $tz = new DateTimeZone((string) $this->data['timezone']);
        $startStr = (new DateTimeImmutable('@' . $this->data['shift_start']))->setTimezone($tz)->format('Y-m-d H:i T');
        $endStr = (new DateTimeImmutable('@' . $this->data['shift_end']))->setTimezone($tz)->format('Y-m-d H:i T');

        $lines = [
            "# Shift Handover Report — {$this->data['schedule_name']}",
            '',
            "- **Window:** {$startStr} -> {$endStr}",
            "- **Outgoing Primary:** {$this->data['outgoing_primary']['label']} ({$this->data['outgoing_primary']['source']})",
            "- **Incoming Primary:** {$this->data['incoming_primary']['label']} ({$this->data['incoming_primary']['source']})",
            "- **Outgoing Secondary:** {$this->data['outgoing_secondary']['label']} ({$this->data['outgoing_secondary']['source']})",
            "- **Incoming Secondary:** {$this->data['incoming_secondary']['label']} ({$this->data['incoming_secondary']['source']})",
            '',
            '## Summary Metrics',
            '',
            "- Active P1 Tickets: **{$this->data['metrics']['active_p1_count']}**",
            "- Unresolved Escalations: **{$this->data['metrics']['unresolved_escalations_count']}**",
            "- Open War Room Incidents: **{$this->data['metrics']['open_warroom_count']}**",
            '',
            '## Active P1 Tickets',
            '',
        ];

        if ($this->data['active_p1_tickets'] === []) {
            $lines[] = '_None._';
        } else {
            foreach ($this->data['active_p1_tickets'] as $ticket) {
                $id = $ticket['id'] ?? '?';
                $title = (string) ($ticket['title'] ?? 'Untitled');
                $status = (string) ($ticket['status'] ?? 'open');
                $lines[] = "- **#{$id}** [{$status}] {$title}";
            }
        }

        $lines[] = '';
        $lines[] = '## Unresolved Escalations';
        $lines[] = '';

        if ($this->data['unresolved_escalations'] === []) {
            $lines[] = '_None._';
        } else {
            foreach ($this->data['unresolved_escalations'] as $esc) {
                $key = (string) ($esc['incident_key'] ?? '?');
                $status = (string) ($esc['status'] ?? 'escalating');
                $step = (int) ($esc['current_step'] ?? 0) + 1;
                $title = (string) ($esc['title'] ?? '');
                $lines[] = "- **{$key}** (step L{$step}, {$status}) {$title}";
            }
        }

        $lines[] = '';
        $lines[] = '## Open War Room Incidents';
        $lines[] = '';

        if ($this->data['open_warroom_incidents'] === []) {
            $lines[] = '_None._';
        } else {
            foreach ($this->data['open_warroom_incidents'] as $wr) {
                $id = (string) ($wr['id'] ?? '?');
                $severity = (string) ($wr['severity'] ?? 'P1');
                $title = (string) ($wr['title'] ?? 'Untitled');
                $commander = (string) ($wr['commander'] ?? 'unassigned');
                $lines[] = "- **WR-{$id}** [{$severity}] {$title} (Commander: {$commander})";
            }
        }

        if ($this->data['hive_enriched'] && is_string($this->data['ai_summary'])) {
            $lines[] = '';
            $lines[] = '## AI Handover Brief (glpi-hive)';
            $lines[] = '';
            $lines[] = $this->data['ai_summary'];
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array{user_id: ?int, source: string, override_id: ?int, reason: ?string} $tierInfo
     * @param array<int, string> $userNames
     * @return array{user_id: ?int, label: string, source: string}
     */
    private static function formatResponder(array $tierInfo, array $userNames): array
    {
        $uid = $tierInfo['user_id'];
        if ($uid === null) {
            return [
                'user_id' => null,
                'label'   => 'Unassigned',
                'source'  => $tierInfo['source'],
            ];
        }

        return [
            'user_id' => $uid,
            'label'   => $userNames[$uid] ?? "User #{$uid}",
            'source'  => $tierInfo['source'],
        ];
    }
}
