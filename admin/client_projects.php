<?php
include 'dashboard_header.php';

// Verify role access
if ($role !== 'client' && $role !== 'client_sub') {
    header("Location: index.php");
    exit;
}

$client_id = intval($data['client_id'] ?? 0);
if ($client_id <= 0) {
    echo "<div class='alert alert-warning' style='margin: 40px;'>Your account is not linked to any client company. Please contact the administrator.</div>";
    include 'dashboard_footer.php';
    exit;
}

// Fetch client projects
$stmt = $conn->prepare("
    SELECT p.*, c.client_name 
    FROM projects p
    LEFT JOIN clients c ON p.client_id = c.id
    WHERE p.client_id = ? AND p.visibility IN ('client', 'public')
    ORDER BY p.created_at DESC
");
$stmt->bind_param("i", $client_id);
$stmt->execute();
$project_result = $stmt->get_result();

// Stats
$active = 0;
$completed = 0;
$total = $project_result->num_rows;

$projects = [];
while ($p = $project_result->fetch_assoc()) {
    $projects[] = $p;
    if ($p['status'] === 'In Progress') $active++;
    if ($p['status'] === 'Completed') $completed++;
}
$initial_filter = strtolower(trim((string)($_GET['filter'] ?? 'all')));
if (!in_array($initial_filter, ['all', 'active', 'completed'], true)) {
    $initial_filter = 'all';
}
?>

<div class="height-100">
    <div class="projects-container">
        <!-- Page Header -->
        <div class="cm-page-head">
            <div>
                <h1><i class="fas fa-folder-open" style="color:var(--cm-primary);"></i> My Projects</h1>
                <p>Track progress, view timelines, and collaborate on active deliverables</p>
            </div>
            <a href="https://youtu.be/r6KaII-FkR4?si=Bav6a-KWEmLB0sha" target="_blank" class="cm-btn cm-btn--outline" style="width:auto; min-height:40px; padding:8px 14px; font-size:13px;">
                <i class="fab fa-youtube" style="color:#ef4444; font-size:15px;"></i> Video Guide
            </a>
        </div>

        <!-- Stats Cards -->
        <div class="cm-kpi-grid cm-kpi-grid--3">
            <div class="cm-kpi-card">
                <div class="cm-kpi-top">
                    <span class="cm-kpi-label">Total</span>
                    <span class="cm-kpi-icon"><i class="fas fa-chart-bar"></i></span>
                </div>
                <div class="cm-kpi-value"><?= $total ?></div>
                <div class="cm-kpi-sub">All projects</div>
            </div>
            <div class="cm-kpi-card">
                <div class="cm-kpi-top">
                    <span class="cm-kpi-label">Active</span>
                    <span class="cm-kpi-icon is-blue"><i class="fas fa-spinner"></i></span>
                </div>
                <div class="cm-kpi-value"><?= $active ?></div>
                <div class="cm-kpi-sub">In progress</div>
            </div>
            <div class="cm-kpi-card is-success">
                <div class="cm-kpi-top">
                    <span class="cm-kpi-label">Done</span>
                    <span class="cm-kpi-icon is-green"><i class="fas fa-check-circle"></i></span>
                </div>
                <div class="cm-kpi-value"><?= $completed ?></div>
                <div class="cm-kpi-sub">Completed</div>
            </div>
        </div>

        <?php if ($total > 0): ?>
        <!-- Filter Pills + Live Search -->
        <div class="cm-toolbar">
            <div class="cm-pills" role="tablist" aria-label="Filter projects">
                <button type="button" class="cm-pill <?= $initial_filter === 'all' ? 'active' : '' ?>" data-proj-filter="all" onclick="setClientProjFilter('all', this)">
                    All <span class="cm-pill-count"><?= $total ?></span>
                </button>
                <button type="button" class="cm-pill <?= $initial_filter === 'active' ? 'active' : '' ?>" data-proj-filter="active" onclick="setClientProjFilter('active', this)">
                    In Progress <span class="cm-pill-count"><?= $active ?></span>
                </button>
                <button type="button" class="cm-pill <?= $initial_filter === 'completed' ? 'active' : '' ?>" data-proj-filter="completed" onclick="setClientProjFilter('completed', this)">
                    Completed <span class="cm-pill-count"><?= $completed ?></span>
                </button>
            </div>
            <div class="cm-search-box">
                <i class="fas fa-search"></i>
                <input type="text" id="clientProjSearch" oninput="applyClientProjFilters()" placeholder="Search project name...">
            </div>
        </div>
        <?php endif; ?>

        <!-- Projects Grid -->
        <div class="projects-grid" id="clientProjectsGrid">
            <?php if ($total > 0): ?>
                <?php foreach ($projects as $project):
                    $pSt = (string)($project['status'] ?? '');
                    $pKey = $pSt === 'Completed' ? 'completed' : ($pSt === 'In Progress' ? 'active' : 'other');
                    $badgeCls = $pSt === 'Completed' ? 'cm-badge--paid' : ($pSt === 'In Progress' ? 'cm-badge--info' : 'cm-badge--sent');
                    $pct = max(0, min(100, intval($project['progress'] ?? 0)));
                    $descRaw = trim(strip_tags((string)($project['description'] ?: $project['public_description'])));
                    $descShort = strlen($descRaw) > 120 ? substr($descRaw, 0, 120) . '…' : ($descRaw ?: 'Tap to view deliverables, reports, and project timeline.');
                    $searchTxt = strtolower(trim(($project['project_name'] ?? '') . ' ' . ($project['client_name'] ?? '') . ' ' . $pSt));
                ?>
                    <a href="client_project_details.php?id=<?= (int)$project['id'] ?>" class="project-card client-proj-card" data-proj-status="<?= $pKey ?>" data-proj-search="<?= htmlspecialchars($searchTxt, ENT_QUOTES, 'UTF-8') ?>" style="cursor:pointer; text-decoration:none; color:inherit; display:flex; flex-direction:column; justify-content:space-between;">
                        <div class="project-header">
                            <div style="display:flex; justify-content:space-between; align-items:center; gap:8px;">
                                <span class="cm-badge <?= $badgeCls ?>"><?= htmlspecialchars($pSt) ?></span>
                                <span style="font-size:12px; color:var(--cm-muted);"><i class="fas fa-chevron-right"></i></span>
                            </div>
                            <div class="project-name" style="margin-top:10px; color:var(--cm-text);"><?= htmlspecialchars($project['project_name']) ?></div>
                            <div class="project-client" style="font-size:12px; color:var(--cm-muted); margin-top:4px;">
                                <i class="fas fa-building" style="font-size:11px;"></i> <?= htmlspecialchars($project['client_name']) ?>
                            </div>
                        </div>

                        <div class="project-body" style="margin-top:14px;">
                            <div class="project-description" style="font-size:13.5px; color:var(--cm-text-2); min-height:42px; line-height:1.5;">
                                <p style="margin:0;"><?= htmlspecialchars($descShort) ?></p>
                            </div>

                            <div class="project-progress" style="margin-top:14px;">
                                <div class="progress-header" style="display:flex; justify-content:space-between; font-size:12px; font-weight:700; color:var(--cm-text-2); margin-bottom:6px;">
                                    <span class="progress-label">Completion</span>
                                    <span class="progress-percentage" style="color:var(--cm-primary);"><?= $pct ?>%</span>
                                </div>
                                <div class="cm-progress-track">
                                    <div class="cm-progress-fill <?= $pct >= 100 ? 'is-complete' : '' ?>" style="width: <?= $pct ?>%;"></div>
                                </div>
                            </div>

                            <div class="project-meta" style="margin-top:14px; padding-top:12px; border-top:1px solid var(--cm-border-soft); display:flex; justify-content:space-between; align-items:center; font-size:12px; color:var(--cm-muted);">
                                <div class="project-deadline">
                                    <i class="far fa-calendar-alt"></i> Due: <strong><?= !empty($project['end_date']) && $project['end_date'] !== '0000-00-00' ? date('M d, Y', strtotime($project['end_date'])) : 'TBD' ?></strong>
                                </div>
                                <span style="font-weight:700; color:var(--cm-primary);">Open &rarr;</span>
                            </div>
                        </div>
                    </a>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="cm-card" style="grid-column: 1 / -1; text-align: center; color: var(--cm-muted); padding: 40px 20px;">
                    <i class="fas fa-folder-open" style="font-size:40px; opacity:0.45; margin-bottom:12px; display:block;"></i>
                    <p style="margin:0;">No projects associated with your company have been shared yet.</p>
                </div>
            <?php endif; ?>
        </div>
        <div id="clientProjEmpty" class="cm-card" style="display:none; text-align:center; padding:32px 16px; color:var(--cm-muted); margin-top:12px;">
            <i class="fas fa-search" style="font-size:26px; opacity:0.45; margin-bottom:8px; display:block;"></i>
            <p style="margin:0; font-size:14px;">No projects match your current filter or search.</p>
        </div>
    </div>
</div>

<script>
let activeClientProjFilter = <?= json_encode($initial_filter) ?>;
function setClientProjFilter(filter, btn) {
    activeClientProjFilter = filter;
    document.querySelectorAll('.cm-pill[data-proj-filter]').forEach(function(el) {
        el.classList.toggle('active', el === btn);
    });
    applyClientProjFilters();
}
function applyClientProjFilters() {
    const q = (document.getElementById('clientProjSearch')?.value || '').trim().toLowerCase();
    let vis = 0;
    document.querySelectorAll('#clientProjectsGrid .client-proj-card').forEach(function(card) {
        const st = card.getAttribute('data-proj-status') || '';
        const txt = card.getAttribute('data-proj-search') || '';
        const okSt = (activeClientProjFilter === 'all' || st === activeClientProjFilter);
        const okQ  = (q === '' || txt.indexOf(q) !== -1);
        card.style.display = (okSt && okQ) ? 'flex' : 'none';
        if (okSt && okQ) vis++;
    });
    const emptyEl = document.getElementById('clientProjEmpty');
    if (emptyEl) emptyEl.style.display = (vis === 0 && document.querySelectorAll('#clientProjectsGrid .client-proj-card').length > 0) ? 'block' : 'none';
}
document.addEventListener('DOMContentLoaded', applyClientProjFilters);
</script>

<?php include 'dashboard_footer.php'; ?>
