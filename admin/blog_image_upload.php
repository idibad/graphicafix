<?php
/**
 * admin/blog_image_upload.php
 * Authenticated JSON endpoint for uploading inline images inside blog articles
 * and listing recently uploaded blog media.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/blog_helper.php';

// ── Authentication & RBAC ────────────────────────────────────────────────────
if (empty($_SESSION['username']) || !$conn) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Session expired. Please log in again.']);
    exit;
}

$stmt = $conn->prepare("SELECT user_id, role, status FROM users WHERE username = ? LIMIT 1");
if (!$stmt) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Database error.']);
    exit;
}
$stmt->bind_param("s", $_SESSION['username']);
$stmt->execute();
$u = $stmt->get_result()->fetch_assoc();
$stmt->close();

$role = strtolower((string)($u['role'] ?? ''));
$status = strtolower(trim((string)($u['status'] ?? 'active')));
$allowed_roles = ['super_admin', 'superadmin', 'admin', 'manager'];

if (!$u || $status !== 'active' || !in_array($role, $allowed_roles, true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'You do not have permission to upload blog images.']);
    exit;
}

// ── GET: List recent uploaded blog images ────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'list') {
    $rootDir = dirname(__DIR__);
    $dirs = ['uploads/blogs/inline', 'uploads/blogs'];
    $files = [];
    $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    foreach ($dirs as $relDir) {
        $absDir = $rootDir . '/' . $relDir;
        if (!is_dir($absDir)) continue;
        $entries = @scandir($absDir);
        if (!$entries) continue;
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $full = $absDir . '/' . $entry;
            if (!is_file($full)) continue;
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (!in_array($ext, $allowedExts, true)) continue;
            $relPath = $relDir . '/' . $entry;
            $files[] = [
                'name'  => $entry,
                'path'  => $relPath,
                'url'   => gfx_blog_image_url($relPath),
                'mtime' => @filemtime($full) ?: 0,
            ];
        }
    }

    usort($files, static function ($a, $b) {
        return $b['mtime'] <=> $a['mtime'];
    });
    $files = array_slice($files, 0, 24);

    echo json_encode(['success' => true, 'images' => $files]);
    exit;
}

// ── POST: Upload an inline image ─────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
    exit;
}

$sessionToken = $_SESSION['blog_csrf_token'] ?? '';
$reqToken = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if ($sessionToken !== '' && !hash_equals($sessionToken, (string)$reqToken)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid security token. Please refresh the page.']);
    exit;
}

if (empty($_FILES['image'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'No image file received.']);
    exit;
}

$altText = trim((string)($_POST['alt'] ?? ''));
$caption = trim((string)($_POST['caption'] ?? ''));
$result = gfx_blog_handle_image_upload($_FILES['image'], 'blogs/inline', $altText);

if (!$result['success']) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $result['error']]);
    exit;
}

echo json_encode([
    'success' => true,
    'url'     => $result['url'],
    'path'    => $result['path'],
    'alt'     => $altText,
    'caption' => $caption,
    'width'   => $result['width'] ?? 0,
    'height'  => $result['height'] ?? 0,
]);
