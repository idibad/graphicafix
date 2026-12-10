<?php
/**
 * database/apply_module_permissions_migration.php
 * Adds nullable `module_overrides` column to `users` for Role Defaults + Per-User Module Overrides.
 *
 * Usage:
 *   php database/apply_module_permissions_migration.php
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

require_once __DIR__ . '/../core/config.php';
while (ob_get_level() > 0) {
    ob_end_clean();
}

echo "========================================================\n";
echo " Graphicafix: Module Permissions Migration\n";
echo "========================================================\n\n";

if (!isset($conn) || !($conn instanceof mysqli) || $conn->connect_error) {
    $errDetail = ($conn instanceof mysqli && $conn->connect_error)
        ? $conn->connect_error
        : (mysqli_connect_error() ?: 'Unknown connection error');
    fwrite(STDERR, "[ERROR] Database connection failed: {$errDetail}\n");
    exit(1);
}

$chk = $conn->query("SHOW COLUMNS FROM `users` LIKE 'module_overrides'");
if ($chk instanceof mysqli_result && $chk->num_rows > 0) {
    echo "[EXISTS] Column `users.module_overrides` already exists.\n";
} else {
    $sql = "ALTER TABLE `users` ADD COLUMN `module_overrides` LONGTEXT NULL DEFAULT NULL";
    if (!$conn->query($sql)) {
        fwrite(STDERR, "[ERROR] Failed to add `users.module_overrides`: " . $conn->error . "\n");
        $conn->close();
        exit(1);
    }
    echo "[ADDED] Column `users.module_overrides` (LONGTEXT NULL DEFAULT NULL).\n";
}

$cntRes = $conn->query("SELECT COUNT(*) AS total_users, SUM(CASE WHEN module_overrides IS NOT NULL AND module_overrides <> '' THEN 1 ELSE 0 END) AS customized_users FROM `users`");
$cnt = $cntRes ? $cntRes->fetch_assoc() : [];

echo "\nVerification:\n";
echo "  - Total users      : " . (int)($cnt['total_users'] ?? 0) . "\n";
echo "  - Custom overrides : " . (int)($cnt['customized_users'] ?? 0) . " (all existing users retain their role defaults)\n";
echo "\nMigration completed successfully.\n";

$conn->close();
