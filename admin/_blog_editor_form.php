<?php
/**
 * admin/_blog_editor_form.php
 * Shared accessible Blog Writing & Editing Studio UI.
 * Expected variables from caller (create_blog.php / edit_blog.php):
 *   $is_edit      (bool)
 *   $blog         (array)
 *   $categories   (array)
 *   $csrf_token   (string)
 *   $error        (string)
 *   $success      (string)
 */

$form_title       = (string)($blog['title'] ?? '');
$form_slug        = (string)($blog['slug'] ?? '');
$form_category    = (string)($blog['category'] ?? ($categories[0] ?? 'Branding'));
$form_excerpt     = (string)($blog['excerpt'] ?? '');
$form_content     = (string)($blog['content'] ?? '');
$form_status      = (string)($blog['status'] ?? 'draft');
$form_image       = (string)($blog['image'] ?? '');
$form_image_alt   = (string)($blog['image_alt'] ?? '');
$form_meta_title  = (string)($blog['meta_title'] ?? '');
$form_meta_desc   = (string)($blog['meta_description'] ?? '');
$form_meta_keys   = (string)($blog['meta_keywords'] ?? '');
$form_tags        = (string)($blog['tags'] ?? '');
$form_author_id   = intval($blog['author_id'] ?? ($user_id ?? 0));
$form_author_name = (string)($blog['author_name'] ?? '');
$form_is_featured = !empty($blog['is_featured']);
$author_options   = is_array($author_options ?? null) ? $author_options : [];
$cover_preview    = gfx_blog_image_url($form_image);
$live_article_url = ($is_edit && $form_slug !== '') ? gfx_blog_url($form_slug) : '';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>assets/css/blog_admin.css?v=<?= time() ?>">

<div class="height-100">
    <div class="bl-wrap">

        <form method="POST" enctype="multipart/form-data" id="blogStudioForm" novalidate>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
            <input type="hidden" name="remove_cover_image" id="removeCoverFlag" value="0">

            <!-- Sticky Studio Top Bar -->
            <div class="bl-studio-bar" role="region" aria-label="Blog editor toolbar">
                <div class="bl-studio-bar-left">
                    <a href="manage_blogs.php" class="bl-back-link">
                        <i class="fas fa-arrow-left"></i> <span>All Blogs</span>
                    </a>
                    <span class="bl-bar-divider" aria-hidden="true"></span>
                    <div class="bl-studio-meta" aria-live="polite">
                        <span id="wordCountDisplay">0 words</span>
                        <span>&middot;</span>
                        <span id="readTimeDisplay">1 min read</span>
                    </div>
                </div>

                <div class="bl-studio-bar-right">
                    <?php if ($is_edit && $form_status === 'published' && $live_article_url !== ''): ?>
                        <a href="<?= htmlspecialchars($live_article_url) ?>" target="_blank" rel="noopener noreferrer" class="bl-btn bl-btn-outline bl-btn-sm">
                            <i class="fas fa-external-link-alt"></i> View Live
                        </a>
                    <?php endif; ?>
                    <button type="button" class="bl-btn bl-btn-outline bl-btn-sm" onclick="switchEditorMode('preview')">
                        <i class="far fa-eye"></i> Preview
                    </button>
                    <button type="submit" name="submit_mode" value="draft" class="bl-btn bl-btn-outline bl-btn-sm" onclick="prepareFormSubmit('draft')">
                        <i class="far fa-save"></i> Save Draft
                    </button>
                    <button type="submit" name="submit_mode" value="publish" class="bl-btn bl-btn-primary bl-btn-sm" onclick="prepareFormSubmit('published')">
                        <i class="fas fa-paper-plane"></i> <?= ($is_edit && $form_status === 'published') ? 'Update Live' : 'Publish' ?>
                    </button>
                </div>
            </div>

            <?php if (!empty($error)): ?>
                <div class="bl-alert bl-alert-error" role="alert">
                    <span><i class="fas fa-exclamation-circle me-2"></i><?= htmlspecialchars($error) ?></span>
                </div>
            <?php endif; ?>

            <?php if (!empty($success)): ?>
                <div class="bl-alert bl-alert-success" role="status" aria-live="polite">
                    <span><i class="fas fa-check-circle me-2"></i><?= htmlspecialchars($success) ?></span>
                    <?php if ($live_article_url !== '' && $form_status === 'published'): ?>
                        <a href="<?= htmlspecialchars($live_article_url) ?>" target="_blank" rel="noopener noreferrer" class="bl-btn bl-btn-sm bl-btn-outline">
                            Open Article &rarr;
                        </a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <!-- 2-Column Writing Layout -->
            <div class="bl-editor-layout">

                <!-- ── LEFT: Distraction-Free Writing Canvas ── -->
                <div class="bl-canvas-card">

                    <div class="bl-field" style="margin-bottom:0;">
                        <label for="blogTitle" class="visually-hidden">Article Title (Required)</label>
                        <input type="text"
                               id="blogTitle"
                               name="title"
                               class="bl-title-input"
                               placeholder="Write a clear, compelling article title..."
                               value="<?= htmlspecialchars($form_title) ?>"
                               required
                               autocomplete="off">
                    </div>

                    <!-- Inline SEO Permalink -->
                    <div class="bl-permalink-row">
                        <i class="fas fa-link" style="color:var(--bl-text-muted); font-size:12px;" aria-hidden="true"></i>
                        <label for="blogSlug" class="bl-permalink-prefix" style="margin:0;">https://graphicafix.com/blog/</label>
                        <input type="text"
                               id="blogSlug"
                               name="slug"
                               class="bl-permalink-input"
                               placeholder="seo-friendly-url-slug"
                               value="<?= htmlspecialchars($form_slug) ?>"
                               aria-label="SEO URL Slug"
                               autocomplete="off">
                        <button type="button" class="bl-permalink-btn" id="regenSlugBtn" title="Regenerate slug from title">
                            <i class="fas fa-sync-alt"></i> Sync
                        </button>
                    </div>

                    <!-- Editor Header: Visual / HTML Code / Preview + Quick Insert Image -->
                    <div class="bl-editor-head">
                        <div class="bl-seg-group" role="tablist" aria-label="Editor view mode">
                            <button type="button" role="tab" aria-selected="true" class="bl-seg active" id="tabVisual" onclick="switchEditorMode('visual')">
                                <i class="fas fa-paragraph me-1"></i> Visual
                            </button>
                            <button type="button" role="tab" aria-selected="false" class="bl-seg" id="tabHtml" onclick="switchEditorMode('html')">
                                <i class="fas fa-code me-1"></i> HTML
                            </button>
                            <button type="button" role="tab" aria-selected="false" class="bl-seg" id="tabPreview" onclick="switchEditorMode('preview')">
                                <i class="far fa-eye me-1"></i> Preview
                            </button>
                        </div>

                        <div class="bl-editor-head-actions">
                            <button type="button" class="bl-btn bl-btn-outline bl-btn-sm" id="insertImageBtn" onclick="openImageModal()">
                                <i class="far fa-image" style="color:var(--bl-primary);"></i> Insert Image
                            </button>
                            <button type="button" class="bl-btn bl-btn-ghost bl-btn-sm" onclick="insertDividerBlock()" title="Insert horizontal divider">
                                <i class="fas fa-minus"></i> Divider
                            </button>
                        </div>
                    </div>

                    <!-- Mode 1: Visual Rich Text Editor (Quill) -->
                    <div id="paneVisual" role="tabpanel" aria-labelledby="tabVisual">
                        <div class="bl-quill-shell" id="quillDropZone">
                            <div id="blogQuillEditor"></div>
                        </div>
                    </div>

                    <!-- Mode 2: Direct HTML Editor -->
                    <div id="paneHtml" role="tabpanel" aria-labelledby="tabHtml" style="display:none;">
                        <div class="bl-html-shell">
                            <div class="bl-html-toolbar">
                                <div class="bl-html-snippets">
                                    <button type="button" class="bl-html-chip" onclick="openImageModal()">+ Image</button>
                                    <button type="button" class="bl-html-chip" onclick="insertHtmlSnippet('<h2>Section Heading</h2>\n')">+ H2</button>
                                    <button type="button" class="bl-html-chip" onclick="insertHtmlSnippet('<h3>Subheading</h3>\n')">+ H3</button>
                                    <button type="button" class="bl-html-chip" onclick="insertHtmlSnippet('<blockquote><p>Key takeaway or quote here.</p></blockquote>\n')">+ Quote</button>
                                    <button type="button" class="bl-html-chip" onclick="insertHtmlSnippet('<ul>\n  <li>First point</li>\n  <li>Second point</li>\n</ul>\n')">+ List</button>
                                    <button type="button" class="bl-html-chip" onclick="insertHtmlSnippet('<hr>\n')">+ Divider</button>
                                </div>
                                <button type="button" class="bl-html-chip" onclick="formatHtmlSource()" title="Prettify HTML indentation">
                                    <i class="fas fa-magic me-1"></i> Format HTML
                                </button>
                            </div>
                            <label for="blogHtmlTextarea" class="visually-hidden">Article HTML Source</label>
                            <textarea id="blogHtmlTextarea" class="bl-html-textarea" spellcheck="false" placeholder="<p>Write or paste clean HTML here...</p>"></textarea>
                        </div>
                    </div>

                    <!-- Mode 3: Live Public Preview -->
                    <div id="panePreview" role="tabpanel" aria-labelledby="tabPreview" style="display:none;">
                        <div class="bl-preview-shell">
                            <div class="bl-preview-meta">
                                <span id="prevCategory" class="bl-cat-pill"><?= htmlspecialchars($form_category) ?></span>
                                <span id="prevReadTime">1 min read</span>
                            </div>
                            <h2 id="prevTitle" class="bl-preview-title">Untitled Article</h2>
                            <img id="prevCoverImg" class="bl-preview-cover" src="<?= htmlspecialchars($cover_preview) ?>" alt="" style="<?= $cover_preview ? '' : 'display:none;' ?>">
                            <div id="prevBody" class="bl-preview-body"></div>
                        </div>
                    </div>

                    <!-- Hidden textarea submitted to PHP -->
                    <textarea name="content" id="hiddenContent" style="display:none;" aria-hidden="true"><?= htmlspecialchars($form_content) ?></textarea>

                    <div class="bl-editor-footer-tip">
                        <span><i class="fas fa-lightbulb me-1" style="color:var(--bl-primary);"></i> Tip: Drag &amp; drop or paste images directly into the editor to upload inline images between paragraphs.</span>
                        <span>Shortcut: <kbd>Ctrl</kbd>+<kbd>S</kbd> to save</span>
                    </div>

                    <!-- Short Excerpt -->
                    <div class="bl-field" style="margin-top:22px; padding-top:20px; border-top:1px solid var(--bl-border-subtle);">
                        <label for="blogExcerpt" class="bl-field-label">
                            <span>Short Summary / Excerpt</span>
                            <span id="excerptCount" class="bl-char-count ok">0 / 160</span>
                        </label>
                        <textarea id="blogExcerpt"
                                  name="excerpt"
                                  class="bl-textarea"
                                  rows="3"
                                  placeholder="A clear 1–2 sentence summary displayed on the public blogs listing and used as the fallback SEO description."><?= htmlspecialchars($form_excerpt) ?></textarea>
                    </div>

                </div>

                <!-- ── RIGHT: Settings, Cover Image & SEO Rail ── -->
                <aside class="bl-rail" aria-label="Article settings and SEO">

                    <!-- Publishing Settings -->
                    <div class="bl-rail-card">
                        <h2 class="bl-rail-title"><i class="fas fa-sliders-h"></i> Publishing</h2>

                        <div class="bl-field">
                            <label for="blogStatus" class="bl-field-label">Status</label>
                            <select id="blogStatus" name="status" class="bl-select">
                                <option value="draft" <?= $form_status !== 'published' ? 'selected' : '' ?>>Draft (Hidden from public)</option>
                                <option value="published" <?= $form_status === 'published' ? 'selected' : '' ?>>Published (Live on /blogs)</option>
                            </select>
                        </div>

                        <div class="bl-field">
                            <label for="blogCategory" class="bl-field-label">Category</label>
                            <select id="blogCategory" name="category" class="bl-select">
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?= htmlspecialchars($cat) ?>" <?= ($form_category === $cat) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($cat) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <?php if (!empty($author_options)): ?>
                        <div class="bl-field">
                            <label for="blogAuthorId" class="bl-field-label">Author Account</label>
                            <select id="blogAuthorId" name="author_id" class="bl-select">
                                <?php foreach ($author_options as $ao): ?>
                                    <option value="<?= intval($ao['user_id']) ?>" <?= ($form_author_id === intval($ao['user_id'])) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($ao['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php endif; ?>

                        <div class="bl-field">
                            <label for="blogAuthorName" class="bl-field-label">
                                <span>Public Byline Name</span>
                                <span class="bl-field-hint">Optional override</span>
                            </label>
                            <input type="text"
                                   id="blogAuthorName"
                                   name="author_name"
                                   class="bl-input"
                                   placeholder="e.g. Ibadullah, Shah Jahan Bano, Fatima Hassan, Nihan Iqbal"
                                   value="<?= htmlspecialchars($form_author_name) ?>">
                        </div>

                        <div class="bl-field">
                            <label class="bl-toggle-row" for="blogFeatured">
                                <div class="bl-toggle-text">
                                    <strong>Feature this article</strong>
                                    <span>Highlight at top of /blogs</span>
                                </div>
                                <input type="checkbox" id="blogFeatured" name="is_featured" value="1" <?= $form_is_featured ? 'checked' : '' ?>>
                            </label>
                        </div>
                    </div>

                    <!-- Featured Cover Image -->
                    <div class="bl-rail-card">
                        <h2 class="bl-rail-title"><i class="far fa-image"></i> Featured Cover Image</h2>

                        <div id="coverPreviewBox" class="bl-cover-preview-wrap" style="<?= $cover_preview ? '' : 'display:none;' ?>">
                            <img id="coverPreviewImg" src="<?= htmlspecialchars($cover_preview) ?>" alt="<?= htmlspecialchars($form_image_alt ?: 'Cover preview') ?>">
                        </div>

                        <div class="bl-cover-zone" id="coverDropZone" role="button" tabindex="0" aria-label="Upload featured cover image">
                            <input type="file" id="coverFileInput" name="image" accept="image/jpeg,image/png,image/webp,image/gif" style="display:none;">
                            <i class="fas fa-cloud-upload-alt" style="font-size:20px; color:var(--bl-primary); margin-bottom:6px;"></i>
                            <div style="font-size:13px; font-weight:700; color:var(--bl-text);">
                                <?= $cover_preview ? 'Replace cover image' : 'Upload cover image' ?>
                            </div>
                            <div style="font-size:11.5px; color:var(--bl-text-muted); margin-top:2px;">
                                JPG, PNG or WebP &middot; 1200&times;630 recommended (max 5 MB)
                            </div>
                        </div>

                        <div id="coverRemoveRow" class="bl-cover-actions" style="<?= $cover_preview ? '' : 'display:none;' ?>">
                            <button type="button" class="bl-btn bl-btn-danger-soft bl-btn-sm" style="width:100%;" onclick="removeCoverImage()">
                                <i class="far fa-trash-alt"></i> Remove Cover Image
                            </button>
                        </div>

                        <div class="bl-field" style="margin-top:12px;">
                            <label for="blogImageAlt" class="bl-field-label">
                                <span>Cover Image Alt Text</span>
                                <span class="bl-field-hint">SEO &amp; A11y</span>
                            </label>
                            <input type="text"
                                   id="blogImageAlt"
                                   name="image_alt"
                                   class="bl-input"
                                   placeholder="Describe what's in the cover image"
                                   value="<?= htmlspecialchars($form_image_alt) ?>">
                        </div>
                    </div>

                    <!-- SEO & Search Preview -->
                    <div class="bl-rail-card">
                        <h2 class="bl-rail-title"><i class="fas fa-search"></i> SEO &amp; Metadata</h2>

                        <!-- Live Google SERP Preview -->
                        <div class="bl-serp-box" aria-label="Search engine result preview">
                            <div class="bl-serp-label">Google Search Preview</div>
                            <div class="bl-serp-url" id="serpUrl">https://graphicafix.com/blog/<?= htmlspecialchars($form_slug ?: 'your-article-slug') ?></div>
                            <div class="bl-serp-title" id="serpTitle"><?= htmlspecialchars($form_meta_title ?: ($form_title ? $form_title . ' | Graphicafix Blog' : 'Your Article Title | Graphicafix Blog')) ?></div>
                            <div class="bl-serp-desc" id="serpDesc"><?= htmlspecialchars($form_meta_desc ?: ($form_excerpt ?: 'Write a clear excerpt or meta description to improve search click-through rate.')) ?></div>
                        </div>

                        <div class="bl-field">
                            <label for="blogMetaTitle" class="bl-field-label">
                                <span>SEO Meta Title</span>
                                <span id="metaTitleCount" class="bl-char-count ok">0 / 60</span>
                            </label>
                            <input type="text"
                                   id="blogMetaTitle"
                                   name="meta_title"
                                   class="bl-input"
                                   placeholder="Defaults to article title"
                                   value="<?= htmlspecialchars($form_meta_title) ?>">
                        </div>

                        <div class="bl-field">
                            <label for="blogMetaDesc" class="bl-field-label">
                                <span>SEO Meta Description</span>
                                <span id="metaDescCount" class="bl-char-count ok">0 / 160</span>
                            </label>
                            <textarea id="blogMetaDesc"
                                      name="meta_description"
                                      class="bl-textarea"
                                      rows="2"
                                      placeholder="Defaults to short excerpt"><?= htmlspecialchars($form_meta_desc) ?></textarea>
                        </div>

                        <div class="bl-field">
                            <label for="blogTags" class="bl-field-label">
                                <span>Tags</span>
                                <span class="bl-field-hint">Comma-separated</span>
                            </label>
                            <input type="text"
                                   id="blogTags"
                                   name="tags"
                                   class="bl-input"
                                   placeholder="branding, seo, web design"
                                   value="<?= htmlspecialchars($form_tags) ?>">
                            <div class="bl-tag-chips" id="tagChipsPreview"></div>
                        </div>

                        <div class="bl-field">
                            <label for="blogMetaKeys" class="bl-field-label">
                                <span>Focus Keywords</span>
                                <span class="bl-field-hint">Optional</span>
                            </label>
                            <input type="text"
                                   id="blogMetaKeys"
                                   name="meta_keywords"
                                   class="bl-input"
                                   placeholder="brand identity, logo design guide"
                                   value="<?= htmlspecialchars($form_meta_keys) ?>">
                        </div>
                    </div>

                </aside>
            </div>
        </form>
    </div>
</div>

<!-- ── Accessible Inline Image Insert Modal ── -->
<div class="bl-modal-backdrop" id="imageModalBackdrop" role="dialog" aria-modal="true" aria-labelledby="imageModalTitle" aria-hidden="true">
    <div class="bl-modal">
        <div class="bl-modal-head">
            <h2 id="imageModalTitle"><i class="far fa-image me-2" style="color:var(--bl-primary);"></i>Insert Image into Article</h2>
            <button type="button" class="bl-icon-btn" onclick="closeImageModal()" aria-label="Close modal">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <div class="bl-modal-tabs" role="tablist">
            <button type="button" role="tab" class="bl-modal-tab active" data-mtab="upload" onclick="switchModalTab('upload')">Upload Image</button>
            <button type="button" role="tab" class="bl-modal-tab" data-mtab="library" onclick="switchModalTab('library')">Media Library</button>
            <button type="button" role="tab" class="bl-modal-tab" data-mtab="url" onclick="switchModalTab('url')">From URL</button>
        </div>

        <div class="bl-modal-body">
            <!-- Tab 1: Upload -->
            <div id="mtabUpload">
                <div class="bl-cover-zone" id="inlineDropZone" role="button" tabindex="0" aria-label="Select an image to upload">
                    <input type="file" id="inlineFileInput" accept="image/jpeg,image/png,image/webp,image/gif" style="display:none;">
                    <i class="fas fa-cloud-upload-alt" style="font-size:24px; color:var(--bl-primary); margin-bottom:6px;"></i>
                    <div style="font-size:13.5px; font-weight:700; color:var(--bl-text);" id="inlineUploadLabel">
                        Click to choose or drop an image here
                    </div>
                    <div style="font-size:12px; color:var(--bl-text-muted); margin-top:3px;">
                        Uploaded cleanly to server (JPG, PNG, WebP, GIF &middot; max 5 MB)
                    </div>
                </div>
            </div>

            <!-- Tab 2: Media Library -->
            <div id="mtabLibrary" style="display:none;">
                <div id="mediaLibraryGrid" class="bl-media-grid"></div>
                <div id="mediaLibraryEmpty" style="display:none; text-align:center; padding:24px 0; font-size:13px; color:var(--bl-text-muted);">
                    No uploaded blog images yet. Upload your first image in the Upload tab.
                </div>
            </div>

            <!-- Tab 3: External URL -->
            <div id="mtabUrl" style="display:none;">
                <div class="bl-field">
                    <label for="inlineImageUrl" class="bl-field-label">Image URL</label>
                    <input type="url" id="inlineImageUrl" class="bl-input" placeholder="https://example.com/image.jpg" oninput="handleManualImageUrl(this.value)">
                </div>
            </div>

            <!-- Selected Image Preview + SEO Alt & Caption -->
            <div id="inlineSelectedPreview" style="display:none; margin-top:14px;">
                <img id="inlinePreviewImg" src="" alt="Selected preview" style="width:100%; max-height:190px; object-fit:contain; background:#f8fafc; border:1px solid var(--bl-border); border-radius:10px;">
            </div>

            <div style="margin-top:14px; display:grid; grid-template-columns:1fr; gap:12px;">
                <div class="bl-field" style="margin-bottom:0;">
                    <label for="inlineImageAlt" class="bl-field-label">
                        <span>Alt Text (Recommended for SEO &amp; Accessibility)</span>
                    </label>
                    <input type="text" id="inlineImageAlt" class="bl-input" placeholder="Describe the image clearly...">
                </div>
                <div class="bl-field" style="margin-bottom:0;">
                    <label for="inlineImageCaption" class="bl-field-label">
                        <span>Caption (Optional)</span>
                    </label>
                    <input type="text" id="inlineImageCaption" class="bl-input" placeholder="Optional caption shown neatly below the image">
                </div>
            </div>

            <div id="inlineModalError" class="bl-alert bl-alert-error" style="display:none; margin-top:12px; margin-bottom:0;" role="alert"></div>
        </div>

        <div class="bl-modal-foot">
            <button type="button" class="bl-btn bl-btn-outline bl-btn-sm" onclick="closeImageModal()">Cancel</button>
            <button type="button" class="bl-btn bl-btn-primary bl-btn-sm" id="confirmInsertImgBtn" onclick="confirmInsertImage()" disabled>
                <i class="fas fa-plus"></i> Insert into Article
            </button>
        </div>
    </div>
</div>

<!-- Live Toast -->
<div class="bl-toast" id="blogToast" role="status" aria-live="polite"></div>

<script>
(function() {
    const CSRF_TOKEN = <?= json_encode($csrf_token) ?>;
    const IS_EDIT    = <?= $is_edit ? 'true' : 'false' ?>;
    const UPLOAD_URL = 'blog_image_upload.php';

    let currentMode = 'visual';
    let slugManuallyEdited = IS_EDIT && (document.getElementById('blogSlug').value.trim() !== '');
    let savedQuillRange = null;
    let selectedModalImgUrl = '';

    // ── Toast Helper ────────────────────────────────────────────────────────
    function showToast(msg, type = 'success') {
        const el = document.getElementById('blogToast');
        if (!el) return;
        el.className = 'bl-toast show ' + type;
        el.innerHTML = (type === 'error' ? '<i class="fas fa-exclamation-circle"></i> ' : '<i class="fas fa-check-circle"></i> ') + msg;
        clearTimeout(el._timer);
        el._timer = setTimeout(() => { el.classList.remove('show'); }, 3200);
    }

    // ── Register Clean Semantic Blots for Quill 1.3.6 ───────────────────────
    const BlockEmbed = Quill.import('blots/block/embed');

    class BlogFigureBlot extends BlockEmbed {
        static create(value) {
            const node = super.create();
            node.classList.add('blog-figure');
            node.setAttribute('contenteditable', 'false');
            const img = document.createElement('img');
            img.setAttribute('src', (value && value.src) ? value.src : '');
            img.setAttribute('alt', (value && value.alt) ? value.alt : '');
            img.setAttribute('loading', 'lazy');
            node.appendChild(img);
            if (value && value.caption) {
                const cap = document.createElement('figcaption');
                cap.textContent = value.caption;
                node.appendChild(cap);
            }
            return node;
        }
        static value(node) {
            const img = node.querySelector('img');
            const cap = node.querySelector('figcaption');
            return {
                src: img ? (img.getAttribute('src') || '') : '',
                alt: img ? (img.getAttribute('alt') || '') : '',
                caption: cap ? (cap.textContent || '') : ''
            };
        }
    }
    BlogFigureBlot.blotName = 'blogFigure';
    BlogFigureBlot.tagName = 'figure';
    BlogFigureBlot.className = 'blog-figure';
    Quill.register(BlogFigureBlot, true);

    class BlogDividerBlot extends BlockEmbed {}
    BlogDividerBlot.blotName = 'blogDivider';
    BlogDividerBlot.tagName = 'hr';
    Quill.register(BlogDividerBlot, true);

    // ── Initialize Quill Visual HTML Editor ─────────────────────────────────
    const quill = new Quill('#blogQuillEditor', {
        theme: 'snow',
        placeholder: 'Start writing your article... Use headings (H2, H3), lists, quotes, and inline images to keep readers engaged.',
        modules: {
            toolbar: {
                container: [
                    [{ 'header': [2, 3, 4, false] }],
                    ['bold', 'italic', 'underline', 'strike'],
                    [{ 'list': 'ordered' }, { 'list': 'bullet' }],
                    ['blockquote', 'code-block'],
                    ['link', 'image'],
                    ['clean']
                ],
                handlers: {
                    image: function() {
                        savedQuillRange = quill.getSelection(true);
                        openImageModal();
                    }
                }
            }
        }
    });

    // Load initial HTML content into Quill & HTML textarea
    const initialHtml = document.getElementById('hiddenContent').value || '';
    if (initialHtml.trim() !== '') {
        quill.clipboard.dangerouslyPasteHTML(initialHtml);
    }
    document.getElementById('blogHtmlTextarea').value = prettifyHtml(initialHtml);

    // ── Clean HTML Extraction & Beautifier ──────────────────────────────────
    function getCleanQuillHtml() {
        const clone = quill.root.cloneNode(true);
        clone.querySelectorAll('[contenteditable]').forEach(el => el.removeAttribute('contenteditable'));
        let html = clone.innerHTML.trim();
        if (html === '<p><br></p>') return '';
        return html;
    }

    function prettifyHtml(html) {
        if (!html) return '';
        return html
            .replace(/>\s+</g, '><')
            .replace(/(<\/(?:p|h2|h3|h4|ul|ol|li|blockquote|pre|figure|div|table|tr)>|<hr\s*\/?>)/gi, '$1\n')
            .replace(/(<(?:ul|ol|figure|blockquote|table|thead|tbody)[^>]*>)/gi, '\n$1\n')
            .replace(/\n{3,}/g, '\n\n')
            .trim();
    }

    function getCurrentHtml() {
        if (currentMode === 'html') {
            return document.getElementById('blogHtmlTextarea').value.trim();
        }
        return getCleanQuillHtml();
    }

    // ── Editor Mode Switching (Visual | HTML | Preview) ─────────────────────
    window.switchEditorMode = function(mode) {
        if (mode === currentMode) return;

        // Sync outgoing content
        if (currentMode === 'visual') {
            document.getElementById('blogHtmlTextarea').value = prettifyHtml(getCleanQuillHtml());
        } else if (currentMode === 'html') {
            const rawHtml = document.getElementById('blogHtmlTextarea').value;
            quill.setContents([]);
            if (rawHtml.trim() !== '') {
                quill.clipboard.dangerouslyPasteHTML(rawHtml);
            }
        }

        currentMode = mode;

        document.getElementById('paneVisual').style.display  = mode === 'visual'  ? 'block' : 'none';
        document.getElementById('paneHtml').style.display    = mode === 'html'    ? 'block' : 'none';
        document.getElementById('panePreview').style.display = mode === 'preview' ? 'block' : 'none';

        ['tabVisual', 'tabHtml', 'tabPreview'].forEach(id => {
            const btn = document.getElementById(id);
            const active = (id === 'tabVisual' && mode === 'visual') ||
                           (id === 'tabHtml' && mode === 'html') ||
                           (id === 'tabPreview' && mode === 'preview');
            btn.classList.toggle('active', active);
            btn.setAttribute('aria-selected', active ? 'true' : 'false');
        });

        if (mode === 'preview') {
            renderLivePreview();
        }
        updateReadingStats();
    };

    function renderLivePreview() {
        const title = document.getElementById('blogTitle').value.trim() || 'Untitled Article';
        const cat   = document.getElementById('blogCategory').value || 'General';
        const html  = document.getElementById('blogHtmlTextarea').value.trim() || getCleanQuillHtml();

        document.getElementById('prevTitle').textContent = title;
        document.getElementById('prevCategory').textContent = cat;
        document.getElementById('prevReadTime').textContent = document.getElementById('readTimeDisplay').textContent;
        document.getElementById('prevBody').innerHTML = html || '<p style="color:#94a3b8;">Nothing written yet.</p>';

        const coverSrc = document.getElementById('coverPreviewImg').getAttribute('src');
        const coverVisible = document.getElementById('coverPreviewBox').style.display !== 'none';
        const prevImg = document.getElementById('prevCoverImg');
        if (coverVisible && coverSrc) {
            prevImg.src = coverSrc;
            prevImg.style.display = 'block';
        } else {
            prevImg.style.display = 'none';
        }
    }

    // ── Insert Helpers for Both Visual & HTML Modes ─────────────────────────
    window.insertDividerBlock = function() {
        if (currentMode === 'html') {
            insertHtmlSnippet('<hr>\n');
            return;
        }
        if (currentMode === 'preview') switchEditorMode('visual');
        const range = quill.getSelection(true) || { index: quill.getLength() };
        quill.insertEmbed(range.index, 'blogDivider', true, 'user');
        quill.setSelection(range.index + 1, 'silent');
    };

    window.insertHtmlSnippet = function(snippet) {
        const ta = document.getElementById('blogHtmlTextarea');
        const start = ta.selectionStart || 0;
        const end   = ta.selectionEnd || 0;
        ta.value = ta.value.slice(0, start) + snippet + ta.value.slice(end);
        ta.focus();
        ta.selectionStart = ta.selectionEnd = start + snippet.length;
        updateReadingStats();
    };

    window.formatHtmlSource = function() {
        const ta = document.getElementById('blogHtmlTextarea');
        ta.value = prettifyHtml(ta.value);
        showToast('HTML formatted cleanly');
    };

    function insertImageIntoActiveEditor(url, alt, caption) {
        if (currentMode === 'html') {
            const esc = s => String(s || '').replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
            let html = '<figure class="blog-figure">\n  <img src="' + esc(url) + '" alt="' + esc(alt) + '" loading="lazy">\n';
            if (caption) {
                html += '  <figcaption>' + esc(caption) + '</figcaption>\n';
            }
            html += '</figure>\n';
            insertHtmlSnippet(html);
            showToast('Image inserted into HTML');
            return;
        }

        if (currentMode === 'preview') {
            switchEditorMode('visual');
        }

        const range = savedQuillRange || quill.getSelection(true) || { index: quill.getLength() };
        const insertIndex = Math.min(range.index, quill.getLength());
        quill.insertEmbed(insertIndex, 'blogFigure', { src: url, alt: alt, caption: caption }, 'user');
        quill.insertText(insertIndex + 1, '\n', 'user');
        quill.setSelection(insertIndex + 2, 'silent');
        savedQuillRange = null;
        updateReadingStats();
        showToast('Image inserted into article');
    }

    // ── Drag & Drop / Paste Inline Images Directly into Quill ───────────────
    async function uploadInlineFile(file, altHint = '') {
        const fd = new FormData();
        fd.append('image', file);
        fd.append('alt', altHint);
        fd.append('csrf_token', CSRF_TOKEN);

        const res = await fetch(UPLOAD_URL, {
            method: 'POST',
            body: fd,
            credentials: 'same-origin'
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            throw new Error(data.error || 'Image upload failed');
        }
        return data;
    }

    const dropZone = document.getElementById('quillDropZone');
    dropZone.addEventListener('dragover', e => {
        e.preventDefault();
        dropZone.classList.add('drag-over');
    });
    dropZone.addEventListener('dragleave', () => dropZone.classList.remove('drag-over'));
    dropZone.addEventListener('drop', async e => {
        const files = e.dataTransfer?.files;
        if (!files || !files.length) return;
        const imgFile = Array.from(files).find(f => f.type.startsWith('image/'));
        if (!imgFile) return;
        e.preventDefault();
        dropZone.classList.remove('drag-over');
        try {
            showToast('Uploading inline image...', 'success');
            const data = await uploadInlineFile(imgFile);
            insertImageIntoActiveEditor(data.url, '', '');
        } catch (err) {
            showToast(err.message, 'error');
        }
    });

    quill.root.addEventListener('paste', async e => {
        const items = e.clipboardData?.items;
        if (!items) return;
        for (const item of items) {
            if (item.type && item.type.startsWith('image/')) {
                e.preventDefault();
                const file = item.getAsFile();
                if (!file) return;
                try {
                    savedQuillRange = quill.getSelection(true);
                    showToast('Uploading pasted image...', 'success');
                    const data = await uploadInlineFile(file);
                    insertImageIntoActiveEditor(data.url, '', '');
                } catch (err) {
                    showToast(err.message, 'error');
                }
                return;
            }
        }
    });

    // ── Accessible Image Insert Modal ───────────────────────────────────────
    window.openImageModal = function() {
        if (currentMode === 'visual') {
            savedQuillRange = quill.getSelection() || { index: quill.getLength() };
        }
        selectedModalImgUrl = '';
        document.getElementById('inlineFileInput').value = '';
        document.getElementById('inlineImageUrl').value = '';
        document.getElementById('inlineImageAlt').value = '';
        document.getElementById('inlineImageCaption').value = '';
        document.getElementById('inlineSelectedPreview').style.display = 'none';
        document.getElementById('inlineModalError').style.display = 'none';
        document.getElementById('inlineUploadLabel').textContent = 'Click to choose or drop an image here';
        document.getElementById('confirmInsertImgBtn').disabled = true;

        switchModalTab('upload');
        const backdrop = document.getElementById('imageModalBackdrop');
        backdrop.classList.add('open');
        backdrop.setAttribute('aria-hidden', 'false');
        setTimeout(() => document.getElementById('inlineDropZone')?.focus(), 50);
    };

    window.closeImageModal = function() {
        const backdrop = document.getElementById('imageModalBackdrop');
        backdrop.classList.remove('open');
        backdrop.setAttribute('aria-hidden', 'true');
    };

    document.getElementById('imageModalBackdrop').addEventListener('click', e => {
        if (e.target.id === 'imageModalBackdrop') closeImageModal();
    });
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && document.getElementById('imageModalBackdrop').classList.contains('open')) {
            closeImageModal();
        }
    });

    window.switchModalTab = function(tab) {
        document.querySelectorAll('.bl-modal-tab').forEach(btn => {
            btn.classList.toggle('active', btn.dataset.mtab === tab);
        });
        document.getElementById('mtabUpload').style.display  = tab === 'upload'  ? 'block' : 'none';
        document.getElementById('mtabLibrary').style.display = tab === 'library' ? 'block' : 'none';
        document.getElementById('mtabUrl').style.display     = tab === 'url'     ? 'block' : 'none';
        if (tab === 'library') loadMediaLibrary();
    };

    function setSelectedModalImage(url, defaultAlt = '') {
        selectedModalImgUrl = url;
        const previewWrap = document.getElementById('inlineSelectedPreview');
        const previewImg  = document.getElementById('inlinePreviewImg');
        if (url) {
            previewImg.src = url;
            previewWrap.style.display = 'block';
            document.getElementById('confirmInsertImgBtn').disabled = false;
            const altInput = document.getElementById('inlineImageAlt');
            if (!altInput.value && defaultAlt) altInput.value = defaultAlt;
        } else {
            previewWrap.style.display = 'none';
            document.getElementById('confirmInsertImgBtn').disabled = true;
        }
    }

    function showModalError(msg) {
        const err = document.getElementById('inlineModalError');
        if (!msg) {
            err.style.display = 'none';
            return;
        }
        err.textContent = msg;
        err.style.display = 'flex';
    }

    async function handleInlineUploadSelection(file) {
        if (!file) return;
        showModalError('');
        const lbl = document.getElementById('inlineUploadLabel');
        lbl.textContent = 'Uploading ' + file.name + '...';
        try {
            const altVal = document.getElementById('inlineImageAlt').value.trim();
            const data = await uploadInlineFile(file, altVal);
            lbl.textContent = 'Uploaded: ' + file.name;
            const cleanName = file.name.replace(/\.[^.]+$/, '').replace(/[-_]+/g, ' ');
            setSelectedModalImage(data.url, cleanName);
        } catch (err) {
            lbl.textContent = 'Click to choose or drop an image here';
            showModalError(err.message);
        }
    }

    const inlineDrop = document.getElementById('inlineDropZone');
    const inlineFile = document.getElementById('inlineFileInput');
    inlineDrop.addEventListener('click', () => inlineFile.click());
    inlineDrop.addEventListener('keydown', e => {
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); inlineFile.click(); }
    });
    inlineFile.addEventListener('change', () => handleInlineUploadSelection(inlineFile.files[0]));
    inlineDrop.addEventListener('dragover', e => { e.preventDefault(); inlineDrop.classList.add('drag-over'); });
    inlineDrop.addEventListener('dragleave', () => inlineDrop.classList.remove('drag-over'));
    inlineDrop.addEventListener('drop', e => {
        e.preventDefault();
        inlineDrop.classList.remove('drag-over');
        if (e.dataTransfer?.files?.[0]) handleInlineUploadSelection(e.dataTransfer.files[0]);
    });

    async function loadMediaLibrary() {
        const grid  = document.getElementById('mediaLibraryGrid');
        const empty = document.getElementById('mediaLibraryEmpty');
        grid.innerHTML = '<div style="grid-column:1/-1;text-align:center;padding:18px;font-size:13px;color:var(--bl-text-muted);">Loading uploaded images...</div>';
        empty.style.display = 'none';
        try {
            const res = await fetch(UPLOAD_URL + '?action=list', { credentials: 'same-origin' });
            const data = await res.json();
            if (!data.success || !data.images || data.images.length === 0) {
                grid.innerHTML = '';
                empty.style.display = 'block';
                return;
            }
            grid.innerHTML = '';
            data.images.forEach(img => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'bl-media-item';
                btn.title = img.name;
                btn.innerHTML = '<img src="' + img.url + '" alt="" loading="lazy">';
                btn.onclick = () => {
                    grid.querySelectorAll('.bl-media-item').forEach(b => b.classList.remove('selected'));
                    btn.classList.add('selected');
                    setSelectedModalImage(img.url);
                };
                grid.appendChild(btn);
            });
        } catch (e) {
            grid.innerHTML = '';
            showModalError('Could not load media library.');
        }
    }

    window.handleManualImageUrl = function(val) {
        const clean = (val || '').trim();
        if (/^https?:\/\/.+/i.test(clean)) {
            setSelectedModalImage(clean);
            showModalError('');
        } else {
            setSelectedModalImage('');
        }
    };

    window.confirmInsertImage = function() {
        if (!selectedModalImgUrl) return;
        const alt = document.getElementById('inlineImageAlt').value.trim();
        const cap = document.getElementById('inlineImageCaption').value.trim();
        insertImageIntoActiveEditor(selectedModalImgUrl, alt, cap);
        closeImageModal();
    };

    // ── Featured Cover Image Dropzone ───────────────────────────────────────
    const coverZone  = document.getElementById('coverDropZone');
    const coverInput = document.getElementById('coverFileInput');

    function previewCoverFile(file) {
        if (!file || !file.type.startsWith('image/')) return;
        const reader = new FileReader();
        reader.onload = e => {
            document.getElementById('coverPreviewImg').src = e.target.result;
            document.getElementById('coverPreviewBox').style.display = 'block';
            document.getElementById('coverRemoveRow').style.display = 'flex';
            document.getElementById('removeCoverFlag').value = '0';
        };
        reader.readAsDataURL(file);
    }

    coverZone.addEventListener('click', () => coverInput.click());
    coverZone.addEventListener('keydown', e => {
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); coverInput.click(); }
    });
    coverInput.addEventListener('change', () => {
        if (coverInput.files?.[0]) previewCoverFile(coverInput.files[0]);
    });
    coverZone.addEventListener('dragover', e => { e.preventDefault(); coverZone.classList.add('drag-over'); });
    coverZone.addEventListener('dragleave', () => coverZone.classList.remove('drag-over'));
    coverZone.addEventListener('drop', e => {
        e.preventDefault();
        coverZone.classList.remove('drag-over');
        const file = e.dataTransfer?.files?.[0];
        if (file && file.type.startsWith('image/')) {
            const dt = new DataTransfer();
            dt.items.add(file);
            coverInput.files = dt.files;
            previewCoverFile(file);
        }
    });

    window.removeCoverImage = function() {
        coverInput.value = '';
        document.getElementById('coverPreviewImg').src = '';
        document.getElementById('coverPreviewBox').style.display = 'none';
        document.getElementById('coverRemoveRow').style.display = 'none';
        document.getElementById('removeCoverFlag').value = '1';
    };

    // ── SEO Slug, Counters, Tags & SERP Live Sync ───────────────────────────
    function slugify(str) {
        return (str || '')
            .toLowerCase()
            .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/^-+|-+$/g, '')
            .slice(0, 120);
    }

    function updateCounter(elId, len, max) {
        const el = document.getElementById(elId);
        if (!el) return;
        el.textContent = len + ' / ' + max;
        el.className = 'bl-char-count ' + (len > max ? 'over' : (len > max * 0.85 ? 'warn' : 'ok'));
    }

    function updateSerpPreview() {
        const title    = document.getElementById('blogTitle').value.trim();
        const slug     = document.getElementById('blogSlug').value.trim() || slugify(title) || 'your-article-slug';
        const excerpt  = document.getElementById('blogExcerpt').value.trim();
        const metaT    = document.getElementById('blogMetaTitle').value.trim();
        const metaD    = document.getElementById('blogMetaDesc').value.trim();

        const finalTitle = metaT || (title ? title + ' | Graphicafix Blog' : 'Your Article Title | Graphicafix Blog');
        const finalDesc  = metaD || excerpt || 'Write a clear excerpt or meta description to improve search click-through rate.';

        document.getElementById('serpUrl').textContent   = 'https://graphicafix.com/blog/' + slug;
        document.getElementById('serpTitle').textContent = finalTitle;
        document.getElementById('serpDesc').textContent  = finalDesc;

        updateCounter('excerptCount', excerpt.length, 160);
        updateCounter('metaTitleCount', (metaT || title).length, 60);
        updateCounter('metaDescCount', (metaD || excerpt).length, 160);
    }

    function updateTagChips() {
        const raw = document.getElementById('blogTags').value || '';
        const box = document.getElementById('tagChipsPreview');
        box.innerHTML = '';
        raw.split(',').map(s => s.trim()).filter(Boolean).slice(0, 12).forEach(tag => {
            const span = document.createElement('span');
            span.className = 'bl-tag-chip';
            span.textContent = '#' + tag;
            box.appendChild(span);
        });
    }

    function updateReadingStats() {
        const html = getCurrentHtml();
        const tmp  = document.createElement('div');
        tmp.innerHTML = html;
        const text = (tmp.textContent || '').trim();
        const words = text ? text.split(/\s+/).length : 0;
        const mins  = Math.max(1, Math.ceil(words / 200));
        document.getElementById('wordCountDisplay').textContent = words + (words === 1 ? ' word' : ' words');
        document.getElementById('readTimeDisplay').textContent  = mins + ' min read';
    }

    document.getElementById('blogTitle').addEventListener('input', function() {
        if (!slugManuallyEdited) {
            document.getElementById('blogSlug').value = slugify(this.value);
        }
        updateSerpPreview();
    });
    document.getElementById('blogSlug').addEventListener('input', function() {
        slugManuallyEdited = this.value.trim() !== '';
        updateSerpPreview();
    });
    document.getElementById('regenSlugBtn').addEventListener('click', function() {
        const s = slugify(document.getElementById('blogTitle').value);
        document.getElementById('blogSlug').value = s;
        slugManuallyEdited = false;
        updateSerpPreview();
        showToast('SEO slug synced from title');
    });

    ['blogExcerpt', 'blogMetaTitle', 'blogMetaDesc'].forEach(id => {
        document.getElementById(id).addEventListener('input', updateSerpPreview);
    });
    document.getElementById('blogTags').addEventListener('input', updateTagChips);
    quill.on('text-change', updateReadingStats);
    document.getElementById('blogHtmlTextarea').addEventListener('input', updateReadingStats);

    // ── Form Submit & Ctrl+S Shortcut ───────────────────────────────────────
    window.prepareFormSubmit = function(forcedStatus) {
        if (forcedStatus) {
            document.getElementById('blogStatus').value = forcedStatus;
        }
        document.getElementById('hiddenContent').value = getCurrentHtml();
    };

    document.getElementById('blogStudioForm').addEventListener('submit', function(e) {
        const html = getCurrentHtml();
        document.getElementById('hiddenContent').value = html;

        const title = document.getElementById('blogTitle').value.trim();
        if (!title) {
            e.preventDefault();
            showToast('Please enter an article title.', 'error');
            document.getElementById('blogTitle').focus();
            return;
        }
        const stripped = html.replace(/<[^>]*>/g, '').trim();
        const hasImg   = /<img\b/i.test(html);
        if (!stripped && !hasImg) {
            e.preventDefault();
            showToast('Please write some content before saving.', 'error');
            return;
        }
    });

    document.addEventListener('keydown', function(e) {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
            e.preventDefault();
            document.getElementById('hiddenContent').value = getCurrentHtml();
            document.getElementById('blogStudioForm').requestSubmit();
        }
    });

    // Initial state sync
    updateSerpPreview();
    updateTagChips();
    updateReadingStats();
})();
</script>
