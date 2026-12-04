<?php
/**
 * admin/push_api.php
 * Authenticated Web Push Notifications API (Internal Team/Admin Users Only)
 */
ob_start();
require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/push/PushService.php';
require_once __DIR__ . '/../core/dpr_schema.php';

if (ob_get_length()) {
    ob_clean();
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

function pushApiRespond(array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!$conn || !($conn instanceof mysqli)) {
    pushApiRespond(['ok' => false, 'message' => 'Database connection unavailable.'], 500);
}

$userId = (int)($_SESSION['user_id'] ?? 0);
$role   = strtolower(trim((string)($_SESSION['role'] ?? '')));
$name   = (string)($_SESSION['name'] ?? ($_SESSION['username'] ?? ''));

if ($userId <= 0) {
    pushApiRespond(['ok' => false, 'message' => 'Authentication required.'], 401);
}

// Re-verify live role & status from DB
$uStmt = $conn->prepare("SELECT role, name, status FROM users WHERE user_id = ? LIMIT 1");
if ($uStmt) {
    $uStmt->bind_param('i', $userId);
    $uStmt->execute();
    $uRow = $uStmt->get_result()->fetch_assoc();
    $uStmt->close();
    if (!$uRow || strtolower(trim((string)($uRow['status'] ?? 'active'))) !== 'active') {
        pushApiRespond(['ok' => false, 'message' => 'Account is inactive.'], 403);
    }
    $role = strtolower(trim((string)$uRow['role']));
    if (!empty($uRow['name'])) {
        $name = (string)$uRow['name'];
    }
}

if (!PushService::isEligibleRole($role)) {
    pushApiRespond(['ok' => false, 'message' => 'Push notifications are restricted to internal team and admin accounts.'], 403);
}

// Verify push schema once while session is open, then release PHP file-session lock immediately
// so background push_api.php?action=state calls never block dashboard page navigation.
ensure_push_schema($conn);
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// Parse JSON body or form params
$rawBody = file_get_contents('php://input');
$jsonBody = [];
if ($rawBody !== false && trim($rawBody) !== '') {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) {
        $jsonBody = $decoded;
    }
}

$action = trim((string)($_GET['action'] ?? $_POST['action'] ?? $jsonBody['action'] ?? 'state'));

if ($action === 'state') {
    $vapid = PushService::getVapidConfig($conn);
    if (!$vapid) {
        pushApiRespond(['ok' => false, 'message' => 'Push service could not initialize VAPID keys.'], 500);
    }

    pushApiRespond([
        'ok'               => true,
        'vapid_public_key' => $vapid['public_key'],
        'preferences'      => PushService::getUserPreferences($conn, $userId, $role),
        'categories'       => PushService::getCategoriesForRole($role),
        'devices'          => PushService::getUserDevices($conn, $userId),
        'is_management'    => PushService::isManagementRole($role),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    pushApiRespond(['ok' => false, 'message' => 'POST required for this action.'], 405);
}

if ($action === 'subscribe') {
    $sub = $jsonBody['subscription'] ?? $jsonBody;
    if (!is_array($sub)) {
        pushApiRespond(['ok' => false, 'message' => 'Invalid subscription payload.'], 400);
    }
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    $isStandalone = !empty($jsonBody['is_standalone']);
    $deviceLabel = trim((string)($jsonBody['device_label'] ?? ''));
    if ($deviceLabel === '') {
        $deviceLabel = PushService::detectDeviceLabel($ua, $isStandalone);
    }

    $res = PushService::saveSubscription($conn, $userId, $role, $sub, $deviceLabel, $ua);
    if (!$res['ok']) {
        pushApiRespond($res, 400);
    }

    pushApiRespond([
        'ok'          => true,
        'message'     => $res['message'],
        'preferences' => PushService::getUserPreferences($conn, $userId, $role),
        'devices'     => PushService::getUserDevices($conn, $userId),
    ]);
}

if ($action === 'unsubscribe') {
    $endpoint = trim((string)($jsonBody['endpoint'] ?? $_POST['endpoint'] ?? ''));
    if ($endpoint === '') {
        pushApiRespond(['ok' => false, 'message' => 'Endpoint is required.'], 400);
    }
    PushService::removeSubscription($conn, $userId, $endpoint);
    pushApiRespond([
        'ok'      => true,
        'message' => 'Push notifications disabled on this device.',
        'devices' => PushService::getUserDevices($conn, $userId),
    ]);
}

if ($action === 'remove_device') {
    $subId = (int)($jsonBody['id'] ?? $_POST['id'] ?? 0);
    if ($subId <= 0) {
        pushApiRespond(['ok' => false, 'message' => 'Invalid device ID.'], 400);
    }
    PushService::removeSubscriptionById($conn, $userId, $subId);
    pushApiRespond([
        'ok'      => true,
        'message' => 'Device removed.',
        'devices' => PushService::getUserDevices($conn, $userId),
    ]);
}

if ($action === 'save_preferences') {
    $prefsInput = is_array($jsonBody['preferences'] ?? null) ? $jsonBody['preferences'] : $jsonBody;
    $res = PushService::saveUserPreferences($conn, $userId, $role, $prefsInput);
    pushApiRespond($res, $res['ok'] ? 200 : 400);
}

if ($action === 'test_push') {
    $devices = PushService::getUserDevices($conn, $userId);
    if (empty($devices)) {
        pushApiRespond([
            'ok'      => false,
            'message' => 'No active devices registered yet. Enable push notifications on this device first.',
        ], 400);
    }

    $delivery = PushService::sendTestPush($conn, $userId, $role, $name);
    pushApiRespond([
        'ok'       => $delivery['sent'] > 0,
        'message'  => $delivery['sent'] > 0
            ? "Test notification delivered to {$delivery['sent']} device(s)."
            : 'Could not deliver test notification. Check device notification permissions.',
        'delivery' => $delivery,
        'devices'  => PushService::getUserDevices($conn, $userId),
    ]);
}

if ($action === 'send_dpr_reminder') {
    if (!PushService::isManagementRole($role)) {
        pushApiRespond(['ok' => false, 'message' => 'Only managers/admins can trigger team DPR reminders.'], 403);
    }
    ensure_dpr_schema($conn);
    $today = date('Y-m-d');
    $rolesSql = "'" . implode("','", PushService::ELIGIBLE_ROLES) . "'";

    // Find active staff who haven't submitted today's DPR yet
    $sql = "
        SELECT u.user_id
        FROM users u
        LEFT JOIN daily_progress_reports d
               ON d.user_id = u.user_id AND d.report_date = ?
        WHERE d.id IS NULL
          AND LOWER(u.role) IN ({$rolesSql})
          AND (u.status IS NULL OR LOWER(u.status) = 'active')
    ";
    $stmt = $conn->prepare($sql);
    $pendingIds = [];
    if ($stmt) {
        $stmt->bind_param('s', $today);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $pendingIds[] = (int)$r['user_id'];
        }
        $stmt->close();
    }

    if (empty($pendingIds)) {
        pushApiRespond(['ok' => true, 'message' => 'Everyone has already submitted today\'s DPR!', 'sent' => 0, 'pending_users' => 0]);
    }

    $delivery = PushService::sendToUsers(
        $conn,
        $pendingIds,
        'dpr_reminders',
        'Daily Progress Report Reminder',
        'Please submit your DPR for ' . date('M j, Y') . ' before signing off.',
        'admin/dpr.php',
        ['tag' => 'dpr-reminder-' . $today, 'urgency' => 'high']
    );

    pushApiRespond([
        'ok'            => true,
        'pending_users' => count($pendingIds),
        'sent'          => $delivery['sent'],
        'message'       => "DPR reminder sent to {$delivery['sent']} active device(s) across " . count($pendingIds) . " pending staff member(s).",
    ]);
}

pushApiRespond(['ok' => false, 'message' => 'Unknown action.'], 400);
