<?php
/**
 * core/chat/ChatBroadcaster.php
 * Pluggable real-time event broadcaster for Graphicafix Team Chat.
 *
 * Drivers:
 * - sse (default): Writes lightweight events to `chat_events`, streamed via `admin/chat_stream.php`
 * - poll: Same `chat_events` cursor store, consumed via `admin/chat_api.php?action=sync`
 * - pusher (optional): Additionally triggers Pusher/Soketi REST API when CHAT_DRIVER=pusher
 */

class ChatBroadcaster {
    public static function getDriver(): string {
        $driver = strtolower(trim((string)($_ENV['CHAT_DRIVER'] ?? getenv('CHAT_DRIVER') ?: 'sse')));
        return in_array($driver, ['sse', 'poll', 'pusher'], true) ? $driver : 'sse';
    }

    /**
     * Publishes an event to the event log (and optional external WebSocket broker).
     */
    public static function publish(
        mysqli $conn,
        int $conversationId,
        string $eventType,
        int $actorId,
        array $payload = []
    ): int {
        $eventId = 0;
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            $json = '{}';
        }

        $stmt = $conn->prepare("
            INSERT INTO `chat_events` (`conversation_id`, `event_type`, `actor_id`, `payload_json`)
            VALUES (?, ?, ?, ?)
        ");
        if ($stmt) {
            $stmt->bind_param('isis', $conversationId, $eventType, $actorId, $json);
            if ($stmt->execute()) {
                $eventId = (int)$stmt->insert_id;
            }
            $stmt->close();
        }

        // Probabilistic cleanup (~1% of writes) to keep chat_events compact (retain 24h)
        if ($eventId > 0 && ($eventId % 100 === 0)) {
            @$conn->query("DELETE FROM `chat_events` WHERE `created_at` < (NOW() - INTERVAL 24 HOUR) LIMIT 500");
        }

        // Optional Pusher / Soketi push if configured
        if (self::getDriver() === 'pusher' && $eventId > 0) {
            self::triggerPusher($conversationId, $eventType, array_merge($payload, [
                'event_id' => $eventId,
                'actor_id' => $actorId,
            ]));
        }

        return $eventId;
    }

    /**
     * Returns the latest event ID currently stored in chat_events.
     */
    public static function getLatestEventId(mysqli $conn): int {
        $res = @$conn->query("SELECT COALESCE(MAX(id), 0) AS max_id FROM `chat_events`");
        if ($res && $row = $res->fetch_assoc()) {
            return (int)$row['max_id'];
        }
        return 0;
    }

    /**
     * Fetches events after $sinceId for conversations the user belongs to (plus global presence/conv events).
     */
    public static function fetchEventsSince(
        mysqli $conn,
        int $sinceId,
        array $conversationIds,
        int $limit = 60
    ): array {
        $limit = max(1, min(100, $limit));
        $ids = array_values(array_unique(array_filter(array_map('intval', $conversationIds), static fn($v) => $v > 0)));
        $ids[] = 0; // Global events (e.g. new channel / member added)

        $inClause = implode(',', $ids);
        $sql = "
            SELECT `id`, `conversation_id`, `event_type`, `actor_id`, `payload_json`, `created_at`
            FROM `chat_events`
            WHERE `id` > ?
              AND `conversation_id` IN ({$inClause})
            ORDER BY `id` ASC
            LIMIT {$limit}
        ";

        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('i', $sinceId);
        $stmt->execute();
        $res = $stmt->get_result();

        $events = [];
        while ($row = $res->fetch_assoc()) {
            $decoded = json_decode((string)($row['payload_json'] ?? '{}'), true);
            $events[] = [
                'id'              => (int)$row['id'],
                'conversation_id' => (int)$row['conversation_id'],
                'event_type'      => (string)$row['event_type'],
                'actor_id'        => (int)$row['actor_id'],
                'payload'         => is_array($decoded) ? $decoded : [],
                'created_at'      => (string)$row['created_at'],
            ];
        }
        $stmt->close();
        return $events;
    }

    /**
     * Optional Pusher / Soketi HTTP REST trigger (zero Composer dependency required).
     */
    private static function triggerPusher(int $conversationId, string $eventType, array $data): void {
        $appId   = trim((string)($_ENV['PUSHER_APP_ID'] ?? getenv('PUSHER_APP_ID') ?: ''));
        $key     = trim((string)($_ENV['PUSHER_APP_KEY'] ?? getenv('PUSHER_APP_KEY') ?: ''));
        $secret  = trim((string)($_ENV['PUSHER_APP_SECRET'] ?? getenv('PUSHER_APP_SECRET') ?: ''));
        $cluster = trim((string)($_ENV['PUSHER_APP_CLUSTER'] ?? getenv('PUSHER_APP_CLUSTER') ?: 'mt1'));
        $host    = trim((string)($_ENV['PUSHER_HOST'] ?? getenv('PUSHER_HOST') ?: "api-{$cluster}.pusher.com"));
        $scheme  = trim((string)($_ENV['PUSHER_SCHEME'] ?? getenv('PUSHER_SCHEME') ?: 'https'));

        if ($appId === '' || $key === '' || $secret === '') {
            return;
        }

        $channel = $conversationId > 0 ? "private-chat-{$conversationId}" : 'private-chat-global';
        $body = json_encode([
            'name'     => $eventType,
            'channels' => [$channel],
            'data'     => json_encode($data, JSON_UNESCAPED_UNICODE),
        ]);
        if ($body === false) {
            return;
        }

        $path = "/apps/{$appId}/events";
        $params = [
            'auth_key'       => $key,
            'auth_timestamp' => (string)time(),
            'auth_version'   => '1.0',
            'body_md5'       => md5($body),
        ];
        ksort($params);
        $queryStr = http_build_query($params);
        $sig = hash_hmac('sha256', "POST\n{$path}\n{$queryStr}", $secret);
        $url = "{$scheme}://{$host}{$path}?{$queryStr}&auth_signature={$sig}";

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 2,
            ]);
            @curl_exec($ch);
            @curl_close($ch);
        }
    }
}
