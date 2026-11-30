<?php
/**
 * api/cron_mail_sync.php
 * Background Hostinger IMAP Sync Worker for Graphicafix Internal Mailbox.
 *
 * Hostinger hPanel Cron Setup (recommended every 2-5 minutes):
 *   /usr/bin/php /home/<hostinger-user>/domains/graphicafix.com/public_html/api/cron_mail_sync.php
 *
 * Or via HTTP with MAIL_CRON_TOKEN from .env:
 *   https://graphicafix.com/api/cron_mail_sync.php?token=<MAIL_CRON_TOKEN>
 */

@set_time_limit(180);

$_SERVER['SERVER_PORT'] = $_SERVER['SERVER_PORT'] ?? 80;
$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['HTTPS']       = $_SERVER['HTTPS'] ?? 'off';

require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/mail/MailSyncService.php';

$isCli = (php_sapi_name() === 'cli');
if (!$isCli) {
    header('Content-Type: application/json; charset=utf-8');
    $expected = trim((string)($_ENV['MAIL_CRON_TOKEN'] ?? ($_SERVER['MAIL_CRON_TOKEN'] ?? (getenv('MAIL_CRON_TOKEN') ?: ''))));
    $provided = trim((string)($_GET['token'] ?? ''));
    if ($expected === '' || !hash_equals($expected, $provided)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Forbidden: invalid or missing cron token.']);
        exit;
    }
}

if (!$conn || !($conn instanceof mysqli)) {
    echo json_encode(['ok' => false, 'message' => 'Database connection unavailable.']) . "\n";
    exit(1);
}

ensure_mail_schema($conn);

$res = $conn->query("SELECT id, email_address FROM mail_accounts WHERE is_active = 1 ORDER BY id ASC");
$results = [];
$totalNew = 0;

if ($res) {
    while ($row = $res->fetch_assoc()) {
        $sync = MailSyncService::syncAccount($conn, (int)$row['id'], null, 35);
        $totalNew += (int)($sync['new_messages'] ?? 0);
        $results[] = [
            'account_id' => (int)$row['id'],
            'email'      => $row['email_address'],
            'result'     => $sync,
        ];
    }
}

echo json_encode([
    'ok'            => true,
    'synced_count'  => count($results),
    'new_messages'  => $totalNew,
    'timestamp'     => date('Y-m-d H:i:s'),
    'accounts'      => $results,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
