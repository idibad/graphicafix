<?php
// ── AJAX handler — must be BEFORE any HTML output ─────────────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['ajax_action'])) {
    ob_start();
    include('dashboard_header.php');
    while (ob_get_level() > 0) ob_end_clean();

    $user_id   = intval($_SESSION['user_id'] ?? 0);
    $user_role = strtolower($_SESSION['role'] ?? $role ?? '');
    require_once __DIR__ . '/../core/task_delay_helper.php';
    $is_admin  = canUserCreateTask($user_role);
    $action    = $_POST['ajax_action'];
    $task_id   = intval($_POST['task_id'] ?? 0);

    header('Content-Type: application/json');

    if (!$user_id) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Unauthorized']); exit;
    }
    gfx_require_csrf(true);

    if ($task_id > 0) {
        $check = $conn->prepare("SELECT id, created_by, assigned_to FROM tasks WHERE id=?");
        $check->bind_param("i", $task_id);
        $check->execute();
        $t = $check->get_result()->fetch_assoc();

        $is_member = ($t && ($t['assigned_to'] == $user_id || $t['created_by'] == $user_id || isUserAssignedToTask($conn, $task_id, $user_id)));
        if (!$t || (!$is_admin && !$is_member)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Unauthorized']); exit;
        }
    }

    if ($action === 'update_status') {
        $new_status = $_POST['status'] ?? '';
        $allowed = ['Pending', 'In Progress', 'In Review', 'Completed', 'Cancelled'];
        if (!in_array($new_status, $allowed, true)) {
            echo json_encode(['success' => false, 'message' => 'Invalid status']); exit;
        }
        if ($new_status === 'Completed' && !gfx_can_complete_task($user_role)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Restricted: Only Super Admins, Admins, or Project Managers can mark tasks as Completed. Please submit for "In Review".']); exit;
        }
        if ($new_status === 'Cancelled' && !gfx_can_cancel_task($user_role)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Restricted: Only Super Admins, Admins, Managers, or Project Managers can cancel tasks.']); exit;
        }
        $stmt = $conn->prepare("UPDATE tasks SET status=?, updated_at=NOW() WHERE id=?");
        $stmt->bind_param("si", $new_status, $task_id);
        $stmt->execute();
        if (file_exists(__DIR__ . '/../core/task_delay_helper.php')) {
            require_once __DIR__ . '/../core/task_delay_helper.php';
            if (function_exists('recordTaskStatusTimestamp')) {
                recordTaskStatusTimestamp($conn, $task_id, $new_status);
            }
        }
        if (function_exists('logActivity')) {
            logActivity($conn, 'update_task_status', "Updated task #$task_id status to '$new_status'", 'task', $task_id);
        }
        if (in_array($new_status, ['In Review', 'Completed']) && file_exists(__DIR__ . '/../core/notification_mailer.php')) {
            require_once __DIR__ . '/../core/notification_mailer.php';
            if (function_exists('notifyTaskStatusChanged')) notifyTaskStatusChanged($conn, $task_id, $new_status, $user_id);
        }
        echo json_encode(['success' => true, 'message' => 'Status updated']);
        exit;

    } elseif ($action === 'delete_task') {
        if (!gfx_can_delete_task($user_role)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Restricted: Only Super Admins, Admins, or Project Managers can delete tasks.']); exit;
        }
        if (($_POST['confirm_delete'] ?? '') !== '1') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Deletion confirmation required.']); exit;
        }
        $stmt = $conn->prepare("DELETE FROM tasks WHERE id=?");
        $stmt->bind_param("i", $task_id);
        $stmt->execute();
        if (function_exists('logActivity')) {
            logActivity($conn, 'delete_task', "Deleted task #$task_id", 'task', $task_id);
        }
        echo json_encode(['success' => true, 'message' => 'Task deleted']);
        exit;

    } elseif ($action === 'create_task') {
        if (!canUserCreateTask($user_role)) {
            echo json_encode(['success' => false, 'message' => 'Restricted: Only Super Admins, Admins, and Project Managers can create tasks.']);
            exit;
        }

        $title           = trim($_POST['title'] ?? '');
        $description     = trim($_POST['description'] ?? '');
        $priority        = $_POST['priority'] ?? 'Medium';
        $status          = $_POST['status'] ?? 'Pending';
        $due_date        = !empty($_POST['due_date']) ? $_POST['due_date'] : date('Y-m-d', strtotime('+3 days'));
        $assignee_ids    = parseAssigneeIdsInput($_POST['assignees'] ?? null, intval($_POST['assigned_to'] ?? 0) ?: $user_id);
        $assigned_to     = !empty($assignee_ids) ? $assignee_ids[0] : $user_id;
        $project_id      = intval($_POST['project_id'] ?? 0) ?: null;
        $task_type       = trim($_POST['task_type'] ?? 'Design');
        $estimated_hours = floatval($_POST['estimated_hours'] ?? 0);
        $logged_hours    = floatval($_POST['logged_hours'] ?? 0);

        if (empty($title)) {
            echo json_encode(['success' => false, 'message' => 'Task title is required']); exit;
        }
        $allowed = ['Pending', 'In Progress', 'In Review', 'Completed', 'Cancelled'];
        if (!in_array($status, $allowed)) $status = 'Pending';

        $stmt = $conn->prepare("INSERT INTO tasks (title, description, priority, status, due_date, assigned_to, project_id, task_type, estimated_hours, logged_hours, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
        $stmt->bind_param("sssssiisddi", $title, $description, $priority, $status, $due_date, $assigned_to, $project_id, $task_type, $estimated_hours, $logged_hours, $user_id);
        
        if ($stmt->execute()) {
            $new_id = $conn->insert_id;
            $sync_res = syncTaskAssignees($conn, $new_id, $assignee_ids, $user_id);
            if (function_exists('logActivity')) {
                logActivity($conn, 'create_task', "Created task: '$title'", 'task', $new_id);
            }
            $notify_ids = array_values(array_filter($sync_res['all_ids'], function($id) use ($user_id) { return $id != $user_id; }));
            if (!empty($notify_ids) && file_exists(__DIR__ . '/../core/notification_mailer.php')) {
                require_once __DIR__ . '/../core/notification_mailer.php';
                if (function_exists('notifyTaskAssigned')) notifyTaskAssigned($conn, $new_id, $notify_ids);
            }
            echo json_encode(['success' => true, 'task_id' => $new_id, 'is_group' => $sync_res['is_group'], 'message' => $sync_res['is_group'] ? ('Grouped task created with ' . count($sync_res['all_ids']) . ' members') : 'Task created successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => $conn->error]);
        }
        exit;

    } elseif ($action === 'get_task') {
        if (!$task_id || !$t) {
            echo json_encode(['success' => false, 'message' => 'Task not found']); exit;
        }
        $stmt = $conn->prepare("SELECT * FROM tasks WHERE id=?");
        $stmt->bind_param("i", $task_id);
        $stmt->execute();
        $task_data = $stmt->get_result()->fetch_assoc();
        $t_assignees = getTaskAssignees($conn, $task_id);
        $t_assignee_ids = array_map(function($m) { return intval($m['user_id']); }, $t_assignees);
        echo json_encode(['success' => true, 'task' => $task_data, 'assignees' => $t_assignees, 'assignee_ids' => $t_assignee_ids]);
        exit;

    } elseif ($action === 'edit_task') {
        if (!$task_id || !$t) {
            echo json_encode(['success' => false, 'message' => 'Task not found']); exit;
        }
        if (!gfx_can_edit_task($user_role)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Restricted: Only Super Admins, Admins, Managers, and Project Managers can edit task options.']); exit;
        }

        $title           = trim($_POST['title'] ?? '');
        $description     = trim($_POST['description'] ?? '');
        $priority        = in_array($_POST['priority'] ?? '', ['Low', 'Medium', 'High'], true) ? $_POST['priority'] : 'Medium';
        $status          = $_POST['status'] ?? 'Pending';
        $due_date        = gfx_sanitize_date($_POST['due_date'] ?? '', date('Y-m-d'));
        $assignee_ids    = parseAssigneeIdsInput($_POST['assignees'] ?? null, intval($_POST['assigned_to'] ?? 0) ?: $user_id);
        $assigned_to     = !empty($assignee_ids) ? $assignee_ids[0] : $user_id;
        $project_id      = intval($_POST['project_id'] ?? 0) ?: null;
        $task_type       = trim($_POST['task_type'] ?? 'Design');
        $estimated_hours = max(0, floatval($_POST['estimated_hours'] ?? 0));
        $logged_hours    = max(0, floatval($_POST['logged_hours'] ?? 0));

        if (empty($title)) {
            echo json_encode(['success' => false, 'message' => 'Task title is required']); exit;
        }

        $allowed_status = ['Pending', 'In Progress', 'In Review', 'Completed', 'Cancelled'];
        if (!in_array($status, $allowed_status, true)) $status = 'Pending';

        if ($status === 'Completed' && !gfx_can_complete_task($user_role)) {
            $status = 'In Review';
        }
        if ($status === 'Cancelled' && !gfx_can_cancel_task($user_role)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Restricted: Only Super Admins, Admins, Managers, or Project Managers can cancel tasks.']); exit;
        }

        $stmt = $conn->prepare("UPDATE tasks SET title=?, description=?, priority=?, status=?, due_date=?, project_id=?, task_type=?, estimated_hours=?, logged_hours=?, updated_at=NOW() WHERE id=?");
        $stmt->bind_param("sssssisddi", $title, $description, $priority, $status, $due_date, $project_id, $task_type, $estimated_hours, $logged_hours, $task_id);
        
        if ($stmt->execute()) {
            $sync_res = syncTaskAssignees($conn, $task_id, $assignee_ids, $user_id);
            $added_notify = array_values(array_filter($sync_res['added_ids'], function($id) use ($user_id) { return $id != $user_id; }));
            if (!empty($added_notify) && file_exists(__DIR__ . '/../core/notification_mailer.php')) {
                require_once __DIR__ . '/../core/notification_mailer.php';
                if (function_exists('notifyTaskAssigned')) notifyTaskAssigned($conn, $task_id, $added_notify);
            }
            if (file_exists(__DIR__ . '/../core/task_delay_helper.php')) {
                require_once __DIR__ . '/../core/task_delay_helper.php';
                if (function_exists('recordTaskStatusTimestamp')) {
                    recordTaskStatusTimestamp($conn, $task_id, $status);
                }
            }
            if (function_exists('logActivity')) {
                logActivity($conn, 'edit_task', "Updated task: '$title'", 'task', $task_id);
            }
            echo json_encode(['success' => true, 'is_group' => $sync_res['is_group'], 'message' => 'Task updated successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => $conn->error]);
        }
        exit;
    }
    echo json_encode(['success' => false, 'message' => 'Unknown action']);
    exit;
}

include('dashboard_header.php');

// Auth check
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php'); exit;
}

$user_id           = intval($_SESSION['user_id']);
$user_role         = strtolower($_SESSION['role'] ?? $role ?? '');
require_once __DIR__ . '/../core/task_delay_helper.php';
$can_create_task   = gfx_can_create_task($user_role);
$can_edit_task     = gfx_can_edit_task($user_role);
$can_delete_task   = gfx_can_delete_task($user_role);
$can_complete_task = gfx_can_complete_task($user_role);
$can_cancel_task   = gfx_can_cancel_task($user_role);
$is_admin          = $can_create_task;

// ── Build Base WHERE clause based on Role & Filters ───────────────────────────
$where_parts = [];
if (!$is_admin) {
    $where_parts[] = userTaskAccessSql($user_id, 't');
}

// Search Filter
$filter_q = trim($_GET['q'] ?? '');
if ($filter_q !== '') {
    $safe_q = $conn->real_escape_string($filter_q);
    $where_parts[] = "(t.title LIKE '%$safe_q%' OR t.description LIKE '%$safe_q%' OR t.task_type LIKE '%$safe_q%')";
}

// Assignee Filter (includes both lead and group members)
$filter_assignee = intval($_GET['assignee'] ?? 0);
if ($filter_assignee > 0) {
    $where_parts[] = assigneeFilterSql($filter_assignee, 't');
}

// Grouped Tasks Only Filter
$filter_grouped = intval($_GET['grouped'] ?? 0);
if ($filter_grouped === 1) {
    $where_parts[] = groupedTasksOnlySql('t');
}

// Priority Filter
$filter_priority = trim($_GET['priority'] ?? '');
if (in_array($filter_priority, ['Low', 'Medium', 'High'])) {
    $where_parts[] = "t.priority = '$filter_priority'";
}

// Project Filter
$filter_project = intval($_GET['project'] ?? 0);
if ($filter_project > 0) {
    $where_parts[] = "t.project_id = $filter_project";
}

$where_sql = !empty($where_parts) ? implode(' AND ', $where_parts) : "1=1";

// ── Tasks Query with details, comments count, and subtasks count ──────────────
$tasks_result = $conn->query("
    SELECT t.*, 
           u.name AS assignee_name, u.email AS assignee_email,
           p.project_name,
           (SELECT COUNT(*) FROM task_comments tc WHERE tc.task_id = t.id) AS comments_count,
           (SELECT COUNT(*) FROM task_subtasks ts WHERE ts.task_id = t.id) AS subtasks_count,
           (SELECT COUNT(*) FROM task_subtasks ts WHERE ts.task_id = t.id AND ts.status = 'Completed') AS subtasks_done
    FROM tasks t
    LEFT JOIN users u ON t.assigned_to = u.user_id
    LEFT JOIN projects p ON t.project_id = p.id
    WHERE $where_sql
    ORDER BY t.priority = 'High' DESC, t.due_date ASC, t.id DESC
");

// ── Define Canonical Columns matching reference image ─────────────────────────
$columns = [
    'Pending'     => ['title' => 'To-do',        'badge_class' => 'badge-todo',     'db_status' => 'Pending'],
    'In Progress' => ['title' => 'In Progress',  'badge_class' => 'badge-progress', 'db_status' => 'In Progress'],
    'In Review'   => ['title' => 'Review Ready', 'badge_class' => 'badge-review',   'db_status' => 'In Review'],
    'Completed'   => ['title' => 'Completed',    'badge_class' => 'badge-complete', 'db_status' => 'Completed']
];

$tasks_by_column = [
    'Pending'     => [],
    'In Progress' => [],
    'In Review'   => [],
    'Completed'   => [],
    'Cancelled'   => []
];

$all_tasks_list = [];

$raw_tasks = [];
while ($task = $tasks_result->fetch_assoc()) {
    $raw_tasks[] = $task;
}
$assignees_map = getAssigneesMapForTasks($conn, array_column($raw_tasks, 'id'));
$grouped_tasks_count = 0;
foreach ($raw_tasks as $task) {
    $t_assignees = $assignees_map[intval($task['id'])] ?? [];
    $task['assignees'] = $t_assignees;
    $task['is_group']  = count($t_assignees) > 1;
    $task['assignees_names'] = !empty($t_assignees)
        ? implode(', ', array_map(function($m) { return $m['name']; }, $t_assignees))
        : ($task['assignee_name'] ?: 'Unassigned');
    if ($task['is_group']) $grouped_tasks_count++;
    $s = $task['status'];
    if ($s === 'Pending Review') $s = 'In Review';
    if (!isset($tasks_by_column[$s])) $s = 'Pending';
    $tasks_by_column[$s][] = $task;
    $all_tasks_list[] = $task;
}

// ── Users list for assignment and filtering ───────────────────────────────────
$users_result = $conn->query("SELECT user_id AS id, name, username, role FROM users WHERE (status='active' OR status IS NULL) AND role != 'student' AND role NOT IN ('client', 'client_sub') ORDER BY name");
$users_list = [];
while ($u = $users_result->fetch_assoc()) {
    $users_list[] = $u;
}

// ── Projects list for project selector ────────────────────────────────────────
$projects_result = $conn->query("SELECT id, project_name FROM projects ORDER BY project_name ASC");
$projects_list = [];
if ($projects_result) {
    while ($pr = $projects_result->fetch_assoc()) {
        $projects_list[] = $pr;
    }
}

// ── Helpers ───────────────────────────────────────────────────────────────────
function formatDuration($hours) {
    if (!$hours || $hours <= 0) return '0h';
    $h = floor($hours);
    $m = round(($hours - $h) * 60);
    if ($h > 0 && $m > 0) return "{$h}h {$m}min";
    if ($h > 0) return "{$h}h";
    return "{$m}min";
}

function getTaskTypeBadge($type, $priority) {
    $t = strtolower(trim($type ?: ''));
    if (strpos($t, 'design') !== false || strpos($t, 'ui') !== false || strpos($t, 'ux') !== false) {
        return ['bg' => '#f3e8ff', 'color' => '#7e22ce', 'border' => '#e9d5ff', 'label' => $type ?: 'Design'];
    }
    if (strpos($t, 'dev') !== false || strpos($t, 'code') !== false || strpos($t, 'tech') !== false) {
        return ['bg' => '#e0f2fe', 'color' => '#0369a1', 'border' => '#bae6fd', 'label' => $type ?: 'Development'];
    }
    if (strpos($t, 'wireframe') !== false || strpos($t, 'flow') !== false) {
        return ['bg' => '#eef2ff', 'color' => '#4338ca', 'border' => '#c7d2fe', 'label' => $type ?: 'Wireframes'];
    }
    if (strpos($t, 'media') !== false || strpos($t, 'social') !== false || strpos($t, 'marketing') !== false) {
        return ['bg' => '#fef3c7', 'color' => '#b45309', 'border' => '#fde68a', 'label' => $type ?: 'Media'];
    }
    if (strpos($t, 'brand') !== false || strpos($t, 'identity') !== false) {
        return ['bg' => '#fce7f3', 'color' => '#be185d', 'border' => '#fbcfe8', 'label' => $type ?: 'Branding'];
    }
    if (strpos($t, 'infra') !== false || strpos($t, 'server') !== false || strpos($t, 'devops') !== false) {
        return ['bg' => '#ecfeff', 'color' => '#0e7490', 'border' => '#a5f3fc', 'label' => $type ?: 'Infrastructure'];
    }
    if (strpos($t, 'operation') !== false || strpos($t, 'qa') !== false) {
        return ['bg' => '#dcfce7', 'color' => '#15803d', 'border' => '#bbf7d0', 'label' => $type ?: 'Operations'];
    }

    if (strtolower($priority) === 'high') {
        return ['bg' => '#fee2e2', 'color' => '#b91c1c', 'border' => '#fecaca', 'label' => $type ?: 'High Priority'];
    } elseif (strtolower($priority) === 'medium') {
        return ['bg' => '#fef3c7', 'color' => '#b45309', 'border' => '#fde68a', 'label' => $type ?: 'Medium Priority'];
    }
    return ['bg' => '#f1f5f9', 'color' => '#475569', 'border' => '#e2e8f0', 'label' => $type ?: 'General'];
}

function getAvatarStyle($name) {
    $palettes = [
        ['bg' => '#024442', 'color' => '#ffffff'],
        ['bg' => '#4f46e5', 'color' => '#ffffff'],
        ['bg' => '#0284c7', 'color' => '#ffffff'],
        ['bg' => '#d97706', 'color' => '#ffffff'],
        ['bg' => '#db2777', 'color' => '#ffffff'],
        ['bg' => '#059669', 'color' => '#ffffff'],
        ['bg' => '#7c3aed', 'color' => '#ffffff'],
        ['bg' => '#475569', 'color' => '#ffffff'],
    ];
    $idx = abs(crc32($name ?: 'User')) % count($palettes);
    return $palettes[$idx];
}

function getUserInitials($name) {
    if (!$name) return 'U';
    $parts = explode(' ', trim($name));
    if (count($parts) >= 2) {
        return strtoupper(substr($parts[0], 0, 1) . substr($parts[1], 0, 1));
    }
    return strtoupper(substr($name, 0, 2));
}
?>

<style>
/* Critical Instant Render Guards */
.view-panel:not(.active) { display: none !important; }
#view-board { width: 100%; max-width: 100%; box-sizing: border-box !important; }

/* Desktop Grid (>= 992px) */
@media (min-width: 992px) {
    #view-board { overflow-x: hidden !important; }
    .kanban-grid-wrapper { display: grid !important; grid-template-columns: repeat(4, minmax(0, 1fr)) !important; gap: 14px !important; width: 100% !important; max-width: 100% !important; min-width: 0 !important; box-sizing: border-box !important; }
    .kanban-column { height: calc(100vh - 210px); min-height: 480px; max-height: 820px; overflow: hidden; display: flex; flex-direction: column; width: 100% !important; min-width: 0 !important; box-sizing: border-box !important; }
}

/* Tablet (769px to 991px) */
@media (min-width: 769px) and (max-width: 991px) {
    #view-board { overflow-x: auto !important; -webkit-overflow-scrolling: touch; }
    .kanban-grid-wrapper { display: grid !important; grid-template-columns: repeat(2, minmax(0, 1fr)) !important; gap: 12px !important; width: 100% !important; box-sizing: border-box !important; }
    .kanban-column { min-height: 440px; max-height: 680px; height: auto; display: flex; flex-direction: column; width: 100% !important; box-sizing: border-box !important; }
}

/* Mobile & Small Screens (<= 768px): App-Style Swipeable Deck with Snap Scroll */
@media (max-width: 768px) {
    #view-board { overflow-x: auto !important; -webkit-overflow-scrolling: touch !important; padding-bottom: 6px; }
    .kanban-grid-wrapper { display: flex !important; flex-direction: row !important; flex-wrap: nowrap !important; overflow-x: auto !important; scroll-snap-type: x mandatory !important; -webkit-overflow-scrolling: touch !important; gap: 12px !important; padding: 4px 2px 14px 2px !important; width: 100% !important; box-sizing: border-box !important; }
    .kanban-column { flex: 0 0 85vw !important; max-width: 330px !important; min-width: 275px !important; scroll-snap-align: center !important; height: calc(100vh - 235px) !important; min-height: 440px !important; max-height: 720px !important; display: flex; flex-direction: column; box-sizing: border-box !important; border-radius: 12px !important; }
}

.kanban-cards-list { flex: 1 1 auto; overflow-y: auto; overflow-x: hidden !important; width: 100% !important; box-sizing: border-box !important; }
.kanban-task-card { width: 100% !important; max-width: 100% !important; min-width: 0 !important; box-sizing: border-box !important; overflow: visible; }
.task-group-chip { display:inline-flex; align-items:center; gap:4px; background:#e6f4f2; color:#024442; border:1px solid #b5ded9; font-size:10.5px; font-weight:800; padding:2px 7px; border-radius:6px; white-space:nowrap; }
.task-group-chip i { font-size:9.5px; color:#024442 !important; }
.tm-picker-wrap { border:1px solid #dbe2ea; border-radius:10px; background:#f8fafc; padding:10px; }
.tm-selected-pills { display:flex; flex-wrap:wrap; gap:5px; margin-bottom:8px; min-height:24px; }
.tm-pill { display:inline-flex; align-items:center; gap:5px; background:#024442; color:#fff; padding:3px 9px; border-radius:14px; font-size:11.5px; font-weight:700; }
.tm-pill .tm-lead-tag { background:rgba(255,255,255,0.22); font-size:9.5px; padding:1px 5px; border-radius:6px; text-transform:uppercase; }
.tm-pill button { background:none; border:none; color:rgba(255,255,255,0.85); cursor:pointer; font-size:13px; line-height:1; padding:0; }
.tm-member-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(175px, 1fr)); gap:6px; max-height:165px; overflow-y:auto; margin-top:6px; }
.tm-member-opt { display:flex; align-items:center; gap:8px; padding:6px 8px; border-radius:8px; background:#fff; border:1.5px solid #e2e8f0; cursor:pointer; transition:all .14s ease; margin:0; }
.tm-member-opt input { display:none; }
.tm-member-opt:hover { border-color:#94a3b8; }
.tm-member-opt.selected { border-color:#024442; background:#eff9f7; }
.tm-member-opt strong { font-size:12px; color:#0f172a; display:block; line-height:1.2; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.tm-member-opt small { font-size:10.5px; color:#64748b; display:block; }
.tm-check { margin-left:auto; font-size:11px; color:#024442 !important; opacity:0; }
.tm-member-opt.selected .tm-check { opacity:1; }
</style>

<div class="height-100 workspace-wrapper">
    <!-- Top Control Bar -->
    <div class="workspace-header">
        <div class="header-left-col">
            <h1 class="workspace-title">Workspace</h1>
            
            <!-- View Mode Switcher -->
            <div class="view-switcher-tabs" role="tablist">
                <button type="button" class="tab-btn active" data-view="board">
                    <span class="active-dot"></span>
                    Board
                </button>
                <button type="button" class="tab-btn" data-view="list">
                    List
                </button>
                <button type="button" class="tab-btn" data-view="calendar">
                    Calendar
                </button>
                <button type="button" class="tab-btn" data-view="table">
                    Table
                </button>
            </div>
        </div>

        <div class="header-right-col">
            <!-- Grouped Tasks Quick Filter -->
            <a href="tasks.php<?= $filter_grouped ? '' : '?grouped=1' ?>" class="btn-ctrl-action <?= $filter_grouped ? 'active-filter' : '' ?>" style="text-decoration:none;" title="Show grouped multi-member tasks">
                <i class="fas fa-users"></i>
                <span>Grouped<?= $grouped_tasks_count > 0 ? ' (' . $grouped_tasks_count . ')' : '' ?></span>
            </a>

            <!-- Share button -->
            <button type="button" class="btn-ctrl-action" id="btnShareWorkspace" onclick="copyShareLink()">
                <i class="fas fa-share-alt"></i>
                <span>Share</span>
            </button>

            <!-- Filters Toggle button -->
            <button type="button" class="btn-ctrl-action <?= ($filter_q || $filter_assignee || $filter_priority || $filter_project) ? 'active-filter' : '' ?>" id="btnToggleFilters" onclick="toggleFilterBar()">
                <i class="fas fa-sliders-h"></i>
                <span>Filters <?= ($filter_q || $filter_assignee || $filter_priority || $filter_project) ? '&bull;' : '' ?></span>
            </button>

            <!-- Group by Selector -->
            <div class="dropdown d-inline-block">
                <button class="btn-ctrl-action dropdown-toggle" type="button" id="groupByDropdown" data-bs-toggle="dropdown" aria-expanded="false">
                    <span>Group by: Status</span>
                </button>
                <ul class="dropdown-menu dropdown-menu-end shadow-sm border-0" aria-labelledby="groupByDropdown">
                    <li><a class="dropdown-item active" href="tasks.php">Status (Default)</a></li>
                    <li><a class="dropdown-item" href="javascript:void(0)" onclick="switchGroupBy('priority')">Priority</a></li>
                    <li><a class="dropdown-item" href="javascript:void(0)" onclick="switchGroupBy('assignee')">Assignee</a></li>
                </ul>
            </div>

            <?php if ($can_create_task): ?>
            <!-- Bulk CSV Upload button -->
            <button type="button" class="btn-ctrl-action" onclick="openBulkCsvTasksModal('Pending')" title="Bulk upload tasks from a CSV file">
                <i class="fas fa-file-csv"></i>
                <span>Import CSV</span>
            </button>
            <!-- Primary Add Task button -->
            <button type="button" class="btn-primary-add" onclick="openAddTaskModal('Pending')">
                <i class="fas fa-plus"></i>
                <span>Add Task</span>
            </button>
            <?php endif; ?>
        </div>
    </div>

    <!-- Collapsible Filter Bar -->
    <div class="workspace-filter-bar <?= ($filter_q || $filter_assignee || $filter_priority || $filter_project) ? 'show' : '' ?>" id="filterBarContainer">
        <form method="GET" action="tasks.php" class="filter-form">
            <div class="filter-input-wrap search-box">
                <i class="fas fa-search"></i>
                <input type="text" name="q" value="<?= htmlspecialchars($filter_q) ?>" placeholder="Search tasks, titles, tags..." class="form-ctrl-compact" id="liveSearchInput">
            </div>

            <div class="filter-input-wrap">
                <select name="assignee" class="form-ctrl-compact" onchange="this.form.submit()">
                    <option value="">All Assignees</option>
                    <?php foreach ($users_list as $u): ?>
                    <option value="<?= $u['id'] ?>" <?= $filter_assignee == $u['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($u['name']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="filter-input-wrap">
                <select name="priority" class="form-ctrl-compact" onchange="this.form.submit()">
                    <option value="">All Priorities</option>
                    <option value="High" <?= $filter_priority === 'High' ? 'selected' : '' ?>>High Priority</option>
                    <option value="Medium" <?= $filter_priority === 'Medium' ? 'selected' : '' ?>>Medium Priority</option>
                    <option value="Low" <?= $filter_priority === 'Low' ? 'selected' : '' ?>>Low Priority</option>
                </select>
            </div>

            <?php if (!empty($projects_list)): ?>
            <div class="filter-input-wrap">
                <select name="project" class="form-ctrl-compact" onchange="this.form.submit()">
                    <option value="">All Projects</option>
                    <?php foreach ($projects_list as $p): ?>
                    <option value="<?= $p['id'] ?>" <?= $filter_project == $p['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($p['project_name']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>

            <?php if ($filter_q || $filter_assignee || $filter_priority || $filter_project): ?>
            <a href="tasks.php" class="btn-clear-filter" title="Reset all filters">
                <i class="fas fa-times"></i> Clear
            </a>
            <?php endif; ?>
        </form>
    </div>

    <!-- MAIN VIEWS CONTAINER -->
    <div class="workspace-main-views">

        <!-- 1. BOARD VIEW (Default) -->
        <div class="view-panel active" id="view-board">
            <!-- Mobile Column Navigation Bar -->
            <div class="mobile-kanban-nav d-md-none">
                <?php foreach ($columns as $status_key => $col_meta): 
                    $col_tasks = $tasks_by_column[$status_key] ?? [];
                    $task_count = count($col_tasks);
                ?>
                <button type="button" class="mobile-col-pill <?= $status_key === 'Pending' ? 'active' : '' ?>" data-col="<?= $status_key ?>" onclick="scrollToKanbanCol('<?= $status_key ?>')">
                    <?= htmlspecialchars($col_meta['title']) ?> <span class="badge-count" id="mobile-badge-count-<?= $status_key ?>"><?= $task_count ?></span>
                </button>
                <?php endforeach; ?>
            </div>

            <div class="kanban-grid-wrapper">
                <?php foreach ($columns as $status_key => $col_meta): 
                    $col_tasks = $tasks_by_column[$status_key] ?? [];
                    $task_count = count($col_tasks);
                ?>
                <div class="kanban-column" data-status="<?= $status_key ?>">
                    <!-- Column Header -->
                    <div class="column-header">
                        <div class="col-title-group">
                            <span class="col-title-text"><?= htmlspecialchars($col_meta['title']) ?></span>
                            <span class="col-counter-badge" id="badge-count-<?= $status_key ?>"><?= $task_count ?></span>
                        </div>
                        <div class="col-header-actions">
                            <?php if ($can_create_task): ?>
                            <button type="button" class="btn-col-action" title="Add task to <?= htmlspecialchars($col_meta['title']) ?>" onclick="openAddTaskModal('<?= $status_key ?>')">
                                <i class="fas fa-plus"></i>
                            </button>
                            <?php endif; ?>
                            <div class="dropdown d-inline-block">
                                <button type="button" class="btn-col-action" data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false">
                                    <i class="fas fa-ellipsis-h"></i>
                                </button>
                                <ul class="dropdown-menu dropdown-menu-end shadow-sm border-0">
                                    <?php if ($can_create_task): ?>
                                    <li><a class="dropdown-item" href="javascript:void(0)" onclick="openAddTaskModal('<?= $status_key ?>')">+ Add Task</a></li>
                                    <li><a class="dropdown-item" href="javascript:void(0)" onclick="openBulkCsvTasksModal('<?= $status_key ?>')"><i class="fas fa-file-csv me-1 text-muted"></i> Import CSV Here</a></li>
                                    <?php endif; ?>
                                    <li><a class="dropdown-item" href="javascript:void(0)" onclick="filterByColumnStatus('<?= $status_key ?>')">Focus this column</a></li>
                                </ul>
                            </div>
                        </div>
                    </div>

                    <!-- Column Cards Container (Droppable) -->
                    <div class="kanban-cards-list" data-status="<?= $status_key ?>">
                        <?php if ($task_count === 0): ?>
                        <!-- Empty State matching user screenshot -->
                        <div class="empty-column-box" data-empty-for="<?= $status_key ?>">
                            <div class="empty-icon-wrap">
                                <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="#94a3b8" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                                    <polyline points="14 2 14 8 20 8"></polyline>
                                    <line x1="16" y1="13" x2="8" y2="13"></line>
                                    <line x1="16" y1="17" x2="8" y2="17"></line>
                                    <polyline points="10 9 9 9 8 9"></polyline>
                                </svg>
                            </div>
                            <p class="empty-text">No tasks currently. Board is empty</p>
                            <?php if ($can_create_task): ?>
                            <button type="button" class="btn-create-task-empty" onclick="openAddTaskModal('<?= $status_key ?>')">
                                + Create Task
                            </button>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>

                        <?php foreach ($col_tasks as $task): 
                            $badge = getTaskTypeBadge($task['task_type'], $task['priority']);
                            $avatar = getAvatarStyle($task['assignee_name']);
                            $initials = getUserInitials($task['assignee_name']);
                            $is_overdue = (!empty($task['due_date']) && strtotime($task['due_date']) < strtotime(date('Y-m-d')) && !in_array($task['status'], ['Completed', 'In Review']));
                            $overdue_days = $is_overdue ? max(1, round((time() - strtotime($task['due_date'])) / 86400)) : 0;
                            $has_pending_ext = (!empty($task['extension_status']) && $task['extension_status'] === 'pending');
                            $est_str = ($task['estimated_hours'] > 0) ? formatDuration($task['estimated_hours']) : '3h';
                            $log_str = formatDuration($task['logged_hours']);
                        ?>
                        <div class="kanban-task-card" draggable="true" data-id="<?= $task['id'] ?>" data-status="<?= $status_key ?>">
                            <!-- Card Top: Tag + Group Badge + Assignee Avatar Stack -->
                            <div class="card-top-row">
                                <div style="display:flex; align-items:center; gap:5px; flex-wrap:wrap; min-width:0;">
                                    <span class="task-tag-chip" style="background: <?= $badge['bg'] ?>; color: <?= $badge['color'] ?>; border: 1px solid <?= $badge['border'] ?>;">
                                        <?= htmlspecialchars($badge['label']) ?>
                                    </span>
                                    <?php if (!empty($task['is_group'])): ?>
                                    <span class="task-group-chip" title="Grouped Task: <?= htmlspecialchars($task['assignees_names']) ?>">
                                        <i class="fas fa-users"></i> <?= count($task['assignees']) ?>
                                    </span>
                                    <?php endif; ?>
                                </div>

                                <div class="card-top-right">
                                    <?= renderTaskAvatarStackHtml($task['assignees'], 3, 26) ?>
                                    <div class="dropdown d-inline-block">
                                        <button type="button" class="btn-card-more" data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false" onclick="event.stopPropagation();">
                                            <i class="fas fa-ellipsis-v"></i>
                                        </button>
                                        <ul class="dropdown-menu dropdown-menu-end shadow-sm border-0">
                                            <?php if ($can_edit_task): ?>
                                            <li><a class="dropdown-item" href="javascript:void(0)" onclick="openEditTaskModal(<?= intval($task['id']) ?>)"><i class="fas fa-edit me-2 text-muted"></i> Edit Task</a></li>
                                            <?php endif; ?>
                                            <li><a class="dropdown-item" href="task_details.php?id=<?= intval($task['id']) ?>"><i class="fas fa-external-link-alt me-2 text-muted"></i> View Details</a></li>
                                            <li><hr class="dropdown-divider"></li>
                                            <li><h6 class="dropdown-header">Move to:</h6></li>
                                            <li><a class="dropdown-item" href="javascript:void(0)" onclick="quickMoveTask(<?= intval($task['id']) ?>, 'Pending')"><i class="fas fa-clipboard-list me-2 text-secondary"></i> To-do</a></li>
                                            <li><a class="dropdown-item" href="javascript:void(0)" onclick="quickMoveTask(<?= intval($task['id']) ?>, 'In Progress')"><i class="fas fa-bolt me-2 text-warning"></i> In Progress</a></li>
                                            <li><a class="dropdown-item" href="javascript:void(0)" onclick="quickMoveTask(<?= intval($task['id']) ?>, 'In Review')"><i class="fas fa-search me-2 text-info"></i> Review Ready</a></li>
                                            <?php if ($can_complete_task): ?>
                                            <li><a class="dropdown-item" href="javascript:void(0)" onclick="quickMoveTask(<?= intval($task['id']) ?>, 'Completed')"><i class="fas fa-check-circle me-2 text-success"></i> Completed</a></li>
                                            <?php else: ?>
                                            <li><span class="dropdown-item text-muted disabled" style="cursor:not-allowed;" title="Admin / PM approval required"><i class="fas fa-lock me-2 text-muted"></i> Completed (Admin/PM Only)</span></li>
                                            <?php endif; ?>
                                            <?php if ($can_delete_task): ?>
                                            <li><hr class="dropdown-divider"></li>
                                            <li><a class="dropdown-item text-danger" href="javascript:void(0)" onclick="deleteTask(<?= intval($task['id']) ?>)"><i class="fas fa-trash-alt me-2"></i> Delete</a></li>
                                            <?php endif; ?>
                                        </ul>
                                    </div>
                                </div>
                            </div>

                            <!-- Card Title -->
                            <a href="task_details.php?id=<?= $task['id'] ?>" class="task-title-text" onclick="event.stopPropagation();" title="View Task Details">
                                <?= htmlspecialchars($task['title']) ?>
                            </a>

                            <?php if (!empty($task['description'])): ?>
                            <div class="task-snippet-text">
                                <?= htmlspecialchars(mb_strimwidth($task['description'], 0, 75, '...')) ?>
                            </div>
                            <?php endif; ?>

                            <!-- Card Middle: Date + Estimated Duration -->
                            <div class="card-schedule-row">
                                <?php if ($has_pending_ext): ?>
                                    <span class="schedule-pill" style="background:#fffbeb; color:#d97706; border:1px solid #fde68a;" title="Extension requested: <?= htmlspecialchars($task['extension_requested_date']) ?>">
                                        <i class="fas fa-clock"></i>
                                        <span>Ext Pending</span>
                                    </span>
                                <?php else: ?>
                                    <span class="schedule-pill <?= $is_overdue ? 'overdue' : '' ?>" title="<?= $is_overdue ? 'Overdue by ' . $overdue_days . ' day(s)' : '' ?>">
                                        <i class="<?= $is_overdue ? 'fas fa-exclamation-triangle' : 'far fa-calendar-alt' ?>"></i>
                                        <span><?= !empty($task['due_date']) ? date('M d', strtotime($task['due_date'])) : 'No date' ?><?= $is_overdue ? " ({$overdue_days}d)" : '' ?></span>
                                    </span>
                                <?php endif; ?>
                                <span class="duration-pill">
                                    <i class="far fa-clock"></i>
                                    <span><?= $est_str ?></span>
                                </span>
                            </div>

                            <!-- Card Footer: Time Logged + Metrics -->
                            <div class="card-footer-row">
                                <div class="log-time-badge">
                                    <i class="fas fa-history"></i>
                                    <span>Log: <?= $log_str ?></span>
                                </div>

                                <div class="card-metrics-group">
                                    <?php if ($task['subtasks_count'] > 0): ?>
                                    <span class="metric-item" title="Subtasks completed">
                                        <i class="far fa-check-square"></i>
                                        <span><?= $task['subtasks_done'] ?>/<?= $task['subtasks_count'] ?></span>
                                    </span>
                                    <?php endif; ?>

                                    <span class="metric-item" title="Comments">
                                        <i class="far fa-comment-alt"></i>
                                        <span><?= intval($task['comments_count']) ?></span>
                                    </span>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- 2. LIST VIEW TAB -->
        <div class="view-panel" id="view-list" style="display: none;">
            <div class="modern-list-container">
                <div class="list-table-responsive">
                    <table class="modern-list-table">
                        <thead>
                            <tr>
                                <th style="width: 40px;"><input type="checkbox" id="selectAllCheckbox"></th>
                                <th>Task Title</th>
                                <th>Category</th>
                                <th>Project</th>
                                <th>Assignee</th>
                                <th>Due Date</th>
                                <th>Log / Est</th>
                                <th>Priority</th>
                                <th>Status</th>
                                <th style="text-align: right;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($all_tasks_list)): ?>
                            <tr>
                                <td colspan="10" class="text-center py-5 text-muted">
                                    <i class="far fa-clipboard fa-2x mb-3 d-block text-secondary"></i>
                                    No tasks match your active filters.
                                </td>
                            </tr>
                            <?php else: ?>
                            <?php foreach ($all_tasks_list as $t): 
                                $badge = getTaskTypeBadge($t['task_type'], $t['priority']);
                                $avatar = getAvatarStyle($t['assignee_name']);
                                $initials = getUserInitials($t['assignee_name']);
                                $is_overdue = (!empty($t['due_date']) && strtotime($t['due_date']) < strtotime(date('Y-m-d')) && !in_array($t['status'], ['Completed', 'In Review']));
                                $t_has_pending_ext = (!empty($t['extension_status']) && $t['extension_status'] === 'pending');
                                $t_overdue_days = $is_overdue ? max(1, round((time() - strtotime($t['due_date'])) / 86400)) : 0;
                            ?>
                            <tr class="list-row <?= $t['status'] === 'Completed' ? 'task-completed-row' : '' ?>" data-id="<?= $t['id'] ?>">
                                <td>
                                    <input type="checkbox" class="task-checkbox" <?= $t['status'] === 'Completed' ? 'checked' : '' ?> <?= !$is_admin ? 'disabled title="Only Super Admins, Admins, or PMs can approve and complete tasks"' : '' ?> onchange="quickToggleComplete(<?= $t['id'] ?>, this.checked)">
                                </td>
                                <td>
                                    <div class="list-task-title-cell">
                                        <a href="task_details.php?id=<?= $t['id'] ?>" class="list-title" style="text-decoration:none; color:inherit;" title="View Task Details">
                                            <?= htmlspecialchars($t['title']) ?>
                                        </a>
                                        <?php if (!empty($t['description'])): ?>
                                        <span class="list-desc-hint"><?= htmlspecialchars(mb_strimwidth($t['description'], 0, 50, '...')) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <span class="task-tag-chip" style="background: <?= $badge['bg'] ?>; color: <?= $badge['color'] ?>; border: 1px solid <?= $badge['border'] ?>;">
                                        <?= htmlspecialchars($badge['label']) ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="list-project-name"><?= htmlspecialchars($t['project_name'] ?: '—') ?></span>
                                </td>
                                <td>
                                    <div class="list-assignee-cell" style="gap:8px;">
                                        <?= renderTaskAvatarStackHtml($t['assignees'], 3, 24) ?>
                                        <span style="font-size:12.5px;" title="<?= htmlspecialchars($t['assignees_names']) ?>">
                                            <?php
                                            $a_cnt = count($t['assignees']);
                                            if ($a_cnt > 1) {
                                                echo htmlspecialchars($t['assignees'][0]['name']) . ' <span class="task-group-chip" style="margin-left:3px;">+' . ($a_cnt - 1) . '</span>';
                                            } else {
                                                echo htmlspecialchars($t['assignees_names']);
                                            }
                                            ?>
                                        </span>
                                    </div>
                                </td>
                                <td>
                                    <?php if ($t_has_pending_ext): ?>
                                        <span class="schedule-pill" style="background:#fffbeb; color:#d97706; border:1px solid #fde68a;" title="Extension requested">
                                            <i class="fas fa-clock"></i> Ext Pending
                                        </span>
                                    <?php else: ?>
                                        <span class="schedule-pill <?= $is_overdue ? 'overdue' : '' ?>" title="<?= $is_overdue ? "Overdue by {$t_overdue_days} day(s)" : '' ?>">
                                            <?= !empty($t['due_date']) ? date('M d, Y', strtotime($t['due_date'])) : '—' ?><?= $is_overdue ? " ({$t_overdue_days}d)" : '' ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="list-time-stats">
                                        <?= formatDuration($t['logged_hours']) ?> / <?= formatDuration($t['estimated_hours']) ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="priority-pill priority-<?= strtolower($t['priority'] ?: 'medium') ?>">
                                        <?= ucfirst($t['priority'] ?: 'Medium') ?>
                                    </span>
                                </td>
                                <td>
                                    <select class="status-select-inline" onchange="quickMoveTask(<?= $t['id'] ?>, this.value, this)">
                                        <option value="Pending" <?= $t['status'] === 'Pending' ? 'selected' : '' ?>>To-do</option>
                                        <option value="In Progress" <?= $t['status'] === 'In Progress' ? 'selected' : '' ?>>In Progress</option>
                                        <option value="In Review" <?= ($t['status'] === 'In Review' || $t['status'] === 'Pending Review') ? 'selected' : '' ?>>Review Ready</option>
                                        <?php if ($can_complete_task): ?>
                                        <option value="Completed" <?= $t['status'] === 'Completed' ? 'selected' : '' ?>>Completed</option>
                                        <?php else: ?>
                                        <option value="Completed" disabled <?= $t['status'] === 'Completed' ? 'selected' : '' ?>>Completed (Admin Only)</option>
                                        <?php endif; ?>
                                    </select>
                                </td>
                                <td style="text-align: right;">
                                    <?php if ($can_edit_task): ?>
                                    <button class="btn-table-action" onclick="openEditTaskModal(<?= intval($t['id']) ?>)" title="Edit">
                                        <i class="fas fa-edit"></i>
                                    </button>
                                    <?php endif; ?>
                                    <a href="task_details.php?id=<?= intval($t['id']) ?>" class="btn-table-action" title="Details">
                                        <i class="fas fa-external-link-alt"></i>
                                    </a>
                                    <?php if ($can_delete_task): ?>
                                    <button class="btn-table-action text-danger" onclick="deleteTask(<?= intval($t['id']) ?>)" title="Delete">
                                        <i class="fas fa-trash-alt"></i>
                                    </button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- 3. CALENDAR VIEW TAB -->
        <div class="view-panel" id="view-calendar" style="display: none;">
            <div class="modern-calendar-box">
                <div class="calendar-top-bar">
                    <h3 class="cal-month-title"><?= date('F Y') ?></h3>
                    <div class="cal-nav-buttons">
                        <button class="btn-ctrl-action" onclick="showToast('Calendar synced to current active period')">Today</button>
                    </div>
                </div>
                <div class="calendar-week-headers">
                    <div>Sun</div><div>Mon</div><div>Tue</div><div>Wed</div><div>Thu</div><div>Fri</div><div>Sat</div>
                </div>
                <div class="calendar-days-grid">
                    <?php
                    $c_month = date('m'); $c_year = date('Y');
                    $first_day = mktime(0,0,0,$c_month,1,$c_year);
                    $days_in_m = date('t', $first_day);
                    $start_w   = date('w', $first_day);

                    // tasks mapped by day
                    $day_tasks_map = [];
                    foreach ($all_tasks_list as $t) {
                        if (!empty($t['due_date'])) {
                            $t_m = date('m', strtotime($t['due_date']));
                            $t_y = date('Y', strtotime($t['due_date']));
                            if ($t_m == $c_month && $t_y == $c_year) {
                                $d = intval(date('j', strtotime($t['due_date'])));
                                $day_tasks_map[$d][] = $t;
                            }
                        }
                    }

                    for ($i = 0; $i < $start_w; $i++): ?>
                    <div class="cal-day-cell empty"></div>
                    <?php endfor; ?>

                    <?php for ($day = 1; $day <= $days_in_m; $day++): 
                        $is_today = ($day == date('j') && $c_month == date('m') && $c_year == date('Y'));
                        $cell_tasks = $day_tasks_map[$day] ?? [];
                    ?>
                    <div class="cal-day-cell <?= $is_today ? 'is-today' : '' ?>">
                        <div class="cal-day-num"><?= $day ?></div>
                        <div class="cal-task-chips">
                            <?php foreach ($cell_tasks as $ct): 
                                $badge = getTaskTypeBadge($ct['task_type'], $ct['priority']);
                            ?>
                            <a href="task_details.php?id=<?= $ct['id'] ?>" class="cal-task-pill" title="<?= htmlspecialchars($ct['title'] . (!empty($ct['is_group']) ? ' (Group: ' . $ct['assignees_names'] . ')' : '')) ?>" style="background: <?= $badge['bg'] ?>; color: <?= $badge['color'] ?>; display:block; text-decoration:none;">
                                <?php if (!empty($ct['is_group'])): ?><i class="fas fa-users" style="font-size:9px;margin-right:3px;color:inherit !important;"></i><?php endif; ?><?= htmlspecialchars(mb_strimwidth($ct['title'], 0, 18, '..')) ?>
                            </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endfor; ?>
                </div>
            </div>
        </div>

        <!-- 4. TABLE VIEW TAB -->
        <div class="view-panel" id="view-table" style="display: none;">
            <div class="modern-list-container">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h5 class="mb-0 font-weight-bold">Summary Table View</h5>
                    <button type="button" class="btn-ctrl-action" onclick="exportTasksTableCSV()">
                        <i class="fas fa-file-export me-1"></i> Export CSV
                    </button>
                </div>
                <div class="list-table-responsive">
                    <table class="modern-list-table" id="exportSummaryTable">
                        <thead>
                            <tr>
                                <th>#ID</th>
                                <th>Title</th>
                                <th>Category</th>
                                <th>Project</th>
                                <th>Assignee</th>
                                <th>Status</th>
                                <th>Priority</th>
                                <th>Due Date</th>
                                <th>Est. Hours</th>
                                <th>Logged Hours</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($all_tasks_list as $t): ?>
                            <tr>
                                <td>#<?= $t['id'] ?></td>
                                <td><a href="task_details.php?id=<?= $t['id'] ?>" style="color:#0f172a; text-decoration:none; font-weight:700;" onmouseover="this.style.color='#024442'" onmouseout="this.style.color='#0f172a'"><?= htmlspecialchars($t['title']) ?></a></td>
                                <td><?= htmlspecialchars($t['task_type'] ?: 'General') ?></td>
                                <td><?= htmlspecialchars($t['project_name'] ?: 'None') ?></td>
                                <td><?= htmlspecialchars($t['assignees_names']) ?><?php if (!empty($t['is_group'])): ?> <span class="task-group-chip">Group</span><?php endif; ?></td>
                                <td><span class="badge bg-light text-dark border"><?= htmlspecialchars($t['status']) ?></span></td>
                                <td><?= ucfirst($t['priority']) ?></td>
                                <td><?= !empty($t['due_date']) ? $t['due_date'] : '—' ?></td>
                                <td><?= floatval($t['estimated_hours']) ?>h</td>
                                <td><?= floatval($t['logged_hours']) ?>h</td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    </div>
</div>

<!-- ── ADD / EDIT TASK MODAL ────────────────────────────────────────────────── -->
<div class="modal fade" id="taskModal" tabindex="-1" aria-labelledby="taskModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content modern-modal-card">
            <div class="modal-header">
                <div class="d-flex align-items-center gap-2">
                    <div class="modal-header-icon">
                        <i class="fas fa-tasks"></i>
                    </div>
                    <div>
                        <h5 class="modal-title" id="taskModalLabel">Create New Task</h5>
                        <p class="modal-subtitle">Organize and assign work across your team</p>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="taskForm" onsubmit="handleTaskFormSubmit(event)">
                <input type="hidden" name="task_id" id="modalTaskId" value="0">
                <input type="hidden" name="ajax_action" id="modalAjaxAction" value="create_task">

                <div class="modal-body p-4">
                    <div class="mb-3">
                        <label class="form-label-custom">Task Title <span class="text-danger">*</span></label>
                        <input type="text" name="title" id="modalTaskTitle" class="form-control form-control-lg modern-input" placeholder="e.g. Drafting the app wireframes and flows" required>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label-custom">Category / Tag</label>
                            <input type="text" name="task_type" id="modalTaskType" list="taskTypeList" class="form-control modern-input" placeholder="e.g. Design, Development, Media...">
                            <datalist id="taskTypeList">
                                <option value="Design">
                                <option value="UI Design">
                                <option value="Wireframes">
                                <option value="Development">
                                <option value="Media">
                                <option value="Branding">
                                <option value="Operations">
                                <option value="Infrastructure">
                                <option value="Marketing">
                            </datalist>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label-custom">Project</label>
                            <select name="project_id" id="modalTaskProject" class="form-select modern-input">
                                <option value="">No Project (General)</option>
                                <?php foreach ($projects_list as $p): ?>
                                <option value="<?= $p['id'] ?>"><?= htmlspecialchars($p['project_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="mb-3">
                        <div class="d-flex justify-content-between align-items-center mb-1 flex-wrap gap-2">
                            <label class="form-label-custom mb-0">
                                Assigned Members <span class="text-danger">*</span>
                                <span id="modalGroupBadge" class="task-group-chip ms-1" style="display:none;"><i class="fas fa-users"></i> Grouped (<span id="modalGroupCount">0</span>)</span>
                            </label>
                            <div class="d-flex align-items-center gap-2">
                                <input type="text" id="modalMemberSearch" oninput="filterModalMembers(this.value)" placeholder="Filter team..." style="padding:3px 8px;font-size:12px;border:1px solid #cbd5e1;border-radius:6px;width:140px;">
                                <button type="button" onclick="clearModalMembers()" style="background:none;border:none;font-size:11.5px;color:#dc2626;font-weight:700;cursor:pointer;">Clear</button>
                            </div>
                        </div>
                        <div class="tm-picker-wrap">
                            <div id="modalSelectedPills" class="tm-selected-pills"></div>
                            <div class="tm-member-grid" id="modalMemberGrid">
                                <?php foreach ($users_list as $u): $avm = getTaskMemberAvatarMeta($u['name']); ?>
                                <label class="tm-member-opt" data-search="<?= htmlspecialchars(strtolower($u['name'] . ' ' . ($u['role'] ?? ''))) ?>">
                                    <input type="checkbox" name="assignees[]" value="<?= intval($u['id']) ?>" onchange="syncModalMemberPicker()">
                                    <span class="task-avatar-circle" style="width:26px;height:26px;font-size:10px;background:<?= $avm['bg'] ?>;color:<?= $avm['color'] ?>;flex-shrink:0;"><?= $avm['initials'] ?></span>
                                    <span style="min-width:0;flex:1;">
                                        <strong><?= htmlspecialchars($u['name']) ?></strong>
                                        <small><?= htmlspecialchars(ucfirst($u['role'] ?? 'Staff')) ?></small>
                                    </span>
                                    <i class="fas fa-check tm-check"></i>
                                </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label-custom">Priority</label>
                            <select name="priority" id="modalTaskPriority" class="form-select modern-input">
                                <option value="Low">Low</option>
                                <option value="Medium" selected>Medium</option>
                                <option value="High">High</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label-custom">Column / Status</label>
                            <select name="status" id="modalTaskStatus" class="form-select modern-input">
                                <option value="Pending">To-do</option>
                                <option value="In Progress">In Progress</option>
                                <option value="In Review">Review Ready</option>
                                <?php if ($can_cancel_task): ?>
                                <option value="Cancelled">Cancelled</option>
                                <?php endif; ?>
                                <?php if ($can_complete_task): ?>
                                <option value="Completed">Completed</option>
                                <?php else: ?>
                                <option value="Completed" disabled>Completed (Admin Only)</option>
                                <?php endif; ?>
                            </select>
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label-custom">Due Date</label>
                            <input type="date" name="due_date" id="modalTaskDueDate" class="form-control modern-input" value="<?= date('Y-m-d', strtotime('+3 days')) ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label-custom">Estimated Hours</label>
                            <input type="number" step="0.5" name="estimated_hours" id="modalTaskEstHours" class="form-control modern-input" placeholder="e.g. 3.0" value="3.0">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label-custom">Logged Hours</label>
                            <input type="number" step="0.25" name="logged_hours" id="modalTaskLogHours" class="form-control modern-input" placeholder="e.g. 1.75" value="0.0">
                        </div>
                    </div>

                    <div class="mb-2">
                        <label class="form-label-custom">Description & Details</label>
                        <textarea name="description" id="modalTaskDesc" rows="3" class="form-control modern-input" placeholder="Brief notes, deliverables, or checklist..."></textarea>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0 px-4 pb-4">
                    <button type="button" class="btn-cancel-modal" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn-primary-add" id="btnSubmitModal">
                        <span>Save Task</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Toast Container -->
<div id="toastContainer" class="workspace-toast-shelf"></div>

<?php if ($can_create_task): ?>
<?php
$bulk_csv_config = [
    'mode'              => 'modal',
    'users'             => $users_list,
    'projects'          => $projects_list,
    'current_user_id'   => $user_id,
    'can_complete_task' => $can_complete_task
];
include __DIR__ . '/_bulk_csv_tasks_ui.php';
?>
<?php endif; ?>

<!-- Workspace & Kanban styles loaded in <head> via assets/css/tasks_workspace.css -->

<!-- ── JAVASCRIPT INTERACTIONS ──────────────────────────────────────────────── -->
<script>
// ── Toast Notification Helper ─────────────────────────────────────────────────
function showToast(message, type = 'success') {
    const shelf = document.getElementById('toastContainer');
    const toast = document.createElement('div');
    toast.className = `ws-toast ${type}`;
    const icon = type === 'success' ? '<i class="fas fa-check-circle text-success"></i>' : '<i class="fas fa-exclamation-circle"></i>';
    toast.innerHTML = `${icon}<span>${message}</span>`;
    shelf.appendChild(toast);
    setTimeout(() => {
        toast.style.opacity = '0';
        toast.style.transform = 'translateY(8px)';
        toast.style.transition = 'all 0.25s ease';
        setTimeout(() => toast.remove(), 250);
    }, 3200);
}

// ── View Mode Switcher ────────────────────────────────────────────────────────
document.querySelectorAll('.tab-btn').forEach(btn => {
    btn.addEventListener('click', function() {
        document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
        document.querySelectorAll('.view-panel').forEach(p => {
            p.classList.remove('active');
            p.style.display = 'none';
        });

        this.classList.add('active');
        const view = this.dataset.view;
        const panel = document.getElementById(`view-${view}`);
        if (panel) {
            panel.classList.add('active');
            panel.style.display = 'block';
        }
    });
});

// ── Toggle Filters Bar ────────────────────────────────────────────────────────
function toggleFilterBar() {
    const bar = document.getElementById('filterBarContainer');
    bar.classList.toggle('show');
}

// ── Share Workspace Link ──────────────────────────────────────────────────────
function copyShareLink() {
    const url = window.location.href;
    if (navigator.clipboard) {
        navigator.clipboard.writeText(url).then(() => {
            showToast('Workspace URL copied to clipboard!');
        });
    } else {
        showToast('Workspace URL: ' + url);
    }
}

// ── Live Instant Search on Board ──────────────────────────────────────────────
const liveSearch = document.getElementById('liveSearchInput');
if (liveSearch) {
    liveSearch.addEventListener('input', function() {
        const val = this.value.toLowerCase().trim();
        document.querySelectorAll('.kanban-task-card').forEach(card => {
            const title = card.querySelector('.task-title-text')?.textContent.toLowerCase() || '';
            const tag   = card.querySelector('.task-tag-chip')?.textContent.toLowerCase() || '';
            if (val === '' || title.includes(val) || tag.includes(val)) {
                card.style.display = 'block';
            } else {
                card.style.display = 'none';
            }
        });
    });
}

// ── AJAX Action Dispatcher ───────────────────────────────────────────────────
function postTaskAction(data) {
    return fetch('task_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams(data)
    })
    .then(r => r.json());
}

// ── Permissions Flags for Frontend ──────────────────────────────────────────
window.CAN_CREATE_TASK = <?= $can_create_task ? 'true' : 'false' ?>;
window.CAN_EDIT_TASK = <?= $can_edit_task ? 'true' : 'false' ?>;
window.CAN_DELETE_TASK = <?= $can_delete_task ? 'true' : 'false' ?>;
window.CAN_COMPLETE_TASK = <?= $can_complete_task ? 'true' : 'false' ?>;

// ── Drag & Drop Kanban Logic ─────────────────────────────────────────────────
let activeDraggedCard = null;
let originContainer = null;
let originNextSibling = null;
let originStatus = null;
let dropHandled = false;

function bindDragAndDrop() {
    document.querySelectorAll('.kanban-task-card').forEach(card => {
        card.addEventListener('dragstart', function(e) {
            activeDraggedCard = this;
            originContainer = this.parentElement;
            originNextSibling = this.nextElementSibling;
            originStatus = this.dataset.status;
            dropHandled = false;

            this.classList.add('is-dragging');
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', this.dataset.id);
        });

        card.addEventListener('dragend', function() {
            this.classList.remove('is-dragging');
            document.querySelectorAll('.kanban-cards-list').forEach(list => list.classList.remove('drag-over'));

            // If dropped outside or drag cancelled without a valid drop, revert card to origin spot
            if (!dropHandled && originContainer && this.parentElement !== originContainer) {
                if (originNextSibling && originNextSibling.parentElement === originContainer) {
                    originContainer.insertBefore(this, originNextSibling);
                } else {
                    originContainer.appendChild(this);
                }
                this.dataset.status = originStatus;
                refreshColumnCounters();
            }

            activeDraggedCard = null;
            originContainer = null;
            originNextSibling = null;
            originStatus = null;
            dropHandled = false;
        });
    });

    document.querySelectorAll('.kanban-cards-list').forEach(list => {
        list.addEventListener('dragover', function(e) {
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
            this.classList.add('drag-over');

            if (!activeDraggedCard) return;

            const afterElement = getDragAfterElement(this, e.clientY);
            if (afterElement == null) {
                this.appendChild(activeDraggedCard);
            } else {
                this.insertBefore(activeDraggedCard, afterElement);
            }
        });

        list.addEventListener('dragleave', function(e) {
            if (!this.contains(e.relatedTarget)) {
                this.classList.remove('drag-over');
            }
        });

        list.addEventListener('drop', function(e) {
            e.preventDefault();
            e.stopPropagation();
            this.classList.remove('drag-over');

            if (!activeDraggedCard) return;
            dropHandled = true;

            const targetList = this;
            const newStatus  = targetList.dataset.status;
            const taskId     = activeDraggedCard.dataset.id;
            const prevStatus = originStatus;
            const draggedEl  = activeDraggedCard;
            const origCont   = originContainer;
            const origSib    = originNextSibling;

            // Strict check: if non-completer drags into Completed, instantly snap back
            if (newStatus === 'Completed' && !window.CAN_COMPLETE_TASK) {
                showToast('Restricted: Only Super Admins, Admins, or Project Managers can mark tasks as Completed.', 'error');
                if (origSib && origSib.parentElement === origCont) {
                    origCont.insertBefore(draggedEl, origSib);
                } else {
                    origCont.appendChild(draggedEl);
                }
                draggedEl.dataset.status = prevStatus;
                refreshColumnCounters();
                return;
            }

            if (newStatus !== prevStatus) {
                draggedEl.dataset.status = newStatus;
                
                postTaskAction({ ajax_action: 'update_status', task_id: taskId, status: newStatus })
                    .then(res => {
                        if (res.success) {
                            showToast(`Moved to ${newStatus}`);
                            refreshColumnCounters();
                        } else {
                            showToast(res.message || 'Failed to update status', 'error');
                            // Snap back cleanly without whole page reload
                            if (origSib && origSib.parentElement === origCont) {
                                origCont.insertBefore(draggedEl, origSib);
                            } else {
                                origCont.appendChild(draggedEl);
                            }
                            draggedEl.dataset.status = prevStatus;
                            refreshColumnCounters();
                        }
                    })
                    .catch(err => {
                        showToast('Network error while saving task status', 'error');
                        if (origSib && origSib.parentElement === origCont) {
                            origCont.insertBefore(draggedEl, origSib);
                        } else {
                            origCont.appendChild(draggedEl);
                        }
                        draggedEl.dataset.status = prevStatus;
                        refreshColumnCounters();
                    });
            }

            refreshColumnCounters();
        });
    });
}

function getDragAfterElement(container, y) {
    const draggableElements = [...container.querySelectorAll('.kanban-task-card:not(.is-dragging)')];
    return draggableElements.reduce((closest, child) => {
        const box = child.getBoundingClientRect();
        const offset = y - box.top - box.height / 2;
        if (offset < 0 && offset > closest.offset) {
            return { offset: offset, element: child };
        } else {
            return closest;
        }
    }, { offset: Number.NEGATIVE_INFINITY }).element;
}

function refreshColumnCounters() {
    document.querySelectorAll('.kanban-column').forEach(col => {
        const status = col.dataset.status;
        const list = col.querySelector('.kanban-cards-list');
        const cards = list.querySelectorAll('.kanban-task-card');
        const count = cards.length;

        // Update badge
        const badge = col.querySelector('.col-counter-badge');
        if (badge) badge.textContent = count;
        const mobBadge = document.getElementById('mobile-badge-count-' + status);
        if (mobBadge) mobBadge.textContent = count;

        // Toggle Empty state box
        let emptyBox = list.querySelector('.empty-column-box');
        if (count === 0) {
            if (!emptyBox) {
                const box = document.createElement('div');
                box.className = 'empty-column-box';
                box.dataset.emptyFor = status;
                const addBtn = window.CAN_CREATE_TASK ? `
                    <button type="button" class="btn-create-task-empty" onclick="openAddTaskModal('${status}')">
                        + Create Task
                    </button>
                ` : '';
                box.innerHTML = `
                    <div class="empty-icon-wrap">
                        <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="#94a3b8" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                            <polyline points="14 2 14 8 20 8"></polyline>
                            <line x1="16" y1="13" x2="8" y2="13"></line>
                            <line x1="16" y1="17" x2="8" y2="17"></line>
                            <polyline points="10 9 9 9 8 9"></polyline>
                        </svg>
                    </div>
                    <p class="empty-text">No tasks currently. Board is empty</p>
                    ${addBtn}
                `;
                list.appendChild(box);
            } else {
                emptyBox.style.display = 'flex';
            }
        } else if (emptyBox) {
            emptyBox.style.display = 'none';
        }
    });
}

// ── Quick Move Task (From Menu or Select) ─────────────────────────────────────
function quickMoveTask(taskId, newStatus, selectElement = null) {
    postTaskAction({ ajax_action: 'update_status', task_id: taskId, status: newStatus })
        .then(res => {
            if (res.success) {
                showToast(`Moved to ${newStatus}`);
                setTimeout(() => location.reload(), 300);
            } else {
                showToast(res.message || 'Update failed', 'error');
                if (selectElement && selectElement.getAttribute('data-prev')) {
                    selectElement.value = selectElement.getAttribute('data-prev');
                }
            }
        })
        .catch(() => {
            showToast('Network error while updating status', 'error');
            if (selectElement && selectElement.getAttribute('data-prev')) {
                selectElement.value = selectElement.getAttribute('data-prev');
            }
        });
}

// ── Quick Toggle Complete in List View ────────────────────────────────────────
function quickToggleComplete(taskId, isChecked) {
    const status = isChecked ? 'Completed' : 'In Progress';
    quickMoveTask(taskId, status);
}

// ── Delete Task ───────────────────────────────────────────────────────────────
async function deleteTask(taskId) {
    if (!window.CAN_DELETE_TASK) {
        showToast('Restricted: Only Super Admins, Admins, or Project Managers can delete tasks.', 'error');
        return;
    }
    const confirmed = await showConfirmDialog({
        title: 'Delete Task',
        message: 'Are you sure you want to permanently delete this task? This action cannot be undone.',
        confirmText: 'Delete Task',
        confirmClass: 'btn-danger',
        icon: 'fas fa-trash-alt'
    });
    if (!confirmed) return;
    postTaskAction({ ajax_action: 'delete_task', task_id: taskId, confirm_delete: '1' })
        .then(res => {
            if (res.success) {
                showToast('Task deleted successfully');
                const card = document.querySelector(`.kanban-task-card[data-id="${taskId}"]`);
                if (card) card.remove();
                const row = document.querySelector(`tr[data-id="${taskId}"]`);
                if (row) row.remove();
                refreshColumnCounters();
            } else {
                showToast(res.message || 'Delete failed', 'error');
            }
        });
}

// ── Add / Edit Modal Logic ────────────────────────────────────────────────────
let bsModal = null;

function getModalInstance() {
    if (!bsModal) {
        bsModal = new bootstrap.Modal(document.getElementById('taskModal'));
    }
    return bsModal;
}

let modalSelectedOrder = [];

function setModalAssignees(ids) {
    modalSelectedOrder = (ids || []).map(x => String(x));
    document.querySelectorAll('#modalMemberGrid input[type="checkbox"]').forEach(cb => {
        cb.checked = modalSelectedOrder.includes(String(cb.value));
    });
    syncModalMemberPicker();
}

function syncModalMemberPicker() {
    const grid = document.getElementById('modalMemberGrid');
    if (!grid) return;
    const checkedMap = {};
    grid.querySelectorAll('.tm-member-opt').forEach(opt => {
        const cb = opt.querySelector('input[type="checkbox"]');
        opt.classList.toggle('selected', cb.checked);
        if (cb.checked) {
            const id = String(cb.value);
            checkedMap[id] = opt.querySelector('strong').textContent;
            if (!modalSelectedOrder.includes(id)) modalSelectedOrder.push(id);
        }
    });
    modalSelectedOrder = modalSelectedOrder.filter(id => !!checkedMap[id]);

    const badge = document.getElementById('modalGroupBadge');
    const cntEl = document.getElementById('modalGroupCount');
    if (modalSelectedOrder.length > 1) {
        badge.style.display = 'inline-flex';
        cntEl.textContent = modalSelectedOrder.length;
    } else {
        badge.style.display = 'none';
    }

    const pills = document.getElementById('modalSelectedPills');
    if (modalSelectedOrder.length === 0) {
        pills.innerHTML = '<span style="font-size:11.5px;color:#94a3b8;">Select 1 member (individual) or 2+ members (Grouped Task)</span>';
    } else {
        pills.innerHTML = modalSelectedOrder.map((id, idx) => `
            <span class="tm-pill">
                <span>${checkedMap[id]}</span>
                ${idx === 0 && modalSelectedOrder.length > 1 ? '<span class="tm-lead-tag">Lead</span>' : ''}
                <button type="button" onclick="removeModalMember('${id}')">&times;</button>
            </span>
        `).join('');
    }
}

function removeModalMember(id) {
    const cb = document.querySelector(`#modalMemberGrid input[value="${id}"]`);
    if (cb) { cb.checked = false; syncModalMemberPicker(); }
}

function clearModalMembers() {
    modalSelectedOrder = [];
    document.querySelectorAll('#modalMemberGrid input[type="checkbox"]').forEach(cb => cb.checked = false);
    syncModalMemberPicker();
}

function filterModalMembers(q) {
    const term = q.trim().toLowerCase();
    document.querySelectorAll('#modalMemberGrid .tm-member-opt').forEach(opt => {
        opt.style.display = (!term || (opt.dataset.search || '').includes(term)) ? 'flex' : 'none';
    });
}

function openAddTaskModal(preselectedStatus = 'Pending') {
    if (!window.CAN_CREATE_TASK) {
        showToast('Restricted: Only Super Admins, Admins, and Project Managers can create tasks.', 'error');
        return;
    }
    document.getElementById('taskForm').reset();
    document.getElementById('modalTaskId').value = '0';
    document.getElementById('modalAjaxAction').value = 'create_task';
    document.getElementById('taskModalLabel').textContent = 'Create New Task';
    document.getElementById('modalTaskStatus').value = preselectedStatus;
    const srch = document.getElementById('modalMemberSearch');
    if (srch) { srch.value = ''; filterModalMembers(''); }
    setModalAssignees([<?= intval($user_id) ?>]);
    getModalInstance().show();
}

function openEditTaskModal(taskId) {
    if (!window.CAN_EDIT_TASK) {
        showToast('Restricted: Only Super Admins, Admins, Managers, and Project Managers can edit task options.', 'error');
        return;
    }
    postTaskAction({ ajax_action: 'get_task', task_id: taskId })
        .then(res => {
            if (res.success && res.task) {
                const t = res.task;
                document.getElementById('modalTaskId').value = t.id;
                document.getElementById('modalAjaxAction').value = 'edit_task';
                document.getElementById('taskModalLabel').textContent = 'Edit Task #' + t.id;
                document.getElementById('modalTaskTitle').value = t.title || '';
                document.getElementById('modalTaskType').value = t.task_type || '';
                document.getElementById('modalTaskProject').value = t.project_id || '';
                document.getElementById('modalTaskPriority').value = t.priority || 'Medium';
                document.getElementById('modalTaskStatus').value = t.status || 'Pending';
                document.getElementById('modalTaskDueDate').value = t.due_date || '';
                document.getElementById('modalTaskEstHours').value = t.estimated_hours || 0;
                document.getElementById('modalTaskLogHours').value = t.logged_hours || 0;
                document.getElementById('modalTaskDesc').value = t.description || '';
                const srch = document.getElementById('modalMemberSearch');
                if (srch) { srch.value = ''; filterModalMembers(''); }
                const ids = (res.assignee_ids && res.assignee_ids.length) ? res.assignee_ids : (t.assigned_to ? [t.assigned_to] : []);
                setModalAssignees(ids);
                getModalInstance().show();
            } else {
                showToast(res.message || 'Could not load task details', 'error');
            }
        })
        .catch(err => {
            showToast('Failed to load task details', 'error');
        });
}

function handleTaskFormSubmit(e) {
    e.preventDefault();
    if (modalSelectedOrder.length === 0) {
        showToast('Please select at least one team member.', 'error');
        return;
    }
    const form = e.target;
    const formData = new FormData(form);
    const data = Object.fromEntries(formData.entries());
    delete data['assignees[]'];
    data.assignees = modalSelectedOrder.join(',');
    data.assigned_to = modalSelectedOrder[0] || '';

    postTaskAction(data)
        .then(res => {
            if (res.success) {
                showToast(res.message || 'Task saved successfully!');
                getModalInstance().hide();
                setTimeout(() => location.reload(), 400);
            } else {
                showToast(res.message || 'Save failed', 'error');
            }
        })
        .catch(err => {
            showToast('Network error while saving task', 'error');
        });
}

// ── Export CSV for Table View ─────────────────────────────────────────────────
function exportTasksTableCSV() {
    const table = document.getElementById('exportSummaryTable');
    let csv = [];
    for (let row of table.rows) {
        let cols = [];
        for (let cell of row.cells) {
            cols.push('"' + cell.innerText.replace(/"/g, '""').trim() + '"');
        }
        csv.push(cols.join(','));
    }
    const blob = new Blob([csv.join('\n')], { type: 'text/csv' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `workspace_tasks_${new Date().toISOString().slice(0,10)}.csv`;
    a.click();
}

function filterByColumnStatus(status) {
    showToast(`Focusing column: ${status}`);
}

function switchGroupBy(criterion) {
    showToast(`Grouping by ${criterion} will be enabled in upcoming view update.`);
}

// Initialize on DOM load
function scrollToKanbanCol(statusKey) {
    const col = document.querySelector(`.kanban-column[data-status="${statusKey}"]`);
    if (col) {
        col.scrollIntoView({ behavior: 'smooth', inline: 'center', block: 'nearest' });
        document.querySelectorAll('.mobile-col-pill').forEach(p => p.classList.remove('active'));
        const pill = document.querySelector(`.mobile-col-pill[data-col="${statusKey}"]`);
        if (pill) pill.classList.add('active');
    }
}

document.addEventListener('DOMContentLoaded', function() {
    // Sync mobile navigation pill active state on board horizontal scroll
    const boardEl = document.getElementById('view-board');
    if (boardEl) {
        boardEl.addEventListener('scroll', function() {
            const cols = document.querySelectorAll('.kanban-column');
            let closestCol = null;
            let minDiff = Infinity;
            const boardCenter = boardEl.getBoundingClientRect().left + boardEl.offsetWidth / 2;
            cols.forEach(c => {
                const rect = c.getBoundingClientRect();
                const colCenter = rect.left + rect.width / 2;
                const diff = Math.abs(colCenter - boardCenter);
                if (diff < minDiff) {
                    minDiff = diff;
                    closestCol = c;
                }
            });
            if (closestCol) {
                const status = closestCol.getAttribute('data-status');
                document.querySelectorAll('.mobile-col-pill').forEach(p => {
                    p.classList.toggle('active', p.getAttribute('data-col') === status);
                });
            }
        }, { passive: true });
    }
    bindDragAndDrop();
    refreshColumnCounters();

    // Portal Kanban dropdown menus to document.body so they are never clipped by card/column overflow
    (function initKanbanDropdownPortal() {
        const activePortals = new Map();

        function positionMenu(toggle, menu) {
            const rect = toggle.getBoundingClientRect();
            menu.style.position = 'fixed';
            menu.style.zIndex = '9999';
            menu.style.margin = '0';
            menu.style.transform = 'none';
            menu.style.right = 'auto';
            menu.style.bottom = 'auto';

            const menuW = menu.offsetWidth || 195;
            const menuH = menu.offsetHeight || 240;
            const vw = window.innerWidth;
            const vh = window.innerHeight;

            let left = rect.right - menuW;
            if (left < 8) left = Math.min(rect.left, vw - menuW - 8);
            if (left + menuW > vw - 8) left = vw - menuW - 8;
            if (left < 8) left = 8;

            let top = rect.bottom + 4;
            if (top + menuH > vh - 8 && rect.top - menuH - 4 >= 8) {
                top = rect.top - menuH - 4;
            } else if (top + menuH > vh - 8) {
                top = Math.max(8, vh - menuH - 8);
            }

            menu.style.left = Math.round(left) + 'px';
            menu.style.top = Math.round(top) + 'px';
        }

        function restorePortal(dropdown) {
            const entry = activePortals.get(dropdown);
            if (!entry) return;
            const { menu, card } = entry;
            if (menu.parentElement === document.body) {
                dropdown.appendChild(menu);
            }
            menu.classList.remove('kanban-dropdown-portal');
            menu.style.position = '';
            menu.style.top = '';
            menu.style.left = '';
            menu.style.right = '';
            menu.style.bottom = '';
            menu.style.transform = '';
            menu.style.margin = '';
            menu.style.zIndex = '';
            if (card) {
                card.classList.remove('dropdown-open');
                card.style.zIndex = '';
            }
            activePortals.delete(dropdown);
        }

        function closeAllPortals(exceptDropdown) {
            Array.from(activePortals.entries()).forEach(([dropdown, entry]) => {
                if (exceptDropdown && dropdown === exceptDropdown) return;
                const inst = entry.toggle && window.bootstrap && bootstrap.Dropdown ? bootstrap.Dropdown.getInstance(entry.toggle) : null;
                if (inst) {
                    inst.hide();
                } else {
                    entry.menu.classList.remove('show');
                    if (entry.toggle) entry.toggle.setAttribute('aria-expanded', 'false');
                    restorePortal(dropdown);
                }
            });
        }

        document.addEventListener('shown.bs.dropdown', function(e) {
            const dropdown = e.target.closest('.dropdown');
            if (!dropdown || !dropdown.closest('.kanban-task-card, .kanban-column')) return;

            const toggle = e.relatedTarget || dropdown.querySelector('[data-bs-toggle="dropdown"]');
            const menu = dropdown.querySelector('.dropdown-menu');
            if (!toggle || !menu) return;

            closeAllPortals(dropdown);

            const inst = window.bootstrap && bootstrap.Dropdown ? bootstrap.Dropdown.getInstance(toggle) : null;
            if (inst && inst._popper) {
                inst._popper.destroy();
                inst._popper = null;
            }

            const card = dropdown.closest('.kanban-task-card');
            if (card) {
                card.classList.add('dropdown-open');
                card.style.zIndex = '1050';
            }

            document.body.appendChild(menu);
            menu.classList.add('kanban-dropdown-portal');
            activePortals.set(dropdown, { menu, toggle, card });
            positionMenu(toggle, menu);
        });

        document.addEventListener('hidden.bs.dropdown', function(e) {
            const dropdown = e.target.closest('.dropdown');
            if (dropdown) restorePortal(dropdown);
        });

        document.querySelectorAll('.kanban-cards-list').forEach(list => {
            list.addEventListener('scroll', () => closeAllPortals(), { passive: true });
        });
        document.addEventListener('dragstart', () => closeAllPortals(), true);
        window.addEventListener('resize', () => closeAllPortals(), { passive: true });
        window.addEventListener('scroll', () => closeAllPortals(), { passive: true });
    })();
});
</script>

<?php include('dashboard_footer.php'); ?>
