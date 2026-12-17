CREATE DATABASE IF NOT EXISTS `healthalpha_apimon` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `healthalpha_apimon`;

CREATE TABLE IF NOT EXISTS `users` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(120) NOT NULL,
    `email` VARCHAR(190) NOT NULL UNIQUE,
    `password_hash` VARCHAR(255) NOT NULL,
    `role` ENUM('super_admin', 'developer', 'qa_engineer', 'devops_sre', 'viewer') NOT NULL DEFAULT 'developer',
    `two_factor_secret` VARCHAR(255) NULL,
    `two_factor_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `status` ENUM('active', 'inactive', 'locked') NOT NULL DEFAULT 'active',
    `last_login_at` DATETIME NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_users_role_status` (`role`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `password_resets` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `token_hash` CHAR(64) NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `used_at` DATETIME NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_password_resets_token` (`token_hash`),
    CONSTRAINT `fk_password_resets_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `workspaces` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(140) NOT NULL,
    `slug` VARCHAR(140) NOT NULL UNIQUE,
    `owner_id` BIGINT UNSIGNED NOT NULL,
    `description` TEXT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_workspaces_owner` FOREIGN KEY (`owner_id`) REFERENCES `users`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `workspace_members` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `workspace_id` BIGINT UNSIGNED NOT NULL,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `role` ENUM('super_admin', 'developer', 'qa_engineer', 'devops_sre', 'viewer') NOT NULL DEFAULT 'developer',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_workspace_user` (`workspace_id`, `user_id`),
    CONSTRAINT `fk_wm_workspace` FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_wm_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `environments` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `workspace_id` BIGINT UNSIGNED NOT NULL,
    `name` VARCHAR(80) NOT NULL,
    `variables_json_encrypted` LONGTEXT NOT NULL,
    `is_default` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_env_workspace_name` (`workspace_id`, `name`),
    CONSTRAINT `fk_env_workspace` FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `collections` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `workspace_id` BIGINT UNSIGNED NOT NULL,
    `name` VARCHAR(140) NOT NULL,
    `description` TEXT NULL,
    `created_by` BIGINT UNSIGNED NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_col_workspace` FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_col_user` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `api_endpoints` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `workspace_id` BIGINT UNSIGNED NOT NULL,
    `collection_id` BIGINT UNSIGNED NULL,
    `name` VARCHAR(180) NOT NULL,
    `method` ENUM('GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS') NOT NULL DEFAULT 'GET',
    `url` TEXT NOT NULL,
    `query_params_json` LONGTEXT NULL,
    `headers_json` LONGTEXT NULL,
    `auth_json` LONGTEXT NULL,
    `body_type` ENUM('none', 'json', 'form-urlencoded', 'multipart', 'raw', 'graphql') NOT NULL DEFAULT 'none',
    `body_payload` LONGTEXT NULL,
    `assertions_json` LONGTEXT NULL,
    `timeout_ms` INT UNSIGNED NOT NULL DEFAULT 10000,
    `created_by` BIGINT UNSIGNED NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_endpoint_ws_col` (`workspace_id`, `collection_id`),
    CONSTRAINT `fk_ep_workspace` FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ep_collection` FOREIGN KEY (`collection_id`) REFERENCES `collections`(`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_ep_user` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `alert_channels` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `workspace_id` BIGINT UNSIGNED NOT NULL,
    `name` VARCHAR(120) NOT NULL,
    `channel_type` ENUM('smtp', 'slack', 'telegram', 'teams', 'discord', 'webhook') NOT NULL,
    `config_encrypted` LONGTEXT NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_ac_workspace` (`workspace_id`, `is_active`),
    CONSTRAINT `fk_ac_workspace` FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `monitors` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `workspace_id` BIGINT UNSIGNED NOT NULL,
    `endpoint_id` BIGINT UNSIGNED NOT NULL,
    `environment_id` BIGINT UNSIGNED NULL,
    `name` VARCHAR(180) NOT NULL,
    `interval_sec` INT UNSIGNED NOT NULL DEFAULT 60,
    `retry_count` TINYINT UNSIGNED NOT NULL DEFAULT 2,
    `retry_backoff_sec` TINYINT UNSIGNED NOT NULL DEFAULT 5,
    `failure_threshold` TINYINT UNSIGNED NOT NULL DEFAULT 2,
    `assertions_json` LONGTEXT NULL,
    `alert_channels_json` TEXT NULL,
    `current_status` ENUM('up', 'down', 'degraded', 'paused', 'pending') NOT NULL DEFAULT 'pending',
    `consecutive_failures` INT UNSIGNED NOT NULL DEFAULT 0,
    `ssl_expiry_days` INT NULL,
    `ssl_subject` VARCHAR(255) NULL,
    `ssl_issuer` VARCHAR(255) NULL,
    `last_run_at` DATETIME NULL,
    `next_run_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_monitors_due` (`is_active`, `next_run_at`),
    INDEX `idx_monitors_ws_status` (`workspace_id`, `current_status`),
    CONSTRAINT `fk_mon_workspace` FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_mon_endpoint` FOREIGN KEY (`endpoint_id`) REFERENCES `api_endpoints`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_mon_env` FOREIGN KEY (`environment_id`) REFERENCES `environments`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `execution_logs` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `monitor_id` BIGINT UNSIGNED NOT NULL,
    `status_code` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `dns_ms` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `connect_ms` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `tls_ms` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `ttfb_ms` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `download_ms` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `total_ms` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `is_success` TINYINT(1) NOT NULL DEFAULT 0,
    `failure_reason` TEXT NULL,
    `assertion_results_json` LONGTEXT NULL,
    `ssl_expiry_days` INT NULL,
    `response_snippet` MEDIUMTEXT NULL,
    `checked_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_exec_monitor_checked` (`monitor_id`, `checked_at`),
    INDEX `idx_exec_checked` (`checked_at`),
    CONSTRAINT `fk_exec_monitor` FOREIGN KEY (`monitor_id`) REFERENCES `monitors`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `daily_metrics` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `monitor_id` BIGINT UNSIGNED NOT NULL,
    `metric_date` DATE NOT NULL,
    `total_checks` INT UNSIGNED NOT NULL DEFAULT 0,
    `success_checks` INT UNSIGNED NOT NULL DEFAULT 0,
    `uptime_pct` DECIMAL(6,3) NOT NULL DEFAULT 100.000,
    `avg_ms` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `p50_ms` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `p95_ms` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `p99_ms` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    UNIQUE KEY `uk_daily_mon_date` (`monitor_id`, `metric_date`),
    CONSTRAINT `fk_daily_monitor` FOREIGN KEY (`monitor_id`) REFERENCES `monitors`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `incidents` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `incident_code` VARCHAR(32) NOT NULL UNIQUE,
    `workspace_id` BIGINT UNSIGNED NOT NULL,
    `monitor_id` BIGINT UNSIGNED NOT NULL,
    `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `detected_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `acknowledged_at` DATETIME NULL,
    `acknowledged_by` BIGINT UNSIGNED NULL,
    `resolved_at` DATETIME NULL,
    `root_cause_note` TEXT NULL,
    `failure_summary` TEXT NULL,
    `status` ENUM('open', 'acknowledged', 'resolved') NOT NULL DEFAULT 'open',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_incidents_ws_status` (`workspace_id`, `status`),
    INDEX `idx_incidents_mon_status` (`monitor_id`, `status`),
    CONSTRAINT `fk_inc_workspace` FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_inc_monitor` FOREIGN KEY (`monitor_id`) REFERENCES `monitors`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_inc_ack_user` FOREIGN KEY (`acknowledged_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `alert_logs` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `incident_id` BIGINT UNSIGNED NOT NULL,
    `channel_type` VARCHAR(40) NOT NULL,
    `recipient` VARCHAR(255) NOT NULL,
    `payload_sent` MEDIUMTEXT NOT NULL,
    `delivery_status` ENUM('sent', 'failed', 'skipped') NOT NULL DEFAULT 'sent',
    `response_message` TEXT NULL,
    `sent_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_alert_incident` (`incident_id`, `sent_at`),
    CONSTRAINT `fk_alert_incident` FOREIGN KEY (`incident_id`) REFERENCES `incidents`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `test_flows` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `workspace_id` BIGINT UNSIGNED NOT NULL,
    `environment_id` BIGINT UNSIGNED NULL,
    `name` VARCHAR(160) NOT NULL,
    `description` TEXT NULL,
    `created_by` BIGINT UNSIGNED NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_flow_workspace` FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_flow_env` FOREIGN KEY (`environment_id`) REFERENCES `environments`(`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_flow_user` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `test_flow_steps` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `flow_id` BIGINT UNSIGNED NOT NULL,
    `step_order` INT UNSIGNED NOT NULL DEFAULT 1,
    `endpoint_id` BIGINT UNSIGNED NOT NULL,
    `extract_rules_json` TEXT NULL,
    `assertions_json` TEXT NULL,
    `delay_ms` INT UNSIGNED NOT NULL DEFAULT 0,
    INDEX `idx_flow_steps_order` (`flow_id`, `step_order`),
    CONSTRAINT `fk_fs_flow` FOREIGN KEY (`flow_id`) REFERENCES `test_flows`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_fs_endpoint` FOREIGN KEY (`endpoint_id`) REFERENCES `api_endpoints`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `test_flow_runs` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `flow_id` BIGINT UNSIGNED NOT NULL,
    `run_by` BIGINT UNSIGNED NULL,
    `status` ENUM('passed', 'failed') NOT NULL,
    `total_steps` INT UNSIGNED NOT NULL DEFAULT 0,
    `passed_steps` INT UNSIGNED NOT NULL DEFAULT 0,
    `total_ms` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `results_json` LONGTEXT NOT NULL,
    `executed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_fr_flow` FOREIGN KEY (`flow_id`) REFERENCES `test_flows`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_fr_user` FOREIGN KEY (`run_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `maintenance_windows` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `workspace_id` BIGINT UNSIGNED NOT NULL,
    `monitor_id` BIGINT UNSIGNED NULL,
    `title` VARCHAR(160) NOT NULL,
    `starts_at` DATETIME NOT NULL,
    `ends_at` DATETIME NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_by` BIGINT UNSIGNED NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_mw_window` (`workspace_id`, `is_active`, `starts_at`, `ends_at`),
    CONSTRAINT `fk_mw_workspace` FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_mw_monitor` FOREIGN KEY (`monitor_id`) REFERENCES `monitors`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `status_pages` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `workspace_id` BIGINT UNSIGNED NOT NULL,
    `slug` VARCHAR(120) NOT NULL UNIQUE,
    `title` VARCHAR(160) NOT NULL,
    `description` TEXT NULL,
    `is_public` TINYINT(1) NOT NULL DEFAULT 1,
    `monitor_ids_json` TEXT NOT NULL,
    `brand_color` VARCHAR(20) NOT NULL DEFAULT '#0ea5e9',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_sp_workspace` FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `system_settings` (
    `setting_key` VARCHAR(100) PRIMARY KEY,
    `setting_value` LONGTEXT NULL,
    `is_encrypted` TINYINT(1) NOT NULL DEFAULT 0,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` BIGINT UNSIGNED NULL,
    `workspace_id` BIGINT UNSIGNED NULL,
    `action` VARCHAR(100) NOT NULL,
    `entity_type` VARCHAR(80) NOT NULL,
    `entity_id` VARCHAR(80) NULL,
    `details_json` TEXT NULL,
    `ip_address` VARCHAR(45) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_audit_created` (`created_at`),
    INDEX `idx_audit_user` (`user_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_conversations` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `workspace_id` BIGINT UNSIGNED NOT NULL,
    `title` VARCHAR(180) NOT NULL DEFAULT 'New AI Session',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_ai_conv_user_ws` (`user_id`, `workspace_id`, `updated_at`),
    CONSTRAINT `fk_ai_conv_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ai_conv_workspace` FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_messages` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `conversation_id` BIGINT UNSIGNED NOT NULL,
    `role` ENUM('user', 'assistant', 'system', 'tool') NOT NULL,
    `message` LONGTEXT NOT NULL,
    `metadata_json` LONGTEXT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_ai_msg_conv` (`conversation_id`, `id`),
    CONSTRAINT `fk_ai_msg_conv` FOREIGN KEY (`conversation_id`) REFERENCES `ai_conversations`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_action_logs` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `workspace_id` BIGINT UNSIGNED NOT NULL,
    `conversation_id` BIGINT UNSIGNED NULL,
    `action_type` VARCHAR(80) NOT NULL,
    `action_status` ENUM('pending_confirmation', 'executed', 'cancelled', 'failed', 'blocked') NOT NULL DEFAULT 'executed',
    `related_endpoint_id` BIGINT UNSIGNED NULL,
    `execution_log_id` BIGINT UNSIGNED NULL,
    `payload_json` LONGTEXT NULL,
    `result_summary` TEXT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_ai_act_user_ws` (`user_id`, `workspace_id`, `created_at`),
    INDEX `idx_ai_act_status` (`action_status`, `created_at`),
    CONSTRAINT `fk_ai_act_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ai_act_workspace` FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ai_act_conv` FOREIGN KEY (`conversation_id`) REFERENCES `ai_conversations`(`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_ai_act_endpoint` FOREIGN KEY (`related_endpoint_id`) REFERENCES `api_endpoints`(`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_ai_act_exec` FOREIGN KEY (`execution_log_id`) REFERENCES `execution_logs`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
