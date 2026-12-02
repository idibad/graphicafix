<?php
/**
 * admin/_bulk_tasks_ui.php
 * Reusable Bulk Add Tasks Component (Modal or Inline Mode)
 *
 * Expected $bulk_tasks_config array (all keys optional with safe fallbacks):
 *   - mode                : 'modal' | 'inline' (default: 'modal')
 *   - users               : array of ['id' => int, 'name' => string, 'role' => string]
 *   - projects            : array of ['id' => int, 'project_name' => string]
 *   - locked_project_id   : int (when > 0, locks all tasks to this project)
 *   - locked_project_name : string
 *   - milestones          : array of ['id' => int, 'order_num' => int, 'title' => string]
 *   - current_user_id     : int
 *   - can_complete_task   : bool
 *   - redirect_on_success : string (optional redirect URL after creation)
 *   - reload_tab          : string (optional ?tab= param to preserve on reload)
 */

$bt_cfg = isset($bulk_tasks_config) && is_array($bulk_tasks_config) ? $bulk_tasks_config : [];
$bt_mode                = ($bt_cfg['mode'] ?? 'modal') === 'inline' ? 'inline' : 'modal';
$bt_users               = $bt_cfg['users'] ?? [];
$bt_projects            = $bt_cfg['projects'] ?? [];
$bt_locked_project_id   = intval($bt_cfg['locked_project_id'] ?? 0);
$bt_locked_project_name = trim((string)($bt_cfg['locked_project_name'] ?? ''));
$bt_milestones          = $bt_cfg['milestones'] ?? [];
$bt_current_user_id     = intval($bt_cfg['current_user_id'] ?? ($_SESSION['user_id'] ?? 0));
$bt_can_complete        = !empty($bt_cfg['can_complete_task']);
$bt_redirect_url        = (string)($bt_cfg['redirect_on_success'] ?? '');
$bt_reload_tab          = (string)($bt_cfg['reload_tab'] ?? '');
$bt_default_due         = date('Y-m-d', strtotime('+3 days'));

// Normalize users list to [{id, name, role}]
$bt_users_norm = [];
foreach ($bt_users as $u) {
    $uid = intval($u['id'] ?? $u['user_id'] ?? 0);
    if ($uid <= 0) continue;
    $bt_users_norm[] = [
        'id'   => $uid,
        'name' => (string)($u['name'] ?? ('User #' . $uid)),
        'role' => ucfirst((string)($u['role'] ?? 'Staff'))
    ];
}

// Merge DB task_types with sensible defaults
$bt_type_options = ['Design', 'UI Design', 'Wireframes', 'Development', 'Media', 'Branding', 'Operations', 'Infrastructure', 'Marketing'];
if (isset($conn) && ($conn instanceof mysqli)) {
    try {
        $tt_res = @$conn->query("SELECT name FROM task_types ORDER BY name ASC");
        if ($tt_res) {
            while ($ttr = $tt_res->fetch_assoc()) {
                $tn = trim((string)($ttr['name'] ?? ''));
                if ($tn !== '' && !in_array($tn, $bt_type_options, true)) {
                    $bt_type_options[] = $tn;
                }
            }
        }
    } catch (Throwable $e) {}
}

$bt_js_config = [
    'mode'              => $bt_mode,
    'users'             => $bt_users_norm,
    'projects'          => array_values(array_map(function($p) {
        return ['id' => intval($p['id']), 'name' => (string)($p['project_name'] ?? '')];
    }, $bt_projects)),
    'milestones'        => array_values(array_map(function($m) {
        return ['id' => intval($m['id']), 'label' => 'Phase ' . intval($m['order_num'] ?? 0) . ': ' . (string)($m['title'] ?? '')];
    }, $bt_milestones)),
    'lockedProjectId'   => $bt_locked_project_id,
    'currentUserId'     => $bt_current_user_id,
    'canCompleteTask'   => $bt_can_complete,
    'defaultDueDate'    => $bt_default_due,
    'redirectOnSuccess' => $bt_redirect_url,
    'reloadTab'         => $bt_reload_tab
];
?>

<style>
/* ── Bulk Add Tasks Component ────────────────────────────────────────────── */
.bt-shell { font-family: inherit; color: #0f172a; }
.bt-mode-tabs { display:inline-flex; background:#f1f5f9; border-radius:10px; padding:3px; gap:3px; margin-bottom:14px; }
.bt-mode-tab { border:none; background:transparent; color:#64748b; font-size:12.5px; font-weight:700; padding:6px 14px; border-radius:8px; cursor:pointer; display:inline-flex; align-items:center; gap:6px; transition:all .15s; }
.bt-mode-tab:hover { color:#0f172a; }
.bt-mode-tab.active { background:#fff; color:#024442; box-shadow:0 1px 3px rgba(15,23,42,.08); }

.bt-defaults-bar { background:#f8fafc; border:1px solid #e2e8f0; border-radius:12px; padding:12px 14px; margin-bottom:14px; }
.bt-defaults-head { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px; margin-bottom:10px; }
.bt-defaults-title { font-size:12px; font-weight:800; color:#024442; text-transform:uppercase; letter-spacing:.04em; display:inline-flex; align-items:center; gap:6px; }
.bt-defaults-grid { display:grid; grid-template-columns:repeat(6, minmax(0, 1fr)); gap:10px; align-items:end; }
@media (max-width: 1100px) { .bt-defaults-grid { grid-template-columns:repeat(3, minmax(0, 1fr)); } }
@media (max-width: 640px)  { .bt-defaults-grid { grid-template-columns:repeat(2, minmax(0, 1fr)); } }

.bt-field-lbl { display:block; font-size:11px; font-weight:700; color:#475569; margin-bottom:4px; }
.bt-ctrl { width:100%; padding:7px 9px; border:1px solid #cbd5e1; border-radius:8px; font-size:12.5px; background:#fff; color:#0f172a; outline:none; transition:border-color .15s, box-shadow .15s; height:34px; box-sizing:border-box; }
.bt-ctrl:focus { border-color:#024442; box-shadow:0 0 0 3px rgba(2,68,66,.09); }
.bt-apply-btn { background:#e6f4f2; color:#024442; border:1px solid #b5ded9; font-size:12px; font-weight:700; padding:5px 12px; border-radius:8px; cursor:pointer; display:inline-flex; align-items:center; gap:6px; transition:all .15s; }
.bt-apply-btn:hover { background:#024442; color:#fff; border-color:#024442; }

.bt-table-wrap { border:1px solid #e2e8f0; border-radius:12px; overflow-x:auto; background:#fff; max-height:390px; overflow-y:auto; }
.bt-table { width:100%; border-collapse:collapse; min-width:860px; }
.bt-table thead th { position:sticky; top:0; z-index:2; background:#f8fafc; color:#475569; font-size:11px; font-weight:800; text-transform:uppercase; letter-spacing:.04em; padding:9px 8px; border-bottom:1px solid #e2e8f0; text-align:left; white-space:nowrap; }
.bt-table tbody td { padding:6px 6px; border-bottom:1px solid #f1f5f9; vertical-align:middle; }
.bt-table tbody tr.bt-row:hover { background:#fafcfb; }
.bt-table tbody tr.bt-note-row td { background:#f8fafc; padding:6px 10px 10px 38px; border-bottom:1px solid #e2e8f0; }
.bt-row-num { font-size:11.5px; font-weight:700; color:#94a3b8; text-align:center; width:28px; }

.bt-cell-input { width:100%; padding:6px 8px; border:1px solid #e2e8f0; border-radius:7px; font-size:12.5px; background:#fff; color:#0f172a; outline:none; transition:border-color .14s; height:32px; box-sizing:border-box; }
.bt-cell-input:focus { border-color:#024442; box-shadow:0 0 0 2px rgba(2,68,66,.08); }
.bt-cell-input.bt-title-input { font-weight:600; min-width:190px; }

.bt-assignee-btn { width:100%; min-width:130px; max-width:175px; height:32px; padding:4px 8px; border:1px solid #e2e8f0; border-radius:7px; background:#fff; color:#0f172a; font-size:12px; font-weight:600; display:inline-flex; align-items:center; justify-content:space-between; gap:6px; cursor:pointer; text-align:left; transition:border-color .14s; }
.bt-assignee-btn:hover { border-color:#024442; }
.bt-assignee-btn .bt-a-lbl { overflow:hidden; text-overflow:ellipsis; white-space:nowrap; flex:1; }
.bt-assignee-btn .bt-a-grp { background:#e6f4f2; color:#024442; border:1px solid #b5ded9; font-size:10px; font-weight:800; padding:0 5px; border-radius:10px; flex-shrink:0; }

.bt-icon-btn { width:28px; height:28px; border:1px solid #e2e8f0; background:#fff; color:#64748b; border-radius:7px; display:inline-flex; align-items:center; justify-content:center; cursor:pointer; font-size:12px; transition:all .14s; padding:0; }
.bt-icon-btn:hover { border-color:#024442; color:#024442; background:#f0fdfa; }
.bt-icon-btn.has-note { border-color:#024442; background:#e6f4f2; color:#024442; }
.bt-icon-btn.danger:hover { border-color:#fecaca; color:#dc2626; background:#fef2f2; }

.bt-toolbar-row { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; margin-top:12px; }
.bt-add-btns { display:flex; align-items:center; gap:7px; flex-wrap:wrap; }
.bt-btn-soft { background:#fff; border:1px solid #cbd5e1; color:#334155; font-size:12.5px; font-weight:700; padding:6px 12px; border-radius:8px; cursor:pointer; display:inline-flex; align-items:center; gap:5px; transition:all .14s; }
.bt-btn-soft:hover { border-color:#024442; color:#024442; background:#f8fafc; }

.bt-paste-box { background:#f8fafc; border:1px solid #e2e8f0; border-radius:12px; padding:14px; }
.bt-paste-textarea { width:100%; min-height:210px; padding:12px 14px; border:1px solid #cbd5e1; border-radius:10px; font-family:ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; font-size:13px; line-height:1.65; color:#0f172a; background:#fff; outline:none; resize:vertical; }
.bt-paste-textarea:focus { border-color:#024442; box-shadow:0 0 0 3px rgba(2,68,66,.08); }
.bt-paste-hint { font-size:12px; color:#64748b; margin-top:8px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px; }
.bt-paste-badge { background:#e6f4f2; color:#024442; border:1px solid #b5ded9; font-size:12px; font-weight:700; padding:3px 10px; border-radius:20px; }

.bt-footer-bar { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px; margin-top:16px; padding-top:14px; border-top:1px solid #e2e8f0; }
.bt-email-toggle { display:inline-flex; align-items:center; gap:7px; font-size:12.5px; font-weight:600; color:#334155; cursor:pointer; user-select:none; margin:0; }
.bt-email-toggle input { width:15px; height:15px; accent-color:#024442; cursor:pointer; }
.bt-submit-btn { background:#024442; color:#fff; border:none; border-radius:9px; padding:9px 20px; font-size:13.5px; font-weight:700; display:inline-flex; align-items:center; gap:7px; cursor:pointer; transition:all .16s; }
.bt-submit-btn:hover:not(:disabled) { background:#035e5b; transform:translateY(-1px); }
.bt-submit-btn:disabled { opacity:.55; cursor:not-allowed; }

/* Floating Multi-Member Popover */
.bt-member-popover { position:fixed; z-index:2060; width:270px; background:#fff; border:1px solid #cbd5e1; border-radius:12px; box-shadow:0 14px 36px rgba(15,23,42,.18); padding:10px; display:none; }
.bt-member-popover.open { display:block; }
.bt-mp-search { width:100%; padding:6px 9px; border:1px solid #cbd5e1; border-radius:7px; font-size:12px; margin-bottom:8px; outline:none; }
.bt-mp-search:focus { border-color:#024442; }
.bt-mp-list { max-height:190px; overflow-y:auto; display:flex; flex-direction:column; gap:4px; }
.bt-mp-item { display:flex; align-items:center; gap:8px; padding:6px 8px; border-radius:7px; cursor:pointer; border:1px solid transparent; font-size:12.5px; margin:0; }
.bt-mp-item:hover { background:#f8fafc; }
.bt-mp-item.selected { background:#eff9f7; border-color:#b5ded9; }
.bt-mp-item input { accent-color:#024442; margin:0; }
.bt-mp-item .bt-mp-name { font-weight:600; color:#0f172a; flex:1; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.bt-mp-item .bt-mp-role { font-size:10.5px; color:#64748b; }
.bt-mp-foot { display:flex; justify-content:space-between; align-items:center; margin-top:8px; padding-top:8px; border-top:1px solid #f1f5f9; }
.bt-mp-clear { background:none; border:none; font-size:11.5px; color:#dc2626; font-weight:700; cursor:pointer; padding:2px 4px; }
.bt-mp-done { background:#024442; color:#fff; border:none; border-radius:6px; font-size:11.5px; font-weight:700; padding:4px 12px; cursor:pointer; }
</style>

<datalist id="btTaskTypeDatalist">
    <?php foreach ($bt_type_options as $opt): ?>
    <option value="<?= htmlspecialchars($opt) ?>">
    <?php endforeach; ?>
</datalist>

<?php ob_start(); ?>
<div class="bt-shell" id="btShellRoot">
    <!-- Mode Tabs + Tip -->
    <div style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; margin-bottom:10px;">
        <div class="bt-mode-tabs" role="tablist">
            <button type="button" class="bt-mode-tab active" data-bt-tab="builder" onclick="BTBulk.switchTab('builder')">
                <i class="fas fa-table"></i> Row Builder
            </button>
            <button type="button" class="bt-mode-tab" data-bt-tab="paste" onclick="BTBulk.switchTab('paste')">
                <i class="fas fa-paste"></i> Quick Paste (One per Line)
            </button>
        </div>
        <div style="font-size:12px; color:#64748b;">
            <i class="fas fa-magic" style="color:#024442;"></i>
            Tip: Press <strong>Enter</strong> on the last title to add a row, or paste multi-line text directly into any title box.
        </div>
    </div>

    <!-- Shared Defaults Strip -->
    <div class="bt-defaults-bar">
        <div class="bt-defaults-head">
            <span class="bt-defaults-title">
                <i class="fas fa-sliders-h"></i> Shared Defaults (Applied to new rows &amp; Quick Paste)
                <?php if ($bt_locked_project_id > 0 && $bt_locked_project_name !== ''): ?>
                <span style="background:#024442;color:#fff;padding:2px 8px;border-radius:12px;font-size:10.5px;text-transform:none;letter-spacing:0;margin-left:4px;">
                    Project: <?= htmlspecialchars($bt_locked_project_name) ?>
                </span>
                <?php endif; ?>
            </span>
            <button type="button" class="bt-apply-btn" onclick="BTBulk.applyDefaultsToAll()" title="Copy these defaults to all existing rows">
                <i class="fas fa-check-double"></i> Apply Defaults to All Rows
            </button>
        </div>
        <div class="bt-defaults-grid">
            <?php if ($bt_locked_project_id <= 0): ?>
            <div>
                <label class="bt-field-lbl">Default Project</label>
                <select id="btDefProject" class="bt-ctrl">
                    <option value="">General (No Project)</option>
                    <?php foreach ($bt_projects as $p): ?>
                    <option value="<?= intval($p['id']) ?>"><?= htmlspecialchars($p['project_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php else: ?>
            <div>
                <label class="bt-field-lbl">Default Milestone</label>
                <select id="btDefMilestone" class="bt-ctrl">
                    <option value="">General (No Milestone)</option>
                    <?php foreach ($bt_milestones as $m): ?>
                    <option value="<?= intval($m['id']) ?>">Phase <?= intval($m['order_num']) ?>: <?= htmlspecialchars($m['title']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>

            <div>
                <label class="bt-field-lbl">Default Category</label>
                <input type="text" id="btDefType" list="btTaskTypeDatalist" class="bt-ctrl" value="Design" placeholder="Design, Dev...">
            </div>

            <div>
                <label class="bt-field-lbl">Default Assignee(s)</label>
                <button type="button" id="btDefAssigneeBtn" class="bt-assignee-btn" style="height:34px;max-width:none;" onclick="BTBulk.openMemberPopover(this, 'default')">
                    <span class="bt-a-lbl">Select member...</span>
                    <i class="fas fa-chevron-down" style="font-size:10px;color:#94a3b8;"></i>
                </button>
            </div>

            <div>
                <label class="bt-field-lbl">Default Priority</label>
                <select id="btDefPriority" class="bt-ctrl">
                    <option value="Low">Low</option>
                    <option value="Medium" selected>Medium</option>
                    <option value="High">High</option>
                </select>
            </div>

            <div>
                <label class="bt-field-lbl">Default Status</label>
                <select id="btDefStatus" class="bt-ctrl">
                    <option value="Pending">To-do</option>
                    <option value="In Progress">In Progress</option>
                    <option value="In Review">Review Ready</option>
                    <?php if ($bt_can_complete): ?>
                    <option value="Completed">Completed</option>
                    <?php endif; ?>
                </select>
            </div>

            <div>
                <label class="bt-field-lbl">Default Due Date</label>
                <input type="date" id="btDefDue" class="bt-ctrl" value="<?= htmlspecialchars($bt_default_due) ?>">
            </div>
        </div>
    </div>

    <!-- PANEL 1: INTERACTIVE ROW BUILDER -->
    <div id="btPanelBuilder">
        <div class="bt-table-wrap">
            <table class="bt-table">
                <thead>
                    <tr>
                        <th style="width:30px;text-align:center;">#</th>
                        <th style="min-width:210px;">Task Title <span style="color:#ef4444;">*</span></th>
                        <th style="width:125px;">Category</th>
                        <th style="width:155px;"><?= $bt_locked_project_id > 0 ? 'Milestone' : 'Project' ?></th>
                        <th style="width:165px;">Assignee(s)</th>
                        <th style="width:98px;">Priority</th>
                        <th style="width:132px;">Due Date</th>
                        <th style="width:74px;">Est. h</th>
                        <th style="width:96px;text-align:right;">Actions</th>
                    </tr>
                </thead>
                <tbody id="btRowsBody"></tbody>
            </table>
        </div>

        <div class="bt-toolbar-row">
            <div class="bt-add-btns">
                <button type="button" class="bt-btn-soft" onclick="BTBulk.addRows(1, true)">
                    <i class="fas fa-plus"></i> Add Row
                </button>
                <button type="button" class="bt-btn-soft" onclick="BTBulk.addRows(5, false)">
                    <i class="fas fa-plus-circle"></i> +5 Rows
                </button>
                <button type="button" class="bt-btn-soft" onclick="BTBulk.clearEmptyRows()" title="Remove rows without a title">
                    <i class="fas fa-broom"></i> Clear Empty
                </button>
            </div>
            <span id="btReadyCounter" style="font-size:12.5px;font-weight:700;color:#475569;">0 tasks ready</span>
        </div>
    </div>

    <!-- PANEL 2: QUICK PASTE MODE -->
    <div id="btPanelPaste" style="display:none;">
        <div class="bt-paste-box">
            <label class="bt-field-lbl" style="font-size:12.5px;color:#0f172a;margin-bottom:6px;">
                Paste task titles (one task per line)
            </label>
            <textarea id="btPasteArea" class="bt-paste-textarea" oninput="BTBulk.updatePastePreview()" placeholder="- Design landing page hero banner&#10;- Setup staging database &amp; migrations | Include seed data for QA&#10;- Create 5 Instagram launch carousels | Media | High | <?= htmlspecialchars($bt_default_due) ?>&#10;- QA checkout flow on mobile Safari"></textarea>
            <div class="bt-paste-hint">
                <span>
                    Leading bullets (<code>-</code>, <code>*</code>, <code>1.</code>) are auto-cleaned. Optional pipe format:
                    <code>Title | Description</code> or <code>Title | Category | Priority | YYYY-MM-DD | EstHrs | Description</code>.
                </span>
                <span class="bt-paste-badge" id="btPasteCountBadge">0 tasks detected</span>
            </div>
            <div style="display:flex; gap:10px; margin-top:12px; flex-wrap:wrap;">
                <button type="button" class="bt-apply-btn" style="padding:7px 14px;font-size:12.5px;" onclick="BTBulk.loadPasteIntoBuilder()">
                    <i class="fas fa-arrow-right"></i> Load into Row Builder (Review &amp; Edit)
                </button>
            </div>
        </div>
    </div>

    <!-- FOOTER BAR -->
    <div class="bt-footer-bar">
        <label class="bt-email-toggle" title="When enabled, each assigned member receives ONE consolidated digest email listing all tasks assigned to them.">
            <input type="checkbox" id="btSendEmails" checked>
            <span>Send consolidated email notification to assignees</span>
        </label>

        <div style="display:flex; align-items:center; gap:10px;">
            <?php if ($bt_mode === 'modal'): ?>
            <button type="button" class="bt-btn-soft" data-bs-dismiss="modal" style="padding:8px 16px;">Cancel</button>
            <?php else: ?>
            <a href="tasks.php" class="bt-btn-soft" style="padding:8px 16px;text-decoration:none;">Cancel</a>
            <?php endif; ?>
            <button type="button" class="bt-submit-btn" id="btSubmitBtn" onclick="BTBulk.submit()">
                <i class="fas fa-layer-group"></i>
                <span id="btSubmitBtnLabel">Create Tasks</span>
            </button>
        </div>
    </div>
</div>
<?php $bt_inner_html = ob_get_clean(); ?>

<?php if ($bt_mode === 'modal'): ?>
<div class="modal fade" id="bulkTasksModal" tabindex="-1" aria-labelledby="bulkTasksModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable">
        <div class="modal-content modern-modal-card" style="border-radius:16px;border:1px solid #e2e8f0;box-shadow:0 22px 50px rgba(15,23,42,.18);">
            <div class="modal-header" style="border-bottom:1px solid #f1f5f9;padding:18px 24px;">
                <div class="d-flex align-items-center gap-2">
                    <div class="modal-header-icon" style="width:40px;height:40px;background:#e6f4f2;color:#024442;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:17px;">
                        <i class="fas fa-layer-group"></i>
                    </div>
                    <div>
                        <h5 class="modal-title mb-0" id="bulkTasksModalLabel" style="font-size:17px;font-weight:800;color:#0f172a;">Bulk Add Tasks</h5>
                        <p class="modal-subtitle mb-0" style="font-size:12.5px;color:#64748b;">
                            <?= $bt_locked_project_id > 0 && $bt_locked_project_name !== ''
                                ? ('Add multiple tasks at once under ' . htmlspecialchars($bt_locked_project_name))
                                : 'Create multiple individual or grouped tasks in one go' ?>
                        </p>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <?= $bt_inner_html ?>
            </div>
        </div>
    </div>
</div>
<?php else: ?>
<div class="bt-inline-card" style="background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:24px 28px;max-width:1180px;box-shadow:0 2px 10px rgba(15,23,42,.04);">
    <?= $bt_inner_html ?>
</div>
<?php endif; ?>

<!-- Shared Floating Member Picker Popover (appended once per page) -->
<div class="bt-member-popover" id="btMemberPopover">
    <input type="text" class="bt-mp-search" id="btMpSearch" placeholder="Search team members..." oninput="BTBulk.filterMemberPopover(this.value)">
    <div class="bt-mp-list" id="btMpList"></div>
    <div class="bt-mp-foot">
        <button type="button" class="bt-mp-clear" onclick="BTBulk.clearActivePopoverMembers()">Clear</button>
        <button type="button" class="bt-mp-done" onclick="BTBulk.closeMemberPopover()">Done</button>
    </div>
</div>

<script>
(function() {
    const CFG = <?= json_encode($bt_js_config, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

    const userMap = {};
    (CFG.users || []).forEach(u => { userMap[String(u.id)] = u; });

    let activeTab = 'builder';
    let defaultAssignees = CFG.currentUserId && userMap[String(CFG.currentUserId)]
        ? [String(CFG.currentUserId)]
        : (CFG.users.length ? [String(CFG.users[0].id)] : []);
    let rows = [];
    let rowSeq = 1;
    let activePopoverTarget = null; // 'default' or rowId
    let bsBulkModal = null;
    let isSubmitting = false;

    function notify(msg, type = 'success') {
        if (typeof window.showToast === 'function') {
            window.showToast(msg, type);
            return;
        }
        let shelf = document.getElementById('btFallbackToastShelf');
        if (!shelf) {
            shelf = document.createElement('div');
            shelf.id = 'btFallbackToastShelf';
            shelf.style.cssText = 'position:fixed;bottom:22px;right:22px;z-index:9999;display:flex;flex-direction:column;gap:8px;';
            document.body.appendChild(shelf);
        }
        const el = document.createElement('div');
        el.style.cssText = 'padding:11px 16px;border-radius:10px;font-size:13px;font-weight:700;color:#fff;box-shadow:0 10px 25px rgba(0,0,0,.15);' +
            (type === 'error' ? 'background:#dc2626;' : 'background:#024442;');
        el.textContent = msg;
        shelf.appendChild(el);
        setTimeout(() => el.remove(), 3500);
    }

    function escHtml(str) {
        return String(str == null ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function getDefaults() {
        const projEl = document.getElementById('btDefProject');
        const msEl   = document.getElementById('btDefMilestone');
        return {
            project_id:      CFG.lockedProjectId > 0 ? String(CFG.lockedProjectId) : (projEl ? projEl.value : ''),
            milestone_id:    msEl ? msEl.value : '',
            task_type:       (document.getElementById('btDefType')?.value || 'Design').trim() || 'Design',
            priority:        document.getElementById('btDefPriority')?.value || 'Medium',
            status:          document.getElementById('btDefStatus')?.value || 'Pending',
            due_date:        document.getElementById('btDefDue')?.value || CFG.defaultDueDate,
            estimated_hours: 3,
            assignees:       defaultAssignees.slice()
        };
    }

    function formatAssigneeButton(ids) {
        const clean = (ids || []).map(String).filter(id => !!userMap[id]);
        if (clean.length === 0) {
            return '<span class="bt-a-lbl" style="color:#94a3b8;">Unassigned</span><i class="fas fa-chevron-down" style="font-size:10px;color:#94a3b8;"></i>';
        }
        const first = userMap[clean[0]].name;
        const grp = clean.length > 1 ? `<span class="bt-a-grp">+${clean.length - 1}</span>` : '';
        return `<span class="bt-a-lbl" title="${escHtml(clean.map(id => userMap[id].name).join(', '))}">${escHtml(first)}</span>${grp}<i class="fas fa-chevron-down" style="font-size:10px;color:#94a3b8;"></i>`;
    }

    function syncDefaultAssigneeBtn() {
        const btn = document.getElementById('btDefAssigneeBtn');
        if (btn) btn.innerHTML = formatAssigneeButton(defaultAssignees);
    }

    function makeRow(overrides = {}) {
        const d = getDefaults();
        return {
            uid:             'r' + (rowSeq++),
            title:           overrides.title ?? '',
            task_type:       overrides.task_type ?? d.task_type,
            project_id:      CFG.lockedProjectId > 0 ? String(CFG.lockedProjectId) : String(overrides.project_id ?? d.project_id),
            milestone_id:    String(overrides.milestone_id ?? d.milestone_id),
            assignees:       Array.isArray(overrides.assignees) && overrides.assignees.length ? overrides.assignees.map(String) : d.assignees.slice(),
            priority:        overrides.priority ?? d.priority,
            status:          overrides.status ?? d.status,
            due_date:        overrides.due_date ?? d.due_date,
            estimated_hours: overrides.estimated_hours ?? d.estimated_hours,
            description:     overrides.description ?? '',
            showNote:        !!overrides.description
        };
    }

    function renderRows(focusRowUid = null) {
        const tbody = document.getElementById('btRowsBody');
        if (!tbody) return;

        const isLockedProj = CFG.lockedProjectId > 0;
        let html = '';

        rows.forEach((r, idx) => {
            const projOrMsSelect = isLockedProj
                ? `<select class="bt-cell-input" onchange="BTBulk.updateField('${r.uid}','milestone_id',this.value)">
                        <option value="">No Milestone</option>
                        ${(CFG.milestones || []).map(m => `<option value="${m.id}" ${String(m.id) === String(r.milestone_id) ? 'selected' : ''}>${escHtml(m.label)}</option>`).join('')}
                   </select>`
                : `<select class="bt-cell-input" onchange="BTBulk.updateField('${r.uid}','project_id',this.value)">
                        <option value="">General</option>
                        ${(CFG.projects || []).map(p => `<option value="${p.id}" ${String(p.id) === String(r.project_id) ? 'selected' : ''}>${escHtml(p.name)}</option>`).join('')}
                   </select>`;

            html += `
            <tr class="bt-row" data-uid="${r.uid}">
                <td class="bt-row-num">${idx + 1}</td>
                <td>
                    <input type="text" class="bt-cell-input bt-title-input" data-title-uid="${r.uid}"
                           value="${escHtml(r.title)}" placeholder="Enter task title..."
                           oninput="BTBulk.updateField('${r.uid}','title',this.value)"
                           onkeydown="BTBulk.handleTitleKeydown(event,'${r.uid}')"
                           onpaste="BTBulk.handleTitlePaste(event,'${r.uid}')">
                </td>
                <td>
                    <input type="text" class="bt-cell-input" list="btTaskTypeDatalist"
                           value="${escHtml(r.task_type)}" placeholder="Category"
                           oninput="BTBulk.updateField('${r.uid}','task_type',this.value)">
                </td>
                <td>${projOrMsSelect}</td>
                <td>
                    <button type="button" class="bt-assignee-btn" data-assignee-btn="${r.uid}"
                            onclick="BTBulk.openMemberPopover(this, '${r.uid}')">
                        ${formatAssigneeButton(r.assignees)}
                    </button>
                </td>
                <td>
                    <select class="bt-cell-input" onchange="BTBulk.updateField('${r.uid}','priority',this.value)">
                        <option value="Low" ${r.priority === 'Low' ? 'selected' : ''}>Low</option>
                        <option value="Medium" ${r.priority === 'Medium' ? 'selected' : ''}>Medium</option>
                        <option value="High" ${r.priority === 'High' ? 'selected' : ''}>High</option>
                    </select>
                </td>
                <td>
                    <input type="date" class="bt-cell-input" value="${escHtml(r.due_date)}"
                           onchange="BTBulk.updateField('${r.uid}','due_date',this.value)">
                </td>
                <td>
                    <input type="number" class="bt-cell-input" step="0.5" min="0" value="${escHtml(r.estimated_hours)}"
                           oninput="BTBulk.updateField('${r.uid}','estimated_hours',this.value)">
                </td>
                <td style="text-align:right;white-space:nowrap;">
                    <button type="button" class="bt-icon-btn ${r.description ? 'has-note' : ''}" title="Add / edit description" onclick="BTBulk.toggleNote('${r.uid}')">
                        <i class="far fa-sticky-note"></i>
                    </button>
                    <button type="button" class="bt-icon-btn" title="Duplicate row" onclick="BTBulk.duplicateRow('${r.uid}')">
                        <i class="far fa-copy"></i>
                    </button>
                    <button type="button" class="bt-icon-btn danger" title="Remove row" onclick="BTBulk.removeRow('${r.uid}')">
                        <i class="fas fa-times"></i>
                    </button>
                </td>
            </tr>`;

            if (r.showNote) {
                html += `
                <tr class="bt-note-row" data-note-for="${r.uid}">
                    <td colspan="9">
                        <input type="text" class="bt-cell-input" style="background:#fff;"
                               value="${escHtml(r.description)}"
                               placeholder="Optional description, deliverables, or checklist notes for task #${idx + 1}..."
                               oninput="BTBulk.updateField('${r.uid}','description',this.value)">
                    </td>
                </tr>`;
            }
        });

        tbody.innerHTML = html;
        updateCounters();

        if (focusRowUid) {
            const inp = tbody.querySelector(`input[data-title-uid="${focusRowUid}"]`);
            if (inp) inp.focus();
        }
    }

    function parsePasteLines(rawText) {
        const lines = String(rawText || '').split(/\r?\n/);
        const d = getDefaults();
        const parsed = [];
        lines.forEach(line => {
            let cleaned = line.trim();
            if (!cleaned) return;
            // Strip common bullet / checklist / numbered prefixes
            cleaned = cleaned.replace(/^(\[\s?[xX]?\s?\]\s*|[-*•–—]\s+|\d+[.)]\s+)/, '').trim();
            if (!cleaned) return;

            const parts = cleaned.split('|').map(s => s.trim());
            const item = {
                title:           parts[0] || '',
                task_type:       d.task_type,
                project_id:      d.project_id,
                milestone_id:    d.milestone_id,
                assignees:       d.assignees.slice(),
                priority:        d.priority,
                status:          d.status,
                due_date:        d.due_date,
                estimated_hours: d.estimated_hours,
                description:     ''
            };

            if (!item.title) return;

            if (parts.length === 2) {
                // Title | Description (or Date if YYYY-MM-DD)
                if (/^\d{4}-\d{2}-\d{2}$/.test(parts[1])) {
                    item.due_date = parts[1];
                } else {
                    item.description = parts[1];
                }
            } else if (parts.length >= 3) {
                // Title | Category | Priority | DueDate | EstHrs | Description
                if (parts[1]) item.task_type = parts[1];
                if (parts[2]) {
                    const pNorm = parts[2].toLowerCase();
                    if (pNorm === 'low') item.priority = 'Low';
                    else if (pNorm === 'high') item.priority = 'High';
                    else if (pNorm === 'medium' || pNorm === 'med') item.priority = 'Medium';
                    else item.description = parts[2];
                }
                if (parts[3] && /^\d{4}-\d{2}-\d{2}$/.test(parts[3])) item.due_date = parts[3];
                if (parts[4] && !isNaN(parseFloat(parts[4]))) item.estimated_hours = Math.max(0, parseFloat(parts[4]));
                if (parts[5]) item.description = parts.slice(5).join(' | ');
            }

            parsed.push(item);
        });
        return parsed;
    }

    function getValidTasksForSubmit() {
        if (activeTab === 'paste') {
            return parsePasteLines(document.getElementById('btPasteArea')?.value || '');
        }
        const defStatus = document.getElementById('btDefStatus')?.value || 'Pending';
        return rows
            .filter(r => (r.title || '').trim() !== '')
            .map(r => ({
                title:           r.title.trim(),
                description:     (r.description || '').trim(),
                task_type:       (r.task_type || 'Design').trim() || 'Design',
                project_id:      CFG.lockedProjectId > 0 ? CFG.lockedProjectId : (parseInt(r.project_id, 10) || 0),
                milestone_id:    parseInt(r.milestone_id, 10) || 0,
                assignees:       r.assignees.length ? r.assignees.join(',') : defaultAssignees.join(','),
                assigned_to:     parseInt(r.assignees[0] || defaultAssignees[0] || CFG.currentUserId, 10) || 0,
                priority:        r.priority || 'Medium',
                status:          r.status || defStatus,
                due_date:        r.due_date || CFG.defaultDueDate,
                estimated_hours: parseFloat(r.estimated_hours) || 0
            }));
    }

    function updateCounters() {
        const validBuilder = rows.filter(r => (r.title || '').trim() !== '').length;
        const readyEl = document.getElementById('btReadyCounter');
        if (readyEl) {
            readyEl.textContent = `${validBuilder} ${validBuilder === 1 ? 'task' : 'tasks'} ready (${rows.length} rows)`;
        }

        const pasteCount = parsePasteLines(document.getElementById('btPasteArea')?.value || '').length;
        const badgeEl = document.getElementById('btPasteCountBadge');
        if (badgeEl) {
            badgeEl.textContent = `${pasteCount} ${pasteCount === 1 ? 'task' : 'tasks'} detected`;
        }

        const activeCount = activeTab === 'paste' ? pasteCount : validBuilder;
        const btn = document.getElementById('btSubmitBtn');
        const lbl = document.getElementById('btSubmitBtnLabel');
        if (btn && lbl && !isSubmitting) {
            btn.disabled = activeCount === 0;
            lbl.textContent = activeCount > 0
                ? `Create ${activeCount} ${activeCount === 1 ? 'Task' : 'Tasks'}`
                : 'Create Tasks';
        }
    }

    // ── Member Picker Popover ────────────────────────────────────────────────
    function getTargetAssignees(target) {
        if (target === 'default') return defaultAssignees;
        const row = rows.find(r => r.uid === target);
        return row ? row.assignees : [];
    }

    function setTargetAssignees(target, ids) {
        if (target === 'default') {
            defaultAssignees = ids;
            syncDefaultAssigneeBtn();
        } else {
            const row = rows.find(r => r.uid === target);
            if (row) {
                row.assignees = ids;
                const btn = document.querySelector(`[data-assignee-btn="${target}"]`);
                if (btn) btn.innerHTML = formatAssigneeButton(ids);
            }
        }
    }

    function renderPopoverList(filterTerm = '') {
        const listEl = document.getElementById('btMpList');
        if (!listEl || !activePopoverTarget) return;
        const selected = getTargetAssignees(activePopoverTarget);
        const term = (filterTerm || '').trim().toLowerCase();

        listEl.innerHTML = (CFG.users || [])
            .filter(u => !term || u.name.toLowerCase().includes(term) || u.role.toLowerCase().includes(term))
            .map(u => {
                const uid = String(u.id);
                const isSel = selected.includes(uid);
                return `
                <label class="bt-mp-item ${isSel ? 'selected' : ''}">
                    <input type="checkbox" value="${uid}" ${isSel ? 'checked' : ''} onchange="BTBulk.togglePopoverMember('${uid}', this.checked)">
                    <span class="bt-mp-name">${escHtml(u.name)}</span>
                    <span class="bt-mp-role">${escHtml(u.role)}</span>
                </label>`;
            }).join('') || '<div style="font-size:12px;color:#94a3b8;padding:8px;text-align:center;">No matching members</div>';
    }

    window.BTBulk = {
        init: function(preselectedStatus) {
            if (preselectedStatus) {
                const stEl = document.getElementById('btDefStatus');
                if (stEl) stEl.value = preselectedStatus;
            }
            syncDefaultAssigneeBtn();
            rows = [makeRow(), makeRow(), makeRow()];
            const pa = document.getElementById('btPasteArea');
            if (pa) pa.value = '';
            this.switchTab('builder');
            renderRows(rows[0].uid);
        },

        switchTab: function(tab) {
            activeTab = tab === 'paste' ? 'paste' : 'builder';
            document.querySelectorAll('.bt-mode-tab').forEach(btn => {
                btn.classList.toggle('active', btn.dataset.btTab === activeTab);
            });
            const pB = document.getElementById('btPanelBuilder');
            const pP = document.getElementById('btPanelPaste');
            if (pB) pB.style.display = activeTab === 'builder' ? 'block' : 'none';
            if (pP) pP.style.display = activeTab === 'paste' ? 'block' : 'none';
            this.closeMemberPopover();
            updateCounters();
            if (activeTab === 'paste') {
                setTimeout(() => document.getElementById('btPasteArea')?.focus(), 40);
            }
        },

        addRows: function(count = 1, focusFirst = false) {
            if (rows.length >= 100) {
                notify('Maximum 100 rows per bulk batch.', 'error');
                return;
            }
            const toAdd = Math.min(count, 100 - rows.length);
            let firstUid = null;
            for (let i = 0; i < toAdd; i++) {
                const nr = makeRow();
                if (!firstUid) firstUid = nr.uid;
                rows.push(nr);
            }
            renderRows(focusFirst ? firstUid : null);
        },

        duplicateRow: function(uid) {
            if (rows.length >= 100) {
                notify('Maximum 100 rows per bulk batch.', 'error');
                return;
            }
            const idx = rows.findIndex(r => r.uid === uid);
            if (idx === -1) return;
            const src = rows[idx];
            const copy = makeRow({
                title:           src.title,
                task_type:       src.task_type,
                project_id:      src.project_id,
                milestone_id:    src.milestone_id,
                assignees:       src.assignees.slice(),
                priority:        src.priority,
                status:          src.status,
                due_date:        src.due_date,
                estimated_hours: src.estimated_hours,
                description:     src.description
            });
            rows.splice(idx + 1, 0, copy);
            renderRows(copy.uid);
        },

        removeRow: function(uid) {
            rows = rows.filter(r => r.uid !== uid);
            if (rows.length === 0) rows.push(makeRow());
            renderRows();
        },

        clearEmptyRows: function() {
            const nonEmpty = rows.filter(r => (r.title || '').trim() !== '');
            rows = nonEmpty.length ? nonEmpty : [makeRow()];
            renderRows();
        },

        toggleNote: function(uid) {
            const r = rows.find(x => x.uid === uid);
            if (!r) return;
            r.showNote = !r.showNote;
            renderRows();
            if (r.showNote) {
                const noteInp = document.querySelector(`tr[data-note-for="${uid}"] input`);
                if (noteInp) noteInp.focus();
            }
        },

        updateField: function(uid, field, val) {
            const r = rows.find(x => x.uid === uid);
            if (!r) return;
            r[field] = val;
            if (field === 'title') updateCounters();
            if (field === 'description') {
                const btn = document.querySelector(`tr[data-uid="${uid}"] .bt-icon-btn`);
                if (btn) btn.classList.toggle('has-note', !!String(val).trim());
            }
        },

        handleTitleKeydown: function(e, uid) {
            if (e.key === 'Enter') {
                e.preventDefault();
                const idx = rows.findIndex(r => r.uid === uid);
                if (idx === rows.length - 1) {
                    this.addRows(1, true);
                } else if (idx >= 0 && rows[idx + 1]) {
                    const nextInp = document.querySelector(`input[data-title-uid="${rows[idx + 1].uid}"]`);
                    if (nextInp) nextInp.focus();
                }
            }
        },

        handleTitlePaste: function(e, uid) {
            const text = (e.clipboardData || window.clipboardData)?.getData('text') || '';
            if (!text.includes('\n')) return;
            const parsed = parsePasteLines(text);
            if (parsed.length <= 1) return;

            e.preventDefault();
            const idx = rows.findIndex(r => r.uid === uid);
            if (idx === -1) return;

            // Fill current row with first item, insert remaining below
            const first = parsed[0];
            rows[idx].title = first.title;
            if (first.description) { rows[idx].description = first.description; rows[idx].showNote = true; }
            if (first.task_type) rows[idx].task_type = first.task_type;
            if (first.priority) rows[idx].priority = first.priority;
            if (first.due_date) rows[idx].due_date = first.due_date;

            const remaining = parsed.slice(1, Math.max(1, 101 - rows.length)).map(item => makeRow(item));
            rows.splice(idx + 1, 0, ...remaining);
            renderRows();
            notify(`Split ${1 + remaining.length} pasted lines into task rows!`);
        },

        applyDefaultsToAll: function() {
            const d = getDefaults();
            rows.forEach(r => {
                if (CFG.lockedProjectId <= 0) r.project_id = d.project_id;
                else r.milestone_id = d.milestone_id;
                r.task_type = d.task_type;
                r.priority  = d.priority;
                r.status    = d.status;
                r.due_date  = d.due_date;
                if (d.assignees.length) r.assignees = d.assignees.slice();
            });
            renderRows();
            notify('Shared defaults applied to all rows.');
        },

        updatePastePreview: function() {
            updateCounters();
        },

        loadPasteIntoBuilder: function() {
            const parsed = parsePasteLines(document.getElementById('btPasteArea')?.value || '');
            if (!parsed.length) {
                notify('Paste at least one task line first.', 'error');
                return;
            }
            const existingNonEmpty = rows.filter(r => (r.title || '').trim() !== '');
            const spaceLeft = Math.max(0, 100 - existingNonEmpty.length);
            const added = parsed.slice(0, spaceLeft).map(item => makeRow(item));
            rows = existingNonEmpty.concat(added);
            this.switchTab('builder');
            renderRows();
            notify(`Loaded ${added.length} task${added.length === 1 ? '' : 's'} into Row Builder.`);
        },

        openMemberPopover: function(anchorEl, target) {
            const pop = document.getElementById('btMemberPopover');
            if (!pop) return;
            if (activePopoverTarget === target && pop.classList.contains('open')) {
                this.closeMemberPopover();
                return;
            }
            activePopoverTarget = target;
            const search = document.getElementById('btMpSearch');
            if (search) search.value = '';
            renderPopoverList('');

            const rect = anchorEl.getBoundingClientRect();
            const popW = 270;
            const left = Math.min(window.innerWidth - popW - 12, Math.max(12, rect.left));
            const top  = (rect.bottom + 260 > window.innerHeight) ? Math.max(12, rect.top - 260) : (rect.bottom + 6);
            pop.style.left = left + 'px';
            pop.style.top  = top + 'px';
            pop.classList.add('open');
            if (search) setTimeout(() => search.focus(), 20);
        },

        closeMemberPopover: function() {
            const pop = document.getElementById('btMemberPopover');
            if (pop) pop.classList.remove('open');
            activePopoverTarget = null;
        },

        filterMemberPopover: function(q) {
            renderPopoverList(q);
        },

        togglePopoverMember: function(uid, checked) {
            if (!activePopoverTarget) return;
            let cur = getTargetAssignees(activePopoverTarget).slice();
            if (checked) {
                if (!cur.includes(uid)) cur.push(uid);
            } else {
                cur = cur.filter(x => x !== uid);
            }
            setTargetAssignees(activePopoverTarget, cur);
            renderPopoverList(document.getElementById('btMpSearch')?.value || '');
        },

        clearActivePopoverMembers: function() {
            if (!activePopoverTarget) return;
            setTargetAssignees(activePopoverTarget, []);
            renderPopoverList(document.getElementById('btMpSearch')?.value || '');
        },

        submit: function() {
            if (isSubmitting) return;
            const tasks = getValidTasksForSubmit();
            if (!tasks.length) {
                notify('Please enter at least one task title.', 'error');
                return;
            }
            if (tasks.length > 100) {
                notify('Maximum 100 tasks per bulk batch.', 'error');
                return;
            }

            isSubmitting = true;
            const btn = document.getElementById('btSubmitBtn');
            const lbl = document.getElementById('btSubmitBtnLabel');
            if (btn) btn.disabled = true;
            if (lbl) lbl.textContent = `Creating ${tasks.length} ${tasks.length === 1 ? 'task' : 'tasks'}...`;

            const sendEmails = document.getElementById('btSendEmails')?.checked ? '1' : '0';
            const body = new URLSearchParams({
                ajax_action: 'bulk_create_tasks',
                tasks_json:  JSON.stringify(tasks),
                send_emails: sendEmails
            });

            fetch('task_action.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body
            })
            .then(r => r.json())
            .then(res => {
                if (res && res.success) {
                    notify(res.message || `${res.created_count || tasks.length} tasks created!`);
                    if (bsBulkModal) bsBulkModal.hide();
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
                    isSubmitting = false;
                    updateCounters();
                    notify((res && res.message) || 'Bulk task creation failed.', 'error');
                }
            })
            .catch(() => {
                isSubmitting = false;
                updateCounters();
                notify('Network error while creating tasks.', 'error');
            });
        }
    };

    window.openBulkTasksModal = function(preselectedStatus = 'Pending') {
        if (typeof window.CAN_CREATE_TASK !== 'undefined' && !window.CAN_CREATE_TASK) {
            notify('Restricted: Only Super Admins, Admins, and Project Managers can create tasks.', 'error');
            return;
        }
        const modalEl = document.getElementById('bulkTasksModal');
        if (!modalEl) return;
        if (!bsBulkModal) bsBulkModal = new bootstrap.Modal(modalEl);
        window.BTBulk.init(preselectedStatus);
        bsBulkModal.show();
    };

    // Close floating member popover when clicking outside or closing modal
    document.addEventListener('click', function(e) {
        const pop = document.getElementById('btMemberPopover');
        if (!pop || !pop.classList.contains('open')) return;
        if (pop.contains(e.target) || e.target.closest('.bt-assignee-btn')) return;
        window.BTBulk.closeMemberPopover();
    });
    document.getElementById('bulkTasksModal')?.addEventListener('hidden.bs.modal', function() {
        window.BTBulk.closeMemberPopover();
    });

    // Auto-init immediately in inline mode
    if (CFG.mode === 'inline') {
        document.addEventListener('DOMContentLoaded', function() {
            window.BTBulk.init('Pending');
        });
    }
})();
</script>
