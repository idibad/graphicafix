<?php
/**
 * database/apply_deactivate_students_migration.php
 * Single atomic migration to batch-deactivate all student user accounts,
 * revoke their persistent remember-me tokens, and disable their web push subscriptions.
 *
 * Usage:
 *   php database/apply_deactivate_students_migration.php            # Apply migration
 *   php database/apply_deactivate_students_migration.php --dry-run  # Preview without modifying data
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

$args   = $argv ?? [];
$dryRun = in_array('--dry-run', $args, true);

require_once __DIR__ . '/../core/config.php';
while (ob_get_level() > 0) {
    ob_end_clean();
}

echo "========================================================\n";
echo " Graphicafix: Batch Deactivate All Student Users\n";
if ($dryRun) {
    echo " Mode: DRY RUN (no database changes will be committed)\n";
}
echo "========================================================\n\n";

if (!isset($conn) || !($conn instanceof mysqli) || $conn->connect_error) {
    $errDetail = ($conn instanceof mysqli && $conn->connect_error)
        ? $conn->connect_error
        : (mysqli_connect_error() ?: 'Unknown connection error');
    fwrite(STDERR, "[ERROR] Database connection failed: {$errDetail}\n");
    exit(1);
}

// Helper to check whether a table exists in the current database
$tableExists = static function (mysqli $conn, string $table): bool {
    $safe = $conn->real_escape_string($table);
    $res  = $conn->query("SHOW TABLES LIKE '{$safe}'");
    return ($res instanceof mysqli_result) && $res->num_rows > 0;
};

// 1. Ensure users.status column exists before opening a transaction (ALTER TABLE implicitly commits)
$colsRes = $conn->query("SHOW COLUMNS FROM `users`");
if (!$colsRes) {
    fwrite(STDERR, "[ERROR] Failed to inspect `users` table: " . $conn->error . "\n");
    exit(1);
}
$cols          = array_column($colsRes->fetch_all(MYSQLI_ASSOC), 'Field');
$hasStatusCol  = in_array('status', $cols, true);

if (!$hasStatusCol) {
    if ($dryRun) {
        echo "[DRY-RUN] Column `users.status` is missing and would be added (VARCHAR(20) NOT NULL DEFAULT 'active').\n\n";
    } else {
        if (!$conn->query("ALTER TABLE `users` ADD COLUMN `status` VARCHAR(20) NOT NULL DEFAULT 'active'")) {
            fwrite(STDERR, "[ERROR] Failed to add `users.status` column: " . $conn->error . "\n");
            exit(1);
        }
        $hasStatusCol = true;
        echo "[ADDED] Column `users.status` (VARCHAR(20) NOT NULL DEFAULT 'active').\n\n";
    }
}

$studentRoleWhere = "LOWER(TRIM(COALESCE(`role`, ''))) = 'student'";
$notDeactivatedWhere = $hasStatusCol
    ? "LOWER(TRIM(COALESCE(`status`, 'active'))) <> 'deactivated'"
    : "1 = 1";

// 2. Inspect pre-migration counts
$statsSql = "
    SELECT
        COUNT(*) AS total_students,
        SUM(CASE WHEN {$notDeactivatedWhere} THEN 1 ELSE 0 END) AS to_deactivate,
        SUM(CASE WHEN NOT ({$notDeactivatedWhere}) THEN 1 ELSE 0 END) AS already_deactivated
    FROM `users`
    WHERE {$studentRoleWhere}
";
$statsRes = $conn->query($statsSql);
if (!$statsRes) {
    fwrite(STDERR, "[ERROR] Failed to query student user counts: " . $conn->error . "\n");
    exit(1);
}
$stats               = $statsRes->fetch_assoc();
$totalStudents       = (int)($stats['total_students'] ?? 0);
$toDeactivate        = (int)($stats['to_deactivate'] ?? 0);
$alreadyDeactivated  = (int)($stats['already_deactivated'] ?? 0);

$nonStudentRes   = $conn->query("SELECT COUNT(*) AS cnt FROM `users` WHERE NOT ({$studentRoleWhere})");
$nonStudentCount = $nonStudentRes ? (int)($nonStudentRes->fetch_assoc()['cnt'] ?? 0) : 0;

$hasRememberTokens = $tableExists($conn, 'user_remember_tokens');
$hasPushSubs       = $tableExists($conn, 'push_subscriptions');

$tokensToRevoke = 0;
if ($hasRememberTokens) {
    $tokRes = $conn->query("
        SELECT COUNT(*) AS cnt
        FROM `user_remember_tokens` t
        INNER JOIN `users` u ON u.`user_id` = t.`user_id`
        WHERE LOWER(TRIM(COALESCE(u.`role`, ''))) = 'student'
    ");
    $tokensToRevoke = $tokRes ? (int)($tokRes->fetch_assoc()['cnt'] ?? 0) : 0;
}

$pushToDisable = 0;
if ($hasPushSubs) {
    $pushRes = $conn->query("
        SELECT COUNT(*) AS cnt
        FROM `push_subscriptions` ps
        INNER JOIN `users` u ON u.`user_id` = ps.`user_id`
        WHERE LOWER(TRIM(COALESCE(u.`role`, ''))) = 'student'
          AND ps.`is_active` <> 0
    ");
    $pushToDisable = $pushRes ? (int)($pushRes->fetch_assoc()['cnt'] ?? 0) : 0;
}

echo "Pre-migration summary:\n";
echo "  - Total student accounts      : {$totalStudents}\n";
echo "  - Already deactivated         : {$alreadyDeactivated}\n";
echo "  - Pending deactivation        : {$toDeactivate}\n";
echo "  - Remember tokens to revoke   : {$tokensToRevoke}\n";
echo "  - Push subscriptions to disable: {$pushToDisable}\n";
echo "  - Non-student accounts (safe) : {$nonStudentCount}\n\n";

if ($dryRun) {
    echo "[DRY-RUN] No changes were applied. Re-run without --dry-run to execute.\n";
    $conn->close();
    exit(0);
}

// 3. Execute batch deactivation inside a single atomic transaction
if (!$conn->begin_transaction()) {
    fwrite(STDERR, "[ERROR] Failed to start transaction: " . $conn->error . "\n");
    exit(1);
}

try {
    // 3a. Batch deactivate all student users
    $updateSql = "
        UPDATE `users`
        SET `status` = 'deactivated'
        WHERE {$studentRoleWhere}
          AND LOWER(TRIM(COALESCE(`status`, 'active'))) <> 'deactivated'
    ";
    if (!$conn->query($updateSql)) {
        throw new RuntimeException("Failed to deactivate student users: " . $conn->error);
    }
    $deactivatedNow = $conn->affected_rows;

    // 3b. Revoke persistent remember-me tokens for student users
    $revokedTokens = 0;
    if ($hasRememberTokens) {
        $delTokensSql = "
            DELETE t
            FROM `user_remember_tokens` t
            INNER JOIN `users` u ON u.`user_id` = t.`user_id`
            WHERE LOWER(TRIM(COALESCE(u.`role`, ''))) = 'student'
        ";
        if (!$conn->query($delTokensSql)) {
            throw new RuntimeException("Failed to revoke student remember tokens: " . $conn->error);
        }
        $revokedTokens = $conn->affected_rows;
    }

    // 3c. Disable active web push subscriptions for student users
    $disabledPush = 0;
    if ($hasPushSubs) {
        $disablePushSql = "
            UPDATE `push_subscriptions` ps
            INNER JOIN `users` u ON u.`user_id` = ps.`user_id`
            SET ps.`is_active` = 0
            WHERE LOWER(TRIM(COALESCE(u.`role`, ''))) = 'student'
              AND ps.`is_active` <> 0
        ";
        if (!$conn->query($disablePushSql)) {
            throw new RuntimeException("Failed to disable student push subscriptions: " . $conn->error);
        }
        $disabledPush = $conn->affected_rows;
    }

    if (!$conn->commit()) {
        throw new RuntimeException("Failed to commit transaction: " . $conn->error);
    }
} catch (Throwable $e) {
    $conn->rollback();
    fwrite(STDERR, "[ERROR] Migration rolled back: " . $e->getMessage() . "\n");
    $conn->close();
    exit(1);
}

// 4. Record audit log entry (outside transaction so DDL inside logActivity cannot interfere)
if (($deactivatedNow > 0 || $revokedTokens > 0 || $disabledPush > 0) && function_exists('logActivity')) {
    logActivity(
        $conn,
        'batch_deactivate_students',
        "Batch migration deactivated {$deactivatedNow} student account(s); revoked {$revokedTokens} remember token(s); disabled {$disabledPush} push subscription(s).",
        'user',
        null,
        0,
        'cli_migration',
        'system'
    );
}

// 5. Post-migration verification
$verifyRes = $conn->query("
    SELECT
        COUNT(*) AS total_students,
        SUM(CASE WHEN LOWER(TRIM(COALESCE(`status`, 'active'))) = 'deactivated' THEN 1 ELSE 0 END) AS deactivated_students,
        SUM(CASE WHEN LOWER(TRIM(COALESCE(`status`, 'active'))) <> 'deactivated' THEN 1 ELSE 0 END) AS remaining_active
    FROM `users`
    WHERE {$studentRoleWhere}
");
$verify = $verifyRes ? $verifyRes->fetch_assoc() : [];

echo "Migration results:\n";
echo "  - Newly deactivated students  : {$deactivatedNow}\n";
echo "  - Remember tokens revoked     : {$revokedTokens}\n";
echo "  - Push subscriptions disabled : {$disabledPush}\n\n";

echo "Post-migration verification:\n";
echo "  - Total student accounts      : " . (int)($verify['total_students'] ?? 0) . "\n";
echo "  - Deactivated students        : " . (int)($verify['deactivated_students'] ?? 0) . "\n";
echo "  - Remaining non-deactivated   : " . (int)($verify['remaining_active'] ?? 0) . "\n";
echo "\nMigration completed successfully.\n";

$conn->close();
