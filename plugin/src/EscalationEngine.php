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
 * Multi-step P1 escalation engine for GLPI tickets and glpi-warroom incidents.
 *
 * Dispatches fail-open via glpi-realtime, glpi-chatbridge, and signed n8n webhooks
 * (SMS/voice paging). Acknowledgment or resolution immediately halts further steps.
 */
final class EscalationEngine
{
    public const STATUS_ESCALATING = 'escalating';
    public const STATUS_ACKNOWLEDGED = 'acknowledged';
    public const STATUS_RESOLVED = 'resolved';
    public const STATUS_EXHAUSTED = 'exhausted';

    public const SOURCE_TICKET = 'ticket';
    public const SOURCE_WARROOM = 'warroom';

    /** @var array<string, array<string, mixed>> Active & historical escalations keyed by incidentKey */
    private array $escalations = [];

    /** @var callable|null fn(string $event, array<string, mixed> $payload): void */
    private $realtimeDispatcher;

    /** @var callable|null fn(string $channel, array<string, mixed> $payload): void */
    private $chatbridgeDispatcher;

    /** @var callable|null fn(string $url, string $body, array<string, string> $headers): void */
    private $n8nDispatcher;

    public function __construct(
        ?callable $realtimeDispatcher = null,
        ?callable $chatbridgeDispatcher = null,
        ?callable $n8nDispatcher = null,
    ) {
        $this->realtimeDispatcher = $realtimeDispatcher;
        $this->chatbridgeDispatcher = $chatbridgeDispatcher;
        $this->n8nDispatcher = $n8nDispatcher;
    }

    /**
     * Compute HMAC-SHA256 webhook signature header value (`sha256=<hex>`).
     */
    public static function signWebhookPayload(string $body, int $timestamp, string $secret): string
    {
        if ($secret === '') {
            throw new InvalidArgumentException('Webhook secret must not be empty');
        }
        $signedContent = $timestamp . '.' . $body;
        return 'sha256=' . hash_hmac('sha256', $signedContent, $secret);
    }

    /**
     * Constant-time verification of an incoming/outgoing webhook signature with replay window check.
     */
    public static function verifyWebhookSignature(
        string $body,
        int $timestamp,
        string $secret,
        string $signatureHeader,
        int $now,
        int $toleranceSeconds = 300,
    ): bool {
        if ($secret === '' || $signatureHeader === '' || $toleranceSeconds < 0) {
            return false;
        }
        if (abs($now - $timestamp) > $toleranceSeconds) {
            return false;
        }
        $expected = self::signWebhookPayload($body, $timestamp, $secret);
        return hash_equals($expected, $signatureHeader);
    }

    /**
     * Validate webhook URL against obvious SSRF/scheme issues.
     *
     * Requires HTTPS by default (HTTP permitted only when $allowInsecureLocal is explicitly true).
     */
    public static function validateWebhookUrl(string $url, bool $allowInsecureLocal = false): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '') {
            return false;
        }
        if ($scheme === 'https') {
            return true;
        }
        if ($allowInsecureLocal && $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return true;
        }
        return false;
    }

    /**
     * Trigger a new P1 escalation for a GLPI ticket or glpi-warroom incident.
     *
     * @param array<string, mixed> $incidentContext e.g. ['source' => 'ticket'|'warroom', 'item_id' => 42, 'title' => '...', 'priority' => 5]
     * @return array<string, mixed> Escalation state snapshot
     */
    public function trigger(
        string $incidentKey,
        array $incidentContext,
        EscalationPolicy $policy,
        Schedule $schedule,
        int $now,
    ): array {
        if ($incidentKey === '') {
            throw new InvalidArgumentException('incidentKey must not be empty');
        }

        // Idempotent: if already escalating or acknowledged, return current state.
        if (isset($this->escalations[$incidentKey])) {
            return $this->publicState($this->escalations[$incidentKey]);
        }

        $source = (string) ($incidentContext['source'] ?? self::SOURCE_TICKET);
        if (!in_array($source, [self::SOURCE_TICKET, self::SOURCE_WARROOM], true)) {
            throw new InvalidArgumentException("Invalid escalation source: {$source}");
        }

        $firstStep = $policy->getStep(0);
        $state = [
            'incident_key'     => $incidentKey,
            'source'           => $source,
            'item_id'          => (int) ($incidentContext['item_id'] ?? 0),
            'title'            => (string) ($incidentContext['title'] ?? ''),
            'priority'         => (int) ($incidentContext['priority'] ?? 5),
            'context'          => $incidentContext,
            'policy'           => $policy,
            'schedule'         => $schedule,
            'status'           => self::STATUS_ESCALATING,
            'current_step'     => -1,
            'repeat_count'     => 0,
            'triggered_at'     => $now,
            'last_step_at'     => null,
            'next_step_at'     => $now + (($firstStep['wait_minutes'] ?? 0) * 60),
            'acked_at'         => null,
            'acked_by_user_id' => null,
            'resolved_at'      => null,
            'resolved_by_user_id' => null,
            'history'          => [],
        ];

        $this->escalations[$incidentKey] = $state;

        // If step 0 has wait_minutes == 0, execute immediately.
        if (($firstStep['wait_minutes'] ?? 0) === 0) {
            $this->advanceStep($incidentKey, $now);
        }

        return $this->publicState($this->escalations[$incidentKey]);
    }

    /**
     * Advance all unacknowledged escalating incidents whose next_step_at <= $now.
     *
     * @return list<array<string, mixed>> Step executions performed during this tick
     */
    public function tick(int $now): array
    {
        $executed = [];
        foreach (array_keys($this->escalations) as $incidentKey) {
            $state = &$this->escalations[$incidentKey];
            if ($state['status'] !== self::STATUS_ESCALATING) {
                continue;
            }
            if ($state['next_step_at'] === null || $state['next_step_at'] > $now) {
                continue;
            }

            $entry = $this->advanceStep($incidentKey, $now);
            if ($entry !== null) {
                $executed[] = $entry;
            }
        }
        unset($state);

        return $executed;
    }

    /**
     * Acknowledge an escalation, immediately stopping any further escalation steps.
     */
    public function acknowledge(string $incidentKey, int $userId, int $now): bool
    {
        if (!isset($this->escalations[$incidentKey])) {
            return false;
        }

        $state = &$this->escalations[$incidentKey];
        if (in_array($state['status'], [self::STATUS_ACKNOWLEDGED, self::STATUS_RESOLVED], true)) {
            return false;
        }

        $state['status'] = self::STATUS_ACKNOWLEDGED;
        $state['acked_at'] = $now;
        $state['acked_by_user_id'] = $userId;
        $state['next_step_at'] = null;

        $ackPayload = [
            'event'            => 'oncall.escalation.acknowledged',
            'incident_key'     => $incidentKey,
            'source'           => $state['source'],
            'item_id'          => $state['item_id'],
            'title'            => $state['title'],
            'acked_by_user_id' => $userId,
            'acked_at'         => $now,
        ];

        $dispatchResults = $this->dispatchToChannels(
            [EscalationPolicy::CHANNEL_REALTIME, EscalationPolicy::CHANNEL_CHATBRIDGE],
            'oncall.escalation.acknowledged',
            $ackPayload,
            $now,
        );

        $state['history'][] = [
            'event'     => 'acknowledged',
            'timestamp' => $now,
            'user_id'   => $userId,
            'dispatches' => $dispatchResults,
        ];
        unset($state);

        return true;
    }

    /**
     * Resolve an escalation, closing its lifecycle.
     */
    public function resolve(string $incidentKey, int $userId, int $now): bool
    {
        if (!isset($this->escalations[$incidentKey])) {
            return false;
        }

        $state = &$this->escalations[$incidentKey];
        if ($state['status'] === self::STATUS_RESOLVED) {
            return false;
        }

        $state['status'] = self::STATUS_RESOLVED;
        $state['resolved_at'] = $now;
        $state['resolved_by_user_id'] = $userId;
        $state['next_step_at'] = null;
        $state['history'][] = [
            'event'     => 'resolved',
            'timestamp' => $now,
            'user_id'   => $userId,
        ];
        unset($state);

        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getState(string $incidentKey): ?array
    {
        if (!isset($this->escalations[$incidentKey])) {
            return null;
        }
        return $this->publicState($this->escalations[$incidentKey]);
    }

    /**
     * Return all escalations that are not yet resolved (useful for shift handover reports).
     *
     * @return list<array<string, mixed>>
     */
    public function getUnresolvedEscalations(int $now): array
    {
        $list = [];
        foreach ($this->escalations as $state) {
            if ($state['status'] === self::STATUS_RESOLVED) {
                continue;
            }
            $pub = $this->publicState($state);
            $pub['age_seconds'] = max(0, $now - (int) $state['triggered_at']);
            $list[] = $pub;
        }
        return $list;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function advanceStep(string $incidentKey, int $now): ?array
    {
        $state = &$this->escalations[$incidentKey];
        /** @var EscalationPolicy $policy */
        $policy = $state['policy'];
        /** @var Schedule $schedule */
        $schedule = $state['schedule'];

        $nextIndex = (int) $state['current_step'] + 1;
        if ($nextIndex >= $policy->stepCount()) {
            if ($state['repeat_count'] < $policy->maxRepeats) {
                $state['repeat_count'] += 1;
                $nextIndex = 0;
            } else {
                $state['status'] = self::STATUS_EXHAUSTED;
                $state['next_step_at'] = null;
                unset($state);
                return null;
            }
        }

        $step = $policy->getStep($nextIndex);
        if ($step === null) {
            $state['status'] = self::STATUS_EXHAUSTED;
            $state['next_step_at'] = null;
            unset($state);
            return null;
        }

        $oncall = $schedule->resolveAt($now);
        $targetUserId = match ($step['target']) {
            EscalationPolicy::TARGET_PRIMARY => $oncall['primary']['user_id'],
            EscalationPolicy::TARGET_SECONDARY => $oncall['secondary']['user_id'],
            EscalationPolicy::TARGET_DUTY_MANAGER, EscalationPolicy::TARGET_USER => $step['user_id'],
            default => null,
        };

        $eventName = $nextIndex === 0 && $state['repeat_count'] === 0
            ? 'oncall.escalation.triggered'
            : 'oncall.escalation.step';

        $payload = [
            'event'          => $eventName,
            'incident_key'   => $incidentKey,
            'source'         => $state['source'],
            'item_id'        => $state['item_id'],
            'title'          => $state['title'],
            'priority'       => $state['priority'],
            'group_id'       => $schedule->groupId,
            'entity_id'      => $schedule->entityId,
            'policy_id'      => $policy->id,
            'step_index'     => $nextIndex,
            'step_level'     => $step['level'],
            'step_name'      => $step['name'],
            'target_role'    => $step['target'],
            'target_user_id' => $targetUserId,
            'repeat_count'   => $state['repeat_count'],
            'timestamp'      => $now,
        ];

        $dispatchResults = $this->dispatchToChannels($step['channels'], $eventName, $payload, $now);

        $state['current_step'] = $nextIndex;
        $state['last_step_at'] = $now;

        // Schedule the following step if one exists (or if repeats remain).
        $followingStep = $policy->getStep($nextIndex + 1);
        if ($followingStep !== null) {
            $state['next_step_at'] = $now + ($followingStep['wait_minutes'] * 60);
        } elseif ($state['repeat_count'] < $policy->maxRepeats) {
            $firstStep = $policy->getStep(0);
            $wait = max(1, (int) ($firstStep['wait_minutes'] ?? 5));
            $state['next_step_at'] = $now + ($wait * 60);
        } else {
            $state['next_step_at'] = null;
        }

        $entry = [
            'event'          => $eventName,
            'incident_key'   => $incidentKey,
            'step_index'     => $nextIndex,
            'step_level'     => $step['level'],
            'step_name'      => $step['name'],
            'target_role'    => $step['target'],
            'target_user_id' => $targetUserId,
            'timestamp'      => $now,
            'dispatches'     => $dispatchResults,
        ];

        $state['history'][] = $entry;
        unset($state);

        return $entry;
    }

    /**
     * Dispatch fail-open to each configured channel. Failures are captured, never thrown.
     *
     * @param list<string> $channels
     * @param array<string, mixed> $payload
     * @return array<string, array{status: string, error?: string}>
     */
    private function dispatchToChannels(array $channels, string $eventName, array $payload, int $now): array
    {
        $results = [];
        foreach ($channels as $channel) {
            try {
                if ($channel === EscalationPolicy::CHANNEL_REALTIME) {
                    if (!(bool) Config::get('realtime_enabled', true)) {
                        $results[$channel] = ['status' => 'skipped'];
                        continue;
                    }
                    $this->dispatchRealtime($eventName, $payload);
                    $results[$channel] = ['status' => 'sent'];
                } elseif ($channel === EscalationPolicy::CHANNEL_CHATBRIDGE) {
                    if (!(bool) Config::get('chatbridge_enabled', true)) {
                        $results[$channel] = ['status' => 'skipped'];
                        continue;
                    }
                    $this->dispatchChatbridge($payload);
                    $results[$channel] = ['status' => 'sent'];
                } elseif ($channel === EscalationPolicy::CHANNEL_N8N) {
                    $sent = $this->dispatchN8n($eventName, $payload, $now);
                    $results[$channel] = ['status' => $sent ? 'sent' : 'skipped'];
                }
            } catch (\Throwable $e) {
                if (function_exists('error_log')) {
                    error_log("[glpi-oncall] fail-open dispatch error ({$channel}): " . $e->getMessage());
                }
                $results[$channel] = [
                    'status' => 'error',
                    'error'  => $e->getMessage(),
                ];
            }
        }
        return $results;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function dispatchRealtime(string $eventName, array $payload): void
    {
        if ($this->realtimeDispatcher !== null) {
            ($this->realtimeDispatcher)($eventName, $payload);
            return;
        }

        // Optional runtime integration with glpi-realtime if installed.
        if (class_exists('GlpiPlugin\\Realtime\\EventBus') && method_exists('GlpiPlugin\\Realtime\\EventBus', 'publish')) {
            \GlpiPlugin\Realtime\EventBus::publish($eventName, $payload);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function dispatchChatbridge(array $payload): void
    {
        $channel = (string) Config::get('chatbridge_channel', 'incidents-p1');
        if ($this->chatbridgeDispatcher !== null) {
            ($this->chatbridgeDispatcher)($channel, $payload);
            return;
        }

        // Optional runtime integration with glpi-chatbridge if installed.
        if (class_exists('GlpiPlugin\\Chatbridge\\Notifier') && method_exists('GlpiPlugin\\Chatbridge\\Notifier', 'send')) {
            \GlpiPlugin\Chatbridge\Notifier::send($channel, $payload);
        }
    }

    /**
     * Build signed JSON payload and dispatch to n8n webhook (SMS/voice paging).
     *
     * @param array<string, mixed> $payload
     */
    private function dispatchN8n(string $eventName, array $payload, int $now): bool
    {
        $url = (string) Config::get('n8n_webhook_url', '');
        $secret = (string) Config::get('n8n_webhook_secret', '');

        if ($url === '' || $secret === '') {
            return false;
        }

        if (!self::validateWebhookUrl($url)) {
            throw new InvalidArgumentException('Invalid or insecure n8n webhook URL (HTTPS required)');
        }

        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $signature = self::signWebhookPayload($body, $now, $secret);

        $headers = [
            'Content-Type'       => 'application/json',
            'X-Oncall-Event'     => $eventName,
            'X-Oncall-Timestamp' => (string) $now,
            'X-Oncall-Signature' => $signature,
        ];

        if ($this->n8nDispatcher !== null) {
            ($this->n8nDispatcher)($url, $body, $headers);
            return true;
        }

        if (!function_exists('curl_init')) {
            throw new \RuntimeException('cURL extension is not available for n8n webhook delivery');
        }

        $timeout = max(1, (int) Config::get('n8n_timeout_seconds', 5));
        $headerLines = [];
        foreach ($headers as $k => $v) {
            $headerLines[] = "{$k}: {$v}";
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new \RuntimeException('Failed to initialize cURL for n8n webhook');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headerLines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false || $httpCode < 200 || $httpCode >= 300) {
            throw new \RuntimeException(
                $curlError !== '' ? "n8n webhook cURL error: {$curlError}" : "n8n webhook HTTP {$httpCode}"
            );
        }

        return true;
    }

    /**
     * Strip internal object references before exposing state snapshots.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function publicState(array $state): array
    {
        return [
            'incident_key'        => $state['incident_key'],
            'source'              => $state['source'],
            'item_id'             => $state['item_id'],
            'title'               => $state['title'],
            'priority'            => $state['priority'],
            'status'              => $state['status'],
            'current_step'        => $state['current_step'],
            'repeat_count'        => $state['repeat_count'],
            'triggered_at'        => $state['triggered_at'],
            'last_step_at'        => $state['last_step_at'],
            'next_step_at'        => $state['next_step_at'],
            'acked_at'            => $state['acked_at'],
            'acked_by_user_id'    => $state['acked_by_user_id'],
            'resolved_at'         => $state['resolved_at'],
            'resolved_by_user_id' => $state['resolved_by_user_id'],
            'history'             => $state['history'],
        ];
    }
}
