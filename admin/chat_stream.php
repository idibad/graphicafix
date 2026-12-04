<?php
/**
 * admin/chat_stream.php
 * Hostinger & XAMPP-safe short-cycle Server-Sent Events (SSE) stream for Real-Time Team Chat.
 *
 * Key safeguards:
 * 1. Immediately calls session_write_close() after auth so other dashboard tabs never stall.
 * 2. Runs a bounded ~20s loop and closes cleanly so EventSource reconnects automatically with Last-Event-ID.
 * 3. Emits chat events and typing changes with sub-second responsiveness.
 */

require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/chat/ChatService.php';

if (empty($_SESSION['user_id']) || empty($_SESSION['username'])) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'message' => 'Unauthorized']);
    exit;
}

$userId = (int)$_SESSION['user_id'];
$role   = strtolower(trim((string)($_SESSION['role'] ?? '')));

if (!ChatService::isInternalStaffRole($role)) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'message' => 'Forbidden']);
    exit;
}

// CRITICAL: Release PHP session file lock immediately so concurrent dashboard tabs do not block!
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

if (!$conn || !($conn instanceof mysqli)) {
    http_response_code(500);
    exit;
}

ensure_chat_schema($conn);

// Prepare streaming headers
@ini_set('output_buffering', 'off');
@ini_set('zlib.output_compression', '0');
@set_time_limit(30);
ignore_user_abort(false);

while (ob_get_level() > 0) {
    @ob_end_flush();
}

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Connection: keep-alive');
header('X-Accel-Buffering: no'); // Disable Nginx/LiteSpeed proxy buffering where supported

$lastEventId = 0;
if (!empty($_SERVER['HTTP_LAST_EVENT_ID'])) {
    $lastEventId = (int)$_SERVER['HTTP_LAST_EVENT_ID'];
} elseif (!empty($_GET['since_event_id'])) {
    $lastEventId = (int)$_GET['since_event_id'];
} else {
    $lastEventId = ChatBroadcaster::getLatestEventId($conn);
}

// Tell browser to reconnect quickly (1.5s) after clean chunk close
echo "retry: 1500\n\n";
@flush();

$startedAt   = microtime(true);
$maxSeconds  = 20.0;
$convIds     = ChatService::getUserConversationIds($conn, $userId);
$lastTypHash = '';
$tick        = 0;

// Refresh presence once on stream connect
ChatService::updatePresence($conn, $userId);

while ((microtime(true) - $startedAt) < $maxSeconds) {
    if (connection_aborted()) {
        break;
    }

    $tick++;

    // Refresh membership list every ~6 ticks (~5s) in case user was added to a new DM/channel
    if ($tick % 6 === 0) {
        $convIds = ChatService::getUserConversationIds($conn, $userId);
    }

    $events = ChatBroadcaster::fetchEventsSince($conn, $lastEventId, $convIds, 40);
    if (!empty($events)) {
        foreach ($events as $ev) {
            $lastEventId = max($lastEventId, (int)$ev['id']);

            // If a new conversation was created that includes this user, refresh convIds immediately
            if ($ev['event_type'] === 'conversation_created') {
                $mIds = $ev['payload']['member_ids'] ?? [];
                if (is_array($mIds) && in_array($userId, array_map('intval', $mIds), true)) {
                    $convIds = ChatService::getUserConversationIds($conn, $userId);
                } elseif (!empty($ev['payload']['is_private'])) {
                    continue; // Do not leak private channel creation to non-members
                }
            }

            $json = json_encode($ev, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            echo "id: {$ev['id']}\n";
            echo "event: chat_event\n";
            echo "data: {$json}\n\n";
        }
        @flush();
    }

    // Check typing indicators every 2nd tick (~1.6s) and emit only on change
    if ($tick % 2 === 0) {
        $typers = ChatService::getActiveTypers($conn, $convIds, $userId);
        $typHash = md5(json_encode($typers));
        if ($typHash !== $lastTypHash) {
            $lastTypHash = $typHash;
            $tJson = json_encode(['typers' => $typers], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            echo "event: typing\n";
            echo "data: {$tJson}\n\n";
            @flush();
        }
    }

    // Keepalive comment every ~10 ticks (~8s)
    if ($tick % 10 === 0) {
        echo ": keepalive\n\n";
        @flush();
    }

    usleep(800000); // 0.8s cadence
}

// Graceful chunk end; EventSource automatically reconnects with Last-Event-ID
echo "event: stream_end\n";
echo "data: {\"last_event_id\":{$lastEventId}}\n\n";
@flush();
exit;
