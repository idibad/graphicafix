<?php
// admin/manage_applications.php — Full Hiring Pipeline, Interview Scheduling & Positions Hub
include 'dashboard_header.php';

if (!gfx_has_module_access($role, 'applications')) {
    header("Location: index.php?error=unauthorized");
    exit;
}

require_once __DIR__ . '/../core/hiring_helper.php';
ensure_hiring_schema($conn);

$active_tab = isset($_GET['tab']) ? $_GET['tab'] : 'ms-applications';
if (!in_array($active_tab, ['ms-applications', 'ms-interviews', 'ms-positions'], true)) {
    $active_tab = 'ms-applications';
}
$deep_view_id = isset($_GET['view']) ? (int)$_GET['view'] : 0;

// ── Handle classic POST actions (Delete Application + Positions CRUD) ────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    gfx_require_csrf(false, 'manage_applications.php');
    $redirect_tab = (isset($_POST['add_position']) || isset($_POST['edit_position']) || isset($_POST['toggle_position']) || isset($_POST['delete_position']))
        ? 'ms-positions'
        : 'ms-applications';

    // Delete application (+ its interviews & activity logs)
    if (isset($_POST['delete_app'])) {
        $aid = isset($_POST['app_id']) ? (int)$_POST['app_id'] : 0;
        if ($aid > 0) {
            $st1 = $conn->prepare("DELETE FROM `career_interviews` WHERE `application_id` = ?");
            if ($st1) { $st1->bind_param('i', $aid); $st1->execute(); $st1->close(); }
            $st2 = $conn->prepare("DELETE FROM `career_activity_logs` WHERE `application_id` = ?");
            if ($st2) { $st2->bind_param('i', $aid); $st2->execute(); $st2->close(); }
            $st3 = $conn->prepare("DELETE FROM `career_applications` WHERE `id` = ?");
            if ($st3) { $st3->bind_param('i', $aid); $st3->execute(); $st3->close(); }
        }
        header("Location: manage_applications.php?deleted=1&tab=" . $redirect_tab);
        exit;
    }

    // Add position
    if (isset($_POST['add_position'])) {
        $pos   = trim($_POST['pos_title']        ?? '');
        $dept  = trim($_POST['pos_department']   ?? '');
        $loc   = trim($_POST['pos_location']     ?? '');
        $type  = trim($_POST['pos_type']         ?? '');
        $sal   = trim($_POST['pos_salary']       ?? '');
        $desc  = trim($_POST['pos_description']  ?? '');
        $req   = trim($_POST['pos_requirements'] ?? '');
        if ($pos !== '') {
            $stmt = $conn->prepare("INSERT INTO career_positions (position, department, location, job_type, salary_range, description, requirements, status) VALUES (?,?,?,?,?,?,?,'open')");
            $stmt->bind_param("sssssss", $pos, $dept, $loc, $type, $sal, $desc, $req);
            $stmt->execute();
            $stmt->close();
        }
        header("Location: manage_applications.php?pos_added=1&tab=ms-positions");
        exit;
    }

    // Edit position
    if (isset($_POST['edit_position'])) {
        $pid   = isset($_POST['pos_id']) ? (int)$_POST['pos_id'] : 0;
        $pos   = trim($_POST['pos_title']        ?? '');
        $dept  = trim($_POST['pos_department']   ?? '');
        $loc   = trim($_POST['pos_location']     ?? '');
        $type  = trim($_POST['pos_type']         ?? '');
        $sal   = trim($_POST['pos_salary']       ?? '');
        $desc  = trim($_POST['pos_description']  ?? '');
        $req   = trim($_POST['pos_requirements'] ?? '');
        $stat  = trim($_POST['pos_status']       ?? 'open');
        if ($pid > 0 && $pos !== '') {
            $stmt = $conn->prepare("UPDATE career_positions SET position=?,department=?,location=?,job_type=?,salary_range=?,description=?,requirements=?,status=? WHERE id=?");
            $stmt->bind_param("ssssssssi", $pos, $dept, $loc, $type, $sal, $desc, $req, $stat, $pid);
            $stmt->execute();
            $stmt->close();
        }
        header("Location: manage_applications.php?pos_updated=1&tab=ms-positions");
        exit;
    }

    // Toggle position status
    if (isset($_POST['toggle_position'])) {
        $pid    = isset($_POST['pos_id']) ? (int)$_POST['pos_id'] : 0;
        $status = isset($_POST['pos_status']) ? $_POST['pos_status'] : 'open';
        $new    = $status === 'open' ? 'closed' : 'open';
        if ($pid > 0) {
            $st_tp = $conn->prepare("UPDATE career_positions SET status = ? WHERE id = ?");
            $st_tp->bind_param("si", $new, $pid);
            $st_tp->execute();
            $st_tp->close();
        }
        header("Location: manage_applications.php?pos_updated=1&tab=ms-positions");
        exit;
    }

    // Delete position
    if (isset($_POST['delete_position'])) {
        $pid = isset($_POST['pos_id']) ? (int)$_POST['pos_id'] : 0;
        if ($pid > 0) {
            $st_dp = $conn->prepare("DELETE FROM career_positions WHERE id = ?");
            $st_dp->bind_param("i", $pid);
            $st_dp->execute();
            $st_dp->close();
        }
        header("Location: manage_applications.php?pos_deleted=1&tab=ms-positions");
        exit;
    }
}

// ── Fetch Pipeline Data ──────────────────────────────────────────────────────
$stages = gfx_hiring_stages();

$appsList = [];
$stageCounts = array_fill_keys(array_keys($stages), 0);
$positionFilterOpts = [];

$appsRes = @$conn->query("
    SELECT a.*,
           (SELECT CONCAT(i.interview_date, ' ', i.interview_time, '|', i.round_name)
            FROM career_interviews i
            WHERE i.application_id = a.id AND i.outcome = 'scheduled'
            ORDER BY i.interview_date ASC, i.interview_time ASC
            LIMIT 1) AS next_interview_info,
           (SELECT COUNT(*) FROM career_interviews i2 WHERE i2.application_id = a.id) AS interview_count
    FROM career_applications a
    ORDER BY a.applied_at DESC, a.id DESC
");
if ($appsRes instanceof mysqli_result) {
    while ($r = $appsRes->fetch_assoc()) {
        $st = gfx_hiring_normalize_stage($r['status'] ?? 'new');
        $r['norm_status'] = $st;
        if (isset($stageCounts[$st])) $stageCounts[$st]++;
        if (!empty($r['position'])) $positionFilterOpts[$r['position']] = true;
        $appsList[] = $r;
    }
}
ksort($positionFilterOpts);
$total_apps = count($appsList);

// Fetch all interviews for Schedule tab
$upcomingInterviews = [];
$pastInterviews     = [];
$todayDate          = date('Y-m-d');
$intRes = @$conn->query("
    SELECT i.*, a.name AS cand_name, a.email AS cand_email, a.phone AS cand_phone, a.position AS cand_position, a.status AS app_status,
           u.name AS int_user_name
    FROM career_interviews i
    INNER JOIN career_applications a ON a.id = i.application_id
    LEFT JOIN users u ON u.user_id = i.interviewer_user_id
    ORDER BY i.interview_date ASC, i.interview_time ASC
");
if ($intRes instanceof mysqli_result) {
    while ($ir = $intRes->fetch_assoc()) {
        $isUpcoming = ($ir['outcome'] === 'scheduled' && $ir['interview_date'] >= $todayDate);
        if ($isUpcoming) {
            $upcomingInterviews[] = $ir;
        } else {
            $pastInterviews[] = $ir;
        }
    }
}
$pastInterviews = array_reverse($pastInterviews);

// Fetch positions
$positions = @$conn->query("SELECT * FROM career_positions ORDER BY status ASC, created_at DESC");
$total_pos = ($positions instanceof mysqli_result) ? $positions->num_rows : 0;
$pos_js    = [];
$total_open_pos = 0;
if ($positions instanceof mysqli_result && $total_pos > 0) {
    while ($p = $positions->fetch_assoc()) {
        $pos_js[$p['id']] = $p;
        if (($p['status'] ?? '') === 'open') $total_open_pos++;
    }
    $positions->data_seek(0);
}

// Fetch active staff for Interviewer selector
$staffList = [];
$stStaff = @$conn->query("SELECT user_id, name, role FROM users WHERE role IN ('super_admin', 'superadmin', 'admin', 'manager', 'pm', 'hrm', 'hr', 'sales', 'user', 'teacher') AND (status = 'active' OR status IS NULL) ORDER BY name ASC");
if ($stStaff instanceof mysqli_result) {
    while ($sr = $stStaff->fetch_assoc()) {
        $staffList[] = $sr;
    }
}

// Count HR recipients so HR can see active notification coverage
$hrRecipients = gfx_hiring_get_hr_users($conn);
$hrRecipientCount = count($hrRecipients);

function appAvatarColor($name) {
    $colors = ['pink', 'blue', 'green', 'orange', 'purple'];
    $char = isset($name[0]) ? strtoupper($name[0]) : 'A';
    return $colors[ord($char) % count($colors)];
}
function appTimeAgo($dt) {
    if (!$dt) return '—';
    $diff = time() - strtotime($dt);
    if ($diff < 60)         return max(1, $diff) . "s ago";
    elseif ($diff < 3600)   return round($diff / 60) . "m ago";
    elseif ($diff < 86400)  return round($diff / 3600) . "h ago";
    elseif ($diff < 604800) return round($diff / 86400) . "d ago";
    return date("M j, Y", strtotime($dt));
}
?>

<style>
.hr-page { padding-bottom: 42px; }
.hr-header {
    display: flex; justify-content: space-between; align-items: flex-start;
    margin-bottom: 22px; gap: 16px; flex-wrap: wrap;
}
.hr-header h1 { font-size: 1.55rem; font-weight: 800; color: #0f172a; margin: 0 0 4px; display: flex; align-items: center; gap: 10px; }
.hr-header p { color: #64748b; font-size: 13.5px; margin: 0; }
.hr-header-actions { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }

.hr-notif-pill {
    display: inline-flex; align-items: center; gap: 7px;
    background: #f0fdfa; border: 1px solid #99f6e4; color: #024442;
    padding: 7px 12px; border-radius: 999px; font-size: 12px; font-weight: 700;
}
.hr-notif-pill.warn { background: #fffbeb; border-color: #fde68a; color: #b45309; }

.hr-stats {
    display: grid; grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 14px; margin-bottom: 22px;
}
@media (max-width: 1120px) { .hr-stats { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
@media (max-width: 680px)  { .hr-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
.hr-stat-card {
    background: #fff; padding: 16px 18px; border-radius: 13px;
    border: 1px solid #e2e8f0; box-shadow: 0 2px 8px rgba(15,23,42,0.03);
    display: flex; align-items: center; gap: 13px;
}
.hr-stat-ico {
    width: 42px; height: 42px; border-radius: 11px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center; font-size: 16px;
}
.hr-stat-val { font-size: 1.35rem; font-weight: 800; color: #0f172a; line-height: 1.15; }
.hr-stat-lbl { font-size: 12px; color: #64748b; font-weight: 600; margin-top: 2px; }

.ms-tabs-container {
    background: #fff; border-radius: 14px; box-shadow: 0 2px 10px rgba(15,23,42,0.04);
    border: 1px solid #e2e8f0; margin-bottom: 24px; overflow: hidden;
}
.ms-tabs { display: flex; border-bottom: 1.5px solid #e2e8f0; overflow-x: auto; scrollbar-width: none; background: #fafcff; }
.ms-tabs::-webkit-scrollbar { display: none; }
.ms-tab {
    padding: 14px 22px; background: none; border: none; flex: 1 1 auto; color: #64748b;
    font-size: 13.5px; font-weight: 700; cursor: pointer; border-bottom: 3px solid transparent;
    transition: all 0.18s; white-space: nowrap; text-align: center; outline: none;
    display: inline-flex; align-items: center; justify-content: center; gap: 8px;
}
.ms-tab:hover { color: #024442; background: #f8fafc; }
.ms-tab.active { color: #024442; border-bottom-color: #024442; background: #fff; }
.ms-tab-badge {
    display: inline-block; background: #e2e8f0; color: #334155;
    padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 800;
}
.ms-tab.active .ms-tab-badge { background: #024442; color: #fff; }

/* Filter Bar */
.hr-filter-bar {
    padding: 14px 18px; border-bottom: 1px solid #e2e8f0; background: #fff;
    display: flex; flex-direction: column; gap: 12px;
}
.hr-stage-pills { display: flex; flex-wrap: wrap; gap: 6px; }
.hr-pill {
    padding: 5px 11px; border-radius: 999px; border: 1px solid #e2e8f0; background: #f8fafc;
    color: #475569; font-size: 12px; font-weight: 700; cursor: pointer; transition: all 0.15s;
    display: inline-flex; align-items: center; gap: 6px;
}
.hr-pill:hover { border-color: #024442; color: #024442; }
.hr-pill.active { background: #024442; color: #fff; border-color: #024442; }
.hr-pill span.cnt { background: rgba(15,23,42,0.08); padding: 1px 6px; border-radius: 999px; font-size: 10.5px; }
.hr-pill.active span.cnt { background: rgba(255,255,255,0.22); color: #fff; }

.hr-search-row { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
.hr-input, .hr-select, .hr-textarea {
    padding: 8px 12px; border: 1.5px solid #e2e8f0; border-radius: 9px;
    font-size: 13px; background: #fff; color: #0f172a; outline: none; font-family: inherit; box-sizing: border-box;
}
.hr-input:focus, .hr-select:focus, .hr-textarea:focus { border-color: #024442; }

/* Table */
.hr-table-wrap { overflow-x: auto; }
.hr-table { width: 100%; border-collapse: collapse; font-size: 13px; }
.hr-table th {
    text-align: left; padding: 11px 14px; font-size: 11px; font-weight: 800;
    text-transform: uppercase; letter-spacing: 0.4px; color: #64748b;
    background: #f8fafc; border-bottom: 1px solid #e2e8f0; white-space: nowrap;
}
.hr-table td {
    padding: 12px 14px; border-bottom: 1px solid #f1f5f9; vertical-align: middle; color: #334155;
}
.hr-table tr:hover td { background: #fafcff; }
.hr-stage-badge {
    display: inline-flex; align-items: center; gap: 5px;
    padding: 3px 10px; border-radius: 999px; font-size: 11.5px; font-weight: 700; white-space: nowrap;
}
.hr-btn {
    display: inline-flex; align-items: center; gap: 6px; padding: 7px 13px;
    border-radius: 8px; font-size: 12.5px; font-weight: 700; border: 1px solid transparent;
    cursor: pointer; text-decoration: none; transition: all 0.14s; line-height: 1.2;
}
.hr-btn-primary { background: #024442; color: #fff !important; }
.hr-btn-primary:hover { background: #035e5b; }
.hr-btn-secondary { background: #f8fafc; color: #334155 !important; border-color: #cbd5e1; }
.hr-btn-secondary:hover { background: #f1f5f9; }
.hr-btn-purple { background: #f5f3ff; color: #6d28d9 !important; border-color: #ddd6fe; }
.hr-btn-purple:hover { background: #ede9fe; }
.hr-btn-success { background: #ecfdf5; color: #047857 !important; border-color: #a7f3d0; }
.hr-btn-success:hover { background: #d1fae5; }
.hr-btn-danger { background: #fef2f2; color: #b91c1c !important; border-color: #fecaca; }
.hr-btn-danger:hover { background: #fee2e2; }
.hr-btn-sm { padding: 5px 9px; font-size: 11.5px; border-radius: 7px; }

/* Candidate Workspace Modal */
.hr-modal-lg .modal-content { max-width: 820px; width: 96%; max-height: 92vh; display: flex; flex-direction: column; }
.hr-modal-lg .modal-body { overflow-y: auto; padding: 20px 24px; }
.hr-stepper {
    display: flex; align-items: center; gap: 4px; flex-wrap: wrap;
    background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 10px 12px; margin-bottom: 16px;
}
.hr-step-item {
    font-size: 11px; font-weight: 700; padding: 4px 9px; border-radius: 999px;
    background: #e2e8f0; color: #64748b; display: inline-flex; align-items: center; gap: 4px;
}
.hr-step-item.done { background: #dcfce7; color: #15803d; }
.hr-step-item.current { background: #024442; color: #fff; }
.hr-section {
    border: 1px solid #e2e8f0; border-radius: 12px; padding: 15px 16px; margin-bottom: 14px; background: #fff;
}
.hr-section-title {
    font-size: 12.5px; font-weight: 800; color: #0f172a; text-transform: uppercase;
    letter-spacing: 0.4px; margin: 0 0 12px; display: flex; align-items: center; justify-content: space-between; gap: 8px;
}
.hr-grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
@media (max-width: 640px) { .hr-grid-2 { grid-template-columns: 1fr; } }

.hr-stars { display: inline-flex; gap: 4px; font-size: 18px; cursor: pointer; }
.hr-star { color: #cbd5e1; transition: color 0.12s; }
.hr-star.filled { color: #f59e0b; }

.hr-int-card {
    border: 1px solid #e2e8f0; border-radius: 10px; padding: 12px 14px; margin-bottom: 10px; background: #fafcff;
}
.hr-timeline-item {
    display: flex; gap: 10px; padding: 8px 0; border-bottom: 1px dashed #e2e8f0; font-size: 12.5px;
}
.hr-timeline-item:last-child { border-bottom: none; }
.hr-timeline-dot {
    width: 8px; height: 8px; border-radius: 50%; background: #024442; margin-top: 6px; flex-shrink: 0;
}
.hr-skill-chip {
    display: inline-block; background: #f1f5f9; color: #334155; border: 1px solid #e2e8f0;
    padding: 2px 8px; border-radius: 6px; font-size: 11.5px; font-weight: 600; margin: 2px 4px 2px 0;
}
</style>

<div class="height-100 hr-page">

    <!-- Header -->
    <div class="hr-header">
        <div>
            <h1><i class="fas fa-user-tie" style="color:#024442;"></i> Hiring &amp; Recruitment Hub</h1>
            <p>Full hiring pipeline: CV screening, HR-only alerts, interview scheduling, evaluations, and offers.</p>
        </div>
        <div class="hr-header-actions">
            <?php if ($hrRecipientCount > 0): ?>
                <span class="hr-notif-pill" title="Active users with HR / Job Applications module access receiving automatic email alerts for new CVs">
                    <i class="fas fa-bell"></i> HR CV Alerts Active (<?= $hrRecipientCount ?> <?= $hrRecipientCount === 1 ? 'user' : 'users' ?>)
                </span>
            <?php else: ?>
                <span class="hr-notif-pill warn" title="No active users currently have HR / Job Applications module access">
                    <i class="fas fa-exclamation-triangle"></i> No HR Alert Recipients Found
                </span>
            <?php endif; ?>
            <button type="button" class="hr-btn hr-btn-primary" onclick="openPosModal('add')">
                <i class="fas fa-plus"></i> Announce Position
            </button>
        </div>
    </div>

    <!-- KPI Cards -->
    <div class="hr-stats">
        <div class="hr-stat-card">
            <div class="hr-stat-ico" style="background:#f1f5f9;color:#475569;"><i class="fas fa-file-alt"></i></div>
            <div>
                <div class="hr-stat-val"><?= $total_apps ?></div>
                <div class="hr-stat-lbl">Total Applicants</div>
            </div>
        </div>
        <div class="hr-stat-card">
            <div class="hr-stat-ico" style="background:#e0f2fe;color:#0369a1;"><i class="fas fa-inbox"></i></div>
            <div>
                <div class="hr-stat-val"><?= (int)$stageCounts['new'] ?></div>
                <div class="hr-stat-lbl">New CVs</div>
            </div>
        </div>
        <div class="hr-stat-card">
            <div class="hr-stat-ico" style="background:#ede9fe;color:#6d28d9;"><i class="fas fa-calendar-check"></i></div>
            <div>
                <div class="hr-stat-val"><?= count($upcomingInterviews) ?></div>
                <div class="hr-stat-lbl">Upcoming Interviews</div>
            </div>
        </div>
        <div class="hr-stat-card">
            <div class="hr-stat-ico" style="background:#d1fae5;color:#047857;"><i class="fas fa-user-check"></i></div>
            <div>
                <div class="hr-stat-val"><?= (int)$stageCounts['offer_sent'] + (int)$stageCounts['hired'] ?></div>
                <div class="hr-stat-lbl">Offers &amp; Hired</div>
            </div>
        </div>
        <div class="hr-stat-card">
            <div class="hr-stat-ico" style="background:#fef3c7;color:#b45309;"><i class="fas fa-briefcase"></i></div>
            <div>
                <div class="hr-stat-val"><?= $total_open_pos ?></div>
                <div class="hr-stat-lbl">Open Positions</div>
            </div>
        </div>
    </div>

    <!-- Tabs Container -->
    <div class="ms-tabs-container">
        <div class="ms-tabs">
            <button type="button" class="ms-tab <?= $active_tab === 'ms-applications' ? 'active' : '' ?>" onclick="switchTab(event, 'ms-applications')">
                <i class="fas fa-stream"></i> Hiring Pipeline
                <span class="ms-tab-badge"><?= $total_apps ?></span>
            </button>
            <button type="button" class="ms-tab <?= $active_tab === 'ms-interviews' ? 'active' : '' ?>" onclick="switchTab(event, 'ms-interviews')">
                <i class="fas fa-calendar-alt"></i> Interview Schedule
                <span class="ms-tab-badge"><?= count($upcomingInterviews) ?></span>
            </button>
            <button type="button" class="ms-tab <?= $active_tab === 'ms-positions' ? 'active' : '' ?>" onclick="switchTab(event, 'ms-positions')">
                <i class="fas fa-briefcase"></i> Open Positions
                <span class="ms-tab-badge"><?= $total_pos ?></span>
            </button>
        </div>

        <!-- ═══════════════════════════════════════════════════════════════════ -->
        <!-- TAB 1: HIRING PIPELINE                                              -->
        <!-- ═══════════════════════════════════════════════════════════════════ -->
        <div id="ms-applications" class="ms-tab-content" style="display:<?= $active_tab === 'ms-applications' ? 'block' : 'none' ?>;">
            <div class="hr-filter-bar">
                <div class="hr-stage-pills" id="hrStagePills">
                    <button type="button" class="hr-pill active" data-stage="all" onclick="filterStage('all', this)">
                        All <span class="cnt"><?= $total_apps ?></span>
                    </button>
                    <?php foreach (['new', 'screening', 'shortlisted', 'interview_scheduled', 'interviewed', 'offer_sent', 'hired', 'rejected'] as $stKey): ?>
                        <button type="button" class="hr-pill" data-stage="<?= $stKey ?>" onclick="filterStage('<?= $stKey ?>', this)">
                            <?= htmlspecialchars($stages[$stKey]['label']) ?>
                            <span class="cnt"><?= (int)$stageCounts[$stKey] ?></span>
                        </button>
                    <?php endforeach; ?>
                </div>
                <div class="hr-search-row">
                    <input type="text" id="hrSearchInput" class="hr-input" style="flex:1 1 240px;" placeholder="Search applicant name, email, phone, skills..." oninput="applyAppFilters()">
                    <select id="hrPosFilter" class="hr-select" style="min-width:200px;" onchange="applyAppFilters()">
                        <option value="">All Positions</option>
                        <?php foreach (array_keys($positionFilterOpts) as $po): ?>
                            <option value="<?= htmlspecialchars(strtolower($po)) ?>"><?= htmlspecialchars($po) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="hr-table-wrap">
                <table class="hr-table" id="hrAppsTable">
                    <thead>
                        <tr>
                            <th>Applicant</th>
                            <th>Position &amp; Exp</th>
                            <th>Pipeline Stage</th>
                            <th>Interview / Rating</th>
                            <th>Applied</th>
                            <th style="text-align:right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($appsList)): ?>
                        <tr>
                            <td colspan="6" style="text-align:center;padding:48px 20px;color:#94a3b8;">
                                <i class="fas fa-inbox" style="font-size:2rem;display:block;margin-bottom:8px;color:#cbd5e1;"></i>
                                No job applications yet.
                            </td>
                        </tr>
                        <?php else: foreach ($appsList as $app):
                            $aid   = (int)$app['id'];
                            $name  = $app['name'] ?: 'Unknown';
                            $email = $app['email'] ?? '';
                            $phone = $app['phone'] ?? '';
                            $pos   = $app['position'] ?? '';
                            $exp   = $app['experience'] ?? '';
                            $st    = $app['norm_status'];
                            $meta  = $stages[$st] ?? $stages['new'];
                            $rating = !empty($app['rating']) ? (int)$app['rating'] : 0;
                            $nextInt = !empty($app['next_interview_info']) ? explode('|', $app['next_interview_info'], 2) : null;
                            $hay   = strtolower($name . ' ' . $email . ' ' . $phone . ' ' . $pos . ' ' . ($app['skills'] ?? ''));
                        ?>
                        <tr class="hr-app-row" data-stage="<?= htmlspecialchars($st) ?>" data-pos="<?= htmlspecialchars(strtolower($pos)) ?>" data-hay="<?= htmlspecialchars($hay) ?>">
                            <td>
                                <div style="display:flex;align-items:center;gap:10px;cursor:pointer;" onclick="openCandidateModal(<?= $aid ?>)">
                                    <div class="avatar <?= appAvatarColor($name) ?>" style="flex-shrink:0;"><?= strtoupper(substr($name, 0, 1)) ?></div>
                                    <div>
                                        <div style="font-weight:700;color:#0f172a;"><?= htmlspecialchars($name) ?></div>
                                        <div style="font-size:11.5px;color:#64748b;"><?= htmlspecialchars($email) ?><?= $phone ? ' · ' . htmlspecialchars($phone) : '' ?></div>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <div style="font-weight:600;color:#1e293b;"><?= htmlspecialchars($pos ?: 'General Application') ?></div>
                                <?php if ($exp): ?>
                                    <div style="font-size:11.5px;color:#64748b;"><?= htmlspecialchars($exp) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="hr-stage-badge" style="background:<?= $meta['bg'] ?>;color:<?= $meta['color'] ?>;border:1px solid <?= $meta['border'] ?>;">
                                    <?= htmlspecialchars($meta['label']) ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($nextInt): ?>
                                    <div style="font-size:12px;font-weight:700;color:#6d28d9;">
                                        <i class="fas fa-video"></i> <?= date('M j · g:i A', strtotime($nextInt[0])) ?>
                                    </div>
                                    <div style="font-size:11px;color:#64748b;"><?= htmlspecialchars($nextInt[1] ?? 'Interview') ?></div>
                                <?php elseif ($rating > 0): ?>
                                    <div style="color:#f59e0b;font-size:12px;letter-spacing:1px;">
                                        <?= str_repeat('★', $rating) . str_repeat('☆', 5 - $rating) ?>
                                    </div>
                                <?php else: ?>
                                    <span style="font-size:11.5px;color:#94a3b8;">Not scheduled</span>
                                <?php endif; ?>
                            </td>
                            <td style="font-size:12px;color:#64748b;white-space:nowrap;">
                                <?= appTimeAgo($app['applied_at'] ?? '') ?>
                            </td>
                            <td style="text-align:right;white-space:nowrap;">
                                <div style="display:inline-flex;gap:5px;align-items:center;">
                                    <button type="button" class="hr-btn hr-btn-primary hr-btn-sm" onclick="openCandidateModal(<?= $aid ?>)">
                                        <i class="fas fa-folder-open"></i> Manage
                                    </button>
                                    <button type="button" class="hr-btn hr-btn-purple hr-btn-sm" onclick="openScheduleModal(<?= $aid ?>, '<?= htmlspecialchars(addslashes($name), ENT_QUOTES) ?>', '<?= htmlspecialchars(addslashes($pos), ENT_QUOTES) ?>')" title="Schedule Interview">
                                        <i class="fas fa-calendar-plus"></i>
                                    </button>
                                    <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this application and its interview history permanently?');">
                                        <?= gfx_csrf_field() ?>
                                        <input type="hidden" name="delete_app" value="1">
                                        <input type="hidden" name="app_id" value="<?= $aid ?>">
                                        <button type="submit" class="hr-btn hr-btn-danger hr-btn-sm" title="Delete">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- ═══════════════════════════════════════════════════════════════════ -->
        <!-- TAB 2: INTERVIEW SCHEDULE                                           -->
        <!-- ═══════════════════════════════════════════════════════════════════ -->
        <div id="ms-interviews" class="ms-tab-content" style="display:<?= $active_tab === 'ms-interviews' ? 'block' : 'none' ?>;padding:18px;">
            <h3 style="margin:0 0 12px;font-size:14.5px;font-weight:800;color:#0f172a;">
                <i class="fas fa-clock" style="color:#6d28d9;"></i> Upcoming Scheduled Interviews (<?= count($upcomingInterviews) ?>)
            </h3>

            <?php if (empty($upcomingInterviews)): ?>
                <div style="text-align:center;padding:34px 20px;border:1.5px dashed #e2e8f0;border-radius:12px;color:#94a3b8;margin-bottom:22px;">
                    <i class="fas fa-calendar-check" style="font-size:1.8rem;display:block;margin-bottom:6px;color:#cbd5e1;"></i>
                    No upcoming interviews scheduled yet. Open any applicant in <strong>Hiring Pipeline</strong> to schedule one.
                </div>
            <?php else: ?>
                <div class="hr-table-wrap" style="border:1px solid #e2e8f0;border-radius:11px;margin-bottom:24px;">
                    <table class="hr-table">
                        <thead>
                            <tr>
                                <th>Date &amp; Time</th>
                                <th>Candidate &amp; Role</th>
                                <th>Round &amp; Mode</th>
                                <th>Interviewer</th>
                                <th style="text-align:right;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($upcomingInterviews as $iv):
                                $isToday = ($iv['interview_date'] === $todayDate);
                                $loc = trim((string)($iv['location_or_link'] ?? ''));
                                $isUrl = ($loc !== '' && preg_match('/^https?:\/\//i', $loc));
                            ?>
                            <tr style="<?= $isToday ? 'background:#faf5ff;' : '' ?>">
                                <td style="white-space:nowrap;">
                                    <div style="font-weight:800;color:<?= $isToday ? '#6d28d9' : '#0f172a' ?>;">
                                        <?= $isToday ? '<span style="background:#6d28d9;color:#fff;font-size:10px;padding:1px 6px;border-radius:5px;margin-right:5px;">TODAY</span>' : '' ?>
                                        <?= date('D, M j, Y', strtotime($iv['interview_date'])) ?>
                                    </div>
                                    <div style="font-size:12px;color:#475569;"><?= date('g:i A', strtotime($iv['interview_time'])) ?> (<?= (int)$iv['duration_minutes'] ?> min)</div>
                                </td>
                                <td>
                                    <div style="font-weight:700;color:#0f172a;cursor:pointer;" onclick="openCandidateModal(<?= (int)$iv['application_id'] ?>)"><?= htmlspecialchars($iv['cand_name']) ?></div>
                                    <div style="font-size:11.5px;color:#64748b;"><?= htmlspecialchars($iv['cand_position']) ?></div>
                                </td>
                                <td>
                                    <div style="font-weight:700;color:#024442;"><?= htmlspecialchars($iv['round_name']) ?></div>
                                    <div style="font-size:11.5px;color:#64748b;">
                                        <?= htmlspecialchars($iv['interview_mode']) ?>
                                        <?php if ($isUrl): ?>
                                            &middot; <a href="<?= htmlspecialchars($loc) ?>" target="_blank" style="color:#024442;font-weight:700;">Join Link &rarr;</a>
                                        <?php elseif ($loc !== ''): ?>
                                            &middot; <?= htmlspecialchars($loc) ?>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td style="font-size:12.5px;font-weight:600;color:#334155;">
                                    <?= htmlspecialchars($iv['interviewer_name'] ?: ($iv['int_user_name'] ?: 'HR Panel')) ?>
                                </td>
                                <td style="text-align:right;white-space:nowrap;">
                                    <button type="button" class="hr-btn hr-btn-success hr-btn-sm" onclick="openFeedbackModal(<?= (int)$iv['id'] ?>, '<?= htmlspecialchars(addslashes($iv['round_name']), ENT_QUOTES) ?>', 'completed', '', '')">
                                        <i class="fas fa-check"></i> Log Outcome
                                    </button>
                                    <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" onclick="openCandidateModal(<?= (int)$iv['application_id'] ?>)">
                                        <i class="fas fa-user"></i> Profile
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <h3 style="margin:0 0 12px;font-size:14.5px;font-weight:800;color:#475569;">
                <i class="fas fa-history"></i> Past &amp; Completed Interviews (<?= count($pastInterviews) ?>)
            </h3>
            <?php if (empty($pastInterviews)): ?>
                <div style="font-size:12.5px;color:#94a3b8;padding:12px 0;">No past interviews recorded yet.</div>
            <?php else: ?>
                <div class="hr-table-wrap" style="border:1px solid #e2e8f0;border-radius:11px;">
                    <table class="hr-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Candidate &amp; Round</th>
                                <th>Outcome &amp; Score</th>
                                <th>Feedback</th>
                                <th style="text-align:right;">Open</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($pastInterviews as $iv):
                                $oc = $iv['outcome'] ?: 'completed';
                                $ocColors = [
                                    'completed' => ['#dcfce7', '#15803d'],
                                    'no_show'   => ['#fee2e2', '#b91c1c'],
                                    'cancelled' => ['#f1f5f9', '#475569'],
                                    'scheduled' => ['#fef9c3', '#a16207'],
                                ];
                                $cPair = $ocColors[$oc] ?? ['#f1f5f9', '#475569'];
                            ?>
                            <tr>
                                <td style="white-space:nowrap;font-size:12px;color:#64748b;">
                                    <?= date('M j, Y', strtotime($iv['interview_date'])) ?><br>
                                    <?= date('g:i A', strtotime($iv['interview_time'])) ?>
                                </td>
                                <td>
                                    <div style="font-weight:700;color:#0f172a;"><?= htmlspecialchars($iv['cand_name']) ?></div>
                                    <div style="font-size:11.5px;color:#64748b;"><?= htmlspecialchars($iv['cand_position']) ?> · <?= htmlspecialchars($iv['round_name']) ?></div>
                                </td>
                                <td>
                                    <span class="hr-stage-badge" style="background:<?= $cPair[0] ?>;color:<?= $cPair[1] ?>;"><?= ucfirst(str_replace('_', ' ', $oc)) ?></span>
                                    <?php if (!empty($iv['score'])): ?>
                                        <div style="color:#f59e0b;font-size:12px;margin-top:3px;"><?= str_repeat('★', (int)$iv['score']) . str_repeat('☆', 5 - (int)$iv['score']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td style="font-size:12px;color:#475569;max-width:260px;">
                                    <?= $iv['feedback'] ? htmlspecialchars(mb_substr($iv['feedback'], 0, 120)) : '<span style="color:#94a3b8;">No feedback logged</span>' ?>
                                </td>
                                <td style="text-align:right;">
                                    <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" onclick="openCandidateModal(<?= (int)$iv['application_id'] ?>)">View</button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <!-- ═══════════════════════════════════════════════════════════════════ -->
        <!-- TAB 3: OPEN POSITIONS                                               -->
        <!-- ═══════════════════════════════════════════════════════════════════ -->
        <div id="ms-positions" class="ms-tab-content" style="display:<?= $active_tab === 'ms-positions' ? 'block' : 'none' ?>;">
            <div class="hr-table-wrap">
                <table class="hr-table">
                    <thead>
                        <tr>
                            <th>Position</th>
                            <th>Department</th>
                            <th>Location</th>
                            <th>Type</th>
                            <th>Status</th>
                            <th style="text-align:right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($total_pos > 0): while ($pos = $positions->fetch_assoc()):
                            $pStat = $pos['status'] ?? 'open';
                        ?>
                        <tr>
                            <td>
                                <div style="font-weight:700;color:#0f172a;"><?= htmlspecialchars($pos['position'] ?: 'Position') ?></div>
                                <?php if (!empty($pos['salary_range'])): ?>
                                    <div style="font-size:11.5px;color:#15803d;font-weight:600;"><?= htmlspecialchars($pos['salary_range']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($pos['department'] ?: '—') ?></td>
                            <td><?= htmlspecialchars($pos['location'] ?: '—') ?></td>
                            <td><?= htmlspecialchars($pos['job_type'] ?: '—') ?></td>
                            <td>
                                <span class="hr-stage-badge" style="background:<?= $pStat === 'open' ? '#dcfce7;color:#15803d' : '#f1f5f9;color:#64748b' ?>;">
                                    <?= ucfirst(htmlspecialchars($pStat)) ?>
                                </span>
                            </td>
                            <td style="text-align:right;white-space:nowrap;">
                                <div style="display:inline-flex;gap:5px;">
                                    <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" title="View" onclick="openPosViewModal(<?= (int)$pos['id'] ?>)"><i class="fas fa-eye"></i></button>
                                    <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" title="Edit" onclick="openPosModal('edit', <?= (int)$pos['id'] ?>)"><i class="fas fa-pencil-alt"></i></button>
                                    <form method="POST" style="display:inline;">
                                        <?= gfx_csrf_field() ?>
                                        <input type="hidden" name="toggle_position" value="1">
                                        <input type="hidden" name="pos_id" value="<?= (int)$pos['id'] ?>">
                                        <input type="hidden" name="pos_status" value="<?= htmlspecialchars($pStat) ?>">
                                        <button type="submit" class="hr-btn hr-btn-secondary hr-btn-sm" title="<?= $pStat === 'open' ? 'Close' : 'Reopen' ?>">
                                            <i class="fas <?= $pStat === 'open' ? 'fa-lock' : 'fa-unlock' ?>"></i>
                                        </button>
                                    </form>
                                    <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this position?');">
                                        <?= gfx_csrf_field() ?>
                                        <input type="hidden" name="delete_position" value="1">
                                        <input type="hidden" name="pos_id" value="<?= (int)$pos['id'] ?>">
                                        <button type="submit" class="hr-btn hr-btn-danger hr-btn-sm" title="Delete"><i class="fas fa-trash"></i></button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        <?php endwhile; else: ?>
                        <tr>
                            <td colspan="6" style="text-align:center;padding:42px;color:#94a3b8;">
                                No positions yet. <a href="#" onclick="openPosModal('add');return false;" style="color:#024442;font-weight:700;">Announce one &rarr;</a>
                            </td>
                        </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════════════ -->
<!-- CANDIDATE WORKSPACE MODAL                                                   -->
<!-- ═══════════════════════════════════════════════════════════════════════════ -->
<div id="candidateModal" class="modal-overlay hr-modal-lg" onclick="if(event.target===this)closeCandidateModal()">
    <div class="modal-content">
        <div class="modal-header" style="background:#024442;color:#fff;padding:18px 24px;display:flex;justify-content:space-between;align-items:center;">
            <div>
                <h4 style="margin:0;font-size:1.1rem;font-weight:800;color:#fff;" id="cmName">Candidate</h4>
                <div style="font-size:12px;color:rgba(255,255,255,0.82);margin-top:2px;" id="cmSub"></div>
            </div>
            <button type="button" onclick="closeCandidateModal()" style="background:none;border:none;color:#fff;font-size:22px;cursor:pointer;">&times;</button>
        </div>
        <div class="modal-body" id="cmBody">
            <div style="text-align:center;padding:40px;color:#64748b;"><i class="fas fa-spinner fa-spin"></i> Loading candidate profile...</div>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════════════ -->
<!-- SCHEDULE / RESCHEDULE INTERVIEW MODAL                                       -->
<!-- ═══════════════════════════════════════════════════════════════════════════ -->
<div id="interviewModal" class="modal-overlay" onclick="if(event.target===this)closeScheduleModal()">
    <div class="modal-content" style="max-width:560px;">
        <div class="modal-header" style="background:#024442;color:#fff;padding:16px 22px;display:flex;justify-content:space-between;align-items:center;">
            <h4 style="margin:0;font-size:1.02rem;font-weight:800;color:#fff;" id="ivModalTitle"><i class="fas fa-calendar-plus"></i> Schedule Interview</h4>
            <button type="button" onclick="closeScheduleModal()" style="background:none;border:none;color:#fff;font-size:20px;cursor:pointer;">&times;</button>
        </div>
        <form id="ivForm" onsubmit="submitInterviewForm(event)">
            <input type="hidden" name="interview_id" id="ivId" value="0">
            <input type="hidden" name="app_id" id="ivAppId" value="0">
            <div class="modal-body" style="padding:18px 22px;max-height:72vh;overflow-y:auto;">
                <div id="ivCandBanner" style="background:#f0fdfa;border:1px solid #99f6e4;border-radius:9px;padding:9px 12px;font-size:12.5px;color:#024442;font-weight:700;margin-bottom:14px;"></div>

                <div style="margin-bottom:12px;">
                    <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:5px;">Interview Round *</label>
                    <input type="text" name="round_name" id="ivRound" class="hr-input" style="width:100%;" list="ivRoundPresets" value="Initial HR Screening" required>
                    <datalist id="ivRoundPresets">
                        <option value="Initial HR Screening">
                        <option value="Technical / Portfolio Review">
                        <option value="Practical Assessment Discussion">
                        <option value="Final Management Interview">
                    </datalist>
                </div>

                <div class="hr-grid-2" style="margin-bottom:12px;">
                    <div>
                        <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:5px;">Date *</label>
                        <input type="date" name="interview_date" id="ivDate" class="hr-input" style="width:100%;" required>
                    </div>
                    <div>
                        <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:5px;">Time *</label>
                        <input type="time" name="interview_time" id="ivTime" class="hr-input" style="width:100%;" value="11:00" required>
                    </div>
                </div>

                <div class="hr-grid-2" style="margin-bottom:12px;">
                    <div>
                        <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:5px;">Format / Mode</label>
                        <select name="interview_mode" id="ivMode" class="hr-select" style="width:100%;">
                            <option value="Online (Google Meet)">Online (Google Meet)</option>
                            <option value="Online (Zoom)">Online (Zoom)</option>
                            <option value="In-Person (Office)">In-Person (Office)</option>
                            <option value="Phone Call">Phone Call</option>
                        </select>
                    </div>
                    <div>
                        <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:5px;">Duration (Minutes)</label>
                        <select name="duration_minutes" id="ivDur" class="hr-select" style="width:100%;">
                            <option value="15">15 mins</option>
                            <option value="30" selected>30 mins</option>
                            <option value="45">45 mins</option>
                            <option value="60">60 mins</option>
                            <option value="90">90 mins</option>
                        </select>
                    </div>
                </div>

                <div style="margin-bottom:12px;">
                    <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:5px;">Meeting Link or Office Address</label>
                    <input type="text" name="location_or_link" id="ivLoc" class="hr-input" style="width:100%;" placeholder="https://meet.google.com/... or Graphicafix Office, Islamabad">
                </div>

                <div class="hr-grid-2" style="margin-bottom:12px;">
                    <div>
                        <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:5px;">Assign Team Interviewer</label>
                        <select name="interviewer_user_id" id="ivInterviewerUid" class="hr-select" style="width:100%;">
                            <option value="">-- Select Staff (optional) --</option>
                            <?php foreach ($staffList as $stf): ?>
                                <option value="<?= (int)$stf['user_id'] ?>"><?= htmlspecialchars($stf['name']) ?> (<?= htmlspecialchars($stf['role']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:5px;">Interviewer Display Name</label>
                        <input type="text" name="interviewer_name" id="ivInterviewerName" class="hr-input" style="width:100%;" placeholder="e.g. HR Panel">
                    </div>
                </div>

                <div style="margin-bottom:12px;">
                    <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:5px;">Notes / Preparation Instructions for Candidate</label>
                    <textarea name="notes_for_candidate" id="ivCandNotes" class="hr-textarea" rows="2" style="width:100%;" placeholder="e.g. Please have your recent portfolio ready to share on screen."></textarea>
                </div>

                <label style="display:inline-flex;align-items:center;gap:8px;font-size:12.5px;font-weight:700;color:#024442;cursor:pointer;">
                    <input type="checkbox" name="send_invite" id="ivSendInvite" value="1" checked>
                    Send interview invitation email to candidate automatically
                </label>
            </div>
            <div class="modal-footer" style="padding:14px 22px;border-top:1px solid #e2e8f0;display:flex;justify-content:flex-end;gap:8px;">
                <button type="button" class="hr-btn hr-btn-secondary" onclick="closeScheduleModal()">Cancel</button>
                <button type="submit" class="hr-btn hr-btn-primary" id="ivSubmitBtn"><i class="fas fa-paper-plane"></i> Save &amp; Send Invite</button>
            </div>
        </form>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════════════ -->
<!-- INTERVIEW FEEDBACK & OUTCOME MODAL                                          -->
<!-- ═══════════════════════════════════════════════════════════════════════════ -->
<div id="feedbackModal" class="modal-overlay" onclick="if(event.target===this)closeFeedbackModal()">
    <div class="modal-content" style="max-width:480px;">
        <div class="modal-header" style="background:#024442;color:#fff;padding:16px 22px;display:flex;justify-content:space-between;align-items:center;">
            <h4 style="margin:0;font-size:1rem;font-weight:800;color:#fff;" id="fbTitle">Log Interview Outcome</h4>
            <button type="button" onclick="closeFeedbackModal()" style="background:none;border:none;color:#fff;font-size:20px;cursor:pointer;">&times;</button>
        </div>
        <form id="fbForm" onsubmit="submitFeedbackForm(event)">
            <input type="hidden" name="interview_id" id="fbInterviewId" value="0">
            <div class="modal-body" style="padding:18px 22px;">
                <div class="hr-grid-2" style="margin-bottom:12px;">
                    <div>
                        <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:5px;">Outcome</label>
                        <select name="outcome" id="fbOutcome" class="hr-select" style="width:100%;">
                            <option value="completed">Completed</option>
                            <option value="no_show">No Show</option>
                            <option value="cancelled">Cancelled</option>
                            <option value="scheduled">Still Scheduled</option>
                        </select>
                    </div>
                    <div>
                        <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:5px;">Interview Score (1–5)</label>
                        <select name="score" id="fbScore" class="hr-select" style="width:100%;">
                            <option value="">No Score</option>
                            <option value="5">5 — Strong Hire</option>
                            <option value="4">4 — Good Fit</option>
                            <option value="3">3 — Average / Borderline</option>
                            <option value="2">2 — Below Bar</option>
                            <option value="1">1 — Not a Fit</option>
                        </select>
                    </div>
                </div>
                <div>
                    <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:5px;">Evaluation Feedback</label>
                    <textarea name="feedback" id="fbNotes" class="hr-textarea" rows="4" style="width:100%;" placeholder="Strengths, technical/portfolio quality, communication, recommendation..."></textarea>
                </div>
            </div>
            <div class="modal-footer" style="padding:14px 22px;border-top:1px solid #e2e8f0;display:flex;justify-content:flex-end;gap:8px;">
                <button type="button" class="hr-btn hr-btn-secondary" onclick="closeFeedbackModal()">Cancel</button>
                <button type="submit" class="hr-btn hr-btn-primary"><i class="fas fa-save"></i> Save Outcome</button>
            </div>
        </form>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════════════ -->
<!-- POSITION ADD / EDIT MODAL                                                   -->
<!-- ═══════════════════════════════════════════════════════════════════════════ -->
<div id="posModal" class="modal-overlay" onclick="if(event.target===this)closePosModal()">
    <div class="modal-content" style="max-width:600px;">
        <div class="modal-header" style="background:#024442;color:#fff;padding:16px 22px;display:flex;justify-content:space-between;align-items:center;">
            <h4 style="margin:0;font-size:1.02rem;font-weight:800;color:#fff;display:flex;align-items:center;gap:8px;">
                <span id="posModalIcon"><i class="fas fa-clipboard"></i></span>
                <span id="posModalTitle">Announce Position</span>
            </h4>
            <button type="button" onclick="closePosModal()" style="background:none;border:none;color:#fff;font-size:20px;cursor:pointer;">&times;</button>
        </div>
        <form method="POST" id="posForm">
            <?= gfx_csrf_field() ?>
            <input type="hidden" name="add_position"  id="posActionAdd"  value="1">
            <input type="hidden" name="edit_position" id="posActionEdit" value="" disabled>
            <input type="hidden" name="pos_id"        id="posFormId"     value="">
            <div class="modal-body" style="padding:18px 22px;max-height:72vh;overflow-y:auto;">
                <div style="margin-bottom:12px;">
                    <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:5px;">Position Title *</label>
                    <input type="text" name="pos_title" id="posTitle" class="hr-input" style="width:100%;" placeholder="e.g. Senior Graphic Designer" required>
                </div>
                <div class="hr-grid-2" style="margin-bottom:12px;">
                    <div>
                        <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:5px;">Department</label>
                        <input type="text" name="pos_department" id="posDept" class="hr-input" style="width:100%;" placeholder="e.g. Design">
                    </div>
                    <div>
                        <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:5px;">Location</label>
                        <input type="text" name="pos_location" id="posLocation" class="hr-input" style="width:100%;" placeholder="e.g. Islamabad / Remote">
                    </div>
                </div>
                <div class="hr-grid-2" style="margin-bottom:12px;">
                    <div>
                        <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:5px;">Job Type</label>
                        <select name="pos_type" id="posType" class="hr-select" style="width:100%;">
                            <option value="">Select</option>
                            <option value="Full-Time">Full-Time</option>
                            <option value="Part-Time">Part-Time</option>
                            <option value="Internship">Internship</option>
                            <option value="Remote">Remote</option>
                            <option value="Freelance">Freelance</option>
                        </select>
                    </div>
                    <div>
                        <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:5px;">Salary Range</label>
                        <input type="text" name="pos_salary" id="posSalary" class="hr-input" style="width:100%;" placeholder="e.g. Rs. 60k – 90k">
                    </div>
                </div>
                <div id="posStatusRow" style="display:none;margin-bottom:12px;">
                    <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:5px;">Status</label>
                    <select name="pos_status" id="posStatus" class="hr-select" style="width:100%;">
                        <option value="open">Open</option>
                        <option value="closed">Closed</option>
                    </select>
                </div>
                <div style="margin-bottom:12px;">
                    <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:5px;">Job Description</label>
                    <textarea name="pos_description" id="posDesc" rows="3" class="hr-textarea" style="width:100%;" placeholder="Describe the role and responsibilities..."></textarea>
                </div>
                <div>
                    <label style="display:block;font-size:12px;font-weight:700;color:#1e293b;margin-bottom:5px;">Requirements</label>
                    <textarea name="pos_requirements" id="posReq" rows="3" class="hr-textarea" style="width:100%;" placeholder="List the skills and qualifications required..."></textarea>
                </div>
            </div>
            <div class="modal-footer" style="padding:14px 22px;border-top:1px solid #e2e8f0;display:flex;justify-content:flex-end;gap:8px;">
                <button type="button" class="hr-btn hr-btn-secondary" onclick="closePosModal()">Cancel</button>
                <button type="submit" class="hr-btn hr-btn-primary" id="posSubmitBtn"><i class="fas fa-clipboard"></i> Announce Position</button>
            </div>
        </form>
    </div>
</div>

<!-- POSITION VIEW MODAL -->
<div id="posViewModal" class="modal-overlay" onclick="if(event.target===this)closePosViewModal()">
    <div class="modal-content" style="max-width:560px;">
        <div class="modal-header" style="background:#024442;color:#fff;padding:16px 22px;display:flex;justify-content:space-between;align-items:center;">
            <h4 style="margin:0;font-size:1rem;font-weight:800;color:#fff;"><i class="fas fa-briefcase"></i> Position Details</h4>
            <button type="button" onclick="closePosViewModal()" style="background:none;border:none;color:#fff;font-size:20px;cursor:pointer;">&times;</button>
        </div>
        <div class="modal-body" style="padding:18px 22px;max-height:70vh;overflow-y:auto;">
            <div style="font-size:1.15rem;font-weight:800;color:#0f172a;margin-bottom:6px;" id="pvTitle"></div>
            <div style="font-size:12.5px;color:#64748b;margin-bottom:14px;" id="pvMeta"></div>
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px 14px;margin-bottom:12px;font-size:13px;white-space:pre-line;" id="pvDesc"></div>
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px 14px;font-size:13px;white-space:pre-line;" id="pvReq"></div>
        </div>
        <div class="modal-footer" style="padding:14px 22px;border-top:1px solid #e2e8f0;display:flex;justify-content:flex-end;gap:8px;">
            <button type="button" class="hr-btn hr-btn-secondary" onclick="closePosViewModal()">Close</button>
            <button type="button" class="hr-btn hr-btn-primary" id="pvEditBtn"><i class="fas fa-pencil-alt"></i> Edit Position</button>
        </div>
    </div>
</div>

<div id="hrToastBox" style="position:fixed;bottom:22px;right:22px;z-index:99999;display:flex;flex-direction:column;gap:8px;"></div>

<script>
const HR_CSRF    = window.GFX_CSRF_TOKEN || '';
const HR_STAGES  = <?= json_encode($stages) ?>;
const POS_DATA   = <?= json_encode($pos_js) ?>;
let currentStageFilter = 'all';
let activeCandId = 0;
let activeCandData = null;

function hrEsc(s) {
    return String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
}

function hrToast(msg, type = 'success') {
    const box = document.getElementById('hrToastBox');
    const el  = document.createElement('div');
    const col = type === 'success' ? '#059669' : (type === 'warn' ? '#d97706' : '#dc2626');
    el.style.cssText = `background:#fff;border:1px solid #e2e8f0;border-left:4px solid ${col};border-radius:10px;padding:11px 16px;font-size:13px;font-weight:600;color:#0f172a;box-shadow:0 10px 25px rgba(15,23,42,.12);max-width:360px;`;
    el.textContent = msg;
    box.appendChild(el);
    setTimeout(() => { el.style.opacity = '0'; el.style.transition = 'opacity .25s'; setTimeout(() => el.remove(), 260); }, 3500);
}

async function hrApiPost(action, dataObj) {
    const fd = (dataObj instanceof FormData) ? dataObj : new FormData();
    if (!(dataObj instanceof FormData) && dataObj) {
        Object.entries(dataObj).forEach(([k, v]) => fd.append(k, v));
    }
    fd.append('action', action);
    if (!fd.has('_csrf_token') && HR_CSRF) fd.append('_csrf_token', HR_CSRF);
    const resp = await fetch('hiring_api.php', { method: 'POST', body: fd });
    const raw  = await resp.text();
    try { return JSON.parse(raw.trim()); }
    catch (_) { return { ok: false, message: 'Unexpected server response.' }; }
}

// ── Tabs & Filters ──
function switchTab(event, tabId) {
    const url = new URL(window.location);
    url.searchParams.set('tab', tabId);
    window.history.pushState({}, '', url);
    document.querySelectorAll('.ms-tab-content').forEach(c => c.style.display = 'none');
    document.querySelectorAll('.ms-tab').forEach(t => t.classList.remove('active'));
    const el = document.getElementById(tabId);
    if (el) el.style.display = 'block';
    if (event && event.currentTarget) event.currentTarget.classList.add('active');
}

function filterStage(stage, btn) {
    currentStageFilter = stage;
    document.querySelectorAll('#hrStagePills .hr-pill').forEach(p => p.classList.remove('active'));
    if (btn) btn.classList.add('active');
    applyAppFilters();
}

function applyAppFilters() {
    const q   = (document.getElementById('hrSearchInput')?.value || '').toLowerCase().trim();
    const pos = (document.getElementById('hrPosFilter')?.value || '').toLowerCase().trim();
    document.querySelectorAll('#hrAppsTable tbody tr.hr-app-row').forEach(tr => {
        const okStage = (currentStageFilter === 'all' || tr.dataset.stage === currentStageFilter);
        const okPos   = (!pos || tr.dataset.pos === pos);
        const okQ     = (!q || tr.dataset.hay.includes(q));
        tr.style.display = (okStage && okPos && okQ) ? '' : 'none';
    });
}

// ── Candidate Workspace Modal ──
async function openCandidateModal(appId) {
    activeCandId = appId;
    document.getElementById('cmName').textContent = 'Loading...';
    document.getElementById('cmSub').textContent  = '';
    document.getElementById('cmBody').innerHTML   = '<div style="text-align:center;padding:40px;color:#64748b;"><i class="fas fa-spinner fa-spin"></i> Loading candidate dossier...</div>';
    document.getElementById('candidateModal').classList.add('active');
    document.body.style.overflow = 'hidden';

    const r = await fetch('hiring_api.php?action=get_candidate&id=' + appId);
    const data = await r.json();
    if (!data.ok) {
        document.getElementById('cmBody').innerHTML = `<div style="text-align:center;padding:30px;color:#dc2626;">${hrEsc(data.message || 'Failed to load')}</div>`;
        return;
    }
    activeCandData = data;
    renderCandidateWorkspace(data);
}

function closeCandidateModal() {
    document.getElementById('candidateModal').classList.remove('active');
    document.body.style.overflow = '';
}

function renderCandidateWorkspace(data) {
    const app = data.application;
    const interviews = data.interviews || [];
    const timeline   = data.timeline || [];
    const st         = app.status || 'new';
    const stMeta     = app.stage_meta || HR_STAGES[st] || HR_STAGES.new;
    const curStep    = stMeta.step || 0;

    document.getElementById('cmName').textContent = app.name || 'Candidate';
    document.getElementById('cmSub').innerHTML = `${hrEsc(app.position || 'General Application')} &middot; Applied ${hrEsc(app.applied_formatted)}`;

    const stepOrder = [
        { k: 'new', l: 'New', s: 1 },
        { k: 'screening', l: 'Screening', s: 2 },
        { k: 'shortlisted', l: 'Shortlisted', s: 3 },
        { k: 'interview_scheduled', l: 'Interview', s: 4 },
        { k: 'interviewed', l: 'Evaluated', s: 5 },
        { k: 'offer_sent', l: 'Offer Sent', s: 6 },
        { k: 'hired', l: 'Hired', s: 7 },
    ];
    const stepperHtml = stepOrder.map(x => {
        const cls = (st === x.k) ? 'current' : (curStep > x.s ? 'done' : '');
        return `<span class="hr-step-item ${cls}">${curStep > x.s ? '<i class="fas fa-check"></i>' : ''} ${x.l}</span>`;
    }).join('<i class="fas fa-chevron-right" style="font-size:9px;color:#94a3b8;"></i>');

    const skillsHtml = (app.skills || '').trim()
        ? app.skills.split(',').map(s => s.trim()).filter(Boolean).map(s => `<span class="hr-skill-chip">${hrEsc(s)}</span>`).join('')
        : '<span style="color:#94a3b8;font-size:12px;">Not listed</span>';

    const curRating = parseInt(app.rating || 0, 10);
    let starsHtml = '';
    for (let i = 1; i <= 5; i++) {
        starsHtml += `<span class="hr-star ${i <= curRating ? 'filled' : ''}" data-val="${i}" onclick="setEvalRating(${i})">★</span>`;
    }

    const intHtml = interviews.length ? interviews.map(iv => {
        const isUrl = iv.location_or_link && /^https?:\/\//i.test(iv.location_or_link);
        const ocBadge = iv.outcome === 'completed' ? 'background:#dcfce7;color:#15803d;'
            : (iv.outcome === 'no_show' ? 'background:#fee2e2;color:#b91c1c;'
            : (iv.outcome === 'cancelled' ? 'background:#f1f5f9;color:#475569;' : 'background:#ede9fe;color:#6d28d9;'));
        return `<div class="hr-int-card">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;flex-wrap:wrap;">
                <div>
                    <div style="font-weight:800;color:#0f172a;font-size:13px;">${hrEsc(iv.round_name)}</div>
                    <div style="font-size:12px;color:#024442;font-weight:700;margin-top:2px;">
                        <i class="fas fa-calendar-day"></i> ${hrEsc(iv.date_formatted)} at ${hrEsc(iv.time_formatted)} (${iv.duration_minutes} mins)
                    </div>
                    <div style="font-size:11.5px;color:#64748b;margin-top:2px;">
                        ${hrEsc(iv.interview_mode)}
                        ${iv.display_interviewer ? ' · Interviewer: <strong>' + hrEsc(iv.display_interviewer) + '</strong>' : ''}
                        ${isUrl ? ` · <a href="${hrEsc(iv.location_or_link)}" target="_blank" style="color:#024442;font-weight:700;">Join Link &rarr;</a>` : (iv.location_or_link ? ' · ' + hrEsc(iv.location_or_link) : '')}
                    </div>
                </div>
                <span class="hr-stage-badge" style="${ocBadge}">${hrEsc((iv.outcome || 'scheduled').replace('_', ' '))}</span>
            </div>
            ${iv.feedback ? `<div style="margin-top:8px;padding:8px 10px;background:#fff;border:1px solid #e2e8f0;border-radius:7px;font-size:12px;color:#334155;"><strong>Feedback${iv.score ? ' (' + iv.score + '/5)' : ''}:</strong> ${hrEsc(iv.feedback)}</div>` : ''}
            <div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap;">
                <button type="button" class="hr-btn hr-btn-success hr-btn-sm" onclick='openFeedbackModal(${iv.id}, ${JSON.stringify(iv.round_name)}, ${JSON.stringify(iv.outcome || "completed")}, ${JSON.stringify(iv.score || "")}, ${JSON.stringify(iv.feedback || "")})'><i class="fas fa-comment-dots"></i> Outcome &amp; Feedback</button>
                <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" onclick='openRescheduleModal(${JSON.stringify(iv)})'><i class="fas fa-clock"></i> Reschedule</button>
                <button type="button" class="hr-btn hr-btn-danger hr-btn-sm" onclick="deleteInterview(${iv.id})"><i class="fas fa-trash"></i></button>
            </div>
        </div>`;
    }).join('') : '<div style="font-size:12.5px;color:#94a3b8;padding:6px 0;">No interviews scheduled yet. Click <strong>Schedule Interview</strong> to invite the candidate.</div>';

    const tlHtml = timeline.length ? timeline.map(t => `
        <div class="hr-timeline-item">
            <div class="hr-timeline-dot"></div>
            <div>
                <div style="font-weight:700;color:#0f172a;">${hrEsc(t.summary)}</div>
                ${t.details ? `<div style="color:#475569;margin-top:2px;">${hrEsc(t.details)}</div>` : ''}
                <div style="font-size:11px;color:#94a3b8;margin-top:2px;">${hrEsc(t.time_formatted)}${t.actor_name ? ' · by ' + hrEsc(t.actor_name) : ''}</div>
            </div>
        </div>
    `).join('') : '<div style="font-size:12px;color:#94a3b8;">No activity logged yet.</div>';

    const stageOptions = Object.entries(HR_STAGES).map(([k, v]) =>
        `<option value="${k}" ${k === st ? 'selected' : ''}>${hrEsc(v.label)}</option>`
    ).join('');

    document.getElementById('cmBody').innerHTML = `
        <div class="hr-stepper">${stepperHtml}</div>

        <!-- Profile & CV Quick Bar -->
        <div class="hr-section">
            <div class="hr-section-title">
                <span><i class="fas fa-id-card" style="color:#024442;"></i> Candidate Profile</span>
                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                    ${app.cv_url ? `<a href="${hrEsc(app.cv_url)}" target="_blank" class="hr-btn hr-btn-primary hr-btn-sm"><i class="fas fa-file-pdf"></i> View / Download CV</a>` : ''}
                    ${app.portfolio ? `<a href="${hrEsc(app.portfolio)}" target="_blank" class="hr-btn hr-btn-secondary hr-btn-sm"><i class="fas fa-external-link-alt"></i> Portfolio</a>` : ''}
                    <a href="mailto:${hrEsc(app.email)}?subject=${encodeURIComponent('Regarding your application for ' + (app.position || ''))}" class="hr-btn hr-btn-secondary hr-btn-sm"><i class="fas fa-envelope"></i> Email</a>
                </div>
            </div>
            <div class="hr-grid-2" style="font-size:13px;margin-bottom:10px;">
                <div><strong>Email:</strong> ${hrEsc(app.email || '—')}</div>
                <div><strong>Phone:</strong> ${hrEsc(app.phone || '—')}</div>
                <div><strong>Experience:</strong> ${hrEsc(app.experience || '—')}</div>
                <div><strong>Current Stage:</strong> <span class="hr-stage-badge" style="background:${stMeta.bg};color:${stMeta.color};">${hrEsc(stMeta.label)}</span></div>
            </div>
            <div style="margin-bottom:10px;"><strong style="font-size:12px;color:#64748b;">Skills:</strong><div style="margin-top:4px;">${skillsHtml}</div></div>
            ${app.bio ? `<div style="background:#f8fafc;border-left:3px solid #024442;padding:10px 12px;border-radius:6px;font-size:12.5px;color:#334155;white-space:pre-line;">${hrEsc(app.bio)}</div>` : ''}
        </div>

        <!-- Stage Transition & Offer/Rejection -->
        <div class="hr-section">
            <div class="hr-section-title"><span><i class="fas fa-exchange-alt" style="color:#024442;"></i> Move Hiring Stage</span></div>
            <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:10px;">
                <select id="cmStageSelect" class="hr-select" style="flex:1 1 200px;" onchange="onStageSelectChange()">${stageOptions}</select>
                <label style="display:inline-flex;align-items:center;gap:6px;font-size:12px;font-weight:700;color:#334155;cursor:pointer;">
                    <input type="checkbox" id="cmNotifyCand"> Notify candidate via email
                </label>
                <button type="button" class="hr-btn hr-btn-primary" onclick="saveStageUpdate()"><i class="fas fa-check"></i> Update Stage</button>
            </div>
            <div id="cmOfferBox" style="display:${(st === 'offer_sent' || st === 'hired') ? 'block' : 'none'};background:#f0fdf4;border:1px solid #bbf7d0;border-radius:9px;padding:12px;margin-top:8px;">
                <div class="hr-grid-2" style="margin-bottom:8px;">
                    <div>
                        <label style="display:block;font-size:11.5px;font-weight:700;color:#166534;margin-bottom:4px;">Offered Salary / Package</label>
                        <input type="text" id="cmOfferedSalary" class="hr-input" style="width:100%;" value="${hrEsc(app.offered_salary || '')}" placeholder="e.g. PKR 85,000 / month">
                    </div>
                    <div>
                        <label style="display:block;font-size:11.5px;font-weight:700;color:#166534;margin-bottom:4px;">Joining Date</label>
                        <input type="date" id="cmJoiningDate" class="hr-input" style="width:100%;" value="${hrEsc(app.joining_date || '')}">
                    </div>
                </div>
                <div>
                    <label style="display:block;font-size:11.5px;font-weight:700;color:#166534;margin-bottom:4px;">Offer Notes / Terms</label>
                    <textarea id="cmOfferNotes" class="hr-textarea" rows="2" style="width:100%;" placeholder="Probation period, work mode, perks...">${hrEsc(app.offer_notes || '')}</textarea>
                </div>
            </div>
            <div id="cmRejectBox" style="display:${st === 'rejected' ? 'block' : 'none'};background:#fef2f2;border:1px solid #fecaca;border-radius:9px;padding:10px;margin-top:8px;">
                <label style="display:block;font-size:11.5px;font-weight:700;color:#991b1b;margin-bottom:4px;">Internal Rejection Reason (not emailed)</label>
                <input type="text" id="cmRejectReason" class="hr-input" style="width:100%;" value="${hrEsc(app.rejection_reason || '')}" placeholder="e.g. Skill mismatch, salary expectations, role filled">
            </div>
        </div>

        <!-- Interviews -->
        <div class="hr-section">
            <div class="hr-section-title">
                <span><i class="fas fa-calendar-alt" style="color:#6d28d9;"></i> Interview Rounds (${interviews.length})</span>
                <button type="button" class="hr-btn hr-btn-purple hr-btn-sm" onclick='openScheduleModal(${app.id}, ${JSON.stringify(app.name || "")}, ${JSON.stringify(app.position || "")})'>
                    <i class="fas fa-plus"></i> Schedule Interview
                </button>
            </div>
            ${intHtml}
        </div>

        <!-- HR Evaluation & Notes -->
        <div class="hr-section">
            <div class="hr-section-title"><span><i class="fas fa-star" style="color:#f59e0b;"></i> HR Evaluation &amp; Internal Notes</span></div>
            <div class="hr-grid-2" style="margin-bottom:10px;align-items:center;">
                <div>
                    <label style="display:block;font-size:11.5px;font-weight:700;color:#475569;margin-bottom:4px;">Candidate Rating</label>
                    <input type="hidden" id="cmEvalRating" value="${curRating || ''}">
                    <div class="hr-stars" id="cmStarsWrap">${starsHtml}</div>
                </div>
                <div>
                    <label style="display:block;font-size:11.5px;font-weight:700;color:#475569;margin-bottom:4px;">Expected Salary</label>
                    <input type="text" id="cmExpectedSalary" class="hr-input" style="width:100%;" value="${hrEsc(app.expected_salary || '')}" placeholder="e.g. PKR 70,000">
                </div>
            </div>
            <textarea id="cmHrNotes" class="hr-textarea" rows="3" style="width:100%;margin-bottom:10px;" placeholder="Internal screening notes, strengths, red flags...">${hrEsc(app.hr_notes || '')}</textarea>
            <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" onclick="saveEvaluation()"><i class="fas fa-save"></i> Save Evaluation</button>
        </div>

        <!-- Activity Timeline -->
        <div class="hr-section" style="margin-bottom:0;">
            <div class="hr-section-title"><span><i class="fas fa-history" style="color:#475569;"></i> Hiring Activity Timeline</span></div>
            ${tlHtml}
        </div>
    `;
}

function onStageSelectChange() {
    const val = document.getElementById('cmStageSelect')?.value || '';
    const ob  = document.getElementById('cmOfferBox');
    const rb  = document.getElementById('cmRejectBox');
    const cb  = document.getElementById('cmNotifyCand');
    if (ob) ob.style.display = (val === 'offer_sent' || val === 'hired') ? 'block' : 'none';
    if (rb) rb.style.display = (val === 'rejected') ? 'block' : 'none';
    if (cb) cb.checked = ['shortlisted', 'offer_sent', 'hired', 'rejected'].includes(val);
}

function setEvalRating(val) {
    document.getElementById('cmEvalRating').value = val;
    document.querySelectorAll('#cmStarsWrap .hr-star').forEach(el => {
        el.classList.toggle('filled', parseInt(el.dataset.val, 10) <= val);
    });
}

async function saveStageUpdate() {
    const st = document.getElementById('cmStageSelect')?.value || '';
    const res = await hrApiPost('update_stage', {
        app_id: activeCandId,
        status: st,
        notify_candidate: document.getElementById('cmNotifyCand')?.checked ? '1' : '',
        offered_salary: document.getElementById('cmOfferedSalary')?.value || '',
        joining_date: document.getElementById('cmJoiningDate')?.value || '',
        offer_notes: document.getElementById('cmOfferNotes')?.value || '',
        rejection_reason: document.getElementById('cmRejectReason')?.value || ''
    });
    if (res.ok) {
        hrToast(res.message || 'Stage updated!');
        await openCandidateModal(activeCandId);
        setTimeout(() => location.reload(), 900);
    } else {
        hrToast(res.message || 'Failed to update stage', 'error');
    }
}

async function saveEvaluation() {
    const res = await hrApiPost('save_evaluation', {
        app_id: activeCandId,
        rating: document.getElementById('cmEvalRating')?.value || '',
        expected_salary: document.getElementById('cmExpectedSalary')?.value || '',
        hr_notes: document.getElementById('cmHrNotes')?.value || ''
    });
    if (res.ok) {
        hrToast(res.message || 'Saved!');
        await openCandidateModal(activeCandId);
    } else {
        hrToast(res.message || 'Failed to save', 'error');
    }
}

// ── Schedule / Reschedule Interview ──
function openScheduleModal(appId, candName, position) {
    document.getElementById('ivForm').reset();
    document.getElementById('ivId').value = '0';
    document.getElementById('ivAppId').value = appId;
    document.getElementById('ivModalTitle').innerHTML = '<i class="fas fa-calendar-plus"></i> Schedule Interview';
    document.getElementById('ivCandBanner').textContent = `Candidate: ${candName} — ${position || 'General Application'}`;
    // Default to tomorrow
    const d = new Date(); d.setDate(d.getDate() + 1);
    document.getElementById('ivDate').value = d.toISOString().slice(0, 10);
    document.getElementById('ivTime').value = '11:00';
    document.getElementById('ivSendInvite').checked = true;
    document.getElementById('interviewModal').classList.add('active');
}

function openRescheduleModal(iv) {
    document.getElementById('ivId').value = iv.id;
    document.getElementById('ivAppId').value = iv.application_id;
    document.getElementById('ivModalTitle').innerHTML = '<i class="fas fa-clock"></i> Reschedule Interview';
    document.getElementById('ivCandBanner').textContent = `Rescheduling: ${iv.round_name}`;
    document.getElementById('ivRound').value = iv.round_name || 'Initial HR Screening';
    document.getElementById('ivDate').value = iv.interview_date || '';
    document.getElementById('ivTime').value = (iv.interview_time || '11:00').slice(0, 5);
    document.getElementById('ivDur').value = iv.duration_minutes || 30;
    document.getElementById('ivMode').value = iv.interview_mode || 'Online (Google Meet)';
    document.getElementById('ivLoc').value = iv.location_or_link || '';
    document.getElementById('ivInterviewerUid').value = iv.interviewer_user_id || '';
    document.getElementById('ivInterviewerName').value = iv.interviewer_name || '';
    document.getElementById('ivCandNotes').value = iv.notes_for_candidate || '';
    document.getElementById('ivSendInvite').checked = true;
    document.getElementById('interviewModal').classList.add('active');
}

function closeScheduleModal() {
    document.getElementById('interviewModal').classList.remove('active');
}

async function submitInterviewForm(e) {
    e.preventDefault();
    const btn = document.getElementById('ivSubmitBtn');
    const orig = btn.innerHTML;
    btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';
    const res = await hrApiPost('schedule_interview', new FormData(e.target));
    btn.disabled = false; btn.innerHTML = orig;
    if (res.ok) {
        hrToast(res.message || 'Interview scheduled!');
        closeScheduleModal();
        if (activeCandId > 0 && document.getElementById('candidateModal').classList.contains('active')) {
            await openCandidateModal(activeCandId);
        } else {
            setTimeout(() => location.reload(), 700);
        }
    } else {
        hrToast(res.message || 'Failed to schedule interview', 'error');
    }
}

// ── Interview Feedback Modal ──
function openFeedbackModal(ivId, roundName, outcome, score, feedback) {
    document.getElementById('fbInterviewId').value = ivId;
    document.getElementById('fbTitle').textContent = 'Outcome: ' + (roundName || 'Interview');
    document.getElementById('fbOutcome').value = outcome || 'completed';
    document.getElementById('fbScore').value   = score || '';
    document.getElementById('fbNotes').value   = feedback || '';
    document.getElementById('feedbackModal').classList.add('active');
}
function closeFeedbackModal() {
    document.getElementById('feedbackModal').classList.remove('active');
}
async function submitFeedbackForm(e) {
    e.preventDefault();
    const res = await hrApiPost('update_interview', new FormData(e.target));
    if (res.ok) {
        hrToast(res.message || 'Feedback saved!');
        closeFeedbackModal();
        if (activeCandId > 0 && document.getElementById('candidateModal').classList.contains('active')) {
            await openCandidateModal(activeCandId);
        } else {
            setTimeout(() => location.reload(), 700);
        }
    } else {
        hrToast(res.message || 'Failed to save feedback', 'error');
    }
}
async function deleteInterview(ivId) {
    if (!confirm('Remove this interview round?')) return;
    const res = await hrApiPost('delete_interview', { interview_id: ivId });
    if (res.ok) {
        hrToast(res.message || 'Removed');
        if (activeCandId > 0) await openCandidateModal(activeCandId);
    } else {
        hrToast(res.message || 'Failed to delete', 'error');
    }
}

// ── Positions Add / Edit / View Modals ──
function openPosModal(mode, id) {
    const isEdit = mode === 'edit';
    document.getElementById('posModalTitle').textContent  = isEdit ? 'Edit Position' : 'Announce Position';
    document.getElementById('posModalIcon').innerHTML     = isEdit ? '<i class="fas fa-pencil-alt"></i>' : '<i class="fas fa-clipboard"></i>';
    document.getElementById('posSubmitBtn').innerHTML     = isEdit ? '<i class="fas fa-save"></i> Update Position' : '<i class="fas fa-clipboard"></i> Announce Position';
    document.getElementById('posStatusRow').style.display = isEdit ? 'block' : 'none';
    document.getElementById('posActionAdd').disabled  = isEdit;
    document.getElementById('posActionEdit').disabled = !isEdit;
    document.getElementById('posActionEdit').value    = isEdit ? '1' : '';
    document.getElementById('posFormId').value        = isEdit ? id : '';

    if (isEdit && POS_DATA[id]) {
        const p = POS_DATA[id];
        document.getElementById('posTitle').value    = p.position || '';
        document.getElementById('posDept').value     = p.department || '';
        document.getElementById('posLocation').value = p.location || '';
        document.getElementById('posType').value     = p.job_type || '';
        document.getElementById('posSalary').value   = p.salary_range || '';
        document.getElementById('posDesc').value     = p.description || '';
        document.getElementById('posReq').value      = p.requirements || '';
        document.getElementById('posStatus').value   = p.status || 'open';
    } else {
        document.getElementById('posForm').reset();
    }
    document.getElementById('posModal').classList.add('active');
}
function closePosModal() { document.getElementById('posModal').classList.remove('active'); }

function openPosViewModal(id) {
    const p = POS_DATA[id];
    if (!p) return;
    document.getElementById('pvTitle').textContent = p.position || '—';
    document.getElementById('pvMeta').textContent  = [p.department, p.location, p.job_type, p.salary_range, (p.status || 'open').toUpperCase()].filter(Boolean).join(' · ');
    document.getElementById('pvDesc').textContent  = p.description || 'No description provided.';
    document.getElementById('pvReq').textContent   = p.requirements || 'No specific requirements listed.';
    document.getElementById('pvEditBtn').onclick   = () => { closePosViewModal(); openPosModal('edit', id); };
    document.getElementById('posViewModal').classList.add('active');
}
function closePosViewModal() { document.getElementById('posViewModal').classList.remove('active'); }

document.addEventListener('DOMContentLoaded', () => {
    const deepId = <?= (int)$deep_view_id ?>;
    if (deepId > 0) {
        openCandidateModal(deepId);
    }
});
</script>

<?php include('dashboard_footer.php'); ?>
