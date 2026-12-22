<?php
/**
 * admin/hiring_api.php
 * Authenticated JSON API for the Graphicafix Hiring Pipeline, Interview Scheduling,
 * Candidate Evaluation, Offer/Hire Workflow, and Activity Timeline.
 */
ob_start();
require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/hiring_helper.php';
while (ob_get_level() > 0) {
    ob_end_clean();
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
if (!gfx_has_module_access($role, 'applications')) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Access denied to Job Applications & Hiring.']);
    exit;
}

ensure_hiring_schema($conn);

$action    = trim((string)($_REQUEST['action'] ?? ''));
$actorName = trim((string)($uRow['name'] ?? 'HR'));

$mutating = ['update_stage', 'save_evaluation', 'schedule_interview', 'update_interview', 'delete_interview'];
if (in_array($action, $mutating, true)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'message' => 'POST method required.']);
        exit;
    }
    gfx_require_csrf(true);
}

try {
    switch ($action) {

        // ── 1. Fetch full candidate dossier (profile + interviews + timeline) ──
        case 'get_candidate':
            $appId = (int)($_GET['id'] ?? 0);
            if ($appId <= 0) {
                echo json_encode(['ok' => false, 'message' => 'Invalid application ID.']);
                exit;
            }

            $st = $conn->prepare("SELECT * FROM `career_applications` WHERE `id` = ? LIMIT 1");
            $st->bind_param('i', $appId);
            $st->execute();
            $app = $st->get_result()->fetch_assoc();
            $st->close();
            if (!$app) {
                echo json_encode(['ok' => false, 'message' => 'Application not found.']);
                exit;
            }

            $app['status']     = gfx_hiring_normalize_stage($app['status'] ?? 'new');
            $app['stage_meta'] = gfx_hiring_stage_meta($app['status']);
            $app['cv_url']     = gfx_hiring_resolve_cv_url($app['cv'] ?? '');
            $app['applied_formatted'] = !empty($app['applied_at']) ? date('M j, Y · g:i A', strtotime($app['applied_at'])) : '—';

            $interviews = [];
            $stI = $conn->prepare("
                SELECT i.*, u.name AS int_user_name
                FROM `career_interviews` i
                LEFT JOIN `users` u ON u.user_id = i.interviewer_user_id
                WHERE i.application_id = ?
                ORDER BY i.interview_date DESC, i.interview_time DESC, i.id DESC
            ");
            if ($stI) {
                $stI->bind_param('i', $appId);
                $stI->execute();
                $resI = $stI->get_result();
                while ($ir = $resI->fetch_assoc()) {
                    $ir['date_formatted'] = date('D, M j, Y', strtotime($ir['interview_date']));
                    $ir['time_formatted'] = date('g:i A', strtotime($ir['interview_time']));
                    $ir['display_interviewer'] = trim((string)($ir['interviewer_name'] ?: ($ir['int_user_name'] ?? '')));
                    $interviews[] = $ir;
                }
                $stI->close();
            }

            $timeline = [];
            $stL = $conn->prepare("SELECT * FROM `career_activity_logs` WHERE `application_id` = ? ORDER BY `created_at` DESC, `id` DESC LIMIT 50");
            if ($stL) {
                $stL->bind_param('i', $appId);
                $stL->execute();
                $resL = $stL->get_result();
                while ($lr = $resL->fetch_assoc()) {
                    $lr['time_formatted'] = date('M j, Y · g:i A', strtotime($lr['created_at']));
                    $timeline[] = $lr;
                }
                $stL->close();
            }

            echo json_encode([
                'ok'          => true,
                'application' => $app,
                'interviews'  => $interviews,
                'timeline'    => $timeline,
            ]);
            break;

        // ── 2. Update hiring stage (with optional offer/rejection fields & candidate email) ──
        case 'update_stage':
            $appId           = (int)($_POST['app_id'] ?? 0);
            $newStage        = gfx_hiring_normalize_stage((string)($_POST['status'] ?? ''));
            $notifyCandidate = !empty($_POST['notify_candidate']);
            $offeredSalary   = trim((string)($_POST['offered_salary'] ?? ''));
            $joiningDate     = trim((string)($_POST['joining_date'] ?? ''));
            $offerNotes      = trim((string)($_POST['offer_notes'] ?? ''));
            $rejectionReason = trim((string)($_POST['rejection_reason'] ?? ''));

            $stages = gfx_hiring_stages();
            if ($appId <= 0 || !isset($stages[$newStage])) {
                echo json_encode(['ok' => false, 'message' => 'Invalid stage update request.']);
                exit;
            }

            $stCur = $conn->prepare("SELECT `status`, `name`, `position`, `offered_salary`, `joining_date`, `offer_notes`, `rejection_reason` FROM `career_applications` WHERE `id` = ? LIMIT 1");
            $stCur->bind_param('i', $appId);
            $stCur->execute();
            $cur = $stCur->get_result()->fetch_assoc();
            $stCur->close();
            if (!$cur) {
                echo json_encode(['ok' => false, 'message' => 'Application not found.']);
                exit;
            }

            $oldStage = gfx_hiring_normalize_stage($cur['status'] ?? 'new');

            $finalSalary = $offeredSalary !== '' ? $offeredSalary : ($cur['offered_salary'] ?? null);
            $finalJoin   = ($joiningDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $joiningDate))
                ? $joiningDate
                : (!empty($cur['joining_date']) ? $cur['joining_date'] : null);
            $finalOfferNotes = $offerNotes !== '' ? $offerNotes : ($cur['offer_notes'] ?? null);
            $finalRejReason  = $rejectionReason !== '' ? $rejectionReason : ($cur['rejection_reason'] ?? null);

            $stU = $conn->prepare("
                UPDATE `career_applications`
                SET `status` = ?, `offered_salary` = ?, `joining_date` = ?, `offer_notes` = ?, `rejection_reason` = ?, `reviewed_by` = ?, `updated_at` = NOW()
                WHERE `id` = ?
            ");
            $stU->bind_param('sssssii', $newStage, $finalSalary, $finalJoin, $finalOfferNotes, $finalRejReason, $userId, $appId);
            $stU->execute();
            $stU->close();

            $oldLabel = $stages[$oldStage]['label'] ?? ucfirst($oldStage);
            $newLabel = $stages[$newStage]['label'] ?? ucfirst($newStage);
            $detailParts = [];
            if ($newStage === 'offer_sent' || $newStage === 'hired') {
                if ($finalSalary) $detailParts[] = "Compensation: {$finalSalary}";
                if ($finalJoin)   $detailParts[] = "Joining Date: " . date('M d, Y', strtotime($finalJoin));
                if ($finalOfferNotes) $detailParts[] = $finalOfferNotes;
            } elseif ($newStage === 'rejected' && $finalRejReason) {
                $detailParts[] = "Reason: {$finalRejReason}";
            }

            $emailed = false;
            if ($notifyCandidate && in_array($newStage, ['shortlisted', 'offer_sent', 'hired', 'rejected'], true)) {
                $emailed = notifyCandidateStageUpdate($conn, $appId, $newStage, [
                    'offered_salary' => $finalSalary,
                    'joining_date'   => $finalJoin,
                    'offer_notes'    => $finalOfferNotes,
                ]);
                if ($emailed) {
                    $detailParts[] = 'Candidate notified via email.';
                }
            }

            gfx_hiring_log_activity(
                $conn,
                $appId,
                in_array($newStage, ['offer_sent', 'hired', 'rejected'], true) ? $newStage : 'status_changed',
                "Stage changed: {$oldLabel} → {$newLabel}",
                !empty($detailParts) ? implode(' · ', $detailParts) : null,
                $userId,
                $actorName
            );

            if (function_exists('logActivity')) {
                logActivity($conn, 'hiring_stage_update', "Moved applicant #{$appId} ({$cur['name']}) to {$newLabel}", 'applications', $appId);
            }

            echo json_encode([
                'ok'         => true,
                'status'     => $newStage,
                'stage_meta' => $stages[$newStage],
                'emailed'    => $emailed,
                'message'    => "Stage updated to {$newLabel}" . ($emailed ? ' & candidate emailed.' : '.'),
            ]);
            break;

        // ── 3. Save candidate star rating, expected salary & internal HR notes ──
        case 'save_evaluation':
            $appId   = (int)($_POST['app_id'] ?? 0);
            $rating  = isset($_POST['rating']) && $_POST['rating'] !== '' ? max(1, min(5, (int)$_POST['rating'])) : null;
            $expSal  = trim((string)($_POST['expected_salary'] ?? ''));
            $hrNotes = trim((string)($_POST['hr_notes'] ?? ''));

            if ($appId <= 0) {
                echo json_encode(['ok' => false, 'message' => 'Invalid application ID.']);
                exit;
            }

            $st = $conn->prepare("UPDATE `career_applications` SET `rating` = ?, `expected_salary` = ?, `hr_notes` = ?, `reviewed_by` = ?, `updated_at` = NOW() WHERE `id` = ?");
            $st->bind_param('issii', $rating, $expSal, $hrNotes, $userId, $appId);
            $st->execute();
            $st->close();

            $sumParts = [];
            if ($rating !== null) $sumParts[] = "Rating: {$rating}/5";
            if ($expSal !== '')   $sumParts[] = "Expected Salary: {$expSal}";
            if ($hrNotes !== '')  $sumParts[] = "Notes updated";
            gfx_hiring_log_activity(
                $conn,
                $appId,
                'note_added',
                'Updated HR evaluation' . (!empty($sumParts) ? ' (' . implode(', ', $sumParts) . ')' : ''),
                $hrNotes !== '' ? mb_substr($hrNotes, 0, 400) : null,
                $userId,
                $actorName
            );

            echo json_encode(['ok' => true, 'message' => 'Candidate evaluation saved.']);
            break;

        // ── 4. Schedule or Reschedule an Interview Round ──
        case 'schedule_interview':
            $interviewId     = (int)($_POST['interview_id'] ?? 0);
            $appId           = (int)($_POST['app_id'] ?? 0);
            $roundName       = trim((string)($_POST['round_name'] ?? 'Initial HR Screening')) ?: 'Initial HR Screening';
            $interviewDate   = trim((string)($_POST['interview_date'] ?? ''));
            $interviewTime   = trim((string)($_POST['interview_time'] ?? ''));
            $duration        = max(10, min(240, (int)($_POST['duration_minutes'] ?? 30)));
            $mode            = trim((string)($_POST['interview_mode'] ?? 'Online (Google Meet)')) ?: 'Online (Google Meet)';
            $locationOrLink  = trim((string)($_POST['location_or_link'] ?? ''));
            $interviewerUid  = !empty($_POST['interviewer_user_id']) ? (int)$_POST['interviewer_user_id'] : null;
            $interviewerName = trim((string)($_POST['interviewer_name'] ?? ''));
            $notesCand       = trim((string)($_POST['notes_for_candidate'] ?? ''));
            $notesInt        = trim((string)($_POST['internal_notes'] ?? ''));
            $sendInvite      = !empty($_POST['send_invite']);

            if ($appId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $interviewDate) || !preg_match('/^\d{2}:\d{2}/', $interviewTime)) {
                echo json_encode(['ok' => false, 'message' => 'Valid candidate, interview date, and time are required.']);
                exit;
            }

            if ($interviewerUid && $interviewerName === '') {
                $stIu = $conn->prepare("SELECT `name` FROM `users` WHERE `user_id` = ? LIMIT 1");
                if ($stIu) {
                    $stIu->bind_param('i', $interviewerUid);
                    $stIu->execute();
                    $iuRow = $stIu->get_result()->fetch_assoc();
                    $stIu->close();
                    if ($iuRow && !empty($iuRow['name'])) {
                        $interviewerName = $iuRow['name'];
                    }
                }
            }

            $isReschedule = ($interviewId > 0);
            if ($isReschedule) {
                $st = $conn->prepare("
                    UPDATE `career_interviews`
                    SET `round_name` = ?, `interview_date` = ?, `interview_time` = ?, `duration_minutes` = ?,
                        `interview_mode` = ?, `location_or_link` = ?, `interviewer_user_id` = ?, `interviewer_name` = ?,
                        `notes_for_candidate` = ?, `internal_notes` = ?, `outcome` = 'scheduled'
                    WHERE `id` = ? AND `application_id` = ?
                ");
                $st->bind_param(
                    'sssississsii',
                    $roundName, $interviewDate, $interviewTime, $duration,
                    $mode, $locationOrLink, $interviewerUid, $interviewerName,
                    $notesCand, $notesInt, $interviewId, $appId
                );
                $st->execute();
                $st->close();
            } else {
                $st = $conn->prepare("
                    INSERT INTO `career_interviews`
                    (`application_id`, `round_name`, `interview_date`, `interview_time`, `duration_minutes`, `interview_mode`, `location_or_link`, `interviewer_user_id`, `interviewer_name`, `notes_for_candidate`, `internal_notes`, `outcome`, `created_by`)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'scheduled', ?)
                ");
                $st->bind_param(
                    'isssississsi',
                    $appId, $roundName, $interviewDate, $interviewTime, $duration,
                    $mode, $locationOrLink, $interviewerUid, $interviewerName,
                    $notesCand, $notesInt, $userId
                );
                $st->execute();
                $interviewId = (int)$st->insert_id;
                $st->close();
            }

            // Auto-advance application status to 'interview_scheduled' if still in early stages
            @$conn->query("UPDATE `career_applications` SET `status` = 'interview_scheduled', `reviewed_by` = {$userId}, `updated_at` = NOW() WHERE `id` = {$appId} AND `status` IN ('new', 'reviewing', 'screening', 'shortlisted', 'interviewed')");

            $notifRes = notifyInterviewScheduled($conn, $interviewId, $isReschedule, $sendInvite);

            $whenStr = date('M j, Y', strtotime($interviewDate)) . ' at ' . date('g:i A', strtotime($interviewTime));
            gfx_hiring_log_activity(
                $conn,
                $appId,
                'interview_scheduled',
                ($isReschedule ? "Rescheduled interview: " : "Scheduled interview: ") . "{$roundName} ({$whenStr})",
                "Mode: {$mode}" . ($interviewerName ? " · Interviewer: {$interviewerName}" : '') . ($notifRes['candidate_emailed'] ? ' · Candidate invite sent' : ''),
                $userId,
                $actorName
            );

            if (function_exists('logActivity')) {
                logActivity($conn, 'schedule_interview', ($isReschedule ? 'Rescheduled' : 'Scheduled') . " {$roundName} for applicant #{$appId} on {$whenStr}", 'applications', $appId);
            }

            echo json_encode([
                'ok'           => true,
                'interview_id' => $interviewId,
                'notified'     => $notifRes,
                'message'      => ($isReschedule ? 'Interview rescheduled' : 'Interview scheduled')
                    . ($notifRes['candidate_emailed'] ? ' & invite emailed to candidate.' : '.'),
            ]);
            break;

        // ── 5. Update Interview Outcome, Feedback & Score ──
        case 'update_interview':
            $interviewId = (int)($_POST['interview_id'] ?? 0);
            $outcome     = strtolower(trim((string)($_POST['outcome'] ?? 'completed')));
            $feedback    = trim((string)($_POST['feedback'] ?? ''));
            $score       = isset($_POST['score']) && $_POST['score'] !== '' ? max(1, min(5, (int)$_POST['score'])) : null;

            $allowedOutcomes = ['scheduled', 'completed', 'rescheduled', 'no_show', 'cancelled'];
            if ($interviewId <= 0 || !in_array($outcome, $allowedOutcomes, true)) {
                echo json_encode(['ok' => false, 'message' => 'Invalid interview update request.']);
                exit;
            }

            $stFind = $conn->prepare("SELECT `application_id`, `round_name` FROM `career_interviews` WHERE `id` = ? LIMIT 1");
            $stFind->bind_param('i', $interviewId);
            $stFind->execute();
            $iRow = $stFind->get_result()->fetch_assoc();
            $stFind->close();
            if (!$iRow) {
                echo json_encode(['ok' => false, 'message' => 'Interview not found.']);
                exit;
            }
            $appId = (int)$iRow['application_id'];

            $st = $conn->prepare("UPDATE `career_interviews` SET `outcome` = ?, `feedback` = ?, `score` = ? WHERE `id` = ?");
            $st->bind_param('ssii', $outcome, $feedback, $score, $interviewId);
            $st->execute();
            $st->close();

            // If marked completed, advance application from interview_scheduled -> interviewed
            if ($outcome === 'completed') {
                @$conn->query("UPDATE `career_applications` SET `status` = 'interviewed', `reviewed_by` = {$userId}, `updated_at` = NOW() WHERE `id` = {$appId} AND `status` = 'interview_scheduled'");
            }

            gfx_hiring_log_activity(
                $conn,
                $appId,
                'interview_updated',
                "Interview '{$iRow['round_name']}' marked " . str_replace('_', ' ', ucfirst($outcome)) . ($score ? " (Score: {$score}/5)" : ''),
                $feedback !== '' ? mb_substr($feedback, 0, 400) : null,
                $userId,
                $actorName
            );

            echo json_encode(['ok' => true, 'message' => 'Interview feedback & outcome saved.']);
            break;

        // ── 6. Delete an Interview Round ──
        case 'delete_interview':
            $interviewId = (int)($_POST['interview_id'] ?? 0);
            if ($interviewId <= 0) {
                echo json_encode(['ok' => false, 'message' => 'Invalid interview ID.']);
                exit;
            }
            $stFind = $conn->prepare("SELECT `application_id`, `round_name` FROM `career_interviews` WHERE `id` = ? LIMIT 1");
            $stFind->bind_param('i', $interviewId);
            $stFind->execute();
            $iRow = $stFind->get_result()->fetch_assoc();
            $stFind->close();

            $stD = $conn->prepare("DELETE FROM `career_interviews` WHERE `id` = ?");
            $stD->bind_param('i', $interviewId);
            $stD->execute();
            $stD->close();

            if ($iRow) {
                gfx_hiring_log_activity($conn, (int)$iRow['application_id'], 'interview_updated', "Removed interview round: {$iRow['round_name']}", null, $userId, $actorName);
            }
            echo json_encode(['ok' => true, 'message' => 'Interview removed.']);
            break;

        default:
            echo json_encode(['ok' => false, 'message' => 'Unknown action.']);
            break;
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
}
