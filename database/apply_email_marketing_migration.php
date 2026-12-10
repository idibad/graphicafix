<?php
/**
 * database/apply_email_marketing_migration.php
 * Standalone CLI migration for Graphicafix Email Marketing, CSV Personalization Queue,
 * Unsubscribe Suppression List, and Authenticated SMTP Sender Settings.
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/marketing_mailer.php';
while (ob_get_level() > 0) {
    ob_end_clean();
}

echo "========================================================\n";
echo " Graphicafix: Email Marketing & Queue Schema Migration\n";
echo "========================================================\n\n";

if (!isset($conn) || !($conn instanceof mysqli) || $conn->connect_error) {
    $errDetail = ($conn instanceof mysqli && $conn->connect_error)
        ? $conn->connect_error
        : (mysqli_connect_error() ?: 'Unknown connection error');
    fwrite(STDERR, "[ERROR] Database connection failed: {$errDetail}\n");
    exit(1);
}

ensure_marketing_schema($conn);

$tables = [
    'newsletter_subscribers',
    'newsletter_broadcasts',
    'newsletter_suppressions',
    'newsletter_smtp_settings',
    'newsletter_campaign_queue',
];

foreach ($tables as $t) {
    $chk = $conn->query("SHOW TABLES LIKE '{$t}'");
    $ok  = ($chk instanceof mysqli_result && $chk->num_rows > 0);
    echo "  [" . ($ok ? "OK" : "MISSING") . "] {$t}\n";
}

$quota = gfx_marketing_get_quota_usage($conn);
$smtp  = gfx_marketing_resolve_smtp($conn);

echo "\nActive Marketing Sender:\n";
echo "  - Ready  : " . ($smtp['ready'] ? 'YES (' . $smtp['source_label'] . ')' : 'NO (' . $smtp['error'] . ')') . "\n";
echo "  - Limits : {$quota['hourly_limit']}/hr | {$quota['daily_limit']}/24h\n";
echo "\nMigration completed successfully.\n";

$conn->close();
