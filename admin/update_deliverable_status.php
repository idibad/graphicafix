<?php
require_once __DIR__ . '/../core/config.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Verify role access against DB (not just session)
$uid = (int)($_SESSION['user_id'] ?? 0);
if (!$uid) {
    http_response_code(401);
    echo "Unauthorized";
    exit;
}

$u_st = $conn->prepare("SELECT role, status FROM users WHERE user_id = ? LIMIT 1");
$u_st->bind_param("i", $uid);
$u_st->execute();
$u_row = $u_st->get_result()->fetch_assoc();
$u_st->close();

if (!$u_row || strtolower(trim($u_row['status'] ?? '')) === 'deactivated' || !gfx_can_manage_projects($u_row['role'] ?? '')) {
    http_response_code(403);
    echo "Unauthorized";
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo "Method Not Allowed";
    exit;
}

gfx_require_csrf(true);

if (isset($_POST['id'], $_POST['status'])) {
    $id = intval($_POST['id']);
    $status = trim($_POST['status']);
    
    $allowed = ['pending', 'in progress', 'completed'];
    if (in_array($status, $allowed, true)) {
        $stmt = $conn->prepare("UPDATE project_deliverables SET status = ?, updated_at = NOW() WHERE id = ?");
        $stmt->bind_param("si", $status, $id);
        
        if ($stmt->execute()) {
            echo "Success";
        } else {
            http_response_code(500);
            echo "Failed to update status";
        }
        $stmt->close();
    } else {
        http_response_code(400);
        echo "Invalid status value";
    }
} else {
    http_response_code(400);
    echo "Bad request";
}
?>
