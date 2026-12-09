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
$wantThumb  = $wantInline && !empty($_GET['thumb']);
$wantView   = $wantInline && !$wantThumb && !empty($_GET['view']);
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
$baseDir  = realpath(ChatService::ATTACHMENT_DIR);
$fullPath = ($baseDir !== false && $relPath !== '') ? realpath($baseDir . DIRECTORY_SEPARATOR . ltrim($relPath, '/')) : false;

if ($fullPath === false || !str_starts_with($fullPath, $baseDir . DIRECTORY_SEPARATOR) || !is_file($fullPath)) {
    http_response_code(404);
    exit('Attachment file unavailable');
}

$mime = strtolower(trim((string)($att['mime_type'] ?: 'application/octet-stream')));
if (preg_match('/[\r\n]/', $mime) || $mime === '') {
    $mime = 'application/octet-stream';
}

$rawName   = basename(str_replace('\\', '/', (string)($att['original_name'] ?: 'attachment.bin')));
$rawName   = preg_replace('/[\x00-\x1F\x7F]/u', '', $rawName) ?: 'attachment.bin';
$asciiName = preg_replace('/[^a-zA-Z0-9._\- ]/', '_', $rawName);
$asciiName = trim(str_replace('"', '', (string)$asciiName)) ?: 'attachment.bin';
$utf8Name  = rawurlencode($rawName);

// Strict inline allowlist: ONLY safe raster images, browser-native video/audio, and PDF.
// SVG, HTML, XML, ZIP, Office, PSD, AI, fonts, etc. are ALWAYS forced to attachment download.
$safeInlineMimes = [
    'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'image/avif',
    'application/pdf',
    'video/mp4', 'video/webm',
    'audio/mpeg', 'audio/wav', 'audio/ogg', 'audio/mp4', 'audio/webm',
];
$isSafeInline = $wantInline && in_array($mime, $safeInlineMimes, true);
$isStreamMedia = $isSafeInline && (str_starts_with($mime, 'video/') || str_starts_with($mime, 'audio/'));

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// Serve cached optimized WebP thumbnail (520px) or fast Lightbox view (1600px) when requested
$servePath = $fullPath;
$serveMime = $mime;
$variantTag = 'orig';
if ($isSafeInline && !empty($att['is_image']) && ($wantThumb || $wantView)) {
    $variantName = $wantThumb ? 'thumb' : 'view';
    $variant = ChatImageOptimizer::getOrCreateVariant(
        $fullPath,
        $mime,
        $attId,
        $variantName,
        ChatService::THUMB_CACHE_DIR
    );
    if ($variant && is_file($variant['path'])) {
        $servePath  = $variant['path'];
        $serveMime  = $variant['mime'];
        $variantTag = $variantName;
    }
}

while (ob_get_level() > 0) {
    @ob_end_clean();
}

$fileSize = (int)filesize($servePath);
$mtime    = (int)@filemtime($servePath);
$etag     = '"' . md5($attId . ':' . $variantTag . ':' . $mtime . ':' . $fileSize) . '"';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
if ($isSafeInline && $serveMime === 'application/pdf') {
    header("Content-Security-Policy: default-src 'none'; object-src 'self'; style-src 'unsafe-inline';");
} else {
    header("Content-Security-Policy: default-src 'none'; media-src 'self'; img-src 'self'; sandbox;");
}
header('Content-Type: ' . $serveMime);
header('Cache-Control: private, max-age=604800, immutable');
header('ETag: ' . $etag);
if ($mtime > 0) {
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
}

// Fast 304 Not Modified response for repeat views (switching channels, scrolling history)
$ifNoneMatch = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
if ($ifNoneMatch !== '' && ($ifNoneMatch === $etag || $ifNoneMatch === 'W/' . $etag)) {
    http_response_code(304);
    exit;
}

header('Content-Disposition: ' . ($isSafeInline ? 'inline' : 'attachment') . '; filename="' . $asciiName . "\"; filename*=UTF-8''" . $utf8Name);

// Support HTTP Range requests for smooth HTML5 video/audio seeking
if ($isStreamMedia && $fileSize > 0) {
    header('Accept-Ranges: bytes');
    if (!empty($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', (string)$_SERVER['HTTP_RANGE'], $m)) {
        $start = ($m[1] !== '') ? (int)$m[1] : 0;
        $end   = ($m[2] !== '') ? (int)$m[2] : ($fileSize - 1);
        if ($start > $end || $start >= $fileSize) {
            http_response_code(416);
            header("Content-Range: bytes */{$fileSize}");
            exit;
        }
        $end = min($end, $fileSize - 1);
        $len = ($end - $start) + 1;
        http_response_code(206);
        header("Content-Range: bytes {$start}-{$end}/{$fileSize}");
        header('Content-Length: ' . $len);

        $fp = fopen($servePath, 'rb');
        if ($fp) {
            fseek($fp, $start);
            $remaining = $len;
            while ($remaining > 0 && !feof($fp)) {
                $chunk = fread($fp, min(65536, $remaining));
                if ($chunk === false) break;
                echo $chunk;
                $remaining -= strlen($chunk);
            }
            fclose($fp);
        }
        exit;
    }
}

header('Content-Length: ' . $fileSize);
readfile($servePath);
exit;
