<?php
/**
 * dpr_export.php
 * Corporate Standard Daily Progress Report (DPR) Export Engine
 * Generates ISO-compliant CSV spreadsheets and executive letterhead PDF dossiers
 */

ob_start();
session_start();
require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/dpr_schema.php';
ensure_dpr_schema($conn);

// Auth check
if (!isset($_SESSION['user_id'])) {
    die('Access Denied. Please log in to export reports.');
}

$user_id = intval($_SESSION['user_id']);
$user_res = $conn->query("SELECT role, name, email FROM users WHERE user_id = $user_id");
$current_user = $user_res ? $user_res->fetch_assoc() : null;
if (!$current_user) {
    die('User account not found.');
}

$role = strtolower($current_user['role'] ?? ($_SESSION['role'] ?? 'user'));
$is_manager = in_array($role, ['super_admin', 'superadmin', 'admin', 'pm', 'hrm', 'manager']);

// Export filters
$format          = strtolower($_GET['format'] ?? 'csv'); // csv | pdf
$single_id       = intval($_GET['id'] ?? 0);
$filter_user     = isset($_GET['user_id']) && $_GET['user_id'] !== '' ? intval($_GET['user_id']) : 0;
$filter_project  = isset($_GET['project_id']) && $_GET['project_id'] !== '' ? intval($_GET['project_id']) : 0;
$filter_severity = trim($_GET['severity'] ?? '');
$date            = trim($_GET['date'] ?? '');
$start_date      = trim($_GET['start_date'] ?? '');
$end_date        = trim($_GET['end_date'] ?? '');
$has_blockers    = !empty($_GET['has_blockers']);
$search          = trim($_GET['q'] ?? '');

// Build query
$where = "1=1";
$params = [];
$types = "";

// Security: non-managers can ONLY export their own reports
if (!$is_manager) {
    $where .= " AND dpr.user_id = ?";
    $params[] = $user_id;
    $types .= "i";
} else {
    if ($filter_user > 0) {
        $where .= " AND dpr.user_id = ?";
        $params[] = $filter_user;
        $types .= "i";
    }
}

if ($single_id > 0) {
    $where .= " AND dpr.id = ?";
    $params[] = $single_id;
    $types .= "i";
}

if ($filter_project > 0) {
    $where .= " AND dpr.project_id = ?";
    $params[] = $filter_project;
    $types .= "i";
}

if (!empty($filter_severity)) {
    $where .= " AND dpr.blocker_severity = ?";
    $params[] = $filter_severity;
    $types .= "s";
}

if (!empty($date)) {
    $where .= " AND dpr.report_date = ?";
    $params[] = $date;
    $types .= "s";
} else {
    if (!empty($start_date)) {
        $where .= " AND dpr.report_date >= ?";
        $params[] = $start_date;
        $types .= "s";
    }
    if (!empty($end_date)) {
        $where .= " AND dpr.report_date <= ?";
        $params[] = $end_date;
        $types .= "s";
    }
}

if ($has_blockers) {
    $where .= " AND (dpr.blocker_severity IN ('minor', 'critical') OR (dpr.challenges IS NOT NULL AND TRIM(dpr.challenges) != ''))";
}

if (!empty($search)) {
    $where .= " AND (dpr.tasks_completed LIKE ? OR dpr.tasks_in_progress LIKE ? OR dpr.challenges LIKE ? OR dpr.waiting_on LIKE ? OR dpr.plan_tomorrow LIKE ? OR u.name LIKE ? OR p.project_name LIKE ?)";
    $like_search = "%$search%";
    for ($i = 0; $i < 7; $i++) {
        $params[] = $like_search;
        $types .= "s";
    }
}

$query = "
    SELECT dpr.*, u.name as user_name, u.role as user_role, u.email as user_email, p.project_name
    FROM daily_progress_reports dpr
    JOIN users u ON dpr.user_id = u.user_id
    LEFT JOIN projects p ON dpr.project_id = p.id
    WHERE $where
    ORDER BY dpr.report_date DESC, dpr.created_at DESC
";

$stmt = $conn->prepare($query);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$result = $stmt->get_result();

$reports = [];
$roadblocks_count = 0;
$critical_count = 0;
$total_hours = 0.0;
$unique_members = [];

while ($row = $result->fetch_assoc()) {
    $reports[] = $row;
    $severity = $row['blocker_severity'] ?? 'none';
    if ($severity === 'critical') {
        $critical_count++;
        $roadblocks_count++;
    } elseif ($severity === 'minor' || !empty(trim($row['challenges'] ?? ''))) {
        $roadblocks_count++;
    }
    $total_hours += floatval($row['hours_worked'] ?? 8.0);
    $unique_members[$row['user_id']] = true;
}

// Clear any accidental output buffer before sending file
ob_end_clean();

// ─────────────────────────────────────────────────────────────────────────────
// FORMAT 1: CSV SPREADSHEET EXPORT (CORPORATE STANDARD)
// ─────────────────────────────────────────────────────────────────────────────
if ($format === 'csv') {
    $filename_suffix = date('Y-m-d');
    if ($single_id > 0 && count($reports) === 1) {
        $clean_name = preg_replace('/[^a-zA-Z0-9_-]/', '_', $reports[0]['user_name']);
        $filename = "GFX_DPR_Report_" . $clean_name . "_" . $reports[0]['report_date'] . ".csv";
    } elseif (!empty($date)) {
        $filename = "GFX_DPR_Report_" . $date . ".csv";
    } elseif (!empty($start_date) && !empty($end_date)) {
        $filename = "GFX_DPR_Summary_" . $start_date . "_to_" . $end_date . ".csv";
    } else {
        $filename = "GFX_DPR_Report_" . $filename_suffix . ".csv";
    }

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $output = fopen('php://output', 'w');
    // UTF-8 BOM so Microsoft Excel renders unicode characters and bullets correctly
    fwrite($output, "\xEF\xBB\xBF");

    // Corporate Header row
    fputcsv($output, [
        'DPR Reference ID',
        'Report Date',
        'Day of Week',
        'Employee Name',
        'Designation / Role',
        'Official Email',
        'Project Engagement',
        'Hours Worked',
        'Productivity Score (1-5)',
        'Key Accomplishments & Deliverables',
        'Work In Progress (Ongoing Tasks)',
        'Obstacle Severity',
        'Roadblocks & Impediments',
        'Dependencies (Waiting On)',
        'Deliverables & Work Proof Links',
        'Tomorrow\'s Action Plan',
        'Submission Timestamp'
    ]);

    foreach ($reports as $r) {
        $day_name = date('l', strtotime($r['report_date']));
        $formatted_date = date('Y-m-d', strtotime($r['report_date']));
        $ref_id = 'GFX-DPR-' . date('Ymd', strtotime($r['report_date'])) . '-' . str_pad($r['id'], 4, '0', STR_PAD_LEFT);
        $challenges_text = trim($r['challenges'] ?? '');
        if (empty($challenges_text)) {
            $challenges_text = 'None (Operating Smoothly)';
        }

        fputcsv($output, [
            $ref_id,
            $formatted_date,
            $day_name,
            $r['user_name'] ?? 'Unknown',
            ucfirst($r['user_role'] ?? 'User'),
            $r['user_email'] ?? '',
            $r['project_name'] ?? 'General / Internal Work',
            number_format($r['hours_worked'] ?? 8, 1),
            intval($r['productivity_rating'] ?? 5),
            $r['tasks_completed'],
            $r['tasks_in_progress'] ?? '',
            ucfirst($r['blocker_severity'] ?? 'none'),
            $challenges_text,
            $r['waiting_on'] ?? '',
            $r['deliverable_links'] ?? '',
            $r['plan_tomorrow'],
            date('Y-m-d H:i:s', strtotime($r['created_at']))
        ]);
    }

    fclose($output);
    exit;
}

// ─────────────────────────────────────────────────────────────────────────────
// FORMAT 2: CLEAN EXECUTIVE PDF EXPORT (OFFICIAL LETTERHEAD)
// ─────────────────────────────────────────────────────────────────────────────
if ($format === 'pdf') {
    // Suppress notices during PDF generation
    error_reporting(0);
    ini_set('display_errors', '0');

    require_once __DIR__ . '/../vendor/autoload.php';

    // Helper: Clean human-readable role label
    function formatPdfRole($role) {
        $r = strtolower(trim($role ?? ''));
        $map = [
            'super_admin' => 'Super Admin',
            'superadmin'  => 'Super Admin',
            'admin'       => 'Admin',
            'pm'          => 'PM',
            'hrm'         => 'HRM',
            'manager'     => 'Manager',
            'sales'       => 'Sales',
            'teacher'     => 'Instructor',
            'user'        => 'Staff',
        ];
        return $map[$r] ?? ($r !== '' ? ucwords(str_replace('_', ' ', $r)) : 'Staff');
    }

    // Helper: Render a clean mPDF-safe blocker callout (1-cell table works reliably inside and outside <td>)
    function renderPdfBlockerBox($challenges, $waiting_on, $severity, $compact = false) {
        $is_crit = ($severity === 'critical');
        $bg      = $is_crit ? '#fef2f2' : '#fffbeb';
        $border  = $is_crit ? '#fecaca' : '#fde68a';
        $accent  = $is_crit ? '#dc2626' : '#d97706';
        $color   = $is_crit ? '#7f1d1d' : '#78350f';
        $pad     = $compact ? '6px 9px' : '9px 12px';
        $fs      = $compact ? '8pt' : '8.8pt';
        $wait_fs = $compact ? '7.6pt' : '8.2pt';

        $html = '<table style="width:100%; border-collapse:collapse; margin:0;"><tr>'
            . '<td style="background:' . $bg . '; border:1px solid ' . $border . '; border-left:3px solid ' . $accent . '; padding:' . $pad . '; color:' . $color . '; font-size:' . $fs . '; line-height:1.45;">';
        if (!$compact) {
            $html .= '<div style="font-size:7pt; font-weight:bold; text-transform:uppercase; letter-spacing:0.4px; padding-bottom:3px; color:' . $accent . ';">'
                . ($is_crit ? 'Critical Blocker' : 'Minor Delay')
                . '</div>';
        }
        if (trim($challenges ?? '') !== '') {
            $html .= '<div>' . nl2br(htmlspecialchars($challenges, ENT_QUOTES, 'UTF-8')) . '</div>';
        }
        if (trim($waiting_on ?? '') !== '') {
            $top = trim($challenges ?? '') !== '' ? 'padding-top:5px; margin-top:5px; border-top:1px solid ' . $border . ';' : '';
            $html .= '<div style="font-size:' . $wait_fs . '; ' . $top . '"><strong>Waiting on:</strong> ' . htmlspecialchars($waiting_on, ENT_QUOTES, 'UTF-8') . '</div>';
        }
        $html .= '</td></tr></table>';
        return $html;
    }

    // Helper: Render multiline / bulleted text as a clean, breathable list
    function renderPdfList($text, $fontSize = '9pt') {
        $lines = preg_split('/\r\n|\r|\n/', trim($text ?? ''));
        $items = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') continue;
            $cleaned = preg_replace('/^(\*|\-|\•|\d+\.)\s*/u', '', $line);
            if ($cleaned !== '') {
                $items[] = htmlspecialchars($cleaned, ENT_QUOTES, 'UTF-8');
            }
        }
        if (empty($items)) {
            return '<div style="color:#94a3b8; font-style:italic; font-size:' . $fontSize . ';">None recorded.</div>';
        }
        $html = '<table class="list-table">';
        foreach ($items as $it) {
            $html .= '<tr>'
                . '<td class="list-bullet">&bull;</td>'
                . '<td class="list-text" style="font-size:' . $fontSize . ';">' . $it . '</td>'
                . '</tr>';
        }
        $html .= '</table>';
        return $html;
    }

    // Helper: Render deliverable links cleanly (auto-link URLs safely)
    function renderPdfLinks($text, $fontSize = '8.5pt') {
        $lines = preg_split('/\r\n|\r|\n/', trim($text ?? ''));
        $items = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') continue;
            $safe = htmlspecialchars($line, ENT_QUOTES, 'UTF-8');
            $linked = preg_replace(
                '/(https?:\/\/[^\s<]+)/i',
                '<a href="$1" style="color:#024442; text-decoration:underline;">$1</a>',
                $safe
            );
            $items[] = $linked;
        }
        if (empty($items)) return '';
        $html = '<table class="list-table">';
        foreach ($items as $it) {
            $html .= '<tr>'
                . '<td class="list-bullet" style="color:#64748b;">&ndash;</td>'
                . '<td class="list-text" style="font-size:' . $fontSize . '; word-break:break-all;">' . $it . '</td>'
                . '</tr>';
        }
        $html .= '</table>';
        return $html;
    }

    $is_single     = ($single_id > 0 && count($reports) === 1);
    $single_report = $is_single ? $reports[0] : null;

    // Period label calculation
    $period_label = 'All Time';
    if (!empty($date)) {
        $period_label = date('M j, Y', strtotime($date));
    } elseif (!empty($start_date) && !empty($end_date)) {
        $period_label = ($start_date === $end_date)
            ? date('M j, Y', strtotime($start_date))
            : (date('M j, Y', strtotime($start_date)) . ' – ' . date('M j, Y', strtotime($end_date)));
    } elseif (!empty($start_date)) {
        $period_label = 'From ' . date('M j, Y', strtotime($start_date));
    } elseif (!empty($end_date)) {
        $period_label = 'Until ' . date('M j, Y', strtotime($end_date));
    }

    // Aggregate per-member summary for multi-report digests (shown when >1 member and >=3 reports)
    $member_summary = [];
    if (!$is_single) {
        foreach ($reports as $r) {
            $uid = $r['user_id'];
            if (!isset($member_summary[$uid])) {
                $member_summary[$uid] = [
                    'name'       => $r['user_name'] ?? 'Unknown',
                    'role'       => formatPdfRole($r['user_role'] ?? 'user'),
                    'count'      => 0,
                    'hours'      => 0.0,
                    'rating_sum' => 0,
                    'blockers'   => 0,
                    'critical'   => 0,
                ];
            }
            $member_summary[$uid]['count']++;
            $member_summary[$uid]['hours']      += floatval($r['hours_worked'] ?? 8.0);
            $member_summary[$uid]['rating_sum'] += intval($r['productivity_rating'] ?? 5);
            $m_sev = $r['blocker_severity'] ?? 'none';
            if ($m_sev === 'critical') {
                $member_summary[$uid]['critical']++;
                $member_summary[$uid]['blockers']++;
            } elseif ($m_sev === 'minor' || !empty(trim($r['challenges'] ?? ''))) {
                $member_summary[$uid]['blockers']++;
            }
        }
    }

    $pdf_title = $is_single
        ? 'Daily Progress Report — ' . ($single_report['user_name'] ?? 'Staff') . ' (' . date('M j, Y', strtotime($single_report['report_date'])) . ')'
        : 'Daily Progress Summary (' . $period_label . ')';

    $mpdf = new \Mpdf\Mpdf([
        'mode'          => 'utf-8',
        'format'        => 'A4',
        'margin_top'    => 33,
        'margin_bottom' => 27,
        'margin_left'   => 0,
        'margin_right'  => 0,
        'margin_header' => 0,
        'margin_footer' => 0,
        'default_font'  => 'dejavusans',
    ]);

    $mpdf->SetTitle($pdf_title);
    $mpdf->SetAuthor('Graphicafix Operations');

    ob_start();
    ?>
    <!DOCTYPE html>
    <html>
    <head>
    <meta charset="UTF-8">
    <style>
        body {
            font-family: 'dejavusans', sans-serif;
            color: #334155;
            font-size: 9.2pt;
            line-height: 1.5;
            margin: 0;
            padding: 0;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        td, th {
            vertical-align: top;
        }

        .page-content {
            padding: 2mm 16mm 4mm 16mm;
        }

        /* ── Document Title Row ── */
        .doc-head {
            width: 100%;
            padding-bottom: 10px;
            margin-bottom: 14px;
            border-bottom: 1px solid #cbd5e1;
        }
        .doc-title {
            font-size: 16pt;
            font-weight: bold;
            color: #0f172a;
            margin: 0 0 3px 0;
            line-height: 1.15;
        }
        .doc-sub {
            font-size: 8pt;
            color: #64748b;
        }
        .doc-date-col {
            text-align: right;
            vertical-align: bottom;
        }
        .doc-date-label {
            font-size: 7pt;
            color: #94a3b8;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .doc-date-val {
            font-size: 10pt;
            font-weight: bold;
            color: #024442;
            margin-top: 1px;
        }

        /* ── Clean Horizontal Info / Summary Strip ── */
        .strip-table {
            width: 100%;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            margin-bottom: 16px;
        }
        .strip-cell {
            padding: 9px 11px;
            border-right: 1px solid #e2e8f0;
        }
        .strip-cell-last {
            padding: 9px 11px;
            border-right: none;
        }
        .strip-label {
            font-size: 7pt;
            font-weight: bold;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            margin-bottom: 3px;
        }
        .strip-val {
            font-size: 9.5pt;
            font-weight: bold;
            color: #0f172a;
            line-height: 1.25;
        }
        .strip-num {
            font-size: 13pt;
            font-weight: bold;
            color: #0f172a;
            line-height: 1.15;
        }
        .strip-sub {
            font-size: 7.5pt;
            color: #64748b;
            margin-top: 2px;
        }

        /* ── Single Report Sections ── */
        .section {
            margin-bottom: 14px;
            page-break-inside: avoid;
        }
        .section-heading {
            font-size: 8pt;
            font-weight: bold;
            color: #024442;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            padding-bottom: 4px;
            margin-bottom: 7px;
            border-bottom: 1px solid #e2e8f0;
        }

        /* ── Clean Bullet List ── */
        .list-table {
            width: 100%;
            border-collapse: collapse;
        }
        .list-table td {
            padding: 2px 0;
            border: none;
        }
        .list-bullet {
            width: 12px;
            color: #024442;
            font-weight: bold;
            font-size: 9.5pt;
            line-height: 1.35;
        }
        .list-text {
            color: #1e293b;
            line-height: 1.48;
        }

        /* ── Blocker Callout (Only shown when a blocker exists) ── */
        .blocker-box {
            background: #fef2f2;
            border: 1px solid #fecaca;
            border-left: 3px solid #dc2626;
            padding: 8px 11px;
            color: #7f1d1d;
            font-size: 8.8pt;
            line-height: 1.45;
        }
        .blocker-box-minor {
            background: #fffbeb;
            border: 1px solid #fde68a;
            border-left: 3px solid #d97706;
            padding: 8px 11px;
            color: #78350f;
            font-size: 8.8pt;
            line-height: 1.45;
        }
        .blocker-tag {
            font-size: 7pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            margin-bottom: 3px;
        }
        .blocker-wait {
            margin-top: 5px;
            padding-top: 4px;
            border-top: 1px solid rgba(180, 83, 9, 0.18);
            font-size: 8pt;
        }

        /* ── Quiet Document Footer Note ── */
        .doc-meta-foot {
            margin-top: 18px;
            padding-top: 8px;
            border-top: 1px solid #e2e8f0;
            font-size: 7.5pt;
            color: #94a3b8;
            page-break-inside: avoid;
        }

        /* ── Team Breakdown Table (Multi-report) ── */
        .group-label {
            font-size: 8pt;
            font-weight: bold;
            color: #024442;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            margin: 0 0 7px 0;
        }
        .summary-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
            font-size: 8.2pt;
        }
        .summary-table th {
            text-align: left;
            padding: 6px 8px;
            font-size: 7pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: #64748b;
            background: #f8fafc;
            border-top: 1px solid #e2e8f0;
            border-bottom: 1px solid #cbd5e1;
        }
        .summary-table td {
            padding: 6px 8px;
            border-bottom: 1px solid #f1f5f9;
            color: #1e293b;
            vertical-align: middle;
        }

        /* ── Clean Report Entry Cards (Multi-report) ── */
        .entry {
            border: 1px solid #e2e8f0;
            border-left: 3px solid #024442;
            margin-bottom: 11px;
            page-break-inside: avoid;
            background: #ffffff;
        }
        .entry-minor {
            border-left-color: #d97706;
        }
        .entry-critical {
            border-left-color: #dc2626;
        }
        .entry-head {
            width: 100%;
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
        }
        .entry-head td {
            padding: 7px 10px;
            vertical-align: middle;
        }
        .entry-name {
            font-size: 9.2pt;
            font-weight: bold;
            color: #0f172a;
        }
        .entry-meta {
            font-size: 7.8pt;
            color: #64748b;
        }
        .entry-right {
            text-align: right;
            font-size: 7.8pt;
            color: #475569;
        }
        .entry-body td {
            padding: 9px 10px;
        }
        .entry-col-left {
            width: 57%;
            border-right: 1px solid #f1f5f9;
        }
        .entry-col-right {
            width: 43%;
        }
        .entry-sub {
            font-size: 7pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: #64748b;
            padding-bottom: 3px;
        }
        .entry-sub-gap {
            padding-top: 8px;
        }
        .status-ok { color: #047857; font-weight: bold; }
        .status-minor { color: #b45309; font-weight: bold; }
        .status-critical { color: #dc2626; font-weight: bold; }
    </style>
    </head>
    <body>

        <!-- Running Letterhead Header -->
        <htmlpageheader name="pageHeader">
            <div style="width: 100%;">
                <img src="<?php echo __DIR__ . '/../assets/images/letter_header.png'; ?>" style="width: 100%; display: block; margin: 0; padding: 0;" />
            </div>
        </htmlpageheader>
        <sethtmlpageheader name="pageHeader" page="O" value="on" show-this-page="1" />

        <!-- Running Letterhead Footer with Non-Overlapping Page Number Above Banner -->
        <htmlpagefooter name="pageFooter">
            <div style="width: 100%; text-align: right; padding: 0 16mm 1.5mm 16mm; font-size: 7.5pt; color: #94a3b8; font-family: 'dejavusans', sans-serif;">
                Page {PAGENO} of {nbpg}
            </div>
            <div style="width: 100%;">
                <img src="<?php echo __DIR__ . '/../assets/images/letter_footer.png'; ?>" style="width: 100%; display: block; margin: 0; padding: 0;" />
            </div>
        </htmlpagefooter>
        <sethtmlpagefooter name="pageFooter" page="O" value="on" show-this-page="1" />

        <div class="page-content">

            <!-- Clean Document Title Row -->
            <table class="doc-head">
                <tr>
                    <td width="62%" style="vertical-align: bottom;">
                        <div class="doc-title"><?= $is_single ? 'Daily Progress Report' : 'Daily Progress Summary' ?></div>
                        <div class="doc-sub">
                            <?php if ($is_single): ?>
                                Ref #DPR-<?= date('Ymd', strtotime($single_report['report_date'])) ?>-<?= str_pad($single_report['id'], 4, '0', STR_PAD_LEFT) ?>
                                &nbsp;&middot;&nbsp;
                                Logged <?= date('M j, Y \a\t h:i A', strtotime($single_report['created_at'])) ?>
                            <?php else: ?>
                                <?= count($reports) ?> report<?= count($reports) === 1 ? '' : 's' ?>
                                &nbsp;&middot;&nbsp;
                                Generated <?= date('M j, Y \a\t h:i A') ?>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td width="38%" class="doc-date-col">
                        <div class="doc-date-label"><?= $is_single ? 'Report Date' : 'Period' ?></div>
                        <div class="doc-date-val">
                            <?= $is_single ? date('D, M j, Y', strtotime($single_report['report_date'])) : htmlspecialchars($period_label) ?>
                        </div>
                    </td>
                </tr>
            </table>

            <?php if ($is_single): ?>
                <?php
                    $sev                = $single_report['blocker_severity'] ?? 'none';
                    $has_single_blocker = !empty(trim($single_report['challenges'] ?? '')) || in_array($sev, ['minor', 'critical'], true);
                    $has_waiting        = !empty(trim($single_report['waiting_on'] ?? ''));
                    $has_wip            = !empty(trim($single_report['tasks_in_progress'] ?? ''));
                    $has_links          = !empty(trim($single_report['deliverable_links'] ?? ''));
                    $rating_val         = intval($single_report['productivity_rating'] ?? 5);
                ?>

                <!-- Clean 4-Column Metadata Strip -->
                <table class="strip-table">
                    <tr>
                        <td width="27%" class="strip-cell">
                            <div class="strip-label">Team Member</div>
                            <div class="strip-val"><?= htmlspecialchars($single_report['user_name'] ?? 'Staff') ?></div>
                            <div class="strip-sub"><?= htmlspecialchars(formatPdfRole($single_report['user_role'] ?? 'user')) ?></div>
                        </td>
                        <td width="29%" class="strip-cell">
                            <div class="strip-label">Project</div>
                            <div class="strip-val"><?= htmlspecialchars($single_report['project_name'] ?? 'General / Internal') ?></div>
                        </td>
                        <td width="22%" class="strip-cell">
                            <div class="strip-label">Hours &amp; Score</div>
                            <div class="strip-val"><?= number_format($single_report['hours_worked'] ?? 8, 1) ?> hrs</div>
                            <div class="strip-sub">Rating: <?= $rating_val ?> / 5</div>
                        </td>
                        <td width="22%" class="strip-cell-last">
                            <div class="strip-label">Status</div>
                            <div class="strip-val">
                                <?php if ($sev === 'critical'): ?>
                                    <span class="status-critical">Critical Blocker</span>
                                <?php elseif ($has_single_blocker): ?>
                                    <span class="status-minor">Minor Delay</span>
                                <?php else: ?>
                                    <span class="status-ok">On Track</span>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                </table>

                <!-- Accomplishments -->
                <div class="section">
                    <div class="section-heading">Accomplishments</div>
                    <?= renderPdfList($single_report['tasks_completed'], '9.2pt') ?>
                </div>

                <!-- In Progress (Only if present) -->
                <?php if ($has_wip): ?>
                <div class="section">
                    <div class="section-heading">In Progress</div>
                    <?= renderPdfList($single_report['tasks_in_progress'], '9.2pt') ?>
                </div>
                <?php endif; ?>

                <!-- Roadblocks & Dependencies (Only if present) -->
                <?php if ($has_single_blocker || $has_waiting): ?>
                <div class="section">
                    <div class="section-heading" style="color:<?= $sev === 'critical' ? '#b91c1c' : '#b45309' ?>;">Roadblocks &amp; Dependencies</div>
                    <?= renderPdfBlockerBox($single_report['challenges'] ?? '', $single_report['waiting_on'] ?? '', $sev, false) ?>
                </div>
                <?php endif; ?>

                <!-- Deliverable Links (Only if present) -->
                <?php if ($has_links): ?>
                <div class="section">
                    <div class="section-heading">Deliverable Links</div>
                    <?= renderPdfLinks($single_report['deliverable_links'], '8.6pt') ?>
                </div>
                <?php endif; ?>

                <!-- Tomorrow's Plan -->
                <div class="section">
                    <div class="section-heading">Tomorrow's Plan</div>
                    <?= renderPdfList($single_report['plan_tomorrow'], '9.2pt') ?>
                </div>

                <!-- Quiet Authentic Footer Note -->
                <div class="doc-meta-foot">
                    Submitted by <?= htmlspecialchars($single_report['user_name'] ?? 'Staff') ?>
                    <?php if (!empty($single_report['user_email'])): ?>
                        (<?= htmlspecialchars($single_report['user_email']) ?>)
                    <?php endif; ?>
                    &nbsp;&middot;&nbsp;
                    Graphicafix Internal Daily Progress Report
                </div>

            <?php else: ?>
                <!-- ═══════════════════════════════════════════════════════════════ -->
                <!-- MULTI-REPORT SUMMARY LAYOUT                                     -->
                <!-- ═══════════════════════════════════════════════════════════════ -->

                <!-- Clean 4-Metric Summary Strip -->
                <table class="strip-table">
                    <tr>
                        <td width="25%" class="strip-cell">
                            <div class="strip-label">Reports</div>
                            <div class="strip-num"><?= count($reports) ?></div>
                        </td>
                        <td width="25%" class="strip-cell">
                            <div class="strip-label">Hours Logged</div>
                            <div class="strip-num"><?= number_format($total_hours, 1) ?>h</div>
                        </td>
                        <td width="25%" class="strip-cell">
                            <div class="strip-label">Team Members</div>
                            <div class="strip-num"><?= count($unique_members) ?></div>
                        </td>
                        <td width="25%" class="strip-cell-last">
                            <div class="strip-label">Roadblocks</div>
                            <div class="strip-num" style="<?= $roadblocks_count > 0 ? 'color:#dc2626;' : '' ?>"><?= $roadblocks_count ?></div>
                            <?php if ($critical_count > 0): ?>
                                <div class="strip-sub" style="color:#dc2626;"><?= $critical_count ?> critical</div>
                            <?php elseif ($roadblocks_count === 0): ?>
                                <div class="strip-sub" style="color:#047857;">All clear</div>
                            <?php endif; ?>
                        </td>
                    </tr>
                </table>

                <?php if (empty($reports)): ?>
                    <div style="text-align:center; padding: 36px 20px; color: #64748b; font-size: 9.5pt; border: 1px solid #e2e8f0; background: #f8fafc;">
                        No daily progress reports found for the selected filters.
                    </div>
                <?php else: ?>

                    <!-- Aggregated Team Summary (Only when multiple members & 3+ reports, adds real insight without duplicating rows) -->
                    <?php if (count($member_summary) > 1 && count($reports) >= 3): ?>
                        <div class="group-label">Team Overview</div>
                        <table class="summary-table">
                            <thead>
                                <tr>
                                    <th style="width:36%;">Member</th>
                                    <th style="width:16%; text-align:center;">Reports</th>
                                    <th style="width:16%; text-align:center;">Hours</th>
                                    <th style="width:16%; text-align:center;">Avg Score</th>
                                    <th style="width:16%; text-align:right;">Roadblocks</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($member_summary as $ms): ?>
                                    <?php $m_avg = $ms['count'] > 0 ? round($ms['rating_sum'] / $ms['count'], 1) : 5.0; ?>
                                    <tr>
                                        <td>
                                            <strong><?= htmlspecialchars($ms['name']) ?></strong>
                                            <span style="color:#64748b; font-size:7.5pt;">&middot; <?= htmlspecialchars($ms['role']) ?></span>
                                        </td>
                                        <td style="text-align:center;"><?= $ms['count'] ?></td>
                                        <td style="text-align:center; font-weight:bold;"><?= number_format($ms['hours'], 1) ?>h</td>
                                        <td style="text-align:center;"><?= number_format($m_avg, 1) ?>/5</td>
                                        <td style="text-align:right;">
                                            <?php if ($ms['critical'] > 0): ?>
                                                <span class="status-critical"><?= $ms['blockers'] ?> (<?= $ms['critical'] ?> crit)</span>
                                            <?php elseif ($ms['blockers'] > 0): ?>
                                                <span class="status-minor"><?= $ms['blockers'] ?></span>
                                            <?php else: ?>
                                                <span style="color:#94a3b8;">None</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>

                    <!-- Clean Report Entries -->
                    <div class="group-label">Progress Reports</div>
                    <?php foreach ($reports as $r): ?>
                        <?php
                            $r_sev         = $r['blocker_severity'] ?? 'none';
                            $r_has_blocker = ($r_sev === 'minor' || $r_sev === 'critical' || !empty(trim($r['challenges'] ?? '')));
                            $r_has_waiting = !empty(trim($r['waiting_on'] ?? ''));
                            $r_has_wip     = !empty(trim($r['tasks_in_progress'] ?? ''));
                            $r_has_links   = !empty(trim($r['deliverable_links'] ?? ''));
                            $r_date_ts     = strtotime($r['report_date']);
                            $entry_class   = 'entry' . ($r_sev === 'critical' ? ' entry-critical' : ($r_has_blocker ? ' entry-minor' : ''));
                        ?>
                        <div class="<?= $entry_class ?>">
                            <table class="entry-head">
                                <tr>
                                    <td width="58%">
                                        <span class="entry-name"><?= htmlspecialchars($r['user_name'] ?? 'Staff') ?></span>
                                        <span class="entry-meta">
                                            &nbsp;&middot;&nbsp;
                                            <?= htmlspecialchars($r['project_name'] ?? 'General') ?>
                                        </span>
                                    </td>
                                    <td width="42%" class="entry-right">
                                        <?= date('M j, Y', $r_date_ts) ?>
                                        &nbsp;&middot;&nbsp;
                                        <strong><?= number_format($r['hours_worked'] ?? 8, 1) ?>h</strong>
                                        &nbsp;&middot;&nbsp;
                                        <?= intval($r['productivity_rating'] ?? 5) ?>/5
                                        &nbsp;&middot;&nbsp;
                                        <?php if ($r_sev === 'critical'): ?>
                                            <span class="status-critical">Critical</span>
                                        <?php elseif ($r_has_blocker): ?>
                                            <span class="status-minor">Minor Delay</span>
                                        <?php else: ?>
                                            <span class="status-ok">On Track</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            </table>

                            <table class="entry-body">
                                <tr>
                                    <td class="entry-col-left">
                                        <div class="entry-sub">Accomplishments</div>
                                        <?= renderPdfList($r['tasks_completed'], '8.4pt') ?>

                                        <?php if ($r_has_wip): ?>
                                            <div style="font-size:5pt; line-height:5pt;">&nbsp;</div>
                                            <div class="entry-sub">In Progress</div>
                                            <?= renderPdfList($r['tasks_in_progress'], '8.4pt') ?>
                                        <?php endif; ?>

                                        <?php if ($r_has_links): ?>
                                            <div style="font-size:5pt; line-height:5pt;">&nbsp;</div>
                                            <div class="entry-sub">Links</div>
                                            <?= renderPdfLinks($r['deliverable_links'], '8pt') ?>
                                        <?php endif; ?>
                                    </td>

                                    <td class="entry-col-right">
                                        <div class="entry-sub">Tomorrow's Plan</div>
                                        <?= renderPdfList($r['plan_tomorrow'], '8.4pt') ?>

                                        <?php if ($r_has_blocker || $r_has_waiting): ?>
                                            <div style="font-size:5pt; line-height:5pt;">&nbsp;</div>
                                            <div class="entry-sub" style="color:<?= $r_sev === 'critical' ? '#dc2626' : '#b45309' ?>;">
                                                <?= $r_sev === 'critical' ? 'Critical Blocker' : 'Roadblock' ?>
                                            </div>
                                            <?= renderPdfBlockerBox($r['challenges'] ?? '', $r['waiting_on'] ?? '', $r_sev, true) ?>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            </table>
                        </div>
                    <?php endforeach; ?>

                <?php endif; ?>

                <div class="doc-meta-foot">
                    Exported by <?= htmlspecialchars($current_user['name'] ?? 'Staff') ?>
                    &nbsp;&middot;&nbsp;
                    Period: <?= htmlspecialchars($period_label) ?>
                    &nbsp;&middot;&nbsp;
                    Graphicafix Internal Daily Progress Report
                </div>

            <?php endif; ?>

        </div>

    </body>
    </html>
    <?php
    $html = ob_get_clean();
    $mpdf->WriteHTML($html);

    $out_name = $is_single
        ? 'GFX_DPR_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $single_report['user_name']) . '_' . $single_report['report_date'] . '.pdf'
        : 'GFX_DPR_Summary_' . date('Y-m-d') . '.pdf';

    $dest = isset($_GET['preview']) ? 'I' : 'D';
    $mpdf->Output($out_name, $dest);
    exit;
}

die('Invalid export format requested.');
