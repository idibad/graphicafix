<?php
/**
 * core/entertainment_schema.php
 * Automated Schema Migration for Graphicafix Entertainment Hub:
 * - Ensures `game_scores` supports `bubble_shooter` (widens ENUM -> VARCHAR(40))
 * - Creates `game_matches` for real-time Connect Four multiplayer rooms
 * - Creates `game_mp_stats` for multiplayer wins/losses/draws/rating leaderboard
 */

if (!function_exists('ensure_entertainment_schema')) {
    function ensure_entertainment_schema($conn): void {
        if (!$conn || !($conn instanceof mysqli)) {
            return;
        }

        static $ensured = false;
        if ($ensured) {
            return;
        }
        $ensured = true;

        // 1. Ensure `game_scores` exists and `game` column accepts `bubble_shooter`
        try {
            $conn->query("CREATE TABLE IF NOT EXISTS `game_scores` (
                `id` INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT(11) DEFAULT NULL,
                `username` VARCHAR(100) NOT NULL,
                `game` VARCHAR(40) NOT NULL,
                `score` INT(11) NOT NULL DEFAULT 0,
                `played_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY `idx_game_score` (`game`, `score`),
                KEY `idx_user` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

            $colRes = @$conn->query("SHOW COLUMNS FROM `game_scores` WHERE Field = 'game'");
            if ($colRes && ($col = $colRes->fetch_assoc())) {
                $type = strtolower((string)($col['Type'] ?? ''));
                if (strpos($type, 'enum') !== false) {
                    @$conn->query("ALTER TABLE `game_scores` MODIFY COLUMN `game` VARCHAR(40) NOT NULL");
                }
            }
        } catch (Throwable $e) {
            error_log('entertainment_schema game_scores: ' . $e->getMessage());
        }

        // 2. Create `game_matches` for Connect Four 1v1 multiplayer
        try {
            $conn->query("CREATE TABLE IF NOT EXISTS `game_matches` (
                `id` INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `room_code` VARCHAR(12) NOT NULL,
                `game` VARCHAR(40) NOT NULL DEFAULT 'connect_four',
                `is_private` TINYINT(1) NOT NULL DEFAULT 0,
                `host_user_id` INT(11) NOT NULL,
                `host_username` VARCHAR(100) NOT NULL,
                `host_name` VARCHAR(100) NOT NULL,
                `guest_user_id` INT(11) DEFAULT NULL,
                `guest_username` VARCHAR(100) DEFAULT NULL,
                `guest_name` VARCHAR(100) DEFAULT NULL,
                `board_json` TEXT NOT NULL,
                `starter_slot` TINYINT(1) NOT NULL DEFAULT 1,
                `current_turn` TINYINT(1) NOT NULL DEFAULT 1,
                `move_count` INT(11) NOT NULL DEFAULT 0,
                `last_move_row` TINYINT(4) DEFAULT NULL,
                `last_move_col` TINYINT(4) DEFAULT NULL,
                `last_move_auto` TINYINT(1) NOT NULL DEFAULT 0,
                `winning_cells_json` VARCHAR(255) DEFAULT NULL,
                `status` ENUM('waiting','playing','finished','abandoned') NOT NULL DEFAULT 'waiting',
                `winner` TINYINT(1) DEFAULT NULL,
                `rematch_host` TINYINT(1) NOT NULL DEFAULT 0,
                `rematch_guest` TINYINT(1) NOT NULL DEFAULT 0,
                `last_reaction_id` INT(11) NOT NULL DEFAULT 0,
                `last_reaction_slot` TINYINT(1) DEFAULT NULL,
                `last_reaction_emoji` VARCHAR(16) DEFAULT NULL,
                `last_reaction_at` TIMESTAMP NULL DEFAULT NULL,
                `turn_started_at` TIMESTAMP NULL DEFAULT NULL,
                `host_seen_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                `guest_seen_at` TIMESTAMP NULL DEFAULT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY `uq_room_code` (`room_code`),
                KEY `idx_status_game` (`game`, `status`, `updated_at`),
                KEY `idx_host` (`host_user_id`),
                KEY `idx_guest` (`guest_user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

            // Patch existing `game_matches` installations with live reaction & turn-timer columns
            $mCols = [];
            $mColRes = @$conn->query("SHOW COLUMNS FROM `game_matches`");
            if ($mColRes) {
                while ($mc = $mColRes->fetch_assoc()) {
                    $mCols[$mc['Field']] = true;
                }
            }
            if (!isset($mCols['last_reaction_id'])) {
                @$conn->query("ALTER TABLE `game_matches`
                    ADD COLUMN `last_reaction_id` INT(11) NOT NULL DEFAULT 0 AFTER `rematch_guest`,
                    ADD COLUMN `last_reaction_slot` TINYINT(1) DEFAULT NULL AFTER `last_reaction_id`,
                    ADD COLUMN `last_reaction_emoji` VARCHAR(16) DEFAULT NULL AFTER `last_reaction_slot`,
                    ADD COLUMN `last_reaction_at` TIMESTAMP NULL DEFAULT NULL AFTER `last_reaction_emoji`");
            }
            if (!isset($mCols['turn_started_at'])) {
                @$conn->query("ALTER TABLE `game_matches`
                    ADD COLUMN `turn_started_at` TIMESTAMP NULL DEFAULT NULL AFTER `last_reaction_at`,
                    ADD COLUMN `last_move_auto` TINYINT(1) NOT NULL DEFAULT 0 AFTER `last_move_col`");
            }
            if (!isset($mCols['is_private'])) {
                @$conn->query("ALTER TABLE `game_matches`
                    ADD COLUMN `is_private` TINYINT(1) NOT NULL DEFAULT 0 AFTER `game`");
            }
        } catch (Throwable $e) {
            error_log('entertainment_schema game_matches: ' . $e->getMessage());
        }

        // 2b. Create `game_match_spectators` for live spectator tracking
        try {
            $conn->query("CREATE TABLE IF NOT EXISTS `game_match_spectators` (
                `match_id` INT(11) NOT NULL,
                `user_id` INT(11) NOT NULL,
                `username` VARCHAR(100) NOT NULL,
                `display_name` VARCHAR(100) NOT NULL,
                `seen_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`match_id`, `user_id`),
                KEY `idx_match_seen` (`match_id`, `seen_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        } catch (Throwable $e) {
            error_log('entertainment_schema game_match_spectators: ' . $e->getMessage());
        }

        // 3. Create `game_mp_stats` for Connect Four multiplayer rankings
        try {
            $conn->query("CREATE TABLE IF NOT EXISTS `game_mp_stats` (
                `id` INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT(11) NOT NULL,
                `username` VARCHAR(100) NOT NULL,
                `display_name` VARCHAR(100) NOT NULL,
                `game` VARCHAR(40) NOT NULL DEFAULT 'connect_four',
                `wins` INT(11) NOT NULL DEFAULT 0,
                `losses` INT(11) NOT NULL DEFAULT 0,
                `draws` INT(11) NOT NULL DEFAULT 0,
                `win_streak` INT(11) NOT NULL DEFAULT 0,
                `best_streak` INT(11) NOT NULL DEFAULT 0,
                `rating` INT(11) NOT NULL DEFAULT 1000,
                `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY `uq_user_game` (`user_id`, `game`),
                KEY `idx_game_rating` (`game`, `rating`, `wins`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        } catch (Throwable $e) {
            error_log('entertainment_schema game_mp_stats: ' . $e->getMessage());
        }
    }
}
