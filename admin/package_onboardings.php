<?php
error_reporting(0);
ini_set('display_errors', '0');

include 'dashboard_header.php';

if (!in_array($role, ['super_admin', 'superadmin', 'admin', 'sales'], true)) {
    header("Location: index.php?error=unauthorized");
    exit;
}

// ── Ensure table exists ──────────────────────────────────────────────────────
if ($conn) {
    $conn->query("CREATE TABLE IF NOT EXISTS package_onboardings (
        id INT AUTO_INCREMENT PRIMARY KEY,
        reference_id VARCHAR(50) NOT NULL UNIQUE,
        package_name VARCHAR(150) NOT NULL DEFAULT 'Startup & Brand Launch Package',
        brand_stage ENUM('new_brand', 'rebrand') NOT NULL DEFAULT 'new_brand',
        full_name VARCHAR(150) NOT NULL,
        brand_name VARCHAR(180) NOT NULL,
        email VARCHAR(180) NOT NULL,
        phone VARCHAR(80) NOT NULL,
        industry VARCHAR(150) DEFAULT NULL,
        existing_link VARCHAR(255) DEFAULT NULL,
        included_items TEXT DEFAULT NULL,
        addon_items TEXT DEFAULT NULL,
        timeline VARCHAR(80) DEFAULT NULL,
        budget_range VARCHAR(80) DEFAULT NULL,
        project_brief TEXT NOT NULL,
        attachment_path VARCHAR(255) DEFAULT NULL,
        status ENUM('new', 'contacted', 'booked', 'in_progress', 'completed', 'archived') DEFAULT 'new',
        admin_notes TEXT DEFAULT NULL,
        ip_address VARCHAR(60) DEFAULT NULL,
        user_agent VARCHAR(255) DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// ── Handle POST actions ──────────────────────────────────────────────────────
$allowed_statuses = ['new', 'contacted', 'booked', 'in_progress', 'completed', 'archived'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    gfx_require_csrf(false, 'package_onboardings.php');
    $back_tab = urlencode($_POST['current_tab'] ?? 'all');

    if (isset($_POST['update_status'])) {
        $id = intval($_POST['onboard_id'] ?? 0);
        $st = $_POST['new_status'] ?? 'new';
        if ($id > 0 && in_array($st, $allowed_statuses, true)) {
            $stmt = $conn->prepare("UPDATE package_onboardings SET status = ? WHERE id = ?");
            $stmt->bind_param('si', $st, $id);
            $stmt->execute();
            $stmt->close();
        }
        header("Location: package_onboardings.php?tab={$back_tab}&updated=1");
        exit;
    }

    if (isset($_POST['save_notes'])) {
        $id = intval($_POST['onboard_id'] ?? 0);
        $notes = trim($_POST['admin_notes'] ?? '');
        if ($id > 0) {
            $stmt = $conn->prepare("UPDATE package_onboardings SET admin_notes = ? WHERE id = ?");
            $stmt->bind_param('si', $notes, $id);
            $stmt->execute();
            $stmt->close();
        }
        header("Location: package_onboardings.php?tab={$back_tab}&saved=1");
        exit;
    }

    if (isset($_POST['delete_onboard']) && in_array($role, ['super_admin', 'superadmin'], true)) {
        $id = intval($_POST['onboard_id'] ?? 0);
        if ($id > 0) {
            $stmt = $conn->prepare("DELETE FROM package_onboardings WHERE id = ?");
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt->close();
        }
        header("Location: package_onboardings.php?tab={$back_tab}&deleted=1");
        exit;
    }
}

// ── Filters & Counts ─────────────────────────────────────────────────────────
$tab = $_GET['tab'] ?? 'all';
if ($tab !== 'all' && !in_array($tab, $allowed_statuses, true)) {
    $tab = 'all';
}
$search = trim($_GET['search'] ?? '');

$counts = ['all' => 0];
foreach ($allowed_statuses as $s) {
    $counts[$s] = 0;
}
if ($conn) {
    $cnt_res = $conn->query("SELECT status, COUNT(*) AS c FROM package_onboardings GROUP BY status");
    if ($cnt_res) {
        while ($row = $cnt_res->fetch_assoc()) {
            $st = $row['status'];
            $c = intval($row['c']);
            if (isset($counts[$st])) {
                $counts[$st] = $c;
            }
            if ($st !== 'archived') {
                $counts['all'] += $c;
            }
        }
    }
}

// ── Fetch rows ───────────────────────────────────────────────────────────────
$where = [];
$params = [];
$types = '';

if ($tab === 'all') {
    $where[] = "status != 'archived'";
} else {
    $where[] = "status = ?";
    $params[] = $tab;
    $types .= 's';
}

if ($search !== '') {
    $like = '%' . $search . '%';
    $where[] = "(reference_id LIKE ? OR full_name LIKE ? OR brand_name LIKE ? OR email LIKE ? OR phone LIKE ? OR industry LIKE ?)";
    for ($i = 0; $i < 6; $i++) {
        $params[] = $like;
        $types .= 's';
    }
}

$sql = "SELECT * FROM package_onboardings";
if (!empty($where)) {
    $sql .= " WHERE " . implode(" AND ", $where);
}
$sql .= " ORDER BY created_at DESC";

$rows = [];
if ($conn) {
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
        $stmt->close();
    }
}

$status_meta = [
    'new'         => ['label' => 'New',         'bg' => '#e0f2fe', 'color' => '#0369a1'],
    'contacted'   => ['label' => 'Contacted',   'bg' => '#ede9fe', 'color' => '#6d28d9'],
    'booked'      => ['label' => 'Booked',      'bg' => '#dcfce7', 'color' => '#15803d'],
    'in_progress' => ['label' => 'In Progress', 'bg' => '#fef3c7', 'color' => '#b45309'],
    'completed'   => ['label' => 'Completed',   'bg' => '#d1fae5', 'color' => '#047857'],
    'archived'    => ['label' => 'Archived',    'bg' => '#f1f5f9', 'color' => '#475569'],
];

function cleanWaDigits($p) {
    $digits = preg_replace('/[^0-9]/', '', (string)$p);
    if (strpos($digits, '0') === 0 && strlen($digits) === 11) {
        $digits = '92' . substr($digits, 1);
    }
    return $digits;
}
?>

<style>
.po-wrap { padding: 20px 24px 40px; }
.po-header {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 14px;
    margin-bottom: 22px;
}
.po-title { font-size: 1.45rem; font-weight: 800; color: #024442; margin: 0; }
.po-sub { font-size: 0.85rem; color: #64748b; margin: 4px 0 0; }
.po-share-btn {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    background: #024442;
    color: #fff !important;
    padding: 9px 18px;
    border-radius: 10px;
    font-size: 13px;
    font-weight: 600;
    text-decoration: none !important;
    border: none;
    cursor: pointer;
}
.po-share-btn:hover { background: #035b58; }
.po-tabs {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 18px;
}
.po-tab {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 7px 14px;
    border-radius: 999px;
    font-size: 12.5px;
    font-weight: 600;
    background: #fff;
    border: 1px solid #e2e8f0;
    color: #334155 !important;
    text-decoration: none !important;
}
.po-tab.active {
    background: #024442;
    border-color: #024442;
    color: #fff !important;
}
.po-tab .cnt {
    background: rgba(15, 23, 42, 0.08);
    padding: 1px 7px;
    border-radius: 999px;
    font-size: 11px;
}
.po-tab.active .cnt {
    background: #B6F763;
    color: #024442;
}
.po-card {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 14px;
    overflow: hidden;
    box-shadow: 0 4px 16px rgba(2, 68, 66, 0.04);
}
.po-toolbar {
    padding: 14px 18px;
    border-bottom: 1px solid #f1f5f9;
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    justify-content: space-between;
    align-items: center;
}
.po-search {
    display: flex;
    gap: 8px;
    max-width: 380px;
    width: 100%;
}
.po-search input {
    flex: 1;
    padding: 8px 12px;
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    font-size: 13px;
}
.po-table-wrap { overflow-x: auto; }
.po-table { width: 100%; border-collapse: collapse; font-size: 13px; }
.po-table th {
    background: #f8fafc;
    color: #475569;
    font-weight: 700;
    text-transform: uppercase;
    font-size: 11px;
    letter-spacing: 0.05em;
    padding: 12px 14px;
    text-align: left;
    border-bottom: 1px solid #e2e8f0;
    white-space: nowrap;
}
.po-table td {
    padding: 13px 14px;
    border-bottom: 1px solid #f1f5f9;
    vertical-align: top;
    color: #1e293b;
}
.po-badge {
    display: inline-block;
    padding: 3px 10px;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 700;
    white-space: nowrap;
}
.po-stage-pill {
    display: inline-block;
    padding: 2px 8px;
    border-radius: 6px;
    font-size: 11px;
    font-weight: 600;
    background: #f0fdf4;
    color: #024442;
    border: 1px solid #bbf7d0;
}
.po-actions { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
.po-btn-sm {
    padding: 5px 10px;
    border-radius: 7px;
    font-size: 12px;
    font-weight: 600;
    border: 1px solid #cbd5e1;
    background: #fff;
    color: #0f172a !important;
    cursor: pointer;
    text-decoration: none !important;
    display: inline-flex;
    align-items: center;
    gap: 5px;
}
.po-btn-sm:hover { background: #f8fafc; border-color: #024442; }
.po-btn-wa { background: #dcfce7; border-color: #86efac; color: #166534 !important; }
.po-btn-del { background: #fef2f2; border-color: #fecaca; color: #b91c1c !important; }

.po-modal-overlay {
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.55);
    display: none;
    align-items: center;
    justify-content: center;
    z-index: 9999;
    padding: 18px;
}
.po-modal-overlay.active { display: flex; }
.po-modal {
    background: #fff;
    border-radius: 16px;
    width: 100%;
    max-width: 640px;
    max-height: 90vh;
    overflow-y: auto;
    box-shadow: 0 24px 60px rgba(0,0,0,0.28);
}
.po-modal-head {
    background: #024442;
    color: #fff;
    padding: 18px 22px;
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.po-modal-body { padding: 22px; font-size: 13.5px; }
.po-kv { display: grid; grid-template-columns: 140px 1fr; gap: 8px 12px; margin-bottom: 14px; }
.po-kv-k { color: #64748b; font-weight: 600; }
.po-kv-v { color: #0f172a; word-break: break-word; }
</style>

<div class="po-wrap">
    <div class="po-header">
        <div>
            <h1 class="po-title"><i class="fas fa-gift me-2" style="color:#024442;"></i>Startup Package Onboardings</h1>
            <p class="po-sub">Manage incoming Startup &amp; Brand Launch Package briefs and follow-ups.</p>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <a href="<?= BASE_URL ?>onboard" target="_blank" class="po-share-btn">
                <i class="fas fa-external-link-alt"></i> Open Public Onboarding Form
            </a>
        </div>
    </div>

    <!-- Filter Tabs -->
    <div class="po-tabs">
        <a href="package_onboardings.php?tab=all" class="po-tab <?= $tab === 'all' ? 'active' : '' ?>">
            All Active <span class="cnt"><?= $counts['all'] ?></span>
        </a>
        <?php foreach ($allowed_statuses as $st_key): ?>
        <a href="package_onboardings.php?tab=<?= $st_key ?>" class="po-tab <?= $tab === $st_key ? 'active' : '' ?>">
            <?= htmlspecialchars($status_meta[$st_key]['label']) ?>
            <span class="cnt"><?= $counts[$st_key] ?></span>
        </a>
        <?php endforeach; ?>
    </div>

    <div class="po-card">
        <div class="po-toolbar">
            <form method="GET" class="po-search">
                <input type="hidden" name="tab" value="<?= htmlspecialchars($tab) ?>">
                <input type="text" name="search" placeholder="Search brand, name, ref ID, phone..." value="<?= htmlspecialchars($search) ?>">
                <button type="submit" class="po-btn-sm"><i class="fas fa-search"></i></button>
            </form>
            <div style="font-size:12.5px; color:#64748b;">
                Showing <strong><?= count($rows) ?></strong> submission<?= count($rows) === 1 ? '' : 's' ?>
            </div>
        </div>

        <div class="po-table-wrap">
            <table class="po-table">
                <thead>
                    <tr>
                        <th>Ref &amp; Date</th>
                        <th>Brand &amp; Founder</th>
                        <th>Stage &amp; Scope</th>
                        <th>Timeline / Budget</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                    <tr>
                        <td colspan="6" style="text-align:center; padding:42px; color:#64748b;">
                            No onboarding submissions found in this view yet.
                        </td>
                    </tr>
                    <?php else: ?>
                    <?php foreach ($rows as $r):
                        $st = $status_meta[$r['status']] ?? $status_meta['new'];
                        $stage_txt = $r['brand_stage'] === 'rebrand' ? 'Rebranding' : 'New Brand';
                        $wa_num = cleanWaDigits($r['phone']);
                        $wa_text = "Hi {$r['full_name']}! Thanks for onboarding {$r['brand_name']} for Graphicafix's Startup & Brand Launch Package (Ref: {$r['reference_id']}). Let's schedule your quick kickoff call!";
                    ?>
                    <tr>
                        <td>
                            <div style="font-weight:700; color:#024442;"><?= htmlspecialchars($r['reference_id']) ?></div>
                            <div style="font-size:11.5px; color:#64748b;"><?= date('M j, Y g:i A', strtotime($r['created_at'])) ?></div>
                        </td>
                        <td>
                            <div style="font-weight:700;"><?= htmlspecialchars($r['brand_name']) ?></div>
                            <div style="font-size:12px; color:#475569;"><?= htmlspecialchars($r['full_name']) ?></div>
                            <div style="font-size:11.5px; color:#64748b;">
                                <?= htmlspecialchars($r['email']) ?> &bull; <?= htmlspecialchars($r['phone']) ?>
                            </div>
                        </td>
                        <td style="max-width:260px;">
                            <span class="po-stage-pill"><?= $stage_txt ?></span>
                            <?php if (!empty($r['industry'])): ?>
                            <span style="font-size:11.5px; color:#64748b; margin-left:4px;"><?= htmlspecialchars($r['industry']) ?></span>
                            <?php endif; ?>
                            <div style="font-size:12px; color:#334155; margin-top:5px;">
                                <?= htmlspecialchars($r['included_items']) ?>
                            </div>
                            <?php if (!empty($r['addon_items'])): ?>
                            <div style="font-size:11.5px; color:#047857; margin-top:3px;">
                                <strong>+ Add-ons:</strong> <?= htmlspecialchars($r['addon_items']) ?>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div style="font-weight:600;"><?= htmlspecialchars($r['timeline'] ?: '—') ?></div>
                            <div style="font-size:12px; color:#64748b;"><?= htmlspecialchars($r['budget_range'] ?: '—') ?></div>
                        </td>
                        <td>
                            <form method="POST" style="margin:0;">
                                <input type="hidden" name="onboard_id" value="<?= intval($r['id']) ?>">
                                <input type="hidden" name="current_tab" value="<?= htmlspecialchars($tab) ?>">
                                <input type="hidden" name="update_status" value="1">
                                <select name="new_status" onchange="this.form.submit()"
                                        style="background:<?= $st['bg'] ?>; color:<?= $st['color'] ?>; border:none; border-radius:999px; padding:4px 10px; font-size:11.5px; font-weight:700; cursor:pointer;">
                                    <?php foreach ($allowed_statuses as $opt): ?>
                                    <option value="<?= $opt ?>" <?= $r['status'] === $opt ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($status_meta[$opt]['label']) ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </form>
                        </td>
                        <td>
                            <div class="po-actions">
                                <button type="button" class="po-btn-sm view-onb-btn"
                                    data-id="<?= intval($r['id']) ?>"
                                    data-ref="<?= htmlspecialchars($r['reference_id'], ENT_QUOTES) ?>"
                                    data-brand="<?= htmlspecialchars($r['brand_name'], ENT_QUOTES) ?>"
                                    data-name="<?= htmlspecialchars($r['full_name'], ENT_QUOTES) ?>"
                                    data-email="<?= htmlspecialchars($r['email'], ENT_QUOTES) ?>"
                                    data-phone="<?= htmlspecialchars($r['phone'], ENT_QUOTES) ?>"
                                    data-stage="<?= htmlspecialchars($stage_txt, ENT_QUOTES) ?>"
                                    data-industry="<?= htmlspecialchars($r['industry'] ?? '', ENT_QUOTES) ?>"
                                    data-link="<?= htmlspecialchars($r['existing_link'] ?? '', ENT_QUOTES) ?>"
                                    data-included="<?= htmlspecialchars($r['included_items'] ?? '', ENT_QUOTES) ?>"
                                    data-addons="<?= htmlspecialchars($r['addon_items'] ?? '', ENT_QUOTES) ?>"
                                    data-timeline="<?= htmlspecialchars($r['timeline'] ?? '', ENT_QUOTES) ?>"
                                    data-budget="<?= htmlspecialchars($r['budget_range'] ?? '', ENT_QUOTES) ?>"
                                    data-brief="<?= htmlspecialchars($r['project_brief'] ?? '', ENT_QUOTES) ?>"
                                    data-notes="<?= htmlspecialchars($r['admin_notes'] ?? '', ENT_QUOTES) ?>"
                                    data-file="<?= !empty($r['attachment_path']) ? htmlspecialchars('../' . $r['attachment_path'], ENT_QUOTES) : '' ?>">
                                    <i class="fas fa-eye"></i> View
                                </button>
                                <?php if ($wa_num !== ''): ?>
                                <a href="https://wa.me/<?= $wa_num ?>?text=<?= rawurlencode($wa_text) ?>" target="_blank" class="po-btn-sm po-btn-wa">
                                    <i class="fab fa-whatsapp"></i>
                                </a>
                                <?php endif; ?>
                                <?php if (in_array($role, ['super_admin', 'superadmin'], true)): ?>
                                <form method="POST" style="margin:0;" onsubmit="return confirm('Delete this onboarding submission?');">
                                    <input type="hidden" name="onboard_id" value="<?= intval($r['id']) ?>">
                                    <input type="hidden" name="current_tab" value="<?= htmlspecialchars($tab) ?>">
                                    <button type="submit" name="delete_onboard" value="1" class="po-btn-sm po-btn-del">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Details & Notes Modal -->
<div class="po-modal-overlay" id="onbDetailModal">
    <div class="po-modal">
        <div class="po-modal-head">
            <div>
                <strong id="mBrand" style="font-size:1.05rem;"></strong>
                <div id="mRef" style="font-size:12px; color:#B6F763;"></div>
            </div>
            <button type="button" onclick="closeOnbModal()" style="background:none; border:none; color:#fff; font-size:22px; cursor:pointer;">&times;</button>
        </div>
        <div class="po-modal-body">
            <div class="po-kv">
                <div class="po-kv-k">Founder / Contact</div><div class="po-kv-v" id="mName"></div>
                <div class="po-kv-k">Email</div><div class="po-kv-v" id="mEmail"></div>
                <div class="po-kv-k">Phone / WhatsApp</div><div class="po-kv-v" id="mPhone"></div>
                <div class="po-kv-k">Brand Stage</div><div class="po-kv-v" id="mStage"></div>
                <div class="po-kv-k">Industry</div><div class="po-kv-v" id="mIndustry"></div>
                <div class="po-kv-k">Existing Link</div><div class="po-kv-v" id="mLink"></div>
                <div class="po-kv-k">Included Pillars</div><div class="po-kv-v" id="mIncluded"></div>
                <div class="po-kv-k">Add-Ons</div><div class="po-kv-v" id="mAddons"></div>
                <div class="po-kv-k">Timeline / Budget</div><div class="po-kv-v" id="mTimeBudget"></div>
            </div>

            <div style="margin-bottom:14px;">
                <div style="font-weight:700; color:#024442; margin-bottom:6px;">Project Brief</div>
                <div id="mBrief" style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:12px; white-space:pre-wrap; line-height:1.6;"></div>
            </div>

            <div id="mFileWrap" style="margin-bottom:16px; display:none;">
                <a id="mFileLink" href="#" target="_blank" class="po-btn-sm"><i class="fas fa-paperclip"></i> Download Uploaded Asset</a>
            </div>

            <form method="POST">
                <input type="hidden" name="onboard_id" id="mId" value="">
                <input type="hidden" name="current_tab" value="<?= htmlspecialchars($tab) ?>">
                <label style="font-weight:700; color:#024442; display:block; margin-bottom:6px;">Internal Admin Notes</label>
                <textarea name="admin_notes" id="mNotes" rows="3" style="width:100%; border:1px solid #cbd5e1; border-radius:10px; padding:10px; font-size:13px; margin-bottom:12px;" placeholder="Add call notes, quoted price, or follow-up plan..."></textarea>
                <div class="d-flex justify-content-end gap-2">
                    <button type="button" onclick="closeOnbModal()" class="po-btn-sm">Close</button>
                    <button type="submit" name="save_notes" value="1" class="po-share-btn" style="padding:8px 16px;">Save Notes</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.querySelectorAll('.view-onb-btn').forEach(btn => {
    btn.addEventListener('click', function () {
        document.getElementById('mId').value = this.dataset.id;
        document.getElementById('mBrand').textContent = this.dataset.brand;
        document.getElementById('mRef').textContent = this.dataset.ref;
        document.getElementById('mName').textContent = this.dataset.name;
        document.getElementById('mEmail').textContent = this.dataset.email;
        document.getElementById('mPhone').textContent = this.dataset.phone;
        document.getElementById('mStage').textContent = this.dataset.stage;
        document.getElementById('mIndustry').textContent = this.dataset.industry || '—';
        document.getElementById('mLink').textContent = this.dataset.link || '—';
        document.getElementById('mIncluded').textContent = this.dataset.included || '—';
        document.getElementById('mAddons').textContent = this.dataset.addons || 'None';
        document.getElementById('mTimeBudget').textContent = (this.dataset.timeline || '—') + '  |  ' + (this.dataset.budget || '—');
        document.getElementById('mBrief').textContent = this.dataset.brief || '';
        document.getElementById('mNotes').value = this.dataset.notes || '';

        const fWrap = document.getElementById('mFileWrap');
        const fLink = document.getElementById('mFileLink');
        if (this.dataset.file) {
            fLink.href = this.dataset.file;
            fWrap.style.display = 'block';
        } else {
            fWrap.style.display = 'none';
        }

        document.getElementById('onbDetailModal').classList.add('active');
    });
});
function closeOnbModal() {
    document.getElementById('onbDetailModal').classList.remove('active');
}
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeOnbModal(); });
</script>

<?php include 'dashboard_footer.php'; ?>
