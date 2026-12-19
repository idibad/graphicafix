<?php
ob_start();

include 'dashboard_header.php';
require_once __DIR__ . '/../core/invoice_history_helper.php';

if (!gfx_can_manage_invoices($role)) {
    header("Location: index.php?error=unauthorized");
    exit;
}

// ── Currency FX Rate Actions (POST + CSRF + Super Admin) ─────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['fx_action'])) {
    gfx_require_csrf(false, 'manage_invoices.php');
    $fxAct = trim((string)$_POST['fx_action']);
    if ($fxAct === 'refresh_live') {
        $ref = gfx_get_pkr_rates($conn, true, true);
        $_SESSION['toast_msg']  = !empty($ref['live_synced'])
            ? 'Live FX exchange rates refreshed successfully.'
            : 'Could not reach live FX API; kept existing cached rates.';
        $_SESSION['toast_type'] = !empty($ref['live_synced']) ? 'success' : 'error';
    } elseif ($fxAct === 'save_manual' && isset($_POST['fx_rates']) && is_array($_POST['fx_rates'])) {
        $cnt = gfx_save_manual_pkr_rates($conn, $_POST['fx_rates']);
        $_SESSION['toast_msg']  = $cnt > 0 ? "Updated {$cnt} custom PKR exchange rate(s)." : 'No valid rates provided.';
        $_SESSION['toast_type'] = $cnt > 0 ? 'success' : 'error';
    }
    header("Location: manage_invoices.php");
    exit;
}

// ── Client Payment Submission Actions (Auto-Calculates Backend Balance) ──────
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['submission_action'], $_POST['submission_id'])) {
    gfx_require_csrf(false, 'manage_invoices.php');
    if (!gfx_can_manage_invoices($role)) {
        header("Location: index.php?error=unauthorized");
        exit;
    }
    $sub_id  = intval($_POST['submission_id']);
    $sub_act = trim($_POST['submission_action']);
    if ($sub_id > 0) {
        if ($sub_act === 'approve_submission') {
            $res = gfx_approve_payment_submission($conn, $sub_id, (int)$user_id, $name, $role);
            $_SESSION['toast_msg']  = $res['message'] ?? 'Payment approved.';
            $_SESSION['toast_type'] = !empty($res['ok']) ? 'success' : 'error';
            if (!empty($res['ok'])) {
                logActivity($conn, 'invoice_approve_submission', $res['message'], 'invoice', (int)($res['invoice_id'] ?? 0));
            }
        } elseif ($sub_act === 'reject_submission') {
            $reason = trim($_POST['rejection_reason'] ?? '');
            $res = gfx_reject_payment_submission($conn, $sub_id, (int)$user_id, $name, $role, $reason);
            $_SESSION['toast_msg']  = $res['message'] ?? 'Payment rejected.';
            $_SESSION['toast_type'] = !empty($res['ok']) ? 'success' : 'error';
            if (!empty($res['ok'])) {
                logActivity($conn, 'invoice_reject_submission', "Rejected payment submission #{$sub_id} for {$res['invoice_number']}", 'invoice', (int)($res['invoice_id'] ?? 0));
            }
        }
    }
    header("Location: manage_invoices.php?tab=invoices");
    exit;
}

// ── Quick actions (POST + CSRF + Double-Validation ONLY) ─────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['finance_action'], $_POST['id'])) {
    gfx_require_csrf(false, 'manage_invoices.php');
    if (!gfx_can_manage_invoices($role)) {
        header("Location: index.php?error=unauthorized");
        exit;
    }
    $id      = intval($_POST['id']);
    $type    = ($_POST['type'] ?? 'invoice') === 'quotation' ? 'quotation' : 'invoice';
    $act     = trim($_POST['finance_action'] ?? '');
    $confirm = ($_POST['confirm_action'] ?? '') === '1';
    $backTab = (($_POST['tab'] ?? 'invoices') === 'quotations') ? 'quotations' : 'invoices';

    if ($id > 0 && $confirm) {
        if ($type === 'invoice') {
            $chk = $conn->prepare("SELECT id, invoice_number, status, total_amount, amount_paid, amount_due, currency, payment_screenshot FROM invoices WHERE id = ? LIMIT 1");
            $chk->bind_param("i", $id);
            $chk->execute();
            $exists = $chk->get_result()->fetch_assoc();
            $chk->close();

            if ($exists) {
                $stmt_act = null;
                switch ($act) {
                    case 'mark_paid':
                    case 'approve_payment':
                        $stmt_act = $conn->prepare("UPDATE invoices SET status='paid', amount_paid=total_amount, amount_due=0, paid_at=NOW(), updated_at=NOW() WHERE id=?");
                        break;
                    case 'reject_payment':
                        $stmt_act = $conn->prepare("UPDATE invoices SET status='sent', payment_screenshot=NULL, payment_uploaded_at=NULL, updated_at=NOW() WHERE id=?");
                        break;
                    case 'mark_sent':
                        $stmt_act = $conn->prepare("UPDATE invoices SET status='sent', updated_at=NOW() WHERE id=?");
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
                    logActivity($conn, 'invoice_' . $act, "Performed action '{$act}' on invoice #{$id} ({$exists['invoice_number']})", 'invoice', $id);

                    $curr = strtoupper(trim((string)($exists['currency'] ?? 'PKR'))) ?: 'PKR';
                    $old_status = (string)($exists['status'] ?? '');
                    $old_due    = round((float)($exists['amount_due'] ?? 0), 2);
                    $total_amt  = round((float)($exists['total_amount'] ?? 0), 2);
                    $old_paid   = round((float)($exists['amount_paid'] ?? 0), 2);

                    if ($act === 'mark_paid' || $act === 'approve_payment') {
                        $delta = $old_due > 0 ? $old_due : max(0, round($total_amt - $old_paid, 2));
                        gfx_log_invoice_history($conn, $id, [
                            'event_type'         => ($act === 'approve_payment') ? 'payment_approved' : 'payment_received',
                            'title'              => ($act === 'approve_payment') ? 'Payment Proof Approved & Marked Paid' : 'Marked as Paid',
                            'description'        => ($act === 'approve_payment')
                                ? "Client payment proof approved. Received {$curr} " . number_format($delta, 2) . ". Invoice is now fully paid."
                                : "Full balance of {$curr} " . number_format($delta, 2) . " received. Invoice marked as Paid.",
                            'amount_delta'       => $delta,
                            'amount_paid_after'  => $total_amt,
                            'amount_due_after'   => 0.00,
                            'total_amount_after' => $total_amt,
                            'status_before'      => $old_status,
                            'status_after'       => 'paid',
                            'currency'           => $curr,
                            'attachment_path'    => !empty($exists['payment_screenshot']) ? $exists['payment_screenshot'] : null,
                            'is_client_visible'  => 1,
                        ]);
                    } elseif ($act === 'reject_payment') {
                        gfx_log_invoice_history($conn, $id, [
                            'event_type'         => 'payment_rejected',
                            'title'              => 'Payment Proof Rejected',
                            'description'        => "Uploaded payment proof was rejected. Please re-upload a valid receipt.",
                            'amount_delta'       => 0.00,
                            'amount_paid_after'  => $old_paid,
                            'amount_due_after'   => $old_due,
                            'total_amount_after' => $total_amt,
                            'status_before'      => $old_status,
                            'status_after'       => 'sent',
                            'currency'           => $curr,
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
                            'currency'           => $curr,
                            'is_client_visible'  => 1,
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
                            'currency'           => $curr,
                            'is_client_visible'  => 1,
                        ]);
                    } elseif ($act === 'delete') {
                        $del_h = $conn->prepare("DELETE FROM invoice_history WHERE invoice_id = ?");
                        if ($del_h) {
                            $del_h->bind_param("i", $id);
                            $del_h->execute();
                            $del_h->close();
                        }
                    }
                }
            }
        } else {
            $chk = $conn->prepare("SELECT id, quotation_number FROM quotations WHERE id = ? LIMIT 1");
            $chk->bind_param("i", $id);
            $chk->execute();
            $exists = $chk->get_result()->fetch_assoc();
            $chk->close();

            if ($exists) {
                $stmt_act = null;
                switch ($act) {
                    case 'delete':
                        if (gfx_can_delete_quotation($role)) {
                            $stmt_act = $conn->prepare("DELETE FROM quotations WHERE id=?");
                        }
                        break;
                    case 'mark_sent':
                        $stmt_act = $conn->prepare("UPDATE quotations SET status='sent', updated_at=NOW() WHERE id=?");
                        break;
                    case 'mark_accepted':
                        if (gfx_can_approve_quotation($role)) {
                            $stmt_act = $conn->prepare("UPDATE quotations SET status='accepted', updated_at=NOW() WHERE id=?");
                        }
                        break;
                }
                if ($stmt_act) {
                    $stmt_act->bind_param("i", $id);
                    $stmt_act->execute();
                    $stmt_act->close();
                    logActivity($conn, 'quotation_' . $act, "Performed action '{$act}' on quotation #{$id} ({$exists['quotation_number']})", 'quotation', $id);
                }
            }
        }
    }
    header("Location: manage_invoices.php?tab=" . $backTab);
    exit;
}

// Auto-mark overdue & log history for newly overdue invoices
$newly_overdue = $conn->query("SELECT id, total_amount, amount_paid, amount_due, currency, due_date FROM invoices WHERE due_date < CURDATE() AND status='sent'");
if ($newly_overdue && $newly_overdue->num_rows > 0) {
    $ov_rows = $newly_overdue->fetch_all(MYSQLI_ASSOC);
    $conn->query("UPDATE invoices SET status='overdue' WHERE due_date < CURDATE() AND status='sent'");
    foreach ($ov_rows as $ovr) {
        gfx_log_invoice_history($conn, (int)$ovr['id'], [
            'event_type'         => 'overdue',
            'title'              => 'Invoice Marked Overdue',
            'description'        => "Payment due date (" . date('M d, Y', strtotime($ovr['due_date'])) . ") passed with outstanding balance of " . ($ovr['currency'] ?: 'PKR') . " " . number_format((float)$ovr['amount_due'], 2) . ".",
            'amount_paid_after'  => (float)$ovr['amount_paid'],
            'amount_due_after'   => (float)$ovr['amount_due'],
            'total_amount_after' => (float)$ovr['total_amount'],
            'status_before'      => 'sent',
            'status_after'       => 'overdue',
            'currency'           => $ovr['currency'] ?: 'PKR',
            'actor_user_id'      => null,
            'actor_name'         => 'System',
            'actor_role'         => 'system',
            'is_client_visible'  => 1,
        ]);
    }
}
$conn->query("UPDATE quotations SET status='expired' WHERE valid_until < CURDATE() AND status IN ('draft','sent')");

// ── Currency Conversion Layer (Auto-converts USD/EUR/GBP/AED/etc. -> PKR) ────
$fxData  = gfx_get_pkr_rates($conn);
$fxRates = $fxData['rates'];
$fxMult  = gfx_pkr_sql_multiplier('currency', $fxRates);

// ── Stats (All monetary totals normalized to PKR) ────────────────────────────
$invStats = $conn->query("
    SELECT
        COUNT(*)                                                                  AS total,
        SUM(total_amount * {$fxMult})                                             AS total_value,
        SUM(IF(status='paid',    total_amount * {$fxMult}, 0))                    AS paid_value,
        SUM(IF(status='overdue', amount_due   * {$fxMult}, 0))                    AS overdue_value,
        SUM(IF(status='sent',    amount_due   * {$fxMult}, 0))                    AS pending_value,
        SUM(IF(status IN ('sent','overdue'), amount_due * {$fxMult}, 0))          AS total_due,
        COUNT(IF(status='paid',      1, NULL))                                    AS paid_count,
        COUNT(IF(status='overdue',   1, NULL))                                    AS overdue_count,
        COUNT(IF(status='sent',      1, NULL))                                    AS sent_count,
        COUNT(IF(status='draft',     1, NULL))                                    AS draft_count,
        COUNT(IF(status='cancelled', 1, NULL))                                    AS cancelled_count,
        COUNT(IF(UPPER(TRIM(COALESCE(currency,'PKR'))) <> 'PKR', 1, NULL))        AS fx_invoice_count
    FROM invoices
")->fetch_assoc();

$quotStats = $conn->query("
    SELECT
        COUNT(*)                                                  AS total,
        COUNT(IF(status='draft',    1, NULL))                     AS draft_count,
        COUNT(IF(status='sent',     1, NULL))                     AS sent_count,
        COUNT(IF(status='accepted', 1, NULL))                     AS accepted_count,
        COUNT(IF(status='rejected', 1, NULL))                     AS rejected_count,
        COUNT(IF(status='expired',  1, NULL))                     AS expired_count,
        SUM(total_amount * {$fxMult})                             AS total_value,
        SUM(IF(status='accepted', total_amount * {$fxMult}, 0))   AS accepted_value
    FROM quotations
")->fetch_assoc();

// ── Active tab & filters (strictly whitelisted — prevents SQLi) ───────────────
$rawTab     = $_GET['tab']     ?? 'invoices';
$rawFilter  = $_GET['filter']  ?? 'all';
$rawQFilter = $_GET['qfilter'] ?? 'all';
$activeTab  = in_array($rawTab, ['invoices', 'quotations'], true) ? $rawTab : 'invoices';
$invFilter  = in_array($rawFilter, ['all', 'draft', 'sent', 'paid', 'overdue', 'cancelled'], true) ? $rawFilter : 'all';
$quotFilter = in_array($rawQFilter, ['all', 'draft', 'sent', 'accepted', 'rejected', 'expired'], true) ? $rawQFilter : 'all';

// ── Fetch (parameterized) ─────────────────────────────────────────────────────
if ($invFilter !== 'all') {
    $invStmt = $conn->prepare("SELECT i.*, c.client_name, c.company FROM invoices i LEFT JOIN clients c ON i.client_id=c.id WHERE i.status = ? ORDER BY i.created_at DESC");
    $invStmt->bind_param("s", $invFilter);
    $invStmt->execute();
    $invoices = $invStmt->get_result();
} else {
    $invoices = $conn->query("SELECT i.*, c.client_name, c.company FROM invoices i LEFT JOIN clients c ON i.client_id=c.id ORDER BY i.created_at DESC");
}

// Fetch all pending client payment submissions grouped by invoice_id
$pending_subs_by_inv = [];
foreach (gfx_get_pending_invoice_submissions($conn) as $ps_row) {
    $ps_row['created_at_fmt'] = date('M d, Y · h:i A', strtotime($ps_row['created_at']));
    $pending_subs_by_inv[(int)$ps_row['invoice_id']][] = $ps_row;
}

if ($quotFilter !== 'all') {
    $quotStmt = $conn->prepare("SELECT q.* FROM quotations q WHERE q.status = ? ORDER BY q.created_at DESC");
    $quotStmt->bind_param("s", $quotFilter);
    $quotStmt->execute();
    $quotations = $quotStmt->get_result();
} else {
    $quotations = $conn->query("SELECT q.* FROM quotations q ORDER BY q.created_at DESC");
}

// ── Helpers ───────────────────────────────────────────────────────────────────
function invBadge($s) {
    return match($s) {
        'paid'      => 'status-completed',
        'sent'      => 'status-in-progress',
        'overdue'   => 'status-on-hold',
        'cancelled' => 'status-not-started',
        default     => 'status-default',
    };
}

function quotBadge($s) {
    return match($s) {
        'accepted' => 'status-completed',
        'sent'     => 'status-in-progress',
        'rejected' => 'status-on-hold',
        'expired'  => 'status-not-started',
        default    => 'status-default',
    };
}
?>

<div class="height-100">

<div class="page-header">
    <div>
        <h1><i class="fas fa-file-invoice-dollar"></i> Invoices & Quotations</h1>
        <p>Manage billing, track payments, and send professional quotations</p>
    </div>
    <div style="display:flex;gap:10px;">
        <?php if ($role !== 'manager'): ?>
        <a href="create_quotation.php" class="btn btn-secondary"><i class="fas fa-file-alt"></i> New Quotation</a>
        <a href="create_invoice.php"   class="btn btn-primary"><i class="fas fa-plus"></i> New Invoice</a>
        <?php endif; ?>
    </div>
</div>

<!-- ── Currency Conversion Bar ────────────────────────────────────────────── -->
<div class="fx-rate-bar">
    <div class="fx-rate-items">
        <span class="fx-rate-title"><i class="fas fa-exchange-alt"></i> Totals Converted to PKR:</span>
        <?php foreach (['USD', 'EUR', 'GBP', 'AED'] as $fc): ?>
            <span class="fx-rate-pill">1 <?= $fc ?> = <strong><?= number_format($fxRates[$fc] ?? 1, 2) ?></strong> PKR</span>
        <?php endforeach; ?>
        <?php if (!empty($fxData['updated_at'])): ?>
            <span class="fx-rate-meta">(<?= $fxData['source'] === 'manual' ? 'Manual' : ($fxData['source'] === 'live_api' ? 'Live' : 'Default') ?> &middot; <?= date('M d, H:i', strtotime($fxData['updated_at'])) ?>)</span>
        <?php endif; ?>
    </div>
    <div class="fx-rate-actions">
        <form method="POST" action="manage_invoices.php" style="display:inline;margin:0;">
            <?= gfx_csrf_field() ?>
            <input type="hidden" name="fx_action" value="refresh_live">
            <button type="submit" class="fx-mini-btn" title="Fetch latest market exchange rates"><i class="fas fa-sync-alt"></i> Refresh Live</button>
        </form>
        <button type="button" class="fx-mini-btn" onclick="openFxModal()"><i class="fas fa-sliders-h"></i> Edit Rates</button>
    </div>
</div>

<!-- ── Stats ──────────────────────────────────────────────────────────────── -->
<div class="inv-stats-grid">
    <div class="inv-stat-card">
        <div class="inv-stat-icon" style="background:#fffbeb;color:#d97706;"><i class="fas fa-dollar-sign"></i></div>
        <div>
            <div class="inv-stat-num" style="color:#d97706;">PKR <?= number_format($invStats['total_due'] ?? 0) ?></div>
            <div class="inv-stat-label">Outstanding Balance</div>
            <div class="inv-stat-sub"><?= ($invStats['sent_count'] + $invStats['overdue_count']) ?> unpaid invoices</div>
        </div>
    </div>
    <div class="inv-stat-card">
        <div class="inv-stat-icon" style="background:#f0fff4;color:#22c55e;"><i class="fas fa-check-circle"></i></div>
        <div>
            <div class="inv-stat-num"><?= $invStats['paid_count'] ?></div>
            <div class="inv-stat-label">Paid Invoices</div>
            <div class="inv-stat-sub">PKR <?= number_format($invStats['paid_value'] ?? 0) ?></div>
        </div>
    </div>
    <div class="inv-stat-card">
        <div class="inv-stat-icon" style="background:#fff5f5;color:#e53e3e;"><i class="fas fa-exclamation-triangle"></i>️</div>
        <div>
            <div class="inv-stat-num" style="color:#e53e3e;"><?= $invStats['overdue_count'] ?></div>
            <div class="inv-stat-label">Overdue</div>
            <div class="inv-stat-sub">PKR <?= number_format($invStats['overdue_value'] ?? 0) ?></div>
        </div>
    </div>
    <div class="inv-stat-card">
        <div class="inv-stat-icon" style="background:#f0f9f8;color:#024442;"><i class="fas fa-file-invoice-dollar"></i></div>
        <div>
            <div class="inv-stat-num"><?= $invStats['total'] ?></div>
            <div class="inv-stat-label">Total Invoices</div>
            <div class="inv-stat-sub">PKR <?= number_format($invStats['total_value'] ?? 0) ?> total</div>
        </div>
    </div>
    <?php if ($role !== 'manager'): ?>
    <div class="inv-stat-card">
        <div class="inv-stat-icon" style="background:#f5f3ff;color:#7c3aed;"><i class="fas fa-file-alt"></i></div>
        <div>
            <div class="inv-stat-num"><?= $quotStats['total'] ?></div>
            <div class="inv-stat-label">Quotations</div>
            <div class="inv-stat-sub"><?= $quotStats['accepted_count'] ?> accepted</div>
        </div>
    </div>
    <?php endif; ?>
    <div class="inv-stat-card">
        <div class="inv-stat-icon" style="background:#eff6ff;color:#3b82f6;"><i class="fas fa-upload"></i></div>
        <div>
            <div class="inv-stat-num"><?= $invStats['sent_count'] ?></div>
            <div class="inv-stat-label">Awaiting Payment</div>
            <div class="inv-stat-sub">PKR <?= number_format($invStats['pending_value'] ?? 0) ?></div>
        </div>
    </div>
</div>

<!-- ── Main Tabs ───────────────────────────────────────────────────────────── -->
<div class="mp-tabs-container" style="margin-bottom:0;">
    <div class="mp-tab-buttons">
        <button type="button" onclick="switchMainTab('invoices')"   id="tabBtnInvoices"   class="<?= $activeTab==='invoices'   ? 'active' : '' ?>"><span class="mp-tab-icon"><i class="fas fa-file-invoice-dollar"></i></span> Invoices <span class="tab-count"><?= $invStats['total'] ?></span></button>
        <?php if ($role !== 'manager'): ?>
        <button type="button" onclick="switchMainTab('quotations')" id="tabBtnQuotations" class="<?= $activeTab==='quotations' ? 'active' : '' ?>"><span class="mp-tab-icon"><i class="fas fa-file-alt"></i></span> Quotations <span class="tab-count"><?= $quotStats['total'] ?></span></button>
        <?php endif; ?>
    </div>
</div>

<!-- ════════════════════════════ INVOICES TAB ════════════════════════════════ -->
<div id="tabInvoices" class="main-tab-panel" style="display:<?= $activeTab==='invoices' ? 'block' : 'none' ?>;">

    <!-- Filter bar -->
    <div class="inv-filter-bar">
        <?php foreach (['all'=>'All', 'draft'=>'<i class="fas fa-edit"></i> Draft', 'sent'=>'<i class="fas fa-upload"></i> Sent', 'paid'=>'<i class="fas fa-check-circle"></i> Paid', 'overdue'=>'<i class="fas fa-exclamation-triangle"></i>️ Overdue', 'cancelled'=>'<i class="fas fa-times-circle"></i> Cancelled'] as $k => $label): ?>
        <a href="?tab=invoices&filter=<?= $k ?>"
           class="inv-filter-btn <?= $invFilter===$k ? 'active' : '' ?>">
            <?= $label ?>
            <?php
            $cnt = match($k) {
                'all'       => $invStats['total'],
                'paid'      => $invStats['paid_count'],
                'sent'      => $invStats['sent_count'],
                'overdue'   => $invStats['overdue_count'],
                'draft'     => $invStats['draft_count'],
                'cancelled' => $invStats['cancelled_count'],
                default     => 0,
            };
            ?>
            <span class="filter-pill"><?= $cnt ?></span>
        </a>
        <?php endforeach; ?>
    </div>

    <!-- Invoices table -->
    <div class="card" style="padding:0;overflow:hidden;">
        <?php if ($invoices && $invoices->num_rows > 0): ?>
        <div style="overflow-x:auto;">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Invoice #</th>
                    <th>Client</th>
                    <th>Issue Date</th>
                    <th>Due Date</th>
                    <th>Total</th>
                    <th>Paid</th>
                    <th>Outstanding</th>
                    <th>Status</th>
                    <th>Payment Proof</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php while ($inv = $invoices->fetch_assoc()): ?>
                <tr>
                    <td>
                        <?php if ($role !== 'manager'): ?>
                        <a href="invoice_details.php?id=<?= $inv['id'] ?>" class="inv-number-link">
                            <?= htmlspecialchars($inv['invoice_number']) ?>
                        </a>
                        <?php else: ?>
                        <?= htmlspecialchars($inv['invoice_number']) ?>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div class="client-cell-name"><?= htmlspecialchars($inv['client_name'] ?? '—') ?></div>
                        <?php if (!empty($inv['company'])): ?><div class="client-cell-co"><?= htmlspecialchars($inv['company']) ?></div><?php endif; ?>
                    </td>
                    <td><?= date('M d, Y', strtotime($inv['issue_date'])) ?></td>
                    <td>
                        <?= date('M d, Y', strtotime($inv['due_date'])) ?>
                        <?php if ($inv['status'] === 'overdue'): ?>
                            <div class="overdue-days"><?= ceil((time()-strtotime($inv['due_date']))/86400) ?>d late</div>
                        <?php endif; ?>
                    </td>
                    <?php
                        $rowCurr = strtoupper(trim((string)($inv['currency'] ?? 'PKR')));
                        $isFxRow = ($rowCurr !== '' && $rowCurr !== 'PKR');
                    ?>
                    <td>
                        <strong><?= htmlspecialchars($rowCurr) ?> <?= number_format($inv['total_amount'], 0) ?></strong>
                        <?php if ($isFxRow): ?>
                            <div class="fx-equiv">&approx; PKR <?= number_format(gfx_to_pkr((float)$inv['total_amount'], $rowCurr, $fxRates), 0) ?></div>
                        <?php endif; ?>
                    </td>
                    <td style="color:#22c55e;">
                        <?= htmlspecialchars($rowCurr) ?> <?= number_format($inv['amount_paid'], 0) ?>
                        <?php if ($isFxRow && (float)$inv['amount_paid'] > 0): ?>
                            <div class="fx-equiv">&approx; PKR <?= number_format(gfx_to_pkr((float)$inv['amount_paid'], $rowCurr, $fxRates), 0) ?></div>
                        <?php endif; ?>
                    </td>
                    <td style="color:<?= $inv['amount_due']>0 ? '#e53e3e' : '#22c55e' ?>;">
                        <?= htmlspecialchars($rowCurr) ?> <?= number_format($inv['amount_due'], 0) ?>
                        <?php if ($isFxRow && (float)$inv['amount_due'] > 0): ?>
                            <div class="fx-equiv">&approx; PKR <?= number_format(gfx_to_pkr((float)$inv['amount_due'], $rowCurr, $fxRates), 0) ?></div>
                        <?php endif; ?>
                    </td>
                    <td><span class="badge <?= invBadge($inv['status']) ?>"><?= ucfirst($inv['status']) ?></span></td>
                    <td>
                        <?php
                        $invPendSubs = $pending_subs_by_inv[(int)$inv['id']] ?? [];
                        $hasLegacyProof = !empty($inv['payment_screenshot']);
                        if (!empty($invPendSubs) || $hasLegacyProof):
                            $pendCount = count($invPendSubs);
                            $legacyUploadedFmt = !empty($inv['payment_uploaded_at']) ? date('M d, Y · h:i A', strtotime($inv['payment_uploaded_at'])) : '';
                        ?>
                            <button type="button"
                                onclick="openReceiptDrawer(<?= (int)$inv['id'] ?>, <?= htmlspecialchars(json_encode($inv['invoice_number']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($inv['client_name'] ?? 'Client'), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($rowCurr), ENT_QUOTES, 'UTF-8') ?>, <?= json_encode((float)$inv['amount_due']) ?>, <?= htmlspecialchars(json_encode((string)($inv['status'] ?? '')), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode((string)($inv['payment_screenshot'] ?? '')), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($legacyUploadedFmt), ENT_QUOTES, 'UTF-8') ?>)"
                                style="display:inline-flex; align-items:center; gap:6px; background:<?= $pendCount > 0 ? '#fffbeb' : '#f0f9f8' ?>; color:<?= $pendCount > 0 ? '#b45309' : '#024442' ?>; border:1px solid <?= $pendCount > 0 ? '#fcd34d' : '#99f6e4' ?>; border-radius:7px; padding:5px 11px; font-size:12px; font-weight:700; cursor:pointer; white-space:nowrap;">
                                <i class="fas fa-receipt"></i> View Receipt
                                <?php if ($pendCount > 0): ?>
                                    <span style="background:#f59e0b; color:#fff; font-size:10px; padding:1px 6px; border-radius:10px; font-weight:800;"><?= $pendCount ?></span>
                                <?php endif; ?>
                            </button>
                        <?php else: ?>
                            <span style="color:#aaa; font-style:italic; font-size:12px;">No proof</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div class="row-actions">
                            <?php if ($role !== 'manager'): ?>
                            <a href="invoice_details.php?id=<?= $inv['id'] ?>" class="action-btn" title="View"><i class="fas fa-eye"></i>️</a>
                            <a href="invoice_details.php?id=<?= $inv['id'] ?>#invoice-history" class="action-btn" title="History & Receivings"><i class="fas fa-history"></i></a>
                            <a href="edit_invoice.php?id=<?= $inv['id'] ?>"    class="action-btn" title="Edit"><i class="fas fa-pencil-alt"></i>️</a>
                            <a href="generate_invoice_pdf.php?id=<?= $inv['id'] ?>" class="action-btn" title="PDF" target="_blank"><i class="fas fa-inbox"></i></a>
                            <?php if (!in_array($inv['status'],['paid','cancelled'])): ?>
                            <button type="button"
                               class="action-btn" style="cursor:pointer;" title="Mark Paid"
                               onclick="submitFinanceAction('mark_paid', <?= intval($inv['id']) ?>, 'invoice', 'invoices', 'Mark this invoice as PAID?')"><i class="fas fa-check-circle"></i></button>
                            <?php endif; ?>
                            <button type="button"
                               class="action-btn action-danger" style="cursor:pointer;" title="Delete"
                               onclick="submitFinanceAction('delete', <?= intval($inv['id']) ?>, 'invoice', 'invoices', <?= htmlspecialchars(json_encode('Permanently delete invoice ' . $inv['invoice_number'] . '? This cannot be undone.'), ENT_QUOTES, 'UTF-8') ?>)"><i class="fas fa-trash"></i>️</button>
                            <?php else: ?>
                            <span style="color:#aaa; font-size:12px; font-style:italic;">No Actions</span>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endwhile; ?>
            </tbody>
        </table>
        </div>
        <?php else: ?>
        <div class="empty-state">
            <div class="empty-icon"><i class="fas fa-file-invoice-dollar"></i></div>
            <p>No invoices found<?= $invFilter!=='all' ? " with status: <strong>{$invFilter}</strong>" : '' ?>.</p>
            <a href="create_invoice.php" class="btn btn-primary" style="margin-top:14px;"><i class="fas fa-plus"></i> Create First Invoice</a>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- ════════════════════════════ QUOTATIONS TAB ══════════════════════════════ -->
<?php if ($role !== 'manager'): ?>
<div id="tabQuotations" class="main-tab-panel" style="display:<?= $activeTab==='quotations' ? 'block' : 'none' ?>;">

    <!-- Filter bar -->
    <div class="inv-filter-bar">
        <?php foreach (['all'=>'All', 'draft'=>'<i class="fas fa-edit"></i> Draft', 'sent'=>'<i class="fas fa-upload"></i> Sent', 'accepted'=>'<i class="fas fa-check-circle"></i> Accepted', 'rejected'=>'<i class="fas fa-times-circle"></i> Rejected', 'expired'=>'⏰ Expired'] as $k => $label): ?>
        <a href="?tab=quotations&qfilter=<?= $k ?>"
           class="inv-filter-btn <?= $quotFilter===$k ? 'active' : '' ?>">
            <?= $label ?>
            <?php
            $cnt = match($k) {
                'all'      => $quotStats['total'],
                'draft'    => $quotStats['draft_count'],
                'sent'     => $quotStats['sent_count'],
                'accepted' => $quotStats['accepted_count'],
                'rejected' => $quotStats['rejected_count'],
                'expired'  => $quotStats['expired_count'],
                default    => 0,
            };
            ?>
            <span class="filter-pill"><?= $cnt ?></span>
        </a>
        <?php endforeach; ?>
    </div>

    <!-- Quotations table -->
    <div class="card" style="padding:0;overflow:hidden;">
        <?php if ($quotations && $quotations->num_rows > 0): ?>
        <div style="overflow-x:auto;">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Quotation #</th>
                    <th>Client</th>
                    <th>Issue Date</th>
                    <th>Valid Until</th>
                    <th>Total</th>
                    <th>Status</th>
                    <th>Converted</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php while ($q = $quotations->fetch_assoc()): ?>
                <tr>
                    <td>
                        <a href="quotation_details.php?id=<?= $q['id'] ?>" class="inv-number-link">
                            <?= htmlspecialchars($q['quotation_number']) ?>
                        </a>
                    </td>
                    <td>
                        <div class="client-cell-name"><?= htmlspecialchars($q['client_name']) ?></div>
                        <?php if (!empty($q['client_company'])): ?><div class="client-cell-co"><?= htmlspecialchars($q['client_company']) ?></div><?php endif; ?>
                    </td>
                    <td><?= date('M d, Y', strtotime($q['issue_date'])) ?></td>
                    <td>
                        <?= date('M d, Y', strtotime($q['valid_until'])) ?>
                        <?php if ($q['status'] === 'expired'): ?>
                            <div class="overdue-days">Expired</div>
                        <?php elseif (strtotime($q['valid_until']) > time()): ?>
                            <div style="font-size:11px;color:#22c55e;"><?= ceil((strtotime($q['valid_until'])-time())/86400) ?>d left</div>
                        <?php endif; ?>
                    </td>
                    <?php
                        $qCurr = strtoupper(trim((string)($q['currency'] ?? 'PKR')));
                        $isQFx = ($qCurr !== '' && $qCurr !== 'PKR');
                    ?>
                    <td>
                        <strong><?= htmlspecialchars($qCurr) ?> <?= number_format($q['total_amount'], 0) ?></strong>
                        <?php if ($isQFx): ?>
                            <div class="fx-equiv">&approx; PKR <?= number_format(gfx_to_pkr((float)$q['total_amount'], $qCurr, $fxRates), 0) ?></div>
                        <?php endif; ?>
                    </td>
                    <td><span class="badge <?= quotBadge($q['status']) ?>"><?= ucfirst($q['status']) ?></span></td>
                    <td>
                        <?php if ($q['converted_invoice_id']): ?>
                            <a href="invoice_details.php?id=<?= $q['converted_invoice_id'] ?>" style="font-size:12px;color:#024442;"><i class="fas fa-file-invoice-dollar"></i> Invoice</a>
                        <?php else: ?>
                            <span style="font-size:12px;color:#ccc;">—</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div class="row-actions">
                            <a href="quotation_details.php?id=<?= $q['id'] ?>"         class="action-btn" title="View"><i class="fas fa-eye"></i>️</a>
                            <a href="edit_quotation.php?id=<?= $q['id'] ?>"            class="action-btn" title="Edit"><i class="fas fa-pencil-alt"></i>️</a>
                            <a href="generate_quotation_pdf.php?id=<?= $q['id'] ?>"   class="action-btn" title="PDF" target="_blank"><i class="fas fa-inbox"></i></a>
                            <?php if (!$q['converted_invoice_id']): ?>
                            <a href="create_invoice.php?from_quot=<?= $q['id'] ?>"    class="action-btn" title="Convert to Invoice"><i class="fas fa-file-invoice-dollar"></i></a>
                            <?php endif; ?>
                            <button type="button"
                               class="action-btn action-danger" style="cursor:pointer;" title="Delete"
                               onclick="submitFinanceAction('delete', <?= intval($q['id']) ?>, 'quotation', 'quotations', <?= htmlspecialchars(json_encode('Permanently delete quotation ' . $q['quotation_number'] . '? This cannot be undone.'), ENT_QUOTES, 'UTF-8') ?>)"><i class="fas fa-trash"></i>️</button>
                        </div>
                    </td>
                </tr>
            <?php endwhile; ?>
            </tbody>
        </table>
        </div>
        <?php else: ?>
        <div class="empty-state">
            <div class="empty-icon"><i class="fas fa-file-alt"></i></div>
            <p>No quotations found<?= $quotFilter!=='all' ? " with status: <strong>{$quotFilter}</strong>" : '' ?>.</p>
            <a href="create_quotation.php" class="btn btn-primary" style="margin-top:14px;"><i class="fas fa-file-alt"></i> Create First Quotation</a>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

</div><!-- /.height-100 -->

<style>
.page-header { display:flex; align-items:flex-start; justify-content:space-between; flex-wrap:wrap; gap:14px; margin-bottom:22px; }
.page-header h1 { margin:0 0 4px; }
.page-header p  { margin:0; color:#888; font-size:14px; }

/* Stats */
.inv-stats-grid { display:grid; grid-template-columns:repeat(6,1fr); gap:14px; margin-bottom:22px; }
@media(max-width:1100px){ .inv-stats-grid { grid-template-columns:repeat(3,1fr); } }
@media(max-width:600px) { .inv-stats-grid { grid-template-columns:repeat(2,1fr); } }

.inv-stat-card { background:#fff; border:1px solid #e5e7eb; border-radius:12px; padding:16px 14px; display:flex; align-items:center; gap:12px; }
.inv-stat-icon { width:44px; height:44px; border-radius:10px; display:flex; align-items:center; justify-content:center; font-size:19px; flex-shrink:0; }
.inv-stat-num  { font-size:19px; font-weight:800; color:#111; line-height:1; }
.inv-stat-label{ font-size:12px; color:#888; margin-top:3px; }
.inv-stat-sub  { font-size:11px; color:#aaa; margin-top:2px; }

/* Main tab buttons */
.tab-count { display:inline-flex; align-items:center; justify-content:center; min-width:20px; height:18px; padding:0 5px; background:rgba(0,0,0,.08); border-radius:100px; font-size:11px; font-weight:700; margin-left:5px; }
.mp-tab-buttons button.active .tab-count { background:rgba(255,255,255,.25); }

/* Filter bar */
.inv-filter-bar { display:flex; gap:8px; flex-wrap:wrap; padding:14px 0 12px; }
.inv-filter-btn { display:inline-flex; align-items:center; gap:6px; padding:7px 14px; border-radius:100px; border:1.5px solid #e0e0e0; background:transparent; font-size:13px; font-weight:500; color:#555; text-decoration:none; transition:all .2s; white-space:nowrap; }
.inv-filter-btn:hover, .inv-filter-btn.active { background:#024442; border-color:#024442; color:#fff; }
.filter-pill { background:rgba(0,0,0,.08); padding:1px 6px; border-radius:100px; font-size:11px; font-weight:700; }
.inv-filter-btn.active .filter-pill { background:rgba(255,255,255,.25); }

/* Data table */
.data-table { width:100%; border-collapse:collapse; font-size:14px; }
.data-table th { background:#f9fafb; padding:11px 16px; text-align:left; font-size:11.5px; font-weight:700; color:#888; text-transform:uppercase; letter-spacing:.06em; border-bottom:1px solid #ebebeb; white-space:nowrap; }
.data-table td { padding:12px 16px; border-bottom:1px solid #f5f5f5; color:#444; vertical-align:middle; }
.data-table tr:last-child td { border-bottom:none; }
.data-table tr:hover td { background:#fafafa; }

.inv-number-link { font-weight:700; color:#024442; text-decoration:none; font-family:'Courier New',monospace; font-size:12.5px; }
.inv-number-link:hover { text-decoration:underline; }

.client-cell-name { font-weight:600; color:#111; font-size:13.5px; }
.client-cell-co   { font-size:11.5px; color:#aaa; margin-top:2px; }
.overdue-days     { font-size:11px; color:#e53e3e; margin-top:2px; }

/* Row actions */
.row-actions { display:flex; gap:4px; }
.action-btn { width:28px; height:28px; border-radius:6px; border:1px solid #e5e7eb; background:#fff; display:flex; align-items:center; justify-content:center; font-size:13px; text-decoration:none; transition:all .15s; }
.action-btn:hover { background:#f0f5f4; border-color:#024442; }
.action-danger:hover { background:#fff5f5; border-color:#e53e3e; }

/* FX Conversion Bar & Equivalents */
.fx-rate-bar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 11px;
    padding: 9px 14px;
    margin-bottom: 14px;
    font-size: 12px;
}
.fx-rate-items { display:flex; align-items:center; flex-wrap:wrap; gap:7px; color:#475569; }
.fx-rate-title { font-weight:700; color:#024442; display:inline-flex; align-items:center; gap:5px; }
.fx-rate-pill { background:#fff; border:1px solid #e2e8f0; border-radius:999px; padding:2px 9px; font-size:11.5px; color:#334155; }
.fx-rate-meta { font-size:11px; color:#94a3b8; }
.fx-rate-actions { display:flex; align-items:center; gap:6px; flex-wrap:wrap; }
.fx-mini-btn {
    display:inline-flex; align-items:center; gap:5px; padding:4px 10px;
    border-radius:7px; border:1px solid #cbd5e1; background:#fff; color:#334155;
    font-size:11.5px; font-weight:700; cursor:pointer; transition:all .15s;
}
.fx-mini-btn:hover { border-color:#024442; color:#024442; background:#f0fdfa; }
.fx-equiv { font-size:11px; color:#64748b; font-weight:500; margin-top:2px; white-space:nowrap; }
</style>

<form id="financeActionForm" method="POST" action="manage_invoices.php" style="display:none;">
    <?= gfx_csrf_field() ?>
    <input type="hidden" name="finance_action" id="faAction" value="">
    <input type="hidden" name="id" id="faId" value="">
    <input type="hidden" name="type" id="faType" value="invoice">
    <input type="hidden" name="tab" id="faTab" value="invoices">
    <input type="hidden" name="confirm_action" value="1">
</form>

<script>
function submitFinanceAction(action, id, type, tab, confirmMsg) {
    if (!confirm(confirmMsg || 'Confirm this financial action?')) return;
    document.getElementById('faAction').value = action;
    document.getElementById('faId').value = id;
    document.getElementById('faType').value = type || 'invoice';
    document.getElementById('faTab').value = tab || 'invoices';
    document.getElementById('financeActionForm').submit();
}

function switchMainTab(tab) {
    document.querySelectorAll('.main-tab-panel').forEach(p => p.style.display = 'none');
    document.querySelectorAll('.mp-tab-buttons button').forEach(b => b.classList.remove('active'));
    document.getElementById('tab' + tab.charAt(0).toUpperCase() + tab.slice(1)).style.display = 'block';
    document.getElementById('tabBtn' + tab.charAt(0).toUpperCase() + tab.slice(1)).classList.add('active');
}

function showScreenshot(src) {
    document.getElementById('screenshotImg').style.display = 'none';
    document.getElementById('screenshotSpinner').style.display = 'flex';
    document.getElementById('screenshotImg').src = src;
    const modal = document.getElementById('screenshotModal');
    modal.style.display = 'flex';
}
function closeScreenshotModal() {
    document.getElementById('screenshotModal').style.display = 'none';
}
function openFxModal() {
    const m = document.getElementById('fxRatesModal');
    if (m) { m.classList.add('active'); m.style.display = 'flex'; }
}
function closeFxModal() {
    const m = document.getElementById('fxRatesModal');
    if (m) { m.classList.remove('active'); m.style.display = 'none'; }
}

const pendingSubsByInv = <?= json_encode($pending_subs_by_inv, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const pendingCsrfToken = <?= json_encode($gfx_csrf_token) ?>;
const canReviewSubs    = <?= json_encode($role !== 'manager') ?>;

function escPrHtml(str) {
    const d = document.createElement('div');
    d.textContent = str == null ? '' : String(str);
    return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

function submitSubDecisionFromBtn(btn) {
    if (!btn) return;
    const action   = btn.getAttribute('data-action') || '';
    const subId    = Number(btn.getAttribute('data-sub-id') || 0);
    const amtLabel = btn.getAttribute('data-amt-label') || '';
    submitSubDecision(action, subId, amtLabel);
}

function submitSubDecision(action, subId, amtLabel) {
    const reasonEl = document.getElementById('rejReason_' + subId);
    const reason = reasonEl ? reasonEl.value.trim() : '';
    const msg = (action === 'approve_submission')
        ? ('Approve ' + amtLabel + ' payment?\n\nBackend will automatically add this to Amount Paid and recalculate Balance Due.')
        : ('Reject this ' + amtLabel + ' payment submission?');
    if (!confirm(msg)) return;
    document.getElementById('subActField').value = action;
    document.getElementById('subIdField').value  = subId;
    document.getElementById('subRejField').value = reason;
    document.getElementById('submissionActionForm').submit();
}

function openReceiptDrawer(invId, invNumber, clientName, currency, amountDue, invStatus, legacyProof, legacyUploadedAt) {
    document.getElementById('rdDrawerTitle').textContent = 'Receipt — ' + invNumber;
    document.getElementById('rdDrawerSub').textContent = clientName + ' · Balance Due: ' + currency + ' ' + Number(amountDue).toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2});
    const body = document.getElementById('rdDrawerBody');
    const list = pendingSubsByInv[invId] || [];

    function renderReceiptPreview(path) {
        if (!path) return '';
        const isPdf = /\.pdf$/i.test(path);
        if (isPdf) {
            return '<div style="margin-bottom:14px;">'
                + '<a href="' + escPrHtml(path) + '" target="_blank" style="display:flex;align-items:center;justify-content:center;gap:8px;padding:18px;background:#fff;border:1px solid #cbd5e1;border-radius:10px;color:#024442;font-weight:700;font-size:13.5px;text-decoration:none;"><i class="fas fa-file-pdf" style="color:#dc2626;font-size:20px;"></i> Open PDF Receipt</a>'
                + '</div>';
        }
        return '<div style="margin-bottom:14px;background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:8px;text-align:center;">'
            + '<a href="' + escPrHtml(path) + '" target="_blank" title="Click to open full-size receipt" style="display:block;">'
            + '<img src="' + escPrHtml(path) + '" alt="Payment Receipt" style="max-width:100%;max-height:280px;object-fit:contain;border-radius:6px;">'
            + '</a>'
            + '<div style="font-size:11px;color:#94a3b8;margin-top:6px;"><i class="fas fa-external-link-alt"></i> Click image to open full size</div>'
            + '</div>';
    }

    if (list.length > 0) {
        let html = '<div style="display:flex;flex-direction:column;gap:18px;">';
        list.forEach(function(ps) {
            const cur = escPrHtml(ps.currency || currency || 'PKR');
            const amtNum = Number(ps.amount || 0).toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2});
            const amtLabel = cur + ' ' + amtNum;

            let actionsHtml = '';
            if (canReviewSubs) {
                actionsHtml = '<div style="margin-top:14px;padding-top:14px;border-top:1px solid #e2e8f0;display:flex;flex-direction:column;gap:10px;">'
                    + '<input type="text" id="rejReason_' + Number(ps.id) + '" placeholder="Optional rejection reason..." style="width:100%;padding:9px 11px;border:1px solid #cbd5e1;border-radius:8px;font-size:12.5px;box-sizing:border-box;">'
                    + '<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">'
                    + '<button type="button" data-action="approve_submission" data-sub-id="' + Number(ps.id) + '" data-amt-label="' + escPrHtml(amtLabel) + '" onclick="submitSubDecisionFromBtn(this)" style="padding:10px 14px;border-radius:8px;border:none;background:#16a34a;color:#fff;font-size:13px;font-weight:700;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:6px;"><i class="fas fa-check"></i> Approve</button>'
                    + '<button type="button" data-action="reject_submission" data-sub-id="' + Number(ps.id) + '" data-amt-label="' + escPrHtml(amtLabel) + '" onclick="submitSubDecisionFromBtn(this)" style="padding:10px 14px;border-radius:8px;border:none;background:#dc2626;color:#fff;font-size:13px;font-weight:700;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:6px;"><i class="fas fa-times"></i> Reject</button>'
                    + '</div></div>';
            }

            html += '<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:16px;">'
                + renderReceiptPreview(ps.receipt_path || '')
                + '<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;background:#fff;border:1px solid #e2e8f0;border-radius:9px;padding:12px;">'
                + '<div><div style="font-size:11px;color:#64748b;text-transform:uppercase;font-weight:700;">Amount Paid</div><div style="font-size:16px;font-weight:800;color:#0f172a;margin-top:2px;">' + amtLabel + '</div></div>'
                + '<div><div style="font-size:11px;color:#64748b;text-transform:uppercase;font-weight:700;">Method</div><div style="font-size:13.5px;font-weight:700;color:#024442;margin-top:3px;">' + escPrHtml(ps.payment_method || 'Bank Transfer') + '</div></div>'
                + '<div><div style="font-size:11px;color:#64748b;text-transform:uppercase;font-weight:700;">Submitted By</div><div style="font-size:12.5px;color:#334155;font-weight:600;margin-top:2px;">' + escPrHtml(ps.submitted_by_name || 'Client') + '</div></div>'
                + '<div><div style="font-size:11px;color:#64748b;text-transform:uppercase;font-weight:700;">Date &amp; Time</div><div style="font-size:12px;color:#475569;margin-top:2px;">' + escPrHtml(ps.created_at_fmt || '') + '</div></div>'
                + (ps.reference_note ? '<div style="grid-column:1 / -1;border-top:1px solid #f1f5f9;padding-top:8px;"><div style="font-size:11px;color:#64748b;text-transform:uppercase;font-weight:700;">Reference / Note</div><div style="font-size:13px;color:#1e293b;margin-top:2px;">' + escPrHtml(ps.reference_note) + '</div></div>' : '')
                + '</div>'
                + actionsHtml
                + '</div>';
        });
        html += '</div>';
        body.innerHTML = html;
    } else if (legacyProof) {
        const dueLabel = currency + ' ' + Number(amountDue).toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2});
        let legacyActions = '';
        if (canReviewSubs && invStatus !== 'paid' && invStatus !== 'cancelled') {
            legacyActions = '<div style="margin-top:16px;padding-top:14px;border-top:1px solid #e2e8f0;display:grid;grid-template-columns:1fr 1fr;gap:10px;">'
                + '<button type="button" onclick="submitFinanceAction(\'approve_payment\', ' + Number(invId) + ', \'invoice\', \'invoices\', \'Approve this payment receipt and mark invoice as PAID?\')" style="padding:10px 14px;border-radius:8px;border:none;background:#16a34a;color:#fff;font-size:13px;font-weight:700;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:6px;"><i class="fas fa-check"></i> Approve</button>'
                + '<button type="button" onclick="submitFinanceAction(\'reject_payment\', ' + Number(invId) + ', \'invoice\', \'invoices\', \'Reject this payment receipt?\')" style="padding:10px 14px;border-radius:8px;border:none;background:#dc2626;color:#fff;font-size:13px;font-weight:700;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:6px;"><i class="fas fa-times"></i> Reject</button>'
                + '</div>';
        }
        body.innerHTML = '<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:16px;">'
            + renderReceiptPreview(legacyProof)
            + '<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;background:#fff;border:1px solid #e2e8f0;border-radius:9px;padding:12px;">'
            + '<div><div style="font-size:11px;color:#64748b;text-transform:uppercase;font-weight:700;">Balance Due</div><div style="font-size:15px;font-weight:800;color:#0f172a;margin-top:2px;">' + escPrHtml(dueLabel) + '</div></div>'
            + '<div><div style="font-size:11px;color:#64748b;text-transform:uppercase;font-weight:700;">Status</div><div style="font-size:13px;font-weight:700;color:#024442;margin-top:3px;text-transform:capitalize;">' + escPrHtml(invStatus) + '</div></div>'
            + (legacyUploadedAt ? '<div style="grid-column:1 / -1;border-top:1px solid #f1f5f9;padding-top:8px;"><div style="font-size:11px;color:#64748b;text-transform:uppercase;font-weight:700;">Uploaded On</div><div style="font-size:12.5px;color:#475569;margin-top:2px;">' + escPrHtml(legacyUploadedAt) + '</div></div>' : '')
            + '</div>'
            + legacyActions
            + '</div>';
    } else {
        body.innerHTML = '<div style="text-align:center;padding:40px 16px;color:#94a3b8;">No receipt uploaded for this invoice.</div>';
    }

    const overlay = document.getElementById('receiptReviewDrawerOverlay');
    const drawer  = document.getElementById('receiptReviewDrawer');
    overlay.style.display = 'block';
    requestAnimationFrame(function() {
        drawer.style.transform = 'translateX(0)';
    });
}
function closeReceiptDrawer() {
    const overlay = document.getElementById('receiptReviewDrawerOverlay');
    const drawer  = document.getElementById('receiptReviewDrawer');
    drawer.style.transform = 'translateX(100%)';
    setTimeout(function() {
        overlay.style.display = 'none';
    }, 240);
}
</script>

<form id="submissionActionForm" method="POST" action="manage_invoices.php" style="display:none;">
    <?= gfx_csrf_field() ?>
    <input type="hidden" name="submission_action" id="subActField" value="">
    <input type="hidden" name="submission_id" id="subIdField" value="">
    <input type="hidden" name="rejection_reason" id="subRejField" value="">
</form>

<!-- Receipt & Payment Review Slide-Over Drawer -->
<div id="receiptReviewDrawerOverlay" onclick="if(event.target===this)closeReceiptDrawer()" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.5);z-index:10000;transition:opacity .25s;">
    <div id="receiptReviewDrawer" style="position:fixed;top:0;right:0;bottom:0;width:100%;max-width:480px;background:#fff;box-shadow:-12px 0 40px rgba(0,0,0,0.22);display:flex;flex-direction:column;transform:translateX(100%);transition:transform .25s ease;">
        <div style="display:flex;justify-content:space-between;align-items:center;padding:20px 24px;border-bottom:1px solid #e2e8f0;background:#fff;flex-shrink:0;">
            <div>
                <h4 style="margin:0;color:#0f172a;font-size:17px;font-weight:700;display:flex;align-items:center;gap:8px;">
                    <i class="fas fa-receipt" style="color:#024442;"></i> <span id="rdDrawerTitle">Payment Receipt</span>
                </h4>
                <div id="rdDrawerSub" style="font-size:12.5px;color:#64748b;margin-top:3px;"></div>
            </div>
            <button type="button" onclick="closeReceiptDrawer()" aria-label="Close" style="background:none;border:none;font-size:26px;font-weight:600;cursor:pointer;color:#64748b;line-height:1;padding:2px 6px;">&times;</button>
        </div>
        <div id="rdDrawerBody" style="overflow-y:auto;padding:20px 24px;flex:1;"></div>
        <div style="padding:14px 24px;border-top:1px solid #e2e8f0;background:#f8fafc;display:flex;justify-content:flex-end;flex-shrink:0;">
            <button type="button" onclick="closeReceiptDrawer()" class="btn btn-secondary btn-sm" style="padding:8px 18px;border-radius:8px;font-weight:600;cursor:pointer;">Close</button>
        </div>
    </div>
</div>

<!-- Edit Exchange Rates Modal -->
<div id="fxRatesModal" class="modal-overlay" onclick="if(event.target===this)closeFxModal()" style="display:none;">
    <div class="modal-content" style="max-width:480px;">
        <div class="modal-header" style="background:#024442;color:#fff;padding:18px 22px;display:flex;justify-content:space-between;align-items:center;">
            <h4 style="margin:0;font-size:1.05rem;font-weight:800;color:#fff;"><i class="fas fa-exchange-alt"></i> PKR Exchange Rates</h4>
            <button type="button" onclick="closeFxModal()" style="background:none;border:none;color:#fff;font-size:20px;cursor:pointer;">&times;</button>
        </div>
        <form method="POST" action="manage_invoices.php">
            <?= gfx_csrf_field() ?>
            <input type="hidden" name="fx_action" value="save_manual">
            <div class="modal-body" style="padding:20px 22px;">
                <p style="margin:0 0 14px;font-size:12.5px;color:#64748b;">
                    Enter how many <strong>PKR</strong> equal <strong>1 unit</strong> of each foreign currency. Custom rates stay pinned until you click <em>Refresh Live</em>.
                </p>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                    <?php foreach (['USD', 'EUR', 'GBP', 'AED', 'SAR', 'CAD', 'AUD'] as $fc): ?>
                    <div>
                        <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:4px;">1 <?= $fc ?> in PKR</label>
                        <input type="number" step="0.01" min="0.01" name="fx_rates[<?= $fc ?>]" value="<?= htmlspecialchars(number_format((float)($fxRates[$fc] ?? 1), 2, '.', '')) ?>" required
                            style="width:100%;padding:8px 10px;border:1.5px solid #e2e8f0;border-radius:8px;font-size:13.5px;box-sizing:border-box;">
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="modal-footer" style="padding:14px 22px;border-top:1px solid #e2e8f0;background:#f8fafc;display:flex;justify-content:flex-end;gap:8px;">
                <button type="button" class="btn btn-secondary" onclick="closeFxModal()">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Save Rates</button>
            </div>
        </form>
    </div>
</div>

<!-- Screenshot Preview Modal -->
<div id="screenshotModal" class="modal-overlay" onclick="if(event.target===this)closeScreenshotModal()" style="display:none;">
    <div class="modal-content" style="padding:20px;">
        <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid #e2e8f0; padding-bottom:8px; margin-bottom:12px;">
            <h4 style="margin:0; color:#1e293b;"><i class="fas fa-image"></i> Payment Proof Screenshot</h4>
            <span style="font-size:24px; font-weight:bold; cursor:pointer;" onclick="closeScreenshotModal()">&times;</span>
        </div>
        <div style="text-align:center; position:relative; min-height:150px; display:flex; align-items:center; justify-content:center;">
            <div id="screenshotSpinner" style="display:flex; align-items:center; justify-content:center; position:absolute; left:0; right:0; top:0; bottom:0;">
                <i class="fas fa-spinner fa-spin" style="font-size: 32px; color: #024442;"></i>
            </div>
            <img id="screenshotImg" src="" alt="Screenshot Proof" style="max-width:100%; max-height:450px; object-fit:contain; border-radius:6px; border:1px solid #cbd5e1; display:none;" onload="document.getElementById('screenshotSpinner').style.display='none'; this.style.display='inline-block';">
        </div>
    </div>
</div>

<?php include('dashboard_footer.php'); ?>