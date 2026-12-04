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

/**
 * Plugin configuration accessor with secured config keys for GLPI 11 & 12.
 */
final class Config
{
    public const CONTEXT = 'plugin:oncall';

    /**
     * Configuration keys encrypted at rest via GLPI Hooks::SECURED_CONFIGS.
     *
     * @var list<string>
     */
    public const SECURED_KEYS = [
        'n8n_webhook_secret',
        'chatbridge_token',
        'hive_api_token',
    ];

    /**
     * Default plugin configuration values.
     *
     * @var array<string, mixed>
     */
    public const DEFAULTS = [
        'default_timezone'        => 'UTC',
        'p1_priority_threshold'   => 5,
        'handover_lookback_hours' => 24,
        'realtime_enabled'        => 1,
        'chatbridge_enabled'      => 1,
        'chatbridge_channel'      => 'incidents-p1',
        'chatbridge_token'        => '',
        'warroom_enabled'         => 1,
        'n8n_webhook_url'         => '',
        'n8n_webhook_secret'      => '',
        'n8n_timeout_seconds'     => 5,
        'hive_enabled'            => 0,
        'hive_queue_key'          => 'ai:jobs',
        'hive_api_token'          => '',
        'hive_redact_secrets'     => 1,
    ];

    /** @var array<string, mixed>|null */
    private static ?array $memoryOverride = null;

    /**
     * Override configuration in memory (primarily for deterministic unit tests).
     *
     * @param array<string, mixed>|null $values
     */
    public static function setMemoryOverride(?array $values): void
    {
        self::$memoryOverride = $values;
    }

    /**
     * Return all configuration values merged with defaults.
     *
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        $stored = [];
        if (self::$memoryOverride !== null) {
            $stored = self::$memoryOverride;
        } elseif (class_exists(\Config::class) && method_exists(\Config::class, 'getConfigurationValues')) {
            try {
                $raw = \Config::getConfigurationValues(self::CONTEXT);
                if (is_array($raw)) {
                    $stored = $raw;
                    if (class_exists(\GLPIKey::class)) {
                        $glpiKey = new \GLPIKey();
                        if (method_exists($glpiKey, 'decrypt')) {
                            foreach (self::SECURED_KEYS as $securedKey) {
                                if (!isset($stored[$securedKey]) || !is_string($stored[$securedKey]) || $stored[$securedKey] === '') {
                                    continue;
                                }
                                try {
                                    $decrypted = @$glpiKey->decrypt($stored[$securedKey]);
                                    if (is_string($decrypted) && $decrypted !== '') {
                                        $stored[$securedKey] = $decrypted;
                                    }
                                } catch (\Throwable) {
                                    // Preserve stored value if not encrypted with GLPIKey (e.g. legacy/test value).
                                }
                            }
                        }
                    }
                }
            } catch (\Throwable) {
                $stored = [];
            }
        }

        return array_merge(self::DEFAULTS, $stored);
    }

    /**
     * Read a single configuration value.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $all = self::all();
        if (array_key_exists($key, $all)) {
            return $all[$key];
        }
        return $default;
    }

    /**
     * Check whether a given config key is declared as secured.
     */
    public static function isSecuredKey(string $key): bool
    {
        return in_array($key, self::SECURED_KEYS, true);
    }
}
