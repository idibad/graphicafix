<?php
include 'dashboard_header.php';
require_once __DIR__ . '/../core/project_pm_schema.php';
require_once __DIR__ . '/../core/project_pm_helper.php';

// STRICT SUPER ADMIN ONLY GATE
if (!gfx_can_manage_progress_reports($role)) {
    $_SESSION['toast_msg'] = 'Access denied: Only Super Admins can upload or manage client progress reports.';
    $_SESSION['toast_type'] = 'error';
    header("Location: index.php?error=unauthorized");
    exit;
}

ensure_project_pm_schema($conn);

$allowed_report_exts = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'jpg', 'jpeg', 'png', 'webp', 'zip', 'rar'];

// ── Handle Upload Progress Report ────────────────────────────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['upload_progress_report'])) {
    gfx_require_csrf(false, 'manage_progress_reports.php');
    if (!gfx_can_manage_progress_reports($role)) {
        header("Location: index.php?error=unauthorized");
        exit;
    }

    $project_id       = intval($_POST['project_id'] ?? 0);
    $title            = trim($_POST['report_title'] ?? '');
    $report_period    = trim($_POST['report_period'] ?? '');
    $report_date      = gfx_sanitize_date($_POST['report_date'] ?? '', date('Y-m-d'));
    $progress_raw     = trim((string)($_POST['progress_percent'] ?? ''));
    $progress_percent = ($progress_raw !== '' && is_numeric($progress_raw)) ? max(0, min(100, intval($progress_raw))) : null;
    $summary          = trim($_POST['report_summary'] ?? '');
    $notify_client    = !empty($_POST['notify_client']);

    if ($project_id <= 0 || $title === '') {
        $_SESSION['toast_msg'] = 'Please select a project and enter a report title.';
        $_SESSION['toast_type'] = 'error';
        header("Location: manage_progress_reports.php");
        exit;
    }

    // Verify project exists
    $p_chk = $conn->prepare("SELECT id, project_name FROM projects WHERE id = ? LIMIT 1");
    $p_chk->bind_param("i", $project_id);
    $p_chk->execute();
    $proj_row = $p_chk->get_result()->fetch_assoc();
    $p_chk->close();

    if (!$proj_row) {
        $_SESSION['toast_msg'] = 'Selected project was not found.';
        $_SESSION['toast_type'] = 'error';
        header("Location: manage_progress_reports.php");
        exit;
    }

    $file_path = null;
    $file_name = null;
    $file_size = 0;

    if (!empty($_FILES['report_file']['name']) && ($_FILES['report_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        $upload_rel = "uploads/projects/" . $project_id . "/progress_reports/";
        $up = gfx_handle_safe_upload(
            $_FILES['report_file'],
            $allowed_report_exts,
            25 * 1024 * 1024,
            __DIR__ . '/' . $upload_rel,
            'pr_' . $project_id
        );
        if (!$up['ok']) {
            $_SESSION['toast_msg'] = $up['error'];
            $_SESSION['toast_type'] = 'error';
            header("Location: manage_progress_reports.php");
            exit;
        }
        $file_path = $upload_rel . $up['filename'];
        $file_name = $up['orig_name'];
        $file_size = (int)$up['size'];
    }

    $ins = $conn->prepare("
        INSERT INTO project_progress_reports
            (project_id, title, report_period, report_date, progress_percent, summary, file_path, file_name, file_size, uploaded_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $ins->bind_param(
        "isssisssii",
        $project_id,
        $title,
        $report_period,
        $report_date,
        $progress_percent,
        $summary,
        $file_path,
        $file_name,
        $file_size,
        $user_id
    );
    if ($ins->execute()) {
        $rep_id = $conn->insert_id;
        $ins->close();

        logActivity($conn, 'progress_report_upload', "Uploaded progress report '{$title}' for project #{$project_id} ({$proj_row['project_name']})", 'project', $project_id);

        if ($notify_client && function_exists('notifyProjectClient')) {
            $sub = "New Progress Report: {$title} — {$proj_row['project_name']}";
            $head = "New Project Progress Report Available";
            $body = "<p>A new progress report has been uploaded for your project <strong>" . htmlspecialchars($proj_row['project_name']) . "</strong>.</p>
                     <div style='background:#f8fafc;border-left:4px solid #024442;padding:12px;margin:14px 0;'>
                        <strong>Report:</strong> " . htmlspecialchars($title) . "<br>" .
                        ($report_period !== '' ? "<strong>Period:</strong> " . htmlspecialchars($report_period) . "<br>" : "") .
                        ($progress_percent !== null ? "<strong>Progress:</strong> {$progress_percent}%<br>" : "") .
                        ($summary !== '' ? "<p style='margin-top:8px;'>" . nl2br(htmlspecialchars($summary)) . "</p>" : "") .
                     "</div>
                     <p>Log in to your client portal under <strong>Progress Reports</strong> to view and download the report.</p>";
            notifyProjectClient($conn, $project_id, $sub, $head, $body);
        }

        $_SESSION['toast_msg'] = "Progress report uploaded successfully for {$proj_row['project_name']}.";
        $_SESSION['toast_type'] = 'success';
    } else {
        $ins->close();
        $_SESSION['toast_msg'] = 'Failed to save progress report.';
        $_SESSION['toast_type'] = 'error';
    }

    header("Location: manage_progress_reports.php");
    exit;
}

// ── Handle Delete Progress Report ────────────────────────────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['delete_progress_report'])) {
    gfx_require_csrf(false, 'manage_progress_reports.php');
    if (!gfx_can_manage_progress_reports($role)) {
        header("Location: index.php?error=unauthorized");
        exit;
    }

    $rep_id = intval($_POST['report_id'] ?? 0);
    if ($rep_id > 0) {
        $sel = $conn->prepare("SELECT id, project_id, title, file_path FROM project_progress_reports WHERE id = ? LIMIT 1");
        $sel->bind_param("i", $rep_id);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();

        if ($row) {
            $del = $conn->prepare("DELETE FROM project_progress_reports WHERE id = ?");
            $del->bind_param("i", $rep_id);
            $del->execute();
            $del->close();

            if (!empty($row['file_path'])) {
                $full = __DIR__ . '/' . ltrim($row['file_path'], '/\\');
                if (is_file($full)) {
                    @unlink($full);
                }
            }
            logActivity($conn, 'progress_report_delete', "Deleted progress report '{$row['title']}' from project #{$row['project_id']}", 'project', (int)$row['project_id']);
            $_SESSION['toast_msg'] = 'Progress report deleted.';
            $_SESSION['toast_type'] = 'success';
        }
    }
    header("Location: manage_progress_reports.php");
    exit;
}

// ── Fetch all projects for selector & filter ─────────────────────────────────
$projects_res = $conn->query("
    SELECT p.id, p.project_name, p.status, p.progress, c.client_name, c.company
    FROM projects p
    LEFT JOIN clients c ON p.client_id = c.id
    ORDER BY p.project_name ASC
");
$all_projects = $projects_res ? $projects_res->fetch_all(MYSQLI_ASSOC) : [];

$filter_project = intval($_GET['project_id'] ?? 0);
if ($filter_project > 0) {
    $r_stmt = $conn->prepare("
        SELECT r.*, p.project_name, c.client_name, c.company, u.name AS uploader_name
        FROM project_progress_reports r
        INNER JOIN projects p ON r.project_id = p.id
        LEFT JOIN clients c ON p.client_id = c.id
        LEFT JOIN users u ON r.uploaded_by = u.user_id
        WHERE r.project_id = ?
        ORDER BY COALESCE(r.report_date, DATE(r.created_at)) DESC, r.created_at DESC
    ");
    $r_stmt->bind_param("i", $filter_project);
} else {
    $r_stmt = $conn->prepare("
        SELECT r.*, p.project_name, c.client_name, c.company, u.name AS uploader_name
        FROM project_progress_reports r
        INNER JOIN projects p ON r.project_id = p.id
        LEFT JOIN clients c ON p.client_id = c.id
        LEFT JOIN users u ON r.uploaded_by = u.user_id
        ORDER BY COALESCE(r.report_date, DATE(r.created_at)) DESC, r.created_at DESC
    ");
}
$r_stmt->execute();
$all_reports = $r_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$r_stmt->close();
?>

<div class="height-100">
    <div class="projects-container">
        <div class="page-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:14px;">
            <div class="page-title-section">
                <h1><i class="fas fa-chart-line" style="color:#024442;"></i> Client Progress Reports</h1>
                <p>Super Admin Only — Upload progress report files and details to any project for client portal visibility</p>
            </div>
        </div>

        <div style="display:grid; grid-template-columns: 380px 1fr; gap:24px; align-items:start;">
            <!-- Upload Form Card -->
            <div class="card" style="padding:22px; border-radius:12px; border:1px solid #e2e8f0; background:#fff;">
                <h2 style="margin:0 0 16px; font-size:16px; font-weight:700; color:#0f172a; border-bottom:1px solid #f1f5f9; padding-bottom:10px;">
                    <i class="fas fa-cloud-upload-alt" style="color:#024442;"></i> Upload Progress Report
                </h2>
                <form method="POST" action="manage_progress_reports.php" enctype="multipart/form-data">
                    <?= gfx_csrf_field() ?>
                    <input type="hidden" name="upload_progress_report" value="1">

                    <div class="form-group" style="margin-bottom:14px;">
                        <label style="display:block; font-size:13px; font-weight:600; color:#334155; margin-bottom:5px;">Select Project <span style="color:#dc2626;">*</span></label>
                        <select name="project_id" required style="width:100%; padding:9px 11px; border:1px solid #cbd5e1; border-radius:8px; font-size:13.5px;">
                            <option value="">-- Choose Any Project --</option>
                            <?php foreach ($all_projects as $ap): ?>
                                <option value="<?= (int)$ap['id'] ?>" <?= $filter_project === (int)$ap['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($ap['project_name']) ?><?= !empty($ap['client_name']) ? ' (' . htmlspecialchars($ap['client_name']) . ')' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group" style="margin-bottom:14px;">
                        <label style="display:block; font-size:13px; font-weight:600; color:#334155; margin-bottom:5px;">Report Title <span style="color:#dc2626;">*</span></label>
                        <input type="text" name="report_title" required placeholder="e.g., Week 4 Progress Report / Monthly Milestone Summary" style="width:100%; padding:9px 11px; border:1px solid #cbd5e1; border-radius:8px; font-size:13.5px;">
                    </div>

                    <div style="display:grid; grid-template-columns: 1fr 1fr; gap:10px; margin-bottom:14px;">
                        <div class="form-group">
                            <label style="display:block; font-size:13px; font-weight:600; color:#334155; margin-bottom:5px;">Reporting Period</label>
                            <input type="text" name="report_period" placeholder="e.g., Dec 1–15, 2026" style="width:100%; padding:9px 11px; border:1px solid #cbd5e1; border-radius:8px; font-size:13px;">
                        </div>
                        <div class="form-group">
                            <label style="display:block; font-size:13px; font-weight:600; color:#334155; margin-bottom:5px;">Report Date</label>
                            <input type="date" name="report_date" value="<?= date('Y-m-d') ?>" style="width:100%; padding:9px 11px; border:1px solid #cbd5e1; border-radius:8px; font-size:13px;">
                        </div>
                    </div>

                    <div class="form-group" style="margin-bottom:14px;">
                        <label style="display:block; font-size:13px; font-weight:600; color:#334155; margin-bottom:5px;">Progress Snapshot % (Optional)</label>
                        <input type="number" name="progress_percent" min="0" max="100" placeholder="e.g., 65" style="width:100%; padding:9px 11px; border:1px solid #cbd5e1; border-radius:8px; font-size:13.5px;">
                    </div>

                    <div class="form-group" style="margin-bottom:14px;">
                        <label style="display:block; font-size:13px; font-weight:600; color:#334155; margin-bottom:5px;">Report Details / Summary</label>
                        <textarea name="report_summary" rows="4" placeholder="Key achievements, completed milestones, upcoming steps, notes..." style="width:100%; padding:9px 11px; border:1px solid #cbd5e1; border-radius:8px; font-size:13.5px; resize:vertical;"></textarea>
                    </div>

                    <div class="form-group" style="margin-bottom:14px;">
                        <label style="display:block; font-size:13px; font-weight:600; color:#334155; margin-bottom:5px;">Attach Report File (PDF, Office, Image, ZIP — max 25MB)</label>
                        <input type="file" name="report_file" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,.jpg,.jpeg,.png,.webp,.zip,.rar" style="width:100%; font-size:13px;">
                    </div>

                    <div style="margin-bottom:18px;">
                        <label style="display:flex; align-items:center; gap:8px; font-size:13px; color:#334155; cursor:pointer;">
                            <input type="checkbox" name="notify_client" value="1" checked>
                            <span>Send email notification to client contacts</span>
                        </label>
                    </div>

                    <button type="submit" class="btn btn-primary" style="width:100%; padding:10px 16px; font-weight:700; border-radius:8px;">
                        <i class="fas fa-upload"></i> Publish Progress Report
                    </button>
                </form>
            </div>

            <!-- Uploaded Reports List -->
            <div class="card" style="padding:22px; border-radius:12px; border:1px solid #e2e8f0; background:#fff;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; border-bottom:1px solid #f1f5f9; padding-bottom:14px; margin-bottom:18px;">
                    <h2 style="margin:0; font-size:16px; font-weight:700; color:#0f172a;">
                        <i class="fas fa-list" style="color:#024442;"></i> Published Reports (<?= count($all_reports) ?>)
                    </h2>
                    <form method="GET" action="manage_progress_reports.php" style="display:flex; gap:8px; align-items:center;">
                        <select name="project_id" onchange="this.form.submit()" style="padding:7px 10px; border:1px solid #cbd5e1; border-radius:8px; font-size:13px;">
                            <option value="0">All Projects</option>
                            <?php foreach ($all_projects as $ap): ?>
                                <option value="<?= (int)$ap['id'] ?>" <?= $filter_project === (int)$ap['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($ap['project_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                </div>

                <?php if (!empty($all_reports)): ?>
                    <div style="display:flex; flex-direction:column; gap:14px;">
                        <?php foreach ($all_reports as $r):
                            $rDate = !empty($r['report_date']) ? date('M d, Y', strtotime($r['report_date'])) : date('M d, Y', strtotime($r['created_at']));
                        ?>
                        <div style="border:1px solid #e2e8f0; border-radius:10px; padding:16px; background:#fafafa;">
                            <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; flex-wrap:wrap;">
                                <div>
                                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:5px;">
                                        <a href="project_details.php?id=<?= (int)$r['project_id'] ?>&tab=progress-reports" style="font-size:12px; font-weight:700; color:#024442; background:#e6f4f1; padding:2px 9px; border-radius:12px; text-decoration:none;">
                                            <?= htmlspecialchars($r['project_name']) ?>
                                        </a>
                                        <?php if (!empty($r['client_name'])): ?>
                                            <span style="font-size:12px; color:#64748b;"><?= htmlspecialchars($r['client_name']) ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($r['report_period'])): ?>
                                            <span style="font-size:11.5px; background:#e2e8f0; color:#334155; padding:2px 8px; border-radius:10px; font-weight:600;"><?= htmlspecialchars($r['report_period']) ?></span>
                                        <?php endif; ?>
                                        <?php if ($r['progress_percent'] !== null): ?>
                                            <span style="font-size:11.5px; background:#dcfce7; color:#16a34a; padding:2px 8px; border-radius:10px; font-weight:700;"><?= intval($r['progress_percent']) ?>%</span>
                                        <?php endif; ?>
                                    </div>
                                    <div style="font-size:15.5px; font-weight:700; color:#0f172a;"><?= htmlspecialchars($r['title']) ?></div>
                                    <div style="font-size:12px; color:#64748b; margin-top:3px;">
                                        Date: <?= $rDate ?> · Uploaded by <?= htmlspecialchars($r['uploader_name'] ?: 'Super Admin') ?> on <?= date('M d, Y · h:i A', strtotime($r['created_at'])) ?>
                                    </div>
                                </div>
                                <div style="display:flex; gap:6px; align-items:center;">
                                    <?php if (!empty($r['file_path'])): ?>
                                        <a href="<?= htmlspecialchars(gfx_safe_url($r['file_path'])) ?>" target="_blank" class="btn btn-secondary btn-sm" style="font-size:12px; padding:5px 10px;">
                                            <i class="fas fa-file-download"></i> <?= htmlspecialchars($r['file_name'] ?: 'Download') ?>
                                        </a>
                                    <?php endif; ?>
                                    <form method="POST" action="manage_progress_reports.php" style="margin:0;" onsubmit="return confirm('Delete this progress report permanently?');">
                                        <?= gfx_csrf_field() ?>
                                        <input type="hidden" name="delete_progress_report" value="1">
                                        <input type="hidden" name="report_id" value="<?= (int)$r['id'] ?>">
                                        <button type="submit" class="btn btn-danger btn-sm" style="font-size:12px; padding:5px 9px;" title="Delete Report"><i class="fas fa-trash"></i></button>
                                    </form>
                                </div>
                            </div>
                            <?php if (!empty($r['summary'])): ?>
                                <div style="margin-top:10px; font-size:13.5px; color:#475569; line-height:1.6; white-space:pre-line;"><?= htmlspecialchars($r['summary']) ?></div>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div style="text-align:center; padding:40px 16px; color:#94a3b8;">
                        <i class="fas fa-chart-line" style="font-size:36px; color:#cbd5e1; margin-bottom:10px; display:block;"></i>
                        <p style="margin:0;">No progress reports uploaded yet. Use the form on the left to publish a report to any project.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<style>
@media (max-width: 960px) {
    .projects-container > div[style*="grid-template-columns: 380px"] {
        grid-template-columns: 1fr !important;
    }
}
</style>

<?php include 'dashboard_footer.php'; ?>
