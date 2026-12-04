<?php
/**
 * api/cron_dpr_reminder.php
 * Automated Daily Cron: DPR Submission Push Reminder for Internal Team/Admin Staff
 *
 * Setup in Hostinger hPanel or Server Crontab:
 * Command: /usr/bin/php /path/to/public_html/api/cron_dpr_reminder.php
 * Or via wget: wget -qO- "https://graphicafix.com/api/cron_dpr_reminder.php?token=graphicafixtasksecret"
 * Recommended Schedule: Mon-Sat at 05:30 PM (or 30 minutes before end of shift).
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$expected_token = 'graphicafixtasksecret';
$is_cli = php_sapi_name() === 'cli';
$provided_token = $_GET['token'] ?? '';

if (!$is_cli && $provided_token !== $expected_token) {
    http_response_code(403);
    header('Content-Type: application/json');
    die(json_encode(['success' => false, 'message' => 'Forbidden: Invalid or missing token.']));
}

require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/dpr_schema.php';
require_once __DIR__ . '/../core/push/PushService.php';

ensure_dpr_schema($conn);

$force = !empty($_GET['force']) || ($is_cli && in_array('--force', $argv ?? [], true));

// Skip Sundays automatically unless forced
if (!$force && (int)date('w') === 0) {
    $msg = 'Skipped: Sunday off-day (pass ?force=1 to override).';
    if ($is_cli) {
        echo $msg . "\n";
    } else {
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'skipped' => true, 'message' => $msg]);
    }
    exit;
}

$today = date('Y-m-d');
$rolesSql = "'" . implode("','", PushService::ELIGIBLE_ROLES) . "'";

$sql = "
    SELECT u.user_id, u.name
    FROM users u
    LEFT JOIN daily_progress_reports d
           ON d.user_id = u.user_id AND d.report_date = ?
    WHERE d.id IS NULL
      AND LOWER(u.role) IN ({$rolesSql})
      AND (u.status IS NULL OR LOWER(u.status) = 'active')
";

$pendingIds = [];
$stmt = $conn->prepare($sql);
if ($stmt) {
    $stmt->bind_param('s', $today);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $pendingIds[] = (int)$row['user_id'];
    }
    $stmt->close();
}

$delivery = ['sent' => 0, 'failed' => 0, 'removed' => 0, 'targets' => 0];
if (!empty($pendingIds)) {
    $delivery = PushService::sendToUsers(
        $conn,
        $pendingIds,
        'dpr_reminders',
        'Daily Progress Report Reminder',
        'Don\'t forget to submit your DPR for ' . date('M j, Y') . ' before signing off.',
        'admin/dpr.php',
        [
            'tag'     => 'dpr-reminder-' . $today,
            'urgency' => 'high',
            'ttl'     => 14400,
        ]
    );
}

$summary = [
    'success'        => true,
    'date'           => $today,
    'pending_staff'  => count($pendingIds),
    'push_targets'   => $delivery['targets'],
    'push_sent'      => $delivery['sent'],
    'push_failed'    => $delivery['failed'],
    'push_removed'   => $delivery['removed'],
];

if (!$is_cli) {
    header('Content-Type: application/json');
    echo json_encode($summary, JSON_PRETTY_PRINT);
} else {
    echo "=== DPR Push Reminder Cron Finished ({$today}) ===\n";
    echo "Pending Staff: {$summary['pending_staff']} | Push Sent: {$summary['push_sent']} | Failed: {$summary['push_failed']}\n";
}
