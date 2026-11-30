<?php
/**
 * core/mail/HtmlSanitizer.php
 * Strict server-side HTML sanitizer for untrusted incoming email bodies.
 * Strips executable scripts, event handlers, dangerous tags/URIs,
 * resolves CID inline images, and optionally blocks remote tracking images.
 */

class HtmlSanitizer {
    private const BLOCKED_TAGS = [
        'script', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet',
        'form', 'input', 'button', 'textarea', 'select', 'option',
        'base', 'meta', 'link', 'noscript', 'audio', 'video', 'source',
    ];

    /**
     * Sanitizes untrusted email HTML for safe rendering inside a sandboxed iframe.
     *
     * @param string $html Raw incoming HTML
     * @param array<string,int> $cidMap Map of lowercase Content-ID => mail_attachments.id
     * @param bool $allowRemoteImages Whether to allow external http(s) images
     * @return array{html:string, has_remote_images:bool}
     */
    public static function sanitize(string $html, array $cidMap = [], bool $allowRemoteImages = false): array {
        $hasRemoteImages = false;
        if (trim($html) === '') {
            return ['html' => '', 'has_remote_images' => false];
        }

        // Remove XML/HTML comments that could smuggle conditional IE scripts
        $html = preg_replace('/<!--.*?-->/s', '', $html);

        if (!class_exists('DOMDocument')) {
            return self::regexFallback($html, $allowRemoteImages);
        }

        $prevUseErrors = libxml_use_internal_errors(true);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $wrapped = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>';
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);

        // Strip dangerous tags completely
        foreach (self::BLOCKED_TAGS as $tag) {
            $nodes = $dom->getElementsByTagName($tag);
            for ($i = $nodes->length - 1; $i >= 0; $i--) {
                $n = $nodes->item($i);
                if ($n && $n->parentNode) {
                    $n->parentNode->removeChild($n);
                }
            }
        }

        // Clean <style> blocks against expression() / @import / url(http...) tracking
        $styles = $dom->getElementsByTagName('style');
        for ($i = $styles->length - 1; $i >= 0; $i--) {
            $st = $styles->item($i);
            if (!$st) continue;
            $css = $st->textContent;
            $css = preg_replace('/@import\b[^;]*;?/i', '', $css);
            $css = preg_replace('/expression\s*\([^)]*\)/i', '', $css);
            $css = preg_replace('/javascript\s*:/i', '', $css);
            if (!$allowRemoteImages) {
                $css = preg_replace('/url\s*\(\s*["\']?\s*https?:\/\/[^)]+\)/i', 'none', $css);
            }
            $st->textContent = $css;
        }

        // Walk all elements and clean attributes
        $all = $dom->getElementsByTagName('*');
        foreach ($all as $el) {
            if (!($el instanceof DOMElement)) continue;
            $tag = strtolower($el->tagName);

            $toRemove = [];
            foreach ($el->attributes as $attr) {
                $aName = strtolower($attr->name);
                $aVal  = trim($attr->value);

                // Strip all on* event handlers & dangerous attrs
                if (strpos($aName, 'on') === 0 || in_array($aName, ['srcdoc', 'formaction', 'xlink:href', 'xmlns'], true)) {
                    $toRemove[] = $attr->name;
                    continue;
                }

                // Sanitize inline style attribute
                if ($aName === 'style') {
                    $cleanStyle = preg_replace('/expression\s*\([^)]*\)/i', '', $aVal);
                    $cleanStyle = preg_replace('/javascript\s*:/i', '', $cleanStyle);
                    $cleanStyle = preg_replace('/position\s*:\s*fixed/i', 'position:relative', $cleanStyle);
                    if (!$allowRemoteImages && preg_match('/url\s*\(\s*["\']?\s*https?:\/\//i', $cleanStyle)) {
                        $hasRemoteImages = true;
                        $cleanStyle = preg_replace('/url\s*\(\s*["\']?\s*https?:\/\/[^)]+\)/i', 'none', $cleanStyle);
                    }
                    $el->setAttribute('style', $cleanStyle);
                    continue;
                }

                // Sanitize href / src / background
                if (in_array($aName, ['href', 'src', 'background', 'poster'], true)) {
                    $lowerVal = strtolower(preg_replace('/[\x00-\x20]+/', '', $aVal));

                    // Block javascript:, vbscript:
                    if (strpos($lowerVal, 'javascript:') === 0 || strpos($lowerVal, 'vbscript:') === 0) {
                        $toRemove[] = $attr->name;
                        continue;
                    }

                    // Resolve cid: inline images
                    if ($aName === 'src' && strpos($lowerVal, 'cid:') === 0) {
                        $cidKey = strtolower(trim(substr($aVal, 4), " \t<>"));
                        if (isset($cidMap[$cidKey])) {
                            $el->setAttribute('src', 'mail_attachment.php?id=' . intval($cidMap[$cidKey]) . '&inline=1');
                        } else {
                            $toRemove[] = $attr->name;
                        }
                        continue;
                    }

                    // Data URI: allow only safe raster images
                    if (strpos($lowerVal, 'data:') === 0) {
                        if (!preg_match('/^data:image\/(png|jpe?g|gif|webp);base64,/i', $lowerVal)) {
                            $toRemove[] = $attr->name;
                        }
                        continue;
                    }

                    // Remote images on <img> or background
                    if (in_array($aName, ['src', 'background'], true) && preg_match('/^https?:\/\//i', $aVal)) {
                        if (!$allowRemoteImages) {
                            $hasRemoteImages = true;
                            $el->setAttribute('data-blocked-src', $aVal);
                            $toRemove[] = $attr->name;
                        }
                    }
                }
            }

            foreach ($toRemove as $rAttr) {
                $el->removeAttribute($rAttr);
            }

            if ($tag === 'a' && $el->hasAttribute('href')) {
                $el->setAttribute('target', '_blank');
                $el->setAttribute('rel', 'noopener noreferrer');
            }
        }

        // Extract innerHTML of <body> (plus preserved sanitized <style> tags)
        $bodyNode = $dom->getElementsByTagName('body')->item(0);
        $out = '';
        if ($bodyNode) {
            foreach ($bodyNode->childNodes as $child) {
                $out .= $dom->saveHTML($child);
            }
        }

        // Also preserve sanitized <style> from head if any
        $headNode = $dom->getElementsByTagName('head')->item(0);
        $headStyles = '';
        if ($headNode) {
            foreach ($headNode->getElementsByTagName('style') as $st) {
                $headStyles .= $dom->saveHTML($st);
            }
        }

        return [
            'html'              => $headStyles . $out,
            'has_remote_images' => $hasRemoteImages,
        ];
    }

    private static function regexFallback(string $html, bool $allowRemoteImages): array {
        $html = preg_replace('/<(script|iframe|object|embed|form)\b[^>]*>.*?<\/\1>/is', '', $html);
        $html = preg_replace('/\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);
        $html = preg_replace('/javascript\s*:/i', '', $html);
        $hasRemote = false;
        if (!$allowRemoteImages) {
            $html = preg_replace_callback('/(<img\b[^>]*?)\bsrc\s*=\s*(["\'])(https?:\/\/[^"\']+)\2/i', function ($m) use (&$hasRemote) {
                $hasRemote = true;
                return $m[1] . 'data-blocked-src=' . $m[2] . $m[3] . $m[2];
            }, $html);
        }
        return ['html' => $html, 'has_remote_images' => $hasRemote];
    }
}
