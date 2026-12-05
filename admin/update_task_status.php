<?php
// admin/update_task_status.php
if (session_status() === PHP_SESSION_NONE) session_start();

require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/task_delay_helper.php';

header('Content-Type: application/json');

// Auth check
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized: Please log in']);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'POST method required']);
    exit;
}
gfx_require_csrf(true);

$user_id = intval($_SESSION['user_id']);
$u_stmt = $conn->prepare("SELECT role, status FROM users WHERE user_id = ? LIMIT 1");
$u_stmt->bind_param("i", $user_id);
$u_stmt->execute();
$u_row = $u_stmt->get_result()->fetch_assoc();
$u_stmt->close();
if (!$u_row || strtolower(trim($u_row['status'] ?? 'active')) !== 'active') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Account inactive']);
    exit;
}
$role = strtolower(trim($u_row['role'] ?? ''));
$_SESSION['role'] = $role;

$is_admin = gfx_can_edit_task($role);

if (isset($_POST['id'], $_POST['status'])) {
    $task_id = intval($_POST['id']);
    $status = trim($_POST['status']);
    $allowed_statuses = ['Pending', 'In Progress', 'In Review', 'Completed', 'Cancelled'];
    if (!in_array($status, $allowed_statuses, true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid task status']);
        exit;
    }

    // Verify ownership/permissions
    $check = $conn->prepare("SELECT id, created_by, assigned_to, project_id FROM tasks WHERE id = ?");
    $check->bind_param("i", $task_id);
    $check->execute();
    $t = $check->get_result()->fetch_assoc();

    $is_member = ($t && ($t['assigned_to'] == $user_id || $t['created_by'] == $user_id || isUserAssignedToTask($conn, $task_id, $user_id)));
    if (!$t || (!$is_admin && !$is_member)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Unauthorized: You do not have permission to modify this task']);
        exit;
    }

    // Restrict 'Completed' and 'Cancelled' status to Super Admins, Admins, PMs, and Managers
    if ($status === 'Completed' && !gfx_can_complete_task($role)) {
        http_response_code(403);
        echo json_encode([
            'success' => false, 
            'message' => 'Restricted: Only Super Admins, Admins, or Project Managers can approve and mark a task as Completed. Please submit your task for "In Review" for manager verification.'
        ]);
        exit;
    }
    if ($status === 'Cancelled' && !gfx_can_cancel_task($role)) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'message' => 'Restricted: Only Super Admins, Admins, Managers, or Project Managers can cancel tasks.'
        ]);
        exit;
    }

    $stmt = $conn->prepare("UPDATE tasks SET status = ?, updated_at = NOW() WHERE id = ?");
    $stmt->bind_param("si", $status, $task_id);

    if ($stmt->execute()) {
        // Record completion / review timestamp and sync delay deductions
        if (function_exists('recordTaskStatusTimestamp')) {
            recordTaskStatusTimestamp($conn, $task_id, $status);
        }

        if (in_array($status, ['In Review', 'Completed'])) {
            require_once __DIR__ . '/../core/notification_mailer.php';
            if (function_exists('notifyTaskStatusChanged')) {
                notifyTaskStatusChanged($conn, $task_id, $status, $user_id);
            }
        }

        echo json_encode([
            'success' => true,
            'message' => "Updated task status to {$status}",
            'task_id' => $task_id,
            'status' => $status
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => "Database error: " . $conn->error]);
    }
} else {
    echo json_encode(['success' => false, 'message' => 'Invalid request parameters']);
}
?>
