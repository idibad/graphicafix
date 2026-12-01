<?php
include 'dashboard_header.php';
require_once __DIR__ . '/../core/blog_helper.php';

$allowed_roles = ['super_admin', 'superadmin', 'admin', 'manager'];
if (!in_array($role, $allowed_roles, true)) {
    header("Location: index.php?error=unauthorized");
    exit;
}

ensure_blog_schema($conn);

if (empty($_SESSION['blog_csrf_token'])) {
    $_SESSION['blog_csrf_token'] = bin2hex(random_bytes(24));
}
$csrf_token = $_SESSION['blog_csrf_token'];

$flash_success = '';
$flash_error   = '';

// ── Handle Safe POST Actions (Delete / Toggle Status / Toggle Featured) ──────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $req_token = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf_token, $req_token)) {
        $flash_error = 'Invalid security token. Please try again.';
    } else {
        $action  = (string)($_POST['blog_action'] ?? '');
        $blog_id = intval($_POST['blog_id'] ?? 0);

        if ($blog_id > 0 && $action === 'delete') {
            $stmt = $conn->prepare("DELETE FROM blogs WHERE id = ?");
            if ($stmt) {
                $stmt->bind_param("i", $blog_id);
                if ($stmt->execute()) {
                    $flash_success = 'Article deleted permanently.';
                } else {
                    $flash_error = 'Could not delete article.';
                }
                $stmt->close();
            }
        } elseif ($blog_id > 0 && $action === 'toggle_status') {
            $new_status = ($_POST['new_status'] ?? '') === 'published' ? 'published' : 'draft';
            if ($new_status === 'published') {
                $stmt = $conn->prepare("UPDATE blogs SET status = 'published', published_at = COALESCE(published_at, NOW()), updated_at = NOW() WHERE id = ?");
            } else {
                $stmt = $conn->prepare("UPDATE blogs SET status = 'draft', updated_at = NOW() WHERE id = ?");
            }
            if ($stmt) {
                $stmt->bind_param("i", $blog_id);
                if ($stmt->execute()) {
                    $flash_success = $new_status === 'published'
                        ? 'Article published and is now live.'
                        : 'Article moved to drafts.';
                }
                $stmt->close();
            }
        }
    }
}

if (isset($_GET['saved']) && $_GET['saved'] === '1') {
    $flash_success = 'Article saved successfully.';
}

// ── Fetch Blogs & Stats ──────────────────────────────────────────────────────
$blogs = [];
$blogs_result = $conn->query("
    SELECT b.*, COALESCE(NULLIF(TRIM(b.author_name), ''), u.name) AS resolved_author_name
    FROM blogs b
    LEFT JOIN users u ON u.user_id = b.author_id
    ORDER BY b.created_at DESC
");
if ($blogs_result) {
    while ($row = $blogs_result->fetch_assoc()) {
        $blogs[] = $row;
    }
}

$total       = count($blogs);
$published   = 0;
$drafts      = 0;
$total_views = 0;
$used_cats   = [];

foreach ($blogs as $b) {
    if (($b['status'] ?? '') === 'published') {
        $published++;
    } else {
        $drafts++;
    }
    $total_views += intval($b['views'] ?? 0);
    if (!empty($b['category'])) {
        $used_cats[$b['category']] = true;
    }
}
$categories = array_values(array_unique(array_merge(gfx_blog_categories(), array_keys($used_cats))));
?>

<link rel="stylesheet" href="<?= BASE_URL ?>assets/css/blog_admin.css?v=<?= time() ?>">

<div class="height-100">
    <div class="bl-wrap">

        <!-- Page Header -->
        <div class="bl-page-head">
            <div>
                <h1 class="bl-h1">Blogs &amp; Articles</h1>
                <p class="bl-sub">Write, organize, and publish SEO-optimized articles for the public Graphicafix blog.</p>
            </div>
            <div class="bl-head-actions">
                <a href="<?= htmlspecialchars(gfx_blogs_index_url()) ?>" target="_blank" rel="noopener noreferrer" class="bl-btn bl-btn-outline">
                    <i class="fas fa-external-link-alt"></i> View Public Blog
                </a>
                <a href="create_blog.php" class="bl-btn bl-btn-primary">
                    <i class="fas fa-pen-nib"></i> Write New Blog
                </a>
            </div>
        </div>

        <?php if ($flash_success): ?>
            <div class="bl-alert bl-alert-success" role="status" aria-live="polite">
                <span><i class="fas fa-check-circle me-2"></i><?= htmlspecialchars($flash_success) ?></span>
            </div>
        <?php endif; ?>
        <?php if ($flash_error): ?>
            <div class="bl-alert bl-alert-error" role="alert">
                <span><i class="fas fa-exclamation-circle me-2"></i><?= htmlspecialchars($flash_error) ?></span>
            </div>
        <?php endif; ?>

        <!-- Clickable KPI Cards -->
        <div class="bl-kpi-grid" role="group" aria-label="Blog statistics">
            <button type="button" class="bl-kpi active" data-kpi="all" onclick="setStatusFilter('all')">
                <div class="bl-kpi-top">
                    <span class="bl-kpi-label">Total Articles</span>
                    <span class="bl-kpi-dot" style="background:#024442;"></span>
                </div>
                <div class="bl-kpi-val"><?= number_format($total) ?></div>
            </button>

            <button type="button" class="bl-kpi" data-kpi="published" onclick="setStatusFilter('published')">
                <div class="bl-kpi-top">
                    <span class="bl-kpi-label">Published</span>
                    <span class="bl-kpi-dot" style="background:#10b981;"></span>
                </div>
                <div class="bl-kpi-val" style="color:#059669;"><?= number_format($published) ?></div>
            </button>

            <button type="button" class="bl-kpi" data-kpi="draft" onclick="setStatusFilter('draft')">
                <div class="bl-kpi-top">
                    <span class="bl-kpi-label">Drafts</span>
                    <span class="bl-kpi-dot" style="background:#f59e0b;"></span>
                </div>
                <div class="bl-kpi-val" style="color:#d97706;"><?= number_format($drafts) ?></div>
            </button>

            <div class="bl-kpi" style="cursor:default;">
                <div class="bl-kpi-top">
                    <span class="bl-kpi-label">Total Views</span>
                    <span class="bl-kpi-dot" style="background:#84cc16;"></span>
                </div>
                <div class="bl-kpi-val"><?= number_format($total_views) ?></div>
            </div>
        </div>

        <!-- Articles Surface -->
        <div class="bl-card">
            <div class="bl-toolbar">
                <div class="bl-seg-group" role="tablist" aria-label="Filter articles by status">
                    <button type="button" class="bl-seg active" data-status="all" onclick="setStatusFilter('all')">All (<?= $total ?>)</button>
                    <button type="button" class="bl-seg" data-status="published" onclick="setStatusFilter('published')">Published (<?= $published ?>)</button>
                    <button type="button" class="bl-seg" data-status="draft" onclick="setStatusFilter('draft')">Drafts (<?= $drafts ?>)</button>
                </div>

                <div class="bl-toolbar-filters">
                    <select id="catFilter" class="bl-select" style="width:auto; min-width:160px; height:36px;" aria-label="Filter by category" onchange="applyBlogFilters()">
                        <option value="all">All Categories</option>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= htmlspecialchars(strtolower($cat)) ?>"><?= htmlspecialchars($cat) ?></option>
                        <?php endforeach; ?>
                    </select>

                    <div class="bl-search-wrap">
                        <i class="fas fa-search"></i>
                        <input type="search" id="blogSearch" class="bl-input" placeholder="Search title, slug, or author..." aria-label="Search blogs" oninput="applyBlogFilters()">
                    </div>
                </div>
            </div>

            <?php if ($total > 0): ?>
                <div class="bl-table-wrap">
                    <table class="bl-table" id="blogsTable">
                        <thead>
                            <tr>
                                <th>Article</th>
                                <th>Category</th>
                                <th>Status</th>
                                <th>Views</th>
                                <th>Updated</th>
                                <th style="text-align:right;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($blogs as $blog):
                                $imgUrl   = gfx_blog_image_url($blog['image'] ?? '');
                                $liveUrl  = gfx_blog_url($blog['slug'] ?? '');
                                $isPub    = ($blog['status'] ?? '') === 'published';
                                $isFeat   = !empty($blog['is_featured']);
                                $readMins = !empty($blog['reading_time']) ? intval($blog['reading_time']) : gfx_blog_reading_time((string)($blog['content'] ?? ''));
                                $author   = trim((string)($blog['resolved_author_name'] ?? '')) ?: 'Graphicafix';
                                $dateDisp = !empty($blog['updated_at'])
                                    ? date('M j, Y', strtotime($blog['updated_at']))
                                    : date('M j, Y', strtotime($blog['created_at']));
                            ?>
                            <tr class="bl-row"
                                data-status="<?= $isPub ? 'published' : 'draft' ?>"
                                data-category="<?= htmlspecialchars(strtolower((string)($blog['category'] ?? ''))) ?>"
                                data-search="<?= htmlspecialchars(strtolower(($blog['title'] ?? '') . ' ' . ($blog['slug'] ?? '') . ' ' . $author)) ?>">
                                <td>
                                    <div class="bl-article-cell">
                                        <?php if ($imgUrl !== ''): ?>
                                            <img src="<?= htmlspecialchars($imgUrl) ?>" alt="" class="bl-thumb" loading="lazy">
                                        <?php else: ?>
                                            <div class="bl-thumb-placeholder" aria-hidden="true"><i class="far fa-newspaper"></i></div>
                                        <?php endif; ?>
                                        <div style="min-width:0;">
                                            <a href="edit_blog.php?id=<?= intval($blog['id']) ?>" class="bl-article-title">
                                                <?= htmlspecialchars($blog['title']) ?>
                                            </a>
                                            <span class="bl-article-slug">
                                                /blog/<?= htmlspecialchars($blog['slug']) ?>
                                                <span>&middot; <?= $readMins ?> min read</span>
                                                <?php if ($isFeat): ?>
                                                    <span class="bl-feat-badge">Featured</span>
                                                <?php endif; ?>
                                            </span>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <span class="bl-cat-pill"><?= htmlspecialchars($blog['category'] ?: 'General') ?></span>
                                </td>
                                <td>
                                    <form method="POST" style="display:inline;">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                                        <input type="hidden" name="blog_action" value="toggle_status">
                                        <input type="hidden" name="blog_id" value="<?= intval($blog['id']) ?>">
                                        <input type="hidden" name="new_status" value="<?= $isPub ? 'draft' : 'published' ?>">
                                        <button type="submit"
                                                class="bl-status-pill <?= $isPub ? 'published' : 'draft' ?>"
                                                title="<?= $isPub ? 'Click to move to Draft' : 'Click to Publish' ?>">
                                            <span class="bl-status-dot"></span>
                                            <?= $isPub ? 'Published' : 'Draft' ?>
                                        </button>
                                    </form>
                                </td>
                                <td style="color:var(--bl-text-secondary); font-variant-numeric:tabular-nums;">
                                    <i class="far fa-eye me-1" style="color:var(--bl-text-muted);"></i><?= number_format(intval($blog['views'] ?? 0)) ?>
                                </td>
                                <td style="color:var(--bl-text-muted); white-space:nowrap;">
                                    <?= htmlspecialchars($dateDisp) ?>
                                </td>
                                <td>
                                    <div class="bl-actions-cell">
                                        <?php if ($isPub): ?>
                                            <a href="<?= htmlspecialchars($liveUrl) ?>" target="_blank" rel="noopener noreferrer" class="bl-icon-btn" title="View live article" aria-label="View live article">
                                                <i class="fas fa-external-link-alt"></i>
                                            </a>
                                        <?php endif; ?>
                                        <a href="edit_blog.php?id=<?= intval($blog['id']) ?>" class="bl-icon-btn" title="Edit article" aria-label="Edit article">
                                            <i class="fas fa-pen"></i>
                                        </a>
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this blog post permanently? This cannot be undone.');">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                                            <input type="hidden" name="blog_action" value="delete">
                                            <input type="hidden" name="blog_id" value="<?= intval($blog['id']) ?>">
                                            <button type="submit" class="bl-icon-btn danger" title="Delete article" aria-label="Delete article">
                                                <i class="far fa-trash-alt"></i>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div id="noFilterMatch" class="bl-empty" style="display:none;">
                    <div class="bl-empty-icon"><i class="fas fa-search"></i></div>
                    <h3>No matching articles</h3>
                    <p>Try clearing your search or selecting a different category or status.</p>
                </div>
            <?php else: ?>
                <div class="bl-empty">
                    <div class="bl-empty-icon"><i class="fas fa-pen-nib"></i></div>
                    <h3>Start your first article</h3>
                    <p>Share insights, guides, and case studies with clean SEO-optimized blog posts.</p>
                    <a href="create_blog.php" class="bl-btn bl-btn-primary">
                        <i class="fas fa-plus"></i> Write New Blog
                    </a>
                </div>
            <?php endif; ?>
        </div>

    </div>
</div>

<script>
(function() {
    let activeStatus = 'all';

    window.setStatusFilter = function(status) {
        activeStatus = status;
        document.querySelectorAll('.bl-seg[data-status]').forEach(btn => {
            btn.classList.toggle('active', btn.dataset.status === status);
        });
        document.querySelectorAll('.bl-kpi[data-kpi]').forEach(card => {
            card.classList.toggle('active', card.dataset.kpi === status);
        });
        applyBlogFilters();
    };

    window.applyBlogFilters = function() {
        const q   = (document.getElementById('blogSearch')?.value || '').trim().toLowerCase();
        const cat = (document.getElementById('catFilter')?.value || 'all').toLowerCase();
        const rows = document.querySelectorAll('#blogsTable tbody tr.bl-row');
        let visible = 0;

        rows.forEach(row => {
            const stMatch  = activeStatus === 'all' || row.dataset.status === activeStatus;
            const catMatch = cat === 'all' || row.dataset.category === cat;
            const qMatch   = q === '' || (row.dataset.search || '').includes(q);
            const show     = stMatch && catMatch && qMatch;
            row.style.display = show ? '' : 'none';
            if (show) visible++;
        });

        const emptyEl = document.getElementById('noFilterMatch');
        if (emptyEl) {
            emptyEl.style.display = (rows.length > 0 && visible === 0) ? 'block' : 'none';
        }
    };
})();
</script>

<?php include 'dashboard_footer.php'; ?>
