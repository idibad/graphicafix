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
?>

<div class="height-100">
    <div class="projects-container">
        <!-- Page Header -->
        <div class="page-header">
            <div class="page-title-section">
                <h1>Billing & Invoices</h1>
                <p>View your billing history, track every payment receiving &amp; update, upload bank receipts, and download PDFs</p>
            </div>
        </div>

        <!-- Invoices List -->
        <div class="card" style="padding: 24px; border-radius: 12px; border: 1px solid #e2e8f0; background: white; margin-bottom: 24px;">
            <?php if (!empty($invoices_list)): ?>
                <div style="overflow-x:auto;">
                    <table class="table" style="width: 100%; border-collapse: collapse; font-size: 14.5px;">
                        <thead>
                            <tr style="border-bottom: 2px solid #e2e8f0; text-align: left; color: #475569; font-weight:700;">
                                <th style="padding: 12px 10px;">Invoice #</th>
                                <th style="padding: 12px 10px;">Project</th>
                                <th style="padding: 12px 10px;">Issue / Due Date</th>
                                <th style="padding: 12px 10px;">Total / Paid / Due</th>
                                <th style="padding: 12px 10px;">Status</th>
                                <th style="padding: 12px 10px;">Payment Proof</th>
                                <th style="padding: 12px 10px; text-align: center;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($invoices_list as $inv):
                                $statusLabel = ucfirst($inv['status']);
                                $statusStyle = ($inv['status'] === 'paid' ? 'background:#ecfdf5;color:#10b981;' : ($inv['status'] === 'overdue' ? 'background:#fef2f2;color:#ef4444;' : ($inv['status'] === 'cancelled' ? 'background:#f1f5f9;color:#64748b;' : 'background:#fef3c7;color:#d97706;')));
                                $hCount = count($history_by_invoice[(int)$inv['id']] ?? []);
                                $curCode = htmlspecialchars($inv['currency'] ?: 'PKR');
                            ?>
                                <tr style="border-bottom: 1px solid #f1f5f9;">
                                    <td style="padding: 14px 10px; font-weight:700; color:#1e293b;"><?= htmlspecialchars($inv['invoice_number']) ?></td>
                                    <td style="padding: 14px 10px; color:#475569;"><?= htmlspecialchars($inv['project_name'] ?? 'General Agency Account') ?></td>
                                    <td style="padding: 14px 10px; font-size: 13px;">
                                        <div>Issued: <?= date('M d, Y', strtotime($inv['issue_date'])) ?></div>
                                        <div style="color:#64748b; margin-top:2px;">Due: <?= date('M d, Y', strtotime($inv['due_date'])) ?></div>
                                        <?php if ($inv['status'] === 'overdue'): ?>
                                            <div style="font-size:11px; color:#ef4444; font-weight:600; margin-top:2px;">Overdue</div>
                                        <?php endif; ?>
                                    </td>
                                    <td style="padding: 14px 10px;">
                                        <div style="font-weight:700; color:#1e293b;"><?= $curCode ?> <?= number_format($inv['total_amount'], 2) ?></div>
                                        <div style="font-size:12px; color:#16a34a; margin-top:2px;">Paid: <?= $curCode ?> <?= number_format($inv['amount_paid'], 2) ?></div>
                                        <?php if ((float)$inv['amount_due'] > 0): ?>
                                            <div style="font-size:12px; color:#dc2626; font-weight:600;">Due: <?= $curCode ?> <?= number_format($inv['amount_due'], 2) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td style="padding: 14px 10px;">
                                        <span class="badge" style="padding: 4px 10px; border-radius: 12px; font-size:11.5px; font-weight:700; <?= $statusStyle ?>"><?= $statusLabel ?></span>
                                    </td>
                                    <td style="padding: 14px 10px;">
                                        <?php
                                        $pendList = $pending_by_invoice[(int)$inv['id']] ?? [];
                                        $isPayable = in_array($inv['status'], ['sent', 'overdue'], true) && (float)$inv['amount_due'] > 0;
                                        ?>
                                        <div style="display:flex; flex-direction:column; gap:6px; align-items:flex-start;">
                                            <?php foreach ($pendList as $ps): ?>
                                                <div style="background:#fffbeb; border:1px solid #fde68a; border-radius:7px; padding:6px 9px; font-size:12px; width:100%; max-width:230px;">
                                                    <div style="display:flex; justify-content:space-between; align-items:center; gap:6px;">
                                                        <strong style="color:#92400e;"><?= htmlspecialchars($ps['currency'] ?: $curCode) ?> <?= number_format((float)$ps['amount'], 2) ?></strong>
                                                        <span style="font-size:10px; font-weight:700; background:#fef3c7; color:#b45309; padding:1px 6px; border-radius:8px;">Pending</span>
                                                    </div>
                                                    <div style="font-size:11px; color:#78716c; margin-top:2px;">
                                                        <?= htmlspecialchars($ps['payment_method'] ?: 'Bank Transfer') ?> · <?= date('M d', strtotime($ps['created_at'])) ?>
                                                    </div>
                                                    <?php if (!empty($ps['receipt_path'])): ?>
                                                        <a href="<?= htmlspecialchars(gfx_safe_url($ps['receipt_path'])) ?>" target="_blank" style="color:#024442; font-weight:700; font-size:11px; text-decoration:underline; display:inline-block; margin-top:3px;">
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
                                                <a href="<?= htmlspecialchars(gfx_safe_url($inv['payment_screenshot'])) ?>" target="_blank" style="color:#024442; font-weight:700; font-size:12px; text-decoration:underline;">
                                                    <i class="fas fa-image"></i> View Receipt
                                                </a>
                                            <?php elseif (empty($pendList)): ?>
                                                <span style="color:#aaa; font-style:italic; font-size:12.5px;"><?= $inv['status'] === 'paid' ? 'Paid in full' : 'Closed' ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td style="padding: 14px 10px; text-align: center;">
                                        <div style="display:inline-flex; gap:6px; flex-wrap:wrap; justify-content:center;">
                                            <button type="button" onclick="openClientInvoiceHistory(<?= (int)$inv['id'] ?>, <?= htmlspecialchars(json_encode($inv['invoice_number']), ENT_QUOTES, 'UTF-8') ?>)" class="btn btn-secondary btn-sm" style="font-size:12px; padding:6px 10px; border-radius:6px; font-weight:700; color:#024442; border:1px solid #024442; background:#f0f9f8; cursor:pointer;">
                                                <i class="fas fa-history"></i> History (<?= $hCount ?>)
                                            </button>
                                            <a href="generate_invoice_pdf.php?id=<?= $inv['id'] ?>" target="_blank" class="btn btn-secondary btn-sm" style="font-size:12px; padding:6px 10px; border-radius:6px; font-weight:700; color:#334155; border:1px solid #cbd5e1; background:#f8fafc; text-decoration:none;">
                                                <i class="fas fa-file-pdf"></i> PDF
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div style="text-align: center; color: #94a3b8; padding: 40px;">
                    <i class="fas fa-file-invoice-dollar" style="font-size:40px; color:#cbd5e1; margin-bottom:12px;"></i>
                    <p>No billing invoices are currently posted for your company.</p>
                </div>
            <?php endif; ?>
        </div>

        <!-- Invoice & Payment History Timeline (All Client Invoices) -->
        <div class="card" style="padding: 24px; border-radius: 12px; border: 1px solid #e2e8f0; background: white;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:14px; border-bottom:1px solid #f1f5f9; padding-bottom:16px; margin-bottom:18px;">
                <div>
                    <h2 style="margin:0; font-size:17px; font-weight:700; color:#0f172a; display:flex; align-items:center; gap:8px;">
                        <i class="fas fa-history" style="color:#024442;"></i> Invoice &amp; Payment History
                        <span id="histCountBadge" style="background:#f1f5f9; color:#475569; font-size:12px; padding:2px 9px; border-radius:10px; font-weight:700;"><?= count($recent_history) ?></span>
                    </h2>
                    <p style="margin:3px 0 0; font-size:13px; color:#64748b;">Automatic log of invoice updates, payment receipts, and balance changes</p>
                </div>
                <?php if (!empty($recent_history)): ?>
                <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                    <div style="position:relative;">
                        <i class="fas fa-search" style="position:absolute; left:11px; top:50%; transform:translateY(-50%); color:#94a3b8; font-size:12.5px; pointer-events:none;"></i>
                        <input type="text" id="histSearchInput" oninput="filterClientHistory()" placeholder="Search invoice, amount, note..." style="padding:8px 12px 8px 32px; border:1px solid #cbd5e1; border-radius:8px; font-size:13px; color:#1e293b; min-width:210px; outline:none;">
                    </div>
                    <select id="histInvoiceFilter" onchange="filterClientHistory()" style="padding:8px 12px; border:1px solid #cbd5e1; border-radius:8px; font-size:13px; color:#1e293b; background:#fff; min-width:170px;">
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
                    <div class="client-history-row" data-invoice-id="<?= (int)$rh['invoice_id'] ?>" data-search="<?= htmlspecialchars($searchBlob, ENT_QUOTES, 'UTF-8') ?>" style="display:flex; gap:14px; padding-bottom:14px; border-bottom:1px solid #f1f5f9;">
                        <div style="width:36px; height:36px; border-radius:10px; background:<?= $m['bg'] ?>; color:<?= $m['color'] ?>; display:flex; align-items:center; justify-content:center; flex-shrink:0; font-size:15px;">
                            <i class="<?= $m['icon'] ?>"></i>
                        </div>
                        <div style="flex:1; min-width:0;">
                            <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:10px; flex-wrap:wrap;">
                                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                    <span style="font-weight:700; color:#024442; font-size:13px; background:#f0f9f8; padding:2px 8px; border-radius:6px;"><?= htmlspecialchars($rh['invoice_number']) ?></span>
                                    <span style="font-weight:700; color:#0f172a; font-size:14px;"><?= htmlspecialchars($rh['title']) ?></span>
                                    <span style="font-size:11px; font-weight:700; padding:2px 8px; border-radius:10px; background:<?= $m['bg'] ?>; color:<?= $m['color'] ?>;"><?= $m['label'] ?></span>
                                    <?php if ($delta > 0): ?>
                                        <span style="font-weight:800; font-size:13px; color:#16a34a; font-family:'Courier New',monospace;">+ <?= $hCur ?> <?= number_format($delta, 2) ?></span>
                                    <?php elseif ($delta < 0): ?>
                                        <span style="font-weight:800; font-size:13px; color:#d97706; font-family:'Courier New',monospace;"><?= $hCur ?> <?= number_format($delta, 2) ?></span>
                                    <?php endif; ?>
                                </div>
                                <span style="font-size:12px; color:#94a3b8; white-space:nowrap;"><?= htmlspecialchars($rh['created_at_fmt']) ?></span>
                            </div>
                            <?php if (!empty($rh['description'])): ?>
                                <div style="font-size:13px; color:#475569; margin-top:4px; line-height:1.55;"><?= nl2br(htmlspecialchars($rh['description'])) ?></div>
                            <?php endif; ?>
                            <div style="display:flex; flex-wrap:wrap; gap:12px; margin-top:6px; font-size:12px; color:#64748b;">
                                <?php if (!empty($rh['payment_method'])): ?>
                                    <span><i class="fas fa-credit-card"></i> <?= htmlspecialchars($rh['payment_method']) ?></span>
                                <?php endif; ?>
                                <?php if ($rh['amount_paid_after'] !== null && $rh['amount_due_after'] !== null): ?>
                                    <span>Paid: <strong><?= $hCur ?> <?= number_format((float)$rh['amount_paid_after'], 2) ?></strong> · Due: <strong><?= $hCur ?> <?= number_format((float)$rh['amount_due_after'], 2) ?></strong></span>
                                <?php endif; ?>
                                <?php if (!empty($rh['attachment_path'])): ?>
                                    <a href="<?= htmlspecialchars(gfx_safe_url($rh['attachment_path'])) ?>" target="_blank" style="color:#024442; font-weight:700; text-decoration:underline;"><i class="fas fa-paperclip"></i> View Receipt</a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <div id="histNoMatch" style="display:none; text-align:center; padding:30px 16px; color:#94a3b8;">
                    <i class="fas fa-search" style="font-size:26px; color:#cbd5e1; margin-bottom:8px; display:block;"></i>
                    <p style="margin:0; font-size:13.5px;">No history entries match your current search or invoice filter.</p>
                </div>
            <?php else: ?>
                <div style="text-align:center; padding:28px; color:#94a3b8;">
                    <i class="fas fa-history" style="font-size:30px; color:#cbd5e1; margin-bottom:8px; display:block;"></i>
                    <p style="margin:0; font-size:13.5px;">No invoice history recorded yet. Updates and payment receivings will appear here automatically.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
const clientInvoiceHistoryData = <?= json_encode($history_by_invoice, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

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
        container.innerHTML = '<div style="text-align:center;padding:40px 20px;color:#94a3b8;"><i class="fas fa-history" style="font-size:32px;color:#cbd5e1;margin-bottom:10px;display:block;"></i><div style="font-size:14px;">No history entries recorded for this invoice yet.</div></div>';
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
                attHtml = '<a href="' + escapeHtmlInv(item.attachment_path) + '" target="_blank" style="color:#024442;font-weight:700;text-decoration:underline;"><i class="fas fa-paperclip"></i> View Receipt</a>';
            }
            html += '<div style="display:flex;gap:14px;padding:14px 16px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;">'
                + '<div style="width:36px;height:36px;border-radius:10px;background:' + meta.bg + ';color:' + meta.color + ';display:flex;align-items:center;justify-content:center;flex-shrink:0;font-size:14px;"><i class="' + meta.icon + '"></i></div>'
                + '<div style="flex:1;min-width:0;">'
                + '<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;flex-wrap:wrap;">'
                + '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;"><strong style="color:#0f172a;font-size:13.5px;">' + escapeHtmlInv(item.title) + '</strong>'
                + '<span style="font-size:10.5px;font-weight:700;padding:2px 8px;border-radius:10px;background:' + meta.bg + ';color:' + meta.color + ';">' + escapeHtmlInv(meta.label) + '</span>' + deltaHtml + '</div>'
                + '<span style="font-size:11.5px;color:#94a3b8;white-space:nowrap;">' + escapeHtmlInv(item.created_at_fmt) + '</span>'
                + '</div>'
                + (item.description ? '<div style="font-size:13px;color:#475569;margin-top:6px;line-height:1.55;">' + escapeHtmlInv(item.description) + '</div>' : '')
                + '<div style="display:flex;flex-wrap:wrap;gap:12px;margin-top:8px;font-size:12px;color:#64748b;">' + balHtml + attHtml + '</div>'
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
    const modal = document.getElementById('screenshotModal');
    modal.style.display = 'flex';
}
function closeScreenshotModal() {
    document.getElementById('screenshotModal').style.display = 'none';
}

function openClientPaymentDrawer(invId, invNumber, currency, amountDue) {
    document.getElementById('cpInvId').value = invId;
    document.getElementById('cpInvNum').textContent = invNumber;
    document.getElementById('cpCurrLabel').textContent = currency;
    document.getElementById('cpDueBanner').textContent = currency + ' ' + Number(amountDue).toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2});
    const amtInput = document.getElementById('cpAmountInput');
    amtInput.max = Number(amountDue).toFixed(2);
    amtInput.value = Number(amountDue).toFixed(2);
    const overlay = document.getElementById('clientPaymentDrawerOverlay');
    const drawer  = document.getElementById('clientPaymentDrawer');
    overlay.style.display = 'block';
    requestAnimationFrame(function() {
        drawer.style.transform = 'translateX(0)';
    });
}
function closeClientPaymentDrawer() {
    const overlay = document.getElementById('clientPaymentDrawerOverlay');
    const drawer  = document.getElementById('clientPaymentDrawer');
    drawer.style.transform = 'translateX(100%)';
    setTimeout(function() {
        overlay.style.display = 'none';
    }, 240);
}
</script>

<!-- Client Submit Payment Slide-Over Drawer -->
<div id="clientPaymentDrawerOverlay" onclick="if(event.target===this)closeClientPaymentDrawer()" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.5);z-index:10000;transition:opacity .25s;">
    <div id="clientPaymentDrawer" style="position:fixed;top:0;right:0;bottom:0;width:100%;max-width:440px;background:#fff;box-shadow:-12px 0 40px rgba(0,0,0,0.2);display:flex;flex-direction:column;transform:translateX(100%);transition:transform .25s ease;">
        <div style="display:flex;justify-content:space-between;align-items:center;padding:20px 24px;border-bottom:1px solid #e2e8f0;background:#fff;flex-shrink:0;">
            <div>
                <h4 style="margin:0;color:#0f172a;font-size:17px;font-weight:700;display:flex;align-items:center;gap:8px;">
                    <i class="fas fa-hand-holding-usd" style="color:#024442;"></i> Submit Payment Receiving
                </h4>
                <div style="font-size:12.5px;color:#64748b;margin-top:3px;">Invoice <strong id="cpInvNum" style="color:#024442;"></strong></div>
            </div>
            <button type="button" onclick="closeClientPaymentDrawer()" aria-label="Close" style="background:none;border:none;font-size:26px;cursor:pointer;color:#64748b;line-height:1;padding:2px 6px;">&times;</button>
        </div>
        <form method="POST" action="client_invoices.php" enctype="multipart/form-data" style="display:flex;flex-direction:column;flex:1;overflow:hidden;">
            <?= gfx_csrf_field() ?>
            <input type="hidden" name="submit_client_payment" value="1">
            <input type="hidden" name="invoice_id" id="cpInvId" value="">
            <div style="padding:22px 24px;overflow-y:auto;flex:1;">
                <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px 16px;margin-bottom:18px;display:flex;justify-content:space-between;align-items:center;">
                    <span style="font-size:13px;color:#64748b;">Remaining Balance Due</span>
                    <strong id="cpDueBanner" style="font-size:15px;color:#dc2626;"></strong>
                </div>
                <div class="form-group" style="margin-bottom:16px;">
                    <label style="display:block;font-size:13px;font-weight:700;color:#334155;margin-bottom:6px;">Amount Sent / Paid (<span id="cpCurrLabel">PKR</span>) <span style="color:#dc2626;">*</span></label>
                    <input type="number" name="submitted_amount" id="cpAmountInput" step="0.01" min="0.01" required style="width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;font-size:14.5px;font-weight:700;">
                    <small style="color:#64748b;font-size:11.5px;display:block;margin-top:4px;">Enter full or partial amount. Once approved, your balance updates automatically.</small>
                </div>
                <div class="form-group" style="margin-bottom:16px;">
                    <label style="display:block;font-size:13px;font-weight:700;color:#334155;margin-bottom:6px;">Payment Method</label>
                    <select name="payment_method" style="width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;font-size:14px;background:#fff;">
                        <option value="Bank Transfer">Bank Transfer</option>
                        <option value="Cash">Cash</option>
                        <option value="Cheque">Cheque</option>
                        <option value="JazzCash / EasyPaisa">JazzCash / EasyPaisa</option>
                        <option value="Online / Card">Online / Card</option>
                        <option value="Other">Other</option>
                    </select>
                </div>
                <div class="form-group" style="margin-bottom:16px;">
                    <label style="display:block;font-size:13px;font-weight:700;color:#334155;margin-bottom:6px;">Transaction ID / Reference Note (Optional)</label>
                    <input type="text" name="reference_note" placeholder="e.g., Bank Ref #, Installment 1, remarks..." style="width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;font-size:14px;">
                </div>
                <div class="form-group" style="margin-bottom:8px;">
                    <label style="display:block;font-size:13px;font-weight:700;color:#334155;margin-bottom:6px;">Payment Receipt / Screenshot <span style="color:#dc2626;">*</span></label>
                    <input type="file" name="proof_screenshot" accept=".jpg,.jpeg,.png,.webp,.pdf" required style="width:100%;padding:8px;border:1px dashed #cbd5e1;border-radius:8px;font-size:13px;background:#f8fafc;">
                    <small style="color:#64748b;font-size:11.5px;display:block;margin-top:4px;">Accepted: JPG, PNG, WEBP, PDF (max 10 MB)</small>
                </div>
            </div>
            <div style="padding:16px 24px;border-top:1px solid #e2e8f0;background:#f8fafc;display:flex;justify-content:flex-end;gap:10px;flex-shrink:0;">
                <button type="button" onclick="closeClientPaymentDrawer()" class="btn btn-secondary" style="padding:9px 16px;border-radius:8px;font-weight:600;cursor:pointer;">Cancel</button>
                <button type="submit" class="btn btn-primary" style="padding:9px 20px;border-radius:8px;font-weight:700;background:#024442;color:#fff;border:none;cursor:pointer;">
                    <i class="fas fa-paper-plane"></i> Submit for Approval
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Invoice History Modal -->
<div id="invoiceHistoryModal" class="modal-overlay" onclick="if(event.target===this)closeClientInvoiceHistory()" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.55);z-index:9999;align-items:center;justify-content:center;padding:20px;">
    <div class="modal-content" style="background:#fff;border-radius:14px;max-width:660px;width:100%;max-height:84vh;display:flex;flex-direction:column;padding:0;overflow:hidden;box-shadow:0 20px 50px rgba(0,0,0,0.22);">
        <div style="display:flex;justify-content:space-between;align-items:center;padding:18px 24px;border-bottom:1px solid #e2e8f0;background:#fff;flex-shrink:0;">
            <h4 style="margin:0;color:#0f172a;font-size:16.5px;font-weight:700;display:flex;align-items:center;gap:8px;"><i class="fas fa-history" style="color:#024442;"></i> <span id="histModalTitle">Invoice History</span></h4>
            <button type="button" onclick="closeClientInvoiceHistory()" aria-label="Close" style="background:none;border:none;font-size:24px;font-weight:600;cursor:pointer;color:#64748b;line-height:1;padding:2px 6px;">&times;</button>
        </div>
        <div id="histModalBody" style="overflow-y:auto;padding:20px 24px;flex:1;"></div>
        <div style="padding:14px 24px;border-top:1px solid #e2e8f0;background:#f8fafc;display:flex;justify-content:flex-end;flex-shrink:0;">
            <button type="button" onclick="closeClientInvoiceHistory()" class="btn btn-secondary btn-sm" style="padding:7px 18px;border-radius:7px;font-weight:600;cursor:pointer;">Close</button>
        </div>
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

<?php include 'dashboard_footer.php'; ?>
