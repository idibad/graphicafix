<?php
/**
 * core/mail_schema.php
 * Auto-migrating database schema for Graphicafix Internal Hostinger Mailbox.
 * Creates/updates:
 *  - mail_accounts
 *  - mail_account_access
 *  - mail_folders
 *  - mail_messages
 *  - mail_attachments
 *  - mail_drafts
 *  - mail_user_signatures
 */

if (!function_exists('ensure_mail_schema')) {
    function ensure_mail_schema($conn) {
        if (!$conn || !($conn instanceof mysqli)) {
            return false;
        }

        static $ensured = false;
        if ($ensured) {
            return true;
        }
        $ensured = true;

        try {
            // 1. mail_accounts — Configured Hostinger/Titan IMAP+SMTP mailboxes
            $conn->query("CREATE TABLE IF NOT EXISTS `mail_accounts` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `owner_user_id` INT NULL,
                `account_type` ENUM('personal', 'shared') NOT NULL DEFAULT 'personal',
                `provider_preset` ENUM('hostinger', 'titan', 'custom') NOT NULL DEFAULT 'hostinger',
                `display_name` VARCHAR(150) NOT NULL,
                `email_address` VARCHAR(190) NOT NULL,
                `imap_host` VARCHAR(190) NOT NULL DEFAULT 'imap.hostinger.com',
                `imap_port` INT NOT NULL DEFAULT 993,
                `imap_encryption` ENUM('ssl', 'tls', 'none') NOT NULL DEFAULT 'ssl',
                `smtp_host` VARCHAR(190) NOT NULL DEFAULT 'smtp.hostinger.com',
                `smtp_port` INT NOT NULL DEFAULT 465,
                `smtp_encryption` ENUM('ssl', 'tls', 'none') NOT NULL DEFAULT 'ssl',
                `username` VARCHAR(190) NOT NULL,
                `password_enc` TEXT NOT NULL,
                `signature_html` MEDIUMTEXT NULL,
                `is_system_sender` TINYINT(1) NOT NULL DEFAULT 0,
                `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                `last_sync_at` DATETIME NULL,
                `last_sync_error` TEXT NULL,
                `sync_locked_until` DATETIME NULL,
                `created_by` INT NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY `uniq_mail_email` (`email_address`),
                KEY `idx_mail_owner` (`owner_user_id`),
                KEY `idx_mail_active` (`is_active`),
                KEY `idx_mail_sys` (`is_system_sender`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // 2. mail_account_access — Per-user mailbox permissions (personal & shared)
            $conn->query("CREATE TABLE IF NOT EXISTS `mail_account_access` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `account_id` INT NOT NULL,
                `user_id` INT NOT NULL,
                `can_read` TINYINT(1) NOT NULL DEFAULT 1,
                `can_send` TINYINT(1) NOT NULL DEFAULT 1,
                `can_delete` TINYINT(1) NOT NULL DEFAULT 1,
                `is_default` TINYINT(1) NOT NULL DEFAULT 0,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uniq_acc_user` (`account_id`, `user_id`),
                KEY `idx_access_user` (`user_id`),
                KEY `idx_access_acc` (`account_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // 3. mail_folders — IMAP folders & sync cursors
            $conn->query("CREATE TABLE IF NOT EXISTS `mail_folders` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `account_id` INT NOT NULL,
                `remote_name` VARCHAR(255) NOT NULL,
                `display_name` VARCHAR(120) NOT NULL,
                `special_use` ENUM('inbox', 'sent', 'drafts', 'trash', 'junk', 'archive', 'custom') NOT NULL DEFAULT 'custom',
                `uid_validity` BIGINT UNSIGNED DEFAULT 0,
                `last_synced_uid` BIGINT UNSIGNED DEFAULT 0,
                `total_count` INT NOT NULL DEFAULT 0,
                `unread_count` INT NOT NULL DEFAULT 0,
                `last_sync_at` DATETIME NULL,
                UNIQUE KEY `uniq_acc_folder` (`account_id`, `remote_name`(191)),
                KEY `idx_folder_acc` (`account_id`),
                KEY `idx_folder_use` (`account_id`, `special_use`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // 4. mail_messages — Cached headers, bodies, flags, and threads
            $conn->query("CREATE TABLE IF NOT EXISTS `mail_messages` (
                `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                `account_id` INT NOT NULL,
                `folder_id` INT NOT NULL,
                `imap_uid` BIGINT UNSIGNED NOT NULL,
                `message_id_header` VARCHAR(255) NULL,
                `in_reply_to` VARCHAR(255) NULL,
                `references_header` TEXT NULL,
                `thread_key` VARCHAR(64) NOT NULL,
                `from_name` VARCHAR(190) NOT NULL DEFAULT '',
                `from_email` VARCHAR(190) NOT NULL DEFAULT '',
                `to_json` MEDIUMTEXT NULL,
                `cc_json` MEDIUMTEXT NULL,
                `bcc_json` MEDIUMTEXT NULL,
                `reply_to` VARCHAR(255) NULL,
                `subject` VARCHAR(500) NOT NULL DEFAULT '(No Subject)',
                `snippet` VARCHAR(300) NOT NULL DEFAULT '',
                `body_text` LONGTEXT NULL,
                `body_html` LONGTEXT NULL,
                `body_fetched` TINYINT(1) NOT NULL DEFAULT 0,
                `has_attachments` TINYINT(1) NOT NULL DEFAULT 0,
                `size_bytes` INT UNSIGNED NOT NULL DEFAULT 0,
                `is_seen` TINYINT(1) NOT NULL DEFAULT 0,
                `is_starred` TINYINT(1) NOT NULL DEFAULT 0,
                `is_answered` TINYINT(1) NOT NULL DEFAULT 0,
                `is_draft` TINYINT(1) NOT NULL DEFAULT 0,
                `sent_by_user_id` INT NULL,
                `email_date` DATETIME NOT NULL,
                `received_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uniq_acc_folder_uid` (`account_id`, `folder_id`, `imap_uid`),
                KEY `idx_msg_list` (`account_id`, `folder_id`, `email_date`),
                KEY `idx_msg_thread` (`account_id`, `thread_key`, `email_date`),
                KEY `idx_msg_msgid` (`message_id_header`(191)),
                KEY `idx_msg_seen` (`account_id`, `folder_id`, `is_seen`),
                KEY `idx_msg_starred` (`account_id`, `is_starred`),
                FULLTEXT KEY `ft_mail_search` (`subject`, `from_name`, `from_email`, `snippet`, `body_text`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // 5. mail_attachments — Attachment metadata & lazy local cache
            $conn->query("CREATE TABLE IF NOT EXISTS `mail_attachments` (
                `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                `message_id` BIGINT NOT NULL,
                `part_number` VARCHAR(40) NOT NULL DEFAULT '1',
                `filename` VARCHAR(255) NOT NULL,
                `mime_type` VARCHAR(120) NOT NULL DEFAULT 'application/octet-stream',
                `size_bytes` INT UNSIGNED NOT NULL DEFAULT 0,
                `content_id` VARCHAR(255) NULL,
                `is_inline` TINYINT(1) NOT NULL DEFAULT 0,
                `storage_path` VARCHAR(255) NULL,
                `is_downloaded` TINYINT(1) NOT NULL DEFAULT 0,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                KEY `idx_att_msg` (`message_id`),
                KEY `idx_att_cid` (`message_id`, `content_id`(120))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // 6. mail_drafts — Auto-saved compose drafts
            $conn->query("CREATE TABLE IF NOT EXISTS `mail_drafts` (
                `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                `account_id` INT NOT NULL,
                `user_id` INT NOT NULL,
                `reply_to_message_id` BIGINT NULL,
                `mode` ENUM('new', 'reply', 'reply_all', 'forward') NOT NULL DEFAULT 'new',
                `to_json` TEXT NULL,
                `cc_json` TEXT NULL,
                `bcc_json` TEXT NULL,
                `subject` VARCHAR(500) NOT NULL DEFAULT '',
                `body_html` LONGTEXT NULL,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                KEY `idx_draft_acc_user` (`account_id`, `user_id`, `updated_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // 7. mail_user_signatures — Per-user personal email signature (for shared or personal accounts)
            $conn->query("CREATE TABLE IF NOT EXISTS `mail_user_signatures` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT NOT NULL,
                `account_id` INT NOT NULL DEFAULT 0,
                `signature_html` MEDIUMTEXT NULL,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY `uniq_sig_user_acc` (`user_id`, `account_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            return true;
        } catch (Throwable $e) {
            error_log("ensure_mail_schema error: " . $e->getMessage());
            return false;
        }
    }
}
