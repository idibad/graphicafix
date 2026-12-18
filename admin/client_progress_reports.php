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
        <div class="page-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:16px;">
            <div class="page-title-section">
                <h1><i class="fas fa-chart-line" style="color:#024442;"></i> Progress Reports</h1>
                <p>View official progress reports, summaries, and downloadable report files shared for your projects</p>
            </div>
            <?php if (!empty($client_projects)): ?>
            <form method="GET" action="client_progress_reports.php" style="display:flex; gap:8px; align-items:center;">
                <select name="project_id" onchange="this.form.submit()" style="padding:8px 12px; border:1px solid #cbd5e1; border-radius:8px; font-size:13.5px; background:#fff; color:#1e293b; min-width:220px;">
                    <option value="0">All Projects (<?= count($client_projects) ?>)</option>
                    <?php foreach ($client_projects as $cp): ?>
                        <option value="<?= (int)$cp['id'] ?>" <?= $filter_project_id === (int)$cp['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($cp['project_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if ($filter_project_id > 0): ?>
                    <a href="client_progress_reports.php" class="btn btn-secondary btn-sm" style="padding:8px 12px; border-radius:8px; text-decoration:none;">Reset</a>
                <?php endif; ?>
            </form>
            <?php endif; ?>
        </div>

        <!-- Stats -->
        <div class="stats-row" style="margin-bottom: 24px;">
            <div class="stat-card">
                <div class="stat-icon"><i class="fas fa-file-alt"></i></div>
                <div class="stat-number"><?= $total_reports ?></div>
                <div class="stat-label">Total Reports</div>
            </div>
            <div class="stat-card">
                <div class="stat-icon"><i class="fas fa-paperclip"></i></div>
                <div class="stat-number"><?= $with_files ?></div>
                <div class="stat-label">Downloadable Files</div>
            </div>
            <div class="stat-card">
                <div class="stat-icon"><i class="fas fa-folder-open"></i></div>
                <div class="stat-number"><?= count($client_projects) ?></div>
                <div class="stat-label">Active Projects</div>
            </div>
        </div>

        <!-- Reports List -->
        <?php if (!empty($reports)): ?>
            <div style="display:flex; flex-direction:column; gap:18px;">
                <?php foreach ($reports as $r):
                    $rDate = !empty($r['report_date']) ? date('M d, Y', strtotime($r['report_date'])) : date('M d, Y', strtotime($r['created_at']));
                    $fileExt = !empty($r['file_path']) ? strtoupper(pathinfo($r['file_path'], PATHINFO_EXTENSION)) : '';
                    $sizeKb = !empty($r['file_size']) ? round(((int)$r['file_size']) / 1024, 1) : 0;
                    $sizeLabel = $sizeKb >= 1024 ? round($sizeKb / 1024, 2) . ' MB' : ($sizeKb > 0 ? $sizeKb . ' KB' : '');
                ?>
                <div class="card" style="padding:22px; border-radius:12px; border:1px solid #e2e8f0; background:#fff;">
                    <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:16px; flex-wrap:wrap; border-bottom:1px solid #f1f5f9; padding-bottom:14px; margin-bottom:14px;">
                        <div>
                            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:6px;">
                                <a href="client_project_details.php?id=<?= (int)$r['project_id'] ?>&tab=reports" style="font-size:12px; font-weight:700; color:#024442; background:#f0f9f8; padding:3px 10px; border-radius:20px; text-decoration:none;">
                                    <i class="fas fa-folder"></i> <?= htmlspecialchars($r['project_name']) ?>
                                </a>
                                <?php if (!empty($r['report_period'])): ?>
                                    <span style="font-size:12px; font-weight:600; color:#475569; background:#f1f5f9; padding:3px 10px; border-radius:20px;">
                                        <i class="fas fa-calendar-alt"></i> <?= htmlspecialchars($r['report_period']) ?>
                                    </span>
                                <?php endif; ?>
                                <?php if ($r['progress_percent'] !== null): ?>
                                    <span style="font-size:12px; font-weight:700; color:#16a34a; background:#ecfdf5; padding:3px 10px; border-radius:20px;">
                                        <?= intval($r['progress_percent']) ?>% Progress
                                    </span>
                                <?php endif; ?>
                            </div>
                            <h3 style="margin:0; font-size:17px; font-weight:700; color:#0f172a;"><?= htmlspecialchars($r['title']) ?></h3>
                            <div style="font-size:12.5px; color:#64748b; margin-top:4px;">
                                Report Date: <strong><?= $rDate ?></strong> · Posted on <?= date('M d, Y · h:i A', strtotime($r['created_at'])) ?>
                            </div>
                        </div>

                        <?php if (!empty($r['file_path'])): ?>
                        <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                            <a href="<?= htmlspecialchars(gfx_safe_url($r['file_path'])) ?>" target="_blank" class="btn btn-secondary btn-sm" style="font-size:12.5px; padding:7px 14px; border-radius:8px; font-weight:700; color:#024442; border:1px solid #024442; background:#f0f9f8; text-decoration:none;">
                                <i class="fas fa-eye"></i> View <?= $fileExt ? "({$fileExt})" : 'File' ?>
                            </a>
                            <a href="<?= htmlspecialchars(gfx_safe_url($r['file_path'])) ?>" download="<?= htmlspecialchars($r['file_name'] ?: basename($r['file_path'])) ?>" class="btn btn-primary btn-sm" style="font-size:12.5px; padding:7px 14px; border-radius:8px; font-weight:700; background:#024442; color:#fff; border:none; text-decoration:none;">
                                <i class="fas fa-download"></i> Download<?= $sizeLabel ? " ({$sizeLabel})" : '' ?>
                            </a>
                        </div>
                        <?php endif; ?>
                    </div>

                    <?php if ($r['progress_percent'] !== null): ?>
                    <div style="margin-bottom:14px;">
                        <div style="background:#e2e8f0; height:8px; border-radius:4px; overflow:hidden;">
                            <div style="background:#024442; width:<?= max(0, min(100, intval($r['progress_percent']))) ?>%; height:100%;"></div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($r['summary'])): ?>
                        <div style="font-size:14px; color:#334155; line-height:1.7; white-space:pre-line;"><?= htmlspecialchars($r['summary']) ?></div>
                    <?php else: ?>
                        <div style="font-size:13.5px; color:#64748b; font-style:italic;">Please view or download the attached progress report file for complete details.</div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="card" style="text-align:center; color:#94a3b8; padding:48px 24px; background:#fff; border-radius:12px; border:1px solid #e2e8f0;">
                <i class="fas fa-chart-line" style="font-size:42px; color:#cbd5e1; margin-bottom:12px; display:block;"></i>
                <p style="margin:0; font-size:15px; color:#475569; font-weight:600;">No progress reports available yet</p>
                <p style="margin:6px 0 0; font-size:13.5px;">When our leadership team uploads progress reports for your project, they will appear here automatically.</p>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php include 'dashboard_footer.php'; ?>
