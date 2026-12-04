-- glpi-oncall database schema (GLPI 11 & 12)
-- GPL-3.0-or-later

CREATE TABLE IF NOT EXISTS `glpi_plugin_oncall_schedules` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `entities_id` INT UNSIGNED NOT NULL DEFAULT 0,
    `groups_id` INT UNSIGNED NOT NULL DEFAULT 0,
    `name` VARCHAR(255) NOT NULL DEFAULT '',
    `timezone` VARCHAR(64) NOT NULL DEFAULT 'UTC',
    `is_active` TINYINT NOT NULL DEFAULT 1,
    `date_creation` TIMESTAMP NULL DEFAULT NULL,
    `date_mod` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `entities_id` (`entities_id`),
    KEY `groups_id` (`groups_id`),
    KEY `is_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

CREATE TABLE IF NOT EXISTS `glpi_plugin_oncall_rotations` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `schedules_id` INT UNSIGNED NOT NULL,
    `tier` VARCHAR(16) NOT NULL DEFAULT 'primary',
    `cadence` VARCHAR(16) NOT NULL DEFAULT 'weekly',
    `interval_length` INT UNSIGNED NOT NULL DEFAULT 1,
    `handoff_day_of_week` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `handoff_hour` TINYINT UNSIGNED NOT NULL DEFAULT 9,
    `handoff_minute` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `timezone` VARCHAR(64) NOT NULL DEFAULT 'UTC',
    `start_timestamp` BIGINT NOT NULL,
    `members_json` TEXT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `schedules_id` (`schedules_id`),
    KEY `tier` (`tier`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

CREATE TABLE IF NOT EXISTS `glpi_plugin_oncall_overrides` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `schedules_id` INT UNSIGNED NOT NULL,
    `tier` VARCHAR(16) NOT NULL DEFAULT 'primary',
    `users_id` INT UNSIGNED NOT NULL,
    `replaced_users_id` INT UNSIGNED NULL DEFAULT NULL,
    `start_timestamp` BIGINT NOT NULL,
    `end_timestamp` BIGINT NOT NULL,
    `reason` VARCHAR(32) NOT NULL DEFAULT 'swap',
    `priority` INT NOT NULL DEFAULT 10,
    `created_at` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `schedules_id` (`schedules_id`),
    KEY `window` (`start_timestamp`, `end_timestamp`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

CREATE TABLE IF NOT EXISTS `glpi_plugin_oncall_holidays` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `schedules_id` INT UNSIGNED NOT NULL,
    `holiday_date` DATE NOT NULL,
    `name` VARCHAR(255) NOT NULL DEFAULT '',
    `primary_users_id` INT UNSIGNED NULL DEFAULT NULL,
    `secondary_users_id` INT UNSIGNED NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `schedule_date` (`schedules_id`, `holiday_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

CREATE TABLE IF NOT EXISTS `glpi_plugin_oncall_policies` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `entities_id` INT UNSIGNED NOT NULL DEFAULT 0,
    `groups_id` INT UNSIGNED NOT NULL DEFAULT 0,
    `name` VARCHAR(255) NOT NULL DEFAULT '',
    `steps_json` TEXT NOT NULL,
    `max_repeats` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `is_active` TINYINT NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    KEY `groups_id` (`groups_id`),
    KEY `entities_id` (`entities_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

CREATE TABLE IF NOT EXISTS `glpi_plugin_oncall_escalations` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `incident_key` VARCHAR(128) NOT NULL,
    `source` VARCHAR(32) NOT NULL DEFAULT 'ticket',
    `item_id` INT UNSIGNED NOT NULL DEFAULT 0,
    `policies_id` INT UNSIGNED NOT NULL,
    `schedules_id` INT UNSIGNED NOT NULL,
    `status` VARCHAR(24) NOT NULL DEFAULT 'escalating',
    `current_step` INT NOT NULL DEFAULT 0,
    `triggered_at` BIGINT NOT NULL,
    `last_step_at` BIGINT NULL DEFAULT NULL,
    `next_step_at` BIGINT NULL DEFAULT NULL,
    `acked_at` BIGINT NULL DEFAULT NULL,
    `acked_users_id` INT UNSIGNED NULL DEFAULT NULL,
    `resolved_at` BIGINT NULL DEFAULT NULL,
    `history_json` MEDIUMTEXT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `incident_key` (`incident_key`),
    KEY `status_next` (`status`, `next_step_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

CREATE TABLE IF NOT EXISTS `glpi_plugin_oncall_handovers` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `schedules_id` INT UNSIGNED NOT NULL,
    `shift_start` BIGINT NOT NULL,
    `shift_end` BIGINT NOT NULL,
    `outgoing_users_id` INT UNSIGNED NULL DEFAULT NULL,
    `incoming_users_id` INT UNSIGNED NULL DEFAULT NULL,
    `payload_json` MEDIUMTEXT NOT NULL,
    `markdown_body` MEDIUMTEXT NOT NULL,
    `hive_enriched` TINYINT NOT NULL DEFAULT 0,
    `created_at` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `schedules_id` (`schedules_id`),
    KEY `shift_window` (`shift_start`, `shift_end`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
