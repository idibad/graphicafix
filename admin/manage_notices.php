<?php

include 'dashboard_header.php';
require_once __DIR__ . '/../core/notice_audience_helper.php';
gfx_ensure_notices_audience_schema($conn);

if (!in_array($role, ['super_admin', 'superadmin', 'admin', 'manager', 'hrm', 'pm', 'sales', 'user']) && !gfx_can_manage_notices($role)) {
    header("Location: index.php?error=unauthorized");
    exit;
}
$can_manage_notices = gfx_can_manage_notices($role);
$current_uid = intval($_SESSION['user_id'] ?? 0);

// Load active users for the Specific People selector and for resolving user names in audience badges
$audience_users_list = [];
$user_name_map = [];
$role_counts = [];
$u_res = @$conn->query("
    SELECT user_id, name, email, role
    FROM users
    WHERE (status = 'active' OR status IS NULL OR status = '')
    ORDER BY name ASC
");
if ($u_res) {
    while ($u = $u_res->fetch_assoc()) {
        $uid = intval($u['user_id']);
        $uname = trim((string)($u['name'] ?? 'User #' . $uid));
        $urole = gfx_notice_normalize_role($u['role'] ?? '');
        $user_name_map[$uid] = $uname;
        $role_counts[$urole] = ($role_counts[$urole] ?? 0) + 1;
        $audience_users_list[] = [
            'user_id' => $uid,
            'name'    => $uname,
            'email'   => trim((string)($u['email'] ?? '')),
            'role'    => $urole,
        ];
    }
}
$role_options = gfx_notice_role_options();

// Fetch notices and filter by visibility for the logged-in user
$all_notices_res = $conn->query("SELECT * FROM notices ORDER BY `date` DESC, notice_id DESC");
$visible_notices = [];
if ($all_notices_res) {
    while ($row = $all_notices_res->fetch_assoc()) {
        if (gfx_notice_visible_to_user($row, $current_uid, $role, true)) {
            $visible_notices[] = $row;
        }
    }
}

$today_ymd = date('Y-m-d');
$week_cut  = date('Y-m-d', strtotime('-7 days'));
$total_notices = count($visible_notices);
$today_notices = 0;
$week_notices  = 0;
foreach ($visible_notices as $vn) {
    $d = substr((string)($vn['date'] ?? ''), 0, 10);
    if ($d === $today_ymd) $today_notices++;
    if ($d >= $week_cut)   $week_notices++;
}
?>

<style>
.aud-mode-group {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 8px;
}
.aud-mode-btn {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 4px;
    padding: 10px 8px;
    border: 2px solid #e2e8f0;
    border-radius: 10px;
    background: #f8fafc;
    color: #475569;
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    transition: all 0.18s ease;
    text-align: center;
}
.aud-mode-btn i {
    font-size: 15px;
    color: #64748b;
}
.aud-mode-btn:hover {
    border-color: #94a3b8;
    background: #f1f5f9;
}
.aud-mode-btn.active {
    border-color: var(--primary-color, #024442);
    background: rgba(2, 68, 66, 0.07);
    color: var(--primary-color, #024442);
}
.aud-mode-btn.active i {
    color: var(--primary-color, #024442);
}
.aud-panel {
    margin-top: 10px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 12px;
}
.aud-roles-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 7px;
}
@media (max-width: 520px) {
    .aud-mode-group { grid-template-columns: 1fr; }
    .aud-roles-grid { grid-template-columns: 1fr; }
}
.aud-role-chip {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 8px 10px;
    border: 1.5px solid #e2e8f0;
    border-radius: 8px;
    background: #fff;
    cursor: pointer;
    font-size: 12.5px;
    font-weight: 600;
    color: #334155;
    transition: all 0.15s ease;
    margin: 0;
}
.aud-role-chip:hover {
    border-color: #cbd5e1;
    background: #f8fafc;
}
.aud-role-chip input[type="checkbox"] {
    accent-color: var(--primary-color, #024442);
    width: 15px;
    height: 15px;
    cursor: pointer;
    flex-shrink: 0;
}
.aud-role-chip:has(input:checked) {
    border-color: var(--primary-color, #024442);
    background: rgba(2, 68, 66, 0.06);
    color: var(--primary-color, #024442);
}
.aud-role-count {
    font-size: 11px;
    font-weight: 700;
    color: #64748b;
    background: #f1f5f9;
    padding: 1px 7px;
    border-radius: 999px;
}
.aud-users-list {
    max-height: 190px;
    overflow-y: auto;
    display: flex;
    flex-direction: column;
    gap: 5px;
    margin-top: 8px;
    padding-right: 2px;
}
.aud-user-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 7px 10px;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    background: #fff;
    cursor: pointer;
    font-size: 12.5px;
    margin: 0;
    transition: border-color 0.15s ease, background 0.15s ease;
}
.aud-user-item:hover {
    border-color: #cbd5e1;
    background: #f8fafc;
}
.aud-user-item:has(input:checked) {
    border-color: var(--primary-color, #024442);
    background: rgba(2, 68, 66, 0.06);
}
.aud-user-item input[type="checkbox"] {
    accent-color: var(--primary-color, #024442);
    width: 15px;
    height: 15px;
    cursor: pointer;
    flex-shrink: 0;
}
.aud-badge {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 4px 10px;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 600;
    max-width: 100%;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.aud-quick-link {
    background: none;
    border: none;
    padding: 0;
    font-size: 11.5px;
    font-weight: 600;
    color: var(--primary-color, #024442);
    cursor: pointer;
    text-decoration: underline;
}
</style>

<div class="height-100">

    <!-- Stats -->
    <div class="stats-row" style="margin-bottom:24px;">
        <div class="stat-card">
            <div class="stat-icon"><i class="fas fa-clipboard"></i></div>
            <div class="stat-number"><?= $total_notices ?></div>
            <div class="stat-label">Total Notices</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="fas fa-calendar-alt"></i></div>
            <div class="stat-number"><?= $today_notices ?></div>
            <div class="stat-label">Posted Today</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="fas fa-calendar-alt"></i></div>
            <div class="stat-number"><?= $week_notices ?></div>
            <div class="stat-label">This Week</div>
        </div>
    </div>

    <!-- Table -->
    <div class="main-card">
        <div class="main-header">
            <h3><i class="fas fa-bullhorn"></i> All Notices</h3>
            <?php if ($can_manage_notices): ?>
            <button class="add-client" onclick="openModal()">+ Post Notice</button>
            <?php endif; ?>
        </div>

        <div class="main-table">
            <div class="table-head" style="grid-template-columns:2.2fr 1.15fr 0.95fr 1.05fr 0.85fr;">
                <span>Notice</span>
                <span>Audience</span>
                <span>Date</span>
                <span>Posted By</span>
                <span>Actions</span>
            </div>

            <?php if (!empty($visible_notices)):
                foreach ($visible_notices as $row):
                    $noticeDate = strtotime($row['date']);
                    $postedBy   = $row['created_by'] ?? 'Admin';
                    $dateClass  = $noticeDate >= strtotime('today') ? 'today' : ($noticeDate >= strtotime('-7 days') ? 'recent' : '');
                    $audBadge   = gfx_format_notice_audience_badge($row, $user_name_map);
            ?>
            <div class="table-row" style="grid-template-columns:2.2fr 1.15fr 0.95fr 1.05fr 0.85fr;">
                <div>
                    <a href="notice_details.php?id=<?= $row['notice_id'] ?>" style="display:block;font-size:14px;color:var(--primary-color);font-weight:700;text-decoration:none;"><?= htmlspecialchars($row['notice_title']) ?></a>
                    <?php if (!empty($row['content'])): ?>
                    <span style="font-size:12.5px;color:#888;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;display:block;max-width:360px;">
                        <?= htmlspecialchars($row['content']) ?>
                    </span>
                    <?php endif; ?>
                </div>
                <span data-label="Audience">
                    <span class="aud-badge" title="<?= htmlspecialchars($audBadge['tooltip']) ?>"
                          style="background:<?= $audBadge['bg'] ?>;color:<?= $audBadge['color'] ?>;border:1px solid <?= $audBadge['border'] ?>;">
                        <i class="fas <?= $audBadge['icon'] ?>" style="font-size:10.5px;"></i>
                        <span style="overflow:hidden;text-overflow:ellipsis;"><?= htmlspecialchars($audBadge['short']) ?></span>
                    </span>
                </span>
                <span data-label="Date">
                    <span style="display:inline-flex;align-items:center;gap:5px;padding:4px 10px;border-radius:10px;font-size:12px;font-weight:500;
                        background:<?= $dateClass==='today'?'#e5fff5':($dateClass==='recent'?'#fff4e5':'#f0f0f0') ?>;
                        color:<?= $dateClass==='today'?'#00b894':($dateClass==='recent'?'#e17055':'#555') ?>;">
                        <i class="fas fa-calendar-alt"></i> <?= date('M d, Y', $noticeDate) ?>
                    </span>
                </span>
                <span data-label="Posted By">
                    <div style="display:inline-flex;align-items:center;gap:7px;font-size:13px;color:#555;">
                        <div style="width:26px;height:26px;border-radius:7px;background:linear-gradient(135deg,var(--accent),#87bd0aff);display:flex;align-items:center;justify-content:center;color:white;font-size:11px;font-weight:700;flex-shrink:0;">
                            <?= strtoupper(substr($postedBy, 0, 1)) ?>
                        </div>
                        <?= htmlspecialchars($postedBy) ?>
                    </div>
                </span>
                <div style="display:flex;gap:6px;align-items:center;">
                    <a href="print_notice.php?id=<?= $row['notice_id'] ?>&auto=1" target="_blank" class="dots" title="Print Official Notice (PDF)" style="color:var(--primary-color);display:inline-flex;align-items:center;justify-content:center;text-decoration:none;">
                        <i class="fas fa-print"></i>
                    </a>
                    <?php if ($can_manage_notices): ?>
                    <button class="dots" onclick="openEditModal(<?= $row['notice_id'] ?>)" title="Edit"><i class="fas fa-pencil-alt"></i></button>
                    <button class="dots" onclick="deleteNotice(<?= $row['notice_id'] ?>)" title="Delete" style="color:#ef4444;"><i class="fas fa-trash"></i></button>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; else: ?>
            <div style="text-align:center;padding:60px 24px;color:#888;">
                <div style="font-size:36px;margin-bottom:8px;"><i class="fas fa-envelope-open"></i></div>
                No notices posted yet.
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Notice Modal -->
<div id="noticeModal" class="modal-overlay" onclick="if(event.target===this)closeModal()">
    <div class="modal-content" style="max-width:580px;">
        <div class="modal-header">
            <h4>
                <div class="modal-header-icon" id="modalIcon"><i class="fas fa-bullhorn"></i></div>
                <span id="modalTitle">Post Notice</span>
            </h4>
            <button class="modal-close" onclick="closeModal()">×</button>
        </div>
        <form id="noticeForm">
            <?= gfx_csrf_field() ?>
            <input type="hidden" id="notice_id" name="notice_id" value="">
            <input type="hidden" id="f_audience_type" name="audience_type" value="all">
            <div class="modal-body" style="max-height:72vh;overflow-y:auto;">
                <div class="info-grid">
                    <div class="form-group">
                        <label style="display:block;font-size:13px;font-weight:600;color:#333;margin-bottom:7px;">
                            Notice Title <span style="color:#ef4444;">*</span>
                        </label>
                        <input type="text" id="f_title" name="notice_title" placeholder="Enter notice title" required
                            style="width:100%;padding:11px 14px;border:2px solid #f0f0f0;border-radius:10px;font-size:14px;background:#f8f9fa;outline:none;transition:border-color .2s;box-sizing:border-box;font-family:inherit;">
                    </div>
                    <div class="form-group">
                        <label style="display:block;font-size:13px;font-weight:600;color:#333;margin-bottom:7px;">Body / Details</label>
                        <textarea id="f_body" name="notice_body" rows="4" placeholder="Additional details or full announcement"
                            style="width:100%;padding:11px 14px;border:2px solid #f0f0f0;border-radius:10px;font-size:14px;background:#f8f9fa;outline:none;resize:vertical;transition:border-color .2s;box-sizing:border-box;font-family:inherit;"></textarea>
                    </div>
                    <div class="form-group">
                        <label style="display:block;font-size:13px;font-weight:600;color:#333;margin-bottom:7px;">
                            Date <span style="color:#ef4444;">*</span>
                        </label>
                        <input type="date" id="f_date" name="date" required
                            style="width:100%;padding:11px 14px;border:2px solid #f0f0f0;border-radius:10px;font-size:14px;background:#f8f9fa;outline:none;box-sizing:border-box;font-family:inherit;">
                    </div>

                    <!-- Target Audience Selector -->
                    <div class="form-group" style="margin-top:4px;">
                        <label style="display:block;font-size:13px;font-weight:600;color:#333;margin-bottom:8px;">
                            <i class="fas fa-users" style="color:var(--primary-color);margin-right:4px;"></i> Target Audience <span style="color:#ef4444;">*</span>
                        </label>
                        <div class="aud-mode-group" role="radiogroup" aria-label="Target Audience">
                            <button type="button" class="aud-mode-btn active" data-aud-mode="all" onclick="setAudienceMode('all')">
                                <i class="fas fa-globe"></i>
                                <span>All Staff &amp; Team</span>
                            </button>
                            <button type="button" class="aud-mode-btn" data-aud-mode="roles" onclick="setAudienceMode('roles')">
                                <i class="fas fa-user-tag"></i>
                                <span>Specific Roles</span>
                            </button>
                            <button type="button" class="aud-mode-btn" data-aud-mode="users" onclick="setAudienceMode('users')">
                                <i class="fas fa-user-check"></i>
                                <span>Specific People</span>
                            </button>
                        </div>

                        <!-- Roles Panel -->
                        <div id="audRolesPanel" class="aud-panel" style="display:none;">
                            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                                <span style="font-size:12px;font-weight:600;color:#475569;">Select one or more roles:</span>
                                <div style="display:flex;gap:10px;">
                                    <button type="button" class="aud-quick-link" onclick="toggleAllRoles(true)">All Staff Roles</button>
                                    <button type="button" class="aud-quick-link" style="color:#64748b;" onclick="toggleAllRoles(false)">Clear</button>
                                </div>
                            </div>
                            <div class="aud-roles-grid">
                                <?php foreach ($role_options as $rk => $rmeta): ?>
                                <label class="aud-role-chip">
                                    <span style="display:inline-flex;align-items:center;gap:7px;min-width:0;">
                                        <input type="checkbox" name="audience_roles[]" value="<?= htmlspecialchars($rk) ?>" class="aud-role-cb" onchange="updateAudienceHint()">
                                        <i class="fas <?= $rmeta['icon'] ?>" style="font-size:11.5px;color:#64748b;"></i>
                                        <span style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?= htmlspecialchars($rmeta['label']) ?></span>
                                    </span>
                                    <span class="aud-role-count"><?= intval($role_counts[$rk] ?? 0) ?></span>
                                </label>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <!-- Specific Users Panel -->
                        <div id="audUsersPanel" class="aud-panel" style="display:none;">
                            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;gap:8px;">
                                <span id="audUsersCountLabel" style="font-size:12px;font-weight:600;color:#475569;">0 people selected</span>
                                <button type="button" class="aud-quick-link" style="color:#64748b;" onclick="clearSelectedUsers()">Clear selection</button>
                            </div>
                            <input type="text" id="audUserSearch" placeholder="Search by name, email, or role..." oninput="filterAudienceUsers(this.value)"
                                style="width:100%;padding:8px 11px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13px;background:#fff;outline:none;box-sizing:border-box;">
                            <div class="aud-users-list" id="audUsersList">
                                <?php foreach ($audience_users_list as $u):
                                    $rShort = $role_options[$u['role']]['short'] ?? ucfirst($u['role']);
                                    $searchHay = strtolower($u['name'] . ' ' . $u['email'] . ' ' . $u['role'] . ' ' . $rShort);
                                ?>
                                <label class="aud-user-item" data-search="<?= htmlspecialchars($searchHay) ?>">
                                    <span style="display:inline-flex;align-items:center;gap:8px;min-width:0;">
                                        <input type="checkbox" name="audience_users[]" value="<?= $u['user_id'] ?>" class="aud-user-cb" onchange="updateAudienceHint()">
                                        <span style="display:flex;flex-direction:column;min-width:0;">
                                            <span style="font-weight:600;color:#1e293b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?= htmlspecialchars($u['name']) ?></span>
                                            <?php if ($u['email'] !== ''): ?>
                                            <span style="font-size:11px;color:#64748b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?= htmlspecialchars($u['email']) ?></span>
                                            <?php endif; ?>
                                        </span>
                                    </span>
                                    <span class="aud-role-count" style="flex-shrink:0;"><?= htmlspecialchars($rShort) ?></span>
                                </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                    <div class="form-group" id="emailOptionGroup" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px 14px;margin-top:6px;">
                        <label style="display:inline-flex;align-items:center;gap:8px;font-size:13px;font-weight:600;color:#1e293b;cursor:pointer;margin:0;">
                            <input type="checkbox" id="f_send_email" name="send_email" value="1" checked style="accent-color:var(--primary-color);width:16px;height:16px;cursor:pointer;">
                            <span id="emailOptionTitle">Send Email Notification to Selected Audience</span>
                        </label>
                        <div id="emailOptionDesc" style="font-size:11.5px;color:#64748b;margin-top:4px;margin-left:24px;">
                            Dispatches official notice email to all active staff and administrators immediately.
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary-custom" onclick="closeModal()">Cancel</button>
                <button type="submit" class="btn btn-primary-custom" id="saveBtn"><i class="fas fa-bullhorn"></i> Post Notice</button>
            </div>
        </form>
    </div>
</div>

<div id="toastContainer" style="position:fixed;bottom:24px;right:24px;z-index:9999;display:flex;flex-direction:column;gap:8px;"></div>

<script>
// Set today's date on load
document.getElementById('f_date').value = new Date().toISOString().split('T')[0];

function setAudienceMode(mode) {
    if (!['all', 'roles', 'users'].includes(mode)) mode = 'all';
    document.getElementById('f_audience_type').value = mode;
    document.querySelectorAll('.aud-mode-btn').forEach(btn => {
        btn.classList.toggle('active', btn.dataset.audMode === mode);
    });
    document.getElementById('audRolesPanel').style.display = (mode === 'roles') ? 'block' : 'none';
    document.getElementById('audUsersPanel').style.display = (mode === 'users') ? 'block' : 'none';
    updateAudienceHint();
}

function toggleAllRoles(selectStaff) {
    const staffRoles = ['super_admin', 'admin', 'manager', 'pm', 'hrm', 'sales', 'user', 'teacher'];
    document.querySelectorAll('.aud-role-cb').forEach(cb => {
        cb.checked = selectStaff ? staffRoles.includes(cb.value) : false;
    });
    updateAudienceHint();
}

function clearSelectedUsers() {
    document.querySelectorAll('.aud-user-cb').forEach(cb => cb.checked = false);
    updateAudienceHint();
}

function filterAudienceUsers(q) {
    const term = (q || '').trim().toLowerCase();
    document.querySelectorAll('#audUsersList .aud-user-item').forEach(item => {
        const hay = item.getAttribute('data-search') || '';
        item.style.display = (!term || hay.includes(term)) ? 'flex' : 'none';
    });
}

function updateAudienceHint() {
    const mode = document.getElementById('f_audience_type').value;
    const userCount = document.querySelectorAll('.aud-user-cb:checked').length;
    const roleCount = document.querySelectorAll('.aud-role-cb:checked').length;

    const countLbl = document.getElementById('audUsersCountLabel');
    if (countLbl) {
        countLbl.textContent = userCount === 1 ? '1 person selected' : (userCount + ' people selected');
    }

    const desc = document.getElementById('emailOptionDesc');
    if (desc) {
        if (mode === 'roles') {
            desc.textContent = roleCount > 0
                ? 'Dispatches official notice email only to active users in the ' + roleCount + ' selected role(s).'
                : 'Select one or more roles above to target email and push delivery.';
        } else if (mode === 'users') {
            desc.textContent = userCount > 0
                ? 'Dispatches official notice email only to the ' + userCount + ' selected recipient(s).'
                : 'Select one or more people above to target email and push delivery.';
        } else {
            desc.textContent = 'Dispatches official notice email to all active staff and administrators immediately.';
        }
    }
}

function resetAudienceUI() {
    document.querySelectorAll('.aud-role-cb').forEach(cb => cb.checked = false);
    document.querySelectorAll('.aud-user-cb').forEach(cb => cb.checked = false);
    const searchEl = document.getElementById('audUserSearch');
    if (searchEl) {
        searchEl.value = '';
        filterAudienceUsers('');
    }
    setAudienceMode('all');
}

function openModal() {
    document.getElementById('modalTitle').textContent  = 'Post Notice';
    document.getElementById('modalIcon').innerHTML      = '<i class="fas fa-bullhorn"></i>';
    document.getElementById('saveBtn').innerHTML        = '<i class="fas fa-bullhorn"></i> Post Notice';
    document.getElementById('notice_id').value         = '';
    document.getElementById('noticeForm').reset();
    document.getElementById('f_date').value = new Date().toISOString().split('T')[0];
    resetAudienceUI();
    const emailGroup = document.getElementById('emailOptionGroup');
    if (emailGroup) {
        emailGroup.style.display = 'block';
        document.getElementById('f_send_email').checked = true;
    }
    document.getElementById('noticeModal').classList.add('active');
    document.body.style.overflow = 'hidden';
}

function openEditModal(id) {
    document.getElementById('modalTitle').textContent  = 'Edit Notice';
    document.getElementById('modalIcon').innerHTML      = '<i class="fas fa-pencil-alt"></i>';
    document.getElementById('saveBtn').innerHTML        = '<i class="fas fa-pencil-alt"></i> Update Notice';
    document.getElementById('saveBtn').style.opacity   = '.6';
    document.getElementById('saveBtn').style.pointerEvents = 'none';
    resetAudienceUI();
    const emailGroup = document.getElementById('emailOptionGroup');
    if (emailGroup) emailGroup.style.display = 'none';

    document.getElementById('noticeModal').classList.add('active');
    document.body.style.overflow = 'hidden';

    fetch('notice_action.php', {
        method: 'POST',
        body: new URLSearchParams({ action: 'get', id: id })
    })
    .then(r => r.text())
    .then(text => {
        const start = text.lastIndexOf('{"');
        try {
            const data = JSON.parse(start !== -1 ? text.slice(start) : text);
            if (data.success) {
                document.getElementById('notice_id').value = data.notice.notice_id;
                document.getElementById('f_title').value  = data.notice.notice_title || '';
                document.getElementById('f_body').value   = data.notice.content || data.notice.notice_body || '';
                document.getElementById('f_date').value   = data.notice.date         || '';

                const audType = data.notice.audience_type || 'all';
                const audRoles = Array.isArray(data.notice.audience_roles) ? data.notice.audience_roles : [];
                const audUsers = Array.isArray(data.notice.audience_users) ? data.notice.audience_users.map(String) : [];

                document.querySelectorAll('.aud-role-cb').forEach(cb => {
                    cb.checked = audRoles.includes(cb.value);
                });
                document.querySelectorAll('.aud-user-cb').forEach(cb => {
                    cb.checked = audUsers.includes(String(cb.value));
                });
                setAudienceMode(audType);
            } else {
                showToast(data.message || 'Failed to load', 'error');
                closeModal();
            }
        } catch(e) { showToast('Server error', 'error'); closeModal(); }
        document.getElementById('saveBtn').style.opacity = '1';
        document.getElementById('saveBtn').style.pointerEvents = 'auto';
    });
}

function closeModal() {
    document.getElementById('noticeModal').classList.remove('active');
    document.body.style.overflow = '';
}

document.getElementById('noticeForm').addEventListener('submit', function(e) {
    e.preventDefault();
    const audType = document.getElementById('f_audience_type').value;
    if (audType === 'roles' && document.querySelectorAll('.aud-role-cb:checked').length === 0) {
        showToast('Please select at least one role for the target audience.', 'error');
        return;
    }
    if (audType === 'users' && document.querySelectorAll('.aud-user-cb:checked').length === 0) {
        showToast('Please select at least one person for the target audience.', 'error');
        return;
    }

    const id  = document.getElementById('notice_id').value;
    const btn = document.getElementById('saveBtn');
    btn.textContent = 'Saving…';
    btn.disabled    = true;

    const formData = new FormData(this);
    formData.set('action', id ? 'edit' : 'add');
    if (!id && !document.getElementById('f_send_email').checked) {
        formData.set('send_email', '0');
    }

    fetch('notice_action.php', { method: 'POST', body: formData })
    .then(r => r.text())
    .then(text => {
        const start = text.lastIndexOf('{"');
        try {
            const res = JSON.parse(start !== -1 ? text.slice(start) : text);
            if (res.success) {
                closeModal();
                showToast(id ? 'Notice updated!' : 'Notice posted!');
                setTimeout(() => location.reload(), 900);
            } else {
                showToast(res.message || 'Failed to save', 'error');
            }
        } catch(e) { showToast('Server error', 'error'); }
        btn.innerHTML = id ? '<i class="fas fa-pencil-alt"></i> Update Notice' : '<i class="fas fa-bullhorn"></i> Post Notice';
        btn.disabled  = false;
    });
});

function deleteNotice(id) {
    if (!confirm('Delete this notice? This cannot be undone.')) return;

    fetch('notice_action.php', {
        method: 'POST',
        body: new URLSearchParams({ action: 'delete', id: id })
    })
    .then(r => r.text())
    .then(text => {
        const start = text.lastIndexOf('{"');
        try {
            const res = JSON.parse(start !== -1 ? text.slice(start) : text);
            if (res.success) {
                showToast('Notice deleted.');
                setTimeout(() => location.reload(), 900);
            } else {
                showToast(res.message || 'Delete failed', 'error');
            }
        } catch(e) { showToast('Server error', 'error'); }
    });
}

function showToast(msg, type = 'success') {
    const t = document.createElement('div');
    t.style.cssText = `background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:12px 16px;display:flex;align-items:center;gap:10px;box-shadow:0 4px 12px rgba(0,0,0,.1);font-size:13.5px;min-width:220px;border-left:4px solid ${type==='success'?'#10b981':'#ef4444'};`;
    t.innerHTML = `<span style="font-weight:700;color:${type==='success'?'#10b981':'#ef4444'}">${type==='success'?'<i class="fas fa-check"></i>':'<i class="fas fa-times"></i>'}</span><span>${msg}</span>`;
    document.getElementById('toastContainer').appendChild(t);
    setTimeout(() => { t.style.opacity='0'; t.style.transition='opacity .3s'; setTimeout(()=>t.remove(),300); }, 3000);
}

<?php if ($can_manage_notices && isset($_GET['add_notice']) && $_GET['add_notice'] == '1'): ?>
document.addEventListener('DOMContentLoaded', () => openModal());
<?php endif; ?>
</script>

<?php include('dashboard_footer.php'); ?>
