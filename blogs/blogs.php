<?php
require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/blog_helper.php';

ensure_blog_schema($conn);

// ── Filters & Pagination ─────────────────────────────────────────────────────
$active_cat_slug = isset($_GET['category']) ? gfx_blog_slugify((string)$_GET['category']) : '';
$active_tag_slug = isset($_GET['tag']) ? gfx_blog_slugify((string)$_GET['tag']) : '';
$search_query    = isset($_GET['q']) ? trim((string)$_GET['q']) : '';
$current_page    = max(1, intval($_GET['page'] ?? 1));
$per_page        = 9;

// Fetch all published posts once so category counts, featured spotlight,
// search, and pagination stay 100% accurate and fast.
$all_published = [];
if ($conn) {
    $res = $conn->query("
        SELECT b.*, COALESCE(NULLIF(TRIM(b.author_name), ''), u.name) AS resolved_author_name
        FROM blogs b
        LEFT JOIN users u ON u.user_id = b.author_id
        WHERE b.status = 'published'
        ORDER BY COALESCE(b.published_at, b.created_at) DESC, b.id DESC
    ");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $row['cat_slug']     = gfx_blog_slugify((string)($row['category'] ?: 'General'));
            $row['author_clean'] = trim((string)($row['resolved_author_name'] ?? '')) ?: 'Graphicafix Team';
            $row['read_mins']    = !empty($row['reading_time']) ? intval($row['reading_time']) : gfx_blog_reading_time((string)($row['content'] ?? ''));
            $row['tags_list']    = gfx_blog_parse_tags($row['tags'] ?? '');
            $row['excerpt_clean']= gfx_blog_excerpt($row['excerpt'] ?? '', (string)($row['content'] ?? ''), 155);
            $row['date_ts']      = strtotime((string)(!empty($row['published_at']) ? $row['published_at'] : $row['created_at']));
            $all_published[]     = $row;
        }
    }
}

// Build dynamic category counts from real published posts
$cat_counts = [];
$cat_labels = [];
foreach ($all_published as $p) {
    $cs = $p['cat_slug'];
    if (!isset($cat_counts[$cs])) {
        $cat_counts[$cs] = 0;
        $cat_labels[$cs] = $p['category'] ?: 'General';
    }
    $cat_counts[$cs]++;
}

$active_cat_label = $active_cat_slug !== '' ? ($cat_labels[$active_cat_slug] ?? ucwords(str_replace('-', ' ', $active_cat_slug))) : '';
$active_tag_label = $active_tag_slug !== '' ? ucwords(str_replace('-', ' ', $active_tag_slug)) : '';

// Filter published articles
$filtered = array_values(array_filter($all_published, static function ($p) use ($active_cat_slug, $active_tag_slug, $search_query) {
    if ($active_cat_slug !== '' && $p['cat_slug'] !== $active_cat_slug) {
        return false;
    }
    if ($active_tag_slug !== '') {
        $matched_tag = false;
        foreach ($p['tags_list'] as $t) {
            if (gfx_blog_slugify($t) === $active_tag_slug) {
                $matched_tag = true;
                break;
            }
        }
        if (!$matched_tag) return false;
    }
    if ($search_query !== '') {
        $haystack = strtolower($p['title'] . ' ' . $p['excerpt_clean'] . ' ' . ($p['category'] ?? '') . ' ' . ($p['tags'] ?? ''));
        if (strpos($haystack, strtolower($search_query)) === false) {
            return false;
        }
    }
    return true;
}));

// Pick Featured Spotlight on unfiltered page 1 when multiple posts exist
$is_unfiltered = ($active_cat_slug === '' && $active_tag_slug === '' && $search_query === '');
$featured_post = null;
$grid_source   = $filtered;

if ($is_unfiltered && $current_page === 1 && count($filtered) > 1) {
    $feat_idx = 0;
    foreach ($filtered as $idx => $p) {
        if (!empty($p['is_featured'])) {
            $feat_idx = $idx;
            break;
        }
    }
    $featured_post = $filtered[$feat_idx];
    unset($grid_source[$feat_idx]);
    $grid_source = array_values($grid_source);
}

$total_grid   = count($grid_source);
$total_pages  = max(1, (int)ceil($total_grid / $per_page));
if ($current_page > $total_pages) {
    $current_page = $total_pages;
}
$offset     = ($current_page - 1) * $per_page;
$page_posts = array_slice($grid_source, $offset, $per_page);

// ── Dynamic SEO Metadata & JSON-LD Schema (BEFORE header.php) ───────────────
if ($active_cat_label !== '') {
    $page_title       = $active_cat_label . ' Articles | Graphicafix Blog';
    $meta_description = 'Explore ' . $active_cat_label . ' guides, strategies, and practical insights from the Graphicafix team.';
    $canonical_url    = 'https://graphicafix.com/blogs/category/' . rawurlencode($active_cat_slug);
} elseif ($active_tag_label !== '') {
    $page_title       = '#' . $active_tag_label . ' Articles | Graphicafix Blog';
    $meta_description = 'Read Graphicafix blog articles tagged with ' . $active_tag_label . '.';
    $canonical_url    = 'https://graphicafix.com/blogs/tag/' . rawurlencode($active_tag_slug);
} else {
    $page_title       = 'Blog & Insights | Branding, Web, Software & AI – Graphicafix';
    $meta_description = 'Read articles, guides, and insights from Graphicafix on branding, UI/UX design, web development, custom software, digital marketing, and AI automation.';
    $canonical_url    = 'https://graphicafix.com/blogs';
}
if ($current_page > 1) {
    $page_title    .= ' (Page ' . $current_page . ')';
    $canonical_url .= '?page=' . $current_page;
}
if ($search_query !== '') {
    $robots_meta = 'noindex, follow';
}

$schema_items = [];
$pos = 1;
foreach (array_slice($filtered, 0, 12) as $sp) {
    $schema_items[] = [
        '@type'    => 'ListItem',
        'position' => $pos++,
        'url'      => gfx_blog_canonical_url($sp['slug']),
        'name'     => $sp['title'],
    ];
}
$extra_schema_json = json_encode([
    '@type'           => 'Blog',
    '@id'             => 'https://graphicafix.com/blogs#blog',
    'name'            => 'Graphicafix Blog',
    'url'             => 'https://graphicafix.com/blogs',
    'description'     => $meta_description,
    'publisher'       => ['@id' => 'https://graphicafix.com/#organization'],
    'mainEntityOfPage'=> [
        '@type'           => 'ItemList',
        'itemListElement' => $schema_items,
    ],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

include __DIR__ . '/../templates/header.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>assets/css/blogs.css?v=<?= time() ?>">

<!-- ── Universal Design System Hero ──────────────────────────────────────── -->
<section class="gfx-page-hero gfx-page-hero--centered gfx-page-hero--compact">
    <div class="container gfx-page-hero__inner">
        <div class="gfx-eyebrow"><span class="gfx-eyebrow__dot"></span> Graphicafix Journal</div>
        <h1 class="gfx-page-hero__title">Insights, Guides &amp; <span>Creative Craft</span></h1>
        <p class="gfx-page-hero__sub">Practical perspectives on branding, web engineering, UI/UX, software architecture, digital growth, and AI automation.</p>
    </div>
</section>

<!-- ── Sticky Filter & Search Bar ────────────────────────────────────────── -->
<div class="gb-toolbar">
    <div class="container">
        <div class="gb-toolbar-row">
            <nav class="gb-cats" aria-label="Blog categories">
                <a href="<?= htmlspecialchars(gfx_blogs_index_url()) ?>"
                   class="gb-cat-btn <?= ($active_cat_slug === '' && $active_tag_slug === '') ? 'active' : '' ?>">
                    All Articles
                    <span class="gb-cat-count"><?= count($all_published) ?></span>
                </a>
                <?php foreach ($cat_counts as $c_slug => $c_count): ?>
                    <a href="<?= htmlspecialchars(gfx_blogs_index_url(['category' => $c_slug])) ?>"
                       class="gb-cat-btn <?= ($active_cat_slug === $c_slug) ? 'active' : '' ?>">
                        <?= htmlspecialchars($cat_labels[$c_slug]) ?>
                        <span class="gb-cat-count"><?= $c_count ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>

            <form method="GET" action="<?= htmlspecialchars(gfx_blogs_index_url()) ?>" class="gb-search-form" role="search">
                <i class="fas fa-search" aria-hidden="true"></i>
                <input type="search"
                       name="q"
                       id="publicBlogSearch"
                       class="gb-search-input"
                       value="<?= htmlspecialchars($search_query) ?>"
                       placeholder="Search articles..."
                       aria-label="Search blog articles">
            </form>
        </div>
    </div>
</div>

<!-- ── Main Clean Blogs Showcase ─────────────────────────────────────────── -->
<main class="gb-main">
    <div class="container">

        <?php if (!$is_unfiltered): ?>
            <div class="gb-active-filter-bar">
                <span>
                    Showing <strong><?= count($filtered) ?></strong>
                    <?= count($filtered) === 1 ? 'article' : 'articles' ?>
                    <?php if ($active_cat_label !== ''): ?> in <strong><?= htmlspecialchars($active_cat_label) ?></strong><?php endif; ?>
                    <?php if ($active_tag_label !== ''): ?> tagged <strong>#<?= htmlspecialchars($active_tag_label) ?></strong><?php endif; ?>
                    <?php if ($search_query !== ''): ?> matching &ldquo;<strong><?= htmlspecialchars($search_query) ?></strong>&rdquo;<?php endif; ?>
                </span>
                <a href="<?= htmlspecialchars(gfx_blogs_index_url()) ?>" class="gb-clear-filter">
                    <i class="fas fa-times me-1"></i> Clear filter
                </a>
            </div>
        <?php endif; ?>

        <!-- Featured Spotlight (Page 1, Unfiltered) -->
        <?php if ($featured_post):
            $f_url = gfx_blog_url($featured_post['slug']);
            $f_img = gfx_blog_image_url($featured_post['image'] ?? '');
            $f_alt = !empty($featured_post['image_alt']) ? $featured_post['image_alt'] : $featured_post['title'];
        ?>
        <section class="gb-featured" aria-label="Featured article">
            <article class="gb-featured-card">
                <a href="<?= htmlspecialchars($f_url) ?>" class="gb-featured-media" aria-label="<?= htmlspecialchars($featured_post['title']) ?>">
                    <?php if ($f_img !== ''): ?>
                        <img src="<?= htmlspecialchars($f_img) ?>" alt="<?= htmlspecialchars($f_alt) ?>">
                    <?php else: ?>
                        <div class="gb-media-fallback">
                            <i class="fas fa-feather-alt"></i>
                            <span><?= htmlspecialchars($featured_post['category'] ?: 'Featured') ?></span>
                        </div>
                    <?php endif; ?>
                </a>
                <div class="gb-featured-body">
                    <div class="gb-featured-badges">
                        <span class="gb-badge-featured">Featured</span>
                        <a href="<?= htmlspecialchars(gfx_blogs_index_url(['category' => $featured_post['cat_slug']])) ?>" class="gb-badge-cat">
                            <?= htmlspecialchars($featured_post['category'] ?: 'General') ?>
                        </a>
                    </div>
                    <h2><a href="<?= htmlspecialchars($f_url) ?>"><?= htmlspecialchars($featured_post['title']) ?></a></h2>
                    <p class="gb-featured-excerpt"><?= htmlspecialchars($featured_post['excerpt_clean']) ?></p>
                    <div class="gb-meta-strip">
                        <span><i class="far fa-user"></i> <?= htmlspecialchars($featured_post['author_clean']) ?></span>
                        <span class="gb-meta-dot" aria-hidden="true"></span>
                        <span><i class="far fa-calendar"></i> <?= date('M j, Y', $featured_post['date_ts']) ?></span>
                        <span class="gb-meta-dot" aria-hidden="true"></span>
                        <span><i class="far fa-clock"></i> <?= $featured_post['read_mins'] ?> min read</span>
                    </div>
                    <a href="<?= htmlspecialchars($f_url) ?>" class="gb-read-btn">
                        Read Article <i class="fas fa-arrow-right"></i>
                    </a>
                </div>
            </article>
        </section>
        <?php endif; ?>

        <!-- All Articles Clean Grid -->
        <?php if (!empty($page_posts)): ?>
            <div class="gb-section-head">
                <h2 class="gb-section-title">
                    <?= $active_cat_label !== '' ? htmlspecialchars($active_cat_label) : ($featured_post ? 'All Articles' : 'Published Articles') ?>
                </h2>
                <span class="gb-section-count" id="visiblePostCount">
                    <?= count($filtered) ?> <?= count($filtered) === 1 ? 'Article' : 'Articles' ?>
                </span>
            </div>

            <div class="gb-grid" id="publicBlogGrid">
                <?php foreach ($page_posts as $post):
                    $p_url     = gfx_blog_url($post['slug']);
                    $p_img     = gfx_blog_image_url($post['image'] ?? '');
                    $p_alt     = !empty($post['image_alt']) ? $post['image_alt'] : $post['title'];
                    $p_initial = strtoupper(mb_substr($post['author_clean'], 0, 1));
                ?>
                <article class="gb-card" data-search="<?= htmlspecialchars(strtolower($post['title'] . ' ' . $post['excerpt_clean'] . ' ' . ($post['category'] ?? ''))) ?>">
                    <a href="<?= htmlspecialchars($p_url) ?>" class="gb-card-media" aria-label="<?= htmlspecialchars($post['title']) ?>">
                        <?php if ($p_img !== ''): ?>
                            <img src="<?= htmlspecialchars($p_img) ?>" alt="<?= htmlspecialchars($p_alt) ?>" loading="lazy">
                        <?php else: ?>
                            <div class="gb-media-fallback">
                                <i class="far fa-newspaper"></i>
                                <span><?= htmlspecialchars($post['category'] ?: 'Article') ?></span>
                            </div>
                        <?php endif; ?>
                        <span class="gb-card-cat"><?= htmlspecialchars($post['category'] ?: 'General') ?></span>
                    </a>

                    <div class="gb-card-body">
                        <div class="gb-card-meta-top">
                            <span><?= date('M j, Y', $post['date_ts']) ?></span>
                            <span class="gb-meta-dot" aria-hidden="true"></span>
                            <span><?= $post['read_mins'] ?> min read</span>
                        </div>
                        <h3><a href="<?= htmlspecialchars($p_url) ?>"><?= htmlspecialchars($post['title']) ?></a></h3>
                        <p class="gb-card-excerpt"><?= htmlspecialchars($post['excerpt_clean']) ?></p>
                    </div>

                    <div class="gb-card-footer">
                        <div class="gb-author-mini">
                            <span class="gb-avatar" aria-hidden="true"><?= htmlspecialchars($p_initial) ?></span>
                            <span><?= htmlspecialchars($post['author_clean']) ?></span>
                        </div>
                        <a href="<?= htmlspecialchars($p_url) ?>" class="gb-card-link">
                            Read <i class="fas fa-arrow-right"></i>
                        </a>
                    </div>
                </article>
                <?php endforeach; ?>
            </div>

            <!-- Live Search Empty Helper -->
            <div id="liveSearchEmpty" class="gb-empty" style="display:none; margin-top:24px;">
                <div class="gb-empty-icon"><i class="fas fa-search"></i></div>
                <h3>No matching articles on this page</h3>
                <p>Press Enter to search across all published articles, or clear your search.</p>
            </div>

            <!-- SEO-Crawlable Pagination -->
            <?php if ($total_pages > 1):
                $base_params = [];
                if ($active_cat_slug !== '') $base_params['category'] = $active_cat_slug;
                if ($active_tag_slug !== '') $base_params['tag'] = $active_tag_slug;
                if ($search_query !== '')    $base_params['q'] = $search_query;
            ?>
            <nav class="gb-pagination" aria-label="Blog pagination">
                <a href="<?= htmlspecialchars(gfx_blogs_index_url(array_merge($base_params, ['page' => max(1, $current_page - 1)]))) ?>"
                   class="gb-page-link <?= $current_page <= 1 ? 'disabled' : '' ?>"
                   rel="prev" aria-label="Previous page">
                    <i class="fas fa-chevron-left"></i>
                </a>

                <?php for ($p = 1; $p <= $total_pages; $p++): ?>
                    <a href="<?= htmlspecialchars(gfx_blogs_index_url(array_merge($base_params, ['page' => $p]))) ?>"
                       class="gb-page-link <?= $p === $current_page ? 'active' : '' ?>"
                       <?= $p === $current_page ? 'aria-current="page"' : '' ?>>
                        <?= $p ?>
                    </a>
                <?php endfor; ?>

                <a href="<?= htmlspecialchars(gfx_blogs_index_url(array_merge($base_params, ['page' => min($total_pages, $current_page + 1)]))) ?>"
                   class="gb-page-link <?= $current_page >= $total_pages ? 'disabled' : '' ?>"
                   rel="next" aria-label="Next page">
                    <i class="fas fa-chevron-right"></i>
                </a>
            </nav>
            <?php endif; ?>

        <?php elseif (!$featured_post): ?>
            <div class="gb-empty">
                <div class="gb-empty-icon"><i class="far fa-newspaper"></i></div>
                <h3><?= $is_unfiltered ? 'Articles coming soon' : 'No articles found' ?></h3>
                <p><?= $is_unfiltered
                    ? 'We are preparing fresh guides on design, software engineering, and digital growth.'
                    : 'Try another keyword or browse all published articles.' ?></p>
                <?php if (!$is_unfiltered): ?>
                    <a href="<?= htmlspecialchars(gfx_blogs_index_url()) ?>" class="gb-read-btn">
                        View All Articles
                    </a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

    </div>
</main>

<!-- ── Clean CTA Band ────────────────────────────────────────────────────── -->
<section class="gb-cta">
    <div class="container">
        <div class="gb-cta-inner">
            <h2>Have a project in mind? Let&rsquo;s <span>build it right.</span></h2>
            <p>From brand identity and high-converting websites to custom software and AI automation, our team is ready to help.</p>
            <a href="#" data-bs-toggle="modal" data-bs-target="#projectRequestModal" class="gb-cta-btn">
                <i class="fas fa-star"></i> Request a Project
            </a>
        </div>
    </div>
</section>

<script>
(function() {
    const searchInput = document.getElementById('publicBlogSearch');
    const grid = document.getElementById('publicBlogGrid');
    if (!searchInput || !grid) return;

    searchInput.addEventListener('input', function() {
        const q = this.value.trim().toLowerCase();
        const cards = grid.querySelectorAll('.gb-card');
        let shown = 0;
        cards.forEach(card => {
            const match = q === '' || (card.dataset.search || '').includes(q);
            card.style.display = match ? '' : 'none';
            if (match) shown++;
        });
        const emptyEl = document.getElementById('liveSearchEmpty');
        if (emptyEl) {
            emptyEl.style.display = (cards.length > 0 && shown === 0) ? 'block' : 'none';
        }
    });
})();
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>
