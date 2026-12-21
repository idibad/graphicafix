<?php
include 'dashboard_header.php';

if (!gfx_has_module_access($role, 'newsletter')) {
    header("Location: index.php?error=unauthorized");
    exit;
}

require_once __DIR__ . '/../core/marketing_mailer.php';
ensure_marketing_schema($conn);
ensure_mail_schema($conn);

$canManageSmtp = in_array(gfx_normalize_role($role), ['super_admin', 'admin', 'manager'], true);

$tab = $_GET['tab'] ?? 'broadcasts';
if (!in_array($tab, ['broadcasts', 'compose', 'subscribers', 'settings'], true)) {
    $tab = 'broadcasts';
}
if ($tab === 'settings' && !$canManageSmtp) {
    $tab = 'broadcasts';
}

// ── Stats & Config ──
$total_subs_active = (int)($conn->query("SELECT COUNT(*) AS c FROM `newsletter_subscribers` WHERE `status` = 'subscribed' OR `status` IS NULL")->fetch_assoc()['c'] ?? 0);
$total_suppressed  = (int)($conn->query("SELECT COUNT(*) AS c FROM `newsletter_suppressions`")->fetch_assoc()['c'] ?? 0);
$total_broadcasts  = (int)($conn->query("SELECT COUNT(*) AS c FROM `newsletter_broadcasts`")->fetch_assoc()['c'] ?? 0);
$quota             = gfx_marketing_get_quota_usage($conn);
$smtpSettings      = gfx_marketing_get_settings($conn);
$smtpResolved      = gfx_marketing_resolve_smtp($conn);

// Active mail accounts for dropdown
$mailAccounts = [];
$maRes = @$conn->query("SELECT id, email_address, display_name, smtp_host, is_system_sender FROM `mail_accounts` WHERE `is_active` = 1 ORDER BY is_system_sender DESC, email_address ASC");
if ($maRes instanceof mysqli_result) {
    $mailAccounts = $maRes->fetch_all(MYSQLI_ASSOC);
}

$campaigns = [];
$cRes = @$conn->query("SELECT * FROM `newsletter_broadcasts` ORDER BY `sent_at` DESC, `id` DESC LIMIT 60");
if ($cRes instanceof mysqli_result) {
    $campaigns = $cRes->fetch_all(MYSQLI_ASSOC);
}

$subscribers = [];
$sRes = @$conn->query("SELECT * FROM `newsletter_subscribers` ORDER BY `subscribed_at` DESC, `id` DESC LIMIT 500");
if ($sRes instanceof mysqli_result) {
    $subscribers = $sRes->fetch_all(MYSQLI_ASSOC);
}

$suppressions = [];
$supRes = @$conn->query("SELECT * FROM `newsletter_suppressions` ORDER BY `created_at` DESC, `id` DESC LIMIT 300");
if ($supRes instanceof mysqli_result) {
    $suppressions = $supRes->fetch_all(MYSQLI_ASSOC);
}

$siteUrl = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') : 'https://graphicafix.com';
$previewLogoUrl = (stripos($siteUrl, 'localhost') !== false ? 'https://graphicafix.com' : $siteUrl) . '/assets/images/logo.png';
?>

<link href="https://cdn.quilljs.com/1.3.6/quill.snow.css" rel="stylesheet">
<style>
.em-page { padding-bottom: 40px; }
.em-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    flex-wrap: wrap;
    gap: 14px;
    margin-bottom: 20px;
}
.em-header h2 {
    margin: 0 0 4px;
    font-size: 1.45rem;
    font-weight: 800;
    color: #0f172a;
    display: flex;
    align-items: center;
    gap: 10px;
}
.em-header p { margin: 0; color: #64748b; font-size: 13.5px; }
.em-header-actions { display: flex; gap: 8px; flex-wrap: wrap; }

.em-stats {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px;
    margin-bottom: 22px;
}
@media (max-width: 960px) { .em-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 540px) { .em-stats { grid-template-columns: 1fr; } }

.em-stat-card {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 13px;
    padding: 16px 18px;
    display: flex;
    align-items: center;
    gap: 14px;
    box-shadow: 0 2px 8px rgba(15, 23, 42, 0.03);
}
.em-stat-ico {
    width: 44px;
    height: 44px;
    border-radius: 11px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 17px;
    flex-shrink: 0;
}
.em-stat-val { font-size: 1.3rem; font-weight: 800; color: #0f172a; line-height: 1.2; }
.em-stat-lbl { font-size: 12px; color: #64748b; font-weight: 600; margin-top: 2px; }
.em-stat-sub { font-size: 11px; color: #94a3b8; margin-top: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 190px; }

.em-tabs {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
    border-bottom: 1.5px solid #e2e8f0;
    margin-bottom: 20px;
    padding-bottom: 0;
}
.em-tab {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 10px 16px;
    font-size: 13px;
    font-weight: 700;
    color: #64748b;
    text-decoration: none;
    border-bottom: 2.5px solid transparent;
    margin-bottom: -1.5px;
    transition: all 0.15s;
}
.em-tab:hover { color: #024442; }
.em-tab.active { color: #024442; border-bottom-color: #024442; }

.em-card {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 14px;
    overflow: hidden;
    box-shadow: 0 2px 10px rgba(15, 23, 42, 0.03);
    margin-bottom: 20px;
}
.em-card-head {
    padding: 15px 20px;
    border-bottom: 1px solid #e2e8f0;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    background: #fafcff;
}
.em-card-head h3 {
    margin: 0;
    font-size: 15px;
    font-weight: 800;
    color: #0f172a;
    display: flex;
    align-items: center;
    gap: 8px;
}
.em-card-body { padding: 20px; }

.em-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 8px 14px;
    border-radius: 9px;
    font-size: 12.5px;
    font-weight: 700;
    border: 1px solid transparent;
    cursor: pointer;
    text-decoration: none;
    transition: all 0.14s;
    line-height: 1.2;
}
.em-btn-primary { background: #024442; color: #fff !important; }
.em-btn-primary:hover { background: #035e5b; }
.em-btn-secondary { background: #f8fafc; color: #334155 !important; border-color: #cbd5e1; }
.em-btn-secondary:hover { background: #f1f5f9; border-color: #94a3b8; }
.em-btn-success { background: #ecfdf5; color: #047857 !important; border-color: #a7f3d0; }
.em-btn-success:hover { background: #d1fae5; }
.em-btn-warn { background: #fffbeb; color: #b45309 !important; border-color: #fde68a; }
.em-btn-warn:hover { background: #fef3c7; }
.em-btn-danger { background: #fef2f2; color: #b91c1c !important; border-color: #fecaca; }
.em-btn-danger:hover { background: #fee2e2; }
.em-btn-sm { padding: 5px 10px; font-size: 11.5px; border-radius: 7px; }
.em-btn:disabled { opacity: 0.5; cursor: not-allowed; }

/* Campaign Table & Badges */
.em-table-wrap { overflow-x: auto; }
.em-table { width: 100%; border-collapse: collapse; font-size: 13px; }
.em-table th {
    text-align: left;
    padding: 11px 14px;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.4px;
    color: #64748b;
    background: #f8fafc;
    border-bottom: 1px solid #e2e8f0;
    white-space: nowrap;
}
.em-table td {
    padding: 12px 14px;
    border-bottom: 1px solid #f1f5f9;
    vertical-align: middle;
    color: #334155;
}
.em-table tr:last-child td { border-bottom: none; }

.em-badge {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 3px 9px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 700;
    white-space: nowrap;
}
.em-badge.completed { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
.em-badge.sending   { background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; }
.em-badge.queued    { background: #f0f9ff; color: #0369a1; border: 1px solid #bae6fd; }
.em-badge.paused    { background: #fffbeb; color: #b45309; border: 1px solid #fde68a; }
.em-badge.cancelled, .em-badge.failed { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }
.em-badge.skipped   { background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; }

.em-progress {
    width: 120px;
    height: 7px;
    background: #e2e8f0;
    border-radius: 999px;
    overflow: hidden;
    margin-bottom: 4px;
}
.em-progress-bar {
    height: 100%;
    background: linear-gradient(90deg, #024442, #10b981);
    border-radius: 999px;
    transition: width 0.25s;
}

/* Composer Grid */
.em-compose-grid {
    display: grid;
    grid-template-columns: minmax(0, 1.25fr) minmax(0, 0.95fr);
    gap: 20px;
    align-items: start;
}
@media (max-width: 1080px) { .em-compose-grid { grid-template-columns: 1fr; } }

.em-field { margin-bottom: 14px; }
.em-field label {
    display: block;
    font-size: 12.5px;
    font-weight: 700;
    color: #1e293b;
    margin-bottom: 6px;
}
.em-input, .em-select, .em-textarea {
    width: 100%;
    padding: 9px 12px;
    border: 1.5px solid #e2e8f0;
    border-radius: 9px;
    font-size: 13.5px;
    background: #fff;
    color: #0f172a;
    outline: none;
    box-sizing: border-box;
    font-family: inherit;
}
.em-input:focus, .em-select:focus, .em-textarea:focus { border-color: #024442; }

.em-form-2col {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
}
@media (max-width: 600px) { .em-form-2col { grid-template-columns: 1fr; } }

/* CSV Dropzone */
.em-dropzone {
    border: 2px dashed #cbd5e1;
    border-radius: 12px;
    padding: 18px;
    text-align: center;
    background: #f8fafc;
    cursor: pointer;
    transition: all 0.15s;
}
.em-dropzone:hover, .em-dropzone.dragover {
    border-color: #024442;
    background: #f0fdfa;
}
.em-csv-stats {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 10px;
}
.em-csv-chip {
    font-size: 11.5px;
    font-weight: 700;
    padding: 4px 10px;
    border-radius: 8px;
    background: #f1f5f9;
    color: #334155;
    border: 1px solid #e2e8f0;
}
.em-csv-chip.ok   { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
.em-csv-chip.warn { background: #fffbeb; color: #b45309; border-color: #fde68a; }

/* Campaign Approach Switcher */
.em-mode-switch {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
    margin-bottom: 16px;
}
@media (max-width: 640px) { .em-mode-switch { grid-template-columns: 1fr; } }
.em-mode-card {
    border: 1.5px solid #e2e8f0;
    border-radius: 11px;
    padding: 12px 14px;
    background: #f8fafc;
    cursor: pointer;
    text-align: left;
    transition: all 0.15s;
    display: flex;
    align-items: flex-start;
    gap: 10px;
}
.em-mode-card:hover { border-color: #94a3b8; background: #fff; }
.em-mode-card.active {
    border-color: #024442;
    background: #f0fdfa;
    box-shadow: 0 0 0 2px rgba(2, 68, 66, 0.1);
}
.em-mode-card-ico {
    width: 34px;
    height: 34px;
    border-radius: 9px;
    background: #e2e8f0;
    color: #334155;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 14px;
    flex-shrink: 0;
}
.em-mode-card.active .em-mode-card-ico { background: #024442; color: #fff; }
.em-mode-card-title { font-size: 13px; font-weight: 800; color: #0f172a; line-height: 1.25; }
.em-mode-card-desc { font-size: 11.5px; color: #64748b; margin-top: 3px; line-height: 1.4; }

.em-perrow-preview-wrap {
    margin-top: 12px;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    overflow: hidden;
    background: #fff;
}
.em-perrow-preview-head {
    padding: 8px 12px;
    background: #f8fafc;
    border-bottom: 1px solid #e2e8f0;
    font-size: 11.5px;
    font-weight: 700;
    color: #475569;
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.em-perrow-table-scroll { max-height: 220px; overflow-y: auto; }
.em-perrow-row { cursor: pointer; transition: background 0.12s; }
.em-perrow-row:hover { background: #f8fafc; }
.em-perrow-row.active-preview { background: #f0fdfa; }

/* Merge Variable Chips */
.em-var-bar {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 10px 12px;
    margin-bottom: 14px;
}
.em-var-bar-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 8px;
    font-size: 11.5px;
    color: #475569;
    font-weight: 700;
}
.em-var-chips { display: flex; flex-wrap: wrap; gap: 6px; }
.em-var-chip {
    background: #fff;
    border: 1px solid #cbd5e1;
    color: #024442;
    padding: 4px 9px;
    border-radius: 7px;
    font-size: 11.5px;
    font-weight: 700;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    cursor: pointer;
    transition: all 0.14s;
}
.em-var-chip:hover {
    background: #024442;
    color: #fff;
    border-color: #024442;
}

/* Quill */
.ql-toolbar.ql-snow { border: 1.5px solid #e2e8f0 !important; border-bottom: none !important; border-radius: 10px 10px 0 0 !important; background: #f8fafc; }
.ql-container.ql-snow { border: 1.5px solid #e2e8f0 !important; border-radius: 0 0 10px 10px !important; font-family: inherit !important; font-size: 14px !important; min-height: 220px; background: #fff; }

/* Spam Score */
.em-spam-box {
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 12px 14px;
    background: #fafcff;
    margin-top: 14px;
}
.em-spam-score {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 12px;
    font-weight: 800;
    padding: 3px 10px;
    border-radius: 999px;
}
.em-spam-score.good { background: #ecfdf5; color: #047857; }
.em-spam-score.fair { background: #fffbeb; color: #b45309; }
.em-spam-score.poor { background: #fef2f2; color: #b91c1c; }
.em-spam-list { margin: 8px 0 0 0; padding-left: 18px; font-size: 12px; color: #475569; }
.em-spam-list li { margin-bottom: 4px; }

/* Live Preview Pane */
.em-preview-frame {
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    background: #f4f6f8;
    padding: 14px;
    overflow: hidden;
}
.em-preview-meta {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 9px;
    padding: 10px 12px;
    margin-bottom: 12px;
    font-size: 12px;
    color: #475569;
    line-height: 1.6;
}
.em-preview-email {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    overflow: hidden;
    box-shadow: 0 4px 14px rgba(15, 23, 42, 0.05);
}
.em-preview-email-top {
    background: #024442;
    padding: 20px;
    text-align: center;
    color: #fff;
}
.em-preview-email-body {
    padding: 20px;
    font-size: 13.5px;
    line-height: 1.65;
    color: #334155;
    word-break: break-word;
}
.em-preview-email-foot {
    background: #f8fafc;
    border-top: 1px solid #e2e8f0;
    padding: 12px 16px;
    text-align: center;
    font-size: 11px;
    color: #64748b;
}

.em-preset-bar { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 14px; }
.em-dns-box {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 11px;
    padding: 14px 16px;
    font-size: 12.5px;
    color: #334155;
}
.em-code {
    display: block;
    background: #0f172a;
    color: #e2e8f0;
    padding: 9px 12px;
    border-radius: 8px;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11.5px;
    overflow-x: auto;
    margin: 6px 0 10px;
}

#emToastBox {
    position: fixed;
    bottom: 22px;
    right: 22px;
    z-index: 99999;
    display: flex;
    flex-direction: column;
    gap: 8px;
}
</style>

<div class="height-100 em-page">

    <!-- Header -->
    <div class="em-header">
        <div>
            <h2><i class="fas fa-paper-plane" style="color:#024442;"></i> Email Marketing &amp; Campaigns</h2>
            <p>Send personalized CSV &amp; audience campaigns via authenticated SMTP with throttling, spam checks, and one-click unsubscribe.</p>
        </div>
        <div class="em-header-actions">
            <?php if ($quota['pending_total'] > 0): ?>
                <button type="button" class="em-btn em-btn-success" onclick="processBatchNow(0, this)">
                    <i class="fas fa-bolt"></i> Send Next Batch (<?= $quota['pending_total'] ?> queued)
                </button>
            <?php endif; ?>
            <a href="newsletter.php?tab=compose" class="em-btn em-btn-primary">
                <i class="fas fa-plus"></i> New Personalized Campaign
            </a>
        </div>
    </div>

    <!-- Stats -->
    <div class="em-stats">
        <div class="em-stat-card">
            <div class="em-stat-ico" style="background:#ecfdf5;color:#059669;"><i class="fas fa-users"></i></div>
            <div>
                <div class="em-stat-val"><?= number_format($total_subs_active) ?></div>
                <div class="em-stat-lbl">Active Subscribers</div>
                <div class="em-stat-sub"><?= number_format($total_suppressed) ?> suppressed / opted out</div>
            </div>
        </div>
        <div class="em-stat-card">
            <div class="em-stat-ico" style="background:#eff6ff;color:#2563eb;"><i class="fas fa-tachometer-alt"></i></div>
            <div>
                <div class="em-stat-val"><?= $quota['sent_day'] ?> / <?= $quota['daily_limit'] ?></div>
                <div class="em-stat-lbl">Sent (Last 24h)</div>
                <div class="em-stat-sub">Last 1h: <?= $quota['sent_hour'] ?> / <?= $quota['hourly_limit'] ?></div>
            </div>
        </div>
        <div class="em-stat-card">
            <div class="em-stat-ico" style="background:#fffbeb;color:#d97706;"><i class="fas fa-clock"></i></div>
            <div>
                <div class="em-stat-val"><?= number_format($quota['pending_total']) ?></div>
                <div class="em-stat-lbl">Queued Pending</div>
                <div class="em-stat-sub"><?= number_format($total_broadcasts) ?> total campaigns</div>
            </div>
        </div>
        <div class="em-stat-card">
            <div class="em-stat-ico" style="background:<?= $smtpResolved['ready'] ? '#f0fdfa;color:#024442' : '#fef2f2;color:#dc2626' ?>;">
                <i class="fas <?= $smtpResolved['ready'] ? 'fa-shield-alt' : 'fa-exclamation-triangle' ?>"></i>
            </div>
            <div style="min-width:0;">
                <div class="em-stat-val" style="font-size:1rem;"><?= $smtpResolved['ready'] ? 'SMTP Ready' : 'Not Configured' ?></div>
                <div class="em-stat-lbl"><?= htmlspecialchars($smtpResolved['ready'] ? $smtpResolved['from_email'] : 'Configure Sender') ?></div>
                <div class="em-stat-sub" title="<?= htmlspecialchars($smtpResolved['ready'] ? $smtpResolved['source_label'] : $smtpResolved['error']) ?>">
                    <?= htmlspecialchars($smtpResolved['ready'] ? $smtpResolved['source_label'] : $smtpResolved['error']) ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Navigation Tabs -->
    <div class="em-tabs">
        <a href="newsletter.php?tab=broadcasts" class="em-tab <?= $tab === 'broadcasts' ? 'active' : '' ?>">
            <i class="fas fa-list-alt"></i> Campaigns &amp; Queue
        </a>
        <a href="newsletter.php?tab=compose" class="em-tab <?= $tab === 'compose' ? 'active' : '' ?>">
            <i class="fas fa-magic"></i> New Personalized Campaign
        </a>
        <a href="newsletter.php?tab=subscribers" class="em-tab <?= $tab === 'subscribers' ? 'active' : '' ?>">
            <i class="fas fa-address-book"></i> Subscribers &amp; Suppressions
        </a>
        <?php if ($canManageSmtp): ?>
        <a href="newsletter.php?tab=settings" class="em-tab <?= $tab === 'settings' ? 'active' : '' ?>">
            <i class="fas fa-server"></i> Sender &amp; Anti-Spam Settings
        </a>
        <?php endif; ?>
    </div>

    <?php if ($tab === 'broadcasts'): ?>
    <!-- ═══════════════════════════════════════════════════════════════════════ -->
    <!-- TAB 1: CAMPAIGNS & QUEUE                                                -->
    <!-- ═══════════════════════════════════════════════════════════════════════ -->
    <div class="em-card">
        <div class="em-card-head">
            <h3><i class="fas fa-bullhorn" style="color:#024442;"></i> Campaign History &amp; Live Queue</h3>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <?php if ($quota['pending_total'] > 0): ?>
                <button type="button" class="em-btn em-btn-success em-btn-sm" onclick="processBatchNow(0, this)">
                    <i class="fas fa-play"></i> Process Next Batch
                </button>
                <?php endif; ?>
                <a href="newsletter.php?tab=compose" class="em-btn em-btn-primary em-btn-sm">
                    <i class="fas fa-plus"></i> Create Campaign
                </a>
            </div>
        </div>
        <div class="em-table-wrap">
            <table class="em-table">
                <thead>
                    <tr>
                        <th>Campaign</th>
                        <th>Audience</th>
                        <th>Status</th>
                        <th>Delivery Progress</th>
                        <th>Created</th>
                        <th style="text-align:right;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($campaigns)): ?>
                    <tr>
                        <td colspan="6" style="text-align:center;padding:42px 20px;color:#94a3b8;">
                            <i class="fas fa-envelope-open-text" style="font-size:2rem;display:block;margin-bottom:8px;color:#cbd5e1;"></i>
                            No campaigns yet. Click <strong>New Personalized Campaign</strong> to upload a CSV or target an audience.
                        </td>
                    </tr>
                    <?php else: ?>
                    <?php foreach ($campaigns as $c):
                        $st     = strtolower($c['status'] ?? 'completed');
                        $total  = max(1, (int)($c['recipient_count'] ?? 0));
                        $sent   = (int)($c['sent_count'] ?? 0);
                        $failed = (int)($c['failed_count'] ?? 0);
                        $skip   = (int)($c['skipped_count'] ?? 0);
                        $pct    = min(100, round((($sent + $failed + $skip) / $total) * 100));
                    ?>
                    <tr>
                        <td>
                            <div style="font-weight:700;color:#0f172a;"><?= htmlspecialchars($c['subject']) ?></div>
                            <div style="font-size:11.5px;color:#64748b;margin-top:2px;">
                                <?= htmlspecialchars($c['category'] ?: 'Newsletter') ?>
                                <?php if (($c['campaign_mode'] ?? 'template') === 'csv_per_row'): ?>
                                    &middot; <span style="display:inline-block;background:#f0fdfa;color:#024442;border:1px solid #99f6e4;border-radius:6px;padding:1px 6px;font-size:10.5px;font-weight:700;">Per-Row CSV</span>
                                <?php endif; ?>
                                <?php if (!empty($c['from_email'])): ?>
                                    &middot; From: <?= htmlspecialchars($c['from_email']) ?>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td>
                            <span style="font-size:12px;font-weight:600;color:#334155;"><?= htmlspecialchars($c['target_audience'] ?: 'Subscribers') ?></span>
                        </td>
                        <td>
                            <span class="em-badge <?= htmlspecialchars($st) ?>"><?= ucfirst(htmlspecialchars($st)) ?></span>
                        </td>
                        <td>
                            <div class="em-progress"><div class="em-progress-bar" style="width:<?= $pct ?>%;"></div></div>
                            <div style="font-size:11.5px;color:#475569;font-weight:600;">
                                <?= $sent ?> / <?= (int)$c['recipient_count'] ?> sent
                                <?php if ($failed > 0): ?><span style="color:#dc2626;"> &middot; <?= $failed ?> failed</span><?php endif; ?>
                                <?php if ($skip > 0): ?><span style="color:#64748b;"> &middot; <?= $skip ?> skipped</span><?php endif; ?>
                            </div>
                        </td>
                        <td style="font-size:12px;color:#64748b;white-space:nowrap;">
                            <?= !empty($c['sent_at']) ? date('M d, Y H:i', strtotime($c['sent_at'])) : '—' ?>
                            <div style="font-size:11px;color:#94a3b8;">by <?= htmlspecialchars($c['admin_name'] ?: 'Admin') ?></div>
                        </td>
                        <td style="text-align:right;white-space:nowrap;">
                            <div style="display:inline-flex;gap:5px;flex-wrap:wrap;justify-content:flex-end;">
                                <?php if (in_array($st, ['queued', 'sending'], true)): ?>
                                    <button type="button" class="em-btn em-btn-success em-btn-sm" onclick="processBatchNow(<?= (int)$c['id'] ?>, this)" title="Send next batch immediately">
                                        <i class="fas fa-bolt"></i> Send Batch
                                    </button>
                                    <button type="button" class="em-btn em-btn-warn em-btn-sm" onclick="setCampaignStatus(<?= (int)$c['id'] ?>, 'paused')" title="Pause queue">
                                        <i class="fas fa-pause"></i>
                                    </button>
                                <?php elseif ($st === 'paused'): ?>
                                    <button type="button" class="em-btn em-btn-success em-btn-sm" onclick="setCampaignStatus(<?= (int)$c['id'] ?>, 'queued')" title="Resume queue">
                                        <i class="fas fa-play"></i> Resume
                                    </button>
                                <?php endif; ?>
                                <?php if ($failed > 0): ?>
                                    <button type="button" class="em-btn em-btn-secondary em-btn-sm" onclick="retryFailed(<?= (int)$c['id'] ?>)" title="Retry failed recipients">
                                        <i class="fas fa-redo"></i> Retry
                                    </button>
                                <?php endif; ?>
                                <button type="button" class="em-btn em-btn-secondary em-btn-sm" onclick="openCampaignLog(<?= (int)$c['id'] ?>, '<?= htmlspecialchars(addslashes($c['subject']), ENT_QUOTES) ?>')" title="View recipient delivery log">
                                    <i class="fas fa-list"></i> Log
                                </button>
                                <?php if (in_array($st, ['queued', 'sending', 'paused'], true)): ?>
                                    <button type="button" class="em-btn em-btn-danger em-btn-sm" onclick="if(confirm('Cancel remaining queued emails for this campaign?')) setCampaignStatus(<?= (int)$c['id'] ?>, 'cancelled')" title="Cancel remaining">
                                        <i class="fas fa-times"></i>
                                    </button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php elseif ($tab === 'compose'): ?>
    <!-- ═══════════════════════════════════════════════════════════════════════ -->
    <!-- TAB 2: PERSONALIZED CAMPAIGN COMPOSER + CSV UPLOAD + LIVE PREVIEW       -->
    <!-- ═══════════════════════════════════════════════════════════════════════ -->
    <?php if (!$smtpResolved['ready']): ?>
    <div style="background:#fef2f2;border:1px solid #fecaca;color:#991b1b;padding:12px 16px;border-radius:11px;margin-bottom:16px;font-size:13px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
        <span><i class="fas fa-exclamation-triangle"></i> <strong>Sender Not Ready:</strong> <?= htmlspecialchars($smtpResolved['error']) ?></span>
        <?php if ($canManageSmtp): ?>
        <a href="newsletter.php?tab=settings" class="em-btn em-btn-danger em-btn-sm">Configure Marketing SMTP &rarr;</a>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="em-compose-grid">
        <!-- LEFT: COMPOSER -->
        <div class="em-card">
            <div class="em-card-head">
                <h3><i class="fas fa-edit" style="color:#024442;"></i> Campaign Composer</h3>
                <span style="font-size:11.5px;color:#64748b;font-weight:600;">
                    Sending as: <strong><?= htmlspecialchars($smtpResolved['from_email'] ?: 'Unconfigured') ?></strong>
                </span>
            </div>
            <div class="em-card-body">
                <!-- Campaign Approach Switcher -->
                <div class="em-field" style="margin-bottom:8px;">
                    <label>Campaign Approach</label>
                    <div class="em-mode-switch">
                        <button type="button" id="emModeBtnTemplate" class="em-mode-card active" onclick="setCampaignMode('template')">
                            <div class="em-mode-card-ico"><i class="fas fa-layer-group"></i></div>
                            <div>
                                <div class="em-mode-card-title">Shared Template + Merge Fields</div>
                                <div class="em-mode-card-desc">Write one subject &amp; body with <code>{{name}}</code> / <code>{{company}}</code> for CSV or built-in audiences.</div>
                            </div>
                        </button>
                        <button type="button" id="emModeBtnPerRow" class="em-mode-card" onclick="setCampaignMode('csv_per_row')">
                            <div class="em-mode-card-ico"><i class="fas fa-file-csv"></i></div>
                            <div>
                                <div class="em-mode-card-title">Per-Row Custom CSV</div>
                                <div class="em-mode-card-desc">CSV includes <code>contact_person / company</code>, <code>email</code>, <code>subject</code>, &amp; <code>email_body</code> per row.</div>
                            </div>
                        </button>
                    </div>
                </div>

                <!-- ═══════════════════════════════════════════════════════════ -->
                <!-- APPROACH A: SHARED TEMPLATE + AUDIENCE / CSV MERGE          -->
                <!-- ═══════════════════════════════════════════════════════════ -->
                <div id="emTemplateModeWrap">
                    <!-- Audience Mode -->
                    <div class="em-form-2col">
                        <div class="em-field">
                            <label>Target Audience</label>
                            <select id="emAudienceMode" class="em-select" onchange="onAudienceChange()">
                                <option value="csv_upload">CSV Upload (Personalized Columns)</option>
                                <option value="Subscribers">Newsletter Subscribers</option>
                                <option value="CRM Leads">CRM Leads</option>
                                <option value="All Clients">All Clients</option>
                                <option value="Staff & Team">Staff &amp; Team</option>
                                <option value="paste_list">Quick Paste (CSV / Emails)</option>
                            </select>
                        </div>
                        <div class="em-field">
                            <label>Campaign Category</label>
                            <select id="emCategory" class="em-select" onchange="syncCategory(this.value)">
                                <option value="Newsletter">Newsletter</option>
                                <option value="Special Offer">Special Offer</option>
                                <option value="Product Update">Product Update</option>
                                <option value="Agency Announcement">Agency Announcement</option>
                                <option value="Outreach">Outreach</option>
                            </select>
                        </div>
                    </div>

                    <!-- CSV Upload Box -->
                    <div id="emCsvWrap" class="em-field">
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;flex-wrap:wrap;gap:6px;">
                            <label style="margin:0;">Upload Recipients CSV <span style="color:#64748b;font-weight:500;">(every column becomes a merge variable!)</span></label>
                            <a href="newsletter_api.php?action=sample_csv" class="em-btn em-btn-secondary em-btn-sm">
                                <i class="fas fa-download"></i> Download Sample CSV
                            </a>
                        </div>
                        <div id="emDropzone" class="em-dropzone" onclick="document.getElementById('emCsvInput').click()">
                            <input type="file" id="emCsvInput" accept=".csv,text/csv" style="display:none;" onchange="uploadCsvFile(this.files[0], 'template')">
                            <i class="fas fa-file-csv" style="font-size:26px;color:#024442;margin-bottom:6px;display:block;"></i>
                            <div style="font-size:13px;font-weight:700;color:#0f172a;" id="emDropzoneTitle">Drop your CSV file here or click to browse</div>
                            <div style="font-size:11.5px;color:#64748b;margin-top:3px;">Include an <code>email</code> column plus any custom fields like <code>name</code>, <code>company</code>, <code>service</code>, <code>offer_code</code> (max 5 MB)</div>
                        </div>
                        <div id="emCsvStats" class="em-csv-stats"></div>
                    </div>

                    <!-- Paste List Box -->
                    <div id="emPasteWrap" class="em-field" style="display:none;">
                        <label>Paste CSV Rows or Emails (one per line)</label>
                        <textarea id="emPasteInput" class="em-textarea" rows="4" placeholder="email,name,company&#10;ahmed@example.com,Ahmed Khan,Apex Builders&#10;sara@example.com,Sara Malik,Nova Studio"></textarea>
                        <button type="button" class="em-btn em-btn-secondary em-btn-sm" style="margin-top:6px;" onclick="parsePastedCsv('template')">
                            <i class="fas fa-check"></i> Parse &amp; Preview Pasted List
                        </button>
                        <div id="emPasteStats" class="em-csv-stats"></div>
                    </div>

                    <!-- Built-in Audience Count Banner -->
                    <div id="emAudienceSummary" style="display:none;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 13px;font-size:12.5px;color:#334155;margin-bottom:14px;"></div>

                    <!-- Personalization Merge Variable Chips -->
                    <div class="em-var-bar">
                        <div class="em-var-bar-head">
                            <span><i class="fas fa-code" style="color:#024442;"></i> Click to Insert Personalization Variable <span style="font-weight:500;color:#64748b;">(supports fallback: <code>{{first_name|there}}</code>)</span></span>
                            <label style="margin:0;display:inline-flex;align-items:center;gap:5px;font-size:11.5px;cursor:pointer;">
                                Target:
                                <select id="emInsertTarget" style="padding:2px 6px;border:1px solid #cbd5e1;border-radius:5px;font-size:11.5px;background:#fff;">
                                    <option value="body">Email Body</option>
                                    <option value="subject">Subject Line</option>
                                </select>
                            </label>
                        </div>
                        <div id="emVarChips" class="em-var-chips"></div>
                    </div>

                    <!-- Subject Line -->
                    <div class="em-field">
                        <label>Subject Line <span style="color:#ef4444;">*</span></label>
                        <input type="text" id="emSubject" class="em-input" placeholder="e.g., Quick idea for {{company|your brand}}, {{first_name|there}}" oninput="onComposerInput()">
                    </div>

                    <!-- Body Editor -->
                    <div class="em-field">
                        <label>Email Message Body <span style="color:#ef4444;">*</span></label>
                        <div id="emQuillEditor"></div>
                    </div>
                </div>

                <!-- ═══════════════════════════════════════════════════════════ -->
                <!-- APPROACH B: PER-ROW CUSTOM CSV (SUBJECT & BODY PER ROW)     -->
                <!-- ═══════════════════════════════════════════════════════════ -->
                <div id="emPerRowModeWrap" style="display:none;">
                    <div class="em-form-2col">
                        <div class="em-field">
                            <label>Campaign Label <span style="color:#64748b;font-weight:500;">(for history tracking)</span></label>
                            <input type="text" id="emPerRowCampaignName" class="em-input" placeholder="e.g., Q4 Tailored Outreach Batch">
                        </div>
                        <div class="em-field">
                            <label>Email Header Badge (Category)</label>
                            <select id="emPerRowCategory" class="em-select" onchange="syncCategory(this.value)">
                                <option value="Outreach" selected>Outreach</option>
                                <option value="Newsletter">Newsletter</option>
                                <option value="Special Offer">Special Offer</option>
                                <option value="Product Update">Product Update</option>
                                <option value="Agency Announcement">Agency Announcement</option>
                            </select>
                        </div>
                    </div>

                    <div class="em-field">
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;flex-wrap:wrap;gap:6px;">
                            <div style="display:flex;align-items:center;gap:8px;">
                                <label style="margin:0;">Per-Row CSV Source</label>
                                <select id="emPerRowSource" class="em-select" style="width:auto;padding:4px 9px;font-size:12px;" onchange="onPerRowSourceChange()">
                                    <option value="upload">Upload CSV File</option>
                                    <option value="paste">Paste CSV Rows</option>
                                </select>
                            </div>
                            <a href="newsletter_api.php?action=sample_csv_per_row" class="em-btn em-btn-secondary em-btn-sm">
                                <i class="fas fa-download"></i> Download Per-Row Sample CSV
                            </a>
                        </div>

                        <div id="emPerRowUploadBox">
                            <div id="emPerRowDropzone" class="em-dropzone" onclick="document.getElementById('emPerRowCsvInput').click()">
                                <input type="file" id="emPerRowCsvInput" accept=".csv,text/csv" style="display:none;" onchange="uploadCsvFile(this.files[0], 'per_row')">
                                <i class="fas fa-table" style="font-size:26px;color:#024442;margin-bottom:6px;display:block;"></i>
                                <div style="font-size:13px;font-weight:700;color:#0f172a;" id="emPerRowDropzoneTitle">Drop your Per-Row CSV file here or click to browse</div>
                                <div style="font-size:11.5px;color:#64748b;margin-top:3px;">
                                    Required columns: <code>email</code>, <code>subject</code>, <code>email_body</code> &middot; Optional: <code>contact_person</code> / <code>company</code> (supports multi-line text &amp; HTML)
                                </div>
                            </div>
                        </div>

                        <div id="emPerRowPasteBox" style="display:none;">
                            <textarea id="emPerRowPasteInput" class="em-textarea" rows="5" placeholder='contact_person,company,email,subject,email_body&#10;Ahmed Khan,Apex Builders,ahmed@example.com,"Website Refresh for Apex Builders","Hi Ahmed,&#10;&#10;We would love to help modernize Apex Builders..."'></textarea>
                            <button type="button" class="em-btn em-btn-secondary em-btn-sm" style="margin-top:6px;" onclick="parsePastedCsv('per_row')">
                                <i class="fas fa-check"></i> Parse &amp; Preview Pasted Rows
                            </button>
                        </div>

                        <div id="emPerRowStats" class="em-csv-stats"></div>

                        <!-- Clickable Parsed Rows Preview Table -->
                        <div id="emPerRowPreviewWrap" class="em-perrow-preview-wrap" style="display:none;">
                            <div class="em-perrow-preview-head">
                                <span><i class="fas fa-list-ul" style="color:#024442;"></i> Parsed Emails Preview <span style="font-weight:500;color:#64748b;">(click any row to inspect on the right)</span></span>
                                <span id="emPerRowColInfo" style="color:#024442;"></span>
                            </div>
                            <div class="em-perrow-table-scroll">
                                <table class="em-table" style="font-size:12px;">
                                    <thead>
                                        <tr>
                                            <th style="padding:7px 10px;">Contact / Company</th>
                                            <th style="padding:7px 10px;">Email</th>
                                            <th style="padding:7px 10px;">Subject</th>
                                        </tr>
                                    </thead>
                                    <tbody id="emPerRowPreviewBody"></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Pre-Send Spam & Deliverability Check -->
                <div class="em-spam-box">
                    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
                        <strong style="font-size:12.5px;color:#0f172a;"><i class="fas fa-shield-alt" style="color:#024442;"></i> Pre-Send Deliverability &amp; Spam Check</strong>
                        <span id="emSpamBadge" class="em-spam-score good">Score: 100/100</span>
                    </div>
                    <ul id="emSpamList" class="em-spam-list">
                        <li>RFC 8058 One-Click Unsubscribe header + footer link + plain-text part are added automatically.</li>
                    </ul>
                </div>

                <!-- Send Test Email -->
                <div style="margin-top:16px;padding:12px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    <input type="email" id="emTestEmail" class="em-input" style="flex:1 1 200px;padding:7px 11px;font-size:12.5px;" value="<?= htmlspecialchars($email ?? '') ?>" placeholder="Send test email to...">
                    <button type="button" class="em-btn em-btn-secondary" id="emBtnTest" onclick="sendTestEmail()">
                        <i class="fas fa-vial"></i> Send Test Email
                    </button>
                </div>

                <!-- Launch Campaign -->
                <div style="margin-top:16px;padding-top:16px;border-top:1px solid #e2e8f0;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
                    <label style="display:inline-flex;align-items:center;gap:8px;font-size:12.5px;color:#334155;font-weight:600;cursor:pointer;margin:0;">
                        <input type="checkbox" id="emSendFirstBatch" checked>
                        Send first batch right away (rest sent in paced batches)
                    </label>
                    <button type="button" class="em-btn em-btn-primary" id="emBtnLaunch" onclick="launchCampaign()" style="padding:10px 20px;font-size:13.5px;">
                        <i class="fas fa-rocket"></i> Launch Queued Campaign
                    </button>
                </div>
            </div>
        </div>

        <!-- RIGHT: LIVE PERSONALIZED PREVIEW -->
        <div class="em-card" style="position:sticky;top:84px;">
            <div class="em-card-head">
                <h3><i class="fas fa-eye" style="color:#024442;"></i> Live Personalized Preview</h3>
                <div style="display:flex;align-items:center;gap:6px;">
                    <button type="button" class="em-btn em-btn-secondary em-btn-sm" onclick="stepPreview(-1)"><i class="fas fa-chevron-left"></i></button>
                    <span id="emPreviewCounter" style="font-size:11.5px;font-weight:700;color:#475569;min-width:74px;text-align:center;">Sample 1 / 1</span>
                    <button type="button" class="em-btn em-btn-secondary em-btn-sm" onclick="stepPreview(1)"><i class="fas fa-chevron-right"></i></button>
                </div>
            </div>
            <div class="em-card-body" style="padding:14px;">
                <div class="em-preview-frame">
                    <div class="em-preview-meta">
                        <div><strong>To:</strong> <span id="emPrevTo">Ahmed Khan &lt;ahmed@example.com&gt;</span></div>
                        <div><strong>From:</strong> <?= htmlspecialchars($smtpResolved['from_name']) ?> &lt;<?= htmlspecialchars($smtpResolved['from_email'] ?: 'hello@news.graphicafix.com') ?>&gt;</div>
                        <div><strong>Subject:</strong> <span id="emPrevSubject" style="color:#0f172a;font-weight:700;">(Type a subject to preview)</span></div>
                    </div>
                    <div class="em-preview-email">
                        <div class="em-preview-email-top">
                            <img src="<?= htmlspecialchars($previewLogoUrl) ?>" alt="Graphicafix" style="max-height:34px;margin-bottom:8px;">
                            <div style="margin-bottom:6px;">
                                <span id="emPrevCat" style="display:inline-block;background:rgba(255,255,255,0.18);color:#fff;font-size:10px;font-weight:700;text-transform:uppercase;padding:2px 9px;border-radius:10px;">Newsletter</span>
                            </div>
                            <div id="emPrevHeading" style="font-size:16px;font-weight:700;line-height:1.35;">Your Campaign Heading</div>
                        </div>
                        <div id="emPrevBody" class="em-preview-email-body">
                            <p style="color:#94a3b8;">Start typing your personalized message on the left...</p>
                        </div>
                        <div class="em-preview-email-foot">
                            <div style="font-weight:600;color:#475569;"><?= htmlspecialchars($smtpSettings['company_address']) ?></div>
                            <div style="margin-top:3px;">graphicafix.com &middot; <span style="text-decoration:underline;">Unsubscribe</span></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php elseif ($tab === 'subscribers'): ?>
    <!-- ═══════════════════════════════════════════════════════════════════════ -->
    <!-- TAB 3: SUBSCRIBERS & GLOBAL SUPPRESSION LIST                            -->
    <!-- ═══════════════════════════════════════════════════════════════════════ -->
    <div class="em-compose-grid">
        <div class="em-card">
            <div class="em-card-head">
                <h3><i class="fas fa-users" style="color:#024442;"></i> Newsletter Subscribers (<?= count($subscribers) ?>)</h3>
                <input type="text" id="emSubSearch" class="em-input" style="width:200px;padding:6px 10px;font-size:12px;" placeholder="Search subscribers..." oninput="filterSubTable(this.value)">
            </div>
            <div class="em-card-body" style="padding-bottom:12px;">
                <form onsubmit="addSubscriber(event)" style="display:grid;grid-template-columns:1.3fr 1fr 1fr auto;gap:8px;margin-bottom:14px;">
                    <input type="email" id="subNewEmail" class="em-input" placeholder="Email *" required style="padding:7px 10px;font-size:12.5px;">
                    <input type="text" id="subNewName" class="em-input" placeholder="Name" style="padding:7px 10px;font-size:12.5px;">
                    <input type="text" id="subNewCompany" class="em-input" placeholder="Company" style="padding:7px 10px;font-size:12.5px;">
                    <button type="submit" class="em-btn em-btn-primary em-btn-sm"><i class="fas fa-plus"></i> Add</button>
                </form>
            </div>
            <div class="em-table-wrap">
                <table class="em-table" id="emSubTable">
                    <thead>
                        <tr>
                            <th>Subscriber</th>
                            <th>Status</th>
                            <th>Joined</th>
                            <th style="text-align:right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($subscribers)): ?>
                        <tr><td colspan="4" style="text-align:center;padding:30px;color:#94a3b8;">No subscribers found.</td></tr>
                        <?php else: foreach ($subscribers as $s):
                            $sStat = strtolower($s['status'] ?? 'subscribed');
                        ?>
                        <tr data-hay="<?= htmlspecialchars(strtolower(($s['email'] ?? '') . ' ' . ($s['name'] ?? '') . ' ' . ($s['company'] ?? ''))) ?>">
                            <td>
                                <div style="font-weight:700;color:#0f172a;"><?= htmlspecialchars($s['email']) ?></div>
                                <?php if (!empty($s['name']) || !empty($s['company'])): ?>
                                <div style="font-size:11.5px;color:#64748b;"><?= htmlspecialchars(trim(($s['name'] ?? '') . (!empty($s['company']) ? ' · ' . $s['company'] : ''))) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="em-badge <?= $sStat === 'subscribed' ? 'completed' : 'cancelled' ?>">
                                    <?= ucfirst(htmlspecialchars($sStat)) ?>
                                </span>
                            </td>
                            <td style="font-size:12px;color:#64748b;"><?= !empty($s['subscribed_at']) ? date('M d, Y', strtotime($s['subscribed_at'])) : '—' ?></td>
                            <td style="text-align:right;white-space:nowrap;">
                                <button type="button" class="em-btn em-btn-secondary em-btn-sm" onclick="toggleSubscriber(<?= (int)$s['id'] ?>)">
                                    <?= $sStat === 'subscribed' ? 'Unsubscribe' : 'Resubscribe' ?>
                                </button>
                                <button type="button" class="em-btn em-btn-danger em-btn-sm" onclick="deleteSubscriber(<?= (int)$s['id'] ?>)">
                                    <i class="fas fa-trash"></i>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="em-card">
            <div class="em-card-head">
                <h3><i class="fas fa-ban" style="color:#dc2626;"></i> Global Suppression List (<?= count($suppressions) ?>)</h3>
            </div>
            <div class="em-card-body" style="padding-bottom:12px;">
                <p style="font-size:12px;color:#64748b;margin:0 0 10px;">Addresses here are automatically skipped across all CSV uploads, Leads, Clients, and Subscriber campaigns to protect your sender reputation.</p>
                <form onsubmit="addSuppression(event)" style="display:flex;gap:8px;margin-bottom:12px;">
                    <input type="email" id="supNewEmail" class="em-input" placeholder="Email to suppress..." required style="padding:7px 10px;font-size:12.5px;">
                    <button type="submit" class="em-btn em-btn-danger em-btn-sm"><i class="fas fa-ban"></i> Suppress</button>
                </form>
            </div>
            <div class="em-table-wrap">
                <table class="em-table">
                    <thead>
                        <tr>
                            <th>Email</th>
                            <th>Reason</th>
                            <th style="text-align:right;">Remove</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($suppressions)): ?>
                        <tr><td colspan="3" style="text-align:center;padding:24px;color:#94a3b8;">No suppressed addresses yet.</td></tr>
                        <?php else: foreach ($suppressions as $sp): ?>
                        <tr>
                            <td>
                                <div style="font-weight:700;color:#0f172a;font-size:12.5px;"><?= htmlspecialchars($sp['email']) ?></div>
                                <div style="font-size:11px;color:#94a3b8;"><?= !empty($sp['created_at']) ? date('M d, Y', strtotime($sp['created_at'])) : '' ?></div>
                            </td>
                            <td><span class="em-badge cancelled"><?= htmlspecialchars($sp['reason'] ?: 'unsubscribed') ?></span></td>
                            <td style="text-align:right;">
                                <button type="button" class="em-btn em-btn-secondary em-btn-sm" onclick="removeSuppression(<?= (int)$sp['id'] ?>)" title="Allow emailing again">
                                    <i class="fas fa-undo"></i>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <?php elseif ($tab === 'settings' && $canManageSmtp): ?>
    <!-- ═══════════════════════════════════════════════════════════════════════ -->
    <!-- TAB 4: SENDER & ANTI-SPAM SETTINGS                                      -->
    <!-- ═══════════════════════════════════════════════════════════════════════ -->
    <div class="em-compose-grid">
        <div class="em-card">
            <div class="em-card-head">
                <h3><i class="fas fa-server" style="color:#024442;"></i> Marketing SMTP &amp; Rate-Limit Settings</h3>
                <button type="button" class="em-btn em-btn-secondary em-btn-sm" onclick="testSmtpConnection(this)">
                    <i class="fas fa-plug"></i> Test SMTP Connection
                </button>
            </div>
            <div class="em-card-body">
                <form id="emSmtpForm" onsubmit="saveSmtpSettings(event)">
                    <div class="em-field">
                        <label>Sender Mode</label>
                        <select name="sender_mode" id="setSenderMode" class="em-select" onchange="toggleSmtpMode()">
                            <option value="mailbox_account" <?= $smtpSettings['sender_mode'] === 'mailbox_account' ? 'selected' : '' ?>>Use Configured Mailbox (from Mailbox Settings)</option>
                            <option value="custom_smtp" <?= $smtpSettings['sender_mode'] === 'custom_smtp' ? 'selected' : '' ?>>Custom Marketing SMTP (news.graphicafix.com / Brevo / Amazon SES / Resend)</option>
                        </select>
                    </div>

                    <div id="setMailboxBox" class="em-field">
                        <label>Select Mailbox Account</label>
                        <select name="mailbox_account_id" class="em-select">
                            <option value="">Auto-select (prefers marketing@ or @news.)</option>
                            <?php foreach ($mailAccounts as $ma): ?>
                                <option value="<?= (int)$ma['id'] ?>" <?= ((int)$smtpSettings['mailbox_account_id'] === (int)$ma['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($ma['email_address']) ?> (<?= htmlspecialchars($ma['display_name'] ?: $ma['smtp_host']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div style="font-size:11.5px;color:#64748b;margin-top:4px;">From address automatically matches the selected mailbox to preserve strict SPF/DKIM alignment.</div>
                    </div>

                    <div id="setCustomSmtpBox" style="display:none;">
                        <div class="em-preset-bar">
                            <span style="font-size:11.5px;font-weight:700;color:#64748b;align-self:center;">Quick Presets:</span>
                            <button type="button" class="em-btn em-btn-secondary em-btn-sm" onclick="applySmtpPreset('hostinger')">Hostinger (465 SSL)</button>
                            <button type="button" class="em-btn em-btn-secondary em-btn-sm" onclick="applySmtpPreset('brevo')">Brevo (587 TLS · 300/day free)</button>
                            <button type="button" class="em-btn em-btn-secondary em-btn-sm" onclick="applySmtpPreset('ses')">Amazon SES (587 TLS)</button>
                            <button type="button" class="em-btn em-btn-secondary em-btn-sm" onclick="applySmtpPreset('resend')">Resend (465 SSL)</button>
                        </div>

                        <div class="em-form-2col">
                            <div class="em-field">
                                <label>SMTP Host</label>
                                <input type="text" name="smtp_host" id="setSmtpHost" class="em-input" value="<?= htmlspecialchars($smtpSettings['smtp_host']) ?>">
                            </div>
                            <div class="em-form-2col">
                                <div class="em-field">
                                    <label>Port</label>
                                    <input type="number" name="smtp_port" id="setSmtpPort" class="em-input" value="<?= (int)$smtpSettings['smtp_port'] ?>">
                                </div>
                                <div class="em-field">
                                    <label>Encryption</label>
                                    <select name="smtp_encryption" id="setSmtpEnc" class="em-select">
                                        <option value="ssl" <?= $smtpSettings['smtp_encryption'] === 'ssl' ? 'selected' : '' ?>>SSL (465)</option>
                                        <option value="tls" <?= $smtpSettings['smtp_encryption'] === 'tls' ? 'selected' : '' ?>>STARTTLS (587)</option>
                                        <option value="none" <?= $smtpSettings['smtp_encryption'] === 'none' ? 'selected' : '' ?>>None</option>
                                    </select>
                                </div>
                            </div>
                        </div>

                        <div class="em-form-2col">
                            <div class="em-field">
                                <label>SMTP Username</label>
                                <input type="text" name="smtp_username" id="setSmtpUser" class="em-input" value="<?= htmlspecialchars($smtpSettings['smtp_username']) ?>" placeholder="hello@news.graphicafix.com or API user">
                            </div>
                            <div class="em-field">
                                <label>SMTP Password / API Key <?= $smtpSettings['has_password'] ? '<span style="color:#059669;">(Saved)</span>' : '' ?></label>
                                <input type="password" name="smtp_password" class="em-input" placeholder="<?= $smtpSettings['has_password'] ? 'Leave blank to keep saved password' : 'Enter SMTP password / key' ?>">
                            </div>
                        </div>

                        <div class="em-field">
                            <label>From Email Address (must be SPF/DKIM verified on your sending domain)</label>
                            <input type="email" name="from_email" class="em-input" value="<?= htmlspecialchars($smtpSettings['from_email']) ?>" placeholder="hello@news.graphicafix.com">
                        </div>
                    </div>

                    <div class="em-form-2col">
                        <div class="em-field">
                            <label>From Display Name</label>
                            <input type="text" name="from_name" class="em-input" value="<?= htmlspecialchars($smtpSettings['from_name']) ?>">
                        </div>
                        <div class="em-field">
                            <label>Reply-To Email</label>
                            <input type="email" name="reply_to" class="em-input" value="<?= htmlspecialchars($smtpSettings['reply_to']) ?>">
                        </div>
                    </div>

                    <div class="em-field">
                        <label>Company Footer Address (CAN-SPAM / Inbox Trust)</label>
                        <input type="text" name="company_address" class="em-input" value="<?= htmlspecialchars($smtpSettings['company_address']) ?>">
                    </div>

                    <div class="em-form-2col" style="margin-top:8px;">
                        <div class="em-field">
                            <label>Batch Size (emails per cron run)</label>
                            <input type="number" name="batch_size" class="em-input" min="1" max="100" value="<?= (int)$smtpSettings['batch_size'] ?>">
                        </div>
                        <div class="em-field">
                            <label>Pacing Delay Between Emails (ms)</label>
                            <input type="number" name="delay_ms" class="em-input" min="100" max="10000" value="<?= (int)$smtpSettings['delay_ms'] ?>">
                        </div>
                        <div class="em-field">
                            <label>Hourly Sending Cap</label>
                            <input type="number" name="hourly_limit" id="setHourlyLimit" class="em-input" min="1" max="5000" value="<?= (int)$smtpSettings['hourly_limit'] ?>">
                        </div>
                        <div class="em-field">
                            <label>Daily (24h) Sending Cap</label>
                            <input type="number" name="daily_limit" id="setDailyLimit" class="em-input" min="1" max="50000" value="<?= (int)$smtpSettings['daily_limit'] ?>">
                        </div>
                    </div>

                    <button type="submit" class="em-btn em-btn-primary" style="margin-top:6px;">
                        <i class="fas fa-save"></i> Save Marketing Settings
                    </button>
                </form>
            </div>
        </div>

        <div class="em-card">
            <div class="em-card-head">
                <h3><i class="fas fa-shield-alt" style="color:#024442;"></i> Subdomain &amp; Inbox Deliverability Guide</h3>
            </div>
            <div class="em-card-body">
                <div class="em-dns-box">
                    <div style="font-weight:800;color:#0f172a;margin-bottom:6px;">1. Dedicated Subdomain: <code>news.graphicafix.com</code></div>
                    <p style="margin:0 0 10px;line-height:1.55;">
                        <code>news.graphicafix.com</code> is created in Hostinger hPanel. Keep marketing separate from your main <code>@graphicafix.com</code> client/team email reputation:
                    </p>
                    <ul style="margin:0 0 12px;padding-left:18px;line-height:1.6;">
                        <li><strong>Small volume (&le; 90 emails/day):</strong> In Hostinger hPanel &rarr; <em>Emails</em> &rarr; <em>Claim FREE email</em> for <code>news.graphicafix.com</code> and create <code>hello@news.graphicafix.com</code>. Hostinger auto-adds SPF, DKIM, and DMARC records for the subdomain. Keep Daily Cap at <code>90</code> (Hostinger Free limit is 100/24h).</li>
                        <li><strong>High volume (300–50,000+/day):</strong> Verify <code>news.graphicafix.com</code> inside <strong>Brevo</strong> (free 300/day) or <strong>Amazon SES</strong>, paste their DKIM/SPF/DMARC DNS records into Hostinger DNS Zone for <code>news</code>, select the preset on the left, and raise your Hourly/Daily caps.</li>
                    </ul>

                    <div style="font-weight:800;color:#0f172a;margin:12px 0 6px;">2. Automatic Queue Cron (Every 5 Minutes)</div>
                    <code class="em-code">/usr/bin/php /home/u935542951/domains/graphicafix.com/public_html/api/cron_newsletter_queue.php</code>

                    <div style="font-weight:800;color:#0f172a;margin:12px 0 6px;">3. Built-In Anti-Spam Protections Active</div>
                    <ul style="margin:0;padding-left:18px;line-height:1.6;">
                        <li>Authenticated SMTP only (never raw PHP <code>mail()</code>)</li>
                        <li><code>multipart/alternative</code> (plain-text + responsive HTML)</li>
                        <li>RFC 8058 <code>List-Unsubscribe</code> + <code>List-Unsubscribe-Post: One-Click</code> headers</li>
                        <li>HMAC-signed <code>unsubscribe.php</code> + permanent Global Suppression List</li>
                        <li>Paced batch delivery with strict hourly &amp; 24h quota enforcement</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

</div>

<!-- Campaign Delivery Log Modal -->
<div id="emLogModal" class="modal-overlay" onclick="if(event.target===this)closeLogModal()">
    <div class="modal-content" style="max-width:680px;">
        <div class="modal-header" style="background:#024442;color:#fff;padding:18px 22px;display:flex;justify-content:space-between;align-items:center;">
            <h4 style="margin:0;font-size:1.05rem;font-weight:800;color:#fff;" id="emLogTitle">Campaign Delivery Log</h4>
            <button type="button" onclick="closeLogModal()" style="background:none;border:none;color:#fff;font-size:20px;cursor:pointer;">&times;</button>
        </div>
        <div class="modal-body" style="padding:18px 22px;overflow-y:auto;">
            <div id="emLogBody" style="font-size:13px;color:#475569;">Loading...</div>
        </div>
    </div>
</div>

<div id="emToastBox"></div>

<script src="https://cdn.quilljs.com/1.3.6/quill.min.js"></script>
<script>
const EM_CSRF = window.GFX_CSRF_TOKEN || '';
let emQuill = null;
let emCampaignMode = 'template'; // 'template' | 'csv_per_row'
let emCsvToken = '';
let emCsvFilename = '';
let emPerRowCsvToken = '';
let emPerRowCsvFilename = '';
let emMergeFields = ['first_name', 'name', 'email', 'company'];
let emSamples = [
    { email: 'ahmed@example.com', name: 'Ahmed Khan', merge: { email: 'ahmed@example.com', name: 'Ahmed Khan', first_name: 'Ahmed', company: 'Apex Builders', service: 'Brand Identity', offer_code: 'GFX20' } }
];
let emSampleIdx = 0;
let emPerRowSamples = [];
let emPerRowSampleIdx = 0;
let emSpamTimer = null;

function emToast(msg, type = 'success') {
    const box = document.getElementById('emToastBox');
    const el = document.createElement('div');
    const color = type === 'success' ? '#059669' : (type === 'warn' ? '#d97706' : '#dc2626');
    el.style.cssText = `background:#fff;border:1px solid #e2e8f0;border-left:4px solid ${color};border-radius:10px;padding:11px 16px;font-size:13px;font-weight:600;color:#0f172a;box-shadow:0 10px 25px rgba(15,23,42,.12);max-width:360px;`;
    el.textContent = msg;
    box.appendChild(el);
    setTimeout(() => { el.style.opacity = '0'; el.style.transition = 'opacity .25s'; setTimeout(() => el.remove(), 260); }, 3600);
}

async function emApiPost(action, formDataOrObj) {
    const fd = (formDataOrObj instanceof FormData) ? formDataOrObj : new FormData();
    if (!(formDataOrObj instanceof FormData) && formDataOrObj) {
        Object.entries(formDataOrObj).forEach(([k, v]) => fd.append(k, v));
    }
    fd.append('action', action);
    if (!fd.has('_csrf_token') && EM_CSRF) fd.append('_csrf_token', EM_CSRF);
    const resp = await fetch('newsletter_api.php', { method: 'POST', body: fd });
    const raw = await resp.text();
    try { return JSON.parse(raw.trim()); }
    catch (_) {
        const a = raw.indexOf('{'), b = raw.lastIndexOf('}');
        if (a !== -1 && b > a) return JSON.parse(raw.slice(a, b + 1));
        return { ok: false, message: 'Unexpected server response.' };
    }
}

// ── Campaign Queue Actions ──
async function processBatchNow(cid, btn) {
    const orig = btn ? btn.innerHTML : '';
    if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sending...'; }
    const res = await emApiPost('process_batch', { campaign_id: cid });
    if (res.ok) {
        emToast(res.message || `Batch complete: ${res.sent || 0} sent, ${res.failed || 0} failed, ${res.skipped || 0} skipped.`, res.quota_reached ? 'warn' : 'success');
        setTimeout(() => location.reload(), 900);
    } else {
        emToast(res.error || res.message || 'Batch failed', 'error');
        if (btn) { btn.disabled = false; btn.innerHTML = orig; }
    }
}

async function setCampaignStatus(cid, status) {
    const res = await emApiPost('campaign_status', { campaign_id: cid, status });
    if (res.ok) { emToast(res.message); setTimeout(() => location.reload(), 650); }
    else emToast(res.message || 'Failed to update campaign', 'error');
}

async function retryFailed(cid) {
    const res = await emApiPost('retry_failed', { campaign_id: cid });
    if (res.ok) { emToast(res.message); setTimeout(() => location.reload(), 650); }
    else emToast(res.message || 'Retry failed', 'error');
}

async function openCampaignLog(cid, title) {
    document.getElementById('emLogTitle').textContent = 'Delivery Log: ' + title;
    document.getElementById('emLogBody').innerHTML = '<div style="text-align:center;padding:30px;color:#64748b;"><i class="fas fa-spinner fa-spin"></i> Loading delivery log...</div>';
    document.getElementById('emLogModal').classList.add('active');
    const r = await fetch('newsletter_api.php?action=campaign_log&campaign_id=' + cid);
    const data = await r.json();
    if (!data.ok || !data.rows || !data.rows.length) {
        document.getElementById('emLogBody').innerHTML = '<div style="text-align:center;padding:24px;color:#94a3b8;">No queued recipient log entries for this campaign.</div>';
        return;
    }
    let html = '<table class="em-table"><thead><tr><th>Recipient</th><th>Status</th><th>Time / Error</th></tr></thead><tbody>';
    data.rows.forEach(row => {
        const esc = s => String(s || '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
        const stCls = row.status === 'sent' ? 'completed' : (row.status === 'failed' ? 'failed' : (row.status === 'pending' ? 'queued' : 'skipped'));
        html += `<tr>
            <td>
                <strong>${esc(row.recipient_email)}</strong>
                ${row.recipient_name ? '<div style="font-size:11px;color:#64748b;">' + esc(row.recipient_name) + '</div>' : ''}
                ${row.custom_subject ? '<div style="font-size:11px;color:#024442;margin-top:2px;"><i class="fas fa-tag" style="font-size:10px;"></i> ' + esc(row.custom_subject) + '</div>' : ''}
            </td>
            <td><span class="em-badge ${stCls}">${esc(row.status)}</span></td>
            <td style="font-size:11.5px;color:${row.last_error ? '#dc2626' : '#64748b'};">${row.last_error ? esc(row.last_error) : esc(row.sent_at || 'Pending')}</td>
        </tr>`;
    });
    html += '</tbody></table>';
    document.getElementById('emLogBody').innerHTML = html;
}
function closeLogModal() { document.getElementById('emLogModal').classList.remove('active'); }

// ── Composer, CSV Upload & Live Personalization ──
function renderVarChips() {
    const box = document.getElementById('emVarChips');
    if (!box) return;
    box.innerHTML = '';
    emMergeFields.forEach(f => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'em-var-chip';
        btn.textContent = '{{' + f + '}}';
        btn.onclick = () => insertMergeVar(f);
        box.appendChild(btn);
    });
}

function insertMergeVar(key) {
    const token = '{{' + key + '}}';
    const target = document.getElementById('emInsertTarget')?.value || 'body';
    if (target === 'subject') {
        const inp = document.getElementById('emSubject');
        const pos = inp.selectionStart ?? inp.value.length;
        inp.value = inp.value.slice(0, pos) + token + inp.value.slice(pos);
        inp.focus();
    } else if (emQuill) {
        const range = emQuill.getSelection(true);
        const idx = range ? range.index : emQuill.getLength();
        emQuill.insertText(idx, token);
        emQuill.setSelection(idx + token.length);
    }
    onComposerInput();
}

function renderTemplateJS(tpl, mergeObj, escapeHtml) {
    const norm = {};
    Object.entries(mergeObj || {}).forEach(([k, v]) => { norm[k.toLowerCase().trim()] = String(v ?? ''); });
    if (!norm.first_name && norm.name) norm.first_name = norm.name.trim().split(/\s+/)[0] || '';
    return String(tpl || '').replace(/\{\{\s*([a-zA-Z0-9_]+)(?:\s*\|\s*([^}]*))?\s*\}\}/g, (_, k, fb) => {
        const key = k.toLowerCase();
        let val = (norm[key] || '').trim();
        if (!val) val = (fb && fb.trim()) ? fb.trim() : ((key === 'first_name' || key === 'name') ? 'there' : '');
        if (!escapeHtml) return val;
        return val.replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
    });
}

function escapeHtmlJS(s) {
    return String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
}

function formatCustomBodyPreviewJS(rawBody, mergeObj) {
    const trimmed = String(rawBody || '').trim();
    if (!trimmed) return '';
    const looksHtml = /<\s*(p|br|div|ul|ol|li|table|h[1-6]|a|strong|b|em|i|span)\b/i.test(trimmed);
    if (looksHtml) {
        let rendered = renderTemplateJS(trimmed, mergeObj, true);
        rendered = rendered.replace(/<\s*(script|iframe|object|embed)\b[^>]*>[\s\S]*?<\s*\/\s*\1\s*>/gi, '');
        rendered = rendered.replace(/\son[a-z]+\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+)/gi, '');
        return rendered;
    }
    const rendered = renderTemplateJS(trimmed, mergeObj, false).replace(/\r\n|\r/g, '\n');
    const paras = rendered.split(/\n{2,}/);
    return paras.filter(p => p.trim() !== '').map(p => {
        const safe = escapeHtmlJS(p.trim()).replace(/\n/g, '<br>');
        return `<p style="margin:0 0 14px 0;">${safe}</p>`;
    }).join('\n');
}

function setCampaignMode(mode) {
    emCampaignMode = (mode === 'csv_per_row') ? 'csv_per_row' : 'template';
    document.getElementById('emModeBtnTemplate')?.classList.toggle('active', emCampaignMode === 'template');
    document.getElementById('emModeBtnPerRow')?.classList.toggle('active', emCampaignMode === 'csv_per_row');
    const tplWrap = document.getElementById('emTemplateModeWrap');
    const prWrap  = document.getElementById('emPerRowModeWrap');
    if (tplWrap) tplWrap.style.display = emCampaignMode === 'template' ? 'block' : 'none';
    if (prWrap)  prWrap.style.display  = emCampaignMode === 'csv_per_row' ? 'block' : 'none';
    updateLivePreview();
    runSpamCheck();
}

function syncCategory(val) {
    const s1 = document.getElementById('emCategory');
    const s2 = document.getElementById('emPerRowCategory');
    if (s1 && s1.value !== val) s1.value = val;
    if (s2 && s2.value !== val) s2.value = val;
    updateLivePreview();
}

function onPerRowSourceChange() {
    const src = document.getElementById('emPerRowSource')?.value || 'upload';
    const up  = document.getElementById('emPerRowUploadBox');
    const pa  = document.getElementById('emPerRowPasteBox');
    if (up) up.style.display = src === 'upload' ? 'block' : 'none';
    if (pa) pa.style.display = src === 'paste' ? 'block' : 'none';
}

function getActiveCategory() {
    if (emCampaignMode === 'csv_per_row') {
        return document.getElementById('emPerRowCategory')?.value || 'Outreach';
    }
    return document.getElementById('emCategory')?.value || 'Newsletter';
}

function renderPerRowPreviewTable() {
    const wrap = document.getElementById('emPerRowPreviewWrap');
    const tbody = document.getElementById('emPerRowPreviewBody');
    if (!wrap || !tbody) return;
    if (!emPerRowSamples.length) {
        wrap.style.display = 'none';
        return;
    }
    wrap.style.display = 'block';
    tbody.innerHTML = emPerRowSamples.map((row, idx) => {
        const contactHtml = row.name && row.company && row.name.toLowerCase() !== row.company.toLowerCase()
            ? `${escapeHtmlJS(row.name)} <span style="color:#64748b;">(${escapeHtmlJS(row.company)})</span>`
            : escapeHtmlJS(row.name || row.company || '—');
        const activeCls = idx === emPerRowSampleIdx ? 'active-preview' : '';
        return `<tr class="em-perrow-row ${activeCls}" onclick="selectPerRowSample(${idx})">
            <td style="padding:7px 10px;font-weight:600;">${contactHtml}</td>
            <td style="padding:7px 10px;color:#475569;">${escapeHtmlJS(row.email)}</td>
            <td style="padding:7px 10px;color:#0f172a;">${escapeHtmlJS(row.subject || '')}</td>
        </tr>`;
    }).join('');
}

function selectPerRowSample(idx) {
    if (idx < 0 || idx >= emPerRowSamples.length) return;
    emPerRowSampleIdx = idx;
    renderPerRowPreviewTable();
    updateLivePreview();
    runSpamCheck();
}

function stepPreview(delta) {
    if (emCampaignMode === 'csv_per_row') {
        if (!emPerRowSamples.length) return;
        emPerRowSampleIdx = (emPerRowSampleIdx + delta + emPerRowSamples.length) % emPerRowSamples.length;
        renderPerRowPreviewTable();
        updateLivePreview();
        runSpamCheck();
        return;
    }
    if (!emSamples.length) return;
    emSampleIdx = (emSampleIdx + delta + emSamples.length) % emSamples.length;
    updateLivePreview();
}

function updateLivePreview() {
    const prevSub = document.getElementById('emPrevSubject');
    if (!prevSub) return;
    const cat = getActiveCategory();
    document.getElementById('emPrevCat').textContent = cat;

    if (emCampaignMode === 'csv_per_row') {
        if (!emPerRowSamples.length) {
            document.getElementById('emPreviewCounter').textContent = 'Row 0 / 0';
            document.getElementById('emPrevTo').textContent = 'Upload or paste a Per-Row CSV to preview';
            prevSub.textContent = '(Subject from CSV row)';
            document.getElementById('emPrevHeading').textContent = 'Per-Row Custom Subject';
            document.getElementById('emPrevBody').innerHTML = '<p style="color:#94a3b8;">Upload a CSV with <code>contact_person</code>, <code>company</code>, <code>email</code>, <code>subject</code>, and <code>email_body</code> columns to preview each recipient\'s custom email here.</p>';
            return;
        }
        const sample = emPerRowSamples[emPerRowSampleIdx] || emPerRowSamples[0];
        const merge  = sample.merge || {};
        const renderedSub  = renderTemplateJS(sample.subject || '', merge, false);
        const renderedBody = formatCustomBodyPreviewJS(sample.body || '', merge);

        document.getElementById('emPreviewCounter').textContent = `Row ${emPerRowSampleIdx + 1} / ${emPerRowSamples.length}`;
        document.getElementById('emPrevTo').textContent = (sample.name ? `${sample.name} <${sample.email}>` : sample.email);
        prevSub.textContent = renderedSub || '(Empty subject)';
        document.getElementById('emPrevHeading').textContent = renderedSub || 'Your Campaign Heading';
        document.getElementById('emPrevBody').innerHTML = renderedBody || '<p style="color:#94a3b8;">(Empty email body)</p>';
        return;
    }

    const sample = emSamples[emSampleIdx] || { email: 'sample@example.com', name: 'Sample User', merge: { first_name: 'Alex', name: 'Alex', company: 'Graphicafix' } };
    const merge  = sample.merge || {};
    const subjRaw = document.getElementById('emSubject')?.value || '';
    const bodyRaw = emQuill ? emQuill.root.innerHTML : '';

    const renderedSub  = renderTemplateJS(subjRaw, merge, false);
    const renderedBody = renderTemplateJS(bodyRaw, merge, true);

    document.getElementById('emPreviewCounter').textContent = `Sample ${emSampleIdx + 1} / ${emSamples.length}`;
    document.getElementById('emPrevTo').textContent = (sample.name ? `${sample.name} <${sample.email}>` : sample.email);
    prevSub.textContent = renderedSub || '(Type a subject to preview)';
    document.getElementById('emPrevHeading').textContent = renderedSub || 'Your Campaign Heading';
    document.getElementById('emPrevBody').innerHTML = (renderedBody && renderedBody !== '<p><br></p>')
        ? renderedBody
        : '<p style="color:#94a3b8;">Start typing your personalized message on the left...</p>';
}

function onComposerInput() {
    updateLivePreview();
    clearTimeout(emSpamTimer);
    emSpamTimer = setTimeout(runSpamCheck, 350);
}

async function runSpamCheck() {
    let subj = '';
    let body = '';
    if (emCampaignMode === 'csv_per_row') {
        const sample = emPerRowSamples[emPerRowSampleIdx];
        if (!sample) {
            const badge = document.getElementById('emSpamBadge');
            const list  = document.getElementById('emSpamList');
            if (badge) { badge.className = 'em-spam-score good'; badge.textContent = 'Ready for CSV'; }
            if (list) list.innerHTML = '<li>Upload or paste your Per-Row CSV to run deliverability &amp; spam checks on your custom subjects and bodies.</li>';
            return;
        }
        const merge = sample.merge || {};
        subj = renderTemplateJS(sample.subject || '', merge, false);
        body = formatCustomBodyPreviewJS(sample.body || '', merge);
    } else {
        subj = document.getElementById('emSubject')?.value || '';
        body = emQuill ? emQuill.root.innerHTML : '';
    }
    const fd = new FormData();
    fd.append('subject', subj);
    fd.append('body_html', body);
    const res = await emApiPost('spam_check', fd);
    if (!res.ok || !res.check) return;
    const badge = document.getElementById('emSpamBadge');
    const list  = document.getElementById('emSpamList');
    badge.className = 'em-spam-score ' + res.check.status;
    badge.textContent = `Score: ${res.check.score}/100`;
    list.innerHTML = '';
    if (!res.check.warnings.length) {
        list.innerHTML = '<li style="color:#047857;font-weight:600;">Looks clean! Authenticated SMTP, plain-text fallback, and RFC 8058 One-Click Unsubscribe are ready.</li>';
    } else {
        res.check.warnings.forEach(w => {
            const li = document.createElement('li');
            li.style.color = w.level === 'error' ? '#dc2626' : '#b45309';
            li.textContent = w.msg;
            list.appendChild(li);
        });
    }
}

async function onAudienceChange() {
    const mode = document.getElementById('emAudienceMode')?.value || 'csv_upload';
    document.getElementById('emCsvWrap').style.display       = mode === 'csv_upload' ? 'block' : 'none';
    document.getElementById('emPasteWrap').style.display     = mode === 'paste_list' ? 'block' : 'none';
    const sumBox = document.getElementById('emAudienceSummary');

    if (mode !== 'csv_upload' && mode !== 'paste_list') {
        sumBox.style.display = 'block';
        sumBox.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Loading audience...';
        const r = await fetch('newsletter_api.php?action=preview_audience&audience=' + encodeURIComponent(mode));
        const d = await r.json();
        if (d.ok) {
            sumBox.innerHTML = `<strong>${d.valid_count}</strong> eligible recipient(s) in <strong>${mode}</strong>`
                + (d.skipped_suppressed > 0 ? ` &middot; <span style="color:#b45309;">${d.skipped_suppressed} suppressed skipped</span>` : '');
            emMergeFields = d.merge_fields || ['first_name', 'name', 'email', 'company'];
            if (d.samples && d.samples.length) { emSamples = d.samples; emSampleIdx = 0; }
            renderVarChips();
            updateLivePreview();
        }
    } else {
        sumBox.style.display = 'none';
    }
}

async function uploadCsvFile(file, mode = 'template') {
    if (!file) return;
    const isPerRow = (mode === 'per_row');
    const titleEl  = document.getElementById(isPerRow ? 'emPerRowDropzoneTitle' : 'emDropzoneTitle');
    const statsId  = isPerRow ? 'emPerRowStats' : 'emCsvStats';
    if (isPerRow) emPerRowCsvFilename = file.name; else emCsvFilename = file.name;
    if (titleEl) titleEl.innerHTML = `<i class="fas fa-spinner fa-spin"></i> Parsing ${escapeHtmlJS(file.name)}...`;

    const fd = new FormData();
    fd.append('csv_file', file);
    fd.append('csv_mode', isPerRow ? 'per_row' : 'template');
    const res = await emApiPost('parse_csv', fd);
    if (!res.ok) {
        if (titleEl) titleEl.textContent = isPerRow
            ? 'Drop your Per-Row CSV file here or click to browse'
            : 'Drop your CSV file here or click to browse';
        emToast(res.message || 'Failed to parse CSV', 'error');
        return;
    }

    if (isPerRow) {
        emPerRowCsvToken = res.csv_token;
        emPerRowSamples  = res.samples || [];
        emPerRowSampleIdx = 0;
        if (titleEl) titleEl.innerHTML = `<i class="fas fa-check-circle" style="color:#059669;"></i> Loaded: ${escapeHtmlJS(file.name)}`;
        const colInfo = document.getElementById('emPerRowColInfo');
        if (colInfo) colInfo.textContent = `Mapped: ${res.subject_column || 'subject'} + ${res.body_column || 'email_body'}`;
        renderCsvStats(statsId, res.stats, res.columns);
        renderPerRowPreviewTable();
        updateLivePreview();
        runSpamCheck();
        emToast(`Per-Row CSV ready: ${res.stats.valid_count} custom email(s) parsed.`);
    } else {
        emCsvToken = res.csv_token;
        emMergeFields = res.merge_fields || ['first_name', 'name', 'email', 'company'];
        if (res.samples && res.samples.length) { emSamples = res.samples; emSampleIdx = 0; }
        if (titleEl) titleEl.innerHTML = `<i class="fas fa-check-circle" style="color:#059669;"></i> Loaded: ${escapeHtmlJS(file.name)}`;
        renderCsvStats(statsId, res.stats, res.columns);
        renderVarChips();
        updateLivePreview();
        emToast(`CSV ready: ${res.stats.valid_count} valid personalized recipients found.`);
    }
}

async function parsePastedCsv(mode = 'template') {
    const isPerRow = (mode === 'per_row');
    const txt = document.getElementById(isPerRow ? 'emPerRowPasteInput' : 'emPasteInput')?.value || '';
    const res = await emApiPost('parse_csv', { csv_text: txt, csv_mode: isPerRow ? 'per_row' : 'template' });
    if (!res.ok) { emToast(res.message || 'Could not parse list', 'error'); return; }

    if (isPerRow) {
        emPerRowSamples = res.samples || [];
        emPerRowSampleIdx = 0;
        const colInfo = document.getElementById('emPerRowColInfo');
        if (colInfo) colInfo.textContent = `Mapped: ${res.subject_column || 'subject'} + ${res.body_column || 'email_body'}`;
        renderCsvStats('emPerRowStats', res.stats, res.columns);
        renderPerRowPreviewTable();
        updateLivePreview();
        runSpamCheck();
        emToast(`Parsed ${res.stats.valid_count} custom email row(s).`);
    } else {
        emMergeFields = res.merge_fields || ['first_name', 'name', 'email', 'company'];
        if (res.samples && res.samples.length) { emSamples = res.samples; emSampleIdx = 0; }
        renderCsvStats('emPasteStats', res.stats, res.columns);
        renderVarChips();
        updateLivePreview();
        emToast(`Parsed ${res.stats.valid_count} valid recipient(s).`);
    }
}

function renderCsvStats(targetId, st, cols) {
    const box = document.getElementById(targetId);
    if (!box || !st) return;
    box.innerHTML = `
        <span class="em-csv-chip ok"><i class="fas fa-check"></i> ${st.valid_count} Eligible</span>
        <span class="em-csv-chip">${st.total_rows} Rows</span>
        ${st.duplicate_count > 0 ? `<span class="em-csv-chip warn">${st.duplicate_count} Duplicates removed</span>` : ''}
        ${st.suppressed_count > 0 ? `<span class="em-csv-chip warn">${st.suppressed_count} Suppressed skipped</span>` : ''}
        ${st.invalid_count > 0 ? `<span class="em-csv-chip warn">${st.invalid_count} Invalid skipped</span>` : ''}
        ${st.missing_content_count > 0 ? `<span class="em-csv-chip warn">${st.missing_content_count} Missing subject/body skipped</span>` : ''}
        <span class="em-csv-chip">${(cols || []).length} CSV Columns detected</span>
    `;
}

async function sendTestEmail() {
    const btn = document.getElementById('emBtnTest');
    const orig = btn.innerHTML;
    let payload;
    if (emCampaignMode === 'csv_per_row') {
        const sample = emPerRowSamples[emPerRowSampleIdx];
        if (!sample) {
            emToast('Upload or paste a Per-Row CSV first to test an email.', 'error');
            return;
        }
        payload = {
            test_email: document.getElementById('emTestEmail').value,
            subject: sample.subject || '',
            category: getActiveCategory(),
            body_html: sample.body || '',
            sample_merge: JSON.stringify(sample.merge || {})
        };
    } else {
        const sample = emSamples[emSampleIdx] || { merge: {} };
        payload = {
            test_email: document.getElementById('emTestEmail').value,
            subject: document.getElementById('emSubject').value,
            category: getActiveCategory(),
            body_html: emQuill ? emQuill.root.innerHTML : '',
            sample_merge: JSON.stringify(sample.merge || {})
        };
    }
    btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sending...';
    const res = await emApiPost('send_test', payload);
    btn.disabled = false; btn.innerHTML = orig;
    emToast(res.message || (res.ok ? 'Test sent!' : 'Test failed'), res.ok ? 'success' : 'error');
}

async function launchCampaign() {
    let payload;
    if (emCampaignMode === 'csv_per_row') {
        const src = document.getElementById('emPerRowSource')?.value || 'upload';
        if (src === 'upload' && !emPerRowCsvToken) {
            emToast('Please upload a Per-Row CSV file first.', 'error');
            return;
        }
        if (src === 'paste' && !(document.getElementById('emPerRowPasteInput')?.value || '').trim()) {
            emToast('Please paste your Per-Row CSV rows first.', 'error');
            return;
        }
        if (!confirm('Queue this Per-Row Custom CSV campaign for throttled SMTP delivery? Each recipient will receive their own subject and body from the CSV.')) return;
        payload = {
            campaign_mode: 'csv_per_row',
            audience_mode: src === 'paste' ? 'paste_per_row' : 'csv_per_row',
            campaign_name: document.getElementById('emPerRowCampaignName')?.value || '',
            csv_token: emPerRowCsvToken,
            csv_label: emPerRowCsvFilename || 'Per-Row CSV',
            paste_list: document.getElementById('emPerRowPasteInput')?.value || '',
            category: getActiveCategory(),
            send_first_batch: document.getElementById('emSendFirstBatch')?.checked ? '1' : ''
        };
    } else {
        const mode = document.getElementById('emAudienceMode').value;
        if (mode === 'csv_upload' && !emCsvToken) {
            emToast('Please upload a CSV file first.', 'error');
            return;
        }
        if (!confirm('Queue this personalized email campaign for throttled SMTP delivery?')) return;
        payload = {
            campaign_mode: 'template',
            audience_mode: mode,
            csv_token: emCsvToken,
            csv_label: emCsvFilename || 'CSV Upload',
            paste_list: document.getElementById('emPasteInput')?.value || '',
            subject: document.getElementById('emSubject').value,
            category: getActiveCategory(),
            body_html: emQuill ? emQuill.root.innerHTML : '',
            send_first_batch: document.getElementById('emSendFirstBatch')?.checked ? '1' : ''
        };
    }

    const btn = document.getElementById('emBtnLaunch');
    const orig = btn.innerHTML;
    btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Queuing...';

    const res = await emApiPost('create_campaign', payload);

    if (res.ok) {
        emToast(res.message || 'Campaign queued!');
        setTimeout(() => { window.location.href = 'newsletter.php?tab=broadcasts'; }, 1000);
    } else {
        emToast(res.message || 'Failed to launch campaign', 'error');
        btn.disabled = false; btn.innerHTML = orig;
    }
}

// ── Subscribers & Suppressions ──
function filterSubTable(q) {
    const term = (q || '').toLowerCase().trim();
    document.querySelectorAll('#emSubTable tbody tr[data-hay]').forEach(tr => {
        tr.style.display = (!term || tr.dataset.hay.includes(term)) ? '' : 'none';
    });
}
async function addSubscriber(e) {
    e.preventDefault();
    const res = await emApiPost('add_subscriber', {
        email: document.getElementById('subNewEmail').value,
        name: document.getElementById('subNewName').value,
        company: document.getElementById('subNewCompany').value
    });
    if (res.ok) { emToast(res.message); setTimeout(() => location.reload(), 600); }
    else emToast(res.message || 'Error', 'error');
}
async function toggleSubscriber(id) {
    const res = await emApiPost('toggle_subscriber', { id });
    if (res.ok) { emToast(res.message); setTimeout(() => location.reload(), 600); }
    else emToast(res.message || 'Error', 'error');
}
async function deleteSubscriber(id) {
    if (!confirm('Delete this subscriber?')) return;
    const res = await emApiPost('delete_subscriber', { id });
    if (res.ok) { emToast(res.message); setTimeout(() => location.reload(), 600); }
    else emToast(res.message || 'Error', 'error');
}
async function addSuppression(e) {
    e.preventDefault();
    const res = await emApiPost('add_suppression', { email: document.getElementById('supNewEmail').value });
    if (res.ok) { emToast(res.message); setTimeout(() => location.reload(), 600); }
    else emToast(res.message || 'Error', 'error');
}
async function removeSuppression(id) {
    if (!confirm('Remove from suppression list?')) return;
    const res = await emApiPost('remove_suppression', { id });
    if (res.ok) { emToast(res.message); setTimeout(() => location.reload(), 600); }
    else emToast(res.message || 'Error', 'error');
}

// ── SMTP Settings ──
function toggleSmtpMode() {
    const mode = document.getElementById('setSenderMode')?.value || 'mailbox_account';
    const mb = document.getElementById('setMailboxBox');
    const cs = document.getElementById('setCustomSmtpBox');
    if (mb) mb.style.display = mode === 'mailbox_account' ? 'block' : 'none';
    if (cs) cs.style.display = mode === 'custom_smtp' ? 'block' : 'none';
}
function applySmtpPreset(key) {
    const map = {
        hostinger: { host: 'smtp.hostinger.com', port: 465, enc: 'ssl', hr: 40, day: 90 },
        brevo:     { host: 'smtp-relay.brevo.com', port: 587, enc: 'tls', hr: 100, day: 290 },
        ses:       { host: 'email-smtp.us-east-1.amazonaws.com', port: 587, enc: 'tls', hr: 500, day: 5000 },
        resend:    { host: 'smtp.resend.com', port: 465, enc: 'ssl', hr: 100, day: 1000 }
    };
    const p = map[key];
    if (!p) return;
    document.getElementById('setSmtpHost').value = p.host;
    document.getElementById('setSmtpPort').value = p.port;
    document.getElementById('setSmtpEnc').value  = p.enc;
    document.getElementById('setHourlyLimit').value = p.hr;
    document.getElementById('setDailyLimit').value  = p.day;
    emToast(`Applied ${key.toUpperCase()} preset — enter your username/key and click Save.`);
}
async function saveSmtpSettings(e) {
    e.preventDefault();
    const res = await emApiPost('save_smtp', new FormData(e.target));
    if (res.ok) { emToast(res.message); setTimeout(() => location.reload(), 700); }
    else emToast(res.message || 'Failed to save', 'error');
}
async function testSmtpConnection(btn) {
    const orig = btn.innerHTML;
    btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Testing...';
    const res = await emApiPost('test_smtp', {});
    btn.disabled = false; btn.innerHTML = orig;
    emToast(res.message || (res.ok ? 'Connected!' : 'Failed'), res.ok ? 'success' : 'error');
}

document.addEventListener('DOMContentLoaded', () => {
    toggleSmtpMode();

    const editorEl = document.getElementById('emQuillEditor');
    if (editorEl) {
        emQuill = new Quill('#emQuillEditor', {
            theme: 'snow',
            placeholder: 'Hi {{first_name|there}},\n\nWrite your personalized message here...',
            modules: {
                toolbar: [
                    [{ 'header': [2, 3, false] }],
                    ['bold', 'italic', 'underline'],
                    [{ 'list': 'ordered' }, { 'list': 'bullet' }],
                    ['link'],
                    ['clean']
                ]
            }
        });
        emQuill.on('text-change', onComposerInput);
        renderVarChips();
        updateLivePreview();
        runSpamCheck();

        // Drag & drop support on CSV dropzones
        const dz = document.getElementById('emDropzone');
        if (dz) {
            ['dragenter', 'dragover'].forEach(ev => dz.addEventListener(ev, e => { e.preventDefault(); dz.classList.add('dragover'); }));
            ['dragleave', 'drop'].forEach(ev => dz.addEventListener(ev, e => { e.preventDefault(); dz.classList.remove('dragover'); }));
            dz.addEventListener('drop', e => {
                const file = e.dataTransfer?.files?.[0];
                if (file) uploadCsvFile(file, 'template');
            });
        }
        const prDz = document.getElementById('emPerRowDropzone');
        if (prDz) {
            ['dragenter', 'dragover'].forEach(ev => prDz.addEventListener(ev, e => { e.preventDefault(); prDz.classList.add('dragover'); }));
            ['dragleave', 'drop'].forEach(ev => prDz.addEventListener(ev, e => { e.preventDefault(); prDz.classList.remove('dragover'); }));
            prDz.addEventListener('drop', e => {
                const file = e.dataTransfer?.files?.[0];
                if (file) uploadCsvFile(file, 'per_row');
            });
        }
    }
});
</script>

<?php include('dashboard_footer.php'); ?>
