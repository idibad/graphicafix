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
