<?php

declare(strict_types=1);

/**
 * GLPI 12 runtime compatibility regression test for glpi-oncall.
 *
 * Simulates GLPI 12.0.2 where Glpi\Plugin\Hooks::CSRF_COMPLIANT was removed.
 */

namespace Glpi\Plugin {
    if (!class_exists(Hooks::class)) {
        class Hooks
        {
            public const SECURED_CONFIGS = 'secured_configs';
        }
    }
}

namespace {
    if (!class_exists('Config', false)) {
        final class Config
        {
            /** @var array<string, array<string, mixed>> */
            public static array $store = [];

            /** @return array<string, mixed> */
            public static function getConfigurationValues(string $context): array
            {
                return self::$store[$context] ?? [];
            }

            /** @param array<string, mixed> $values */
            public static function setConfigurationValues(string $context, array $values): void
            {
                self::$store[$context] = array_merge(self::$store[$context] ?? [], $values);
            }
        }
    }

    if (!class_exists('GLPIKey', false)) {
        final class GLPIKey
        {
            public function decrypt(?string $value): ?string
            {
                if ($value === null || $value === '') {
                    return $value;
                }
                return str_starts_with($value, 'ENC:') ? substr($value, 4) : '';
            }
        }
    }

    require_once __DIR__ . '/bootstrap.php';
    require_once dirname(__DIR__) . '/setup.php';

    assert(!defined(\Glpi\Plugin\Hooks::class . '::CSRF_COMPLIANT'), 'Test must simulate GLPI 12 without CSRF_COMPLIANT');

    global $PLUGIN_HOOKS;
    $PLUGIN_HOOKS = [];

    plugin_init_oncall();

    if (($PLUGIN_HOOKS['secured_configs']['oncall'] ?? null) !== \GlpiPlugin\Oncall\Config::SECURED_KEYS) {
        fwrite(STDERR, "FAIL: secured_configs not registered on GLPI 12\n");
        exit(1);
    }
    if (!isset($PLUGIN_HOOKS['item_add']['oncall']['Ticket'], $PLUGIN_HOOKS['item_update']['oncall']['Ticket'])) {
        fwrite(STDERR, "FAIL: item hooks not registered on GLPI 12\n");
        exit(1);
    }

    $meta = plugin_version_oncall();
    if (($meta['requirements']['glpi']['min'] ?? '') !== '11.0.0' || version_compare((string) ($meta['requirements']['glpi']['max'] ?? '0'), '12.0.99', '<')) {
        fwrite(STDERR, "FAIL: invalid GLPI version requirements\n");
        exit(1);
    }

    // SECURED_CONFIGS values encrypted at rest by GLPIKey must be decrypted on Config::all(),
    // while plaintext values fall back gracefully.
    \GlpiPlugin\Oncall\Config::setMemoryOverride(null);
    \Config::setConfigurationValues(\GlpiPlugin\Oncall\Config::CONTEXT, [
        'n8n_webhook_secret' => 'ENC:oncall-hmac-secret',
        'chatbridge_token'   => 'ENC:oncall-chat-token',
        'hive_api_token'     => 'plaintext-hive-token',
        'default_timezone'   => 'Europe/Paris',
    ]);
    $cfg = \GlpiPlugin\Oncall\Config::all();
    if (($cfg['n8n_webhook_secret'] ?? '') !== 'oncall-hmac-secret') {
        fwrite(STDERR, "FAIL: n8n_webhook_secret was not decrypted via GLPIKey\n");
        exit(1);
    }
    if (($cfg['chatbridge_token'] ?? '') !== 'oncall-chat-token') {
        fwrite(STDERR, "FAIL: chatbridge_token was not decrypted via GLPIKey\n");
        exit(1);
    }
    if (($cfg['hive_api_token'] ?? '') !== 'plaintext-hive-token') {
        fwrite(STDERR, "FAIL: plaintext fallback failed for hive_api_token\n");
        exit(1);
    }
    if (($cfg['default_timezone'] ?? '') !== 'Europe/Paris') {
        fwrite(STDERR, "FAIL: non-secured config value altered\n");
        exit(1);
    }

    echo "OK: glpi12_compat_test (oncall)\n";
}
