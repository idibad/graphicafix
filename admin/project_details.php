<?php
include 'dashboard_header.php';
require_once __DIR__ . '/../core/project_pm_schema.php';
require_once __DIR__ . '/../core/project_pm_helper.php';
require_once __DIR__ . '/../core/task_assignees_helper.php';
ensureTaskUserSchema($conn);

// Check permissions
if (!gfx_has_module_access($role, 'projects_view') && !gfx_has_module_access($role, 'projects_manage')) {
    header('location:index.php');
    exit;
}

$project_id = intval($_GET['id'] ?? 0);

// Auto-migrate PM tables
ensure_project_pm_schema($conn);

// Fetch project details
$project_query = "SELECT p.*, c.client_name, c.email as client_email
                  FROM projects p
                  LEFT JOIN clients c ON p.client_id = c.id
                  WHERE p.id = ?";
$stmt = $conn->prepare($project_query);
$stmt->bind_param("i", $project_id);
$stmt->execute();
$project = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$project) {
    echo "<script>alert('Project not found'); window.location='manage_projects.php';</script>";
    exit;
}

// Current user details
$username = $_SESSION['username'];
$user_stmt = $conn->prepare("SELECT user_id, name, role FROM users WHERE username = ?");
$user_stmt->bind_param("s", $username);
$user_stmt->execute();
$current_user_data = $user_stmt->get_result()->fetch_assoc();
$user_stmt->close();

$user_id = (int)$current_user_data['user_id'];
$role = gfx_normalize_role($current_user_data['role']);
$name = $current_user_data['name'];
$is_super_admin = ($role === 'super_admin');
$can_edit = gfx_can_manage_projects($role);

// Enforce project_team membership for non-admin/non-PM/non-sales staff (prevents IDOR across projects)
if (!$can_edit && $role !== 'sales') {
    $mem_stmt = $conn->prepare("SELECT 1 FROM project_team WHERE project_id = ? AND user_id = ? LIMIT 1");
    $mem_stmt->bind_param("ii", $project_id, $user_id);
    $mem_stmt->execute();
    $is_member = $mem_stmt->get_result()->num_rows > 0;
    $mem_stmt->close();

    if (!$is_member) {
        // Also allow if user is assigned to any task in this project
        $t_mem_stmt = $conn->prepare("SELECT 1 FROM tasks t LEFT JOIN task_assignees ta ON ta.task_id = t.id WHERE t.project_id = ? AND (t.assigned_to = ? OR ta.user_id = ?) LIMIT 1");
        $t_mem_stmt->bind_param("iii", $project_id, $user_id, $user_id);
        $t_mem_stmt->execute();
        $is_member = $t_mem_stmt->get_result()->num_rows > 0;
        $t_mem_stmt->close();
    }

    if (!$is_member) {
        header("Location: manage_projects.php?error=unauthorized");
        exit;
    }
}

// Centralized CSRF gate for all POST mutations on this page
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    gfx_require_csrf(false, "project_details.php?id={$project_id}");
}

// Active staff for task assignments
$active_users_stmt = $conn->prepare("
    SELECT user_id, name, username, role
    FROM users
    WHERE (status = 'active' OR status IS NULL OR status = '')
      AND role NOT IN ('client', 'client_sub', 'student')
    ORDER BY name ASC
");
$active_users_stmt->execute();
$active_task_users = $active_users_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$active_users_stmt->close();

// ── Form Processing Actions ──────────────────────────────────────────────────

// 1. Manual Progress Override
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['manual_progress_override']) && $can_edit) {
    $new_progress = intval($_POST['progress_override']);
    if ($new_progress >= 0 && $new_progress <= 100) {
        $stmt_upd = $conn->prepare("UPDATE projects SET progress = ?, updated_at = NOW() WHERE id = ?");
        $stmt_upd->bind_param("ii", $new_progress, $project_id);
        if ($stmt_upd->execute()) {
            $stmt_upd->close();
            require_once __DIR__ . '/../core/functions.php';
            notifyClientOnProjectProgress($conn, $project_id, $new_progress);
            echo "<script>alert('Progress updated and client notified.'); window.location='project_details.php?id={$project_id}&tab=overview';</script>";
            exit;
        }
    }
}

// 2. Create / Delete Milestone
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_milestone']) && $can_edit) {
    $m_title = trim($_POST['milestone_title'] ?? '');
    $m_desc = trim($_POST['milestone_desc'] ?? '');
    $m_due = !empty($_POST['milestone_due_date']) ? $_POST['milestone_due_date'] : null;
    $m_order = intval($_POST['milestone_order'] ?? 1);

    if (!empty($m_title)) {
        $stmt_m = $conn->prepare("INSERT INTO project_milestones (project_id, title, description, due_date, order_num, status) VALUES (?, ?, ?, ?, ?, 'pending')");
        $stmt_m->bind_param("isssi", $project_id, $m_title, $m_desc, $m_due, $m_order);
        $stmt_m->execute();
        $stmt_m->close();
        echo "<script>alert('Milestone created.'); window.location='project_details.php?id={$project_id}&tab=deliverables';</script>";
        exit;
    }
}

if (isset($_GET['action']) && $_GET['action'] === 'delete_milestone' && $can_edit && isset($_GET['milestone_id'])) {
    gfx_require_csrf(false, "project_details.php?id={$project_id}&tab=deliverables", true);
    $m_id = intval($_GET['milestone_id']);
    $st_dm = $conn->prepare("DELETE FROM project_milestones WHERE id = ? AND project_id = ?");
    $st_dm->bind_param("ii", $m_id, $project_id);
    $st_dm->execute();
    $st_dm->close();
    echo "<script>alert('Milestone deleted.'); window.location='project_details.php?id={$project_id}&tab=deliverables';</script>";
    exit;
}

if (isset($_POST['update_milestone_status']) && $can_edit) {
    $m_id = intval($_POST['milestone_id']);
    $m_status = in_array($_POST['status'] ?? '', ['pending', 'in_progress', 'completed'], true) ? $_POST['status'] : 'pending';
    $stmt_ms = $conn->prepare("UPDATE project_milestones SET status = ? WHERE id = ? AND project_id = ?");
    $stmt_ms->bind_param("sii", $m_status, $m_id, $project_id);
    $stmt_ms->execute();
    $stmt_ms->close();
    echo "<script>alert('Milestone status updated.'); window.location='project_details.php?id={$project_id}&tab=deliverables';</script>";
    exit;
}

// 3. Create / Submit / Delete Deliverable
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_deliverable']) && $can_edit) {
    $milestone_id = intval($_POST['deliverable_milestone_id'] ?? 0);
    $d_title = trim($_POST['deliverable_title'] ?? '');
    $d_specs = trim($_POST['deliverable_specs'] ?? '');
    $d_version = trim($_POST['deliverable_version'] ?? '1.0');
    $d_preview = gfx_safe_url(trim($_POST['deliverable_preview_url'] ?? ''), '');
    $d_file = null;

    if (!empty($_FILES['deliverable_file']['name']) && ($_FILES['deliverable_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        $upload_rel = "uploads/projects/" . $project_id . "/deliverables/";
        $up = gfx_handle_safe_upload(
            $_FILES['deliverable_file'],
            ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'zip', 'rar', 'psd', 'ai', 'eps', 'fig', 'mp4', 'mov'],
            50 * 1024 * 1024,
            __DIR__ . '/' . $upload_rel,
            'deliv_' . $project_id
        );
        if (!$up['ok']) {
            echo "<script>alert(" . json_encode($up['error']) . "); window.location='project_details.php?id={$project_id}&tab=deliverables';</script>";
            exit;
        }
        $d_file = $upload_rel . $up['filename'];
    }

    if (!empty($d_title) && $milestone_id > 0) {
        $stmt_d = $conn->prepare("INSERT INTO project_deliverables (milestone_id, project_id, title, specs, deliverable_file, live_preview_url, version, signoff_status) VALUES (?, ?, ?, ?, ?, ?, ?, 'draft')");
        $stmt_d->bind_param("iisssss", $milestone_id, $project_id, $d_title, $d_specs, $d_file, $d_preview, $d_version);
        $stmt_d->execute();
        $stmt_d->close();
        echo "<script>alert('Deliverable added.'); window.location='project_details.php?id={$project_id}&tab=deliverables';</script>";
        exit;
    }
}

if (isset($_GET['action']) && $_GET['action'] === 'submit_deliverable_review' && $can_edit && isset($_GET['deliv_id'])) {
    gfx_require_csrf(false, "project_details.php?id={$project_id}&tab=deliverables", true);
    $d_id = intval($_GET['deliv_id']);
    $st_sd = $conn->prepare("UPDATE project_deliverables SET signoff_status = 'pending_review' WHERE id = ? AND project_id = ?");
    $st_sd->bind_param("ii", $d_id, $project_id);
    $st_sd->execute();
    $st_sd->close();

    // Notify client
    $sub = "Deliverable Ready for Review: " . $project['project_name'];
    $head = "Project Deliverable Submitted for Review";
    $msg = "<p>The agency team has published a deliverable for your review and sign-off on project <strong>" . htmlspecialchars($project['project_name']) . "</strong>.</p>
            <p>Please log in to your client dashboard to inspect the deliverable and sign off.</p>";
    notifyProjectClient($conn, $project_id, $sub, $head, $msg);

    echo "<script>alert('Deliverable submitted for client review and client notified.'); window.location='project_details.php?id={$project_id}&tab=deliverables';</script>";
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'delete_deliverable' && $can_edit && isset($_GET['deliv_id'])) {
    gfx_require_csrf(false, "project_details.php?id={$project_id}&tab=deliverables", true);
    $d_id = intval($_GET['deliv_id']);
    $st_dd = $conn->prepare("DELETE FROM project_deliverables WHERE id = ? AND project_id = ?");
    $st_dd->bind_param("ii", $d_id, $project_id);
    $st_dd->execute();
    $st_dd->close();
    echo "<script>alert('Deliverable removed.'); window.location='project_details.php?id={$project_id}&tab=deliverables';</script>";
    exit;
}

// 4. Create / Verify Client Asset & Information Requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_client_request']) && $can_edit && $is_super_admin) {
    $req_title = trim($_POST['request_title'] ?? '');
    $req_type = $_POST['request_type'] ?? 'file';
    $req_priority = $_POST['request_priority'] ?? 'normal';
    $req_inst = trim($_POST['request_instructions'] ?? '');
    $req_due = !empty($_POST['request_due_date']) ? $_POST['request_due_date'] : null;

    if (!empty($req_title)) {
        $stmt_req = $conn->prepare("INSERT INTO project_client_requests (project_id, request_title, request_type, instructions, priority, status, due_date, created_by) VALUES (?, ?, ?, ?, ?, 'requested', ?, ?)");
        $stmt_req->bind_param("isssssi", $project_id, $req_title, $req_type, $req_inst, $req_priority, $req_due, $user_id);
        $stmt_req->execute();
        $stmt_req->close();

        // Notify client
        $sub = "Action Required: Information/Asset Needed for " . $project['project_name'];
        $head = "Information Request from Project Team";
        $msg = "<p>The project team requires information/assets from you to proceed with project <strong>" . htmlspecialchars($project['project_name']) . "</strong>:</p>
                <div style='background:#f8fafc; border-left:4px solid #024442; padding:12px; margin:16px 0;'>
                    <strong>Item:</strong> " . htmlspecialchars($req_title) . "<br>
                    <strong>Instructions:</strong> " . nl2br(htmlspecialchars($req_inst)) . "
                </div>
                <p>Please log in to your client dashboard to submit this item.</p>";
        notifyProjectClient($conn, $project_id, $sub, $head, $msg);

        echo "<script>alert('Request created and client notified.'); window.location='project_details.php?id={$project_id}&tab=client-requests';</script>";
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['verify_client_request']) && $can_edit && $is_super_admin) {
    $req_id = intval($_POST['request_id']);
    $decision = $_POST['decision'] ?? '';
    $rej_reason = trim($_POST['rejection_reason'] ?? '');

    if ($decision === 'accept') {
        $conn->query("UPDATE project_client_requests SET status = 'accepted', verified_at = NOW(), rejection_reason = NULL WHERE id = {$req_id} AND project_id = {$project_id}");
        echo "<script>alert('Asset accepted and unblocked.'); window.location='project_details.php?id={$project_id}&tab=client-requests';</script>";
        exit;
    } elseif ($decision === 'reject') {
        $stmt_rej = $conn->prepare("UPDATE project_client_requests SET status = 'rejected', rejection_reason = ? WHERE id = ? AND project_id = ?");
        $stmt_rej->bind_param("sii", $rej_reason, $req_id, $project_id);
        $stmt_rej->execute();
        $stmt_rej->close();

        // Notify client
        $sub = "Re-upload Needed: " . $project['project_name'];
        $head = "Asset Feedback - Adjustment Required";
        $msg = "<p>The team reviewed your submitted item for project <strong>" . htmlspecialchars($project['project_name']) . "</strong> but requires an adjustment:</p>
                <div style='background:#fee2e2; border-left:4px solid #ef4444; padding:12px; margin:16px 0; color:#991b1b;'>" . nl2br(htmlspecialchars($rej_reason)) . "</div>";
        notifyProjectClient($conn, $project_id, $sub, $head, $msg);

        echo "<script>alert('Client notified to re-upload.'); window.location='project_details.php?id={$project_id}&tab=client-requests';</script>";
        exit;
    }
}

if (isset($_GET['action']) && $_GET['action'] === 'delete_client_request' && $can_edit && $is_super_admin && isset($_GET['req_id'])) {
    gfx_require_csrf(false, "project_details.php?id={$project_id}&tab=client-requests", true);
    $req_id = intval($_GET['req_id']);
    $st_dcr = $conn->prepare("DELETE FROM project_client_requests WHERE id = ? AND project_id = ?");
    $st_dcr->bind_param("ii", $req_id, $project_id);
    $st_dcr->execute();
    $st_dcr->close();
    echo "<script>alert('Request removed.'); window.location='project_details.php?id={$project_id}&tab=client-requests';</script>";
    exit;
}

// 5. Reply to Client Query & Status Updates
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reply_client_query']) && $is_super_admin) {
    $query_id = intval($_POST['query_id'] ?? 0);
    $q_message = trim($_POST['reply_message'] ?? '');
    $is_internal = isset($_POST['is_internal']) ? 1 : 0;
    $set_status = $_POST['set_query_status'] ?? '';

    if (!empty($q_message) && $query_id > 0) {
        $stmt_rep = $conn->prepare("INSERT INTO project_query_replies (query_id, user_id, is_internal, message) VALUES (?, ?, ?, ?)");
        $stmt_rep->bind_param("iiis", $query_id, $user_id, $is_internal, $q_message);
        $stmt_rep->execute();
        $stmt_rep->close();

        if (!empty($set_status)) {
            $stmt_sq = $conn->prepare("UPDATE project_client_queries SET status = ?, resolved_at = (CASE WHEN ? IN ('resolved', 'closed') THEN NOW() ELSE NULL END) WHERE id = ? AND project_id = ?");
            $stmt_sq->bind_param("ssii", $set_status, $set_status, $query_id, $project_id);
            $stmt_sq->execute();
            $stmt_sq->close();
        }

        // Notify client if public reply
        if (!$is_internal) {
            $sub = "Team Replied to Your Inquiry - " . $project['project_name'];
            $head = "Update on Your Project Query";
            $msg = "<p>The agency team responded to your inquiry on project <strong>" . htmlspecialchars($project['project_name']) . "</strong>:</p>
                    <blockquote style='background:#f8fafc; border-left:4px solid #024442; padding:12px; margin:16px 0;'>" . nl2br(htmlspecialchars($q_message)) . "</blockquote>";
            notifyProjectClient($conn, $project_id, $sub, $head, $msg);
        }

        echo "<script>alert('Response posted.'); window.location='project_details.php?id={$project_id}&tab=client-queries';</script>";
        exit;
    }
}

// 6. Create Project Broadcast (Weekly Update)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_project_broadcast']) && $can_edit) {
    $b_title = trim($_POST['broadcast_title'] ?? 'Weekly Progress Update');
    $b_done = trim($_POST['broadcast_completed'] ?? '');
    $b_prog = trim($_POST['broadcast_in_progress'] ?? '');
    $b_next = trim($_POST['broadcast_next'] ?? '');
    $b_block = trim($_POST['broadcast_blockers'] ?? '');
    $send_mail = isset($_POST['send_email_notification']) ? 1 : 0;

    $stmt_bc = $conn->prepare("INSERT INTO project_broadcasts (project_id, title, completed_text, in_progress_text, next_up_text, blockers_text, created_by, sent_email) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt_bc->bind_param("isssssii", $project_id, $b_title, $b_done, $b_prog, $b_next, $b_block, $user_id, $send_mail);
    if ($stmt_bc->execute()) {
        $stmt_bc->close();

        if ($send_mail) {
            $sub = "Project Progress Update: " . $project['project_name'];
            $head = htmlspecialchars($b_title);
            $body = "<p>Here is the latest progress snapshot for <strong>" . htmlspecialchars($project['project_name']) . "</strong>:</p>";
            if (!empty($b_done)) $body .= "<div style='margin-bottom:12px;'><strong>Completed:</strong><br>" . nl2br(htmlspecialchars($b_done)) . "</div>";
            if (!empty($b_prog)) $body .= "<div style='margin-bottom:12px;'><strong>In Progress:</strong><br>" . nl2br(htmlspecialchars($b_prog)) . "</div>";
            if (!empty($b_next)) $body .= "<div style='margin-bottom:12px;'><strong>Coming Up:</strong><br>" . nl2br(htmlspecialchars($b_next)) . "</div>";
            if (!empty($b_block)) $body .= "<div style='margin-bottom:12px; color:#991b1b;'><strong>Required from Client:</strong><br>" . nl2br(htmlspecialchars($b_block)) . "</div>";
            notifyProjectClient($conn, $project_id, $sub, $head, $body);
        }

        echo "<script>alert('Update published successfully.'); window.location='project_details.php?id={$project_id}&tab=updates';</script>";
        exit;
    }
}

// 7. Add Project Task
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_project_task']) && ($can_edit || $role === 'user')) {
    $task_title = trim($_POST['task_title'] ?? '');
    $task_desc = trim($_POST['task_desc'] ?? '');
    $priority = $_POST['task_priority'] ?? 'Medium';
    $due_date = !empty($_POST['task_due_date']) ? $_POST['task_due_date'] : null;
    $assigned_ids = parseAssigneeIdsInput($_POST['task_assignees'] ?? ($_POST['assignees'] ?? null), $_POST['task_assigned_to'] ?? null);
    $assigned_to = !empty($assigned_ids) ? $assigned_ids[0] : null;
    $milestone_id = !empty($_POST['task_milestone_id']) ? intval($_POST['task_milestone_id']) : null;
    $estimated_hours = floatval($_POST['task_estimated_hours'] ?? 0);

    if (!empty($task_title)) {
        $stmt_task = $conn->prepare("INSERT INTO tasks (title, description, priority, status, due_date, assigned_to, created_by, project_id, milestone_id, estimated_hours) VALUES (?, ?, ?, 'Pending', ?, ?, ?, ?, ?, ?)");
        $stmt_task->bind_param("ssssiiiid", $task_title, $task_desc, $priority, $due_date, $assigned_to, $user_id, $project_id, $milestone_id, $estimated_hours);
        if ($stmt_task->execute()) {
            $new_task_id = $stmt_task->insert_id;
            $stmt_task->close();
            if (!empty($assigned_ids)) {
                syncTaskAssignees($conn, $new_task_id, $assigned_ids, $user_id);
                require_once __DIR__ . '/../core/notification_mailer.php';
                notifyTaskAssigned($conn, $new_task_id, $assigned_ids);
            }
            echo "<script>alert('Task added successfully.'); window.location='project_details.php?id={$project_id}&tab=tasks';</script>";
            exit;
        }
    }
}

// 8. Add Project Comment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_project_comment'])) {
    $comment_text = trim($_POST['comment_text'] ?? '');
    if (!empty($comment_text)) {
        $file_path = null;
        if (!empty($_FILES['comment_file']['name']) && ($_FILES['comment_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $upload_rel = "uploads/projects/" . $project_id . "/comments/";
            $up = gfx_handle_safe_upload(
                $_FILES['comment_file'],
                ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'zip', 'rar', 'psd', 'ai'],
                25 * 1024 * 1024,
                __DIR__ . '/' . $upload_rel,
                'comm_' . $project_id
            );
            if (!$up['ok']) {
                echo "<script>alert(" . json_encode($up['error']) . "); window.location='project_details.php?id={$project_id}&tab=updates';</script>";
                exit;
            }
            $file_path = $upload_rel . $up['filename'];

            $stmt_file = $conn->prepare("INSERT INTO project_files (project_id, file_path, file_type, title, uploaded_by) VALUES (?, ?, 'document', ?, ?)");
            $title = "Comment Attachment - " . basename($_FILES['comment_file']['name']);
            $stmt_file->bind_param("issi", $project_id, $file_path, $title, $user_id);
            $stmt_file->execute();
            $stmt_file->close();
        }

        $stmt_comm = $conn->prepare("INSERT INTO project_comments (project_id, user_id, comment_text, file_path) VALUES (?, ?, ?, ?)");
        $stmt_comm->bind_param("iiss", $project_id, $user_id, $comment_text, $file_path);
        if ($stmt_comm->execute()) {
            $stmt_comm->close();
            echo "<script>alert('Comment posted.'); window.location='project_details.php?id={$project_id}&tab=updates';</script>";
            exit;
        }
    }
}

// 9. Super Admin ONLY: Upload / Delete Progress Report for this Project
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_project_progress_report'])) {
    if (!$is_super_admin) {
        header("Location: project_details.php?id={$project_id}&error=unauthorized");
        exit;
    }
    $r_title   = trim($_POST['report_title'] ?? '');
    $r_period  = trim($_POST['report_period'] ?? '');
    $r_date    = gfx_sanitize_date($_POST['report_date'] ?? '', date('Y-m-d'));
    $r_prog_raw = trim((string)($_POST['progress_percent'] ?? ''));
    $r_prog    = ($r_prog_raw !== '' && is_numeric($r_prog_raw)) ? max(0, min(100, intval($r_prog_raw))) : null;
    $r_summary = trim($_POST['report_summary'] ?? '');
    $r_notify  = !empty($_POST['notify_client']);

    if ($r_title !== '') {
        $r_file_path = null;
        $r_file_name = null;
        $r_file_size = 0;

        if (!empty($_FILES['report_file']['name']) && ($_FILES['report_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $upload_rel = "uploads/projects/" . $project_id . "/progress_reports/";
            $up = gfx_handle_safe_upload(
                $_FILES['report_file'],
                ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'jpg', 'jpeg', 'png', 'webp', 'zip', 'rar'],
                25 * 1024 * 1024,
                __DIR__ . '/' . $upload_rel,
                'pr_' . $project_id
            );
            if (!$up['ok']) {
                echo "<script>alert(" . json_encode($up['error']) . "); window.location='project_details.php?id={$project_id}&tab=progress-reports';</script>";
                exit;
            }
            $r_file_path = $upload_rel . $up['filename'];
            $r_file_name = $up['orig_name'];
            $r_file_size = (int)$up['size'];
        }

        $ins_pr = $conn->prepare("
            INSERT INTO project_progress_reports
                (project_id, title, report_period, report_date, progress_percent, summary, file_path, file_name, file_size, uploaded_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $ins_pr->bind_param("isssisssii", $project_id, $r_title, $r_period, $r_date, $r_prog, $r_summary, $r_file_path, $r_file_name, $r_file_size, $user_id);
        $ins_pr->execute();
        $ins_pr->close();

        logActivity($conn, 'progress_report_upload', "Uploaded progress report '{$r_title}' for project #{$project_id}", 'project', $project_id);

        if ($r_notify && function_exists('notifyProjectClient')) {
            $sub = "New Progress Report: {$r_title} — {$project['project_name']}";
            $head = "New Project Progress Report Available";
            $body = "<p>A new progress report has been uploaded for your project <strong>" . htmlspecialchars($project['project_name']) . "</strong>.</p>
                     <div style='background:#f8fafc;border-left:4px solid #024442;padding:12px;margin:14px 0;'>
                        <strong>Report:</strong> " . htmlspecialchars($r_title) . "<br>" .
                        ($r_period !== '' ? "<strong>Period:</strong> " . htmlspecialchars($r_period) . "<br>" : "") .
                        ($r_prog !== null ? "<strong>Progress:</strong> {$r_prog}%<br>" : "") .
                        ($r_summary !== '' ? "<p style='margin-top:8px;'>" . nl2br(htmlspecialchars($r_summary)) . "</p>" : "") .
                     "</div>
                     <p>Log in to your client portal under <strong>Progress Reports</strong> to view and download the report.</p>";
            notifyProjectClient($conn, $project_id, $sub, $head, $body);
        }

        echo "<script>alert('Progress report published successfully.'); window.location='project_details.php?id={$project_id}&tab=progress-reports';</script>";
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_project_progress_report'])) {
    if (!$is_super_admin) {
        header("Location: project_details.php?id={$project_id}&error=unauthorized");
        exit;
    }
    $rep_id = intval($_POST['report_id'] ?? 0);
    if ($rep_id > 0) {
        $sel_pr = $conn->prepare("SELECT id, title, file_path FROM project_progress_reports WHERE id = ? AND project_id = ? LIMIT 1");
        $sel_pr->bind_param("ii", $rep_id, $project_id);
        $sel_pr->execute();
        $pr_row = $sel_pr->get_result()->fetch_assoc();
        $sel_pr->close();

        if ($pr_row) {
            $del_pr = $conn->prepare("DELETE FROM project_progress_reports WHERE id = ? AND project_id = ?");
            $del_pr->bind_param("ii", $rep_id, $project_id);
            $del_pr->execute();
            $del_pr->close();
            if (!empty($pr_row['file_path'])) {
                $full_pr = __DIR__ . '/' . ltrim($pr_row['file_path'], '/\\');
                if (is_file($full_pr)) @unlink($full_pr);
            }
            logActivity($conn, 'progress_report_delete', "Deleted progress report '{$pr_row['title']}' from project #{$project_id}", 'project', $project_id);
        }
    }
    echo "<script>alert('Progress report deleted.'); window.location='project_details.php?id={$project_id}&tab=progress-reports';</script>";
    exit;
}

// ── Read Data for Views ──────────────────────────────────────────────────────
$active_tab = $_GET['tab'] ?? 'overview';
$allowed_tabs = ['overview', 'deliverables', 'tasks', 'updates', 'invoices'];
if ($is_super_admin) {
    $allowed_tabs[] = 'client-requests';
    $allowed_tabs[] = 'client-queries';
    $allowed_tabs[] = 'progress-reports';
}
if (!in_array($active_tab, $allowed_tabs)) $active_tab = 'overview';

$kpis = getProjectKPIs($conn, $project_id);

// Team members
$team_stmt = $conn->prepare("SELECT u.user_id, u.name, u.email, u.role FROM project_team pt JOIN users u ON pt.user_id = u.user_id WHERE pt.project_id = ?");
$team_stmt->bind_param("i", $project_id);
$team_stmt->execute();
$team_members = $team_stmt->get_result();
$team_stmt->close();

// Milestones
$res_m = $conn->query("SELECT * FROM project_milestones WHERE project_id = {$project_id} ORDER BY order_num ASC, id ASC");
$milestones = $res_m ? $res_m->fetch_all(MYSQLI_ASSOC) : [];

// Deliverables grouped by milestone
$res_d = $conn->query("SELECT d.*, m.title as milestone_title FROM project_deliverables d LEFT JOIN project_milestones m ON d.milestone_id = m.id WHERE d.project_id = {$project_id} ORDER BY d.id DESC");
$deliverables = $res_d ? $res_d->fetch_all(MYSQLI_ASSOC) : [];

// Client Requests (Pending Assets / Info)
$res_reqs = $conn->query("SELECT * FROM project_client_requests WHERE project_id = {$project_id} ORDER BY CASE WHEN status = 'requested' THEN 1 WHEN status = 'submitted' THEN 2 WHEN status = 'rejected' THEN 3 ELSE 4 END, id DESC");
$client_requests = $res_reqs ? $res_reqs->fetch_all(MYSQLI_ASSOC) : [];

// Client Queries
$res_q = $conn->query("SELECT q.*, u.name as client_name, a.name as assignee_name FROM project_client_queries q JOIN users u ON q.client_user_id = u.user_id LEFT JOIN users a ON q.assigned_to = a.user_id WHERE q.project_id = {$project_id} ORDER BY q.created_at DESC");
$client_queries = $res_q ? $res_q->fetch_all(MYSQLI_ASSOC) : [];

// Broadcasts
$res_bc = $conn->query("SELECT b.*, u.name as author_name FROM project_broadcasts b JOIN users u ON b.created_by = u.user_id WHERE b.project_id = {$project_id} ORDER BY b.created_at DESC");
$broadcasts = $res_bc ? $res_bc->fetch_all(MYSQLI_ASSOC) : [];

// Progress Reports (Super Admin Upload Only)
$pr_res = $conn->prepare("SELECT r.*, u.name AS uploader_name FROM project_progress_reports r LEFT JOIN users u ON r.uploaded_by = u.user_id WHERE r.project_id = ? ORDER BY COALESCE(r.report_date, DATE(r.created_at)) DESC, r.created_at DESC");
$pr_res->bind_param("i", $project_id);
$pr_res->execute();
$project_progress_reports = $pr_res->get_result()->fetch_all(MYSQLI_ASSOC);
$pr_res->close();

// Invoices
$stmt_invs = $conn->prepare("SELECT * FROM invoices WHERE project_id = ? ORDER BY created_at DESC");
$stmt_invs->bind_param("i", $project_id);
$stmt_invs->execute();
$invoices = $stmt_invs->get_result();
$stmt_invs->close();

// Files
$stmt_files = $conn->prepare("SELECT * FROM project_files WHERE project_id = ? AND file_type != 'thumbnail' ORDER BY uploaded_at DESC");
$stmt_files->bind_param("i", $project_id);
$stmt_files->execute();
$files = $stmt_files->get_result();
$stmt_files->close();

// Tasks Query with comment counts, subtask metrics and detailed data
$stmt_tasks = $conn->prepare("
    SELECT t.*, u.name as assigned_name, u.role as assigned_role, m.title as milestone_name,
           (SELECT COUNT(*) FROM task_comments tc WHERE tc.task_id = t.id) AS comments_count,
           (SELECT COUNT(*) FROM task_subtasks ts WHERE ts.task_id = t.id) AS subtasks_count,
           (SELECT COUNT(*) FROM task_subtasks ts WHERE ts.task_id = t.id AND ts.status = 'Completed') AS subtasks_done
    FROM tasks t
    LEFT JOIN users u ON t.assigned_to = u.user_id
    LEFT JOIN project_milestones m ON t.milestone_id = m.id
    WHERE t.project_id = ?
    ORDER BY
        CASE
            WHEN t.status = 'In Progress' THEN 1
            WHEN t.status = 'In Review' THEN 2
            WHEN t.status = 'Pending' THEN 3
            WHEN t.status = 'Not Started' THEN 4
            WHEN t.status = 'Completed' THEN 5
            ELSE 6
        END,
        t.priority = 'High' DESC,
        t.due_date ASC,
        t.id DESC
");
$stmt_tasks->bind_param("i", $project_id);
$stmt_tasks->execute();
$all_project_tasks = $stmt_tasks->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt_tasks->close();

// Bulk-load all assignees (including grouped tasks) for project tasks
$proj_assignees_map = getAssigneesMapForTasks($conn, array_column($all_project_tasks, 'id'));
foreach ($all_project_tasks as &$tk_ref) {
    $tid = intval($tk_ref['id']);
    $members = $proj_assignees_map[$tid] ?? [];
    if (empty($members) && !empty($tk_ref['assigned_to'])) {
        $members = [[
            'user_id' => intval($tk_ref['assigned_to']),
            'name'    => $tk_ref['assigned_name'] ?: ('User #' . $tk_ref['assigned_to']),
            'role'    => $tk_ref['assigned_role'] ?? '',
            'task_role' => 'primary_assignee'
        ]];
    }
    $tk_ref['assignees'] = $members;
    $tk_ref['is_group'] = count($members) > 1;
    $tk_ref['assignee_ids_csv'] = implode(',', array_map(function($m) { return intval($m['user_id']); }, $members));
    $tk_ref['assignees_names'] = implode(', ', array_map(function($m) { return $m['name']; }, $members));
}
unset($tk_ref);

// Tasks grouped for Kanban board
$kanban_tasks = [
    'Pending'     => [],
    'In Progress' => [],
    'In Review'   => [],
    'Completed'   => [],
    'Cancelled'   => []
];
foreach ($all_project_tasks as $tk) {
    $s = $tk['status'];
    if ($s === 'Not Started' || $s === 'To-do') $s = 'Pending';
    if ($s === 'Pending Review') $s = 'In Review';
    if (!isset($kanban_tasks[$s])) $s = 'Pending';
    $kanban_tasks[$s][] = $tk;
}

// ── Shared Workspace Helpers for Tasks ───────────────────────────────────────
if (!function_exists('formatDuration')) {
    function formatDuration($hours) {
        if (!$hours || $hours <= 0) return '0h';
        $h = floor($hours);
        $m = round(($hours - $h) * 60);
        if ($h > 0 && $m > 0) return "{$h}h {$m}min";
        if ($h > 0) return "{$h}h";
        return "{$m}min";
    }
}

if (!function_exists('getTaskTypeBadge')) {
    function getTaskTypeBadge($type, $priority, $milestone = '') {
        $tag = !empty($type) ? $type : (!empty($milestone) ? $milestone : '');
        $t = strtolower(trim($tag ?: ''));
        if (strpos($t, 'design') !== false || strpos($t, 'ui') !== false || strpos($t, 'ux') !== false) {
            return ['bg' => '#f3e8ff', 'color' => '#7e22ce', 'border' => '#e9d5ff', 'label' => $tag ?: 'Design'];
        }
        if (strpos($t, 'dev') !== false || strpos($t, 'code') !== false || strpos($t, 'tech') !== false) {
            return ['bg' => '#e0f2fe', 'color' => '#0369a1', 'border' => '#bae6fd', 'label' => $tag ?: 'Development'];
        }
        if (strpos($t, 'wireframe') !== false || strpos($t, 'flow') !== false) {
            return ['bg' => '#eef2ff', 'color' => '#4338ca', 'border' => '#c7d2fe', 'label' => $tag ?: 'Wireframes'];
        }
        if (strpos($t, 'media') !== false || strpos($t, 'social') !== false || strpos($t, 'marketing') !== false) {
            return ['bg' => '#fef3c7', 'color' => '#b45309', 'border' => '#fde68a', 'label' => $tag ?: 'Media'];
        }
        if (strpos($t, 'brand') !== false || strpos($t, 'identity') !== false) {
            return ['bg' => '#fce7f3', 'color' => '#be185d', 'border' => '#fbcfe8', 'label' => $tag ?: 'Branding'];
        }
        if (strpos($t, 'infra') !== false || strpos($t, 'server') !== false || strpos($t, 'devops') !== false) {
            return ['bg' => '#ecfeff', 'color' => '#0e7490', 'border' => '#a5f3fc', 'label' => $tag ?: 'Infrastructure'];
        }
        if (strpos($t, 'operation') !== false || strpos($t, 'qa') !== false) {
            return ['bg' => '#dcfce7', 'color' => '#15803d', 'border' => '#bbf7d0', 'label' => $tag ?: 'Operations'];
        }

        if (strtolower($priority) === 'high') {
            return ['bg' => '#fee2e2', 'color' => '#b91c1c', 'border' => '#fecaca', 'label' => $tag ?: 'High Priority'];
        } elseif (strtolower($priority) === 'medium') {
            return ['bg' => '#fef3c7', 'color' => '#b45309', 'border' => '#fde68a', 'label' => $tag ?: 'Medium Priority'];
        }
        return ['bg' => '#f1f5f9', 'color' => '#475569', 'border' => '#e2e8f0', 'label' => $tag ?: 'General'];
    }
}

if (!function_exists('getAvatarStyle')) {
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
}

if (!function_exists('getUserInitials')) {
    function getUserInitials($name) {
        if (!$name) return 'U';
        $parts = explode(' ', trim($name));
        if (count($parts) >= 2) {
            return strtoupper(substr($parts[0], 0, 1) . substr($parts[1], 0, 1));
        }
        return strtoupper(substr($name, 0, 2));
    }
}
?>

<div class="height-100">
    <!-- Project Master Header (Clean, Zero Emojis) -->
    <div style="background: #ffffff; border-radius: 12px; border: 1px solid #e2e8f0; padding: 24px; margin-bottom: 24px;">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:16px;">
            <div>
                <h1 style="margin: 0; font-size: 26px; font-weight: 800; color: #024442;"><?= htmlspecialchars($project['project_name']) ?></h1>
                <?php if ($is_super_admin): ?>
                <div style="margin-top: 6px; color: #64748b; font-size: 14.5px;">
                    <i class="fas fa-building text-muted"></i> <?= htmlspecialchars($project['client_name']) ?>
                </div>
                <?php endif; ?>
            </div>
            <div style="display:flex; gap:10px; align-items:center;">
                <a href="manage_projects.php" class="btn btn-secondary btn-sm" style="background:#f1f5f9; border:1px solid #cbd5e1; color:#334155; font-weight:600; padding:8px 16px; border-radius:8px; text-decoration:none;">
                    <i class="fas fa-arrow-left"></i> Back to Projects
                </a>
                <?php if ($can_edit): ?>
                    <a href="edit_project.php?id=<?= $project_id ?>" class="btn btn-secondary btn-sm" style="background:#fff; border:1px solid #cbd5e1; color:#024442; font-weight:600; padding:8px 16px; border-radius:8px; text-decoration:none;">
                        <i class="fas fa-pencil-alt"></i> Edit Project
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Meta Details Bar -->
        <div style="display:flex; gap:24px; flex-wrap:wrap; margin-top:20px; border-top:1px solid #f1f5f9; padding-top:16px; font-size:13.5px; color:#64748b;">
            <div>
                <strong>Status:</strong>
                <span class="badge" style="background:<?= $project['status'] === 'Completed' ? '#ecfdf5;color:#10b981;' : ($project['status'] === 'In Progress' ? '#e0f2fe;color:#0284c7;' : '#fef3c7;color:#d97706;') ?>">
                    <?= htmlspecialchars($project['status']) ?>
                </span>
            </div>
            <div>
                <strong>Project Health:</strong>
                <span class="fw-bold <?= $kpis['health_class'] ?>"><?= $kpis['health_status'] ?></span>
            </div>
            <div>
                <strong>Priority:</strong>
                <span class="badge bg-light text-dark border"><?= htmlspecialchars($project['priority']) ?></span>
            </div>
            <div>
                <strong>Start Date:</strong> <?= !empty($project['start_date']) ? date('M d, Y', strtotime($project['start_date'])) : 'Not set' ?>
            </div>
            <div>
                <strong>End Date:</strong> <?= !empty($project['end_date']) ? date('M d, Y', strtotime($project['end_date'])) : 'Not set' ?>
            </div>
            <div>
                <strong>Visibility:</strong> <span class="text-capitalize"><?= htmlspecialchars($project['visibility']) ?></span>
            </div>
        </div>

        <!-- Progress Bar -->
        <div style="margin-top:20px;">
            <div style="display:flex; justify-content:space-between; font-weight:600; color:#475569; margin-bottom:6px; font-size:13px;">
                <span>Overall Progress</span>
                <span style="color:#024442; font-weight:700;"><?= intval($project['progress']) ?>%</span>
            </div>
            <div style="background:#e2e8f0; height:10px; border-radius:6px; overflow:hidden;">
                <div style="background:#024442; width: <?= intval($project['progress']) ?>%; height: 100%;"></div>
            </div>
        </div>
    </div>

    <style>
        .pm-nav-tabs-wrapper {
            width: 100%;
            max-width: 100%;
            overflow-x: auto;
            overflow-y: hidden;
            -webkit-overflow-scrolling: touch;
            border-bottom: 2px solid #e2e8f0;
            margin-bottom: 24px;
            scrollbar-width: thin;
            scrollbar-color: #cbd5e1 #f8fafc;
            padding-bottom: 2px;
            cursor: grab;
            user-select: none;
            -webkit-user-select: none;
        }
        .pm-nav-tabs-wrapper.is-dragging {
            cursor: grabbing;
        }
        .pm-nav-tabs-wrapper::-webkit-scrollbar {
            height: 6px;
        }
        .pm-nav-tabs-wrapper::-webkit-scrollbar-track {
            background: #f8fafc;
            border-radius: 4px;
        }
        .pm-nav-tabs-wrapper::-webkit-scrollbar-thumb {
            background: #cbd5e1;
            border-radius: 4px;
        }
        .pm-nav-tabs-wrapper::-webkit-scrollbar-thumb:hover {
            background: #94a3b8;
        }
        .pm-nav-tabs {
            display: inline-flex !important;
            flex-direction: row !important;
            flex-wrap: nowrap !important;
            white-space: nowrap !important;
            border-bottom: none !important;
            margin: 0 !important;
            padding: 0 !important;
            gap: 2px;
            list-style: none;
        }
        .pm-nav-tabs .nav-item {
            flex-shrink: 0 !important;
            display: inline-block !important;
        }
        .pm-nav-tabs .nav-link {
            display: inline-flex !important;
            align-items: center !important;
            gap: 8px !important;
            white-space: nowrap !important;
            padding: 12px 18px !important;
            font-size: 14px !important;
            font-weight: 600 !important;
            border: none !important;
            border-bottom: 3px solid transparent !important;
            background: transparent !important;
            color: #64748b !important;
            margin-bottom: -2px;
            text-decoration: none;
            transition: color 0.15s ease, border-color 0.15s ease;
        }
        .pm-nav-tabs .nav-link:hover {
            color: #024442 !important;
        }
        .pm-nav-tabs .nav-link.active {
            color: #024442 !important;
            border-bottom-color: #024442 !important;
            font-weight: 700 !important;
            background: transparent !important;
        }
        .pm-nav-tabs .badge {
            font-size: 11px;
            padding: 3px 7px;
            border-radius: 10px;
        }
    </style>

    <!-- Navigation Tabs (Horizontally Scrollable Inline) -->
    <div class="pm-nav-tabs-wrapper">
        <ul class="nav nav-tabs pm-nav-tabs">
            <li class="nav-item">
                <a class="nav-link <?= $active_tab === 'overview' ? 'active' : '' ?>" href="project_details.php?id=<?= $project_id ?>&tab=overview">
                    <i class="fas fa-chart-pie"></i> Overview & KPIs
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $active_tab === 'deliverables' ? 'active' : '' ?>" href="project_details.php?id=<?= $project_id ?>&tab=deliverables">
                    <i class="fas fa-box-open"></i> Milestones & Deliverables
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $active_tab === 'tasks' ? 'active' : '' ?>" href="project_details.php?id=<?= $project_id ?>&tab=tasks">
                    <i class="fas fa-tasks"></i> Tasks (<?= count($all_project_tasks) ?>)
                </a>
            </li>
            <?php if ($is_super_admin): ?>
            <li class="nav-item">
                <a class="nav-link <?= $active_tab === 'client-requests' ? 'active' : '' ?>" href="project_details.php?id=<?= $project_id ?>&tab=client-requests">
                    <i class="fas fa-clipboard-list"></i> Pending from Client
                    <?php if ($kpis['pending_client_requests'] > 0): ?>
                        <span class="badge bg-danger ms-1"><?= $kpis['pending_client_requests'] ?></span>
                    <?php endif; ?>
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $active_tab === 'client-queries' ? 'active' : '' ?>" href="project_details.php?id=<?= $project_id ?>&tab=client-queries">
                    <i class="fas fa-question-circle"></i> Client Queries
                    <?php if ($kpis['open_client_queries'] > 0): ?>
                        <span class="badge bg-secondary ms-1"><?= $kpis['open_client_queries'] ?></span>
                    <?php endif; ?>
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $active_tab === 'progress-reports' ? 'active' : '' ?>" href="project_details.php?id=<?= $project_id ?>&tab=progress-reports">
                    <i class="fas fa-chart-line"></i> Progress Reports
                    <?php if (count($project_progress_reports) > 0): ?>
                        <span class="badge bg-success ms-1"><?= count($project_progress_reports) ?></span>
                    <?php endif; ?>
                </a>
            </li>
            <?php endif; ?>
            <li class="nav-item">
                <a class="nav-link <?= $active_tab === 'updates' ? 'active' : '' ?>" href="project_details.php?id=<?= $project_id ?>&tab=updates">
                    <i class="fas fa-bullhorn"></i> Updates & Discussion
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $active_tab === 'invoices' ? 'active' : '' ?>" href="project_details.php?id=<?= $project_id ?>&tab=invoices">
                    <i class="fas <?= $is_super_admin ? 'fa-file-invoice-dollar' : 'fa-folder-open' ?>"></i> <?= $is_super_admin ? 'Invoices & Files' : 'Project Files' ?>
                </a>
            </li>
        </ul>
    </div>

    <!-- ======================================================================= -->
    <!-- TAB 1: OVERVIEW & KPIS                                                  -->
    <!-- ======================================================================= -->
    <?php if ($active_tab === 'overview'): ?>
    <div style="display:flex; flex-direction:column; gap:24px;">
        <!-- Clean KPI Metric Cards (Zero Emojis, High Readability) -->
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px;">
            <div style="background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 18px;">
                <div style="font-size: 12px; font-weight: 600; color: #64748b; text-transform: uppercase;">Milestone Progress</div>
                <div style="font-size: 26px; font-weight: 800; color: #024442; margin-top: 6px;">
                    <?= $kpis['completed_milestones'] ?> / <?= $kpis['total_milestones'] ?>
                    <small style="font-size: 14px; font-weight: 600; color: #64748b;">(<?= $kpis['milestone_progress'] ?>%)</small>
                </div>
            </div>

            <div style="background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 18px;">
                <div style="font-size: 12px; font-weight: 600; color: #64748b; text-transform: uppercase;">Tasks Velocity</div>
                <div style="font-size: 26px; font-weight: 800; color: #0284c7; margin-top: 6px;">
                    <?= $kpis['completed_tasks'] ?> / <?= $kpis['total_tasks'] ?>
                    <small style="font-size: 14px; font-weight: 600; color: #64748b;">(<?= $kpis['task_completion_rate'] ?>%)</small>
                </div>
            </div>

            <div style="background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 18px;">
                <div style="font-size: 12px; font-weight: 600; color: #64748b; text-transform: uppercase;">Overdue Tasks</div>
                <div style="font-size: 26px; font-weight: 800; color: <?= $kpis['overdue_tasks'] > 0 ? '#ef4444' : '#10b981' ?>; margin-top: 6px;">
                    <?= $kpis['overdue_tasks'] ?>
                </div>
            </div>

            <?php if ($is_super_admin): ?>
            <div style="background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 18px;">
                <div style="font-size: 12px; font-weight: 600; color: #64748b; text-transform: uppercase;">Pending from Client</div>
                <div style="font-size: 26px; font-weight: 800; color: <?= $kpis['blocker_client_requests'] > 0 ? '#ef4444' : ($kpis['pending_client_requests'] > 0 ? '#f59e0b' : '#10b981') ?>; margin-top: 6px;">
                    <?= $kpis['pending_client_requests'] ?>
                    <?php if ($kpis['blocker_client_requests'] > 0): ?>
                        <small style="font-size: 12px; color: #ef4444; font-weight: 700;">(<?= $kpis['blocker_client_requests'] ?> Blockers)</small>
                    <?php endif; ?>
                </div>
            </div>

            <div style="background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 18px;">
                <div style="font-size: 12px; font-weight: 600; color: #64748b; text-transform: uppercase;">Open Client Queries</div>
                <div style="font-size: 26px; font-weight: 800; color: <?= $kpis['open_client_queries'] > 0 ? '#f59e0b' : '#64748b' ?>; margin-top: 6px;">
                    <?= $kpis['open_client_queries'] ?>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- 2-Column Content Layout -->
        <div style="display: grid; grid-template-columns: 2fr 1fr; gap: 24px; align-items: start;">
            <div style="display:flex; flex-direction:column; gap:24px;">
                <!-- Description -->
                <div class="card" style="border: 1px solid #e2e8f0; border-radius: 12px; background:#fff;">
                    <div class="card-header" style="background:#fff; border-bottom: 1px solid #f1f5f9; padding: 16px 20px;">
                        <h2 class="card-title" style="margin:0; font-size:16px; font-weight:700; color:#0f172a;"><i class="fas fa-file-alt text-muted"></i> Project Scope & Description</h2>
                    </div>
                    <div style="padding: 20px; font-size: 14.5px; color:#334155; line-height: 1.7;">
                        <?= !empty($project['description']) ? nl2br(htmlspecialchars($project['description'])) : 'No internal description provided.' ?>
                    </div>
                </div>

                <!-- Internal Notes -->
                <?php if (!empty($project['internal_notes']) && $can_edit): ?>
                <div class="card" style="border: 1px solid #fef3c7; border-radius: 12px; background:#fffdf5;">
                    <div class="card-header" style="background:#fffbeb; border-bottom: 1px solid #fef3c7; padding: 14px 20px;">
                        <h2 class="card-title" style="margin:0; font-size:15px; font-weight:700; color:#92400e;"><i class="fas fa-lock"></i> Confidential Internal Notes</h2>
                    </div>
                    <div style="padding: 18px; font-size: 14px; color:#78350f; line-height: 1.6;">
                        <?= nl2br(htmlspecialchars($project['internal_notes'])) ?>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Milestone Roadmap Timeline -->
                <div class="card" style="border: 1px solid #e2e8f0; border-radius: 12px; background:#fff;">
                    <div class="card-header" style="background:#fff; border-bottom: 1px solid #f1f5f9; padding: 16px 20px; display:flex; justify-content:space-between; align-items:center;">
                        <h2 class="card-title" style="margin:0; font-size:16px; font-weight:700; color:#0f172a;"><i class="fas fa-map-marker-alt text-muted"></i> Milestones Roadmap</h2>
                        <a href="project_details.php?id=<?= $project_id ?>&tab=deliverables" style="font-size:12.5px; color:#024442; font-weight:600; text-decoration:none;">Manage Milestones &rarr;</a>
                    </div>
                    <div style="padding: 20px;">
                        <?php if (!empty($milestones)): ?>
                            <div style="display:flex; flex-direction:column; gap:16px;">
                                <?php foreach ($milestones as $m):
                                    $isCompleted = ($m['status'] === 'completed');
                                    $isInProgress = ($m['status'] === 'in_progress');
                                ?>
                                <div style="display:flex; gap:16px; align-items:flex-start;">
                                    <div style="width:28px; height:28px; border-radius:50%; background:<?= $isCompleted ? '#ecfdf5' : ($isInProgress ? '#eff6ff' : '#f1f5f9') ?>; color:<?= $isCompleted ? '#059669' : ($isInProgress ? '#2563eb' : '#94a3b8') ?>; border:1px solid <?= $isCompleted ? '#a7f3d0' : ($isInProgress ? '#bfdbfe' : '#e2e8f0') ?>; display:flex; align-items:center; justify-content:center; font-size:12px; flex-shrink:0; margin-top:2px;">
                                        <i class="fas <?= $isCompleted ? 'fa-check' : ($isInProgress ? 'fa-circle-notch fa-spin' : 'fa-circle') ?>"></i>
                                    </div>
                                    <div style="flex:1;">
                                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                                            <span style="font-weight:700; font-size:14.5px; color:#1e293b;"><?= htmlspecialchars($m['title']) ?></span>
                                            <span class="badge" style="background:<?= $isCompleted ? '#ecfdf5;color:#059669;' : ($isInProgress ? '#eff6ff;color:#2563eb;' : '#f1f5f9;color:#64748b;') ?>">
                                                <?= ucfirst($m['status']) ?>
                                            </span>
                                        </div>
                                        <?php if (!empty($m['description'])): ?>
                                            <p style="margin:4px 0 0; font-size:13px; color:#64748b;"><?= htmlspecialchars($m['description']) ?></p>
                                        <?php endif; ?>
                                        <div style="font-size:12px; color:#94a3b8; margin-top:4px;">
                                            Due: <?= !empty($m['due_date']) ? date('M d, Y', strtotime($m['due_date'])) : 'Flexible' ?>
                                        </div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div style="color:#94a3b8; font-size:13.5px; text-align:center; padding:16px;">
                                No milestones created yet. Go to <a href="project_details.php?id=<?= $project_id ?>&tab=deliverables" style="color:#024442; font-weight:600;">Milestones & Deliverables</a> to set up the project roadmap.
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Right Column -->
            <div style="display:flex; flex-direction:column; gap:24px;">
                <!-- Team Members Card -->
                <div class="card" style="border: 1px solid #e2e8f0; border-radius: 12px; background:#fff; padding:20px;">
                    <h3 style="margin:0 0 16px; font-size:16px; font-weight:700; color:#0f172a;"><i class="fas fa-users text-muted"></i> Assigned Team</h3>
                    <?php if ($team_members && $team_members->num_rows > 0): ?>
                        <div style="display:flex; flex-direction:column; gap:12px;">
                            <?php while ($tm = $team_members->fetch_assoc()):
                                $init = strtoupper(substr($tm['name'], 0, 1));
                            ?>
                            <div style="display:flex; gap:12px; align-items:center;">
                                <div style="width:34px; height:34px; border-radius:50%; background:#e0f2fe; color:#0369a1; font-weight:700; display:flex; align-items:center; justify-content:center; font-size:13px;">
                                    <?= $init ?>
                                </div>
                                <div>
                                    <div style="font-weight:700; font-size:13.5px; color:#1e293b;"><?= htmlspecialchars($tm['name']) ?></div>
                                    <div style="font-size:11.5px; color:#64748b; text-transform:capitalize;"><?= htmlspecialchars($tm['role']) ?></div>
                                </div>
                            </div>
                            <?php endwhile; ?>
                        </div>
                    <?php else: ?>
                        <div style="color:#94a3b8; font-size:13px;">No team members assigned yet.</div>
                    <?php endif; ?>
                </div>

                <!-- Progress Control -->
                <?php if ($can_edit): ?>
                <div class="card" style="border: 1px solid #e2e8f0; border-radius: 12px; background:#fff; padding:20px;">
                    <h3 style="margin:0 0 12px; font-size:16px; font-weight:700; color:#0f172a;"><i class="fas fa-sliders-h text-muted"></i> Progress Override</h3>
                    <form method="POST">
                        <input type="hidden" name="manual_progress_override" value="1">
                        <div class="mb-3">
                            <label style="font-size:13px; color:#64748b; display:block; margin-bottom:4px;">Adjust Completed %:</label>
                            <input type="number" name="progress_override" min="0" max="100" value="<?= intval($project['progress']) ?>" class="form-control form-control-sm" required style="font-size:13.5px;">
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm" style="width:100%; background:#024442; border:none; padding:7px 0; font-weight:600;">Update & Notify Client</button>
                    </form>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ======================================================================= -->
    <!-- TAB 2: MILESTONES & DELIVERABLES                                        -->
    <!-- ======================================================================= -->
    <?php if ($active_tab === 'deliverables'): ?>
    <div style="display:flex; flex-direction:column; gap:24px;">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
            <div>
                <h3 style="margin:0; font-size:18px; font-weight:700; color:#0f172a;">Project Milestones & Deliverables</h3>
                <p style="margin:2px 0 0; font-size:13px; color:#64748b;">Package deliverables under milestones for client sign-off and review tracking.</p>
            </div>
            <?php if ($can_edit): ?>
            <div style="display:flex; gap:10px;">
                <button class="btn btn-sm" onclick="document.getElementById('modalAddMilestone').style.display='flex'" style="background:#fff; border:1px solid #cbd5e1; color:#024442; font-weight:600; padding:6px 14px; border-radius:6px;">
                    <i class="fas fa-plus"></i> Add Milestone
                </button>
                <button class="btn btn-sm btn-primary" onclick="document.getElementById('modalAddDeliverable').style.display='flex'" style="background:#024442; border:none; font-weight:600; padding:6px 14px; border-radius:6px;">
                    <i class="fas fa-box-open"></i> Package Deliverable
                </button>
            </div>
            <?php endif; ?>
        </div>

        <?php if (!empty($milestones)): ?>
            <div style="display:flex; flex-direction:column; gap:20px;">
                <?php foreach ($milestones as $m):
                    $m_id = intval($m['id']);
                    $m_delivs = array_filter($deliverables, function($d) use ($m_id) {
                        return intval($d['milestone_id']) === $m_id;
                    });
                ?>
                <div class="card" style="border: 1px solid #e2e8f0; border-radius: 12px; background:#fff; overflow:hidden;">
                    <div style="background:#fafbfc; border-bottom:1px solid #e2e8f0; padding:16px 20px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                        <div>
                            <span style="font-size:11.5px; font-weight:700; color:#64748b; text-transform:uppercase;">Phase <?= $m['order_num'] ?></span>
                            <h4 style="margin:2px 0 0; font-size:16px; font-weight:700; color:#0f172a;"><?= htmlspecialchars($m['title']) ?></h4>
                            <div style="font-size:12px; color:#64748b; margin-top:2px;">
                                Due Date: <?= !empty($m['due_date']) ? date('M d, Y', strtotime($m['due_date'])) : 'Flexible' ?>
                            </div>
                        </div>
                        <div style="display:flex; align-items:center; gap:10px;">
                            <form method="POST" style="margin:0; display:inline-block;">
                                <input type="hidden" name="update_milestone_status" value="1">
                                <input type="hidden" name="milestone_id" value="<?= $m['id'] ?>">
                                <select name="status" onchange="this.form.submit()" class="form-select form-select-sm" style="font-size:12px; padding:4px 8px; width:auto; display:inline-block;">
                                    <option value="pending" <?= $m['status'] === 'pending' ? 'selected' : '' ?>>Pending</option>
                                    <option value="in_progress" <?= $m['status'] === 'in_progress' ? 'selected' : '' ?>>In Progress</option>
                                    <option value="completed" <?= $m['status'] === 'completed' ? 'selected' : '' ?>>Completed</option>
                                </select>
                            </form>
                            <?php if ($can_edit): ?>
                                <a href="project_details.php?id=<?= $project_id ?>&tab=deliverables&action=delete_milestone&milestone_id=<?= (int)$m['id'] ?>&_csrf_token=<?= urlencode(gfx_csrf_token()) ?>" onclick="return confirm('Delete this milestone?')" class="text-danger" style="font-size:13px; text-decoration:none;" title="Delete Milestone">
                                    <i class="fas fa-trash-alt"></i>
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div style="padding:20px;">
                        <?php if (!empty($m['description'])): ?>
                            <p style="font-size:13.5px; color:#475569; margin-bottom:16px; line-height:1.6;"><?= nl2br(htmlspecialchars($m['description'])) ?></p>
                        <?php endif; ?>

                        <!-- Deliverables in Milestone -->
                        <h5 style="font-size:13px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:12px;">Deliverable Items</h5>
                        <?php if (!empty($m_delivs)): ?>
                            <div style="display:flex; flex-direction:column; gap:10px;">
                                <?php foreach ($m_delivs as $del): ?>
                                <div style="border:1px solid #e2e8f0; border-radius:8px; padding:14px; background:#fff; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                                    <div>
                                        <div style="font-weight:700; font-size:14px; color:#1e293b;">
                                            <?= htmlspecialchars($del['title']) ?>
                                            <span style="font-size:12px; font-weight:600; color:#64748b;">(v<?= htmlspecialchars($del['version']) ?>)</span>
                                        </div>
                                        <?php if (!empty($del['specs'])): ?>
                                            <div style="font-size:12.5px; color:#64748b; margin-top:2px;"><?= htmlspecialchars($del['specs']) ?></div>
                                        <?php endif; ?>
                                        <div style="display:flex; gap:12px; margin-top:6px; font-size:12px;">
                                            <?php if (!empty($del['deliverable_file'])): ?>
                                                <a href="<?= htmlspecialchars($del['deliverable_file']) ?>" target="_blank" style="color:#024442; text-decoration:none; font-weight:600;">
                                                    <i class="fas fa-file-download"></i> Download File
                                                </a>
                                            <?php endif; ?>
                                            <?php if (!empty($del['live_preview_url']) && ($safe_prev = gfx_safe_url($del['live_preview_url'], '')) !== ''): ?>
                                                <a href="<?= htmlspecialchars($safe_prev) ?>" target="_blank" rel="noopener noreferrer" style="color:#2563eb; text-decoration:none; font-weight:600;">
                                                    <i class="fas fa-external-link-alt"></i> Preview Link
                                                </a>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <div style="display:flex; align-items:center; gap:12px;">
                                        <?php if ($del['signoff_status'] === 'approved'): ?>
                                            <span class="badge bg-success"><i class="fas fa-check"></i> Approved</span>
                                        <?php elseif ($del['signoff_status'] === 'pending_review'): ?>
                                            <span class="badge bg-warning text-dark"><i class="fas fa-clock"></i> Client Reviewing</span>
                                        <?php elseif ($del['signoff_status'] === 'revision_requested'): ?>
                                            <span class="badge bg-danger"><i class="fas fa-redo"></i> Revisions Requested</span>
                                        <?php else: ?>
                                            <span class="badge bg-light text-muted border">Draft</span>
                                        <?php endif; ?>

                                        <?php if ($can_edit): ?>
                                            <?php if ($del['signoff_status'] === 'draft' || $del['signoff_status'] === 'revision_requested'): ?>
                                                <a href="project_details.php?id=<?= $project_id ?>&tab=deliverables&action=submit_deliverable_review&deliv_id=<?= (int)$del['id'] ?>&_csrf_token=<?= urlencode(gfx_csrf_token()) ?>" class="btn btn-sm btn-outline-primary" style="font-size:12px; padding:3px 10px; border-radius:5px;">
                                                    Submit to Client
                                                </a>
                                            <?php endif; ?>
                                            <a href="project_details.php?id=<?= $project_id ?>&tab=deliverables&action=delete_deliverable&deliv_id=<?= (int)$del['id'] ?>&_csrf_token=<?= urlencode(gfx_csrf_token()) ?>" onclick="return confirm('Remove deliverable?')" class="text-muted" title="Delete">
                                                <i class="fas fa-trash-alt"></i>
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div style="font-size:13px; color:#94a3b8; font-style:italic;">No deliverable items packaged for this phase yet.</div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="card" style="border: 1px solid #e2e8f0; border-radius: 12px; background:#fff; padding:36px; text-align:center; color:#94a3b8;">
                <p style="margin:0; font-size:14px;">No milestones created yet. Add your first milestone phase above.</p>
            </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- ======================================================================= -->
    <!-- TAB 3: TASKS & KANBAN BOARD (CLICKUP / LINEAR WORKSPACE STYLE)          -->
    <!-- ======================================================================= -->
    <?php if ($active_tab === 'tasks'):
        $proj_task_columns = [
            'Pending'     => ['title' => 'To-do',        'badge_class' => 'badge-todo',     'db_status' => 'Pending'],
            'In Progress' => ['title' => 'In Progress',  'badge_class' => 'badge-progress', 'db_status' => 'In Progress'],
            'In Review'   => ['title' => 'Review Ready', 'badge_class' => 'badge-review',   'db_status' => 'In Review'],
            'Completed'   => ['title' => 'Completed',    'badge_class' => 'badge-complete', 'db_status' => 'Completed']
        ];
    ?>
    <div class="workspace-wrapper project-tasks-workspace">
        <!-- Top Workspace Bar for Project -->
        <div class="workspace-header">
            <div class="header-left-col">
                <div class="d-flex align-items-center gap-3">
                    <h3 class="workspace-title mb-0" style="font-size: 20px;">Project Tasks</h3>
                    <span class="badge bg-light text-dark border px-2 py-1" style="font-size: 12px; font-weight: 600;">
                        <?= count($all_project_tasks) ?> <?= count($all_project_tasks) === 1 ? 'task' : 'tasks' ?>
                    </span>
                </div>
                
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
                <!-- Filters Toggle button -->
                <button type="button" class="btn-ctrl-action" id="btnToggleProjFilters" onclick="toggleProjFilterBar()">
                    <i class="fas fa-sliders-h"></i>
                    <span>Filters</span>
                </button>

                <!-- Export PDF button (Preserved) -->
                <a href="export_project_tasks_pdf.php?id=<?= $project_id ?>" target="_blank" class="btn-ctrl-action text-danger border-danger-subtle">
                    <i class="fas fa-file-pdf"></i>
                    <span>Export PDF</span>
                </a>

                <?php if ($can_edit): ?>
                <!-- Bulk CSV Upload button -->
                <button type="button" class="btn-ctrl-action" onclick="openBulkCsvTasksModal('Pending')" title="Bulk upload tasks from a CSV file">
                    <i class="fas fa-file-csv"></i>
                    <span>Import CSV</span>
                </button>
                <!-- Primary Add Task button -->
                <button type="button" class="btn-primary-add" onclick="openProjectAddTaskModal('Pending')">
                    <i class="fas fa-plus"></i>
                    <span>Add Task</span>
                </button>
                <?php endif; ?>
            </div>
        </div>

        <!-- Collapsible Filter Bar -->
        <div class="workspace-filter-bar" id="projFilterBarContainer">
            <div class="filter-form">
                <div class="filter-input-wrap search-box">
                    <i class="fas fa-search"></i>
                    <input type="text" placeholder="Search tasks, titles, tags, milestones..." class="form-ctrl-compact" id="projLiveSearchInput">
                </div>

                <div class="filter-input-wrap">
                    <select class="form-ctrl-compact" id="projFilterAssignee" onchange="applyProjClientFilters()">
                        <option value="">All Assignees</option>
                        <?php foreach ($active_task_users as $u): ?>
                        <option value="<?= $u['user_id'] ?>"><?= htmlspecialchars($u['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-input-wrap">
                    <select class="form-ctrl-compact" id="projFilterPriority" onchange="applyProjClientFilters()">
                        <option value="">All Priorities</option>
                        <option value="High">High Priority</option>
                        <option value="Medium">Medium Priority</option>
                        <option value="Low">Low Priority</option>
                    </select>
                </div>

                <?php if (!empty($milestones)): ?>
                <div class="filter-input-wrap">
                    <select class="form-ctrl-compact" id="projFilterMilestone" onchange="applyProjClientFilters()">
                        <option value="">All Milestones</option>
                        <?php foreach ($milestones as $m): ?>
                        <option value="<?= $m['id'] ?>">Phase <?= $m['order_num'] ?>: <?= htmlspecialchars($m['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>

                <button type="button" class="btn-clear-filter" onclick="resetProjFilters()">
                    <i class="fas fa-times"></i> Reset
                </button>
            </div>
        </div>

        <!-- MAIN VIEWS CONTAINER -->
        <div class="workspace-main-views">

            <!-- 1. BOARD VIEW -->
            <div class="view-panel active" id="view-board">
                <div class="kanban-grid-wrapper">
                    <?php foreach ($proj_task_columns as $status_key => $col_meta): 
                        $col_tasks = $kanban_tasks[$status_key] ?? [];
                        $task_count = count($col_tasks);
                    ?>
                    <div class="kanban-column" data-status="<?= $status_key ?>">
                        <div class="column-header">
                            <div class="col-title-group">
                                <span class="col-title-text"><?= htmlspecialchars($col_meta['title']) ?></span>
                                <span class="col-counter-badge" id="proj-badge-count-<?= $status_key ?>"><?= $task_count ?></span>
                            </div>
                            <?php if ($can_edit): ?>
                            <div class="col-header-actions">
                                <button type="button" class="btn-col-action" title="Add task to <?= htmlspecialchars($col_meta['title']) ?>" onclick="openProjectAddTaskModal('<?= $status_key ?>')">
                                    <i class="fas fa-plus"></i>
                                </button>
                            </div>
                            <?php endif; ?>
                        </div>

                        <!-- Droppable container -->
                        <div class="kanban-cards-list" data-status="<?= $status_key ?>">
                            <?php if ($task_count === 0): ?>
                            <!-- Empty State matching design -->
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
                                <?php if ($can_edit): ?>
                                <button type="button" class="btn-create-task-empty" onclick="openProjectAddTaskModal('<?= $status_key ?>')">
                                    + Create Task
                                </button>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>

                            <?php foreach ($col_tasks as $tk):
                                $badge = getTaskTypeBadge($tk['task_type'] ?? '', $tk['priority'] ?? 'Medium', $tk['milestone_name'] ?? '');
                                $avatar = getAvatarStyle($tk['assigned_name'] ?? '');
                                $initials = getUserInitials($tk['assigned_name'] ?? '');
                                $is_overdue = (!empty($tk['due_date']) && strtotime($tk['due_date']) < strtotime(date('Y-m-d')) && $tk['status'] !== 'Completed');
                                $est_str = ($tk['estimated_hours'] > 0) ? formatDuration($tk['estimated_hours']) : '3h';
                                $log_str = formatDuration($tk['logged_hours'] ?? 0);
                            ?>
                            <div class="kanban-task-card" draggable="true" data-id="<?= $tk['id'] ?>" data-status="<?= $status_key ?>" data-priority="<?= htmlspecialchars($tk['priority'] ?? 'Medium') ?>" data-assignee="<?= intval($tk['assigned_to'] ?? 0) ?>" data-assignees="<?= htmlspecialchars($tk['assignee_ids_csv'] ?? '') ?>" data-group="<?= !empty($tk['is_group']) ? '1' : '0' ?>" data-milestone="<?= intval($tk['milestone_id'] ?? 0) ?>">
                                <!-- Card Top: Tag + Assignee Avatar -->
                                <div class="card-top-row">
                                    <div style="display:flex;align-items:center;gap:5px;flex-wrap:wrap;">
                                        <span class="task-tag-chip" style="background: <?= $badge['bg'] ?>; color: <?= $badge['color'] ?>; border: 1px solid <?= $badge['border'] ?>;">
                                            <?= htmlspecialchars($badge['label']) ?>
                                        </span>
                                        <?php if (!empty($tk['is_group'])): ?>
                                        <span title="Grouped Task (<?= count($tk['assignees']) ?> members): <?= htmlspecialchars($tk['assignees_names']) ?>" style="display:inline-flex;align-items:center;gap:4px;font-size:10.5px;font-weight:700;padding:2px 7px;border-radius:999px;background:#e0f2fe;color:#0369a1;border:1px solid #bae6fd;">
                                            <i class="fas fa-users" style="font-size:9.5px;color:#0369a1 !important;"></i> Group (<?= count($tk['assignees']) ?>)
                                        </span>
                                        <?php endif; ?>
                                    </div>

                                    <div class="card-top-right">
                                        <?= renderTaskAvatarStackHtml($tk['assignees'] ?? [], 3, 26) ?>
                                        <div class="dropdown d-inline-block">
                                            <button type="button" class="btn-card-more" data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false" onclick="event.stopPropagation();">
                                                <i class="fas fa-ellipsis-v"></i>
                                            </button>
                                            <ul class="dropdown-menu dropdown-menu-end shadow-sm border-0">
                                                <li><a class="dropdown-item" href="javascript:void(0)" onclick="openProjectEditTaskModal(<?= $tk['id'] ?>)"><i class="fas fa-edit me-2 text-muted"></i> Edit Task</a></li>
                                                <li><a class="dropdown-item" href="task_details.php?id=<?= $tk['id'] ?>" target="_blank"><i class="fas fa-external-link-alt me-2 text-muted"></i> View Details</a></li>
                                                <li><hr class="dropdown-divider"></li>
                                                <li><h6 class="dropdown-header">Move to:</h6></li>
                                                <li><a class="dropdown-item" href="javascript:void(0)" onclick="quickMoveProjTask(<?= $tk['id'] ?>, 'Pending')"><i class="fas fa-clipboard-list me-2 text-secondary"></i> To-do</a></li>
                                                <li><a class="dropdown-item" href="javascript:void(0)" onclick="quickMoveProjTask(<?= $tk['id'] ?>, 'In Progress')"><i class="fas fa-bolt me-2 text-warning"></i> In Progress</a></li>
                                                <li><a class="dropdown-item" href="javascript:void(0)" onclick="quickMoveProjTask(<?= $tk['id'] ?>, 'In Review')"><i class="fas fa-search me-2 text-info"></i> Review Ready</a></li>
                                                <li><a class="dropdown-item" href="javascript:void(0)" onclick="quickMoveProjTask(<?= $tk['id'] ?>, 'Completed')"><i class="fas fa-check-circle me-2 text-success"></i> Completed</a></li>
                                                <?php if ($can_edit || $tk['created_by'] == $user_id): ?>
                                                <li><hr class="dropdown-divider"></li>
                                                <li><a class="dropdown-item text-danger" href="javascript:void(0)" onclick="deleteProjTask(<?= $tk['id'] ?>)"><i class="fas fa-trash-alt me-2"></i> Delete</a></li>
                                                <?php endif; ?>
                                            </ul>
                                        </div>
                                    </div>
                                </div>

                                <!-- Card Title -->
                                <a href="task_details.php?id=<?= $tk['id'] ?>" class="task-title-text" onclick="event.stopPropagation();" title="View Task Details">
                                    <?= htmlspecialchars($tk['title']) ?>
                                </a>

                                <?php if (!empty($tk['description'])): ?>
                                <div class="task-snippet-text">
                                    <?= htmlspecialchars(mb_strimwidth($tk['description'], 0, 75, '...')) ?>
                                </div>
                                <?php endif; ?>

                                <!-- Card Middle: Date + Estimated Duration -->
                                <div class="card-schedule-row">
                                    <span class="schedule-pill <?= $is_overdue ? 'overdue' : '' ?>">
                                        <i class="far fa-calendar-alt"></i>
                                        <span><?= !empty($tk['due_date']) ? date('M d', strtotime($tk['due_date'])) : 'No date' ?></span>
                                    </span>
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
                                        <?php if (($tk['subtasks_count'] ?? 0) > 0): ?>
                                        <span class="metric-item" title="Subtasks completed">
                                            <i class="far fa-check-square"></i>
                                            <span><?= $tk['subtasks_done'] ?>/<?= $tk['subtasks_count'] ?></span>
                                        </span>
                                        <?php endif; ?>

                                        <span class="metric-item" title="Comments">
                                            <i class="far fa-comment-alt"></i>
                                            <span><?= intval($tk['comments_count'] ?? 0) ?></span>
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

            <!-- 2. LIST VIEW -->
            <div class="view-panel" id="view-list" style="display: none;">
                <div class="modern-list-container">
                    <div class="list-table-responsive">
                        <table class="modern-list-table">
                            <thead>
                                <tr>
                                    <th style="width: 40px;"><input type="checkbox" id="selectProjAllCheckbox"></th>
                                    <th>Task Title</th>
                                    <th>Tag / Phase</th>
                                    <th>Assignee</th>
                                    <th>Due Date</th>
                                    <th>Log / Est</th>
                                    <th>Priority</th>
                                    <th>Status</th>
                                    <th style="text-align: right;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($all_project_tasks)): ?>
                                <tr>
                                    <td colspan="9" class="text-center py-5 text-muted">
                                        <i class="far fa-clipboard fa-2x mb-3 d-block text-secondary"></i>
                                        No tasks found in this project.
                                    </td>
                                </tr>
                                <?php else: ?>
                                <?php foreach ($all_project_tasks as $tk): 
                                    $badge = getTaskTypeBadge($tk['task_type'] ?? '', $tk['priority'] ?? 'Medium', $tk['milestone_name'] ?? '');
                                    $avatar = getAvatarStyle($tk['assigned_name'] ?? '');
                                    $initials = getUserInitials($tk['assigned_name'] ?? '');
                                    $is_overdue = (!empty($tk['due_date']) && strtotime($tk['due_date']) < strtotime(date('Y-m-d')) && $tk['status'] !== 'Completed');
                                ?>
                                <tr class="list-row <?= $tk['status'] === 'Completed' ? 'task-completed-row' : '' ?>" data-id="<?= $tk['id'] ?>" data-priority="<?= htmlspecialchars($tk['priority'] ?? 'Medium') ?>" data-assignee="<?= intval($tk['assigned_to'] ?? 0) ?>" data-assignees="<?= htmlspecialchars($tk['assignee_ids_csv'] ?? '') ?>" data-group="<?= !empty($tk['is_group']) ? '1' : '0' ?>" data-milestone="<?= intval($tk['milestone_id'] ?? 0) ?>">
                                    <td>
                                        <input type="checkbox" class="task-checkbox" <?= $tk['status'] === 'Completed' ? 'checked' : '' ?> <?= !$can_edit ? 'disabled title="Only Admins or PMs can mark as Completed"' : '' ?> onchange="quickToggleProjComplete(<?= $tk['id'] ?>, this.checked)">
                                    </td>
                                    <td>
                                        <div class="list-task-title-cell">
                                            <a href="task_details.php?id=<?= $tk['id'] ?>" class="list-title" style="text-decoration:none; color:inherit;" title="View Task Details">
                                                <?= htmlspecialchars($tk['title']) ?>
                                            </a>
                                            <?php if (!empty($tk['description'])): ?>
                                             <span class="list-desc-hint"><?= htmlspecialchars(mb_strimwidth($tk['description'], 0, 50, '...')) ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <span class="task-tag-chip" style="background: <?= $badge['bg'] ?>; color: <?= $badge['color'] ?>; border: 1px solid <?= $badge['border'] ?>;">
                                            <?= htmlspecialchars($badge['label']) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div class="list-assignee-cell" title="<?= htmlspecialchars($tk['assignees_names'] ?: 'Unassigned') ?>" style="display:flex;align-items:center;gap:8px;">
                                            <?= renderTaskAvatarStackHtml($tk['assignees'] ?? [], 3, 24) ?>
                                            <?php if (!empty($tk['is_group'])): ?>
                                                <span><?= htmlspecialchars($tk['assignees'][0]['name']) ?> <strong style="color:#0369a1;font-size:11px;">+<?= count($tk['assignees']) - 1 ?></strong></span>
                                            <?php else: ?>
                                                <span><?= htmlspecialchars($tk['assigned_name'] ?: 'Unassigned') ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <span class="schedule-pill <?= $is_overdue ? 'overdue' : '' ?>">
                                            <?= !empty($tk['due_date']) ? date('M d, Y', strtotime($tk['due_date'])) : '—' ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="list-time-stats">
                                            <?= formatDuration($tk['logged_hours'] ?? 0) ?> / <?= formatDuration($tk['estimated_hours'] ?? 0) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="priority-pill priority-<?= strtolower($tk['priority'] ?: 'medium') ?>">
                                            <?= ucfirst($tk['priority'] ?: 'Medium') ?>
                                        </span>
                                    </td>
                                    <td>
                                        <select class="status-select-inline" onfocus="this.setAttribute('data-prev', this.value)" onchange="quickMoveProjTask(<?= $tk['id'] ?>, this.value, this)">
                                            <option value="Pending" <?= $tk['status'] === 'Pending' || $tk['status'] === 'Not Started' ? 'selected' : '' ?>>To-do</option>
                                            <option value="In Progress" <?= $tk['status'] === 'In Progress' ? 'selected' : '' ?>>In Progress</option>
                                            <option value="In Review" <?= ($tk['status'] === 'In Review' || $tk['status'] === 'Pending Review') ? 'selected' : '' ?>>Review Ready</option>
                                            <?php if ($can_edit): ?>
                                            <option value="Completed" <?= $tk['status'] === 'Completed' ? 'selected' : '' ?>>Completed</option>
                                            <?php else: ?>
                                            <option value="Completed" disabled <?= $tk['status'] === 'Completed' ? 'selected' : '' ?>>Completed (Admin Only)</option>
                                            <?php endif; ?>
                                        </select>
                                    </td>
                                    <td style="text-align: right;">
                                        <button class="btn-table-action" onclick="openProjectEditTaskModal(<?= $tk['id'] ?>)" title="Edit">
                                            <i class="fas fa-edit"></i>
                                        </button>
                                        <a href="task_details.php?id=<?= $tk['id'] ?>" target="_blank" class="btn-table-action" title="Details">
                                            <i class="fas fa-external-link-alt"></i>
                                        </a>
                                        <?php if ($can_edit || $tk['created_by'] == $user_id): ?>
                                        <button class="btn-table-action text-danger" onclick="deleteProjTask(<?= $tk['id'] ?>)" title="Delete">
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

            <!-- 3. CALENDAR VIEW -->
            <div class="view-panel" id="view-calendar" style="display: none;">
                <div class="modern-calendar-box">
                    <div class="calendar-top-bar">
                        <h4 class="cal-month-title mb-0"><?= date('F Y') ?></h4>
                        <button class="btn-ctrl-action" onclick="showToast('Calendar synced to project schedule')">Current Month</button>
                    </div>
                    <div class="calendar-week-headers">
                        <div>Sun</div><div>Mon</div><div>Tue</div><div>Wed</div><div>Thu</div><div>Fri</div><div>Sat</div>
                    </div>
                    <div class="calendar-days-grid">
                        <?php
                        $c_m = date('m'); $c_y = date('Y');
                        $first_day = mktime(0,0,0,$c_m,1,$c_y);
                        $days_count = date('t', $first_day);
                        $start_offset = date('w', $first_day);

                        $cal_map = [];
                        foreach ($all_project_tasks as $ctk) {
                            if (!empty($ctk['due_date'])) {
                                if (date('m', strtotime($ctk['due_date'])) == $c_m && date('Y', strtotime($ctk['due_date'])) == $c_y) {
                                    $d = intval(date('j', strtotime($ctk['due_date'])));
                                    $cal_map[$d][] = $ctk;
                                }
                            }
                        }

                        for ($i = 0; $i < $start_offset; $i++): ?>
                        <div class="cal-day-cell empty"></div>
                        <?php endfor; ?>

                        <?php for ($day = 1; $day <= $days_count; $day++): 
                            $is_today = ($day == date('j') && $c_m == date('m') && $c_y == date('Y'));
                            $day_tasks = $cal_map[$day] ?? [];
                        ?>
                        <div class="cal-day-cell <?= $is_today ? 'is-today' : '' ?>">
                            <div class="cal-day-num"><?= $day ?></div>
                            <div class="cal-task-chips">
                                <?php foreach ($day_tasks as $dtk): 
                                    $badge = getTaskTypeBadge($dtk['task_type'] ?? '', $dtk['priority'] ?? 'Medium', $dtk['milestone_name'] ?? '');
                                ?>
                                <a href="task_details.php?id=<?= $dtk['id'] ?>" class="cal-task-pill" title="<?= htmlspecialchars($dtk['title']) ?>" style="background: <?= $badge['bg'] ?>; color: <?= $badge['color'] ?>; display:block; text-decoration:none;">
                                    <?= htmlspecialchars(mb_strimwidth($dtk['title'], 0, 18, '..')) ?>
                                </a>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endfor; ?>
                    </div>
                </div>
            </div>

            <!-- 4. TABLE VIEW -->
            <div class="view-panel" id="view-table" style="display: none;">
                <div class="modern-list-container">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="mb-0 font-weight-bold">Summary Table View</h5>
                        <button type="button" class="btn-ctrl-action" onclick="exportProjTasksTableCSV()">
                            <i class="fas fa-file-export me-1"></i> Export CSV
                        </button>
                    </div>
                    <div class="list-table-responsive">
                        <table class="modern-list-table" id="exportProjSummaryTable">
                            <thead>
                                <tr>
                                    <th>#ID</th>
                                    <th>Title</th>
                                    <th>Milestone / Tag</th>
                                    <th>Assignee</th>
                                    <th>Status</th>
                                    <th>Priority</th>
                                    <th>Due Date</th>
                                    <th>Est. Hours</th>
                                    <th>Logged Hours</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($all_project_tasks as $tk): ?>
                                <tr>
                                    <td>#<?= $tk['id'] ?></td>
                                    <td><a href="task_details.php?id=<?= $tk['id'] ?>" style="color:#0f172a; text-decoration:none; font-weight:700;" onmouseover="this.style.color='#024442'" onmouseout="this.style.color='#0f172a'"><?= htmlspecialchars($tk['title']) ?></a></td>
                                    <td><?= htmlspecialchars($tk['milestone_name'] ?: ($tk['task_type'] ?: 'General')) ?></td>
                                    <td><?= htmlspecialchars($tk['assigned_name'] ?: 'Unassigned') ?></td>
                                    <td><span class="badge bg-light text-dark border"><?= htmlspecialchars($tk['status']) ?></span></td>
                                    <td><?= ucfirst($tk['priority']) ?></td>
                                    <td><?= !empty($tk['due_date']) ? $tk['due_date'] : '—' ?></td>
                                    <td><?= floatval($tk['estimated_hours']) ?>h</td>
                                    <td><?= floatval($tk['logged_hours'] ?? 0) ?>h</td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        </div>
    </div>

    <!-- Project tasks workspace styles loaded in <head> via assets/css/tasks_workspace.css -->
    <?php endif; ?>

    <!-- ======================================================================= -->
    <!-- TAB 4: PENDING FROM CLIENT (ASSET & INFORMATION REQUESTS)              -->
    <!-- ======================================================================= -->
    <?php if ($active_tab === 'client-requests' && $is_super_admin): ?>
    <div style="display:flex; flex-direction:column; gap:24px;">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
            <div>
                <h3 style="margin:0; font-size:18px; font-weight:700; color:#0f172a;">Client Information & Asset Requests</h3>
                <p style="margin:2px 0 0; font-size:13px; color:#64748b;">Track missing client assets and credentials that are blocking milestone delivery.</p>
            </div>
            <?php if ($can_edit): ?>
            <button class="btn btn-sm btn-primary" onclick="document.getElementById('modalAddClientRequest').style.display='flex'" style="background:#024442; border:none; font-weight:600; padding:6px 16px; border-radius:6px;">
                <i class="fas fa-plus"></i> Request Item from Client
            </button>
            <?php endif; ?>
        </div>

        <?php if (!empty($client_requests)): ?>
            <div style="display:flex; flex-direction:column; gap:16px;">
                <?php foreach ($client_requests as $req):
                    $isPending = ($req['status'] === 'requested' || $req['status'] === 'rejected');
                    $isSubmitted = ($req['status'] === 'submitted');
                    $isAccepted = ($req['status'] === 'accepted');
                ?>
                <div class="card" style="border: 1px solid <?= $isPending && $req['priority'] === 'blocker' ? '#fecaca' : '#e2e8f0' ?>; border-radius: 10px; padding: 20px; background:#fff;">
                    <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px; margin-bottom:10px;">
                        <div>
                            <?php if ($req['priority'] === 'blocker'): ?>
                                <span class="badge bg-danger text-uppercase me-2" style="font-size:10.5px;">Blocker</span>
                            <?php endif; ?>
                            <strong style="font-size:15px; color:#0f172a;"><?= htmlspecialchars($req['request_title']) ?></strong>
                            <div style="font-size:12px; color:#64748b; margin-top:2px;">
                                Type: <span class="text-capitalize"><?= htmlspecialchars($req['request_type']) ?></span> &bull; Due: <?= !empty($req['due_date']) ? date('M d, Y', strtotime($req['due_date'])) : 'Flexible' ?>
                            </div>
                        </div>
                        <div>
                            <?php if ($isAccepted): ?>
                                <span class="badge bg-success"><i class="fas fa-check"></i> Accepted & Verified</span>
                            <?php elseif ($isSubmitted): ?>
                                <span class="badge bg-warning text-dark"><i class="fas fa-clock"></i> Client Submitted - Needs Verification</span>
                            <?php elseif ($req['status'] === 'rejected'): ?>
                                <span class="badge bg-danger"><i class="fas fa-redo"></i> Re-upload Requested</span>
                            <?php else: ?>
                                <span class="badge bg-light text-muted border">Waiting for Client</span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if (!empty($req['instructions'])): ?>
                        <div style="font-size:13px; color:#475569; margin-bottom:12px; line-height:1.5;">
                            <strong>Instructions:</strong> <?= nl2br(htmlspecialchars($req['instructions'])) ?>
                        </div>
                    <?php endif; ?>

                    <!-- Submitted Data Preview & Actions -->
                    <?php if ($isSubmitted || $isAccepted): ?>
                    <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:12px 16px; margin-top:10px;">
                        <div style="font-size:12px; font-weight:700; color:#334155; margin-bottom:6px;">Client Submission:</div>
                        <?php if (!empty($req['submitted_file'])): ?>
                            <div style="margin-bottom:6px;">
                                <a href="<?= htmlspecialchars($req['submitted_file']) ?>" target="_blank" class="btn btn-sm btn-outline-secondary" style="font-size:12px;">
                                    <i class="fas fa-download"></i> Download Submitted Asset (<?= basename($req['submitted_file']) ?>)
                                </a>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($req['submitted_text'])): ?>
                            <div style="font-size:13px; color:#334155; background:#fff; border:1px solid #e2e8f0; padding:8px 12px; border-radius:4px; white-space:pre-wrap;">
                                <?= htmlspecialchars($req['submitted_text']) ?>
                            </div>
                        <?php endif; ?>

                        <!-- Verification Controls -->
                        <?php if ($isSubmitted && $can_edit): ?>
                        <div style="margin-top:12px; display:flex; gap:10px; align-items:center;">
                            <form method="POST" style="margin:0;">
                                <input type="hidden" name="verify_client_request" value="1">
                                <input type="hidden" name="request_id" value="<?= $req['id'] ?>">
                                <input type="hidden" name="decision" value="accept">
                                <button type="submit" class="btn btn-sm btn-success" style="font-size:12px; padding:4px 14px;">
                                    <i class="fas fa-check"></i> Accept Asset
                                </button>
                            </form>
                            <button type="button" class="btn btn-sm btn-outline-danger" onclick="openRejectModal(<?= $req['id'] ?>)" style="font-size:12px; padding:4px 14px;">
                                <i class="fas fa-times"></i> Request Re-upload
                            </button>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="card" style="border: 1px solid #e2e8f0; border-radius: 12px; background:#fff; padding:36px; text-align:center; color:#94a3b8;">
                <p style="margin:0; font-size:14px;">No asset or information requests created yet.</p>
            </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- ======================================================================= -->
    <!-- TAB 5: CLIENT QUERIES (HELPDESK TICKETS)                                -->
    <!-- ======================================================================= -->
    <?php if ($active_tab === 'client-queries' && $is_super_admin): ?>
    <div style="display:flex; flex-direction:column; gap:20px;">
        <div>
            <h3 style="margin:0; font-size:18px; font-weight:700; color:#0f172a;">Client Inquiries & Clarifications</h3>
            <p style="margin:2px 0 0; font-size:13px; color:#64748b;">Direct questions from client contacts with threaded team responses and internal notes.</p>
        </div>

        <?php if (!empty($client_queries)): ?>
            <div style="display:flex; flex-direction:column; gap:16px;">
                <?php foreach ($client_queries as $q):
                    $q_id = intval($q['id']);
                ?>
                <div class="card" style="border: 1px solid #e2e8f0; border-radius: 10px; padding: 20px; background:#fff;">
                    <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px; border-bottom:1px solid #f1f5f9; padding-bottom:12px; margin-bottom:12px;">
                        <div>
                            <span class="badge bg-light text-dark border text-capitalize me-2"><?= htmlspecialchars($q['category']) ?></span>
                            <strong style="font-size:15px; color:#0f172a;"><?= htmlspecialchars($q['subject']) ?></strong>
                            <div style="font-size:12px; color:#64748b; margin-top:2px;">
                                Asked by <?= htmlspecialchars($q['client_name']) ?> &bull; <?= date('M d, Y H:i', strtotime($q['created_at'])) ?>
                            </div>
                        </div>
                        <div style="display:flex; align-items:center; gap:8px;">
                            <span class="badge <?= $q['status'] === 'resolved' || $q['status'] === 'closed' ? 'bg-success' : 'bg-warning text-dark' ?> text-capitalize">
                                <?= htmlspecialchars($q['status']) ?>
                            </span>
                        </div>
                    </div>

                    <!-- Replies Thread -->
                    <?php
                    $reps = $conn->query("
                        SELECT qr.*, u.name as user_name, u.role as user_role
                        FROM project_query_replies qr
                        JOIN users u ON qr.user_id = u.user_id
                        WHERE qr.query_id = {$q_id}
                        ORDER BY qr.created_at ASC
                    ");
                    if ($reps && $reps->num_rows > 0):
                    ?>
                    <div style="display:flex; flex-direction:column; gap:10px; margin-bottom:16px;">
                        <?php while ($r = $reps->fetch_assoc()):
                            $isInternal = intval($r['is_internal']) === 1;
                        ?>
                        <div style="background:<?= $isInternal ? '#fffdf5' : '#f8fafc' ?>; border:1px solid <?= $isInternal ? '#fef3c7' : '#e2e8f0' ?>; border-left:3px solid <?= $isInternal ? '#f59e0b' : '#024442' ?>; padding:10px 14px; border-radius:6px;">
                            <div style="display:flex; justify-content:space-between; font-size:12px; color:#64748b; margin-bottom:4px;">
                                <strong>
                                    <?= htmlspecialchars($r['user_name']) ?> (<?= ucfirst($r['user_role']) ?>)
                                    <?php if ($isInternal): ?>
                                        <span class="badge bg-warning text-dark ms-1" style="font-size:10px;">Internal Note (Hidden from client)</span>
                                    <?php endif; ?>
                                </strong>
                                <span><?= date('M d, H:i', strtotime($r['created_at'])) ?></span>
                            </div>
                            <div style="font-size:13.5px; color:#334155; line-height:1.5;"><?= nl2br(htmlspecialchars($r['message'])) ?></div>
                        </div>
                        <?php endwhile; ?>
                    </div>
                    <?php endif; ?>

                    <!-- Reply Form -->
                    <form method="POST" style="background:#fafbfc; border:1px solid #e2e8f0; border-radius:8px; padding:14px;">
                        <input type="hidden" name="reply_client_query" value="1">
                        <input type="hidden" name="query_id" value="<?= $q['id'] ?>">

                        <div class="mb-2">
                            <textarea name="reply_message" rows="2" class="form-control form-control-sm" placeholder="Write response to client (or check Internal Note below)..." required style="font-size:13px;"></textarea>
                        </div>
                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                            <div style="display:flex; align-items:center; gap:16px;">
                                <label style="font-size:12.5px; color:#475569; display:inline-flex; align-items:center; gap:6px; cursor:pointer;">
                                    <input type="checkbox" name="is_internal" value="1"> Internal Note (Team Only)
                                </label>
                                <select name="set_query_status" class="form-select form-select-sm" style="font-size:12px; width:auto;">
                                    <option value="">Keep Status (<?= ucfirst($q['status']) ?>)</option>
                                    <option value="in_progress">Set In Progress</option>
                                    <option value="resolved">Mark Resolved</option>
                                    <option value="closed">Close Ticket</option>
                                </select>
                            </div>
                            <button type="submit" class="btn btn-sm btn-primary" style="background:#024442; border:none; padding:5px 16px; font-weight:600; font-size:12.5px;">
                                Send Reply
                            </button>
                        </div>
                    </form>
                </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="card" style="border: 1px solid #e2e8f0; border-radius: 12px; background:#fff; padding:36px; text-align:center; color:#94a3b8;">
                <p style="margin:0; font-size:14px;">No client inquiries on this project yet.</p>
            </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- ======================================================================= -->
    <!-- TAB 6: UPDATES & DISCUSSION                                             -->
    <!-- ======================================================================= -->
    <?php if ($active_tab === 'updates'): ?>
    <div style="display:grid; grid-template-columns: 1fr 1fr; gap:24px; align-items:start;">
        <!-- Left: Compose & Broadcast Updates -->
        <div class="card" style="border: 1px solid #e2e8f0; border-radius: 12px; background:#fff; padding:20px;">
            <h3 style="margin:0 0 16px; font-size:17px; font-weight:700; color:#0f172a;"><i class="fas fa-bullhorn text-muted"></i> Broadcast Progress Update</h3>
            <form method="POST">
                <input type="hidden" name="create_project_broadcast" value="1">

                <div class="mb-3">
                    <label style="font-size:13px; font-weight:600; color:#334155; display:block; margin-bottom:4px;">Update Title</label>
                    <input type="text" name="broadcast_title" class="form-control form-control-sm" value="Weekly Progress Update - <?= date('M d') ?>" required style="font-size:13.5px;">
                </div>

                <div class="mb-3">
                    <label style="font-size:13px; font-weight:600; color:#065f46; display:block; margin-bottom:4px;">Completed This Week</label>
                    <textarea name="broadcast_completed" rows="3" class="form-control form-control-sm" placeholder="List completed tasks, features, or assets..." style="font-size:13px;"></textarea>
                </div>

                <div class="mb-3">
                    <label style="font-size:13px; font-weight:600; color:#1e40af; display:block; margin-bottom:4px;">Currently In Progress</label>
                    <textarea name="broadcast_in_progress" rows="3" class="form-control form-control-sm" placeholder="List tasks currently active..." style="font-size:13px;"></textarea>
                </div>

                <div class="mb-3">
                    <label style="font-size:13px; font-weight:600; color:#6b21a8; display:block; margin-bottom:4px;">Coming Up Next</label>
                    <textarea name="broadcast_next" rows="2" class="form-control form-control-sm" placeholder="Next scheduled milestone deliverables..." style="font-size:13px;"></textarea>
                </div>

                <div class="mb-3">
                    <label style="font-size:13px; font-weight:600; color:#92400e; display:block; margin-bottom:4px;">Items Required from Client</label>
                    <textarea name="broadcast_blockers" rows="2" class="form-control form-control-sm" placeholder="Any pending feedback or assets..." style="font-size:13px;"></textarea>
                </div>

                <div class="mb-3">
                    <label style="font-size:13px; color:#475569; display:inline-flex; align-items:center; gap:6px; cursor:pointer;">
                        <input type="checkbox" name="send_email_notification" value="1" checked> Send formatted HTML update email to client
                    </label>
                </div>

                <button type="submit" class="btn btn-sm btn-primary" style="background:#024442; border:none; padding:8px 20px; font-weight:600; width:100%;">
                    Publish Update
                </button>
            </form>
        </div>

        <!-- Right: Comments & Discussion -->
        <div class="card" style="border: 1px solid #e2e8f0; border-radius: 12px; background:#fff; padding:20px;">
            <h3 style="margin:0 0 16px; font-size:17px; font-weight:700; color:#0f172a;"><i class="fas fa-comments text-muted"></i> Project Discussion</h3>

            <form method="POST" enctype="multipart/form-data" style="margin-bottom:20px; background:#f8fafc; border:1px solid #e2e8f0; padding:14px; border-radius:8px;">
                <input type="hidden" name="add_project_comment" value="1">
                <div class="mb-2">
                    <textarea name="comment_text" rows="3" class="form-control form-control-sm" placeholder="Post a comment or discussion message..." required style="font-size:13px;"></textarea>
                </div>
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                    <input type="file" name="comment_file" style="font-size:12px;">
                    <button type="submit" class="btn btn-sm btn-primary" style="background:#024442; border:none; padding:4px 14px; font-size:12px; font-weight:600;">Post</button>
                </div>
            </form>

            <?php
            $stmt_comms = $conn->prepare("SELECT pc.*, u.name, u.role FROM project_comments pc JOIN users u ON pc.user_id = u.user_id WHERE pc.project_id = ? ORDER BY pc.created_at DESC");
            $stmt_comms->bind_param("i", $project_id);
            $stmt_comms->execute();
            $comms_res = $stmt_comms->get_result();
            $stmt_comms->close();
            ?>
            <div style="display:flex; flex-direction:column; gap:12px; max-height:500px; overflow-y:auto;">
                <?php if ($comms_res && $comms_res->num_rows > 0): ?>
                    <?php while ($c = $comms_res->fetch_assoc()):
                        $init = strtoupper(substr($c['name'], 0, 1));
                    ?>
                    <div style="background:#fafbfc; border:1px solid #e2e8f0; padding:10px 12px; border-radius:6px; font-size:13px;">
                        <div style="display:flex; justify-content:space-between; color:#64748b; font-size:11.5px; margin-bottom:4px;">
                            <strong><?= htmlspecialchars($c['name']) ?> (<?= ucfirst($c['role']) ?>)</strong>
                            <span><?= date('M d, H:i', strtotime($c['created_at'])) ?></span>
                        </div>
                        <div style="color:#334155; line-height:1.5;"><?= nl2br(htmlspecialchars($c['comment_text'])) ?></div>
                        <?php if (!empty($c['file_path'])): ?>
                            <div style="margin-top:6px;">
                                <a href="<?= htmlspecialchars($c['file_path']) ?>" target="_blank" style="font-size:11.5px; color:#024442; text-decoration:none;">
                                    <i class="fas fa-paperclip"></i> <?= htmlspecialchars(basename($c['file_path'])) ?>
                                </a>
                            </div>
                        <?php endif; ?>
                    </div>
                    <?php endwhile; ?>
                <?php else: ?>
                    <div style="text-align:center; padding:20px; color:#94a3b8; font-size:13px;">No comments posted yet.</div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ======================================================================= -->
    <!-- TAB 7: INVOICES & FILES                                                 -->
    <!-- ======================================================================= -->
    <?php if ($active_tab === 'invoices'): ?>
    <div style="display:flex; flex-direction:column; gap:24px;">
        <?php if ($is_super_admin): ?>
        <!-- Invoices Card -->
        <div class="card" style="border: 1px solid #e2e8f0; border-radius: 12px; background:#fff; padding:20px;">
            <h3 style="margin:0 0 16px; font-size:17px; font-weight:700; color:#0f172a;"><i class="fas fa-file-invoice-dollar text-muted"></i> Project Invoices</h3>
            <div class="table-responsive">
                <table class="table" style="width:100%; margin:0; font-size:13.5px;">
                    <thead>
                        <tr style="background:#fafbfc; border-bottom:2px solid #e2e8f0; color:#475569;">
                            <th style="padding:10px;">Invoice #</th>
                            <th style="padding:10px;">Due Date</th>
                            <th style="padding:10px;">Amount</th>
                            <th style="padding:10px;">Status</th>
                            <th style="padding:10px;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($invoices && $invoices->num_rows > 0): ?>
                            <?php while ($inv = $invoices->fetch_assoc()): ?>
                            <tr style="border-bottom:1px solid #f1f5f9;">
                                <td style="padding:10px; font-weight:600;"><?= htmlspecialchars($inv['invoice_number']) ?></td>
                                <td style="padding:10px;"><?= date('M d, Y', strtotime($inv['due_date'])) ?></td>
                                <td style="padding:10px; font-weight:600;"><?= number_format($inv['total_amount'], 2) ?> <?= $inv['currency'] ?></td>
                                <td style="padding:10px;">
                                    <span class="badge" style="background:<?= $inv['status'] === 'paid' ? '#ecfdf5;color:#10b981;' : '#fef3c7;color:#d97706;' ?> text-capitalize">
                                        <?= htmlspecialchars($inv['status']) ?>
                                    </span>
                                </td>
                                <td style="padding:10px;">
                                    <a href="generate_invoice_pdf.php?id=<?= $inv['id'] ?>" target="_blank" class="btn btn-sm btn-outline-secondary" style="font-size:12px; padding:3px 10px;">
                                        PDF
                                    </a>
                                </td>
                            </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr><td colspan="5" style="text-align:center; padding:20px; color:#94a3b8;">No invoices generated for this project.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

        <!-- Files Card -->
        <div class="card" style="border: 1px solid #e2e8f0; border-radius: 12px; background:#fff; padding:20px;">
            <h3 style="margin:0 0 16px; font-size:17px; font-weight:700; color:#0f172a;"><i class="fas fa-folder-open text-muted"></i> Project Files</h3>
            <?php if ($files && $files->num_rows > 0): ?>
                <div style="display:flex; flex-direction:column; gap:10px;">
                    <?php while ($f = $files->fetch_assoc()): ?>
                    <div style="display:flex; justify-content:space-between; align-items:center; background:#fafbfc; border:1px solid #e2e8f0; padding:10px 14px; border-radius:6px;">
                        <div style="display:flex; align-items:center; gap:10px;">
                            <i class="fas fa-file-alt text-muted"></i>
                            <div>
                                <strong style="font-size:13.5px;"><?= htmlspecialchars($f['title'] ?: basename($f['file_path'])) ?></strong>
                                <div style="font-size:11.5px; color:#94a3b8;"><?= date('M d, Y', strtotime($f['uploaded_at'])) ?></div>
                            </div>
                        </div>
                        <a href="<?= htmlspecialchars($f['file_path']) ?>" target="_blank" class="btn btn-sm btn-outline-secondary" style="font-size:12px;">Download</a>
                    </div>
                    <?php endwhile; ?>
                </div>
            <?php else: ?>
                <div style="text-align:center; padding:20px; color:#94a3b8; font-size:13px;">No files uploaded.</div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- ======================================================================= -->
    <!-- TAB: PROGRESS REPORTS (SUPER ADMIN ONLY)                                -->
    <!-- ======================================================================= -->
    <?php if ($active_tab === 'progress-reports' && $is_super_admin): ?>
    <div style="display:grid; grid-template-columns: 360px 1fr; gap:24px; align-items:start;">
        <!-- Upload Form (Super Admin Only) -->
        <div class="card" style="padding:20px; border:1px solid #e2e8f0; border-radius:12px; background:#fff;">
            <h3 style="margin:0 0 14px; font-size:15.5px; font-weight:700; color:#0f172a; border-bottom:1px solid #f1f5f9; padding-bottom:10px;">
                <i class="fas fa-cloud-upload-alt" style="color:#024442;"></i> Upload Progress Report
            </h3>
            <form method="POST" enctype="multipart/form-data">
                <?= gfx_csrf_field() ?>
                <input type="hidden" name="upload_project_progress_report" value="1">
                <div style="margin-bottom:12px;">
                    <label style="display:block; font-size:12.5px; font-weight:600; color:#334155; margin-bottom:4px;">Report Title <span style="color:#dc2626;">*</span></label>
                    <input type="text" name="report_title" required placeholder="e.g., Sprint 2 Progress Report" style="width:100%; padding:8px 10px; border:1px solid #cbd5e1; border-radius:7px; font-size:13px;">
                </div>
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px; margin-bottom:12px;">
                    <div>
                        <label style="display:block; font-size:12.5px; font-weight:600; color:#334155; margin-bottom:4px;">Period</label>
                        <input type="text" name="report_period" placeholder="e.g., Dec Week 2" style="width:100%; padding:8px 10px; border:1px solid #cbd5e1; border-radius:7px; font-size:12.5px;">
                    </div>
                    <div>
                        <label style="display:block; font-size:12.5px; font-weight:600; color:#334155; margin-bottom:4px;">Report Date</label>
                        <input type="date" name="report_date" value="<?= date('Y-m-d') ?>" style="width:100%; padding:8px 10px; border:1px solid #cbd5e1; border-radius:7px; font-size:12.5px;">
                    </div>
                </div>
                <div style="margin-bottom:12px;">
                    <label style="display:block; font-size:12.5px; font-weight:600; color:#334155; margin-bottom:4px;">Progress % (Optional)</label>
                    <input type="number" name="progress_percent" min="0" max="100" value="<?= intval($project['progress'] ?? 0) ?>" style="width:100%; padding:8px 10px; border:1px solid #cbd5e1; border-radius:7px; font-size:13px;">
                </div>
                <div style="margin-bottom:12px;">
                    <label style="display:block; font-size:12.5px; font-weight:600; color:#334155; margin-bottom:4px;">Summary / Details</label>
                    <textarea name="report_summary" rows="4" placeholder="Highlights, milestones completed, next steps..." style="width:100%; padding:8px 10px; border:1px solid #cbd5e1; border-radius:7px; font-size:13px;"></textarea>
                </div>
                <div style="margin-bottom:12px;">
                    <label style="display:block; font-size:12.5px; font-weight:600; color:#334155; margin-bottom:4px;">Report File (PDF, Office, Image, ZIP)</label>
                    <input type="file" name="report_file" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,.jpg,.jpeg,.png,.webp,.zip,.rar" style="width:100%; font-size:12.5px;">
                </div>
                <div style="margin-bottom:14px;">
                    <label style="display:flex; align-items:center; gap:7px; font-size:12.5px; color:#334155; cursor:pointer;">
                        <input type="checkbox" name="notify_client" value="1" checked>
                        <span>Email client about this report</span>
                    </label>
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%; background:#024442; border:none; font-weight:700; padding:9px 14px; border-radius:8px;">
                    <i class="fas fa-upload"></i> Publish to Client Portal
                </button>
            </form>
        </div>

        <!-- Reports List -->
        <div class="card" style="padding:20px; border:1px solid #e2e8f0; border-radius:12px; background:#fff;">
            <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid #f1f5f9; padding-bottom:12px; margin-bottom:16px;">
                <h3 style="margin:0; font-size:15.5px; font-weight:700; color:#0f172a;">
                    <i class="fas fa-chart-line" style="color:#024442;"></i> Project Progress Reports (<?= count($project_progress_reports) ?>)
                </h3>
                <a href="manage_progress_reports.php?project_id=<?= $project_id ?>" style="font-size:12.5px; color:#024442; font-weight:700; text-decoration:none;">
                    All Projects Manager &rarr;
                </a>
            </div>
            <?php if (!empty($project_progress_reports)): ?>
                <div style="display:flex; flex-direction:column; gap:14px;">
                    <?php foreach ($project_progress_reports as $r):
                        $rDate = !empty($r['report_date']) ? date('M d, Y', strtotime($r['report_date'])) : date('M d, Y', strtotime($r['created_at']));
                    ?>
                    <div style="border:1px solid #e2e8f0; border-radius:10px; padding:15px; background:#fafafa;">
                        <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:10px; flex-wrap:wrap;">
                            <div>
                                <div style="display:flex; align-items:center; gap:7px; flex-wrap:wrap; margin-bottom:4px;">
                                    <?php if (!empty($r['report_period'])): ?>
                                        <span style="font-size:11px; background:#e2e8f0; color:#334155; padding:2px 8px; border-radius:10px; font-weight:600;"><?= htmlspecialchars($r['report_period']) ?></span>
                                    <?php endif; ?>
                                    <?php if ($r['progress_percent'] !== null): ?>
                                        <span style="font-size:11px; background:#dcfce7; color:#16a34a; padding:2px 8px; border-radius:10px; font-weight:700;"><?= intval($r['progress_percent']) ?>%</span>
                                    <?php endif; ?>
                                </div>
                                <div style="font-size:15px; font-weight:700; color:#0f172a;"><?= htmlspecialchars($r['title']) ?></div>
                                <div style="font-size:12px; color:#64748b; margin-top:2px;">
                                    Date: <?= $rDate ?> · Uploaded by <?= htmlspecialchars($r['uploader_name'] ?: 'Super Admin') ?> on <?= date('M d, Y · h:i A', strtotime($r['created_at'])) ?>
                                </div>
                            </div>
                            <div style="display:flex; gap:6px; align-items:center;">
                                <?php if (!empty($r['file_path'])): ?>
                                    <a href="<?= htmlspecialchars(gfx_safe_url($r['file_path'])) ?>" target="_blank" class="btn btn-secondary btn-sm" style="font-size:12px; padding:5px 10px;">
                                        <i class="fas fa-file-download"></i> <?= htmlspecialchars($r['file_name'] ?: 'Download') ?>
                                    </a>
                                <?php endif; ?>
                                <form method="POST" style="margin:0;" onsubmit="return confirm('Delete this progress report?');">
                                    <?= gfx_csrf_field() ?>
                                    <input type="hidden" name="delete_project_progress_report" value="1">
                                    <input type="hidden" name="report_id" value="<?= (int)$r['id'] ?>">
                                    <button type="submit" class="btn btn-danger btn-sm" style="font-size:12px; padding:5px 9px;"><i class="fas fa-trash"></i></button>
                                </form>
                            </div>
                        </div>
                        <?php if (!empty($r['summary'])): ?>
                            <div style="margin-top:9px; font-size:13px; color:#475569; line-height:1.6; white-space:pre-line;"><?= htmlspecialchars($r['summary']) ?></div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div style="text-align:center; padding:34px 12px; color:#94a3b8;">
                    <i class="fas fa-chart-line" style="font-size:32px; color:#cbd5e1; margin-bottom:8px; display:block;"></i>
                    <p style="margin:0; font-size:13.5px;">No progress reports uploaded for this project yet.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- ======================================================================= -->
<!-- MODALS                                                                  -->
<!-- ======================================================================= -->

<!-- Modal: Add Milestone -->
<div id="modalAddMilestone" class="modal-overlay" style="display:none;">
    <div class="modal-content">
        <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid #e2e8f0; padding-bottom:12px; margin-bottom:16px;">
            <h4 style="margin:0; font-size:16px; font-weight:700; color:#0f172a;">Add Project Milestone</h4>
            <span style="font-size:22px; cursor:pointer; color:#64748b;" onclick="document.getElementById('modalAddMilestone').style.display='none'">&times;</span>
        </div>
        <form method="POST">
            <input type="hidden" name="create_milestone" value="1">
            <div class="mb-3">
                <label style="font-size:13px; font-weight:600; display:block; margin-bottom:4px;">Milestone Title</label>
                <input type="text" name="milestone_title" placeholder="e.g. Discovery & Wireframing" class="form-control form-control-sm" required style="font-size:13.5px;">
            </div>
            <div class="mb-3">
                <label style="font-size:13px; font-weight:600; display:block; margin-bottom:4px;">Description / Scope</label>
                <textarea name="milestone_desc" rows="3" class="form-control form-control-sm" placeholder="Brief outline of milestone objectives..." style="font-size:13px;"></textarea>
            </div>
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:16px;">
                <div>
                    <label style="font-size:13px; font-weight:600; display:block; margin-bottom:4px;">Due Date</label>
                    <input type="date" name="milestone_due_date" class="form-control form-control-sm" style="font-size:13px;">
                </div>
                <div>
                    <label style="font-size:13px; font-weight:600; display:block; margin-bottom:4px;">Phase Order #</label>
                    <input type="number" name="milestone_order" value="<?= count($milestones) + 1 ?>" min="1" class="form-control form-control-sm" style="font-size:13px;">
                </div>
            </div>
            <div style="display:flex; justify-content:flex-end; gap:10px;">
                <button type="button" class="btn btn-sm btn-secondary" onclick="document.getElementById('modalAddMilestone').style.display='none'">Cancel</button>
                <button type="submit" class="btn btn-sm btn-primary" style="background:#024442; border:none; font-weight:600;">Save Milestone</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Add Deliverable -->
<div id="modalAddDeliverable" class="modal-overlay" style="display:none;">
    <div class="modal-content">
        <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid #e2e8f0; padding-bottom:12px; margin-bottom:16px;">
            <h4 style="margin:0; font-size:16px; font-weight:700; color:#0f172a;">Package Deliverable for Client</h4>
            <span style="font-size:22px; cursor:pointer; color:#64748b;" onclick="document.getElementById('modalAddDeliverable').style.display='none'">&times;</span>
        </div>
        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="create_deliverable" value="1">
            <div class="mb-3">
                <label style="font-size:13px; font-weight:600; display:block; margin-bottom:4px;">Select Milestone</label>
                <select name="deliverable_milestone_id" class="form-select form-select-sm" required style="font-size:13px;">
                    <?php foreach ($milestones as $m): ?>
                        <option value="<?= $m['id'] ?>">Phase <?= $m['order_num'] ?>: <?= htmlspecialchars($m['title']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="display:grid; grid-template-columns:2fr 1fr; gap:12px; margin-bottom:12px;">
                <div>
                    <label style="font-size:13px; font-weight:600; display:block; margin-bottom:4px;">Deliverable Title</label>
                    <input type="text" name="deliverable_title" placeholder="e.g. Brand Identity Guidelines & Vector Pack" class="form-control form-control-sm" required style="font-size:13px;">
                </div>
                <div>
                    <label style="font-size:13px; font-weight:600; display:block; margin-bottom:4px;">Version</label>
                    <input type="text" name="deliverable_version" value="1.0" class="form-control form-control-sm" style="font-size:13px;">
                </div>
            </div>
            <div class="mb-3">
                <label style="font-size:13px; font-weight:600; display:block; margin-bottom:4px;">Specifications / Notes</label>
                <textarea name="deliverable_specs" rows="2" class="form-control form-control-sm" placeholder="Included formats, dimensions, instructions..." style="font-size:13px;"></textarea>
            </div>
            <div class="mb-3">
                <label style="font-size:13px; font-weight:600; display:block; margin-bottom:4px;">Attach Deliverable File (ZIP, PDF, etc.)</label>
                <input type="file" name="deliverable_file" class="form-control form-control-sm" style="font-size:12.5px;">
            </div>
            <div class="mb-3">
                <label style="font-size:13px; font-weight:600; display:block; margin-bottom:4px;">Live Preview URL (Optional)</label>
                <input type="url" name="deliverable_preview_url" placeholder="https://figma.com/... or staging link" class="form-control form-control-sm" style="font-size:13px;">
            </div>
            <div style="display:flex; justify-content:flex-end; gap:10px;">
                <button type="button" class="btn btn-sm btn-secondary" onclick="document.getElementById('modalAddDeliverable').style.display='none'">Cancel</button>
                <button type="submit" class="btn btn-sm btn-primary" style="background:#024442; border:none; font-weight:600;">Save Deliverable</button>
            </div>
        </form>
    </div>
</div>

<?php if ($is_super_admin): ?>
<!-- Modal: Add Client Request (Missing Asset / Info) -->
<div id="modalAddClientRequest" class="modal-overlay" style="display:none;">
    <div class="modal-content">
        <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid #e2e8f0; padding-bottom:12px; margin-bottom:16px;">
            <h4 style="margin:0; font-size:16px; font-weight:700; color:#0f172a;">Request Asset or Info from Client</h4>
            <span style="font-size:22px; cursor:pointer; color:#64748b;" onclick="document.getElementById('modalAddClientRequest').style.display='none'">&times;</span>
        </div>
        <form method="POST">
            <input type="hidden" name="create_client_request" value="1">
            <div class="mb-3">
                <label style="font-size:13px; font-weight:600; display:block; margin-bottom:4px;">Item Title</label>
                <input type="text" name="request_title" placeholder="e.g. High-res Vector Logo (SVG/EPS)" class="form-control form-control-sm" required style="font-size:13.5px;">
            </div>
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:12px;">
                <div>
                    <label style="font-size:13px; font-weight:600; display:block; margin-bottom:4px;">Request Type</label>
                    <select name="request_type" class="form-select form-select-sm" style="font-size:13px;">
                        <option value="file">File Upload</option>
                        <option value="credentials">Credentials / Passwords</option>
                        <option value="text">Content / Copy</option>
                        <option value="feedback">Approval / Feedback</option>
                    </select>
                </div>
                <div>
                    <label style="font-size:13px; font-weight:600; display:block; margin-bottom:4px;">Priority</label>
                    <select name="request_priority" class="form-select form-select-sm" style="font-size:13px;">
                        <option value="normal">Normal</option>
                        <option value="blocker">Blocker (Halts Delivery)</option>
                        <option value="high">High</option>
                    </select>
                </div>
            </div>
            <div class="mb-3">
                <label style="font-size:13px; font-weight:600; display:block; margin-bottom:4px;">Instructions for Client</label>
                <textarea name="request_instructions" rows="3" class="form-control form-control-sm" placeholder="Specify format, requirements, or what is needed..." style="font-size:13px;"></textarea>
            </div>
            <div class="mb-3">
                <label style="font-size:13px; font-weight:600; display:block; margin-bottom:4px;">Due Date</label>
                <input type="date" name="request_due_date" class="form-control form-control-sm" style="font-size:13px;">
            </div>
            <div style="display:flex; justify-content:flex-end; gap:10px;">
                <button type="button" class="btn btn-sm btn-secondary" onclick="document.getElementById('modalAddClientRequest').style.display='none'">Cancel</button>
                <button type="submit" class="btn btn-sm btn-primary" style="background:#024442; border:none; font-weight:600;">Send Request to Client</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Re-upload / Reject Request -->
<div id="modalRejectRequest" class="modal-overlay" style="display:none;">
    <div class="modal-content">
        <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid #e2e8f0; padding-bottom:12px; margin-bottom:16px;">
            <h4 style="margin:0; font-size:16px; font-weight:700; color:#0f172a;">Request Re-upload from Client</h4>
            <span style="font-size:22px; cursor:pointer; color:#64748b;" onclick="document.getElementById('modalRejectRequest').style.display='none'">&times;</span>
        </div>
        <form method="POST">
            <input type="hidden" name="verify_client_request" value="1">
            <input type="hidden" name="decision" value="reject">
            <input type="hidden" name="request_id" id="rejectRequestId" value="">

            <div class="mb-3">
                <label style="font-size:13px; font-weight:600; display:block; margin-bottom:4px;">Feedback / Rejection Reason</label>
                <textarea name="rejection_reason" rows="3" class="form-control form-control-sm" placeholder="e.g. The PNG is too low resolution, please provide the original vector EPS/SVG..." required style="font-size:13px;"></textarea>
            </div>
            <div style="display:flex; justify-content:flex-end; gap:10px;">
                <button type="button" class="btn btn-sm btn-secondary" onclick="document.getElementById('modalRejectRequest').style.display='none'">Cancel</button>
                <button type="submit" class="btn btn-sm btn-danger" style="font-weight:600;">Request Re-upload</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- ── UPGRADED PROJECT TASK MODAL ───────────────────────────────────────────── -->
<div class="modal fade" id="taskModalProject" tabindex="-1" aria-labelledby="taskModalProjectLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content modern-modal-card" style="border-radius:16px; border:1px solid #e2e8f0; box-shadow:0 20px 40px rgba(0,0,0,0.12);">
            <div class="modal-header" style="border-bottom:1px solid #f1f5f9; padding:20px 24px;">
                <div class="d-flex align-items-center gap-2">
                    <div style="width:38px; height:38px; background:#f1f5f9; color:#024442; border-radius:10px; display:flex; align-items:center; justify-content:center; font-size:16px;">
                        <i class="fas fa-tasks"></i>
                    </div>
                    <div>
                        <h5 class="modal-title mb-0" id="taskModalProjectLabel" style="font-size:17px; font-weight:700; color:#0f172a;">Add Project Task</h5>
                        <p class="modal-subtitle mb-0" style="font-size:12.5px; color:#64748b;">Manage tasks under <?= htmlspecialchars($project['project_name']) ?></p>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="projectTaskForm" onsubmit="handleProjTaskFormSubmit(event)">
                <input type="hidden" name="task_id" id="projModalTaskId" value="0">
                <input type="hidden" name="project_id" value="<?= $project_id ?>">
                <input type="hidden" name="ajax_action" id="projModalAjaxAction" value="create_task">

                <div class="modal-body p-4">
                    <div class="mb-3">
                        <label style="font-size:12.5px; font-weight:600; color:#334155; margin-bottom:6px; display:block;">Task Title <span class="text-danger">*</span></label>
                        <input type="text" name="title" id="projModalTaskTitle" class="form-control form-control-lg" placeholder="e.g. Design responsive navbar component" required style="border-radius:8px; font-size:14px;">
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label style="font-size:12.5px; font-weight:600; color:#334155; margin-bottom:6px; display:block;">Category / Tag</label>
                            <input type="text" name="task_type" id="projModalTaskType" list="projTaskTypeList" class="form-control" placeholder="e.g. UI Design, Development, Media..." style="border-radius:8px; font-size:13px;">
                            <datalist id="projTaskTypeList">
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
                            <label style="font-size:12.5px; font-weight:600; color:#334155; margin-bottom:6px; display:block;">Milestone Phase</label>
                            <select name="milestone_id" id="projModalTaskMilestone" class="form-select" style="border-radius:8px; font-size:13px;">
                                <option value="">General (No Milestone)</option>
                                <?php foreach ($milestones as $m): ?>
                                    <option value="<?= $m['id'] ?>">Phase <?= $m['order_num'] ?>: <?= htmlspecialchars($m['title']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="mb-3">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <label style="font-size:12.5px; font-weight:600; color:#334155; margin:0;">
                                Assignees <span style="font-weight:400; color:#64748b;">(Select 1 or multiple for a Grouped Task)</span>
                            </label>
                            <span id="projModalGroupBadge" style="display:none; font-size:11px; font-weight:700; padding:2px 8px; border-radius:999px; background:#e0f2fe; color:#0369a1; border:1px solid #bae6fd;">
                                <i class="fas fa-users" style="font-size:10px; color:#0369a1 !important; margin-right:3px;"></i> Grouped Task (<span id="projModalGroupCount">0</span>)
                            </span>
                        </div>
                        <input type="hidden" name="assigned_to" id="projModalTaskAssignee" value="">
                        <div style="border:1px solid #e2e8f0; border-radius:10px; padding:8px 10px; background:#f8fafc;">
                            <div id="projModalSelectedPills" style="display:flex; flex-wrap:wrap; gap:6px; margin-bottom:6px; min-height:24px; align-items:center;">
                                <span style="font-size:12px; color:#94a3b8;">No members selected yet</span>
                            </div>
                            <input type="text" id="projModalMemberSearch" class="form-control form-control-sm mb-2" placeholder="Search team member..." oninput="filterProjModalMembers(this.value)" style="border-radius:7px; font-size:12.5px;">
                            <div id="projModalMemberGrid" style="display:grid; grid-template-columns:repeat(auto-fill, minmax(170px, 1fr)); gap:6px; max-height:135px; overflow-y:auto;">
                                <?php foreach ($active_task_users as $u): ?>
                                <label class="proj-member-opt" data-name="<?= htmlspecialchars(strtolower($u['name'])) ?>" style="display:flex; align-items:center; gap:7px; padding:5px 8px; border-radius:7px; border:1px solid #e2e8f0; background:#fff; cursor:pointer; font-size:12px; margin:0;">
                                    <input type="checkbox" class="proj-member-cb" value="<?= intval($u['user_id']) ?>" data-name="<?= htmlspecialchars($u['name']) ?>" onchange="onProjMemberToggle(this)" style="accent-color:#024442;">
                                    <span style="white-space:nowrap; overflow:hidden; text-overflow:ellipsis; font-weight:500; color:#1e293b;"><?= htmlspecialchars($u['name']) ?></span>
                                </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label style="font-size:12.5px; font-weight:600; color:#334155; margin-bottom:6px; display:block;">Priority</label>
                            <select name="priority" id="projModalTaskPriority" class="form-select" style="border-radius:8px; font-size:13px;">
                                <option value="Low">Low</option>
                                <option value="Medium" selected>Medium</option>
                                <option value="High">High</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label style="font-size:12.5px; font-weight:600; color:#334155; margin-bottom:6px; display:block;">Column / Status</label>
                            <select name="status" id="projModalTaskStatus" class="form-select" style="border-radius:8px; font-size:13px;">
                                <option value="Pending">To-do</option>
                                <option value="In Progress">In Progress</option>
                                <option value="In Review">Review Ready</option>
                                <?php if ($can_edit): ?>
                                <option value="Completed">Completed</option>
                                <?php else: ?>
                                <option value="Completed" disabled>Completed (Admin Only)</option>
                                <?php endif; ?>
                            </select>
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label style="font-size:12.5px; font-weight:600; color:#334155; margin-bottom:6px; display:block;">Due Date</label>
                            <input type="date" name="due_date" id="projModalTaskDueDate" class="form-control" value="<?= date('Y-m-d', strtotime('+3 days')) ?>" style="border-radius:8px; font-size:13px;">
                        </div>
                        <div class="col-md-4">
                            <label style="font-size:12.5px; font-weight:600; color:#334155; margin-bottom:6px; display:block;">Estimated Hours</label>
                            <input type="number" step="0.5" name="estimated_hours" id="projModalTaskEstHours" class="form-control" placeholder="e.g. 3.0" value="3.0" style="border-radius:8px; font-size:13px;">
                        </div>
                        <div class="col-md-4">
                            <label style="font-size:12.5px; font-weight:600; color:#334155; margin-bottom:6px; display:block;">Logged Hours</label>
                            <input type="number" step="0.25" name="logged_hours" id="projModalTaskLogHours" class="form-control" placeholder="e.g. 1.75" value="0.0" style="border-radius:8px; font-size:13px;">
                        </div>
                    </div>

                    <div class="mb-2">
                        <label style="font-size:12.5px; font-weight:600; color:#334155; margin-bottom:6px; display:block;">Description & Requirements</label>
                        <textarea name="description" id="projModalTaskDesc" rows="3" class="form-control" placeholder="Task requirements, deliverables, checklist..." style="border-radius:8px; font-size:13px;"></textarea>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0 px-4 pb-4">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal" style="border-radius:8px; font-weight:600;">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm" id="btnSubmitProjModal" style="background:#024442; border:none; border-radius:8px; font-weight:600; padding:7px 18px;">
                        <span>Save Task</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Compatibility element for legacy taskFormModal calls -->
<div id="taskFormModal" style="display:none;"></div>

<?php if ($can_edit): ?>
<?php
$bulk_csv_config = [
    'mode'                => 'modal',
    'users'               => $active_task_users,
    'locked_project_id'   => intval($project_id),
    'locked_project_name' => $project['project_name'] ?? '',
    'milestones'          => $milestones ?? [],
    'current_user_id'     => intval($_SESSION['user_id'] ?? 0),
    'can_complete_task'   => (bool)$can_edit,
    'reload_tab'          => 'tasks'
];
include __DIR__ . '/_bulk_csv_tasks_ui.php';
?>
<?php endif; ?>

<script>
function openRejectModal(id) {
    document.getElementById('rejectRequestId').value = id;
    document.getElementById('modalRejectRequest').style.display = 'flex';
}

// ── Project Tasks JavaScript Controller ───────────────────────────────────────
window.CAN_CREATE_TASK = <?= $can_edit ? 'true' : 'false' ?>;
window.CAN_COMPLETE_TASK = <?= $can_edit ? 'true' : 'false' ?>;

let bsProjModal = null;
function getProjModalInstance() {
    const el = document.getElementById('taskModalProject');
    if (!el) return null;
    if (!bsProjModal) bsProjModal = new bootstrap.Modal(el);
    return bsProjModal;
}

let projSelectedOrder = [];

function setProjModalAssignees(ids) {
    projSelectedOrder = [];
    (ids || []).forEach(id => {
        const n = parseInt(id, 10);
        if (n > 0 && !projSelectedOrder.includes(n)) projSelectedOrder.push(n);
    });
    syncProjModalMemberPicker();
}

function onProjMemberToggle(cb) {
    const uid = parseInt(cb.value, 10);
    if (cb.checked) {
        if (!projSelectedOrder.includes(uid)) projSelectedOrder.push(uid);
    } else {
        projSelectedOrder = projSelectedOrder.filter(x => x !== uid);
    }
    syncProjModalMemberPicker();
}

function removeProjModalMember(uid) {
    projSelectedOrder = projSelectedOrder.filter(x => x !== uid);
    syncProjModalMemberPicker();
}

function filterProjModalMembers(q) {
    const term = (q || '').toLowerCase().trim();
    document.querySelectorAll('#projModalMemberGrid .proj-member-opt').forEach(lbl => {
        const name = lbl.getAttribute('data-name') || '';
        lbl.style.display = (term === '' || name.includes(term)) ? 'flex' : 'none';
    });
}

function syncProjModalMemberPicker() {
    const nameMap = {};
    document.querySelectorAll('#projModalMemberGrid .proj-member-cb').forEach(cb => {
        const uid = parseInt(cb.value, 10);
        nameMap[uid] = cb.getAttribute('data-name') || ('User #' + uid);
        const isSel = projSelectedOrder.includes(uid);
        cb.checked = isSel;
        const lbl = cb.closest('.proj-member-opt');
        if (lbl) {
            lbl.style.borderColor = isSel ? '#024442' : '#e2e8f0';
            lbl.style.background = isSel ? '#f0fdfa' : '#fff';
        }
    });

    const hiddenLead = document.getElementById('projModalTaskAssignee');
    if (hiddenLead) hiddenLead.value = projSelectedOrder[0] || '';

    const pills = document.getElementById('projModalSelectedPills');
    if (pills) {
        if (projSelectedOrder.length === 0) {
            pills.innerHTML = '<span style="font-size:12px; color:#94a3b8;">No members selected yet</span>';
        } else {
            pills.innerHTML = projSelectedOrder.map((uid, idx) => {
                const nm = (nameMap[uid] || ('User #' + uid)).replace(/</g, '&lt;');
                const leadTag = idx === 0 ? '<span style="background:#024442;color:#fff;font-size:9px;padding:1px 5px;border-radius:4px;font-weight:700;">LEAD</span>' : '';
                return `<span style="display:inline-flex;align-items:center;gap:5px;padding:3px 8px;border-radius:999px;background:#e6f4f3;color:#024442;font-size:11.5px;font-weight:600;border:1px solid #b5dedb;">${nm} ${leadTag}<button type="button" onclick="removeProjModalMember(${uid})" style="border:none;background:none;color:#024442;cursor:pointer;font-size:13px;line-height:1;padding:0 0 0 2px;">&times;</button></span>`;
            }).join('');
        }
    }

    const badge = document.getElementById('projModalGroupBadge');
    const countEl = document.getElementById('projModalGroupCount');
    if (badge && countEl) {
        if (projSelectedOrder.length > 1) {
            countEl.textContent = projSelectedOrder.length;
            badge.style.display = 'inline-flex';
        } else {
            badge.style.display = 'none';
        }
    }
}

function openProjectAddTaskModal(preselectedStatus = 'Pending') {
    if (!window.CAN_CREATE_TASK) {
        showToast('Restricted: Only Super Admins, Admins, and Project Managers can create tasks.', 'error');
        return;
    }
    const form = document.getElementById('projectTaskForm');
    if (form) form.reset();
    document.getElementById('projModalTaskId').value = '0';
    document.getElementById('projModalAjaxAction').value = 'create_task';
    document.getElementById('taskModalProjectLabel').textContent = 'Add Project Task';
    document.getElementById('projModalTaskStatus').value = preselectedStatus;
    const searchEl = document.getElementById('projModalMemberSearch');
    if (searchEl) { searchEl.value = ''; filterProjModalMembers(''); }
    setProjModalAssignees([]);
    const modal = getProjModalInstance();
    if (modal) modal.show();
}

function openProjectEditTaskModal(taskId) {
    postTaskAction({ ajax_action: 'get_task', task_id: taskId })
        .then(res => {
            if (res.success && res.task) {
                const t = res.task;
                document.getElementById('projModalTaskId').value = t.id;
                document.getElementById('projModalAjaxAction').value = 'edit_task';
                document.getElementById('taskModalProjectLabel').textContent = 'Edit Task #' + t.id;
                document.getElementById('projModalTaskTitle').value = t.title || '';
                document.getElementById('projModalTaskType').value = t.task_type || '';
                document.getElementById('projModalTaskMilestone').value = t.milestone_id || '';
                const ids = (Array.isArray(res.assignee_ids) && res.assignee_ids.length)
                    ? res.assignee_ids
                    : (t.assigned_to ? [t.assigned_to] : []);
                const searchEl = document.getElementById('projModalMemberSearch');
                if (searchEl) { searchEl.value = ''; filterProjModalMembers(''); }
                setProjModalAssignees(ids);
                document.getElementById('projModalTaskPriority').value = t.priority || 'Medium';
                document.getElementById('projModalTaskStatus').value = t.status || 'Pending';
                document.getElementById('projModalTaskDueDate').value = t.due_date || '';
                document.getElementById('projModalTaskEstHours').value = t.estimated_hours || 0;
                document.getElementById('projModalTaskLogHours').value = t.logged_hours || 0;
                document.getElementById('projModalTaskDesc').value = t.description || '';
                const modal = getProjModalInstance();
                if (modal) modal.show();
            } else {
                showToast(res.message || 'Could not load task details', 'error');
            }
        })
        .catch(err => {
            showToast('Failed to load task details', 'error');
        });
}

function handleProjTaskFormSubmit(e) {
    e.preventDefault();
    const form = e.target;
    const formData = new FormData(form);
    const data = Object.fromEntries(formData.entries());
    data.assignees = projSelectedOrder.join(',');
    data.assigned_to = projSelectedOrder[0] || '';

    postTaskAction(data)
        .then(res => {
            if (res.success) {
                showToast(res.message || 'Task saved successfully!');
                const modal = getProjModalInstance();
                if (modal) modal.hide();
                setTimeout(() => {
                    const currentUrl = new URL(window.location.href);
                    currentUrl.searchParams.set('tab', 'tasks');
                    window.location.href = currentUrl.toString();
                }, 400);
            } else {
                showToast(res.message || 'Save failed', 'error');
            }
        })
        .catch(err => {
            showToast('Network error while saving task', 'error');
        });
}

function quickMoveProjTask(taskId, newStatus, selectElement = null) {
    postTaskAction({ ajax_action: 'update_status', task_id: taskId, status: newStatus })
        .then(res => {
            if (res.success) {
                showToast(`Moved to ${newStatus}`);
                setTimeout(() => {
                    const currentUrl = new URL(window.location.href);
                    currentUrl.searchParams.set('tab', 'tasks');
                    window.location.href = currentUrl.toString();
                }, 300);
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

function quickToggleProjComplete(taskId, isChecked) {
    const status = isChecked ? 'Completed' : 'In Progress';
    quickMoveProjTask(taskId, status);
}

async function deleteProjTask(taskId) {
    const confirmed = await showConfirmDialog({
        title: 'Delete Task',
        message: 'Are you sure you want to delete this task? This cannot be undone.',
        confirmText: 'Delete Task',
        confirmClass: 'btn-danger',
        icon: 'fas fa-trash-alt'
    });
    if (!confirmed) return;
    postTaskAction({ ajax_action: 'delete_task', task_id: taskId })
        .then(res => {
            if (res.success) {
                showToast('Task deleted successfully');
                const card = document.querySelector(`.kanban-task-card[data-id="${taskId}"]`);
                if (card) card.remove();
                const row = document.querySelector(`tr[data-id="${taskId}"]`);
                if (row) row.remove();
                refreshProjColumnCounters();
            } else {
                showToast(res.message || 'Delete failed', 'error');
            }
        });
}

function postTaskAction(data) {
    return fetch('task_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams(data)
    })
    .then(r => r.json());
}

function showToast(message, type = 'success') {
    let shelf = document.getElementById('toastContainer');
    if (!shelf) {
        shelf = document.createElement('div');
        shelf.id = 'toastContainer';
        shelf.style.cssText = 'position:fixed;bottom:24px;right:24px;z-index:10000;display:flex;flex-direction:column;gap:8px;';
        document.body.appendChild(shelf);
    }
    const toast = document.createElement('div');
    toast.style.cssText = `background:#0f172a;color:#fff;padding:12px 18px;border-radius:10px;font-size:13.5px;font-weight:500;box-shadow:0 6px 18px rgba(15,23,42,0.25);display:flex;align-items:center;gap:10px;animation:toastSlideIn 0.2s cubic-bezier(0.16, 1, 0.3, 1);`;
    if (type === 'error') toast.style.background = '#ef4444';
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

function toggleProjFilterBar() {
    const bar = document.getElementById('projFilterBarContainer');
    if (bar) bar.classList.toggle('show');
}

function applyProjClientFilters() {
    const q = (document.getElementById('projLiveSearchInput')?.value || '').toLowerCase().trim();
    const assignee = document.getElementById('projFilterAssignee')?.value || '';
    const priority = document.getElementById('projFilterPriority')?.value || '';
    const milestone = document.getElementById('projFilterMilestone')?.value || '';

    // Filter Cards
    document.querySelectorAll('.kanban-task-card').forEach(card => {
        const title = (card.querySelector('.task-title-text')?.textContent || '').toLowerCase();
        const tag = (card.querySelector('.task-tag-chip')?.textContent || '').toLowerCase();
        const cardAssignee = card.dataset.assignee || '';
        const cardAssignees = (card.dataset.assignees || cardAssignee).split(',').filter(Boolean);
        const cardPriority = card.dataset.priority || '';
        const cardMilestone = card.dataset.milestone || '';

        const matchQ = (q === '' || title.includes(q) || tag.includes(q));
        const matchAssignee = (assignee === '' || cardAssignee === assignee || cardAssignees.includes(assignee));
        const matchPriority = (priority === '' || cardPriority === priority);
        const matchMilestone = (milestone === '' || cardMilestone === milestone);

        card.style.display = (matchQ && matchAssignee && matchPriority && matchMilestone) ? 'block' : 'none';
    });

    // Filter List Rows
    document.querySelectorAll('.project-tasks-workspace .list-row').forEach(row => {
        const title = (row.querySelector('.list-title')?.textContent || '').toLowerCase();
        const tag = (row.querySelector('.task-tag-chip')?.textContent || '').toLowerCase();
        const rowAssignee = row.dataset.assignee || '';
        const rowAssignees = (row.dataset.assignees || rowAssignee).split(',').filter(Boolean);
        const rowPriority = row.dataset.priority || '';
        const rowMilestone = row.dataset.milestone || '';

        const matchQ = (q === '' || title.includes(q) || tag.includes(q));
        const matchAssignee = (assignee === '' || rowAssignee === assignee || rowAssignees.includes(assignee));
        const matchPriority = (priority === '' || rowPriority === priority);
        const matchMilestone = (milestone === '' || rowMilestone === milestone);

        row.style.display = (matchQ && matchAssignee && matchPriority && matchMilestone) ? '' : 'none';
    });
}

function resetProjFilters() {
    if (document.getElementById('projLiveSearchInput')) document.getElementById('projLiveSearchInput').value = '';
    if (document.getElementById('projFilterAssignee')) document.getElementById('projFilterAssignee').value = '';
    if (document.getElementById('projFilterPriority')) document.getElementById('projFilterPriority').value = '';
    if (document.getElementById('projFilterMilestone')) document.getElementById('projFilterMilestone').value = '';
    applyProjClientFilters();
}

function bindProjDragAndDrop() {
    let activeCard = null;
    let originContainer = null;
    let originNextSibling = null;
    let originStatus = null;
    let dropHandled = false;

    document.querySelectorAll('.project-tasks-workspace .kanban-task-card').forEach(card => {
        card.addEventListener('dragstart', function(e) {
            activeCard = this;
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
            document.querySelectorAll('.project-tasks-workspace .kanban-cards-list').forEach(list => list.classList.remove('drag-over'));

            // If dropped outside or drag cancelled without a valid drop, revert card to origin spot
            if (!dropHandled && originContainer && this.parentElement !== originContainer) {
                if (originNextSibling && originNextSibling.parentElement === originContainer) {
                    originContainer.insertBefore(this, originNextSibling);
                } else {
                    originContainer.appendChild(this);
                }
                this.dataset.status = originStatus;
                refreshProjColumnCounters();
            }

            activeCard = null;
            originContainer = null;
            originNextSibling = null;
            originStatus = null;
            dropHandled = false;
        });
    });

    document.querySelectorAll('.project-tasks-workspace .kanban-cards-list').forEach(list => {
        list.addEventListener('dragover', function(e) {
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
            this.classList.add('drag-over');

            if (!activeCard) return;
            const afterElement = getProjDragAfterElement(this, e.clientY);
            if (afterElement == null) {
                this.appendChild(activeCard);
            } else {
                this.insertBefore(activeCard, afterElement);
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
            if (!activeCard) return;
            dropHandled = true;

            const targetList = this;
            const newStatus = targetList.dataset.status;
            const taskId    = activeCard.dataset.id;
            const prevStatus = originStatus;
            const draggedEl = activeCard;
            const origCont  = originContainer;
            const origSib   = originNextSibling;

            // Strict check: if non-completer drags into Completed, instantly snap back
            if (newStatus === 'Completed' && !window.CAN_COMPLETE_TASK) {
                showToast('Restricted: Only Super Admins, Admins, or Project Managers can mark tasks as Completed.', 'error');
                if (origSib && origSib.parentElement === origCont) {
                    origCont.insertBefore(draggedEl, origSib);
                } else {
                    origCont.appendChild(draggedEl);
                }
                draggedEl.dataset.status = prevStatus;
                refreshProjColumnCounters();
                return;
            }

            if (newStatus !== prevStatus) {
                draggedEl.dataset.status = newStatus;
                postTaskAction({ ajax_action: 'update_status', task_id: taskId, status: newStatus })
                    .then(res => {
                        if (res.success) {
                            showToast(`Moved to ${newStatus}`);
                            refreshProjColumnCounters();
                        } else {
                            showToast(res.message || 'Failed to update status', 'error');
                            // Revert smoothly without whole page reload
                            if (origSib && origSib.parentElement === origCont) {
                                origCont.insertBefore(draggedEl, origSib);
                            } else {
                                origCont.appendChild(draggedEl);
                            }
                            draggedEl.dataset.status = prevStatus;
                            refreshProjColumnCounters();
                        }
                    })
                    .catch(() => {
                        showToast('Network error while updating status', 'error');
                        if (origSib && origSib.parentElement === origCont) {
                            origCont.insertBefore(draggedEl, origSib);
                        } else {
                            origCont.appendChild(draggedEl);
                        }
                        draggedEl.dataset.status = prevStatus;
                        refreshProjColumnCounters();
                    });
            }

            refreshProjColumnCounters();
        });
    });
}

function getProjDragAfterElement(container, y) {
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

function refreshProjColumnCounters() {
    document.querySelectorAll('.project-tasks-workspace .kanban-column').forEach(col => {
        const status = col.dataset.status;
        const list = col.querySelector('.kanban-cards-list');
        const cards = list ? list.querySelectorAll('.kanban-task-card') : [];
        const count = cards.length;

        const badge = document.getElementById(`proj-badge-count-${status}`);
        if (badge) badge.textContent = count;

        let emptyBox = list ? list.querySelector('.empty-column-box') : null;
        if (count === 0) {
            if (!emptyBox && list) {
                const box = document.createElement('div');
                box.className = 'empty-column-box';
                box.dataset.emptyFor = status;
                const addBtn = window.CAN_CREATE_TASK ? `
                    <button type="button" class="btn-create-task-empty" onclick="openProjectAddTaskModal('${status}')">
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
            } else if (emptyBox) {
                emptyBox.style.display = 'flex';
            }
        } else if (emptyBox) {
            emptyBox.style.display = 'none';
        }
    });
}

function exportProjTasksTableCSV() {
    const table = document.getElementById('exportProjSummaryTable');
    if (!table) return;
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
    a.download = `project_tasks_${new Date().toISOString().slice(0,10)}.csv`;
    a.click();
}

// Bind project tasks interactions on DOM ready
document.addEventListener('DOMContentLoaded', function() {
    // View Switcher Tab clicks
    document.querySelectorAll('.project-tasks-workspace .tab-btn').forEach(btn => {
        btn.addEventListener('click', function() {
            document.querySelectorAll('.project-tasks-workspace .tab-btn').forEach(b => b.classList.remove('active'));
            document.querySelectorAll('.project-tasks-workspace .view-panel').forEach(p => {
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

    // Live Search
    const searchInp = document.getElementById('projLiveSearchInput');
    if (searchInp) {
        searchInp.addEventListener('input', applyProjClientFilters);
    }

    bindProjDragAndDrop();
    refreshProjColumnCounters();

    // Portal Kanban dropdown menus to document.body so they are never clipped by card/column overflow
    (function initProjKanbanDropdownPortal() {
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

// ── Horizontal Tabs Scrolling & Active Center ───────────────────────────────
document.addEventListener('DOMContentLoaded', function() {
    const tabsWrapper = document.querySelector('.pm-nav-tabs-wrapper');
    if (tabsWrapper) {
        // 1. Mouse wheel horizontal scrolling
        tabsWrapper.addEventListener('wheel', function(e) {
            if (e.deltaY !== 0) {
                e.preventDefault();
                this.scrollLeft += e.deltaY;
            }
        }, { passive: false });

        // 2. Mouse drag-to-scroll (pan)
        let isDown = false;
        let startX = 0;
        let scrollStart = 0;
        let hasDragged = false;

        tabsWrapper.addEventListener('mousedown', function(e) {
            isDown = true;
            hasDragged = false;
            tabsWrapper.classList.add('is-dragging');
            startX = e.pageX - tabsWrapper.offsetLeft;
            scrollStart = tabsWrapper.scrollLeft;
        });

        window.addEventListener('mouseup', function() {
            if (isDown) {
                isDown = false;
                tabsWrapper.classList.remove('is-dragging');
            }
        });

        tabsWrapper.addEventListener('mousemove', function(e) {
            if (!isDown) return;
            const x = e.pageX - tabsWrapper.offsetLeft;
            const walk = (x - startX) * 1.5;
            if (Math.abs(walk) > 4) {
                hasDragged = true;
                e.preventDefault();
                tabsWrapper.scrollLeft = scrollStart - walk;
            }
        });

        tabsWrapper.querySelectorAll('a.nav-link').forEach(link => {
            link.addEventListener('click', function(e) {
                if (hasDragged) {
                    e.preventDefault();
                    hasDragged = false;
                }
            });
        });

        // 3. Center active tab into view on load
        const activeLink = tabsWrapper.querySelector('.nav-link.active');
        if (activeLink) {
            setTimeout(function() {
                activeLink.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'center' });
            }, 100);
        }
    }
});
</script>

<?php include 'dashboard_footer.php'; ?>
