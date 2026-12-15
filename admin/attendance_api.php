<?php
/**
 * admin/attendance_api.php
 * AJAX API for Daily Attendance Check-In, Geolocation, Checkout, Heartbeat, and Deduction Tickets
 */

require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/attendance_schema.php';
require_once __DIR__ . '/../core/attendance_helper.php';

header('Content-Type: application/json');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$user_id = (int)($_SESSION['user_id'] ?? 0);
if (!$user_id) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized. Please log in.']);
    exit;
}

// Re-verify active status and authoritative role from DB
$u_stmt = $conn->prepare("SELECT role, status FROM users WHERE user_id = ? LIMIT 1");
$u_stmt->bind_param("i", $user_id);
$u_stmt->execute();
$u_row = $u_stmt->get_result()->fetch_assoc();
$u_stmt->close();

if (!$u_row || strtolower(trim($u_row['status'] ?? '')) === 'deactivated') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Account inactive or not found.']);
    exit;
}

$role = gfx_normalize_role($u_row['role'] ?? '');
if (!gfx_is_internal_staff($role)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Attendance endpoints are restricted to internal staff.']);
    exit;
}

$action = $_REQUEST['action'] ?? '';
$mutating_actions = ['check_in', 'check_out', 'heartbeat', 'raise_ticket', 'review_ticket'];
if (in_array($action, $mutating_actions, true)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'POST method required.']);
        exit;
    }
    gfx_require_csrf(true);
}

try {
    switch ($action) {
        case 'check_in':
            $lat = isset($_POST['lat']) && is_numeric($_POST['lat']) ? floatval($_POST['lat']) : null;
            $lng = isset($_POST['lng']) && is_numeric($_POST['lng']) ? floatval($_POST['lng']) : null;
            $accuracy = isset($_POST['accuracy']) && is_numeric($_POST['accuracy']) ? floatval($_POST['accuracy']) : null;
            $location_denied = !empty($_POST['denied']);
            $notes = trim($_POST['notes'] ?? '');

            $result = recordDailyCheckIn($conn, $user_id, $lat, $lng, $accuracy, $location_denied, $notes);
            echo json_encode($result);
            exit;

        case 'check_out':
            $result = recordDailyCheckOut($conn, $user_id);
            echo json_encode($result);
            exit;

        case 'heartbeat':
            $res = recordAttendanceHeartbeat($conn, $user_id);
            echo json_encode(['success' => (bool)$res]);
            exit;

        case 'get_today_status':
            ensure_attendance_schema($conn);
            $today_state = getTodayAttendanceState($conn, $user_id);
            $record = $today_state['record'];
            $override = $today_state['override'];
            $user_meta = getUserAttendanceMeta($conn, $user_id);
            $grace_count = countGracePeriodArrivalsInMonth($conn, $user_id, date('Y-m'));
            $medical_count = countMedicalLeavesInMonth($conn, $user_id, date('Y-m'));

            $loc_display = ucfirst($user_meta['work_mode'] ?? 'Remote');
            if (!empty($record)) {
                $wm = strtolower($user_meta['work_mode'] ?? 'remote');
                if (!empty($record['location_denied']) && $wm === 'onsite') {
                    $loc_display = 'Denied Loc';
                } elseif (!empty($record['location_type']) && $record['location_type'] !== 'unknown') {
                    $loc_display = ucfirst(str_replace('_', ' ', $record['location_type']));
                }
            } elseif (!empty($override['attendance_type'])) {
                $loc_display = ucfirst(str_replace('_', ' ', $override['attendance_type']));
            }

            echo json_encode([
                'success'         => true,
                'date'            => $today_state['date'],
                'is_checked_in'   => (bool)$today_state['is_checked_in'],
                'is_checked_out'  => (bool)$today_state['is_checked_out'],
                'is_on_leave'     => (bool)$today_state['is_on_leave'],
                'is_override'     => (bool)$today_state['is_override'],
                'is_covered'      => (bool)$today_state['is_covered'],
                'needs_checkin'   => (bool)$today_state['needs_checkin'],
                'check_in_label'  => !empty($record['check_in_time']) ? date('h:i A', strtotime($record['check_in_time'])) : null,
                'check_out_label' => !empty($record['check_out_time']) ? date('h:i A', strtotime($record['check_out_time'])) : null,
                'location_label'  => $loc_display,
                'record'          => $record,
                'override'        => $override,
                'user'            => $user_meta,
                'grace_count'     => $grace_count,
                'medical_count'   => $medical_count
            ]);
            exit;

        case 'raise_ticket':
            $deduction_id = intval($_POST['deduction_id'] ?? 0);
            $subject      = trim($_POST['subject'] ?? '');
            $reason       = trim($_POST['reason'] ?? '');

            if (!$deduction_id || empty($reason)) {
                echo json_encode(['success' => false, 'message' => 'Please provide a valid deduction ID and reason.']);
                exit;
            }

            // Verify deduction belongs to user
            $stmt = $conn->prepare("SELECT id, user_id, amount, deduction_type, salary_month, date_incurred FROM salary_deductions WHERE id = ? AND user_id = ? LIMIT 1");
            if (!$stmt) {
                echo json_encode(['success' => false, 'message' => 'Database error loading deduction details.']);
                exit;
            }
            $stmt->bind_param("ii", $deduction_id, $user_id);
            $stmt->execute();
            $ded = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$ded) {
                echo json_encode(['success' => false, 'message' => 'Deduction record not found or does not belong to you.']);
                exit;
            }

            // Check if ticket already open
            $stmt_check = $conn->prepare("SELECT id, ticket_number FROM deduction_tickets WHERE deduction_id = ? AND user_id = ? LIMIT 1");
            if ($stmt_check) {
                $stmt_check->bind_param("ii", $deduction_id, $user_id);
                $stmt_check->execute();
                $existing_tkt = $stmt_check->get_result()->fetch_assoc();
                $stmt_check->close();

                if ($existing_tkt) {
                    echo json_encode(['success' => false, 'message' => 'A dispute ticket (' . $existing_tkt['ticket_number'] . ') is already submitted for this deduction.']);
                    exit;
                }
            }

            // Handle file upload if provided (strictly validated)
            $attachment_path = null;
            if (!empty($_FILES['attachment']['name']) && ($_FILES['attachment']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $upload_dir = __DIR__ . '/uploads/tickets/';
                $up = gfx_handle_safe_upload(
                    $_FILES['attachment'],
                    ['jpg', 'jpeg', 'png', 'pdf', 'doc', 'docx'],
                    10 * 1024 * 1024,
                    $upload_dir,
                    'tkt_' . $user_id
                );
                if (!$up['ok']) {
                    echo json_encode(['success' => false, 'message' => $up['error']]);
                    exit;
                }
                $attachment_path = 'uploads/tickets/' . $up['filename'];
            }

            if (empty($subject)) {
                $subject = "Dispute: " . $ded['deduction_type'] . " on " . $ded['date_incurred'];
            }

            $ticket_number = 'TKT-' . date('Ym') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 5));

            $stmt_ins = $conn->prepare("INSERT INTO deduction_tickets 
                (ticket_number, deduction_id, user_id, subject, reason, attachment, status)
                VALUES (?, ?, ?, ?, ?, ?, 'open')");
            if ($stmt_ins) {
                $stmt_ins->bind_param("siisss", $ticket_number, $deduction_id, $user_id, $subject, $reason, $attachment_path);
                $stmt_ins->execute();
                $stmt_ins->close();

                // Mark deduction status as 'disputed'
                $stmt_ded_upd = $conn->prepare("UPDATE salary_deductions SET status = 'disputed' WHERE id = ?");
                if ($stmt_ded_upd) {
                    $stmt_ded_upd->bind_param("i", $deduction_id);
                    $stmt_ded_upd->execute();
                    $stmt_ded_upd->close();
                }

                // Resync monthly salary so the deduction remains held/counted until the dispute is resolved
                if (!empty($ded['salary_month'])) {
                    syncUserMonthlySalary($conn, $user_id, $ded['salary_month']);
                }

                echo json_encode([
                    'success'       => true,
                    'message'       => 'Dispute ticket submitted successfully! Reference: ' . $ticket_number,
                    'ticket_number' => $ticket_number
                ]);
                exit;
            }

            echo json_encode(['success' => false, 'message' => 'Failed to create dispute ticket.']);
            exit;

        case 'review_ticket':
            if (!gfx_can_manage_payroll($role)) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Unauthorized action.']);
                exit;
            }

            $ticket_id = intval($_POST['ticket_id'] ?? 0);
            $decision  = $_POST['decision'] ?? ''; // 'approved_waived' or 'rejected'
            $remarks   = trim($_POST['remarks'] ?? '');

            if (!$ticket_id || !in_array($decision, ['approved_waived', 'rejected'], true)) {
                echo json_encode(['success' => false, 'message' => 'Invalid ticket ID or decision.']);
                exit;
            }

            $stmt = $conn->prepare("SELECT t.*, d.user_id, d.salary_month, d.amount, d.task_id FROM deduction_tickets t 
                INNER JOIN salary_deductions d ON t.deduction_id = d.id 
                WHERE t.id = ? LIMIT 1");
            if (!$stmt) {
                echo json_encode(['success' => false, 'message' => 'Database error loading ticket details.']);
                exit;
            }
            $stmt->bind_param("i", $ticket_id);
            $stmt->execute();
            $ticket = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$ticket) {
                echo json_encode(['success' => false, 'message' => 'Ticket record not found.']);
                exit;
            }

            // Update ticket
            $stmt_upd = $conn->prepare("UPDATE deduction_tickets 
                SET status = ?, admin_remarks = ?, reviewed_by = ?, reviewed_at = NOW() 
                WHERE id = ?");
            if ($stmt_upd) {
                $stmt_upd->bind_param("ssii", $decision, $remarks, $user_id, $ticket_id);
                $stmt_upd->execute();
                $stmt_upd->close();
            }

            $ded_id = (int)$ticket['deduction_id'];
            if ($decision === 'approved_waived') {
                // Mark deduction as waived
                $st_w = $conn->prepare("UPDATE salary_deductions SET status = 'waived' WHERE id = ?");
                if ($st_w) {
                    $st_w->bind_param("i", $ded_id);
                    $st_w->execute();
                    $st_w->close();
                }
                if (!empty($ticket['task_id'])) {
                    $t_id = (int)$ticket['task_id'];
                    $st_t = $conn->prepare("UPDATE tasks SET delay_status = 'exempted', delay_deduction_amount = 0.00 WHERE id = ?");
                    if ($st_t) {
                        $st_t->bind_param("i", $t_id);
                        $st_t->execute();
                        $st_t->close();
                    }
                }
            } else {
                // Revert deduction to applied
                $st_a = $conn->prepare("UPDATE salary_deductions SET status = 'applied' WHERE id = ?");
                if ($st_a) {
                    $st_a->bind_param("i", $ded_id);
                    $st_a->execute();
                    $st_a->close();
                }
            }

            // Recalculate salary for this employee's month
            syncUserMonthlySalary($conn, $ticket['user_id'], $ticket['salary_month']);

            echo json_encode([
                'success'  => true,
                'message'  => ($decision === 'approved_waived') ? 'Deduction waived and employee payroll recalculated successfully!' : 'Ticket rejected successfully.',
                'decision' => $decision
            ]);
            exit;

        default:
            echo json_encode(['success' => false, 'message' => 'Unknown action.']);
            exit;
    }
} catch (Throwable $e) {
    error_log("attendance_api fatal error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'A server error occurred while processing your request.'
    ]);
    exit;
}
