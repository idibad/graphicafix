<?php
/**
 * core/push_schema.php
 * Automated Schema Migration for Graphicafix Web Push Notifications (Team/Admin PWA)
 */

if (!function_exists('ensure_push_schema')) {
    function ensure_push_schema($conn): bool {
        if (!$conn || !($conn instanceof mysqli)) {
            return false;
        }
        static $initialized = false;
        if ($initialized) {
            return true;
        }

        // Fast path: already verified this session — zero DDL queries!
        if (!empty($_SESSION['gfx_push_schema_v2'])) {
            $initialized = true;
            return true;
        }

        // Second fast path: check if final table exists before running CREATE TABLE DDLs
        try {
            $chk = @$conn->query("SHOW TABLES LIKE 'push_vapid_keys'");
            $chkFun = @$conn->query("SHOW TABLES LIKE 'push_fun_log'");
            if ($chk && $chk->num_rows > 0 && $chkFun && $chkFun->num_rows > 0) {
                $initialized = true;
                if (session_status() === PHP_SESSION_ACTIVE) {
                    $_SESSION['gfx_push_schema_v2'] = 1;
                }
                return true;
            }
        } catch (Throwable $e) {
            // Fall through to full creation
        }

        $sqlSubs = "CREATE TABLE IF NOT EXISTS `push_subscriptions` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL,
            `endpoint` TEXT NOT NULL,
            `endpoint_hash` CHAR(64) NOT NULL,
            `p256dh` VARCHAR(255) NOT NULL,
            `auth_token` VARCHAR(255) NOT NULL,
            `content_encoding` VARCHAR(32) NOT NULL DEFAULT 'aes128gcm',
            `device_label` VARCHAR(120) DEFAULT NULL,
            `user_agent` VARCHAR(255) DEFAULT NULL,
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            `fail_count` TINYINT NOT NULL DEFAULT 0,
            `last_used_at` DATETIME DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_push_endpoint_hash` (`endpoint_hash`),
            INDEX `idx_push_user_active` (`user_id`, `is_active`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

        $sqlPrefs = "CREATE TABLE IF NOT EXISTS `push_preferences` (
            `user_id` INT NOT NULL PRIMARY KEY,
            `enabled` TINYINT(1) NOT NULL DEFAULT 1,
            `chat_messages` TINYINT(1) NOT NULL DEFAULT 1,
            `task_assignments` TINYINT(1) NOT NULL DEFAULT 1,
            `task_updates` TINYINT(1) NOT NULL DEFAULT 1,
            `announcements` TINYINT(1) NOT NULL DEFAULT 1,
            `dpr_reminders` TINYINT(1) NOT NULL DEFAULT 1,
            `attendance_hr` TINYINT(1) NOT NULL DEFAULT 1,
            `admin_alerts` TINYINT(1) NOT NULL DEFAULT 1,
            `fun_nudges` TINYINT(1) NOT NULL DEFAULT 1,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

        $sqlVapid = "CREATE TABLE IF NOT EXISTS `push_vapid_keys` (
            `id` TINYINT NOT NULL PRIMARY KEY,
            `public_key` VARCHAR(255) NOT NULL,
            `private_key` VARCHAR(255) NOT NULL,
            `subject` VARCHAR(255) NOT NULL DEFAULT 'mailto:info@graphicafix.com',
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

        // Log of fun/random nudges (drives daily caps & no-repeat rotation)
        $sqlFunLog = "CREATE TABLE IF NOT EXISTS `push_fun_log` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL,
            `message_key` VARCHAR(40) NOT NULL,
            `sent_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_fun_user_sent` (`user_id`, `sent_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

        try {
            $ok1 = (bool)$conn->query($sqlSubs);
            $ok2 = (bool)$conn->query($sqlPrefs);
            $ok3 = (bool)$conn->query($sqlVapid);
            $ok4 = (bool)$conn->query($sqlFunLog);

            // Upgrade existing push_preferences tables with the fun_nudges toggle (default ON)
            $colChk = @$conn->query("SHOW COLUMNS FROM `push_preferences` LIKE 'fun_nudges'");
            if ($colChk && $colChk->num_rows === 0) {
                $ok2 = $ok2 && (bool)$conn->query("ALTER TABLE `push_preferences` ADD COLUMN `fun_nudges` TINYINT(1) NOT NULL DEFAULT 1 AFTER `admin_alerts`");
            }

            $initialized = ($ok1 && $ok2 && $ok3 && $ok4);
            if ($initialized && session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION['gfx_push_schema_v2'] = 1;
            }
            return $initialized;
        } catch (Throwable $e) {
            error_log('[PushSchema] Migration error: ' . $e->getMessage());
            return false;
        }
    }
}
