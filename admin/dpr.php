<?php
include 'dashboard_header.php';

$is_manager = in_array($role, ['super_admin', 'superadmin', 'admin', 'pm', 'hrm', 'manager']);

// Safety fallback table creation & automated schema migration for missing columns
require_once __DIR__ . '/../core/dpr_schema.php';
ensure_dpr_schema($conn);

// Fetch internal team members for filter dropdown (exclude students and clients)
$users = [];
$users_result = $conn->query("SELECT user_id, name, role, email FROM users WHERE role NOT IN ('student', 'client', 'client_sub') AND (status = 'active' OR status IS NULL) ORDER BY name ASC");
if ($users_result) {
    while ($u = $users_result->fetch_assoc()) {
        $users[] = $u;
    }
}

// Fetch active projects for project association and filtering
$projects = [];
$projects_result = $conn->query("SELECT id, project_name FROM projects ORDER BY project_name ASC");
if ($projects_result) {
    while ($p = $projects_result->fetch_assoc()) {
        $projects[] = $p;
    }
}

// ── Filter Parameters ────────────────────────────────────────────────────────
$search_q          = trim($_GET['q'] ?? '');
$preset            = trim($_GET['preset'] ?? '');
$filter_date       = trim($_GET['date'] ?? '');
$filter_start_date = trim($_GET['start_date'] ?? '');
$filter_end_date   = trim($_GET['end_date'] ?? '');
$filter_user       = (isset($_GET['user_id']) && $_GET['user_id'] !== '') ? intval($_GET['user_id']) : '';
$filter_project    = (isset($_GET['project_id']) && $_GET['project_id'] !== '') ? intval($_GET['project_id']) : '';
$filter_blockers   = (isset($_GET['has_blockers']) && $_GET['has_blockers'] !== '') ? intval($_GET['has_blockers']) : '';
$filter_severity   = trim($_GET['severity'] ?? '');

// Handle quick presets
if ($preset === 'today') {
    $filter_start_date = date('Y-m-d');
    $filter_end_date   = date('Y-m-d');
} elseif ($preset === 'yesterday') {
    $filter_start_date = date('Y-m-d', strtotime('-1 day'));
    $filter_end_date   = date('Y-m-d', strtotime('-1 day'));
} elseif ($preset === 'week') {
    $filter_start_date = date('Y-m-d', strtotime('monday this week'));
    $filter_end_date   = date('Y-m-d');
} elseif ($preset === 'month') {
    $filter_start_date = date('Y-m-01');
    $filter_end_date   = date('Y-m-d');
}

// Determine active quick preset for UI highlight
$active_preset = $preset;
if ($active_preset === '') {
    $today_d     = date('Y-m-d');
    $yesterday_d = date('Y-m-d', strtotime('-1 day'));
    $week_d      = date('Y-m-d', strtotime('monday this week'));
    $month_d     = date('Y-m-01');
    if ($filter_start_date === '' && $filter_end_date === '' && $filter_date === '') {
        $active_preset = 'all';
    } elseif ($filter_start_date === $today_d && $filter_end_date === $today_d) {
        $active_preset = 'today';
    } elseif ($filter_start_date === $yesterday_d && $filter_end_date === $yesterday_d) {
        $active_preset = 'yesterday';
    } elseif ($filter_start_date === $week_d && $filter_end_date === $today_d) {
        $active_preset = 'week';
    } elseif ($filter_start_date === $month_d && $filter_end_date === $today_d) {
        $active_preset = 'month';
    }
}

// Count active advanced filters (to badge & auto-expand drawer)
$advanced_filter_count = 0;
if ($is_manager && $filter_user !== '') $advanced_filter_count++;
if ($filter_project !== '') $advanced_filter_count++;
if ($filter_severity !== '') $advanced_filter_count++;
if ($filter_blockers === 1) $advanced_filter_count++;
if ($active_preset === '' && ($filter_start_date !== '' || $filter_end_date !== '' || $filter_date !== '')) {
    $advanced_filter_count++;
}

$has_any_filter = ($search_q !== '' || $advanced_filter_count > 0 || ($active_preset !== 'all' && $active_preset !== ''));

// Handle pagination
$page   = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$limit  = 10;
$offset = ($page - 1) * $limit;

// ── Build Query & WHERE Clause ────────────────────────────────────────────────
$where_conditions = [];

if (!$is_manager) {
    $where_conditions[] = "dpr.user_id = " . intval($user_id);
} else {
    if ($filter_user !== '') {
        $where_conditions[] = "dpr.user_id = " . intval($filter_user);
    }
}

if ($filter_project !== '') {
    $where_conditions[] = "dpr.project_id = " . intval($filter_project);
}

if (!empty($filter_date)) {
    $where_conditions[] = "dpr.report_date = '" . $conn->real_escape_string($filter_date) . "'";
} else {
    if (!empty($filter_start_date)) {
        $where_conditions[] = "dpr.report_date >= '" . $conn->real_escape_string($filter_start_date) . "'";
    }
    if (!empty($filter_end_date)) {
        $where_conditions[] = "dpr.report_date <= '" . $conn->real_escape_string($filter_end_date) . "'";
    }
}

if ($filter_blockers === 1) {
    $where_conditions[] = "(dpr.blocker_severity IN ('minor', 'critical') OR (dpr.challenges IS NOT NULL AND TRIM(dpr.challenges) != ''))";
}

if (!empty($filter_severity)) {
    $where_conditions[] = "dpr.blocker_severity = '" . $conn->real_escape_string($filter_severity) . "'";
}

if (!empty($search_q)) {
    $sq = $conn->real_escape_string($search_q);
    $where_conditions[] = "(dpr.tasks_completed LIKE '%$sq%' OR dpr.tasks_in_progress LIKE '%$sq%' OR dpr.challenges LIKE '%$sq%' OR dpr.waiting_on LIKE '%$sq%' OR dpr.plan_tomorrow LIKE '%$sq%' OR u.name LIKE '%$sq%' OR p.project_name LIKE '%$sq%')";
}

$where_clause = empty($where_conditions) ? "1=1" : implode(" AND ", $where_conditions);

// ── KPI Metrics Queries ───────────────────────────────────────────────────────
$stats_sql = "
    SELECT 
        COUNT(*) as total_reports,
        COALESCE(SUM(dpr.hours_worked), 0) as total_hours,
        COALESCE(AVG(dpr.productivity_rating), 5.0) as avg_rating,
        SUM(CASE WHEN dpr.blocker_severity IN ('minor','critical') OR (dpr.challenges IS NOT NULL AND TRIM(dpr.challenges) != '') THEN 1 ELSE 0 END) as total_blockers,
        SUM(CASE WHEN dpr.blocker_severity = 'critical' THEN 1 ELSE 0 END) as critical_blockers
    FROM daily_progress_reports dpr
    JOIN users u ON dpr.user_id = u.user_id
    LEFT JOIN projects p ON dpr.project_id = p.id
    WHERE $where_clause
";
$stats_res         = $conn->query($stats_sql);
$stats_data        = $stats_res ? $stats_res->fetch_assoc() : [];
$total_records     = intval($stats_data['total_reports'] ?? 0);
$total_hours       = floatval($stats_data['total_hours'] ?? 0);
$avg_rating        = round(floatval($stats_data['avg_rating'] ?? 5.0), 1);
$total_blockers    = intval($stats_data['total_blockers'] ?? 0);
$critical_blockers = intval($stats_data['critical_blockers'] ?? 0);

// Today's submissions & Team compliance
$today_str = date('Y-m-d');
$total_team_count = 1;
if ($is_manager) {
    $today_sub_res         = $conn->query("SELECT COUNT(DISTINCT user_id) as count FROM daily_progress_reports WHERE report_date = '$today_str'");
    $today_submitted_count = $today_sub_res ? intval($today_sub_res->fetch_assoc()['count']) : 0;

    $total_team_res   = $conn->query("SELECT COUNT(*) as count FROM users WHERE role NOT IN ('student', 'client', 'client_sub') AND (status = 'active' OR status IS NULL)");
    $total_team_count = $total_team_res ? intval($total_team_res->fetch_assoc()['count']) : count($users);
    $today_pending_count = max(0, $total_team_count - $today_submitted_count);
} else {
    $today_sub_res         = $conn->query("SELECT COUNT(*) as count FROM daily_progress_reports WHERE user_id = $user_id AND report_date = '$today_str'");
    $today_submitted_count = $today_sub_res ? intval($today_sub_res->fetch_assoc()['count']) : 0;
    $today_pending_count   = $today_submitted_count > 0 ? 0 : 1;
}

// ── Fetch Paginated Reports ──────────────────────────────────────────────────
$reports_sql = "
    SELECT dpr.*, u.name as user_name, u.role as user_role, u.email as user_email, p.project_name
    FROM daily_progress_reports dpr
    JOIN users u ON dpr.user_id = u.user_id
    LEFT JOIN projects p ON dpr.project_id = p.id
    WHERE $where_clause
    ORDER BY dpr.report_date DESC, dpr.created_at DESC
    LIMIT $limit OFFSET $offset
";
$reports_result = $conn->query($reports_sql);
$reports_rows   = [];
$reports_by_id  = [];
if ($reports_result) {
    while ($r_item = $reports_result->fetch_assoc()) {
        $reports_rows[] = $r_item;
        $reports_by_id[(int)$r_item['id']] = $r_item;
    }
}
$total_pages    = (int)ceil($total_records / $limit);

// Check if current user already submitted today (with project details)
$stmt = $conn->prepare("
    SELECT dpr.*, u.name as user_name, u.role as user_role, u.email as user_email, p.project_name 
    FROM daily_progress_reports dpr 
    JOIN users u ON dpr.user_id = u.user_id
    LEFT JOIN projects p ON p.id = dpr.project_id 
    WHERE dpr.user_id = ? AND dpr.report_date = ?
");
$stmt->bind_param("is", $user_id, $today_str);
$stmt->execute();
$today_report = $stmt->get_result()->fetch_assoc();
if ($today_report) {
    $reports_by_id[(int)$today_report['id']] = $today_report;
}

// Build URL query strings for exports, blockers shortcut, and pagination
$current_params = $_GET;
unset($current_params['page']);
$export_csv_url = 'dpr_export.php?' . http_build_query(array_merge($current_params, ['format' => 'csv']));
$export_pdf_url = 'dpr_export.php?' . http_build_query(array_merge($current_params, ['format' => 'pdf', 'preview' => 1]));

$blocker_toggle_params = $current_params;
if ($filter_blockers === 1) {
    unset($blocker_toggle_params['has_blockers']);
} else {
    $blocker_toggle_params['has_blockers'] = 1;
}
$blocker_toggle_url = 'dpr.php' . (!empty($blocker_toggle_params) ? '?' . http_build_query($blocker_toggle_params) : '');
?>

<style>
/* ── DPR Clean Workspace Styles ── */
.dpr-page,
.dpr-modal-overlay {
    --dpr-brand: #024442;
    --dpr-brand-hover: #035c59;
    --dpr-brand-soft: #eef7f6;
    --dpr-ink: #0f172a;
    --dpr-text: #334155;
    --dpr-muted: #64748b;
    --dpr-subtle: #94a3b8;
    --dpr-line: #e2e8f0;
    --dpr-line-soft: #f1f5f9;
    --dpr-surface: #ffffff;
    --dpr-bg-soft: #f8fafc;
    --dpr-radius: 12px;
    --dpr-radius-sm: 8px;
}
.dpr-page {
    max-width: 1360px;
    margin: 0 auto;
    padding-bottom: 40px;
    color: var(--dpr-text);
    font-family: inherit;
}

/* ── Top Header ── */
.dpr-topbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    flex-wrap: wrap;
    margin-bottom: 18px;
}
.dpr-topbar-title {
    display: flex;
    align-items: baseline;
    gap: 12px;
    flex-wrap: wrap;
}
.dpr-topbar-title h1 {
    font-size: 22px;
    font-weight: 800;
    color: var(--dpr-ink);
    margin: 0;
    letter-spacing: -0.3px;
}
.dpr-topbar-meta {
    font-size: 13px;
    color: var(--dpr-muted);
    font-weight: 500;
}
.dpr-topbar-actions {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}

/* ── Buttons ── */
.dpr-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    height: 36px;
    padding: 0 14px;
    border-radius: var(--dpr-radius-sm);
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
    text-decoration: none;
    transition: background 0.15s ease, border-color 0.15s ease, color 0.15s ease;
    border: 1px solid transparent;
    line-height: 1;
    white-space: nowrap;
}
.dpr-btn-primary,
button.dpr-btn-primary {
    background: var(--dpr-brand) !important;
    color: #ffffff !important;
    border-color: var(--dpr-brand) !important;
}
.dpr-btn-primary *,
button.dpr-btn-primary * {
    color: #ffffff !important;
}
.dpr-btn-primary:hover,
button.dpr-btn-primary:hover {
    background: var(--dpr-brand-hover) !important;
    border-color: var(--dpr-brand-hover) !important;
    color: #ffffff !important;
}
.dpr-btn-ghost,
button.dpr-btn-ghost {
    background: var(--dpr-surface) !important;
    color: var(--dpr-text) !important;
    border-color: var(--dpr-line) !important;
}
.dpr-btn-ghost:hover,
button.dpr-btn-ghost:hover {
    background: var(--dpr-bg-soft) !important;
    border-color: #cbd5e1 !important;
    color: var(--dpr-ink) !important;
}
.dpr-btn-sm {
    height: 32px;
    padding: 0 11px;
    font-size: 12.5px;
}
.dpr-btn-link {
    background: transparent !important;
    border: none !important;
    color: var(--dpr-brand) !important;
    font-size: 12.5px;
    font-weight: 600;
    padding: 4px 8px;
    border-radius: 6px;
    cursor: pointer;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    gap: 5px;
}
.dpr-btn-link:hover {
    background: var(--dpr-brand-soft) !important;
}

/* ── Unified Summary Strip ── */
.dpr-summary-strip {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    background: var(--dpr-surface);
    border: 1px solid var(--dpr-line);
    border-radius: var(--dpr-radius);
    margin-bottom: 14px;
    overflow: hidden;
}
.dpr-stat {
    padding: 14px 18px;
    display: flex;
    flex-direction: column;
    gap: 3px;
    position: relative;
    text-decoration: none;
    color: inherit;
    transition: background 0.15s ease;
}
.dpr-stat + .dpr-stat {
    border-left: 1px solid var(--dpr-line-soft);
}
.dpr-stat-link:hover {
    background: var(--dpr-bg-soft);
}
.dpr-stat-link.is-active {
    background: #fef2f2;
}
.dpr-stat-label {
    font-size: 11.5px;
    font-weight: 600;
    color: var(--dpr-muted);
    display: flex;
    align-items: center;
    justify-content: space-between;
}
.dpr-stat-row {
    display: flex;
    align-items: baseline;
    gap: 8px;
    flex-wrap: wrap;
}
.dpr-stat-val {
    font-size: 20px;
    font-weight: 800;
    color: var(--dpr-ink);
    letter-spacing: -0.4px;
    font-variant-numeric: tabular-nums;
    line-height: 1.2;
}
.dpr-stat-note {
    font-size: 12px;
    color: var(--dpr-muted);
    font-weight: 500;
}
.dpr-stat-note.ok { color: #059669; font-weight: 600; }
.dpr-stat-note.warn { color: #b45309; font-weight: 600; }
.dpr-stat-note.danger { color: #dc2626; font-weight: 600; }

/* ── Slim Today Status Bar ── */
.dpr-today-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    padding: 10px 16px;
    border-radius: 10px;
    margin-bottom: 14px;
    font-size: 13px;
    border: 1px solid var(--dpr-line);
    background: var(--dpr-bg-soft);
}
.dpr-today-bar.is-done {
    background: #f4fbf8;
    border-color: #ccece2;
}
.dpr-today-left {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    min-width: 0;
}
.dpr-today-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    flex-shrink: 0;
    background: #d97706;
}
.dpr-today-bar.is-done .dpr-today-dot {
    background: #10b981;
}
.dpr-today-text {
    color: var(--dpr-ink);
    font-weight: 600;
}
.dpr-today-sep {
    color: #cbd5e1;
}
.dpr-today-detail {
    color: var(--dpr-muted);
    font-weight: 500;
}
.dpr-today-actions {
    display: flex;
    align-items: center;
    gap: 4px;
    flex-shrink: 0;
}

/* ── Main Reports Surface ── */
.dpr-surface {
    background: var(--dpr-surface);
    border: 1px solid var(--dpr-line);
    border-radius: var(--dpr-radius);
    overflow: hidden;
}

/* ── Integrated Toolbar ── */
.dpr-toolbar {
    padding: 12px 16px;
    border-bottom: 1px solid var(--dpr-line);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    flex-wrap: wrap;
}
.dpr-toolbar-left {
    display: flex;
    align-items: center;
    gap: 10px;
    flex: 1;
    min-width: 240px;
    flex-wrap: wrap;
}
.dpr-search {
    position: relative;
    flex: 1;
    min-width: 200px;
    max-width: 340px;
}
.dpr-search i {
    position: absolute;
    left: 11px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--dpr-subtle);
    font-size: 12.5px;
    pointer-events: none;
}
.dpr-search input {
    width: 100%;
    height: 34px;
    padding: 0 12px 0 32px !important;
    border: 1px solid var(--dpr-line) !important;
    border-radius: var(--dpr-radius-sm) !important;
    background: var(--dpr-bg-soft) !important;
    font-size: 13px !important;
    color: var(--dpr-ink) !important;
    outline: none !important;
    box-shadow: none !important;
    transition: border-color 0.15s, background 0.15s;
}
.dpr-search input:focus {
    background: #ffffff !important;
    border-color: var(--dpr-brand) !important;
}
.dpr-search input::placeholder {
    color: var(--dpr-subtle) !important;
}

/* Segmented Date Control */
.dpr-seg {
    display: inline-flex;
    background: var(--dpr-bg-soft);
    border: 1px solid var(--dpr-line);
    border-radius: var(--dpr-radius-sm);
    padding: 2px;
    gap: 2px;
}
.dpr-seg-btn {
    height: 28px;
    padding: 0 11px;
    border: none;
    border-radius: 6px;
    background: transparent;
    color: var(--dpr-muted);
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    transition: background 0.15s, color 0.15s;
}
.dpr-seg-btn:hover {
    color: var(--dpr-ink);
}
.dpr-seg-btn.active {
    background: #ffffff;
    color: var(--dpr-ink);
    box-shadow: 0 1px 2px rgba(15, 23, 42, 0.08);
}

.dpr-toolbar-right {
    display: flex;
    align-items: center;
    gap: 8px;
}
.dpr-filter-count {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 18px;
    height: 18px;
    padding: 0 5px;
    border-radius: 999px;
    background: var(--dpr-brand);
    color: #ffffff;
    font-size: 11px;
    font-weight: 700;
}

/* Collapsible Advanced Filters Drawer */
.dpr-filters-drawer {
    display: none;
    padding: 12px 16px;
    background: var(--dpr-bg-soft);
    border-bottom: 1px solid var(--dpr-line);
}
.dpr-filters-drawer.is-open {
    display: block;
}
.dpr-filters-grid {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: flex-end;
}
.dpr-filter-field {
    flex: 1;
    min-width: 145px;
}
.dpr-filter-field label {
    display: block;
    font-size: 11px;
    font-weight: 600;
    color: var(--dpr-muted);
    margin-bottom: 4px;
}

/* Shared Clean Form Control */
.dpr-input {
    width: 100%;
    height: 36px;
    padding: 0 10px !important;
    border: 1px solid #cbd5e1 !important;
    border-radius: var(--dpr-radius-sm) !important;
    background: #ffffff !important;
    font-size: 13px !important;
    color: var(--dpr-ink) !important;
    font-weight: 500 !important;
    outline: none !important;
    box-shadow: none !important;
    font-family: inherit !important;
    transition: border-color 0.15s ease;
}
textarea.dpr-input {
    height: auto;
    padding: 9px 11px !important;
    line-height: 1.5;
    resize: vertical;
}
.dpr-input:focus {
    border-color: var(--dpr-brand) !important;
    box-shadow: 0 0 0 3px rgba(2, 68, 66, 0.1) !important;
}
.dpr-input::placeholder {
    color: var(--dpr-subtle) !important;
    font-weight: 400 !important;
}

/* ── Quiet Scannable Table ── */
.dpr-table-wrap {
    overflow-x: auto;
}
.dpr-table {
    width: 100%;
    border-collapse: collapse;
}
.dpr-table th {
    padding: 10px 16px;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.45px;
    color: var(--dpr-muted);
    background: var(--dpr-bg-soft);
    border-bottom: 1px solid var(--dpr-line);
    text-align: left;
    white-space: nowrap;
}
.dpr-table td {
    padding: 13px 16px;
    border-bottom: 1px solid var(--dpr-line-soft);
    font-size: 13px;
    vertical-align: top;
    color: var(--dpr-text);
}
.dpr-table tbody tr {
    transition: background 0.12s ease;
    cursor: pointer;
}
.dpr-table tbody tr:hover td {
    background: #fafcfd;
}
.dpr-table tbody tr:last-child td {
    border-bottom: none;
}

/* Member cell */
.dpr-member {
    display: flex;
    align-items: center;
    gap: 10px;
}
.dpr-avatar {
    width: 32px;
    height: 32px;
    border-radius: 50%;
    background: var(--dpr-brand-soft);
    color: var(--dpr-brand);
    font-size: 12.5px;
    font-weight: 700;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}
.dpr-member-name {
    font-weight: 600;
    color: var(--dpr-ink);
    line-height: 1.3;
}
.dpr-member-role {
    font-size: 11.5px;
    color: var(--dpr-muted);
}

/* Date cell */
.dpr-date-main {
    font-weight: 600;
    color: var(--dpr-ink);
    white-space: nowrap;
    display: flex;
    align-items: center;
    gap: 6px;
}
.dpr-tag-today {
    font-size: 10.5px;
    font-weight: 700;
    color: var(--dpr-brand);
    background: var(--dpr-brand-soft);
    padding: 1px 6px;
    border-radius: 999px;
}
.dpr-date-sub {
    font-size: 12px;
    color: var(--dpr-muted);
    margin-top: 2px;
    white-space: nowrap;
}

/* Summary cell */
.dpr-summary-meta {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    margin-bottom: 4px;
}
.dpr-proj-chip {
    display: inline-block;
    font-size: 11.5px;
    font-weight: 600;
    color: var(--dpr-brand);
    background: var(--dpr-brand-soft);
    padding: 1px 8px;
    border-radius: 5px;
    max-width: 220px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.dpr-proj-chip.is-general {
    color: var(--dpr-muted);
    background: var(--dpr-line-soft);
}
.dpr-meta-item {
    font-size: 11.5px;
    color: var(--dpr-muted);
    font-weight: 500;
    display: inline-flex;
    align-items: center;
    gap: 3px;
}
.dpr-tasks-preview {
    font-size: 13px;
    line-height: 1.48;
    color: var(--dpr-ink);
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
    white-space: pre-line;
}
.dpr-wip-line {
    font-size: 12px;
    color: var(--dpr-muted);
    margin-top: 4px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    max-width: 440px;
}
.dpr-wip-line strong {
    color: #2563eb;
    font-weight: 600;
}

/* Status cell */
.dpr-status {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 12.5px;
    font-weight: 600;
    white-space: nowrap;
}
.dpr-status-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    flex-shrink: 0;
}
.dpr-status.is-ok { color: #047857; }
.dpr-status.is-ok .dpr-status-dot { background: #10b981; }
.dpr-status.is-minor { color: #b45309; }
.dpr-status.is-minor .dpr-status-dot { background: #f59e0b; }
.dpr-status.is-critical { color: #b91c1c; }
.dpr-status.is-critical .dpr-status-dot { background: #ef4444; }
.dpr-blocker-snippet {
    font-size: 12px;
    color: var(--dpr-muted);
    margin-top: 3px;
    line-height: 1.38;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
}

/* Row icon actions (borderless ghost icons) */
.dpr-row-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 2px;
    white-space: nowrap;
}
.dpr-icon-btn {
    width: 30px;
    height: 30px;
    border-radius: 6px;
    border: none;
    background: transparent;
    color: var(--dpr-subtle);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    font-size: 13px;
    text-decoration: none;
    transition: background 0.14s ease, color 0.14s ease;
}
.dpr-table tbody tr:hover .dpr-icon-btn {
    color: var(--dpr-muted);
}
.dpr-icon-btn:hover {
    background: var(--dpr-line-soft);
    color: var(--dpr-brand) !important;
}
.dpr-icon-btn.is-danger:hover {
    background: #fef2f2;
    color: #dc2626 !important;
}

/* Table Footer & Pagination */
.dpr-table-foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 11px 16px;
    border-top: 1px solid var(--dpr-line-soft);
    background: var(--dpr-bg-soft);
    font-size: 12.5px;
    color: var(--dpr-muted);
    flex-wrap: wrap;
    gap: 10px;
}
.dpr-pager {
    display: flex;
    align-items: center;
    gap: 4px;
}
.dpr-page-btn {
    min-width: 30px;
    height: 30px;
    padding: 0 8px;
    border-radius: 6px;
    border: 1px solid var(--dpr-line);
    background: #ffffff;
    color: var(--dpr-text);
    font-size: 12.5px;
    font-weight: 600;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    text-decoration: none;
    transition: border-color 0.15s, background 0.15s;
}
.dpr-page-btn:hover {
    border-color: #94a3b8;
    color: var(--dpr-ink);
}
.dpr-page-btn.active {
    background: var(--dpr-brand);
    border-color: var(--dpr-brand);
    color: #ffffff;
}

/* Empty State */
.dpr-empty {
    text-align: center;
    padding: 52px 20px;
    color: var(--dpr-muted);
}
.dpr-empty-icon {
    font-size: 30px;
    color: #cbd5e1;
    margin-bottom: 10px;
}
.dpr-empty h4 {
    font-size: 15px;
    font-weight: 700;
    color: var(--dpr-ink);
    margin: 0 0 4px;
}
.dpr-empty p {
    font-size: 13px;
    margin: 0 0 16px;
}

/* ── Scoped Modals (Zero Bootstrap Collision) ── */
.dpr-modal-overlay {
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.5);
    backdrop-filter: blur(3px);
    z-index: 9999;
    display: none;
    align-items: center;
    justify-content: center;
    padding: 16px;
}
.dpr-modal-overlay.active {
    display: flex;
}
.dpr-modal {
    background: #ffffff;
    border-radius: 14px;
    width: 100%;
    max-width: 640px;
    max-height: 90vh;
    display: flex;
    flex-direction: column;
    overflow: hidden;
    box-shadow: 0 24px 48px -12px rgba(15, 23, 42, 0.22);
    animation: dprFadeUp 0.18s ease-out;
}
@keyframes dprFadeUp {
    from { opacity: 0; transform: translateY(10px); }
    to   { opacity: 1; transform: translateY(0); }
}
.dpr-modal-head {
    padding: 16px 20px;
    border-bottom: 1px solid var(--dpr-line);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-shrink: 0;
}
.dpr-modal-head-left {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    min-width: 0;
}
.dpr-modal-head h3 {
    margin: 0;
    font-size: 16px;
    font-weight: 700;
    color: var(--dpr-ink);
}
.dpr-date-chip {
    font-size: 12px;
    font-weight: 600;
    color: var(--dpr-brand);
    background: var(--dpr-brand-soft);
    padding: 3px 9px;
    border-radius: 999px;
}
.dpr-modal-close {
    width: 30px;
    height: 30px;
    border-radius: 6px;
    border: none;
    background: transparent;
    color: var(--dpr-muted);
    cursor: pointer;
    font-size: 16px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}
.dpr-modal-close:hover {
    background: var(--dpr-line-soft);
    color: var(--dpr-ink);
}
.dpr-modal form {
    display: flex;
    flex-direction: column;
    flex: 1 1 auto;
    min-height: 0;
    margin: 0;
}
.dpr-modal-body {
    padding: 18px 20px;
    overflow-y: auto;
    flex: 1 1 auto;
    min-height: 0;
}
.dpr-modal-foot {
    padding: 12px 20px;
    border-top: 1px solid var(--dpr-line);
    background: var(--dpr-bg-soft);
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 8px;
    flex-shrink: 0;
}

/* Modal Form Layout */
.dpr-date-banner {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 10px 14px;
    border-radius: 9px;
    background: var(--dpr-brand-soft);
    border: 1px solid #ccece2;
    margin-bottom: 16px;
    flex-wrap: wrap;
}
.dpr-date-banner-left {
    display: flex;
    align-items: center;
    gap: 9px;
    font-size: 13px;
    color: var(--dpr-ink);
    font-weight: 700;
}
.dpr-date-banner-label {
    font-size: 11px;
    font-weight: 600;
    color: var(--dpr-muted);
    text-transform: uppercase;
    letter-spacing: 0.4px;
    display: block;
    line-height: 1.2;
}
.dpr-date-lock-tag {
    font-size: 11px;
    font-weight: 600;
    color: var(--dpr-brand);
    background: #ffffff;
    border: 1px solid #ccece2;
    padding: 3px 9px;
    border-radius: 999px;
    display: inline-flex;
    align-items: center;
    gap: 5px;
}
.dpr-form-group-block {
    padding: 14px;
    border: 1px solid var(--dpr-line);
    border-radius: 10px;
    background: var(--dpr-bg-soft);
    margin-bottom: 14px;
}
.dpr-group-title {
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.45px;
    color: var(--dpr-muted);
    margin-bottom: 10px;
}
.dpr-form-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 14px;
    margin-bottom: 14px;
}
.dpr-field {
    margin-bottom: 14px;
}
.dpr-field-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 5px;
}
.dpr-field-label {
    display: block;
    font-size: 12.5px;
    font-weight: 600;
    color: var(--dpr-ink);
    margin-bottom: 5px;
}
.dpr-field-opt {
    font-weight: 500;
    color: var(--dpr-muted);
    font-size: 11.5px;
}
.dpr-field-head .dpr-field-label {
    margin-bottom: 0;
}
.dpr-req {
    color: #dc2626;
}
.dpr-bullet-btn {
    border: none;
    background: transparent;
    color: var(--dpr-brand);
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    padding: 2px 6px;
    border-radius: 5px;
}
.dpr-bullet-btn:hover {
    background: var(--dpr-brand-soft);
}

/* Compact Hours + Pills */
.dpr-hours-row {
    display: flex;
    align-items: center;
    gap: 6px;
}
.dpr-hours-row input {
    width: 74px !important;
    flex-shrink: 0;
    text-align: center;
    font-weight: 700 !important;
}
.dpr-hour-pills {
    display: flex;
    gap: 4px;
    flex-wrap: wrap;
}
.dpr-hour-pill {
    height: 36px;
    padding: 0 9px;
    border: 1px solid var(--dpr-line);
    border-radius: 7px;
    background: #ffffff;
    color: var(--dpr-text);
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    transition: all 0.14s ease;
}
.dpr-hour-pill:hover {
    border-color: #94a3b8;
}
.dpr-hour-pill.active {
    background: var(--dpr-brand);
    border-color: var(--dpr-brand);
    color: #ffffff;
}

/* Rating & Severity Segmented Pickers */
.dpr-choice-group {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
}
.dpr-choice {
    flex: 1;
    min-width: 78px;
    height: 34px;
    padding: 0 8px;
    border: 1px solid var(--dpr-line);
    border-radius: 7px;
    background: #ffffff;
    color: var(--dpr-text);
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 5px;
    transition: all 0.14s ease;
    white-space: nowrap;
}
.dpr-choice:hover {
    border-color: #94a3b8;
}
.dpr-choice.active-rate {
    background: #fffbeb;
    border-color: #f59e0b;
    color: #b45309;
}
.dpr-choice.active-none {
    background: #f0fdf4;
    border-color: #10b981;
    color: #047857;
}
.dpr-choice.active-minor {
    background: #fffbeb;
    border-color: #f59e0b;
    color: #b45309;
}
.dpr-choice.active-critical {
    background: #fef2f2;
    border-color: #ef4444;
    color: #b91c1c;
}

/* View Dossier Modal Clean Sections */
.dpr-view-meta {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    padding-bottom: 14px;
    border-bottom: 1px solid var(--dpr-line-soft);
    margin-bottom: 14px;
}
.dpr-view-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 16px;
}
.dpr-view-chip {
    font-size: 12px;
    font-weight: 600;
    padding: 4px 10px;
    border-radius: 6px;
    background: var(--dpr-bg-soft);
    border: 1px solid var(--dpr-line);
    color: var(--dpr-ink);
    display: inline-flex;
    align-items: center;
    gap: 6px;
}
.dpr-view-section {
    padding: 12px 0;
    border-top: 1px solid var(--dpr-line-soft);
}
.dpr-view-section:first-of-type {
    border-top: none;
    padding-top: 0;
}
.dpr-view-label {
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.45px;
    color: var(--dpr-muted);
    margin-bottom: 5px;
}
.dpr-view-body {
    font-size: 13.5px;
    line-height: 1.6;
    color: var(--dpr-ink);
    white-space: pre-wrap;
    word-break: break-word;
}

/* Export Format Cards */
.dpr-export-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
}
.dpr-export-opt {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 11px 12px;
    border: 1.5px solid var(--dpr-line);
    border-radius: 10px;
    cursor: pointer;
    transition: border-color 0.15s, background 0.15s;
}
.dpr-export-opt.active {
    border-color: var(--dpr-brand);
    background: var(--dpr-brand-soft);
}
.dpr-export-opt input {
    margin: 0;
    accent-color: var(--dpr-brand);
}

/* Responsive */
@media (max-width: 900px) {
    .dpr-summary-strip {
        grid-template-columns: repeat(2, 1fr);
    }
    .dpr-stat:nth-child(3) {
        border-left: none;
        border-top: 1px solid var(--dpr-line-soft);
    }
    .dpr-stat:nth-child(4) {
        border-top: 1px solid var(--dpr-line-soft);
    }
}
@media (max-width: 640px) {
    .dpr-form-row,
    .dpr-export-grid {
        grid-template-columns: 1fr;
    }
    .dpr-toolbar {
        flex-direction: column;
        align-items: stretch;
    }
    .dpr-search {
        max-width: none;
    }
    .dpr-topbar-actions {
        width: 100%;
    }
    .dpr-topbar-actions .dpr-btn-primary {
        flex: 1;
    }
}
</style>

<div class="height-100">
    <div class="dpr-page">

        <!-- ── Clean Page Header ── -->
        <div class="dpr-topbar">
            <div class="dpr-topbar-title">
                <h1>Daily Progress Reports</h1>
                <span class="dpr-topbar-meta">
                    <?php if ($is_manager): ?>
                        <?= $today_submitted_count ?> of <?= $total_team_count ?> submitted today
                    <?php else: ?>
                        <?= date('l, M j') ?>
                    <?php endif; ?>
                </span>
            </div>

            <div class="dpr-topbar-actions">
                <?php if ($is_manager && $today_pending_count > 0): ?>
                    <button type="button" class="dpr-btn dpr-btn-ghost" id="dprPushRemindBtn" onclick="sendDprPushReminder()" title="Send push reminder to staff who haven't submitted today">
                        <i class="far fa-bell"></i>
                        <span>Remind (<?= (int)$today_pending_count ?>)</span>
                    </button>
                <?php endif; ?>

                <button type="button" class="dpr-btn dpr-btn-ghost" onclick="openExportModal()">
                    <i class="fas fa-download"></i>
                    <span>Export</span>
                </button>

                <?php if (!$today_report): ?>
                    <button type="button" class="dpr-btn dpr-btn-primary" onclick="openDprModal(false)">
                        <i class="fas fa-plus"></i>
                        <span>Submit Today's Report</span>
                    </button>
                <?php else: ?>
                    <button type="button" class="dpr-btn dpr-btn-primary" onclick="openDprModal(true)">
                        <i class="fas fa-pen"></i>
                        <span>Edit Today's Report</span>
                    </button>
                <?php endif; ?>
            </div>
        </div>

        <!-- ── Unified Summary Strip ── -->
        <div class="dpr-summary-strip">
            <div class="dpr-stat">
                <div class="dpr-stat-label"><?= ($where_clause !== '1=1') ? 'Matching Reports' : 'Total Reports' ?></div>
                <div class="dpr-stat-row">
                    <span class="dpr-stat-val"><?= number_format($total_records) ?></span>
                </div>
            </div>

            <div class="dpr-stat">
                <div class="dpr-stat-label">Hours Logged</div>
                <div class="dpr-stat-row">
                    <span class="dpr-stat-val"><?= number_format($total_hours, 1) ?>h</span>
                    <span class="dpr-stat-note"><?= number_format($avg_rating, 1) ?>/5 avg</span>
                </div>
            </div>

            <div class="dpr-stat">
                <div class="dpr-stat-label">Today</div>
                <div class="dpr-stat-row">
                    <?php if ($is_manager): ?>
                        <span class="dpr-stat-val"><?= $today_submitted_count ?>/<?= $total_team_count ?></span>
                        <span class="dpr-stat-note <?= $today_pending_count > 0 ? 'warn' : 'ok' ?>">
                            <?= $today_pending_count > 0 ? "$today_pending_count pending" : 'All in' ?>
                        </span>
                    <?php else: ?>
                        <span class="dpr-stat-val"><?= $today_report ? 'Logged' : 'Pending' ?></span>
                        <span class="dpr-stat-note <?= $today_report ? 'ok' : 'warn' ?>">
                            <?= $today_report ? date('h:i A', strtotime($today_report['created_at'])) : 'Due today' ?>
                        </span>
                    <?php endif; ?>
                </div>
            </div>

            <a href="<?= htmlspecialchars($blocker_toggle_url) ?>" class="dpr-stat dpr-stat-link <?= $filter_blockers === 1 ? 'is-active' : '' ?>" title="Click to toggle blockers filter">
                <div class="dpr-stat-label">
                    <span>Roadblocks</span>
                    <?php if ($filter_blockers === 1): ?>
                        <span style="color:#dc2626; font-size:11px;">Filtered</span>
                    <?php endif; ?>
                </div>
                <div class="dpr-stat-row">
                    <span class="dpr-stat-val" style="<?= $total_blockers > 0 ? 'color:#dc2626;' : '' ?>"><?= $total_blockers ?></span>
                    <?php if ($critical_blockers > 0): ?>
                        <span class="dpr-stat-note danger"><?= $critical_blockers ?> critical</span>
                    <?php elseif ($total_blockers > 0): ?>
                        <span class="dpr-stat-note warn">Minor</span>
                    <?php else: ?>
                        <span class="dpr-stat-note ok">Clear</span>
                    <?php endif; ?>
                </div>
            </a>
        </div>

        <!-- ── Slim Today Status Strip ── -->
        <?php if ($today_report): ?>
            <div class="dpr-today-bar is-done">
                <div class="dpr-today-left">
                    <span class="dpr-today-dot"></span>
                    <span class="dpr-today-text">Today's report submitted</span>
                    <span class="dpr-today-sep">&middot;</span>
                    <span class="dpr-today-detail"><?= date('h:i A', strtotime($today_report['created_at'])) ?></span>
                    <span class="dpr-today-sep">&middot;</span>
                    <span class="dpr-today-detail"><?= number_format($today_report['hours_worked'] ?? 8, 1) ?>h</span>
                    <span class="dpr-today-sep">&middot;</span>
                    <span class="dpr-today-detail"><?= htmlspecialchars($today_report['project_name'] ?? 'General') ?></span>
                </div>
                <div class="dpr-today-actions">
                    <button type="button" class="dpr-btn-link" onclick="openViewModalById(<?= (int)$today_report['id'] ?>)">
                        View
                    </button>
                    <a href="dpr_export.php?format=pdf&id=<?= (int)$today_report['id'] ?>&preview=1" target="_blank" class="dpr-btn-link">
                        PDF
                    </a>
                    <button type="button" class="dpr-btn-link" onclick="openDprModal(true)">
                        Edit
                    </button>
                </div>
            </div>
        <?php else: ?>
            <div class="dpr-today-bar">
                <div class="dpr-today-left">
                    <span class="dpr-today-dot"></span>
                    <span class="dpr-today-text">You haven't submitted today's report yet</span>
                    <span class="dpr-today-detail">(<?= date('D, M j') ?>)</span>
                </div>
                <div class="dpr-today-actions">
                    <button type="button" class="dpr-btn-link" onclick="openDprModal(false)">
                        Submit now <i class="fas fa-arrow-right" style="font-size:11px;"></i>
                    </button>
                </div>
            </div>
        <?php endif; ?>

        <!-- ── Reports Surface (Toolbar + Table + Pagination) ── -->
        <div class="dpr-surface">
            <form method="GET" id="filterForm">
                <input type="hidden" name="preset" id="inputPreset" value="<?= htmlspecialchars($preset) ?>">
                <?php if ($filter_blockers === 1): ?>
                    <input type="hidden" name="has_blockers" value="1">
                <?php endif; ?>

                <!-- Single-row Toolbar -->
                <div class="dpr-toolbar">
                    <div class="dpr-toolbar-left">
                        <div class="dpr-search">
                            <i class="fas fa-search"></i>
                            <input type="text" name="q" value="<?= htmlspecialchars($search_q) ?>" placeholder="Search tasks, projects, members...">
                        </div>

                        <div class="dpr-seg" role="group" aria-label="Date range">
                            <button type="button" class="dpr-seg-btn <?= $active_preset === 'all' ? 'active' : '' ?>" onclick="setPreset('')">All</button>
                            <button type="button" class="dpr-seg-btn <?= $active_preset === 'today' ? 'active' : '' ?>" onclick="setPreset('today')">Today</button>
                            <button type="button" class="dpr-seg-btn <?= $active_preset === 'yesterday' ? 'active' : '' ?>" onclick="setPreset('yesterday')">Yesterday</button>
                            <button type="button" class="dpr-seg-btn <?= $active_preset === 'week' ? 'active' : '' ?>" onclick="setPreset('week')">Week</button>
                            <button type="button" class="dpr-seg-btn <?= $active_preset === 'month' ? 'active' : '' ?>" onclick="setPreset('month')">Month</button>
                        </div>
                    </div>

                    <div class="dpr-toolbar-right">
                        <button type="button" class="dpr-btn dpr-btn-ghost dpr-btn-sm" id="toggleFiltersBtn" onclick="toggleFiltersDrawer()">
                            <i class="fas fa-sliders-h"></i>
                            <span>Filters</span>
                            <?php if ($advanced_filter_count > 0): ?>
                                <span class="dpr-filter-count"><?= $advanced_filter_count ?></span>
                            <?php endif; ?>
                        </button>

                        <?php if ($has_any_filter): ?>
                            <a href="dpr.php" class="dpr-btn-link" style="color:var(--dpr-muted) !important;">Clear</a>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Collapsible Advanced Filters -->
                <div class="dpr-filters-drawer <?= $advanced_filter_count > 0 ? 'is-open' : '' ?>" id="filtersDrawer">
                    <div class="dpr-filters-grid">
                        <?php if ($is_manager): ?>
                        <div class="dpr-filter-field">
                            <label for="flt_user">Team Member</label>
                            <select name="user_id" id="flt_user" class="dpr-input">
                                <option value="">All members</option>
                                <?php foreach ($users as $u): ?>
                                    <option value="<?= $u['user_id'] ?>" <?= $filter_user == $u['user_id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($u['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php endif; ?>

                        <div class="dpr-filter-field">
                            <label for="flt_project">Project</label>
                            <select name="project_id" id="flt_project" class="dpr-input">
                                <option value="">All projects</option>
                                <?php foreach ($projects as $p): ?>
                                    <option value="<?= $p['id'] ?>" <?= $filter_project == $p['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($p['project_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="dpr-filter-field" style="max-width:155px;">
                            <label for="inputStartDate">From Date</label>
                            <input type="date" name="start_date" id="inputStartDate" value="<?= htmlspecialchars($filter_start_date) ?>" class="dpr-input" onchange="document.getElementById('inputPreset').value=''">
                        </div>

                        <div class="dpr-filter-field" style="max-width:155px;">
                            <label for="inputEndDate">To Date</label>
                            <input type="date" name="end_date" id="inputEndDate" value="<?= htmlspecialchars($filter_end_date) ?>" class="dpr-input" onchange="document.getElementById('inputPreset').value=''">
                        </div>

                        <div class="dpr-filter-field" style="max-width:160px;">
                            <label for="flt_severity">Status</label>
                            <select name="severity" id="flt_severity" class="dpr-input">
                                <option value="">All statuses</option>
                                <option value="none" <?= $filter_severity === 'none' ? 'selected' : '' ?>>On track</option>
                                <option value="minor" <?= $filter_severity === 'minor' ? 'selected' : '' ?>>Minor delay</option>
                                <option value="critical" <?= $filter_severity === 'critical' ? 'selected' : '' ?>>Critical blocker</option>
                            </select>
                        </div>

                        <div>
                            <button type="submit" class="dpr-btn dpr-btn-primary">Apply</button>
                        </div>
                    </div>
                </div>
            </form>

            <!-- Reports Table -->
            <div class="dpr-table-wrap">
                <table class="dpr-table">
                    <thead>
                        <tr>
                            <?php if ($is_manager): ?>
                                <th style="width: 18%;">Member</th>
                            <?php endif; ?>
                            <th style="width: 14%;">Date</th>
                            <th style="width: <?= $is_manager ? '40%' : '54%' ?>;">Summary</th>
                            <th style="width: 18%;">Status</th>
                            <th style="width: 10%; text-align:right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($reports_rows)): ?>
                            <?php foreach ($reports_rows as $row): ?>
                                <?php
                                    $row_id         = (int)$row['id'];
                                    $report_date_ts = strtotime($row['report_date']);
                                    $is_today       = ($row['report_date'] === date('Y-m-d'));
                                    $is_yesterday   = ($row['report_date'] === date('Y-m-d', strtotime('-1 day')));
                                    $has_challenges = !empty(trim($row['challenges'] ?? ''));
                                    $has_wip        = !empty(trim($row['tasks_in_progress'] ?? ''));
                                    $has_links      = !empty(trim($row['deliverable_links'] ?? ''));
                                    $has_waiting    = !empty(trim($row['waiting_on'] ?? ''));
                                    $severity       = $row['blocker_severity'] ?? 'none';
                                    $can_delete     = ($is_manager || $row['user_id'] == $user_id);
                                    $can_edit_row   = ($is_manager || $row['user_id'] == $user_id);
                                ?>
                                <tr id="dpr-row-<?= $row_id ?>" onclick="openViewModalById(<?= $row_id ?>)">
                                    <?php if ($is_manager): ?>
                                    <td>
                                        <div class="dpr-member">
                                            <div class="dpr-avatar">
                                                <?= strtoupper(substr($row['user_name'] ?? 'U', 0, 1)) ?>
                                            </div>
                                            <div>
                                                <div class="dpr-member-name"><?= htmlspecialchars($row['user_name'] ?? 'Unknown') ?></div>
                                                <div class="dpr-member-role"><?= ucfirst($row['user_role'] ?? 'Staff') ?></div>
                                            </div>
                                        </div>
                                    </td>
                                    <?php endif; ?>

                                    <td>
                                        <div class="dpr-date-main">
                                            <span><?= date('M j, Y', $report_date_ts) ?></span>
                                            <?php if ($is_today): ?>
                                                <span class="dpr-tag-today">Today</span>
                                            <?php elseif ($is_yesterday): ?>
                                                <span class="dpr-meta-item">Y'day</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="dpr-date-sub">
                                            <?= date('D', $report_date_ts) ?> &middot; <?= number_format($row['hours_worked'] ?? 8, 1) ?>h
                                        </div>
                                    </td>

                                    <td>
                                        <div class="dpr-summary-meta">
                                            <?php if (!empty($row['project_name'])): ?>
                                                <span class="dpr-proj-chip" title="<?= htmlspecialchars($row['project_name']) ?>">
                                                    <?= htmlspecialchars($row['project_name']) ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="dpr-proj-chip is-general">General</span>
                                            <?php endif; ?>

                                            <span class="dpr-meta-item" title="Productivity rating">
                                                <i class="fas fa-star" style="color:#eab308; font-size:10.5px;"></i>
                                                <?= intval($row['productivity_rating'] ?? 5) ?>/5
                                            </span>

                                            <?php if ($has_links): ?>
                                                <span class="dpr-meta-item" title="Deliverable links attached">
                                                    <i class="fas fa-paperclip" style="font-size:11px;"></i> Links
                                                </span>
                                            <?php endif; ?>
                                        </div>

                                        <div class="dpr-tasks-preview"><?= htmlspecialchars($row['tasks_completed']) ?></div>

                                        <?php if ($has_wip): ?>
                                            <div class="dpr-wip-line">
                                                <strong>WIP:</strong> <?= htmlspecialchars($row['tasks_in_progress']) ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <?php if ($severity === 'critical'): ?>
                                            <span class="dpr-status is-critical">
                                                <span class="dpr-status-dot"></span> Critical
                                            </span>
                                        <?php elseif ($severity === 'minor' || $has_challenges): ?>
                                            <span class="dpr-status is-minor">
                                                <span class="dpr-status-dot"></span> Minor delay
                                            </span>
                                        <?php else: ?>
                                            <span class="dpr-status is-ok">
                                                <span class="dpr-status-dot"></span> On track
                                            </span>
                                        <?php endif; ?>

                                        <?php if ($has_challenges): ?>
                                            <div class="dpr-blocker-snippet"><?= htmlspecialchars($row['challenges']) ?></div>
                                        <?php endif; ?>
                                        <?php if ($has_waiting): ?>
                                            <div class="dpr-blocker-snippet" style="color:#b45309;">Waiting: <?= htmlspecialchars($row['waiting_on']) ?></div>
                                        <?php endif; ?>
                                    </td>

                                    <td style="text-align:right;" onclick="event.stopPropagation()">
                                        <div class="dpr-row-actions">
                                            <button type="button" class="dpr-icon-btn" title="View details" onclick="openViewModalById(<?= $row_id ?>)">
                                                <i class="far fa-eye"></i>
                                            </button>

                                            <a href="dpr_export.php?format=pdf&id=<?= $row_id ?>&preview=1" target="_blank" class="dpr-icon-btn" title="PDF Dossier">
                                                <i class="far fa-file-pdf"></i>
                                            </a>

                                            <?php if ($can_edit_row): ?>
                                                <button type="button" class="dpr-icon-btn" title="Edit report" onclick="openDprModalById(<?= $row_id ?>)">
                                                    <i class="fas fa-pen" style="font-size:12px;"></i>
                                                </button>
                                            <?php endif; ?>

                                            <?php if ($can_delete): ?>
                                                <button type="button" class="dpr-icon-btn is-danger" title="Delete report" onclick="deleteReport(<?= $row_id ?>, '<?= date('M j, Y', $report_date_ts) ?>')">
                                                    <i class="far fa-trash-alt"></i>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="<?= $is_manager ? 5 : 4 ?>" style="cursor:default;">
                                    <div class="dpr-empty">
                                        <div class="dpr-empty-icon"><i class="far fa-clipboard"></i></div>
                                        <h4>No reports found</h4>
                                        <p>
                                            <?= $has_any_filter
                                                ? 'Try adjusting or clearing your filters to see more reports.'
                                                : 'No daily progress reports have been logged yet.' ?>
                                        </p>
                                        <?php if ($has_any_filter): ?>
                                            <a href="dpr.php" class="dpr-btn dpr-btn-ghost dpr-btn-sm">Reset Filters</a>
                                        <?php elseif (!$today_report): ?>
                                            <button type="button" class="dpr-btn dpr-btn-primary dpr-btn-sm" onclick="openDprModal(false)">
                                                <i class="fas fa-plus"></i> Submit Today's Report
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Table Footer & Pagination -->
            <?php if ($total_records > 0): ?>
                <div class="dpr-table-foot">
                    <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
                        <span>Showing <strong><?= min($offset + 1, $total_records) ?>–<?= min($offset + $limit, $total_records) ?></strong> of <strong><?= $total_records ?></strong> reports</span>
                        <span style="color:#cbd5e1;">|</span>
                        <a href="<?= htmlspecialchars($export_csv_url) ?>" style="color:var(--dpr-muted); text-decoration:none; font-weight:600;" title="Export current filtered view as CSV">
                            <i class="far fa-file-excel" style="margin-right:3px;"></i>CSV
                        </a>
                        <a href="<?= htmlspecialchars($export_pdf_url) ?>" target="_blank" style="color:var(--dpr-muted); text-decoration:none; font-weight:600;" title="Preview current filtered view as PDF">
                            <i class="far fa-file-pdf" style="margin-right:3px;"></i>PDF
                        </a>
                    </div>

                    <?php if ($total_pages > 1): ?>
                        <div class="dpr-pager">
                            <?php if ($page > 1): ?>
                                <a href="?<?= http_build_query(array_merge($current_params, ['page' => $page - 1])) ?>" class="dpr-page-btn" aria-label="Previous">
                                    <i class="fas fa-chevron-left" style="font-size:11px;"></i>
                                </a>
                            <?php endif; ?>

                            <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                                <?php if ($i == 1 || $i == $total_pages || ($i >= $page - 2 && $i <= $page + 2)): ?>
                                    <a href="?<?= http_build_query(array_merge($current_params, ['page' => $i])) ?>" class="dpr-page-btn <?= $i === $page ? 'active' : '' ?>">
                                        <?= $i ?>
                                    </a>
                                <?php elseif ($i == $page - 3 || $i == $page + 3): ?>
                                    <span style="padding:0 4px; color:var(--dpr-subtle);">…</span>
                                <?php endif; ?>
                            <?php endfor; ?>

                            <?php if ($page < $total_pages): ?>
                                <a href="?<?= http_build_query(array_merge($current_params, ['page' => $page + 1])) ?>" class="dpr-page-btn" aria-label="Next">
                                    <i class="fas fa-chevron-right" style="font-size:11px;"></i>
                                </a>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════════════ -->
<!-- MODAL 1: Submit / Edit Daily Progress Report (Full Original Form, Clean UI) -->
<!-- ═══════════════════════════════════════════════════════════════════════════ -->
<div id="dprModal" class="dpr-modal-overlay" onclick="if(event.target===this)closeDprModal()">
    <div class="dpr-modal" style="max-width:700px;">
        <div class="dpr-modal-head">
            <h3 id="modalTitle">Submit Today's Daily Progress Report</h3>
            <button type="button" class="dpr-modal-close" onclick="closeDprModal()" aria-label="Close">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <form id="dprForm">
            <input type="hidden" name="action" id="formAction" value="save_dpr">
            <input type="hidden" name="report_date" id="f_report_date" value="<?= date('Y-m-d') ?>">
            <input type="hidden" name="productivity_rating" id="f_productivity_rating" value="5">
            <input type="hidden" name="blocker_severity" id="f_blocker_severity" value="none">

            <div class="dpr-modal-body">
                <!-- Clean Reporting Date Bar -->
                <div class="dpr-date-banner">
                    <div class="dpr-date-banner-left">
                        <i class="far fa-calendar-check" style="color:var(--dpr-brand); font-size:16px;"></i>
                        <div>
                            <span class="dpr-date-banner-label">Reporting For</span>
                            <span id="modalHumanDate"><?= date('l, F j, Y') ?></span>
                        </div>
                    </div>
                    <span class="dpr-date-lock-tag" id="modalLockedTag">
                        <i class="fas fa-lock" style="font-size:10px;"></i> Today Only
                    </span>
                </div>

                <!-- Section 1: Time Allocation, Project & Productivity -->
                <div class="dpr-form-group-block">
                    <div class="dpr-group-title">Time Allocation &amp; Project Focus</div>
                    <div class="dpr-form-row">
                        <div>
                            <label class="dpr-field-label" for="f_hours_worked">Hours Worked <span class="dpr-req">*</span></label>
                            <div class="dpr-hours-row">
                                <input type="number" step="0.5" min="0.5" max="24" name="hours_worked" id="f_hours_worked" value="8.0" required class="dpr-input" oninput="syncHourPills(this.value)">
                                <div class="dpr-hour-pills">
                                    <button type="button" class="dpr-hour-pill" data-hrs="4" onclick="setHours(4.0)">4h</button>
                                    <button type="button" class="dpr-hour-pill" data-hrs="6" onclick="setHours(6.0)">6h</button>
                                    <button type="button" class="dpr-hour-pill active" data-hrs="8" onclick="setHours(8.0)">8h</button>
                                    <button type="button" class="dpr-hour-pill" data-hrs="10" onclick="setHours(10.0)">10h</button>
                                </div>
                            </div>
                        </div>

                        <div>
                            <label class="dpr-field-label" for="f_project_id">Project Engagement</label>
                            <select name="project_id" id="f_project_id" class="dpr-input">
                                <option value="">General / Internal / Multiple</option>
                                <?php foreach ($projects as $p): ?>
                                    <option value="<?= $p['id'] ?>"><?= htmlspecialchars($p['project_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div>
                        <label class="dpr-field-label">Productivity &amp; Morale Self-Assessment</label>
                        <div class="dpr-choice-group">
                            <button type="button" class="dpr-choice" id="rate-1" onclick="setRating(1)">1 &middot; Blocked</button>
                            <button type="button" class="dpr-choice" id="rate-2" onclick="setRating(2)">2 &middot; Low</button>
                            <button type="button" class="dpr-choice" id="rate-3" onclick="setRating(3)">3 &middot; Normal</button>
                            <button type="button" class="dpr-choice" id="rate-4" onclick="setRating(4)">4 &middot; High</button>
                            <button type="button" class="dpr-choice active-rate" id="rate-5" onclick="setRating(5)">5 &middot; Peak &#9733;</button>
                        </div>
                    </div>
                </div>

                <!-- Section 2: Key Accomplishments & Deliverables -->
                <div class="dpr-field">
                    <div class="dpr-field-head">
                        <label class="dpr-field-label" for="f_tasks">Key Accomplishments &amp; Deliverables <span class="dpr-req">*</span></label>
                        <button type="button" class="dpr-bullet-btn" onclick="addBullet('f_tasks')">+ Bullet</button>
                    </div>
                    <textarea name="tasks_completed" id="f_tasks" rows="3" required class="dpr-input" placeholder="• Completed UI revamp for DPR&#10;• Implemented CSV and PDF export&#10;• Verified responsive layout on staging"></textarea>
                </div>

                <!-- Section 3: In-Progress / Ongoing Work -->
                <div class="dpr-field">
                    <div class="dpr-field-head">
                        <label class="dpr-field-label" for="f_inprogress">In-Progress &amp; Continuing Objectives <span class="dpr-field-opt">(Optional)</span></label>
                        <button type="button" class="dpr-bullet-btn" onclick="addBullet('f_inprogress')">+ Bullet</button>
                    </div>
                    <textarea name="tasks_in_progress" id="f_inprogress" rows="2" class="dpr-input" placeholder="• Ongoing tasks carrying over into tomorrow..."></textarea>
                </div>

                <!-- Section 4: Roadblocks, Obstacles & Dependencies -->
                <div class="dpr-form-group-block">
                    <div class="dpr-group-title">Roadblocks, Obstacles &amp; Dependencies</div>

                    <div class="dpr-field">
                        <label class="dpr-field-label">Blocker Severity</label>
                        <div class="dpr-choice-group">
                            <button type="button" class="dpr-choice active-none" id="sev-none" onclick="setSeverity('none')">On Track / None</button>
                            <button type="button" class="dpr-choice" id="sev-minor" onclick="setSeverity('minor')">Minor Delay</button>
                            <button type="button" class="dpr-choice" id="sev-critical" onclick="setSeverity('critical')">Critical Impediment</button>
                        </div>
                    </div>

                    <div class="dpr-field">
                        <label class="dpr-field-label" for="f_challenges">Obstacles / Issues Encountered <span class="dpr-field-opt">(Optional)</span></label>
                        <textarea name="challenges" id="f_challenges" rows="2" class="dpr-input" placeholder="Describe what is causing friction, delays, or blocking delivery..."></textarea>
                    </div>

                    <div>
                        <label class="dpr-field-label" for="f_waiting_on">Waiting On / Dependency Owner <span class="dpr-field-opt">(Optional)</span></label>
                        <input type="text" name="waiting_on" id="f_waiting_on" class="dpr-input" placeholder="e.g. Client logo assets, API keys, or PR review">
                    </div>
                </div>

                <!-- Section 5: Deliverables & Work Proof Links -->
                <div class="dpr-field">
                    <label class="dpr-field-label" for="f_links">Deliverables &amp; Work Proof Links <span class="dpr-field-opt">(Optional)</span></label>
                    <textarea name="deliverable_links" id="f_links" rows="2" class="dpr-input" placeholder="Paste URLs to GitHub PRs, Figma files, staging URLs, or Docs (one per line)"></textarea>
                </div>

                <!-- Section 6: Tomorrow's Action Plan -->
                <div class="dpr-field" style="margin-bottom:0;">
                    <div class="dpr-field-head">
                        <label class="dpr-field-label" for="f_plan">Tomorrow's Action Plan &amp; Priorities <span class="dpr-req">*</span></label>
                        <button type="button" class="dpr-bullet-btn" onclick="addBullet('f_plan')">+ Bullet</button>
                    </div>
                    <textarea name="plan_tomorrow" id="f_plan" rows="3" required class="dpr-input" placeholder="• Top priorities and action items for your next workday"></textarea>
                </div>
            </div>

            <div class="dpr-modal-foot">
                <button type="button" class="dpr-btn dpr-btn-ghost" onclick="closeDprModal()">Cancel</button>
                <button type="submit" class="dpr-btn dpr-btn-primary" id="dprSubmitBtn">
                    <span id="dprBtnText">Submit Today's Report</span>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════════════ -->
<!-- MODAL 2: View Detailed Progress Report                                      -->
<!-- ═══════════════════════════════════════════════════════════════════════════ -->
<div id="viewModal" class="dpr-modal-overlay" onclick="if(event.target===this)closeViewModal()">
    <div class="dpr-modal" style="max-width:660px;">
        <div class="dpr-modal-head">
            <div class="dpr-modal-head-left">
                <h3 id="viewModalTitle">Progress Report</h3>
                <span class="dpr-date-chip" id="viewModalDate">Date</span>
            </div>
            <button type="button" class="dpr-modal-close" onclick="closeViewModal()" aria-label="Close">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <div class="dpr-modal-body">
            <!-- Author Meta -->
            <div class="dpr-view-meta">
                <div class="dpr-member">
                    <div id="viewModalAvatar" class="dpr-avatar" style="width:38px; height:38px; font-size:14px;">U</div>
                    <div>
                        <div id="viewModalUser" class="dpr-member-name" style="font-size:14.5px;">User Name</div>
                        <div id="viewModalRole" class="dpr-member-role">Role</div>
                    </div>
                </div>
                <div id="viewModalCreated" style="font-size:12px; color:var(--dpr-muted);">Logged at</div>
            </div>

            <!-- Compact Metrics Row -->
            <div class="dpr-view-chips">
                <span class="dpr-view-chip"><i class="far fa-clock" style="color:var(--dpr-muted);"></i> <span id="viewHours">8.0h</span></span>
                <span class="dpr-view-chip"><i class="far fa-folder" style="color:var(--dpr-muted);"></i> <span id="viewProject">General</span></span>
                <span class="dpr-view-chip"><i class="fas fa-star" style="color:#eab308;"></i> <span id="viewRating">5/5</span></span>
                <span class="dpr-view-chip" id="viewStatusBox"><span id="viewSeverity">On track</span></span>
            </div>

            <!-- Report Sections -->
            <div class="dpr-view-section">
                <div class="dpr-view-label">Accomplishments</div>
                <div id="viewTasks" class="dpr-view-body"></div>
            </div>

            <div class="dpr-view-section" id="viewInProgressWrap">
                <div class="dpr-view-label">In Progress</div>
                <div id="viewInProgress" class="dpr-view-body"></div>
            </div>

            <div class="dpr-view-section" id="viewChallengesWrap">
                <div class="dpr-view-label">Roadblocks &amp; Challenges</div>
                <div id="viewChallenges" class="dpr-view-body"></div>
                <div id="viewWaitingWrap" style="margin-top:8px; font-size:12.5px; color:#b45309; font-weight:600;">
                    Waiting on: <span id="viewWaiting" style="font-weight:500;"></span>
                </div>
            </div>

            <div class="dpr-view-section" id="viewLinksWrap">
                <div class="dpr-view-label">Deliverable Links</div>
                <div id="viewLinks" class="dpr-view-body"></div>
            </div>

            <div class="dpr-view-section">
                <div class="dpr-view-label">Tomorrow's Plan</div>
                <div id="viewPlan" class="dpr-view-body"></div>
            </div>
        </div>

        <div class="dpr-modal-foot" style="justify-content:space-between; flex-wrap:wrap;">
            <div style="display:flex; gap:6px; flex-wrap:wrap;">
                <button type="button" class="dpr-btn dpr-btn-ghost dpr-btn-sm" onclick="copyCurrentStandup()">
                    <i class="far fa-copy"></i> Copy Standup
                </button>
                <a id="btnDownloadSinglePdf" href="#" target="_blank" class="dpr-btn dpr-btn-ghost dpr-btn-sm">
                    <i class="far fa-file-pdf"></i> PDF
                </a>
            </div>
            <button type="button" class="dpr-btn dpr-btn-primary dpr-btn-sm" onclick="closeViewModal()">Close</button>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════════════ -->
<!-- MODAL 3: Export Options                                                     -->
<!-- ═══════════════════════════════════════════════════════════════════════════ -->
<div id="exportModal" class="dpr-modal-overlay" onclick="if(event.target===this)closeExportModal()">
    <div class="dpr-modal" style="max-width:480px;">
        <div class="dpr-modal-head">
            <h3>Export Reports</h3>
            <button type="button" class="dpr-modal-close" onclick="closeExportModal()" aria-label="Close">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <form action="dpr_export.php" method="GET" target="_blank" id="customExportForm">
            <div class="dpr-modal-body">
                <div class="dpr-field">
                    <label class="dpr-field-label">Format</label>
                    <div class="dpr-export-grid">
                        <label class="dpr-export-opt active" id="labelFormatCsv">
                            <input type="radio" name="format" value="csv" checked onchange="toggleFormatStyle(this)">
                            <div>
                                <div style="font-weight:700; font-size:13px; color:var(--dpr-ink);">CSV Spreadsheet</div>
                                <div style="font-size:11.5px; color:var(--dpr-muted);">Excel &amp; Sheets</div>
                            </div>
                        </label>
                        <label class="dpr-export-opt" id="labelFormatPdf">
                            <input type="radio" name="format" value="pdf" onchange="toggleFormatStyle(this)">
                            <div>
                                <div style="font-weight:700; font-size:13px; color:var(--dpr-ink);">PDF Dossier</div>
                                <div style="font-size:11.5px; color:var(--dpr-muted);">Branded report</div>
                            </div>
                        </label>
                    </div>
                </div>

                <div class="dpr-form-row">
                    <div>
                        <label class="dpr-field-label" for="exportStartDate">From Date</label>
                        <input type="date" name="start_date" id="exportStartDate" value="<?= htmlspecialchars($filter_start_date) ?>" class="dpr-input">
                    </div>
                    <div>
                        <label class="dpr-field-label" for="exportEndDate">To Date</label>
                        <input type="date" name="end_date" id="exportEndDate" value="<?= htmlspecialchars($filter_end_date) ?>" class="dpr-input">
                    </div>
                </div>

                <?php if ($is_manager): ?>
                <div class="dpr-field">
                    <label class="dpr-field-label" for="exportUser">Team Member</label>
                    <select name="user_id" id="exportUser" class="dpr-input">
                        <option value="">All members</option>
                        <?php foreach ($users as $u): ?>
                            <option value="<?= $u['user_id'] ?>" <?= $filter_user == $u['user_id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($u['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>

                <div class="dpr-field">
                    <label class="dpr-field-label" for="exportProject">Project</label>
                    <select name="project_id" id="exportProject" class="dpr-input">
                        <option value="">All projects</option>
                        <?php foreach ($projects as $p): ?>
                            <option value="<?= $p['id'] ?>" <?= $filter_project == $p['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($p['project_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-size:13px; color:var(--dpr-text); margin:0;">
                    <input type="checkbox" name="has_blockers" value="1" <?= $filter_blockers === 1 ? 'checked' : '' ?> style="width:15px; height:15px; accent-color:var(--dpr-brand);">
                    <span>Only include reports with roadblocks</span>
                </label>
            </div>

            <div class="dpr-modal-foot">
                <button type="button" class="dpr-btn dpr-btn-ghost" onclick="closeExportModal()">Cancel</button>
                <button type="submit" class="dpr-btn dpr-btn-primary" onclick="window.setTimeout(closeExportModal, 400)">
                    <i class="fas fa-download"></i> Download
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Toast Container -->
<div id="toastContainer" style="position:fixed;bottom:24px;right:24px;z-index:99999;display:flex;flex-direction:column;gap:8px;"></div>

<script>
const existingTodayReport = <?= json_encode($today_report, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
const dprRowMap = <?= json_encode($reports_by_id, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
let activeModalData = null;

function escapeHtml(str) {
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

// ── Filters & Presets ────────────────────────────────────────────────────────
function toggleFiltersDrawer() {
    document.getElementById('filtersDrawer').classList.toggle('is-open');
}

function setPreset(preset) {
    const today = new Date();
    const fmt = (d) => {
        const y = d.getFullYear();
        const m = String(d.getMonth() + 1).padStart(2, '0');
        const day = String(d.getDate()).padStart(2, '0');
        return `${y}-${m}-${day}`;
    };

    document.getElementById('inputPreset').value = preset;

    if (preset === 'today') {
        document.getElementById('inputStartDate').value = fmt(today);
        document.getElementById('inputEndDate').value = fmt(today);
    } else if (preset === 'yesterday') {
        const y = new Date(today);
        y.setDate(y.getDate() - 1);
        document.getElementById('inputStartDate').value = fmt(y);
        document.getElementById('inputEndDate').value = fmt(y);
    } else if (preset === 'week') {
        const d = new Date(today);
        const day = d.getDay();
        const diff = d.getDate() - day + (day === 0 ? -6 : 1);
        const monday = new Date(d.setDate(diff));
        document.getElementById('inputStartDate').value = fmt(monday);
        document.getElementById('inputEndDate').value = fmt(today);
    } else if (preset === 'month') {
        const firstDay = new Date(today.getFullYear(), today.getMonth(), 1);
        document.getElementById('inputStartDate').value = fmt(firstDay);
        document.getElementById('inputEndDate').value = fmt(today);
    } else {
        document.getElementById('inputStartDate').value = '';
        document.getElementById('inputEndDate').value = '';
    }
    document.getElementById('filterForm').submit();
}

// Ensure Enter in search input submits #filterForm even when advanced drawer is closed
(function() {
    const searchInput = document.querySelector('#filterForm input[name="q"]');
    if (searchInput) {
        searchInput.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                document.getElementById('filterForm').submit();
            }
        });
    }
})();

// ── Push Reminder (Managers) ─────────────────────────────────────────────────
async function sendDprPushReminder() {
    const btn = document.getElementById('dprPushRemindBtn');
    if (!btn || btn.disabled) return;
    const ok = window.showConfirmDialog
        ? await showConfirmDialog({
            title: 'Send DPR Push Reminder',
            message: 'Send a push notification reminder to all team members who have not submitted today\'s DPR yet?',
            confirmText: 'Send Reminder'
        })
        : confirm('Send DPR push reminder to pending staff?');
    if (!ok) return;

    btn.disabled = true;
    try {
        const res = await fetch('push_api.php?action=send_dpr_reminder', {
            method: 'POST',
            credentials: 'include',
            headers: { 'Content-Type': 'application/json' },
            body: '{}'
        });
        const data = await res.json();
        if (window.showAlertDialog) {
            showAlertDialog({
                title: data.ok ? 'DPR Reminder Sent' : 'Reminder Error',
                message: data.message || 'Done.',
                type: data.ok ? 'success' : 'error'
            });
        } else {
            showToast(data.message || (data.ok ? 'Reminder sent.' : 'Could not send reminder.'), data.ok ? 'success' : 'error');
        }
    } catch (e) {
        showToast('Network error while sending reminders.', 'error');
    } finally {
        btn.disabled = false;
    }
}

// ── Form Control Helpers ─────────────────────────────────────────────────────
function syncHourPills(val) {
    const num = parseFloat(val);
    document.querySelectorAll('.dpr-hour-pill').forEach(btn => {
        btn.classList.toggle('active', parseFloat(btn.dataset.hrs) === num);
    });
}

function setHours(hrs) {
    document.getElementById('f_hours_worked').value = parseFloat(hrs).toFixed(1);
    syncHourPills(hrs);
}

function setRating(val) {
    document.getElementById('f_productivity_rating').value = val;
    for (let i = 1; i <= 5; i++) {
        const el = document.getElementById(`rate-${i}`);
        if (el) el.classList.toggle('active-rate', i === val);
    }
}

function setSeverity(val) {
    document.getElementById('f_blocker_severity').value = val;
    document.getElementById('sev-none').className     = 'dpr-choice' + (val === 'none' ? ' active-none' : '');
    document.getElementById('sev-minor').className    = 'dpr-choice' + (val === 'minor' ? ' active-minor' : '');
    document.getElementById('sev-critical').className = 'dpr-choice' + (val === 'critical' ? ' active-critical' : '');
}

function formatReadableDate(dateStr) {
    if (!dateStr) return '';
    const parts = dateStr.split('-');
    if (parts.length !== 3) return dateStr;
    const d = new Date(parts[0], parts[1] - 1, parts[2]);
    return d.toLocaleDateString('en-US', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' });
}

// ── View Dossier Modal ───────────────────────────────────────────────────────
function openViewModalById(id) {
    const row = dprRowMap[id];
    if (row) openViewModalFromObj(row);
}

function openDprModalById(id) {
    const row = dprRowMap[id];
    if (row) openDprModal(true, row);
}

function openViewModalFromObj(row) {
    activeModalData = {
        id: row.id,
        name: row.user_name || 'Team Member',
        role: row.user_role ? (row.user_role.charAt(0).toUpperCase() + row.user_role.slice(1)) : 'Staff',
        email: row.user_email || '',
        date: formatReadableDate(row.report_date),
        rawdate: row.report_date,
        created: row.created_at,
        hours: parseFloat(row.hours_worked || 8).toFixed(1),
        project: row.project_name || 'General / Internal',
        rating: parseInt(row.productivity_rating || 5, 10),
        severity: row.blocker_severity || 'none',
        tasks: row.tasks_completed || '',
        inprogress: row.tasks_in_progress || '',
        challenges: row.challenges || '',
        waiting: row.waiting_on || '',
        links: row.deliverable_links || '',
        plan: row.plan_tomorrow || ''
    };
    renderActiveViewModal();
}

function renderActiveViewModal() {
    if (!activeModalData) return;

    document.getElementById('viewModalTitle').textContent = activeModalData.name;
    document.getElementById('viewModalDate').textContent = activeModalData.date;
    document.getElementById('viewModalAvatar').textContent = activeModalData.name.charAt(0).toUpperCase();
    document.getElementById('viewModalUser').textContent = activeModalData.name;
    document.getElementById('viewModalRole').textContent = activeModalData.email
        ? `${activeModalData.role} · ${activeModalData.email}`
        : activeModalData.role;
    document.getElementById('viewModalCreated').textContent = `Logged ${activeModalData.created}`;

    document.getElementById('viewHours').textContent = `${activeModalData.hours}h`;
    document.getElementById('viewProject').textContent = activeModalData.project;
    document.getElementById('viewRating').textContent = `${activeModalData.rating}/5`;

    const statusBox = document.getElementById('viewStatusBox');
    const sevLabel  = document.getElementById('viewSeverity');
    if (activeModalData.severity === 'critical') {
        statusBox.style.background = '#fef2f2';
        statusBox.style.borderColor = '#fecaca';
        sevLabel.style.color = '#b91c1c';
        sevLabel.textContent = 'Critical blocker';
    } else if (activeModalData.severity === 'minor' || activeModalData.challenges.trim() !== '') {
        statusBox.style.background = '#fffbeb';
        statusBox.style.borderColor = '#fde68a';
        sevLabel.style.color = '#b45309';
        sevLabel.textContent = 'Minor delay';
    } else {
        statusBox.style.background = '#f0fdf4';
        statusBox.style.borderColor = '#bbf7d0';
        sevLabel.style.color = '#047857';
        sevLabel.textContent = 'On track';
    }

    document.getElementById('viewTasks').textContent = activeModalData.tasks;

    const wipWrap = document.getElementById('viewInProgressWrap');
    if (activeModalData.inprogress.trim() !== '') {
        wipWrap.style.display = 'block';
        document.getElementById('viewInProgress').textContent = activeModalData.inprogress;
    } else {
        wipWrap.style.display = 'none';
    }

    const chWrap   = document.getElementById('viewChallengesWrap');
    const waitWrap = document.getElementById('viewWaitingWrap');
    const hasCh    = activeModalData.challenges.trim() !== '';
    const hasWait  = activeModalData.waiting.trim() !== '';
    if (hasCh || hasWait) {
        chWrap.style.display = 'block';
        document.getElementById('viewChallenges').textContent = hasCh ? activeModalData.challenges : 'No details provided.';
        waitWrap.style.display = hasWait ? 'block' : 'none';
        document.getElementById('viewWaiting').textContent = activeModalData.waiting;
    } else {
        chWrap.style.display = 'none';
    }

    const linksWrap = document.getElementById('viewLinksWrap');
    if (activeModalData.links.trim() !== '') {
        linksWrap.style.display = 'block';
        const safeText = escapeHtml(activeModalData.links);
        const urlRegex = /(https?:\/\/[^\s<]+)/g;
        document.getElementById('viewLinks').innerHTML = safeText.replace(
            urlRegex,
            (url) => `<a href="${url}" target="_blank" rel="noopener noreferrer" style="color:#024442; text-decoration:underline; font-weight:600;">${url}</a>`
        );
    } else {
        linksWrap.style.display = 'none';
    }

    document.getElementById('viewPlan').textContent = activeModalData.plan;
    document.getElementById('btnDownloadSinglePdf').href = `dpr_export.php?format=pdf&id=${activeModalData.id}&preview=1`;

    document.getElementById('viewModal').classList.add('active');
    document.body.style.overflow = 'hidden';
}

function closeViewModal() {
    document.getElementById('viewModal').classList.remove('active');
    document.body.style.overflow = '';
}

function copyCurrentStandup() {
    if (!activeModalData) return;
    let text = `*Daily Progress Report — ${activeModalData.name}*\n` +
        `Date: ${activeModalData.date}\n` +
        `Project: ${activeModalData.project}\n` +
        `Hours: ${activeModalData.hours}h | Productivity: ${activeModalData.rating}/5\n\n` +
        `*Accomplishments:*\n${activeModalData.tasks}\n\n`;

    if (activeModalData.inprogress.trim() !== '') {
        text += `*In Progress:*\n${activeModalData.inprogress}\n\n`;
    }

    if (activeModalData.challenges.trim() !== '' || activeModalData.waiting.trim() !== '') {
        text += `*Roadblocks [${activeModalData.severity.toUpperCase()}]:*\n${activeModalData.challenges || 'None noted'}\n`;
        if (activeModalData.waiting.trim() !== '') {
            text += `Waiting on: ${activeModalData.waiting}\n`;
        }
        text += '\n';
    } else {
        text += `*Roadblocks:* None\n\n`;
    }

    if (activeModalData.links.trim() !== '') {
        text += `*Links:*\n${activeModalData.links}\n\n`;
    }

    text += `*Tomorrow's Plan:*\n${activeModalData.plan}`;

    navigator.clipboard.writeText(text).then(() => {
        showToast('Standup summary copied to clipboard.');
    }).catch(() => {
        showToast('Unable to copy to clipboard.', 'error');
    });
}

// ── Submit / Edit Modal ──────────────────────────────────────────────────────
function openDprModal(isEdit = false, customData = null) {
    const modal = document.getElementById('dprModal');
    const form  = document.getElementById('dprForm');
    form.reset();
    if (window.GfxValidator && typeof window.GfxValidator.clearErrors === 'function') {
        window.GfxValidator.clearErrors(form);
    }

    const todayStr   = '<?= date('Y-m-d') ?>';
    const todayHuman = '<?= date('l, F j, Y') ?>';
    const dataToUse  = customData || (isEdit ? existingTodayReport : null);
    const lockTag    = document.getElementById('modalLockedTag');

    if (dataToUse) {
        const reportDate = dataToUse.report_date || todayStr;
        const isToday    = (reportDate === todayStr);
        document.getElementById('f_report_date').value = reportDate;
        document.getElementById('modalHumanDate').textContent = formatReadableDate(reportDate);
        document.getElementById('modalTitle').textContent = isToday
            ? "Edit Today's Daily Progress Report"
            : `Edit Daily Progress Report`;
        document.getElementById('dprBtnText').textContent = isToday
            ? "Save & Update Today's Report"
            : `Save Report for ${reportDate}`;
        if (lockTag) {
            lockTag.innerHTML = isToday
                ? '<i class="fas fa-pen" style="font-size:10px;"></i> Editing Today\'s Report'
                : '<i class="fas fa-pen" style="font-size:10px;"></i> Editing Report';
        }

        setHours(dataToUse.hours_worked || 8.0);
        document.getElementById('f_project_id').value = dataToUse.project_id || '';
        setRating(parseInt(dataToUse.productivity_rating || 5, 10));

        const hasBlockerText = Boolean(dataToUse.challenges && dataToUse.challenges.trim());
        setSeverity(dataToUse.blocker_severity || (hasBlockerText ? 'minor' : 'none'));

        document.getElementById('f_tasks').value      = dataToUse.tasks_completed || '';
        document.getElementById('f_inprogress').value = dataToUse.tasks_in_progress || '';
        document.getElementById('f_challenges').value = dataToUse.challenges || '';
        document.getElementById('f_waiting_on').value = dataToUse.waiting_on || '';
        document.getElementById('f_links').value      = dataToUse.deliverable_links || '';
        document.getElementById('f_plan').value       = dataToUse.plan_tomorrow || '';
    } else {
        document.getElementById('f_report_date').value = todayStr;
        document.getElementById('modalHumanDate').textContent = todayHuman;
        document.getElementById('modalTitle').textContent = "Submit Today's Daily Progress Report";
        document.getElementById('dprBtnText').textContent = "Submit Today's Report";
        if (lockTag) {
            lockTag.innerHTML = '<i class="fas fa-lock" style="font-size:10px;"></i> Today Only';
        }

        setHours(8.0);
        setRating(5);
        setSeverity('none');
        document.getElementById('f_project_id').value = '';
        document.getElementById('f_tasks').value      = '';
        document.getElementById('f_inprogress').value = '';
        document.getElementById('f_challenges').value = '';
        document.getElementById('f_waiting_on').value = '';
        document.getElementById('f_links').value      = '';
        document.getElementById('f_plan').value       = '';
    }

    modal.classList.add('active');
    document.body.style.overflow = 'hidden';
}

function closeDprModal() {
    document.getElementById('dprModal').classList.remove('active');
    document.body.style.overflow = '';
}

function addBullet(textareaId) {
    const ta = document.getElementById(textareaId);
    const start = ta.selectionStart;
    const end = ta.selectionEnd;
    const val = ta.value;
    const prefix = val.length === 0 || val.endsWith('\n') ? '• ' : '\n• ';
    ta.value = val.substring(0, start) + prefix + val.substring(end);
    ta.focus();
    ta.selectionStart = ta.selectionEnd = start + prefix.length;
}

document.getElementById('dprForm').addEventListener('submit', function(e) {
    e.preventDefault();

    if (window.GfxValidator && typeof window.GfxValidator.validateForm === 'function') {
        if (!window.GfxValidator.validateForm(this)) {
            return;
        }
    }

    const tasksVal = document.getElementById('f_tasks').value.trim();
    const planVal  = document.getElementById('f_plan').value.trim();
    if (!tasksVal || !planVal) {
        showToast('Please provide Accomplishments and Plan for Tomorrow.', 'error');
        return;
    }

    const btn  = document.getElementById('dprSubmitBtn');
    const txt  = document.getElementById('dprBtnText');
    const orig = txt.textContent;

    btn.disabled = true;
    txt.textContent = 'Saving...';

    const payload = new URLSearchParams();
    payload.append('action', 'save_dpr');
    payload.append('report_date', document.getElementById('f_report_date').value);
    payload.append('hours_worked', document.getElementById('f_hours_worked').value);
    payload.append('project_id', document.getElementById('f_project_id').value);
    payload.append('productivity_rating', document.getElementById('f_productivity_rating').value);
    payload.append('blocker_severity', document.getElementById('f_blocker_severity').value);
    payload.append('tasks_completed', document.getElementById('f_tasks').value);
    payload.append('tasks_in_progress', document.getElementById('f_inprogress').value);
    payload.append('challenges', document.getElementById('f_challenges').value);
    payload.append('waiting_on', document.getElementById('f_waiting_on').value);
    payload.append('deliverable_links', document.getElementById('f_links').value);
    payload.append('plan_tomorrow', document.getElementById('f_plan').value);

    fetch('dpr_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: payload.toString()
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            closeDprModal();
            showToast(data.message || 'Daily Progress Report saved successfully!');
            setTimeout(() => location.reload(), 650);
        } else {
            showToast(data.message || 'Error saving report.', 'error');
            btn.disabled = false;
            txt.textContent = orig;
        }
    })
    .catch(() => {
        showToast('Server error while saving report.', 'error');
        btn.disabled = false;
        txt.textContent = orig;
    });
});

// ── Delete Report ────────────────────────────────────────────────────────────
async function deleteReport(id, dateStr) {
    const ok = window.showConfirmDialog
        ? await showConfirmDialog({
            title: 'Delete Progress Report',
            message: `Delete the report for <strong>${escapeHtml(dateStr)}</strong>? This cannot be undone.`,
            confirmText: 'Delete',
            confirmClass: 'btn-danger'
        })
        : confirm(`Delete the daily progress report for ${dateStr}?`);
    if (!ok) return;

    const payload = new URLSearchParams();
    payload.append('action', 'delete_dpr');
    payload.append('id', id);

    fetch('dpr_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: payload.toString()
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            showToast(data.message || 'Report deleted.');
            const row = document.getElementById(`dpr-row-${id}`);
            if (row) {
                row.style.opacity = '0';
                row.style.transition = 'opacity 0.25s';
                setTimeout(() => { row.remove(); location.reload(); }, 250);
            } else {
                location.reload();
            }
        } else {
            showToast(data.message || 'Error deleting report.', 'error');
        }
    })
    .catch(() => {
        showToast('Server error while deleting report.', 'error');
    });
}

// ── Export Modal ─────────────────────────────────────────────────────────────
function openExportModal() {
    document.getElementById('exportModal').classList.add('active');
    document.body.style.overflow = 'hidden';
}

function closeExportModal() {
    document.getElementById('exportModal').classList.remove('active');
    document.body.style.overflow = '';
}

function toggleFormatStyle(radio) {
    document.getElementById('labelFormatCsv').classList.toggle('active', radio.value === 'csv');
    document.getElementById('labelFormatPdf').classList.toggle('active', radio.value === 'pdf');
}

// ── Toast Notification ───────────────────────────────────────────────────────
function showToast(msg, type = 'success') {
    const t = document.createElement('div');
    const icon  = type === 'success' ? 'fa-check-circle' : 'fa-times-circle';
    const color = type === 'success' ? '#10b981' : '#ef4444';
    t.style.cssText = `background:#ffffff;border:1px solid #e2e8f0;border-radius:10px;padding:11px 16px;display:flex;align-items:center;gap:9px;box-shadow:0 10px 25px -5px rgba(0,0,0,.1);font-size:13px;min-width:240px;border-left:3px solid ${color};animation:dprFadeUp .18s ease;`;
    t.innerHTML = `<i class="fas ${icon}" style="color:${color};"></i><span style="font-weight:600;color:#0f172a;">${escapeHtml(msg)}</span>`;
    document.getElementById('toastContainer').appendChild(t);
    setTimeout(() => {
        t.style.opacity = '0';
        t.style.transition = 'opacity .25s';
        setTimeout(() => t.remove(), 250);
    }, 3000);
}

// Global ESC handler
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        closeViewModal();
        closeDprModal();
        closeExportModal();
    }
});
</script>

<?php include('dashboard_footer.php'); ?>
