<?php
/**
 * admin/chat_attachment.php
 * Authenticated, membership-verified attachment downloader & safe inline image streamer.
 */

require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/chat/ChatService.php';

if (empty($_SESSION['user_id']) || !ChatService::isInternalStaffRole((string)($_SESSION['role'] ?? ''))) {
    http_response_code(403);
    exit('Forbidden');
}

if (!$conn || !($conn instanceof mysqli)) {
    http_response_code(500);
    exit('Database unavailable');
}

ensure_chat_schema($conn);

$attId      = (int)($_GET['id'] ?? 0);
$wantInline = !empty($_GET['inline']);
$userId     = (int)$_SESSION['user_id'];

if ($attId <= 0) {
    http_response_code(400);
    exit('Invalid attachment ID');
}

$stmt = $conn->prepare("
    SELECT a.*, m.is_deleted
    FROM `chat_attachments` a
    INNER JOIN `chat_messages` m ON m.id = a.message_id
    WHERE a.id = ?
    LIMIT 1
");
$stmt->bind_param('i', $attId);
$stmt->execute();
$att = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$att || !empty($att['is_deleted'])) {
    http_response_code(404);
    exit('Attachment not found');
}

// Strict membership check
if (!ChatService::getMembership($conn, (int)$att['conversation_id'], $userId)) {
    http_response_code(403);
    exit('Access denied');
}

$relPath  = str_replace(['..', '\\'], ['', '/'], (string)($att['storage_path'] ?? ''));
$fullPath = ChatService::ATTACHMENT_DIR . '/' . ltrim($relPath, '/');

if ($relPath === '' || !is_file($fullPath)) {
    http_response_code(404);
    exit('Attachment file unavailable');
}

$mime     = (string)($att['mime_type'] ?: 'application/octet-stream');
$filename = str_replace(["\r", "\n", '"'], '', basename((string)$att['original_name'] ?: 'attachment.bin'));
$isSafeInline = $wantInline && in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'], true);

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

while (ob_get_level() > 0) {
    @ob_end_clean();
}

header('X-Content-Type-Options: nosniff');
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($fullPath));
header('Cache-Control: private, max-age=3600');
header('Content-Disposition: ' . ($isSafeInline ? 'inline' : 'attachment') . '; filename="' . $filename . '"');

readfile($fullPath);
exit;
