<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Oncall\Config;
use GlpiPlugin\Oncall\EscalationEngine;
use GlpiPlugin\Oncall\EscalationPolicy;
use GlpiPlugin\Oncall\Rotation;
use GlpiPlugin\Oncall\Schedule;

$runner = new TestRunner();

$runner->test('HMAC-SHA256 webhook signature signs and verifies within replay window', static function (): void {
    $body = '{"event":"oncall.escalation.triggered","incident_key":"ticket:42"}';
    $secret = 'whsec_test_9f86d081884c7d659a2feaa0c55ad015';
    $ts = 1767600000;

    $sig = EscalationEngine::signWebhookPayload($body, $ts, $secret);
    assertTrue(str_starts_with($sig, 'sha256='), 'Signature must carry sha256= prefix');
    assertSame(7 + 64, strlen($sig), 'SHA-256 hex digest must be 64 chars');

    // Valid within 300s window
    assertTrue(EscalationEngine::verifyWebhookSignature($body, $ts, $secret, $sig, $ts + 120, 300));
    // Tampered body fails
    assertFalse(EscalationEngine::verifyWebhookSignature($body . ' ', $ts, $secret, $sig, $ts + 10, 300));
    // Wrong secret fails
    assertFalse(EscalationEngine::verifyWebhookSignature($body, $ts, 'wrong-secret', $sig, $ts + 10, 300));
    // Replay outside tolerance fails
    assertFalse(EscalationEngine::verifyWebhookSignature($body, $ts, $secret, $sig, $ts + 301, 300));
    // Future timestamp outside tolerance fails
    assertFalse(EscalationEngine::verifyWebhookSignature($body, $ts + 400, $secret, $sig, $ts, 300));
});

$runner->test('webhook URL validation enforces HTTPS by default', static function (): void {
    assertTrue(EscalationEngine::validateWebhookUrl('https://n8n.internal.example/webhook/p1'));
    assertFalse(EscalationEngine::validateWebhookUrl('http://n8n.internal.example/webhook/p1'));
    assertFalse(EscalationEngine::validateWebhookUrl('http://127.0.0.1:5678/webhook/p1'));
    assertTrue(EscalationEngine::validateWebhookUrl('http://127.0.0.1:5678/webhook/p1', allowInsecureLocal: true));
    assertFalse(EscalationEngine::validateWebhookUrl('file:///etc/passwd'));
    assertFalse(EscalationEngine::validateWebhookUrl('not-a-url'));
});

$runner->test('EscalationEngine emits verifiable signed n8n paging payload', static function (): void {
    $secret = 'whsec_prod_paging_secret';
    Config::setMemoryOverride([
        'realtime_enabled'   => 0,
        'chatbridge_enabled' => 0,
        'n8n_webhook_url'    => 'https://n8n.example.org/webhook/sms-page',
        'n8n_webhook_secret' => $secret,
    ]);

    $now = 1767607200;
    $schedule = new Schedule(1, 'SRE', groupId: 10, entityId: 0, timezone: 'UTC');
    $schedule->addRotation(new Rotation(1, 1, Rotation::TIER_PRIMARY, Rotation::CADENCE_WEEKLY, 1, 1, 9, 0, 'UTC', $now - 3600, [77]));
    $policy = EscalationPolicy::defaultP1Policy(1, 10, dutyManagerUserId: 99);

    $captured = null;
    $engine = new EscalationEngine(
        n8nDispatcher: static function (string $url, string $body, array $headers) use (&$captured): void {
            $captured = ['url' => $url, 'body' => $body, 'headers' => $headers];
        },
    );

    $engine->trigger('ticket:777', ['source' => 'ticket', 'item_id' => 777, 'title' => 'Payment API 503', 'priority' => 5], $policy, $schedule, $now);

    assertTrue($captured !== null, 'n8n dispatcher must be invoked');
    assertSame('https://n8n.example.org/webhook/sms-page', $captured['url']);
    assertSame('oncall.escalation.triggered', $captured['headers']['X-Oncall-Event']);
    assertSame((string) $now, $captured['headers']['X-Oncall-Timestamp']);

    $verified = EscalationEngine::verifyWebhookSignature(
        $captured['body'],
        (int) $captured['headers']['X-Oncall-Timestamp'],
        $secret,
        $captured['headers']['X-Oncall-Signature'],
        $now + 5,
    );
    assertTrue($verified, 'n8n webhook signature must verify against raw JSON body');

    $decoded = json_decode($captured['body'], true, 512, JSON_THROW_ON_ERROR);
    assertSame(77, $decoded['target_user_id']);
    assertSame('ticket:777', $decoded['incident_key']);

    Config::setMemoryOverride(null);
});

$runner->finish('webhook_signing_test');
