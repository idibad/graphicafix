<?php
require_once '../core/config.php';
require_once '../core/notice_audience_helper.php';
header('Content-Type: application/json');

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']); exit;
}

if (!$conn) { echo json_encode(['success' => false, 'message' => 'DB error']); exit; }

gfx_ensure_notices_audience_schema($conn);

$na_uid = (int)$_SESSION['user_id'];
$na_st = $conn->prepare("SELECT role, status FROM users WHERE user_id = ? LIMIT 1");
$na_st->bind_param("i", $na_uid);
$na_st->execute();
$na_user = $na_st->get_result()->fetch_assoc();
$na_st->close();
if (!$na_user || strtolower(trim($na_user['status'] ?? '')) === 'deactivated' || !gfx_is_internal_staff($na_user['role'] ?? '')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Forbidden']); exit;
}

$action = $_POST['action'] ?? '';
$user_role = gfx_normalize_role($na_user['role'] ?? '');
$is_admin = gfx_can_manage_notices($user_role);

if (in_array($action, ['add', 'edit', 'delete'], true)) {
    gfx_require_csrf(true);
    if (!$is_admin) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Forbidden: insufficient permissions']); exit;
    }
}

// ── Get single notice ─────────────────────────────────────────────────────────
if ($action === 'get') {
    $id   = intval($_POST['id'] ?? 0);
    $stmt = $conn->prepare("SELECT * FROM notices WHERE notice_id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if ($row) {
        if (!gfx_notice_visible_to_user($row, $na_uid, $user_role, true)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Forbidden']); exit;
        }
        $aud = gfx_decode_notice_audience($row);
        $row['audience_type']  = $aud['type'];
        $row['audience_roles'] = $aud['roles'];
        $row['audience_users'] = $aud['users'];
        echo json_encode(['success' => true, 'notice' => $row]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Not found']);
    }
    exit;
}

// ── Add notice ────────────────────────────────────────────────────────────────
if ($action === 'add') {
    $title      = trim($_POST['notice_title'] ?? '');
    $body       = trim($_POST['notice_body']  ?? '');
    $date       = $_POST['date'] ?? date('Y-m-d');
    $by         = $_SESSION['name'] ?? 'Admin';
    $send_email = isset($_POST['send_email']) ? ($_POST['send_email'] == '1' || $_POST['send_email'] === 'true') : true;

    $aud = gfx_normalize_notice_audience(
        $_POST['audience_type']  ?? 'all',
        $_POST['audience_roles'] ?? [],
        $_POST['audience_users'] ?? []
    );

    if (!$title) { echo json_encode(['success' => false, 'message' => 'Title is required']); exit; }
    if ($aud['audience_type'] === 'roles' && empty($aud['audience_roles'])) {
        echo json_encode(['success' => false, 'message' => 'Please select at least one role for the target audience.']); exit;
    }
    if ($aud['audience_type'] === 'users' && empty($aud['audience_users'])) {
        echo json_encode(['success' => false, 'message' => 'Please select at least one person for the target audience.']); exit;
    }

    $stmt = $conn->prepare("INSERT INTO notices (notice_title, content, `date`, created_at, created_by, audience_type, audience_roles, audience_users) VALUES (?, ?, ?, NOW(), ?, ?, ?, ?)");
    $stmt->bind_param(
        "sssssss",
        $title,
        $body,
        $date,
        $by,
        $aud['audience_type'],
        $aud['audience_roles_json'],
        $aud['audience_users_json']
    );
    if ($stmt->execute()) {
        $new_notice_id = $conn->insert_id;
        $notif_link = 'notice_details.php?id=' . $new_notice_id;

        // In-app notification targeted to selected audience
        if ($aud['audience_type'] === 'all') {
            $notifStmt = $conn->prepare("INSERT INTO notifications (type, title, message, link, reference_id, user_id, created_at) VALUES ('notice', 'New Notice Posted', ?, ?, ?, 0, NOW())");
            if ($notifStmt) {
                $notifStmt->bind_param("ssi", $title, $notif_link, $new_notice_id);
                @$notifStmt->execute();
                $notifStmt->close();
            }
        } else {
            $recipients = gfx_resolve_notice_recipients($conn, $aud['audience_type'], $aud['audience_roles'], $aud['audience_users']);
            if (!empty($recipients)) {
                $notifStmt = $conn->prepare("INSERT INTO notifications (type, title, message, link, reference_id, user_id, created_at) VALUES ('notice', 'New Notice Posted', ?, ?, ?, ?, NOW())");
                if ($notifStmt) {
                    foreach ($recipients as $rcp) {
                        $rcp_uid = intval($rcp['user_id']);
                        if ($rcp_uid <= 0) continue;
                        $notifStmt->bind_param("ssii", $title, $notif_link, $new_notice_id, $rcp_uid);
                        @$notifStmt->execute();
                    }
                    $notifStmt->close();
                }
            }
        }

        // Email + Push broadcast notification (strictly targeted to selected audience)
        if ($send_email) {
            require_once __DIR__ . '/../core/notification_mailer.php';
            if (function_exists('notifyNoticePublished')) {
                @notifyNoticePublished($conn, $new_notice_id, $title, $body, $date, $by, $aud);
            }
        } else {
            // Even when email broadcast is skipped, still deliver PWA push to targeted audience
            require_once __DIR__ . '/../core/push/PushService.php';
            if ($aud['audience_type'] === 'all') {
                @PushService::sendToAllStaff(
                    $conn,
                    'announcements',
                    'Official Notice: ' . $title,
                    $body !== '' ? $body : ('Posted by ' . $by),
                    'admin/notice_details.php?id=' . $new_notice_id,
                    ['tag' => 'notice-' . $new_notice_id]
                );
            } else {
                $recipients = isset($recipients) ? $recipients : gfx_resolve_notice_recipients($conn, $aud['audience_type'], $aud['audience_roles'], $aud['audience_users']);
                $push_uids = array_values(array_unique(array_filter(array_map(fn($r) => intval($r['user_id'] ?? 0), $recipients))));
                if (!empty($push_uids)) {
                    @PushService::sendToUsers(
                        $conn,
                        $push_uids,
                        'announcements',
                        'Official Notice: ' . $title,
                        $body !== '' ? $body : ('Posted by ' . $by),
                        'admin/notice_details.php?id=' . $new_notice_id,
                        ['tag' => 'notice-' . $new_notice_id]
                    );
                }
            }
        }

        $aud_badge = gfx_format_notice_audience_badge([
            'audience_type'  => $aud['audience_type'],
            'audience_roles' => $aud['audience_roles_json'],
            'audience_users' => $aud['audience_users_json'],
        ]);
        logActivity($conn, 'create_notice', "Created notice: '$title' (Date: $date, Audience: {$aud_badge['short']})", 'notice', $new_notice_id);
        echo json_encode(['success' => true, 'notice_id' => $new_notice_id]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Insert failed']);
    }
    exit;
}

// ── Edit notice ───────────────────────────────────────────────────────────────
if ($action === 'edit') {
    $id    = intval($_POST['notice_id'] ?? 0);
    $title = trim($_POST['notice_title'] ?? '');
    $body  = trim($_POST['notice_body']  ?? '');
    $date  = $_POST['date'] ?? date('Y-m-d');

    $aud = gfx_normalize_notice_audience(
        $_POST['audience_type']  ?? 'all',
        $_POST['audience_roles'] ?? [],
        $_POST['audience_users'] ?? []
    );

    if (!$id || !$title) { echo json_encode(['success' => false, 'message' => 'Invalid data']); exit; }
    if ($aud['audience_type'] === 'roles' && empty($aud['audience_roles'])) {
        echo json_encode(['success' => false, 'message' => 'Please select at least one role for the target audience.']); exit;
    }
    if ($aud['audience_type'] === 'users' && empty($aud['audience_users'])) {
        echo json_encode(['success' => false, 'message' => 'Please select at least one person for the target audience.']); exit;
    }

    $stmt = $conn->prepare("UPDATE notices SET notice_title = ?, content = ?, `date` = ?, audience_type = ?, audience_roles = ?, audience_users = ? WHERE notice_id = ?");
    $stmt->bind_param(
        "ssssssi",
        $title,
        $body,
        $date,
        $aud['audience_type'],
        $aud['audience_roles_json'],
        $aud['audience_users_json'],
        $id
    );
    if ($stmt->execute()) {
        $aud_badge = gfx_format_notice_audience_badge([
            'audience_type'  => $aud['audience_type'],
            'audience_roles' => $aud['audience_roles_json'],
            'audience_users' => $aud['audience_users_json'],
        ]);
        logActivity($conn, 'edit_notice', "Updated notice #$id: '$title' (Audience: {$aud_badge['short']})", 'notice', $id);
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Update failed']);
    }
    exit;
}

// ── Delete notice ─────────────────────────────────────────────────────────────
if ($action === 'delete') {
    $id = intval($_POST['id'] ?? 0);
    if (!$id) { echo json_encode(['success' => false, 'message' => 'Invalid ID']); exit; }

    $stmt = $conn->prepare("DELETE FROM notices WHERE notice_id = ?");
    $stmt->bind_param("i", $id);
    if ($stmt->execute()) {
        logActivity($conn, 'delete_notice', "Deleted notice #$id", 'notice', $id);
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Delete failed']);
    }
    exit;
}

echo json_encode(['success' => false, 'message' => 'Unknown action']);
