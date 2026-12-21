<?php
/**
 * admin/newsletter_api.php
 * Authenticated JSON & CSV endpoint for Graphicafix Email Marketing & Personalized Campaigns.
 */
ob_start();
require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/marketing_mailer.php';
while (ob_get_level() > 0) {
    ob_end_clean();
}

$action = trim((string)($_REQUEST['action'] ?? ''));

// Download sample CSV template (GET)
if ($action === 'sample_csv' || $action === 'sample_csv_per_row') {
    if (empty($_SESSION['user_id'])) {
        http_response_code(401);
        exit('Unauthorized');
    }
    $role = gfx_normalize_role($_SESSION['role'] ?? '');
    if (!gfx_has_module_access($role, 'newsletter')) {
        http_response_code(403);
        exit('Forbidden');
    }
    $isPerRow = ($action === 'sample_csv_per_row' || trim((string)($_GET['mode'] ?? '')) === 'per_row');
    header('Content-Type: text/csv; charset=utf-8');
    if ($isPerRow) {
        header('Content-Disposition: attachment; filename="graphicafix_per_row_campaign_sample.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['contact_person', 'company', 'email', 'subject', 'email_body']);
        fputcsv($out, [
            'Ahmed Khan',
            'Apex Builders',
            'ahmed@example.com',
            'Website & Branding Refresh for Apex Builders',
            "Hi Ahmed,\n\nI noticed Apex Builders recently expanded its residential portfolio. Our team at Graphicafix helps real estate brands modernize their websites and visual identity to generate higher-quality buyer inquiries.\n\nWould you be open to a quick 10-minute call this week?\n\nBest regards,\nGraphicafix Team",
        ]);
        fputcsv($out, [
            'Sara Malik',
            'Nova Studio',
            'sara@example.com',
            'Quick Idea for Nova Studio Digital Presence',
            "Hi Sara,\n\nReally admired Nova Studio's recent showcase. We specialize in conversion-focused web design and social media campaigns tailored for creative studios.\n\nHappy to send over 2–3 tailored ideas for Nova Studio if you're interested.\n\nWarm regards,\nGraphicafix Team",
        ]);
        fputcsv($out, [
            'Metro Retail',
            'Metro Retail',
            'marketing@metroretail.example.com',
            'Boosting Online Sales for Metro Retail',
            "Hello Metro Retail Team,\n\nWe've helped retail businesses streamline their e-commerce storefront and ad creatives for stronger ROI.\n\nLet us know if you'd like a complimentary quick audit of your current digital channels.\n\nRegards,\nGraphicafix Team",
        ]);
        fclose($out);
        exit;
    }
    header('Content-Disposition: attachment; filename="graphicafix_campaign_sample.csv"');
    echo "email,name,company,service,offer_code\r\n";
    echo "ahmed@example.com,Ahmed Khan,Apex Builders,Brand Identity,GFX20\r\n";
    echo "sara@example.com,Sara Malik,Nova Studio,Website Redesign,NOVA15\r\n";
    echo "usman@example.com,Usman Ali,Metro Retail,Social Media Marketing,GROW10\r\n";
    exit;
}

header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'Authentication required.']);
    exit;
}

$userId = (int)$_SESSION['user_id'];
$stUser = $conn->prepare("SELECT user_id, name, email, role, status, module_overrides FROM `users` WHERE `user_id` = ? LIMIT 1");
if (!$stUser) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Database error.']);
    exit;
}
$stUser->bind_param('i', $userId);
$stUser->execute();
$uRow = $stUser->get_result()->fetch_assoc();
$stUser->close();

if (!$uRow || strtolower(trim((string)($uRow['status'] ?? 'active'))) !== 'active') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Account inactive.']);
    exit;
}

$role = gfx_normalize_role($uRow['role'] ?? '');
if (function_exists('gfx_set_current_user_permissions')) {
    gfx_set_current_user_permissions($userId, $role, $uRow['module_overrides'] ?? null);
}
if (!gfx_has_module_access($role, 'newsletter')) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Access denied to Newsletter & Email Marketing.']);
    exit;
}

ensure_marketing_schema($conn);

// Enforce CSRF on all state-changing actions
$mutatingActions = [
    'parse_csv', 'create_campaign', 'process_batch', 'campaign_status',
    'send_test', 'save_smtp', 'test_smtp',
    'add_subscriber', 'toggle_subscriber', 'delete_subscriber',
    'add_suppression', 'remove_suppression', 'retry_failed'
];
if (in_array($action, $mutatingActions, true)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'message' => 'POST method required.']);
        exit;
    }
    gfx_require_csrf(true);
}

try {
    switch ($action) {

        // ── 1. Parse uploaded CSV & return stats, merge variables, and preview rows ──
        case 'parse_csv':
            $csvText = '';
            if (!empty($_FILES['csv_file']['tmp_name']) && is_uploaded_file($_FILES['csv_file']['tmp_name'])) {
                if ((int)$_FILES['csv_file']['size'] > 5 * 1024 * 1024) {
                    echo json_encode(['ok' => false, 'message' => 'CSV file exceeds 5 MB limit.']);
                    exit;
                }
                $csvText = (string)file_get_contents($_FILES['csv_file']['tmp_name']);
            } elseif (!empty($_POST['csv_text'])) {
                $csvText = (string)$_POST['csv_text'];
            } else {
                echo json_encode(['ok' => false, 'message' => 'Please select a CSV file or paste recipient data.']);
                exit;
            }

            $csvMode = trim((string)($_POST['csv_mode'] ?? 'template'));
            $requirePerRow = ($csvMode === 'per_row');
            $suppressed = gfx_marketing_get_suppressed_map($conn);
            $parsed = gfx_marketing_parse_csv_string($csvText, $suppressed, 10000, $requirePerRow);
            if (empty($parsed['ok'])) {
                echo json_encode(['ok' => false, 'message' => $parsed['error'] ?? 'Failed to parse CSV.']);
                exit;
            }
            if ($requirePerRow && empty($parsed['recipients'])) {
                echo json_encode(['ok' => false, 'message' => 'No valid rows found with an email, subject, and email body. Check your CSV columns and values.']);
                exit;
            }

            // Store parsed CSV securely in a temporary server-side upload token so launch doesn't re-upload
            $token = bin2hex(random_bytes(16));
            $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gfx_csv_uploads';
            if (!is_dir($tmpDir)) {
                @mkdir($tmpDir, 0750, true);
            }
            // Cleanup old staged CSVs (> 6 hours)
            foreach (glob($tmpDir . DIRECTORY_SEPARATOR . 'csv_*.json') ?: [] as $old) {
                if (@filemtime($old) < time() - 21600) {
                    @unlink($old);
                }
            }
            file_put_contents(
                $tmpDir . DIRECTORY_SEPARATOR . "csv_{$userId}_{$token}.json",
                json_encode([
                    'csv_mode'            => $csvMode,
                    'subject_column'      => $parsed['subject_column'] ?? null,
                    'body_column'         => $parsed['body_column'] ?? null,
                    'has_per_row_content' => !empty($parsed['has_per_row_content']),
                    'merge_fields'        => $parsed['merge_fields'],
                    'stats'               => $parsed['stats'],
                    'recipients'          => $parsed['recipients'],
                ])
            );

            echo json_encode([
                'ok'                  => true,
                'csv_token'           => $token,
                'csv_mode'            => $csvMode,
                'columns'             => $parsed['columns'],
                'subject_column'      => $parsed['subject_column'] ?? null,
                'body_column'         => $parsed['body_column'] ?? null,
                'has_per_row_content' => !empty($parsed['has_per_row_content']),
                'merge_fields'        => $parsed['merge_fields'],
                'stats'               => $parsed['stats'],
                'samples'             => array_slice($parsed['recipients'], 0, $requirePerRow ? 15 : 8),
            ]);
            break;

        // ── 2. Preview built-in audience count & sample merge records ──
        case 'preview_audience':
            $audience = trim((string)($_GET['audience'] ?? 'Subscribers'));
            $res = gfx_marketing_fetch_audience($conn, $audience);
            $mergeFields = ['first_name', 'name', 'email', 'company'];
            if ($audience === 'CRM Leads') {
                $mergeFields[] = 'service';
            }
            echo json_encode([
                'ok'                 => true,
                'audience'           => $audience,
                'valid_count'        => count($res['recipients']),
                'skipped_suppressed' => $res['skipped_suppressed'],
                'skipped_invalid'    => $res['skipped_invalid'],
                'merge_fields'       => $mergeFields,
                'samples'            => array_slice($res['recipients'], 0, 5),
            ]);
            break;

        // ── 3. Pre-send deliverability & spam check ──
        case 'spam_check':
            $subject = (string)($_REQUEST['subject'] ?? '');
            $body    = (string)($_REQUEST['body_html'] ?? '');
            $smtpCfg = gfx_marketing_resolve_smtp($conn);
            echo json_encode([
                'ok'    => true,
                'check' => gfx_marketing_spam_check($subject, $body, $smtpCfg),
            ]);
            break;

        // ── 4. Send a personalized test email to a single address ──
        case 'send_test':
            $testEmail = strtolower(trim((string)($_POST['test_email'] ?? '')));
            $subject   = trim((string)($_POST['subject'] ?? ''));
            $category  = trim((string)($_POST['category'] ?? 'Newsletter'));
            $bodyHtml  = trim((string)($_POST['body_html'] ?? ''));
            $sampleRaw = (string)($_POST['sample_merge'] ?? '{}');
            $sample    = json_decode($sampleRaw, true);
            if (!is_array($sample)) $sample = [];

            if (!filter_var($testEmail, FILTER_VALIDATE_EMAIL)) {
                echo json_encode(['ok' => false, 'message' => 'Please enter a valid test email address.']);
                exit;
            }
            if ($subject === '' || $bodyHtml === '' || $bodyHtml === '<p><br></p>') {
                echo json_encode(['ok' => false, 'message' => 'Subject and message body are required before sending a test.']);
                exit;
            }

            $smtpCfg = gfx_marketing_resolve_smtp($conn);
            if (!$smtpCfg['ready']) {
                echo json_encode(['ok' => false, 'message' => $smtpCfg['error']]);
                exit;
            }

            if (empty($sample['name'])) {
                $sample['name'] = $uRow['name'] ?? 'Test Recipient';
            }
            if (empty($sample['first_name'])) {
                $sample['first_name'] = gfx_marketing_extract_first_name($sample['name']);
            }
            if (empty($sample['company'])) {
                $sample['company'] = 'Graphicafix';
            }

            $smtp = new SmtpClient($smtpCfg['host'], $smtpCfg['port'], $smtpCfg['encryption'], $smtpCfg['username'], $smtpCfg['password'], 25);
            $res = gfx_marketing_send_single_email(
                $smtp,
                $smtpCfg,
                $testEmail,
                (string)$sample['name'],
                '[TEST] ' . $subject,
                $bodyHtml,
                $category,
                $sample,
                0
            );

            echo json_encode([
                'ok'         => true,
                'message'    => "Personalized test email sent to {$testEmail} via {$smtpCfg['source_label']}.",
                'message_id' => $res['message_id'] ?? '',
            ]);
            break;

        // ── 5. Create & queue a personalized campaign (and optionally process first batch immediately) ──
        case 'create_campaign':
            $subject        = trim((string)($_POST['subject'] ?? ''));
            $campaignName   = trim((string)($_POST['campaign_name'] ?? ''));
            $category       = trim((string)($_POST['category'] ?? 'Newsletter'));
            $bodyHtml       = trim((string)($_POST['body_html'] ?? ''));
            $audienceMode   = trim((string)($_POST['audience_mode'] ?? 'Subscribers'));
            $campaignMode   = trim((string)($_POST['campaign_mode'] ?? 'template'));
            $csvToken       = preg_replace('/[^a-f0-9]/', '', (string)($_POST['csv_token'] ?? ''));
            $csvLabel       = trim((string)($_POST['csv_label'] ?? 'CSV Upload'));
            $pasteText      = trim((string)($_POST['paste_list'] ?? ''));
            $startImmediate = !empty($_POST['send_first_batch']);

            $isPerRowMode = ($campaignMode === 'csv_per_row' || $audienceMode === 'csv_per_row' || $audienceMode === 'paste_per_row');

            if (!$isPerRowMode && ($subject === '' || $bodyHtml === '' || $bodyHtml === '<p><br></p>')) {
                echo json_encode(['ok' => false, 'message' => 'Subject and message body are required.']);
                exit;
            }

            $smtpCfg = gfx_marketing_resolve_smtp($conn);
            if (!$smtpCfg['ready']) {
                echo json_encode(['ok' => false, 'message' => $smtpCfg['error']]);
                exit;
            }

            $recipients  = [];
            $mergeFields = ['first_name', 'name', 'email', 'company'];
            $audienceTag = $audienceMode;

            if ($audienceMode === 'csv_upload' || $audienceMode === 'csv_per_row') {
                $tmpPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gfx_csv_uploads' . DIRECTORY_SEPARATOR . "csv_{$userId}_{$csvToken}.json";
                if ($csvToken === '' || !is_file($tmpPath)) {
                    echo json_encode(['ok' => false, 'message' => 'Uploaded CSV session expired. Please re-upload your CSV file.']);
                    exit;
                }
                $staged = json_decode((string)file_get_contents($tmpPath), true);
                if (!is_array($staged) || empty($staged['recipients'])) {
                    echo json_encode(['ok' => false, 'message' => 'No valid recipients found in the uploaded CSV.']);
                    exit;
                }
                $recipients  = $staged['recipients'];
                $mergeFields = $staged['merge_fields'] ?? $mergeFields;
                $prefix      = $isPerRowMode ? 'CSV Per-Row: ' : 'CSV: ';
                $audienceTag = $prefix . substr($csvLabel !== '' ? $csvLabel : 'Uploaded List', 0, 80);
                @unlink($tmpPath);
            } elseif ($audienceMode === 'paste_list' || $audienceMode === 'paste_per_row') {
                $suppressed = gfx_marketing_get_suppressed_map($conn);
                $parsed = gfx_marketing_parse_csv_string($pasteText, $suppressed, 5000, $isPerRowMode);
                if (empty($parsed['ok']) || empty($parsed['recipients'])) {
                    echo json_encode(['ok' => false, 'message' => $parsed['error'] ?? 'No valid recipients found in pasted list.']);
                    exit;
                }
                $recipients  = $parsed['recipients'];
                $mergeFields = $parsed['merge_fields'] ?? $mergeFields;
                $audienceTag = $isPerRowMode ? 'Pasted Per-Row CSV' : 'Custom Pasted List';
            } else {
                $audRes = gfx_marketing_fetch_audience($conn, $audienceMode);
                $recipients = $audRes['recipients'];
                if ($audienceMode === 'CRM Leads') $mergeFields[] = 'service';
            }

            if (empty($recipients)) {
                echo json_encode(['ok' => false, 'message' => 'No eligible (non-suppressed) recipients found for the selected audience.']);
                exit;
            }

            // Re-filter against latest suppression list right before inserting queue
            $suppressed = gfx_marketing_get_suppressed_map($conn);
            $finalRecipients = [];
            foreach ($recipients as $rc) {
                $em = strtolower(trim((string)($rc['email'] ?? '')));
                if ($em === '' || !filter_var($em, FILTER_VALIDATE_EMAIL) || isset($suppressed[$em])) {
                    continue;
                }
                if ($isPerRowMode) {
                    $rSub  = trim((string)($rc['subject'] ?? ''));
                    $rBody = trim((string)($rc['body'] ?? ''));
                    if ($rSub === '' || $rBody === '') {
                        continue;
                    }
                }
                $finalRecipients[] = $rc;
            }
            if (empty($finalRecipients)) {
                echo json_encode(['ok' => false, 'message' => $isPerRowMode
                    ? 'No eligible recipients with both Subject and Email Body remain (others were suppressed or incomplete).'
                    : 'All recipients in this audience are currently on the suppression/unsubscribe list.']);
                exit;
            }

            if ($isPerRowMode) {
                $campaignMode = 'csv_per_row';
                $subject = $campaignName !== ''
                    ? substr($campaignName, 0, 250)
                    : ('Per-Row CSV Campaign: ' . substr($csvLabel !== '' ? $csvLabel : date('M d, Y H:i'), 0, 200));
                $bodyHtml = 'Per-row custom subjects and email bodies imported from CSV (' . count($finalRecipients) . ' unique emails).';
            } else {
                $campaignMode = 'template';
            }

            $conn->begin_transaction();
            try {
                $totalCnt   = count($finalRecipients);
                $adminName  = (string)($uRow['name'] ?? 'Admin');
                $mergeJson  = json_encode(array_values($mergeFields));
                $fromEmail  = (string)$smtpCfg['from_email'];
                $fromName   = (string)$smtpCfg['from_name'];
                $replyTo    = (string)$smtpCfg['reply_to'];
                $initStatus = 'queued';

                $stIns = $conn->prepare("
                    INSERT INTO `newsletter_broadcasts`
                    (`admin_id`, `admin_name`, `subject`, `category`, `body_content`, `recipient_count`, `target_audience`, `status`, `sent_count`, `failed_count`, `skipped_count`, `from_email`, `from_name`, `reply_to`, `merge_fields_json`, `campaign_mode`, `sent_at`)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, ?, ?, ?, ?, ?, NOW())
                ");
                $stIns->bind_param(
                    'issssisssssss',
                    $userId, $adminName, $subject, $category, $bodyHtml,
                    $totalCnt, $audienceTag, $initStatus,
                    $fromEmail, $fromName, $replyTo, $mergeJson, $campaignMode
                );
                if (!$stIns->execute()) {
                    throw new RuntimeException('Failed to create campaign: ' . $stIns->error);
                }
                $campaignId = (int)$stIns->insert_id;
                $stIns->close();

                // Batch insert queue rows
                $stQ = $conn->prepare("INSERT INTO `newsletter_campaign_queue` (`campaign_id`, `recipient_email`, `recipient_name`, `custom_subject`, `custom_body`, `merge_data_json`, `status`) VALUES (?, ?, ?, ?, ?, ?, 'pending')");
                foreach ($finalRecipients as $rc) {
                    $rEmail  = strtolower(trim((string)$rc['email']));
                    $rName   = substr(trim((string)($rc['name'] ?? '')), 0, 150);
                    $rSub    = $isPerRowMode ? substr(trim((string)($rc['subject'] ?? '')), 0, 255) : null;
                    $rBody   = $isPerRowMode ? (string)($rc['body'] ?? '') : null;
                    $rMerge  = json_encode($rc['merge'] ?? ['email' => $rEmail, 'name' => $rName]);
                    $stQ->bind_param('isssss', $campaignId, $rEmail, $rName, $rSub, $rBody, $rMerge);
                    if (!$stQ->execute()) {
                        throw new RuntimeException('Failed to queue recipient: ' . $stQ->error);
                    }
                }
                $stQ->close();

                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }

            if (function_exists('logActivity')) {
                logActivity($conn, 'create_email_campaign', "Queued marketing campaign #{$campaignId} ('{$subject}') for {$totalCnt} recipient(s) [{$audienceTag}]", 'newsletter', $campaignId);
            }

            $batchRes = null;
            if ($startImmediate) {
                set_time_limit(180);
                // Process a small immediate first batch (up to 10) for snappy UI feedback; cron drains the rest!
                $immediateLimit = min(10, (int)$smtpCfg['batch_size']);
                $batchRes = gfx_marketing_process_batch($conn, $campaignId, $immediateLimit);
            }

            echo json_encode([
                'ok'           => true,
                'campaign_id'  => $campaignId,
                'queued_count' => $totalCnt,
                'batch'        => $batchRes,
                'message'      => $batchRes && !empty($batchRes['ok'])
                    ? "Campaign queued for {$totalCnt} recipient(s). First batch sent: {$batchRes['sent']}."
                    : "Campaign queued for {$totalCnt} recipient(s). Throttled sender will process it in batches.",
            ]);
            break;

        // ── 6. Manually trigger next throttled batch for a campaign (or global queue) ──
        case 'process_batch':
            set_time_limit(180);
            $cid   = intval($_POST['campaign_id'] ?? 0);
            $limit = isset($_POST['limit']) ? intval($_POST['limit']) : null;
            $res   = gfx_marketing_process_batch($conn, $cid > 0 ? $cid : null, $limit);
            echo json_encode($res);
            break;

        // ── 7. Pause / Resume / Cancel campaign ──
        case 'campaign_status':
            $cid    = intval($_POST['campaign_id'] ?? 0);
            $target = trim((string)($_POST['status'] ?? ''));
            if ($cid <= 0 || !in_array($target, ['paused', 'queued', 'cancelled'], true)) {
                echo json_encode(['ok' => false, 'message' => 'Invalid campaign status request.']);
                exit;
            }
            if ($target === 'cancelled') {
                $st1 = $conn->prepare("UPDATE `newsletter_campaign_queue` SET `status` = 'skipped', `last_error` = 'Campaign cancelled' WHERE `campaign_id` = ? AND `status` = 'pending'");
                $st1->bind_param('i', $cid);
                $st1->execute();
                $st1->close();
            }
            $st2 = $conn->prepare("UPDATE `newsletter_broadcasts` SET `status` = ? WHERE `id` = ?");
            $st2->bind_param('si', $target, $cid);
            $st2->execute();
            $st2->close();
            gfx_marketing_sync_campaign_counters($conn, $cid);
            echo json_encode(['ok' => true, 'message' => 'Campaign status updated to ' . $target . '.']);
            break;

        // ── 8. Retry failed recipients in a campaign ──
        case 'retry_failed':
            $cid = intval($_POST['campaign_id'] ?? 0);
            if ($cid <= 0) {
                echo json_encode(['ok' => false, 'message' => 'Invalid campaign ID.']);
                exit;
            }
            $st = $conn->prepare("UPDATE `newsletter_campaign_queue` SET `status` = 'pending', `attempts` = 0, `last_error` = NULL WHERE `campaign_id` = ? AND `status` = 'failed'");
            $st->bind_param('i', $cid);
            $st->execute();
            $requeued = $st->affected_rows;
            $st->close();
            if ($requeued > 0) {
                $st2 = $conn->prepare("UPDATE `newsletter_broadcasts` SET `status` = 'queued', `completed_at` = NULL WHERE `id` = ?");
                $st2->bind_param('i', $cid);
                $st2->execute();
                $st2->close();
                gfx_marketing_sync_campaign_counters($conn, $cid);
            }
            echo json_encode(['ok' => true, 'requeued' => $requeued, 'message' => "Re-queued {$requeued} failed recipient(s)."]);
            break;

        // ── 9. Inspect per-recipient delivery log for a campaign ──
        case 'campaign_log':
            $cid = intval($_GET['campaign_id'] ?? 0);
            if ($cid <= 0) {
                echo json_encode(['ok' => false, 'message' => 'Invalid campaign ID.']);
                exit;
            }
            $st = $conn->prepare("SELECT id, recipient_email, recipient_name, custom_subject, status, attempts, last_error, sent_at FROM `newsletter_campaign_queue` WHERE `campaign_id` = ? ORDER BY FIELD(`status`, 'failed', 'pending', 'sent', 'skipped'), `id` ASC LIMIT 250");
            $st->bind_param('i', $cid);
            $st->execute();
            $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
            $st->close();
            echo json_encode(['ok' => true, 'rows' => $rows]);
            break;

        // ── 10. Save Marketing SMTP & Throttling Settings (Super Admin / Admin / Manager) ──
        case 'save_smtp':
            if (!in_array($role, ['super_admin', 'admin', 'manager'], true)) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'message' => 'Only Admin / Manager / Super Admin can modify SMTP sender settings.']);
                exit;
            }
            $senderMode   = ($_POST['sender_mode'] ?? '') === 'custom_smtp' ? 'custom_smtp' : 'mailbox_account';
            $mailboxId    = !empty($_POST['mailbox_account_id']) ? intval($_POST['mailbox_account_id']) : null;
            $smtpHost     = trim((string)($_POST['smtp_host'] ?? 'smtp.hostinger.com'));
            $smtpPort     = max(1, min(65535, intval($_POST['smtp_port'] ?? 465)));
            $smtpEnc      = in_array(strtolower(trim((string)($_POST['smtp_encryption'] ?? 'ssl'))), ['ssl', 'tls', 'none'], true)
                ? strtolower(trim((string)$_POST['smtp_encryption'])) : 'ssl';
            $smtpUser     = trim((string)($_POST['smtp_username'] ?? ''));
            $smtpPassRaw  = (string)($_POST['smtp_password'] ?? '');
            $fromEmail    = trim((string)($_POST['from_email'] ?? ''));
            $fromName     = trim((string)($_POST['from_name'] ?? 'Graphicafix'));
            $replyTo      = trim((string)($_POST['reply_to'] ?? 'info@graphicafix.com'));
            $companyAddr  = trim((string)($_POST['company_address'] ?? 'Graphicafix Digital Agency, Islamabad, Pakistan'));
            $batchSize    = max(1, min(100, intval($_POST['batch_size'] ?? 15)));
            $delayMs      = max(100, min(10000, intval($_POST['delay_ms'] ?? 1200)));
            $hourlyLimit  = max(1, min(5000, intval($_POST['hourly_limit'] ?? 40)));
            $dailyLimit   = max(1, min(50000, intval($_POST['daily_limit'] ?? 90)));

            $existing = gfx_marketing_get_settings($conn);
            $passEnc  = $existing['smtp_password_enc'];
            if ($smtpPassRaw !== '') {
                $passEnc = MailCrypto::encrypt($smtpPassRaw);
            }

            $st = $conn->prepare("
                UPDATE `newsletter_smtp_settings`
                SET `sender_mode` = ?, `mailbox_account_id` = ?, `smtp_host` = ?, `smtp_port` = ?, `smtp_encryption` = ?,
                    `smtp_username` = ?, `smtp_password_enc` = ?, `from_email` = ?, `from_name` = ?, `reply_to` = ?,
                    `company_address` = ?, `batch_size` = ?, `delay_ms` = ?, `hourly_limit` = ?, `daily_limit` = ?
                WHERE `id` = 1
            ");
            $st->bind_param(
                'sisisssssssiiii',
                $senderMode, $mailboxId, $smtpHost, $smtpPort, $smtpEnc,
                $smtpUser, $passEnc, $fromEmail, $fromName, $replyTo,
                $companyAddr, $batchSize, $delayMs, $hourlyLimit, $dailyLimit
            );
            $st->execute();
            $st->close();

            if (function_exists('logActivity')) {
                logActivity($conn, 'update_marketing_smtp', "Updated email marketing SMTP settings (mode={$senderMode}, from={$fromEmail}, limits={$hourlyLimit}/hr {$dailyLimit}/day)", 'newsletter', 1);
            }

            echo json_encode([
                'ok'      => true,
                'message' => 'Marketing SMTP & throttling settings saved.',
                'resolved'=> array_diff_key(gfx_marketing_resolve_smtp($conn), ['password' => true]),
            ]);
            break;

        // ── 11. Test active SMTP connection ──
        case 'test_smtp':
            $smtpCfg = gfx_marketing_resolve_smtp($conn);
            if (!$smtpCfg['ready']) {
                echo json_encode(['ok' => false, 'message' => $smtpCfg['error']]);
                exit;
            }
            $smtp = new SmtpClient($smtpCfg['host'], $smtpCfg['port'], $smtpCfg['encryption'], $smtpCfg['username'], $smtpCfg['password'], 15);
            $smtp->connect();
            $smtp->disconnect();
            echo json_encode([
                'ok'      => true,
                'message' => "SMTP authentication succeeded ({$smtpCfg['host']}:{$smtpCfg['port']} as {$smtpCfg['from_email']}).",
            ]);
            break;

        // ── 12. Subscriber & Suppression CRUD ──
        case 'add_subscriber':
            $em   = strtolower(trim((string)($_POST['email'] ?? '')));
            $nm   = trim((string)($_POST['name'] ?? ''));
            $comp = trim((string)($_POST['company'] ?? ''));
            if (!filter_var($em, FILTER_VALIDATE_EMAIL)) {
                echo json_encode(['ok' => false, 'message' => 'Invalid email address.']);
                exit;
            }
            $st = $conn->prepare("INSERT INTO `newsletter_subscribers` (`email`, `name`, `company`, `source`, `status`, `subscribed_at`) VALUES (?, ?, ?, 'admin_manual', 'subscribed', NOW()) ON DUPLICATE KEY UPDATE `name` = IF(VALUES(`name`) != '', VALUES(`name`), `name`), `company` = IF(VALUES(`company`) != '', VALUES(`company`), `company`), `status` = 'subscribed', `unsubscribed_at` = NULL");
            $st->bind_param('sss', $em, $nm, $comp);
            $st->execute();
            $st->close();
            // Remove from suppression if manually re-added
            $st2 = $conn->prepare("DELETE FROM `newsletter_suppressions` WHERE LOWER(`email`) = ?");
            $st2->bind_param('s', $em);
            $st2->execute();
            $st2->close();
            echo json_encode(['ok' => true, 'message' => "Subscriber {$em} saved."]);
            break;

        case 'toggle_subscriber':
            $id = intval($_POST['id'] ?? 0);
            $st = $conn->prepare("SELECT email, status FROM `newsletter_subscribers` WHERE `id` = ? LIMIT 1");
            $st->bind_param('i', $id);
            $st->execute();
            $row = $st->get_result()->fetch_assoc();
            $st->close();
            if (!$row) {
                echo json_encode(['ok' => false, 'message' => 'Subscriber not found.']);
                exit;
            }
            $em = strtolower(trim($row['email']));
            if (($row['status'] ?? 'subscribed') === 'subscribed') {
                gfx_marketing_add_suppression($conn, $em, 'unsubscribed', 'admin_manual');
                echo json_encode(['ok' => true, 'message' => "{$em} unsubscribed and added to suppression list."]);
            } else {
                $u = $conn->prepare("UPDATE `newsletter_subscribers` SET `status` = 'subscribed', `unsubscribed_at` = NULL WHERE `id` = ?");
                $u->bind_param('i', $id);
                $u->execute();
                $u->close();
                $d = $conn->prepare("DELETE FROM `newsletter_suppressions` WHERE LOWER(`email`) = ?");
                $d->bind_param('s', $em);
                $d->execute();
                $d->close();
                echo json_encode(['ok' => true, 'message' => "{$em} re-subscribed."]);
            }
            break;

        case 'delete_subscriber':
            $id = intval($_POST['id'] ?? 0);
            $d = $conn->prepare("DELETE FROM `newsletter_subscribers` WHERE `id` = ?");
            $d->bind_param('i', $id);
            $d->execute();
            $d->close();
            echo json_encode(['ok' => true, 'message' => 'Subscriber removed.']);
            break;

        case 'add_suppression':
            $em  = strtolower(trim((string)($_POST['email'] ?? '')));
            $rsn = trim((string)($_POST['reason'] ?? 'manual_opt_out'));
            if (!filter_var($em, FILTER_VALIDATE_EMAIL)) {
                echo json_encode(['ok' => false, 'message' => 'Invalid email address.']);
                exit;
            }
            gfx_marketing_add_suppression($conn, $em, $rsn, 'admin_manual');
            echo json_encode(['ok' => true, 'message' => "{$em} added to global suppression list."]);
            break;

        case 'remove_suppression':
            $id = intval($_POST['id'] ?? 0);
            $d = $conn->prepare("DELETE FROM `newsletter_suppressions` WHERE `id` = ?");
            $d->bind_param('i', $id);
            $d->execute();
            $d->close();
            echo json_encode(['ok' => true, 'message' => 'Removed from suppression list.']);
            break;

        default:
            echo json_encode(['ok' => false, 'message' => 'Unknown action.']);
            break;
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
}
