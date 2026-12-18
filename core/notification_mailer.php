<?php
// core/notification_mailer.php — Centralized, targeted email notification service for Graphicafix
// Strictly dispatches notifications ONLY to relevant personals (never broadcasts to unrelated users)

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/push/PushService.php';

if (!function_exists('sendNotificationEmail')) {
    /**
     * Base email sender with clean Graphicafix brand styling (zero emojis, clean cards).
     */
    function sendNotificationEmail($to, $subject, $heading, $bodyHtml, $ctaText = '', $ctaUrl = '') {
        if (empty($to) || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $siteUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : 'https://graphicafix.com';
        $logoUrl = $siteUrl . '/assets/images/logo.png';

        $btnHtml = '';
        if (!empty($ctaText) && !empty($ctaUrl)) {
            $btnHtml = "
            <div style='margin: 30px 0 16px 0; text-align: center;'>
                <a href='" . htmlspecialchars($ctaUrl) . "' style='background: #024442; color: #ffffff; text-decoration: none; padding: 13px 28px; border-radius: 8px; font-weight: 700; font-size: 14px; display: inline-block; letter-spacing: 0.2px;'>
                    " . htmlspecialchars($ctaText) . " &rarr;
                </a>
            </div>";
        }

        $fullHtml = "<!DOCTYPE html>
<html>
<head>
    <meta charset='utf-8'>
    <meta name='viewport' content='width=device-width, initial-scale=1.0'>
    <title>" . htmlspecialchars($heading) . "</title>
</head>
<body style='margin:0; padding:0; background-color:#f4f6f8; font-family:-apple-system, BlinkMacSystemFont, \"Segoe UI\", Roboto, Helvetica, Arial, sans-serif;'>
    <div style='max-width:600px; margin:40px auto; background-color:#ffffff; border-radius:12px; overflow:hidden; box-shadow:0 6px 24px rgba(0,0,0,0.06); border:1px solid #e2e8f0;'>
        <!-- Header -->
        <div style='background:#024442; padding:32px 36px; text-align:center;'>
            <div style='margin-bottom:12px;'>
                <img src='{$logoUrl}' alt='Graphicafix' style='max-height:48px; border:0;'>
            </div>
            <h1 style='margin:0; color:#ffffff; font-size:20px; font-weight:700; letter-spacing:-0.2px;'>" . htmlspecialchars($heading) . "</h1>
        </div>
        
        <!-- Body Content -->
        <div style='padding:36px 36px 24px 36px; font-size:14.5px; color:#334155; line-height:1.7;'>
            {$bodyHtml}
            {$btnHtml}
        </div>
        
        <!-- Footer -->
        <div style='background-color:#f8fafc; padding:20px 36px; text-align:center; border-top:1px solid #e2e8f0;'>
            <p style='margin:0 0 4px 0; font-size:12px; color:#475569; font-weight:700;'>Graphicafix Management System</p>
            <p style='margin:0; font-size:11.5px; color:#94a3b8;'>This is an automated operational notification delivered strictly to the intended recipient on <a href='{$siteUrl}' style='color:#024442; text-decoration:none; font-weight:600;'>Graphicafix</a>.</p>
        </div>
    </div>
</body>
</html>";

        // Route through configured Hostinger System SMTP mailbox if active
        if (isset($GLOBALS['conn']) && $GLOBALS['conn'] instanceof mysqli) {
            require_once __DIR__ . '/mail/MailSyncService.php';
            $smtpResult = MailSyncService::sendSystemNotification(
                $GLOBALS['conn'],
                $to,
                $subject,
                $fullHtml,
                null,
                'Graphicafix Notifications'
            );
            if ($smtpResult !== null) {
                return $smtpResult;
            }
        }

        $headers  = "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
        $headers .= "From: Graphicafix Notifications <noreply@graphicafix.com>\r\n";
        $headers .= "Reply-To: info@graphicafix.com\r\n";
        $headers .= "X-Mailer: PHP/" . phpversion();

        return @mail($to, $subject, $fullHtml, $headers);
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. TASK NOTIFICATIONS (Sent strictly to Assignee or Creator)
// ─────────────────────────────────────────────────────────────────────────────

if (!function_exists('notifyTaskAssigned')) {
    function notifyTaskAssigned($conn, $task_id, $specific_user_ids = null) {
        $task_id = intval($task_id);
        if ($task_id <= 0 || !$conn) return false;

        require_once __DIR__ . '/task_assignees_helper.php';

        $stmt = $conn->prepare("
            SELECT t.title, t.priority, t.due_date, t.description, t.assigned_to,
                   c.name as creator_name, p.project_name
            FROM tasks t
            LEFT JOIN users c ON t.created_by = c.user_id
            LEFT JOIN projects p ON t.project_id = p.id
            WHERE t.id = ?
            LIMIT 1
        ");
        $stmt->bind_param("i", $task_id);
        $stmt->execute();
        $task = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$task) return false;

        $all_assignees = getTaskAssignees($conn, $task_id);
        if (empty($all_assignees)) return false;

        $is_group = count($all_assignees) > 1;
        $team_names = implode(', ', array_map(function($m) { return $m['name'] ?? ''; }, $all_assignees));

        $target_list = $all_assignees;
        if (is_array($specific_user_ids)) {
            $filter_set = array_map('intval', $specific_user_ids);
            $target_list = array_values(array_filter($all_assignees, function($m) use ($filter_set) {
                return in_array(intval($m['user_id']), $filter_set, true);
            }));
        }
        if (empty($target_list)) return false;

        $siteUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : 'https://graphicafix.com';
        $ctaUrl  = $siteUrl . '/admin/task_details.php?id=' . $task_id;

        $subject = ($is_group ? "Grouped Task Assigned: " : "Task Assigned: ") . $task['title'];
        $heading = $is_group ? "New Grouped Task Assigned to Your Team" : "New Task Assigned to You";

        $dueDate = !empty($task['due_date']) ? date('M d, Y', strtotime($task['due_date'])) : 'No due date';
        $projName = !empty($task['project_name']) ? htmlspecialchars($task['project_name']) : 'General Task';
        $creatorName = !empty($task['creator_name']) ? htmlspecialchars($task['creator_name']) : 'Management';

        // Dispatch Web Push notification to assigned team members
        try {
            $push_uids = array_map(function($m) { return intval($m['user_id'] ?? 0); }, $target_list);
            $push_body = $is_group
                ? "Assigned by {$creatorName} (Group · {$dueDate})"
                : "Assigned by {$creatorName} · {$task['priority']} priority · Due {$dueDate}";
            PushService::sendToUsers(
                $conn,
                $push_uids,
                'task_assignments',
                ($is_group ? 'Grouped Task: ' : 'New Task: ') . $task['title'],
                $push_body,
                'admin/task_details.php?id=' . $task_id,
                ['tag' => 'task-assign-' . $task_id, 'urgency' => 'high']
            );
        } catch (Throwable $e) {}

        $sent_any = false;
        foreach ($target_list as $member) {
            $m_uid   = intval($member['user_id']);
            $m_name  = $member['name'] ?? 'Team Member';
            $m_email = trim($member['email'] ?? '');

            // In-app notification for every assigned member
            try {
                $notif_title = ($is_group ? "Grouped Task: " : "Task Assigned: ") . $task['title'];
                $notif_msg   = $is_group
                    ? "Assigned by {$creatorName} with team: {$team_names}. Due: {$dueDate}"
                    : "Assigned by {$creatorName}. Priority: {$task['priority']} · Due: {$dueDate}";
                $notif_link  = "task_details.php?id={$task_id}";
                $ins_n = @$conn->prepare("INSERT INTO notifications (type, title, message, link, reference_id, user_id, created_at) VALUES ('task_assigned', ?, ?, ?, ?, ?, NOW())");
                if ($ins_n) {
                    $ins_n->bind_param("sssii", $notif_title, $notif_msg, $notif_link, $task_id, $m_uid);
                    $ins_n->execute();
                    $ins_n->close();
                }
            } catch (Throwable $e) {}

            if (empty($m_email)) continue;

            $team_row = $is_group ? "
            <tr>
                <td style='padding:8px 0; color:#64748b; font-weight:600; border-bottom:1px solid #f1f5f9;'>Team Members:</td>
                <td style='padding:8px 0; color:#024442; font-weight:700; border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($team_names) . " (" . count($all_assignees) . " members)</td>
            </tr>" : "";

            $body = "
            <p style='margin:0 0 16px 0;'>Hello <strong>" . htmlspecialchars($m_name) . "</strong>,</p>
            <p style='margin:0 0 20px 0;'>You have been assigned to a " . ($is_group ? "<strong>grouped team task</strong>" : "new task") . " by <strong>{$creatorName}</strong>:</p>

            <table style='width:100%; border-collapse:collapse; margin-bottom:20px; font-size:14px;'>
                <tr>
                    <td style='padding:8px 0; color:#64748b; font-weight:600; width:130px; border-bottom:1px solid #f1f5f9;'>Task Title:</td>
                    <td style='padding:8px 0; color:#0f172a; font-weight:700; border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($task['title']) . "</td>
                </tr>
                {$team_row}
                <tr>
                    <td style='padding:8px 0; color:#64748b; font-weight:600; border-bottom:1px solid #f1f5f9;'>Project:</td>
                    <td style='padding:8px 0; color:#0f172a; font-weight:600; border-bottom:1px solid #f1f5f9;'>{$projName}</td>
                </tr>
                <tr>
                    <td style='padding:8px 0; color:#64748b; font-weight:600; border-bottom:1px solid #f1f5f9;'>Priority:</td>
                    <td style='padding:8px 0; color:#0f172a; font-weight:600; border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($task['priority']) . "</td>
                </tr>
                <tr>
                    <td style='padding:8px 0; color:#64748b; font-weight:600;'>Due Date:</td>
                    <td style='padding:8px 0; color:#024442; font-weight:700;'>{$dueDate}</td>
                </tr>
            </table>";

            if (!empty($task['description'])) {
                $body .= "
                <div style='background:#f8fafc; border-left:3px solid #024442; padding:12px 16px; margin-bottom:20px; color:#475569;'>
                    " . nl2br(htmlspecialchars($task['description'])) . "
                </div>";
            }

            if (sendNotificationEmail($m_email, $subject, $heading, $body, "Open Task Details", $ctaUrl)) {
                $sent_any = true;
            }
        }
        return $sent_any;
    }
}

if (!function_exists('notifyBulkTasksAssigned')) {
    /**
     * Dispatches in-app notifications for each bulk-imported task and sends at most
     * ONE consolidated digest email per assignee to avoid inbox spam and SMTP timeouts.
     */
    function notifyBulkTasksAssigned($conn, $task_ids, $creator_user_id = 0, $send_emails = true) {
        if (!$conn || empty($task_ids) || !is_array($task_ids)) return false;

        require_once __DIR__ . '/task_assignees_helper.php';

        $clean_ids = [];
        foreach ($task_ids as $tid) {
            $id = intval($tid);
            if ($id > 0 && !in_array($id, $clean_ids, true)) {
                $clean_ids[] = $id;
            }
        }
        if (empty($clean_ids)) return false;

        $creator_user_id = intval($creator_user_id);
        $in_clause = implode(',', $clean_ids);

        $tasks_map = [];
        $res = @$conn->query("
            SELECT t.id, t.title, t.priority, t.due_date, t.description,
                   c.name AS creator_name, p.project_name
            FROM tasks t
            LEFT JOIN users c ON t.created_by = c.user_id
            LEFT JOIN projects p ON t.project_id = p.id
            WHERE t.id IN ($in_clause)
            ORDER BY t.id ASC
        ");
        if (!$res) return false;
        while ($row = $res->fetch_assoc()) {
            $tasks_map[intval($row['id'])] = $row;
        }
        if (empty($tasks_map)) return false;

        $assignees_map = getAssigneesMapForTasks($conn, array_keys($tasks_map));
        $siteUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : 'https://graphicafix.com';

        $ins_n = @$conn->prepare("INSERT INTO notifications (type, title, message, link, reference_id, user_id, created_at) VALUES ('task_assigned', ?, ?, ?, ?, ?, NOW())");
        $by_user = [];

        foreach ($clean_ids as $tid) {
            if (!isset($tasks_map[$tid])) continue;
            $task = $tasks_map[$tid];
            $members = $assignees_map[$tid] ?? [];
            if (empty($members)) continue;

            $is_group    = count($members) > 1;
            $team_names  = implode(', ', array_map(function($m) { return $m['name'] ?? ''; }, $members));
            $dueDate     = !empty($task['due_date']) ? date('M d, Y', strtotime($task['due_date'])) : 'No due date';
            $creatorName = !empty($task['creator_name']) ? $task['creator_name'] : 'Management';

            foreach ($members as $member) {
                $m_uid = intval($member['user_id']);
                if ($m_uid <= 0 || ($creator_user_id > 0 && $m_uid === $creator_user_id)) continue;

                if ($ins_n) {
                    try {
                        $notif_title = ($is_group ? "Grouped Task: " : "Task Assigned: ") . $task['title'];
                        $notif_msg   = $is_group
                            ? "Assigned by {$creatorName} with team: {$team_names}. Due: {$dueDate}"
                            : "Assigned by {$creatorName}. Priority: {$task['priority']} · Due: {$dueDate}";
                        $notif_link  = "task_details.php?id={$tid}";
                        $ins_n->bind_param("sssii", $notif_title, $notif_msg, $notif_link, $tid, $m_uid);
                        $ins_n->execute();
                    } catch (Throwable $e) {}
                }

                if (!isset($by_user[$m_uid])) {
                    $by_user[$m_uid] = [
                        'name'    => $member['name'] ?? 'Team Member',
                        'email'   => trim($member['email'] ?? ''),
                        'creator' => $creatorName,
                        'tasks'   => []
                    ];
                }
                $by_user[$m_uid]['tasks'][] = [
                    'id'           => $tid,
                    'title'        => $task['title'],
                    'priority'     => $task['priority'] ?: 'Medium',
                    'due_date'     => $dueDate,
                    'project_name' => $task['project_name'] ?: 'General',
                    'is_group'     => $is_group,
                    'team_count'   => count($members)
                ];
            }
        }
        if ($ins_n) $ins_n->close();

        // Dispatch one consolidated push notification per assignee (even if emails are disabled)
        if (!empty($by_user)) {
            foreach ($by_user as $uid => $info) {
                try {
                    $cnt = count($info['tasks']);
                    $first = $info['tasks'][0];
                    $pTitle = $cnt === 1
                        ? ($first['is_group'] ? 'Grouped Task: ' : 'New Task: ') . $first['title']
                        : "{$cnt} New Tasks Assigned";
                    $pBody = $cnt === 1
                        ? "Assigned by {$info['creator']} · Due {$first['due_date']}"
                        : "Assigned by {$info['creator']}, including: {$first['title']}";
                    $pUrl = $cnt === 1 ? ('admin/task_details.php?id=' . $first['id']) : 'admin/tasks.php';
                    PushService::sendToUsers($conn, [(int)$uid], 'task_assignments', $pTitle, $pBody, $pUrl, [
                        'tag'     => 'bulk-tasks-' . date('YmdHis'),
                        'urgency' => 'high',
                    ]);
                } catch (Throwable $e) {}
            }
        }

        if (!$send_emails || empty($by_user)) {
            return ['notified_users' => count($by_user), 'emails_sent' => 0, 'emails_failed' => 0];
        }

        $emails_sent = 0;
        $emails_failed = 0;
        foreach ($by_user as $uid => $info) {
            $m_email = $info['email'];
            if (empty($m_email) || !filter_var($m_email, FILTER_VALIDATE_EMAIL)) continue;

            $count = count($info['tasks']);
            $m_name = htmlspecialchars($info['name']);
            $creatorName = htmlspecialchars($info['creator']);

            if ($count === 1) {
                $single = $info['tasks'][0];
                $subject = ($single['is_group'] ? "Grouped Task Assigned: " : "Task Assigned: ") . $single['title'];
                $heading = $single['is_group'] ? "New Grouped Task Assigned to Your Team" : "New Task Assigned to You";
                $ctaUrl  = $siteUrl . '/admin/task_details.php?id=' . $single['id'];
                $ctaText = "Open Task Details";
            } else {
                $subject = "{$count} New Tasks Assigned to You";
                $heading = "{$count} New Tasks Assigned to You";
                $ctaUrl  = $siteUrl . '/admin/tasks.php';
                $ctaText = "Open Task Workspace";
            }

            $rows_html = '';
            foreach ($info['tasks'] as $item) {
                $tUrl = $siteUrl . '/admin/task_details.php?id=' . $item['id'];
                $grpBadge = $item['is_group'] ? " <span style='display:inline-block;background:#e6f4f2;color:#024442;font-size:10px;font-weight:700;padding:1px 6px;border-radius:10px;'>Group ({$item['team_count']})</span>" : '';
                $pColor = strtolower($item['priority']) === 'high' ? '#b91c1c' : (strtolower($item['priority']) === 'low' ? '#475569' : '#b45309');
                $rows_html .= "
                <tr>
                    <td style='padding:9px 8px;border-bottom:1px solid #f1f5f9;'>
                        <a href='" . htmlspecialchars($tUrl) . "' style='color:#024442;font-weight:700;text-decoration:none;'>" . htmlspecialchars($item['title']) . "</a>{$grpBadge}
                        <div style='font-size:11.5px;color:#64748b;margin-top:2px;'>" . htmlspecialchars($item['project_name']) . "</div>
                    </td>
                    <td style='padding:9px 8px;border-bottom:1px solid #f1f5f9;color:{$pColor};font-weight:600;white-space:nowrap;'>" . htmlspecialchars($item['priority']) . "</td>
                    <td style='padding:9px 8px;border-bottom:1px solid #f1f5f9;color:#0f172a;font-weight:600;white-space:nowrap;'>" . htmlspecialchars($item['due_date']) . "</td>
                </tr>";
            }

            $body = "
            <p style='margin:0 0 14px 0;'>Hello <strong>{$m_name}</strong>,</p>
            <p style='margin:0 0 18px 0;'><strong>{$creatorName}</strong> assigned <strong>{$count} " . ($count === 1 ? 'new task' : 'new tasks') . "</strong> to you:</p>
            <table style='width:100%;border-collapse:collapse;margin-bottom:20px;font-size:13.5px;'>
                <thead>
                    <tr style='background:#f8fafc;'>
                        <th style='text-align:left;padding:8px;color:#475569;border-bottom:2px solid #e2e8f0;'>Task / Project</th>
                        <th style='text-align:left;padding:8px;color:#475569;border-bottom:2px solid #e2e8f0;'>Priority</th>
                        <th style='text-align:left;padding:8px;color:#475569;border-bottom:2px solid #e2e8f0;'>Due Date</th>
                    </tr>
                </thead>
                <tbody>{$rows_html}</tbody>
            </table>";

            if (sendNotificationEmail($m_email, $subject, $heading, $body, $ctaText, $ctaUrl)) {
                $emails_sent++;
            } else {
                $emails_failed++;
            }
        }
        return ['notified_users' => count($by_user), 'emails_sent' => $emails_sent, 'emails_failed' => $emails_failed];
    }
}

if (!function_exists('notifyTaskStatusChanged')) {
    function notifyTaskStatusChanged($conn, $task_id, $new_status, $changed_by_user_id) {
        $task_id = intval($task_id);
        $changed_by_user_id = intval($changed_by_user_id);
        if ($task_id <= 0 || !$conn) return false;

        require_once __DIR__ . '/task_assignees_helper.php';

        $stmt = $conn->prepare("
            SELECT t.title, t.created_by, t.assigned_to, t.project_id,
                   c.name as creator_name, c.email as creator_email, c.status as creator_status,
                   u.name as updater_name, p.project_name
            FROM tasks t
            LEFT JOIN users c ON t.created_by = c.user_id
            LEFT JOIN users u ON u.user_id = ?
            LEFT JOIN projects p ON t.project_id = p.id
            WHERE t.id = ?
        ");
        $stmt->bind_param("ii", $changed_by_user_id, $task_id);
        $stmt->execute();
        $task = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$task) return false;

        // Collect recipients: task creator + all assigned group members (excluding updater)
        $recipients = [];
        $push_uids  = [];
        if (intval($task['created_by']) > 0 && intval($task['created_by']) !== $changed_by_user_id) {
            $push_uids[] = intval($task['created_by']);
            if (!empty($task['creator_email'])) {
                $recipients[strtolower($task['creator_email'])] = [
                    'name'  => $task['creator_name'] ?: 'Manager',
                    'email' => $task['creator_email']
                ];
            }
        }
        $members = getTaskAssignees($conn, $task_id);
        foreach ($members as $m) {
            $muid = intval($m['user_id']);
            if ($muid > 0 && $muid !== $changed_by_user_id) {
                $push_uids[] = $muid;
                if (!empty($m['email'])) {
                    $recipients[strtolower($m['email'])] = [
                        'name'  => $m['name'] ?: 'Team Member',
                        'email' => $m['email']
                    ];
                }
            }
        }

        if (!empty($push_uids)) {
            try {
                $updPlain = !empty($task['updater_name']) ? $task['updater_name'] : 'A team member';
                PushService::sendToUsers(
                    $conn,
                    $push_uids,
                    'task_updates',
                    'Task Updated: ' . $task['title'],
                    "{$updPlain} changed status to {$new_status}",
                    'admin/task_details.php?id=' . $task_id,
                    ['exclude_user_id' => $changed_by_user_id, 'tag' => 'task-status-' . $task_id]
                );
            } catch (Throwable $e) {}
        }

        if (empty($recipients)) return false;

        $siteUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : 'https://graphicafix.com';
        $ctaUrl  = $siteUrl . '/admin/task_details.php?id=' . $task_id;

        $updaterName = !empty($task['updater_name']) ? htmlspecialchars($task['updater_name']) : 'A team member';
        $subject = "Task Updated: " . $task['title'] . " is now " . $new_status;
        $heading = "Task Status Updated";

        $sent = false;
        foreach ($recipients as $rec) {
            $body = "
            <p style='margin:0 0 16px 0;'>Hello <strong>" . htmlspecialchars($rec['name']) . "</strong>,</p>
            <p style='margin:0 0 20px 0;'><strong>{$updaterName}</strong> updated the status of a task:</p>

            <table style='width:100%; border-collapse:collapse; margin-bottom:20px; font-size:14px;'>
                <tr>
                    <td style='padding:8px 0; color:#64748b; font-weight:600; width:130px; border-bottom:1px solid #f1f5f9;'>Task Title:</td>
                    <td style='padding:8px 0; color:#0f172a; font-weight:700; border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($task['title']) . "</td>
                </tr>
                <tr>
                    <td style='padding:8px 0; color:#64748b; font-weight:600; border-bottom:1px solid #f1f5f9;'>New Status:</td>
                    <td style='padding:8px 0; color:#024442; font-weight:700; border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($new_status) . "</td>
                </tr>
                <tr>
                    <td style='padding:8px 0; color:#64748b; font-weight:600;'>Updated By:</td>
                    <td style='padding:8px 0; color:#0f172a; font-weight:600;'>{$updaterName}</td>
                </tr>
            </table>";

            if (sendNotificationEmail($rec['email'], $subject, $heading, $body, "Review Task", $ctaUrl)) {
                $sent = true;
            }
        }
        return $sent;
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// 2. PROJECT TEAM ASSIGNMENT (Sent ONLY to assigned team members)
// ─────────────────────────────────────────────────────────────────────────────

if (!function_exists('notifyProjectTeamAssigned')) {
    function notifyProjectTeamAssigned($conn, $project_id, array $team_user_ids) {
        $project_id = intval($project_id);
        if ($project_id <= 0 || empty($team_user_ids) || !$conn) return false;

        $stmt = $conn->prepare("
            SELECT p.project_name, p.start_date, p.end_date, p.description, c.client_name
            FROM projects p
            LEFT JOIN clients c ON p.client_id = c.id
            WHERE p.id = ?
        ");
        $stmt->bind_param("i", $project_id);
        $stmt->execute();
        $project = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$project) return false;

        $siteUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : 'https://graphicafix.com';
        $ctaUrl  = $siteUrl . '/admin/project_details.php?id=' . $project_id;

        $subject = "Assigned to Project: " . $project['project_name'];
        $heading = "New Project Assignment";
        $clientName = !empty($project['client_name']) ? htmlspecialchars($project['client_name']) : 'Client';
        $startDate = !empty($project['start_date']) ? date('M d, Y', strtotime($project['start_date'])) : 'Immediate';
        $endDate   = !empty($project['end_date']) ? date('M d, Y', strtotime($project['end_date'])) : 'TBD';

        try {
            PushService::sendToUsers(
                $conn,
                $team_user_ids,
                'task_assignments',
                'Project Assignment: ' . $project['project_name'],
                "Added to delivery team ({$startDate} – {$endDate})",
                'admin/project_details.php?id=' . $project_id,
                ['tag' => 'project-assign-' . $project_id]
            );
        } catch (Throwable $e) {}

        foreach ($team_user_ids as $uid) {
            $uid = intval($uid);
            if ($uid <= 0) continue;

            $u_stmt = $conn->prepare("SELECT name, email FROM users WHERE user_id = ? AND (status = 'active' OR status IS NULL)");
            $u_stmt->bind_param("i", $uid);
            $u_stmt->execute();
            $user = $u_stmt->get_result()->fetch_assoc();
            $u_stmt->close();

            if (!$user || empty($user['email'])) continue;

            $body = "
            <p style='margin:0 0 16px 0;'>Hello <strong>" . htmlspecialchars($user['name']) . "</strong>,</p>
            <p style='margin:0 0 20px 0;'>You have been assigned to the delivery team for project <strong>" . htmlspecialchars($project['project_name']) . "</strong>:</p>
            
            <table style='width:100%; border-collapse:collapse; margin-bottom:20px; font-size:14px;'>
                <tr>
                    <td style='padding:8px 0; color:#64748b; font-weight:600; width:130px; border-bottom:1px solid #f1f5f9;'>Project:</td>
                    <td style='padding:8px 0; color:#0f172a; font-weight:700; border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($project['project_name']) . "</td>
                </tr>
                <tr>
                    <td style='padding:8px 0; color:#64748b; font-weight:600; border-bottom:1px solid #f1f5f9;'>Client:</td>
                    <td style='padding:8px 0; color:#0f172a; font-weight:600; border-bottom:1px solid #f1f5f9;'>{$clientName}</td>
                </tr>
                <tr>
                    <td style='padding:8px 0; color:#64748b; font-weight:600; border-bottom:1px solid #f1f5f9;'>Timeline:</td>
                    <td style='padding:8px 0; color:#024442; font-weight:600; border-bottom:1px solid #f1f5f9;'>{$startDate} &mdash; {$endDate}</td>
                </tr>
            </table>";

            sendNotificationEmail($user['email'], $subject, $heading, $body, "Open Project Workspace", $ctaUrl);
        }

        return true;
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// 3. DELIVERABLE SIGN-OFF (Sent to Project Team and PM)
// ─────────────────────────────────────────────────────────────────────────────

if (!function_exists('notifyDeliverableApproved')) {
    function notifyDeliverableApproved($conn, $project_id, $deliverable_id, $client_user_id) {
        $project_id = intval($project_id);
        $deliverable_id = intval($deliverable_id);
        if ($project_id <= 0 || $deliverable_id <= 0 || !$conn) return false;

        $stmt = $conn->prepare("
            SELECT d.title, d.version, p.project_name, u.name as client_name
            FROM project_deliverables d
            JOIN projects p ON d.project_id = p.id
            LEFT JOIN users u ON u.user_id = ?
            WHERE d.id = ? AND d.project_id = ?
        ");
        $stmt->bind_param("iii", $client_user_id, $deliverable_id, $project_id);
        $stmt->execute();
        $del = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$del) return false;

        $siteUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : 'https://graphicafix.com';
        $ctaUrl  = $siteUrl . '/admin/project_details.php?id=' . $project_id . '&tab=deliverables';

        $subject = "Deliverable Approved: " . $del['title'] . " [" . $del['project_name'] . "]";
        $heading = "Client Sign-Off Approved";
        $clientName = !empty($del['client_name']) ? htmlspecialchars($del['client_name']) : 'The Client';

        $body = "
        <p style='margin:0 0 16px 0;'>Great news!</p>
        <p style='margin:0 0 20px 0;'><strong>{$clientName}</strong> has formally approved and signed off on deliverable <strong>" . htmlspecialchars($del['title']) . " (v" . htmlspecialchars($del['version']) . ")</strong> for project <strong>" . htmlspecialchars($del['project_name']) . "</strong>.</p>
        
        <div style='background:#f0fdf4; border:1px solid #bbf7d0; border-radius:8px; padding:16px; margin-bottom:20px;'>
            <strong style='color:#166534; font-size:14.5px;'>Status: Officially Approved</strong>
            <div style='color:#15803d; font-size:13px; margin-top:4px;'>Timestamp: " . date('M d, Y g:i A') . "</div>
        </div>";

        // Query team members assigned to this project
        $t_res = $conn->query("
            SELECT DISTINCT u.user_id, u.email 
            FROM project_team pt 
            JOIN users u ON pt.user_id = u.user_id 
            WHERE pt.project_id = {$project_id} 
              AND (u.status = 'active' OR u.status IS NULL)
        ");
        $del_push_ids = [];
        if ($t_res) {
            while ($tm = $t_res->fetch_assoc()) {
                $del_push_ids[] = intval($tm['user_id']);
                if (!empty($tm['email'])) {
                    sendNotificationEmail($tm['email'], $subject, $heading, $body, "View in Project Workspace", $ctaUrl);
                }
            }
        }
        if (!empty($del_push_ids)) {
            try {
                PushService::sendToUsers(
                    $conn,
                    $del_push_ids,
                    'admin_alerts',
                    'Deliverable Approved: ' . $del['title'],
                    "{$clientName} signed off on {$del['project_name']} (v{$del['version']})",
                    'admin/project_details.php?id=' . $project_id . '&tab=deliverables',
                    ['tag' => 'deliverable-' . $deliverable_id]
                );
            } catch (Throwable $e) {}
        }

        return true;
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// 4. CRITICAL DPR BLOCKER (Sent ONLY to Super Admin and Project Manager)
// ─────────────────────────────────────────────────────────────────────────────

if (!function_exists('notifyCriticalDPRBlocker')) {
    function notifyCriticalDPRBlocker($conn, $dpr_id, $employee_id, $project_id, $challenges, $waiting_on) {
        $dpr_id = intval($dpr_id);
        $employee_id = intval($employee_id);
        if ($dpr_id <= 0 || $employee_id <= 0 || !$conn) return false;

        $stmt = $conn->prepare("
            SELECT u.name as employee_name, u.role as employee_role, p.project_name
            FROM users u
            LEFT JOIN projects p ON p.id = ?
            WHERE u.user_id = ?
        ");
        $stmt->bind_param("ii", $project_id, $employee_id);
        $stmt->execute();
        $info = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$info) return false;

        $siteUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : 'https://graphicafix.com';
        $ctaUrl  = $siteUrl . '/admin/dpr.php';

        $employeeName = htmlspecialchars($info['employee_name']);
        $projName = !empty($info['project_name']) ? htmlspecialchars($info['project_name']) : 'General / Unassigned';
        $subject = "CRITICAL BLOCKER: " . $employeeName . " on " . $projName;
        $heading = "Critical Blocker Reported in DPR";

        $body = "
        <p style='margin:0 0 16px 0; color:#b91c1c; font-weight:700;'>Attention Management,</p>
        <p style='margin:0 0 20px 0;'><strong>{$employeeName}</strong> flagged a <strong>Critical Blocker</strong> in today's Daily Progress Report that requires executive or PM intervention:</p>
        
        <table style='width:100%; border-collapse:collapse; margin-bottom:20px; font-size:14px;'>
            <tr>
                <td style='padding:8px 0; color:#64748b; font-weight:600; width:130px; border-bottom:1px solid #f1f5f9;'>Employee:</td>
                <td style='padding:8px 0; color:#0f172a; font-weight:700; border-bottom:1px solid #f1f5f9;'>{$employeeName} (" . htmlspecialchars($info['employee_role']) . ")</td>
            </tr>
            <tr>
                <td style='padding:8px 0; color:#64748b; font-weight:600; border-bottom:1px solid #f1f5f9;'>Project:</td>
                <td style='padding:8px 0; color:#0f172a; font-weight:600; border-bottom:1px solid #f1f5f9;'>{$projName}</td>
            </tr>
            <tr>
                <td style='padding:8px 0; color:#64748b; font-weight:600; border-bottom:1px solid #f1f5f9;'>Waiting On:</td>
                <td style='padding:8px 0; color:#dc2626; font-weight:700; border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($waiting_on ?: 'Not specified') . "</td>
            </tr>
        </table>
        
        <div style='background:#fef2f2; border-left:4px solid #ef4444; padding:14px 18px; margin-bottom:20px; color:#991b1b; font-size:14px;'>
            <strong>Challenges & Blocker Details:</strong><br>
            " . nl2br(htmlspecialchars($challenges)) . "
        </div>";

        // Query only super_admin, admin, and pm
        $m_res = $conn->query("SELECT user_id, email FROM users WHERE role IN ('super_admin', 'superadmin', 'admin', 'pm') AND (status = 'active' OR status IS NULL)");
        $mgr_push_ids = [];
        if ($m_res) {
            while ($mgr = $m_res->fetch_assoc()) {
                $mgr_push_ids[] = intval($mgr['user_id']);
                if (!empty($mgr['email'])) {
                    sendNotificationEmail($mgr['email'], $subject, $heading, $body, "Review Report in DPR Desk", $ctaUrl);
                }
            }
        }
        if (!empty($mgr_push_ids)) {
            try {
                PushService::sendToUsers(
                    $conn,
                    $mgr_push_ids,
                    'dpr_reminders',
                    'CRITICAL DPR Blocker: ' . $info['employee_name'],
                    ($info['project_name'] ? ($info['project_name'] . ' — ') : '') . ($challenges ?: 'Critical blocker flagged'),
                    'admin/dpr.php',
                    ['exclude_user_id' => $employee_id, 'tag' => 'dpr-blocker-' . $dpr_id, 'urgency' => 'high']
                );
            } catch (Throwable $e) {}
        }

        return true;
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// 5. CLIENT USER WELCOME / ONBOARDING (Sent ONLY to the new client user)
// ─────────────────────────────────────────────────────────────────────────────

if (!function_exists('notifyClientUserWelcome')) {
    function notifyClientUserWelcome($email, $name, $username, $password, $client_company = '') {
        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) return false;

        $siteUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : 'https://graphicafix.com';
        $loginUrl = $siteUrl . '/admin/login.php';

        $subject = "Your Graphicafix Client Portal Account";
        $heading = "Welcome to Graphicafix Client Portal";
        $companyLine = !empty($client_company) ? " for <strong>" . htmlspecialchars($client_company) . "</strong>" : "";

        $body = "
        <p style='margin:0 0 16px 0;'>Hello <strong>" . htmlspecialchars($name) . "</strong>,</p>
        <p style='margin:0 0 20px 0;'>An authorized account{$companyLine} has been created for you on the Graphicafix Client Portal. You can track deliverables, review milestones, and submit asset requests directly.</p>
        
        <div style='background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:18px 24px; margin-bottom:24px;'>
            <div style='font-size:13px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:12px; letter-spacing:0.5px;'>Your Login Credentials</div>
            <table style='width:100%; border-collapse:collapse; font-size:14px;'>
                <tr>
                    <td style='padding:6px 0; color:#64748b; width:120px;'>Username:</td>
                    <td style='padding:6px 0; color:#0f172a; font-weight:700;'>" . htmlspecialchars($username) . "</td>
                </tr>
                <tr>
                    <td style='padding:6px 0; color:#64748b;'>Password:</td>
                    <td style='padding:6px 0; color:#0f172a; font-weight:700; font-family:monospace;'>" . htmlspecialchars($password) . "</td>
                </tr>
            </table>
        </div>
        <p style='margin:0; font-size:13px; color:#64748b;'>Please log in and update your password under your profile settings.</p>";

        return sendNotificationEmail($email, $subject, $heading, $body, "Log in to Client Portal", $loginUrl);
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// 6. ATTENDANCE / LEAVE OVERRIDE APPROVAL (Sent ONLY to the employee)
// ─────────────────────────────────────────────────────────────────────────────

if (!function_exists('notifyAttendanceApproved')) {
    function notifyAttendanceApproved($conn, $user_id, $attendance_date, $type, $reason, $approved_by_id) {
        $user_id = intval($user_id);
        if ($user_id <= 0 || !$conn) return false;

        $stmt = $conn->prepare("
            SELECT u.name, u.email, a.name as approver_name
            FROM users u
            LEFT JOIN users a ON a.user_id = ?
            WHERE u.user_id = ? AND (u.status = 'active' OR u.status IS NULL)
        ");
        $stmt->bind_param("ii", $approved_by_id, $user_id);
        $stmt->execute();
        $info = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$info) return false;

        $siteUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : 'https://graphicafix.com';
        $ctaUrl  = $siteUrl . '/admin/attendance.php';

        $statusLabel = match($type) {
            'leave'   => 'Approved Casual / Official Leave',
            'present' => 'Attendance Override (Marked Present)',
            'remote'  => 'Remote Work Authorization',
            default   => ucfirst($type)
        };

        try {
            PushService::sendToUsers(
                $conn,
                [$user_id],
                'attendance_hr',
                'Attendance Approved: ' . date('M d, Y', strtotime($attendance_date)),
                $statusLabel . (!empty($reason) ? (' — ' . $reason) : ''),
                'admin/attendance.php',
                ['tag' => 'attendance-' . $attendance_date]
            );
        } catch (Throwable $e) {}

        if (empty($info['email'])) return true;

        $subject = "Attendance Update: " . $statusLabel . " (" . date('M d, Y', strtotime($attendance_date)) . ")";
        $heading = "Attendance Status Approved";
        $approverName = !empty($info['approver_name']) ? htmlspecialchars($info['approver_name']) : 'HR / Management';

        $body = "
        <p style='margin:0 0 16px 0;'>Hello <strong>" . htmlspecialchars($info['name']) . "</strong>,</p>
        <p style='margin:0 0 20px 0;'>Your attendance status record for <strong>" . date('l, M d, Y', strtotime($attendance_date)) . "</strong> has been verified and recorded:</p>
        
        <table style='width:100%; border-collapse:collapse; margin-bottom:20px; font-size:14px;'>
            <tr>
                <td style='padding:8px 0; color:#64748b; font-weight:600; width:130px; border-bottom:1px solid #f1f5f9;'>Date:</td>
                <td style='padding:8px 0; color:#0f172a; font-weight:700; border-bottom:1px solid #f1f5f9;'>" . date('M d, Y', strtotime($attendance_date)) . "</td>
            </tr>
            <tr>
                <td style='padding:8px 0; color:#64748b; font-weight:600; border-bottom:1px solid #f1f5f9;'>Status:</td>
                <td style='padding:8px 0; color:#024442; font-weight:700; border-bottom:1px solid #f1f5f9;'>{$statusLabel}</td>
            </tr>
            <tr>
                <td style='padding:8px 0; color:#64748b; font-weight:600; border-bottom:1px solid #f1f5f9;'>Approved By:</td>
                <td style='padding:8px 0; color:#0f172a; font-weight:600; border-bottom:1px solid #f1f5f9;'>{$approverName}</td>
            </tr>
        </table>";

        if (!empty($reason)) {
            $body .= "
            <div style='background:#f8fafc; border-left:3px solid #024442; padding:12px 16px; margin-bottom:20px; color:#475569;'>
                <strong>Remarks / Reason:</strong><br>
                " . nl2br(htmlspecialchars($reason)) . "
            </div>";
        }

        return sendNotificationEmail($info['email'], $subject, $heading, $body, "View Attendance Record", $ctaUrl);
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// 7. INBOUND PROJECT REQUEST (Lead confirmation + Management Alert)
// ─────────────────────────────────────────────────────────────────────────────

if (!function_exists('notifyInboundProjectLead')) {
    function notifyInboundProjectLead($conn, $name, $email, $phone, $project_type, $budget, $description) {
        $siteUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : 'https://graphicafix.com';

        // A. Confirmation email to the lead
        if (!empty($email) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $subjectClient = "We Received Your Project Inquiry - Graphicafix";
            $headingClient = "Thank You for Contacting Graphicafix";
            $bodyClient = "
            <p style='margin:0 0 16px 0;'>Hello <strong>" . htmlspecialchars($name) . "</strong>,</p>
            <p style='margin:0 0 20px 0;'>Thank you for reaching out to Graphicafix! We have received your inquiry for <strong>" . htmlspecialchars($project_type) . "</strong> and our project team is reviewing your requirements.</p>
            <p style='margin:0 0 20px 0;'>One of our project leads will get in touch with you within 24 business hours to discuss your scope and next steps.</p>";

            sendNotificationEmail($email, $subjectClient, $headingClient, $bodyClient);
        }

        // B. Alert email to internal sales / management
        if ($conn) {
            $subjectInternal = "New Inbound Project Request: " . $name . " [" . $project_type . "]";
            $headingInternal = "New Inbound Project Request";
            $ctaUrl = $siteUrl . '/admin/project_requests.php';

            $bodyInternal = "
            <p style='margin:0 0 16px 0;'>A new project inquiry was submitted via the website:</p>
            <table style='width:100%; border-collapse:collapse; margin-bottom:20px; font-size:14px;'>
                <tr>
                    <td style='padding:8px 0; color:#64748b; font-weight:600; width:130px; border-bottom:1px solid #f1f5f9;'>Name:</td>
                    <td style='padding:8px 0; color:#0f172a; font-weight:700; border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($name) . "</td>
                </tr>
                <tr>
                    <td style='padding:8px 0; color:#64748b; font-weight:600; border-bottom:1px solid #f1f5f9;'>Email:</td>
                    <td style='padding:8px 0; color:#0f172a; font-weight:600; border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($email) . "</td>
                </tr>
                <tr>
                    <td style='padding:8px 0; color:#64748b; font-weight:600; border-bottom:1px solid #f1f5f9;'>Phone:</td>
                    <td style='padding:8px 0; color:#0f172a; font-weight:600; border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($phone) . "</td>
                </tr>
                <tr>
                    <td style='padding:8px 0; color:#64748b; font-weight:600; border-bottom:1px solid #f1f5f9;'>Project Type:</td>
                    <td style='padding:8px 0; color:#024442; font-weight:700; border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($project_type) . "</td>
                </tr>
                <tr>
                    <td style='padding:8px 0; color:#64748b; font-weight:600;'>Budget:</td>
                    <td style='padding:8px 0; color:#0f172a; font-weight:600;'>" . htmlspecialchars($budget ?: 'Not specified') . "</td>
                </tr>
            </table>
            <div style='background:#f8fafc; border-left:3px solid #024442; padding:12px 16px; margin-bottom:20px;'>
                " . nl2br(htmlspecialchars($description)) . "
            </div>";

            $res_adm = $conn->query("SELECT user_id, email FROM users WHERE role IN ('super_admin', 'superadmin', 'admin', 'sales') AND (status = 'active' OR status IS NULL)");
            $lead_push_ids = [];
            if ($res_adm) {
                while ($adm = $res_adm->fetch_assoc()) {
                    $lead_push_ids[] = intval($adm['user_id']);
                    if (!empty($adm['email'])) {
                        sendNotificationEmail($adm['email'], $subjectInternal, $headingInternal, $bodyInternal, "View in Inbound Requests", $ctaUrl);
                    }
                }
            }
            if (!empty($lead_push_ids)) {
                try {
                    PushService::sendToUsers(
                        $conn,
                        $lead_push_ids,
                        'admin_alerts',
                        'New Project Lead: ' . $name,
                        "{$project_type}" . (!empty($budget) ? " · Budget: {$budget}" : ''),
                        'admin/project_requests.php',
                        ['tag' => 'project-lead-' . time(), 'urgency' => 'high']
                    );
                } catch (Throwable $e) {}
            }
        }

        return true;
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// 8. LMS ASSIGNMENT ANNOUNCEMENT (Sent ONLY to students in this course)
// ─────────────────────────────────────────────────────────────────────────────

if (!function_exists('notifyCourseAssignmentPublished')) {
    function notifyCourseAssignmentPublished($conn, $course_id, $assignment_title, $due_date, $description) {
        $course_id = intval($course_id);
        if ($course_id <= 0 || !$conn) return false;

        $c_res = $conn->query("SELECT title FROM courses WHERE id = {$course_id}");
        $course = $c_res ? $c_res->fetch_assoc() : null;
        $courseTitle = $course ? $course['title'] : 'Course';

        $siteUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : 'https://graphicafix.com';
        $ctaUrl  = $siteUrl . '/admin/student_assignments.php';

        $dueDateStr = !empty($due_date) ? date('M d, Y', strtotime($due_date)) : 'No deadline';
        $subject = "New Assignment: " . $assignment_title . " — " . $courseTitle;
        $heading = "New Course Assignment Announced";

        $body = "
        <p style='margin:0 0 16px 0;'>A new assignment has been posted in <strong>" . htmlspecialchars($courseTitle) . "</strong>:</p>
        
        <table style='width:100%; border-collapse:collapse; margin-bottom:20px; font-size:14px;'>
            <tr>
                <td style='padding:8px 0; color:#64748b; font-weight:600; width:130px; border-bottom:1px solid #f1f5f9;'>Assignment:</td>
                <td style='padding:8px 0; color:#0f172a; font-weight:700; border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($assignment_title) . "</td>
            </tr>
            <tr>
                <td style='padding:8px 0; color:#64748b; font-weight:600; border-bottom:1px solid #f1f5f9;'>Due Date:</td>
                <td style='padding:8px 0; color:#024442; font-weight:700; border-bottom:1px solid #f1f5f9;'>{$dueDateStr}</td>
            </tr>
        </table>";

        if (!empty($description)) {
            $body .= "
            <div style='background:#f8fafc; border-left:3px solid #024442; padding:12px 16px; margin-bottom:20px; color:#475569;'>
                " . nl2br(htmlspecialchars($description)) . "
            </div>";
        }

        // Query ONLY active students enrolled in this course
        $s_res = $conn->query("
            SELECT student_email, student_name 
            FROM course_enrollments 
            WHERE course_id = {$course_id} AND status = 'active' AND student_email IS NOT NULL AND student_email != ''
        ");
        if ($s_res) {
            while ($st = $s_res->fetch_assoc()) {
                sendNotificationEmail($st['student_email'], $subject, $heading, $body, "View & Submit Assignment", $ctaUrl);
            }
        }

        return true;
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// 9. LMS ASSIGNMENT GRADED (Sent ONLY to the specific student)
// ─────────────────────────────────────────────────────────────────────────────

if (!function_exists('notifyAssignmentGraded')) {
    function notifyAssignmentGraded($conn, $submission_id, $grade, $feedback) {
        $submission_id = intval($submission_id);
        if ($submission_id <= 0 || !$conn) return false;

        $stmt = $conn->prepare("
            SELECT s.student_id, a.title as assignment_title, c.title as course_title,
                   u.name as student_name, u.email as student_email
            FROM assignment_submissions s
            JOIN assignments a ON s.assignment_id = a.id
            JOIN courses c ON a.course_id = c.id
            JOIN users u ON s.student_id = u.user_id
            WHERE s.id = ?
        ");
        $stmt->bind_param("i", $submission_id);
        $stmt->execute();
        $sub = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$sub || empty($sub['student_email'])) return false;

        $siteUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : 'https://graphicafix.com';
        $ctaUrl  = $siteUrl . '/admin/student_assignments.php';

        $subject = "Assignment Graded: " . $sub['assignment_title'];
        $heading = "Your Assignment Has Been Graded";

        $body = "
        <p style='margin:0 0 16px 0;'>Hello <strong>" . htmlspecialchars($sub['student_name']) . "</strong>,</p>
        <p style='margin:0 0 20px 0;'>Your submission for <strong>" . htmlspecialchars($sub['assignment_title']) . "</strong> in <strong>" . htmlspecialchars($sub['course_title']) . "</strong> has been evaluated:</p>
        
        <div style='background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:18px; margin-bottom:20px;'>
            <div style='font-size:13px; font-weight:700; color:#64748b; text-transform:uppercase;'>Grade Awarded</div>
            <div style='font-size:24px; font-weight:800; color:#024442; margin-top:4px;'>" . htmlspecialchars($grade) . "</div>
        </div>";

        if (!empty($feedback)) {
            $body .= "
            <div style='background:#fff; border:1px solid #cbd5e1; border-left:4px solid #024442; border-radius:6px; padding:14px; margin-bottom:20px;'>
                <strong style='color:#0f172a;'>Instructor Feedback:</strong><br>
                " . nl2br(htmlspecialchars($feedback)) . "
            </div>";
        }

        return sendNotificationEmail($sub['student_email'], $subject, $heading, $body, "View in Student Dashboard", $ctaUrl);
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// 10. LMS QUERY ANSWERED (Sent ONLY to the student who asked)
// ─────────────────────────────────────────────────────────────────────────────

if (!function_exists('notifyStudentQueryAnswered')) {
    function notifyStudentQueryAnswered($conn, $query_id, $answer_text, $teacher_id) {
        $query_id = intval($query_id);
        if ($query_id <= 0 || !$conn) return false;

        $stmt = $conn->prepare("
            SELECT q.query_text, c.title as course_title,
                   u.name as student_name, u.email as student_email,
                   t.name as teacher_name
            FROM course_queries q
            JOIN courses c ON q.course_id = c.id
            JOIN users u ON q.student_id = u.user_id
            LEFT JOIN users t ON t.user_id = ?
            WHERE q.id = ?
        ");
        $stmt->bind_param("ii", $teacher_id, $query_id);
        $stmt->execute();
        $q = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$q || empty($q['student_email'])) return false;

        $siteUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : 'https://graphicafix.com';
        $ctaUrl  = $siteUrl . '/admin/student_my_queries.php';

        $teacherName = !empty($q['teacher_name']) ? htmlspecialchars($q['teacher_name']) : 'Your Instructor';
        $subject = "Instructor Replied to Your Question — " . $q['course_title'];
        $heading = "Answer to Your Course Question";

        $body = "
        <p style='margin:0 0 16px 0;'>Hello <strong>" . htmlspecialchars($q['student_name']) . "</strong>,</p>
        <p style='margin:0 0 20px 0;'><strong>{$teacherName}</strong> replied to your question in <strong>" . htmlspecialchars($q['course_title']) . "</strong>:</p>
        
        <div style='background:#f8fafc; border-left:3px solid #cbd5e1; padding:12px 16px; margin-bottom:16px; color:#64748b; font-size:13.5px;'>
            <strong>Your Question:</strong><br>
            <em>\"" . nl2br(htmlspecialchars($q['query_text'])) . "\"</em>
        </div>
        
        <div style='background:#f0fdf4; border-left:4px solid #024442; padding:14px 18px; margin-bottom:20px; color:#14532d; font-size:14px;'>
            <strong>Instructor's Response:</strong><br>
            " . nl2br(htmlspecialchars($answer_text)) . "
        </div>";

        return sendNotificationEmail($q['student_email'], $subject, $heading, $body, "Open Course Discussions", $ctaUrl);
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// 12. NOTICE PUBLISHED NOTIFICATION
// ─────────────────────────────────────────────────────────────────────────────

if (!function_exists('notifyNoticePublished')) {
    /**
     * Sends an email + push notification to the selected notice audience when a new notice is published.
     *
     * @param array|null $audience Optional normalized audience array ['audience_type', 'audience_roles', 'audience_users']
     */
    function notifyNoticePublished($conn, $notice_id, $title, $content, $date, $posted_by = 'Management', $audience = null) {
        $notice_id = intval($notice_id);
        if (!$conn || empty($title)) return false;

        require_once __DIR__ . '/notice_audience_helper.php';

        $aud_type  = 'all';
        $aud_roles = [];
        $aud_users = [];
        if (is_array($audience)) {
            $aud_type  = strtolower(trim((string)($audience['audience_type'] ?? $audience['type'] ?? 'all')));
            $aud_roles = is_array($audience['audience_roles'] ?? ($audience['roles'] ?? null)) ? ($audience['audience_roles'] ?? $audience['roles']) : [];
            $aud_users = is_array($audience['audience_users'] ?? ($audience['users'] ?? null)) ? ($audience['audience_users'] ?? $audience['users']) : [];
        }

        $badge = gfx_format_notice_audience_badge([
            'audience_type'  => $aud_type,
            'audience_roles' => !empty($aud_roles) ? json_encode($aud_roles) : null,
            'audience_users' => !empty($aud_users) ? json_encode($aud_users) : null,
        ]);

        $siteUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : 'https://graphicafix.com';
        $ctaUrl  = $siteUrl . '/admin/notice_details.php?id=' . $notice_id;

        $subject = "Official Notice: " . $title;
        $heading = "New Official Notice Published";

        $formattedDate = !empty($date) ? date('M d, Y', strtotime($date)) : date('M d, Y');
        $postedByClean = !empty($posted_by) ? htmlspecialchars($posted_by) : 'Management';

        $audienceRowHtml = '';
        if ($aud_type !== 'all') {
            $audienceRowHtml = "
            <tr>
                <td style='padding:8px 0; color:#64748b; font-weight:600; border-bottom:1px solid #f1f5f9;'>Audience:</td>
                <td style='padding:8px 0; color:#024442; font-weight:700; border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($badge['short']) . "</td>
            </tr>";
        }

        $body = "
        <p style='margin:0 0 16px 0;'>Dear Team Member,</p>
        <p style='margin:0 0 20px 0;'>A new official notice has been published on the Graphicafix portal:</p>
        
        <table style='width:100%; border-collapse:collapse; margin-bottom:20px; font-size:14px;'>
            <tr>
                <td style='padding:8px 0; color:#64748b; font-weight:600; width:130px; border-bottom:1px solid #f1f5f9;'>Subject:</td>
                <td style='padding:8px 0; color:#0f172a; font-weight:700; border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($title) . "</td>
            </tr>
            <tr>
                <td style='padding:8px 0; color:#64748b; font-weight:600; border-bottom:1px solid #f1f5f9;'>Date:</td>
                <td style='padding:8px 0; color:#0f172a; font-weight:600; border-bottom:1px solid #f1f5f9;'>{$formattedDate}</td>
            </tr>
            {$audienceRowHtml}
            <tr>
                <td style='padding:8px 0; color:#64748b; font-weight:600;'>Posted By:</td>
                <td style='padding:8px 0; color:#024442; font-weight:700;'>{$postedByClean}</td>
            </tr>
        </table>";

        if (!empty($content)) {
            $body .= "
            <div style='background:#f8fafc; border-left:3px solid #024442; padding:14px 18px; margin-bottom:20px; color:#334155; line-height:1.7; font-size:14px;'>
                " . nl2br(htmlspecialchars($content)) . "
            </div>";
        }

        $recipients = gfx_resolve_notice_recipients($conn, $aud_type, $aud_roles, $aud_users);

        $sentCount = 0;
        $emailed = [];
        $push_uids = [];
        foreach ($recipients as $u) {
            $uid = intval($u['user_id'] ?? 0);
            if ($uid > 0) {
                $push_uids[] = $uid;
            }
            $em = strtolower(trim((string)($u['email'] ?? '')));
            if ($em !== '' && filter_var($em, FILTER_VALIDATE_EMAIL) && !isset($emailed[$em])) {
                $emailed[$em] = true;
                @sendNotificationEmail($em, $subject, $heading, $body, "View Notice & Print PDF", $ctaUrl);
                $sentCount++;
            }
        }

        // Dispatch Web Push notification strictly to the selected audience
        try {
            if ($aud_type === 'all') {
                PushService::sendToAllStaff(
                    $conn,
                    'announcements',
                    'Official Notice: ' . $title,
                    !empty($content) ? $content : ('Posted by ' . ($posted_by ?: 'Management')),
                    'admin/notice_details.php?id=' . $notice_id,
                    ['tag' => 'notice-' . $notice_id]
                );
            } elseif (!empty($push_uids)) {
                PushService::sendToUsers(
                    $conn,
                    $push_uids,
                    'announcements',
                    'Official Notice: ' . $title,
                    !empty($content) ? $content : ('Posted by ' . ($posted_by ?: 'Management')),
                    'admin/notice_details.php?id=' . $notice_id,
                    ['tag' => 'notice-' . $notice_id]
                );
            }
        } catch (Throwable $e) {}

        return $sentCount;
    }
}


// ─────────────────────────────────────────────────────────────────────────────
// 12. TASK DELAYS, WARNINGS & EXTENSION NOTIFICATIONS
// ─────────────────────────────────────────────────────────────────────────────

if (!function_exists('notifyTaskDelayWarning')) {
    function notifyTaskDelayWarning($conn, $task_id) {
        $task_id = intval($task_id);
        if ($task_id <= 0 || !$conn) return false;

        $stmt = $conn->prepare("
            SELECT t.title, t.priority, t.due_date, t.assigned_to, p.project_name
            FROM tasks t
            LEFT JOIN projects p ON t.project_id = p.id
            WHERE t.id = ?
        ");
        $stmt->bind_param("i", $task_id);
        $stmt->execute();
        $task = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$task) return false;

        // Collect all active assignees (primary + group members)
        $recipients = [];
        if (file_exists(__DIR__ . '/task_assignees_helper.php')) {
            require_once __DIR__ . '/task_assignees_helper.php';
            $members = getTaskAssignees($conn, $task_id);
            foreach ($members as $m) {
                if (!empty($m['email'])) {
                    $recipients[intval($m['user_id'])] = ['name' => $m['name'], 'email' => $m['email']];
                }
            }
        }
        if (empty($recipients) && !empty($task['assigned_to'])) {
            $uStmt = $conn->prepare("SELECT user_id, name, email FROM users WHERE user_id = ? AND (status = 'active' OR status IS NULL)");
            if ($uStmt) {
                $aid = intval($task['assigned_to']);
                $uStmt->bind_param("i", $aid);
                $uStmt->execute();
                if ($uRow = $uStmt->get_result()->fetch_assoc()) {
                    if (!empty($uRow['email'])) $recipients[intval($uRow['user_id'])] = $uRow;
                }
                $uStmt->close();
            }
        }
        if (empty($recipients)) return false;

        $siteUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : 'https://graphicafix.com';
        $ctaUrl  = $siteUrl . '/admin/task_details.php?id=' . $task_id;
        $dueDate = !empty($task['due_date']) ? date('M d, Y', strtotime($task['due_date'])) : 'Today';
        $subject = "Task Deadline Notice: " . $task['title'];
        $heading = "Task Deadline Alert (24 Hours Remaining)";

        try {
            PushService::sendToUsers(
                $conn,
                array_keys($recipients),
                'task_updates',
                'Task Due Soon: ' . $task['title'],
                "Due {$dueDate} · Priority: {$task['priority']}",
                'admin/task_details.php?id=' . $task_id,
                ['tag' => 'task-due-' . $task_id, 'urgency' => 'high']
            );
        } catch (Throwable $e) {}

        $sentAny = false;
        foreach ($recipients as $rcp) {
            $body = "
            <p style='margin:0 0 16px 0;'>Hello <strong>" . htmlspecialchars($rcp['name']) . "</strong>,</p>
            <p style='margin:0 0 20px 0;'>This is an automated reminder that your assigned task is due by <strong>{$dueDate}</strong>:</p>
            
            <table style='width:100%; border-collapse:collapse; margin-bottom:20px; font-size:14px;'>
                <tr>
                    <td style='padding:8px 0; color:#64748b; font-weight:600; width:130px; border-bottom:1px solid #f1f5f9;'>Task Title:</td>
                    <td style='padding:8px 0; color:#0f172a; font-weight:700; border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($task['title']) . "</td>
                </tr>
                <tr>
                    <td style='padding:8px 0; color:#64748b; font-weight:600; border-bottom:1px solid #f1f5f9;'>Priority:</td>
                    <td style='padding:8px 0; color:#0f172a; font-weight:600; border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($task['priority']) . "</td>
                </tr>
                <tr>
                    <td style='padding:8px 0; color:#64748b; font-weight:600;'>Due Date:</td>
                    <td style='padding:8px 0; color:#dc2626; font-weight:700;'>{$dueDate}</td>
                </tr>
            </table>
            
            <p style='margin:0 0 16px 0; color:#475569; font-size:13px;'>
                <em>Need more time due to client blockers or technical constraints? You can request a deadline extension directly from the task details page.</em>
            </p>";

            if (sendNotificationEmail($rcp['email'], $subject, $heading, $body, "View Task & Submit / Extend", $ctaUrl)) {
                $sentAny = true;
            }
        }
        return $sentAny;
    }
}

if (!function_exists('notifyTaskDelayDeductionApplied')) {
    function notifyTaskDelayDeductionApplied($conn, $task_id, $amount, $days) {
        $task_id = intval($task_id);
        $amount = floatval($amount);
        $days = intval($days);
        if ($task_id <= 0 || !$conn) return false;

        $stmt = $conn->prepare("
            SELECT t.title, t.priority, t.due_date, t.assigned_to,
                   u.name as assignee_name, u.email as assignee_email
            FROM tasks t
            JOIN users u ON t.assigned_to = u.user_id
            WHERE t.id = ? AND (u.status = 'active' OR u.status IS NULL)
        ");
        $stmt->bind_param("i", $task_id);
        $stmt->execute();
        $task = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$task) return false;

        try {
            PushService::sendToUsers(
                $conn,
                [(int)$task['assigned_to']],
                'task_updates',
                'Task Delay Notice: ' . $task['title'],
                "{$days} day(s) overdue — PKR " . number_format($amount, 2) . " delay deduction registered.",
                'admin/task_details.php?id=' . $task_id,
                ['tag' => 'task-delay-' . $task_id, 'urgency' => 'high']
            );
        } catch (Throwable $e) {}

        if (empty($task['assignee_email'])) return true;

        $siteUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : 'https://graphicafix.com';
        $ctaUrl  = $siteUrl . '/admin/task_details.php?id=' . $task_id;

        $subject = "Task Delay Deduction Notice: Task #{$task_id} (" . htmlspecialchars($task['title']) . ")";
        $heading = "Task Delay Penalty Registered";

        $body = "
        <p style='margin:0 0 16px 0;'>Hello <strong>" . htmlspecialchars($task['assignee_name']) . "</strong>,</p>
        <p style='margin:0 0 20px 0;'>Your assigned task has exceeded its scheduled deadline by <strong>{$days} business day(s)</strong>. An automated delay penalty has been registered in your payroll deductions:</p>
        
        <table style='width:100%; border-collapse:collapse; margin-bottom:20px; font-size:14px;'>
            <tr>
                <td style='padding:8px 0; color:#64748b; font-weight:600; width:130px; border-bottom:1px solid #f1f5f9;'>Task Title:</td>
                <td style='padding:8px 0; color:#0f172a; font-weight:700; border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($task['title']) . "</td>
            </tr>
            <tr>
                <td style='padding:8px 0; color:#64748b; font-weight:600; border-bottom:1px solid #f1f5f9;'>Days Overdue:</td>
                <td style='padding:8px 0; color:#dc2626; font-weight:700; border-bottom:1px solid #f1f5f9;'>{$days} Day(s)</td>
            </tr>
            <tr>
                <td style='padding:8px 0; color:#64748b; font-weight:600;'>Deduction Amount:</td>
                <td style='padding:8px 0; color:#dc2626; font-weight:700;'>PKR " . number_format($amount, 2) . "</td>
            </tr>
        </table>
        
        <div style='background:#fef2f2; border-left:4px solid #ef4444; padding:12px 16px; margin-bottom:20px; color:#991b1b; font-size:13px;'>
            <strong>Note on Disputes & Extensions:</strong> If this delay was caused by pending client feedback, third-party blockers, or emergency conditions, you can submit an extension request or dispute this deduction under <em>My Salary & Slips</em> for administrative review and waiver.
        </div>";

        return sendNotificationEmail($task['assignee_email'], $subject, $heading, $body, "Open Task Details", $ctaUrl);
    }
}

if (!function_exists('notifyTaskExtensionDecision')) {
    function notifyTaskExtensionDecision($conn, $task_id, $decision, $admin_notes = '') {
        $task_id = intval($task_id);
        if ($task_id <= 0 || !$conn) return false;

        $stmt = $conn->prepare("
            SELECT t.title, t.due_date, t.extension_requested_date, t.assigned_to
            FROM tasks t
            WHERE t.id = ?
        ");
        $stmt->bind_param("i", $task_id);
        $stmt->execute();
        $task = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$task) return false;

        $recipients = [];
        if (file_exists(__DIR__ . '/task_assignees_helper.php')) {
            require_once __DIR__ . '/task_assignees_helper.php';
            foreach (getTaskAssignees($conn, $task_id) as $m) {
                if (!empty($m['email'])) {
                    $recipients[intval($m['user_id'])] = ['name' => $m['name'], 'email' => $m['email']];
                }
            }
        }
        if (empty($recipients) && !empty($task['assigned_to'])) {
            $uStmt = $conn->prepare("SELECT user_id, name, email FROM users WHERE user_id = ? AND (status = 'active' OR status IS NULL)");
            if ($uStmt) {
                $aid = intval($task['assigned_to']);
                $uStmt->bind_param("i", $aid);
                $uStmt->execute();
                if ($uRow = $uStmt->get_result()->fetch_assoc()) {
                    if (!empty($uRow['email'])) $recipients[intval($uRow['user_id'])] = $uRow;
                }
                $uStmt->close();
            }
        }
        if (empty($recipients)) return false;

        $siteUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : 'https://graphicafix.com';
        $ctaUrl  = $siteUrl . '/admin/task_details.php?id=' . $task_id;

        $isApproved = ($decision === 'approved');
        $subject = "Deadline Extension Request " . ($isApproved ? "Approved" : "Rejected") . ": " . $task['title'];
        $heading = "Task Extension Request " . ($isApproved ? "Approved" : "Rejected");

        try {
            PushService::sendToUsers(
                $conn,
                array_keys($recipients),
                'task_updates',
                'Extension ' . ($isApproved ? 'Approved' : 'Rejected') . ': ' . $task['title'],
                ($isApproved ? ('New due date: ' . date('M d, Y', strtotime($task['due_date']))) : 'Your deadline extension request was rejected.') . (!empty($admin_notes) ? (' · ' . $admin_notes) : ''),
                'admin/task_details.php?id=' . $task_id,
                ['tag' => 'task-ext-' . $task_id]
            );
        } catch (Throwable $e) {}

        $color = $isApproved ? "#16a34a" : "#dc2626";
        $bg = $isApproved ? "#f0fdf4" : "#fef2f2";

        $sentAny = false;
        foreach ($recipients as $rcp) {
            $body = "
            <p style='margin:0 0 16px 0;'>Hello <strong>" . htmlspecialchars($rcp['name']) . "</strong>,</p>
            <p style='margin:0 0 20px 0;'>Your deadline extension request for <strong>" . htmlspecialchars($task['title']) . "</strong> has been reviewed:</p>
            
            <div style='background:{$bg}; border:1px solid {$color}; border-radius:8px; padding:16px; margin-bottom:20px;'>
                <div style='font-size:16px; font-weight:700; color:{$color}; margin-bottom:8px;'>
                    Decision: " . strtoupper($decision) . "
                </div>
                <div style='font-size:14px; color:#334155;'>
                    <strong>New Due Date:</strong> " . date('M d, Y', strtotime($task['due_date'])) . "
                </div>";

            if (!empty($admin_notes)) {
                $body .= "
                <div style='margin-top:10px; font-size:13px; color:#475569;'>
                    <strong>Remarks:</strong> " . htmlspecialchars($admin_notes) . "
                </div>";
            }

            $body .= "</div>";

            if (sendNotificationEmail($rcp['email'], $subject, $heading, $body, "View Task", $ctaUrl)) {
                $sentAny = true;
            }
        }
        return $sentAny;
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// 13. TEAM MEMBER OF THE MONTH (GRAPHICAFIX FAMILY SPOTLIGHT)
// ─────────────────────────────────────────────────────────────────────────────

if (!function_exists('notifyMemberOfMonthSelected')) {
    /**
     * Sends celebratory in-app notifications and emails to the honored team member
     * and the entire active Graphicafix Family when a Team Member of the Month is selected.
     *
     * @param mysqli $conn
     * @param array  $motm       Row from getActiveMemberOfMonth($conn)
     * @param bool   $send_email Whether to also send email notifications (default true)
     * @return array ['notified_in_app' => int, 'emails_sent' => int]
     */
    function notifyMemberOfMonthSelected($conn, $motm, $send_email = true) {
        $stats = ['notified_in_app' => 0, 'emails_sent' => 0];
        if (!$conn || empty($motm)) return $stats;

        $motm_id    = intval($motm['id'] ?? 0);
        $honoree    = trim($motm['display_name'] ?? $motm['member_name'] ?? '');
        $role_lbl   = trim($motm['display_role'] ?? $motm['member_role'] ?? '');
        $dept_lbl   = trim($motm['display_department'] ?? $motm['member_department'] ?? '');
        $hon_email  = strtolower(trim($motm['display_email'] ?? $motm['member_email'] ?? ''));
        $month_lbl  = trim($motm['month_display'] ?? date('F Y'));
        $badge_lbl  = trim($motm['badge_title'] ?? '') ?: 'Team Member of the Month';
        $note_txt   = trim($motm['appreciation_note'] ?? '');
        if ($honoree === '') return $stats;

        $role_line = implode(' • ', array_filter([$role_lbl, $dept_lbl]));
        $default_note = "Celebrating outstanding dedication, creativity, and the team spirit that makes the Graphicafix Family shine!";
        $display_note = ($note_txt !== '') ? $note_txt : $default_note;

        $siteUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : 'https://graphicafix.com';
        $ctaUrl  = $siteUrl . '/admin/index.php';

        // Ensure notifications table has user_id column defensively
        try {
            @$conn->query("ALTER TABLE notifications ADD COLUMN IF NOT EXISTS user_id INT(11) DEFAULT NULL");
        } catch (Throwable $e) {}

        // Fetch all active internal Graphicafix Family users (exclude clients & students)
        $usersRes = @$conn->query("
            SELECT user_id, name, email, role
            FROM users
            WHERE (status = 'active' OR status IS NULL OR status = '')
              AND role NOT IN ('client', 'client_sub', 'student')
        ");

        $emailed_set = [];
        $ins_notif = @$conn->prepare("
            INSERT INTO notifications (type, title, message, link, reference_id, user_id, created_at)
            VALUES ('member_of_month', ?, ?, 'index.php', ?, ?, NOW())
        ");

        if ($usersRes && $usersRes->num_rows > 0) {
            while ($u = $usersRes->fetch_assoc()) {
                $uid    = intval($u['user_id']);
                $u_name = trim($u['name'] ?? 'Family Member');
                $u_mail = strtolower(trim($u['email'] ?? ''));

                $is_honoree = (
                    ($hon_email !== '' && $u_mail === $hon_email)
                    || (strtolower($u_name) === strtolower($honoree))
                );

                // 1. In-app dashboard notification
                if ($ins_notif && $uid > 0) {
                    if ($is_honoree) {
                        $n_title = "Congratulations! {$badge_lbl} ({$month_lbl})";
                        $n_msg   = "You are featured as our {$badge_lbl} for {$month_lbl} in the Graphicafix Family! " . mb_strimwidth($display_note, 0, 120, '...');
                    } else {
                        $n_title = "{$badge_lbl}: {$honoree}";
                        $n_msg   = "Join the Graphicafix Family in celebrating {$honoree}" . ($role_lbl ? " ({$role_lbl})" : "") . " for {$month_lbl}!";
                    }
                    try {
                        $ins_notif->bind_param("ssii", $n_title, $n_msg, $motm_id, $uid);
                        if ($ins_notif->execute()) {
                            $stats['notified_in_app']++;
                        }
                    } catch (Throwable $e) {}
                }

                // 2. Email notification
                if ($send_email && $u_mail !== '' && strpos($u_mail, '@') !== false && !isset($emailed_set[$u_mail])) {
                    $emailed_set[$u_mail] = true;

                    if ($is_honoree) {
                        $subject = "Congratulations, {$honoree}! You're our {$badge_lbl} ({$month_lbl})";
                        $heading = "Congratulations, {$honoree}!";
                        $body = "
                        <p style='margin:0 0 16px 0;'>Dear <strong>" . htmlspecialchars($honoree) . "</strong>,</p>
                        <p style='margin:0 0 18px 0;'>We are thrilled to celebrate you as our <strong>" . htmlspecialchars($badge_lbl) . "</strong> for <strong>" . htmlspecialchars($month_lbl) . "</strong> in the <strong>Graphicafix Family</strong>!</p>
                        <div style='background:#f7fee7; border:1px solid #d4f48c; border-left:4px solid #b8f35a; border-radius:10px; padding:16px 18px; margin-bottom:20px;'>
                            <div style='font-size:12px; font-weight:800; text-transform:uppercase; letter-spacing:0.6px; color:#3f6212; margin-bottom:6px;'>" . htmlspecialchars($badge_lbl) . " &bull; " . htmlspecialchars($month_lbl) . "</div>
                            <div style='font-size:18px; font-weight:800; color:#0f172a; margin-bottom:4px;'>" . htmlspecialchars($honoree) . "</div>" .
                            ($role_line !== '' ? "<div style='font-size:13px; color:#475569; margin-bottom:10px;'>" . htmlspecialchars($role_line) . "</div>" : "") . "
                            <div style='font-size:14px; color:#334155; font-style:italic; line-height:1.6;'>&ldquo;" . htmlspecialchars($display_note) . "&rdquo;</div>
                        </div>
                        <p style='margin:0; color:#475569; font-size:14px;'>Thank you for making the Graphicafix Family stronger every single day. Your spotlight is now live on the Dashboard Overview!</p>";
                    } else {
                        $subject = "{$badge_lbl} ({$month_lbl}): Celebrating {$honoree}!";
                        $heading = "Graphicafix Family Spotlight — {$month_lbl}";
                        $body = "
                        <p style='margin:0 0 16px 0;'>Hello <strong>" . htmlspecialchars($u_name) . "</strong>,</p>
                        <p style='margin:0 0 18px 0;'>Join us in celebrating our <strong>" . htmlspecialchars($badge_lbl) . "</strong> for <strong>" . htmlspecialchars($month_lbl) . "</strong> from the <strong>Graphicafix Family</strong>:</p>
                        <div style='background:#f7fee7; border:1px solid #d4f48c; border-left:4px solid #b8f35a; border-radius:10px; padding:16px 18px; margin-bottom:20px;'>
                            <div style='font-size:12px; font-weight:800; text-transform:uppercase; letter-spacing:0.6px; color:#3f6212; margin-bottom:6px;'>" . htmlspecialchars($badge_lbl) . " &bull; " . htmlspecialchars($month_lbl) . "</div>
                            <div style='font-size:18px; font-weight:800; color:#0f172a; margin-bottom:4px;'>" . htmlspecialchars($honoree) . "</div>" .
                            ($role_line !== '' ? "<div style='font-size:13px; color:#475569; margin-bottom:10px;'>" . htmlspecialchars($role_line) . "</div>" : "") . "
                            <div style='font-size:14px; color:#334155; font-style:italic; line-height:1.6;'>&ldquo;" . htmlspecialchars($display_note) . "&rdquo;</div>
                        </div>
                        <p style='margin:0; color:#475569; font-size:14px;'>Visit the Dashboard Overview to see the spotlight and celebrate with the Graphicafix Family!</p>";
                    }

                    if (@sendNotificationEmail($u_mail, $subject, $heading, $body, "View Spotlight on Overview", $ctaUrl)) {
                        $stats['emails_sent']++;
                    }
                }
            }
        }

        if ($ins_notif) {
            $ins_notif->close();
        }

        // Broadcast celebratory Web Push to all active internal team members
        try {
            PushService::sendToAllStaff(
                $conn,
                'announcements',
                "{$badge_lbl}: {$honoree}",
                "Celebrating {$honoree}" . ($role_lbl ? " ({$role_lbl})" : '') . " for {$month_lbl}!",
                'admin/index.php',
                ['tag' => 'motm-' . $motm_id]
            );
        } catch (Throwable $e) {}

        // Fallback: if the honored member's team email wasn't among users table emails, still email them!
        if ($send_email && $hon_email !== '' && strpos($hon_email, '@') !== false && !isset($emailed_set[$hon_email])) {
            $subject = "Congratulations, {$honoree}! You're our {$badge_lbl} ({$month_lbl})";
            $heading = "Congratulations, {$honoree}!";
            $body = "
            <p style='margin:0 0 16px 0;'>Dear <strong>" . htmlspecialchars($honoree) . "</strong>,</p>
            <p style='margin:0 0 18px 0;'>We are thrilled to celebrate you as our <strong>" . htmlspecialchars($badge_lbl) . "</strong> for <strong>" . htmlspecialchars($month_lbl) . "</strong> in the <strong>Graphicafix Family</strong>!</p>
            <div style='background:#f7fee7; border:1px solid #d4f48c; border-left:4px solid #b8f35a; border-radius:10px; padding:16px 18px; margin-bottom:20px;'>
                <div style='font-size:12px; font-weight:800; text-transform:uppercase; letter-spacing:0.6px; color:#3f6212; margin-bottom:6px;'>" . htmlspecialchars($badge_lbl) . " &bull; " . htmlspecialchars($month_lbl) . "</div>
                <div style='font-size:18px; font-weight:800; color:#0f172a; margin-bottom:4px;'>" . htmlspecialchars($honoree) . "</div>" .
                ($role_line !== '' ? "<div style='font-size:13px; color:#475569; margin-bottom:10px;'>" . htmlspecialchars($role_line) . "</div>" : "") . "
                <div style='font-size:14px; color:#334155; font-style:italic; line-height:1.6;'>&ldquo;" . htmlspecialchars($display_note) . "&rdquo;</div>
            </div>
            <p style='margin:0; color:#475569; font-size:14px;'>Thank you for making the Graphicafix Family stronger every single day!</p>";
            if (@sendNotificationEmail($hon_email, $subject, $heading, $body, "View Spotlight on Overview", $ctaUrl)) {
                $stats['emails_sent']++;
            }
        }

        return $stats;
    }
}
