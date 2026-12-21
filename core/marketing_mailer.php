<?php
/**
 * core/marketing_mailer.php
 * Deliverability-first Email Marketing, CSV Personalization, Queued Batch Sender,
 * One-Click Unsubscribe (RFC 8058), and Suppression Engine for Graphicafix.
 */

require_once __DIR__ . '/mail/MailCrypto.php';
require_once __DIR__ . '/mail/SmtpClient.php';
require_once __DIR__ . '/mail_schema.php';

// ══════════════════════════════════════════════════════════════════════════════
// 1. SCHEMA INITIALIZATION & AUTO-PATCH
// ══════════════════════════════════════════════════════════════════════════════

if (!function_exists('ensure_marketing_schema')) {
    function ensure_marketing_schema($conn): bool {
        if (!$conn || !($conn instanceof mysqli)) {
            return false;
        }
        static $done = false;
        if ($done) {
            return true;
        }

        // Base tables
        @$conn->query("CREATE TABLE IF NOT EXISTS `newsletter_subscribers` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `email` VARCHAR(255) NOT NULL UNIQUE,
            `name` VARCHAR(150) NULL DEFAULT NULL,
            `company` VARCHAR(150) NULL DEFAULT NULL,
            `source` VARCHAR(60) NOT NULL DEFAULT 'website',
            `status` VARCHAR(20) NOT NULL DEFAULT 'subscribed',
            `subscribed_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            `unsubscribed_at` DATETIME NULL DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        @$conn->query("CREATE TABLE IF NOT EXISTS `newsletter_broadcasts` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `admin_id` INT NULL,
            `admin_name` VARCHAR(100) NULL,
            `subject` VARCHAR(255) NOT NULL,
            `category` VARCHAR(100) DEFAULT 'Newsletter',
            `body_content` LONGTEXT NOT NULL,
            `recipient_count` INT DEFAULT 0,
            `target_audience` VARCHAR(120) DEFAULT 'Subscribers',
            `status` VARCHAR(20) NOT NULL DEFAULT 'sent',
            `sent_count` INT NOT NULL DEFAULT 0,
            `failed_count` INT NOT NULL DEFAULT 0,
            `skipped_count` INT NOT NULL DEFAULT 0,
            `from_email` VARCHAR(255) NULL DEFAULT NULL,
            `from_name` VARCHAR(150) NULL DEFAULT NULL,
            `reply_to` VARCHAR(255) NULL DEFAULT NULL,
            `merge_fields_json` TEXT NULL DEFAULT NULL,
            `campaign_mode` VARCHAR(30) NOT NULL DEFAULT 'template',
            `started_at` DATETIME NULL DEFAULT NULL,
            `completed_at` DATETIME NULL DEFAULT NULL,
            `sent_at` DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        @$conn->query("CREATE TABLE IF NOT EXISTS `newsletter_suppressions` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `email` VARCHAR(255) NOT NULL UNIQUE,
            `reason` VARCHAR(100) NOT NULL DEFAULT 'unsubscribed',
            `source` VARCHAR(120) NULL DEFAULT NULL,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_supp_email` (`email`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        @$conn->query("CREATE TABLE IF NOT EXISTS `newsletter_smtp_settings` (
            `id` TINYINT NOT NULL PRIMARY KEY,
            `sender_mode` VARCHAR(30) NOT NULL DEFAULT 'mailbox_account',
            `mailbox_account_id` INT NULL DEFAULT NULL,
            `smtp_host` VARCHAR(255) NULL DEFAULT 'smtp.hostinger.com',
            `smtp_port` INT NOT NULL DEFAULT 465,
            `smtp_encryption` VARCHAR(10) NOT NULL DEFAULT 'ssl',
            `smtp_username` VARCHAR(255) NULL DEFAULT NULL,
            `smtp_password_enc` TEXT NULL DEFAULT NULL,
            `from_email` VARCHAR(255) NULL DEFAULT 'hello@news.graphicafix.com',
            `from_name` VARCHAR(150) NULL DEFAULT 'Graphicafix',
            `reply_to` VARCHAR(255) NULL DEFAULT 'info@graphicafix.com',
            `company_address` VARCHAR(255) NULL DEFAULT 'Graphicafix Digital Agency, Islamabad, Pakistan',
            `batch_size` INT NOT NULL DEFAULT 15,
            `delay_ms` INT NOT NULL DEFAULT 1200,
            `hourly_limit` INT NOT NULL DEFAULT 40,
            `daily_limit` INT NOT NULL DEFAULT 90,
            `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        @$conn->query("CREATE TABLE IF NOT EXISTS `newsletter_campaign_queue` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `campaign_id` INT NOT NULL,
            `recipient_email` VARCHAR(255) NOT NULL,
            `recipient_name` VARCHAR(150) NULL DEFAULT NULL,
            `custom_subject` VARCHAR(255) NULL DEFAULT NULL,
            `custom_body` LONGTEXT NULL DEFAULT NULL,
            `merge_data_json` LONGTEXT NULL DEFAULT NULL,
            `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
            `attempts` TINYINT NOT NULL DEFAULT 0,
            `last_error` TEXT NULL DEFAULT NULL,
            `message_id` VARCHAR(255) NULL DEFAULT NULL,
            `sent_at` DATETIME NULL DEFAULT NULL,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_ncq_campaign_status` (`campaign_id`, `status`),
            INDEX `idx_ncq_status_sent` (`status`, `sent_at`),
            INDEX `idx_ncq_email` (`recipient_email`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Auto-patch existing newsletter_subscribers columns
        $subCols = [];
        $r1 = @$conn->query("SHOW COLUMNS FROM `newsletter_subscribers`");
        if ($r1 instanceof mysqli_result) {
            $subCols = array_column($r1->fetch_all(MYSQLI_ASSOC), 'Field');
        }
        $subPatches = [
            'name'            => "ALTER TABLE `newsletter_subscribers` ADD COLUMN `name` VARCHAR(150) NULL DEFAULT NULL AFTER `email`",
            'company'         => "ALTER TABLE `newsletter_subscribers` ADD COLUMN `company` VARCHAR(150) NULL DEFAULT NULL AFTER `name`",
            'source'          => "ALTER TABLE `newsletter_subscribers` ADD COLUMN `source` VARCHAR(60) NOT NULL DEFAULT 'website' AFTER `company`",
            'status'          => "ALTER TABLE `newsletter_subscribers` ADD COLUMN `status` VARCHAR(20) NOT NULL DEFAULT 'subscribed' AFTER `source`",
            'unsubscribed_at' => "ALTER TABLE `newsletter_subscribers` ADD COLUMN `unsubscribed_at` DATETIME NULL DEFAULT NULL AFTER `subscribed_at`",
        ];
        foreach ($subPatches as $col => $ddl) {
            if (!in_array($col, $subCols, true)) {
                @$conn->query($ddl);
            }
        }

        // Auto-patch existing newsletter_broadcasts columns
        $bcCols = [];
        $r2 = @$conn->query("SHOW COLUMNS FROM `newsletter_broadcasts`");
        if ($r2 instanceof mysqli_result) {
            $bcCols = array_column($r2->fetch_all(MYSQLI_ASSOC), 'Field');
        }
        $bcPatches = [
            'category'          => "ALTER TABLE `newsletter_broadcasts` ADD COLUMN `category` VARCHAR(100) DEFAULT 'Newsletter' AFTER `subject`",
            'target_audience'   => "ALTER TABLE `newsletter_broadcasts` ADD COLUMN `target_audience` VARCHAR(120) DEFAULT 'Subscribers' AFTER `recipient_count`",
            'status'            => "ALTER TABLE `newsletter_broadcasts` ADD COLUMN `status` VARCHAR(20) NOT NULL DEFAULT 'sent' AFTER `target_audience`",
            'sent_count'        => "ALTER TABLE `newsletter_broadcasts` ADD COLUMN `sent_count` INT NOT NULL DEFAULT 0 AFTER `status`",
            'failed_count'      => "ALTER TABLE `newsletter_broadcasts` ADD COLUMN `failed_count` INT NOT NULL DEFAULT 0 AFTER `sent_count`",
            'skipped_count'     => "ALTER TABLE `newsletter_broadcasts` ADD COLUMN `skipped_count` INT NOT NULL DEFAULT 0 AFTER `failed_count`",
            'from_email'        => "ALTER TABLE `newsletter_broadcasts` ADD COLUMN `from_email` VARCHAR(255) NULL DEFAULT NULL AFTER `skipped_count`",
            'from_name'         => "ALTER TABLE `newsletter_broadcasts` ADD COLUMN `from_name` VARCHAR(150) NULL DEFAULT NULL AFTER `from_email`",
            'reply_to'          => "ALTER TABLE `newsletter_broadcasts` ADD COLUMN `reply_to` VARCHAR(255) NULL DEFAULT NULL AFTER `from_name`",
            'merge_fields_json' => "ALTER TABLE `newsletter_broadcasts` ADD COLUMN `merge_fields_json` TEXT NULL DEFAULT NULL AFTER `reply_to`",
            'campaign_mode'     => "ALTER TABLE `newsletter_broadcasts` ADD COLUMN `campaign_mode` VARCHAR(30) NOT NULL DEFAULT 'template' AFTER `merge_fields_json`",
            'started_at'        => "ALTER TABLE `newsletter_broadcasts` ADD COLUMN `started_at` DATETIME NULL DEFAULT NULL AFTER `campaign_mode`",
            'completed_at'      => "ALTER TABLE `newsletter_broadcasts` ADD COLUMN `completed_at` DATETIME NULL DEFAULT NULL AFTER `started_at`",
        ];
        foreach ($bcPatches as $col => $ddl) {
            if (!in_array($col, $bcCols, true)) {
                @$conn->query($ddl);
            }
        }
        // Ensure body_content can hold rich HTML
        @$conn->query("ALTER TABLE `newsletter_broadcasts` MODIFY COLUMN `target_audience` VARCHAR(120) DEFAULT 'Subscribers'");
        // Backfill legacy sent_count for historical broadcasts
        @$conn->query("UPDATE `newsletter_broadcasts` SET `sent_count` = `recipient_count`, `status` = 'completed' WHERE `status` = 'sent' AND `sent_count` = 0 AND `recipient_count` > 0");

        // Ensure default settings row id=1 exists
        @$conn->query("INSERT IGNORE INTO `newsletter_smtp_settings` (`id`) VALUES (1)");

        // Auto-patch existing newsletter_campaign_queue columns for per-row custom subject/body
        $qCols = [];
        $r3 = @$conn->query("SHOW COLUMNS FROM `newsletter_campaign_queue`");
        if ($r3 instanceof mysqli_result) {
            $qCols = array_column($r3->fetch_all(MYSQLI_ASSOC), 'Field');
        }
        $qPatches = [
            'custom_subject' => "ALTER TABLE `newsletter_campaign_queue` ADD COLUMN `custom_subject` VARCHAR(255) NULL DEFAULT NULL AFTER `recipient_name`",
            'custom_body'    => "ALTER TABLE `newsletter_campaign_queue` ADD COLUMN `custom_body` LONGTEXT NULL DEFAULT NULL AFTER `custom_subject`",
        ];
        foreach ($qPatches as $col => $ddl) {
            if (!in_array($col, $qCols, true)) {
                @$conn->query($ddl);
            }
        }

        $done = true;
        return true;
    }
}

// ══════════════════════════════════════════════════════════════════════════════
// 2. SIGNED UNSUBSCRIBE TOKENS & SUPPRESSION LIST (RFC 8058)
// ══════════════════════════════════════════════════════════════════════════════

if (!function_exists('gfx_marketing_hmac_secret')) {
    function gfx_marketing_hmac_secret(): string {
        $raw = $_ENV['MAIL_ENCRYPTION_KEY']
            ?? ($_SERVER['MAIL_ENCRYPTION_KEY']
            ?? (getenv('MAIL_ENCRYPTION_KEY') ?: ''));
        if (trim((string)$raw) !== '') {
            return hash('sha256', 'gfx_unsub_v1|' . trim((string)$raw));
        }
        $seed = ($_ENV['DB_DATABASE'] ?? 'graphicafix') . '|' . ($_ENV['DB_USERNAME'] ?? 'root') . '|gfx_unsub_salt_v1';
        return hash('sha256', $seed);
    }
}

if (!function_exists('gfx_marketing_unsubscribe_token')) {
    function gfx_marketing_unsubscribe_token(string $email): string {
        $norm = strtolower(trim($email));
        return hash_hmac('sha256', $norm, gfx_marketing_hmac_secret());
    }
}

if (!function_exists('gfx_marketing_verify_unsubscribe_token')) {
    function gfx_marketing_verify_unsubscribe_token(string $email, string $token): bool {
        $expected = gfx_marketing_unsubscribe_token($email);
        return $token !== '' && hash_equals($expected, trim($token));
    }
}

if (!function_exists('gfx_marketing_unsubscribe_url')) {
    function gfx_marketing_unsubscribe_url(string $email, int $campaignId = 0): string {
        $base = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') : 'https://graphicafix.com';
        // Never emit localhost links inside production emails if SITE_URL is known
        $norm = strtolower(trim($email));
        $tok  = gfx_marketing_unsubscribe_token($norm);
        $url  = $base . '/unsubscribe.php?e=' . rawurlencode($norm) . '&t=' . rawurlencode($tok);
        if ($campaignId > 0) {
            $url .= '&c=' . $campaignId;
        }
        return $url;
    }
}

if (!function_exists('gfx_marketing_add_suppression')) {
    function gfx_marketing_add_suppression(mysqli $conn, string $email, string $reason = 'unsubscribed', string $source = 'one_click'): bool {
        ensure_marketing_schema($conn);
        $norm = strtolower(trim($email));
        if (!filter_var($norm, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $st = $conn->prepare("INSERT INTO `newsletter_suppressions` (`email`, `reason`, `source`, `created_at`) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE `reason` = VALUES(`reason`), `source` = VALUES(`source`)");
        if ($st) {
            $st->bind_param('sss', $norm, $reason, $source);
            $st->execute();
            $st->close();
        }
        // Mark subscriber record unsubscribed if present
        $st2 = $conn->prepare("UPDATE `newsletter_subscribers` SET `status` = 'unsubscribed', `unsubscribed_at` = NOW() WHERE LOWER(`email`) = ?");
        if ($st2) {
            $st2->bind_param('s', $norm);
            $st2->execute();
            $st2->close();
        }
        // Skip any remaining queued items for this email
        $st3 = $conn->prepare("UPDATE `newsletter_campaign_queue` SET `status` = 'skipped', `last_error` = 'Suppressed / unsubscribed' WHERE LOWER(`recipient_email`) = ? AND `status` = 'pending'");
        if ($st3) {
            $st3->bind_param('s', $norm);
            $st3->execute();
            $st3->close();
        }
        return true;
    }
}

if (!function_exists('gfx_marketing_get_suppressed_map')) {
    function gfx_marketing_get_suppressed_map(mysqli $conn): array {
        ensure_marketing_schema($conn);
        $map = [];
        $res = @$conn->query("SELECT LOWER(`email`) AS em FROM `newsletter_suppressions`");
        if ($res instanceof mysqli_result) {
            while ($r = $res->fetch_assoc()) {
                if (!empty($r['em'])) {
                    $map[$r['em']] = true;
                }
            }
        }
        $res2 = @$conn->query("SELECT LOWER(`email`) AS em FROM `newsletter_subscribers` WHERE `status` IN ('unsubscribed', 'bounced')");
        if ($res2 instanceof mysqli_result) {
            while ($r = $res2->fetch_assoc()) {
                if (!empty($r['em'])) {
                    $map[$r['em']] = true;
                }
            }
        }
        return $map;
    }
}

// ══════════════════════════════════════════════════════════════════════════════
// 3. CSV PARSER & PERSONALIZATION ENGINE
// ══════════════════════════════════════════════════════════════════════════════

if (!function_exists('gfx_marketing_normalize_col_key')) {
    function gfx_marketing_normalize_col_key(string $header): string {
        $h = preg_replace('/^\xEF\xBB\xBF/', '', $header);
        $h = strtolower(trim($h));
        $h = preg_replace('/[^a-z0-9]+/', '_', $h);
        $h = trim((string)$h, '_');
        return $h;
    }
}

if (!function_exists('gfx_marketing_extract_first_name')) {
    function gfx_marketing_extract_first_name(string $fullName): string {
        $t = trim($fullName);
        if ($t === '') return '';
        $parts = preg_split('/\s+/', $t);
        return trim((string)($parts[0] ?? ''));
    }
}

if (!function_exists('gfx_marketing_parse_csv_string')) {
    /**
     * Parse raw CSV text into deduplicated, validated, personalized recipient rows.
     * Auto-detects comma/semicolon/tab delimiter, UTF-8 BOM, email/subject/body columns,
     * and preserves ALL CSV columns as merge variables.
     * When $requirePerRowContent is true, requires per-row subject & body columns and skips rows missing either.
     */
    function gfx_marketing_parse_csv_string(string $csvContent, array $suppressedMap = [], int $maxRows = 10000, bool $requirePerRowContent = false): array {
        // Strip UTF-8 BOM
        $csvContent = preg_replace('/^\xEF\xBB\xBF/', '', $csvContent);
        $csvContent = str_replace(["\r\n", "\r"], "\n", (string)$csvContent);
        $csvContent = trim($csvContent);

        if ($csvContent === '') {
            return ['ok' => false, 'error' => 'CSV file is empty.'];
        }

        // Auto-detect delimiter from first non-empty line
        $firstLine = strtok($csvContent, "\n") ?: '';
        $delimiters = [',' => substr_count($firstLine, ','), ';' => substr_count($firstLine, ';'), "\t" => substr_count($firstLine, "\t")];
        arsort($delimiters);
        $delimiter = key($delimiters);
        if ($delimiters[$delimiter] === 0) {
            $delimiter = ',';
        }

        $fp = fopen('php://temp', 'r+');
        fwrite($fp, $csvContent);
        rewind($fp);

        $headerRow = fgetcsv($fp, 0, $delimiter);
        if (!$headerRow || count($headerRow) === 0) {
            fclose($fp);
            return ['ok' => false, 'error' => 'Unable to read CSV header row.'];
        }

        // Handle headerless single-column email list gracefully
        $looksHeaderless = (count($headerRow) === 1 && filter_var(trim($headerRow[0]), FILTER_VALIDATE_EMAIL));
        if ($looksHeaderless) {
            rewind($fp);
            $colKeys = ['email'];
        } else {
            $colKeys = [];
            $seenKeys = [];
            foreach ($headerRow as $idx => $rawH) {
                $k = gfx_marketing_normalize_col_key((string)$rawH);
                if ($k === '') {
                    $k = 'col_' . ($idx + 1);
                }
                $orig = $k;
                $n = 2;
                while (isset($seenKeys[$k])) {
                    $k = $orig . '_' . $n;
                    $n++;
                }
                $seenKeys[$k] = true;
                $colKeys[] = $k;
            }
        }

        // Detect email column index (exclude email_subject / email_body / email_message / email_content)
        $emailCandidates = ['email', 'e_mail', 'email_address', 'mail', 'contact_email', 'work_email', 'client_email', 'recipient_email', 'to_email'];
        $emailIdx = null;
        foreach ($emailCandidates as $cand) {
            $pos = array_search($cand, $colKeys, true);
            if ($pos !== false) {
                $emailIdx = (int)$pos;
                break;
            }
        }
        if ($emailIdx === null) {
            foreach ($colKeys as $i => $k) {
                if (preg_match('/(subject|body|message|content|text|html)/', $k)) {
                    continue;
                }
                if (strpos($k, 'email') !== false || strpos($k, 'mail') !== false) {
                    $emailIdx = (int)$i;
                    break;
                }
            }
        }

        // Detect optional per-row Subject and Email Body columns
        $subjectCandidates = ['subject', 'email_subject', 'subject_line', 'mail_subject', 'email_title', 'title'];
        $subjectIdx = null;
        foreach ($subjectCandidates as $cand) {
            $pos = array_search($cand, $colKeys, true);
            if ($pos !== false) {
                $subjectIdx = (int)$pos;
                break;
            }
        }
        if ($subjectIdx === null) {
            foreach ($colKeys as $i => $k) {
                if (strpos($k, 'subject') !== false) {
                    $subjectIdx = (int)$i;
                    break;
                }
            }
        }

        $bodyCandidates = ['email_body', 'body', 'body_html', 'body_text', 'email_message', 'message', 'email_content', 'content', 'mail_body', 'message_body'];
        $bodyIdx = null;
        foreach ($bodyCandidates as $cand) {
            $pos = array_search($cand, $colKeys, true);
            if ($pos !== false) {
                $bodyIdx = (int)$pos;
                break;
            }
        }
        if ($bodyIdx === null) {
            foreach ($colKeys as $i => $k) {
                if (strpos($k, 'body') !== false || strpos($k, 'message') !== false) {
                    $bodyIdx = (int)$i;
                    break;
                }
            }
        }

        if ($requirePerRowContent) {
            if ($subjectIdx === null) {
                fclose($fp);
                return ['ok' => false, 'error' => 'Could not find a Subject column in the CSV. Add a column named "subject" (or "email_subject").'];
            }
            if ($bodyIdx === null) {
                fclose($fp);
                return ['ok' => false, 'error' => 'Could not find an Email Body column in the CSV. Add a column named "email_body" (or "body" / "message").'];
            }
        }

        $recipients = [];
        $seenEmails = [];
        $stats = [
            'total_rows'            => 0,
            'valid_count'           => 0,
            'invalid_count'         => 0,
            'duplicate_count'       => 0,
            'suppressed_count'      => 0,
            'missing_content_count' => 0,
            'truncated'             => false,
        ];

        while (($row = fgetcsv($fp, 0, $delimiter)) !== false) {
            // Skip blank lines
            $nonEmpty = false;
            foreach ($row as $cell) {
                if (trim((string)$cell) !== '') {
                    $nonEmpty = true;
                    break;
                }
            }
            if (!$nonEmpty) continue;

            $stats['total_rows']++;
            if ($stats['valid_count'] >= $maxRows) {
                $stats['truncated'] = true;
                break;
            }

            // If email column wasn't found in headers, auto-detect from first row containing a valid email
            if ($emailIdx === null) {
                foreach ($row as $i => $cell) {
                    if (filter_var(trim((string)$cell), FILTER_VALIDATE_EMAIL)) {
                        $emailIdx = (int)$i;
                        break;
                    }
                }
            }

            if ($emailIdx === null || !isset($row[$emailIdx])) {
                $stats['invalid_count']++;
                continue;
            }

            $email = strtolower(trim((string)$row[$emailIdx]));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $stats['invalid_count']++;
                continue;
            }
            if (isset($seenEmails[$email])) {
                $stats['duplicate_count']++;
                continue;
            }
            if (isset($suppressedMap[$email])) {
                $stats['suppressed_count']++;
                $seenEmails[$email] = true;
                continue;
            }
            $seenEmails[$email] = true;

            $merge = [];
            foreach ($colKeys as $i => $k) {
                $merge[$k] = trim((string)($row[$i] ?? ''));
            }
            $merge['email'] = $email;

            // Populate standard aliases (name, first_name, company) cleanly
            $companyVal = '';
            foreach (['company', 'company_name', 'organization', 'business', 'brand'] as $ck) {
                if (!empty($merge[$ck])) {
                    $companyVal = trim((string)$merge[$ck]);
                    break;
                }
            }
            $merge['company'] = $companyVal;

            $fullName = '';
            foreach (['name', 'full_name', 'contact_person', 'contact_name', 'contact_person_company', 'contact_person_company_name', 'client_name', 'recipient_name', 'person', 'contact', 'recipient'] as $nk) {
                if (!empty($merge[$nk])) {
                    $fullName = trim((string)$merge[$nk]);
                    break;
                }
            }
            if ($fullName === '') {
                $fullName = trim(($merge['first_name'] ?? '') . ' ' . ($merge['last_name'] ?? ''));
            }
            if ($fullName === '' && $companyVal !== '') {
                $fullName = $companyVal;
            }
            $merge['name'] = $fullName;
            if (empty($merge['first_name'])) {
                $merge['first_name'] = gfx_marketing_extract_first_name($merge['name']);
            }

            $rowSubject = ($subjectIdx !== null && isset($row[$subjectIdx])) ? trim((string)$row[$subjectIdx]) : '';
            $rowBody    = ($bodyIdx !== null && isset($row[$bodyIdx])) ? trim((string)$row[$bodyIdx]) : '';

            if ($requirePerRowContent && ($rowSubject === '' || $rowBody === '')) {
                $stats['missing_content_count']++;
                continue;
            }

            $rec = [
                'email'   => $email,
                'name'    => $merge['name'],
                'company' => $merge['company'],
                'merge'   => $merge,
            ];
            if ($subjectIdx !== null) {
                $rec['subject'] = $rowSubject;
            }
            if ($bodyIdx !== null) {
                $rec['body'] = $rowBody;
            }

            $recipients[] = $rec;
            $stats['valid_count']++;
        }

        fclose($fp);

        if ($emailIdx === null) {
            return ['ok' => false, 'error' => 'Could not find an Email column in the CSV. Make sure there is a column named "email".'];
        }

        // Collect available merge fields cleanly (standard first, then custom CSV columns)
        $mergeFields = ['first_name', 'name', 'email', 'company'];
        foreach ($colKeys as $k) {
            if (!in_array($k, $mergeFields, true)) {
                $mergeFields[] = $k;
            }
        }

        return [
            'ok'                  => true,
            'delimiter'           => $delimiter,
            'columns'             => $colKeys,
            'merge_fields'        => $mergeFields,
            'subject_column'      => $subjectIdx !== null ? $colKeys[$subjectIdx] : null,
            'body_column'         => $bodyIdx !== null ? $colKeys[$bodyIdx] : null,
            'has_per_row_content' => ($subjectIdx !== null && $bodyIdx !== null),
            'stats'               => $stats,
            'recipients'          => $recipients,
        ];
    }
}

if (!function_exists('gfx_marketing_render_template')) {
    /**
     * Replace {{variable}} and {{variable|Fallback}} tokens safely.
     * When $escapeHtml is true (for HTML bodies), values are HTML-escaped to prevent broken markup/XSS.
     */
    function gfx_marketing_render_template(string $template, array $mergeData, bool $escapeHtml = true): string {
        // Normalize keys to lowercase for case-insensitive matching
        $norm = [];
        foreach ($mergeData as $k => $v) {
            $norm[strtolower(trim((string)$k))] = (string)$v;
        }
        if (empty($norm['first_name']) && !empty($norm['name'])) {
            $norm['first_name'] = gfx_marketing_extract_first_name($norm['name']);
        }

        return (string)preg_replace_callback('/\{\{\s*([a-zA-Z0-9_]+)(?:\s*\|\s*([^}]*))?\s*\}\}/', static function ($m) use ($norm, $escapeHtml) {
            $key      = strtolower($m[1]);
            $fallback = isset($m[2]) ? trim($m[2]) : '';
            $val      = isset($norm[$key]) ? trim($norm[$key]) : '';

            if ($val === '') {
                if ($fallback !== '') {
                    $val = $fallback;
                } elseif ($key === 'first_name' || $key === 'name') {
                    $val = 'there';
                }
            }

            if ($key === 'unsubscribe_url') {
                return $escapeHtml ? htmlspecialchars($val, ENT_QUOTES, 'UTF-8') : $val;
            }

            return $escapeHtml ? htmlspecialchars($val, ENT_QUOTES, 'UTF-8') : $val;
        }, $template);
    }
}

if (!function_exists('gfx_marketing_format_body_html')) {
    /**
     * Render a body string (either HTML from the rich editor or plain-text/HTML from a per-row CSV)
     * into clean, safe HTML ready to embed inside the branded email wrapper.
     */
    function gfx_marketing_format_body_html(string $bodyTemplate, array $mergeData = []): string {
        $trimmed = trim($bodyTemplate);
        if ($trimmed === '') {
            return '';
        }
        // Detect if body already contains common HTML formatting tags
        $looksHtml = (bool)preg_match('/<\s*(p|br|div|ul|ol|li|table|h[1-6]|a|strong|b|em|i|span)\b/i', $trimmed);
        if ($looksHtml) {
            $rendered = gfx_marketing_render_template($trimmed, $mergeData, true);
            // Strip any dangerous script/iframe/style tags from CSV-sourced HTML
            $rendered = (string)preg_replace('/<\s*(script|iframe|object|embed)\b[^>]*>.*?<\s*\/\s*\1\s*>/is', '', $rendered);
            $rendered = (string)preg_replace('/\son[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $rendered);
            return $rendered;
        }
        // Plain-text body: render {{vars}} first, then escape HTML and convert paragraphs & line breaks cleanly
        $rendered = gfx_marketing_render_template($trimmed, $mergeData, false);
        $rendered = str_replace(["\r\n", "\r"], "\n", $rendered);
        $paras = preg_split('/\n{2,}/', $rendered) ?: [$rendered];
        $htmlParts = [];
        foreach ($paras as $p) {
            $p = trim($p);
            if ($p === '') continue;
            $safe = htmlspecialchars($p, ENT_QUOTES, 'UTF-8');
            $safe = nl2br($safe, false);
            $htmlParts[] = '<p style="margin:0 0 14px 0;">' . $safe . '</p>';
        }
        return implode("\n", $htmlParts);
    }
}

if (!function_exists('gfx_marketing_build_email_html')) {
    /**
     * Build a clean, lightweight, spam-safe responsive HTML email with mandatory brand footer & one-click unsubscribe link.
     */
    function gfx_marketing_build_email_html(
        string $renderedSubject,
        string $renderedBodyHtml,
        string $category,
        string $unsubscribeUrl,
        string $companyAddress = 'Graphicafix Digital Agency, Islamabad, Pakistan'
    ): string {
        $siteUrl = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') : 'https://graphicafix.com';
        if (stripos($siteUrl, 'localhost') !== false || stripos($siteUrl, '127.0.0.1') !== false) {
            $siteUrl = 'https://graphicafix.com';
        }
        $logoUrl  = $siteUrl . '/assets/images/logo.png';
        $safeCat  = htmlspecialchars($category !== '' ? $category : 'Newsletter', ENT_QUOTES, 'UTF-8');
        $safeSub  = htmlspecialchars($renderedSubject, ENT_QUOTES, 'UTF-8');
        $safeAddr = htmlspecialchars($companyAddress, ENT_QUOTES, 'UTF-8');
        $safeUnsub = htmlspecialchars($unsubscribeUrl, ENT_QUOTES, 'UTF-8');

        return "<!DOCTYPE html>
<html lang=\"en\">
<head>
<meta charset=\"utf-8\">
<meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">
<title>{$safeSub}</title>
</head>
<body style=\"margin:0;padding:0;background-color:#f4f6f8;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1e293b;\">
<table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" border=\"0\" style=\"background-color:#f4f6f8;padding:28px 12px;\">
  <tr>
    <td align=\"center\">
      <table role=\"presentation\" width=\"600\" cellpadding=\"0\" cellspacing=\"0\" border=\"0\" style=\"max-width:600px;width:100%;background-color:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #e2e8f0;\">
        <tr>
          <td style=\"background-color:#024442;padding:28px 32px;text-align:center;\">
            <img src=\"{$logoUrl}\" alt=\"Graphicafix\" style=\"max-height:42px;border:0;display:inline-block;margin-bottom:10px;\">
            <div style=\"margin-bottom:8px;\">
              <span style=\"display:inline-block;background-color:rgba(255,255,255,0.16);color:#ffffff;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.8px;padding:3px 11px;border-radius:12px;\">{$safeCat}</span>
            </div>
            <h1 style=\"margin:0;color:#ffffff;font-size:20px;line-height:1.35;font-weight:700;\">{$safeSub}</h1>
          </td>
        </tr>
        <tr>
          <td style=\"padding:30px 32px 24px 32px;font-size:15px;line-height:1.7;color:#334155;\">
            {$renderedBodyHtml}
          </td>
        </tr>
        <tr>
          <td style=\"background-color:#f8fafc;padding:18px 32px;text-align:center;border-top:1px solid #e2e8f0;font-size:12px;line-height:1.6;color:#64748b;\">
            <div style=\"font-weight:600;color:#475569;\">{$safeAddr}</div>
            <div style=\"margin-top:4px;\">
              <a href=\"{$siteUrl}\" style=\"color:#024442;text-decoration:none;font-weight:600;\">{$siteUrl}</a>
              &nbsp;&middot;&nbsp;
              <a href=\"{$safeUnsub}\" style=\"color:#64748b;text-decoration:underline;\">Unsubscribe</a>
            </div>
          </td>
        </tr>
      </table>
    </td>
  </tr>
</table>
</body>
</html>";
    }
}

// ══════════════════════════════════════════════════════════════════════════════
// 4. PRE-SEND ANTI-SPAM & DELIVERABILITY ANALYZER
// ══════════════════════════════════════════════════════════════════════════════

if (!function_exists('gfx_marketing_spam_check')) {
    function gfx_marketing_spam_check(string $subject, string $bodyHtml, array $smtpCfg = []): array {
        $warnings = [];
        $score = 100;

        $plain = trim(strip_tags($bodyHtml));
        $subj  = trim($subject);

        if ($subj === '') {
            $warnings[] = ['level' => 'error', 'msg' => 'Subject line is empty.'];
            $score -= 25;
        } else {
            if (strlen($subj) > 75) {
                $warnings[] = ['level' => 'warn', 'msg' => 'Subject is over 75 characters — shorter subjects (35–60 chars) get better inbox & open rates.'];
                $score -= 5;
            }
            $lettersOnly = preg_replace('/[^A-Za-z]/', '', $subj);
            if (strlen($lettersOnly) >= 6 && $lettersOnly === strtoupper($lettersOnly)) {
                $warnings[] = ['level' => 'warn', 'msg' => 'Subject is ALL CAPS — spam filters penalize all-caps subjects heavily.'];
                $score -= 18;
            }
            if (preg_match('/!{2,}|\${2,}/', $subj)) {
                $warnings[] = ['level' => 'warn', 'msg' => 'Avoid repeated exclamation marks (!!) or dollar signs ($$) in the subject.'];
                $score -= 12;
            }
        }

        $spamPhrases = [
            'act now', 'free money', 'guaranteed winner', 'click here immediately',
            '100% free', 'no credit card', 'buy now', 'urgent response required',
            'limited time only!!!', 'congratulations you won', 'risk-free'
        ];
        $hay = strtolower($subj . ' ' . $plain);
        $hits = [];
        foreach ($spamPhrases as $p) {
            if (strpos($hay, $p) !== false) {
                $hits[] = $p;
            }
        }
        if (!empty($hits)) {
            $warnings[] = ['level' => 'warn', 'msg' => 'High-risk spam trigger phrase(s) detected: "' . implode('", "', array_slice($hits, 0, 3)) . '".'];
            $score -= min(25, count($hits) * 10);
        }

        if (strlen($plain) < 40) {
            $warnings[] = ['level' => 'warn', 'msg' => 'Email body has very little text (< 40 chars). Image-only or ultra-short bulk emails often land in spam.'];
            $score -= 15;
        }

        $linkCount = preg_match_all('/<a\s[^>]*href=/i', $bodyHtml);
        if ($linkCount > 8) {
            $warnings[] = ['level' => 'warn', 'msg' => "Body contains {$linkCount} links. Keeping marketing emails to 1–4 focused links improves inbox placement."];
            $score -= 8;
        }
        if (preg_match('/bit\.ly|tinyurl\.com|t\.co|goo\.gl/i', $bodyHtml)) {
            $warnings[] = ['level' => 'warn', 'msg' => 'URL shorteners (bit.ly, tinyurl) are heavily flagged by spam filters — use full graphicafix.com URLs instead.'];
            $score -= 15;
        }

        if (empty($smtpCfg['ready'])) {
            $warnings[] = ['level' => 'error', 'msg' => 'No authenticated Marketing SMTP sender configured yet. Configure SMTP in Sender Settings before launching.'];
            $score -= 30;
        }

        $score = max(0, min(100, $score));
        return [
            'score'    => $score,
            'status'   => $score >= 80 ? 'good' : ($score >= 55 ? 'fair' : 'poor'),
            'warnings' => $warnings,
        ];
    }
}

// ══════════════════════════════════════════════════════════════════════════════
// 5. SMTP SETTINGS & QUOTA MANAGEMENT
// ══════════════════════════════════════════════════════════════════════════════

if (!function_exists('gfx_marketing_get_settings')) {
    function gfx_marketing_get_settings(mysqli $conn): array {
        ensure_marketing_schema($conn);
        $res = @$conn->query("SELECT * FROM `newsletter_smtp_settings` WHERE `id` = 1 LIMIT 1");
        $row = ($res instanceof mysqli_result) ? ($res->fetch_assoc() ?: []) : [];

        return [
            'sender_mode'        => $row['sender_mode'] ?? 'mailbox_account',
            'mailbox_account_id' => !empty($row['mailbox_account_id']) ? (int)$row['mailbox_account_id'] : null,
            'smtp_host'          => $row['smtp_host'] ?? 'smtp.hostinger.com',
            'smtp_port'          => (int)($row['smtp_port'] ?? 465),
            'smtp_encryption'    => $row['smtp_encryption'] ?? 'ssl',
            'smtp_username'      => $row['smtp_username'] ?? '',
            'has_password'       => !empty($row['smtp_password_enc']),
            'smtp_password_enc'  => $row['smtp_password_enc'] ?? '',
            'from_email'         => $row['from_email'] ?? 'hello@news.graphicafix.com',
            'from_name'          => $row['from_name'] ?? 'Graphicafix',
            'reply_to'           => $row['reply_to'] ?? 'info@graphicafix.com',
            'company_address'    => $row['company_address'] ?? 'Graphicafix Digital Agency, Islamabad, Pakistan',
            'batch_size'         => max(1, min(100, (int)($row['batch_size'] ?? 15))),
            'delay_ms'           => max(100, min(10000, (int)($row['delay_ms'] ?? 1200))),
            'hourly_limit'       => max(1, (int)($row['hourly_limit'] ?? 40)),
            'daily_limit'        => max(1, (int)($row['daily_limit'] ?? 90)),
        ];
    }
}

if (!function_exists('gfx_marketing_resolve_smtp')) {
    /**
     * Resolve active SMTP connection config (either from selected mail_accounts mailbox or custom SMTP settings).
     */
    function gfx_marketing_resolve_smtp(mysqli $conn): array {
        $cfg = gfx_marketing_get_settings($conn);
        $out = [
            'ready'           => false,
            'error'           => '',
            'source_label'    => '',
            'host'            => '',
            'port'            => 465,
            'encryption'      => 'ssl',
            'username'        => '',
            'password'        => '',
            'from_email'      => $cfg['from_email'],
            'from_name'       => $cfg['from_name'],
            'reply_to'        => $cfg['reply_to'],
            'company_address' => $cfg['company_address'],
            'batch_size'      => $cfg['batch_size'],
            'delay_ms'        => $cfg['delay_ms'],
            'hourly_limit'    => $cfg['hourly_limit'],
            'daily_limit'     => $cfg['daily_limit'],
        ];

        if ($cfg['sender_mode'] === 'custom_smtp') {
            $pass = '';
            if (!empty($cfg['smtp_password_enc'])) {
                try {
                    $pass = MailCrypto::decrypt($cfg['smtp_password_enc']);
                } catch (Throwable $e) {
                    $out['error'] = 'Failed to decrypt SMTP password. Please re-enter it in Sender Settings.';
                    return $out;
                }
            }
            if (empty($cfg['smtp_host']) || empty($cfg['smtp_username']) || $pass === '') {
                $out['error'] = 'Custom SMTP is incomplete (host, username, and password are required).';
                return $out;
            }
            $out['host']         = $cfg['smtp_host'];
            $out['port']         = $cfg['smtp_port'];
            $out['encryption']   = $cfg['smtp_encryption'];
            $out['username']     = $cfg['smtp_username'];
            $out['password']     = $pass;
            $out['from_email']   = filter_var($cfg['from_email'], FILTER_VALIDATE_EMAIL) ? $cfg['from_email'] : $cfg['smtp_username'];
            $out['source_label'] = "Custom SMTP ({$cfg['smtp_host']})";
            $out['ready']        = true;
            return $out;
        }

        // Mailbox account mode: use selected mailbox or auto-pick active system/marketing mailbox
        ensure_mail_schema($conn);
        $acct = null;
        if (!empty($cfg['mailbox_account_id'])) {
            $st = $conn->prepare("SELECT * FROM `mail_accounts` WHERE `id` = ? AND `is_active` = 1 LIMIT 1");
            if ($st) {
                $st->bind_param('i', $cfg['mailbox_account_id']);
                $st->execute();
                $acct = $st->get_result()->fetch_assoc();
                $st->close();
            }
        }
        if (!$acct) {
            $res = @$conn->query("SELECT * FROM `mail_accounts` WHERE `is_active` = 1 ORDER BY (CASE WHEN LOWER(`email_address`) LIKE 'marketing@%' OR LOWER(`email_address`) LIKE '%@news.%' THEN 0 ELSE 1 END), `is_system_sender` DESC, `id` ASC LIMIT 1");
            if ($res instanceof mysqli_result) {
                $acct = $res->fetch_assoc();
            }
        }
        if (!$acct) {
            $out['error'] = 'No active mailbox found in Mailbox Settings. Either add a mailbox or switch to Custom SMTP in Sender Settings.';
            return $out;
        }

        try {
            $pass = MailCrypto::decrypt((string)$acct['password_enc']);
        } catch (Throwable $e) {
            $out['error'] = 'Unable to decrypt password for mailbox ' . ($acct['email_address'] ?? '');
            return $out;
        }

        $out['host']         = trim((string)$acct['smtp_host']);
        $out['port']         = (int)($acct['smtp_port'] ?: 465);
        $out['encryption']   = trim((string)($acct['smtp_encryption'] ?: 'ssl'));
        $out['username']     = trim((string)($acct['username'] ?: $acct['email_address']));
        $out['password']     = $pass;
        // Important for SPF/DKIM alignment: when using a Hostinger mailbox, From address MUST match the authenticated mailbox email
        $out['from_email']   = trim((string)$acct['email_address']);
        $out['from_name']    = trim((string)($cfg['from_name'] ?: ($acct['display_name'] ?: 'Graphicafix')));
        $out['reply_to']     = filter_var($cfg['reply_to'], FILTER_VALIDATE_EMAIL) ? $cfg['reply_to'] : $out['from_email'];
        $out['source_label'] = 'Mailbox: ' . $out['from_email'];
        $out['ready']        = ($out['host'] !== '' && $out['username'] !== '' && $pass !== '');
        if (!$out['ready']) {
            $out['error'] = 'Selected mailbox is missing SMTP credentials.';
        }
        return $out;
    }
}

if (!function_exists('gfx_marketing_get_quota_usage')) {
    function gfx_marketing_get_quota_usage(mysqli $conn): array {
        ensure_marketing_schema($conn);
        $cfg = gfx_marketing_get_settings($conn);
        $hRes = @$conn->query("SELECT COUNT(*) AS c FROM `newsletter_campaign_queue` WHERE `status` = 'sent' AND `sent_at` >= DATE_SUB(NOW(), INTERVAL 1 HOUR)");
        $dRes = @$conn->query("SELECT COUNT(*) AS c FROM `newsletter_campaign_queue` WHERE `status` = 'sent' AND `sent_at` >= DATE_SUB(NOW(), INTERVAL 24 HOUR)");
        $pRes = @$conn->query("SELECT COUNT(*) AS c FROM `newsletter_campaign_queue` WHERE `status` = 'pending'");

        $sentHour = $hRes ? (int)($hRes->fetch_assoc()['c'] ?? 0) : 0;
        $sentDay  = $dRes ? (int)($dRes->fetch_assoc()['c'] ?? 0) : 0;
        $pending  = $pRes ? (int)($pRes->fetch_assoc()['c'] ?? 0) : 0;

        return [
            'sent_hour'      => $sentHour,
            'hourly_limit'   => $cfg['hourly_limit'],
            'remaining_hour' => max(0, $cfg['hourly_limit'] - $sentHour),
            'sent_day'       => $sentDay,
            'daily_limit'    => $cfg['daily_limit'],
            'remaining_day'  => max(0, $cfg['daily_limit'] - $sentDay),
            'pending_total'  => $pending,
        ];
    }
}

// ══════════════════════════════════════════════════════════════════════════════
// 6. AUDIENCE RESOLUTION & QUEUED BATCH SENDER
// ══════════════════════════════════════════════════════════════════════════════

if (!function_exists('gfx_marketing_fetch_audience')) {
    /**
     * Resolve built-in audience recipients with name/company/email merge data, skipping suppressed addresses.
     */
    function gfx_marketing_fetch_audience(mysqli $conn, string $audience): array {
        ensure_marketing_schema($conn);
        $suppressed = gfx_marketing_get_suppressed_map($conn);
        $rawList = [];

        if ($audience === 'Subscribers') {
            $res = @$conn->query("SELECT email, name, company FROM `newsletter_subscribers` WHERE `email` IS NOT NULL AND `email` != '' AND (`status` = 'subscribed' OR `status` IS NULL)");
            if ($res instanceof mysqli_result) {
                while ($r = $res->fetch_assoc()) $rawList[] = $r;
            }
        } elseif ($audience === 'CRM Leads') {
            $chk = @$conn->query("SHOW TABLES LIKE 'leads'");
            if ($chk instanceof mysqli_result && $chk->num_rows > 0) {
                $cols = array_column(@$conn->query("SHOW COLUMNS FROM `leads`")->fetch_all(MYSQLI_ASSOC) ?: [], 'Field');
                $nameCol = in_array('name', $cols, true) ? '`name`' : (in_array('client_name', $cols, true) ? '`client_name`' : "''");
                $compCol = in_array('company', $cols, true) ? '`company`' : "''";
                $servCol = in_array('service', $cols, true) ? '`service`' : (in_array('interest', $cols, true) ? '`interest`' : "''");
                $res = @$conn->query("SELECT `email`, {$nameCol} AS `name`, {$compCol} AS `company`, {$servCol} AS `service` FROM `leads` WHERE `email` IS NOT NULL AND `email` != ''");
                if ($res instanceof mysqli_result) {
                    while ($r = $res->fetch_assoc()) $rawList[] = $r;
                }
            }
        } elseif ($audience === 'All Clients') {
            $res = @$conn->query("SELECT `email`, `client_name` AS `name`, `company` FROM `clients` WHERE `email` IS NOT NULL AND `email` != ''");
            if ($res instanceof mysqli_result) {
                while ($r = $res->fetch_assoc()) $rawList[] = $r;
            }
            $res2 = @$conn->query("SELECT `email`, `name`, '' AS `company` FROM `users` WHERE `role` IN ('client', 'client_sub') AND `email` IS NOT NULL AND `email` != '' AND (`status` = 'active' OR `status` IS NULL)");
            if ($res2 instanceof mysqli_result) {
                while ($r = $res2->fetch_assoc()) $rawList[] = $r;
            }
        } elseif ($audience === 'Staff & Team') {
            $res = @$conn->query("SELECT `email`, `name`, COALESCE(`department`, '') AS `company` FROM `users` WHERE `role` IN ('super_admin', 'superadmin', 'admin', 'pm', 'user', 'hrm', 'sales', 'manager') AND `email` IS NOT NULL AND `email` != '' AND (`status` = 'active' OR `status` IS NULL)");
            if ($res instanceof mysqli_result) {
                while ($r = $res->fetch_assoc()) $rawList[] = $r;
            }
        } elseif ($audience === 'All Users') {
            $res = @$conn->query("SELECT `email`, `name`, COALESCE(`department`, '') AS `company` FROM `users` WHERE `email` IS NOT NULL AND `email` != '' AND (`status` = 'active' OR `status` IS NULL)");
            if ($res instanceof mysqli_result) {
                while ($r = $res->fetch_assoc()) $rawList[] = $r;
            }
        } elseif (strpos($audience, 'Role: ') === 0) {
            $targetRole = substr($audience, 6);
            $st = $conn->prepare("SELECT `email`, `name`, COALESCE(`department`, '') AS `company` FROM `users` WHERE `role` = ? AND `email` IS NOT NULL AND `email` != '' AND (`status` = 'active' OR `status` IS NULL)");
            if ($st) {
                $st->bind_param('s', $targetRole);
                $st->execute();
                $res = $st->get_result();
                while ($r = $res->fetch_assoc()) $rawList[] = $r;
                $st->close();
            }
        }

        $recipients = [];
        $seen = [];
        $skippedSuppressed = 0;
        $skippedInvalid = 0;

        foreach ($rawList as $r) {
            $em = strtolower(trim((string)($r['email'] ?? '')));
            if (!filter_var($em, FILTER_VALIDATE_EMAIL)) {
                $skippedInvalid++;
                continue;
            }
            if (isset($seen[$em])) continue;
            $seen[$em] = true;
            if (isset($suppressed[$em])) {
                $skippedSuppressed++;
                continue;
            }
            $name = trim((string)($r['name'] ?? ''));
            $merge = [
                'email'      => $em,
                'name'       => $name,
                'first_name' => gfx_marketing_extract_first_name($name),
                'company'    => trim((string)($r['company'] ?? '')),
            ];
            if (isset($r['service'])) {
                $merge['service'] = trim((string)$r['service']);
            }
            $recipients[] = ['email' => $em, 'name' => $name, 'merge' => $merge];
        }

        return [
            'recipients'        => $recipients,
            'skipped_suppressed'=> $skippedSuppressed,
            'skipped_invalid'   => $skippedInvalid,
        ];
    }
}

if (!function_exists('gfx_marketing_send_single_email')) {
    /**
     * Send one personalized marketing email over an existing or new SmtpClient with full RFC 8058 anti-spam headers.
     */
    function gfx_marketing_send_single_email(
        SmtpClient $smtp,
        array $smtpCfg,
        string $toEmail,
        string $toName,
        string $subjectTemplate,
        string $bodyTemplateHtml,
        string $category,
        array $mergeData,
        int $campaignId = 0
    ): array {
        $unsubUrl = gfx_marketing_unsubscribe_url($toEmail, $campaignId);
        $mergeData['email']           = $toEmail;
        $mergeData['unsubscribe_url'] = $unsubUrl;
        if (!isset($mergeData['name'])) $mergeData['name'] = $toName;

        $renderedSubject = gfx_marketing_render_template($subjectTemplate, $mergeData, false);
        $renderedBody    = gfx_marketing_format_body_html($bodyTemplateHtml, $mergeData);
        $fullHtml        = gfx_marketing_build_email_html(
            $renderedSubject,
            $renderedBody,
            $category,
            $unsubUrl,
            (string)($smtpCfg['company_address'] ?? 'Graphicafix Digital Agency, Islamabad, Pakistan')
        );

        // Clean plain-text alternative with explicit unsubscribe URL
        $plainBody = SmtpClient::htmlToPlainText($renderedBody)
            . "\n\n---\n"
            . ($smtpCfg['company_address'] ?? 'Graphicafix Digital Agency')
            . "\nUnsubscribe: {$unsubUrl}\n";

        $listUnsub = "<{$unsubUrl}>";
        if (!empty($smtpCfg['reply_to']) && filter_var($smtpCfg['reply_to'], FILTER_VALIDATE_EMAIL)) {
            $listUnsub .= ', <mailto:' . $smtpCfg['reply_to'] . '?subject=Unsubscribe>';
        }

        $res = $smtp->send([
            'from_email'    => $smtpCfg['from_email'],
            'from_name'     => $smtpCfg['from_name'],
            'reply_to'      => $smtpCfg['reply_to'],
            'to'            => [['email' => $toEmail, 'name' => $toName]],
            'subject'       => $renderedSubject,
            'body_html'     => $fullHtml,
            'body_text'     => $plainBody,
            'x_mailer'      => 'Graphicafix Marketing',
            'extra_headers' => [
                'List-Unsubscribe'      => $listUnsub,
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
                'Precedence'            => 'bulk',
                'X-Entity-Ref-ID'       => 'gfx-camp-' . $campaignId . '-' . bin2hex(random_bytes(6)),
            ],
        ]);

        return [
            'ok'         => true,
            'message_id' => $res['message_id'] ?? '',
        ];
    }
}

if (!function_exists('gfx_marketing_sync_campaign_counters')) {
    function gfx_marketing_sync_campaign_counters(mysqli $conn, int $campaignId): void {
        $st = $conn->prepare("
            SELECT
                SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) AS s_cnt,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS f_cnt,
                SUM(CASE WHEN status = 'skipped' THEN 1 ELSE 0 END) AS k_cnt,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS p_cnt
            FROM `newsletter_campaign_queue`
            WHERE `campaign_id` = ?
        ");
        if (!$st) return;
        $st->bind_param('i', $campaignId);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();

        $s = (int)($row['s_cnt'] ?? 0);
        $f = (int)($row['f_cnt'] ?? 0);
        $k = (int)($row['k_cnt'] ?? 0);
        $p = (int)($row['p_cnt'] ?? 0);

        if ($p === 0) {
            $u = $conn->prepare("UPDATE `newsletter_broadcasts` SET `sent_count` = ?, `failed_count` = ?, `skipped_count` = ?, `status` = CASE WHEN `status` = 'cancelled' THEN 'cancelled' ELSE 'completed' END, `completed_at` = COALESCE(`completed_at`, NOW()) WHERE `id` = ?");
            if ($u) {
                $u->bind_param('iiii', $s, $f, $k, $campaignId);
                $u->execute();
                $u->close();
            }
        } else {
            $u = $conn->prepare("UPDATE `newsletter_broadcasts` SET `sent_count` = ?, `failed_count` = ?, `skipped_count` = ? WHERE `id` = ?");
            if ($u) {
                $u->bind_param('iiii', $s, $f, $k, $campaignId);
                $u->execute();
                $u->close();
            }
        }
    }
}

if (!function_exists('gfx_marketing_process_batch')) {
    /**
     * Process up to $limitOverride (or settings batch_size) pending emails while strictly obeying hourly & daily limits.
     * Reuses one authenticated SMTP connection per batch with controlled pacing between recipients.
     */
    function gfx_marketing_process_batch(mysqli $conn, ?int $campaignId = null, ?int $limitOverride = null): array {
        ensure_marketing_schema($conn);

        $smtpCfg = gfx_marketing_resolve_smtp($conn);
        if (!$smtpCfg['ready']) {
            return ['ok' => false, 'error' => $smtpCfg['error'], 'sent' => 0, 'failed' => 0, 'skipped' => 0];
        }

        $quota = gfx_marketing_get_quota_usage($conn);
        $allowedByQuota = min($quota['remaining_hour'], $quota['remaining_day']);
        if ($allowedByQuota <= 0) {
            return [
                'ok'            => true,
                'quota_reached' => true,
                'message'       => "Sending quota reached ({$quota['sent_hour']}/{$quota['hourly_limit']} hourly, {$quota['sent_day']}/{$quota['daily_limit']} daily). Queue will automatically resume when the window resets.",
                'sent'          => 0,
                'failed'        => 0,
                'skipped'       => 0,
                'quota'         => $quota,
            ];
        }

        $batchLimit = min($allowedByQuota, $limitOverride !== null ? max(1, $limitOverride) : $smtpCfg['batch_size']);

        // Pick next active queued/sending campaign(s)
        $sql = "SELECT q.*, b.subject AS c_subject, b.category AS c_category, b.body_content AS c_body
                FROM `newsletter_campaign_queue` q
                INNER JOIN `newsletter_broadcasts` b ON b.id = q.campaign_id
                WHERE q.status = 'pending' AND b.status IN ('queued', 'sending')";
        if ($campaignId !== null && $campaignId > 0) {
            $sql .= " AND q.campaign_id = " . intval($campaignId);
        }
        $sql .= " ORDER BY q.campaign_id ASC, q.id ASC LIMIT " . intval($batchLimit);

        $res = @$conn->query($sql);
        $items = ($res instanceof mysqli_result) ? $res->fetch_all(MYSQLI_ASSOC) : [];

        if (empty($items)) {
            return [
                'ok'      => true,
                'message' => 'No pending queued emails to process.',
                'sent'    => 0,
                'failed'  => 0,
                'skipped' => 0,
                'quota'   => $quota,
            ];
        }

        $suppressed = gfx_marketing_get_suppressed_map($conn);
        $smtp = new SmtpClient(
            $smtpCfg['host'],
            $smtpCfg['port'],
            $smtpCfg['encryption'],
            $smtpCfg['username'],
            $smtpCfg['password'],
            25
        );

        try {
            $smtp->connect();
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'SMTP connection failed: ' . $e->getMessage(), 'sent' => 0, 'failed' => 0, 'skipped' => 0];
        }

        $sent = 0;
        $failed = 0;
        $skipped = 0;
        $touchedCampaigns = [];

        try {
            foreach ($items as $idx => $item) {
                $qid   = (int)$item['id'];
                $cid   = (int)$item['campaign_id'];
                $email = strtolower(trim((string)$item['recipient_email']));
                $name  = (string)($item['recipient_name'] ?? '');
                $touchedCampaigns[$cid] = true;

                // Mark campaign sending
                @$conn->query("UPDATE `newsletter_broadcasts` SET `status` = 'sending', `started_at` = COALESCE(`started_at`, NOW()) WHERE `id` = {$cid} AND `status` = 'queued'");

                // Re-verify suppression right before sending
                if (isset($suppressed[$email])) {
                    $stSkip = $conn->prepare("UPDATE `newsletter_campaign_queue` SET `status` = 'skipped', `last_error` = 'Suppressed / unsubscribed' WHERE `id` = ?");
                    if ($stSkip) {
                        $stSkip->bind_param('i', $qid);
                        $stSkip->execute();
                        $stSkip->close();
                    }
                    $skipped++;
                    continue;
                }

                $merge = json_decode((string)($item['merge_data_json'] ?? '{}'), true);
                if (!is_array($merge)) $merge = [];

                $effectiveSubject = (isset($item['custom_subject']) && trim((string)$item['custom_subject']) !== '')
                    ? (string)$item['custom_subject']
                    : (string)$item['c_subject'];
                $effectiveBody = (isset($item['custom_body']) && trim((string)$item['custom_body']) !== '')
                    ? (string)$item['custom_body']
                    : (string)$item['c_body'];

                try {
                    $sendRes = gfx_marketing_send_single_email(
                        $smtp,
                        $smtpCfg,
                        $email,
                        $name,
                        $effectiveSubject,
                        $effectiveBody,
                        (string)($item['c_category'] ?: 'Newsletter'),
                        $merge,
                        $cid
                    );

                    $mid = (string)($sendRes['message_id'] ?? '');
                    $stOk = $conn->prepare("UPDATE `newsletter_campaign_queue` SET `status` = 'sent', `attempts` = `attempts` + 1, `message_id` = ?, `last_error` = NULL, `sent_at` = NOW() WHERE `id` = ?");
                    if ($stOk) {
                        $stOk->bind_param('si', $mid, $qid);
                        $stOk->execute();
                        $stOk->close();
                    }
                    $sent++;
                } catch (Throwable $e) {
                    $errMsg = substr($e->getMessage(), 0, 500);
                    $attempts = (int)$item['attempts'] + 1;
                    // Permanent 5xx recipient error -> fail immediately; transient -> retry up to 2 attempts
                    $isPermanent5xx = (bool)preg_match('/\b5[0-9]{2}\b/', $errMsg);
                    $newStatus = ($isPermanent5xx || $attempts >= 2) ? 'failed' : 'pending';

                    $stErr = $conn->prepare("UPDATE `newsletter_campaign_queue` SET `status` = ?, `attempts` = ?, `last_error` = ? WHERE `id` = ?");
                    if ($stErr) {
                        $stErr->bind_param('sisi', $newStatus, $attempts, $errMsg, $qid);
                        $stErr->execute();
                        $stErr->close();
                    }
                    if ($newStatus === 'failed') {
                        $failed++;
                    }
                    // Attempt clean reconnect if SMTP socket dropped
                    try {
                        $smtp->disconnect();
                        $smtp->connect();
                    } catch (Throwable $re) {
                        break;
                    }
                }

                // Pacing delay between messages (avoid burst spam triggers)
                if ($idx < count($items) - 1 && $smtpCfg['delay_ms'] > 0) {
                    usleep((int)$smtpCfg['delay_ms'] * 1000);
                }
            }
        } finally {
            $smtp->disconnect();
        }

        foreach (array_keys($touchedCampaigns) as $cid) {
            gfx_marketing_sync_campaign_counters($conn, (int)$cid);
        }

        return [
            'ok'      => true,
            'sent'    => $sent,
            'failed'  => $failed,
            'skipped' => $skipped,
            'quota'   => gfx_marketing_get_quota_usage($conn),
        ];
    }
}
