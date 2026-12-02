<?php
/**
 * core/mail/MailSyncService.php
 * Orchestrates Hostinger IMAP sync, SMTP sending, RBAC access checks,
 * attachment caching, thread lookup, and system notification delivery.
 */

require_once __DIR__ . '/../mail_schema.php';
require_once __DIR__ . '/MailCrypto.php';
require_once __DIR__ . '/ImapClient.php';
require_once __DIR__ . '/SmtpClient.php';
require_once __DIR__ . '/MimeParser.php';
require_once __DIR__ . '/HtmlSanitizer.php';

class MailSyncService {
    public const MAX_ATTACHMENT_BYTES = 25 * 1024 * 1024; // 25 MB (Hostinger limit)
    public const ATTACHMENT_DIR = __DIR__ . '/../../uploads/mail_attachments';

    public static function isInternalStaffRole(string $role): bool {
        $r = strtolower(trim($role));
        return in_array($r, ['super_admin', 'superadmin', 'admin', 'manager', 'pm', 'hrm', 'sales', 'user', 'teacher'], true);
    }

    public static function isSuperAdminRole(string $role): bool {
        $r = strtolower(trim($role));
        return ($r === 'super_admin' || $r === 'superadmin');
    }

    /**
     * Returns all active mailboxes accessible to $userId along with their folders & unread counts.
     */
    public static function getAccessibleAccounts(mysqli $conn, int $userId, bool $isSuperAdmin): array {
        ensure_mail_schema($conn);

        if ($isSuperAdmin) {
            $sql = "SELECT a.*,
                           COALESCE(acc.can_read, 1) AS can_read,
                           COALESCE(acc.can_send, 1) AS can_send,
                           COALESCE(acc.can_delete, 1) AS can_delete,
                           COALESCE(acc.is_default, 0) AS is_default,
                           (SELECT COALESCE(SUM(f.unread_count), 0) FROM mail_folders f WHERE f.account_id = a.id AND f.special_use = 'inbox') AS inbox_unread
                    FROM mail_accounts a
                    LEFT JOIN mail_account_access acc ON acc.account_id = a.id AND acc.user_id = ?
                    WHERE a.is_active = 1
                    ORDER BY (a.owner_user_id = ?) DESC, COALESCE(acc.is_default, 0) DESC, a.account_type ASC, a.display_name ASC";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param('ii', $userId, $userId);
        } else {
            $sql = "SELECT a.*,
                           COALESCE(acc.can_read, 1) AS can_read,
                           COALESCE(acc.can_send, 1) AS can_send,
                           COALESCE(acc.can_delete, 1) AS can_delete,
                           COALESCE(acc.is_default, 0) AS is_default,
                           (SELECT COALESCE(SUM(f.unread_count), 0) FROM mail_folders f WHERE f.account_id = a.id AND f.special_use = 'inbox') AS inbox_unread
                    FROM mail_accounts a
                    LEFT JOIN mail_account_access acc ON acc.account_id = a.id AND acc.user_id = ?
                    WHERE a.is_active = 1
                      AND (a.owner_user_id = ? OR (acc.user_id = ? AND acc.can_read = 1))
                    ORDER BY (a.owner_user_id = ?) DESC, COALESCE(acc.is_default, 0) DESC, a.display_name ASC";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param('iiii', $userId, $userId, $userId, $userId);
        }

        $stmt->execute();
        $res = $stmt->get_result();
        $accounts = [];
        while ($row = $res->fetch_assoc()) {
            unset($row['password_enc']); // Never expose ciphertext to callers unnecessarily
            $row['id']            = (int)$row['id'];
            $row['owner_user_id'] = $row['owner_user_id'] !== null ? (int)$row['owner_user_id'] : null;
            $row['can_read']      = (int)$row['can_read'];
            $row['can_send']      = (int)$row['can_send'];
            $row['can_delete']    = (int)$row['can_delete'];
            $row['is_system_sender'] = (int)$row['is_system_sender'];
            $row['inbox_unread']  = (int)$row['inbox_unread'];
            $accounts[] = $row;
        }
        $stmt->close();
        return $accounts;
    }

    /**
     * Fetches a full account row (including password_enc) ONLY if $userId has access.
     */
    public static function getAuthorizedAccount(mysqli $conn, int $accountId, int $userId, bool $isSuperAdmin, string $requirePerm = 'can_read'): ?array {
        ensure_mail_schema($conn);

        $stmt = $conn->prepare("
            SELECT a.*,
                   acc.can_read AS acc_read,
                   acc.can_send AS acc_send,
                   acc.can_delete AS acc_delete
            FROM mail_accounts a
            LEFT JOIN mail_account_access acc ON acc.account_id = a.id AND acc.user_id = ?
            WHERE a.id = ? AND a.is_active = 1
            LIMIT 1
        ");
        $stmt->bind_param('ii', $userId, $accountId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            return null;
        }

        $isOwner = ($row['owner_user_id'] !== null && (int)$row['owner_user_id'] === $userId);
        $perms = [
            'can_read'   => ($isSuperAdmin || $isOwner || (int)($row['acc_read'] ?? 0) === 1),
            'can_send'   => ($isSuperAdmin || $isOwner || (int)($row['acc_send'] ?? 0) === 1),
            'can_delete' => ($isSuperAdmin || $isOwner || (int)($row['acc_delete'] ?? 0) === 1),
        ];

        if (empty($perms[$requirePerm])) {
            return null;
        }

        $row['perms'] = $perms;
        return $row;
    }

    /**
     * Returns total unread count across all accessible mailboxes' INBOX folders.
     */
    public static function getTotalUnreadForUser(mysqli $conn, int $userId, bool $isSuperAdmin): int {
        ensure_mail_schema($conn);
        try {
            if ($isSuperAdmin) {
                $res = $conn->query("
                    SELECT COALESCE(SUM(f.unread_count), 0) AS total
                    FROM mail_folders f
                    INNER JOIN mail_accounts a ON a.id = f.account_id
                    WHERE a.is_active = 1 AND f.special_use = 'inbox'
                ");
                return $res ? (int)($res->fetch_assoc()['total'] ?? 0) : 0;
            }
            $stmt = $conn->prepare("
                SELECT COALESCE(SUM(f.unread_count), 0) AS total
                FROM mail_folders f
                INNER JOIN mail_accounts a ON a.id = f.account_id
                LEFT JOIN mail_account_access acc ON acc.account_id = a.id AND acc.user_id = ?
                WHERE a.is_active = 1
                  AND f.special_use = 'inbox'
                  AND (a.owner_user_id = ? OR (acc.user_id = ? AND acc.can_read = 1))
            ");
            $stmt->bind_param('iii', $userId, $userId, $userId);
            $stmt->execute();
            $total = (int)($stmt->get_result()->fetch_assoc()['total'] ?? 0);
            $stmt->close();
            return $total;
        } catch (Throwable $e) {
            return 0;
        }
    }

    public static function makeImapClient(array $account): ImapClient {
        $password = MailCrypto::decrypt((string)$account['password_enc']);
        return new ImapClient(
            (string)$account['imap_host'],
            (int)$account['imap_port'],
            (string)$account['imap_encryption'],
            (string)$account['username'],
            $password
        );
    }

    public static function makeSmtpClient(array $account): SmtpClient {
        $password = MailCrypto::decrypt((string)$account['password_enc']);
        return new SmtpClient(
            (string)$account['smtp_host'],
            (int)$account['smtp_port'],
            (string)$account['smtp_encryption'],
            (string)$account['username'],
            $password
        );
    }

    /**
     * Incrementally syncs an account's folders, new messages, and recent flag changes from Hostinger IMAP.
     */
    public static function syncAccount(mysqli $conn, int $accountId, ?int $onlyFolderId = null, int $maxInitialFetch = 35): array {
        ensure_mail_schema($conn);

        $stmt = $conn->prepare("SELECT * FROM mail_accounts WHERE id = ? AND is_active = 1 LIMIT 1");
        $stmt->bind_param('i', $accountId);
        $stmt->execute();
        $account = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$account) {
            return ['ok' => false, 'message' => 'Mailbox not found or inactive.'];
        }

        // Acquire lightweight sync lock (90s TTL) to prevent overlapping IMAP connections
        $nowStr = date('Y-m-d H:i:s');
        $lockUntil = date('Y-m-d H:i:s', time() + 90);
        $lockStmt = $conn->prepare("
            UPDATE mail_accounts
            SET sync_locked_until = ?
            WHERE id = ? AND (sync_locked_until IS NULL OR sync_locked_until < ?)
        ");
        $lockStmt->bind_param('sis', $lockUntil, $accountId, $nowStr);
        $lockStmt->execute();
        $acquired = ($lockStmt->affected_rows > 0);
        $lockStmt->close();

        if (!$acquired) {
            return ['ok' => true, 'skipped' => true, 'message' => 'Sync already in progress.'];
        }

        $imap = null;
        $newCount = 0;
        $foldersSynced = 0;

        try {
            $imap = self::makeImapClient($account);
            $imap->connect();

            // 1. Discover & upsert remote folders
            $remoteFolders = $imap->listFolders();
            foreach ($remoteFolders as $rf) {
                $up = $conn->prepare("
                    INSERT INTO mail_folders (account_id, remote_name, display_name, special_use)
                    VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE
                        display_name = VALUES(display_name),
                        special_use  = VALUES(special_use)
                ");
                $up->bind_param('isss', $accountId, $rf['remote_name'], $rf['display_name'], $rf['special_use']);
                $up->execute();
                $up->close();
            }

            // 2. Select folders to sync
            if ($onlyFolderId !== null && $onlyFolderId > 0) {
                $fStmt = $conn->prepare("SELECT * FROM mail_folders WHERE account_id = ? AND id = ?");
                $fStmt->bind_param('ii', $accountId, $onlyFolderId);
            } else {
                // Prioritize primary folders first
                $fStmt = $conn->prepare("
                    SELECT * FROM mail_folders
                    WHERE account_id = ?
                    ORDER BY FIELD(special_use, 'inbox', 'sent', 'drafts', 'archive', 'junk', 'trash', 'custom'), display_name ASC
                ");
                $fStmt->bind_param('i', $accountId);
            }
            $fStmt->execute();
            $folders = $fStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $fStmt->close();

            foreach ($folders as $folder) {
                $folderId = (int)$folder['id'];
                $remote   = $folder['remote_name'];

                try {
                    $sel = $imap->selectFolder($remote, true);
                } catch (Throwable $fe) {
                    continue; // Skip unselectable/empty virtual folders gracefully
                }

                $uidValidity  = (int)$sel['uid_validity'];
                $storedVal    = (int)$folder['uid_validity'];
                $lastUid      = (int)$folder['last_synced_uid'];

                // If UIDVALIDITY changed on server, reset local folder cache
                if ($storedVal > 0 && $uidValidity > 0 && $uidValidity !== $storedVal) {
                    $del = $conn->prepare("DELETE FROM mail_messages WHERE account_id = ? AND folder_id = ?");
                    $del->bind_param('ii', $accountId, $folderId);
                    $del->execute();
                    $del->close();
                    $lastUid = 0;
                }

                // Determine UIDs to fetch
                $uidsToFetch = [];
                if ($sel['exists'] > 0) {
                    if ($lastUid > 0) {
                        $found = $imap->searchUids('UID ' . ($lastUid + 1) . ':*');
                        // RFC 3501: UID n:* may return the highest UID even if <= n
                        $uidsToFetch = array_values(array_filter($found, fn($u) => $u > $lastUid));
                    } else {
                        $allUids = $imap->searchUids('ALL');
                        if (count($allUids) > $maxInitialFetch) {
                            $uidsToFetch = array_slice($allUids, -$maxInitialFetch);
                        } else {
                            $uidsToFetch = $allUids;
                        }
                    }
                }

                // Cap per-sync burst so HTTP requests stay snappy
                if (count($uidsToFetch) > 40) {
                    $uidsToFetch = array_slice($uidsToFetch, -40);
                }

                $maxUidSeen = $lastUid;
                foreach ($uidsToFetch as $uid) {
                    if ($uid > $maxUidSeen) {
                        $maxUidSeen = $uid;
                    }
                    $item = $imap->fetchFullMessage($uid);
                    if (!$item) continue;

                    $inserted = self::storeFetchedMessage($conn, $account, $folder, $item);
                    if ($inserted) {
                        $newCount++;
                        // Trigger in-app notification for newly arrived unread INBOX mail
                        if ($folder['special_use'] === 'inbox' && !$item['flags']['seen'] && $lastUid > 0) {
                            self::notifyNewEmail($conn, $account, $inserted);
                        }
                    }
                }

                // Sync flags (Seen / Starred / Answered) on most recent 40 cached messages
                $recentStmt = $conn->prepare("
                    SELECT id, imap_uid, is_seen, is_starred, is_answered
                    FROM mail_messages
                    WHERE account_id = ? AND folder_id = ?
                    ORDER BY email_date DESC
                    LIMIT 40
                ");
                $recentStmt->bind_param('ii', $accountId, $folderId);
                $recentStmt->execute();
                $recentRows = $recentStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $recentStmt->close();

                if (!empty($recentRows)) {
                    $recentUids = array_map(fn($r) => (int)$r['imap_uid'], $recentRows);
                    try {
                        $serverFlags = $imap->fetchFlagsBatch($recentUids);
                        foreach ($recentRows as $r) {
                            $ruid = (int)$r['imap_uid'];
                            if (!isset($serverFlags[$ruid])) {
                                // Message was moved/deleted externally on Hostinger Webmail
                                $rm = $conn->prepare("DELETE FROM mail_messages WHERE id = ?");
                                $mid = (int)$r['id'];
                                $rm->bind_param('i', $mid);
                                $rm->execute();
                                $rm->close();
                                continue;
                            }
                            $sf = $serverFlags[$ruid];
                            $newSeen = $sf['seen'] ? 1 : 0;
                            $newStar = $sf['flagged'] ? 1 : 0;
                            $newAns  = $sf['answered'] ? 1 : 0;
                            if ($newSeen !== (int)$r['is_seen'] || $newStar !== (int)$r['is_starred'] || $newAns !== (int)$r['is_answered']) {
                                $uf = $conn->prepare("UPDATE mail_messages SET is_seen = ?, is_starred = ?, is_answered = ? WHERE id = ?");
                                $mid = (int)$r['id'];
                                $uf->bind_param('iiii', $newSeen, $newStar, $newAns, $mid);
                                $uf->execute();
                                $uf->close();
                            }
                        }
                    } catch (Throwable $e) {
                        // Non-fatal flag refresh error
                    }
                }

                // Recalculate folder counts
                self::refreshFolderCounts($conn, $folderId, $uidValidity, $maxUidSeen);
                $foldersSynced++;
            }

            $doneAt = date('Y-m-d H:i:s');
            $okStmt = $conn->prepare("UPDATE mail_accounts SET last_sync_at = ?, last_sync_error = NULL, sync_locked_until = NULL WHERE id = ?");
            $okStmt->bind_param('si', $doneAt, $accountId);
            $okStmt->execute();
            $okStmt->close();

            $imap->disconnect();
            return [
                'ok'             => true,
                'new_messages'   => $newCount,
                'folders_synced' => $foldersSynced,
                'synced_at'      => $doneAt,
            ];
        } catch (Throwable $e) {
            if ($imap) {
                $imap->disconnect();
            }
            $errMsg = mb_substr($e->getMessage(), 0, 500, 'UTF-8');
            $erStmt = $conn->prepare("UPDATE mail_accounts SET last_sync_error = ?, sync_locked_until = NULL WHERE id = ?");
            $erStmt->bind_param('si', $errMsg, $accountId);
            $erStmt->execute();
            $erStmt->close();

            return ['ok' => false, 'message' => $errMsg];
        }
    }

    /**
     * Parses a fetched IMAP item and upserts it + attachment records into MySQL.
     */
    private static function storeFetchedMessage(mysqli $conn, array $account, array $folder, array $item): ?array {
        $accountId = (int)$account['id'];
        $folderId  = (int)$folder['id'];
        $uid       = (int)$item['uid'];
        $flags     = $item['flags'];

        $parsed = MimeParser::parseFullMessage((string)$item['raw'], $item['internal_date']);

        $toJson  = json_encode($parsed['to'], JSON_UNESCAPED_UNICODE);
        $ccJson  = json_encode($parsed['cc'], JSON_UNESCAPED_UNICODE);
        $bccJson = json_encode($parsed['bcc'], JSON_UNESCAPED_UNICODE);

        $hasAtt = 0;
        foreach ($parsed['attachments'] as $att) {
            if (empty($att['is_inline'])) {
                $hasAtt = 1;
                break;
            }
        }

        $isSeen     = $flags['seen'] ? 1 : 0;
        $isStarred  = $flags['flagged'] ? 1 : 0;
        $isAnswered = $flags['answered'] ? 1 : 0;
        $isDraft    = ($flags['draft'] || $folder['special_use'] === 'drafts') ? 1 : 0;
        $sizeBytes  = (int)$item['size'];
        $bodyFetched = 1;

        $stmt = $conn->prepare("
            INSERT INTO mail_messages (
                account_id, folder_id, imap_uid, message_id_header, in_reply_to, references_header, thread_key,
                from_name, from_email, to_json, cc_json, bcc_json, reply_to,
                subject, snippet, body_text, body_html, body_fetched,
                has_attachments, size_bytes, is_seen, is_starred, is_answered, is_draft, email_date
            ) VALUES (
                ?, ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?, ?, ?
            )
            ON DUPLICATE KEY UPDATE
                is_seen = VALUES(is_seen),
                is_starred = VALUES(is_starred),
                is_answered = VALUES(is_answered),
                body_text = IF(body_fetched = 0, VALUES(body_text), body_text),
                body_html = IF(body_fetched = 0, VALUES(body_html), body_html),
                body_fetched = 1
        ");
        $stmt->bind_param(
            'iiissssssssssssssiiiiiiis',
            $accountId,
            $folderId,
            $uid,
            $parsed['message_id_header'],
            $parsed['in_reply_to'],
            $parsed['references_header'],
            $parsed['thread_key'],
            $parsed['from_name'],
            $parsed['from_email'],
            $toJson,
            $ccJson,
            $bccJson,
            $parsed['reply_to'],
            $parsed['subject'],
            $parsed['snippet'],
            $parsed['body_text'],
            $parsed['body_html'],
            $bodyFetched,
            $hasAtt,
            $sizeBytes,
            $isSeen,
            $isStarred,
            $isAnswered,
            $isDraft,
            $parsed['email_date']
        );
        $stmt->execute();
        $insertedId = (int)$conn->insert_id;
        $affected   = $stmt->affected_rows;
        $stmt->close();

        // Store attachments on disk (only on fresh insert)
        if ($affected === 1 && $insertedId > 0 && !empty($parsed['attachments'])) {
            self::saveParsedAttachments($conn, $accountId, $insertedId, $parsed['attachments']);
        }

        if ($affected === 1 && $insertedId > 0) {
            return [
                'id'         => $insertedId,
                'from_name'  => $parsed['from_name'],
                'from_email' => $parsed['from_email'],
                'subject'    => $parsed['subject'],
                'snippet'    => $parsed['snippet'],
            ];
        }
        return null;
    }

    private static function saveParsedAttachments(mysqli $conn, int $accountId, int $messageId, array $attachments): void {
        $dir = self::ATTACHMENT_DIR . '/' . $accountId . '/' . $messageId;
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        foreach ($attachments as $idx => $att) {
            $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($att['filename']));
            if ($safeName === '' || $safeName === '.' || $safeName === '..') {
                $safeName = 'file_' . $idx . '.bin';
            }
            $relPath  = $accountId . '/' . $messageId . '/' . $idx . '_' . $safeName;
            $fullPath = self::ATTACHMENT_DIR . '/' . $relPath;
            $written  = (@file_put_contents($fullPath, $att['content']) !== false);
            $isDown   = $written ? 1 : 0;
            $stPath   = $written ? $relPath : null;

            $stmt = $conn->prepare("
                INSERT INTO mail_attachments (message_id, part_number, filename, mime_type, size_bytes, content_id, is_inline, storage_path, is_downloaded)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->bind_param(
                'isssisisi',
                $messageId,
                $att['part_number'],
                $att['filename'],
                $att['mime_type'],
                $att['size_bytes'],
                $att['content_id'],
                $att['is_inline'],
                $stPath,
                $isDown
            );
            $stmt->execute();
            $stmt->close();
        }
    }

    public static function refreshFolderCounts(mysqli $conn, int $folderId, ?int $uidValidity = null, ?int $lastUid = null): void {
        $cnt = $conn->query("
            SELECT COUNT(*) AS total,
                   SUM(CASE WHEN is_seen = 0 THEN 1 ELSE 0 END) AS unread
            FROM mail_messages
            WHERE folder_id = " . intval($folderId)
        );
        $row = $cnt ? $cnt->fetch_assoc() : ['total' => 0, 'unread' => 0];
        $total  = (int)($row['total'] ?? 0);
        $unread = (int)($row['unread'] ?? 0);
        $now    = date('Y-m-d H:i:s');

        if ($uidValidity !== null && $lastUid !== null) {
            $up = $conn->prepare("
                UPDATE mail_folders
                SET total_count = ?, unread_count = ?, uid_validity = ?, last_synced_uid = GREATEST(last_synced_uid, ?), last_sync_at = ?
                WHERE id = ?
            ");
            $up->bind_param('iiiisi', $total, $unread, $uidValidity, $lastUid, $now, $folderId);
        } else {
            $up = $conn->prepare("UPDATE mail_folders SET total_count = ?, unread_count = ? WHERE id = ?");
            $up->bind_param('iii', $total, $unread, $folderId);
        }
        $up->execute();
        $up->close();
    }

    /**
     * Triggers an in-app dashboard notification when a new email arrives in INBOX.
     */
    private static function notifyNewEmail(mysqli $conn, array $account, array $msgInfo): void {
        try {
            $accountId = (int)$account['id'];
            $targetUserIds = [];

            if (!empty($account['owner_user_id'])) {
                $targetUserIds[] = (int)$account['owner_user_id'];
            }
            $res = $conn->query("SELECT user_id FROM mail_account_access WHERE account_id = {$accountId} AND can_read = 1");
            if ($res) {
                while ($r = $res->fetch_assoc()) {
                    $targetUserIds[] = (int)$r['user_id'];
                }
            }
            $targetUserIds = array_values(array_unique(array_filter($targetUserIds)));
            if (empty($targetUserIds)) {
                return;
            }

            $sender = $msgInfo['from_name'] ?: $msgInfo['from_email'];
            $title  = 'New Email: ' . mb_substr($msgInfo['subject'], 0, 90, 'UTF-8');
            $body   = "From {$sender} ({$account['email_address']}) — " . mb_substr($msgInfo['snippet'], 0, 120, 'UTF-8');
            $link   = 'mailbox.php?account=' . $accountId . '&msg=' . (int)$msgInfo['id'];
            $refId  = (int)$msgInfo['id'];

            $ins = @$conn->prepare("INSERT INTO notifications (type, title, message, link, reference_id, user_id, created_at) VALUES ('email_received', ?, ?, ?, ?, ?, NOW())");
            if (!$ins) return;
            foreach ($targetUserIds as $uid) {
                $ins->bind_param('sssii', $title, $body, $link, $refId, $uid);
                @$ins->execute();
            }
            $ins->close();
        } catch (Throwable $e) {
            // Non-fatal
        }
    }

    /**
     * Sends an email via Hostinger SMTP, appends to IMAP Sent folder, and caches locally.
     */
    public static function sendFromAccount(mysqli $conn, array $account, int $senderUserId, array $payload): array {
        $smtp = self::makeSmtpClient($account);

        $sendResult = $smtp->send([
            'from_email'  => $account['email_address'],
            'from_name'   => $account['display_name'] ?: $account['email_address'],
            'to'          => $payload['to'] ?? [],
            'cc'          => $payload['cc'] ?? [],
            'bcc'         => $payload['bcc'] ?? [],
            'reply_to'    => $payload['reply_to'] ?? null,
            'subject'     => $payload['subject'] ?? '(No Subject)',
            'body_html'   => $payload['body_html'] ?? '',
            'body_text'   => $payload['body_text'] ?? null,
            'in_reply_to' => $payload['in_reply_to'] ?? null,
            'references'  => $payload['references'] ?? null,
            'attachments' => $payload['attachments'] ?? [],
        ]);

        // Try to APPEND to Hostinger IMAP Sent folder so Hostinger Webmail stays in sync
        $appendedToImap = false;
        $sentFolder = self::getFolderBySpecialUse($conn, (int)$account['id'], 'sent');
        try {
            $imap = self::makeImapClient($account);
            $imap->connect();
            if (!$sentFolder) {
                $folders = $imap->listFolders();
                foreach ($folders as $rf) {
                    if ($rf['special_use'] === 'sent') {
                        $sentFolder = ['remote_name' => $rf['remote_name']];
                        break;
                    }
                }
            }
            if (!empty($sentFolder['remote_name'])) {
                $imap->appendMessage($sentFolder['remote_name'], $sendResult['raw_mime_for_sent'], ['\Seen']);
                $appendedToImap = true;
            }
            // If replying to a message, also mark original as \Answered on IMAP
            if (!empty($payload['reply_to_imap_uid']) && !empty($payload['reply_to_remote_folder'])) {
                try {
                    $imap->selectFolder($payload['reply_to_remote_folder'], false);
                    $imap->storeFlags([(int)$payload['reply_to_imap_uid']], ['\Answered'], true);
                } catch (Throwable $e) {}
            }
            $imap->disconnect();
        } catch (Throwable $e) {
            error_log('IMAP Sent APPEND warning: ' . $e->getMessage());
        }

        // Update local reply_to answered flag
        if (!empty($payload['reply_to_message_id'])) {
            $rmid = (int)$payload['reply_to_message_id'];
            @$conn->query("UPDATE mail_messages SET is_answered = 1 WHERE id = {$rmid}");
        }

        // Trigger quick Sent folder sync if appended, or insert synthetic local record
        if ($appendedToImap && !empty($sentFolder['id'])) {
            try {
                self::syncAccount($conn, (int)$account['id'], (int)$sentFolder['id'], 10);
                // Tag the sent_by_user_id on the synced row
                $midH = $sendResult['message_id'];
                $upd = $conn->prepare("UPDATE mail_messages SET sent_by_user_id = ? WHERE account_id = ? AND message_id_header = ?");
                $accId = (int)$account['id'];
                $upd->bind_param('iis', $senderUserId, $accId, $midH);
                $upd->execute();
                $upd->close();
            } catch (Throwable $e) {}
        }

        return [
            'ok'          => true,
            'message_id'  => $sendResult['message_id'],
            'synced_sent' => $appendedToImap,
        ];
    }

    public static function getFolderBySpecialUse(mysqli $conn, int $accountId, string $specialUse): ?array {
        $stmt = $conn->prepare("SELECT * FROM mail_folders WHERE account_id = ? AND special_use = ? LIMIT 1");
        $stmt->bind_param('is', $accountId, $specialUse);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    /**
     * Dispatches a system notification email through the designated Hostinger SMTP account
     * (mail_accounts.is_system_sender = 1). Returns null if no system sender is configured
     * so callers can gracefully fall back to PHP @mail().
     */
    public static function sendSystemNotification(
        mysqli $conn,
        string $to,
        string $subject,
        string $htmlBody,
        ?string $replyTo = null,
        ?string $overrideFromName = null
    ): ?bool {
        if (!$conn || !($conn instanceof mysqli)) {
            return null;
        }
        try {
            ensure_mail_schema($conn);
            $res = @$conn->query("
                SELECT * FROM mail_accounts
                WHERE is_active = 1 AND smtp_host <> '' AND password_enc <> ''
                ORDER BY
                    is_system_sender DESC,
                    (account_type = 'shared') DESC,
                    (LOWER(email_address) IN ('admin@graphicafix.com', 'info@graphicafix.com', 'contact@graphicafix.com', 'hr@graphicafix.com')) DESC,
                    id ASC
                LIMIT 1
            ");
            if (!$res || $res->num_rows === 0) {
                return null; // No active SMTP account -> caller falls back to @mail()
            }
            $account = $res->fetch_assoc();
            $smtp = self::makeSmtpClient($account);
            $smtp->send([
                'from_email' => $account['email_address'],
                'from_name'  => $overrideFromName ?: ($account['display_name'] ?: 'Graphicafix Notifications'),
                'to'         => [['email' => $to]],
                'reply_to'   => $replyTo ?: $account['email_address'],
                'subject'    => $subject,
                'body_html'  => $htmlBody,
            ]);
            return true;
        } catch (Throwable $e) {
            error_log('Hostinger SMTP system notification failed: ' . $e->getMessage());
            return false;
        }
    }
}
