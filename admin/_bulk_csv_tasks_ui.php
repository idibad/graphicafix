<?php
/**
 * admin/_bulk_csv_tasks_ui.php
 * Reusable CSV Bulk Upload Tasks Component (Modal or Inline Mode)
 *
 * Expected $bulk_csv_config array:
 *   - mode                : 'modal' | 'inline' (default: 'modal')
 *   - users               : array of ['id' => int, 'name' => string, 'role' => string]
 *   - projects            : array of ['id' => int, 'project_name' => string]
 *   - locked_project_id   : int (when > 0, locks all imported tasks to this project)
 *   - locked_project_name : string
 *   - milestones          : array of ['id' => int, 'order_num' => int, 'title' => string]
 *   - current_user_id     : int
 *   - can_complete_task   : bool
 *   - redirect_on_success : string (optional redirect URL after import)
 *   - reload_tab          : string (optional ?tab= param to preserve on reload)
 */

$csv_cfg = isset($bulk_csv_config) && is_array($bulk_csv_config) ? $bulk_csv_config : [];
$csv_mode                = ($csv_cfg['mode'] ?? 'modal') === 'inline' ? 'inline' : 'modal';
$csv_users               = $csv_cfg['users'] ?? [];
$csv_projects            = $csv_cfg['projects'] ?? [];
$csv_locked_project_id   = intval($csv_cfg['locked_project_id'] ?? 0);
$csv_locked_project_name = trim((string)($csv_cfg['locked_project_name'] ?? ''));
$csv_milestones          = $csv_cfg['milestones'] ?? [];
$csv_current_user_id     = intval($csv_cfg['current_user_id'] ?? ($_SESSION['user_id'] ?? 0));
$csv_can_complete        = !empty($csv_cfg['can_complete_task']);
$csv_redirect_url        = (string)($csv_cfg['redirect_on_success'] ?? '');
$csv_reload_tab          = (string)($csv_cfg['reload_tab'] ?? '');
$csv_default_due         = date('Y-m-d', strtotime('+3 days'));
$csv_template_url        = 'task_action.php?download_csv_template=1' . ($csv_locked_project_id > 0 ? '&project_id=' . $csv_locked_project_id : '');

$csv_users_norm = [];
foreach ($csv_users as $u) {
    $uid = intval($u['id'] ?? $u['user_id'] ?? 0);
    if ($uid <= 0) continue;
    $csv_users_norm[] = [
        'id'       => $uid,
        'name'     => (string)($u['name'] ?? ('User #' . $uid)),
        'username' => trim((string)($u['username'] ?? '')),
        'role'     => ucfirst((string)($u['role'] ?? 'Staff'))
    ];
}

$csv_js_config = [
    'mode'              => $csv_mode,
    'lockedProjectId'   => $csv_locked_project_id,
    'currentUserId'     => $csv_current_user_id,
    'canCompleteTask'   => $csv_can_complete,
    'defaultDueDate'    => $csv_default_due,
    'redirectOnSuccess' => $csv_redirect_url,
    'reloadTab'         => $csv_reload_tab
];
?>

<style>
/* ── Bulk CSV Upload Tasks Component ─────────────────────────────────────── */
.csv-shell { font-family: inherit; color: #0f172a; }
.csv-guide-bar { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px; background:#f0fdfa; border:1px solid #b5ded9; border-radius:12px; padding:12px 16px; margin-bottom:14px; }
.csv-guide-text { font-size:12.5px; color:#1e293b; line-height:1.5; flex:1; min-width:240px; }
.csv-guide-text code { background:#fff; border:1px solid #cbd5e1; color:#024442; padding:1px 5px; border-radius:5px; font-size:11.5px; font-weight:700; }
.csv-tpl-btn { background:#024442; color:#fff !important; border:none; border-radius:8px; padding:8px 14px; font-size:12.5px; font-weight:700; text-decoration:none; display:inline-flex; align-items:center; gap:7px; white-space:nowrap; transition:all .15s; }
.csv-tpl-btn:hover { background:#035e5b; color:#fff !important; transform:translateY(-1px); }

.csv-defaults-box { background:#f8fafc; border:1px solid #e2e8f0; border-radius:12px; padding:12px 14px; margin-bottom:14px; }
.csv-defaults-lbl { font-size:11.5px; font-weight:800; color:#024442; text-transform:uppercase; letter-spacing:.04em; margin-bottom:9px; display:flex; align-items:center; gap:6px; flex-wrap:wrap; }
.csv-defaults-grid { display:grid; grid-template-columns:repeat(6, minmax(0, 1fr)); gap:10px; }
@media (max-width: 1100px) { .csv-defaults-grid { grid-template-columns:repeat(3, minmax(0, 1fr)); } }
@media (max-width: 640px)  { .csv-defaults-grid { grid-template-columns:repeat(2, minmax(0, 1fr)); } }

.csv-field-lbl { display:block; font-size:11px; font-weight:700; color:#475569; margin-bottom:4px; }
.csv-ctrl { width:100%; padding:6px 9px; border:1px solid #cbd5e1; border-radius:8px; font-size:12.5px; background:#fff; color:#0f172a; outline:none; height:34px; box-sizing:border-box; transition:border-color .15s; }
.csv-ctrl:focus { border-color:#024442; box-shadow:0 0 0 3px rgba(2,68,66,.08); }

.csv-dropzone { border:2px dashed #cbd5e1; border-radius:14px; background:#fafcfb; padding:26px 20px; text-align:center; cursor:pointer; transition:all .18s ease; position:relative; }
.csv-dropzone:hover, .csv-dropzone.drag-over { border-color:#024442; background:#f0fdfa; }
.csv-drop-icon { width:46px; height:46px; border-radius:12px; background:#e6f4f2; color:#024442; display:inline-flex; align-items:center; justify-content:center; font-size:20px; margin-bottom:10px; }
.csv-drop-title { font-size:14.5px; font-weight:800; color:#0f172a; margin-bottom:4px; }
.csv-drop-sub { font-size:12.5px; color:#64748b; margin:0; }

.csv-file-bar { display:none; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; background:#fff; border:1.5px solid #024442; border-radius:12px; padding:11px 14px; margin-bottom:12px; }
.csv-file-meta { display:flex; align-items:center; gap:10px; min-width:0; }
.csv-file-icon { width:36px; height:36px; border-radius:9px; background:#e6f4f2; color:#024442; display:inline-flex; align-items:center; justify-content:center; font-size:16px; flex-shrink:0; }
.csv-file-name { font-size:13.5px; font-weight:800; color:#0f172a; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.csv-file-size { font-size:11.5px; color:#64748b; }

.csv-btn-soft { background:#fff; border:1px solid #cbd5e1; color:#334155; font-size:12.5px; font-weight:700; padding:6px 12px; border-radius:8px; cursor:pointer; display:inline-flex; align-items:center; gap:5px; transition:all .14s; text-decoration:none; }
.csv-btn-soft:hover { border-color:#024442; color:#024442; background:#f8fafc; }

.csv-preview-section { display:none; margin-top:12px; }
.csv-summary-pills { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px; margin-bottom:10px; }
.csv-pills-left { display:flex; align-items:center; gap:7px; flex-wrap:wrap; }
.csv-pill { display:inline-flex; align-items:center; gap:5px; font-size:12px; font-weight:700; padding:4px 10px; border-radius:20px; }
.csv-pill.ok   { background:#dcfce7; color:#15803d; border:1px solid #bbf7d0; }
.csv-pill.warn { background:#fef3c7; color:#b45309; border:1px solid #fde68a; }
.csv-pill.err  { background:#fee2e2; color:#b91c1c; border:1px solid #fecaca; }

.csv-table-wrap { border:1px solid #e2e8f0; border-radius:12px; overflow:auto; max-height:310px; background:#fff; }
.csv-table { width:100%; border-collapse:collapse; min-width:780px; font-size:12.5px; }
.csv-table thead th { position:sticky; top:0; z-index:2; background:#f8fafc; color:#475569; font-size:11px; font-weight:800; text-transform:uppercase; letter-spacing:.04em; padding:9px 10px; border-bottom:1px solid #e2e8f0; text-align:left; white-space:nowrap; }
.csv-table tbody td { padding:8px 10px; border-bottom:1px solid #f1f5f9; vertical-align:top; color:#0f172a; }
.csv-table tbody tr.row-err { background:#fef2f2; }
.csv-table tbody tr.row-warn { background:#fffbeb; }
.csv-status-dot { display:inline-flex; align-items:center; gap:4px; font-size:11px; font-weight:700; padding:2px 7px; border-radius:6px; white-space:nowrap; }
.csv-status-dot.valid { background:#dcfce7; color:#15803d; }
.csv-status-dot.warning { background:#fef3c7; color:#b45309; }
.csv-status-dot.error { background:#fee2e2; color:#b91c1c; }
.csv-warn-note { font-size:11px; color:#b45309; margin-top:3px; line-height:1.35; }
.csv-err-note  { font-size:11px; color:#b91c1c; margin-top:3px; line-height:1.35; }
.csv-grp-chip  { display:inline-block; background:#e6f4f2; color:#024442; border:1px solid #b5ded9; font-size:10px; font-weight:800; padding:1px 6px; border-radius:8px; margin-left:4px; }

.csv-error-banner { display:none; background:#fef2f2; border:1px solid #fecaca; color:#b91c1c; border-radius:10px; padding:11px 14px; font-size:13px; font-weight:600; margin-top:12px; }
.csv-loading-bar { display:none; align-items:center; gap:10px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:12px 14px; font-size:13px; font-weight:600; color:#334155; margin-top:12px; }

.csv-footer-bar { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px; margin-top:16px; padding-top:14px; border-top:1px solid #e2e8f0; }
.csv-email-toggle { display:inline-flex; align-items:center; gap:7px; font-size:12.5px; font-weight:600; color:#334155; cursor:pointer; user-select:none; margin:0; }
.csv-email-toggle input { width:15px; height:15px; accent-color:#024442; cursor:pointer; }
.csv-submit-btn { background:#024442; color:#fff; border:none; border-radius:9px; padding:9px 20px; font-size:13.5px; font-weight:700; display:inline-flex; align-items:center; gap:7px; cursor:pointer; transition:all .16s; }
.csv-submit-btn:hover:not(:disabled) { background:#035e5b; transform:translateY(-1px); }
.csv-submit-btn:disabled { opacity:.55; cursor:not-allowed; }
</style>

<?php ob_start(); ?>
<div class="csv-shell" id="csvUploadShell">
    <!-- Guide + Template Download -->
    <div class="csv-guide-bar">
        <div class="csv-guide-text">
            <strong>CSV Columns:</strong>
            <code>title*</code>, <code>description</code>, <code>task_type</code>,
            <code><?= $csv_locked_project_id > 0 ? 'milestone' : 'project' ?></code>,
            <code>assignees</code>, <code>priority</code>, <code>status</code>, <code>due_date</code>, <code>estimated_hours</code>
            <div style="margin-top:4px;font-size:12px;color:#475569;">
                Validate assignees by <strong>username</strong> (e.g. <code>ali</code> or <code>@ali</code>; separate multiple with <code>;</code> for a Grouped Task). Blank cells use the Default Assignee; invalid usernames are flagged and skipped. Up to 500 tasks per CSV.
            </div>
        </div>
        <a href="<?= htmlspecialchars($csv_template_url) ?>" class="csv-tpl-btn" download>
            <i class="fas fa-file-download"></i>
            <span>Download Sample CSV</span>
        </a>
    </div>

    <!-- Fallback Defaults -->
    <div class="csv-defaults-box">
        <div class="csv-defaults-lbl">
            <i class="fas fa-sliders-h"></i>
            <span>Fallback Defaults (Used if a CSV column is blank)</span>
            <?php if ($csv_locked_project_id > 0 && $csv_locked_project_name !== ''): ?>
            <span style="background:#024442;color:#fff;padding:2px 8px;border-radius:12px;font-size:10.5px;text-transform:none;letter-spacing:0;">
                Locked Project: <?= htmlspecialchars($csv_locked_project_name) ?>
            </span>
            <?php endif; ?>
        </div>
        <div class="csv-defaults-grid">
            <?php if ($csv_locked_project_id <= 0): ?>
            <div>
                <label class="csv-field-lbl">Default Project</label>
                <select id="csvDefProject" class="csv-ctrl" onchange="BulkCsvTasks.repreview()">
                    <option value="">General (No Project)</option>
                    <?php foreach ($csv_projects as $p): ?>
                    <option value="<?= intval($p['id']) ?>"><?= htmlspecialchars($p['project_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php else: ?>
            <div>
                <label class="csv-field-lbl">Default Milestone</label>
                <select id="csvDefMilestone" class="csv-ctrl" onchange="BulkCsvTasks.repreview()">
                    <option value="">General (No Milestone)</option>
                    <?php foreach ($csv_milestones as $m): ?>
                    <option value="<?= intval($m['id']) ?>">Phase <?= intval($m['order_num']) ?>: <?= htmlspecialchars($m['title']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>

            <div>
                <label class="csv-field-lbl">Default Assignee</label>
                <select id="csvDefAssignee" class="csv-ctrl" onchange="BulkCsvTasks.repreview()">
                    <?php foreach ($csv_users_norm as $u): ?>
                    <option value="<?= intval($u['id']) ?>" <?= intval($u['id']) === $csv_current_user_id ? 'selected' : '' ?>>
                        <?= htmlspecialchars($u['name'] . ($u['username'] !== '' ? ' (@' . $u['username'] . ')' : '')) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="csv-field-lbl">Default Category</label>
                <input type="text" id="csvDefType" class="csv-ctrl" value="Design" placeholder="Design, Dev..." onchange="BulkCsvTasks.repreview()">
            </div>

            <div>
                <label class="csv-field-lbl">Default Priority</label>
                <select id="csvDefPriority" class="csv-ctrl" onchange="BulkCsvTasks.repreview()">
                    <option value="Low">Low</option>
                    <option value="Medium" selected>Medium</option>
                    <option value="High">High</option>
                </select>
            </div>

            <div>
                <label class="csv-field-lbl">Default Status</label>
                <select id="csvDefStatus" class="csv-ctrl" onchange="BulkCsvTasks.repreview()">
                    <option value="Pending">To-do</option>
                    <option value="In Progress">In Progress</option>
                    <option value="In Review">Review Ready</option>
                    <?php if ($csv_can_complete): ?>
                    <option value="Completed">Completed</option>
                    <?php endif; ?>
                </select>
            </div>

            <div>
                <label class="csv-field-lbl">Default Due Date</label>
                <input type="date" id="csvDefDue" class="csv-ctrl" value="<?= htmlspecialchars($csv_default_due) ?>" onchange="BulkCsvTasks.repreview()">
            </div>
        </div>
    </div>

    <!-- Hidden File Input -->
    <input type="file" id="csvFileInput" accept=".csv,text/csv" style="display:none;" onchange="BulkCsvTasks.handleFileSelect(this.files)">

    <!-- Selected File Pill -->
    <div class="csv-file-bar" id="csvFileBar">
        <div class="csv-file-meta">
            <div class="csv-file-icon"><i class="fas fa-file-csv"></i></div>
            <div style="min-width:0;">
                <div class="csv-file-name" id="csvFileName">tasks.csv</div>
                <div class="csv-file-size" id="csvFileSize">0 KB</div>
            </div>
        </div>
        <div style="display:flex;gap:8px;align-items:center;">
            <button type="button" class="csv-btn-soft" onclick="document.getElementById('csvFileInput').click()">
                <i class="fas fa-exchange-alt"></i> Change File
            </button>
            <button type="button" class="csv-btn-soft" style="color:#dc2626;" onclick="BulkCsvTasks.resetFile()">
                <i class="fas fa-times"></i> Remove
            </button>
        </div>
    </div>

    <!-- Drag & Drop Zone -->
    <div class="csv-dropzone" id="csvDropzone"
         onclick="document.getElementById('csvFileInput').click()"
         ondragover="BulkCsvTasks.onDragOver(event)"
         ondragleave="BulkCsvTasks.onDragLeave(event)"
         ondrop="BulkCsvTasks.onDrop(event)">
        <div class="csv-drop-icon"><i class="fas fa-cloud-upload-alt"></i></div>
        <div class="csv-drop-title">Drop your CSV file here, or click to browse</div>
        <p class="csv-drop-sub">Supports UTF-8 CSV exported from Excel or Google Sheets (max 5 MB, 500 rows)</p>
    </div>

    <!-- Loading Indicator -->
    <div class="csv-loading-bar" id="csvLoadingBar">
        <i class="fas fa-spinner fa-spin" style="color:#024442;"></i>
        <span id="csvLoadingText">Validating CSV rows...</span>
    </div>

    <!-- Error Banner -->
    <div class="csv-error-banner" id="csvErrorBanner"></div>

    <!-- Validation Preview Table -->
    <div class="csv-preview-section" id="csvPreviewSection">
        <div class="csv-summary-pills">
            <div class="csv-pills-left" id="csvSummaryPills"></div>
            <span id="csvPreviewNote" style="font-size:11.5px;color:#64748b;font-weight:600;"></span>
        </div>
        <div class="csv-table-wrap">
            <table class="csv-table">
                <thead>
                    <tr>
                        <th style="width:52px;">Row</th>
                        <th style="width:92px;">Check</th>
                        <th style="min-width:190px;">Task Title</th>
                        <th>Category</th>
                        <th><?= $csv_locked_project_id > 0 ? 'Milestone' : 'Project' ?></th>
                        <th>Assignee(s)</th>
                        <th>Priority</th>
                        <th>Status</th>
                        <th>Due Date</th>
                        <th>Est.</th>
                    </tr>
                </thead>
                <tbody id="csvPreviewBody"></tbody>
            </table>
        </div>
    </div>

    <!-- Footer Bar -->
    <div class="csv-footer-bar">
        <label class="csv-email-toggle" title="When enabled, each assigned member receives ONE consolidated digest email listing all imported tasks assigned to them.">
            <input type="checkbox" id="csvSendEmails" checked>
            <span>Send consolidated email notification to assignees</span>
        </label>

        <div style="display:flex;align-items:center;gap:10px;">
            <?php if ($csv_mode === 'modal'): ?>
            <button type="button" class="csv-btn-soft" data-bs-dismiss="modal" style="padding:8px 16px;">Cancel</button>
            <?php else: ?>
            <a href="tasks.php" class="csv-btn-soft" style="padding:8px 16px;">Cancel</a>
            <?php endif; ?>
            <button type="button" class="csv-submit-btn" id="csvImportBtn" disabled onclick="BulkCsvTasks.importNow()">
                <i class="fas fa-file-import"></i>
                <span id="csvImportBtnLabel">Import CSV Tasks</span>
            </button>
        </div>
    </div>
</div>
<?php $csv_inner_html = ob_get_clean(); ?>

<?php if ($csv_mode === 'modal'): ?>
<div class="modal fade" id="bulkCsvTasksModal" tabindex="-1" aria-labelledby="bulkCsvTasksModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable">
        <div class="modal-content modern-modal-card" style="border-radius:16px;border:1px solid #e2e8f0;box-shadow:0 22px 50px rgba(15,23,42,.18);">
            <div class="modal-header" style="border-bottom:1px solid #f1f5f9;padding:18px 24px;">
                <div class="d-flex align-items-center gap-2">
                    <div class="modal-header-icon" style="width:40px;height:40px;background:#e6f4f2;color:#024442;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:17px;">
                        <i class="fas fa-file-csv"></i>
                    </div>
                    <div>
                        <h5 class="modal-title mb-0" id="bulkCsvTasksModalLabel" style="font-size:17px;font-weight:800;color:#0f172a;">Bulk Upload Tasks (CSV)</h5>
                        <p class="modal-subtitle mb-0" style="font-size:12.5px;color:#64748b;">
                            <?= $csv_locked_project_id > 0 && $csv_locked_project_name !== ''
                                ? ('Import multiple tasks from a CSV file into ' . htmlspecialchars($csv_locked_project_name))
                                : 'Upload a CSV spreadsheet to preview, validate, and bulk create tasks' ?>
                        </p>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <?= $csv_inner_html ?>
            </div>
        </div>
    </div>
</div>
<?php else: ?>
<div style="background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:24px 28px;max-width:1160px;box-shadow:0 2px 10px rgba(15,23,42,.04);">
    <?= $csv_inner_html ?>
</div>
<?php endif; ?>

<script>
(function() {
    const CFG = <?= json_encode($csv_js_config, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

    let selectedFile = null;
    let validCount = 0;
    let isBusy = false;
    let bsCsvModal = null;

    function notify(msg, type = 'success') {
        if (typeof window.showToast === 'function') {
            window.showToast(msg, type);
            return;
        }
        let shelf = document.getElementById('csvFallbackToastShelf');
        if (!shelf) {
            shelf = document.createElement('div');
            shelf.id = 'csvFallbackToastShelf';
            shelf.style.cssText = 'position:fixed;bottom:22px;right:22px;z-index:9999;display:flex;flex-direction:column;gap:8px;';
            document.body.appendChild(shelf);
        }
        const el = document.createElement('div');
        el.style.cssText = 'padding:11px 16px;border-radius:10px;font-size:13px;font-weight:700;color:#fff;box-shadow:0 10px 25px rgba(0,0,0,.15);' +
            (type === 'error' ? 'background:#dc2626;' : 'background:#024442;');
        el.textContent = msg;
        shelf.appendChild(el);
        setTimeout(() => el.remove(), 3800);
    }

    function escHtml(str) {
        return String(str == null ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function formatBytes(bytes) {
        if (bytes < 1024) return bytes + ' B';
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
        return (bytes / (1024 * 1024)).toFixed(2) + ' MB';
    }

    function showError(msg) {
        const el = document.getElementById('csvErrorBanner');
        if (!el) return;
        if (msg) {
            el.innerHTML = '<i class="fas fa-exclamation-triangle me-2"></i>' + escHtml(msg);
            el.style.display = 'block';
        } else {
            el.style.display = 'none';
            el.innerHTML = '';
        }
    }

    function setLoading(show, text = 'Validating CSV rows...') {
        const bar = document.getElementById('csvLoadingBar');
        const txt = document.getElementById('csvLoadingText');
        if (bar) bar.style.display = show ? 'flex' : 'none';
        if (txt) txt.textContent = text;
    }

    function setImportBtnState() {
        const btn = document.getElementById('csvImportBtn');
        const lbl = document.getElementById('csvImportBtnLabel');
        if (!btn || !lbl) return;
        if (isBusy) {
            btn.disabled = true;
            return;
        }
        btn.disabled = !selectedFile || validCount <= 0;
        lbl.textContent = validCount > 0
            ? `Import ${validCount} ${validCount === 1 ? 'Task' : 'Tasks'}`
            : 'Import CSV Tasks';
    }

    function buildFormData(dryRun) {
        const fd = new FormData();
        fd.append('ajax_action', 'bulk_import_csv');
        fd.append('dry_run', dryRun ? '1' : '0');
        fd.append('csv_file', selectedFile);
        fd.append('locked_project_id', String(CFG.lockedProjectId || 0));
        fd.append('default_project_id', document.getElementById('csvDefProject')?.value || '0');
        fd.append('default_milestone_id', document.getElementById('csvDefMilestone')?.value || '0');
        fd.append('default_assignee_id', document.getElementById('csvDefAssignee')?.value || String(CFG.currentUserId || 0));
        fd.append('default_task_type', document.getElementById('csvDefType')?.value || 'Design');
        fd.append('default_priority', document.getElementById('csvDefPriority')?.value || 'Medium');
        fd.append('default_status', document.getElementById('csvDefStatus')?.value || 'Pending');
        fd.append('default_due_date', document.getElementById('csvDefDue')?.value || CFG.defaultDueDate);
        fd.append('send_emails', document.getElementById('csvSendEmails')?.checked ? '1' : '0');
        return fd;
    }

    function renderPreview(res) {
        const sec   = document.getElementById('csvPreviewSection');
        const pills = document.getElementById('csvSummaryPills');
        const note  = document.getElementById('csvPreviewNote');
        const tbody = document.getElementById('csvPreviewBody');
        if (!sec || !pills || !tbody) return;

        validCount = parseInt(res.valid_count || 0, 10);
        const warnCnt = parseInt(res.warning_count || 0, 10);
        const skipCnt = parseInt(res.skipped_count || 0, 10);

        let pillsHtml = `<span class="csv-pill ok"><i class="fas fa-check-circle"></i> ${validCount} valid</span>`;
        if (warnCnt > 0) pillsHtml += `<span class="csv-pill warn"><i class="fas fa-exclamation-circle"></i> ${warnCnt} with warnings</span>`;
        if (skipCnt > 0) pillsHtml += `<span class="csv-pill err"><i class="fas fa-ban"></i> ${skipCnt} skipped</span>`;
        pills.innerHTML = pillsHtml;

        const shown = (res.preview_rows || []).length;
        const total = parseInt(res.total_preview || shown, 10);
        if (note) {
            note.textContent = total > shown ? `Showing first ${shown} of ${total} rows (all valid rows will import)` : `${total} row(s) inspected`;
        }

        const isLockedProj = CFG.lockedProjectId > 0;
        tbody.innerHTML = (res.preview_rows || []).map(r => {
            if (r.status === 'error') {
                return `
                <tr class="row-err">
                    <td>#${r.row_num}</td>
                    <td><span class="csv-status-dot error">Skipped</span></td>
                    <td colspan="8">
                        <strong>${escHtml(r.title)}</strong>
                        <div class="csv-err-note">${escHtml(r.message || 'Invalid row')}</div>
                    </td>
                </tr>`;
            }
            const warns = (r.warnings || []).length
                ? `<div class="csv-warn-note"><i class="fas fa-exclamation-triangle me-1"></i>${escHtml(r.warnings.join(' · '))}</div>`
                : '';
            const descLine = r.description
                ? `<div style="font-size:11px;color:#64748b;margin-top:2px;">${escHtml(r.description.length > 70 ? r.description.slice(0, 70) + '...' : r.description)}</div>`
                : '';
            const grpTag = r.is_group ? '<span class="csv-grp-chip">Group</span>' : '';
            const badgeCls = r.status === 'warning' ? 'warning' : 'valid';
            const badgeLbl = r.status === 'warning' ? 'Warning' : 'Ready';

            return `
            <tr class="${r.status === 'warning' ? 'row-warn' : ''}">
                <td>#${r.row_num}</td>
                <td><span class="csv-status-dot ${badgeCls}">${badgeLbl}</span></td>
                <td>
                    <strong>${escHtml(r.title)}</strong>
                    ${descLine}
                    ${warns}
                </td>
                <td>${escHtml(r.task_type || 'Design')}</td>
                <td>${escHtml(isLockedProj ? (r.milestone_name || '—') : (r.project_name || 'General'))}</td>
                <td>${escHtml(r.assignees_label || '—')}${grpTag}</td>
                <td>${escHtml(r.priority || 'Medium')}</td>
                <td>${escHtml(r.task_status || 'Pending')}</td>
                <td style="white-space:nowrap;">${escHtml(r.due_date || '—')}</td>
                <td>${Number(r.estimated_hours || 0)}h</td>
            </tr>`;
        }).join('');

        sec.style.display = 'block';
        setImportBtnState();
    }

    function runDryRunPreview() {
        if (!selectedFile) return;
        showError('');
        setLoading(true, 'Parsing & validating CSV rows...');
        isBusy = true;
        setImportBtnState();

        fetch('task_action.php', { method: 'POST', body: buildFormData(true) })
            .then(r => r.json())
            .then(res => {
                isBusy = false;
                setLoading(false);
                if (res && res.success) {
                    renderPreview(res);
                } else {
                    validCount = 0;
                    const sec = document.getElementById('csvPreviewSection');
                    if (sec) sec.style.display = 'none';
                    showError((res && res.message) || 'Could not parse CSV file.');
                    setImportBtnState();
                }
            })
            .catch(() => {
                isBusy = false;
                validCount = 0;
                setLoading(false);
                showError('Network error while validating CSV file.');
                setImportBtnState();
            });
    }

    window.BulkCsvTasks = {
        onDragOver: function(e) {
            e.preventDefault();
            e.stopPropagation();
            document.getElementById('csvDropzone')?.classList.add('drag-over');
        },

        onDragLeave: function(e) {
            e.preventDefault();
            document.getElementById('csvDropzone')?.classList.remove('drag-over');
        },

        onDrop: function(e) {
            e.preventDefault();
            e.stopPropagation();
            document.getElementById('csvDropzone')?.classList.remove('drag-over');
            if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) {
                this.handleFileSelect(e.dataTransfer.files);
            }
        },

        handleFileSelect: function(fileList) {
            if (!fileList || !fileList.length) return;
            const file = fileList[0];
            const ext = (file.name.split('.').pop() || '').toLowerCase();
            if (ext !== 'csv' && ext !== 'txt') {
                showError('Please select a .csv file.');
                return;
            }
            if (file.size > 5 * 1024 * 1024) {
                showError('File is too large. Maximum allowed size is 5 MB.');
                return;
            }

            selectedFile = file;
            validCount = 0;

            const nameEl = document.getElementById('csvFileName');
            const sizeEl = document.getElementById('csvFileSize');
            const barEl  = document.getElementById('csvFileBar');
            const dropEl = document.getElementById('csvDropzone');
            if (nameEl) nameEl.textContent = file.name;
            if (sizeEl) sizeEl.textContent = formatBytes(file.size);
            if (barEl)  barEl.style.display = 'flex';
            if (dropEl) dropEl.style.display = 'none';

            runDryRunPreview();
        },

        repreview: function() {
            if (selectedFile && !isBusy) {
                runDryRunPreview();
            }
        },

        resetFile: function() {
            selectedFile = null;
            validCount = 0;
            const inp  = document.getElementById('csvFileInput');
            const bar  = document.getElementById('csvFileBar');
            const drop = document.getElementById('csvDropzone');
            const sec  = document.getElementById('csvPreviewSection');
            if (inp)  inp.value = '';
            if (bar)  bar.style.display = 'none';
            if (drop) drop.style.display = 'block';
            if (sec)  sec.style.display = 'none';
            showError('');
            setLoading(false);
            setImportBtnState();
        },

        importNow: function() {
            if (!selectedFile || validCount <= 0 || isBusy) return;
            isBusy = true;
            showError('');
            setLoading(true, `Importing ${validCount} task(s) into database...`);
            const lbl = document.getElementById('csvImportBtnLabel');
            if (lbl) lbl.textContent = `Importing ${validCount}...`;
            setImportBtnState();

            fetch('task_action.php', { method: 'POST', body: buildFormData(false) })
                .then(r => r.json())
                .then(res => {
                    if (res && res.success) {
                        setLoading(false);
                        notify(res.message || `${res.created_count || validCount} tasks imported successfully!`);
                        if (bsCsvModal) bsCsvModal.hide();
                        setTimeout(() => {
                            if (CFG.redirectOnSuccess) {
                                window.location.href = CFG.redirectOnSuccess;
                            } else if (CFG.reloadTab) {
                                const url = new URL(window.location.href);
                                url.searchParams.set('tab', CFG.reloadTab);
                                window.location.href = url.toString();
                            } else {
                                window.location.reload();
                            }
                        }, 450);
                    } else {
                        isBusy = false;
                        setLoading(false);
                        showError((res && res.message) || 'CSV import failed.');
                        setImportBtnState();
                    }
                })
                .catch(() => {
                    isBusy = false;
                    setLoading(false);
                    showError('Network error while importing CSV tasks.');
                    setImportBtnState();
                });
        }
    };

    window.openBulkCsvTasksModal = function(preselectedStatus = 'Pending') {
        if (typeof window.CAN_CREATE_TASK !== 'undefined' && !window.CAN_CREATE_TASK) {
            notify('Restricted: Only Super Admins, Admins, and Project Managers can import tasks.', 'error');
            return;
        }
        const modalEl = document.getElementById('bulkCsvTasksModal');
        if (!modalEl) return;
        const stEl = document.getElementById('csvDefStatus');
        if (stEl && preselectedStatus) stEl.value = preselectedStatus;
        window.BulkCsvTasks.resetFile();
        if (!bsCsvModal) bsCsvModal = new bootstrap.Modal(modalEl);
        bsCsvModal.show();
    };
})();
</script>
