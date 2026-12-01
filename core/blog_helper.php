<?php
/**
 * core/blog_helper.php
 * Auto-migrating schema, SEO URL helpers, HTML sanitization,
 * and secure image upload utilities for Graphicafix Blogs.
 */

if (!function_exists('ensure_blog_schema')) {
    function ensure_blog_schema($conn): bool {
        if (!$conn || !($conn instanceof mysqli)) {
            return false;
        }

        static $ensured = false;
        if ($ensured) {
            return true;
        }
        $ensured = true;

        try {
            $conn->query("CREATE TABLE IF NOT EXISTS `blogs` (
                `id` INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `title` VARCHAR(255) NOT NULL,
                `slug` VARCHAR(255) NOT NULL,
                `category` VARCHAR(100) DEFAULT 'General',
                `excerpt` TEXT DEFAULT NULL,
                `content` LONGTEXT DEFAULT NULL,
                `image` VARCHAR(255) DEFAULT NULL,
                `image_alt` VARCHAR(255) DEFAULT NULL,
                `meta_title` VARCHAR(255) DEFAULT NULL,
                `meta_description` VARCHAR(320) DEFAULT NULL,
                `meta_keywords` VARCHAR(500) DEFAULT NULL,
                `tags` VARCHAR(500) DEFAULT NULL,
                `reading_time` INT(11) DEFAULT NULL,
                `is_featured` TINYINT(1) NOT NULL DEFAULT 0,
                `author_id` INT(11) DEFAULT NULL,
                `author_name` VARCHAR(120) DEFAULT NULL,
                `status` VARCHAR(50) DEFAULT 'draft',
                `views` INT(11) DEFAULT 0,
                `published_at` DATETIME DEFAULT NULL,
                `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY `idx_blogs_slug` (`slug`(191)),
                KEY `idx_blogs_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // Inspect existing columns & types
            $cols_res = @$conn->query("SHOW COLUMNS FROM `blogs`");
            if (!$cols_res) {
                return false;
            }
            $existing = [];
            while ($col = $cols_res->fetch_assoc()) {
                $existing[strtolower($col['Field'])] = $col;
            }

            // Upgrade content column from TEXT to LONGTEXT if needed
            if (isset($existing['content']) && stripos((string)$existing['content']['Type'], 'longtext') === false) {
                @$conn->query("ALTER TABLE `blogs` MODIFY COLUMN `content` LONGTEXT DEFAULT NULL");
            }

            // Add missing SEO / metadata columns safely
            $additions = [
                'image_alt'        => "VARCHAR(255) DEFAULT NULL AFTER `image`",
                'meta_title'       => "VARCHAR(255) DEFAULT NULL AFTER `image_alt`",
                'meta_description' => "VARCHAR(320) DEFAULT NULL AFTER `meta_title`",
                'meta_keywords'    => "VARCHAR(500) DEFAULT NULL AFTER `meta_description`",
                'tags'             => "VARCHAR(500) DEFAULT NULL AFTER `meta_keywords`",
                'reading_time'     => "INT(11) DEFAULT NULL AFTER `tags`",
                'is_featured'      => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `reading_time`",
                'author_name'      => "VARCHAR(120) DEFAULT NULL AFTER `author_id`",
                'published_at'     => "DATETIME DEFAULT NULL AFTER `views`",
            ];

            foreach ($additions as $colName => $definition) {
                if (!isset($existing[$colName])) {
                    @$conn->query("ALTER TABLE `blogs` ADD COLUMN `{$colName}` {$definition}");
                }
            }

            // Ensure indexes exist for fast slug & status lookups
            $idx_res = @$conn->query("SHOW INDEX FROM `blogs`");
            $indexes = [];
            if ($idx_res) {
                while ($ir = $idx_res->fetch_assoc()) {
                    $indexes[strtolower($ir['Key_name'])] = true;
                }
            }
            if (!isset($indexes['idx_blogs_slug']) && !isset($indexes['slug'])) {
                @$conn->query("ALTER TABLE `blogs` ADD INDEX `idx_blogs_slug` (`slug`(191))");
            }
            if (!isset($indexes['idx_blogs_status'])) {
                @$conn->query("ALTER TABLE `blogs` ADD INDEX `idx_blogs_status` (`status`)");
            }

            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('gfx_blog_categories')) {
    function gfx_blog_categories(): array {
        return [
            'Branding',
            'Web Design',
            'Graphic Design',
            'Software & AI',
            'Digital Marketing',
            'UI/UX Design',
            'Tips & Tricks',
        ];
    }
}

if (!function_exists('gfx_blog_slugify')) {
    function gfx_blog_slugify(string $text, int $maxLength = 120): string {
        $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
            if ($converted !== false) {
                $text = $converted;
            }
        }
        $text = strtolower(trim($text));
        $text = preg_replace('/[^a-z0-9]+/', '-', $text);
        $text = trim((string)$text, '-');
        if (strlen($text) > $maxLength) {
            $text = rtrim(substr($text, 0, $maxLength), '-');
        }
        return $text !== '' ? $text : 'article';
    }
}

if (!function_exists('gfx_blog_unique_slug')) {
    function gfx_blog_unique_slug($conn, string $baseText, int $excludeId = 0): string {
        $base = gfx_blog_slugify($baseText);
        if (!$conn || !($conn instanceof mysqli)) {
            return $base;
        }

        $candidate = $base;
        $counter = 2;

        while (true) {
            if ($excludeId > 0) {
                $stmt = $conn->prepare("SELECT id FROM blogs WHERE slug = ? AND id != ? LIMIT 1");
                $stmt->bind_param("si", $candidate, $excludeId);
            } else {
                $stmt = $conn->prepare("SELECT id FROM blogs WHERE slug = ? LIMIT 1");
                $stmt->bind_param("s", $candidate);
            }
            $stmt->execute();
            $exists = $stmt->get_result()->num_rows > 0;
            $stmt->close();

            if (!$exists) {
                return $candidate;
            }
            $candidate = $base . '-' . $counter;
            $counter++;
            if ($counter > 100) {
                return $base . '-' . substr(uniqid('', true), -4);
            }
        }
    }
}

if (!function_exists('gfx_blog_url')) {
    /**
     * Clean SEO-friendly relative/base URL for a single blog post: /blog/{slug}
     */
    function gfx_blog_url(string $slug): string {
        $base = defined('BASE_URL') ? BASE_URL : '/';
        return $base . 'blog/' . rawurlencode(trim($slug));
    }
}

if (!function_exists('gfx_blog_canonical_url')) {
    /**
     * Production canonical URL for SEO meta tags, Open Graph & Schema.org
     */
    function gfx_blog_canonical_url(string $slug): string {
        return 'https://graphicafix.com/blog/' . rawurlencode(trim($slug));
    }
}

if (!function_exists('gfx_blogs_index_url')) {
    /**
     * Clean SEO-friendly URL for the blogs archive, category, or tag listing.
     */
    function gfx_blogs_index_url(array $params = []): string {
        $base = defined('BASE_URL') ? BASE_URL : '/';
        $url = $base . 'blogs';

        if (!empty($params['category'])) {
            $url .= '/category/' . rawurlencode(gfx_blog_slugify((string)$params['category']));
            unset($params['category']);
        } elseif (!empty($params['tag'])) {
            $url .= '/tag/' . rawurlencode(gfx_blog_slugify((string)$params['tag']));
            unset($params['tag']);
        }

        $cleanQuery = [];
        foreach ($params as $k => $v) {
            if ($v !== '' && $v !== null && !($k === 'page' && intval($v) <= 1)) {
                $cleanQuery[$k] = $v;
            }
        }
        if (!empty($cleanQuery)) {
            $url .= '?' . http_build_query($cleanQuery);
        }
        return $url;
    }
}

if (!function_exists('gfx_blog_image_url')) {
    /**
     * Resolves a stored blog image path into a reliable public URL.
     * Supports new uploads/blogs/... paths, legacy images/uploads/blogs/...,
     * legacy assets/images/uploads/blogs/..., and full https:// URLs.
     */
    function gfx_blog_image_url(?string $path, bool $absoluteProduction = false): string {
        $path = trim((string)$path);
        if ($path === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        $clean = ltrim(str_replace('\\', '/', $path), '/');
        $rootDir = dirname(__DIR__);

        // Handle legacy bug where files were saved to images/uploads/blogs/
        // but recorded in DB as assets/images/uploads/blogs/
        if (!file_exists($rootDir . '/' . $clean)) {
            if (strpos($clean, 'assets/images/uploads/') === 0) {
                $alt = substr($clean, strlen('assets/'));
                if (file_exists($rootDir . '/' . $alt)) {
                    $clean = $alt;
                }
            } elseif (strpos($clean, 'images/uploads/') === 0) {
                $alt = 'assets/' . $clean;
                if (file_exists($rootDir . '/' . $alt)) {
                    $clean = $alt;
                }
            }
        }

        if ($absoluteProduction) {
            return 'https://graphicafix.com/' . $clean;
        }
        $base = defined('BASE_URL') ? BASE_URL : '/';
        return $base . $clean;
    }
}

if (!function_exists('gfx_blog_reading_time')) {
    function gfx_blog_reading_time(string $html): int {
        $text = trim(strip_tags($html));
        if ($text === '') {
            return 1;
        }
        $words = str_word_count($text);
        return max(1, (int)ceil($words / 200));
    }
}

if (!function_exists('gfx_blog_excerpt')) {
    function gfx_blog_excerpt(?string $excerpt, string $contentHtml = '', int $maxChars = 165): string {
        $text = trim(strip_tags((string)$excerpt));
        if ($text === '') {
            $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($contentHtml), ENT_QUOTES, 'UTF-8')));
        }
        if (mb_strlen($text) <= $maxChars) {
            return $text;
        }
        $cut = mb_substr($text, 0, $maxChars);
        $lastSpace = mb_strrpos($cut, ' ');
        if ($lastSpace !== false && $lastSpace > (int)($maxChars * 0.6)) {
            $cut = mb_substr($cut, 0, $lastSpace);
        }
        return rtrim($cut, " .,;:-") . '…';
    }
}

if (!function_exists('gfx_blog_parse_tags')) {
    function gfx_blog_parse_tags(?string $tagsStr): array {
        $tagsStr = trim((string)$tagsStr);
        if ($tagsStr === '') {
            return [];
        }
        $parts = array_map('trim', explode(',', $tagsStr));
        $unique = [];
        $seen = [];
        foreach ($parts as $p) {
            if ($p === '') continue;
            $key = strtolower($p);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $unique[] = $p;
            }
        }
        return array_slice($unique, 0, 12);
    }
}

if (!function_exists('gfx_blog_sanitize_html')) {
    /**
     * Sanitizes rich HTML authored in the blog editor while preserving clean
     * semantic content: headings, paragraphs, lists, blockquotes, figures,
     * captions, images, links, tables, code blocks, and trusted video embeds.
     */
    function gfx_blog_sanitize_html(string $html): string {
        $html = trim($html);
        if ($html === '') {
            return '';
        }

        // Remove HTML comments
        $html = (string)preg_replace('/<!--.*?-->/s', '', $html);

        if (!class_exists('DOMDocument')) {
            return strip_tags(
                $html,
                '<h2><h3><h4><h5><h6><p><br><hr><strong><b><em><i><u><s><sub><sup>'
                . '<ul><ol><li><blockquote><pre><code><a><img><figure><figcaption>'
                . '<table><thead><tbody><tfoot><tr><th><td><div><span>'
            );
        }

        $prev = libxml_use_internal_errors(true);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $wrapped = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>';
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $blockedTags = [
            'script', 'style', 'object', 'embed', 'applet', 'form', 'input',
            'button', 'textarea', 'select', 'option', 'base', 'meta', 'link',
            'frame', 'frameset', 'svg', 'math',
        ];

        foreach ($blockedTags as $tag) {
            $nodes = $dom->getElementsByTagName($tag);
            for ($i = $nodes->length - 1; $i >= 0; $i--) {
                $n = $nodes->item($i);
                if ($n && $n->parentNode) {
                    $n->parentNode->removeChild($n);
                }
            }
        }

        // Only allow trusted YouTube / Vimeo iframes
        $iframes = $dom->getElementsByTagName('iframe');
        for ($i = $iframes->length - 1; $i >= 0; $i--) {
            $iframe = $iframes->item($i);
            if (!($iframe instanceof DOMElement)) continue;
            $src = trim($iframe->getAttribute('src'));
            $isTrusted = (bool)preg_match('#^https://(www\.)?(youtube\.com/embed/|youtube-nocookie\.com/embed/|player\.vimeo\.com/video/)#i', $src);
            if (!$isTrusted && $iframe->parentNode) {
                $iframe->parentNode->removeChild($iframe);
            } else {
                $iframe->setAttribute('loading', 'lazy');
                $iframe->setAttribute('allowfullscreen', 'allowfullscreen');
            }
        }

        $allowedAttrs = [
            'a'          => ['href', 'title', 'target', 'rel', 'class'],
            'img'        => ['src', 'alt', 'title', 'width', 'height', 'loading', 'class'],
            'figure'     => ['class'],
            'figcaption' => ['class'],
            'iframe'     => ['src', 'title', 'width', 'height', 'frameborder', 'allow', 'allowfullscreen', 'loading', 'class'],
            'h2'         => ['id', 'class'],
            'h3'         => ['id', 'class'],
            'h4'         => ['id', 'class'],
            'p'          => ['class'],
            'div'        => ['class'],
            'span'       => ['class'],
            'pre'        => ['class'],
            'code'       => ['class'],
            'blockquote' => ['class'],
            'ul'         => ['class'],
            'ol'         => ['class', 'start'],
            'li'         => ['class'],
            'table'      => ['class'],
            'th'         => ['colspan', 'rowspan', 'scope'],
            'td'         => ['colspan', 'rowspan'],
        ];

        $all = $dom->getElementsByTagName('*');
        foreach ($all as $el) {
            if (!($el instanceof DOMElement)) continue;
            $tag = strtolower($el->tagName);
            if (in_array($tag, ['html', 'head', 'body'], true)) continue;

            $allowedForTag = $allowedAttrs[$tag] ?? [];
            $toRemove = [];
            foreach ($el->attributes as $attr) {
                $aName = strtolower($attr->name);
                $aVal  = trim($attr->value);

                if (strpos($aName, 'on') === 0 || !in_array($aName, $allowedForTag, true)) {
                    $toRemove[] = $attr->name;
                    continue;
                }

                if ($aName === 'href' || $aName === 'src') {
                    $check = strtolower(preg_replace('/[\x00-\x20]+/', '', $aVal));
                    if (
                        strpos($check, 'javascript:') === 0 ||
                        strpos($check, 'vbscript:') === 0 ||
                        (strpos($check, 'data:') === 0 && strpos($check, 'data:image/') !== 0)
                    ) {
                        $toRemove[] = $attr->name;
                        continue;
                    }
                }
            }
            foreach ($toRemove as $rm) {
                $el->removeAttribute($rm);
            }

            if ($tag === 'a') {
                $href = $el->getAttribute('href');
                if ($el->getAttribute('target') === '_blank') {
                    $el->setAttribute('rel', 'noopener noreferrer');
                }
                if ($href === '') {
                    $el->removeAttribute('target');
                }
            }

            if ($tag === 'img') {
                if (!$el->hasAttribute('loading')) {
                    $el->setAttribute('loading', 'lazy');
                }
                if (!$el->hasAttribute('alt')) {
                    $el->setAttribute('alt', '');
                }
            }
        }

        $body = $dom->getElementsByTagName('body')->item(0);
        if (!$body) {
            return '';
        }

        $out = '';
        foreach ($body->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }
        return trim($out);
    }
}

if (!function_exists('gfx_blog_handle_image_upload')) {
    /**
     * Validates and stores an uploaded blog image (featured or inline).
     * Returns ['success' => bool, 'path' => string, 'url' => string, 'error' => string]
     */
    function gfx_blog_handle_image_upload(array $file, string $subFolder = 'blogs', string $seoHint = ''): array {
        if (empty($file) || !isset($file['error'])) {
            return ['success' => false, 'error' => 'No image file provided.'];
        }

        if ($file['error'] !== UPLOAD_ERR_OK) {
            $errMap = [
                UPLOAD_ERR_INI_SIZE   => 'Image exceeds server upload limit.',
                UPLOAD_ERR_FORM_SIZE  => 'Image exceeds maximum allowed size.',
                UPLOAD_ERR_PARTIAL    => 'Image upload was interrupted.',
                UPLOAD_ERR_NO_FILE    => 'Please select an image file.',
                UPLOAD_ERR_NO_TMP_DIR => 'Server temporary upload folder is missing.',
                UPLOAD_ERR_CANT_WRITE => 'Unable to save image on server.',
            ];
            return ['success' => false, 'error' => $errMap[$file['error']] ?? 'Image upload failed.'];
        }

        $maxBytes = 5 * 1024 * 1024; // 5 MB
        if (($file['size'] ?? 0) > $maxBytes) {
            return ['success' => false, 'error' => 'Image is too large. Maximum allowed size is 5 MB.'];
        }

        $tmpPath = $file['tmp_name'] ?? '';
        if (!is_uploaded_file($tmpPath)) {
            return ['success' => false, 'error' => 'Invalid upload source.'];
        }

        // Verify real image MIME via finfo + getimagesize
        $mime = '';
        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $mime = (string)@finfo_file($finfo, $tmpPath);
                @finfo_close($finfo);
            }
        }
        $imgInfo = @getimagesize($tmpPath);
        if (!$imgInfo && $mime === '') {
            return ['success' => false, 'error' => 'Uploaded file is not a valid image.'];
        }
        if ($mime === '' && !empty($imgInfo['mime'])) {
            $mime = (string)$imgInfo['mime'];
        }

        $allowedMimes = [
            'image/jpeg' => 'jpg',
            'image/pjpeg'=> 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
            'image/gif'  => 'gif',
        ];
        if (!isset($allowedMimes[$mime])) {
            return ['success' => false, 'error' => 'Unsupported format. Please upload JPG, PNG, WebP, or GIF.'];
        }

        $ext = $allowedMimes[$mime];
        $subClean = trim(preg_replace('/[^a-zA-Z0-9_\/-]/', '', $subFolder), '/');
        if ($subClean === '') {
            $subClean = 'blogs';
        }

        $rootDir = dirname(__DIR__);
        $relDir  = 'uploads/' . $subClean;
        $absDir  = $rootDir . '/' . $relDir;

        if (!is_dir($absDir) && !@mkdir($absDir, 0755, true)) {
            return ['success' => false, 'error' => 'Could not create upload directory.'];
        }

        // Prevent direct script execution inside uploads/blogs
        $htaccessFile = $rootDir . '/uploads/blogs/.htaccess';
        if (is_dir($rootDir . '/uploads/blogs') && !file_exists($htaccessFile)) {
            @file_put_contents($htaccessFile, "Options -ExecCGI\n<FilesMatch \"\\.(php|phtml|php3|php4|php5|phar)$\">\n    Require all denied\n</FilesMatch>\n");
        }

        $nameSeed = trim($seoHint) !== ''
            ? $seoHint
            : pathinfo((string)($file['name'] ?? 'image'), PATHINFO_FILENAME);
        $slugName = gfx_blog_slugify($nameSeed, 60);
        $unique   = substr(bin2hex(random_bytes(4)), 0, 8);
        $filename = $slugName . '-' . $unique . '.' . $ext;
        $destAbs  = $absDir . '/' . $filename;
        $destRel  = $relDir . '/' . $filename;

        if (!@move_uploaded_file($tmpPath, $destAbs)) {
            return ['success' => false, 'error' => 'Failed to move uploaded image.'];
        }

        $width  = is_array($imgInfo) ? intval($imgInfo[0] ?? 0) : 0;
        $height = is_array($imgInfo) ? intval($imgInfo[1] ?? 0) : 0;

        return [
            'success' => true,
            'path'    => $destRel,
            'url'     => gfx_blog_image_url($destRel),
            'width'   => $width,
            'height'  => $height,
            'error'   => '',
        ];
    }
}
