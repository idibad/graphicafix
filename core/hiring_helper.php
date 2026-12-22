<?php
/**
 * core/hiring_helper.php
 * Full Hiring Pipeline, Interview Scheduling, Activity Timeline,
 * and Strictly HR-Only CV Submission Notifications for Graphicafix.
 */

require_once __DIR__ . '/notification_mailer.php';

// ══════════════════════════════════════════════════════════════════════════════
// 1. PIPELINE STAGES & METADATA
// ══════════════════════════════════════════════════════════════════════════════

if (!function_exists('gfx_hiring_stages')) {
    function gfx_hiring_stages(): array {
        return [
            'new'                 => ['label' => 'New',                 'bg' => '#e0f2fe', 'color' => '#0369a1', 'border' => '#bae6fd', 'step' => 1],
            'screening'           => ['label' => 'Screening',           'bg' => '#fef9c3', 'color' => '#a16207', 'border' => '#fde047', 'step' => 2],
            'shortlisted'         => ['label' => 'Shortlisted',         'bg' => '#dcfce7', 'color' => '#15803d', 'border' => '#86efac', 'step' => 3],
            'interview_scheduled' => ['label' => 'Interview Scheduled', 'bg' => '#ede9fe', 'color' => '#6d28d9', 'border' => '#c4b5fd', 'step' => 4],
            'interviewed'         => ['label' => 'Interviewed',         'bg' => '#e0e7ff', 'color' => '#3730a3', 'border' => '#a5b4fc', 'step' => 5],
            'offer_sent'          => ['label' => 'Offer Sent',          'bg' => '#ffedd5', 'color' => '#c2410c', 'border' => '#fdba74', 'step' => 6],
            'hired'               => ['label' => 'Hired',               'bg' => '#d1fae5', 'color' => '#047857', 'border' => '#6ee7b7', 'step' => 7],
            'rejected'            => ['label' => 'Rejected',            'bg' => '#fee2e2', 'color' => '#b91c1c', 'border' => '#fca5a5', 'step' => 0],
            'withdrawn'           => ['label' => 'Withdrawn',           'bg' => '#f1f5f9', 'color' => '#475569', 'border' => '#cbd5e1', 'step' => 0],
        ];
    }
}

if (!function_exists('gfx_hiring_normalize_stage')) {
    function gfx_hiring_normalize_stage(?string $status): string {
        $s = strtolower(trim((string)($status ?? 'new')));
        if ($s === '' || $s === 'pending') return 'new';
        if ($s === 'reviewing') return 'screening';
        $stages = gfx_hiring_stages();
        return isset($stages[$s]) ? $s : 'new';
    }
}

if (!function_exists('gfx_hiring_stage_meta')) {
    function gfx_hiring_stage_meta(?string $status): array {
        $norm   = gfx_hiring_normalize_stage($status);
        $stages = gfx_hiring_stages();
        return $stages[$norm] ?? $stages['new'];
    }
}

// ══════════════════════════════════════════════════════════════════════════════
// 2. SCHEMA INITIALIZATION & AUTO-PATCH
// ══════════════════════════════════════════════════════════════════════════════

if (!function_exists('ensure_hiring_schema')) {
    function ensure_hiring_schema($conn): bool {
        if (!$conn || !($conn instanceof mysqli)) {
            return false;
        }
        static $done = false;
        if ($done) {
            return true;
        }

        // Ensure base career_applications table exists
        @$conn->query("CREATE TABLE IF NOT EXISTS `career_applications` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(150) DEFAULT NULL,
            `email` VARCHAR(150) DEFAULT NULL,
            `phone` VARCHAR(50) DEFAULT NULL,
            `position` VARCHAR(150) DEFAULT NULL,
            `skills` TEXT DEFAULT NULL,
            `portfolio` TEXT DEFAULT NULL,
            `experience` VARCHAR(100) DEFAULT NULL,
            `cv` VARCHAR(255) DEFAULT NULL,
            `bio` TEXT DEFAULT NULL,
            `applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `status` VARCHAR(30) NOT NULL DEFAULT 'new'
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Widen status column and patch new ATS fields onto career_applications
        @$conn->query("ALTER TABLE `career_applications` MODIFY COLUMN `status` VARCHAR(30) NOT NULL DEFAULT 'new'");
        // Normalize legacy 'reviewing' -> 'screening'
        @$conn->query("UPDATE `career_applications` SET `status` = 'screening' WHERE `status` = 'reviewing'");

        $appCols = [];
        $r1 = @$conn->query("SHOW COLUMNS FROM `career_applications`");
        if ($r1 instanceof mysqli_result) {
            $appCols = array_column($r1->fetch_all(MYSQLI_ASSOC), 'Field');
        }
        $appPatches = [
            'rating'           => "ALTER TABLE `career_applications` ADD COLUMN `rating` TINYINT NULL DEFAULT NULL AFTER `status`",
            'hr_notes'         => "ALTER TABLE `career_applications` ADD COLUMN `hr_notes` TEXT NULL DEFAULT NULL AFTER `rating`",
            'expected_salary'  => "ALTER TABLE `career_applications` ADD COLUMN `expected_salary` VARCHAR(100) NULL DEFAULT NULL AFTER `hr_notes`",
            'offered_salary'   => "ALTER TABLE `career_applications` ADD COLUMN `offered_salary` VARCHAR(100) NULL DEFAULT NULL AFTER `expected_salary`",
            'joining_date'     => "ALTER TABLE `career_applications` ADD COLUMN `joining_date` DATE NULL DEFAULT NULL AFTER `offered_salary`",
            'offer_notes'      => "ALTER TABLE `career_applications` ADD COLUMN `offer_notes` TEXT NULL DEFAULT NULL AFTER `joining_date`",
            'rejection_reason' => "ALTER TABLE `career_applications` ADD COLUMN `rejection_reason` VARCHAR(255) NULL DEFAULT NULL AFTER `offer_notes`",
            'reviewed_by'      => "ALTER TABLE `career_applications` ADD COLUMN `reviewed_by` INT NULL DEFAULT NULL AFTER `rejection_reason`",
            'updated_at'       => "ALTER TABLE `career_applications` ADD COLUMN `updated_at` DATETIME NULL DEFAULT NULL AFTER `reviewed_by`",
        ];
        foreach ($appPatches as $col => $ddl) {
            if (!in_array($col, $appCols, true)) {
                @$conn->query($ddl);
            }
        }

        // Interview rounds table
        @$conn->query("CREATE TABLE IF NOT EXISTS `career_interviews` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `application_id` INT NOT NULL,
            `round_name` VARCHAR(100) NOT NULL DEFAULT 'Initial HR Screening',
            `interview_date` DATE NOT NULL,
            `interview_time` TIME NOT NULL,
            `duration_minutes` INT NOT NULL DEFAULT 30,
            `interview_mode` VARCHAR(40) NOT NULL DEFAULT 'Online (Google Meet)',
            `location_or_link` VARCHAR(500) NULL DEFAULT NULL,
            `interviewer_user_id` INT NULL DEFAULT NULL,
            `interviewer_name` VARCHAR(150) NULL DEFAULT NULL,
            `notes_for_candidate` TEXT NULL DEFAULT NULL,
            `internal_notes` TEXT NULL DEFAULT NULL,
            `feedback` TEXT NULL DEFAULT NULL,
            `score` TINYINT NULL DEFAULT NULL,
            `outcome` VARCHAR(30) NOT NULL DEFAULT 'scheduled',
            `candidate_notified` TINYINT(1) NOT NULL DEFAULT 0,
            `created_by` INT NULL DEFAULT NULL,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_ci_app` (`application_id`),
            INDEX `idx_ci_date_outcome` (`interview_date`, `outcome`),
            INDEX `idx_ci_interviewer` (`interviewer_user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Hiring activity / audit timeline table
        @$conn->query("CREATE TABLE IF NOT EXISTS `career_activity_logs` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `application_id` INT NOT NULL,
            `actor_user_id` INT NULL DEFAULT NULL,
            `actor_name` VARCHAR(120) NULL DEFAULT NULL,
            `action_type` VARCHAR(50) NOT NULL,
            `summary` VARCHAR(255) NOT NULL,
            `details` TEXT NULL DEFAULT NULL,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_cal_app` (`application_id`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $done = true;
        return true;
    }
}

// ══════════════════════════════════════════════════════════════════════════════
// 3. ACTIVITY LOGGING & CV PATH RESOLUTION
// ══════════════════════════════════════════════════════════════════════════════

if (!function_exists('gfx_hiring_log_activity')) {
    function gfx_hiring_log_activity(
        mysqli $conn,
        int $applicationId,
        string $actionType,
        string $summary,
        ?string $details = null,
        ?int $actorUserId = null,
        ?string $actorName = null
    ): void {
        if ($applicationId <= 0) return;
        ensure_hiring_schema($conn);
        $st = @$conn->prepare("
            INSERT INTO `career_activity_logs`
            (`application_id`, `actor_user_id`, `actor_name`, `action_type`, `summary`, `details`, `created_at`)
            VALUES (?, ?, ?, ?, ?, ?, NOW())
        ");
        if ($st) {
            $st->bind_param('iissss', $applicationId, $actorUserId, $actorName, $actionType, $summary, $details);
            $st->execute();
            $st->close();
        }
    }
}

if (!function_exists('gfx_hiring_resolve_cv_url')) {
    /**
     * Resolve stored CV path (handles both root uploads/cvs/ and legacy pages/uploads/cvs/).
     */
    function gfx_hiring_resolve_cv_url(?string $cvPath): string {
        $p = ltrim(trim((string)($cvPath ?? '')), '/');
        if ($p === '') return '';
        $root = dirname(__DIR__);
        if (is_file($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $p))) {
            return '/' . $p;
        }
        if (strpos($p, 'pages/') !== 0 && is_file($root . DIRECTORY_SEPARATOR . 'pages' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $p))) {
            return '/pages/' . $p;
        }
        return '/' . $p;
    }
}

// ══════════════════════════════════════════════════════════════════════════════
// 4. HR-ONLY RECIPIENT QUERY & NOTIFICATIONS
// ══════════════════════════════════════════════════════════════════════════════

if (!function_exists('gfx_hiring_get_hr_users')) {
    /**
     * Fetch all active staff users who have effective access to the HR / Job Applications module
     * (either via role default — super_admin, admin, hrm — or via per-user module_overrides grant,
     * excluding anyone with applications explicitly revoked).
     */
    function gfx_hiring_get_hr_users(mysqli $conn): array {
        require_once __DIR__ . '/module_permissions.php';
        $users = [];

        $hasOverridesCol = false;
        $chk = @$conn->query("SHOW COLUMNS FROM `users` LIKE 'module_overrides'");
        if ($chk instanceof mysqli_result && $chk->num_rows > 0) {
            $hasOverridesCol = true;
        }

        $selectCols = $hasOverridesCol
            ? "`user_id`, `name`, `email`, `role`, `module_overrides`"
            : "`user_id`, `name`, `email`, `role`";

        $res = @$conn->query("
            SELECT {$selectCols}
            FROM `users`
            WHERE (`status` = 'active' OR `status` IS NULL)
              AND LOWER(TRIM(`role`)) NOT IN ('student', 'client', 'client_sub')
            ORDER BY `user_id` ASC
        ");
        if ($res instanceof mysqli_result) {
            while ($row = $res->fetch_assoc()) {
                $r  = gfx_normalize_role($row['role'] ?? '');
                $ov = $hasOverridesCol ? gfx_parse_module_overrides($row['module_overrides'] ?? null) : ['grant' => [], 'revoke' => []];
                if (gfx_has_module_access($r, 'applications', $ov)) {
                    $users[] = $row;
                }
            }
        }
        return $users;
    }
}

if (!function_exists('notifyHrNewApplication')) {
    /**
     * Notify ONLY users with HR roles (hrm / hr) via Email, In-App Notification, and Web Push
     * whenever a new candidate submits a CV / application.
     */
    function notifyHrNewApplication(mysqli $conn, int $applicationId): array {
        $result = ['hr_count' => 0, 'emails_sent' => 0, 'in_app_sent' => 0];
        if ($applicationId <= 0) return $result;
        ensure_hiring_schema($conn);

        $st = @$conn->prepare("SELECT * FROM `career_applications` WHERE `id` = ? LIMIT 1");
        if (!$st) return $result;
        $st->bind_param('i', $applicationId);
        $st->execute();
        $app = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$app) return $result;

        $hrUsers = gfx_hiring_get_hr_users($conn);
        $result['hr_count'] = count($hrUsers);
        if (empty($hrUsers)) {
            return $result;
        }

        $siteUrl = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') : 'https://graphicafix.com';
        $ctaUrl  = $siteUrl . '/admin/manage_applications.php?view=' . $applicationId;

        $candName  = trim((string)($app['name'] ?: 'Applicant'));
        $candEmail = trim((string)($app['email'] ?? ''));
        $candPhone = trim((string)($app['phone'] ?? ''));
        $position  = trim((string)($app['position'] ?: 'General Application'));
        $exp       = trim((string)($app['experience'] ?? 'Not specified'));
        $skills    = trim((string)($app['skills'] ?? ''));
        $portfolio = trim((string)($app['portfolio'] ?? ''));
        $bio       = trim((string)($app['bio'] ?? ''));
        $cvRelUrl  = gfx_hiring_resolve_cv_url($app['cv'] ?? '');
        $cvAbsUrl  = $cvRelUrl !== '' ? ($siteUrl . $cvRelUrl) : '';

        $subject = "New CV Received: {$candName} — {$position}";
        $heading = "New Job Application Received";

        $pushIds = [];
        foreach ($hrUsers as $hr) {
            $uid = (int)($hr['user_id'] ?? 0);
            if ($uid <= 0) continue;
            $pushIds[] = $uid;

            // In-app notification strictly for HR user
            try {
                $nTitle = "New CV: {$candName} ({$position})";
                $nMsg   = "{$candName} applied for {$position}" . ($exp !== '' ? " · {$exp}" : '') . ($candEmail !== '' ? " ({$candEmail})" : '');
                $nLink  = "manage_applications.php?view={$applicationId}";
                $insN   = @$conn->prepare("INSERT INTO `notifications` (`type`, `title`, `message`, `link`, `reference_id`, `user_id`, `created_at`) VALUES ('new_application', ?, ?, ?, ?, ?, NOW())");
                if ($insN) {
                    $insN->bind_param('sssii', $nTitle, $nMsg, $nLink, $applicationId, $uid);
                    if ($insN->execute()) {
                        $result['in_app_sent']++;
                    }
                    $insN->close();
                }
            } catch (Throwable $e) {}

            // Email strictly to HR user
            $hrEmail = trim((string)($hr['email'] ?? ''));
            $hrName  = trim((string)($hr['name'] ?: 'HR Team'));
            if ($hrEmail !== '' && filter_var($hrEmail, FILTER_VALIDATE_EMAIL)) {
                $cvRow = $cvAbsUrl !== ''
                    ? "<tr><td style='padding:8px 0;color:#64748b;font-weight:600;border-bottom:1px solid #f1f5f9;'>Attached CV:</td><td style='padding:8px 0;border-bottom:1px solid #f1f5f9;'><a href='" . htmlspecialchars($cvAbsUrl, ENT_QUOTES, 'UTF-8') . "' style='color:#024442;font-weight:700;text-decoration:underline;'>Download / View CV</a></td></tr>"
                    : '';
                $portRow = $portfolio !== ''
                    ? "<tr><td style='padding:8px 0;color:#64748b;font-weight:600;border-bottom:1px solid #f1f5f9;'>Portfolio:</td><td style='padding:8px 0;border-bottom:1px solid #f1f5f9;'><a href='" . htmlspecialchars($portfolio, ENT_QUOTES, 'UTF-8') . "' style='color:#024442;text-decoration:underline;'>" . htmlspecialchars($portfolio, ENT_QUOTES, 'UTF-8') . "</a></td></tr>"
                    : '';
                $skillsRow = $skills !== ''
                    ? "<tr><td style='padding:8px 0;color:#64748b;font-weight:600;border-bottom:1px solid #f1f5f9;'>Skills:</td><td style='padding:8px 0;color:#0f172a;border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($skills, ENT_QUOTES, 'UTF-8') . "</td></tr>"
                    : '';
                $bioBlock = $bio !== ''
                    ? "<div style='background:#f8fafc;border-left:3px solid #024442;padding:12px 16px;margin:16px 0 20px;color:#475569;font-size:13.5px;'><strong>Cover Note / Bio:</strong><br>" . nl2br(htmlspecialchars(mb_substr($bio, 0, 700), ENT_QUOTES, 'UTF-8')) . "</div>"
                    : '';

                $body = "
                <p style='margin:0 0 14px 0;'>Hello <strong>" . htmlspecialchars($hrName, ENT_QUOTES, 'UTF-8') . "</strong>,</p>
                <p style='margin:0 0 18px 0;'>A new candidate has submitted an application and CV on the Graphicafix Careers portal:</p>
                <table style='width:100%;border-collapse:collapse;margin-bottom:16px;font-size:14px;'>
                    <tr>
                        <td style='padding:8px 0;color:#64748b;font-weight:600;width:130px;border-bottom:1px solid #f1f5f9;'>Applicant:</td>
                        <td style='padding:8px 0;color:#0f172a;font-weight:700;border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($candName, ENT_QUOTES, 'UTF-8') . "</td>
                    </tr>
                    <tr>
                        <td style='padding:8px 0;color:#64748b;font-weight:600;border-bottom:1px solid #f1f5f9;'>Position:</td>
                        <td style='padding:8px 0;color:#024442;font-weight:700;border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($position, ENT_QUOTES, 'UTF-8') . "</td>
                    </tr>
                    <tr>
                        <td style='padding:8px 0;color:#64748b;font-weight:600;border-bottom:1px solid #f1f5f9;'>Email:</td>
                        <td style='padding:8px 0;color:#0f172a;border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($candEmail, ENT_QUOTES, 'UTF-8') . "</td>
                    </tr>
                    <tr>
                        <td style='padding:8px 0;color:#64748b;font-weight:600;border-bottom:1px solid #f1f5f9;'>Phone:</td>
                        <td style='padding:8px 0;color:#0f172a;border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($candPhone ?: '—', ENT_QUOTES, 'UTF-8') . "</td>
                    </tr>
                    <tr>
                        <td style='padding:8px 0;color:#64748b;font-weight:600;border-bottom:1px solid #f1f5f9;'>Experience:</td>
                        <td style='padding:8px 0;color:#0f172a;border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($exp, ENT_QUOTES, 'UTF-8') . "</td>
                    </tr>
                    {$skillsRow}
                    {$portRow}
                    {$cvRow}
                </table>
                {$bioBlock}";

                if (sendNotificationEmail($hrEmail, $subject, $heading, $body, 'Review Application & Schedule Interview', $ctaUrl)) {
                    $result['emails_sent']++;
                }
            }
        }

        // Web Push strictly to HR users
        if (!empty($pushIds) && class_exists('PushService')) {
            try {
                PushService::sendToUsers(
                    $conn,
                    $pushIds,
                    'admin_alerts',
                    "New CV: {$candName}",
                    "Applied for {$position}" . ($exp !== '' ? " ({$exp})" : ''),
                    'admin/manage_applications.php?view=' . $applicationId,
                    ['tag' => 'career-app-' . $applicationId, 'urgency' => 'high']
                );
            } catch (Throwable $e) {}
        }

        return $result;
    }
}

if (!function_exists('notifyApplicantReceived')) {
    /**
     * Send a polite confirmation email to the applicant acknowledging receipt of their CV.
     */
    function notifyApplicantReceived(mysqli $conn, int $applicationId): bool {
        if ($applicationId <= 0) return false;
        $st = @$conn->prepare("SELECT `name`, `email`, `position` FROM `career_applications` WHERE `id` = ? LIMIT 1");
        if (!$st) return false;
        $st->bind_param('i', $applicationId);
        $st->execute();
        $app = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$app || empty($app['email']) || !filter_var($app['email'], FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $candName = htmlspecialchars($app['name'] ?: 'Applicant', ENT_QUOTES, 'UTF-8');
        $position = htmlspecialchars($app['position'] ?: 'our open position', ENT_QUOTES, 'UTF-8');
        $subject  = "Application Received: {$app['position']} at Graphicafix";
        $heading  = "We Received Your Application";

        $body = "
        <p style='margin:0 0 14px 0;'>Dear <strong>{$candName}</strong>,</p>
        <p style='margin:0 0 16px 0;'>Thank you for applying for the <strong>{$position}</strong> role at <strong>Graphicafix</strong>. Our HR team has received your CV and application details.</p>
        <div style='background:#f0fdfa;border:1px solid #99f6e4;border-radius:8px;padding:14px 18px;margin-bottom:18px;font-size:13.5px;color:#0f172a;'>
            <strong>What happens next?</strong><br>
            Our HR team reviews every application carefully. If your profile aligns with what we are looking for, we will reach out with interview details.
        </div>
        <p style='margin:0;color:#64748b;font-size:13px;'>Best regards,<br><strong>Graphicafix HR Team</strong></p>";

        return sendNotificationEmail($app['email'], $subject, $heading, $body);
    }
}

if (!function_exists('notifyInterviewScheduled')) {
    /**
     * Send interview invite email to the candidate + internal email/in-app/push alert to the assigned interviewer.
     */
    function notifyInterviewScheduled(mysqli $conn, int $interviewId, bool $isReschedule = false, bool $notifyCandidate = true): array {
        $out = ['candidate_emailed' => false, 'interviewer_notified' => false];
        if ($interviewId <= 0) return $out;
        ensure_hiring_schema($conn);

        $st = @$conn->prepare("
            SELECT i.*, a.name AS cand_name, a.email AS cand_email, a.position AS cand_position,
                   u.name AS int_user_name, u.email AS int_user_email
            FROM `career_interviews` i
            INNER JOIN `career_applications` a ON a.id = i.application_id
            LEFT JOIN `users` u ON u.user_id = i.interviewer_user_id
            WHERE i.id = ?
            LIMIT 1
        ");
        if (!$st) return $out;
        $st->bind_param('i', $interviewId);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$row) return $out;

        $dateStr = date('l, M d, Y', strtotime($row['interview_date']));
        $timeStr = date('g:i A', strtotime($row['interview_time']));
        $dur     = (int)($row['duration_minutes'] ?: 30);
        $mode    = trim((string)($row['interview_mode'] ?: 'Online (Google Meet)'));
        $loc     = trim((string)($row['location_or_link'] ?? ''));
        $round   = trim((string)($row['round_name'] ?: 'Interview'));
        $intName = trim((string)($row['interviewer_name'] ?: ($row['int_user_name'] ?? 'Graphicafix Hiring Panel')));
        $candNotes = trim((string)($row['notes_for_candidate'] ?? ''));

        $locHtml = '';
        if ($loc !== '') {
            if (preg_match('/^https?:\/\//i', $loc)) {
                $locHtml = "<a href='" . htmlspecialchars($loc, ENT_QUOTES, 'UTF-8') . "' style='color:#024442;font-weight:700;text-decoration:underline;'>" . htmlspecialchars($loc, ENT_QUOTES, 'UTF-8') . "</a>";
            } else {
                $locHtml = htmlspecialchars($loc, ENT_QUOTES, 'UTF-8');
            }
        }

        // 1. Candidate Email
        if ($notifyCandidate && !empty($row['cand_email']) && filter_var($row['cand_email'], FILTER_VALIDATE_EMAIL)) {
            $subject = ($isReschedule ? 'Interview Rescheduled: ' : 'Interview Invitation: ') . $row['cand_position'] . ' — Graphicafix';
            $heading = $isReschedule ? 'Your Interview Has Been Rescheduled' : 'Interview Invitation';

            $notesBlock = $candNotes !== ''
                ? "<div style='background:#f8fafc;border-left:3px solid #024442;padding:12px 16px;margin:16px 0;color:#334155;font-size:13.5px;'><strong>Preparation / Instructions:</strong><br>" . nl2br(htmlspecialchars($candNotes, ENT_QUOTES, 'UTF-8')) . "</div>"
                : '';

            $ctaText = ($loc !== '' && preg_match('/^https?:\/\//i', $loc)) ? 'Join Interview Link' : '';
            $ctaUrl  = ($ctaText !== '') ? $loc : '';

            $body = "
            <p style='margin:0 0 14px 0;'>Dear <strong>" . htmlspecialchars($row['cand_name'], ENT_QUOTES, 'UTF-8') . "</strong>,</p>
            <p style='margin:0 0 18px 0;'>" . ($isReschedule
                ? "Please note that your interview for <strong>" . htmlspecialchars($row['cand_position'], ENT_QUOTES, 'UTF-8') . "</strong> at Graphicafix has been rescheduled to the updated slot below:"
                : "We are pleased to invite you to an interview for the <strong>" . htmlspecialchars($row['cand_position'], ENT_QUOTES, 'UTF-8') . "</strong> position at Graphicafix.") . "</p>
            <table style='width:100%;border-collapse:collapse;margin-bottom:16px;font-size:14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;'>
                <tr>
                    <td style='padding:10px 14px;color:#64748b;font-weight:600;width:140px;border-bottom:1px solid #e2e8f0;'>Interview Round:</td>
                    <td style='padding:10px 14px;color:#0f172a;font-weight:700;border-bottom:1px solid #e2e8f0;'>" . htmlspecialchars($round, ENT_QUOTES, 'UTF-8') . "</td>
                </tr>
                <tr>
                    <td style='padding:10px 14px;color:#64748b;font-weight:600;border-bottom:1px solid #e2e8f0;'>Date &amp; Time:</td>
                    <td style='padding:10px 14px;color:#024442;font-weight:700;border-bottom:1px solid #e2e8f0;'>{$dateStr} at {$timeStr} ({$dur} mins)</td>
                </tr>
                <tr>
                    <td style='padding:10px 14px;color:#64748b;font-weight:600;border-bottom:1px solid #e2e8f0;'>Format / Mode:</td>
                    <td style='padding:10px 14px;color:#0f172a;border-bottom:1px solid #e2e8f0;'>" . htmlspecialchars($mode, ENT_QUOTES, 'UTF-8') . "</td>
                </tr>"
                . ($locHtml !== '' ? "<tr><td style='padding:10px 14px;color:#64748b;font-weight:600;border-bottom:1px solid #e2e8f0;'>Link / Location:</td><td style='padding:10px 14px;border-bottom:1px solid #e2e8f0;'>{$locHtml}</td></tr>" : '')
                . "<tr>
                    <td style='padding:10px 14px;color:#64748b;font-weight:600;'>Interviewer:</td>
                    <td style='padding:10px 14px;color:#0f172a;font-weight:600;'>" . htmlspecialchars($intName, ENT_QUOTES, 'UTF-8') . "</td>
                </tr>
            </table>
            {$notesBlock}
            <p style='margin:0;color:#64748b;font-size:13px;'>If you need to reschedule, please reply to this email at your earliest convenience.<br><br>Best regards,<br><strong>Graphicafix HR Team</strong></p>";

            if (sendNotificationEmail($row['cand_email'], $subject, $heading, $body, $ctaText, $ctaUrl)) {
                $out['candidate_emailed'] = true;
                @$conn->query("UPDATE `career_interviews` SET `candidate_notified` = 1 WHERE `id` = " . (int)$interviewId);
            }
        }

        // 2. Assigned Internal Interviewer Notification
        $intUid = (int)($row['interviewer_user_id'] ?? 0);
        if ($intUid > 0) {
            $siteUrl = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') : 'https://graphicafix.com';
            $appUrl  = $siteUrl . '/admin/manage_applications.php?view=' . (int)$row['application_id'];

            try {
                $nTitle = ($isReschedule ? 'Interview Rescheduled: ' : 'Interview Assigned: ') . $row['cand_name'];
                $nMsg   = "{$round} for {$row['cand_position']} on {$dateStr} at {$timeStr} ({$mode})";
                $nLink  = "manage_applications.php?view=" . (int)$row['application_id'];
                $insN   = @$conn->prepare("INSERT INTO `notifications` (`type`, `title`, `message`, `link`, `reference_id`, `user_id`, `created_at`) VALUES ('interview_scheduled', ?, ?, ?, ?, ?, NOW())");
                if ($insN) {
                    $appIdInt = (int)$row['application_id'];
                    $insN->bind_param('sssii', $nTitle, $nMsg, $nLink, $appIdInt, $intUid);
                    $insN->execute();
                    $insN->close();
                }
            } catch (Throwable $e) {}

            if (!empty($row['int_user_email']) && filter_var($row['int_user_email'], FILTER_VALIDATE_EMAIL)) {
                $iSub  = ($isReschedule ? 'Interview Rescheduled: ' : 'Interview Scheduled: ') . $row['cand_name'] . ' (' . $row['cand_position'] . ')';
                $iHead = $isReschedule ? 'Interview Slot Updated' : 'You Are Assigned as Interviewer';
                $iBody = "
                <p style='margin:0 0 14px 0;'>Hello <strong>" . htmlspecialchars($row['int_user_name'] ?: 'Team Member', ENT_QUOTES, 'UTF-8') . "</strong>,</p>
                <p style='margin:0 0 16px 0;'>You have been scheduled to conduct an interview for <strong>" . htmlspecialchars($row['cand_name'], ENT_QUOTES, 'UTF-8') . "</strong> (<strong>" . htmlspecialchars($row['cand_position'], ENT_QUOTES, 'UTF-8') . "</strong>):</p>
                <table style='width:100%;border-collapse:collapse;margin-bottom:16px;font-size:14px;'>
                    <tr><td style='padding:7px 0;color:#64748b;font-weight:600;width:130px;border-bottom:1px solid #f1f5f9;'>Round:</td><td style='padding:7px 0;font-weight:700;border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($round, ENT_QUOTES, 'UTF-8') . "</td></tr>
                    <tr><td style='padding:7px 0;color:#64748b;font-weight:600;border-bottom:1px solid #f1f5f9;'>Date &amp; Time:</td><td style='padding:7px 0;color:#024442;font-weight:700;border-bottom:1px solid #f1f5f9;'>{$dateStr} at {$timeStr} ({$dur} mins)</td></tr>
                    <tr><td style='padding:7px 0;color:#64748b;font-weight:600;border-bottom:1px solid #f1f5f9;'>Mode:</td><td style='padding:7px 0;border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($mode, ENT_QUOTES, 'UTF-8') . "</td></tr>"
                    . ($locHtml !== '' ? "<tr><td style='padding:7px 0;color:#64748b;font-weight:600;'>Link / Location:</td><td style='padding:7px 0;'>{$locHtml}</td></tr>" : '')
                . "</table>";
                sendNotificationEmail($row['int_user_email'], $iSub, $iHead, $iBody, 'Open Candidate Profile & CV', $appUrl);
                $out['interviewer_notified'] = true;
            }
        }

        return $out;
    }
}

if (!function_exists('notifyCandidateStageUpdate')) {
    /**
     * Send candidate-facing stage email (Shortlisted, Offer Sent, Hired, Rejected) when requested by HR.
     */
    function notifyCandidateStageUpdate(mysqli $conn, int $applicationId, string $newStage, array $extra = []): bool {
        if ($applicationId <= 0) return false;
        $st = @$conn->prepare("SELECT * FROM `career_applications` WHERE `id` = ? LIMIT 1");
        if (!$st) return false;
        $st->bind_param('i', $applicationId);
        $st->execute();
        $app = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$app || empty($app['email']) || !filter_var($app['email'], FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $candName = htmlspecialchars($app['name'] ?: 'Candidate', ENT_QUOTES, 'UTF-8');
        $position = htmlspecialchars($app['position'] ?: 'the role', ENT_QUOTES, 'UTF-8');

        if ($newStage === 'shortlisted') {
            $subject = "You've Been Shortlisted: {$app['position']} at Graphicafix";
            $heading = "Application Shortlisted";
            $body = "
            <p style='margin:0 0 14px 0;'>Dear <strong>{$candName}</strong>,</p>
            <p style='margin:0 0 16px 0;'>Great news! Your application for <strong>{$position}</strong> at Graphicafix has been <strong>shortlisted</strong> by our HR team.</p>
            <p style='margin:0 0 16px 0;'>We will follow up shortly with available interview slots and next steps.</p>
            <p style='margin:0;color:#64748b;font-size:13px;'>Warm regards,<br><strong>Graphicafix HR Team</strong></p>";
            return sendNotificationEmail($app['email'], $subject, $heading, $body);
        }

        if ($newStage === 'offer_sent') {
            $salary  = trim((string)($extra['offered_salary'] ?? ($app['offered_salary'] ?? '')));
            $joining = trim((string)($extra['joining_date'] ?? ($app['joining_date'] ?? '')));
            $notes   = trim((string)($extra['offer_notes'] ?? ($app['offer_notes'] ?? '')));
            $joinFmt = $joining !== '' ? date('M d, Y', strtotime($joining)) : 'To be confirmed';

            $subject = "Job Offer: {$app['position']} at Graphicafix";
            $heading = "Congratulations! Offer of Employment";
            $body = "
            <p style='margin:0 0 14px 0;'>Dear <strong>{$candName}</strong>,</p>
            <p style='margin:0 0 18px 0;'>We are delighted to extend an official offer to join <strong>Graphicafix</strong> as <strong>{$position}</strong>!</p>
            <table style='width:100%;border-collapse:collapse;margin-bottom:16px;font-size:14px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;'>
                <tr><td style='padding:10px 14px;color:#166534;font-weight:600;width:150px;border-bottom:1px solid #bbf7d0;'>Role:</td><td style='padding:10px 14px;color:#0f172a;font-weight:700;border-bottom:1px solid #bbf7d0;'>{$position}</td></tr>"
                . ($salary !== '' ? "<tr><td style='padding:10px 14px;color:#166534;font-weight:600;border-bottom:1px solid #bbf7d0;'>Compensation:</td><td style='padding:10px 14px;color:#0f172a;font-weight:700;border-bottom:1px solid #bbf7d0;'>" . htmlspecialchars($salary, ENT_QUOTES, 'UTF-8') . "</td></tr>" : '')
                . "<tr><td style='padding:10px 14px;color:#166534;font-weight:600;'>Proposed Joining:</td><td style='padding:10px 14px;color:#0f172a;font-weight:700;'>{$joinFmt}</td></tr>
            </table>"
            . ($notes !== '' ? "<div style='background:#f8fafc;border-left:3px solid #024442;padding:12px 16px;margin:14px 0;font-size:13.5px;color:#334155;'>" . nl2br(htmlspecialchars($notes, ENT_QUOTES, 'UTF-8')) . "</div>" : '')
            . "<p style='margin:14px 0 0;color:#64748b;font-size:13px;'>Please reply to confirm your acceptance or if you have any questions.<br><br>Best regards,<br><strong>Graphicafix HR Team</strong></p>";
            return sendNotificationEmail($app['email'], $subject, $heading, $body);
        }

        if ($newStage === 'hired') {
            $joining = trim((string)($extra['joining_date'] ?? ($app['joining_date'] ?? '')));
            $joinFmt = $joining !== '' ? date('M d, Y', strtotime($joining)) : 'soon';
            $subject = "Welcome to Graphicafix! ({$app['position']})";
            $heading = "Welcome to the Team!";
            $body = "
            <p style='margin:0 0 14px 0;'>Dear <strong>{$candName}</strong>,</p>
            <p style='margin:0 0 16px 0;'>Welcome aboard! Your hiring for <strong>{$position}</strong> at <strong>Graphicafix</strong> is officially confirmed, with your onboarding scheduled for <strong>{$joinFmt}</strong>.</p>
            <p style='margin:0 0 16px 0;'>Our HR team will share your onboarding checklist and first-day details shortly.</p>
            <p style='margin:0;color:#64748b;font-size:13px;'>We are excited to have you with us!<br><strong>Graphicafix HR Team</strong></p>";
            return sendNotificationEmail($app['email'], $subject, $heading, $body);
        }

        if ($newStage === 'rejected') {
            $subject = "Update on Your Application: {$app['position']} at Graphicafix";
            $heading = "Application Status Update";
            $body = "
            <p style='margin:0 0 14px 0;'>Dear <strong>{$candName}</strong>,</p>
            <p style='margin:0 0 16px 0;'>Thank you for taking the time to apply for the <strong>{$position}</strong> role at Graphicafix and for sharing your background with us.</p>
            <p style='margin:0 0 16px 0;'>After careful consideration, we have decided to move forward with other candidates whose experience more closely matches our current needs. We will keep your profile on file for future opportunities that may be a strong fit.</p>
            <p style='margin:0;color:#64748b;font-size:13px;'>We wish you the very best in your career search.<br><br>Kind regards,<br><strong>Graphicafix HR Team</strong></p>";
            return sendNotificationEmail($app['email'], $subject, $heading, $body);
        }

        return false;
    }
}
