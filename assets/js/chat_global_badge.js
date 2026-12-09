/**
 * assets/js/chat_global_badge.js
 * Keeps the top-bar Team Chat unread badge live across all dashboard pages
 * and powers the optimized slide-over Quick-Chat Drawer without leaving the current page.
 *
 * Features:
 * - GPU-accelerated slide drawer + instant cached conversation render
 * - Fast 1.5s delta `sync` when drawer is open (and immediate warm-up on page load)
 * - Cross-tab BroadcastChannel real-time synchronization
 * - Emoji picker, file attachments, drag-and-drop & clipboard image paste
 * - Client-side raster image optimization (max 1920px WebP/JPEG) before upload
 * - Optimized 520px WebP lazy-loaded thumbnails with aspect-ratio skeletons & progressive Lightbox
 * - Bottom-anchored thread open (zero slide-from-top) + reverse-infinite lazy loading on scroll up
 * - Surgical DOM updates (no full innerHTML wipe on poll)
 */
(function () {
    'use strict';

    // On the full team_chat.php page, team_chat.js owns live sync & badge updates.
    if (window.GFX_CHAT_BOOT) return;

    const API_URL = 'chat_api.php';
    const PAGE_SIZE = 25;
    const CLIENT_IMG_MAX_EDGE = 1920;
    const CLIENT_IMG_QUALITY = 0.84;
    const CLIENT_OPTIMIZABLE_MIMES = new Set(['image/jpeg', 'image/png', 'image/webp', 'image/bmp']);
    const BLOCKED_FILE_EXTS = new Set([
        'php', 'phtml', 'phar', 'exe', 'msi', 'bat', 'cmd', 'com', 'scr', 'dll', 'sh', 'bash',
        'ps1', 'vbs', 'js', 'mjs', 'cjs', 'jar', 'html', 'htm', 'xhtml', 'hta', 'jsp', 'asp',
        'aspx', 'cgi', 'pl', 'py', 'rb', 'apk', 'ipa', 'dmg', 'app', 'lnk', 'reg', 'swf', 'svgz',
    ]);
    const QUICK_EMOJIS = ['👍', '❤️', '🔥', '😂', '🎉', '👀', '✅', '🙏', '🚀', '👏', '💡', '⚡', '😊', '😎', '🤝', '📌', '🎨', '💻'];

    let csrfToken = '';
    let myUserId = 0;
    let latestEventId = 0;
    let conversations = [];
    let activeConvId = 0;
    let activeMessages = [];
    let hasMore = false;
    let isLoadingOlder = false;
    let lazyLoadReady = false;
    let pinnedToBottom = true;
    let threadToken = 0;
    let lightboxToken = 0;
    let drawerOpen = false;
    let pollTimer = null;
    let syncInFlight = false;
    let summaryInFlight = false;
    let quickSending = false;
    let lastTypingSentAt = 0;
    let bc = null;
    let imgObserver = null;
    let topObserver = null;
    let stagedFiles = [];
    const stagedPreviewUrls = new Map();
    const pendingOptimizations = new Set();
    const threadCache = new Map(); // convId -> { messages, hasMore }

    // ── Utilities ─────────────────────────────────────────────────────────────
    function esc(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function formatBytes(bytes) {
        if (!bytes) return '0 B';
        const k = 1024;
        const sizes = ['B', 'KB', 'MB', 'GB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i];
    }

    function formatTime(dtStr) {
        if (!dtStr) return '';
        const d = new Date(String(dtStr).replace(' ', 'T'));
        if (isNaN(d.getTime())) return '';
        return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    }

    function formatShortDate(dtStr) {
        if (!dtStr) return '';
        const d = new Date(String(dtStr).replace(' ', 'T'));
        if (isNaN(d.getTime())) return '';
        const today = new Date();
        const yest = new Date();
        yest.setDate(today.getDate() - 1);
        if (d.toDateString() === today.toDateString()) return formatTime(dtStr);
        if (d.toDateString() === yest.toDateString()) return 'Yesterday';
        return d.toLocaleDateString([], { month: 'short', day: 'numeric' });
    }

    function formatDayHeader(dtStr) {
        if (!dtStr) return '';
        const d = new Date(String(dtStr).replace(' ', 'T'));
        if (isNaN(d.getTime())) return '';
        const today = new Date();
        const yest = new Date();
        yest.setDate(today.getDate() - 1);
        if (d.toDateString() === today.toDateString()) return 'Today';
        if (d.toDateString() === yest.toDateString()) return 'Yesterday';
        return d.toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric' });
    }

    function fileIconClass(filename, mimeType) {
        const ext = String(filename || '').split('.').pop().toLowerCase();
        const mime = String(mimeType || '').toLowerCase();
        if (mime.startsWith('image/') && ext !== 'svg') return 'fa-image';
        if (mime.startsWith('video/') || ['mp4', 'webm', 'mov', 'm4v'].includes(ext)) return 'fa-file-video';
        if (mime.startsWith('audio/') || ['mp3', 'wav', 'ogg', 'm4a', 'aac', 'flac'].includes(ext)) return 'fa-file-audio';
        if (ext === 'pdf' || mime === 'application/pdf') return 'fa-file-pdf';
        if (['doc', 'docx', 'odt', 'rtf'].includes(ext)) return 'fa-file-word';
        if (['xls', 'xlsx', 'ods', 'csv'].includes(ext)) return 'fa-file-excel';
        if (['ppt', 'pptx', 'odp'].includes(ext)) return 'fa-file-powerpoint';
        if (['zip', 'rar', '7z', 'tar', 'gz'].includes(ext)) return 'fa-file-archive';
        if (['psd', 'ai', 'eps', 'cdr', 'indd', 'fig', 'xd', 'sketch', 'aep', 'prproj', 'afdesign', 'afphoto', 'svg'].includes(ext)) return 'fa-palette';
        return 'fa-file-alt';
    }

    function formatBody(rawText) {
        let safe = esc(rawText || '');
        safe = safe.replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>');
        safe = safe.replace(/#task-(\d+)\b/gi, '<a class="tc-q-chip" href="task_details.php?id=$1" target="_blank">#task-$1</a>');
        safe = safe.replace(/#(?:project|proj)-(\d+)\b/gi, '<a class="tc-q-chip" href="project_details.php?id=$1" target="_blank">#project-$1</a>');
        safe = safe.replace(/@([a-zA-Z0-9_.\-]{2,50})/g, '<span class="tc-q-mention">@$1</span>');
        return safe;
    }

    function showToastMsg(msg, isError = false) {
        if (typeof window.showToast === 'function') {
            window.showToast(msg, isError ? 'error' : 'success');
            return;
        }
        const t = document.createElement('div');
        t.style.cssText = 'position:fixed;bottom:20px;right:20px;background:#fff;border:1px solid #e2e8f0;border-left:4px solid ' + (isError ? '#dc2626' : '#024442') + ';padding:10px 14px;border-radius:10px;box-shadow:0 8px 24px rgba(0,0,0,.14);font-size:12.5px;font-weight:600;z-index:11200;color:#0f172a;';
        t.textContent = msg;
        document.body.appendChild(t);
        setTimeout(() => t.remove(), 3000);
    }

    function updateBadge(count) {
        const badge = document.getElementById('headerChatUnreadBadge');
        if (!badge) return;
        const n = Number(count || 0);
        if (n > 0) {
            badge.textContent = n > 99 ? '99+' : String(n);
            badge.style.display = 'inline-flex';
        } else {
            badge.style.display = 'none';
        }
    }

    function recalcUnread() {
        let total = 0;
        conversations.forEach((c) => {
            if (c.notify_level !== 'muted') total += Number(c.unread_count || 0);
        });
        updateBadge(total);
        if (bc) {
            try { bc.postMessage({ type: 'unread_sync', total_unread: total }); } catch (e) {}
        }
    }

    function sortConversations() {
        conversations.sort((a, b) => {
            if ((b.is_pinned || 0) !== (a.is_pinned || 0)) return (b.is_pinned || 0) - (a.is_pinned || 0);
            const ta = new Date(String(a.last_message_at || '').replace(' ', 'T')).getTime() || 0;
            const tb = new Date(String(b.last_message_at || '').replace(' ', 'T')).getTime() || 0;
            return tb - ta;
        });
    }

    function cacheActiveThread() {
        if (!activeConvId) return;
        threadCache.set(activeConvId, {
            messages: activeMessages.slice(-50),
            hasMore,
        });
        if (threadCache.size > 12) {
            const oldestKey = threadCache.keys().next().value;
            threadCache.delete(oldestKey);
        }
    }

    // ── Client-Side Image Optimization ───────────────────────────────────────
    function swapFilenameExt(name, newExt) {
        const clean = String(name || 'image');
        const dot = clean.lastIndexOf('.');
        const base = dot > 0 ? clean.slice(0, dot) : clean;
        return `${base}.${newExt}`;
    }

    async function optimizeImageFileClient(file) {
        const mime = String(file.type || '').toLowerCase();
        if (!CLIENT_OPTIMIZABLE_MIMES.has(mime)) return file;
        if (mime !== 'image/bmp' && file.size < 50 * 1024) return file;

        let bitmap = null;
        let fallbackImg = null;
        let tempUrl = null;
        try {
            let srcW = 0;
            let srcH = 0;
            if (typeof createImageBitmap === 'function') {
                bitmap = await createImageBitmap(file);
                srcW = bitmap.width;
                srcH = bitmap.height;
            } else {
                tempUrl = URL.createObjectURL(file);
                fallbackImg = await new Promise((resolve, reject) => {
                    const im = new Image();
                    im.onload = () => resolve(im);
                    im.onerror = reject;
                    im.src = tempUrl;
                });
                srcW = fallbackImg.naturalWidth;
                srcH = fallbackImg.naturalHeight;
            }

            if (!srcW || !srcH) return file;
            const longest = Math.max(srcW, srcH);
            const scale = longest > CLIENT_IMG_MAX_EDGE ? (CLIENT_IMG_MAX_EDGE / longest) : 1;
            const dstW = Math.max(1, Math.round(srcW * scale));
            const dstH = Math.max(1, Math.round(srcH * scale));

            const canvas = document.createElement('canvas');
            canvas.width = dstW;
            canvas.height = dstH;
            const ctx = canvas.getContext('2d');
            if (!ctx) return file;
            ctx.drawImage(bitmap || fallbackImg, 0, 0, dstW, dstH);

            let blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/webp', CLIENT_IMG_QUALITY));
            let targetExt = 'webp';
            if (!blob || blob.type !== 'image/webp') {
                blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', CLIENT_IMG_QUALITY));
                targetExt = 'jpg';
            }
            if (!blob) return file;

            if (scale >= 1 && mime !== 'image/bmp' && blob.size >= file.size * 0.95) {
                return file;
            }

            const opt = new File([blob], swapFilenameExt(file.name, targetExt), {
                type: blob.type,
                lastModified: file.lastModified || Date.now(),
            });
            opt._optimizedFrom = file.size;
            return opt;
        } catch (err) {
            return file;
        } finally {
            if (bitmap && typeof bitmap.close === 'function') {
                try { bitmap.close(); } catch (e) {}
            }
            if (tempUrl) {
                try { URL.revokeObjectURL(tempUrl); } catch (e) {}
            }
        }
    }

    function revokeStagedPreviews() {
        stagedPreviewUrls.forEach((url) => {
            try { URL.revokeObjectURL(url); } catch (e) {}
        });
        stagedPreviewUrls.clear();
    }

    function clearStagedFiles() {
        revokeStagedPreviews();
        stagedFiles = [];
        const fileInp = document.getElementById('tcQuickFileInput');
        if (fileInp) fileInp.value = '';
        renderStagedFiles();
    }

    function addStagedFiles(fileList) {
        const arr = Array.from(fileList || []);
        for (const f of arr) {
            if (stagedFiles.length >= 5) {
                showToastMsg('Maximum 5 attachments per message.', true);
                break;
            }
            const ext = String(f.name || '').split('.').pop().toLowerCase();
            if (!ext || BLOCKED_FILE_EXTS.has(ext)) {
                showToastMsg(`File type (.${ext || 'unknown'}) is blocked for security reasons.`, true);
                continue;
            }
            if (f.size > 25 * 1024 * 1024) {
                showToastMsg(`${f.name} exceeds 25 MB limit.`, true);
                continue;
            }
            stagedFiles.push(f);
            const mime = String(f.type || '').toLowerCase();
            if (CLIENT_OPTIMIZABLE_MIMES.has(mime)) {
                const p = optimizeImageFileClient(f).then((opt) => {
                    if (opt !== f) {
                        const idx = stagedFiles.indexOf(f);
                        if (idx !== -1) {
                            const oldUrl = stagedPreviewUrls.get(f);
                            if (oldUrl) {
                                stagedPreviewUrls.delete(f);
                                stagedPreviewUrls.set(opt, oldUrl);
                            }
                            stagedFiles[idx] = opt;
                            renderStagedFiles();
                        }
                    }
                }).finally(() => {
                    pendingOptimizations.delete(p);
                });
                pendingOptimizations.add(p);
            }
        }
        renderStagedFiles();
    }

    function renderStagedFiles() {
        const strip = document.getElementById('tcQuickUploadStrip');
        if (!strip) return;
        if (!stagedFiles.length) {
            strip.style.display = 'none';
            strip.innerHTML = '';
            return;
        }
        strip.style.display = 'flex';
        strip.innerHTML = stagedFiles.map((f, idx) => {
            const isImg = String(f.type || '').startsWith('image/') && f.type !== 'image/svg+xml';
            let preview = `<i class="fas fa-paperclip" style="color:#024442;font-size:11px;"></i>`;
            if (isImg) {
                let url = stagedPreviewUrls.get(f);
                if (!url) {
                    url = URL.createObjectURL(f);
                    stagedPreviewUrls.set(f, url);
                }
                preview = `<img class="tc-qstaged-thumb" src="${esc(url)}" alt="">`;
            }
            const optTag = f._optimizedFrom && f.size < f._optimizedFrom
                ? `<span class="tc-qstaged-opt">Opt</span>`
                : '';
            return `
                <span class="tc-qstaged-chip">
                    ${preview}
                    <span class="tc-qstaged-name">${esc(f.name)}</span>
                    <span class="tc-qstaged-sz">${esc(formatBytes(f.size))}</span>
                    ${optTag}
                    <button type="button" data-qremove-file="${idx}" aria-label="Remove">&times;</button>
                </span>
            `;
        }).join('');
    }

    // ── Lazy Image Loading & Progressive Lightbox ────────────────────────────
    function computeThumbBox(rawW, rawH) {
        const w = Number(rawW) || 0;
        const h = Number(rawH) || 0;
        if (w <= 0 || h <= 0) {
            return { known: false, style: 'width:196px;aspect-ratio:4/3;', w: 196, h: 147 };
        }
        const maxW = 228;
        const maxH = 190;
        const scale = Math.min(1, maxW / w, maxH / h);
        const dispW = Math.max(96, Math.round(w * scale));
        const dispH = Math.max(72, Math.round(h * scale));
        return { known: true, style: `width:${dispW}px;aspect-ratio:${w}/${h};`, w: dispW, h: dispH };
    }

    function activateLazyImage(img) {
        if (!img || !img.dataset.src) return;
        const src = img.dataset.src;
        img.removeAttribute('data-src');
        const wrap = img.closest('.tc-qatt-img');
        const hadUnknownDims = wrap && wrap.dataset.dimsUnknown === '1';

        const finish = () => {
            img.classList.add('is-loaded');
            if (wrap) {
                wrap.classList.remove('is-loading');
                if (hadUnknownDims && img.naturalWidth > 0 && img.naturalHeight > 0) {
                    const box = computeThumbBox(img.naturalWidth, img.naturalHeight);
                    wrap.setAttribute('style', box.style);
                    wrap.removeAttribute('data-dims-unknown');
                }
            }
            if (hadUnknownDims && pinnedToBottom) {
                const scroller = document.getElementById('tcQuickMsgs');
                if (scroller) scroller.scrollTop = scroller.scrollHeight;
            }
        };

        img.addEventListener('load', () => {
            if (typeof img.decode === 'function') img.decode().then(finish).catch(finish);
            else finish();
        }, { once: true });

        img.addEventListener('error', () => {
            const fb = img.dataset.fallbackSrc;
            if (fb && img.src !== fb) {
                img.removeAttribute('data-fallback-src');
                img.src = fb;
                return;
            }
            if (wrap) wrap.classList.remove('is-loading');
        }, { once: true });

        img.src = src;
        if (img.complete && img.naturalWidth > 0) finish();
    }

    function observeLazyImages(container) {
        if (!container) return;
        const imgs = container.querySelectorAll('img.tc-qlazy-img[data-src]');
        if (!imgs.length) return;
        if (imgObserver) {
            imgs.forEach((img) => imgObserver.observe(img));
        } else {
            imgs.forEach((img) => activateLazyImage(img));
        }
    }

    function openQuickLightbox(thumbSrc, fullSrc, name, dlUrl) {
        const token = ++lightboxToken;
        const lb = document.getElementById('tcQuickLightbox');
        const imgEl = document.getElementById('tcQuickLbImg');
        const capEl = document.getElementById('tcQuickLbCap');
        const dlEl = document.getElementById('tcQuickLbDl');
        const spEl = document.getElementById('tcQuickLbSpin');
        if (!lb || !imgEl) return;

        capEl.textContent = name || '';
        dlEl.href = dlUrl || fullSrc || thumbSrc;
        const target = fullSrc || thumbSrc;

        if (thumbSrc && thumbSrc !== target) {
            imgEl.src = thumbSrc;
            imgEl.classList.add('is-upgrading');
            spEl.style.display = 'inline-block';
            const loader = new Image();
            loader.onload = () => {
                if (token !== lightboxToken) return;
                imgEl.src = target;
                imgEl.classList.remove('is-upgrading');
                spEl.style.display = 'none';
            };
            loader.onerror = () => {
                if (token !== lightboxToken) return;
                imgEl.classList.remove('is-upgrading');
                spEl.style.display = 'none';
            };
            loader.src = target;
        } else {
            imgEl.classList.remove('is-upgrading');
            spEl.style.display = 'none';
            imgEl.src = target;
        }
        lb.classList.add('open');
    }

    function closeQuickLightbox() {
        lightboxToken++;
        const lb = document.getElementById('tcQuickLightbox');
        if (lb) lb.classList.remove('open');
    }

    // ── Drawer DOM & Isolated Styles ─────────────────────────────────────────
    function ensureDrawerDOM() {
        if (document.getElementById('tcQuickDrawer')) return;

        if (!document.getElementById('tcQuickStyle')) {
            const st = document.createElement('style');
            st.id = 'tcQuickStyle';
            st.textContent = `
                .tc-quick-backdrop{position:fixed;inset:0;background:rgba(15,23,42,.36);z-index:10400;opacity:0;pointer-events:none;transition:opacity .2s ease}
                .tc-quick-backdrop.open{opacity:1;pointer-events:auto}
                .tc-quick-drawer{position:fixed;top:0;right:0;width:400px;max-width:100vw;height:100vh;height:100dvh;background:#fff;box-shadow:-10px 0 34px rgba(15,23,42,.18);z-index:10401;display:flex;flex-direction:column;transform:translate3d(100%,0,0);will-change:transform;transition:transform .22s cubic-bezier(.16,1,.3,1);font-family:-apple-system,BlinkMacSystemFont,"Inter","Segoe UI",Roboto,sans-serif;color:#0f172a}
                .tc-quick-drawer.open{transform:translate3d(0,0,0)}
                .tc-quick-head{padding:13px 15px;background:#024442;color:#fff;display:flex;align-items:center;justify-content:space-between;flex-shrink:0}
                .tc-quick-head-title{font-size:14.5px;font-weight:800;display:flex;align-items:center;gap:8px}
                .tc-quick-head-actions{display:flex;align-items:center;gap:6px}
                .tc-quick-head-actions a,.tc-quick-head-actions button{border:none;background:rgba(255,255,255,.14);color:#fff;border-radius:8px;padding:5px 10px;font-size:12px;font-weight:700;cursor:pointer;text-decoration:none}
                .tc-quick-head-actions a:hover,.tc-quick-head-actions button:hover{background:rgba(255,255,255,.25)}
                .tc-quick-body{flex:1;overflow:hidden;display:flex;flex-direction:column;min-height:0;position:relative}
                .tc-quick-list-wrap{display:flex;flex-direction:column;height:100%;min-height:0}
                .tc-quick-search{padding:9px 10px 6px;border-bottom:1px solid #f1f5f9;flex-shrink:0}
                .tc-quick-search input{width:100%;height:34px;border:1px solid #e2e8f0;border-radius:9px;padding:0 11px;font-size:13px;background:#f8fafc;outline:none;box-sizing:border-box}
                .tc-quick-search input:focus{border-color:#024442;background:#fff}
                .tc-quick-list{flex:1;overflow-y:auto;padding:6px 8px 12px}
                .tc-quick-row{display:flex;align-items:center;gap:10px;padding:8px 10px;border-radius:10px;cursor:pointer;margin-bottom:2px;transition:background .12s}
                .tc-quick-row:hover{background:#f1f5f9}
                .tc-quick-row.unread .tc-quick-name{font-weight:800}
                .tc-quick-av{width:36px;height:36px;border-radius:10px;background:#eaf5f4;color:#024442;font-weight:800;font-size:12.5px;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;overflow:hidden;position:relative}
                .tc-quick-av.dm{border-radius:50%}
                .tc-quick-av img{width:100%;height:100%;object-fit:cover;display:block}
                .tc-quick-meta{flex:1;min-width:0}
                .tc-quick-top{display:flex;align-items:center;justify-content:space-between;gap:6px}
                .tc-quick-name{font-size:13px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
                .tc-quick-time{font-size:10.5px;color:#94a3b8;flex-shrink:0}
                .tc-quick-prev{font-size:11.5px;color:#64748b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;margin-top:2px}
                .tc-quick-pill{min-width:19px;height:19px;padding:0 5px;border-radius:999px;background:#024442;color:#b8f35a;font-size:10.5px;font-weight:800;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0}
                .tc-quick-thread{display:none;flex-direction:column;height:100%;min-height:0;position:relative}
                .tc-quick-thread.active{display:flex}
                .tc-quick-drop{display:none;position:absolute;inset:10px;background:rgba(2,68,66,.9);border:2px dashed #b8f35a;border-radius:12px;z-index:30;align-items:center;justify-content:center;flex-direction:column;gap:6px;color:#fff;font-size:13.5px;font-weight:700;pointer-events:none}
                .tc-quick-drop.visible{display:flex}
                .tc-quick-tbar{padding:9px 12px;border-bottom:1px solid #e6ecf1;display:flex;align-items:center;justify-content:space-between;background:#f8fafc;flex-shrink:0}
                .tc-quick-tbar-left{display:flex;align-items:center;gap:8px;min-width:0}
                .tc-quick-back{border:none;background:#e2e8f0;color:#0f172a;width:28px;height:28px;border-radius:8px;cursor:pointer;flex-shrink:0}
                .tc-quick-msgs{flex:1;overflow-y:auto;overflow-x:hidden;padding:10px 12px;background:#f7f9fb;scroll-behavior:auto !important;overflow-anchor:auto;overscroll-behavior-y:contain;position:relative}
                .tc-qtop-sentinel{height:1px;width:100%;pointer-events:none}
                .tc-qolder-loader{display:none;align-items:center;justify-content:center;gap:7px;padding:4px 8px 10px;font-size:11px;font-weight:600;color:#94a3b8}
                .tc-qspin{width:13px;height:13px;border-radius:50%;border:2px solid #e2e8f0;border-top-color:#024442;animation:tcQSpin .7s linear infinite}
                @keyframes tcQSpin{to{transform:rotate(360deg)}}
                .tc-quick-msglist{display:flex;flex-direction:column;gap:7px}
                .tc-qdate{text-align:center;font-size:10.5px;font-weight:600;color:#94a3b8;margin:6px 0 2px}
                .tc-qmsg{max-width:86%;padding:8px 11px 6px;border-radius:14px 14px 14px 4px;font-size:13px;line-height:1.45;word-break:break-word;background:#fff;border:1px solid #e6ecf1;align-self:flex-start;box-shadow:0 1px 2px rgba(15,23,42,.03)}
                .tc-qmsg.mine{background:#024442;color:#fff;border-color:#024442;align-self:flex-end;border-radius:14px 14px 4px 14px}
                .tc-qmsg.deleted{background:#eef2f6;border-color:#e2e8f0;color:#94a3b8;font-style:italic}
                .tc-qmsg-author{font-size:10.5px;font-weight:700;color:#475569;margin-bottom:2px}
                .tc-qmsg-body{white-space:pre-wrap}
                .tc-qmsg-body a{color:#024442;text-decoration:underline;font-weight:500}
                .tc-qmsg.mine .tc-qmsg-body a{color:#b8f35a}
                .tc-q-mention{display:inline-block;background:#fef3c7;color:#92400e;font-weight:600;padding:0 4px;border-radius:4px}
                .tc-qmsg.mine .tc-q-mention{background:rgba(184,243,90,.22);color:#b8f35a}
                .tc-q-chip{display:inline-block;background:#eef6f5;color:#024442!important;padding:0 5px;border-radius:5px;font-size:11.5px;font-weight:600;text-decoration:none!important}
                .tc-qmsg.mine .tc-q-chip{background:rgba(255,255,255,.15);color:#b8f35a!important}
                .tc-qmsg-meta{display:flex;justify-content:flex-end;gap:4px;margin-top:3px;font-size:9.5px;color:#94a3b8;line-height:1}
                .tc-qmsg.mine .tc-qmsg-meta{color:rgba(255,255,255,.65)}
                .tc-qmsg-system{text-align:center;font-size:11px;color:#94a3b8;margin:4px 0;padding:0 8px;line-height:1.4;align-self:center}
                .tc-qatts{display:flex;flex-wrap:wrap;gap:6px;margin-top:5px}
                .tc-qatt-img{position:relative;max-width:228px;min-width:96px;min-height:72px;border-radius:9px;overflow:hidden;cursor:pointer;background:rgba(15,23,42,.06)}
                .tc-qmsg.mine .tc-qatt-img{background:rgba(255,255,255,.12)}
                .tc-qatt-img.is-loading::before{content:"";position:absolute;inset:0;background:linear-gradient(90deg,rgba(148,163,184,.12) 25%,rgba(148,163,184,.24) 50%,rgba(148,163,184,.12) 75%);background-size:200% 100%;animation:tcQShimmer 1.3s ease-in-out infinite;pointer-events:none}
                @keyframes tcQShimmer{0%{background-position:200% 0}100%{background-position:-200% 0}}
                .tc-qatt-img img{display:block;width:100%;height:100%;max-height:190px;object-fit:cover;opacity:0;transition:opacity .2s ease}
                .tc-qatt-img img.is-loaded{opacity:1}
                .tc-qatt-file{display:inline-flex;align-items:center;gap:7px;padding:6px 8px;border-radius:8px;background:#f8fafc;border:1px solid #e2e8f0;color:#0f172a!important;text-decoration:none!important;max-width:225px;font-size:11.5px}
                .tc-qmsg.mine .tc-qatt-file{background:rgba(255,255,255,.14);border-color:rgba(255,255,255,.2);color:#fff!important}
                .tc-qatt-fname{font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:155px}
                .tc-qatt-fsz{font-size:10px;opacity:.75}
                .tc-qatt-media{max-width:230px;width:100%;border-radius:9px;overflow:hidden;background:rgba(15,23,42,.08)}
                .tc-qatt-media video{display:block;width:100%;max-height:175px;background:#000}
                .tc-qatt-media audio{display:block;width:100%;height:34px}
                .tc-qscroll-btn{position:sticky;bottom:8px;left:50%;transform:translateX(-50%);border:none;background:#024442;color:#fff;padding:5px 12px;border-radius:999px;font-size:11.5px;font-weight:600;box-shadow:0 4px 12px rgba(2,68,66,.26);cursor:pointer;display:none;z-index:10}
                .tc-qtyping{padding:3px 12px 4px;font-size:11px;font-weight:500;color:#024442;background:#f7f9fb}
                .tc-qtyping:empty{display:none}
                .tc-quick-composer-wrap{border-top:1px solid #e6ecf1;background:#fff;padding:8px 10px calc(9px + env(safe-area-inset-bottom,0px));position:relative;flex-shrink:0}
                .tc-qemoji-pop{display:none;position:absolute;bottom:calc(100% + 5px);left:10px;background:#fff;border:1px solid #e2e8f0;border-radius:12px;box-shadow:0 10px 26px rgba(15,23,42,.14);padding:7px;flex-wrap:wrap;gap:3px;width:236px;z-index:25}
                .tc-qemoji-pop.open{display:flex}
                .tc-qemoji-pop button{width:32px;height:32px;border:none;background:transparent;border-radius:7px;font-size:16px;cursor:pointer}
                .tc-qemoji-pop button:hover{background:#f1f5f9}
                .tc-qupload-strip{display:none;flex-wrap:wrap;gap:5px;margin-bottom:7px}
                .tc-qstaged-chip{display:inline-flex;align-items:center;gap:5px;padding:3px 7px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:7px;font-size:11px;max-width:100%}
                .tc-qstaged-thumb{width:20px;height:20px;border-radius:4px;object-fit:cover;flex-shrink:0}
                .tc-qstaged-name{max-width:120px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:600}
                .tc-qstaged-sz{color:#64748b;font-size:10px}
                .tc-qstaged-opt{font-size:9.5px;font-weight:700;background:#eef6f5;color:#024442;padding:1px 4px;border-radius:4px}
                .tc-qstaged-chip button{border:none;background:none;color:#dc2626;cursor:pointer;font-weight:800;font-size:13px;padding:0 2px}
                .tc-quick-form{display:flex;align-items:center;gap:4px;background:#f7f9fb;border:1px solid #e2e8f0;border-radius:12px;padding:4px 5px}
                .tc-quick-form:focus-within{border-color:#024442;background:#fff}
                .tc-qtool-btn{border:none;background:transparent;color:#64748b;width:31px;height:31px;border-radius:8px;cursor:pointer;font-size:14px;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0}
                .tc-qtool-btn:hover{background:#eef2f6;color:#024442}
                .tc-quick-form input[type="text"]{flex:1;min-width:0;height:32px;border:none;background:transparent;padding:0 4px;font-size:15px;outline:none;color:#0f172a}
                .tc-qsend-btn{border:none;background:transparent;color:#024442;width:32px;height:32px;border-radius:8px;cursor:pointer;font-size:15px;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0}
                .tc-qsend-btn:hover{color:#035c59}
                .tc-qsend-btn:disabled{opacity:.4;cursor:not-allowed}
                .tc-quick-lb{display:none;position:fixed;inset:0;background:rgba(15,23,42,.75);backdrop-filter:blur(4px);z-index:11100;align-items:center;justify-content:center;padding:16px}
                .tc-quick-lb.open{display:flex}
                .tc-quick-lb-close{position:absolute;top:16px;right:20px;border:none;background:rgba(255,255,255,.18);color:#fff;width:36px;height:36px;border-radius:50%;font-size:20px;cursor:pointer}
                .tc-quick-lb-inner{display:flex;flex-direction:column;align-items:center;gap:10px;max-width:92vw;max-height:90vh}
                .tc-quick-lb-stage{position:relative;display:flex;align-items:center;justify-content:center}
                .tc-quick-lb-inner img{max-width:90vw;max-height:78vh;border-radius:10px;box-shadow:0 18px 40px rgba(0,0,0,.45);transition:filter .2s}
                .tc-quick-lb-inner img.is-upgrading{filter:blur(1.5px)}
                .tc-quick-lb-spin{position:absolute;width:26px;height:26px;border-radius:50%;border:3px solid rgba(255,255,255,.25);border-top-color:#b8f35a;animation:tcQSpin .7s linear infinite}
                .tc-quick-lb-bar{display:flex;align-items:center;gap:14px;color:#fff;font-size:12.5px}
                .tc-quick-lb-bar a{color:#b8f35a;font-weight:700;text-decoration:none}
            `;
            document.head.appendChild(st);
        }

        const backdrop = document.createElement('div');
        backdrop.id = 'tcQuickBackdrop';
        backdrop.className = 'tc-quick-backdrop';
        backdrop.addEventListener('click', closeDrawer);

        const drawer = document.createElement('div');
        drawer.id = 'tcQuickDrawer';
        drawer.className = 'tc-quick-drawer';
        drawer.innerHTML = `
            <div class="tc-quick-head">
                <div class="tc-quick-head-title"><i class="fas fa-comments" style="color:#b8f35a;"></i> Team Chat</div>
                <div class="tc-quick-head-actions">
                    <a href="team_chat.php" id="tcQuickExpandLink"><i class="fas fa-expand-alt"></i> Full View</a>
                    <button type="button" id="tcQuickCloseBtn" title="Close">&times;</button>
                </div>
            </div>
            <div class="tc-quick-body">
                <div class="tc-quick-list-wrap" id="tcQuickListWrap">
                    <div class="tc-quick-search">
                        <input type="text" id="tcQuickFilterInput" placeholder="Filter channels & people…" autocomplete="off">
                    </div>
                    <div class="tc-quick-list" id="tcQuickList"></div>
                </div>
                <div class="tc-quick-thread" id="tcQuickThread">
                    <div class="tc-quick-drop" id="tcQuickDropOverlay">
                        <i class="fas fa-cloud-upload-alt" style="font-size:28px;color:#b8f35a;"></i>
                        <span>Drop files to attach</span>
                    </div>
                    <div class="tc-quick-tbar">
                        <div class="tc-quick-tbar-left">
                            <button type="button" class="tc-quick-back" id="tcQuickBackBtn" title="Back"><i class="fas fa-arrow-left"></i></button>
                            <strong id="tcQuickThreadTitle" style="font-size:13.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">Chat</strong>
                        </div>
                        <a id="tcQuickOpenConv" href="team_chat.php" style="font-size:11.5px;font-weight:700;color:#024442;text-decoration:none;">Open &rarr;</a>
                    </div>
                    <div class="tc-quick-msgs" id="tcQuickMsgs">
                        <div class="tc-qtop-sentinel" id="tcQuickTopSentinel" aria-hidden="true"></div>
                        <div class="tc-qolder-loader" id="tcQuickOlderLoader"><span class="tc-qspin"></span><span>Loading earlier…</span></div>
                        <div class="tc-quick-msglist" id="tcQuickMsgList"></div>
                        <button type="button" class="tc-qscroll-btn" id="tcQuickScrollBtn"><i class="fas fa-arrow-down"></i> New messages</button>
                    </div>
                    <div class="tc-qtyping" id="tcQuickTyping"></div>
                    <div class="tc-quick-composer-wrap" id="tcQuickComposerWrap">
                        <div class="tc-qemoji-pop" id="tcQuickEmojiPop"></div>
                        <div class="tc-qupload-strip" id="tcQuickUploadStrip"></div>
                        <form class="tc-quick-form" id="tcQuickForm">
                            <input type="file" id="tcQuickFileInput" multiple style="display:none;" accept="image/*,video/mp4,video/webm,video/quicktime,audio/*,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.odt,.ods,.odp,.rtf,.txt,.csv,.md,.json,.xml,.zip,.rar,.7z,.tar,.gz,.svg,.psd,.ai,.eps,.cdr,.indd,.fig,.xd,.sketch,.aep,.prproj,.afdesign,.afphoto,.heic,.heif,.tif,.tiff,.ico,.ttf,.otf,.woff,.woff2">
                            <button type="button" class="tc-qtool-btn" id="tcQuickAttachBtn" title="Attach file (or paste/drop image)"><i class="fas fa-paperclip"></i></button>
                            <button type="button" class="tc-qtool-btn" id="tcQuickEmojiBtn" title="Insert emoji"><i class="far fa-smile"></i></button>
                            <input type="text" id="tcQuickInput" placeholder="Write a message…" autocomplete="off">
                            <button type="submit" class="tc-qsend-btn" id="tcQuickSendBtn" title="Send"><i class="fas fa-paper-plane"></i></button>
                        </form>
                    </div>
                </div>
            </div>
        `;

        const lightbox = document.createElement('div');
        lightbox.id = 'tcQuickLightbox';
        lightbox.className = 'tc-quick-lb';
        lightbox.innerHTML = `
            <button type="button" class="tc-quick-lb-close" id="tcQuickLbClose">&times;</button>
            <div class="tc-quick-lb-inner">
                <div class="tc-quick-lb-stage">
                    <img id="tcQuickLbImg" src="" alt="Preview">
                    <span class="tc-quick-lb-spin" id="tcQuickLbSpin" style="display:none;"></span>
                </div>
                <div class="tc-quick-lb-bar">
                    <span id="tcQuickLbCap"></span>
                    <a id="tcQuickLbDl" href="#" download><i class="fas fa-download"></i> Download</a>
                </div>
            </div>
        `;

        document.body.appendChild(backdrop);
        document.body.appendChild(drawer);
        document.body.appendChild(lightbox);

        setupQuickObservers();
        bindDrawerEvents();
    }

    function setupQuickObservers() {
        const scroller = document.getElementById('tcQuickMsgs');
        const sentinel = document.getElementById('tcQuickTopSentinel');
        if (!scroller || !('IntersectionObserver' in window)) return;

        imgObserver = new IntersectionObserver((entries) => {
            entries.forEach((entry) => {
                if (entry.isIntersecting) {
                    const img = entry.target;
                    imgObserver.unobserve(img);
                    activateLazyImage(img);
                }
            });
        }, { root: scroller, rootMargin: '260px 0px', threshold: 0.01 });

        if (sentinel) {
            topObserver = new IntersectionObserver((entries) => {
                entries.forEach((entry) => {
                    if (entry.isIntersecting && lazyLoadReady && hasMore && !isLoadingOlder) {
                        loadOlderQuickMessages();
                    }
                });
            }, { root: scroller, rootMargin: '220px 0px 0px 0px', threshold: 0 });
            topObserver.observe(sentinel);
        }
    }

    function bindDrawerEvents() {
        document.getElementById('tcQuickCloseBtn').addEventListener('click', closeDrawer);
        document.getElementById('tcQuickLbClose').addEventListener('click', closeQuickLightbox);
        document.getElementById('tcQuickLightbox').addEventListener('click', (e) => {
            if (e.target.id === 'tcQuickLightbox') closeQuickLightbox();
        });

        document.getElementById('tcQuickBackBtn').addEventListener('click', () => {
            cacheActiveThread();
            activeConvId = 0;
            activeMessages = [];
            clearStagedFiles();
            document.getElementById('tcQuickEmojiPop').classList.remove('open');
            document.getElementById('tcQuickThread').classList.remove('active');
            document.getElementById('tcQuickListWrap').style.display = 'flex';
            renderQuickList();
            clearActiveConvBeacon();
        });

        document.getElementById('tcQuickFilterInput').addEventListener('input', renderQuickList);

        document.getElementById('tcQuickList').addEventListener('click', (e) => {
            const row = e.target.closest('[data-qconv]');
            if (row) openQuickThread(Number(row.dataset.qconv));
        });

        // Message scroll: pinned tracking + fallback lazy load
        const scroller = document.getElementById('tcQuickMsgs');
        scroller.addEventListener('scroll', () => {
            const dist = scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight;
            pinnedToBottom = dist < 70;
            if (pinnedToBottom) {
                const btn = document.getElementById('tcQuickScrollBtn');
                if (btn && btn.style.display !== 'none') {
                    btn.style.display = 'none';
                    const lastId = activeMessages.length ? activeMessages[activeMessages.length - 1].id : 0;
                    if (lastId > 0 && activeConvId) markQuickRead(activeConvId, lastId);
                }
            }
            if (lazyLoadReady && hasMore && !isLoadingOlder && scroller.scrollTop <= 180) {
                loadOlderQuickMessages();
            }
        }, { passive: true });

        document.getElementById('tcQuickScrollBtn').addEventListener('click', () => {
            pinnedToBottom = true;
            scroller.scrollTop = scroller.scrollHeight;
            document.getElementById('tcQuickScrollBtn').style.display = 'none';
            const lastId = activeMessages.length ? activeMessages[activeMessages.length - 1].id : 0;
            if (lastId > 0 && activeConvId) markQuickRead(activeConvId, lastId);
        });

        // Lightbox click delegation inside thread
        document.getElementById('tcQuickMsgList').addEventListener('click', (e) => {
            const lb = e.target.closest('[data-qlb-src]');
            if (lb) {
                openQuickLightbox(
                    lb.dataset.qlbThumb || lb.dataset.qlbSrc,
                    lb.dataset.qlbSrc,
                    lb.dataset.qlbName || '',
                    lb.dataset.qlbDl || lb.dataset.qlbSrc
                );
            }
        });

        // Emoji picker
        const emojiPop = document.getElementById('tcQuickEmojiPop');
        emojiPop.innerHTML = QUICK_EMOJIS.map((em) => `<button type="button" data-qemoji="${em}">${em}</button>`).join('');

        document.getElementById('tcQuickEmojiBtn').addEventListener('click', (e) => {
            e.stopPropagation();
            emojiPop.classList.toggle('open');
        });
        emojiPop.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-qemoji]');
            if (!btn) return;
            const inp = document.getElementById('tcQuickInput');
            const em = btn.dataset.qemoji;
            const start = inp.selectionStart ?? inp.value.length;
            const end = inp.selectionEnd ?? inp.value.length;
            inp.value = inp.value.slice(0, start) + em + inp.value.slice(end);
            const pos = start + em.length;
            inp.setSelectionRange(pos, pos);
            emojiPop.classList.remove('open');
            inp.focus();
        });
        document.addEventListener('click', (e) => {
            if (!e.target.closest('#tcQuickEmojiPop') && !e.target.closest('#tcQuickEmojiBtn')) {
                emojiPop.classList.remove('open');
            }
        });

        // File attach, remove, paste, drag-and-drop
        document.getElementById('tcQuickAttachBtn').addEventListener('click', () => {
            document.getElementById('tcQuickFileInput').click();
        });
        document.getElementById('tcQuickFileInput').addEventListener('change', (e) => {
            addStagedFiles(e.target.files);
            e.target.value = '';
        });
        document.getElementById('tcQuickUploadStrip').addEventListener('click', (e) => {
            const rem = e.target.closest('[data-qremove-file]');
            if (!rem) return;
            const idx = Number(rem.dataset.qremoveFile);
            const removed = stagedFiles.splice(idx, 1)[0];
            if (removed && stagedPreviewUrls.has(removed)) {
                try { URL.revokeObjectURL(stagedPreviewUrls.get(removed)); } catch (err) {}
                stagedPreviewUrls.delete(removed);
            }
            renderStagedFiles();
        });

        const inpEl = document.getElementById('tcQuickInput');
        inpEl.addEventListener('paste', (e) => {
            const items = e.clipboardData?.items;
            if (!items) return;
            const files = [];
            for (const it of items) {
                if (it.kind === 'file') {
                    const f = it.getAsFile();
                    if (f) files.push(f);
                }
            }
            if (files.length) addStagedFiles(files);
        });
        inpEl.addEventListener('input', () => {
            const now = Date.now();
            if (activeConvId && csrfToken && inpEl.value.length > 0 && (now - lastTypingSentAt) > 3000) {
                lastTypingSentAt = now;
                fetch(`${API_URL}?action=typing`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                    body: JSON.stringify({ conversation_id: activeConvId, is_typing: true }),
                }).catch(() => {});
            }
        });

        const threadPane = document.getElementById('tcQuickThread');
        let dragCount = 0;
        threadPane.addEventListener('dragenter', (e) => {
            e.preventDefault();
            dragCount++;
            if (activeConvId) document.getElementById('tcQuickDropOverlay').classList.add('visible');
        });
        threadPane.addEventListener('dragover', (e) => e.preventDefault());
        threadPane.addEventListener('dragleave', () => {
            dragCount--;
            if (dragCount <= 0) {
                dragCount = 0;
                document.getElementById('tcQuickDropOverlay').classList.remove('visible');
            }
        });
        threadPane.addEventListener('drop', (e) => {
            e.preventDefault();
            dragCount = 0;
            document.getElementById('tcQuickDropOverlay').classList.remove('visible');
            if (activeConvId && e.dataTransfer?.files?.length) addStagedFiles(e.dataTransfer.files);
        });

        // Send message (text + optimized attachments)
        document.getElementById('tcQuickForm').addEventListener('submit', handleQuickSend);
    }

    async function handleQuickSend(e) {
        e.preventDefault();
        if (!activeConvId || quickSending) return;
        const inp = document.getElementById('tcQuickInput');
        const sendBtn = document.getElementById('tcQuickSendBtn');
        const body = inp.value.trim();
        if (!body && !stagedFiles.length) return;

        quickSending = true;
        sendBtn.disabled = true;

        if (pendingOptimizations.size > 0) {
            try { await Promise.all(Array.from(pendingOptimizations)); } catch (err) {}
        }

        const convId = activeConvId;
        const filesSnap = [...stagedFiles];
        inp.value = '';
        clearStagedFiles();
        document.getElementById('tcQuickEmojiPop').classList.remove('open');

        try {
            let res;
            if (filesSnap.length) {
                const fd = new FormData();
                fd.append('conversation_id', convId);
                fd.append('body', body);
                fd.append('csrf_token', csrfToken);
                filesSnap.forEach((f) => fd.append('files[]', f));
                res = await fetch(`${API_URL}?action=send_message`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'X-CSRF-Token': csrfToken },
                    body: fd,
                }).then((r) => r.json());
            } else {
                res = await fetch(`${API_URL}?action=send_message`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': csrfToken,
                    },
                    body: JSON.stringify({ conversation_id: convId, body }),
                }).then((r) => r.json());
            }

            if (res && res.ok && res.message) {
                const msg = { ...res.message, is_mine: true };
                if (res.event_id && res.event_id > latestEventId) latestEventId = res.event_id;
                if (convId === activeConvId && !activeMessages.some((m) => m.id === msg.id)) {
                    activeMessages.push(msg);
                    appendQuickMessageToDom(msg);
                    const scroller = document.getElementById('tcQuickMsgs');
                    if (scroller) {
                        pinnedToBottom = true;
                        scroller.scrollTop = scroller.scrollHeight;
                    }
                    cacheActiveThread();
                }
                const c = conversations.find((x) => x.id === convId);
                if (c) {
                    c.last_message_id = msg.id;
                    c.last_message_at = msg.created_at;
                    c.last_msg_preview = msg.body ? msg.body.slice(0, 90) : '📎 Shared an attachment';
                    sortConversations();
                }
            } else {
                if (!inp.value) inp.value = body;
                if (filesSnap.length && !stagedFiles.length) { stagedFiles = filesSnap; renderStagedFiles(); }
                showToastMsg((res && res.message) || 'Failed to send message.', true);
            }
        } catch (err) {
            if (!inp.value) inp.value = body;
            if (filesSnap.length && !stagedFiles.length) { stagedFiles = filesSnap; renderStagedFiles(); }
            showToastMsg('Network error while sending message.', true);
        } finally {
            quickSending = false;
            sendBtn.disabled = false;
            inp.focus();
        }
    }

    // ── Message Rendering & Surgical DOM Helpers ─────────────────────────────
    function buildQuickMsgHtml(m) {
        if (m.msg_type === 'system') {
            return `<div class="tc-qmsg-system" id="tc-qmsg-${m.id}">${esc(m.body)} · ${esc(formatTime(m.created_at))}</div>`;
        }
        const isMine = !!m.is_mine;
        let attHtml = '';
        if (!m.is_deleted && m.attachments && m.attachments.length) {
            attHtml = `<div class="tc-qatts">` + m.attachments.map((a) => {
                const mime = String(a.mime_type || '').toLowerCase();
                if (a.is_image) {
                    const thumb = a.thumb_url || a.inline_url;
                    const view = a.view_url || a.inline_url;
                    const box = computeThumbBox(a.image_width, a.image_height);
                    return `<div class="tc-qatt-img is-loading" style="${box.style}" ${box.known ? '' : 'data-dims-unknown="1"'} data-qlb-thumb="${esc(thumb)}" data-qlb-src="${esc(view)}" data-qlb-name="${esc(a.original_name)}" data-qlb-dl="${esc(a.url)}">
                        <img class="tc-qlazy-img" data-src="${esc(thumb)}" data-fallback-src="${esc(a.inline_url)}" alt="${esc(a.original_name)}" width="${box.w}" height="${box.h}" decoding="async" loading="lazy">
                    </div>`;
                }
                if (mime === 'video/mp4' || mime === 'video/webm') {
                    return `<div class="tc-qatt-media"><video controls preload="metadata" playsinline src="${esc(a.inline_url)}"></video></div>`;
                }
                if (['audio/mpeg', 'audio/wav', 'audio/ogg', 'audio/mp4', 'audio/webm'].includes(mime)) {
                    return `<div class="tc-qatt-media" style="padding:4px 6px;"><audio controls preload="metadata" src="${esc(a.inline_url)}"></audio></div>`;
                }
                return `<a class="tc-qatt-file" href="${esc(a.url)}" target="_blank" rel="noopener">
                    <i class="fas ${fileIconClass(a.original_name, a.mime_type)}"></i>
                    <span style="min-width:0;">
                        <div class="tc-qatt-fname">${esc(a.original_name)}</div>
                        <div class="tc-qatt-fsz">${esc(formatBytes(a.file_size))}</div>
                    </span>
                </a>`;
            }).join('') + `</div>`;
        }

        const bodyHtml = m.is_deleted
            ? `<div class="tc-qmsg-body">Message deleted</div>`
            : (m.body ? `<div class="tc-qmsg-body">${formatBody(m.body)}</div>` : '');

        return `
            <div class="tc-qmsg ${isMine ? 'mine' : ''} ${m.is_deleted ? 'deleted' : ''}" id="tc-qmsg-${m.id}">
                ${isMine ? '' : `<div class="tc-qmsg-author">${esc(m.sender_name)}</div>`}
                ${bodyHtml}
                ${attHtml}
                <div class="tc-qmsg-meta">
                    ${m.is_edited && !m.is_deleted ? '<span>edited</span>' : ''}
                    <span>${esc(formatTime(m.created_at))}</span>
                </div>
            </div>
        `;
    }

    function renderQuickMessagesFull() {
        const list = document.getElementById('tcQuickMsgList');
        if (!list) return;
        if (!activeMessages.length) {
            list.innerHTML = `<div class="tc-qmsg-system" style="padding:28px 10px;">No messages yet. Say hello!</div>`;
            return;
        }
        let html = '';
        let prevDay = '';
        activeMessages.forEach((m) => {
            const day = formatDayHeader(m.created_at);
            if (day !== prevDay) {
                html += `<div class="tc-qdate" data-qday="${esc(day)}">${esc(day)}</div>`;
                prevDay = day;
            }
            html += buildQuickMsgHtml(m);
        });
        list.innerHTML = html;
    }

    function appendQuickMessageToDom(msg) {
        const list = document.getElementById('tcQuickMsgList');
        if (!list) return;
        if (activeMessages.length === 1) {
            renderQuickMessagesFull();
            observeLazyImages(list);
            return;
        }
        const prev = activeMessages.length >= 2 ? activeMessages[activeMessages.length - 2] : null;
        const day = formatDayHeader(msg.created_at);
        const prevDay = prev ? formatDayHeader(prev.created_at) : '';
        let html = '';
        if (day !== prevDay) {
            html += `<div class="tc-qdate" data-qday="${esc(day)}">${esc(day)}</div>`;
        }
        html += buildQuickMsgHtml(msg);
        const tpl = document.createElement('template');
        tpl.innerHTML = html;
        const nodes = Array.from(tpl.content.children);
        list.appendChild(tpl.content);
        nodes.forEach((n) => observeLazyImages(n));
    }

    function prependQuickMessagesToDom(older) {
        const list = document.getElementById('tcQuickMsgList');
        if (!list || !older.length) return;
        let html = '';
        let prevDay = '';
        older.forEach((m) => {
            const day = formatDayHeader(m.created_at);
            if (day !== prevDay) {
                html += `<div class="tc-qdate" data-qday="${esc(day)}">${esc(day)}</div>`;
                prevDay = day;
            }
            html += buildQuickMsgHtml(m);
        });
        const first = list.firstElementChild;
        if (first && first.classList.contains('tc-qdate') && first.dataset.qday === prevDay) {
            first.remove();
        }
        const tpl = document.createElement('template');
        tpl.innerHTML = html;
        list.insertBefore(tpl.content, list.firstChild);
    }

    function updateQuickMessageInDom(msgId) {
        const m = activeMessages.find((x) => x.id === msgId);
        const existing = document.getElementById('tc-qmsg-' + msgId);
        if (!m || !existing) return;
        const tpl = document.createElement('template');
        tpl.innerHTML = buildQuickMsgHtml(m).trim();
        const nextEl = tpl.content.firstElementChild;
        if (nextEl) {
            existing.replaceWith(nextEl);
            observeLazyImages(nextEl);
        }
    }

    // ── Drawer Lifecycle & Conversations ─────────────────────────────────────
    function openDrawer() {
        ensureDrawerDOM();
        drawerOpen = true;
        document.getElementById('tcQuickBackdrop').classList.add('open');
        document.getElementById('tcQuickDrawer').classList.add('open');
        // Render cached conversations immediately (0ms) so the drawer never feels blank
        renderQuickList();
        // Refresh full list immediately (including myUserId on first open) & switch to fast 1.5s sync
        refreshDrawerInit().then(() => schedulePoll(1500));
    }

    function closeDrawer() {
        drawerOpen = false;
        if (activeConvId) {
            cacheActiveThread();
            clearActiveConvBeacon();
        }
        activeConvId = 0;
        clearStagedFiles();
        closeQuickLightbox();
        const bd = document.getElementById('tcQuickBackdrop');
        const dr = document.getElementById('tcQuickDrawer');
        if (bd) bd.classList.remove('open');
        if (dr) dr.classList.remove('open');
        const ep = document.getElementById('tcQuickEmojiPop');
        if (ep) ep.classList.remove('open');
        schedulePoll(15000);
    }

    function renderQuickList() {
        const el = document.getElementById('tcQuickList');
        if (!el) return;
        const filterInp = document.getElementById('tcQuickFilterInput');
        const q = filterInp ? filterInp.value.trim().toLowerCase() : '';
        const list = conversations.filter((c) => {
            if (!q) return true;
            const hay = `${c.name || ''} ${c.description || ''} ${c.dm_user ? c.dm_user.username : ''}`.toLowerCase();
            return hay.includes(q);
        });
        if (!list.length) {
            el.innerHTML = `<div style="text-align:center;padding:30px 14px;color:#94a3b8;font-size:13px;">${q ? 'No chats match your filter.' : 'No conversations yet.'}<br><a href="team_chat.php" style="color:#024442;font-weight:700;">Open Team Chat</a></div>`;
            return;
        }
        el.innerHTML = list.map((c) => {
            const isDm = c.type === 'dm';
            const label = isDm || c.type === 'group' ? c.name : '#' + c.name;
            const dmAv = isDm && c.dm_user && c.dm_user.avatar ? c.dm_user.avatar : null;
            const avHtml = dmAv
                ? `<img src="${esc(dmAv)}" alt="${esc(c.name || '')}" loading="lazy">`
                : esc(isDm ? (c.name || '?').slice(0, 2).toUpperCase() : '#');
            const unread = Number(c.unread_count || 0);
            return `
                <div class="tc-quick-row ${unread > 0 ? 'unread' : ''}" data-qconv="${c.id}">
                    <div class="tc-quick-av ${isDm ? 'dm' : ''}">${avHtml}</div>
                    <div class="tc-quick-meta">
                        <div class="tc-quick-top">
                            <div class="tc-quick-name">${esc(label)}</div>
                            <span class="tc-quick-time">${esc(formatShortDate(c.last_message_at))}</span>
                        </div>
                        <div class="tc-quick-prev">${esc(c.last_msg_preview || 'No messages yet')}</div>
                    </div>
                    ${unread > 0 ? `<span class="tc-quick-pill">${unread > 99 ? '99+' : unread}</span>` : ''}
                </div>
            `;
        }).join('');
    }

    async function openQuickThread(convId) {
        const c = conversations.find((x) => x.id === convId);
        const token = ++threadToken;
        activeConvId = convId;
        isLoadingOlder = false;
        lazyLoadReady = false;
        pinnedToBottom = true;
        clearStagedFiles();

        document.getElementById('tcQuickListWrap').style.display = 'none';
        document.getElementById('tcQuickThread').classList.add('active');
        document.getElementById('tcQuickThreadTitle').textContent = c ? ((c.type === 'dm' || c.type === 'group') ? c.name : '#' + c.name) : 'Chat';
        document.getElementById('tcQuickOpenConv').href = `team_chat.php?conv=${convId}`;
        document.getElementById('tcQuickComposerWrap').style.display = (c && !c.can_post) ? 'none' : 'block';
        document.getElementById('tcQuickScrollBtn').style.display = 'none';
        document.getElementById('tcQuickOlderLoader').style.display = 'none';
        document.getElementById('tcQuickTyping').textContent = '';

        const scroller = document.getElementById('tcQuickMsgs');
        const listEl = document.getElementById('tcQuickMsgList');

        // Instant render from memory cache if recently opened, then catch up in background
        const cached = threadCache.get(convId);
        if (cached && cached.messages && cached.messages.length) {
            activeMessages = [...cached.messages];
            hasMore = !!cached.hasMore;
            listEl.style.visibility = 'hidden';
            renderQuickMessagesFull();
            scroller.scrollTop = scroller.scrollHeight;
            listEl.style.visibility = '';
            observeLazyImages(listEl);
        } else {
            activeMessages = [];
            hasMore = false;
            listEl.innerHTML = `<div class="tc-qmsg-system" style="padding:24px;">Loading…</div>`;
        }

        try {
            const lastCachedId = (cached && cached.messages && cached.messages.length)
                ? cached.messages[cached.messages.length - 1].id
                : 0;
            const qs = lastCachedId > 0
                ? `action=get_messages&conversation_id=${convId}&after_id=${lastCachedId}&limit=${PAGE_SIZE}&active_conv_id=${convId}`
                : `action=get_messages&conversation_id=${convId}&limit=${PAGE_SIZE}&active_conv_id=${convId}`;

            const res = await fetch(`${API_URL}?${qs}`, { credentials: 'same-origin' }).then((r) => r.json());
            if (token !== threadToken || activeConvId !== convId) return;
            if (!res || !res.ok) return;

            const fetched = res.messages || [];
            if (lastCachedId > 0) {
                const existing = new Set(activeMessages.map((m) => m.id));
                const added = fetched.filter((m) => !existing.has(m.id));
                added.forEach((m) => {
                    activeMessages.push(m);
                    appendQuickMessageToDom(m);
                });
                if (added.length && pinnedToBottom) {
                    scroller.scrollTop = scroller.scrollHeight;
                }
            } else {
                activeMessages = fetched;
                hasMore = !!res.has_more;
                listEl.style.visibility = 'hidden';
                renderQuickMessagesFull();
                scroller.scrollTop = scroller.scrollHeight;
                listEl.style.visibility = '';
                requestAnimationFrame(() => {
                    if (token !== threadToken) return;
                    if (pinnedToBottom) scroller.scrollTop = scroller.scrollHeight;
                    observeLazyImages(listEl);
                });
            }

            cacheActiveThread();
            setTimeout(() => {
                if (token === threadToken) lazyLoadReady = true;
            }, 120);

            if (activeMessages.length) {
                const latestId = activeMessages[activeMessages.length - 1].id;
                markQuickRead(convId, latestId);
            }
        } catch (e) {
            if (listEl) listEl.style.visibility = '';
        }

        const inp = document.getElementById('tcQuickInput');
        if (inp) inp.focus();
        schedulePoll(1500);
    }

    async function loadOlderQuickMessages() {
        if (!activeConvId || !hasMore || isLoadingOlder || !activeMessages.length) return;
        const convId = activeConvId;
        const token = threadToken;
        const firstId = activeMessages[0].id;
        const scroller = document.getElementById('tcQuickMsgs');
        const loader = document.getElementById('tcQuickOlderLoader');

        isLoadingOlder = true;
        if (loader) loader.style.display = 'flex';
        try {
            const res = await fetch(`${API_URL}?action=get_messages&conversation_id=${convId}&before_id=${firstId}&limit=${PAGE_SIZE}`, {
                credentials: 'same-origin',
            }).then((r) => r.json());
            if (token !== threadToken || convId !== activeConvId) return;
            if (res && res.ok && Array.isArray(res.messages) && res.messages.length) {
                const existing = new Set(activeMessages.map((m) => m.id));
                const older = res.messages.filter((m) => !existing.has(m.id));
                hasMore = !!res.has_more;
                if (older.length) {
                    const prevH = scroller.scrollHeight;
                    const prevTop = scroller.scrollTop;
                    activeMessages = [...older, ...activeMessages];
                    prependQuickMessagesToDom(older);
                    scroller.scrollTop = prevTop + (scroller.scrollHeight - prevH);
                    observeLazyImages(document.getElementById('tcQuickMsgList'));
                    cacheActiveThread();
                }
            } else {
                hasMore = false;
            }
        } catch (e) {
        } finally {
            if (token === threadToken) {
                isLoadingOlder = false;
                if (loader) loader.style.display = 'none';
            }
        }
    }

    function markQuickRead(convId, lastId) {
        if (!convId || !lastId || !csrfToken) return;
        const c = conversations.find((x) => x.id === convId);
        if (c && c.unread_count > 0) {
            c.unread_count = 0;
            recalcUnread();
        }
        fetch(`${API_URL}?action=mark_read`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
            body: JSON.stringify({ conversation_id: convId, last_message_id: lastId }),
        }).then((r) => r.json()).then((d) => {
            if (d && typeof d.total_unread !== 'undefined') updateBadge(d.total_unread);
        }).catch(() => {});
    }

    function clearActiveConvBeacon() {
        try {
            if (navigator.sendBeacon && csrfToken) {
                const fd = new FormData();
                fd.append('csrf_token', csrfToken);
                navigator.sendBeacon(`${API_URL}?action=clear_active`, fd);
            }
        } catch (e) {}
    }

    // ── Real-Time Delta Sync & Summary Polling ───────────────────────────────
    async function refreshDrawerInit() {
        if (summaryInFlight) return;
        summaryInFlight = true;
        try {
            const action = myUserId ? 'unread_summary' : 'init';
            const data = await fetch(`${API_URL}?action=${action}`, { credentials: 'same-origin' }).then((r) => r.json());
            if (data && data.ok) {
                csrfToken = data.csrf_token || csrfToken;
                if (data.me && data.me.user_id) myUserId = Number(data.me.user_id);
                if (data.latest_event && data.latest_event > latestEventId) latestEventId = data.latest_event;
                conversations = data.conversations || conversations;
                sortConversations();
                updateBadge(data.total_unread || 0);
                if (drawerOpen && !activeConvId) renderQuickList();
            }
        } catch (e) {
        } finally {
            summaryInFlight = false;
        }
    }

    async function fetchBackgroundSummary() {
        if (summaryInFlight || (document.visibilityState === 'hidden' && !drawerOpen)) return;
        summaryInFlight = true;
        const ctrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
        const timer = ctrl ? setTimeout(() => ctrl.abort(), 8000) : null;
        try {
            const data = await fetch(`${API_URL}?action=unread_summary`, {
                credentials: 'same-origin',
                signal: ctrl ? ctrl.signal : undefined,
            }).then((r) => r.json());
            if (data && data.ok) {
                csrfToken = data.csrf_token || csrfToken;
                if (data.latest_event && data.latest_event > latestEventId) latestEventId = data.latest_event;
                conversations = data.conversations || conversations;
                sortConversations();
                updateBadge(data.total_unread || 0);
                if (drawerOpen && !activeConvId) renderQuickList();
            }
        } catch (e) {
        } finally {
            if (timer) clearTimeout(timer);
            summaryInFlight = false;
        }
    }

    async function runDrawerDeltaSync() {
        if (!drawerOpen || syncInFlight || document.visibilityState === 'hidden') return;
        syncInFlight = true;
        try {
            const qs = new URLSearchParams({
                action: 'sync',
                since_event_id: String(latestEventId),
                active_conv_id: String(activeConvId || 0),
            });
            const data = await fetch(`${API_URL}?${qs.toString()}`, { credentials: 'same-origin' }).then((r) => r.json());
            if (data && data.ok) {
                if (data.latest_event > latestEventId) latestEventId = data.latest_event;
                (data.events || []).forEach((ev) => handleDrawerEvent(ev, false));
                renderQuickTyping(data.typers || {});
                updateBadge(data.total_unread || 0);
            }
        } catch (e) {
        } finally {
            syncInFlight = false;
        }
    }

    function renderQuickTyping(typersMap) {
        const bar = document.getElementById('tcQuickTyping');
        if (!bar) return;
        const list = activeConvId ? (typersMap[activeConvId] || []) : [];
        if (!list.length) {
            bar.textContent = '';
            return;
        }
        const names = list.map((t) => String(t.name || '').split(' ')[0]);
        bar.textContent = names.length === 1 ? `${names[0]} is typing…` : `${names.slice(0, 2).join(' & ')} are typing…`;
    }

    function handleDrawerEvent(ev, fromBroadcast) {
        const cid = Number(ev.conversation_id || 0);
        const type = ev.event_type;
        const payload = ev.payload || {};

        if (!fromBroadcast && bc) {
            try { bc.postMessage({ type: 'chat_event', event: ev }); } catch (e) {}
        }

        if (type === 'conversation_created' || type === 'members_updated' || type === 'conversation_deleted') {
            refreshDrawerInit();
            return;
        }

        if (type === 'message_new' && payload.message) {
            const isMine = myUserId > 0 ? (Number(payload.message.sender_id) === myUserId) : !!payload.message.is_mine;
            const msg = { ...payload.message, is_mine: isMine };
            const conv = conversations.find((c) => c.id === cid);
            if (!conv) {
                // Brand new DM or channel — pull fresh conversation list immediately
                refreshDrawerInit();
                return;
            }
            conv.last_message_id = msg.id;
            conv.last_message_at = msg.created_at;
            conv.last_msg_preview = msg.body
                ? msg.body.replace(/\s+/g, ' ').slice(0, 90)
                : (msg.attachments && msg.attachments.length ? '📎 Shared an attachment' : '');

            // Update cache for background conversations too so opening them is instant
            const cached = threadCache.get(cid);
            if (cached && !cached.messages.some((m) => m.id === msg.id)) {
                cached.messages.push(msg);
                if (cached.messages.length > 50) cached.messages.shift();
            }

            if (drawerOpen && cid === activeConvId) {
                if (!activeMessages.some((m) => m.id === msg.id)) {
                    const scroller = document.getElementById('tcQuickMsgs');
                    const nearBottom = pinnedToBottom || (scroller && (scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight) < 100);
                    activeMessages.push(msg);
                    appendQuickMessageToDom(msg);
                    cacheActiveThread();
                    if (nearBottom || msg.is_mine) {
                        if (scroller) scroller.scrollTop = scroller.scrollHeight;
                        if (!msg.is_mine) markQuickRead(cid, msg.id);
                    } else {
                        const btn = document.getElementById('tcQuickScrollBtn');
                        if (btn) btn.style.display = 'inline-block';
                    }
                }
            } else if (!msg.is_mine) {
                conv.unread_count = (conv.unread_count || 0) + 1;
            }

            sortConversations();
            if (drawerOpen && !activeConvId) renderQuickList();
            recalcUnread();
            return;
        }

        if (drawerOpen && cid === activeConvId) {
            if (type === 'message_edited') {
                const m = activeMessages.find((x) => x.id === Number(payload.message_id));
                if (m) {
                    m.body = payload.body;
                    m.is_edited = 1;
                    updateQuickMessageInDom(m.id);
                    cacheActiveThread();
                }
            } else if (type === 'message_deleted') {
                const m = activeMessages.find((x) => x.id === Number(payload.message_id));
                if (m) {
                    m.is_deleted = 1;
                    m.body = '';
                    m.attachments = [];
                    updateQuickMessageInDom(m.id);
                    cacheActiveThread();
                }
            }
        }
    }

    function schedulePoll(overrideMs) {
        if (pollTimer) clearTimeout(pollTimer);
        const interval = typeof overrideMs === 'number'
            ? overrideMs
            : (drawerOpen ? 1500 : (document.visibilityState === 'hidden' ? 30000 : 12000));
        pollTimer = setTimeout(async () => {
            if (drawerOpen) {
                await runDrawerDeltaSync();
            } else {
                await fetchBackgroundSummary();
            }
            schedulePoll();
        }, interval);
    }

    document.addEventListener('DOMContentLoaded', () => {
        const trigger = document.getElementById('headerChatBtn');
        if (!trigger) return;

        trigger.addEventListener('click', (e) => {
            e.preventDefault();
            if (drawerOpen) closeDrawer();
            else openDrawer();
        });

        if (typeof BroadcastChannel !== 'undefined') {
            try {
                bc = new BroadcastChannel('gfx_team_chat');
                bc.onmessage = (ev) => {
                    if (!ev.data) return;
                    if (ev.data.type === 'unread_sync') {
                        updateBadge(ev.data.total_unread || 0);
                    } else if (ev.data.type === 'chat_event' && ev.data.event) {
                        handleDrawerEvent(ev.data.event, true);
                    }
                };
            } catch (e) {}
        }

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                const lb = document.getElementById('tcQuickLightbox');
                if (lb && lb.classList.contains('open')) {
                    closeQuickLightbox();
                } else if (drawerOpen) {
                    closeDrawer();
                }
            }
        });

        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') {
                if (drawerOpen) runDrawerDeltaSync();
                else fetchBackgroundSummary();
                schedulePoll();
            } else if (activeConvId) {
                clearActiveConvBeacon();
            }
        });

        // Pre-warm conversations & badge shortly after load (instead of waiting 30 seconds!)
        setTimeout(() => {
            fetchBackgroundSummary().then(() => schedulePoll());
        }, 400);
    });
})();
