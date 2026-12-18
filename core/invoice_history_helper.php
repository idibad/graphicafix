<?php
/**
 * core/invoice_history_helper.php
 * Automated Schema Migration & Helper for Invoice & Payment History
 * Tracks every creation, edit, status change, payment proof upload, and payment receiving.
 */

if (!function_exists('ensure_invoice_history_schema')) {
    function ensure_invoice_history_schema($conn): bool {
        if (!$conn || !($conn instanceof mysqli)) {
            return false;
        }
        static $initialized = false;
        if ($initialized) {
            return true;
        }

        $sql = "CREATE TABLE IF NOT EXISTS invoice_history (
            id INT AUTO_INCREMENT PRIMARY KEY,
            invoice_id INT NOT NULL,
            event_type VARCHAR(50) NOT NULL,
            title VARCHAR(255) NOT NULL,
            description TEXT NULL,
            amount_delta DECIMAL(12,2) DEFAULT 0.00,
            amount_paid_after DECIMAL(12,2) NULL,
            amount_due_after DECIMAL(12,2) NULL,
            total_amount_after DECIMAL(12,2) NULL,
            status_before VARCHAR(30) NULL,
            status_after VARCHAR(30) NULL,
            currency VARCHAR(10) DEFAULT 'PKR',
            payment_method VARCHAR(100) NULL,
            reference_note VARCHAR(255) NULL,
            attachment_path VARCHAR(255) NULL,
            actor_user_id INT NULL,
            actor_name VARCHAR(120) NULL,
            actor_role VARCHAR(30) NULL,
            is_client_visible TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_invoice_id (invoice_id),
            INDEX idx_event_type (event_type),
            INDEX idx_created_at (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

        try {
            $conn->query($sql);

            // Client Payment Submissions (Pending -> Approved/Rejected with automatic backend calculation)
            $sub_sql = "CREATE TABLE IF NOT EXISTS invoice_payment_submissions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                invoice_id INT NOT NULL,
                client_id INT NOT NULL,
                submitted_by INT NOT NULL,
                submitted_by_name VARCHAR(120) NULL,
                amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                currency VARCHAR(10) DEFAULT 'PKR',
                payment_method VARCHAR(100) DEFAULT 'Bank Transfer',
                reference_note VARCHAR(255) NULL,
                receipt_path VARCHAR(255) NULL,
                status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
                reviewed_by INT NULL,
                reviewed_at DATETIME NULL,
                rejection_reason VARCHAR(255) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_invoice_id (invoice_id),
                INDEX idx_client_id (client_id),
                INDEX idx_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
            $conn->query($sub_sql);

            $initialized = true;
            return true;
        } catch (Throwable $e) {
            error_log("ensure_invoice_history_schema error: " . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('gfx_log_invoice_history')) {
    /**
     * Record an event in invoice_history.
     *
     * @param mysqli $conn
     * @param int    $invoice_id
     * @param array  $entry
     * @return bool
     */
    function gfx_log_invoice_history($conn, int $invoice_id, array $entry): bool {
        if (!$conn || !($conn instanceof mysqli) || $invoice_id <= 0) {
            return false;
        }
        ensure_invoice_history_schema($conn);

        $event_type         = substr(trim((string)($entry['event_type'] ?? 'updated')), 0, 50);
        $title              = substr(trim((string)($entry['title'] ?? 'Invoice Updated')), 0, 255);
        $description        = isset($entry['description']) ? trim((string)$entry['description']) : null;
        $amount_delta       = isset($entry['amount_delta']) ? round((float)$entry['amount_delta'], 2) : 0.00;
        $amount_paid_after  = array_key_exists('amount_paid_after', $entry) && $entry['amount_paid_after'] !== null ? round((float)$entry['amount_paid_after'], 2) : null;
        $amount_due_after   = array_key_exists('amount_due_after', $entry) && $entry['amount_due_after'] !== null ? round((float)$entry['amount_due_after'], 2) : null;
        $total_amount_after = array_key_exists('total_amount_after', $entry) && $entry['total_amount_after'] !== null ? round((float)$entry['total_amount_after'], 2) : null;
        $status_before      = isset($entry['status_before']) && $entry['status_before'] !== '' ? substr((string)$entry['status_before'], 0, 30) : null;
        $status_after       = isset($entry['status_after']) && $entry['status_after'] !== '' ? substr((string)$entry['status_after'], 0, 30) : null;
        $currency           = substr(strtoupper(trim((string)($entry['currency'] ?? 'PKR'))), 0, 10) ?: 'PKR';
        $payment_method     = isset($entry['payment_method']) && trim((string)$entry['payment_method']) !== '' ? substr(trim((string)$entry['payment_method']), 0, 100) : null;
        $reference_note     = isset($entry['reference_note']) && trim((string)$entry['reference_note']) !== '' ? substr(trim((string)$entry['reference_note']), 0, 255) : null;
        $attachment_path    = isset($entry['attachment_path']) && trim((string)$entry['attachment_path']) !== '' ? substr(trim((string)$entry['attachment_path']), 0, 255) : null;
        $actor_user_id      = isset($entry['actor_user_id']) ? (int)$entry['actor_user_id'] : (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);
        $actor_name         = isset($entry['actor_name']) ? trim((string)$entry['actor_name']) : (isset($_SESSION['name']) ? trim((string)$_SESSION['name']) : (isset($_SESSION['username']) ? trim((string)$_SESSION['username']) : 'System'));
        $actor_role         = isset($entry['actor_role']) ? trim((string)$entry['actor_role']) : (isset($_SESSION['role']) ? strtolower(trim((string)$_SESSION['role'])) : 'system');
        $is_client_visible  = isset($entry['is_client_visible']) ? ((int)$entry['is_client_visible'] ? 1 : 0) : 1;

        try {
            $stmt = $conn->prepare("
                INSERT INTO invoice_history (
                    invoice_id, event_type, title, description,
                    amount_delta, amount_paid_after, amount_due_after, total_amount_after,
                    status_before, status_after, currency,
                    payment_method, reference_note, attachment_path,
                    actor_user_id, actor_name, actor_role, is_client_visible
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            if (!$stmt) {
                return false;
            }
            $stmt->bind_param(
                "isssddddssssssissi",
                $invoice_id,
                $event_type,
                $title,
                $description,
                $amount_delta,
                $amount_paid_after,
                $amount_due_after,
                $total_amount_after,
                $status_before,
                $status_after,
                $currency,
                $payment_method,
                $reference_note,
                $attachment_path,
                $actor_user_id,
                $actor_name,
                $actor_role,
                $is_client_visible
            );
            $ok = $stmt->execute();
            $stmt->close();
            return (bool)$ok;
        } catch (Throwable $e) {
            error_log("gfx_log_invoice_history error: " . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('gfx_get_invoice_history')) {
    /**
     * Fetch history records for an invoice (newest first).
     *
     * @param mysqli $conn
     * @param int    $invoice_id
     * @param bool   $client_only
     * @return array
     */
    function gfx_get_invoice_history($conn, int $invoice_id, bool $client_only = false): array {
        if (!$conn || !($conn instanceof mysqli) || $invoice_id <= 0) {
            return [];
        }
        ensure_invoice_history_schema($conn);

        $sql = "SELECT * FROM invoice_history WHERE invoice_id = ?";
        if ($client_only) {
            $sql .= " AND is_client_visible = 1";
        }
        $sql .= " ORDER BY created_at DESC, id DESC";

        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param("i", $invoice_id);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows ?: [];
    }
}

if (!function_exists('gfx_invoice_history_meta')) {
    /**
     * UI styling metadata (icon, color, badge bg) for each invoice history event type.
     */
    function gfx_invoice_history_meta(string $event_type): array {
        return match ($event_type) {
            'created'          => ['icon' => 'fas fa-plus-circle',         'color' => '#024442', 'bg' => '#ecfdf5', 'label' => 'Created'],
            'payment_received' => ['icon' => 'fas fa-hand-holding-usd',    'color' => '#16a34a', 'bg' => '#dcfce7', 'label' => 'Payment Received'],
            'payment_approved' => ['icon' => 'fas fa-check-double',        'color' => '#16a34a', 'bg' => '#dcfce7', 'label' => 'Payment Approved'],
            'payment_adjusted' => ['icon' => 'fas fa-hand-holding-usd',    'color' => '#16a34a', 'bg' => '#dcfce7', 'label' => 'Payment Received'],
            'payment_rejected' => ['icon' => 'fas fa-times-circle',        'color' => '#dc2626', 'bg' => '#fee2e2', 'label' => 'Proof Rejected'],
            'proof_uploaded'   => ['icon' => 'fas fa-receipt',             'color' => '#0284c7', 'bg' => '#e0f2fe', 'label' => 'Proof Uploaded'],
            'status_changed'   => ['icon' => 'fas fa-exchange-alt',        'color' => '#7c3aed', 'bg' => '#f3e8ff', 'label' => 'Status Changed'],
            'overdue'          => ['icon' => 'fas fa-exclamation-triangle','color' => '#dc2626', 'bg' => '#fee2e2', 'label' => 'Overdue'],
            default            => ['icon' => 'fas fa-edit',                'color' => '#475569', 'bg' => '#f1f5f9', 'label' => 'Updated'],
        };
    }
}

if (!function_exists('gfx_get_pending_invoice_submissions')) {
    /**
     * Fetch pending client payment submissions for a single invoice or list of invoice IDs.
     */
    function gfx_get_pending_invoice_submissions($conn, array $invoice_ids = []): array {
        if (!$conn || !($conn instanceof mysqli)) {
            return [];
        }
        ensure_invoice_history_schema($conn);

        if (!empty($invoice_ids)) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $invoice_ids), static fn($v) => $v > 0)));
            if (empty($ids)) return [];
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $types = str_repeat('i', count($ids));
            $stmt = $conn->prepare("SELECT * FROM invoice_payment_submissions WHERE status = 'pending' AND invoice_id IN ({$ph}) ORDER BY created_at DESC, id DESC");
            if (!$stmt) return [];
            $stmt->bind_param($types, ...$ids);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            return $rows ?: [];
        }

        $res = $conn->query("SELECT * FROM invoice_payment_submissions WHERE status = 'pending' ORDER BY created_at DESC, id DESC");
        return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    }
}

if (!function_exists('gfx_approve_payment_submission')) {
    /**
     * Approve a pending client payment submission and automatically recalculate
     * invoice amount_paid, amount_due, status, and log to invoice_history.
     */
    function gfx_approve_payment_submission($conn, int $submission_id, int $reviewer_id, string $reviewer_name = 'Super Admin', string $reviewer_role = 'super_admin'): array {
        if (!$conn || !($conn instanceof mysqli) || $submission_id <= 0) {
            return ['ok' => false, 'message' => 'Invalid payment submission.'];
        }
        ensure_invoice_history_schema($conn);

        $st = $conn->prepare("SELECT * FROM invoice_payment_submissions WHERE id = ? AND status = 'pending' LIMIT 1");
        if (!$st) return ['ok' => false, 'message' => 'Database error.'];
        $st->bind_param("i", $submission_id);
        $st->execute();
        $sub = $st->get_result()->fetch_assoc();
        $st->close();

        if (!$sub) {
            return ['ok' => false, 'message' => 'Pending payment submission not found or already processed.'];
        }

        $inv_id = (int)$sub['invoice_id'];
        $ist = $conn->prepare("SELECT id, invoice_number, status, total_amount, amount_paid, amount_due, currency FROM invoices WHERE id = ? LIMIT 1");
        $ist->bind_param("i", $inv_id);
        $ist->execute();
        $inv = $ist->get_result()->fetch_assoc();
        $ist->close();

        if (!$inv) {
            return ['ok' => false, 'message' => 'Associated invoice not found.'];
        }

        $curr       = strtoupper(trim((string)($inv['currency'] ?: ($sub['currency'] ?: 'PKR')))) ?: 'PKR';
        $old_status = (string)$inv['status'];
        $total_amt  = round((float)$inv['total_amount'], 2);
        $old_paid   = round((float)$inv['amount_paid'], 2);
        $sub_amt    = round((float)$sub['amount'], 2);

        // Automatic backend calculation
        $new_paid     = min($total_amt, round($old_paid + $sub_amt, 2));
        $actual_delta = round($new_paid - $old_paid, 2);
        if ($actual_delta <= 0 && $sub_amt > 0) {
            $actual_delta = $sub_amt;
            $new_paid     = round($old_paid + $sub_amt, 2);
        }
        $new_due    = max(0.00, round($total_amt - $new_paid, 2));
        $new_status = ($new_due <= 0.00 && $total_amt > 0) ? 'paid' : ($old_status === 'draft' ? 'sent' : $old_status);

        // Mark submission approved
        $ust = $conn->prepare("UPDATE invoice_payment_submissions SET status = 'approved', reviewed_by = ?, reviewed_at = NOW() WHERE id = ?");
        $ust->bind_param("ii", $reviewer_id, $submission_id);
        $ust->execute();
        $ust->close();

        // Update invoice totals & status automatically
        $inv_upd = $conn->prepare("UPDATE invoices SET amount_paid = ?, amount_due = ?, status = ?, paid_at = NOW(), updated_at = NOW() WHERE id = ?");
        $inv_upd->bind_param("ddsi", $new_paid, $new_due, $new_status, $inv_id);
        $inv_upd->execute();
        $inv_upd->close();

        $method = trim((string)($sub['payment_method'] ?: 'Bank Transfer'));
        $ref    = trim((string)($sub['reference_note'] ?? ''));
        $desc   = "Approved client payment of {$curr} " . number_format($actual_delta, 2) . " via {$method}.";
        if ($ref !== '') {
            $desc .= " Reference: {$ref}.";
        }
        $desc .= " Total received: {$curr} " . number_format($new_paid, 2) . " · Remaining due: {$curr} " . number_format($new_due, 2) . ".";

        gfx_log_invoice_history($conn, $inv_id, [
            'event_type'         => 'payment_approved',
            'title'              => ($new_due <= 0.00) ? 'Payment Approved — Fully Paid' : 'Partial Payment Approved',
            'description'        => $desc,
            'amount_delta'       => $actual_delta,
            'amount_paid_after'  => $new_paid,
            'amount_due_after'   => $new_due,
            'total_amount_after' => $total_amt,
            'status_before'      => $old_status,
            'status_after'       => $new_status,
            'currency'           => $curr,
            'payment_method'     => $method,
            'reference_note'     => $ref,
            'attachment_path'    => !empty($sub['receipt_path']) ? $sub['receipt_path'] : null,
            'actor_user_id'      => $reviewer_id,
            'actor_name'         => $reviewer_name,
            'actor_role'         => $reviewer_role,
            'is_client_visible'  => 1,
        ]);

        return [
            'ok'             => true,
            'invoice_id'     => $inv_id,
            'invoice_number' => $inv['invoice_number'],
            'amount'         => $actual_delta,
            'new_paid'       => $new_paid,
            'new_due'        => $new_due,
            'new_status'     => $new_status,
            'currency'       => $curr,
            'message'        => "Approved {$curr} " . number_format($actual_delta, 2) . " for {$inv['invoice_number']}. Remaining due: {$curr} " . number_format($new_due, 2) . ".",
        ];
    }
}

if (!function_exists('gfx_reject_payment_submission')) {
    /**
     * Reject a pending client payment submission and log to invoice_history.
     */
    function gfx_reject_payment_submission($conn, int $submission_id, int $reviewer_id, string $reviewer_name = 'Super Admin', string $reviewer_role = 'super_admin', string $reason = ''): array {
        if (!$conn || !($conn instanceof mysqli) || $submission_id <= 0) {
            return ['ok' => false, 'message' => 'Invalid payment submission.'];
        }
        ensure_invoice_history_schema($conn);

        $st = $conn->prepare("SELECT * FROM invoice_payment_submissions WHERE id = ? AND status = 'pending' LIMIT 1");
        if (!$st) return ['ok' => false, 'message' => 'Database error.'];
        $st->bind_param("i", $submission_id);
        $st->execute();
        $sub = $st->get_result()->fetch_assoc();
        $st->close();

        if (!$sub) {
            return ['ok' => false, 'message' => 'Pending payment submission not found or already processed.'];
        }

        $inv_id = (int)$sub['invoice_id'];
        $ist = $conn->prepare("SELECT id, invoice_number, status, total_amount, amount_paid, amount_due, currency FROM invoices WHERE id = ? LIMIT 1");
        $ist->bind_param("i", $inv_id);
        $ist->execute();
        $inv = $ist->get_result()->fetch_assoc();
        $ist->close();

        $reason = substr(trim($reason), 0, 255);
        $ust = $conn->prepare("UPDATE invoice_payment_submissions SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW(), rejection_reason = ? WHERE id = ?");
        $ust->bind_param("isi", $reviewer_id, $reason, $submission_id);
        $ust->execute();
        $ust->close();

        // Check if any other pending submission remains; if not, clear legacy screenshot indicator if unpaid
        $rem = $conn->prepare("SELECT receipt_path, created_at FROM invoice_payment_submissions WHERE invoice_id = ? AND status = 'pending' ORDER BY created_at DESC LIMIT 1");
        $rem->bind_param("i", $inv_id);
        $rem->execute();
        $next_pending = $rem->get_result()->fetch_assoc();
        $rem->close();

        if ($next_pending) {
            $u2 = $conn->prepare("UPDATE invoices SET payment_screenshot = ?, payment_uploaded_at = ?, updated_at = NOW() WHERE id = ?");
            $u2->bind_param("ssi", $next_pending['receipt_path'], $next_pending['created_at'], $inv_id);
            $u2->execute();
            $u2->close();
        } else {
            $u2 = $conn->prepare("UPDATE invoices SET payment_screenshot = NULL, payment_uploaded_at = NULL, updated_at = NOW() WHERE id = ?");
            $u2->bind_param("i", $inv_id);
            $u2->execute();
            $u2->close();
        }

        if ($inv) {
            $curr = strtoupper(trim((string)($inv['currency'] ?: ($sub['currency'] ?: 'PKR')))) ?: 'PKR';
            $desc = "Submitted payment of {$curr} " . number_format((float)$sub['amount'], 2) . " via " . ($sub['payment_method'] ?: 'Bank Transfer') . " was rejected.";
            if ($reason !== '') {
                $desc .= " Reason: {$reason}";
            } else {
                $desc .= " Please re-submit with a valid receipt.";
            }

            gfx_log_invoice_history($conn, $inv_id, [
                'event_type'         => 'payment_rejected',
                'title'              => 'Submitted Payment Rejected',
                'description'        => $desc,
                'amount_delta'       => 0.00,
                'amount_paid_after'  => (float)$inv['amount_paid'],
                'amount_due_after'   => (float)$inv['amount_due'],
                'total_amount_after' => (float)$inv['total_amount'],
                'status_before'      => (string)$inv['status'],
                'status_after'       => (string)$inv['status'],
                'currency'           => $curr,
                'payment_method'     => $sub['payment_method'] ?: null,
                'reference_note'     => $sub['reference_note'] ?: null,
                'actor_user_id'      => $reviewer_id,
                'actor_name'         => $reviewer_name,
                'actor_role'         => $reviewer_role,
                'is_client_visible'  => 1,
            ]);
        }

        return [
            'ok'             => true,
            'invoice_id'     => $inv_id,
            'invoice_number' => $inv['invoice_number'] ?? ('#' . $inv_id),
            'message'        => 'Submitted payment rejected.',
        ];
    }
}
