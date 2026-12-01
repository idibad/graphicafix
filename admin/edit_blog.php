<?php
include 'dashboard_header.php';
require_once __DIR__ . '/../core/blog_helper.php';

$allowed_roles = ['super_admin', 'superadmin', 'admin', 'manager'];
if (!in_array($role, $allowed_roles, true)) {
    header("Location: index.php?error=unauthorized");
    exit;
}

ensure_blog_schema($conn);

$id = isset($_GET['id']) ? intval($_GET['id']) : 0;
if ($id <= 0) {
    header("Location: manage_blogs.php");
    exit;
}

if (empty($_SESSION['blog_csrf_token'])) {
    $_SESSION['blog_csrf_token'] = bin2hex(random_bytes(24));
}
$csrf_token = $_SESSION['blog_csrf_token'];

$stmt = $conn->prepare("SELECT * FROM blogs WHERE id = ? LIMIT 1");
$stmt->bind_param("i", $id);
$stmt->execute();
$blog = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$blog) {
    header("Location: manage_blogs.php");
    exit;
}

$categories = gfx_blog_categories();
if (!empty($blog['category']) && !in_array($blog['category'], $categories, true)) {
    $categories[] = $blog['category'];
}
$author_options = [];
$ao_res = $conn->query("SELECT user_id, name FROM users WHERE LOWER(TRIM(COALESCE(status, 'active'))) = 'active' AND role NOT IN ('student', 'client', 'client_sub') ORDER BY name ASC");
if ($ao_res) {
    while ($r = $ao_res->fetch_assoc()) { $author_options[] = $r; }
}

$is_edit = true;
$error   = '';
$success = (isset($_GET['created']) && $_GET['created'] === '1')
    ? 'Article created successfully!'
    : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $req_token = (string)($_POST['csrf_token'] ?? '');

    $title        = trim((string)($_POST['title'] ?? ''));
    $raw_slug     = trim((string)($_POST['slug'] ?? $blog['slug']));
    $category     = trim((string)($_POST['category'] ?? $blog['category']));
    $excerpt      = trim((string)($_POST['excerpt'] ?? ''));
    $raw_content  = (string)($_POST['content'] ?? '');
    $content      = gfx_blog_sanitize_html($raw_content);
    $status       = ($_POST['status'] ?? '') === 'published' ? 'published' : 'draft';
    $image_alt    = trim((string)($_POST['image_alt'] ?? ''));
    $meta_title   = trim((string)($_POST['meta_title'] ?? ''));
    $meta_desc    = trim((string)($_POST['meta_description'] ?? ''));
    $meta_keys    = trim((string)($_POST['meta_keywords'] ?? ''));
    $tags         = trim((string)($_POST['tags'] ?? ''));
    $author_id    = intval($_POST['author_id'] ?? ($blog['author_id'] ?? $user_id));
    if ($author_id <= 0) $author_id = intval($user_id);
    $author_name  = trim((string)($_POST['author_name'] ?? ''));
    $is_featured  = !empty($_POST['is_featured']) ? 1 : 0;
    $remove_cover = ($_POST['remove_cover_image'] ?? '0') === '1';

    $image_path = $remove_cover ? '' : (string)($blog['image'] ?? '');

    if (!hash_equals($csrf_token, $req_token)) {
        $error = 'Invalid security token. Please refresh and try again.';
    } elseif ($title === '' || (trim(strip_tags($content)) === '' && stripos($content, '<img') === false)) {
        $error = 'Article title and content are required.';
    } else {
        $slug = gfx_blog_unique_slug($conn, $raw_slug !== '' ? $raw_slug : $title, $id);
        $reading_time = gfx_blog_reading_time($content);

        if (isset($_FILES['image']) && ($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $upload = gfx_blog_handle_image_upload($_FILES['image'], 'blogs', $image_alt !== '' ? $image_alt : $slug);
            if (!$upload['success']) {
                $error = $upload['error'];
            } else {
                $image_path = $upload['path'];
            }
        }

        if ($error === '') {
            if ($excerpt === '') {
                $excerpt = gfx_blog_excerpt('', $content, 160);
            }

            $published_at = $blog['published_at'] ?? null;
            if ($status === 'published' && empty($published_at)) {
                $published_at = date('Y-m-d H:i:s');
            }

            $stmt = $conn->prepare("
                UPDATE blogs
                SET title = ?, slug = ?, category = ?, excerpt = ?, content = ?, image = ?, image_alt = ?,
                    meta_title = ?, meta_description = ?, meta_keywords = ?, tags = ?, reading_time = ?,
                    is_featured = ?, author_id = ?, author_name = ?, status = ?, published_at = ?, updated_at = NOW()
                WHERE id = ?
            ");
            if ($stmt) {
                $stmt->bind_param(
                    "sssssssssssiiisssi",
                    $title,
                    $slug,
                    $category,
                    $excerpt,
                    $content,
                    $image_path,
                    $image_alt,
                    $meta_title,
                    $meta_desc,
                    $meta_keys,
                    $tags,
                    $reading_time,
                    $is_featured,
                    $author_id,
                    $author_name,
                    $status,
                    $published_at,
                    $id
                );
                if ($stmt->execute()) {
                    $success = 'Article updated successfully!';
                } else {
                    $error = 'Database error: ' . $stmt->error;
                }
                $stmt->close();
            } else {
                $error = 'Database error: ' . $conn->error;
            }
        }
    }

    // Refresh working array so form always reflects latest state
    $blog = array_merge($blog, [
        'title'            => $title,
        'slug'             => isset($slug) ? $slug : $raw_slug,
        'category'         => $category,
        'excerpt'          => $excerpt,
        'content'          => $content,
        'image'            => $image_path,
        'image_alt'        => $image_alt,
        'meta_title'       => $meta_title,
        'meta_description' => $meta_desc,
        'meta_keywords'    => $meta_keys,
        'tags'             => $tags,
        'author_id'        => $author_id,
        'author_name'      => $author_name,
        'is_featured'      => $is_featured,
        'status'           => $status,
        'published_at'     => $published_at ?? ($blog['published_at'] ?? null),
    ]);
}

include __DIR__ . '/_blog_editor_form.php';
include 'dashboard_footer.php';
