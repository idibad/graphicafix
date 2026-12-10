<?php
/**
 * admin/mail_api.php
 * Unified JSON API for Graphicafix Internal Hostinger Mailbox & Super Admin Settings.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/mail/MailSyncService.php';

function mailJson(array $payload, int $statusCode = 200): void {
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

// ── 1. Authentication & Internal Staff RBAC Gate ──────────────────────────────
if (empty($_SESSION['user_id']) || empty($_SESSION['username'])) {
    mailJson(['ok' => false, 'message' => 'Authentication required.'], 401);
}

$userId = (int)$_SESSION['user_id'];
$role   = strtolower(trim((string)($_SESSION['role'] ?? '')));

if (!MailSyncService::isInternalStaffRole($role) || (function_exists('gfx_has_module_access') && !gfx_has_module_access($role, 'mailbox'))) {
    mailJson(['ok' => false, 'message' => 'Access denied. Mailbox access is disabled for your account.'], 403);
}

if (!$conn || !($conn instanceof mysqli)) {
    mailJson(['ok' => false, 'message' => 'Database connection unavailable.'], 500);
}

ensure_mail_schema($conn);

// Ensure CSRF token exists in session
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$isSuperAdmin = MailSyncService::isSuperAdminRole($role);
$action       = trim((string)($_REQUEST['action'] ?? ''));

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
    if (!is_string($providedCsrf) || !hash_equals($_SESSION['csrf_token'], $providedCsrf)) {
        mailJson(['ok' => false, 'message' => 'Invalid or expired security token. Please refresh the page.'], 403);
    }
}

// Helper: CRM contact badge lookup by email
function lookupCrmBadge(mysqli $conn, string $email): ?array {
    $email = strtolower(trim($email));
    if ($email === '') return null;

    // 1. Staff user?
    $s = @$conn->prepare("SELECT name, role FROM users WHERE LOWER(email) = ? AND role NOT IN ('student', 'client', 'client_sub') LIMIT 1");
    if ($s) {
        $s->bind_param('s', $email);
        $s->execute();
        if ($r = $s->get_result()->fetch_assoc()) {
            $s->close();
            return ['type' => 'staff', 'label' => 'Staff · ' . ucfirst($r['role']), 'name' => $r['name']];
        }
        $s->close();
    }

    // 2. Client?
    $s = @$conn->prepare("SELECT client_name, company FROM clients WHERE LOWER(email) = ? LIMIT 1");
    if ($s) {
        $s->bind_param('s', $email);
        $s->execute();
        if ($r = $s->get_result()->fetch_assoc()) {
            $s->close();
            $lbl = 'Client' . (!empty($r['company']) ? ' · ' . $r['company'] : '');
            return ['type' => 'client', 'label' => $lbl, 'name' => $r['client_name']];
        }
        $s->close();
    }

    // 3. Lead?
    $s = @$conn->prepare("SELECT name, company, pipeline_stage FROM leads WHERE LOWER(email) = ? LIMIT 1");
    if ($s) {
        $s->bind_param('s', $email);
        $s->execute();
        if ($r = $s->get_result()->fetch_assoc()) {
            $s->close();
            $lbl = 'Lead' . (!empty($r['pipeline_stage']) ? ' · ' . ucwords(str_replace('_', ' ', $r['pipeline_stage'])) : '');
            return ['type' => 'lead', 'label' => $lbl, 'name' => $r['name']];
        }
        $s->close();
    }

    return null;
}

function getFoldersForAccount(mysqli $conn, int $accountId): array {
    $stmt = $conn->prepare("
        SELECT id, remote_name, display_name, special_use, total_count, unread_count, last_sync_at
        FROM mail_folders
        WHERE account_id = ?
        ORDER BY FIELD(special_use, 'inbox', 'sent', 'drafts', 'archive', 'junk', 'trash', 'custom'), display_name ASC
    ");
    $stmt->bind_param('i', $accountId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // Count local starred messages
    $stRes = $conn->query("SELECT COUNT(*) AS c FROM mail_messages WHERE account_id = {$accountId} AND is_starred = 1");
    $starredCount = $stRes ? (int)($stRes->fetch_assoc()['c'] ?? 0) : 0;

    // Count local drafts
    $drRes = $conn->query("SELECT COUNT(*) AS c FROM mail_drafts WHERE account_id = {$accountId}");
    $draftsCount = $drRes ? (int)($drRes->fetch_assoc()['c'] ?? 0) : 0;

    foreach ($rows as &$r) {
        $r['id']           = (int)$r['id'];
        $r['total_count']  = (int)$r['total_count'];
        $r['unread_count'] = (int)$r['unread_count'];
    }

    return [
        'folders'       => $rows,
        'starred_count' => $starredCount,
        'drafts_count'  => $draftsCount,
    ];
}

function getUserSignature(mysqli $conn, int $userId, int $accountId): string {
    // Prefer user-specific signature for this account, then user's global signature, then account default signature
    $stmt = $conn->prepare("SELECT signature_html FROM mail_user_signatures WHERE user_id = ? AND account_id IN (?, 0) ORDER BY (account_id = ?) DESC LIMIT 1");
    $stmt->bind_param('iii', $userId, $accountId, $accountId);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($r && trim((string)$r['signature_html']) !== '') {
        return (string)$r['signature_html'];
    }
    $aStmt = $conn->prepare("SELECT signature_html FROM mail_accounts WHERE id = ? LIMIT 1");
    $aStmt->bind_param('i', $accountId);
    $aStmt->execute();
    $ar = $aStmt->get_result()->fetch_assoc();
    $aStmt->close();
    return (string)($ar['signature_html'] ?? '');
}

// ══════════════════════════════════════════════════════════════════════════════
//  ACTION ROUTER
// ══════════════════════════════════════════════════════════════════════════════
try {
    switch ($action) {

        // ── Header Unread Summary (lightweight polling) ───────────────────────
        case 'get_unread_summary': {
            $total = MailSyncService::getTotalUnreadForUser($conn, $userId, $isSuperAdmin);
            mailJson(['ok' => true, 'unread' => $total]);
        }

        // ── Bootstrap Workspace ───────────────────────────────────────────────
        case 'bootstrap': {
            $accounts = MailSyncService::getAccessibleAccounts($conn, $userId, $isSuperAdmin);
            $activeId = (int)($input['account_id'] ?? 0);
            if ($activeId <= 0 && !empty($accounts)) {
                $activeId = (int)$accounts[0]['id'];
            } else {
                // Verify requested account is in accessible list
                $found = false;
                foreach ($accounts as $a) {
                    if ((int)$a['id'] === $activeId) {
                        $found = true;
                        break;
                    }
                }
                if (!$found && !empty($accounts)) {
                    $activeId = (int)$accounts[0]['id'];
                }
            }

            $folderMeta = $activeId > 0 ? getFoldersForAccount($conn, $activeId) : ['folders' => [], 'starred_count' => 0, 'drafts_count' => 0];
            $signature  = $activeId > 0 ? getUserSignature($conn, $userId, $activeId) : '';

            mailJson([
                'ok'             => true,
                'csrf_token'     => $_SESSION['csrf_token'],
                'is_super_admin' => $isSuperAdmin,
                'accounts'       => $accounts,
                'active_account' => $activeId,
                'folders'        => $folderMeta['folders'],
                'starred_count'  => $folderMeta['starred_count'],
                'drafts_count'   => $folderMeta['drafts_count'],
                'signature_html' => $signature,
            ]);
        }

        // ── List Folders for an Account ───────────────────────────────────────
        case 'list_folders': {
            $accountId = (int)($input['account_id'] ?? 0);
            $acc = MailSyncService::getAuthorizedAccount($conn, $accountId, $userId, $isSuperAdmin, 'can_read');
            if (!$acc) mailJson(['ok' => false, 'message' => 'Mailbox access denied.'], 403);

            $meta = getFoldersForAccount($conn, $accountId);
            $sig  = getUserSignature($conn, $userId, $accountId);
            mailJson([
                'ok'             => true,
                'folders'        => $meta['folders'],
                'starred_count'  => $meta['starred_count'],
                'drafts_count'   => $meta['drafts_count'],
                'signature_html' => $sig,
                'last_sync_at'   => $acc['last_sync_at'],
                'last_sync_error'=> $acc['last_sync_error'],
            ]);
        }

        // ── Sync Account (On-Demand / Auto-Poll) ──────────────────────────────
        case 'sync_account': {
            $accountId = (int)($input['account_id'] ?? 0);
            $folderId  = !empty($input['folder_id']) ? (int)$input['folder_id'] : null;
            $acc = MailSyncService::getAuthorizedAccount($conn, $accountId, $userId, $isSuperAdmin, 'can_read');
            if (!$acc) mailJson(['ok' => false, 'message' => 'Mailbox access denied.'], 403);

            // Release PHP session lock during slow network I/O so other tabs don't hang!
            session_write_close();

            $res = MailSyncService::syncAccount($conn, $accountId, $folderId);
            $meta = getFoldersForAccount($conn, $accountId);
            $accounts = MailSyncService::getAccessibleAccounts($conn, $userId, $isSuperAdmin);

            mailJson([
                'ok'             => (bool)$res['ok'],
                'sync'           => $res,
                'folders'        => $meta['folders'],
                'starred_count'  => $meta['starred_count'],
                'drafts_count'   => $meta['drafts_count'],
                'accounts'       => $accounts,
            ]);
        }

        // ── List Messages (Folder, Starred, or Search) ────────────────────────
        case 'list_messages': {
            $accountId = (int)($input['account_id'] ?? 0);
            $folderId  = (int)($input['folder_id'] ?? 0);
            $view      = trim((string)($input['view'] ?? 'folder')); // folder | starred | drafts
            $filter    = trim((string)($input['filter'] ?? 'all'));  // all | unread | starred | attachments
            $search    = trim((string)($input['q'] ?? ''));
            $page      = max(1, (int)($input['page'] ?? 1));
            $perPage   = min(50, max(10, (int)($input['per_page'] ?? 30)));
            $offset    = ($page - 1) * $perPage;

            $acc = MailSyncService::getAuthorizedAccount($conn, $accountId, $userId, $isSuperAdmin, 'can_read');
            if (!$acc) mailJson(['ok' => false, 'message' => 'Mailbox access denied.'], 403);

            // Virtual local Drafts view
            if ($view === 'drafts') {
                $dStmt = $conn->prepare("
                    SELECT id, account_id, reply_to_message_id, mode, to_json, cc_json, bcc_json, subject, body_html, updated_at
                    FROM mail_drafts
                    WHERE account_id = ? AND user_id = ?
                    ORDER BY updated_at DESC
                    LIMIT 50
                ");
                $dStmt->bind_param('ii', $accountId, $userId);
                $dStmt->execute();
                $drafts = $dStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $dStmt->close();

                foreach ($drafts as &$d) {
                    $d['id']  = (int)$d['id'];
                    $d['to']  = json_decode((string)$d['to_json'], true) ?: [];
                    $d['cc']  = json_decode((string)$d['cc_json'], true) ?: [];
                    $d['bcc'] = json_decode((string)$d['bcc_json'], true) ?: [];
                    $plain    = trim(preg_replace('/\s+/', ' ', strip_tags((string)$d['body_html'])));
                    $d['snippet'] = mb_substr($plain, 0, 140, 'UTF-8');
                }
                mailJson(['ok' => true, 'view' => 'drafts', 'drafts' => $drafts, 'total' => count($drafts)]);
            }

            $where  = ["m.account_id = ?"];
            $types  = 'i';
            $params = [$accountId];

            if ($view === 'starred') {
                $where[] = "m.is_starred = 1";
            } elseif ($folderId > 0) {
                $where[] = "m.folder_id = ?";
                $types  .= 'i';
                $params[] = $folderId;
            } else {
                // Default to INBOX folder if none passed
                $inbox = MailSyncService::getFolderBySpecialUse($conn, $accountId, 'inbox');
                if ($inbox) {
                    $folderId = (int)$inbox['id'];
                    $where[]  = "m.folder_id = ?";
                    $types   .= 'i';
                    $params[] = $folderId;
                }
            }

            if ($filter === 'unread') {
                $where[] = "m.is_seen = 0";
            } elseif ($filter === 'starred') {
                $where[] = "m.is_starred = 1";
            } elseif ($filter === 'attachments') {
                $where[] = "m.has_attachments = 1";
            }

            if ($search !== '') {
                $like = '%' . $search . '%';
                $where[] = "(m.subject LIKE ? OR m.from_name LIKE ? OR m.from_email LIKE ? OR m.snippet LIKE ? OR m.to_json LIKE ?)";
                $types  .= 'sssss';
                array_push($params, $like, $like, $like, $like, $like);
            }

            $whereSql = implode(' AND ', $where);

            // Total count
            $cStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM mail_messages m WHERE {$whereSql}");
            $cStmt->bind_param($types, ...$params);
            $cStmt->execute();
            $total = (int)($cStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
            $cStmt->close();

            // Fetch page
            $sql = "
                SELECT m.id, m.account_id, m.folder_id, m.imap_uid, m.thread_key,
                       m.from_name, m.from_email, m.to_json, m.subject, m.snippet,
                       m.has_attachments, m.is_seen, m.is_starred, m.is_answered, m.is_draft,
                       m.sent_by_user_id, m.email_date,
                       f.special_use AS folder_special_use, f.display_name AS folder_name,
                       u.name AS sent_by_name,
                       (SELECT COUNT(*) FROM mail_messages tm WHERE tm.account_id = m.account_id AND tm.thread_key = m.thread_key) AS thread_count
                FROM mail_messages m
                LEFT JOIN mail_folders f ON f.id = m.folder_id
                LEFT JOIN users u ON u.user_id = m.sent_by_user_id
                WHERE {$whereSql}
                ORDER BY m.email_date DESC, m.id DESC
                LIMIT ? OFFSET ?
            ";
            $qTypes  = $types . 'ii';
            $qParams = array_merge($params, [$perPage, $offset]);
            $stmt = $conn->prepare($sql);
            $stmt->bind_param($qTypes, ...$qParams);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();

            foreach ($rows as &$r) {
                $r['id']              = (int)$r['id'];
                $r['folder_id']       = (int)$r['folder_id'];
                $r['has_attachments'] = (int)$r['has_attachments'];
                $r['is_seen']         = (int)$r['is_seen'];
                $r['is_starred']      = (int)$r['is_starred'];
                $r['is_answered']     = (int)$r['is_answered'];
                $r['thread_count']    = (int)$r['thread_count'];
                $r['to']              = json_decode((string)$r['to_json'], true) ?: [];
                unset($r['to_json']);
            }

            mailJson([
                'ok'       => true,
                'view'     => $view,
                'folder_id'=> $folderId,
                'messages' => $rows,
                'total'    => $total,
                'page'     => $page,
                'per_page' => $perPage,
                'has_more' => ($offset + count($rows)) < $total,
            ]);
        }

        // ── Get Single Message + Full Thread View ─────────────────────────────
        case 'get_message': {
            $messageId   = (int)($input['message_id'] ?? 0);
            $allowRemote = !empty($input['allow_remote_images']);

            $stmt = $conn->prepare("
                SELECT m.*, f.remote_name AS folder_remote_name, f.special_use AS folder_special_use, f.display_name AS folder_name
                FROM mail_messages m
                INNER JOIN mail_folders f ON f.id = m.folder_id
                WHERE m.id = ?
                LIMIT 1
            ");
            $stmt->bind_param('i', $messageId);
            $stmt->execute();
            $msg = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$msg) mailJson(['ok' => false, 'message' => 'Message not found.'], 404);

            $accountId = (int)$msg['account_id'];
            $acc = MailSyncService::getAuthorizedAccount($conn, $accountId, $userId, $isSuperAdmin, 'can_read');
            if (!$acc) mailJson(['ok' => false, 'message' => 'Mailbox access denied.'], 403);

            // Auto-mark as read locally & sync \Seen to Hostinger IMAP
            if ((int)$msg['is_seen'] === 0) {
                $conn->query("UPDATE mail_messages SET is_seen = 1 WHERE id = {$messageId}");
                MailSyncService::refreshFolderCounts($conn, (int)$msg['folder_id']);
                $msg['is_seen'] = 1;

                // Push \Seen flag to Hostinger in the same request cleanly (non-fatal if offline)
                try {
                    $imap = MailSyncService::makeImapClient($acc);
                    $imap->connect();
                    $imap->selectFolder($msg['folder_remote_name'], false);
                    $imap->storeFlags([(int)$msg['imap_uid']], ['\Seen'], true);
                    $imap->disconnect();
                } catch (Throwable $e) {
                    error_log('IMAP mark seen warning: ' . $e->getMessage());
                }
            }

            // Load entire conversation thread in this account
            $tStmt = $conn->prepare("
                SELECT m.*, f.special_use AS folder_special_use, f.display_name AS folder_name,
                       u.name AS sent_by_name
                FROM mail_messages m
                LEFT JOIN mail_folders f ON f.id = m.folder_id
                LEFT JOIN users u ON u.user_id = m.sent_by_user_id
                WHERE m.account_id = ? AND m.thread_key = ?
                ORDER BY m.email_date ASC, m.id ASC
                LIMIT 30
            ");
            $tStmt->bind_param('is', $accountId, $msg['thread_key']);
            $tStmt->execute();
            $threadRows = $tStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $tStmt->close();

            $formattedThread = [];
            foreach ($threadRows as $tr) {
                $tid = (int)$tr['id'];

                // Load attachments for this message
                $aStmt = $conn->prepare("SELECT id, filename, mime_type, size_bytes, content_id, is_inline FROM mail_attachments WHERE message_id = ? ORDER BY id ASC");
                $aStmt->bind_param('i', $tid);
                $aStmt->execute();
                $atts = $aStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $aStmt->close();

                $cidMap = [];
                $visibleAtts = [];
                foreach ($atts as $att) {
                    $att['id']         = (int)$att['id'];
                    $att['size_bytes'] = (int)$att['size_bytes'];
                    $att['is_inline']  = (int)$att['is_inline'];
                    if (!empty($att['content_id'])) {
                        $cidMap[strtolower($att['content_id'])] = $att['id'];
                    }
                    if (!$att['is_inline']) {
                        $visibleAtts[] = $att;
                    }
                }

                $rawHtml = (string)($tr['body_html'] ?? '');
                $rawText = (string)($tr['body_text'] ?? '');
                $hasRemote = false;

                if (trim($rawHtml) !== '') {
                    $san = HtmlSanitizer::sanitize($rawHtml, $cidMap, $allowRemote);
                    $safeHtml  = $san['html'];
                    $hasRemote = $san['has_remote_images'];
                } else {
                    $safeHtml = '<div style="white-space:pre-wrap;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;font-size:14px;line-height:1.65;color:#1e293b;">'
                              . nl2br(htmlspecialchars($rawText, ENT_QUOTES, 'UTF-8'))
                              . '</div>';
                }

                $formattedThread[] = [
                    'id'                 => $tid,
                    'folder_id'          => (int)$tr['folder_id'],
                    'folder_special_use' => $tr['folder_special_use'],
                    'folder_name'        => $tr['folder_name'],
                    'imap_uid'           => (int)$tr['imap_uid'],
                    'message_id_header'  => $tr['message_id_header'],
                    'in_reply_to'        => $tr['in_reply_to'],
                    'references_header'  => $tr['references_header'],
                    'from_name'          => $tr['from_name'],
                    'from_email'         => $tr['from_email'],
                    'to'                 => json_decode((string)$tr['to_json'], true) ?: [],
                    'cc'                 => json_decode((string)$tr['cc_json'], true) ?: [],
                    'bcc'                => json_decode((string)$tr['bcc_json'], true) ?: [],
                    'reply_to'           => $tr['reply_to'],
                    'subject'            => $tr['subject'],
                    'safe_html'          => $safeHtml,
                    'body_text'          => $rawText,
                    'has_remote_images'  => $hasRemote,
                    'attachments'        => $visibleAtts,
                    'is_seen'            => (int)$tr['is_seen'],
                    'is_starred'         => (int)$tr['is_starred'],
                    'is_answered'        => (int)$tr['is_answered'],
                    'sent_by_name'       => $tr['sent_by_name'],
                    'email_date'         => $tr['email_date'],
                    'crm_badge'          => lookupCrmBadge($conn, (string)$tr['from_email']),
                ];
            }

            $folderMeta = getFoldersForAccount($conn, $accountId);
            mailJson([
                'ok'            => true,
                'message_id'    => $messageId,
                'subject'       => $msg['subject'],
                'thread'        => $formattedThread,
                'folders'       => $folderMeta['folders'],
                'starred_count' => $folderMeta['starred_count'],
            ]);
        }

        // ── Mark Read / Unread (Syncs to Hostinger IMAP) ──────────────────────
        case 'mark_seen': {
            $ids    = array_values(array_filter(array_map('intval', (array)($input['message_ids'] ?? []))));
            $isSeen = !empty($input['is_seen']) ? 1 : 0;
            if (empty($ids)) mailJson(['ok' => false, 'message' => 'No messages selected.'], 400);

            $inSql = implode(',', $ids);
            $res = $conn->query("
                SELECT m.id, m.account_id, m.folder_id, m.imap_uid, f.remote_name
                FROM mail_messages m
                INNER JOIN mail_folders f ON f.id = m.folder_id
                WHERE m.id IN ({$inSql})
            ");
            $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
            if (empty($rows)) mailJson(['ok' => false, 'message' => 'Messages not found.'], 404);

            $accountId = (int)$rows[0]['account_id'];
            $acc = MailSyncService::getAuthorizedAccount($conn, $accountId, $userId, $isSuperAdmin, 'can_read');
            if (!$acc) mailJson(['ok' => false, 'message' => 'Access denied.'], 403);

            // Group by folder
            $byFolder = [];
            $validIds = [];
            foreach ($rows as $r) {
                if ((int)$r['account_id'] !== $accountId) continue;
                $validIds[] = (int)$r['id'];
                $byFolder[(int)$r['folder_id']]['remote'] = $r['remote_name'];
                $byFolder[(int)$r['folder_id']]['uids'][] = (int)$r['imap_uid'];
            }

            if (!empty($validIds)) {
                $vIn = implode(',', $validIds);
                $conn->query("UPDATE mail_messages SET is_seen = {$isSeen} WHERE id IN ({$vIn})");

                try {
                    $imap = MailSyncService::makeImapClient($acc);
                    $imap->connect();
                    foreach ($byFolder as $fid => $info) {
                        $imap->selectFolder($info['remote'], false);
                        $imap->storeFlags($info['uids'], ['\Seen'], $isSeen === 1);
                        MailSyncService::refreshFolderCounts($conn, $fid);
                    }
                    $imap->disconnect();
                } catch (Throwable $e) {
                    foreach (array_keys($byFolder) as $fid) {
                        MailSyncService::refreshFolderCounts($conn, $fid);
                    }
                }
            }

            $meta = getFoldersForAccount($conn, $accountId);
            mailJson(['ok' => true, 'folders' => $meta['folders'], 'starred_count' => $meta['starred_count']]);
        }

        // ── Toggle Starred (Syncs \Flagged to Hostinger IMAP) ─────────────────
        case 'toggle_star': {
            $messageId = (int)($input['message_id'] ?? 0);
            $stmt = $conn->prepare("
                SELECT m.id, m.account_id, m.folder_id, m.imap_uid, m.is_starred, f.remote_name
                FROM mail_messages m
                INNER JOIN mail_folders f ON f.id = m.folder_id
                WHERE m.id = ? LIMIT 1
            ");
            $stmt->bind_param('i', $messageId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$row) mailJson(['ok' => false, 'message' => 'Message not found.'], 404);
            $accountId = (int)$row['account_id'];
            $acc = MailSyncService::getAuthorizedAccount($conn, $accountId, $userId, $isSuperAdmin, 'can_read');
            if (!$acc) mailJson(['ok' => false, 'message' => 'Access denied.'], 403);

            $newStar = ((int)$row['is_starred'] === 1) ? 0 : 1;
            $conn->query("UPDATE mail_messages SET is_starred = {$newStar} WHERE id = {$messageId}");

            try {
                $imap = MailSyncService::makeImapClient($acc);
                $imap->connect();
                $imap->selectFolder($row['remote_name'], false);
                $imap->storeFlags([(int)$row['imap_uid']], ['\Flagged'], $newStar === 1);
                $imap->disconnect();
            } catch (Throwable $e) {
                error_log('IMAP star sync warning: ' . $e->getMessage());
            }

            $meta = getFoldersForAccount($conn, $accountId);
            mailJson(['ok' => true, 'is_starred' => $newStar, 'starred_count' => $meta['starred_count']]);
        }

        // ── Move Messages (Trash / Archive / Spam / Inbox / Custom) ───────────
        case 'move_messages': {
            $ids        = array_values(array_filter(array_map('intval', (array)($input['message_ids'] ?? []))));
            $targetUse  = trim((string)($input['target_special_use'] ?? ''));
            $targetFId  = (int)($input['target_folder_id'] ?? 0);

            if (empty($ids)) mailJson(['ok' => false, 'message' => 'No messages selected.'], 400);

            $inSql = implode(',', $ids);
            $res = $conn->query("
                SELECT m.id, m.account_id, m.folder_id, m.imap_uid, f.remote_name
                FROM mail_messages m
                INNER JOIN mail_folders f ON f.id = m.folder_id
                WHERE m.id IN ({$inSql})
            ");
            $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
            if (empty($rows)) mailJson(['ok' => false, 'message' => 'Messages not found.'], 404);

            $accountId = (int)$rows[0]['account_id'];
            $perm = ($targetUse === 'trash') ? 'can_delete' : 'can_read';
            $acc = MailSyncService::getAuthorizedAccount($conn, $accountId, $userId, $isSuperAdmin, $perm);
            if (!$acc) mailJson(['ok' => false, 'message' => 'You do not have permission for this action.'], 403);

            $targetFolder = null;
            if ($targetFId > 0) {
                $tf = $conn->prepare("SELECT * FROM mail_folders WHERE id = ? AND account_id = ? LIMIT 1");
                $tf->bind_param('ii', $targetFId, $accountId);
                $tf->execute();
                $targetFolder = $tf->get_result()->fetch_assoc();
                $tf->close();
            } elseif ($targetUse !== '') {
                $targetFolder = MailSyncService::getFolderBySpecialUse($conn, $accountId, $targetUse);
            }

            if (!$targetFolder) {
                mailJson(['ok' => false, 'message' => 'Target folder does not exist on this mailbox. Try syncing first.'], 400);
            }

            $byFolder = [];
            $validIds = [];
            foreach ($rows as $r) {
                if ((int)$r['account_id'] !== $accountId) continue;
                $validIds[] = (int)$r['id'];
                $byFolder[(int)$r['folder_id']]['remote'] = $r['remote_name'];
                $byFolder[(int)$r['folder_id']]['uids'][] = (int)$r['imap_uid'];
            }

            try {
                $imap = MailSyncService::makeImapClient($acc);
                $imap->connect();
                foreach ($byFolder as $fid => $info) {
                    if ($fid === (int)$targetFolder['id']) continue;
                    $imap->selectFolder($info['remote'], false);
                    $imap->moveMessages($info['uids'], $targetFolder['remote_name']);
                }
                $imap->disconnect();
            } catch (Throwable $e) {
                mailJson(['ok' => false, 'message' => 'Hostinger IMAP move failed: ' . $e->getMessage()], 500);
            }

            // Remove old folder rows and sync target folder so new UIDs are cleanly indexed
            if (!empty($validIds)) {
                $vIn = implode(',', $validIds);
                $conn->query("DELETE FROM mail_messages WHERE id IN ({$vIn})");
            }
            foreach (array_keys($byFolder) as $fid) {
                MailSyncService::refreshFolderCounts($conn, $fid);
            }
            MailSyncService::syncAccount($conn, $accountId, (int)$targetFolder['id'], 20);

            $meta = getFoldersForAccount($conn, $accountId);
            mailJson(['ok' => true, 'folders' => $meta['folders'], 'starred_count' => $meta['starred_count']]);
        }

        // ── Permanently Delete Messages ───────────────────────────────────────
        case 'delete_permanent': {
            $ids = array_values(array_filter(array_map('intval', (array)($input['message_ids'] ?? []))));
            if (empty($ids)) mailJson(['ok' => false, 'message' => 'No messages selected.'], 400);

            $inSql = implode(',', $ids);
            $res = $conn->query("
                SELECT m.id, m.account_id, m.folder_id, m.imap_uid, f.remote_name
                FROM mail_messages m
                INNER JOIN mail_folders f ON f.id = m.folder_id
                WHERE m.id IN ({$inSql})
            ");
            $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
            if (empty($rows)) mailJson(['ok' => false, 'message' => 'Messages not found.'], 404);

            $accountId = (int)$rows[0]['account_id'];
            $acc = MailSyncService::getAuthorizedAccount($conn, $accountId, $userId, $isSuperAdmin, 'can_delete');
            if (!$acc) mailJson(['ok' => false, 'message' => 'Delete permission denied for this mailbox.'], 403);

            $byFolder = [];
            $validIds = [];
            foreach ($rows as $r) {
                if ((int)$r['account_id'] !== $accountId) continue;
                $validIds[] = (int)$r['id'];
                $byFolder[(int)$r['folder_id']]['remote'] = $r['remote_name'];
                $byFolder[(int)$r['folder_id']]['uids'][] = (int)$r['imap_uid'];
            }

            try {
                $imap = MailSyncService::makeImapClient($acc);
                $imap->connect();
                foreach ($byFolder as $fid => $info) {
                    $imap->selectFolder($info['remote'], false);
                    $imap->deleteMessages($info['uids']);
                }
                $imap->disconnect();
            } catch (Throwable $e) {
                mailJson(['ok' => false, 'message' => 'Hostinger IMAP delete failed: ' . $e->getMessage()], 500);
            }

            if (!empty($validIds)) {
                $vIn = implode(',', $validIds);
                // Clean up cached attachment files on disk
                $aRes = $conn->query("SELECT storage_path FROM mail_attachments WHERE message_id IN ({$vIn}) AND storage_path IS NOT NULL");
                if ($aRes) {
                    while ($ar = $aRes->fetch_assoc()) {
                        $fp = MailSyncService::ATTACHMENT_DIR . '/' . $ar['storage_path'];
                        if (is_file($fp)) @unlink($fp);
                    }
                }
                $conn->query("DELETE FROM mail_attachments WHERE message_id IN ({$vIn})");
                $conn->query("DELETE FROM mail_messages WHERE id IN ({$vIn})");
            }

            foreach (array_keys($byFolder) as $fid) {
                MailSyncService::refreshFolderCounts($conn, $fid);
            }

            $meta = getFoldersForAccount($conn, $accountId);
            mailJson(['ok' => true, 'folders' => $meta['folders'], 'starred_count' => $meta['starred_count']]);
        }

        // ── Send Email (SMTP + IMAP Sent APPEND) ──────────────────────────────
        case 'send_email': {
            $accountId = (int)($input['account_id'] ?? 0);
            $acc = MailSyncService::getAuthorizedAccount($conn, $accountId, $userId, $isSuperAdmin, 'can_send');
            if (!$acc) mailJson(['ok' => false, 'message' => 'You do not have send permission for this mailbox.'], 403);

            $toRaw  = $input['to'] ?? '';
            $ccRaw  = $input['cc'] ?? '';
            $bccRaw = $input['bcc'] ?? '';
            if (is_string($toRaw) && strpos(trim($toRaw), '[') === 0)   $toRaw  = json_decode($toRaw, true) ?: [];
            if (is_string($ccRaw) && strpos(trim($ccRaw), '[') === 0)   $ccRaw  = json_decode($ccRaw, true) ?: [];
            if (is_string($bccRaw) && strpos(trim($bccRaw), '[') === 0) $bccRaw = json_decode($bccRaw, true) ?: [];

            $to  = SmtpClient::normalizeAddressList($toRaw);
            $cc  = SmtpClient::normalizeAddressList($ccRaw);
            $bcc = SmtpClient::normalizeAddressList($bccRaw);

            if (empty($to) && empty($cc) && empty($bcc)) {
                mailJson(['ok' => false, 'message' => 'Please enter at least one valid recipient email address.'], 400);
            }

            $subject  = trim((string)($input['subject'] ?? '')) ?: '(No Subject)';
            $bodyHtml = (string)($input['body_html'] ?? '');
            $draftId  = (int)($input['draft_id'] ?? 0);
            $replyId  = (int)($input['reply_to_message_id'] ?? 0);

            $inReplyTo     = null;
            $references    = null;
            $replyUid      = null;
            $replyRemote   = null;

            if ($replyId > 0) {
                $rStmt = $conn->prepare("
                    SELECT m.message_id_header, m.references_header, m.imap_uid, f.remote_name
                    FROM mail_messages m
                    INNER JOIN mail_folders f ON f.id = m.folder_id
                    WHERE m.id = ? AND m.account_id = ? LIMIT 1
                ");
                $rStmt->bind_param('ii', $replyId, $accountId);
                $rStmt->execute();
                if ($rr = $rStmt->get_result()->fetch_assoc()) {
                    $inReplyTo   = $rr['message_id_header'];
                    $references  = trim(($rr['references_header'] ? $rr['references_header'] . ' ' : '') . $rr['message_id_header']);
                    $replyUid    = (int)$rr['imap_uid'];
                    $replyRemote = $rr['remote_name'];
                }
                $rStmt->close();
            }

            // Collect uploaded attachments safely
            $attachments = [];
            $totalSize   = 0;
            $blockedExts = ['php', 'phtml', 'php3', 'php4', 'php5', 'phar', 'exe', 'bat', 'cmd', 'sh', 'com', 'msi', 'vbs', 'js', 'scr', 'dll'];

            if (!empty($_FILES['attachments'])) {
                $files = $_FILES['attachments'];
                $count = is_array($files['name']) ? count($files['name']) : 1;
                for ($i = 0; $i < $count; $i++) {
                    $err  = is_array($files['error']) ? $files['error'][$i] : $files['error'];
                    $tmp  = is_array($files['tmp_name']) ? $files['tmp_name'][$i] : $files['tmp_name'];
                    $name = is_array($files['name']) ? $files['name'][$i] : $files['name'];
                    $size = is_array($files['size']) ? (int)$files['size'][$i] : (int)$files['size'];

                    if ($err === UPLOAD_ERR_NO_FILE) continue;
                    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
                        mailJson(['ok' => false, 'message' => "Failed to upload attachment: {$name}"], 400);
                    }
                    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                    if (in_array($ext, $blockedExts, true)) {
                        mailJson(['ok' => false, 'message' => "File type .{$ext} is blocked for security."], 400);
                    }
                    $totalSize += $size;
                    if ($totalSize > MailSyncService::MAX_ATTACHMENT_BYTES) {
                        mailJson(['ok' => false, 'message' => 'Total attachments exceed Hostinger\'s 25 MB limit.'], 400);
                    }
                    $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
                    $mime  = $finfo ? (finfo_file($finfo, $tmp) ?: 'application/octet-stream') : 'application/octet-stream';
                    if ($finfo) finfo_close($finfo);

                    $attachments[] = [
                        'filename'  => basename($name),
                        'mime_type' => $mime,
                        'content'   => file_get_contents($tmp),
                    ];
                }
            }

            session_write_close();

            $res = MailSyncService::sendFromAccount($conn, $acc, $userId, [
                'to'                     => $to,
                'cc'                     => $cc,
                'bcc'                    => $bcc,
                'subject'                => $subject,
                'body_html'              => $bodyHtml,
                'in_reply_to'            => $inReplyTo,
                'references'             => $references,
                'reply_to_message_id'    => $replyId,
                'reply_to_imap_uid'      => $replyUid,
                'reply_to_remote_folder' => $replyRemote,
                'attachments'            => $attachments,
            ]);

            // Remove draft if sent from draft
            if ($draftId > 0) {
                $dd = $conn->prepare("DELETE FROM mail_drafts WHERE id = ? AND user_id = ?");
                $dd->bind_param('ii', $draftId, $userId);
                $dd->execute();
                $dd->close();
            }

            $meta = getFoldersForAccount($conn, $accountId);
            mailJson([
                'ok'           => true,
                'message'      => 'Email sent successfully.',
                'message_id'   => $res['message_id'],
                'synced_sent'  => $res['synced_sent'],
                'folders'      => $meta['folders'],
                'drafts_count' => $meta['drafts_count'],
            ]);
        }

        // ── Save / Update Draft ───────────────────────────────────────────────
        case 'save_draft': {
            $accountId = (int)($input['account_id'] ?? 0);
            $acc = MailSyncService::getAuthorizedAccount($conn, $accountId, $userId, $isSuperAdmin, 'can_send');
            if (!$acc) mailJson(['ok' => false, 'message' => 'Access denied.'], 403);

            $draftId = (int)($input['draft_id'] ?? 0);
            $replyId = !empty($input['reply_to_message_id']) ? (int)$input['reply_to_message_id'] : null;
            $mode    = in_array($input['mode'] ?? 'new', ['new', 'reply', 'reply_all', 'forward'], true) ? $input['mode'] : 'new';
            $toJson  = json_encode(SmtpClient::normalizeAddressList($input['to'] ?? []), JSON_UNESCAPED_UNICODE);
            $ccJson  = json_encode(SmtpClient::normalizeAddressList($input['cc'] ?? []), JSON_UNESCAPED_UNICODE);
            $bccJson = json_encode(SmtpClient::normalizeAddressList($input['bcc'] ?? []), JSON_UNESCAPED_UNICODE);
            $subject = trim((string)($input['subject'] ?? ''));
            $body    = (string)($input['body_html'] ?? '');

            if ($draftId > 0) {
                $stmt = $conn->prepare("
                    UPDATE mail_drafts
                    SET account_id = ?, to_json = ?, cc_json = ?, bcc_json = ?, subject = ?, body_html = ?
                    WHERE id = ? AND user_id = ?
                ");
                $stmt->bind_param('isssssii', $accountId, $toJson, $ccJson, $bccJson, $subject, $body, $draftId, $userId);
                $stmt->execute();
                $stmt->close();
            } else {
                $stmt = $conn->prepare("
                    INSERT INTO mail_drafts (account_id, user_id, reply_to_message_id, mode, to_json, cc_json, bcc_json, subject, body_html)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->bind_param('iiissssss', $accountId, $userId, $replyId, $mode, $toJson, $ccJson, $bccJson, $subject, $body);
                $stmt->execute();
                $draftId = (int)$conn->insert_id;
                $stmt->close();
            }

            $meta = getFoldersForAccount($conn, $accountId);
            mailJson(['ok' => true, 'draft_id' => $draftId, 'drafts_count' => $meta['drafts_count']]);
        }

        // ── Delete Draft ──────────────────────────────────────────────────────
        case 'delete_draft': {
            $draftId   = (int)($input['draft_id'] ?? 0);
            $accountId = (int)($input['account_id'] ?? 0);
            $stmt = $conn->prepare("DELETE FROM mail_drafts WHERE id = ? AND user_id = ?");
            $stmt->bind_param('ii', $draftId, $userId);
            $stmt->execute();
            $stmt->close();

            $meta = $accountId > 0 ? getFoldersForAccount($conn, $accountId) : ['drafts_count' => 0];
            mailJson(['ok' => true, 'drafts_count' => $meta['drafts_count']]);
        }

        // ── Recipient Autocomplete (Staff, Clients, Leads, Mail History) ──────
        case 'autocomplete_contacts': {
            $q = trim((string)($input['q'] ?? ''));
            if (strlen($q) < 1) mailJson(['ok' => true, 'contacts' => []]);
            $like = '%' . $q . '%';
            $contacts = [];

            // Staff
            $s = @$conn->prepare("SELECT name, email, role FROM users WHERE role NOT IN ('student', 'client', 'client_sub') AND email IS NOT NULL AND email != '' AND (name LIKE ? OR email LIKE ?) LIMIT 6");
            if ($s) {
                $s->bind_param('ss', $like, $like);
                $s->execute();
                $r = $s->get_result();
                while ($row = $r->fetch_assoc()) {
                    $k = strtolower($row['email']);
                    $contacts[$k] = ['name' => $row['name'], 'email' => $row['email'], 'tag' => 'Staff'];
                }
                $s->close();
            }

            // Clients
            $s = @$conn->prepare("SELECT client_name AS name, email, company FROM clients WHERE email IS NOT NULL AND email != '' AND (client_name LIKE ? OR company LIKE ? OR email LIKE ?) LIMIT 6");
            if ($s) {
                $s->bind_param('sss', $like, $like, $like);
                $s->execute();
                $r = $s->get_result();
                while ($row = $r->fetch_assoc()) {
                    $k = strtolower($row['email']);
                    if (!isset($contacts[$k])) {
                        $contacts[$k] = ['name' => $row['name'], 'email' => $row['email'], 'tag' => 'Client'];
                    }
                }
                $s->close();
            }

            // Leads
            $s = @$conn->prepare("SELECT name, email FROM leads WHERE email IS NOT NULL AND email != '' AND (name LIKE ? OR company LIKE ? OR email LIKE ?) LIMIT 6");
            if ($s) {
                $s->bind_param('sss', $like, $like, $like);
                $s->execute();
                $r = $s->get_result();
                while ($row = $r->fetch_assoc()) {
                    $k = strtolower($row['email']);
                    if (!isset($contacts[$k])) {
                        $contacts[$k] = ['name' => $row['name'], 'email' => $row['email'], 'tag' => 'Lead'];
                    }
                }
                $s->close();
            }

            // Recent mail history
            $s = @$conn->prepare("SELECT DISTINCT from_name AS name, from_email AS email FROM mail_messages WHERE from_email != '' AND (from_name LIKE ? OR from_email LIKE ?) ORDER BY email_date DESC LIMIT 8");
            if ($s) {
                $s->bind_param('ss', $like, $like);
                $s->execute();
                $r = $s->get_result();
                while ($row = $r->fetch_assoc()) {
                    $k = strtolower($row['email']);
                    if (!isset($contacts[$k])) {
                        $contacts[$k] = ['name' => $row['name'], 'email' => $row['email'], 'tag' => 'Recent'];
                    }
                }
                $s->close();
            }

            mailJson(['ok' => true, 'contacts' => array_values(array_slice($contacts, 0, 10))]);
        }

        // ── Save Personal Email Signature (Any Internal Staff) ────────────────
        case 'save_signature': {
            $accountId = max(0, (int)($input['account_id'] ?? 0));
            $rawSig    = (string)($input['signature_html'] ?? '');
            $cleanSig  = HtmlSanitizer::sanitize($rawSig, [], true)['html'];

            $stmt = $conn->prepare("
                INSERT INTO mail_user_signatures (user_id, account_id, signature_html)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE signature_html = VALUES(signature_html)
            ");
            $stmt->bind_param('iis', $userId, $accountId, $cleanSig);
            $stmt->execute();
            $stmt->close();

            mailJson(['ok' => true, 'message' => 'Signature saved.', 'signature_html' => $cleanSig]);
        }

        // ══════════════════════════════════════════════════════════════════════
        //  SUPER ADMIN ONLY — MAILBOX PROVISIONING & DELEGATION
        // ══════════════════════════════════════════════════════════════════════
        case 'admin_list_accounts': {
            if (!$isSuperAdmin) mailJson(['ok' => false, 'message' => 'Super Admin access required.'], 403);

            $res = $conn->query("
                SELECT a.id, a.owner_user_id, a.account_type, a.provider_preset, a.display_name,
                       a.email_address, a.imap_host, a.imap_port, a.imap_encryption,
                       a.smtp_host, a.smtp_port, a.smtp_encryption, a.username,
                       a.signature_html, a.is_system_sender, a.is_active,
                       a.last_sync_at, a.last_sync_error, a.created_at,
                       u.name AS owner_name,
                       (SELECT COUNT(*) FROM mail_messages m WHERE m.account_id = a.id) AS cached_messages
                FROM mail_accounts a
                LEFT JOIN users u ON u.user_id = a.owner_user_id
                ORDER BY a.is_system_sender DESC, a.account_type ASC, a.display_name ASC
            ");
            $accounts = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];

            foreach ($accounts as &$a) {
                $aid = (int)$a['id'];
                $a['id']               = $aid;
                $a['owner_user_id']    = $a['owner_user_id'] !== null ? (int)$a['owner_user_id'] : null;
                $a['imap_port']        = (int)$a['imap_port'];
                $a['smtp_port']        = (int)$a['smtp_port'];
                $a['is_system_sender'] = (int)$a['is_system_sender'];
                $a['is_active']        = (int)$a['is_active'];
                $a['cached_messages']  = (int)$a['cached_messages'];

                $accRes = $conn->query("
                    SELECT acc.user_id, acc.can_read, acc.can_send, acc.can_delete, u.name, u.role, u.email
                    FROM mail_account_access acc
                    INNER JOIN users u ON u.user_id = acc.user_id
                    WHERE acc.account_id = {$aid}
                    ORDER BY u.name ASC
                ");
                $a['access_list'] = $accRes ? $accRes->fetch_all(MYSQLI_ASSOC) : [];
            }

            // Staff directory for assignment picker
            $staffRes = $conn->query("
                SELECT user_id, name, email, role
                FROM users
                WHERE role NOT IN ('student', 'client', 'client_sub')
                  AND (status = 'active' OR status IS NULL)
                ORDER BY name ASC
            ");
            $staff = $staffRes ? $staffRes->fetch_all(MYSQLI_ASSOC) : [];

            mailJson(['ok' => true, 'accounts' => $accounts, 'staff' => $staff]);
        }

        case 'admin_test_connection': {
            if (!$isSuperAdmin) mailJson(['ok' => false, 'message' => 'Super Admin access required.'], 403);

            $accountId = (int)($input['account_id'] ?? 0);
            $imapHost  = trim((string)($input['imap_host'] ?? 'imap.hostinger.com'));
            $imapPort  = (int)($input['imap_port'] ?? 993);
            $imapEnc   = trim((string)($input['imap_encryption'] ?? 'ssl'));
            $smtpHost  = trim((string)($input['smtp_host'] ?? 'smtp.hostinger.com'));
            $smtpPort  = (int)($input['smtp_port'] ?? 465);
            $smtpEnc   = trim((string)($input['smtp_encryption'] ?? 'ssl'));
            $username  = trim((string)($input['username'] ?? ($input['email_address'] ?? '')));
            $password  = (string)($input['password'] ?? '');

            // If editing an existing mailbox and password left blank, load stored encrypted password
            if ($password === '' && $accountId > 0) {
                $stmt = $conn->prepare("SELECT password_enc, username, imap_host, imap_port, imap_encryption, smtp_host, smtp_port, smtp_encryption FROM mail_accounts WHERE id = ? LIMIT 1");
                $stmt->bind_param('i', $accountId);
                $stmt->execute();
                $existing = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($existing) {
                    $password = MailCrypto::decrypt((string)$existing['password_enc']);
                    if ($username === '') $username = $existing['username'];
                }
            }

            if ($username === '' || $password === '') {
                mailJson(['ok' => false, 'message' => 'Email/username and password are required to test connection.'], 400);
            }

            session_write_close();

            $imap = new ImapClient($imapHost, $imapPort, $imapEnc, $username, $password, 15);
            $imapRes = $imap->testConnection();

            $smtp = new SmtpClient($smtpHost, $smtpPort, $smtpEnc, $username, $password, 15);
            $smtpRes = $smtp->testConnection();

            mailJson([
                'ok'   => ($imapRes['ok'] && $smtpRes['ok']),
                'imap' => $imapRes,
                'smtp' => $smtpRes,
            ]);
        }

        case 'admin_save_account': {
            if (!$isSuperAdmin) mailJson(['ok' => false, 'message' => 'Super Admin access required.'], 403);

            $accountId      = (int)($input['id'] ?? 0);
            $accountType    = ($input['account_type'] ?? 'personal') === 'shared' ? 'shared' : 'personal';
            $providerPreset = in_array($input['provider_preset'] ?? 'hostinger', ['hostinger', 'titan', 'custom'], true) ? $input['provider_preset'] : 'hostinger';
            $ownerUserId    = ($accountType === 'personal' && !empty($input['owner_user_id'])) ? (int)$input['owner_user_id'] : null;
            $displayName    = trim((string)($input['display_name'] ?? ''));
            $emailAddress   = strtolower(trim((string)($input['email_address'] ?? '')));
            $username       = trim((string)($input['username'] ?? '')) ?: $emailAddress;
            $passwordPlain  = (string)($input['password'] ?? '');
            $imapHost       = trim((string)($input['imap_host'] ?? 'imap.hostinger.com'));
            $imapPort       = max(1, (int)($input['imap_port'] ?? 993));
            $imapEnc        = in_array($input['imap_encryption'] ?? 'ssl', ['ssl', 'tls', 'none'], true) ? $input['imap_encryption'] : 'ssl';
            $smtpHost       = trim((string)($input['smtp_host'] ?? 'smtp.hostinger.com'));
            $smtpPort       = max(1, (int)($input['smtp_port'] ?? 465));
            $smtpEnc        = in_array($input['smtp_encryption'] ?? 'ssl', ['ssl', 'tls', 'none'], true) ? $input['smtp_encryption'] : 'ssl';
            $isSystemSender = !empty($input['is_system_sender']) ? 1 : 0;
            $isActive       = isset($input['is_active']) ? (!empty($input['is_active']) ? 1 : 0) : 1;
            $signatureHtml  = HtmlSanitizer::sanitize((string)($input['signature_html'] ?? ''), [], true)['html'];
            $accessList     = is_array($input['access_list'] ?? null) ? $input['access_list'] : [];

            if (!filter_var($emailAddress, FILTER_VALIDATE_EMAIL)) {
                mailJson(['ok' => false, 'message' => 'Please enter a valid Hostinger email address.'], 400);
            }
            if ($displayName === '') {
                $displayName = ucfirst(explode('@', $emailAddress)[0]);
            }

            if ($isSystemSender === 1) {
                $conn->query("UPDATE mail_accounts SET is_system_sender = 0");
            }

            if ($accountId > 0) {
                if ($passwordPlain !== '') {
                    $passEnc = MailCrypto::encrypt($passwordPlain);
                    $stmt = $conn->prepare("
                        UPDATE mail_accounts
                        SET owner_user_id = ?, account_type = ?, provider_preset = ?, display_name = ?,
                            email_address = ?, imap_host = ?, imap_port = ?, imap_encryption = ?,
                            smtp_host = ?, smtp_port = ?, smtp_encryption = ?, username = ?,
                            password_enc = ?, signature_html = ?, is_system_sender = ?, is_active = ?
                        WHERE id = ?
                    ");
                    $stmt->bind_param(
                        'isssssississssiii',
                        $ownerUserId, $accountType, $providerPreset, $displayName,
                        $emailAddress, $imapHost, $imapPort, $imapEnc,
                        $smtpHost, $smtpPort, $smtpEnc, $username,
                        $passEnc, $signatureHtml, $isSystemSender, $isActive, $accountId
                    );
                } else {
                    $stmt = $conn->prepare("
                        UPDATE mail_accounts
                        SET owner_user_id = ?, account_type = ?, provider_preset = ?, display_name = ?,
                            email_address = ?, imap_host = ?, imap_port = ?, imap_encryption = ?,
                            smtp_host = ?, smtp_port = ?, smtp_encryption = ?, username = ?,
                            signature_html = ?, is_system_sender = ?, is_active = ?
                        WHERE id = ?
                    ");
                    $stmt->bind_param(
                        'isssssississsiii',
                        $ownerUserId, $accountType, $providerPreset, $displayName,
                        $emailAddress, $imapHost, $imapPort, $imapEnc,
                        $smtpHost, $smtpPort, $smtpEnc, $username,
                        $signatureHtml, $isSystemSender, $isActive, $accountId
                    );
                }
                if (!$stmt->execute()) {
                    $err = $stmt->error;
                    $stmt->close();
                    mailJson(['ok' => false, 'message' => 'Failed to update mailbox: ' . $err], 400);
                }
                $stmt->close();
            } else {
                if ($passwordPlain === '') {
                    mailJson(['ok' => false, 'message' => 'Mailbox password is required when adding a new account.'], 400);
                }
                $passEnc = MailCrypto::encrypt($passwordPlain);
                $stmt = $conn->prepare("
                    INSERT INTO mail_accounts (
                        owner_user_id, account_type, provider_preset, display_name, email_address,
                        imap_host, imap_port, imap_encryption, smtp_host, smtp_port, smtp_encryption,
                        username, password_enc, signature_html, is_system_sender, is_active, created_by
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->bind_param(
                    'isssssississssiii',
                    $ownerUserId, $accountType, $providerPreset, $displayName, $emailAddress,
                    $imapHost, $imapPort, $imapEnc, $smtpHost, $smtpPort, $smtpEnc,
                    $username, $passEnc, $signatureHtml, $isSystemSender, $isActive, $userId
                );
                if (!$stmt->execute()) {
                    $err = $stmt->error;
                    $stmt->close();
                    mailJson(['ok' => false, 'message' => 'Failed to create mailbox (is this email already added?): ' . $err], 400);
                }
                $accountId = (int)$conn->insert_id;
                $stmt->close();
            }

            // Replace delegation access entries
            $delAcc = $conn->prepare("DELETE FROM mail_account_access WHERE account_id = ?");
            $delAcc->bind_param('i', $accountId);
            $delAcc->execute();
            $delAcc->close();

            if ($accountType === 'personal' && $ownerUserId) {
                $insOwn = $conn->prepare("INSERT IGNORE INTO mail_account_access (account_id, user_id, can_read, can_send, can_delete, is_default) VALUES (?, ?, 1, 1, 1, 1)");
                $insOwn->bind_param('ii', $accountId, $ownerUserId);
                $insOwn->execute();
                $insOwn->close();
            }

            foreach ($accessList as $entry) {
                $uid = (int)($entry['user_id'] ?? 0);
                if ($uid <= 0) continue;
                $cr = !empty($entry['can_read']) ? 1 : 0;
                $cs = !empty($entry['can_send']) ? 1 : 0;
                $cd = !empty($entry['can_delete']) ? 1 : 0;
                if (!$cr && !$cs && !$cd) continue;
                $ins = $conn->prepare("
                    INSERT INTO mail_account_access (account_id, user_id, can_read, can_send, can_delete)
                    VALUES (?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE can_read = VALUES(can_read), can_send = VALUES(can_send), can_delete = VALUES(can_delete)
                ");
                $ins->bind_param('iiiii', $accountId, $uid, $cr, $cs, $cd);
                $ins->execute();
                $ins->close();
            }

            // Trigger initial sync cleanly if requested
            $syncRes = null;
            if (!empty($input['sync_now']) && $isActive) {
                session_write_close();
                $syncRes = MailSyncService::syncAccount($conn, $accountId, null, 25);
            }

            mailJson([
                'ok'         => true,
                'message'    => 'Mailbox saved successfully.',
                'account_id' => $accountId,
                'sync'       => $syncRes,
            ]);
        }

        case 'admin_delete_account': {
            if (!$isSuperAdmin) mailJson(['ok' => false, 'message' => 'Super Admin access required.'], 403);
            $accountId = (int)($input['account_id'] ?? 0);
            if ($accountId <= 0) mailJson(['ok' => false, 'message' => 'Invalid mailbox ID.'], 400);

            // Clean cached attachments on disk
            $aRes = $conn->query("
                SELECT ma.storage_path FROM mail_attachments ma
                INNER JOIN mail_messages m ON m.id = ma.message_id
                WHERE m.account_id = {$accountId} AND ma.storage_path IS NOT NULL
            ");
            if ($aRes) {
                while ($ar = $aRes->fetch_assoc()) {
                    $fp = MailSyncService::ATTACHMENT_DIR . '/' . $ar['storage_path'];
                    if (is_file($fp)) @unlink($fp);
                }
            }
            $conn->query("DELETE ma FROM mail_attachments ma INNER JOIN mail_messages m ON m.id = ma.message_id WHERE m.account_id = {$accountId}");
            $conn->query("DELETE FROM mail_messages WHERE account_id = {$accountId}");
            $conn->query("DELETE FROM mail_folders WHERE account_id = {$accountId}");
            $conn->query("DELETE FROM mail_drafts WHERE account_id = {$accountId}");
            $conn->query("DELETE FROM mail_account_access WHERE account_id = {$accountId}");
            $conn->query("DELETE FROM mail_user_signatures WHERE account_id = {$accountId}");
            $conn->query("DELETE FROM mail_accounts WHERE id = {$accountId}");

            mailJson(['ok' => true, 'message' => 'Mailbox removed from dashboard. (Your Hostinger server mailbox is untouched.)']);
        }

        default:
            mailJson(['ok' => false, 'message' => 'Unknown mailbox action.'], 400);
    }
} catch (Throwable $e) {
    error_log('mail_api error [' . $action . ']: ' . $e->getMessage());
    mailJson(['ok' => false, 'message' => $e->getMessage()], 500);
}
