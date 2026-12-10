<?php
/**
 * api/cron_newsletter_queue.php
 * Scheduled batch worker for throttled, deliverability-safe email marketing campaigns.
 *
 * Hostinger hPanel Cron Setup (every 5 minutes):
 *   /usr/bin/php /home/u935542951/domains/graphicafix.com/public_html/api/cron_newsletter_queue.php
 *
 * Or via HTTP with token:
 *   https://graphicafix.com/api/cron_newsletter_queue.php?token=<CRON_TOKEN>
 */

$isCli = (php_sapi_name() === 'cli');
require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/marketing_mailer.php';
while (ob_get_level() > 0) {
    ob_end_clean();
}

$expectedToken = $_ENV['NEWSLETTER_CRON_TOKEN']
    ?? ($_SERVER['NEWSLETTER_CRON_TOKEN']
    ?? (getenv('NEWSLETTER_CRON_TOKEN') ?: 'graphicafixnewslettercron2026'));

if (!$isCli) {
    $provided = trim((string)($_GET['token'] ?? ''));
    if ($provided === '' || !hash_equals((string)$expectedToken, $provided)) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Forbidden']);
        exit;
    }
    header('Content-Type: application/json');
}

if (!$conn || !($conn instanceof mysqli)) {
    $err = ['ok' => false, 'error' => 'Database unavailable'];
    echo $isCli ? "[ERROR] Database unavailable\n" : json_encode($err);
    exit(1);
}

// Acquire non-blocking file lock so overlapping cron runs never double-send the same batch
$lockFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gfx_newsletter_queue.lock';
$lockFp   = @fopen($lockFile, 'c+');
if ($lockFp && !flock($lockFp, LOCK_EX | LOCK_NB)) {
    $msg = ['ok' => true, 'skipped_lock' => true, 'message' => 'Another batch worker is already running.'];
    echo $isCli ? "[SKIP] Another batch worker is already running.\n" : json_encode($msg);
    exit(0);
}

try {
    set_time_limit(180);
    $result = gfx_marketing_process_batch($conn, null, null);
    if ($isCli) {
        if (!empty($result['ok'])) {
            $q = $result['quota'] ?? [];
            echo sprintf(
                "[%s] Batch complete: sent=%d failed=%d skipped=%d | 24h=%d/%d | pending=%d%s\n",
                date('Y-m-d H:i:s'),
                (int)($result['sent'] ?? 0),
                (int)($result['failed'] ?? 0),
                (int)($result['skipped'] ?? 0),
                (int)($q['sent_day'] ?? 0),
                (int)($q['daily_limit'] ?? 0),
                (int)($q['pending_total'] ?? 0),
                !empty($result['quota_reached']) ? ' [QUOTA REACHED]' : ''
            );
        } else {
            fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] [ERROR] ' . ($result['error'] ?? 'Unknown error') . "\n");
            exit(1);
        }
    } else {
        echo json_encode($result);
    }
} finally {
    if ($lockFp) {
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
    }
}
