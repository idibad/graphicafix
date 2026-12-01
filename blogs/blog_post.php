<?php
require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/blog_helper.php';

ensure_blog_schema($conn);

$slug = isset($_GET['slug']) ? trim((string)$_GET['slug']) : '';
if ($slug === '') {
    header('Location: ' . gfx_blogs_index_url(), true, 301);
    exit;
}

// Canonical 301 redirect from legacy URLs (/blog_post?slug=... or /blogs/<slug>) to /blog/<slug>
$req_uri = (string)($_SERVER['REQUEST_URI'] ?? '');
$is_legacy_query = (strpos($req_uri, 'blog_post') !== false) || (!empty($_GET['canonical_redirect']));
if ($is_legacy_query && $slug !== '') {
    header('Location: ' . gfx_blog_url($slug), true, 301);
    exit;
}

$blog = null;
if ($conn) {
    $stmt = $conn->prepare("
        SELECT b.*, COALESCE(NULLIF(TRIM(b.author_name), ''), u.name) AS resolved_author_name
        FROM blogs b
        LEFT JOIN users u ON u.user_id = b.author_id
        WHERE b.slug = ? AND b.status = 'published'
        LIMIT 1
    ");
    if ($stmt) {
        $stmt->bind_param("s", $slug);
        $stmt->execute();
        $blog = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
}

// ── 404 Handling if Article Not Found ────────────────────────────────────────
if (!$blog) {
    http_response_code(404);
    $page_title       = 'Article Not Found | Graphicafix Blog';
    $meta_description = 'The article you requested could not be found. Browse all published Graphicafix blog posts.';
    $robots_meta      = 'noindex, nofollow';
    $canonical_url    = 'https://graphicafix.com/blogs';

    include __DIR__ . '/../templates/header.php';
    ?>
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/blogs.css?v=<?= time() ?>">
    <main class="gb-main" style="padding-top:148px;">
        <div class="container" style="max-width:680px;">
            <div class="gb-empty">
                <div class="gb-empty-icon"><i class="far fa-compass"></i></div>
                <h3>Article not found</h3>
                <p>This blog post may have been moved, renamed, or unpublished.</p>
                <a href="<?= htmlspecialchars(gfx_blogs_index_url()) ?>" class="gb-read-btn">
                    <i class="fas fa-arrow-left"></i> Back to All Articles
                </a>
            </div>
        </div>
    </main>
    <?php
    include __DIR__ . '/../templates/footer.php';
    exit;
}

// ── Increment Views Safely ───────────────────────────────────────────────────
if ($conn) {
    $v_stmt = $conn->prepare("UPDATE blogs SET views = COALESCE(views, 0) + 1 WHERE id = ?");
    if ($v_stmt) {
        $v_stmt->bind_param("i", $blog['id']);
        $v_stmt->execute();
        $v_stmt->close();
        $blog['views'] = intval($blog['views'] ?? 0) + 1;
    }
}

// ── Prepare Display & SEO Variables (BEFORE header.php) ─────────────────────
$author_name   = trim((string)($blog['resolved_author_name'] ?? '')) ?: 'Graphicafix Team';
$author_init   = strtoupper(mb_substr($author_name, 0, 1));
$category      = trim((string)($blog['category'] ?? '')) ?: 'General';
$cat_slug      = gfx_blog_slugify($category);
$content_html  = gfx_blog_sanitize_html((string)($blog['content'] ?? ''));
$excerpt_clean = gfx_blog_excerpt($blog['excerpt'] ?? '', $content_html, 160);
$read_mins     = !empty($blog['reading_time']) ? intval($blog['reading_time']) : gfx_blog_reading_time($content_html);
$tags_list     = gfx_blog_parse_tags($blog['tags'] ?? '');
$word_count    = str_word_count(strip_tags($content_html));

$pub_raw       = !empty($blog['published_at']) ? $blog['published_at'] : $blog['created_at'];
$mod_raw       = !empty($blog['updated_at']) ? $blog['updated_at'] : $pub_raw;
$pub_ts        = strtotime((string)$pub_raw) ?: time();
$mod_ts        = strtotime((string)$mod_raw) ?: $pub_ts;
$pub_iso       = date('c', $pub_ts);
$mod_iso       = date('c', $mod_ts);

$cover_url     = gfx_blog_image_url($blog['image'] ?? '');
$cover_abs     = gfx_blog_image_url($blog['image'] ?? '', true);
$cover_alt     = trim((string)($blog['image_alt'] ?? '')) ?: $blog['title'];

$canonical_url = gfx_blog_canonical_url($blog['slug']);
$share_url     = $canonical_url;

$page_title       = !empty($blog['meta_title']) ? trim($blog['meta_title']) : ($blog['title'] . ' | Graphicafix Blog');
$meta_description = !empty($blog['meta_description']) ? trim($blog['meta_description']) : $excerpt_clean;
$meta_keywords    = !empty($blog['meta_keywords'])
    ? trim($blog['meta_keywords'])
    : implode(', ', array_filter(array_merge([$category], $tags_list, ['Graphicafix'])));

$og_type          = 'article';
$og_title         = $page_title;
$og_description   = $meta_description;
$og_url           = $canonical_url;
if ($cover_abs !== '') {
    $og_image = $cover_abs;
}

$article_meta = [
    'published_time' => $pub_iso,
    'modified_time'  => $mod_iso,
    'section'        => $category,
    'author'         => $author_name,
    'tags'           => $tags_list,
];

// 3-level SEO BreadcrumbList JSON-LD
$custom_breadcrumb_json = json_encode([
    '@type'           => 'BreadcrumbList',
    '@id'             => $canonical_url . '#breadcrumb',
    'itemListElement' => [
        [
            '@type'    => 'ListItem',
            'position' => 1,
            'name'     => 'Home',
            'item'     => 'https://graphicafix.com/',
        ],
        [
            '@type'    => 'ListItem',
            'position' => 2,
            'name'     => 'Blogs',
            'item'     => 'https://graphicafix.com/blogs',
        ],
        [
            '@type'    => 'ListItem',
            'position' => 3,
            'name'     => $blog['title'],
            'item'     => $canonical_url,
        ],
    ],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

// BlogPosting Schema.org JSON-LD
$blog_posting_schema = [
    '@type'            => 'BlogPosting',
    '@id'              => $canonical_url . '#article',
    'headline'         => $blog['title'],
    'description'      => $meta_description,
    'url'              => $canonical_url,
    'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $canonical_url],
    'datePublished'    => $pub_iso,
    'dateModified'     => $mod_iso,
    'articleSection'   => $category,
    'wordCount'        => $word_count,
    'author'           => [
        '@type' => 'Person',
        'name'  => $author_name,
    ],
    'publisher'        => [
        '@id' => 'https://graphicafix.com/#organization',
    ],
];
if ($cover_abs !== '') {
    $blog_posting_schema['image'] = [$cover_abs];
}
if (!empty($tags_list)) {
    $blog_posting_schema['keywords'] = implode(', ', $tags_list);
}
$extra_schema_json = json_encode($blog_posting_schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

// ── Fetch Prev / Next & Related Articles ─────────────────────────────────────
$prev_post = null;
$next_post = null;
$related   = [];

if ($conn) {
    $prev_stmt = $conn->prepare("
        SELECT title, slug FROM blogs
        WHERE status = 'published' AND id != ?
          AND COALESCE(published_at, created_at) <= ?
        ORDER BY COALESCE(published_at, created_at) DESC, id DESC
        LIMIT 1
    ");
    if ($prev_stmt) {
        $prev_stmt->bind_param("is", $blog['id'], $pub_raw);
        $prev_stmt->execute();
        $prev_post = $prev_stmt->get_result()->fetch_assoc();
        $prev_stmt->close();
    }

    $next_stmt = $conn->prepare("
        SELECT title, slug FROM blogs
        WHERE status = 'published' AND id != ?
          AND COALESCE(published_at, created_at) > ?
        ORDER BY COALESCE(published_at, created_at) ASC, id ASC
        LIMIT 1
    ");
    if ($next_stmt) {
        $next_stmt->bind_param("is", $blog['id'], $pub_raw);
        $next_stmt->execute();
        $next_post = $next_stmt->get_result()->fetch_assoc();
        $next_stmt->close();
    }

    $rel_stmt = $conn->prepare("
        SELECT b.id, b.title, b.slug, b.category, b.excerpt, b.content, b.image, b.image_alt, b.reading_time, b.published_at, b.created_at,
               COALESCE(NULLIF(TRIM(b.author_name), ''), u.name) AS resolved_author_name
        FROM blogs b
        LEFT JOIN users u ON u.user_id = b.author_id
        WHERE b.status = 'published' AND b.id != ?
        ORDER BY (b.category = ?) DESC, COALESCE(b.published_at, b.created_at) DESC
        LIMIT 3
    ");
    if ($rel_stmt) {
        $rel_stmt->bind_param("is", $blog['id'], $category);
        $rel_stmt->execute();
        $rel_res = $rel_stmt->get_result();
        while ($row = $rel_res->fetch_assoc()) {
            $related[] = $row;
        }
        $rel_stmt->close();
    }
}

include __DIR__ . '/../templates/header.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>assets/css/blogs.css?v=<?= time() ?>">

<!-- Subtle Top Reading Progress Bar -->
<div class="gb-read-progress" id="gbReadProgress" aria-hidden="true"></div>

<!-- ── Clean Editorial Article Header ────────────────────────────────────── -->
<header class="gb-article-header">
    <div class="container">
        <div class="gb-article-head-wrap">
            <nav class="gb-breadcrumb" aria-label="Breadcrumb">
                <a href="<?= BASE_URL ?>">Home</a>
                <span class="sep" aria-hidden="true">/</span>
                <a href="<?= htmlspecialchars(gfx_blogs_index_url()) ?>">Blogs</a>
                <span class="sep" aria-hidden="true">/</span>
                <a href="<?= htmlspecialchars(gfx_blogs_index_url(['category' => $cat_slug])) ?>" class="current">
                    <?= htmlspecialchars($category) ?>
                </a>
            </nav>

            <a href="<?= htmlspecialchars(gfx_blogs_index_url(['category' => $cat_slug])) ?>" class="gb-badge-cat">
                <?= htmlspecialchars($category) ?>
            </a>

            <h1 class="gb-article-title"><?= htmlspecialchars($blog['title']) ?></h1>

            <?php if (!empty($blog['excerpt'])): ?>
                <p class="gb-article-lead"><?= htmlspecialchars($blog['excerpt']) ?></p>
            <?php endif; ?>

            <div class="gb-article-meta-bar">
                <div class="gb-author-block">
                    <span class="gb-avatar" aria-hidden="true"><?= htmlspecialchars($author_init) ?></span>
                    <div>
                        <div class="gb-author-name"><?= htmlspecialchars($author_name) ?></div>
                        <div class="gb-author-sub">
                            <time datetime="<?= htmlspecialchars($pub_iso) ?>"><?= date('F j, Y', $pub_ts) ?></time>
                        </div>
                    </div>
                </div>

                <div class="gb-meta-strip">
                    <span><i class="far fa-clock"></i> <?= $read_mins ?> min read</span>
                    <span class="gb-meta-dot" aria-hidden="true"></span>
                    <span><i class="far fa-eye"></i> <?= number_format(intval($blog['views'] ?? 0)) ?> views</span>
                </div>
            </div>
        </div>

        <?php if ($cover_url !== ''): ?>
        <div class="gb-cover-wrap">
            <figure class="gb-cover-figure">
                <img src="<?= htmlspecialchars($cover_url) ?>" alt="<?= htmlspecialchars($cover_alt) ?>">
            </figure>
        </div>
        <?php endif; ?>
    </div>
</header>

<!-- ── Article Body & Optional Sticky TOC ────────────────────────────────── -->
<section class="gb-article-section">
    <div class="container">
        <div class="gb-article-grid" id="gbArticleGrid">

            <!-- Main Reading Column -->
            <div>
                <article class="gb-prose" id="gbArticleBody">
                    <?= $content_html ?>
                </article>

                <!-- Tags & Share -->
                <div class="gb-article-footer">
                    <div class="gb-tags-list">
                        <a href="<?= htmlspecialchars(gfx_blogs_index_url(['category' => $cat_slug])) ?>" class="gb-tag-pill">
                            <?= htmlspecialchars($category) ?>
                        </a>
                        <?php foreach ($tags_list as $tag): ?>
                            <a href="<?= htmlspecialchars(gfx_blogs_index_url(['tag' => gfx_blog_slugify($tag)])) ?>" class="gb-tag-pill">
                                #<?= htmlspecialchars($tag) ?>
                            </a>
                        <?php endforeach; ?>
                    </div>

                    <div class="gb-share-group">
                        <span class="gb-share-label">Share</span>
                        <a class="gb-share-btn"
                           href="https://www.linkedin.com/sharing/share-offsite/?url=<?= urlencode($share_url) ?>"
                           target="_blank" rel="noopener noreferrer" title="Share on LinkedIn" aria-label="Share on LinkedIn">
                            <i class="fab fa-linkedin-in"></i>
                        </a>
                        <a class="gb-share-btn"
                           href="https://twitter.com/intent/tweet?url=<?= urlencode($share_url) ?>&amp;text=<?= urlencode($blog['title']) ?>"
                           target="_blank" rel="noopener noreferrer" title="Share on X" aria-label="Share on X">
                            <i class="fab fa-twitter"></i>
                        </a>
                        <a class="gb-share-btn"
                           href="https://www.facebook.com/sharer/sharer.php?u=<?= urlencode($share_url) ?>"
                           target="_blank" rel="noopener noreferrer" title="Share on Facebook" aria-label="Share on Facebook">
                            <i class="fab fa-facebook-f"></i>
                        </a>
                        <a class="gb-share-btn"
                           href="https://wa.me/?text=<?= urlencode($blog['title'] . ' — ' . $share_url) ?>"
                           target="_blank" rel="noopener noreferrer" title="Share on WhatsApp" aria-label="Share on WhatsApp">
                            <i class="fab fa-whatsapp"></i>
                        </a>
                        <button type="button" class="gb-share-btn" id="copyArticleLinkBtn" title="Copy article link" aria-label="Copy article link">
                            <i class="fas fa-link"></i>
                        </button>
                    </div>
                </div>

                <!-- Author Card -->
                <div class="gb-author-card">
                    <span class="gb-avatar" aria-hidden="true"><?= htmlspecialchars($author_init) ?></span>
                    <div>
                        <h4><?= htmlspecialchars($author_name) ?></h4>
                        <div class="gb-author-role">Graphicafix Editorial Team</div>
                        <p class="gb-author-bio">We share practical lessons from real branding, web engineering, software development, digital marketing, and AI automation projects built at Graphicafix.</p>
                    </div>
                </div>

                <!-- Previous / Next Navigation -->
                <?php if ($prev_post || $next_post): ?>
                <nav class="gb-post-nav" aria-label="Article navigation">
                    <?php if ($prev_post): ?>
                        <a href="<?= htmlspecialchars(gfx_blog_url($prev_post['slug'])) ?>" class="gb-nav-card prev">
                            <span class="gb-nav-dir"><i class="fas fa-arrow-left me-1"></i> Previous Article</span>
                            <span class="gb-nav-title"><?= htmlspecialchars($prev_post['title']) ?></span>
                        </a>
                    <?php else: ?>
                        <div></div>
                    <?php endif; ?>

                    <?php if ($next_post): ?>
                        <a href="<?= htmlspecialchars(gfx_blog_url($next_post['slug'])) ?>" class="gb-nav-card next">
                            <span class="gb-nav-dir">Next Article <i class="fas fa-arrow-right ms-1"></i></span>
                            <span class="gb-nav-title"><?= htmlspecialchars($next_post['title']) ?></span>
                        </a>
                    <?php endif; ?>
                </nav>
                <?php endif; ?>
            </div>

            <!-- Minimalist Sticky TOC Rail (Auto-hidden if article has < 2 headings) -->
            <aside class="gb-toc-rail" id="gbTocRail" aria-label="Table of contents">
                <div class="gb-toc-box" id="gbTocBox">
                    <div class="gb-toc-title">On this page</div>
                    <ul class="gb-toc-list" id="gbTocList"></ul>
                </div>

                <div class="gb-toc-cta">
                    <h4>Need help with your brand or product?</h4>
                    <p>Let our design and engineering team turn your ideas into a fast, polished digital product.</p>
                    <a href="#" data-bs-toggle="modal" data-bs-target="#projectRequestModal">
                        <i class="fas fa-star"></i> Request a Project
                    </a>
                </div>
            </aside>

        </div>
    </div>
</section>

<!-- ── Related Articles ──────────────────────────────────────────────────── -->
<?php if (!empty($related)): ?>
<section class="gb-related-section" aria-label="Related articles">
    <div class="container">
        <div class="gb-section-head">
            <h2 class="gb-section-title">Continue Reading</h2>
            <a href="<?= htmlspecialchars(gfx_blogs_index_url()) ?>" class="gb-card-link">
                All Articles <i class="fas fa-arrow-right"></i>
            </a>
        </div>

        <div class="gb-grid">
            <?php foreach ($related as $rel):
                $r_url     = gfx_blog_url($rel['slug']);
                $r_img     = gfx_blog_image_url($rel['image'] ?? '');
                $r_alt     = !empty($rel['image_alt']) ? $rel['image_alt'] : $rel['title'];
                $r_author  = trim((string)($rel['resolved_author_name'] ?? '')) ?: 'Graphicafix Team';
                $r_init    = strtoupper(mb_substr($r_author, 0, 1));
                $r_mins    = !empty($rel['reading_time']) ? intval($rel['reading_time']) : gfx_blog_reading_time((string)($rel['content'] ?? ''));
                $r_excerpt = gfx_blog_excerpt($rel['excerpt'] ?? '', (string)($rel['content'] ?? ''), 125);
                $r_date    = strtotime((string)(!empty($rel['published_at']) ? $rel['published_at'] : $rel['created_at'])) ?: time();
            ?>
            <article class="gb-card">
                <a href="<?= htmlspecialchars($r_url) ?>" class="gb-card-media" aria-label="<?= htmlspecialchars($rel['title']) ?>">
                    <?php if ($r_img !== ''): ?>
                        <img src="<?= htmlspecialchars($r_img) ?>" alt="<?= htmlspecialchars($r_alt) ?>" loading="lazy">
                    <?php else: ?>
                        <div class="gb-media-fallback">
                            <i class="far fa-newspaper"></i>
                            <span><?= htmlspecialchars($rel['category'] ?: 'Article') ?></span>
                        </div>
                    <?php endif; ?>
                    <span class="gb-card-cat"><?= htmlspecialchars($rel['category'] ?: 'General') ?></span>
                </a>
                <div class="gb-card-body">
                    <div class="gb-card-meta-top">
                        <span><?= date('M j, Y', $r_date) ?></span>
                        <span class="gb-meta-dot" aria-hidden="true"></span>
                        <span><?= $r_mins ?> min read</span>
                    </div>
                    <h3><a href="<?= htmlspecialchars($r_url) ?>"><?= htmlspecialchars($rel['title']) ?></a></h3>
                    <p class="gb-card-excerpt"><?= htmlspecialchars($r_excerpt) ?></p>
                </div>
                <div class="gb-card-footer">
                    <div class="gb-author-mini">
                        <span class="gb-avatar" aria-hidden="true"><?= htmlspecialchars($r_init) ?></span>
                        <span><?= htmlspecialchars($r_author) ?></span>
                    </div>
                    <a href="<?= htmlspecialchars($r_url) ?>" class="gb-card-link">
                        Read <i class="fas fa-arrow-right"></i>
                    </a>
                </div>
            </article>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<script>
(function() {
    // ── Reading Progress Bar ────────────────────────────────────────────────
    const progressEl = document.getElementById('gbReadProgress');
    const bodyEl     = document.getElementById('gbArticleBody');
    if (progressEl && bodyEl) {
        window.addEventListener('scroll', function() {
            const top    = bodyEl.getBoundingClientRect().top + window.scrollY - 120;
            const height = Math.max(1, bodyEl.offsetHeight - window.innerHeight * 0.45);
            const pct    = Math.min(100, Math.max(0, ((window.scrollY - top) / height) * 100));
            progressEl.style.width = pct + '%';
        }, { passive: true });
    }

    // ── Auto Table of Contents from H2 / H3 Headings ────────────────────────
    const tocList = document.getElementById('gbTocList');
    const tocRail = document.getElementById('gbTocRail');
    const gridEl  = document.getElementById('gbArticleGrid');

    if (bodyEl && tocList && tocRail && gridEl) {
        const headings = Array.from(bodyEl.querySelectorAll('h2, h3')).filter(h => h.textContent.trim().length > 0);
        if (headings.length < 2) {
            tocRail.style.display = 'none';
            gridEl.classList.add('no-toc');
        } else {
            const usedIds = {};
            const tocLinks = [];
            headings.forEach((h, idx) => {
                let id = h.id || h.textContent.toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || ('section-' + (idx + 1));
                if (usedIds[id]) {
                    usedIds[id]++;
                    id = id + '-' + usedIds[id];
                } else {
                    usedIds[id] = 1;
                }
                h.id = id;

                const li = document.createElement('li');
                const a  = document.createElement('a');
                a.href = '#' + id;
                a.textContent = h.textContent.trim();
                if (h.tagName.toLowerCase() === 'h3') a.classList.add('is-h3');
                li.appendChild(a);
                tocList.appendChild(li);
                tocLinks.push({ id, el: h, link: a });
            });

            // Highlight active section on scroll
            const onScrollToc = () => {
                let current = tocLinks[0];
                const scrollPos = window.scrollY + 130;
                for (const item of tocLinks) {
                    if (item.el.offsetTop <= scrollPos) {
                        current = item;
                    }
                }
                tocLinks.forEach(i => i.link.classList.toggle('active', i === current));
            };
            window.addEventListener('scroll', onScrollToc, { passive: true });
            onScrollToc();
        }
    }

    // ── Copy Article Link Button ────────────────────────────────────────────
    const copyBtn = document.getElementById('copyArticleLinkBtn');
    if (copyBtn) {
        copyBtn.addEventListener('click', function() {
            const url = window.location.href;
            const done = () => {
                const orig = copyBtn.innerHTML;
                copyBtn.innerHTML = '<i class="fas fa-check"></i>';
                copyBtn.title = 'Link copied!';
                setTimeout(() => {
                    copyBtn.innerHTML = orig;
                    copyBtn.title = 'Copy article link';
                }, 1800);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(url).then(done).catch(() => {});
            } else {
                const ta = document.createElement('textarea');
                ta.value = url;
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                document.body.removeChild(ta);
                done();
            }
        });
    }
})();
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>
