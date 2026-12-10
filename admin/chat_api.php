<?php
/**
 * admin/chat_api.php
 * Unified JSON API for Graphicafix Real-Time Team Chat.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/chat/ChatService.php';

function chatJson(array $payload, int $statusCode = 200): void {
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ── 1. Authentication & Internal Staff RBAC Gate ──────────────────────────────
if (empty($_SESSION['user_id']) || empty($_SESSION['username'])) {
    chatJson(['ok' => false, 'message' => 'Authentication required.'], 401);
}

$userId = (int)$_SESSION['user_id'];
$role   = strtolower(trim((string)($_SESSION['role'] ?? '')));

if ($role === '' && $conn instanceof mysqli) {
    $rStmt = $conn->prepare("SELECT role, name FROM users WHERE user_id = ? LIMIT 1");
    if ($rStmt) {
        $rStmt->bind_param('i', $userId);
        $rStmt->execute();
        if ($uRow = $rStmt->get_result()->fetch_assoc()) {
            $role = strtolower(trim((string)$uRow['role']));
            $_SESSION['role'] = $role;
            if (!empty($uRow['name'])) {
                $_SESSION['name'] = $uRow['name'];
            }
        }
        $rStmt->close();
    }
}

if (!ChatService::isInternalStaffRole($role) || (function_exists('gfx_has_module_access') && !gfx_has_module_access($role, 'team_chat'))) {
    chatJson(['ok' => false, 'message' => 'Access denied. Team Chat access is disabled for your account.'], 403);
}

if (!$conn || !($conn instanceof mysqli)) {
    chatJson(['ok' => false, 'message' => 'Database connection unavailable.'], 500);
}

ensure_chat_schema($conn);
ChatService::ensureUserInDefaultChannels($conn, $userId, $role);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken    = (string)$_SESSION['csrf_token'];
$isSuperAdmin = ChatService::isSuperAdminRole($role);
$action       = trim((string)($_REQUEST['action'] ?? ''));

// CRITICAL: Release PHP's file-based session lock immediately after auth & session bootstrap!
// Prevents background chat polling or AJAX calls from ever blocking dashboard page navigation.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// Parse JSON body if sent as application/json
$jsonBody = [];
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && stripos($contentType, 'application/json') !== false) {
    $raw = file_get_contents('php://input');
    $decoded = json_decode($raw ?: '{}', true);
    if (is_array($decoded)) {
        $jsonBody = $decoded;
        if ($action === '' && !empty($decoded['action'])) {
            $action = trim((string)$decoded['action']);
        }
    }
}

$input = array_merge($_GET, $_POST, $jsonBody);

// ── 2. CSRF Verification on Mutating Requests ─────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $providedCsrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($input['csrf_token'] ?? '');
    if (!is_string($providedCsrf) || !hash_equals($csrfToken, $providedCsrf)) {
        chatJson(['ok' => false, 'message' => 'Invalid or expired security token. Please refresh the page.'], 403);
    }
}

// Helper to normalize $_FILES['files'] into a flat array
function normalizeUploadedFiles(string $field = 'files'): array {
    if (empty($_FILES[$field])) {
        return [];
    }
    $f = $_FILES[$field];
    if (!is_array($f['name'])) {
        return [$f];
    }
    $out = [];
    $count = count($f['name']);
    for ($i = 0; $i < $count; $i++) {
        $out[] = [
            'name'     => $f['name'][$i] ?? '',
            'type'     => $f['type'][$i] ?? '',
            'tmp_name' => $f['tmp_name'][$i] ?? '',
            'error'    => $f['error'][$i] ?? UPLOAD_ERR_NO_FILE,
            'size'     => $f['size'][$i] ?? 0,
        ];
    }
    return $out;
}

// ── 3. Route Actions ──────────────────────────────────────────────────────────
switch ($action) {
    case 'init': {
        ChatService::updatePresence($conn, $userId);
        $conversations = ChatService::getUserConversations($conn, $userId, $role);
        $users         = ChatService::getStaffDirectory($conn, 0);
        $browseable    = ChatService::getBrowseablePublicChannels($conn, $userId);
        $latestEventId = ChatBroadcaster::getLatestEventId($conn);

        $mePresence = 'online';
        $meCustomStatus = '';
        $meRoleLabel = null;
        $meAvatar = null;
        foreach ($users as $u) {
            if ($u['user_id'] === $userId) {
                $mePresence = $u['presence'];
                $meCustomStatus = $u['custom_status'];
                $meRoleLabel = !empty($u['role_label']) ? (string)$u['role_label'] : null;
                $meAvatar = !empty($u['avatar']) ? (string)$u['avatar'] : null;
                break;
            }
        }
        if ($meRoleLabel === null) {
            $meRoleLabel = ChatService::resolveRoleLabelByUserId($conn, $userId, $role);
        }

        $totalUnread = 0;
        foreach ($conversations as $c) {
            if ($c['notify_level'] !== 'muted') {
                $totalUnread += $c['unread_count'];
            }
        }

        chatJson([
            'ok'            => true,
            'csrf_token'    => $_SESSION['csrf_token'],
            'driver'        => ChatBroadcaster::getDriver(),
            'latest_event'  => $latestEventId,
            'total_unread'  => $totalUnread,
            'me'            => [
                'user_id'       => $userId,
                'name'          => (string)($_SESSION['name'] ?? $_SESSION['username']),
                'username'      => (string)$_SESSION['username'],
                'role'          => $role,
                'role_label'    => $meRoleLabel,
                'avatar'        => $meAvatar,
                'is_superadmin' => $isSuperAdmin,
                'presence'      => $mePresence,
                'custom_status' => $meCustomStatus,
            ],
            'conversations' => $conversations,
            'users'         => $users,
            'browseable'    => $browseable,
            'reactions'     => ChatService::ALLOWED_REACTIONS,
        ]);
    }

    case 'unread_summary': {
        ChatService::updatePresence($conn, $userId);
        $conversations = ChatService::getUserConversations($conn, $userId, $role);
        $totalUnread = 0;
        foreach ($conversations as $c) {
            if ($c['notify_level'] !== 'muted') {
                $totalUnread += $c['unread_count'];
            }
        }
        $latestEventId = ChatBroadcaster::getLatestEventId($conn);
        chatJson([
            'ok'            => true,
            'csrf_token'    => $_SESSION['csrf_token'],
            'total_unread'  => $totalUnread,
            'latest_event'  => $latestEventId,
            'conversations' => array_slice($conversations, 0, 20),
        ]);
    }

    case 'sync': {
        $sinceEventId = (int)($input['since_event_id'] ?? 0);
        if (array_key_exists('active_conv_id', $input)) {
            ChatService::touchActiveConversation($conn, $userId, (int)$input['active_conv_id']);
        }
        $convIds = ChatService::getUserConversationIds($conn, $userId);
        $events = ChatBroadcaster::fetchEventsSince($conn, $sinceEventId, $convIds, 60);
        $latestEventId = $sinceEventId;
        foreach ($events as $ev) {
            if ($ev['id'] > $latestEventId) {
                $latestEventId = $ev['id'];
            }
        }
        if ($latestEventId === 0) {
            $latestEventId = ChatBroadcaster::getLatestEventId($conn);
        }

        $typers = ChatService::getActiveTypers($conn, $convIds, $userId);
        $presenceList = [];
        $includePresence = !empty($input['include_presence']);
        if ($includePresence) {
            ChatService::updatePresence($conn, $userId);
            $users = ChatService::getStaffDirectory($conn, 0);
            foreach ($users as $u) {
                $presenceList[$u['user_id']] = [
                    'presence'         => $u['presence'],
                    'custom_status'    => $u['custom_status'],
                    'attendance_badge' => $u['attendance_badge'],
                ];
            }
        }

        $totalUnread = ChatService::getTotalUnreadCount($conn, $userId, $role);

        chatJson([
            'ok'           => true,
            'latest_event' => $latestEventId,
            'events'       => $events,
            'typers'       => $typers,
            'presence'     => $presenceList,
            'total_unread' => $totalUnread,
        ]);
    }

    case 'list_users': {
        chatJson(['ok' => true, 'users' => ChatService::getStaffDirectory($conn, 0)]);
    }

    case 'list_projects': {
        chatJson(['ok' => true, 'projects' => ChatService::getActiveProjects($conn)]);
    }

    case 'browse_channels': {
        chatJson(['ok' => true, 'channels' => ChatService::getBrowseablePublicChannels($conn, $userId)]);
    }

    case 'get_messages': {
        $convId   = (int)($input['conversation_id'] ?? 0);
        $beforeId = (int)($input['before_id'] ?? 0);
        $afterId  = (int)($input['after_id'] ?? 0);
        $limit    = (int)($input['limit'] ?? 50);

        if ($convId <= 0) {
            chatJson(['ok' => false, 'message' => 'Invalid conversation ID.'], 400);
        }
        $membership = ChatService::getMembership($conn, $convId, $userId);
        if (!$membership) {
            chatJson(['ok' => false, 'message' => 'You do not have access to this conversation.'], 403);
        }

        if (!empty($input['active_conv_id'])) {
            ChatService::touchActiveConversation($conn, $userId, $convId);
        }

        $messages = ChatService::getMessages($conn, $convId, $userId, $beforeId, $afterId, $limit);

        // Include counterpart last_read_message_id for 1-on-1 DMs (Seen indicator)
        $otherReadId = 0;
        if ($membership['type'] === 'dm') {
            $oStmt = $conn->prepare("SELECT last_read_message_id FROM `chat_members` WHERE conversation_id = ? AND user_id <> ? LIMIT 1");
            if ($oStmt) {
                $oStmt->bind_param('ii', $convId, $userId);
                $oStmt->execute();
                if ($or = $oStmt->get_result()->fetch_assoc()) {
                    $otherReadId = (int)$or['last_read_message_id'];
                }
                $oStmt->close();
            }
        }

        chatJson([
            'ok'                 => true,
            'conversation_id'    => $convId,
            'messages'           => $messages,
            'has_more'           => count($messages) >= $limit,
            'my_last_read_id'    => (int)$membership['last_read_message_id'],
            'other_last_read_id' => $otherReadId,
        ]);
    }

    case 'send_message': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            chatJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $convId    = (int)($input['conversation_id'] ?? 0);
        $body      = (string)($input['body'] ?? '');
        $replyToId = !empty($input['reply_to_id']) ? (int)$input['reply_to_id'] : null;
        $files     = normalizeUploadedFiles('files');

        if ($convId <= 0) {
            chatJson(['ok' => false, 'message' => 'Conversation ID required.'], 400);
        }

        $res = ChatService::sendMessage($conn, $convId, $userId, $role, $body, $replyToId, $files);
        $code = $res['ok'] ? 200 : ($res['code'] ?? 400);
        unset($res['code']);
        chatJson($res, $code);
    }

    case 'edit_message': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            chatJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $msgId = (int)($input['message_id'] ?? 0);
        $body  = (string)($input['body'] ?? '');
        $res = ChatService::editMessage($conn, $msgId, $userId, $body);
        chatJson($res, $res['ok'] ? 200 : 400);
    }

    case 'delete_message': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            chatJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $msgId = (int)($input['message_id'] ?? 0);
        $res = ChatService::deleteMessage($conn, $msgId, $userId, $role);
        chatJson($res, $res['ok'] ? 200 : 403);
    }

    case 'toggle_pin_message': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            chatJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $msgId = (int)($input['message_id'] ?? 0);
        $res = ChatService::togglePinMessage($conn, $msgId, $userId);
        chatJson($res, $res['ok'] ? 200 : 400);
    }

    case 'toggle_reaction': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            chatJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $msgId = (int)($input['message_id'] ?? 0);
        $emoji = (string)($input['emoji'] ?? '');
        $res = ChatService::toggleReaction($conn, $msgId, $userId, $emoji);
        chatJson($res, $res['ok'] ? 200 : 400);
    }

    case 'mark_read': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            chatJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $convId = (int)($input['conversation_id'] ?? 0);
        $lastId = (int)($input['last_message_id'] ?? 0);
        $res = ChatService::markRead($conn, $convId, $userId, $lastId);
        $res['total_unread'] = ChatService::getTotalUnreadCount($conn, $userId, $role);
        chatJson($res, $res['ok'] ? 200 : 400);
    }

    case 'create_channel': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            chatJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $name        = (string)($input['name'] ?? '');
        $description = (string)($input['description'] ?? '');
        $isPrivate   = !empty($input['is_private']);
        $isReadonly  = !empty($input['is_readonly']);
        $projectId   = !empty($input['project_id']) ? (int)$input['project_id'] : null;
        $memberIds   = is_array($input['member_ids'] ?? null) ? $input['member_ids'] : [];

        $res = ChatService::createChannel($conn, $userId, $role, $name, $description, $isPrivate, $memberIds, $projectId, $isReadonly);
        if ($res['ok']) {
            $res['conversations'] = ChatService::getUserConversations($conn, $userId, $role);
        }
        chatJson($res, $res['ok'] ? 200 : 400);
    }

    case 'join_channel': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            chatJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $convId = (int)($input['conversation_id'] ?? 0);
        $cStmt = $conn->prepare("SELECT id, name, is_private, is_archived, type FROM `chat_conversations` WHERE id = ? LIMIT 1");
        $cStmt->bind_param('i', $convId);
        $cStmt->execute();
        $conv = $cStmt->get_result()->fetch_assoc();
        $cStmt->close();

        if (!$conv || !empty($conv['is_archived']) || !empty($conv['is_private']) || !in_array($conv['type'], ['channel', 'project'], true)) {
            chatJson(['ok' => false, 'message' => 'Channel is private or unavailable.'], 403);
        }

        $ins = $conn->prepare("INSERT IGNORE INTO `chat_members` (`conversation_id`, `user_id`, `member_role`) VALUES (?, ?, 'member')");
        $ins->bind_param('ii', $convId, $userId);
        $ins->execute();
        $ins->close();

        $myName = $_SESSION['name'] ?? $_SESSION['username'];
        ChatService::insertSystemMessage($conn, $convId, $userId, "{$myName} joined the channel.");
        ChatBroadcaster::publish($conn, $convId, 'members_updated', $userId, ['conversation_id' => $convId]);

        chatJson([
            'ok'            => true,
            'conversation_id' => $convId,
            'conversations' => ChatService::getUserConversations($conn, $userId, $role),
            'browseable'    => ChatService::getBrowseablePublicChannels($conn, $userId),
        ]);
    }

    case 'leave_channel': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            chatJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $convId = (int)($input['conversation_id'] ?? 0);
        $membership = ChatService::getMembership($conn, $convId, $userId);
        if (!$membership) {
            chatJson(['ok' => false, 'message' => 'Not a member.'], 404);
        }
        if (!empty($membership['is_default'])) {
            chatJson(['ok' => false, 'message' => 'You cannot leave a default company channel.'], 400);
        }
        if ($membership['type'] === 'dm') {
            chatJson(['ok' => false, 'message' => 'Direct messages cannot be left.'], 400);
        }

        $del = $conn->prepare("DELETE FROM `chat_members` WHERE conversation_id = ? AND user_id = ?");
        $del->bind_param('ii', $convId, $userId);
        $del->execute();
        $del->close();

        $myName = $_SESSION['name'] ?? $_SESSION['username'];
        ChatService::insertSystemMessage($conn, $convId, $userId, "{$myName} left the conversation.");
        ChatBroadcaster::publish($conn, $convId, 'members_updated', $userId, ['conversation_id' => $convId]);

        chatJson([
            'ok'            => true,
            'conversations' => ChatService::getUserConversations($conn, $userId, $role),
            'browseable'    => ChatService::getBrowseablePublicChannels($conn, $userId),
        ]);
    }

    case 'delete_conversation': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            chatJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $convId = (int)($input['conversation_id'] ?? 0);
        $res = ChatService::deleteConversation($conn, $convId, $userId, $role);
        if ($res['ok']) {
            $res['conversations'] = ChatService::getUserConversations($conn, $userId, $role);
            $res['browseable']    = ChatService::getBrowseablePublicChannels($conn, $userId);
            $res['total_unread']  = ChatService::getTotalUnreadCount($conn, $userId, $role);
        }
        chatJson($res, $res['ok'] ? 200 : 403);
    }

    case 'start_dm': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            chatJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $targetId = (int)($input['target_user_id'] ?? 0);
        $res = ChatService::startDirectMessage($conn, $userId, $targetId);
        if ($res['ok']) {
            $res['conversations'] = ChatService::getUserConversations($conn, $userId, $role);
        }
        chatJson($res, $res['ok'] ? 200 : 400);
    }

    case 'create_group': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            chatJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $name      = (string)($input['name'] ?? '');
        $memberIds = is_array($input['member_ids'] ?? null) ? $input['member_ids'] : [];
        $res = ChatService::createGroupChat($conn, $userId, $name, $memberIds);
        if ($res['ok']) {
            $res['conversations'] = ChatService::getUserConversations($conn, $userId, $role);
        }
        chatJson($res, $res['ok'] ? 200 : 400);
    }

    case 'add_members': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            chatJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $convId    = (int)($input['conversation_id'] ?? 0);
        $memberIds = is_array($input['member_ids'] ?? null) ? $input['member_ids'] : [];
        $membership = ChatService::getMembership($conn, $convId, $userId);
        if (!$membership || $membership['type'] === 'dm') {
            chatJson(['ok' => false, 'message' => 'Cannot add members to this conversation.'], 403);
        }
        $canManage = $isSuperAdmin || in_array($membership['member_role'], ['owner', 'admin'], true) || !$membership['is_private'];
        if (!$canManage) {
            chatJson(['ok' => false, 'message' => 'Only channel owners or admins can add members.'], 403);
        }

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $memberIds), static fn($v) => $v > 0)));
        if (empty($cleanIds)) {
            chatJson(['ok' => false, 'message' => 'Select at least one member.'], 400);
        }

        $ins = $conn->prepare("INSERT IGNORE INTO `chat_members` (`conversation_id`, `user_id`, `member_role`) VALUES (?, ?, 'member')");
        $added = 0;
        foreach ($cleanIds as $uid) {
            $ins->bind_param('ii', $convId, $uid);
            $ins->execute();
            if ($ins->affected_rows > 0) {
                $added++;
            }
        }
        $ins->close();

        if ($added > 0) {
            $myName = $_SESSION['name'] ?? $_SESSION['username'];
            ChatService::insertSystemMessage($conn, $convId, $userId, "{$myName} added {$added} member" . ($added > 1 ? 's' : '') . ".");
            ChatBroadcaster::publish($conn, 0, 'conversation_created', $userId, [
                'conversation_id' => $convId,
                'member_ids'      => $cleanIds,
            ]);
            ChatBroadcaster::publish($conn, $convId, 'members_updated', $userId, ['conversation_id' => $convId]);
        }

        chatJson(['ok' => true, 'added' => $added]);
    }

    case 'remove_member': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            chatJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $convId   = (int)($input['conversation_id'] ?? 0);
        $targetId = (int)($input['user_id'] ?? 0);
        if ($targetId <= 0 || $targetId === $userId) {
            chatJson(['ok' => false, 'message' => 'Invalid member selected.'], 400);
        }
        $membership = ChatService::getMembership($conn, $convId, $userId);
        if (!$membership || $membership['type'] === 'dm' || !empty($membership['is_default'])) {
            chatJson(['ok' => false, 'message' => 'Cannot remove members from this conversation.'], 403);
        }
        $isCreator = ((int)($membership['created_by'] ?? 0) === $userId);
        $canManage = $isSuperAdmin || $isCreator || in_array($membership['member_role'], ['owner', 'admin'], true);
        if (!$canManage) {
            chatJson(['ok' => false, 'message' => 'Only group/channel admins or owners can remove members.'], 403);
        }

        // Fetch target name for the centered system notice
        $targetName = 'a member';
        $tStmt = $conn->prepare("SELECT name, username FROM `users` WHERE user_id = ? LIMIT 1");
        if ($tStmt) {
            $tStmt->bind_param('i', $targetId);
            $tStmt->execute();
            if ($tRow = $tStmt->get_result()->fetch_assoc()) {
                $targetName = trim((string)($tRow['name'] ?: $tRow['username'])) ?: 'a member';
            }
            $tStmt->close();
        }

        $del = $conn->prepare("DELETE FROM `chat_members` WHERE conversation_id = ? AND user_id = ?");
        $del->bind_param('ii', $convId, $targetId);
        $del->execute();
        $affected = $del->affected_rows;
        $del->close();

        if ($affected > 0) {
            $myName = trim((string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'Someone'));
            $kind = $membership['type'] === 'group' ? 'group' : 'channel';
            $sysMsgId = ChatService::insertSystemMessage($conn, $convId, $userId, "{$myName} removed {$targetName} from the {$kind}.");
            if ($sysMsgId > 0) {
                $sysHydrated = ChatService::getMessageById($conn, $sysMsgId, $userId);
                if ($sysHydrated) {
                    ChatBroadcaster::publish($conn, $convId, 'message_new', $userId, ['message' => $sysHydrated]);
                }
            }
            // Publish globally (conv 0) so the removed user's client also immediately drops the conversation
            ChatBroadcaster::publish($conn, 0, 'members_updated', $userId, [
                'conversation_id' => $convId,
                'removed_user_id' => $targetId,
            ]);
            if (function_exists('logActivity')) {
                logActivity($conn, 'chat_remove_member', "Removed {$targetName} from team chat {$kind} \"{$membership['name']}\"", 'chat_conversation', $convId);
            }
        }

        chatJson(['ok' => true, 'removed' => $affected > 0]);
    }

    case 'toggle_pin_conv': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            chatJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $convId = (int)($input['conversation_id'] ?? 0);
        $membership = ChatService::getMembership($conn, $convId, $userId);
        if (!$membership) {
            chatJson(['ok' => false, 'message' => 'Access denied.'], 403);
        }
        $newPin = ((int)$membership['is_pinned'] === 1) ? 0 : 1;
        $upd = $conn->prepare("UPDATE `chat_members` SET `is_pinned` = ? WHERE conversation_id = ? AND user_id = ?");
        $upd->bind_param('iii', $newPin, $convId, $userId);
        $upd->execute();
        $upd->close();
        chatJson(['ok' => true, 'is_pinned' => $newPin]);
    }

    case 'set_notify_level': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            chatJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $convId = (int)($input['conversation_id'] ?? 0);
        $level  = (string)($input['notify_level'] ?? 'all');
        if (!in_array($level, ['all', 'mentions', 'muted'], true)) {
            chatJson(['ok' => false, 'message' => 'Invalid notification level.'], 400);
        }
        $upd = $conn->prepare("UPDATE `chat_members` SET `notify_level` = ? WHERE conversation_id = ? AND user_id = ?");
        $upd->bind_param('sii', $level, $convId, $userId);
        $upd->execute();
        $upd->close();
        chatJson(['ok' => true, 'notify_level' => $level]);
    }

    case 'conversation_details': {
        $convId = (int)($input['conversation_id'] ?? 0);
        $res = ChatService::getConversationDetails($conn, $convId, $userId);
        chatJson($res, $res['ok'] ? 200 : 403);
    }

    case 'message_info': {
        $msgId = (int)($input['message_id'] ?? 0);
        $res = ChatService::getMessageInfo($conn, $msgId, $userId);
        chatJson($res, $res['ok'] ? 200 : 403);
    }

    case 'search_messages': {
        $q      = (string)($input['q'] ?? '');
        $convId = (int)($input['conversation_id'] ?? 0);
        $results = ChatService::searchMessages($conn, $userId, $q, $convId);
        chatJson(['ok' => true, 'results' => $results]);
    }

    case 'heartbeat': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            chatJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $status       = isset($input['status']) ? (string)$input['status'] : null;
        $customStatus = isset($input['custom_status']) ? (string)$input['custom_status'] : null;
        ChatService::updatePresence($conn, $userId, $status, $customStatus);
        chatJson(['ok' => true]);
    }

    case 'clear_active': {
        ChatService::touchActiveConversation($conn, $userId, 0);
        chatJson(['ok' => true]);
    }

    case 'typing': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            chatJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $convId   = (int)($input['conversation_id'] ?? 0);
        $isTyping = isset($input['is_typing']) ? (bool)$input['is_typing'] : true;
        if ($convId > 0 && ChatService::getMembership($conn, $convId, $userId)) {
            ChatService::setTyping($conn, $userId, $convId, $isTyping);
        }
        chatJson(['ok' => true]);
    }

    default:
        chatJson(['ok' => false, 'message' => 'Unknown chat action.'], 400);
}
