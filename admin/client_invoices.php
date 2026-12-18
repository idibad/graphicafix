<?php
include 'dashboard_header.php';
require_once __DIR__ . '/../core/invoice_history_helper.php';

// Verify role access (main client OR sub-user granted invoice visibility)
$can_access_client_invoices = ($role === 'client') || ($role === 'client_sub' && !empty($data['can_view_invoices']));
if (!$can_access_client_invoices) {
    header("Location: index.php?error=unauthorized");
    exit;
}

$client_id = intval($data['client_id'] ?? 0);
if ($client_id <= 0) {
    echo "<div class='alert alert-warning' style='margin: 40px;'>Your account is not linked to any client company. Please contact the administrator.</div>";
    include 'dashboard_footer.php';
    exit;
}

// ── Handle Client Payment Receiving Submission ───────────────────────────────
ensure_invoice_history_schema($conn);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['submit_client_payment'], $_POST['invoice_id'])) {
    gfx_require_csrf(false, 'client_invoices.php');
    $inv_id     = intval($_POST['invoice_id']);
    $sub_amount = round(floatval($_POST['submitted_amount'] ?? 0), 2);
    $pay_method = trim($_POST['payment_method'] ?? 'Bank Transfer');
    $pay_ref    = trim($_POST['reference_note'] ?? '');

    if ($sub_amount <= 0) {
        echo "<script>alert('Please enter a valid payment amount greater than 0.'); window.location='client_invoices.php';</script>";
        exit;
    }

    // Verify invoice belongs to client and is payable
    $check = $conn->prepare("SELECT id, invoice_number, status, total_amount, amount_paid, amount_due, currency FROM invoices WHERE id = ? AND client_id = ? LIMIT 1");
    $check->bind_param("ii", $inv_id, $client_id);
    $check->execute();
    $inv_row_chk = $check->get_result()->fetch_assoc();
    $check->close();

    if ($inv_row_chk && !in_array($inv_row_chk['status'], ['paid', 'cancelled', 'draft'], true)) {
        $file_path = null;
        if (!empty($_FILES['proof_screenshot']['name']) && ($_FILES['proof_screenshot']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $up = gfx_handle_safe_upload(
                $_FILES['proof_screenshot'],
                ['jpg', 'jpeg', 'png', 'webp', 'pdf'],
                10 * 1024 * 1024,
                __DIR__ . '/uploads/payments/',
                'pay_' . $inv_id
            );
            if (!$up['ok']) {
                echo "<script>alert(" . json_encode($up['error']) . "); window.location='client_invoices.php';</script>";
                exit;
            }
            $file_path = 'uploads/payments/' . $up['filename'];
        } else {
            echo "<script>alert('Please attach your payment receipt or transfer screenshot.'); window.location='client_invoices.php';</script>";
            exit;
        }

        $curr_code = strtoupper(trim((string)($inv_row_chk['currency'] ?? 'PKR'))) ?: 'PKR';
        $max_due   = round((float)($inv_row_chk['amount_due'] ?? 0), 2);
        if ($max_due > 0 && $sub_amount > $max_due) {
            $sub_amount = $max_due;
        }

        // Insert pending payment submission
        $ins_sub = $conn->prepare("
            INSERT INTO invoice_payment_submissions
                (invoice_id, client_id, submitted_by, submitted_by_name, amount, currency, payment_method, reference_note, receipt_path, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')
        ");
        $ins_sub->bind_param("iiisdssss", $inv_id, $client_id, $user_id, $name, $sub_amount, $curr_code, $pay_method, $pay_ref, $file_path);
        if ($ins_sub->execute()) {
            $ins_sub->close();

            // Keep legacy payment_screenshot updated with latest pending proof
            $stmt_upd = $conn->prepare("UPDATE invoices SET payment_screenshot = ?, payment_uploaded_at = NOW() WHERE id = ?");
            $stmt_upd->bind_param("si", $file_path, $inv_id);
            $stmt_upd->execute();
            $stmt_upd->close();

            // Log submission in invoice_history
            $hist_desc = "Submitted payment of {$curr_code} " . number_format($sub_amount, 2) . " via {$pay_method} for admin verification.";
            if ($pay_ref !== '') {
                $hist_desc .= " Reference: {$pay_ref}.";
            }
            gfx_log_invoice_history($conn, $inv_id, [
                'event_type'         => 'proof_uploaded',
                'title'              => 'Payment Submitted for Approval',
                'description'        => $hist_desc,
                'amount_delta'       => 0.00,
                'amount_paid_after'  => (float)($inv_row_chk['amount_paid'] ?? 0),
                'amount_due_after'   => (float)($inv_row_chk['amount_due'] ?? 0),
                'total_amount_after' => (float)($inv_row_chk['total_amount'] ?? 0),
                'status_before'      => (string)($inv_row_chk['status'] ?? ''),
                'status_after'       => (string)($inv_row_chk['status'] ?? ''),
                'currency'           => $curr_code,
                'payment_method'     => $pay_method,
                'reference_note'     => $pay_ref,
                'attachment_path'    => $file_path,
                'actor_user_id'      => (int)$user_id,
                'actor_name'         => $name,
                'actor_role'         => $role,
                'is_client_visible'  => 1,
            ]);

            // Send notification to admins
            require_once __DIR__ . '/../core/task_email_helper.php';
            $admins = $conn->query("SELECT email FROM users WHERE (role IN ('super_admin', 'superadmin', 'admin', 'pm')) AND (status = 'active' OR status IS NULL)");
            $inv_num_safe = htmlspecialchars($inv_row_chk['invoice_number']);
            $subject = "Payment Submitted ({$curr_code} " . number_format($sub_amount, 2) . "): {$inv_row_chk['invoice_number']}";
            $heading = "New Client Payment Submission";
            $body = "<p>Client contact <strong>" . htmlspecialchars($name) . "</strong> has submitted a payment receiving for Invoice <strong>{$inv_num_safe}</strong>:</p>
                     <ul>
                        <li><strong>Amount:</strong> {$curr_code} " . number_format($sub_amount, 2) . "</li>
                        <li><strong>Method:</strong> " . htmlspecialchars($pay_method) . "</li>" .
                        ($pay_ref !== '' ? "<li><strong>Reference:</strong> " . htmlspecialchars($pay_ref) . "</li>" : "") .
                     "</ul>
                     <p>Approve this submission in the admin panel to automatically update the invoice balance.</p>";
            if ($admins) {
                while ($adm = $admins->fetch_assoc()) {
                    if (!empty($adm['email'])) {
                        sendClientEmail($adm['email'], $subject, $heading, $body, 0);
                    }
                }
            }
            echo "<script>alert('Payment details submitted! Once our team approves it, your invoice balance will update automatically.'); window.location='client_invoices.php';</script>";
            exit;
        }
    }
}

// Fetch invoices
$stmt = $conn->prepare("
    SELECT i.*, p.project_name 
    FROM invoices i
    LEFT JOIN projects p ON i.project_id = p.id
    WHERE i.client_id = ? AND i.status != 'draft'
    ORDER BY i.created_at DESC
");
$stmt->bind_param("i", $client_id);
$stmt->execute();
$invoices_list = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// Fetch client-visible history grouped by invoice + combined recent history + pending payment submissions
$history_by_invoice = [];
$recent_history = [];
$pending_by_invoice = [];
if (!empty($invoices_list)) {
    $inv_ids = array_map(static fn($r) => (int)$r['id'], $invoices_list);
    $pending_rows = gfx_get_pending_invoice_submissions($conn, $inv_ids);
    foreach ($pending_rows as $pr) {
        $pending_by_invoice[(int)$pr['invoice_id']][] = $pr;
    }
    $inv_num_map = [];
    foreach ($invoices_list as $r) {
        $inv_num_map[(int)$r['id']] = $r['invoice_number'];
    }
    $id_placeholders = implode(',', array_fill(0, count($inv_ids), '?'));
    $types = str_repeat('i', count($inv_ids));
    $h_stmt = $conn->prepare("SELECT * FROM invoice_history WHERE invoice_id IN ({$id_placeholders}) AND is_client_visible = 1 ORDER BY created_at DESC, id DESC");
    if ($h_stmt) {
        $h_stmt->bind_param($types, ...$inv_ids);
        $h_stmt->execute();
        $all_h = $h_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $h_stmt->close();
        foreach ($all_h as $hrow) {
            $iid = (int)$hrow['invoice_id'];
            $meta = gfx_invoice_history_meta((string)$hrow['event_type']);
            $hrow['invoice_number'] = $inv_num_map[$iid] ?? ('#' . $iid);
            $hrow['meta'] = $meta;
            $hrow['created_at_fmt'] = date('M d, Y · h:i A', strtotime($hrow['created_at']));
            $history_by_invoice[$iid][] = $hrow;
            if (count($recent_history) < 200) {
                $recent_history[] = $hrow;
            }
        }
    }
}
// Compute financial summary KPIs for client view
$inv_counts = ['all' => count($invoices_list), 'unpaid' => 0, 'overdue' => 0, 'paid' => 0];
$pending_sub_count = 0;
$currencies_seen = [];
foreach ($invoices_list as $inv_s) {
    $st = strtolower((string)($inv_s['status'] ?? ''));
    if ($st === 'paid') {
        $inv_counts['paid']++;
    } elseif ($st === 'overdue') {
        $inv_counts['overdue']++;
        $inv_counts['unpaid']++;
    } elseif ($st === 'sent') {
        $inv_counts['unpaid']++;
    }
    $c = strtoupper(trim((string)($inv_s['currency'] ?? 'PKR'))) ?: 'PKR';
    $currencies_seen[$c] = true;
    $pending_sub_count += count($pending_by_invoice[(int)$inv_s['id']] ?? []);
}

$use_pkr_conversion = count($currencies_seen) > 1;
$summary_currency = $use_pkr_conversion ? 'PKR' : (array_key_first($currencies_seen) ?: 'PKR');
$fx_rates = ($use_pkr_conversion && function_exists('gfx_get_pkr_rates'))
    ? (gfx_get_pkr_rates($conn)['rates'] ?? ['PKR' => 1.0])
    : ['PKR' => 1.0];

$sum_total_billed = 0.0;
$sum_total_paid   = 0.0;
$sum_total_due    = 0.0;
foreach ($invoices_list as $inv_s) {
    if (($inv_s['status'] ?? '') === 'cancelled') continue;
    $c = strtoupper(trim((string)($inv_s['currency'] ?? 'PKR'))) ?: 'PKR';
    $mult = $use_pkr_conversion ? (float)($fx_rates[$c] ?? 1.0) : 1.0;
    $sum_total_billed += (float)($inv_s['total_amount'] ?? 0) * $mult;
    $sum_total_paid   += (float)($inv_s['amount_paid'] ?? 0) * $mult;
    if (in_array($inv_s['status'], ['sent', 'overdue'], true)) {
        $sum_total_due += (float)($inv_s['amount_due'] ?? 0) * $mult;
    }
}
?>

<div class="height-100">
    <div class="projects-container">
        <!-- Page Header -->
        <div class="cm-page-head">
            <div>
                <h1><i class="fas fa-file-invoice-dollar" style="color:var(--cm-primary);"></i> Billing &amp; Invoices</h1>
                <p>Track balances, upload bank receipts, view payment history, and download invoice PDFs</p>
            </div>
        </div>

        <!-- Financial KPI Summary Strip -->
        <div class="cm-kpi-grid">
            <div class="cm-kpi-card <?= $sum_total_due > 0 ? 'is-danger' : 'is-success' ?>">
                <div class="cm-kpi-top">
                    <span class="cm-kpi-label">Balance Due</span>
                    <span class="cm-kpi-icon <?= $sum_total_due > 0 ? 'is-red' : 'is-green' ?>">
                        <i class="fas <?= $sum_total_due > 0 ? 'fa-exclamation-circle' : 'fa-check-circle' ?>"></i>
                    </span>
                </div>
                <div class="cm-kpi-value" style="color:<?= $sum_total_due > 0 ? 'var(--cm-danger)' : 'var(--cm-success)' ?>;">
                    <?= htmlspecialchars($summary_currency) ?> <?= number_format($sum_total_due, 0) ?>
                </div>
                <div class="cm-kpi-sub">
                    <?= $inv_counts['unpaid'] > 0 ? ($inv_counts['unpaid'] . ' unpaid' . ($inv_counts['overdue'] > 0 ? ' · ' . $inv_counts['overdue'] . ' overdue' : '')) : 'All invoices settled' ?>
                </div>
            </div>

            <div class="cm-kpi-card is-success">
                <div class="cm-kpi-top">
                    <span class="cm-kpi-label">Total Paid</span>
                    <span class="cm-kpi-icon is-green"><i class="fas fa-check-double"></i></span>
                </div>
                <div class="cm-kpi-value"><?= htmlspecialchars($summary_currency) ?> <?= number_format($sum_total_paid, 0) ?></div>
                <div class="cm-kpi-sub"><?= $inv_counts['paid'] ?> invoice<?= $inv_counts['paid'] === 1 ? '' : 's' ?> paid in full</div>
            </div>

            <div class="cm-kpi-card">
                <div class="cm-kpi-top">
                    <span class="cm-kpi-label">Total Billed</span>
                    <span class="cm-kpi-icon"><i class="fas fa-receipt"></i></span>
                </div>
                <div class="cm-kpi-value"><?= htmlspecialchars($summary_currency) ?> <?= number_format($sum_total_billed, 0) ?></div>
                <div class="cm-kpi-sub"><?= $inv_counts['all'] ?> total invoice<?= $inv_counts['all'] === 1 ? '' : 's' ?></div>
            </div>

            <div class="cm-kpi-card <?= $pending_sub_count > 0 ? 'is-warning' : '' ?>">
                <div class="cm-kpi-top">
                    <span class="cm-kpi-label">Pending Review</span>
                    <span class="cm-kpi-icon is-amber"><i class="fas fa-hourglass-half"></i></span>
                </div>
                <div class="cm-kpi-value"><?= $pending_sub_count ?></div>
                <div class="cm-kpi-sub"><?= $pending_sub_count > 0 ? 'Receipt' . ($pending_sub_count === 1 ? '' : 's') . ' awaiting approval' : 'No pending receipts' ?></div>
            </div>
        </div>

        <?php if (!empty($invoices_list)): ?>
        <!-- Filter Pills + Live Search -->
        <div class="cm-toolbar">
            <div class="cm-pills" role="tablist" aria-label="Filter invoices by status">
                <button type="button" class="cm-pill active" data-inv-filter="all" onclick="setClientInvoiceFilter('all', this)">
                    All <span class="cm-pill-count"><?= $inv_counts['all'] ?></span>
                </button>
                <button type="button" class="cm-pill" data-inv-filter="unpaid" onclick="setClientInvoiceFilter('unpaid', this)">
                    Unpaid <span class="cm-pill-count"><?= $inv_counts['unpaid'] ?></span>
                </button>
                <?php if ($inv_counts['overdue'] > 0): ?>
                <button type="button" class="cm-pill" data-inv-filter="overdue" onclick="setClientInvoiceFilter('overdue', this)">
                    Overdue <span class="cm-pill-count"><?= $inv_counts['overdue'] ?></span>
                </button>
                <?php endif; ?>
                <button type="button" class="cm-pill" data-inv-filter="paid" onclick="setClientInvoiceFilter('paid', this)">
                    Paid <span class="cm-pill-count"><?= $inv_counts['paid'] ?></span>
                </button>
            </div>
            <div class="cm-search-box">
                <i class="fas fa-search"></i>
                <input type="text" id="clientInvSearch" oninput="applyClientInvoiceFilters()" placeholder="Search invoice #, project...">
            </div>
        </div>
        <?php endif; ?>

        <!-- Mobile Native Invoice Cards (<= 767px) -->
        <div class="cm-mobile-only" style="margin-bottom: 20px;">
            <?php if (!empty($invoices_list)): ?>
                <div class="cm-inv-list" id="clientInvMobileList">
                    <?php foreach ($invoices_list as $inv):
                        $stRaw = strtolower((string)($inv['status'] ?? 'sent'));
                        $statusLabel = ucfirst($stRaw);
                        $badgeClass = $stRaw === 'paid' ? 'cm-badge--paid' : ($stRaw === 'overdue' ? 'cm-badge--overdue' : ($stRaw === 'cancelled' ? 'cm-badge--cancelled' : 'cm-badge--sent'));
                        $cardStateClass = $stRaw === 'paid' ? 'is-paid' : ($stRaw === 'overdue' ? 'is-overdue' : ($stRaw === 'sent' ? 'is-sent' : ''));
                        $hCount = count($history_by_invoice[(int)$inv['id']] ?? []);
                        $curCode = htmlspecialchars($inv['currency'] ?: 'PKR');
                        $pendList = $pending_by_invoice[(int)$inv['id']] ?? [];
                        $isPayable = in_array($stRaw, ['sent', 'overdue'], true) && (float)$inv['amount_due'] > 0;
                        $totalAmt = (float)($inv['total_amount'] ?? 0);
                        $paidAmt  = (float)($inv['amount_paid'] ?? 0);
                        $dueAmt   = (float)($inv['amount_due'] ?? 0);
                        $paidPct  = $totalAmt > 0 ? min(100, max(0, round(($paidAmt / $totalAmt) * 100))) : ($stRaw === 'paid' ? 100 : 0);
                        $searchStr = strtolower(trim(($inv['invoice_number'] ?? '') . ' ' . ($inv['project_name'] ?? 'General Agency Account') . ' ' . $stRaw . ' ' . $curCode));
                    ?>
                    <div class="cm-inv-card client-inv-item <?= $cardStateClass ?>" data-inv-status="<?= htmlspecialchars($stRaw) ?>" data-inv-search="<?= htmlspecialchars($searchStr, ENT_QUOTES, 'UTF-8') ?>">
                        <div class="cm-inv-head">
                            <div style="min-width:0;">
                                <div class="cm-inv-num"><?= htmlspecialchars($inv['invoice_number']) ?></div>
                                <div class="cm-inv-proj">
                                    <i class="fas fa-folder" style="font-size:11px;"></i>
                                    <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= htmlspecialchars($inv['project_name'] ?? 'General Agency Account') ?></span>
                                </div>
                            </div>
                            <span class="cm-badge <?= $badgeClass ?>"><?= $statusLabel ?></span>
                        </div>

                        <div class="cm-inv-amounts">
                            <div class="cm-inv-amt-col">
                                <span class="cm-inv-amt-lbl">Total</span>
                                <span class="cm-inv-amt-val"><?= $curCode ?> <?= number_format($totalAmt, 2) ?></span>
                            </div>
                            <div class="cm-inv-amt-col">
                                <span class="cm-inv-amt-lbl">Paid</span>
                                <span class="cm-inv-amt-val is-paid"><?= $curCode ?> <?= number_format($paidAmt, 2) ?></span>
                            </div>
                            <div class="cm-inv-amt-col">
                                <span class="cm-inv-amt-lbl">Due</span>
                                <span class="cm-inv-amt-val <?= $dueAmt > 0 ? 'is-due' : '' ?>"><?= $curCode ?> <?= number_format($dueAmt, 2) ?></span>
                            </div>
                        </div>

                        <div>
                            <div style="display:flex;justify-content:space-between;font-size:11.5px;color:var(--cm-muted);margin-bottom:5px;font-weight:600;">
                                <span>Payment Progress</span>
                                <span><?= $paidPct ?>%</span>
                            </div>
                            <div class="cm-progress-track">
                                <div class="cm-progress-fill <?= $paidPct >= 100 ? 'is-complete' : '' ?>" style="width:<?= $paidPct ?>%;"></div>
                            </div>
                        </div>

                        <div class="cm-inv-dates">
                            <span>Issued: <strong><?= date('M d, Y', strtotime($inv['issue_date'])) ?></strong></span>
                            <span>Due: <strong style="<?= $stRaw === 'overdue' ? 'color:var(--cm-danger);' : '' ?>"><?= date('M d, Y', strtotime($inv['due_date'])) ?></strong></span>
                        </div>

                        <?php if (!empty($pendList)): ?>
                            <?php foreach ($pendList as $ps): ?>
                            <div class="cm-pending-box">
                                <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                                    <strong style="color:var(--cm-warning);"><?= htmlspecialchars($ps['currency'] ?: $curCode) ?> <?= number_format((float)$ps['amount'], 2) ?></strong>
                                    <span class="cm-badge cm-badge--sent" style="font-size:10.5px;padding:2px 8px;">Pending Approval</span>
                                </div>
                                <div style="font-size:11.5px;color:var(--cm-muted);">
                                    <?= htmlspecialchars($ps['payment_method'] ?: 'Bank Transfer') ?> · <?= date('M d, Y', strtotime($ps['created_at'])) ?>
                                </div>
                                <?php if (!empty($ps['receipt_path'])): ?>
                                    <a href="<?= htmlspecialchars(gfx_safe_url($ps['receipt_path'])) ?>" target="_blank" style="color:var(--cm-primary);font-weight:700;font-size:12px;text-decoration:underline;margin-top:2px;display:inline-flex;align-items:center;gap:5px;">
                                        <i class="fas fa-paperclip"></i> View Uploaded Receipt
                                    </a>
                                <?php endif; ?>
                            </div>
                            <?php endforeach; ?>
                        <?php elseif (!empty($inv['payment_screenshot']) && !$isPayable): ?>
                            <div>
                                <a href="<?= htmlspecialchars(gfx_safe_url($inv['payment_screenshot'])) ?>" target="_blank" style="color:var(--cm-primary);font-weight:700;font-size:12.5px;text-decoration:underline;display:inline-flex;align-items:center;gap:6px;">
                                    <i class="fas fa-image"></i> View Payment Receipt
                                </a>
                            </div>
                        <?php endif; ?>

                        <div class="cm-inv-actions">
                            <?php if ($isPayable): ?>
                                <button type="button"
                                    onclick="openClientPaymentDrawer(<?= (int)$inv['id'] ?>, <?= htmlspecialchars(json_encode($inv['invoice_number']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($curCode), ENT_QUOTES, 'UTF-8') ?>, <?= json_encode($dueAmt) ?>)"
                                    class="cm-btn cm-btn--primary">
                                    <i class="fas fa-hand-holding-usd"></i> Submit Payment (<?= $curCode ?> <?= number_format($dueAmt, 0) ?>)
                                </button>
                            <?php endif; ?>
                            <div class="cm-inv-actions-row">
                                <button type="button"
                                    onclick="openClientInvoiceHistory(<?= (int)$inv['id'] ?>, <?= htmlspecialchars(json_encode($inv['invoice_number']), ENT_QUOTES, 'UTF-8') ?>)"
                                    class="cm-btn cm-btn--soft">
                                    <i class="fas fa-history"></i> History (<?= $hCount ?>)
                                </button>
                                <a href="generate_invoice_pdf.php?id=<?= (int)$inv['id'] ?>" target="_blank" class="cm-btn cm-btn--outline">
                                    <i class="fas fa-file-pdf" style="color:#dc2626;"></i> PDF
                                </a>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <div id="clientInvMobileEmpty" class="cm-card" style="display:none; text-align:center; padding:32px 16px; color:var(--cm-muted);">
                    <i class="fas fa-search" style="font-size:28px; opacity:0.45; margin-bottom:8px; display:block;"></i>
                    <p style="margin:0; font-size:14px;">No invoices match your filter or search.</p>
                </div>
            <?php else: ?>
                <div class="cm-card" style="text-align: center; color: var(--cm-muted); padding: 40px 20px;">
                    <i class="fas fa-file-invoice-dollar" style="font-size:40px; opacity:0.45; margin-bottom:12px; display:block;"></i>
                    <p style="margin:0;">No billing invoices are currently posted for your company.</p>
                </div>
            <?php endif; ?>
        </div>

        <!-- Desktop Invoices Table (>= 768px) -->
        <div class="cm-card cm-desktop-only" style="margin-bottom: 24px;">
            <?php if (!empty($invoices_list)): ?>
                <div style="overflow-x:auto;">
                    <table class="table" style="width: 100%; border-collapse: collapse; font-size: 14.5px; margin-bottom: 0;">
                        <thead>
                            <tr style="border-bottom: 2px solid var(--cm-border); text-align: left; color: var(--cm-text-2); font-weight:700;">
                                <th style="padding: 12px 10px;">Invoice #</th>
                                <th style="padding: 12px 10px;">Project</th>
                                <th style="padding: 12px 10px;">Issue / Due Date</th>
                                <th style="padding: 12px 10px;">Total / Paid / Due</th>
                                <th style="padding: 12px 10px;">Status</th>
                                <th style="padding: 12px 10px;">Payment Proof</th>
                                <th style="padding: 12px 10px; text-align: center;">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="clientInvDesktopBody">
                            <?php foreach ($invoices_list as $inv):
                                $stRaw = strtolower((string)($inv['status'] ?? 'sent'));
                                $statusLabel = ucfirst($stRaw);
                                $badgeClass = $stRaw === 'paid' ? 'cm-badge--paid' : ($stRaw === 'overdue' ? 'cm-badge--overdue' : ($stRaw === 'cancelled' ? 'cm-badge--cancelled' : 'cm-badge--sent'));
                                $hCount = count($history_by_invoice[(int)$inv['id']] ?? []);
                                $curCode = htmlspecialchars($inv['currency'] ?: 'PKR');
                                $searchStr = strtolower(trim(($inv['invoice_number'] ?? '') . ' ' . ($inv['project_name'] ?? 'General Agency Account') . ' ' . $stRaw . ' ' . $curCode));
                            ?>
                                <tr class="client-inv-row" data-inv-status="<?= htmlspecialchars($stRaw) ?>" data-inv-search="<?= htmlspecialchars($searchStr, ENT_QUOTES, 'UTF-8') ?>" style="border-bottom: 1px solid var(--cm-border-soft);">
                                    <td style="padding: 14px 10px; font-weight:700; color:var(--cm-text);"><?= htmlspecialchars($inv['invoice_number']) ?></td>
                                    <td style="padding: 14px 10px; color:var(--cm-text-2);"><?= htmlspecialchars($inv['project_name'] ?? 'General Agency Account') ?></td>
                                    <td style="padding: 14px 10px; font-size: 13px;">
                                        <div>Issued: <?= date('M d, Y', strtotime($inv['issue_date'])) ?></div>
                                        <div style="color:var(--cm-muted); margin-top:2px;">Due: <?= date('M d, Y', strtotime($inv['due_date'])) ?></div>
                                        <?php if ($stRaw === 'overdue'): ?>
                                            <div style="font-size:11px; color:var(--cm-danger); font-weight:600; margin-top:2px;">Overdue</div>
                                        <?php endif; ?>
                                    </td>
                                    <td style="padding: 14px 10px;">
                                        <div style="font-weight:700; color:var(--cm-text);"><?= $curCode ?> <?= number_format($inv['total_amount'], 2) ?></div>
                                        <div style="font-size:12px; color:var(--cm-success); margin-top:2px;">Paid: <?= $curCode ?> <?= number_format($inv['amount_paid'], 2) ?></div>
                                        <?php if ((float)$inv['amount_due'] > 0): ?>
                                            <div style="font-size:12px; color:var(--cm-danger); font-weight:600;">Due: <?= $curCode ?> <?= number_format($inv['amount_due'], 2) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td style="padding: 14px 10px;">
                                        <span class="cm-badge <?= $badgeClass ?>"><?= $statusLabel ?></span>
                                    </td>
                                    <td style="padding: 14px 10px;">
                                        <?php
                                        $pendList = $pending_by_invoice[(int)$inv['id']] ?? [];
                                        $isPayable = in_array($stRaw, ['sent', 'overdue'], true) && (float)$inv['amount_due'] > 0;
                                        ?>
                                        <div style="display:flex; flex-direction:column; gap:6px; align-items:flex-start;">
                                            <?php foreach ($pendList as $ps): ?>
                                                <div class="cm-pending-box" style="padding:6px 9px; font-size:12px; width:100%; max-width:230px;">
                                                    <div style="display:flex; justify-content:space-between; align-items:center; gap:6px;">
                                                        <strong style="color:var(--cm-warning);"><?= htmlspecialchars($ps['currency'] ?: $curCode) ?> <?= number_format((float)$ps['amount'], 2) ?></strong>
                                                        <span class="cm-badge cm-badge--sent" style="font-size:10px; padding:1px 6px;">Pending</span>
                                                    </div>
                                                    <div style="font-size:11px; color:var(--cm-muted); margin-top:2px;">
                                                        <?= htmlspecialchars($ps['payment_method'] ?: 'Bank Transfer') ?> · <?= date('M d', strtotime($ps['created_at'])) ?>
                                                    </div>
                                                    <?php if (!empty($ps['receipt_path'])): ?>
                                                        <a href="<?= htmlspecialchars(gfx_safe_url($ps['receipt_path'])) ?>" target="_blank" style="color:var(--cm-primary); font-weight:700; font-size:11px; text-decoration:underline; display:inline-block; margin-top:3px;">
                                                            <i class="fas fa-paperclip"></i> View Receipt
                                                        </a>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endforeach; ?>

                                            <?php if ($isPayable): ?>
                                                <button type="button"
                                                    onclick="openClientPaymentDrawer(<?= (int)$inv['id'] ?>, <?= htmlspecialchars(json_encode($inv['invoice_number']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($curCode), ENT_QUOTES, 'UTF-8') ?>, <?= json_encode((float)$inv['amount_due']) ?>)"
                                                    class="btn btn-sm"
                                                    style="font-size:12px; padding:6px 12px; background:#024442; color:#fff; border:none; border-radius:6px; font-weight:700; cursor:pointer; display:inline-flex; align-items:center; gap:6px;">
                                                    <i class="fas fa-hand-holding-usd"></i> Submit Payment
                                                </button>
                                            <?php elseif (empty($pendList) && !empty($inv['payment_screenshot'])): ?>
                                                <a href="<?= htmlspecialchars(gfx_safe_url($inv['payment_screenshot'])) ?>" target="_blank" style="color:var(--cm-primary); font-weight:700; font-size:12px; text-decoration:underline;">
                                                    <i class="fas fa-image"></i> View Receipt
                                                </a>
                                            <?php elseif (empty($pendList)): ?>
                                                <span style="color:var(--cm-muted); font-style:italic; font-size:12.5px;"><?= $stRaw === 'paid' ? 'Paid in full' : 'Closed' ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td style="padding: 14px 10px; text-align: center;">
                                        <div style="display:inline-flex; gap:6px; flex-wrap:wrap; justify-content:center;">
                                            <button type="button" onclick="openClientInvoiceHistory(<?= (int)$inv['id'] ?>, <?= htmlspecialchars(json_encode($inv['invoice_number']), ENT_QUOTES, 'UTF-8') ?>)" class="btn btn-secondary btn-sm" style="font-size:12px; padding:6px 10px; border-radius:6px; font-weight:700; color:#024442; border:1px solid #024442; background:#f0f9f8; cursor:pointer;">
                                                <i class="fas fa-history"></i> History (<?= $hCount ?>)
                                            </button>
                                            <a href="generate_invoice_pdf.php?id=<?= (int)$inv['id'] ?>" target="_blank" class="btn btn-secondary btn-sm" style="font-size:12px; padding:6px 10px; border-radius:6px; font-weight:700; color:#334155; border:1px solid #cbd5e1; background:#f8fafc; text-decoration:none;">
                                                <i class="fas fa-file-pdf" style="color:#dc2626;"></i> PDF
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div id="clientInvDesktopEmpty" style="display:none; text-align:center; padding:30px 16px; color:var(--cm-muted);">
                    <i class="fas fa-search" style="font-size:26px; opacity:0.45; margin-bottom:8px; display:block;"></i>
                    <p style="margin:0; font-size:13.5px;">No invoices match your filter or search.</p>
                </div>
            <?php else: ?>
                <div style="text-align: center; color: var(--cm-muted); padding: 40px;">
                    <i class="fas fa-file-invoice-dollar" style="font-size:40px; opacity:0.45; margin-bottom:12px; display:block;"></i>
                    <p>No billing invoices are currently posted for your company.</p>
                </div>
            <?php endif; ?>
        </div>

        <!-- Invoice & Payment History Timeline (All Client Invoices) -->
        <div class="cm-card">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:14px; border-bottom:1px solid var(--cm-border-soft); padding-bottom:16px; margin-bottom:18px;">
                <div>
                    <h2 style="margin:0; font-size:17px; font-weight:700; color:var(--cm-text); display:flex; align-items:center; gap:8px;">
                        <i class="fas fa-history" style="color:var(--cm-primary);"></i> Invoice &amp; Payment History
                        <span id="histCountBadge" style="background:var(--cm-surface-2); color:var(--cm-text-2); font-size:12px; padding:2px 9px; border-radius:10px; font-weight:700; border:1px solid var(--cm-border);"><?= count($recent_history) ?></span>
                    </h2>
                    <p style="margin:3px 0 0; font-size:13px; color:var(--cm-muted);">Automatic log of invoice updates, payment receipts, and balance changes</p>
                </div>
                <?php if (!empty($recent_history)): ?>
                <div class="cm-hist-filters" style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                    <div style="position:relative;">
                        <i class="fas fa-search" style="position:absolute; left:11px; top:50%; transform:translateY(-50%); color:var(--cm-muted); font-size:12.5px; pointer-events:none;"></i>
                        <input type="text" id="histSearchInput" oninput="filterClientHistory()" placeholder="Search invoice, amount, note..." style="padding:8px 12px 8px 32px; border:1px solid var(--cm-border); border-radius:8px; font-size:13px; color:var(--cm-text); background:var(--cm-surface); min-width:210px; outline:none;">
                    </div>
                    <select id="histInvoiceFilter" onchange="filterClientHistory()" style="padding:8px 12px; border:1px solid var(--cm-border); border-radius:8px; font-size:13px; color:var(--cm-text); background:var(--cm-surface); min-width:170px;">
                        <option value="all">All Invoices</option>
                        <?php foreach ($invoices_list as $invOpt): ?>
                            <option value="<?= (int)$invOpt['id'] ?>"><?= htmlspecialchars($invOpt['invoice_number']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
            </div>
            <?php if (!empty($recent_history)): ?>
                <div id="clientHistoryList" style="display:flex; flex-direction:column; gap:14px;">
                    <?php foreach ($recent_history as $rh):
                        $m = $rh['meta'];
                        $hCur = htmlspecialchars($rh['currency'] ?: 'PKR');
                        $delta = (float)($rh['amount_delta'] ?? 0);
                        $searchBlob = strtolower(
                            ($rh['invoice_number'] ?? '') . ' ' .
                            ($rh['title'] ?? '') . ' ' .
                            ($rh['description'] ?? '') . ' ' .
                            ($rh['payment_method'] ?? '') . ' ' .
                            ($m['label'] ?? '') . ' ' .
                            ($rh['created_at_fmt'] ?? '') . ' ' .
                            ($delta > 0 ? number_format($delta, 2) : '')
                        );
                    ?>
                    <div class="client-history-row" data-invoice-id="<?= (int)$rh['invoice_id'] ?>" data-search="<?= htmlspecialchars($searchBlob, ENT_QUOTES, 'UTF-8') ?>" style="display:flex; gap:12px; padding-bottom:14px; border-bottom:1px solid var(--cm-border-soft);">
                        <div style="width:36px; height:36px; border-radius:10px; background:<?= $m['bg'] ?>; color:<?= $m['color'] ?>; display:flex; align-items:center; justify-content:center; flex-shrink:0; font-size:15px;">
                            <i class="<?= $m['icon'] ?>"></i>
                        </div>
                        <div style="flex:1; min-width:0;">
                            <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:8px; flex-wrap:wrap;">
                                <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                    <span style="font-weight:700; color:var(--cm-primary); font-size:12.5px; background:var(--cm-primary-soft); padding:2px 8px; border-radius:6px;"><?= htmlspecialchars($rh['invoice_number']) ?></span>
                                    <span style="font-weight:700; color:var(--cm-text); font-size:14px;"><?= htmlspecialchars($rh['title']) ?></span>
                                    <span style="font-size:11px; font-weight:700; padding:2px 8px; border-radius:10px; background:<?= $m['bg'] ?>; color:<?= $m['color'] ?>;"><?= $m['label'] ?></span>
                                    <?php if ($delta > 0): ?>
                                        <span style="font-weight:800; font-size:13px; color:var(--cm-success); font-family:'Courier New',monospace;">+ <?= $hCur ?> <?= number_format($delta, 2) ?></span>
                                    <?php elseif ($delta < 0): ?>
                                        <span style="font-weight:800; font-size:13px; color:var(--cm-warning); font-family:'Courier New',monospace;"><?= $hCur ?> <?= number_format($delta, 2) ?></span>
                                    <?php endif; ?>
                                </div>
                                <span style="font-size:11.5px; color:var(--cm-muted); white-space:nowrap;"><?= htmlspecialchars($rh['created_at_fmt']) ?></span>
                            </div>
                            <?php if (!empty($rh['description'])): ?>
                                <div style="font-size:13px; color:var(--cm-text-2); margin-top:4px; line-height:1.55;"><?= nl2br(htmlspecialchars($rh['description'])) ?></div>
                            <?php endif; ?>
                            <div style="display:flex; flex-wrap:wrap; gap:10px; margin-top:6px; font-size:12px; color:var(--cm-muted);">
                                <?php if (!empty($rh['payment_method'])): ?>
                                    <span><i class="fas fa-credit-card"></i> <?= htmlspecialchars($rh['payment_method']) ?></span>
                                <?php endif; ?>
                                <?php if ($rh['amount_paid_after'] !== null && $rh['amount_due_after'] !== null): ?>
                                    <span>Paid: <strong><?= $hCur ?> <?= number_format((float)$rh['amount_paid_after'], 2) ?></strong> · Due: <strong><?= $hCur ?> <?= number_format((float)$rh['amount_due_after'], 2) ?></strong></span>
                                <?php endif; ?>
                                <?php if (!empty($rh['attachment_path'])): ?>
                                    <a href="<?= htmlspecialchars(gfx_safe_url($rh['attachment_path'])) ?>" target="_blank" style="color:var(--cm-primary); font-weight:700; text-decoration:underline;"><i class="fas fa-paperclip"></i> View Receipt</a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <div id="histNoMatch" style="display:none; text-align:center; padding:30px 16px; color:var(--cm-muted);">
                    <i class="fas fa-search" style="font-size:26px; opacity:0.45; margin-bottom:8px; display:block;"></i>
                    <p style="margin:0; font-size:13.5px;">No history entries match your current search or invoice filter.</p>
                </div>
            <?php else: ?>
                <div style="text-align:center; padding:28px; color:var(--cm-muted);">
                    <i class="fas fa-history" style="font-size:30px; opacity:0.45; margin-bottom:8px; display:block;"></i>
                    <p style="margin:0; font-size:13.5px;">No invoice history recorded yet. Updates and payment receivings will appear here automatically.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
const clientInvoiceHistoryData = <?= json_encode($history_by_invoice, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
let activeClientInvStatus = 'all';
let activeDrawerDueAmount = 0;

function setClientInvoiceFilter(status, btn) {
    activeClientInvStatus = status;
    document.querySelectorAll('.cm-pill[data-inv-filter]').forEach(function(el) {
        el.classList.toggle('active', el === btn);
    });
    applyClientInvoiceFilters();
}

function applyClientInvoiceFilters() {
    const q = (document.getElementById('clientInvSearch')?.value || '').trim().toLowerCase();
    const matchesStatus = function(st) {
        if (activeClientInvStatus === 'all') return true;
        if (activeClientInvStatus === 'unpaid') return (st === 'sent' || st === 'overdue');
        return st === activeClientInvStatus;
    };

    let mobileVisible = 0;
    document.querySelectorAll('#clientInvMobileList .client-inv-item').forEach(function(card) {
        const st = card.getAttribute('data-inv-status') || '';
        const txt = card.getAttribute('data-inv-search') || '';
        const show = matchesStatus(st) && (q === '' || txt.indexOf(q) !== -1);
        card.style.display = show ? 'flex' : 'none';
        if (show) mobileVisible++;
    });
    const mEmpty = document.getElementById('clientInvMobileEmpty');
    if (mEmpty) mEmpty.style.display = (mobileVisible === 0) ? 'block' : 'none';

    let desktopVisible = 0;
    document.querySelectorAll('#clientInvDesktopBody .client-inv-row').forEach(function(row) {
        const st = row.getAttribute('data-inv-status') || '';
        const txt = row.getAttribute('data-inv-search') || '';
        const show = matchesStatus(st) && (q === '' || txt.indexOf(q) !== -1);
        row.style.display = show ? '' : 'none';
        if (show) desktopVisible++;
    });
    const dEmpty = document.getElementById('clientInvDesktopEmpty');
    if (dEmpty) dEmpty.style.display = (desktopVisible === 0) ? 'block' : 'none';
}

function escapeHtmlInv(str) {
    const d = document.createElement('div');
    d.textContent = str == null ? '' : String(str);
    return d.innerHTML;
}

function openClientInvoiceHistory(invId, invNumber) {
    document.getElementById('histModalTitle').textContent = 'History — ' + invNumber;
    const container = document.getElementById('histModalBody');
    const items = clientInvoiceHistoryData[invId] || [];
    if (!items.length) {
        container.innerHTML = '<div style="text-align:center;padding:40px 20px;color:var(--cm-muted);"><i class="fas fa-history" style="font-size:32px;opacity:0.45;margin-bottom:10px;display:block;"></i><div style="font-size:14px;">No history entries recorded for this invoice yet.</div></div>';
    } else {
        let html = '<div style="display:flex;flex-direction:column;gap:12px;">';
        items.forEach(function(item) {
            const meta = item.meta || {icon:'fas fa-edit', color:'#475569', bg:'#f1f5f9', label:'Updated'};
            const cur = escapeHtmlInv(item.currency || 'PKR');
            const delta = parseFloat(item.amount_delta || 0);
            let deltaHtml = '';
            if (delta > 0) {
                deltaHtml = '<span style="font-weight:800;font-size:12.5px;color:#16a34a;font-family:monospace;">+ ' + cur + ' ' + delta.toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2}) + '</span>';
            } else if (delta < 0) {
                deltaHtml = '<span style="font-weight:800;font-size:12.5px;color:#d97706;font-family:monospace;">' + cur + ' ' + delta.toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2}) + '</span>';
            }
            let balHtml = '';
            if (item.amount_paid_after !== null && item.amount_due_after !== null) {
                balHtml = '<span>Paid: <strong>' + cur + ' ' + parseFloat(item.amount_paid_after).toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2}) + '</strong> · Due: <strong>' + cur + ' ' + parseFloat(item.amount_due_after).toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2}) + '</strong></span>';
            }
            let attHtml = '';
            if (item.attachment_path) {
                attHtml = '<a href="' + escapeHtmlInv(item.attachment_path) + '" target="_blank" style="color:var(--cm-primary);font-weight:700;text-decoration:underline;"><i class="fas fa-paperclip"></i> View Receipt</a>';
            }
            html += '<div style="display:flex;gap:12px;padding:14px;background:var(--cm-surface-2);border:1px solid var(--cm-border);border-radius:10px;">'
                + '<div style="width:36px;height:36px;border-radius:10px;background:' + meta.bg + ';color:' + meta.color + ';display:flex;align-items:center;justify-content:center;flex-shrink:0;font-size:14px;"><i class="' + meta.icon + '"></i></div>'
                + '<div style="flex:1;min-width:0;">'
                + '<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px;flex-wrap:wrap;">'
                + '<div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;"><strong style="color:var(--cm-text);font-size:13.5px;">' + escapeHtmlInv(item.title) + '</strong>'
                + '<span style="font-size:10.5px;font-weight:700;padding:2px 8px;border-radius:10px;background:' + meta.bg + ';color:' + meta.color + ';">' + escapeHtmlInv(meta.label) + '</span>' + deltaHtml + '</div>'
                + '<span style="font-size:11.5px;color:var(--cm-muted);white-space:nowrap;">' + escapeHtmlInv(item.created_at_fmt) + '</span>'
                + '</div>'
                + (item.description ? '<div style="font-size:13px;color:var(--cm-text-2);margin-top:6px;line-height:1.55;">' + escapeHtmlInv(item.description) + '</div>' : '')
                + '<div style="display:flex;flex-wrap:wrap;gap:10px;margin-top:8px;font-size:12px;color:var(--cm-muted);">' + balHtml + attHtml + '</div>'
                + '</div></div>';
        });
        html += '</div>';
        container.innerHTML = html;
    }
    document.getElementById('invoiceHistoryModal').style.display = 'flex';
}
function closeClientInvoiceHistory() {
    document.getElementById('invoiceHistoryModal').style.display = 'none';
}

function filterClientHistory() {
    const q = (document.getElementById('histSearchInput')?.value || '').trim().toLowerCase();
    const invFilter = document.getElementById('histInvoiceFilter')?.value || 'all';
    const rows = document.querySelectorAll('#clientHistoryList .client-history-row');
    let visibleCount = 0;
    rows.forEach(function(row) {
        const rowInv = row.getAttribute('data-invoice-id') || '';
        const rowText = row.getAttribute('data-search') || '';
        const matchInv = (invFilter === 'all' || rowInv === invFilter);
        const matchText = (q === '' || rowText.indexOf(q) !== -1);
        if (matchInv && matchText) {
            row.style.display = 'flex';
            visibleCount++;
        } else {
            row.style.display = 'none';
        }
    });
    const badge = document.getElementById('histCountBadge');
    if (badge) badge.textContent = String(visibleCount);
    const emptyEl = document.getElementById('histNoMatch');
    if (emptyEl) emptyEl.style.display = (visibleCount === 0) ? 'block' : 'none';
}

function showScreenshot(src) {
    document.getElementById('screenshotImg').style.display = 'none';
    document.getElementById('screenshotSpinner').style.display = 'flex';
    document.getElementById('screenshotImg').src = src;
    document.getElementById('screenshotModal').style.display = 'flex';
}
function closeScreenshotModal() {
    document.getElementById('screenshotModal').style.display = 'none';
}

function setQuickPaymentAmount(ratio) {
    if (activeDrawerDueAmount <= 0) return;
    const amtInput = document.getElementById('cpAmountInput');
    if (amtInput) {
        amtInput.value = (activeDrawerDueAmount * ratio).toFixed(2);
    }
}

function onPaymentReceiptSelected(input) {
    const zone = document.getElementById('cpUploadZone');
    const lbl  = document.getElementById('cpUploadLabel');
    if (input.files && input.files.length > 0) {
        const f = input.files[0];
        const mb = (f.size / (1024 * 1024)).toFixed(2);
        if (zone) zone.classList.add('has-file');
        if (lbl) lbl.innerHTML = '<strong style="color:var(--cm-primary);">' + escapeHtmlInv(f.name) + '</strong> <span style="color:var(--cm-muted);">(' + mb + ' MB)</span>';
    } else {
        if (zone) zone.classList.remove('has-file');
        if (lbl) lbl.innerHTML = '<strong>Tap to upload receipt</strong> or take a photo';
    }
}

function openClientPaymentDrawer(invId, invNumber, currency, amountDue) {
    activeDrawerDueAmount = Number(amountDue) || 0;
    document.getElementById('cpInvId').value = invId;
    document.getElementById('cpInvNum').textContent = invNumber;
    document.getElementById('cpCurrLabel').textContent = currency;
    document.getElementById('cpDueBanner').textContent = currency + ' ' + activeDrawerDueAmount.toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2});
    const amtInput = document.getElementById('cpAmountInput');
    amtInput.max = activeDrawerDueAmount.toFixed(2);
    amtInput.value = activeDrawerDueAmount.toFixed(2);
    const fileInput = document.getElementById('cpReceiptFile');
    if (fileInput) {
        fileInput.value = '';
        onPaymentReceiptSelected(fileInput);
    }
    const overlay = document.getElementById('clientPaymentDrawerOverlay');
    overlay.style.display = 'block';
    requestAnimationFrame(function() {
        overlay.classList.add('is-open');
    });
    document.body.style.overflow = 'hidden';
}

function closeClientPaymentDrawer() {
    const overlay = document.getElementById('clientPaymentDrawerOverlay');
    overlay.classList.remove('is-open');
    document.body.style.overflow = '';
    setTimeout(function() {
        overlay.style.display = 'none';
    }, 260);
}
</script>

<!-- Client Submit Payment Drawer (Slide-Over on Desktop, Native Bottom Sheet on Mobile) -->
<div id="clientPaymentDrawerOverlay" class="cm-sheet-overlay" onclick="if(event.target===this)closeClientPaymentDrawer()">
    <div id="clientPaymentDrawer" class="cm-sheet-panel">
        <div class="cm-sheet-handle"></div>
        <div style="display:flex;justify-content:space-between;align-items:center;padding:16px 20px;border-bottom:1px solid var(--cm-border);flex-shrink:0;">
            <div>
                <h4 style="margin:0;color:var(--cm-text);font-size:17px;font-weight:800;display:flex;align-items:center;gap:8px;">
                    <i class="fas fa-hand-holding-usd" style="color:var(--cm-primary);"></i> Submit Payment
                </h4>
                <div style="font-size:12.5px;color:var(--cm-muted);margin-top:2px;">Invoice <strong id="cpInvNum" style="color:var(--cm-primary);"></strong></div>
            </div>
            <button type="button" onclick="closeClientPaymentDrawer()" aria-label="Close" style="background:var(--cm-surface-2);border:1px solid var(--cm-border);border-radius:50%;width:36px;height:36px;font-size:22px;cursor:pointer;color:var(--cm-muted);line-height:1;display:flex;align-items:center;justify-content:center;">&times;</button>
        </div>
        <form method="POST" action="client_invoices.php" enctype="multipart/form-data" style="display:flex;flex-direction:column;flex:1;overflow:hidden;">
            <?= gfx_csrf_field() ?>
            <input type="hidden" name="submit_client_payment" value="1">
            <input type="hidden" name="invoice_id" id="cpInvId" value="">
            <div style="padding:18px 20px;overflow-y:auto;flex:1;-webkit-overflow-scrolling:touch;">
                <div style="background:var(--cm-danger-bg);border:1px solid rgba(220,38,38,0.22);border-radius:12px;padding:12px 16px;margin-bottom:16px;display:flex;justify-content:space-between;align-items:center;gap:10px;">
                    <span style="font-size:13px;color:var(--cm-text-2);font-weight:600;">Remaining Balance</span>
                    <strong id="cpDueBanner" style="font-size:16px;color:var(--cm-danger);font-variant-numeric:tabular-nums;"></strong>
                </div>

                <div class="form-group" style="margin-bottom:16px;">
                    <label style="display:block;font-size:13px;font-weight:700;color:var(--cm-text-2);margin-bottom:6px;">Amount Sent (<span id="cpCurrLabel">PKR</span>) <span style="color:var(--cm-danger);">*</span></label>
                    <input type="number" name="submitted_amount" id="cpAmountInput" step="0.01" min="0.01" inputmode="decimal" required style="width:100%;padding:12px 14px;border:1px solid var(--cm-border);border-radius:10px;font-size:16px;font-weight:800;background:var(--cm-surface);color:var(--cm-text);">
                    <div class="cm-quick-amounts">
                        <button type="button" class="cm-quick-amt-btn" onclick="setQuickPaymentAmount(1)">Pay Full Due (100%)</button>
                        <button type="button" class="cm-quick-amt-btn" onclick="setQuickPaymentAmount(0.5)">Pay Half (50%)</button>
                    </div>
                </div>

                <div class="form-group" style="margin-bottom:16px;">
                    <label style="display:block;font-size:13px;font-weight:700;color:var(--cm-text-2);margin-bottom:6px;">Payment Method</label>
                    <select name="payment_method" style="width:100%;padding:12px 14px;border:1px solid var(--cm-border);border-radius:10px;font-size:15px;background:var(--cm-surface);color:var(--cm-text);">
                        <option value="Bank Transfer">Bank Transfer</option>
                        <option value="JazzCash / EasyPaisa">JazzCash / EasyPaisa</option>
                        <option value="Online / Card">Online / Card</option>
                        <option value="Cash">Cash</option>
                        <option value="Cheque">Cheque</option>
                        <option value="Other">Other</option>
                    </select>
                </div>

                <div class="form-group" style="margin-bottom:16px;">
                    <label style="display:block;font-size:13px;font-weight:700;color:var(--cm-text-2);margin-bottom:6px;">Transaction ID / Note (Optional)</label>
                    <input type="text" name="reference_note" placeholder="e.g., Bank Ref #, Installment 1..." style="width:100%;padding:12px 14px;border:1px solid var(--cm-border);border-radius:10px;font-size:15px;background:var(--cm-surface);color:var(--cm-text);">
                </div>

                <div class="form-group" style="margin-bottom:8px;">
                    <label style="display:block;font-size:13px;font-weight:700;color:var(--cm-text-2);margin-bottom:6px;">Payment Receipt / Screenshot <span style="color:var(--cm-danger);">*</span></label>
                    <div class="cm-upload-zone" id="cpUploadZone">
                        <i class="fas fa-cloud-upload-alt" style="font-size:24px;color:var(--cm-primary);"></i>
                        <div id="cpUploadLabel" style="font-size:13.5px;color:var(--cm-text);"><strong>Tap to upload receipt</strong> or take a photo</div>
                        <small style="color:var(--cm-muted);font-size:11.5px;">JPG, PNG, WEBP, or PDF (max 10 MB)</small>
                        <input type="file" id="cpReceiptFile" name="proof_screenshot" accept=".jpg,.jpeg,.png,.webp,.pdf" required onchange="onPaymentReceiptSelected(this)">
                    </div>
                </div>
            </div>
            <div style="padding:14px 20px;border-top:1px solid var(--cm-border);background:var(--cm-surface-2);display:flex;gap:10px;flex-shrink:0;">
                <button type="button" onclick="closeClientPaymentDrawer()" class="cm-btn cm-btn--outline" style="flex:0 0 auto;width:auto;padding:10px 18px;">Cancel</button>
                <button type="submit" class="cm-btn cm-btn--primary" style="flex:1;">
                    <i class="fas fa-paper-plane"></i> Submit for Approval
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Invoice History Modal -->
<div id="invoiceHistoryModal" class="modal-overlay" onclick="if(event.target===this)closeClientInvoiceHistory()" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.55);z-index:9999;align-items:center;justify-content:center;padding:20px;">
    <div class="modal-content" style="background:var(--cm-surface);border-radius:16px;max-width:660px;width:100%;max-height:84vh;display:flex;flex-direction:column;padding:0;overflow:hidden;box-shadow:0 20px 50px rgba(0,0,0,0.22);">
        <div class="cm-sheet-handle"></div>
        <div style="display:flex;justify-content:space-between;align-items:center;padding:16px 20px;border-bottom:1px solid var(--cm-border);flex-shrink:0;">
            <h4 style="margin:0;color:var(--cm-text);font-size:16.5px;font-weight:800;display:flex;align-items:center;gap:8px;"><i class="fas fa-history" style="color:var(--cm-primary);"></i> <span id="histModalTitle">Invoice History</span></h4>
            <button type="button" onclick="closeClientInvoiceHistory()" aria-label="Close" style="background:var(--cm-surface-2);border:1px solid var(--cm-border);border-radius:50%;width:34px;height:34px;font-size:20px;font-weight:600;cursor:pointer;color:var(--cm-muted);line-height:1;display:flex;align-items:center;justify-content:center;">&times;</button>
        </div>
        <div id="histModalBody" style="overflow-y:auto;padding:16px 20px;flex:1;-webkit-overflow-scrolling:touch;"></div>
        <div style="padding:12px 20px;border-top:1px solid var(--cm-border);background:var(--cm-surface-2);display:flex;justify-content:flex-end;flex-shrink:0;">
            <button type="button" onclick="closeClientInvoiceHistory()" class="cm-btn cm-btn--outline" style="width:auto;min-height:40px;padding:8px 20px;">Close</button>
        </div>
    </div>
</div>

<!-- Screenshot Preview Modal -->
<div id="screenshotModal" class="modal-overlay" onclick="if(event.target===this)closeScreenshotModal()" style="display:none;">
    <div class="modal-content" style="padding:20px;background:var(--cm-surface);">
        <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid var(--cm-border); padding-bottom:8px; margin-bottom:12px;">
            <h4 style="margin:0; color:var(--cm-text);"><i class="fas fa-image"></i> Payment Proof Screenshot</h4>
            <span style="font-size:24px; font-weight:bold; cursor:pointer; color:var(--cm-muted);" onclick="closeScreenshotModal()">&times;</span>
        </div>
        <div style="text-align:center; position:relative; min-height:150px; display:flex; align-items:center; justify-content:center;">
            <div id="screenshotSpinner" style="display:flex; align-items:center; justify-content:center; position:absolute; left:0; right:0; top:0; bottom:0;">
                <i class="fas fa-spinner fa-spin" style="font-size: 32px; color: var(--cm-primary);"></i>
            </div>
            <img id="screenshotImg" src="" alt="Screenshot Proof" style="max-width:100%; max-height:450px; object-fit:contain; border-radius:6px; border:1px solid var(--cm-border); display:none;" onload="document.getElementById('screenshotSpinner').style.display='none'; this.style.display='inline-block';">
        </div>
    </div>
</div>

<?php include 'dashboard_footer.php'; ?>
