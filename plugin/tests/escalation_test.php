<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/setup.php';

use GlpiPlugin\Oncall\Config;
use GlpiPlugin\Oncall\EscalationEngine;
use GlpiPlugin\Oncall\EscalationPolicy;
use GlpiPlugin\Oncall\Rotation;
use GlpiPlugin\Oncall\Schedule;

$runner = new TestRunner();

$runner->test('setup.php registers Hooks::SECURED_CONFIGS and is fail-open', static function (): void {
    global $PLUGIN_HOOKS;
    $PLUGIN_HOOKS = [];
    plugin_init_oncall();

    assertTrue($PLUGIN_HOOKS['csrf_compliant']['oncall'] === true);
    assertSame(Config::SECURED_KEYS, $PLUGIN_HOOKS['secured_configs']['oncall']);
    assertTrue(Config::isSecuredKey('n8n_webhook_secret'));
    assertTrue(Config::isSecuredKey('chatbridge_token'));
    assertTrue(Config::isSecuredKey('hive_api_token'));

    $meta = plugin_version_oncall();
    assertSame('GPL-3.0-or-later', $meta['license']);
    assertSame('11.0.0', $meta['requirements']['glpi']['min']);
    assertSame('12.99.99', $meta['requirements']['glpi']['max']);
});

$runner->test('multi-step P1 escalation progresses L1 -> L2 -> Duty Manager', static function (): void {
    Config::setMemoryOverride([
        'realtime_enabled'   => 1,
        'chatbridge_enabled' => 1,
        'n8n_webhook_url'    => 'https://n8n.example.com/webhook/oncall',
        'n8n_webhook_secret' => 'super-secret-key',
    ]);

    $t0 = strtotime('2026-01-05 10:00:00 UTC');
    $schedule = new Schedule(1, 'Core SRE', groupId: 42, entityId: 0, timezone: 'UTC');
    $schedule
        ->addRotation(new Rotation(1, 1, Rotation::TIER_PRIMARY, Rotation::CADENCE_WEEKLY, 1, 1, 9, 0, 'UTC', $t0 - 3600, [101, 102]))
        ->addRotation(new Rotation(2, 1, Rotation::TIER_SECONDARY, Rotation::CADENCE_WEEKLY, 1, 1, 9, 0, 'UTC', $t0 - 3600, [201, 202]));

    $policy = EscalationPolicy::defaultP1Policy(
        id: 1,
        groupId: 42,
        dutyManagerUserId: 900,
        l2WaitMinutes: 10,
        managerWaitMinutes: 15,
    );

    $realtimeEvents = [];
    $chatMessages = [];
    $n8nCalls = [];

    $engine = new EscalationEngine(
        realtimeDispatcher: static function (string $event, array $payload) use (&$realtimeEvents): void {
            $realtimeEvents[] = [$event, $payload];
        },
        chatbridgeDispatcher: static function (string $channel, array $payload) use (&$chatMessages): void {
            $chatMessages[] = [$channel, $payload];
        },
        n8nDispatcher: static function (string $url, string $body, array $headers) use (&$n8nCalls): void {
            $n8nCalls[] = ['url' => $url, 'body' => $body, 'headers' => $headers];
        },
    );

    // Trigger at t0 -> L1 primary (user 101) fires immediately
    $state = $engine->trigger('ticket:1001', ['source' => 'ticket', 'item_id' => 1001, 'title' => 'Core DB down', 'priority' => 5], $policy, $schedule, $t0);
    assertSame(EscalationEngine::STATUS_ESCALATING, $state['status']);
    assertSame(0, $state['current_step']);
    assertSame(101, $state['history'][0]['target_user_id']);
    assertSame(1, count($realtimeEvents));
    assertSame(1, count($chatMessages));
    assertSame(1, count($n8nCalls));

    // At t0 + 9 min -> not yet time for L2
    assertSame([], $engine->tick($t0 + 9 * 60));

    // At t0 + 10 min -> L2 secondary (user 201) fires
    $step2 = $engine->tick($t0 + 10 * 60);
    assertSame(1, count($step2));
    assertSame(201, $step2[0]['target_user_id']);
    assertSame('secondary', $step2[0]['target_role']);

    // At t0 + 25 min (15 min after L2) -> L3 Duty Manager (user 900) fires
    $step3 = $engine->tick($t0 + 25 * 60);
    assertSame(1, count($step3));
    assertSame(900, $step3[0]['target_user_id']);
    assertSame('duty_manager', $step3[0]['target_role']);

    // No further steps scheduled
    $finalState = $engine->getState('ticket:1001');
    assertSame(null, $finalState['next_step_at']);
    assertSame(3, count($n8nCalls));

    Config::setMemoryOverride(null);
});

$runner->test('acknowledgment immediately stops further escalation (warroom incident)', static function (): void {
    Config::setMemoryOverride([
        'realtime_enabled'   => 1,
        'chatbridge_enabled' => 1,
        'n8n_webhook_url'    => '',
        'n8n_webhook_secret' => '',
    ]);

    $t0 = strtotime('2026-01-05 10:00:00 UTC');
    $schedule = new Schedule(1, 'Core SRE', groupId: 42, entityId: 0, timezone: 'UTC');
    $schedule
        ->addRotation(new Rotation(1, 1, Rotation::TIER_PRIMARY, Rotation::CADENCE_WEEKLY, 1, 1, 9, 0, 'UTC', $t0 - 3600, [101]))
        ->addRotation(new Rotation(2, 1, Rotation::TIER_SECONDARY, Rotation::CADENCE_WEEKLY, 1, 1, 9, 0, 'UTC', $t0 - 3600, [201]));

    $policy = EscalationPolicy::defaultP1Policy(1, 42, dutyManagerUserId: 900, l2WaitMinutes: 5, managerWaitMinutes: 10);

    $events = [];
    $engine = new EscalationEngine(
        realtimeDispatcher: static function (string $event, array $payload) use (&$events): void {
            $events[] = $event;
        },
    );

    $engine->trigger('warroom:55', ['source' => 'warroom', 'item_id' => 55, 'title' => 'Auth outage', 'priority' => 6], $policy, $schedule, $t0);
    assertSame(['oncall.escalation.triggered'], $events);

    // Acknowledge at t0 + 2 min
    assertTrue($engine->acknowledge('warroom:55', 101, $t0 + 120));
    assertFalse($engine->acknowledge('warroom:55', 101, $t0 + 125)); // idempotent
    assertSame(['oncall.escalation.triggered', 'oncall.escalation.acknowledged'], $events);

    // Even 1 hour later, tick() must NOT escalate to L2 or Duty Manager
    assertSame([], $engine->tick($t0 + 3600));
    $state = $engine->getState('warroom:55');
    assertSame(EscalationEngine::STATUS_ACKNOWLEDGED, $state['status']);
    assertSame(101, $state['acked_by_user_id']);
    assertSame(null, $state['next_step_at']);

    // Resolve closes it out of unresolved list
    assertSame(1, count($engine->getUnresolvedEscalations($t0 + 3600)));
    assertTrue($engine->resolve('warroom:55', 101, $t0 + 4000));
    assertSame(0, count($engine->getUnresolvedEscalations($t0 + 4000)));

    Config::setMemoryOverride(null);
});

$runner->test('dispatchers are strictly fail-open when one or more channels throw', static function (): void {
    Config::setMemoryOverride([
        'realtime_enabled'   => 1,
        'chatbridge_enabled' => 1,
        'n8n_webhook_url'    => 'https://n8n.example.com/webhook/oncall',
        'n8n_webhook_secret' => 'secret-123',
    ]);

    $t0 = strtotime('2026-01-05 10:00:00 UTC');
    $schedule = new Schedule(1, 'Core SRE', groupId: 42, entityId: 0, timezone: 'UTC');
    $schedule->addRotation(new Rotation(1, 1, Rotation::TIER_PRIMARY, Rotation::CADENCE_WEEKLY, 1, 1, 9, 0, 'UTC', $t0 - 3600, [101]));
    $policy = EscalationPolicy::defaultP1Policy(1, 42, dutyManagerUserId: 900);

    $n8nDelivered = false;
    $engine = new EscalationEngine(
        realtimeDispatcher: static function (): void {
            throw new RuntimeException('Valkey connection refused');
        },
        chatbridgeDispatcher: static function (): void {
            throw new RuntimeException('ChatBridge timeout');
        },
        n8nDispatcher: static function () use (&$n8nDelivered): void {
            $n8nDelivered = true;
        },
    );

    $state = $engine->trigger('ticket:2002', ['source' => 'ticket', 'item_id' => 2002, 'title' => 'Storage full'], $policy, $schedule, $t0);
    assertTrue($n8nDelivered, 'n8n must still deliver even when realtime and chatbridge throw');
    assertSame('error', $state['history'][0]['dispatches']['realtime']['status']);
    assertSame('error', $state['history'][0]['dispatches']['chatbridge']['status']);
    assertSame('sent', $state['history'][0]['dispatches']['n8n']['status']);

    Config::setMemoryOverride(null);
});

$runner->finish('escalation_test');
