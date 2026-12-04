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

use GlpiPlugin\Oncall\Config;

/**
 * Install plugin tables and default configuration.
 */
function plugin_oncall_install(): bool
{
    global $DB;

    try {
        if (isset($DB) && is_object($DB) && method_exists($DB, 'runFile')) {
            $sqlFile = __DIR__ . '/sql/install.sql';
            if (is_file($sqlFile)) {
                $DB->runFile($sqlFile);
            }
        }

        if (class_exists(\Config::class) && method_exists(\Config::class, 'setConfigurationValues')) {
            $existing = \Config::getConfigurationValues(Config::CONTEXT);
            $defaults = [];
            foreach (Config::DEFAULTS as $key => $value) {
                if (!array_key_exists($key, $existing)) {
                    $defaults[$key] = $value;
                }
            }
            if ($defaults !== []) {
                \Config::setConfigurationValues(Config::CONTEXT, $defaults);
            }
        }
    } catch (\Throwable $e) {
        if (function_exists('error_log')) {
            error_log('[glpi-oncall] install error: ' . $e->getMessage());
        }
        return false;
    }

    return true;
}

/**
 * Uninstall plugin tables and configuration.
 */
function plugin_oncall_uninstall(): bool
{
    global $DB;

    $tables = [
        'glpi_plugin_oncall_handovers',
        'glpi_plugin_oncall_escalations',
        'glpi_plugin_oncall_policies',
        'glpi_plugin_oncall_holidays',
        'glpi_plugin_oncall_overrides',
        'glpi_plugin_oncall_rotations',
        'glpi_plugin_oncall_schedules',
    ];

    try {
        if (isset($DB) && is_object($DB) && method_exists($DB, 'dropTable')) {
            foreach ($tables as $table) {
                if (method_exists($DB, 'tableExists') && $DB->tableExists($table)) {
                    $DB->dropTable($table);
                }
            }
        }

        if (class_exists(\Config::class) && method_exists(\Config::class, 'deleteConfigurationValues')) {
            \Config::deleteConfigurationValues(
                Config::CONTEXT,
                array_keys(Config::DEFAULTS)
            );
        }
    } catch (\Throwable $e) {
        if (function_exists('error_log')) {
            error_log('[glpi-oncall] uninstall error: ' . $e->getMessage());
        }
        return false;
    }

    return true;
}

/**
 * Fail-open hook on Ticket creation: evaluates P1 priority threshold.
 *
 * @param object $item GLPI CommonDBTM item
 */
function plugin_oncall_item_add(object $item): void
{
    try {
        if (!isset($item->fields) || !is_array($item->fields)) {
            return;
        }
        $priority = (int) ($item->fields['priority'] ?? 0);
        $threshold = (int) Config::get('p1_priority_threshold', 5);
        if ($priority < $threshold) {
            return;
        }
        // Triggering is handled by scheduled escalation engine or event bridge;
        // hook stays strictly non-blocking and fail-open.
    } catch (\Throwable $e) {
        if (function_exists('error_log')) {
            error_log('[glpi-oncall] item_add fail-open: ' . $e->getMessage());
        }
    }
}

/**
 * Fail-open hook on Ticket update: detects priority elevation or status change.
 *
 * @param object $item GLPI CommonDBTM item
 */
function plugin_oncall_item_update(object $item): void
{
    try {
        if (!isset($item->fields) || !is_array($item->fields)) {
            return;
        }
        // Non-blocking fail-open handler.
    } catch (\Throwable $e) {
        if (function_exists('error_log')) {
            error_log('[glpi-oncall] item_update fail-open: ' . $e->getMessage());
        }
    }
}
