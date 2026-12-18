<?php
include 'dashboard_header.php';
require_once __DIR__ . '/../core/project_pm_schema.php';

// Verify client role access
if ($role !== 'client' && $role !== 'client_sub') {
    header("Location: index.php");
    exit;
}

ensure_project_pm_schema($conn);

$client_id = intval($data['client_id'] ?? 0);
if ($client_id <= 0) {
    echo "<div class='alert alert-warning' style='margin: 40px;'>Your account is not linked to any client company. Please contact the administrator.</div>";
    include 'dashboard_footer.php';
    exit;
}

// Fetch client's visible projects for filter dropdown
$proj_stmt = $conn->prepare("
    SELECT id, project_name, status, progress
    FROM projects
    WHERE client_id = ? AND visibility IN ('client', 'public')
    ORDER BY project_name ASC
");
$proj_stmt->bind_param("i", $client_id);
$proj_stmt->execute();
$client_projects = $proj_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$proj_stmt->close();

$filter_project_id = intval($_GET['project_id'] ?? 0);

// Fetch progress reports for this client's visible projects
if ($filter_project_id > 0) {
    $rep_stmt = $conn->prepare("
        SELECT r.*, p.project_name, p.status AS project_status, u.name AS uploader_name
        FROM project_progress_reports r
        INNER JOIN projects p ON r.project_id = p.id
        LEFT JOIN users u ON r.uploaded_by = u.user_id
        WHERE p.client_id = ? AND p.visibility IN ('client', 'public') AND r.project_id = ?
        ORDER BY COALESCE(r.report_date, DATE(r.created_at)) DESC, r.created_at DESC
    ");
    $rep_stmt->bind_param("ii", $client_id, $filter_project_id);
} else {
    $rep_stmt = $conn->prepare("
        SELECT r.*, p.project_name, p.status AS project_status, u.name AS uploader_name
        FROM project_progress_reports r
        INNER JOIN projects p ON r.project_id = p.id
        LEFT JOIN users u ON r.uploaded_by = u.user_id
        WHERE p.client_id = ? AND p.visibility IN ('client', 'public')
        ORDER BY COALESCE(r.report_date, DATE(r.created_at)) DESC, r.created_at DESC
    ");
    $rep_stmt->bind_param("i", $client_id);
}
$rep_stmt->execute();
$reports = $rep_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$rep_stmt->close();

$total_reports = count($reports);
$with_files = 0;
foreach ($reports as $rep) {
    if (!empty($rep['file_path'])) $with_files++;
}
?>

<div class="height-100">
    <div class="projects-container">
        <!-- Page Header -->
        <div class="cm-page-head">
            <div>
                <h1><i class="fas fa-chart-line" style="color:var(--cm-primary);"></i> Progress Reports</h1>
                <p>View official progress reports, summaries, and downloadable report files shared for your projects</p>
            </div>
            <?php if (!empty($client_projects)): ?>
            <form method="GET" action="client_progress_reports.php" style="display:flex; gap:8px; align-items:center; width:100%; max-width:340px;">
                <select name="project_id" onchange="this.form.submit()" style="flex:1; min-width:0; height:42px; padding:8px 12px; border:1px solid var(--cm-border); border-radius:10px; font-size:14px; background:var(--cm-surface); color:var(--cm-text);">
                    <option value="0">All Projects (<?= count($client_projects) ?>)</option>
                    <?php foreach ($client_projects as $cp): ?>
                        <option value="<?= (int)$cp['id'] ?>" <?= $filter_project_id === (int)$cp['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($cp['project_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if ($filter_project_id > 0): ?>
                    <a href="client_progress_reports.php" class="cm-btn cm-btn--outline" style="width:auto; min-height:42px; padding:8px 14px;">Reset</a>
                <?php endif; ?>
            </form>
            <?php endif; ?>
        </div>

        <!-- Stats -->
        <div class="cm-kpi-grid cm-kpi-grid--3">
            <div class="cm-kpi-card">
                <div class="cm-kpi-top">
                    <span class="cm-kpi-label">Reports</span>
                    <span class="cm-kpi-icon"><i class="fas fa-file-alt"></i></span>
                </div>
                <div class="cm-kpi-value"><?= $total_reports ?></div>
                <div class="cm-kpi-sub">Total shared</div>
            </div>
            <div class="cm-kpi-card is-success">
                <div class="cm-kpi-top">
                    <span class="cm-kpi-label">Files</span>
                    <span class="cm-kpi-icon is-green"><i class="fas fa-paperclip"></i></span>
                </div>
                <div class="cm-kpi-value"><?= $with_files ?></div>
                <div class="cm-kpi-sub">Downloadable</div>
            </div>
            <div class="cm-kpi-card">
                <div class="cm-kpi-top">
                    <span class="cm-kpi-label">Projects</span>
                    <span class="cm-kpi-icon is-blue"><i class="fas fa-folder-open"></i></span>
                </div>
                <div class="cm-kpi-value"><?= count($client_projects) ?></div>
                <div class="cm-kpi-sub">Active</div>
            </div>
        </div>

        <!-- Reports List -->
        <?php if (!empty($reports)): ?>
            <div style="display:flex; flex-direction:column; gap:14px;">
                <?php foreach ($reports as $r):
                    $rDate = !empty($r['report_date']) ? date('M d, Y', strtotime($r['report_date'])) : date('M d, Y', strtotime($r['created_at']));
                    $fileExt = !empty($r['file_path']) ? strtoupper(pathinfo($r['file_path'], PATHINFO_EXTENSION)) : '';
                    $sizeKb = !empty($r['file_size']) ? round(((int)$r['file_size']) / 1024, 1) : 0;
                    $sizeLabel = $sizeKb >= 1024 ? round($sizeKb / 1024, 2) . ' MB' : ($sizeKb > 0 ? $sizeKb . ' KB' : '');
                ?>
                <div class="cm-card">
                    <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:14px; flex-wrap:wrap; border-bottom:1px solid var(--cm-border-soft); padding-bottom:14px; margin-bottom:14px;">
                        <div style="flex:1; min-width:220px;">
                            <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap; margin-bottom:8px;">
                                <a href="client_project_details.php?id=<?= (int)$r['project_id'] ?>&tab=reports" style="font-size:12px; font-weight:700; color:var(--cm-primary); background:var(--cm-primary-soft); padding:3px 10px; border-radius:20px; text-decoration:none;">
                                    <i class="fas fa-folder"></i> <?= htmlspecialchars($r['project_name']) ?>
                                </a>
                                <?php if (!empty($r['report_period'])): ?>
                                    <span class="cm-badge cm-badge--cancelled">
                                        <i class="fas fa-calendar-alt"></i> <?= htmlspecialchars($r['report_period']) ?>
                                    </span>
                                <?php endif; ?>
                                <?php if ($r['progress_percent'] !== null): ?>
                                    <span class="cm-badge cm-badge--paid">
                                        <?= intval($r['progress_percent']) ?>% Progress
                                    </span>
                                <?php endif; ?>
                            </div>
                            <h3 style="margin:0; font-size:16.5px; font-weight:800; color:var(--cm-text);"><?= htmlspecialchars($r['title']) ?></h3>
                            <div style="font-size:12.5px; color:var(--cm-muted); margin-top:4px;">
                                Report Date: <strong><?= $rDate ?></strong> · Posted <?= date('M d, Y', strtotime($r['created_at'])) ?>
                            </div>
                        </div>

                        <?php if (!empty($r['file_path'])): ?>
                        <div class="cm-inv-actions-row" style="min-width:240px; flex:0 1 auto;">
                            <a href="<?= htmlspecialchars(gfx_safe_url($r['file_path'])) ?>" target="_blank" class="cm-btn cm-btn--soft" style="min-height:40px; font-size:13px;">
                                <i class="fas fa-eye"></i> View <?= $fileExt ? "({$fileExt})" : 'File' ?>
                            </a>
                            <a href="<?= htmlspecialchars(gfx_safe_url($r['file_path'])) ?>" download="<?= htmlspecialchars($r['file_name'] ?: basename($r['file_path'])) ?>" class="cm-btn cm-btn--primary" style="min-height:40px; font-size:13px;">
                                <i class="fas fa-download"></i> <?= $sizeLabel ? $sizeLabel : 'Download' ?>
                            </a>
                        </div>
                        <?php endif; ?>
                    </div>

                    <?php if ($r['progress_percent'] !== null): ?>
                    <div style="margin-bottom:14px;">
                        <div class="cm-progress-track">
                            <div class="cm-progress-fill <?= intval($r['progress_percent']) >= 100 ? 'is-complete' : '' ?>" style="width:<?= max(0, min(100, intval($r['progress_percent']))) ?>%;"></div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($r['summary'])): ?>
                        <div style="font-size:14px; color:var(--cm-text-2); line-height:1.65; white-space:pre-line;"><?= htmlspecialchars($r['summary']) ?></div>
                    <?php else: ?>
                        <div style="font-size:13.5px; color:var(--cm-muted); font-style:italic;">Please view or download the attached progress report file for complete details.</div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="cm-card" style="text-align:center; color:var(--cm-muted); padding:44px 20px;">
                <i class="fas fa-chart-line" style="font-size:42px; opacity:0.45; margin-bottom:12px; display:block;"></i>
                <p style="margin:0; font-size:15px; color:var(--cm-text-2); font-weight:700;">No progress reports available yet</p>
                <p style="margin:6px 0 0; font-size:13.5px;">When our team uploads progress reports for your project, they will appear here automatically.</p>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php include 'dashboard_footer.php'; ?>
