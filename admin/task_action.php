<?php
// task_action.php — pure AJAX endpoint, zero includes, zero HTML possible
// Place this file in the same /admin/ folder as tasks.php

if (session_status() === PHP_SESSION_NONE) session_start();

require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/task_delay_helper.php';
if (file_exists(__DIR__ . '/../core/activity_logger.php')) {
    require_once __DIR__ . '/../core/activity_logger.php';
}

// ── Auth ──────────────────────────────────────────────────────────────────────
$user_id   = intval($_SESSION['user_id'] ?? 0);
$user_role = strtolower($_SESSION['role'] ?? '');
// Always verify active role from DB to prevent stale session privileges
if ($user_id > 0 && isset($conn) && $conn instanceof mysqli) {
    $rs = $conn->prepare("SELECT role, status FROM users WHERE user_id = ? LIMIT 1");
    if ($rs) {
        $rs->bind_param("i", $user_id);
        $rs->execute();
        $ru = $rs->get_result()->fetch_assoc();
        $rs->close();
        if (!$ru || strtolower(trim($ru['status'] ?? 'active')) !== 'active') {
            $user_id = 0;
        } else {
            $user_role = strtolower(trim($ru['role'] ?? 'user'));
            $_SESSION['role'] = $user_role;
        }
    }
}
$role      = $user_role;
$is_admin  = gfx_can_edit_task($user_role);

// ── CSV Template Download (GET) ───────────────────────────────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && !empty($_GET['download_csv_template'])) {
    if (!$user_id || !canUserCreateTask($user_role)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Unauthorized';
        exit;
    }

    $tpl_project_id = intval($_GET['project_id'] ?? 0);
    $sample_assignee = 'username';
    $sample_assignee2 = '';
    $u_q = @$conn->query("SELECT username, name, email FROM users WHERE (status='active' OR status IS NULL) AND role NOT IN ('student','client','client_sub') ORDER BY user_id ASC LIMIT 2");
    if ($u_q) {
        $idx_u = 0;
        while ($ur = $u_q->fetch_assoc()) {
            $val = !empty($ur['username']) ? $ur['username'] : (!empty($ur['email']) ? $ur['email'] : $ur['name']);
            if ($idx_u === 0 && !empty($val)) $sample_assignee = $val;
            if ($idx_u === 1 && !empty($val)) $sample_assignee2 = $val;
            $idx_u++;
        }
    }

    $sample_project = '';
    $sample_milestone = '';
    if ($tpl_project_id > 0) {
        $ms_q = @$conn->query("SELECT title FROM project_milestones WHERE project_id = {$tpl_project_id} ORDER BY order_num ASC LIMIT 1");
        if ($ms_q && ($mr = $ms_q->fetch_assoc())) {
            $sample_milestone = $mr['title'] ?? '';
        }
    } else {
        $pr_q = @$conn->query("SELECT project_name FROM projects ORDER BY id DESC LIMIT 1");
        if ($pr_q && ($pr = $pr_q->fetch_assoc())) {
            $sample_project = $pr['project_name'] ?? '';
        }
    }

    $due1 = date('Y-m-d', strtotime('+3 days'));
    $due2 = date('Y-m-d', strtotime('+5 days'));
    $group_sample = $sample_assignee2 ? ($sample_assignee . '; ' . $sample_assignee2) : $sample_assignee;

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="tasks_bulk_template.csv"');
    header('Cache-Control: no-store, no-cache');
    echo "\xEF\xBB\xBF"; // UTF-8 BOM for Excel

    $out = fopen('php://output', 'w');
    if ($tpl_project_id > 0) {
        fputcsv($out, ['title', 'description', 'task_type', 'milestone', 'assignees', 'priority', 'status', 'due_date', 'estimated_hours']);
        fputcsv($out, ['Design homepage hero concepts', 'Create 2 desktop and mobile hero variations', 'UI Design', $sample_milestone, $sample_assignee, 'High', 'Pending', $due1, '4']);
        fputcsv($out, ['QA responsive breakpoints', 'Verify tablet and mobile views across Safari and Chrome', 'Operations', $sample_milestone, $group_sample, 'Medium', 'Pending', $due2, '2.5']);
    } else {
        fputcsv($out, ['title', 'description', 'task_type', 'project', 'assignees', 'priority', 'status', 'due_date', 'estimated_hours']);
        fputcsv($out, ['Design homepage hero concepts', 'Create 2 desktop and mobile hero variations', 'UI Design', $sample_project, $sample_assignee, 'High', 'Pending', $due1, '4']);
        fputcsv($out, ['QA responsive breakpoints', 'Verify tablet and mobile views across Safari and Chrome', 'Operations', $sample_project, $group_sample, 'Medium', 'Pending', $due2, '2.5']);
    }
    fclose($out);
    exit;
}

header('Content-Type: application/json');
$action    = $_POST['ajax_action'] ?? $_POST['action'] ?? '';
$task_id   = intval($_POST['task_id'] ?? 0);

if (!$user_id) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']); exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'POST method required']); exit;
}
gfx_require_csrf(true);
if (!$action) {
    echo json_encode(['success' => false, 'message' => 'Bad request']); exit;
}

// ── Verify ownership if task_id provided ──────────────────────────────────────
$t = null;
if ($task_id > 0) {
    $check = $conn->prepare("SELECT id, created_by, assigned_to, stage, status FROM tasks WHERE id=?");
    $check->bind_param("i", $task_id);
    $check->execute();
    $t = $check->get_result()->fetch_assoc();

    $is_member = ($t && ($t['assigned_to'] == $user_id || $t['created_by'] == $user_id || isUserAssignedToTask($conn, $task_id, $user_id)));
    if (!$t || (!$is_admin && !$is_member)) {
        echo json_encode(['success' => false, 'message' => 'Unauthorized: You do not have permission to modify this task']); exit;
    }
}

// ── Actions ───────────────────────────────────────────────────────────────────
if ($action === 'create_task') {
    if (!canUserCreateTask($user_role)) {
        echo json_encode(['success' => false, 'message' => 'Restricted: Only Super Admins, Admins, and Project Managers can create tasks.']);
        exit;
    }

    $title           = trim($_POST['title'] ?? '');
    $description     = trim($_POST['description'] ?? '');
    $priority        = $_POST['priority'] ?? 'Medium';
    $status          = $_POST['status'] ?? 'Pending';
    $stage           = trim($_POST['stage'] ?? 'Brief');
    $due_date        = !empty($_POST['due_date']) ? $_POST['due_date'] : date('Y-m-d', strtotime('+3 days'));
    $assignee_ids    = parseAssigneeIdsInput($_POST['assignees'] ?? null, intval($_POST['assigned_to'] ?? 0) ?: $user_id);
    $assigned_to     = !empty($assignee_ids) ? $assignee_ids[0] : $user_id;
    $project_id      = intval($_POST['project_id'] ?? 0) ?: null;
    $milestone_id    = intval($_POST['milestone_id'] ?? 0) ?: null;
    $task_type       = trim($_POST['task_type'] ?? 'Design');
    $estimated_hours = floatval($_POST['estimated_hours'] ?? 0);
    $logged_hours    = floatval($_POST['logged_hours'] ?? 0);

    if (empty($title)) {
        echo json_encode(['success' => false, 'message' => 'Task title is required']); exit;
    }

    $allowed_status = ['Pending', 'In Progress', 'In Review', 'Completed', 'Cancelled'];
    if (!in_array($status, $allowed_status)) $status = 'Pending';

    // Strict rule: only Super Admins, Admins, or PMs can create tasks as Completed
    if ($status === 'Completed' && function_exists('canUserCompleteTask') && !canUserCompleteTask($user_role)) {
        $status = 'In Review';
    }

    $stmt = $conn->prepare("INSERT INTO tasks (title, description, priority, status, stage, due_date, assigned_to, project_id, milestone_id, task_type, estimated_hours, logged_hours, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
    $stmt->bind_param("ssssssiiisddi", $title, $description, $priority, $status, $stage, $due_date, $assigned_to, $project_id, $milestone_id, $task_type, $estimated_hours, $logged_hours, $user_id);
    
    if ($stmt->execute()) {
        $new_id = $conn->insert_id;
        $sync_res = syncTaskAssignees($conn, $new_id, $assignee_ids, $user_id);
        $notify_ids = array_values(array_filter($sync_res['all_ids'], function($id) use ($user_id) { return $id != $user_id; }));
        if (!empty($notify_ids) && file_exists(__DIR__ . '/../core/notification_mailer.php')) {
            require_once __DIR__ . '/../core/notification_mailer.php';
            if (function_exists('notifyTaskAssigned')) notifyTaskAssigned($conn, $new_id, $notify_ids);
        }
        $lbl = $sync_res['is_group'] ? ('Grouped task created with ' . count($sync_res['all_ids']) . ' members') : 'Task created successfully';
        echo json_encode(['success' => true, 'task_id' => $new_id, 'is_group' => $sync_res['is_group'], 'message' => $lbl]);
    } else {
        echo json_encode(['success' => false, 'message' => $conn->error]);
    }
    exit;

} elseif ($action === 'bulk_import_csv') {
    if (!canUserCreateTask($user_role)) {
        echo json_encode(['success' => false, 'message' => 'Restricted: Only Super Admins, Admins, and Project Managers can import tasks.']);
        exit;
    }

    if (!isset($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
        $errCode = $_FILES['csv_file']['error'] ?? -1;
        echo json_encode(['success' => false, 'message' => 'Please upload a valid CSV file (error code: ' . $errCode . ').']);
        exit;
    }

    $orig_filename = (string)($_FILES['csv_file']['name'] ?? 'upload.csv');
    $ext = strtolower(pathinfo($orig_filename, PATHINFO_EXTENSION));
    if (!in_array($ext, ['csv', 'txt'], true)) {
        echo json_encode(['success' => false, 'message' => 'Invalid file format. Please upload a .csv file.']);
        exit;
    }

    if (intval($_FILES['csv_file']['size'] ?? 0) > 5 * 1024 * 1024) {
        echo json_encode(['success' => false, 'message' => 'CSV file exceeds the 5 MB size limit.']);
        exit;
    }

    $dry_run           = !empty($_POST['dry_run']) && intval($_POST['dry_run']) === 1;
    $send_emails       = !isset($_POST['send_emails']) || intval($_POST['send_emails']) === 1;
    $locked_project_id = intval($_POST['locked_project_id'] ?? 0);
    $default_project   = $locked_project_id > 0 ? $locked_project_id : (intval($_POST['default_project_id'] ?? 0) ?: null);
    $default_milestone = intval($_POST['default_milestone_id'] ?? 0) ?: null;
    $default_assignee  = intval($_POST['default_assignee_id'] ?? 0) ?: $user_id;
    $default_priority  = in_array($_POST['default_priority'] ?? '', ['Low', 'Medium', 'High'], true) ? $_POST['default_priority'] : 'Medium';
    $default_status    = in_array($_POST['default_status'] ?? '', ['Pending', 'In Progress', 'In Review', 'Completed', 'Cancelled'], true) ? $_POST['default_status'] : 'Pending';
    $default_task_type = trim((string)($_POST['default_task_type'] ?? 'Design')) ?: 'Design';
    $default_due_raw   = trim((string)($_POST['default_due_date'] ?? ''));
    $default_due       = ($default_due_raw !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $default_due_raw)) ? $default_due_raw : date('Y-m-d', strtotime('+3 days'));
    $can_complete      = function_exists('canUserCompleteTask') ? canUserCompleteTask($user_role) : false;

    if ($default_status === 'Completed' && !$can_complete) {
        $default_status = 'In Review';
    }

    // Load lookup maps for users, projects, milestones
    $users_by_id       = [];
    $users_by_username = [];
    $users_by_email    = [];
    $users_by_name     = [];
    $u_res = @$conn->query("SELECT user_id, name, username, email FROM users WHERE (status='active' OR status IS NULL) AND role NOT IN ('student','client','client_sub')");
    if ($u_res) {
        while ($u = $u_res->fetch_assoc()) {
            $uid = intval($u['user_id']);
            $nm  = trim((string)($u['name'] ?? ''));
            $un  = strtolower(trim((string)($u['username'] ?? '')));
            $em  = strtolower(trim((string)($u['email'] ?? '')));
            $users_by_id[$uid] = ['id' => $uid, 'name' => $nm, 'username' => trim((string)($u['username'] ?? '')), 'email' => $em];
            if ($un !== '') $users_by_username[$un] = $uid;
            if ($em !== '') $users_by_email[$em] = $uid;
            if ($nm !== '') $users_by_name[strtolower($nm)] = $uid;
        }
    }

    $projects_by_id   = [];
    $projects_by_name = [];
    $p_res = @$conn->query("SELECT id, project_name FROM projects");
    if ($p_res) {
        while ($p = $p_res->fetch_assoc()) {
            $pid = intval($p['id']);
            $pnm = trim((string)($p['project_name'] ?? ''));
            $projects_by_id[$pid] = $pnm;
            if ($pnm !== '') $projects_by_name[strtolower($pnm)] = $pid;
        }
    }

    $milestones_by_id   = [];
    $milestones_by_proj = [];
    $m_res = @$conn->query("SELECT id, project_id, title FROM project_milestones");
    if ($m_res) {
        while ($m = $m_res->fetch_assoc()) {
            $mid = intval($m['id']);
            $mpid = intval($m['project_id']);
            $mt = trim((string)($m['title'] ?? ''));
            $milestones_by_id[$mid] = ['id' => $mid, 'project_id' => $mpid, 'title' => $mt];
            if ($mt !== '') {
                $milestones_by_proj[$mpid][strtolower($mt)] = $mid;
            }
        }
    }

    // Open & parse CSV cleanly (supporting CRLF/LF/CR and UTF-8 BOM)
    $fh = @fopen($_FILES['csv_file']['tmp_name'], 'r');
    if (!$fh) {
        echo json_encode(['success' => false, 'message' => 'Could not read uploaded CSV file.']);
        exit;
    }

    // Detect delimiter from first non-empty line (comma vs semicolon vs tab)
    $first_line = '';
    while (($line = fgets($fh)) !== false) {
        if (trim($line) !== '') { $first_line = $line; break; }
    }
    rewind($fh);
    $delimiter = ',';
    if ($first_line !== '') {
        $c_comma = substr_count($first_line, ',');
        $c_semi  = substr_count($first_line, ';');
        $c_tab   = substr_count($first_line, "\t");
        if ($c_tab > $c_comma && $c_tab >= $c_semi) $delimiter = "\t";
        elseif ($c_semi > $c_comma && $c_comma === 0) $delimiter = ';';
    }

    $header_row = fgetcsv($fh, 0, $delimiter);
    if (!is_array($header_row) || empty($header_row)) {
        fclose($fh);
        echo json_encode(['success' => false, 'message' => 'CSV file appears to be empty.']);
        exit;
    }

    // Strip UTF-8 BOM from first column header
    $header_row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header_row[0]);

    $col_aliases = [
        'title'           => ['title', 'tasktitle', 'task', 'taskname', 'name'],
        'description'     => ['description', 'desc', 'details', 'notes', 'brief'],
        'task_type'       => ['tasktype', 'category', 'tag', 'type'],
        'project'         => ['project', 'projectname', 'projectid'],
        'milestone'       => ['milestone', 'milestonename', 'milestoneid', 'phase'],
        'assignees'       => ['assignees', 'assignee', 'assignedto', 'username', 'usernames', 'assigneeusername', 'member', 'members', 'owner', 'staff'],
        'priority'        => ['priority', 'prio'],
        'status'          => ['status', 'column', 'state'],
        'due_date'        => ['duedate', 'due', 'deadline', 'date'],
        'estimated_hours' => ['estimatedhours', 'esthours', 'est', 'hours', 'duration'],
        'stage'           => ['stage', 'workflowstage']
    ];

    $col_map = [];
    $raw_headers = [];
    foreach ($header_row as $col_idx => $h_val) {
        $raw_headers[] = trim((string)$h_val);
        $norm = strtolower(preg_replace('/[^a-z0-9]+/', '', (string)$h_val));
        foreach ($col_aliases as $field => $aliases) {
            if (!isset($col_map[$field]) && in_array($norm, $aliases, true)) {
                $col_map[$field] = $col_idx;
            }
        }
    }

    if (!isset($col_map['title'])) {
        fclose($fh);
        echo json_encode([
            'success' => false,
            'message' => 'Missing required "title" column in CSV header. Found headers: ' . implode(', ', array_filter($raw_headers))
        ]);
        exit;
    }

    $parseCsvDate = function($raw) use ($default_due) {
        $s = trim((string)$raw);
        if ($s === '') return [$default_due, null];
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $s, $m)) {
            if (checkdate(intval($m[2]), intval($m[3]), intval($m[1]))) {
                return [sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]), null];
            }
        }
        // Support DD/MM/YYYY or DD-MM-YYYY
        if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/', $s, $m)) {
            $a = intval($m[1]); $b = intval($m[2]); $y = intval($m[3]);
            if ($a > 12 && checkdate($b, $a, $y)) {
                return [sprintf('%04d-%02d-%02d', $y, $b, $a), null];
            }
            if (checkdate($b, $a, $y)) {
                return [sprintf('%04d-%02d-%02d', $y, $b, $a), null];
            }
            if (checkdate($a, $b, $y)) {
                return [sprintf('%04d-%02d-%02d', $y, $a, $b), null];
            }
        }
        $ts = strtotime($s);
        if ($ts !== false) {
            return [date('Y-m-d', $ts), null];
        }
        return [$default_due, "Invalid due_date '{$s}', used default ({$default_due})"];
    };

    $parsed_rows = [];
    $preview_rows = [];
    $skipped_count = 0;
    $line_num = 1;
    $max_rows = 500;

    while (($row = fgetcsv($fh, 0, $delimiter)) !== false) {
        $line_num++;
        // Skip completely blank lines
        $non_empty = false;
        foreach ($row as $cell) {
            if (trim((string)$cell) !== '') { $non_empty = true; break; }
        }
        if (!$non_empty) continue;

        if (count($parsed_rows) + $skipped_count >= $max_rows) {
            fclose($fh);
            echo json_encode(['success' => false, 'message' => "CSV exceeds the maximum limit of {$max_rows} rows per upload. Please split into smaller files."]);
            exit;
        }

        $getVal = function($field) use ($col_map, $row) {
            if (!isset($col_map[$field])) return '';
            return trim((string)($row[$col_map[$field]] ?? ''));
        };

        $row_warnings = [];
        $title = $getVal('title');
        if ($title === '') {
            $skipped_count++;
            $preview_rows[] = [
                'row_num'  => $line_num,
                'status'   => 'error',
                'title'    => '(Missing title)',
                'message'  => 'Row skipped: task title is required.'
            ];
            continue;
        }

        $description = $getVal('description');
        $task_type   = $getVal('task_type') ?: $default_task_type;
        $stage       = $getVal('stage') ?: 'Brief';

        // Resolve Project
        $project_id = $default_project;
        if ($locked_project_id > 0) {
            $project_id = $locked_project_id;
        } else {
            $raw_proj = $getVal('project');
            if ($raw_proj !== '') {
                if (ctype_digit($raw_proj) && isset($projects_by_id[intval($raw_proj)])) {
                    $project_id = intval($raw_proj);
                } elseif (isset($projects_by_name[strtolower($raw_proj)])) {
                    $project_id = $projects_by_name[strtolower($raw_proj)];
                } else {
                    $row_warnings[] = "Project '{$raw_proj}' not found (used fallback)";
                }
            }
        }

        // Resolve Milestone
        $milestone_id = $default_milestone;
        $raw_ms = $getVal('milestone');
        if ($raw_ms !== '') {
            if (ctype_digit($raw_ms) && isset($milestones_by_id[intval($raw_ms)])) {
                $milestone_id = intval($raw_ms);
            } elseif ($project_id && isset($milestones_by_proj[$project_id][strtolower($raw_ms)])) {
                $milestone_id = $milestones_by_proj[$project_id][strtolower($raw_ms)];
            } else {
                $row_warnings[] = "Milestone '{$raw_ms}' not found";
            }
        }

        // Resolve Assignees (primary: username / @username; fallbacks: email, user_id, exact name)
        $assignee_ids = [];
        $invalid_assignees = [];
        $raw_assignees = $getVal('assignees');
        if ($raw_assignees !== '') {
            $tokens = preg_split('/[;,|]+/', $raw_assignees);
            foreach ($tokens as $tok) {
                $tok = trim($tok);
                if ($tok === '') continue;
                $tok_clean = ltrim($tok, '@');
                $tok_l = strtolower($tok_clean);
                $matched_uid = 0;
                if ($tok_l !== '' && isset($users_by_username[$tok_l])) {
                    $matched_uid = $users_by_username[$tok_l];
                } elseif ($tok_l !== '' && isset($users_by_email[$tok_l])) {
                    $matched_uid = $users_by_email[$tok_l];
                } elseif (ctype_digit($tok_clean) && isset($users_by_id[intval($tok_clean)])) {
                    $matched_uid = intval($tok_clean);
                } elseif ($tok_l !== '' && isset($users_by_name[$tok_l])) {
                    $matched_uid = $users_by_name[$tok_l];
                }
                if ($matched_uid > 0) {
                    if (!in_array($matched_uid, $assignee_ids, true)) $assignee_ids[] = $matched_uid;
                } else {
                    $invalid_assignees[] = $tok;
                }
            }
        }
        if (!empty($invalid_assignees)) {
            $skipped_count++;
            $preview_rows[] = [
                'row_num'  => $line_num,
                'status'   => 'error',
                'title'    => $title,
                'message'  => 'Invalid assignee username(s): ' . implode(', ', $invalid_assignees) . ' — use a valid active team @username.'
            ];
            continue;
        }
        if (empty($assignee_ids)) {
            $assignee_ids = [$default_assignee];
        }
        $assigned_to = $assignee_ids[0];

        // Resolve Priority
        $raw_prio = strtolower($getVal('priority'));
        $priority = $default_priority;
        if ($raw_prio !== '') {
            if (in_array($raw_prio, ['low', 'l'], true)) $priority = 'Low';
            elseif (in_array($raw_prio, ['medium', 'med', 'm', 'normal'], true)) $priority = 'Medium';
            elseif (in_array($raw_prio, ['high', 'h', 'urgent', 'critical'], true)) $priority = 'High';
            else $row_warnings[] = "Unknown priority '{$raw_prio}', used {$default_priority}";
        }

        // Resolve Status
        $raw_st = strtolower(preg_replace('/[\s_-]+/', '', $getVal('status')));
        $status = $default_status;
        if ($raw_st !== '') {
            if (in_array($raw_st, ['pending', 'todo', 'open', 'new'], true)) $status = 'Pending';
            elseif (in_array($raw_st, ['inprogress', 'progress', 'wip', 'doing'], true)) $status = 'In Progress';
            elseif (in_array($raw_st, ['inreview', 'review', 'reviewready', 'pendingreview'], true)) $status = 'In Review';
            elseif (in_array($raw_st, ['completed', 'complete', 'done'], true)) {
                if ($can_complete) $status = 'Completed';
                else { $status = 'In Review'; $row_warnings[] = 'Completed restricted to Admin/PM (set to In Review)'; }
            } elseif (in_array($raw_st, ['cancelled', 'canceled'], true)) $status = 'Cancelled';
            else $row_warnings[] = "Unknown status, used {$default_status}";
        }

        // Resolve Due Date
        list($due_date, $date_warn) = $parseCsvDate($getVal('due_date'));
        if ($date_warn) $row_warnings[] = $date_warn;

        // Resolve Estimated Hours
        $raw_hrs = preg_replace('/[^0-9.\-]/', '', $getVal('estimated_hours'));
        $estimated_hours = ($raw_hrs !== '' && is_numeric($raw_hrs)) ? max(0, floatval($raw_hrs)) : 0.0;

        $assignee_names = array_map(function($uid) use ($users_by_id) {
            if (!isset($users_by_id[$uid])) return 'User #' . $uid;
            $u = $users_by_id[$uid];
            return !empty($u['username']) ? ($u['name'] . ' (@' . $u['username'] . ')') : $u['name'];
        }, $assignee_ids);

        $parsed_rows[] = [
            'row_num'         => $line_num,
            'title'           => $title,
            'description'     => $description,
            'task_type'       => $task_type,
            'project_id'      => $project_id,
            'milestone_id'    => $milestone_id,
            'assignee_ids'    => $assignee_ids,
            'assigned_to'     => $assigned_to,
            'priority'        => $priority,
            'status'          => $status,
            'stage'           => $stage,
            'due_date'        => $due_date,
            'estimated_hours' => $estimated_hours,
            'logged_hours'    => 0.0
        ];

        $preview_rows[] = [
            'row_num'         => $line_num,
            'status'          => empty($row_warnings) ? 'valid' : 'warning',
            'title'           => $title,
            'description'     => $description,
            'task_type'       => $task_type,
            'project_name'    => $project_id && isset($projects_by_id[$project_id]) ? $projects_by_id[$project_id] : 'General',
            'milestone_name'  => $milestone_id && isset($milestones_by_id[$milestone_id]) ? $milestones_by_id[$milestone_id]['title'] : '',
            'assignees_label' => implode(', ', $assignee_names),
            'is_group'        => count($assignee_ids) > 1,
            'priority'        => $priority,
            'task_status'     => $status,
            'due_date'        => $due_date,
            'estimated_hours' => $estimated_hours,
            'warnings'        => $row_warnings
        ];
    }
    fclose($fh);

    // Dry-run preview mode (no DB writes) — still return error rows for inspection
    if ($dry_run && !empty($preview_rows)) {
        $warn_count = 0;
        foreach ($preview_rows as $pr) {
            if (($pr['status'] ?? '') === 'warning') $warn_count++;
        }
        echo json_encode([
            'success'       => true,
            'dry_run'       => true,
            'valid_count'   => count($parsed_rows),
            'warning_count' => $warn_count,
            'skipped_count' => $skipped_count,
            'preview_rows'  => array_slice($preview_rows, 0, 100),
            'total_preview' => count($preview_rows),
            'message'       => count($parsed_rows) > 0
                ? ('CSV parsed successfully: ' . count($parsed_rows) . ' valid task(s) ready to import.')
                : 'No valid rows found — review the errors below.'
        ]);
        exit;
    }

    if (empty($parsed_rows)) {
        echo json_encode([
            'success'       => false,
            'message'       => 'No valid task rows found in the CSV file.',
            'preview_rows'  => $preview_rows,
            'skipped_count' => $skipped_count
        ]);
        exit;
    }

    // Execute actual import inside a DB transaction
    if (function_exists('ensureTaskUserSchema')) {
        ensureTaskUserSchema($conn);
    }

    $created_ids = [];
    $group_count = 0;

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("INSERT INTO tasks (title, description, priority, status, stage, due_date, assigned_to, project_id, milestone_id, task_type, estimated_hours, logged_hours, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
        if (!$stmt) {
            throw new Exception('Failed to prepare CSV bulk insert: ' . $conn->error);
        }

        foreach ($parsed_rows as $r) {
            $stmt->bind_param(
                "ssssssiiisddi",
                $r['title'],
                $r['description'],
                $r['priority'],
                $r['status'],
                $r['stage'],
                $r['due_date'],
                $r['assigned_to'],
                $r['project_id'],
                $r['milestone_id'],
                $r['task_type'],
                $r['estimated_hours'],
                $r['logged_hours'],
                $user_id
            );
            if (!$stmt->execute()) {
                throw new Exception('Import failed on CSV row #' . $r['row_num'] . ' ("' . $r['title'] . '"): ' . $stmt->error);
            }
            $new_id = $conn->insert_id;
            $created_ids[] = $new_id;

            $sync_res = syncTaskAssignees($conn, $new_id, $r['assignee_ids'], $user_id);
            if (!empty($sync_res['is_group'])) $group_count++;

            if ($r['status'] !== 'Pending' && function_exists('recordTaskStatusTimestamp')) {
                recordTaskStatusTimestamp($conn, $new_id, $r['status']);
            }
        }
        $stmt->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        exit;
    }

    $created_count = count($created_ids);
    if (function_exists('logActivity')) {
        @logActivity($conn, 'bulk_import_csv', "Imported {$created_count} task(s) from CSV ({$orig_filename})", 'task', $created_ids[0]);
    }

    $mail_stats = ['notified_users' => 0, 'emails_sent' => 0, 'emails_failed' => 0];
    if (file_exists(__DIR__ . '/../core/notification_mailer.php')) {
        require_once __DIR__ . '/../core/notification_mailer.php';
        if (function_exists('notifyBulkTasksAssigned')) {
            try {
                $res_mail = notifyBulkTasksAssigned($conn, $created_ids, $user_id, $send_emails);
                if (is_array($res_mail)) {
                    $mail_stats = $res_mail;
                }
            } catch (Throwable $e) {
                error_log('notifyBulkTasksAssigned error: ' . $e->getMessage());
            }
        }
    }

    $email_suffix = '';
    if ($send_emails && $mail_stats['emails_sent'] > 0) {
        $email_suffix = " · {$mail_stats['emails_sent']} email digest(s) sent";
    } elseif ($send_emails && $mail_stats['emails_failed'] > 0) {
        $email_suffix = " · {$mail_stats['emails_failed']} email(s) failed (check Mailbox Settings)";
    }

    $msg = "{$created_count} " . ($created_count === 1 ? 'task' : 'tasks') . ' imported from CSV successfully'
        . ($group_count > 0 ? " ({$group_count} grouped)" : '')
        . ($skipped_count > 0 ? " · {$skipped_count} blank/invalid row(s) skipped" : '')
        . $email_suffix . '!';

    echo json_encode([
        'success'       => true,
        'created_count' => $created_count,
        'skipped_count' => $skipped_count,
        'group_count'   => $group_count,
        'emails_sent'   => $mail_stats['emails_sent'],
        'emails_failed' => $mail_stats['emails_failed'],
        'task_ids'      => $created_ids,
        'message'       => $msg
    ]);
    exit;

} elseif ($action === 'edit_task') {
    if (!$task_id || !$t) {
        echo json_encode(['success' => false, 'message' => 'Task not found']); exit;
    }
    // DOUBLE-VALIDATION: Strictly require task-editing privileges (regular staff/sales/HR cannot alter task options, deadlines, or assignees)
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
    $milestone_id    = intval($_POST['milestone_id'] ?? 0) ?: null;
    $task_type       = trim($_POST['task_type'] ?? 'Design');
    $estimated_hours = max(0, floatval($_POST['estimated_hours'] ?? 0));
    $logged_hours    = max(0, floatval($_POST['logged_hours'] ?? 0));

    if (empty($title)) {
        echo json_encode(['success' => false, 'message' => 'Task title is required']); exit;
    }

    $allowed = ['Pending', 'In Progress', 'In Review', 'Completed', 'Cancelled'];
    if (!in_array($status, $allowed, true)) $status = 'Pending';

    // Strict rule: only Super Admins, Admins, Managers, or PMs can mark task as Completed or Cancelled
    if ($status === 'Completed' && !gfx_can_complete_task($user_role)) {
        http_response_code(403);
        echo json_encode([
            'success' => false, 
            'message' => 'Restricted: Only Super Admins, Admins, or Project Managers can mark tasks as Completed.'
        ]);
        exit;
    }
    if ($status === 'Cancelled' && !gfx_can_cancel_task($user_role)) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'message' => 'Restricted: Only Super Admins, Admins, Managers, or Project Managers can cancel tasks.'
        ]);
        exit;
    }

    $stmt = $conn->prepare("UPDATE tasks SET title=?, description=?, priority=?, status=?, due_date=?, project_id=?, milestone_id=?, task_type=?, estimated_hours=?, logged_hours=?, updated_at=NOW() WHERE id=?");
    $stmt->bind_param("sssssiisddi", $title, $description, $priority, $status, $due_date, $project_id, $milestone_id, $task_type, $estimated_hours, $logged_hours, $task_id);

    if ($stmt->execute()) {
        $sync_res = syncTaskAssignees($conn, $task_id, $assignee_ids, $user_id);
        if (function_exists('logActivity')) {
            @logActivity($conn, 'edit_task', "Updated task #{$task_id}: '{$title}'", 'task', $task_id);
        }
        $added_notify = array_values(array_filter($sync_res['added_ids'], function($id) use ($user_id) { return $id != $user_id; }));
        if (!empty($added_notify) && file_exists(__DIR__ . '/../core/notification_mailer.php')) {
            require_once __DIR__ . '/../core/notification_mailer.php';
            if (function_exists('notifyTaskAssigned')) notifyTaskAssigned($conn, $task_id, $added_notify);
        }
        if (function_exists('recordTaskStatusTimestamp')) {
            recordTaskStatusTimestamp($conn, $task_id, $status);
        } elseif (function_exists('applyTaskDelayPenalty')) {
            applyTaskDelayPenalty($conn, $task_id);
        }
        echo json_encode(['success' => true, 'is_group' => $sync_res['is_group'], 'message' => 'Task updated successfully']);
    } else {
        echo json_encode(['success' => false, 'message' => 'Failed to update task']);
    }
    exit;

} elseif ($action === 'update_task_assignees') {
    if (!$task_id || !$t) {
        echo json_encode(['success' => false, 'message' => 'Task not found']); exit;
    }
    if (!$is_admin && $t['created_by'] != $user_id) {
        echo json_encode(['success' => false, 'message' => 'Only Admins, PMs, or the task creator can manage task members']); exit;
    }
    $assignee_ids = parseAssigneeIdsInput($_POST['assignees'] ?? null, 0);
    if (empty($assignee_ids)) {
        echo json_encode(['success' => false, 'message' => 'Please select at least one team member']); exit;
    }
    $sync_res = syncTaskAssignees($conn, $task_id, $assignee_ids, $user_id);
    $added_notify = array_values(array_filter($sync_res['added_ids'], function($id) use ($user_id) { return $id != $user_id; }));
    if (!empty($added_notify) && file_exists(__DIR__ . '/../core/notification_mailer.php')) {
        require_once __DIR__ . '/../core/notification_mailer.php';
        if (function_exists('notifyTaskAssigned')) notifyTaskAssigned($conn, $task_id, $added_notify);
    }
    $members = getTaskAssignees($conn, $task_id);
    echo json_encode([
        'success'   => true,
        'assignees' => $members,
        'is_group'  => $sync_res['is_group'],
        'message'   => 'Task members updated (' . count($members) . ' assigned)'
    ]);
    exit;

} elseif ($action === 'get_task') {
    if (!$task_id || !$t) {
        echo json_encode(['success' => false, 'message' => 'Task not found']); exit;
    }

    $stmt = $conn->prepare("SELECT * FROM tasks WHERE id=?");
    $stmt->bind_param("i", $task_id);
    $stmt->execute();
    $task_data = $stmt->get_result()->fetch_assoc();
    $assignees = getTaskAssignees($conn, $task_id);
    $assignee_ids = array_map(function($m) { return intval($m['user_id']); }, $assignees);
    echo json_encode(['success' => true, 'task' => $task_data, 'assignees' => $assignees, 'assignee_ids' => $assignee_ids]);
    exit;

} elseif ($action === 'update_status') {
    if (!$task_id || !$t) {
        echo json_encode(['success' => false, 'message' => 'Task not found']); exit;
    }

    $allowed    = ['Pending', 'In Progress', 'In Review', 'Completed', 'Cancelled'];
    $new_status = $_POST['status'] ?? '';
    if (!in_array($new_status, $allowed)) {
        echo json_encode(['success' => false, 'message' => 'Invalid status']); exit;
    }

    // STRICT PERMISSION CHECK: Regular staff cannot directly complete or cancel tasks
    if ($new_status === 'Completed' && !gfx_can_complete_task($user_role)) {
        http_response_code(403);
        echo json_encode([
            'success' => false, 
            'message' => 'Restricted: Only Super Admins, Admins, or Project Managers can approve and mark a task as Completed. Please submit your task for "In Review" for manager verification.'
        ]);
        exit;
    }
    if ($new_status === 'Cancelled' && !gfx_can_cancel_task($user_role)) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'message' => 'Restricted: Only Super Admins, Admins, Managers, or Project Managers can cancel tasks.'
        ]);
        exit;
    }

    $stmt = $conn->prepare("UPDATE tasks SET status=?, updated_at=NOW() WHERE id=?");
    $stmt->bind_param("si", $new_status, $task_id);
    $stmt->execute();

    // Timestamp milestones & recalculate delay status
    if (function_exists('recordTaskStatusTimestamp')) {
        recordTaskStatusTimestamp($conn, $task_id, $new_status);
    }

    if (in_array($new_status, ['In Review', 'Completed'])) {
        if (file_exists(__DIR__ . '/../core/notification_mailer.php')) {
            require_once __DIR__ . '/../core/notification_mailer.php';
            if (function_exists('notifyTaskStatusChanged')) {
                notifyTaskStatusChanged($conn, $task_id, $new_status, $user_id);
            }
        }
    }

    echo json_encode(['success' => true, 'message' => 'Status updated']);
    exit;

} elseif ($action === 'advance_stage') {
    if (!$task_id || !$t) {
        echo json_encode(['success' => false, 'message' => 'Task not found']); exit;
    }
    $target_stage = trim($_POST['target_stage'] ?? '');
    $comment      = trim($_POST['comment'] ?? '');

    $res = advanceTaskStage($conn, $task_id, $target_stage, $user_id, $user_role, $comment);
    echo json_encode($res);
    exit;

} elseif ($action === 'add_subtask') {
    if (!$task_id || !$t) {
        echo json_encode(['success' => false, 'message' => 'Task not found']); exit;
    }
    $title       = trim($_POST['title'] ?? '');
    $assigned_to = intval($_POST['assigned_to'] ?? 0) ?: null;
    $due_date    = !empty($_POST['due_date']) ? $_POST['due_date'] : null;

    if (empty($title)) {
        echo json_encode(['success' => false, 'message' => 'Subtask title is required']); exit;
    }

    $sub_id = createSubtask($conn, $task_id, $title, $assigned_to, $due_date);
    echo json_encode(['success' => (bool)$sub_id, 'subtask_id' => $sub_id, 'message' => $sub_id ? 'Subtask added' : 'Failed to add subtask']);
    exit;

} elseif ($action === 'toggle_subtask') {
    $subtask_id = intval($_POST['subtask_id'] ?? 0);
    $status     = in_array(trim($_POST['status'] ?? 'Pending'), ['Pending', 'Completed'], true) ? trim($_POST['status']) : 'Pending';
    if ($subtask_id <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid subtask ID']); exit;
    }
    // IDOR Protection: verify caller owns/is assigned to the parent task or is task admin
    $st_chk = $conn->prepare("SELECT ts.task_id, t.assigned_to, t.created_by FROM task_subtasks ts JOIN tasks t ON ts.task_id = t.id WHERE ts.id = ? LIMIT 1");
    $st_chk->bind_param("i", $subtask_id);
    $st_chk->execute();
    $st_row = $st_chk->get_result()->fetch_assoc();
    $st_chk->close();
    $parent_tid = intval($st_row['task_id'] ?? 0);
    $is_sub_member = ($st_row && ($st_row['assigned_to'] == $user_id || $st_row['created_by'] == $user_id || isUserAssignedToTask($conn, $parent_tid, $user_id)));
    if (!$st_row || (!$is_admin && !$is_sub_member)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Unauthorized: You do not have permission to modify this subtask']); exit;
    }
    $success = toggleSubtaskStatus($conn, $subtask_id, $status);
    echo json_encode(['success' => $success, 'message' => $success ? 'Subtask updated' : 'Failed to update subtask']);
    exit;

} elseif ($action === 'add_task_comment') {
    if (!$task_id || !$t) {
        echo json_encode(['success' => false, 'message' => 'Task not found']); exit;
    }
    $comment_text = trim($_POST['comment_text'] ?? '');
    if (empty($comment_text)) {
        echo json_encode(['success' => false, 'message' => 'Comment text cannot be empty']); exit;
    }
    $comment_id = addTaskComment($conn, $task_id, $user_id, $comment_text);
    echo json_encode(['success' => (bool)$comment_id, 'comment_id' => $comment_id, 'message' => $comment_id ? 'Comment posted' : 'Failed to post comment']);
    exit;

} elseif ($action === 'upload_task_file') {
    if (!$task_id || !$t) {
        echo json_encode(['success' => false, 'message' => 'Task not found']); exit;
    }
    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        echo json_encode(['success' => false, 'message' => 'Please select a valid file to upload']); exit;
    }
    $allowed_task_exts = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp',
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'rtf',
        'zip', 'rar', '7z', 'psd', 'ai', 'eps', 'fig', 'sketch', 'xd', 'indd',
        'mp4', 'mov', 'avi', 'webm', 'mp3', 'wav'
    ];
    $up = gfx_handle_safe_upload($_FILES['file'], $allowed_task_exts, 50 * 1024 * 1024, __DIR__ . '/uploads/tasks/', 'task_' . $task_id);
    if (!$up['success']) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => $up['error']]); exit;
    }
    $db_path = 'uploads/tasks/' . $up['filename'];
    $orig_name = $up['orig_name'];
    $file_size = $up['size'];
    $is_deliverable = intval($_POST['is_client_deliverable'] ?? 0) ? 1 : 0;

    $stmt_f = $conn->prepare("INSERT INTO task_files (task_id, file_path, file_name, file_size, uploaded_by, is_client_deliverable) VALUES (?, ?, ?, ?, ?, ?)");
    if ($stmt_f) {
        $stmt_f->bind_param("issiii", $task_id, $db_path, $orig_name, $file_size, $user_id, $is_deliverable);
        $stmt_f->execute();
        $stmt_f->close();
    }
    echo json_encode(['success' => true, 'message' => 'File uploaded successfully', 'file_name' => $orig_name]);
    exit;

} elseif ($action === 'update_brief') {
    if (!$task_id || !$t) {
        echo json_encode(['success' => false, 'message' => 'Task not found']); exit;
    }
    if (!gfx_can_edit_task_brief($user_role)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Restricted: Only Super Admins, Admins, Managers, and Project Managers can edit task briefs.']); exit;
    }
    $brief_objective    = trim($_POST['brief_objective'] ?? '');
    $brief_deliverables = trim($_POST['brief_deliverables'] ?? '');
    $brief_references   = trim($_POST['brief_references'] ?? '');
    $brief_specs        = trim($_POST['brief_specs'] ?? '');
    $brief_copy         = trim($_POST['brief_copy'] ?? '');
    $prod_progress      = max(0, min(100, intval($_POST['production_progress'] ?? 0)));

    $stmt_b = $conn->prepare("UPDATE tasks SET brief_objective = ?, brief_deliverables = ?, brief_references = ?, brief_specs = ?, brief_copy = ?, production_progress = ?, updated_at = NOW() WHERE id = ?");
    if ($stmt_b) {
        $stmt_b->bind_param("sssssii", $brief_objective, $brief_deliverables, $brief_references, $brief_specs, $brief_copy, $prod_progress, $task_id);
        $stmt_b->execute();
        $stmt_b->close();
        echo json_encode(['success' => true, 'message' => 'Creative brief and specifications updated successfully']);
    } else {
        echo json_encode(['success' => false, 'message' => 'Database error updating brief']);
    }
    exit;

} elseif ($action === 'request_task_extension') {
    if (!$task_id || !$t) {
        echo json_encode(['success' => false, 'message' => 'Task not found']); exit;
    }
    $requested_date  = trim($_POST['requested_date'] ?? '');
    $reason_category = trim($_POST['reason_category'] ?? 'General');
    $reason          = trim($_POST['reason'] ?? '');

    if (empty($requested_date)) {
        echo json_encode(['success' => false, 'message' => 'Please provide a valid requested deadline date.']); exit;
    }

    $res = submitTaskExtensionRequest($conn, $task_id, $user_id, $requested_date, $reason_category, $reason);
    echo json_encode($res);
    exit;

} elseif ($action === 'review_task_extension') {
    if (!$is_admin) {
        echo json_encode(['success' => false, 'message' => 'Only administrators or managers can review extension requests']); exit;
    }
    $decision    = trim($_POST['decision'] ?? '');
    $admin_notes = trim($_POST['admin_notes'] ?? '');

    $res = reviewTaskExtensionRequest($conn, $task_id, $user_id, $decision, $admin_notes);
    if ($res['success'] && file_exists(__DIR__ . '/../core/notification_mailer.php')) {
        require_once __DIR__ . '/../core/notification_mailer.php';
        if (function_exists('notifyTaskExtensionDecision')) {
            @notifyTaskExtensionDecision($conn, $task_id, $decision, $admin_notes);
        }
    }
    echo json_encode($res);
    exit;

} elseif ($action === 'exempt_task_delay') {
    if (!$is_admin) {
        echo json_encode(['success' => false, 'message' => 'Only administrators or managers can exempt delay penalties']); exit;
    }
    $admin_notes = trim($_POST['admin_notes'] ?? 'Exempted by Admin');
    $success = exemptTaskDelayPenalty($conn, $task_id, $user_id, $admin_notes);
    echo json_encode(['success' => $success, 'message' => $success ? 'Delay penalty exempted successfully and payroll updated.' : 'Failed to exempt delay.']);
    exit;

} elseif ($action === 'submit_review') {
    if (!$task_id || !$t) {
        echo json_encode(['success' => false, 'message' => 'Task not found']); exit;
    }
    $review_type = trim($_POST['review_type'] ?? 'Internal'); // 'Internal' or 'Client'
    $decision    = trim($_POST['decision'] ?? ''); // 'Approve', 'Request Changes', 'Reject'
    $comment     = trim($_POST['comment'] ?? '');

    if (!in_array($review_type, ['Internal', 'Client'])) {
        echo json_encode(['success' => false, 'message' => 'Invalid review type']); exit;
    }

    if ($review_type === 'Internal' && !$is_admin) {
        echo json_encode(['success' => false, 'message' => 'Only administrators or managers can complete internal reviews']); exit;
    }

    if ($review_type === 'Client') {
        $is_client = in_array($role, ['client', 'client_sub']);
        if (!$is_client && !$is_admin) {
            echo json_encode(['success' => false, 'message' => 'You do not have permission to submit client reviews for this task']); exit;
        }
    }

    $current_rev = intval($t['current_revision'] ?? 1);

    // Record review in task_reviews table
    $stmt_rev = $conn->prepare("INSERT INTO task_reviews (task_id, reviewer_id, review_type, decision, comment, revision, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())");
    if ($stmt_rev) {
        $stmt_rev->bind_param("iisssi", $task_id, $user_id, $review_type, $decision, $comment, $current_rev);
        $stmt_rev->execute();
        $stmt_rev->close();
    }

    // Workflow stage progression based on review decision
    if ($review_type === 'Internal') {
        if ($decision === 'Approve') {
            $has_client = !empty($t['client_id']);
            $next_stage = $has_client ? 'Client Approval' : 'Publication/Delivery';
            advanceTaskStage($conn, $task_id, $next_stage, $user_id, $role, "Internal review approved: " . $comment);
            $st_u = $conn->prepare("UPDATE tasks SET internal_review_status = 'approved' WHERE id = ?");
            if ($st_u) { $st_u->bind_param("i", $task_id); $st_u->execute(); $st_u->close(); }
        } else {
            advanceTaskStage($conn, $task_id, 'Production', $user_id, $role, "Internal review requested changes: " . $comment);
            $st_u = $conn->prepare("UPDATE tasks SET internal_review_status = 'changes_requested', current_revision = current_revision + 1 WHERE id = ?");
            if ($st_u) { $st_u->bind_param("i", $task_id); $st_u->execute(); $st_u->close(); }
        }
    } elseif ($review_type === 'Client') {
        $fb_val = $comment !== '' ? $comment : null;
        if ($decision === 'Approve') {
            advanceTaskStage($conn, $task_id, 'Publication/Delivery', $user_id, $role, "Client review approved: " . $comment);
            $st_u = $conn->prepare("UPDATE tasks SET client_approval_status = 'approved', client_feedback = ? WHERE id = ?");
            if ($st_u) { $st_u->bind_param("si", $fb_val, $task_id); $st_u->execute(); $st_u->close(); }
        } else {
            advanceTaskStage($conn, $task_id, 'Production', $user_id, $role, "Client requested changes: " . $comment);
            $st_u = $conn->prepare("UPDATE tasks SET client_approval_status = 'changes_requested', client_feedback = ?, current_revision = current_revision + 1 WHERE id = ?");
            if ($st_u) { $st_u->bind_param("si", $fb_val, $task_id); $st_u->execute(); $st_u->close(); }
        }
    }

    echo json_encode(['success' => true, 'message' => 'Review recorded and workflow updated successfully']);
    exit;

} elseif ($action === 'delete_task') {
    if (!$task_id || !$t) {
        echo json_encode(['success' => false, 'message' => 'Task not found']); exit;
    }
    // DOUBLE-VALIDATION: Strictly require task-deletion role AND explicit confirmation flag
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
        @logActivity($conn, 'delete_task', "Deleted task #{$task_id}", 'task', $task_id);
    }
    echo json_encode(['success' => true, 'message' => 'Task deleted']);
    exit;

} else {
    echo json_encode(['success' => false, 'message' => 'Unknown action']);
    exit;
}
