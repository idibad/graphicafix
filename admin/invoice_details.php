<?php
include 'dashboard_header.php';
require_once __DIR__ . '/../core/invoice_history_helper.php';

// Check permissions
if (!gfx_can_manage_invoices($role)) {
    header('location:index.php?error=unauthorized'); exit;
}

$id = intval($_GET['id'] ?? ($_POST['id'] ?? 0));
if (!$id) { echo "<script>alert('Invalid invoice.');window.location='manage_invoices.php';</script>"; exit; }

// ── Handle Approve / Reject Client Payment Submission (Auto-Calculates Balance) ─
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['submission_action'], $_POST['submission_id'])) {
    gfx_require_csrf(false, "invoice_details.php?id={$id}");
    if (!gfx_can_manage_invoices($role)) {
        header('location:index.php?error=unauthorized'); exit;
    }
    $sub_id  = intval($_POST['submission_id']);
    $sub_act = trim($_POST['submission_action']);
    if ($sub_id > 0) {
        if ($sub_act === 'approve_submission') {
            $res = gfx_approve_payment_submission($conn, $sub_id, (int)$user_id, $name, $role);
            $_SESSION['toast_msg']  = $res['message'] ?? 'Payment approved.';
            $_SESSION['toast_type'] = !empty($res['ok']) ? 'success' : 'error';
            if (!empty($res['ok'])) {
                logActivity($conn, 'invoice_approve_submission', $res['message'], 'invoice', $id);
            }
        } elseif ($sub_act === 'reject_submission') {
            $reason = trim($_POST['rejection_reason'] ?? '');
            $res = gfx_reject_payment_submission($conn, $sub_id, (int)$user_id, $name, $role, $reason);
            $_SESSION['toast_msg']  = $res['message'] ?? 'Payment rejected.';
            $_SESSION['toast_type'] = !empty($res['ok']) ? 'success' : 'error';
            if (!empty($res['ok'])) {
                logActivity($conn, 'invoice_reject_submission', "Rejected payment submission #{$sub_id} on invoice #{$id}", 'invoice', $id);
            }
        }
    }
    header("Location: invoice_details.php?id={$id}");
    exit;
}

// ── Handle Record Partial / Full Payment Receiving ───────────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['record_payment'])) {
    gfx_require_csrf(false, "invoice_details.php?id={$id}");
    if (!gfx_can_manage_invoices($role)) {
        header('location:index.php?error=unauthorized'); exit;
    }

    $inv_chk = $conn->prepare("SELECT id, invoice_number, status, total_amount, amount_paid, amount_due, currency FROM invoices WHERE id = ? LIMIT 1");
    $inv_chk->bind_param("i", $id);
    $inv_chk->execute();
    $cur_inv = $inv_chk->get_result()->fetch_assoc();
    $inv_chk->close();

    if ($cur_inv) {
        $recv_amount = round(floatval($_POST['received_amount'] ?? 0), 2);
        $pay_method  = trim($_POST['payment_method'] ?? 'Bank Transfer');
        $pay_ref     = trim($_POST['reference_note'] ?? '');
        $receipt_path = null;

        if ($recv_amount <= 0) {
            $_SESSION['toast_msg'] = 'Please enter a valid payment amount greater than 0.';
            $_SESSION['toast_type'] = 'error';
            header("Location: invoice_details.php?id={$id}");
            exit;
        }

        if (!empty($_FILES['payment_receipt']['name']) && ($_FILES['payment_receipt']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $up = gfx_handle_safe_upload(
                $_FILES['payment_receipt'],
                ['jpg', 'jpeg', 'png', 'webp', 'pdf'],
                10 * 1024 * 1024,
                __DIR__ . '/uploads/payments/',
                'recv_' . $id
            );
            if ($up['ok']) {
                $receipt_path = 'uploads/payments/' . $up['filename'];
            }
        }

        $old_status = (string)$cur_inv['status'];
        $total_amt  = round((float)$cur_inv['total_amount'], 2);
        $old_paid   = round((float)$cur_inv['amount_paid'], 2);
        $curr_code  = strtoupper(trim((string)($cur_inv['currency'] ?? 'PKR'))) ?: 'PKR';

        $new_paid   = min($total_amt, round($old_paid + $recv_amount, 2));
        $actual_delta = round($new_paid - $old_paid, 2);
        if ($actual_delta <= 0) {
            $actual_delta = $recv_amount;
            $new_paid = round($old_paid + $recv_amount, 2);
        }
        $new_due    = max(0.00, round($total_amt - $new_paid, 2));
        $new_status = ($new_due <= 0.00 && $total_amt > 0) ? 'paid' : ($old_status === 'draft' ? 'sent' : $old_status);

        if ($receipt_path) {
            $upd = $conn->prepare("UPDATE invoices SET amount_paid = ?, amount_due = ?, status = ?, paid_at = NOW(), payment_screenshot = ?, payment_uploaded_at = NOW(), updated_at = NOW() WHERE id = ?");
            $upd->bind_param("ddssi", $new_paid, $new_due, $new_status, $receipt_path, $id);
        } else {
            $upd = $conn->prepare("UPDATE invoices SET amount_paid = ?, amount_due = ?, status = ?, paid_at = NOW(), updated_at = NOW() WHERE id = ?");
            $upd->bind_param("ddsi", $new_paid, $new_due, $new_status, $id);
        }
        $upd->execute();
        $upd->close();

        $desc = "Received {$curr_code} " . number_format($actual_delta, 2) . " via {$pay_method}.";
        if ($pay_ref !== '') {
            $desc .= " Reference: {$pay_ref}.";
        }
        $desc .= " Total paid: {$curr_code} " . number_format($new_paid, 2) . " · Remaining due: {$curr_code} " . number_format($new_due, 2) . ".";

        gfx_log_invoice_history($conn, $id, [
            'event_type'         => 'payment_received',
            'title'              => ($new_due <= 0.00) ? 'Final Payment Received (Fully Paid)' : 'Partial Payment Received',
            'description'        => $desc,
            'amount_delta'       => $actual_delta,
            'amount_paid_after'  => $new_paid,
            'amount_due_after'   => $new_due,
            'total_amount_after' => $total_amt,
            'status_before'      => $old_status,
            'status_after'       => $new_status,
            'currency'           => $curr_code,
            'payment_method'     => $pay_method,
            'reference_note'     => $pay_ref,
            'attachment_path'    => $receipt_path,
            'is_client_visible'  => 1,
        ]);

        logActivity($conn, 'invoice_payment_received', "Recorded payment of {$curr_code} " . number_format($actual_delta, 2) . " on invoice #{$id} ({$cur_inv['invoice_number']})", 'invoice', $id);
        $_SESSION['toast_msg'] = "Payment of {$curr_code} " . number_format($actual_delta, 2) . " recorded successfully.";
        $_SESSION['toast_type'] = 'success';
    }
    header("Location: invoice_details.php?id={$id}");
    exit;
}

// ── Handle inline actions (POST + CSRF + Double-Validation ONLY) ─────────────
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['finance_action'])) {
    gfx_require_csrf(false, "invoice_details.php?id={$id}");
    if (!gfx_can_manage_invoices($role)) {
        header('location:index.php?error=unauthorized'); exit;
    }
    $act     = trim($_POST['finance_action'] ?? '');
    $confirm = ($_POST['confirm_action'] ?? '') === '1';

    if ($confirm) {
        $prev_stmt = $conn->prepare("SELECT invoice_number, status, total_amount, amount_paid, amount_due, currency, payment_screenshot FROM invoices WHERE id = ? LIMIT 1");
        $prev_stmt->bind_param("i", $id);
        $prev_stmt->execute();
        $prev = $prev_stmt->get_result()->fetch_assoc();
        $prev_stmt->close();

        $stmt_act = null;
        switch ($act) {
            case 'mark_paid':
                $stmt_act = $conn->prepare("UPDATE invoices SET status='paid', amount_paid=total_amount, amount_due=0, paid_at=NOW(), updated_at=NOW() WHERE id=?");
                break;
            case 'mark_sent':
                $stmt_act = $conn->prepare("UPDATE invoices SET status='sent', updated_at=NOW() WHERE id=?");
                break;
            case 'mark_draft':
                $stmt_act = $conn->prepare("UPDATE invoices SET status='draft', updated_at=NOW() WHERE id=?");
                break;
            case 'cancel':
                $stmt_act = $conn->prepare("UPDATE invoices SET status='cancelled', updated_at=NOW() WHERE id=?");
                break;
            case 'delete':
                $stmt_act = $conn->prepare("DELETE FROM invoices WHERE id=?");
                break;
        }
        if ($stmt_act) {
            $stmt_act->bind_param("i", $id);
            $stmt_act->execute();
            $stmt_act->close();
            logActivity($conn, 'invoice_' . $act, "Performed action '{$act}' on invoice #{$id}", 'invoice', $id);
            if ($act === 'delete') {
                $del_h = $conn->prepare("DELETE FROM invoice_history WHERE invoice_id = ?");
                if ($del_h) {
                    $del_h->bind_param("i", $id);
                    $del_h->execute();
                    $del_h->close();
                }
                echo "<script>alert('Invoice deleted.');window.location='manage_invoices.php';</script>";
                exit;
            }
            if ($prev) {
                $curr_code  = strtoupper(trim((string)($prev['currency'] ?? 'PKR'))) ?: 'PKR';
                $old_status = (string)$prev['status'];
                $total_amt  = round((float)$prev['total_amount'], 2);
                $old_paid   = round((float)$prev['amount_paid'], 2);
                $old_due    = round((float)$prev['amount_due'], 2);

                if ($act === 'mark_paid') {
                    $delta = $old_due > 0 ? $old_due : max(0, round($total_amt - $old_paid, 2));
                    gfx_log_invoice_history($conn, $id, [
                        'event_type'         => 'payment_received',
                        'title'              => 'Marked as Paid',
                        'description'        => "Full remaining balance of {$curr_code} " . number_format($delta, 2) . " received. Invoice marked as Paid.",
                        'amount_delta'       => $delta,
                        'amount_paid_after'  => $total_amt,
                        'amount_due_after'   => 0.00,
                        'total_amount_after' => $total_amt,
                        'status_before'      => $old_status,
                        'status_after'       => 'paid',
                        'currency'           => $curr_code,
                        'is_client_visible'  => 1,
                    ]);
                } elseif ($act === 'mark_sent') {
                    gfx_log_invoice_history($conn, $id, [
                        'event_type'         => 'status_changed',
                        'title'              => 'Invoice Sent to Client',
                        'description'        => "Invoice status updated from " . ucfirst($old_status) . " to Sent.",
                        'amount_paid_after'  => $old_paid,
                        'amount_due_after'   => $old_due,
                        'total_amount_after' => $total_amt,
                        'status_before'      => $old_status,
                        'status_after'       => 'sent',
                        'currency'           => $curr_code,
                        'is_client_visible'  => 1,
                    ]);
                } elseif ($act === 'mark_draft') {
                    gfx_log_invoice_history($conn, $id, [
                        'event_type'         => 'status_changed',
                        'title'              => 'Moved to Draft',
                        'description'        => "Invoice status reverted from " . ucfirst($old_status) . " to Draft.",
                        'amount_paid_after'  => $old_paid,
                        'amount_due_after'   => $old_due,
                        'total_amount_after' => $total_amt,
                        'status_before'      => $old_status,
                        'status_after'       => 'draft',
                        'currency'           => $curr_code,
                        'is_client_visible'  => 0,
                    ]);
                } elseif ($act === 'cancel') {
                    gfx_log_invoice_history($conn, $id, [
                        'event_type'         => 'status_changed',
                        'title'              => 'Invoice Cancelled',
                        'description'        => "Invoice status updated from " . ucfirst($old_status) . " to Cancelled.",
                        'amount_paid_after'  => $old_paid,
                        'amount_due_after'   => $old_due,
                        'total_amount_after' => $total_amt,
                        'status_before'      => $old_status,
                        'status_after'       => 'cancelled',
                        'currency'           => $curr_code,
                        'is_client_visible'  => 1,
                    ]);
                }
            }
        }
    }

    header("Location: invoice_details.php?id={$id}");
    exit;
}

// ── Fetch invoice + client + project ─────────────────────────────────────────
$stmt = $conn->prepare("
    SELECT i.*,
           c.client_name, c.company, c.email AS client_email, c.phone AS client_phone, c.address AS client_address,
           p.project_name
    FROM invoices i
    LEFT JOIN clients  c ON i.client_id  = c.id
    LEFT JOIN projects p ON i.project_id = p.id
    WHERE i.id = ?
");
$stmt->bind_param("i", $id);
$stmt->execute();
$inv = $stmt->get_result()->fetch_assoc();

if (!$inv) { echo "<script>alert('Invoice not found.');window.location='manage_invoices.php';</script>"; exit; }

// ── Fetch line items ──────────────────────────────────────────────────────────
$stmt = $conn->prepare("SELECT * FROM invoice_items WHERE invoice_id = ? ORDER BY sort_order ASC");
$stmt->bind_param("i", $id);
$stmt->execute();
$items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// ── Check if converted from a quotation ──────────────────────────────────────
$quotRow = $conn->query("SELECT id, quotation_number FROM quotations WHERE converted_invoice_id = {$id} LIMIT 1")->fetch_assoc();

// ── Fetch Invoice & Payment History & Pending Submissions ─────────────────────
$invoice_history = gfx_get_invoice_history($conn, $id, false);
$pending_submissions = gfx_get_pending_invoice_submissions($conn, [$id]);

// ── Helpers ───────────────────────────────────────────────────────────────────
$cur = htmlspecialchars($inv['currency']);

function invStatusClass($s) {
    return match($s) {
        'paid'      => 'status-completed',
        'sent'      => 'status-in-progress',
        'overdue'   => 'status-on-hold',
        'cancelled' => 'status-not-started',
        default     => 'status-default',
    };
}

function invStatusColor($s) {
    return match($s) {
        'paid'      => '#16a34a',
        'sent'      => '#3b82f6',
        'overdue'   => '#dc2626',
        'cancelled' => '#9ca3af',
        default     => '#6b7280',
    };
}

$daysOverdue = 0;
if ($inv['status'] === 'overdue') {
    $daysOverdue = ceil((time() - strtotime($inv['due_date'])) / 86400);
}
$pct_paid = $inv['total_amount'] > 0 ? min(100, round(($inv['amount_paid'] / $inv['total_amount']) * 100)) : 0;
?>

<div class="height-100">

<!-- ── Page header ─────────────────────────────────────────────────────────── -->
<div class="page-header">
    <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap;">
        <a href="manage_invoices.php" class="back-btn">← Invoices</a>
        <div>
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                <h1 style="margin:0;"><?= htmlspecialchars($inv['invoice_number']) ?></h1>
                <span class="badge <?= invStatusClass($inv['status']) ?>" style="font-size:12px;"><?= ucfirst($inv['status']) ?></span>
                <?php if ($inv['status'] === 'overdue'): ?>
                    <span style="font-size:12px;color:#dc2626;font-weight:600;"><?= $daysOverdue ?> days overdue</span>
                <?php endif; ?>
            </div>
            <p style="margin:4px 0 0;color:#888;font-size:13.5px;">
                <?= htmlspecialchars($inv['client_name'] ?? '—') ?>
                <?= !empty($inv['company']) ? ' · ' . htmlspecialchars($inv['company']) : '' ?>
                <?= !empty($inv['project_name']) ? ' · ' . htmlspecialchars($inv['project_name']) : '' ?>
            </p>
        </div>
    </div>
    <div class="header-actions">
        <a href="generate_invoice_pdf.php?id=<?= $id ?>" target="_blank" class="btn btn-secondary"><i class="fas fa-inbox"></i> View PDF</a>
        <a href="generate_invoice_pdf.php?id=<?= $id ?>&dl=1" class="btn btn-secondary">⬇️ Download PDF</a>
        <a href="edit_invoice.php?id=<?= $id ?>" class="btn btn-secondary"><i class="fas fa-pencil-alt"></i>️ Edit</a>
        <?php if (!in_array($inv['status'], ['paid','cancelled'])): ?>
        <button type="button"
           class="btn btn-secondary" style="border-color:#16a34a;color:#16a34a;font-weight:700;"
           onclick="openRecordPaymentModal()"><i class="fas fa-hand-holding-usd"></i> Record Payment</button>
        <button type="button"
           class="btn btn-primary"
           onclick="submitInvoiceAction('mark_paid', 'Mark this invoice as PAID?')"><i class="fas fa-check-circle"></i> Mark as Paid</button>
        <?php endif; ?>
        <button type="button" class="btn btn-danger" onclick="deleteInvoice(<?= intval($id) ?>, <?= htmlspecialchars(json_encode($inv['invoice_number']), ENT_QUOTES, 'UTF-8') ?>)"><i class="fas fa-trash"></i>️ Delete</button>
    </div>
</div>

<!-- ── Overdue alert ────────────────────────────────────────────────────────── -->
<?php if ($inv['status'] === 'overdue'): ?>
<div class="alert-overdue">
    <i class="fas fa-exclamation-triangle"></i>️ <strong>This invoice is <?= $daysOverdue ?> days overdue.</strong>
    Payment of <?= $cur ?> <?= number_format($inv['amount_due'], 2) ?> was due on <?= date('M d, Y', strtotime($inv['due_date'])) ?>.
    <a href="javascript:void(0)" onclick="submitInvoiceAction('mark_paid', 'Mark this overdue invoice as PAID?')">Mark as paid →</a>
</div>
<?php endif; ?>

<?php if ($inv['status'] === 'paid'): ?>
<div class="alert-paid">
    <i class="fas fa-check-circle"></i> <strong>Payment received.</strong>
    <?= $cur ?> <?= number_format($inv['amount_paid'], 2) ?> paid on <?= !empty($inv['paid_at']) ? date('M d, Y \a\t h:i A', strtotime($inv['paid_at'])) : 'N/A' ?>.
</div>
<?php endif; ?>

<?php if (!empty($pending_submissions)): ?>
<div class="card" style="border:1px solid #fde68a; background:#fffbeb; margin-bottom:20px; padding:18px 20px; border-radius:12px;">
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px; flex-wrap:wrap; gap:8px;">
        <div style="font-size:15px; font-weight:700; color:#92400e; display:flex; align-items:center; gap:8px;">
            <i class="fas fa-clock"></i> Pending Client Payment Submissions (<?= count($pending_submissions) ?>)
        </div>
        <span style="font-size:12px; color:#b45309;">Approving automatically adds the amount to Paid &amp; recalculates Balance Due</span>
    </div>
    <div style="display:flex; flex-direction:column; gap:10px;">
        <?php foreach ($pending_submissions as $ps):
            $psCur = htmlspecialchars($ps['currency'] ?: $inv['currency'] ?: 'PKR');
            $psAmtFmt = $psCur . ' ' . number_format((float)$ps['amount'], 2);
        ?>
        <div style="background:#fff; border:1px solid #fcd34d; border-radius:10px; padding:14px 16px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
            <div>
                <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                    <strong style="font-size:16px; color:#0f172a;"><?= $psAmtFmt ?></strong>
                    <span style="font-size:11.5px; font-weight:700; background:#fef3c7; color:#b45309; padding:2px 8px; border-radius:10px;"><?= htmlspecialchars($ps['payment_method'] ?: 'Bank Transfer') ?></span>
                    <?php if (!empty($ps['reference_note'])): ?>
                        <span style="font-size:12.5px; color:#475569;">Ref: <strong><?= htmlspecialchars($ps['reference_note']) ?></strong></span>
                    <?php endif; ?>
                </div>
                <div style="font-size:12px; color:#64748b; margin-top:4px;">
                    Submitted by <strong><?= htmlspecialchars($ps['submitted_by_name'] ?: 'Client') ?></strong> on <?= date('M d, Y · h:i A', strtotime($ps['created_at'])) ?>
                </div>
            </div>
            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                <?php if (!empty($ps['receipt_path'])): ?>
                    <a href="<?= htmlspecialchars(gfx_safe_url($ps['receipt_path'])) ?>" target="_blank" class="btn btn-secondary btn-sm" style="font-size:12.5px; padding:6px 12px;">
                        <i class="fas fa-paperclip"></i> View Receipt
                    </a>
                <?php endif; ?>
                <form method="POST" action="invoice_details.php?id=<?= intval($id) ?>" style="display:inline; margin:0;" onsubmit="return confirm(<?= htmlspecialchars(json_encode("Approve {$psAmtFmt} payment? Backend will automatically add this to Amount Paid and update Balance Due."), ENT_QUOTES, 'UTF-8') ?>);">
                    <?= gfx_csrf_field() ?>
                    <input type="hidden" name="submission_action" value="approve_submission">
                    <input type="hidden" name="submission_id" value="<?= (int)$ps['id'] ?>">
                    <button type="submit" class="btn btn-primary btn-sm" style="background:#16a34a; border:none; font-size:12.5px; padding:6px 14px; font-weight:700; cursor:pointer;">
                        <i class="fas fa-check"></i> Approve &amp; Auto-Calculate
                    </button>
                </form>
                <form method="POST" action="invoice_details.php?id=<?= intval($id) ?>" style="display:inline; margin:0;" onsubmit="return confirm('Reject this client payment submission?');">
                    <?= gfx_csrf_field() ?>
                    <input type="hidden" name="submission_action" value="reject_submission">
                    <input type="hidden" name="submission_id" value="<?= (int)$ps['id'] ?>">
                    <button type="submit" class="btn btn-danger btn-sm" style="font-size:12.5px; padding:6px 12px; cursor:pointer;">
                        <i class="fas fa-times"></i> Reject
                    </button>
                </form>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<!-- ── Main grid ────────────────────────────────────────────────────────────── -->
<div class="inv-detail-grid">

    <!-- ── Left: Main content ───────────────────────────────────────────────── -->
    <div class="inv-detail-main">

        <!-- Client & Invoice meta -->
        <div class="card inv-meta-card">
            <div class="inv-meta-cols">
                <!-- Client info -->
                <div class="inv-meta-col">
                    <div class="inv-section-label">Bill To</div>
                    <div class="inv-client-name"><?= htmlspecialchars($inv['client_name'] ?? '—') ?></div>
                    <?php if (!empty($inv['company'])): ?>
                        <div class="inv-client-co"><?= htmlspecialchars($inv['company']) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($inv['client_email'])): ?>
                        <div class="inv-client-detail"><i class="fas fa-envelope"></i>️ <?= htmlspecialchars($inv['client_email']) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($inv['client_phone'])): ?>
                        <div class="inv-client-detail"><i class="fas fa-phone"></i> <?= htmlspecialchars($inv['client_phone']) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($inv['client_address'])): ?>
                        <div class="inv-client-detail"><i class="fas fa-map-marker-alt"></i> <?= nl2br(htmlspecialchars($inv['client_address'])) ?></div>
                    <?php endif; ?>
                </div>

                <!-- Invoice meta -->
                <div class="inv-meta-col inv-meta-col-right">
                    <div class="inv-section-label">Invoice Details</div>
                    <table class="inv-meta-table">
                        <tr>
                            <td class="imt-lbl">Invoice #</td>
                            <td class="imt-val mono"><?= htmlspecialchars($inv['invoice_number']) ?></td>
                        </tr>
                        <tr>
                            <td class="imt-lbl">Issue Date</td>
                            <td class="imt-val"><?= date('M d, Y', strtotime($inv['issue_date'])) ?></td>
                        </tr>
                        <tr>
                            <td class="imt-lbl">Due Date</td>
                            <td class="imt-val"><?= date('M d, Y', strtotime($inv['due_date'])) ?></td>
                        </tr>
                        <tr>
                            <td class="imt-lbl">Currency</td>
                            <td class="imt-val"><?= $cur ?></td>
                        </tr>
                        <?php if (!empty($inv['project_name'])): ?>
                        <tr>
                            <td class="imt-lbl">Project</td>
                            <td class="imt-val"><?= htmlspecialchars($inv['project_name']) ?></td>
                        </tr>
                        <?php endif; ?>
                        <?php if ($quotRow): ?>
                        <tr>
                            <td class="imt-lbl">From Quotation</td>
                            <td class="imt-val">
                                <a href="quotation_details.php?id=<?= $quotRow['id'] ?>" style="color:#024442;font-weight:600;">
                                    <?= htmlspecialchars($quotRow['quotation_number']) ?>
                                </a>
                            </td>
                        </tr>
                        <?php endif; ?>
                    </table>
                </div>
            </div>
        </div>

        <!-- Line Items Table -->
        <div class="card" style="padding:0;overflow:hidden;margin-bottom:20px;">
            <div class="card-header" style="padding:16px 20px;">
                <div class="card-title"><i class="fas fa-edit"></i> Line Items</div>
            </div>
            <div style="overflow-x:auto;">
                <table class="inv-items-view-table">
                    <thead>
                        <tr>
                            <th style="width:5%">#</th>
                            <th style="width:52%">Description</th>
                            <th class="r" style="width:10%">Qty</th>
                            <th class="r" style="width:16%">Unit Price</th>
                            <th class="r" style="width:17%">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($items)): ?>
                        <tr><td colspan="5" style="text-align:center;padding:20px;color:#aaa;">No line items added.</td></tr>
                        <?php else: ?>
                        <?php foreach ($items as $i => $item): ?>
                        <tr>
                            <td class="item-num"><?= $i + 1 ?></td>
                            <td class="item-desc"><?= htmlspecialchars($item['description']) ?></td>
                            <td class="r item-qty"><?= rtrim(rtrim(number_format($item['quantity'], 2), '0'), '.') ?></td>
                            <td class="r item-price"><?= $cur ?> <?= number_format($item['unit_price'], 2) ?></td>
                            <td class="r item-total"><?= $cur ?> <?= number_format($item['total'], 2) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                    <tfoot>
                        <tr class="foot-row">
                            <td colspan="3"></td>
                            <td class="foot-lbl">Subtotal</td>
                            <td class="foot-val"><?= $cur ?> <?= number_format($inv['subtotal'], 2) ?></td>
                        </tr>
                        <?php if ($inv['tax_percent'] > 0): ?>
                        <tr class="foot-row">
                            <td colspan="3"></td>
                            <td class="foot-lbl">Tax (<?= $inv['tax_percent'] ?>%)</td>
                            <td class="foot-val"><?= $cur ?> <?= number_format($inv['tax_amount'], 2) ?></td>
                        </tr>
                        <?php endif; ?>
                        <?php if ($inv['discount_amount'] > 0): ?>
                        <tr class="foot-row">
                            <td colspan="3"></td>
                            <td class="foot-lbl">Discount</td>
                            <td class="foot-val">— <?= $cur ?> <?= number_format($inv['discount_amount'], 2) ?></td>
                        </tr>
                        <?php endif; ?>
                        <tr class="foot-total-row">
                            <td colspan="3"></td>
                            <td class="foot-total-lbl">TOTAL</td>
                            <td class="foot-total-val"><?= $cur ?> <?= number_format($inv['total_amount'], 2) ?></td>
                        </tr>
                        <?php if ($inv['amount_paid'] > 0): ?>
                        <tr class="foot-paid-row">
                            <td colspan="3"></td>
                            <td class="foot-lbl" style="color:#16a34a;">Amount Paid</td>
                            <td class="foot-val" style="color:#16a34a;">— <?= $cur ?> <?= number_format($inv['amount_paid'], 2) ?></td>
                        </tr>
                        <?php endif; ?>
                        <?php if ($inv['amount_due'] > 0): ?>
                        <tr class="foot-due-row">
                            <td colspan="3"></td>
                            <td class="foot-lbl" style="color:#dc2626;font-weight:700;">AMOUNT DUE</td>
                            <td class="foot-val" style="color:#dc2626;font-weight:800;"><?= $cur ?> <?= number_format($inv['amount_due'], 2) ?></td>
                        </tr>
                        <?php endif; ?>
                    </tfoot>
                </table>
            </div>
        </div>

        <!-- Notes & Terms -->
        <?php if (!empty($inv['notes']) || !empty($inv['terms'])): ?>
        <div class="card" style="margin-bottom:20px;">
            <?php if (!empty($inv['notes'])): ?>
            <div style="margin-bottom:<?= !empty($inv['terms']) ? '20px' : '0' ?>;">
                <div class="inv-section-label" style="margin-bottom:8px;">Notes</div>
                <p style="font-size:14px;color:#555;line-height:1.7;margin:0;white-space:pre-line;"><?= htmlspecialchars($inv['notes']) ?></p>
            </div>
            <?php endif; ?>
            <?php if (!empty($inv['terms'])): ?>
            <div style="background:#f9fafb;border-left:3px solid #024442;border-radius:0 8px 8px 0;padding:14px 18px;">
                <div class="inv-section-label" style="margin-bottom:8px;">Terms & Conditions</div>
                <p style="font-size:13px;color:#666;line-height:1.75;margin:0;white-space:pre-line;"><?= htmlspecialchars($inv['terms']) ?></p>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- Invoice & Payment History -->
        <div id="invoice-history" class="card" style="padding:0;overflow:hidden;margin-bottom:20px;">
            <div class="card-header" style="padding:16px 20px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;border-bottom:1px solid #f1f5f9;">
                <div class="card-title" style="margin:0;">
                    <i class="fas fa-history" style="color:#024442;"></i> Invoice &amp; Payment History
                    <span style="margin-left:8px;background:#f1f5f9;color:#475569;font-size:11.5px;padding:2px 8px;border-radius:10px;font-weight:700;"><?= count($invoice_history) ?></span>
                </div>
                <?php if (!in_array($inv['status'], ['paid','cancelled'])): ?>
                <button type="button" onclick="openRecordPaymentModal()" class="btn btn-sm btn-primary" style="font-size:12.5px;padding:6px 12px;">
                    <i class="fas fa-plus"></i> Record Receiving
                </button>
                <?php endif; ?>
            </div>
            <div style="padding:20px;">
                <?php if (!empty($invoice_history)): ?>
                    <div class="inv-history-list">
                        <?php foreach ($invoice_history as $h):
                            $meta = gfx_invoice_history_meta((string)$h['event_type']);
                            $hCur = htmlspecialchars($h['currency'] ?: $inv['currency'] ?: 'PKR');
                            $delta = (float)($h['amount_delta'] ?? 0);
                        ?>
                        <div class="inv-history-item">
                            <div class="inv-history-icon" style="background:<?= $meta['bg'] ?>;color:<?= $meta['color'] ?>;">
                                <i class="<?= $meta['icon'] ?>"></i>
                            </div>
                            <div class="inv-history-body">
                                <div class="inv-history-top">
                                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                                        <span class="inv-history-title"><?= htmlspecialchars($h['title']) ?></span>
                                        <span class="inv-history-badge" style="background:<?= $meta['bg'] ?>;color:<?= $meta['color'] ?>;"><?= $meta['label'] ?></span>
                                        <?php if ($delta > 0): ?>
                                            <span class="inv-history-amount" style="color:#16a34a;">+ <?= $hCur ?> <?= number_format($delta, 2) ?></span>
                                        <?php elseif ($delta < 0): ?>
                                            <span class="inv-history-amount" style="color:#d97706;"><?= $hCur ?> <?= number_format($delta, 2) ?></span>
                                        <?php endif; ?>
                                        <?php if (empty($h['is_client_visible'])): ?>
                                            <span style="font-size:10.5px;background:#f1f5f9;color:#64748b;padding:2px 6px;border-radius:6px;font-weight:600;"><i class="fas fa-eye-slash"></i> Internal</span>
                                        <?php endif; ?>
                                    </div>
                                    <span class="inv-history-time"><?= date('M d, Y · h:i A', strtotime($h['created_at'])) ?></span>
                                </div>
                                <?php if (!empty($h['description'])): ?>
                                    <div class="inv-history-desc"><?= nl2br(htmlspecialchars($h['description'])) ?></div>
                                <?php endif; ?>
                                <div class="inv-history-meta">
                                    <span><i class="fas fa-user"></i> <?= htmlspecialchars($h['actor_name'] ?: 'System') ?></span>
                                    <?php if (!empty($h['payment_method'])): ?>
                                        <span><i class="fas fa-credit-card"></i> <?= htmlspecialchars($h['payment_method']) ?></span>
                                    <?php endif; ?>
                                    <?php if ($h['amount_paid_after'] !== null && $h['amount_due_after'] !== null): ?>
                                        <span>Paid: <strong><?= $hCur ?> <?= number_format((float)$h['amount_paid_after'], 2) ?></strong> · Due: <strong><?= $hCur ?> <?= number_format((float)$h['amount_due_after'], 2) ?></strong></span>
                                    <?php endif; ?>
                                    <?php if (!empty($h['attachment_path'])): ?>
                                        <a href="<?= htmlspecialchars(gfx_safe_url($h['attachment_path'])) ?>" target="_blank" style="color:#024442;font-weight:700;text-decoration:underline;">
                                            <i class="fas fa-paperclip"></i> View Receipt
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div style="text-align:center;padding:24px 12px;color:#94a3b8;">
                        <i class="fas fa-history" style="font-size:28px;color:#cbd5e1;margin-bottom:8px;display:block;"></i>
                        <div style="font-size:13.5px;">No history entries logged yet. Future updates and payment receivings will appear here automatically.</div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

    </div><!-- /.inv-detail-main -->

    <!-- ── Right: Sidebar ──────────────────────────────────────────────────── -->
    <div class="inv-detail-sidebar">

        <!-- Payment summary -->
        <div class="card sidebar-widget" style="border-top:3px solid <?= invStatusColor($inv['status']) ?>;">
            <div class="card-title" style="margin-bottom:16px;"><i class="fas fa-dollar-sign"></i> Payment Summary</div>

            <!-- Progress bar -->
            <div class="payment-progress-wrap">
                <div class="payment-progress-bar">
                    <div class="payment-progress-fill" style="width:<?= $pct_paid ?>%;background:<?= $pct_paid >= 100 ? '#16a34a' : '#024442' ?>;"></div>
                </div>
                <div class="payment-progress-label"><?= $pct_paid ?>% paid</div>
            </div>

            <div class="summary-rows">
                <div class="summary-row">
                    <span class="summary-lbl">Invoice Total</span>
                    <span class="summary-val"><?= $cur ?> <?= number_format($inv['total_amount'], 2) ?></span>
                </div>
                <div class="summary-row">
                    <span class="summary-lbl">Amount Paid</span>
                    <span class="summary-val" style="color:#16a34a;"><?= $cur ?> <?= number_format($inv['amount_paid'], 2) ?></span>
                </div>
                <div class="summary-row summary-row-final">
                    <span class="summary-lbl" style="color:<?= $inv['amount_due'] > 0 ? '#dc2626' : '#16a34a' ?>;">
                        <?= $inv['amount_due'] > 0 ? 'Amount Due' : 'Fully Paid' ?>
                    </span>
                    <span class="summary-val" style="color:<?= $inv['amount_due'] > 0 ? '#dc2626' : '#16a34a' ?>;font-size:17px;">
                        <?= $cur ?> <?= number_format($inv['amount_due'], 2) ?>
                    </span>
                </div>
            </div>
        </div>

        <!-- Status & Timeline -->
        <div class="card sidebar-widget">
            <div class="card-title" style="margin-bottom:16px;"><i class="fas fa-calendar-alt"></i> Timeline</div>
            <div class="timeline">
                <div class="timeline-item">
                    <div class="timeline-dot" style="background:#024442;"></div>
                    <div class="timeline-content">
                        <div class="timeline-label">Created</div>
                        <div class="timeline-val"><?= date('M d, Y · h:i A', strtotime($inv['created_at'])) ?></div>
                    </div>
                </div>
                <div class="timeline-item">
                    <div class="timeline-dot" style="background:#3b82f6;"></div>
                    <div class="timeline-content">
                        <div class="timeline-label">Issue Date</div>
                        <div class="timeline-val"><?= date('M d, Y', strtotime($inv['issue_date'])) ?></div>
                    </div>
                </div>
                <div class="timeline-item">
                    <div class="timeline-dot" style="background:<?= strtotime($inv['due_date']) < time() && $inv['status'] !== 'paid' ? '#dc2626' : '#f97316' ?>;"></div>
                    <div class="timeline-content">
                        <div class="timeline-label">Due Date</div>
                        <div class="timeline-val" style="color:<?= strtotime($inv['due_date']) < time() && $inv['status'] !== 'paid' ? '#dc2626' : 'inherit' ?>;">
                            <?= date('M d, Y', strtotime($inv['due_date'])) ?>
                            <?php if ($inv['status'] === 'overdue'): ?>
                                <span style="font-size:11px;">(<?= $daysOverdue ?>d overdue)</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php if (!empty($inv['paid_at'])): ?>
                <div class="timeline-item">
                    <div class="timeline-dot" style="background:#16a34a;"></div>
                    <div class="timeline-content">
                        <div class="timeline-label">Paid On</div>
                        <div class="timeline-val" style="color:#16a34a;"><?= date('M d, Y · h:i A', strtotime($inv['paid_at'])) ?></div>
                    </div>
                </div>
                <?php endif; ?>
                <div class="timeline-item">
                    <div class="timeline-dot" style="background:#aaa;"></div>
                    <div class="timeline-content">
                        <div class="timeline-label">Last Updated</div>
                        <div class="timeline-val"><?= date('M d, Y · h:i A', strtotime($inv['updated_at'])) ?></div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Quick Actions -->
        <div class="card sidebar-widget">
            <div class="card-title" style="margin-bottom:14px;"><i class="fas fa-bolt"></i> Quick Actions</div>
            <div class="quick-actions-list">
                <a href="generate_invoice_pdf.php?id=<?= $id ?>" target="_blank" class="quick-action-btn">
                    <span><i class="fas fa-file-alt"></i></span> View PDF
                </a>
                <a href="generate_invoice_pdf.php?id=<?= $id ?>&dl=1" class="quick-action-btn">
                    <span>⬇️</span> Download PDF
                </a>
                <a href="edit_invoice.php?id=<?= $id ?>" class="quick-action-btn">
                    <span><i class="fas fa-pencil-alt"></i>️</span> Edit Invoice
                </a>
                <?php if ($inv['status'] === 'draft'): ?>
                <button type="button"
                   class="quick-action-btn" onclick="submitInvoiceAction('mark_sent', 'Mark this invoice as SENT?')">
                    <span><i class="fas fa-upload"></i></span> Mark as Sent
                </button>
                <?php endif; ?>
                <?php if (!in_array($inv['status'], ['paid','cancelled'])): ?>
                <button type="button"
                   class="quick-action-btn quick-action-green"
                   onclick="openRecordPaymentModal()">
                    <span><i class="fas fa-hand-holding-usd"></i></span> Record Payment / Receiving
                </button>
                <button type="button"
                   class="quick-action-btn quick-action-green"
                   onclick="submitInvoiceAction('mark_paid', 'Mark this invoice as PAID?')">
                    <span><i class="fas fa-check-circle"></i></span> Mark as Paid
                </button>
                <?php endif; ?>
                <?php if (!in_array($inv['status'], ['cancelled'])): ?>
                <button type="button"
                   class="quick-action-btn quick-action-warn"
                   onclick="submitInvoiceAction('cancel', 'Cancel this invoice?')">
                    <span><i class="fas fa-times-circle"></i></span> Cancel Invoice
                </button>
                <?php endif; ?>
                <button type="button" onclick="deleteInvoice(<?= intval($id) ?>, <?= htmlspecialchars(json_encode($inv['invoice_number']), ENT_QUOTES, 'UTF-8') ?>)"
                        class="quick-action-btn quick-action-red">
                    <span><i class="fas fa-trash"></i>️</span> Delete Invoice
                </button>
            </div>
        </div>

        <!-- Breakdown mini-card -->
        <div class="card sidebar-widget">
            <div class="card-title" style="margin-bottom:14px;"><i class="fas fa-calculator"></i> Breakdown</div>
            <div class="breakdown-rows">
                <div class="breakdown-row">
                    <span>Subtotal</span>
                    <span><?= $cur ?> <?= number_format($inv['subtotal'], 2) ?></span>
                </div>
                <?php if ($inv['tax_percent'] > 0): ?>
                <div class="breakdown-row">
                    <span>Tax (<?= $inv['tax_percent'] ?>%)</span>
                    <span>+ <?= $cur ?> <?= number_format($inv['tax_amount'], 2) ?></span>
                </div>
                <?php endif; ?>
                <?php if ($inv['discount_amount'] > 0): ?>
                <div class="breakdown-row" style="color:#16a34a;">
                    <span>Discount</span>
                    <span>— <?= $cur ?> <?= number_format($inv['discount_amount'], 2) ?></span>
                </div>
                <?php endif; ?>
                <div class="breakdown-row breakdown-total">
                    <span>Total</span>
                    <span><?= $cur ?> <?= number_format($inv['total_amount'], 2) ?></span>
                </div>
                <div class="breakdown-row" style="color:#16a34a;">
                    <span>Paid</span>
                    <span><?= $cur ?> <?= number_format($inv['amount_paid'], 2) ?></span>
                </div>
                <div class="breakdown-row" style="color:<?= $inv['amount_due'] > 0 ? '#dc2626' : '#16a34a' ?>;font-weight:700;">
                    <span>Due</span>
                    <span><?= $cur ?> <?= number_format($inv['amount_due'], 2) ?></span>
                </div>
            </div>
        </div>

    </div><!-- /.inv-detail-sidebar -->
</div><!-- /.inv-detail-grid -->
</div><!-- /.height-100 -->

<style>
/* ── Page header ───────────────────────────────────────────── */
.page-header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 14px;
    margin-bottom: 20px;
}

.page-header h1 { font-size: 22px; }
.back-btn { font-size: 13px; color: #888; text-decoration: none; padding: 6px 0; display: inline-flex; align-items: center; gap: 4px; transition: color .2s; }
.back-btn:hover { color: #024442; }

.header-actions { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }

/* ── Alerts ────────────────────────────────────────────────── */
.alert-overdue, .alert-paid {
    padding: 12px 18px;
    border-radius: 8px;
    font-size: 13.5px;
    margin-bottom: 18px;
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}
.alert-overdue {
    background: #fff5f5;
    border: 1px solid #fecaca;
    color: #dc2626;
}
.alert-overdue a { color: #dc2626; font-weight: 700; margin-left: 6px; }
.alert-paid {
    background: #f0fff4;
    border: 1px solid #86efac;
    color: #16a34a;
}

/* ── Main grid ─────────────────────────────────────────────── */
.inv-detail-grid {
    display: grid;
    grid-template-columns: 1fr 310px;
    gap: 20px;
    align-items: start;
}

@media (max-width: 1024px) { .inv-detail-grid { grid-template-columns: 1fr; } }

/* ── Meta card ─────────────────────────────────────────────── */
.inv-meta-card { margin-bottom: 20px; }

.inv-meta-cols {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 24px;
}

@media (max-width: 600px) { .inv-meta-cols { grid-template-columns: 1fr; } }

.inv-meta-col-right { text-align: right; }

.inv-section-label {
    font-size: 10px;
    font-weight: 700;
    color: #024442;
    text-transform: uppercase;
    letter-spacing: .14em;
    border-bottom: 2px solid #e8c97a;
    display: inline-block;
    padding-bottom: 3px;
    margin-bottom: 10px;
}

.inv-client-name   { font-size: 17px; font-weight: 800; color: #111; margin-bottom: 2px; }
.inv-client-co     { font-size: 13px; color: #555; margin-bottom: 6px; }
.inv-client-detail { font-size: 13px; color: #777; margin-top: 4px; line-height: 1.5; }

.inv-meta-table { border-collapse: collapse; width: 100%; }
.inv-meta-table tr td { padding: 5px 0; font-size: 13.5px; }
.imt-lbl { color: #999; text-align: right; padding-right: 14px; white-space: nowrap; width: 40%; }
.imt-val { color: #111; font-weight: 600; text-align: right; }
.mono    { font-family: 'Courier New', monospace; }

/* ── Line items table ──────────────────────────────────────── */
.inv-items-view-table { width: 100%; border-collapse: collapse; font-size: 14px; }
.inv-items-view-table th {
    background: #f9fafb;
    padding: 11px 16px;
    text-align: left;
    font-size: 11px;
    font-weight: 700;
    color: #888;
    text-transform: uppercase;
    letter-spacing: .06em;
    border-bottom: 1px solid #ebebeb;
}
.inv-items-view-table th.r { text-align: right; }
.inv-items-view-table tbody tr:hover { background: #fafafa; }
.inv-items-view-table td { padding: 12px 16px; border-bottom: 1px solid #f5f5f5; color: #444; vertical-align: top; }
.inv-items-view-table tbody tr:last-child td { border-bottom: 1px solid #ebebeb; }
.inv-items-view-table td.r { text-align: right; }

.item-num   { color: #bbb; font-size: 12px; }
.item-desc  { font-weight: 500; color: #222; }
.item-qty   { color: #666; }
.item-price { color: #666; font-family: 'Courier New', monospace; }
.item-total { font-weight: 700; color: #024442; font-family: 'Courier New', monospace; }

/* Footer rows */
.foot-row td { padding: 8px 16px; border-bottom: 1px solid #f5f5f5; font-size: 13.5px; }
.foot-lbl { text-align: right; color: #888; }
.foot-val { text-align: right; font-weight: 600; color: #111; font-family: 'Courier New', monospace; }

.foot-total-row td { background: #024442; color: #fff; padding: 10px 16px; }
.foot-total-lbl { text-align: right; font-size: 13px; font-weight: 700; }
.foot-total-val { text-align: right; font-size: 15px; font-weight: 800; color: #e8c97a; font-family: 'Courier New', monospace; }

.foot-paid-row td, .foot-due-row td { padding: 8px 16px; }

/* ── Sidebar ───────────────────────────────────────────────── */
.sidebar-widget { margin-bottom: 20px; }
.sidebar-widget:last-child { margin-bottom: 0; }

/* Payment progress */
.payment-progress-wrap { margin-bottom: 16px; }
.payment-progress-bar { height: 8px; background: #f0f0f0; border-radius: 100px; overflow: hidden; margin-bottom: 5px; }
.payment-progress-fill { height: 100%; border-radius: 100px; transition: width .5s ease; }
.payment-progress-label { font-size: 12px; color: #888; text-align: right; }

.summary-rows { display: flex; flex-direction: column; gap: 0; }
.summary-row { display: flex; justify-content: space-between; align-items: center; padding: 8px 0; border-bottom: 1px solid #f5f5f5; font-size: 13.5px; }
.summary-row:last-child { border-bottom: none; }
.summary-row-final { padding-top: 10px; margin-top: 4px; border-top: 2px solid #f0f0f0; border-bottom: none; }
.summary-lbl { color: #666; }
.summary-val { font-weight: 700; color: #111; font-size: 14px; }

/* Timeline */
.timeline { display: flex; flex-direction: column; gap: 0; }
.timeline-item { display: flex; gap: 12px; padding-bottom: 14px; position: relative; }
.timeline-item:last-child { padding-bottom: 0; }
.timeline-item::before { content:''; position:absolute; left:6px; top:14px; width:1px; height:calc(100% - 4px); background:#f0f0f0; }
.timeline-item:last-child::before { display: none; }
.timeline-dot { width: 13px; height: 13px; border-radius: 50%; flex-shrink: 0; margin-top: 2px; }
.timeline-label { font-size: 11px; color: #aaa; font-weight: 600; text-transform: uppercase; letter-spacing: .06em; }
.timeline-val { font-size: 13px; color: #333; font-weight: 500; margin-top: 2px; }

/* Quick actions */
.quick-actions-list { display: flex; flex-direction: column; gap: 6px; }
.quick-action-btn {
    display: flex;
    align-items: center;
    gap: 9px;
    padding: 9px 13px;
    border-radius: 8px;
    border: 1px solid #e5e7eb;
    background: #fff;
    font-size: 13.5px;
    color: #333;
    text-decoration: none;
    cursor: pointer;
    width: 100%;
    text-align: left;
    transition: all .15s;
}
.quick-action-btn:hover       { background: #f0f5f4; border-color: #024442; color: #024442; }
.quick-action-green:hover     { background: #f0fff4; border-color: #16a34a; color: #16a34a; }
.quick-action-warn:hover      { background: #fffbeb; border-color: #d97706; color: #d97706; }
.quick-action-red:hover       { background: #fff5f5; border-color: #dc2626; color: #dc2626; }

/* Breakdown */
.breakdown-rows { display: flex; flex-direction: column; }
.breakdown-row { display: flex; justify-content: space-between; font-size: 13px; padding: 6px 0; border-bottom: 1px solid #f5f5f5; color: #555; }
.breakdown-row:last-child { border-bottom: none; }
.breakdown-total { font-weight: 800; color: #024442; font-size: 14px; padding-top: 8px; border-top: 2px solid #f0f0f0; border-bottom: 1px solid #f5f5f5; }

/* Invoice History */
.inv-history-list { display: flex; flex-direction: column; gap: 14px; }
.inv-history-item { display: flex; gap: 14px; padding-bottom: 14px; border-bottom: 1px solid #f1f5f9; }
.inv-history-item:last-child { padding-bottom: 0; border-bottom: none; }
.inv-history-icon { width: 36px; height: 36px; border-radius: 10px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; font-size: 15px; }
.inv-history-body { flex: 1; min-width: 0; }
.inv-history-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; flex-wrap: wrap; }
.inv-history-title { font-weight: 700; color: #0f172a; font-size: 14px; }
.inv-history-badge { font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 10px; }
.inv-history-amount { font-weight: 800; font-size: 13px; font-family: 'Courier New', monospace; }
.inv-history-time { font-size: 12px; color: #94a3b8; white-space: nowrap; }
.inv-history-desc { font-size: 13px; color: #475569; margin-top: 4px; line-height: 1.55; }
.inv-history-meta { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 6px; font-size: 12px; color: #64748b; }
</style>

<!-- Record Payment / Receiving Modal -->
<div id="recordPaymentModal" class="modal-overlay" onclick="if(event.target===this)closeRecordPaymentModal()" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.55);z-index:9999;align-items:center;justify-content:center;padding:20px;">
    <div class="modal-content" style="background:#fff;border-radius:14px;max-width:480px;width:100%;padding:0;overflow:hidden;box-shadow:0 20px 50px rgba(0,0,0,0.22);">
        <div style="display:flex;justify-content:space-between;align-items:center;padding:18px 24px;border-bottom:1px solid #e2e8f0;background:#fff;">
            <h3 style="margin:0;font-size:16.5px;font-weight:700;color:#0f172a;display:flex;align-items:center;gap:8px;"><i class="fas fa-hand-holding-usd" style="color:#16a34a;"></i> Record Payment Receiving</h3>
            <button type="button" onclick="closeRecordPaymentModal()" aria-label="Close" style="background:none;border:none;font-size:24px;cursor:pointer;color:#64748b;line-height:1;padding:2px 6px;">&times;</button>
        </div>
        <form method="POST" action="invoice_details.php?id=<?= intval($id) ?>" enctype="multipart/form-data" style="padding:20px 24px;">
            <?= gfx_csrf_field() ?>
            <input type="hidden" name="record_payment" value="1">
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:10px 14px;margin-bottom:14px;font-size:13px;display:flex;justify-content:space-between;">
                <span style="color:#64748b;">Remaining Balance Due:</span>
                <strong style="color:#dc2626;"><?= $cur ?> <?= number_format($inv['amount_due'], 2) ?></strong>
            </div>
            <div class="form-group" style="margin-bottom:12px;">
                <label style="display:block;font-size:13px;font-weight:600;color:#334155;margin-bottom:5px;">Amount Received (<?= $cur ?>) <span style="color:#dc2626;">*</span></label>
                <input type="number" name="received_amount" step="0.01" min="0.01" max="<?= htmlspecialchars((string)$inv['amount_due']) ?>" value="<?= htmlspecialchars(number_format((float)$inv['amount_due'], 2, '.', '')) ?>" required style="width:100%;padding:9px 12px;border:1px solid #cbd5e1;border-radius:8px;font-size:14px;">
            </div>
            <div class="form-group" style="margin-bottom:12px;">
                <label style="display:block;font-size:13px;font-weight:600;color:#334155;margin-bottom:5px;">Payment Method</label>
                <select name="payment_method" style="width:100%;padding:9px 12px;border:1px solid #cbd5e1;border-radius:8px;font-size:14px;">
                    <option value="Bank Transfer">Bank Transfer</option>
                    <option value="Cash">Cash</option>
                    <option value="Cheque">Cheque</option>
                    <option value="JazzCash / EasyPaisa">JazzCash / EasyPaisa</option>
                    <option value="Online / Card">Online / Card</option>
                    <option value="Other">Other</option>
                </select>
            </div>
            <div class="form-group" style="margin-bottom:12px;">
                <label style="display:block;font-size:13px;font-weight:600;color:#334155;margin-bottom:5px;">Reference / Note (Optional)</label>
                <input type="text" name="reference_note" placeholder="Transaction ID, installment #, remarks..." style="width:100%;padding:9px 12px;border:1px solid #cbd5e1;border-radius:8px;font-size:14px;">
            </div>
            <div class="form-group" style="margin-bottom:18px;">
                <label style="display:block;font-size:13px;font-weight:600;color:#334155;margin-bottom:5px;">Receipt / Proof Attachment (Optional)</label>
                <input type="file" name="payment_receipt" accept=".jpg,.jpeg,.png,.webp,.pdf" style="width:100%;font-size:13px;">
            </div>
            <div style="display:flex;justify-content:flex-end;gap:10px;">
                <button type="button" class="btn btn-secondary" onclick="closeRecordPaymentModal()">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-check"></i> Save Receiving</button>
            </div>
        </form>
    </div>
</div>

<form id="invoiceActionForm" method="POST" action="invoice_details.php?id=<?= intval($id) ?>" style="display:none;">
    <?= gfx_csrf_field() ?>
    <input type="hidden" name="id" value="<?= intval($id) ?>">
    <input type="hidden" name="finance_action" id="invActField" value="">
    <input type="hidden" name="confirm_action" value="1">
</form>

<script>
function submitInvoiceAction(action, confirmMsg) {
    if (!confirm(confirmMsg || 'Confirm this financial action?')) return;
    document.getElementById('invActField').value = action;
    document.getElementById('invoiceActionForm').submit();
}
function deleteInvoice(id, num) {
    submitInvoiceAction('delete', 'Permanently delete invoice ' + num + '?\n\nThis cannot be undone.');
}
function openRecordPaymentModal() {
    document.getElementById('recordPaymentModal').style.display = 'flex';
}
function closeRecordPaymentModal() {
    document.getElementById('recordPaymentModal').style.display = 'none';
}
</script>

<?php include('dashboard_footer.php'); ?>