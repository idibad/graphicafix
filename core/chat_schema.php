<?php
/**
 * core/chat_schema.php
 * Automated Schema Migration for Graphicafix Real-Time Team Chat
 * Safely creates and synchronizes all chat_* tables and seeds default channels.
 */

if (!function_exists('ensure_chat_schema')) {
    function ensure_chat_schema($conn): bool {
        if (!$conn || !($conn instanceof mysqli)) {
            return false;
        }

        static $initialized = false;
        if ($initialized) {
            return true;
        }

        // Fast path: already verified during this user session — zero DDL or SHOW TABLES queries!
        if (!empty($_SESSION['gfx_chat_schema_v3'])) {
            $initialized = true;
            return true;
        }

        // Second fast path: check once if the final table (`chat_events`) already exists
        // and ensure v2/v3 columns exist (zero DDL on subsequent requests)
        try {
            $chk = @$conn->query("SHOW TABLES LIKE 'chat_events'");
            if ($chk && $chk->num_rows > 0) {
                $colChk = @$conn->query("SHOW COLUMNS FROM `chat_presence` LIKE 'active_conversation_id'");
                if ($colChk && $colChk->num_rows === 0) {
                    @$conn->query("ALTER TABLE `chat_presence` ADD COLUMN `active_conversation_id` INT NULL DEFAULT NULL AFTER `typing_until`, ADD COLUMN `active_until` DATETIME NULL DEFAULT NULL AFTER `active_conversation_id`, ADD KEY `idx_chat_pres_active` (`active_conversation_id`, `active_until`)");
                }
                $attColChk = @$conn->query("SHOW COLUMNS FROM `chat_attachments` LIKE 'image_width'");
                if ($attColChk && $attColChk->num_rows === 0) {
                    @$conn->query("ALTER TABLE `chat_attachments` ADD COLUMN `image_width` INT NULL DEFAULT NULL AFTER `is_image`, ADD COLUMN `image_height` INT NULL DEFAULT NULL AFTER `image_width`");
                }
                $initialized = true;
                if (session_status() === PHP_SESSION_ACTIVE) {
                    $_SESSION['gfx_chat_schema_v3'] = 1;
                }
                return true;
            }
        } catch (Throwable $e) {
            // Fall through to full creation
        }

        $initialized = true;

        try {
            // 1. Conversations (Channels, 1-on-1 DMs, Group DMs, Project Channels)
            $conn->query("CREATE TABLE IF NOT EXISTS `chat_conversations` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `type` ENUM('channel', 'dm', 'group', 'project') NOT NULL DEFAULT 'channel',
                `name` VARCHAR(150) NULL,
                `slug` VARCHAR(120) NULL,
                `dm_key` VARCHAR(50) NULL,
                `description` TEXT NULL,
                `project_id` INT NULL,
                `is_private` TINYINT(1) NOT NULL DEFAULT 0,
                `is_readonly` TINYINT(1) NOT NULL DEFAULT 0,
                `is_archived` TINYINT(1) NOT NULL DEFAULT 0,
                `is_default` TINYINT(1) NOT NULL DEFAULT 0,
                `created_by` INT NULL,
                `last_message_id` BIGINT NULL DEFAULT NULL,
                `last_message_at` DATETIME NULL DEFAULT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY `uniq_chat_slug` (`slug`),
                UNIQUE KEY `uniq_chat_dm_key` (`dm_key`),
                KEY `idx_chat_type` (`type`),
                KEY `idx_chat_project` (`project_id`),
                KEY `idx_chat_last_msg` (`last_message_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // 2. Conversation Members & Read Cursors
            $conn->query("CREATE TABLE IF NOT EXISTS `chat_members` (
                `conversation_id` INT NOT NULL,
                `user_id` INT NOT NULL,
                `member_role` ENUM('owner', 'admin', 'member') NOT NULL DEFAULT 'member',
                `last_read_message_id` BIGINT NOT NULL DEFAULT 0,
                `last_read_at` DATETIME NULL DEFAULT NULL,
                `notify_level` ENUM('all', 'mentions', 'muted') NOT NULL DEFAULT 'all',
                `is_pinned` TINYINT(1) NOT NULL DEFAULT 0,
                `joined_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`conversation_id`, `user_id`),
                KEY `idx_chat_member_user` (`user_id`, `conversation_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // 3. Messages
            $conn->query("CREATE TABLE IF NOT EXISTS `chat_messages` (
                `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                `conversation_id` INT NOT NULL,
                `sender_id` INT NOT NULL,
                `reply_to_id` BIGINT NULL DEFAULT NULL,
                `msg_type` ENUM('text', 'file', 'system') NOT NULL DEFAULT 'text',
                `body` TEXT NULL,
                `is_edited` TINYINT(1) NOT NULL DEFAULT 0,
                `edited_at` DATETIME NULL DEFAULT NULL,
                `is_pinned` TINYINT(1) NOT NULL DEFAULT 0,
                `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
                `deleted_at` DATETIME NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY `idx_chat_msg_conv_id` (`conversation_id`, `id`),
                KEY `idx_chat_msg_sender` (`sender_id`),
                KEY `idx_chat_msg_reply` (`reply_to_id`),
                KEY `idx_chat_msg_pinned` (`conversation_id`, `is_pinned`),
                FULLTEXT KEY `ft_chat_msg_body` (`body`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // 4. Attachments
            $conn->query("CREATE TABLE IF NOT EXISTS `chat_attachments` (
                `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                `message_id` BIGINT NOT NULL,
                `conversation_id` INT NOT NULL,
                `uploaded_by` INT NOT NULL,
                `original_name` VARCHAR(255) NOT NULL,
                `storage_path` VARCHAR(255) NOT NULL,
                `mime_type` VARCHAR(120) NOT NULL DEFAULT 'application/octet-stream',
                `file_size` INT NOT NULL DEFAULT 0,
                `is_image` TINYINT(1) NOT NULL DEFAULT 0,
                `image_width` INT NULL DEFAULT NULL,
                `image_height` INT NULL DEFAULT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY `idx_chat_att_msg` (`message_id`),
                KEY `idx_chat_att_conv` (`conversation_id`, `id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // 5. Emoji Reactions
            $conn->query("CREATE TABLE IF NOT EXISTS `chat_reactions` (
                `message_id` BIGINT NOT NULL,
                `user_id` INT NOT NULL,
                `emoji` VARCHAR(32) NOT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`message_id`, `user_id`, `emoji`),
                KEY `idx_chat_react_msg` (`message_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // 6. @Mentions Tracking
            $conn->query("CREATE TABLE IF NOT EXISTS `chat_mentions` (
                `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                `message_id` BIGINT NOT NULL,
                `conversation_id` INT NOT NULL,
                `mentioned_user_id` INT NOT NULL COMMENT '0 means @channel',
                `is_read` TINYINT(1) NOT NULL DEFAULT 0,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY `idx_chat_mention_user` (`mentioned_user_id`, `is_read`),
                KEY `idx_chat_mention_msg` (`message_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // 7. Presence & Typing State
            $conn->query("CREATE TABLE IF NOT EXISTS `chat_presence` (
                `user_id` INT NOT NULL PRIMARY KEY,
                `status` ENUM('online', 'away', 'busy', 'offline') NOT NULL DEFAULT 'online',
                `custom_status` VARCHAR(120) NULL DEFAULT NULL,
                `typing_conversation_id` INT NULL DEFAULT NULL,
                `typing_until` DATETIME NULL DEFAULT NULL,
                `active_conversation_id` INT NULL DEFAULT NULL,
                `active_until` DATETIME NULL DEFAULT NULL,
                `last_seen_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY `idx_chat_pres_typing` (`typing_conversation_id`, `typing_until`),
                KEY `idx_chat_pres_active` (`active_conversation_id`, `active_until`),
                KEY `idx_chat_pres_seen` (`last_seen_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // 8. Real-Time Event Log (for SSE Last-Event-ID & fast delta sync)
            $conn->query("CREATE TABLE IF NOT EXISTS `chat_events` (
                `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                `conversation_id` INT NOT NULL DEFAULT 0,
                `event_type` VARCHAR(40) NOT NULL,
                `actor_id` INT NOT NULL DEFAULT 0,
                `payload_json` MEDIUMTEXT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY `idx_chat_evt_conv_id` (`conversation_id`, `id`),
                KEY `idx_chat_evt_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // Seed default #general and #announcements channels if missing
            $seedChannels = [
                [
                    'slug' => 'general',
                    'name' => 'general',
                    'description' => 'Company-wide team discussion, quick updates, and collaboration.',
                    'is_readonly' => 0,
                ],
                [
                    'slug' => 'announcements',
                    'name' => 'announcements',
                    'description' => 'Official company announcements and leadership updates.',
                    'is_readonly' => 1,
                ],
            ];

            foreach ($seedChannels as $ch) {
                $stmt = $conn->prepare("
                    INSERT IGNORE INTO `chat_conversations`
                        (`type`, `name`, `slug`, `description`, `is_private`, `is_readonly`, `is_default`)
                    VALUES ('channel', ?, ?, ?, 0, ?, 1)
                ");
                if ($stmt) {
                    $stmt->bind_param('sssi', $ch['name'], $ch['slug'], $ch['description'], $ch['is_readonly']);
                    $stmt->execute();
                    $stmt->close();
                }
            }

            // Ensure uploads/chat directory is protected against direct public access
            $uploadDir = __DIR__ . '/../uploads/chat';
            if (!is_dir($uploadDir)) {
                @mkdir($uploadDir, 0755, true);
            }
            $htaccess = $uploadDir . '/.htaccess';
            if (is_dir($uploadDir) && !file_exists($htaccess)) {
                @file_put_contents(
                    $htaccess,
                    "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\nOptions -Indexes\n"
                );
            }

            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION['gfx_chat_schema_v3'] = 1;
            }

            return true;
        } catch (Throwable $e) {
            error_log('ensure_chat_schema error: ' . $e->getMessage());
            return false;
        }
    }
}
