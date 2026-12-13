<?php
/**
 * core/push/PushService.php
 * Centralized Web Push Notification Service for Graphicafix Team/Admin PWA
 * Supports Android Chrome/Edge PWAs, iOS 16.4+ Home Screen PWAs, and Desktop browsers.
 */

require_once __DIR__ . '/../push_schema.php';
require_once __DIR__ . '/WebPushCrypto.php';

class PushService {
    public const ELIGIBLE_ROLES = [
        'super_admin', 'superadmin', 'admin', 'manager', 'pm', 'hrm', 'sales', 'user', 'teacher'
    ];

    public const MANAGEMENT_ROLES = [
        'super_admin', 'superadmin', 'admin', 'manager', 'pm', 'hrm', 'sales'
    ];

    public const CATEGORIES = [
        'chat_messages' => [
            'label'           => 'Team Chat Messages',
            'description'     => 'Direct messages, group chats, channel posts & @mentions',
            'icon'            => 'fas fa-comments',
            'color'           => '#024442',
            'management_only' => false,
        ],
        'task_assignments' => [
            'label'           => 'Task Assignments',
            'description'     => 'New tasks, bulk tasks & project team assignments',
            'icon'            => 'fas fa-tasks',
            'color'           => '#2563eb',
            'management_only' => false,
        ],
        'task_updates' => [
            'label'           => 'Task Updates & Deadlines',
            'description'     => 'Status changes, due date warnings, extensions & daily task roundups',
            'icon'            => 'fas fa-clock',
            'color'           => '#d97706',
            'management_only' => false,
        ],
        'announcements' => [
            'label'           => 'Announcements & Notices',
            'description'     => 'Company notices, team announcements & Member of the Month',
            'icon'            => 'fas fa-bullhorn',
            'color'           => '#7c3aed',
            'management_only' => false,
        ],
        'dpr_reminders' => [
            'label'           => 'DPR Reminders & Blockers',
            'description'     => 'Daily progress report submission reminders & critical blocker alerts',
            'icon'            => 'fas fa-calendar-check',
            'color'           => '#059669',
            'management_only' => false,
        ],
        'attendance_hr' => [
            'label'           => 'Attendance & HR Approvals',
            'description'     => 'Leave/attendance approvals and HR operational updates',
            'icon'            => 'fas fa-user-clock',
            'color'           => '#0891b2',
            'management_only' => false,
        ],
        'admin_alerts' => [
            'label'           => 'Admin & Sales Alerts',
            'description'     => 'Inbound project leads, client deliverable approvals & urgent field visits',
            'icon'            => 'fas fa-shield-alt',
            'color'           => '#dc2626',
            'management_only' => true,
        ],
        'fun_nudges' => [
            'label'           => 'Fun & Random Nudges',
            'description'     => 'Occasional silly, slightly spooky nudges & workspace feature tips',
            'icon'            => 'fas fa-ghost',
            'color'           => '#db2777',
            'management_only' => false,
        ],
    ];

    public static function isEligibleRole(string $role): bool {
        return in_array(strtolower(trim($role)), self::ELIGIBLE_ROLES, true);
    }

    public static function isManagementRole(string $role): bool {
        return in_array(strtolower(trim($role)), self::MANAGEMENT_ROLES, true);
    }

    public static function getCategoriesForRole(string $role): array {
        $isMgmt = self::isManagementRole($role);
        $out = [];
        foreach (self::CATEGORIES as $key => $meta) {
            if (!empty($meta['management_only']) && !$isMgmt) {
                continue;
            }
            $out[$key] = $meta;
        }
        return $out;
    }

    /**
     * Returns VAPID configuration from .env (priority) or auto-generated DB fallback.
     *
     * @return array{public_key: string, private_key: string, subject: string}|null
     */
    public static function getVapidConfig(mysqli $conn): ?array {
        $envPub  = trim((string)($_ENV['VAPID_PUBLIC_KEY'] ?? getenv('VAPID_PUBLIC_KEY') ?: ''));
        $envPriv = trim((string)($_ENV['VAPID_PRIVATE_KEY'] ?? getenv('VAPID_PRIVATE_KEY') ?: ''));
        $envSub  = trim((string)($_ENV['VAPID_SUBJECT'] ?? getenv('VAPID_SUBJECT') ?: 'mailto:info@graphicafix.com'));

        if ($envPub !== '' && $envPriv !== '') {
            return [
                'public_key'  => $envPub,
                'private_key' => $envPriv,
                'subject'     => $envSub ?: 'mailto:info@graphicafix.com',
            ];
        }

        ensure_push_schema($conn);

        $res = @$conn->query("SELECT public_key, private_key, subject FROM push_vapid_keys WHERE id = 1 LIMIT 1");
        if ($res && ($row = $res->fetch_assoc())) {
            if (!empty($row['public_key']) && !empty($row['private_key'])) {
                return [
                    'public_key'  => (string)$row['public_key'],
                    'private_key' => (string)$row['private_key'],
                    'subject'     => (string)($row['subject'] ?: 'mailto:info@graphicafix.com'),
                ];
            }
        }

        // Auto-bootstrap once so deployments work seamlessly even before .env is updated
        try {
            $keys = WebPushCrypto::generateVapidKeys();
            $subject = $envSub ?: 'mailto:info@graphicafix.com';
            $stmt = $conn->prepare("
                INSERT INTO push_vapid_keys (id, public_key, private_key, subject)
                VALUES (1, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    public_key = IF(public_key = '', VALUES(public_key), public_key),
                    private_key = IF(private_key = '', VALUES(private_key), private_key)
            ");
            if ($stmt) {
                $stmt->bind_param('sss', $keys['public_key'], $keys['private_key'], $subject);
                $stmt->execute();
                $stmt->close();
            }

            // Re-read in case a concurrent request inserted first
            $res2 = @$conn->query("SELECT public_key, private_key, subject FROM push_vapid_keys WHERE id = 1 LIMIT 1");
            if ($res2 && ($row2 = $res2->fetch_assoc())) {
                return [
                    'public_key'  => (string)$row2['public_key'],
                    'private_key' => (string)$row2['private_key'],
                    'subject'     => (string)($row2['subject'] ?: $subject),
                ];
            }

            return [
                'public_key'  => $keys['public_key'],
                'private_key' => $keys['private_key'],
                'subject'     => $subject,
            ];
        } catch (Throwable $e) {
            error_log('[PushService] VAPID auto-generation failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Generates a clean human-readable device label from User-Agent + standalone flag.
     */
    public static function detectDeviceLabel(string $ua, bool $isStandalone = false): string {
        $os = 'Device';
        if (stripos($ua, 'iPhone') !== false) {
            $os = 'iPhone';
        } elseif (stripos($ua, 'iPad') !== false) {
            $os = 'iPad';
        } elseif (stripos($ua, 'Android') !== false) {
            $os = 'Android';
        } elseif (stripos($ua, 'Windows') !== false) {
            $os = 'Windows';
        } elseif (stripos($ua, 'Macintosh') !== false || stripos($ua, 'Mac OS') !== false) {
            $os = 'macOS';
        } elseif (stripos($ua, 'Linux') !== false) {
            $os = 'Linux';
        }

        if ($isStandalone) {
            if ($os === 'iPhone' || $os === 'iPad') {
                return $os . ' (iOS Home Screen App)';
            }
            return $os . ' (Installed App)';
        }

        $browser = 'Browser';
        if (stripos($ua, 'Edg') !== false) {
            $browser = 'Edge';
        } elseif (stripos($ua, 'SamsungBrowser') !== false) {
            $browser = 'Samsung Internet';
        } elseif (stripos($ua, 'Firefox') !== false) {
            $browser = 'Firefox';
        } elseif (stripos($ua, 'Chrome') !== false || stripos($ua, 'CriOS') !== false) {
            $browser = 'Chrome';
        } elseif (stripos($ua, 'Safari') !== false) {
            $browser = 'Safari';
        }

        return "{$os} ({$browser})";
    }

    /**
     * Saves or refreshes a user's browser/PWA push subscription.
     */
    public static function saveSubscription(
        mysqli $conn,
        int $userId,
        string $role,
        array $subscription,
        string $deviceLabel = '',
        string $userAgent = ''
    ): array {
        if ($userId <= 0 || !self::isEligibleRole($role)) {
            return ['ok' => false, 'message' => 'Push notifications are available for internal team accounts only.'];
        }
        ensure_push_schema($conn);

        $endpoint = trim((string)($subscription['endpoint'] ?? ''));
        $p256dh   = trim((string)($subscription['keys']['p256dh'] ?? ($subscription['p256dh'] ?? '')));
        $auth     = trim((string)($subscription['keys']['auth'] ?? ($subscription['auth'] ?? '')));
        $encoding = trim((string)($subscription['contentEncoding'] ?? 'aes128gcm')) ?: 'aes128gcm';

        if ($endpoint === '' || !preg_match('#^https://#i', $endpoint)) {
            return ['ok' => false, 'message' => 'Invalid push endpoint URL.'];
        }
        if ($p256dh === '' || $auth === '') {
            return ['ok' => false, 'message' => 'Missing push encryption keys (p256dh/auth).'];
        }

        // Validate key lengths early
        $rawPub = WebPushCrypto::base64UrlDecode($p256dh);
        $rawAuth = WebPushCrypto::base64UrlDecode($auth);
        if (strlen($rawPub) !== 65 || strlen($rawAuth) !== 16) {
            return ['ok' => false, 'message' => 'Malformed push encryption keys.'];
        }

        $endpointHash = hash('sha256', $endpoint);
        $ua = substr(trim($userAgent), 0, 250);
        $label = substr(trim($deviceLabel ?: self::detectDeviceLabel($ua, false)), 0, 115);

        $stmt = $conn->prepare("
            INSERT INTO push_subscriptions
                (user_id, endpoint, endpoint_hash, p256dh, auth_token, content_encoding, device_label, user_agent, is_active, fail_count, last_used_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, 0, NOW())
            ON DUPLICATE KEY UPDATE
                user_id = VALUES(user_id),
                endpoint = VALUES(endpoint),
                p256dh = VALUES(p256dh),
                auth_token = VALUES(auth_token),
                content_encoding = VALUES(content_encoding),
                device_label = VALUES(device_label),
                user_agent = VALUES(user_agent),
                is_active = 1,
                fail_count = 0,
                last_used_at = NOW()
        ");
        if (!$stmt) {
            return ['ok' => false, 'message' => 'Database error while saving subscription.'];
        }

        $stmt->bind_param('isssssss', $userId, $endpoint, $endpointHash, $p256dh, $auth, $encoding, $label, $ua);
        $ok = $stmt->execute();
        $stmt->close();

        if (!$ok) {
            return ['ok' => false, 'message' => 'Failed to save push subscription.'];
        }

        // Ensure default preferences row exists (all features enabled by default)
        $prefStmt = $conn->prepare("INSERT IGNORE INTO push_preferences (user_id) VALUES (?)");
        if ($prefStmt) {
            $prefStmt->bind_param('i', $userId);
            $prefStmt->execute();
            $prefStmt->close();
        }

        return ['ok' => true, 'message' => 'Push notifications enabled on this device.'];
    }

    /**
     * Removes a subscription by endpoint (e.g. on toggle-off or logout).
     */
    public static function removeSubscription(mysqli $conn, int $userId, string $endpoint): bool {
        if ($userId <= 0 || trim($endpoint) === '') {
            return false;
        }
        ensure_push_schema($conn);
        $hash = hash('sha256', trim($endpoint));
        $stmt = $conn->prepare("DELETE FROM push_subscriptions WHERE user_id = ? AND endpoint_hash = ?");
        if (!$stmt) return false;
        $stmt->bind_param('is', $userId, $hash);
        $ok = $stmt->execute();
        $stmt->close();
        return $ok;
    }

    /**
     * Removes a specific saved device belonging to the user.
     */
    public static function removeSubscriptionById(mysqli $conn, int $userId, int $subId): bool {
        if ($userId <= 0 || $subId <= 0) {
            return false;
        }
        ensure_push_schema($conn);
        $stmt = $conn->prepare("DELETE FROM push_subscriptions WHERE id = ? AND user_id = ?");
        if (!$stmt) return false;
        $stmt->bind_param('ii', $subId, $userId);
        $ok = $stmt->execute();
        $stmt->close();
        return $ok;
    }

    /**
     * Returns all active push devices for a user.
     */
    public static function getUserDevices(mysqli $conn, int $userId): array {
        if ($userId <= 0) return [];
        ensure_push_schema($conn);
        $stmt = $conn->prepare("
            SELECT id, endpoint_hash, device_label, last_used_at, created_at
            FROM push_subscriptions
            WHERE user_id = ? AND is_active = 1
            ORDER BY COALESCE(last_used_at, updated_at) DESC
        ");
        if (!$stmt) return [];
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($r = $res->fetch_assoc()) {
            $rows[] = [
                'id'            => (int)$r['id'],
                'endpoint_hash' => (string)$r['endpoint_hash'],
                'device_label'  => (string)($r['device_label'] ?: 'Connected Device'),
                'last_used_at'  => $r['last_used_at'],
                'created_at'    => $r['created_at'],
            ];
        }
        $stmt->close();
        return $rows;
    }

    /**
     * Returns a user's per-feature push preferences (defaults to all enabled).
     */
    public static function getUserPreferences(mysqli $conn, int $userId, string $role = 'user'): array {
        ensure_push_schema($conn);
        $defaults = [
            'enabled'          => 1,
            'chat_messages'    => 1,
            'task_assignments' => 1,
            'task_updates'     => 1,
            'announcements'    => 1,
            'dpr_reminders'    => 1,
            'attendance_hr'    => 1,
            'admin_alerts'     => self::isManagementRole($role) ? 1 : 0,
            'fun_nudges'       => 1,
        ];

        if ($userId <= 0) return $defaults;

        $stmt = $conn->prepare("SELECT * FROM push_preferences WHERE user_id = ? LIMIT 1");
        if (!$stmt) return $defaults;
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) return $defaults;

        foreach ($defaults as $k => $v) {
            if (isset($row[$k])) {
                $defaults[$k] = (int)$row[$k] ? 1 : 0;
            }
        }
        return $defaults;
    }

    /**
     * Updates a user's per-feature push preferences.
     */
    public static function saveUserPreferences(mysqli $conn, int $userId, string $role, array $input): array {
        if ($userId <= 0 || !self::isEligibleRole($role)) {
            return ['ok' => false, 'message' => 'Unauthorized role.'];
        }
        ensure_push_schema($conn);

        $current = self::getUserPreferences($conn, $userId, $role);
        $fields = [
            'enabled',
            'chat_messages',
            'task_assignments',
            'task_updates',
            'announcements',
            'dpr_reminders',
            'attendance_hr',
            'admin_alerts',
            'fun_nudges',
        ];
        foreach ($fields as $f) {
            if (array_key_exists($f, $input)) {
                $current[$f] = !empty($input[$f]) ? 1 : 0;
            }
        }

        $stmt = $conn->prepare("
            INSERT INTO push_preferences
                (user_id, enabled, chat_messages, task_assignments, task_updates, announcements, dpr_reminders, attendance_hr, admin_alerts, fun_nudges)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                enabled = VALUES(enabled),
                chat_messages = VALUES(chat_messages),
                task_assignments = VALUES(task_assignments),
                task_updates = VALUES(task_updates),
                announcements = VALUES(announcements),
                dpr_reminders = VALUES(dpr_reminders),
                attendance_hr = VALUES(attendance_hr),
                admin_alerts = VALUES(admin_alerts),
                fun_nudges = VALUES(fun_nudges)
        ");
        if (!$stmt) {
            return ['ok' => false, 'message' => 'Database error while saving preferences.'];
        }

        $stmt->bind_param(
            'iiiiiiiiii',
            $userId,
            $current['enabled'],
            $current['chat_messages'],
            $current['task_assignments'],
            $current['task_updates'],
            $current['announcements'],
            $current['dpr_reminders'],
            $current['attendance_hr'],
            $current['admin_alerts'],
            $current['fun_nudges']
        );
        $ok = $stmt->execute();
        $stmt->close();

        return [
            'ok'          => $ok,
            'preferences' => $current,
            'message'     => $ok ? 'Notification preferences updated.' : 'Failed to update preferences.',
        ];
    }

    /**
     * Normalizes a target link to a clean path relative to site root (e.g., admin/tasks.php).
     */
    private static function normalizeTargetUrl(string $url): string {
        $url = trim($url);
        if ($url === '') {
            return 'admin/index.php';
        }
        // Keep absolute URLs if they point to our site, otherwise strip leading slash
        if (preg_match('#^https?://#i', $url)) {
            $parsed = parse_url($url);
            $path = ltrim((string)($parsed['path'] ?? 'admin/index.php'), '/');
            // Strip local /graphicafix/ prefix so SW resolves cleanly relative to its scope
            $path = preg_replace('#^graphicafix/#i', '', $path);
            $query = !empty($parsed['query']) ? ('?' . $parsed['query']) : '';
            return $path . $query;
        }
        $clean = ltrim($url, './');
        if (strpos($clean, 'admin/') !== 0 && strpos($clean, '/') === false) {
            $clean = 'admin/' . $clean;
        }
        return $clean;
    }

    /**
     * Truncates UTF-8 text cleanly for mobile push banners.
     */
    private static function truncateText(string $text, int $maxChars): string {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string)preg_replace('/\s+/', ' ', $text));
        if (function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > $maxChars) {
            return rtrim(mb_substr($text, 0, $maxChars - 1, 'UTF-8')) . '…';
        }
        if (strlen($text) > $maxChars) {
            return rtrim(substr($text, 0, $maxChars - 1)) . '…';
        }
        return $text;
    }

    /**
     * Sends a Web Push notification to specific team/admin user IDs, honoring per-feature toggles.
     *
     * @param array<int> $userIds
     * @param array{
     *   exclude_user_id?: int,
     *   tag?: string,
     *   urgency?: string,
     *   ttl?: int,
     *   data?: array,
     *   bypass_prefs?: bool
     * } $options
     */
    public static function sendToUsers(
        mysqli $conn,
        array $userIds,
        string $category,
        string $title,
        string $body,
        string $url = 'admin/index.php',
        array $options = []
    ): array {
        $result = ['sent' => 0, 'failed' => 0, 'removed' => 0, 'targets' => 0, 'details' => []];

        if (!function_exists('curl_init') || !function_exists('openssl_pkey_derive')) {
            return $result;
        }

        $excludeUid = (int)($options['exclude_user_id'] ?? 0);
        $ids = [];
        foreach ($userIds as $uid) {
            $u = (int)$uid;
            if ($u > 0 && $u !== $excludeUid) {
                $ids[$u] = $u;
            }
        }
        if (empty($ids)) {
            return $result;
        }

        // Validate category column name safely against allowlist
        $validCat = array_key_exists($category, self::CATEGORIES) ? $category : 'announcements';
        $bypassPrefs = !empty($options['bypass_prefs']);

        ensure_push_schema($conn);
        $vapid = self::getVapidConfig($conn);
        if (!$vapid) {
            return $result;
        }

        $inUsers = implode(',', array_values($ids));
        $rolesSql = "'" . implode("','", self::ELIGIBLE_ROLES) . "'";

        $prefFilter = $bypassPrefs
            ? ''
            : "AND COALESCE(p.enabled, 1) = 1 AND COALESCE(p.`{$validCat}`, 1) = 1";

        $sql = "
            SELECT s.id, s.user_id, s.endpoint, s.p256dh, s.auth_token, s.device_label
            FROM push_subscriptions s
            INNER JOIN users u ON u.user_id = s.user_id
            LEFT JOIN push_preferences p ON p.user_id = s.user_id
            WHERE s.user_id IN ({$inUsers})
              AND s.is_active = 1
              AND LOWER(u.role) IN ({$rolesSql})
              AND (u.status IS NULL OR LOWER(u.status) = 'active')
              {$prefFilter}
        ";

        $res = @$conn->query($sql);
        if (!$res || $res->num_rows === 0) {
            return $result;
        }

        $subscriptions = [];
        while ($row = $res->fetch_assoc()) {
            $subscriptions[] = $row;
        }
        $result['targets'] = count($subscriptions);

        $cleanTitle = self::truncateText($title, 85);
        $cleanBody  = self::truncateText($body, 220);
        $targetUrl  = self::normalizeTargetUrl($url);

        $payloadArr = [
            'title'    => $cleanTitle !== '' ? $cleanTitle : 'Graphicafix Workspace',
            'body'     => $cleanBody,
            'url'      => $targetUrl,
            'category' => $validCat,
            'tag'      => (string)($options['tag'] ?? ($validCat . '-' . time())),
            'ts'       => time(),
            'data'     => is_array($options['data'] ?? null) ? $options['data'] : [],
        ];

        $payloadJson = json_encode($payloadArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payloadJson === false) {
            return $result;
        }

        $ttl     = max(60, min((int)($options['ttl'] ?? 86400), 2419200));
        $urgency = in_array($options['urgency'] ?? 'normal', ['very-low', 'low', 'normal', 'high'], true)
            ? $options['urgency']
            : 'normal';

        return self::dispatchBatch($conn, $subscriptions, $payloadJson, $vapid, $ttl, $urgency);
    }

    /**
     * Broadcasts a push notification to all active internal team/admin users.
     */
    public static function sendToAllStaff(
        mysqli $conn,
        string $category,
        string $title,
        string $body,
        string $url = 'admin/index.php',
        array $options = []
    ): array {
        $rolesSql = "'" . implode("','", self::ELIGIBLE_ROLES) . "'";
        $res = @$conn->query("
            SELECT user_id FROM users
            WHERE LOWER(role) IN ({$rolesSql})
              AND (status IS NULL OR LOWER(status) = 'active')
        ");
        $ids = [];
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $ids[] = (int)$r['user_id'];
            }
        }
        return self::sendToUsers($conn, $ids, $category, $title, $body, $url, $options);
    }

    /**
     * Sends a push notification to active management/admin roles only.
     */
    public static function sendToManagement(
        mysqli $conn,
        string $category,
        string $title,
        string $body,
        string $url = 'admin/index.php',
        array $options = []
    ): array {
        $rolesSql = "'" . implode("','", self::MANAGEMENT_ROLES) . "'";
        $res = @$conn->query("
            SELECT user_id FROM users
            WHERE LOWER(role) IN ({$rolesSql})
              AND (status IS NULL OR LOWER(status) = 'active')
        ");
        $ids = [];
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $ids[] = (int)$r['user_id'];
            }
        }
        return self::sendToUsers($conn, $ids, $category, $title, $body, $url, $options);
    }

    /**
     * Sends a test push notification to all active devices of the specified user.
     */
    public static function sendTestPush(mysqli $conn, int $userId, string $role, string $userName = ''): array {
        if ($userId <= 0 || !self::isEligibleRole($role)) {
            return ['sent' => 0, 'failed' => 0, 'removed' => 0, 'targets' => 0, 'details' => []];
        }
        $greeting = $userName !== '' ? "Hi {$userName}! " : '';
        return self::sendToUsers(
            $conn,
            [$userId],
            'announcements',
            'Graphicafix Push Active',
            $greeting . 'Push notifications are working on this device.',
            'admin/index.php',
            [
                'tag'          => 'gfx-test-push-' . time(),
                'urgency'      => 'high',
                'ttl'          => 300,
                'bypass_prefs' => true,
            ]
        );
    }

    /**
     * Dispatches encrypted Web Push HTTP requests in parallel batches using curl_multi.
     */
    private static function dispatchBatch(
        mysqli $conn,
        array $subscriptions,
        string $payloadJson,
        array $vapid,
        int $ttl,
        string $urgency
    ): array {
        $summary = ['sent' => 0, 'failed' => 0, 'removed' => 0, 'targets' => count($subscriptions), 'details' => []];
        $chunkSize = 25;

        foreach (array_chunk($subscriptions, $chunkSize) as $chunk) {
            $mh = curl_multi_init();
            $handles = [];

            foreach ($chunk as $sub) {
                $subId = (int)$sub['id'];
                try {
                    $encryptedBody = WebPushCrypto::encryptPayload(
                        $payloadJson,
                        (string)$sub['p256dh'],
                        (string)$sub['auth_token']
                    );
                    $authHeader = WebPushCrypto::buildVapidAuthHeader(
                        (string)$sub['endpoint'],
                        $vapid['subject'],
                        $vapid['public_key'],
                        $vapid['private_key']
                    );
                } catch (Throwable $e) {
                    $summary['failed']++;
                    $summary['details'][] = [
                        'id'     => $subId,
                        'device' => $sub['device_label'],
                        'status' => 0,
                        'error'  => $e->getMessage(),
                    ];
                    continue;
                }

                $headers = [
                    'Authorization: ' . $authHeader,
                    'Content-Type: application/octet-stream',
                    'Content-Encoding: aes128gcm',
                    'TTL: ' . $ttl,
                    'Urgency: ' . $urgency,
                    'Content-Length: ' . strlen($encryptedBody),
                ];

                $ch = curl_init((string)$sub['endpoint']);
                curl_setopt_array($ch, [
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => $encryptedBody,
                    CURLOPT_HTTPHEADER     => $headers,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CONNECTTIMEOUT => 4,
                    CURLOPT_TIMEOUT        => 6,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                ]);

                curl_multi_add_handle($mh, $ch);
                $handles[$subId] = ['ch' => $ch, 'sub' => $sub];
            }

            if (!empty($handles)) {
                $running = null;
                do {
                    $mrc = curl_multi_exec($mh, $running);
                    if ($running) {
                        curl_multi_select($mh, 0.2);
                    }
                } while ($running && $mrc === CURLM_OK);

                foreach ($handles as $subId => $item) {
                    $ch = $item['ch'];
                    $sub = $item['sub'];
                    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $curlErr  = curl_error($ch);
                    $respBody = (string)curl_multi_getcontent($ch);

                    curl_multi_remove_handle($mh, $ch);
                    curl_close($ch);

                    if ($httpCode >= 200 && $httpCode < 300) {
                        $summary['sent']++;
                        @$conn->query("UPDATE push_subscriptions SET fail_count = 0, last_used_at = NOW() WHERE id = {$subId}");
                        $summary['details'][] = [
                            'id'     => $subId,
                            'device' => $sub['device_label'],
                            'status' => $httpCode,
                        ];
                    } elseif ($httpCode === 404 || $httpCode === 410) {
                        // Subscription expired or revoked by user/OS — remove permanently
                        $summary['removed']++;
                        @$conn->query("DELETE FROM push_subscriptions WHERE id = {$subId}");
                        $summary['details'][] = [
                            'id'     => $subId,
                            'device' => $sub['device_label'],
                            'status' => $httpCode,
                            'action' => 'removed_expired',
                        ];
                    } else {
                        $summary['failed']++;
                        @$conn->query("UPDATE push_subscriptions SET fail_count = fail_count + 1, is_active = IF(fail_count + 1 >= 5, 0, is_active) WHERE id = {$subId}");
                        $summary['details'][] = [
                            'id'     => $subId,
                            'device' => $sub['device_label'],
                            'status' => $httpCode,
                            'error'  => $curlErr ?: substr(trim($respBody), 0, 140),
                        ];
                    }
                }
            }

            curl_multi_close($mh);
        }

        return $summary;
    }
}
