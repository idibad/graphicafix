/**
 * Graphicafix Dashboard Theme Controller v4.1 (System / Light / Dark Mode)
 * Dedicated to Admin/Staff/Client Dashboard & LMS Portal (public pages stay pure light).
 * - Defaults to 'system' (adapts automatically to device/browser prefers-color-scheme).
 * - Deep Computed-Style DOM Sweeper: inspects every element's rendered background,
 *   text color, border, and gradient so plain neutral dark UI (#0a0a0a / #121212 / #191919 / #222222),
 *   Brand Primary (#024442), Brand Accent (#b8f35a), and crisp white (#ffffff / #d8d8d8)
 *   fill EVERY element across the dashboard.
 * - 100% reversible when switching back to Light mode.
 */
(function () {
    'use strict';

    var STORAGE_KEY = 'gfx_theme';
    var LIGHT_THEME_COLOR = '#024442';
    var DARK_THEME_COLOR = '#0a0a0a';
    var observer = null;
    var rafPending = false;
    var pendingNodes = [];
    var mediaQuery = null;

    var SKIP_TAGS = {
        SCRIPT: 1, STYLE: 1, LINK: 1, META: 1, NOSCRIPT: 1, TEMPLATE: 1,
        SVG: 1, PATH: 1, CIRCLE: 1, RECT: 1, LINE: 1, POLYGON: 1, G: 1,
        IMG: 1, PICTURE: 1, SOURCE: 1, VIDEO: 1, AUDIO: 1, CANVAS: 1, IFRAME: 1,
        BR: 1, HR: 1, OPTION: 1, OPTGROUP: 1
    };

    var LIME_BG_RX = /(#b8f35a|#b6f763|#a3e635|#87bd0a|#95d438|var\(--accent)/i;
    var PRIMARY_VAR_RX = /var\(\s*--primary(?:-color)?(?:\s*,\s*[^)]+)?\)/i;

    function parseRgb(str) {
        if (!str) return null;
        var s = String(str).trim().toLowerCase();
        if (s === 'white') return { r: 255, g: 255, b: 255, a: 1 };
        if (s === 'black') return { r: 0, g: 0, b: 0, a: 1 };
        if (s === 'transparent' || s === 'none' || s === 'inherit' || s === 'initial') return null;

        var hex = s.match(/^#([0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/i);
        if (hex) {
            var h = hex[1];
            if (h.length === 3) {
                return {
                    r: parseInt(h[0] + h[0], 16),
                    g: parseInt(h[1] + h[1], 16),
                    b: parseInt(h[2] + h[2], 16),
                    a: 1
                };
            }
            return {
                r: parseInt(h.slice(0, 2), 16),
                g: parseInt(h.slice(2, 4), 16),
                b: parseInt(h.slice(4, 6), 16),
                a: h.length === 8 ? parseInt(h.slice(6, 8), 16) / 255 : 1
            };
        }

        var rgb = s.match(/^rgba?\(\s*([\d.]+)\s*,\s*([\d.]+)\s*,\s*([\d.]+)(?:\s*,\s*([\d.]+))?\s*\)$/);
        if (rgb) {
            return {
                r: Math.min(255, Math.max(0, parseFloat(rgb[1]))),
                g: Math.min(255, Math.max(0, parseFloat(rgb[2]))),
                b: Math.min(255, Math.max(0, parseFloat(rgb[3]))),
                a: rgb[4] !== undefined ? parseFloat(rgb[4]) : 1
            };
        }
        return null;
    }

    function luminance(c) {
        return (0.299 * c.r + 0.587 * c.g + 0.114 * c.b) / 255;
    }

    function isBrandLime(c) {
        return c.g >= 180 && c.r >= 120 && c.r <= 215 && c.b <= 135 && (c.g - c.b) > 85;
    }

    function isBrandPrimary(c) {
        return c.r <= 20 && c.g >= 50 && c.g <= 105 && c.b >= 50 && c.b <= 105 && Math.abs(c.g - c.b) <= 15;
    }

    function isLightGradient(bgImage) {
        if (!bgImage || bgImage === 'none' || bgImage.indexOf('gradient(') === -1) return false;
        var stops = bgImage.match(/rgba?\([^)]+\)|#[0-9a-f]{3,8}|\bwhite\b/gi);
        if (!stops || !stops.length) return false;
        for (var i = 0; i < stops.length; i++) {
            var sc = parseRgb(stops[i]);
            if (!sc) continue;
            if (isBrandLime(sc) || isBrandPrimary(sc)) return false;
            if (sc.a >= 0.15 && luminance(sc) < 0.70) return false;
        }
        return true;
    }

    function isLimeGradient(bgImage) {
        if (!bgImage || bgImage === 'none' || bgImage.indexOf('gradient(') === -1) return false;
        var stops = bgImage.match(/rgba?\([^)]+\)|#[0-9a-f]{3,8}/gi);
        if (!stops) return false;
        for (var i = 0; i < stops.length; i++) {
            var sc = parseRgb(stops[i]);
            if (sc && isBrandLime(sc)) return true;
        }
        return false;
    }

    function shouldSkipSubtree(el) {
        if (!el || el.nodeType !== 1) return true;
        if (SKIP_TAGS[el.tagName]) return true;
        if (el.hasAttribute('data-gfx-no-dark') || el.hasAttribute('data-gfx-no-dark-inline')) return true;
        if (el.classList && (el.classList.contains('gfx-theme-preview') || el.classList.contains('em-preview-email'))) return true;
        return false;
    }

    /* ── Inline Style Normalizer (handles inline !important & CSS var(--primary) text) ── */
    function normalizeVal(v) {
        return String(v || '').trim().toLowerCase().replace(/\s*!important\s*$/i, '').trim();
    }

    function mapInlineBg(valClean) {
        if (LIME_BG_RX.test(valClean) || PRIMARY_VAR_RX.test(valClean)) return null;
        if (valClean.indexOf('linear-gradient') === 0) {
            return isLightGradient(valClean) ? '#181818' : null;
        }
        var c = parseRgb(valClean);
        if (!c || c.a < 0.15 || isBrandLime(c) || isBrandPrimary(c)) return null;
        var lum = luminance(c);
        if (lum >= 0.96) return '#121212';
        if (lum >= 0.72) {
            if (c.r - c.g > 18 && c.r - c.b > 14) return '#221313';
            if (c.g - c.r > 12 && c.g >= c.b - 6) return '#024442';
            return '#191919';
        }
        return null;
    }

    function mapInlineColor(valClean, hasLimeBg) {
        if (hasLimeBg) return null;
        if (PRIMARY_VAR_RX.test(valClean)) return '#b8f35a';
        var c = parseRgb(valClean);
        if (!c || c.a < 0.2) return null;
        if (isBrandPrimary(c)) return '#b8f35a';
        var lum = luminance(c);
        if (lum <= 0.48) {
            if (c.r >= 150 && c.r - c.g > 70 && c.r - c.b > 60) return '#f5a3a3';
            if (c.g >= 100 && c.g - c.r > 40 && c.g - c.b > 25) return '#b8f35a';
            return lum <= 0.25 ? '#ffffff' : '#d8d8d8';
        }
        return null;
    }

    function mapInlineBorder(valRaw) {
        var changed = false;
        var replaced = valRaw.replace(/#[0-9a-f]{3,8}|rgba?\([^)]+\)|\bwhite\b/gi, function (token) {
            var c = parseRgb(token);
            if (!c || isBrandLime(c) || isBrandPrimary(c)) return token;
            if (luminance(c) >= 0.65) {
                changed = true;
                return '#222222';
            }
            return token;
        });
        return changed ? replaced : null;
    }

    function adaptInlineStyle(el) {
        var raw = el.getAttribute('style');
        if (!raw || el.getAttribute('data-gfx-dm-applied') === '1') return;

        var decls = raw.split(';');
        var changed = false;
        var hasLimeBg = LIME_BG_RX.test(raw);
        var out = [];

        for (var i = 0; i < decls.length; i++) {
            var part = decls[i].trim();
            if (!part) continue;
            var colon = part.indexOf(':');
            if (colon === -1) {
                out.push(part);
                continue;
            }
            var prop = part.slice(0, colon).trim().toLowerCase();
            var valRaw = part.slice(colon + 1).trim();
            var hadImportant = /!important\s*$/i.test(valRaw);
            var valClean = normalizeVal(valRaw);
            var imp = hadImportant ? ' !important' : '';

            if (prop === 'background' || prop === 'background-color') {
                var mappedBg = mapInlineBg(valClean);
                if (mappedBg) {
                    out.push(prop + ': ' + mappedBg + imp);
                    changed = true;
                    continue;
                }
            } else if (prop === 'color') {
                var mappedColor = mapInlineColor(valClean, hasLimeBg);
                if (mappedColor) {
                    out.push('color: ' + mappedColor + imp);
                    changed = true;
                    continue;
                }
            } else if (prop.indexOf('border') === 0) {
                var mappedBorder = mapInlineBorder(valRaw);
                if (mappedBorder) {
                    out.push(prop + ': ' + mappedBorder);
                    changed = true;
                    continue;
                }
            }
            out.push(part);
        }

        if (changed) {
            if (!el.hasAttribute('data-gfx-orig-style')) {
                el.setAttribute('data-gfx-orig-style', raw);
            }
            el.setAttribute('data-gfx-dm-applied', '1');
            el.setAttribute('style', out.join('; '));
        }
    }

    /* ── Deep Computed-Style Sweeper (Fills plain dark UI into EVERY element) ── */
    function inferAncestorContext(el) {
        var depth = 0;
        var bgType = 'dark';
        var cur = el.parentElement;
        while (cur && cur !== document.documentElement) {
            var dmBg = cur.getAttribute('data-gfx-dm-bg');
            if (dmBg) {
                depth++;
                if (dmBg === 'pri') bgType = 'primary';
            } else {
                var pcs = window.getComputedStyle(cur);
                var pc = parseRgb(pcs.backgroundColor);
                if (pc && pc.a >= 0.4) {
                    if (isBrandLime(pc) || isLimeGradient(pcs.backgroundImage)) {
                        return { depth: depth, bgType: 'lime' };
                    }
                    if (isBrandPrimary(pc)) {
                        return { depth: depth + 1, bgType: 'primary' };
                    }
                    if (luminance(pc) < 0.35) {
                        depth++;
                    }
                }
            }
            cur = cur.parentElement;
        }
        return { depth: Math.min(depth, 2), bgType: bgType };
    }

    function sweepElement(el, surfaceDepth, parentBg) {
        if (shouldSkipSubtree(el)) return;

        if (el.hasAttribute('style')) {
            adaptInlineStyle(el);
        }

        var cs = window.getComputedStyle(el);
        var myDepth = surfaceDepth;
        var myBg = parentBg;
        var bgTag = null;

        // 1. Background / Gradient check
        var bgCol = parseRgb(cs.backgroundColor);
        var bgImg = cs.backgroundImage;

        if ((bgCol && bgCol.a >= 0.3 && isBrandLime(bgCol)) || isLimeGradient(bgImg)) {
            myBg = 'lime';
        } else if (bgCol && bgCol.a >= 0.3 && isBrandPrimary(bgCol)) {
            myBg = 'primary';
            myDepth = Math.min(surfaceDepth + 1, 2);
        } else if (isLightGradient(bgImg)) {
            bgTag = surfaceDepth === 0 ? '1' : '2';
            el.setAttribute('data-gfx-dm-bg', bgTag);
            myBg = 'dark';
            myDepth = Math.min(surfaceDepth + 1, 2);
        } else if (bgCol && bgCol.a >= 0.12) {
            var bgLum = luminance(bgCol);
            if (bgLum >= 0.68) {
                if (bgCol.r - bgCol.g > 18 && bgCol.r - bgCol.b > 14 && bgLum < 0.96) {
                    bgTag = 'err';
                    myBg = 'dark';
                } else if (bgCol.g - bgCol.r > 12 && bgCol.g >= bgCol.b - 6 && bgLum < 0.96) {
                    bgTag = 'pri';
                    myBg = 'primary';
                } else {
                    bgTag = surfaceDepth === 0 ? '1' : (surfaceDepth === 1 ? '2' : '3');
                    myBg = 'dark';
                }
                el.setAttribute('data-gfx-dm-bg', bgTag);
                myDepth = Math.min(surfaceDepth + 1, 2);
            } else if (bgLum < 0.35 && bgCol.a >= 0.5) {
                myBg = 'dark';
                myDepth = Math.min(surfaceDepth + 1, 2);
            }
        }

        // 2. Text / Icon color contrast check
        var fgCol = parseRgb(cs.color);
        if (fgCol && fgCol.a >= 0.2) {
            var fgLum = luminance(fgCol);
            if (myBg === 'lime') {
                if (fgLum > 0.55) {
                    el.setAttribute('data-gfx-dm-fg', 'dark');
                }
            } else if (myBg === 'dark' || myBg === 'primary') {
                if (isBrandPrimary(fgCol)) {
                    el.setAttribute('data-gfx-dm-fg', 'accent');
                } else if (fgLum <= 0.46) {
                    if (fgCol.r >= 150 && fgCol.r - fgCol.g > 70 && fgCol.r - fgCol.b > 60) {
                        el.setAttribute('data-gfx-dm-fg', 'err');
                    } else if (fgCol.g >= 100 && fgCol.g - fgCol.r > 40 && fgCol.g - fgCol.b > 25) {
                        el.setAttribute('data-gfx-dm-fg', 'accent');
                    } else if (fgLum <= 0.26) {
                        el.setAttribute('data-gfx-dm-fg', 'white');
                    } else {
                        el.setAttribute('data-gfx-dm-fg', 'text');
                    }
                }
            }
        }

        // 3. Light border check
        var hasBorder =
            cs.borderTopWidth !== '0px' ||
            cs.borderBottomWidth !== '0px' ||
            cs.borderLeftWidth !== '0px' ||
            cs.borderRightWidth !== '0px';
        if (hasBorder) {
            var bdCol = parseRgb(
                cs.borderTopWidth !== '0px' ? cs.borderTopColor :
                cs.borderBottomWidth !== '0px' ? cs.borderBottomColor :
                cs.borderLeftWidth !== '0px' ? cs.borderLeftColor :
                cs.borderRightColor
            );
            if (bdCol && bdCol.a >= 0.15 && !isBrandLime(bdCol) && !isBrandPrimary(bdCol) && luminance(bdCol) >= 0.62) {
                el.setAttribute('data-gfx-dm-bd', bgTag === 'err' ? 'err' : (bgTag === 'pri' ? 'pri' : '1'));
            }
        }

        // Recurse into children
        var children = el.children;
        for (var i = 0; i < children.length; i++) {
            sweepElement(children[i], myDepth, myBg);
        }
    }

    function sweepSubtree(rootNode) {
        if (!rootNode || rootNode.nodeType !== 1) return;
        if (rootNode === document.body) {
            var kids = document.body.children;
            for (var i = 0; i < kids.length; i++) {
                sweepElement(kids[i], 0, 'dark');
            }
            return;
        }
        var ctx = inferAncestorContext(rootNode);
        sweepElement(rootNode, ctx.depth, ctx.bgType);
    }

    function clearAllDarkAdapts() {
        var tagged = document.querySelectorAll('[data-gfx-dm-bg],[data-gfx-dm-fg],[data-gfx-dm-bd]');
        for (var i = 0; i < tagged.length; i++) {
            tagged[i].removeAttribute('data-gfx-dm-bg');
            tagged[i].removeAttribute('data-gfx-dm-fg');
            tagged[i].removeAttribute('data-gfx-dm-bd');
        }
        var inlined = document.querySelectorAll('[data-gfx-orig-style]');
        for (var j = 0; j < inlined.length; j++) {
            var el = inlined[j];
            var orig = el.getAttribute('data-gfx-orig-style');
            if (orig !== null) {
                el.setAttribute('style', orig);
            }
            el.removeAttribute('data-gfx-orig-style');
            el.removeAttribute('data-gfx-dm-applied');
        }
    }

    function syncChartJsDefaults(isDark) {
        try {
            if (window.Chart && window.Chart.defaults) {
                window.Chart.defaults.color = isDark ? '#e0e0e0' : '#475569';
                window.Chart.defaults.borderColor = isDark ? '#262626' : '#e2e8f0';
                if (window.Chart.instances) {
                    var instances = Object.values ? Object.values(window.Chart.instances) : [];
                    for (var i = 0; i < instances.length; i++) {
                        if (instances[i] && typeof instances[i].update === 'function') {
                            instances[i].update('none');
                        }
                    }
                }
            }
        } catch (e) {}
    }

    function flushPendingSweep() {
        rafPending = false;
        if (resolveTheme() !== 'dark') {
            pendingNodes = [];
            return;
        }
        var batch = pendingNodes;
        pendingNodes = [];
        for (var i = 0; i < batch.length; i++) {
            if (batch[i] && batch[i].isConnected) {
                sweepSubtree(batch[i]);
            }
        }
    }

    function startObserver() {
        if (observer || !document.body || typeof MutationObserver === 'undefined') return;
        observer = new MutationObserver(function (mutations) {
            if (resolveTheme() !== 'dark') return;
            for (var i = 0; i < mutations.length; i++) {
                var m = mutations[i];
                if (m.type === 'childList') {
                    var added = m.addedNodes;
                    for (var j = 0; j < added.length; j++) {
                        if (added[j] && added[j].nodeType === 1) {
                            pendingNodes.push(added[j]);
                        }
                    }
                } else if (m.type === 'attributes' && m.target && m.target.nodeType === 1) {
                    if (m.target.getAttribute('data-gfx-dm-applied') !== '1') {
                        pendingNodes.push(m.target);
                    }
                }
            }
            if (pendingNodes.length && !rafPending) {
                rafPending = true;
                requestAnimationFrame(flushPendingSweep);
            }
        });
        observer.observe(document.body, {
            childList: true,
            subtree: true,
            attributes: true,
            attributeFilter: ['class']
        });
    }

    function stopObserver() {
        if (observer) {
            observer.disconnect();
            observer = null;
        }
        pendingNodes = [];
    }

    function getSystemTheme() {
        try {
            if (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) {
                return 'dark';
            }
        } catch (e) {}
        return 'light';
    }

    function getPreference() {
        try {
            var v = localStorage.getItem(STORAGE_KEY);
            if (v === 'dark' || v === 'light' || v === 'system') return v;
        } catch (e) {}
        return 'system';
    }

    function resolveTheme(pref) {
        var mode = pref || getPreference();
        if (mode === 'dark' || mode === 'light') return mode;
        return getSystemTheme();
    }

    function applyTheme(preference, persist) {
        var pref = (preference === 'dark' || preference === 'light' || preference === 'system') ? preference : getPreference();
        var resolved = resolveTheme(pref);
        var root = document.documentElement;

        root.setAttribute('data-theme', resolved);
        root.setAttribute('data-theme-pref', pref);
        root.style.colorScheme = resolved;

        if (document.body) {
            document.body.setAttribute('data-theme', resolved);
            document.body.setAttribute('data-theme-pref', pref);
            document.body.classList.toggle('gfx-dark', resolved === 'dark');
            if (resolved === 'dark') {
                sweepSubtree(document.body);
                startObserver();
            } else {
                stopObserver();
                clearAllDarkAdapts();
            }
        }

        if (persist !== false) {
            try {
                localStorage.setItem(STORAGE_KEY, pref);
            } catch (e) {}
        }

        var metaTheme = document.querySelector('meta[name="theme-color"]');
        if (metaTheme) {
            metaTheme.setAttribute('content', resolved === 'dark' ? DARK_THEME_COLOR : LIGHT_THEME_COLOR);
        }

        syncChartJsDefaults(resolved === 'dark');
        syncToggleUI(resolved, pref);

        try {
            window.dispatchEvent(new CustomEvent('gfx:themechange', {
                detail: { theme: resolved, preference: pref }
            }));
        } catch (e) {}

        return resolved;
    }

    function syncToggleUI(resolvedTheme, prefMode) {
        var resolved = resolvedTheme || resolveTheme();
        var pref = prefMode || getPreference();
        var isDark = resolved === 'dark';

        var toggles = document.querySelectorAll('[data-gfx-theme-toggle]');
        for (var i = 0; i < toggles.length; i++) {
            var btn = toggles[i];
            btn.setAttribute('aria-pressed', isDark ? 'true' : 'false');
            var nextLabel = isDark ? 'Switch to Light Mode' : 'Switch to Dark Mode';
            btn.setAttribute('aria-label', nextLabel);
            btn.setAttribute('title', nextLabel);

            var icon = btn.querySelector('[data-gfx-theme-icon]');
            if (icon) {
                icon.className = isDark ? 'fas fa-sun' : 'fas fa-moon';
            }

            var textEl = btn.querySelector('[data-gfx-theme-label]');
            if (textEl) {
                var modeStyle = btn.getAttribute('data-gfx-label-mode') || 'action';
                if (modeStyle === 'state') {
                    textEl.textContent = pref === 'system' ? 'Auto' : (isDark ? 'Dark' : 'Light');
                } else {
                    textEl.textContent = isDark ? 'Light Mode' : 'Dark Mode';
                }
            }

            var pillEl = btn.querySelector('[data-gfx-theme-state]');
            if (pillEl) {
                pillEl.textContent = pref === 'system' ? 'AUTO' : (isDark ? 'DARK' : 'LIGHT');
            }
        }

        var optionBtns = document.querySelectorAll('[data-gfx-theme-option]');
        for (var j = 0; j < optionBtns.length; j++) {
            var opt = optionBtns[j];
            var optVal = opt.getAttribute('data-gfx-theme-option');
            var isActive = optVal === pref;
            opt.classList.toggle('active', isActive);
            opt.setAttribute('aria-checked', isActive ? 'true' : 'false');
        }

        var statusLabels = document.querySelectorAll('[data-gfx-theme-status-text]');
        var statusText = pref === 'system'
            ? ('Following device theme (' + (isDark ? 'Dark' : 'Light') + ')')
            : (isDark ? 'Always Dark' : 'Always Light');
        for (var k = 0; k < statusLabels.length; k++) {
            statusLabels[k].textContent = statusText;
        }
    }

    function toggleTheme() {
        var current = resolveTheme();
        return applyTheme(current === 'dark' ? 'light' : 'dark', true);
    }

    function bindSystemListener() {
        if (!window.matchMedia) return;
        mediaQuery = window.matchMedia('(prefers-color-scheme: dark)');
        var onSystemChange = function () {
            if (getPreference() === 'system') {
                applyTheme('system', false);
            }
        };
        if (typeof mediaQuery.addEventListener === 'function') {
            mediaQuery.addEventListener('change', onSystemChange);
        } else if (typeof mediaQuery.addListener === 'function') {
            mediaQuery.addListener(onSystemChange);
        }
    }

    window.GfxTheme = {
        get: function () { return resolveTheme(); },
        getPreference: getPreference,
        getSystem: getSystemTheme,
        set: function (mode) { return applyTheme(mode, true); },
        toggle: toggleTheme,
        syncUI: function () { syncToggleUI(resolveTheme(), getPreference()); },
        refresh: function () { if (resolveTheme() === 'dark' && document.body) sweepSubtree(document.body); }
    };
    window.toggleGfxTheme = toggleTheme;

    bindSystemListener();
    applyTheme(getPreference(), false);

    document.addEventListener('click', function (e) {
        var optBtn = e.target && e.target.closest ? e.target.closest('[data-gfx-theme-option]') : null;
        if (optBtn) {
            e.preventDefault();
            var chosen = optBtn.getAttribute('data-gfx-theme-option');
            if (chosen === 'system' || chosen === 'light' || chosen === 'dark') {
                applyTheme(chosen, true);
            }
            return;
        }

        var btn = e.target && e.target.closest ? e.target.closest('[data-gfx-theme-toggle]') : null;
        if (!btn) return;
        e.preventDefault();
        toggleTheme();
    });

    document.addEventListener('DOMContentLoaded', function () {
        applyTheme(getPreference(), false);
    });

    window.addEventListener('load', function () {
        if (resolveTheme() === 'dark' && document.body) {
            sweepSubtree(document.body);
        }
    });

    window.addEventListener('storage', function (e) {
        if (e && e.key === STORAGE_KEY) {
            applyTheme(getPreference(), false);
        }
    });
})();
