<?php
/**
 * admin/mail_attachment.php
 * Authenticated, RBAC-enforced attachment downloader & safe inline image streamer.
 */

require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/mail/MailSyncService.php';

if (empty($_SESSION['user_id']) || !MailSyncService::isInternalStaffRole((string)($_SESSION['role'] ?? ''))) {
    http_response_code(403);
    exit('Forbidden');
}

ensure_mail_schema($conn);

$attId       = (int)($_GET['id'] ?? 0);
$wantInline  = !empty($_GET['inline']);
$userId      = (int)$_SESSION['user_id'];
$isSuperAdmin = MailSyncService::isSuperAdminRole((string)($_SESSION['role'] ?? ''));

if ($attId <= 0) {
    http_response_code(400);
    exit('Invalid attachment ID');
}

$stmt = $conn->prepare("
    SELECT a.*, m.account_id
    FROM mail_attachments a
    INNER JOIN mail_messages m ON m.id = a.message_id
    WHERE a.id = ?
    LIMIT 1
");
$stmt->bind_param('i', $attId);
$stmt->execute();
$att = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$att) {
    http_response_code(404);
    exit('Attachment not found');
}

$account = MailSyncService::getAuthorizedAccount($conn, (int)$att['account_id'], $userId, $isSuperAdmin, 'can_read');
if (!$account) {
    http_response_code(403);
    exit('Access denied');
}

$relPath  = str_replace(['..', '\\'], ['', '/'], (string)($att['storage_path'] ?? ''));
$fullPath = MailSyncService::ATTACHMENT_DIR . '/' . ltrim($relPath, '/');

if ($relPath === '' || !is_file($fullPath)) {
    http_response_code(404);
    exit('Attachment file unavailable');
}

$mime     = (string)($att['mime_type'] ?: 'application/octet-stream');
$filename = str_replace(["\r", "\n", '"'], '', basename((string)$att['filename'] ?: 'attachment.bin'));

// Only allow inline display for safe raster images and PDFs
$safeInlineMimes = ['image/png', 'image/jpeg', 'image/jpg', 'image/gif', 'image/webp', 'application/pdf'];
$disposition     = ($wantInline && in_array(strtolower($mime), $safeInlineMimes, true)) ? 'inline' : 'attachment';

// Clear any accidental output buffers
while (ob_get_level() > 0) {
    ob_end_clean();
}

header('X-Content-Type-Options: nosniff');
header('Content-Type: ' . $mime);
header('Content-Disposition: ' . $disposition . '; filename="' . $filename . '"');
header('Content-Length: ' . filesize($fullPath));
header('Cache-Control: private, max-age=3600');

readfile($fullPath);
exit;
