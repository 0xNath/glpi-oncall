<?php

/**
 * -------------------------------------------------------------------------
 * glpi-oncall - On-call rotations, P1 escalations & shift handover for GLPI
 * -------------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of glpi-oncall.
 *
 * glpi-oncall is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * glpi-oncall is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with glpi-oncall. If not, see <http://www.gnu.org/licenses/>.
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

use Glpi\Plugin\Hooks;
use GlpiPlugin\Oncall\Config;

define('PLUGIN_ONCALL_VERSION', '0.2.0');
define('PLUGIN_ONCALL_MIN_GLPI', '11.0.0');
define('PLUGIN_ONCALL_MAX_GLPI', '12.99.99');

/**
 * Initialize plugin hooks.
 *
 * Fail-open: any exception during bootstrap is caught and logged so GLPI
 * remains operational even if the on-call plugin encounters a runtime issue.
 */
function plugin_init_oncall(): void
{
    global $PLUGIN_HOOKS;

    if (!class_exists(Hooks::class) || defined(Hooks::class . '::CSRF_COMPLIANT')) {
        $PLUGIN_HOOKS['csrf_compliant']['oncall'] = true;
    }

    try {
        $securedHook = class_exists(Hooks::class) ? Hooks::SECURED_CONFIGS : 'secured_configs';
        $PLUGIN_HOOKS[$securedHook]['oncall'] = Config::SECURED_KEYS;

        $PLUGIN_HOOKS['item_add']['oncall'] = [
            'Ticket' => 'plugin_oncall_item_add',
        ];
        $PLUGIN_HOOKS['item_update']['oncall'] = [
            'Ticket' => 'plugin_oncall_item_update',
        ];

        if (class_exists(\Plugin::class) && \Plugin::isPluginActive('oncall') && is_file(__DIR__ . '/front/config.form.php')) {
            $PLUGIN_HOOKS['config_page']['oncall'] = 'front/config.form.php';
        }
    } catch (\Throwable $e) {
        if (function_exists('error_log')) {
            error_log('[glpi-oncall] fail-open init error: ' . $e->getMessage());
        }
    }
}

/**
 * Plugin metadata for GLPI 11 & 12.
 *
 * @return array<string, mixed>
 */
function plugin_version_oncall(): array
{
    return [
        'name'         => 'On-Call Rotations & P1 Escalation',
        'version'      => PLUGIN_ONCALL_VERSION,
        'author'       => '0xNath',
        'license'      => 'GPL-3.0-or-later',
        'homepage'     => 'https://github.com/0xNath/glpi-oncall',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_ONCALL_MIN_GLPI,
                'max' => PLUGIN_ONCALL_MAX_GLPI,
            ],
            'php' => [
                'min' => '8.2.0',
            ],
        ],
    ];
}

/**
 * Check prerequisites before installation.
 */
function plugin_oncall_check_prerequisites(): bool
{
    if (version_compare(PHP_VERSION, '8.2.0', '<')) {
        return false;
    }

    if (defined('GLPI_VERSION')) {
        if (
            version_compare(GLPI_VERSION, PLUGIN_ONCALL_MIN_GLPI, '<')
            || version_compare(GLPI_VERSION, PLUGIN_ONCALL_MAX_GLPI, '>')
        ) {
            return false;
        }
    }

    return true;
}

/**
 * Check plugin configuration state.
 */
function plugin_oncall_check_config(bool $verbose = false): bool
{
    return true;
}
