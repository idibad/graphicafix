/**
 * assets/js/team_chat.js
 * Graphicafix Real-Time Team Chat Workspace Client
 * Features:
 * - Chunked SSE (EventSource) primary real-time stream + automatic adaptive delta polling fallback
 * - Cross-tab BroadcastChannel synchronization
 * - Channels, 1-on-1 DMs, Group Chats, Project Channels
 * - Drag-and-drop & clipboard paste attachments + lightbox
 * - Quote replies, edit, soft delete, pins, emoji reactions, @mentions, #task/#project chips
 * - Typing indicators, presence status, unread counts, sound & desktop notifications
 */
(function () {
    'use strict';

    const BOOT = window.GFX_CHAT_BOOT || {};
    const API_URL = 'chat_api.php';
    const STREAM_URL = 'chat_stream.php';
    const MESSAGE_PAGE_SIZE = 25;
    const CLIENT_IMG_MAX_EDGE = 1920;
    const CLIENT_IMG_QUALITY = 0.84;
    const CLIENT_OPTIMIZABLE_MIMES = new Set(['image/jpeg', 'image/png', 'image/webp', 'image/bmp']);

    const state = {
        csrf: BOOT.csrfToken || '',
        me: null,
        driver: 'sse',
        latestEventId: 0,
        conversations: [],
        users: [],
        browseable: [],
        reactions: ['👍', '❤️', '🔥', '😂', '🎉', '👀', '✅', '🙏', '🚀', '👏', '💡', '⚡'],
        activeConvId: BOOT.initialConvId || 0,
        pendingHighlightMsgId: BOOT.initialMsgId || 0,
        messages: [],
        hasMore: false,
        isLoadingOlder: false,
        lazyLoadReady: false,
        pinnedToBottom: true,
        openToken: 0,
        lightboxToken: 0,
        imgObserver: null,
        topObserver: null,
        myLastReadOnOpen: 0,
        otherLastReadId: 0,
        typers: {},
        detailsTab: 'members',
        detailsData: null,
        replyTo: null,
        editingMsg: null,
        stagedFiles: [],
        stagedPreviewUrls: new Map(),
        soundEnabled: localStorage.getItem('gfx_chat_sound') !== '0',
        sse: null,
        sseErrorCount: 0,
        pollTimer: null,
        presenceTimer: null,
        lastTypingSentAt: 0,
        dmModalMode: 'dm',
        bc: null,
        mentionMatches: [],
        mentionIndex: 0,
        mentionStartPos: -1,
        openMessageInfoMsgId: 0,
        activeActionsMsgId: 0,
        longPressOpenedAt: 0,
        isSending: false,
    };

    const $ = (id) => document.getElementById(id);

    // ── Utilities ─────────────────────────────────────────────────────────────
    function esc(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function initials(name) {
        const parts = String(name || '?').trim().split(/\s+/);
        if (parts.length >= 2) return (parts[0][0] + parts[1][0]).toUpperCase();
        return String(name || '?').slice(0, 2).toUpperCase();
    }

    function avatarInner(avatarUrl, name) {
        if (avatarUrl) {
            return `<img class="tc-avatar-img" src="${esc(avatarUrl)}" alt="${esc(name || '')}" loading="lazy">`;
        }
        return esc(initials(name));
    }

    function formatBytes(bytes) {
        if (!bytes) return '0 B';
        const k = 1024;
        const sizes = ['B', 'KB', 'MB', 'GB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i];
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
        if (['ttf', 'otf', 'woff', 'woff2'].includes(ext)) return 'fa-font';
        if (['json', 'xml', 'md'].includes(ext)) return 'fa-file-code';
        return 'fa-file-alt';
    }

    function formatTime(dtStr) {
        if (!dtStr) return '';
        const d = new Date(dtStr.replace(' ', 'T'));
        if (isNaN(d.getTime())) return '';
        return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    }

    function formatShortDate(dtStr) {
        if (!dtStr) return '';
        const d = new Date(dtStr.replace(' ', 'T'));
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
        const d = new Date(dtStr.replace(' ', 'T'));
        if (isNaN(d.getTime())) return '';
        const today = new Date();
        const yest = new Date();
        yest.setDate(today.getDate() - 1);
        if (d.toDateString() === today.toDateString()) return 'Today';
        if (d.toDateString() === yest.toDateString()) return 'Yesterday';
        return d.toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });
    }

    /**
     * Safely formats message body: escapes HTML first, then linkifies http(s) URLs,
     * highlights @mentions, and converts #task-ID / #project-ID into clickable Graphicafix chips.
     */
    function formatMessageBody(rawText) {
        let safe = esc(rawText || '');

        // Linkify http(s) URLs
        safe = safe.replace(
            /(https?:\/\/[^\s<]+)/g,
            '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>'
        );

        // Graphicafix #task-123 and #project-45 entity chips
        safe = safe.replace(
            /#task-(\d+)\b/gi,
            '<a class="tc-entity-chip" href="task_details.php?id=$1" target="_blank"><i class="fas fa-clipboard-check"></i> Task #$1</a>'
        );
        safe = safe.replace(
            /#(?:project|proj)-(\d+)\b/gi,
            '<a class="tc-entity-chip" href="project_details.php?id=$1" target="_blank"><i class="fas fa-folder-open"></i> Project #$1</a>'
        );

        // Highlight @mentions
        const myUsername = state.me ? state.me.username.toLowerCase() : '';
        safe = safe.replace(/@([a-zA-Z0-9_.\-]{2,50})/g, (match, handle) => {
            const lower = handle.toLowerCase();
            const isMe = (lower === myUsername || lower === 'channel' || lower === 'here');
            return `<span class="tc-mention-chip ${isMe ? 'me' : ''}">@${handle}</span>`;
        });

        return safe;
    }

    function playChime() {
        if (!state.soundEnabled) return;
        try {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) return;
            const ctx = new Ctx();
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.type = 'sine';
            osc.frequency.setValueAtTime(740, ctx.currentTime);
            osc.frequency.exponentialRampToValueAtTime(980, ctx.currentTime + 0.09);
            gain.gain.setValueAtTime(0.06, ctx.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.18);
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start();
            osc.stop(ctx.currentTime + 0.19);
        } catch (e) {}
    }

    function notifyDesktop(title, body, convId) {
        if (!('Notification' in window) || Notification.permission !== 'granted') return;
        if (document.visibilityState === 'visible') return;
        try {
            const n = new Notification(title, {
                body: body,
                icon: (BOOT.baseUrl || '../') + 'assets/images/pwa/icon-192.png',
                tag: 'gfx-chat-' + convId,
            });
            n.onclick = () => {
                window.focus();
                if (convId) openConversation(convId);
                n.close();
            };
        } catch (e) {}
    }

    function showNotice(msg, isError = false) {
        if (typeof window.showToast === 'function') {
            window.showToast(msg, isError ? 'error' : 'success');
            return;
        }
        const t = document.createElement('div');
        t.style.cssText = 'position:fixed;bottom:22px;right:22px;background:#fff;border:1px solid #e2e8f0;border-left:4px solid ' + (isError ? '#dc2626' : '#024442') + ';padding:11px 16px;border-radius:10px;box-shadow:0 8px 24px rgba(0,0,0,0.12);font-size:13px;font-weight:600;z-index:11000;';
        t.textContent = msg;
        document.body.appendChild(t);
        setTimeout(() => t.remove(), 3200);
    }

    function updateGlobalBadge(totalUnread) {
        const badge = document.getElementById('headerChatUnreadBadge');
        if (badge) {
            if (totalUnread > 0) {
                badge.textContent = totalUnread > 99 ? '99+' : String(totalUnread);
                badge.style.display = 'inline-flex';
            } else {
                badge.style.display = 'none';
            }
        }
        document.title = totalUnread > 0 ? `(${totalUnread}) Team Chat — Graphicafix` : 'Team Chat — Graphicafix';
        if (navigator.setAppBadge && navigator.clearAppBadge) {
            if (totalUnread > 0) navigator.setAppBadge(totalUnread).catch(() => {});
            else navigator.clearAppBadge().catch(() => {});
        }
    }

    function clearConversationNotifications(convId) {
        if (!convId || !('serviceWorker' in navigator)) return;
        navigator.serviceWorker.ready.then((reg) => {
            if (!reg || typeof reg.getNotifications !== 'function') return;
            return reg.getNotifications({ tag: 'chat-conv-' + convId }).then((list) => {
                (list || []).forEach((n) => { try { n.close(); } catch (e) {} });
            });
        }).catch(() => {});
    }

    function getActivelyViewedConvId() {
        const isMobile = window.innerWidth < 768;
        const chatVisible = !isMobile || $('tcShell').classList.contains('mobile-chat-open');
        if (document.visibilityState === 'visible' && document.hasFocus() && chatVisible && state.activeConvId) {
            return state.activeConvId;
        }
        return 0;
    }

    function clearActiveBeacon() {
        try {
            if (navigator.sendBeacon) {
                const fd = new FormData();
                fd.append('csrf_token', state.csrf);
                navigator.sendBeacon(`${API_URL}?action=clear_active`, fd);
            } else {
                apiGet('clear_active').catch(() => {});
            }
        } catch (e) {}
    }

    // ── API Layer (with AbortController timeout so requests never hang) ──────
    async function apiGet(action, params = {}, timeoutMs = 10000) {
        const qs = new URLSearchParams({ action, ...params });
        const ctrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
        const timer = ctrl ? setTimeout(() => ctrl.abort(), timeoutMs) : null;
        try {
            const res = await fetch(`${API_URL}?${qs.toString()}`, {
                credentials: 'same-origin',
                signal: ctrl ? ctrl.signal : undefined,
            });
            return await res.json();
        } finally {
            if (timer) clearTimeout(timer);
        }
    }

    async function apiPost(action, body = {}) {
        const res = await fetch(`${API_URL}?action=${encodeURIComponent(action)}`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': state.csrf,
            },
            body: JSON.stringify(body),
        });
        return res.json();
    }

    async function apiPostForm(action, formData) {
        formData.append('csrf_token', state.csrf);
        const res = await fetch(`${API_URL}?action=${encodeURIComponent(action)}`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-CSRF-Token': state.csrf },
            body: formData,
        });
        return res.json();
    }

    // ── Bootstrap ─────────────────────────────────────────────────────────────
    async function init() {
        updateSoundIcon();
        bindEvents();
        initBroadcastChannel();

        try {
            const data = await apiGet('init');
            if (!data.ok) {
                showNotice(data.message || 'Failed to load team chat.', true);
                return;
            }
            state.csrf = data.csrf_token || state.csrf;
            state.me = data.me;
            state.driver = data.driver || 'poll';
            state.latestEventId = data.latest_event || 0;
            state.conversations = data.conversations || [];
            state.users = data.users || [];
            state.browseable = data.browseable || [];
            if (Array.isArray(data.reactions)) state.reactions = data.reactions;

            updateSelfPresenceUI(state.me.presence, state.me.custom_status);
            renderConversations();
            updateGlobalBadge(data.total_unread || 0);

            // Auto-open requested conversation, or on desktop auto-open #general.
            // On mobile (< 768px) without a deep-link, show the conversations list first.
            const isMobileView = window.innerWidth < 768;
            let startConvId = state.activeConvId;
            if (!startConvId || !state.conversations.some((c) => c.id === startConvId)) {
                if (!isMobileView) {
                    const general = state.conversations.find((c) => c.slug === 'general') || state.conversations[0];
                    startConvId = general ? general.id : 0;
                } else {
                    startConvId = 0;
                }
            }
            if (startConvId) {
                await openConversation(startConvId, { scrollToMsgId: state.pendingHighlightMsgId });
                state.pendingHighlightMsgId = 0;
            }

            startRealtimeTransport();

            // Request notification permission politely after first user interaction
            if ('Notification' in window && Notification.permission === 'default') {
                document.addEventListener('click', () => {
                    if (Notification.permission === 'default') Notification.requestPermission().catch(() => {});
                }, { once: true });
            }
        } catch (err) {
            setConnStatus('offline', 'Offline');
            showNotice('Could not connect to Team Chat server.', true);
        }
    }

    function initBroadcastChannel() {
        if (typeof BroadcastChannel === 'undefined') return;
        try {
            state.bc = new BroadcastChannel('gfx_team_chat');
            state.bc.onmessage = (e) => {
                const msg = e.data;
                if (!msg || !msg.type) return;
                if (msg.type === 'unread_sync') {
                    updateGlobalBadge(msg.total_unread || 0);
                } else if (msg.type === 'chat_event' && msg.event) {
                    handleIncomingEvent(msg.event, true);
                }
            };
        } catch (e) {}
    }

    // ── Real-Time Transport (Hostinger-Safe Fast Adaptive Delta Polling) ─────
    function setConnStatus(mode, label) {
        const dot = $('tcConnDot');
        const lbl = $('tcConnLabel');
        if (dot) dot.className = 'tc-conn-dot ' + mode;
        if (lbl) lbl.textContent = label;
    }

    let syncInFlight = false;
    let syncTickCount = 0;
    let convRefreshPromise = null;
    const convCache = new Map(); // convId -> { messages, hasMore, otherLastReadId }

    function saveConvToCache(convId) {
        if (!convId || convId !== state.activeConvId) return;
        convCache.set(convId, {
            messages: state.messages.slice(-50),
            hasMore: state.hasMore,
            otherLastReadId: state.otherLastReadId,
        });
        if (convCache.size > 15) {
            const oldestKey = convCache.keys().next().value;
            convCache.delete(oldestKey);
        }
    }

    function refreshConversationsDedup() {
        if (convRefreshPromise) return convRefreshPromise;
        convRefreshPromise = apiGet('init').then((initData) => {
            if (initData && initData.ok) {
                state.conversations = initData.conversations || state.conversations;
                state.browseable = initData.browseable || state.browseable;
                renderConversations();
                updateGlobalBadge(initData.total_unread || 0);
            }
            return initData;
        }).finally(() => {
            convRefreshPromise = null;
        });
        return convRefreshPromise;
    }

    function startRealtimeTransport() {
        stopRealtimeTransport();
        setConnStatus('live', 'Live');
        scheduleNextSync(1500);
    }

    function stopRealtimeTransport() {
        if (state.pollTimer) {
            clearTimeout(state.pollTimer);
            state.pollTimer = null;
        }
    }

    function scheduleNextSync(delayMs) {
        stopRealtimeTransport();
        state.pollTimer = setTimeout(runDeltaSync, delayMs);
    }

    async function runDeltaSync() {
        if (document.visibilityState === 'hidden') {
            scheduleNextSync(10000);
            return;
        }
        if (syncInFlight) {
            scheduleNextSync(1500);
            return;
        }
        syncInFlight = true;
        syncTickCount++;
        const includePresence = (syncTickCount % 20 === 0) ? 1 : 0; // Refresh presence every ~30s inside the same single request
        try {
            const params = {
                since_event_id: state.latestEventId,
                active_conv_id: getActivelyViewedConvId(),
            };
            if (includePresence) params.include_presence = 1;
            const data = await apiGet('sync', params, 8000);
            if (data && data.ok) {
                setConnStatus('live', 'Live');
                if (data.latest_event > state.latestEventId) state.latestEventId = data.latest_event;
                (data.events || []).forEach((ev) => handleIncomingEvent(ev, false));
                state.typers = data.typers || {};
                renderTypingBar();
                if (data.presence && Object.keys(data.presence).length) {
                    applyPresenceMap(data.presence);
                }
                updateGlobalBadge(data.total_unread || 0);
            }
        } catch (e) {
            setConnStatus('poll', 'Reconnecting…');
        } finally {
            syncInFlight = false;
        }
        scheduleNextSync(1500);
    }

    function applyPresenceMap(presenceMap) {
        state.users.forEach((u) => {
            if (presenceMap[u.user_id]) {
                u.presence = presenceMap[u.user_id].presence;
                u.custom_status = presenceMap[u.user_id].custom_status;
                u.attendance_badge = presenceMap[u.user_id].attendance_badge;
            }
        });
        state.conversations.forEach((c) => {
            if (c.dm_user && presenceMap[c.dm_user.user_id]) {
                c.dm_user.presence = presenceMap[c.dm_user.user_id].presence;
                c.dm_user.custom_status = presenceMap[c.dm_user.user_id].custom_status;
            }
        });
        renderConversations();
        const active = getActiveConv();
        if (active && active.type === 'dm') renderChatHeader(active);
    }

    // ── Event Handler ─────────────────────────────────────────────────────────
    async function handleIncomingEvent(ev, fromBroadcast) {
        const cid = Number(ev.conversation_id || 0);
        const type = ev.event_type;
        const payload = ev.payload || {};

        if (!fromBroadcast && state.bc) {
            try { state.bc.postMessage({ type: 'chat_event', event: ev }); } catch (e) {}
        }

        if (type === 'conversation_created' || type === 'members_updated' || type === 'conversation_deleted') {
            const targetCid = Number(payload.conversation_id || cid);
            const deletedId = type === 'conversation_deleted' ? targetCid : 0;
            const removedMe = type === 'members_updated' && state.me && Number(payload.removed_user_id || 0) === Number(state.me.user_id) && targetCid === state.activeConvId;
            if (deletedId) convCache.delete(deletedId);
            const initData = await refreshConversationsDedup();
            if (initData && initData.ok) {
                if ((deletedId && deletedId === state.activeConvId) || removedMe) {
                    $('tcShell').classList.remove('details-open');
                    $('tcBtnDetails').classList.remove('active');
                    showNotice(removedMe ? 'You were removed from this conversation.' : 'This conversation was deleted.');
                    if (state.conversations[0]) {
                        openConversation(state.conversations[0].id);
                    } else {
                        state.activeConvId = 0;
                        $('tcEmptyState').style.display = 'flex';
                        $('tcMessagesList').innerHTML = '';
                        $('tcComposerWrap').style.display = 'none';
                        $('tcHeaderActions').style.display = 'none';
                    }
                } else if (targetCid === state.activeConvId) {
                    const active = getActiveConv();
                    if (active) renderChatHeader(active);
                    if ($('tcShell').classList.contains('details-open')) loadConversationDetails(targetCid);
                }
            }
            return;
        }

        if (type === 'message_new' && payload.message) {
            const msg = { ...payload.message, is_mine: state.me && Number(payload.message.sender_id) === Number(state.me.user_id) };
            const conv = state.conversations.find((c) => c.id === cid);

            if (!conv) {
                // Newly created DM/channel we haven't listed yet — fetch immediately & notify
                await refreshConversationsDedup();
                if (!msg.is_mine) {
                    playChime();
                    notifyDesktop(msg.sender_name || 'Team Chat', msg.body || '📎 Shared an attachment', cid);
                }
                return;
            }

            conv.last_message_id = msg.id;
            conv.last_message_at = msg.created_at;
            conv.last_msg_sender_id = msg.sender_id;
            conv.last_msg_sender_name = msg.sender_name;
            conv.last_msg_preview = msg.body
                ? msg.body.replace(/\s+/g, ' ').slice(0, 90)
                : (msg.attachments && msg.attachments.length ? '📎 Shared an attachment' : '');

            // Keep cached background conversations warm so switching to them is instant
            const cachedConv = convCache.get(cid);
            if (cachedConv && !cachedConv.messages.some((m) => m.id === msg.id)) {
                cachedConv.messages.push(msg);
                if (cachedConv.messages.length > 50) cachedConv.messages.shift();
            }

            if (cid === state.activeConvId) {
                const exists = state.messages.some((m) => m.id === msg.id);
                if (!exists) {
                    const wrap = $('tcMessagesWrap');
                    const nearBottom = state.pinnedToBottom || (wrap.scrollHeight - wrap.scrollTop - wrap.clientHeight) < 120;
                    state.messages.push(msg);
                    appendMessageToDom(msg);
                    saveConvToCache(cid);
                    if (nearBottom || msg.is_mine) {
                        scrollToBottom();
                        if (!msg.is_mine) markConversationRead(cid, msg.id);
                    } else {
                        $('tcScrollBottomBtn').style.display = 'inline-block';
                    }
                }
            } else if (!msg.is_mine) {
                conv.unread_count = (conv.unread_count || 0) + 1;
            }

            // Re-sort conversations by latest activity
            sortConversations();
            renderConversations();
            recalcTotalUnread();

            if (!msg.is_mine && conv.notify_level !== 'muted') {
                playChime();
                const title = conv.type === 'dm' ? msg.sender_name : `#${conv.name} · ${msg.sender_name}`;
                notifyDesktop(title, conv.last_msg_preview || 'New message', cid);
            }
            return;
        }

        if (type === 'message_edited' && cid === state.activeConvId) {
            const m = state.messages.find((x) => x.id === Number(payload.message_id));
            if (m) {
                m.body = payload.body;
                m.is_edited = 1;
                m.edited_at = payload.edited_at;
                updateMessageInDom(m.id);
            }
            return;
        }

        if (type === 'message_deleted' && cid === state.activeConvId) {
            const m = state.messages.find((x) => x.id === Number(payload.message_id));
            if (m) {
                m.is_deleted = 1;
                m.body = '';
                m.attachments = [];
                m.is_pinned = 0;
                updateMessageInDom(m.id);
            }
            return;
        }

        if (type === 'message_pinned' && cid === state.activeConvId) {
            const m = state.messages.find((x) => x.id === Number(payload.message_id));
            if (m) {
                m.is_pinned = Number(payload.is_pinned || 0);
                updateMessageInDom(m.id);
                if ($('tcShell').classList.contains('details-open')) loadConversationDetails(cid);
            }
            return;
        }

        if (type === 'reaction_updated' && cid === state.activeConvId) {
            const m = state.messages.find((x) => x.id === Number(payload.message_id));
            if (m) {
                const myName = state.me ? state.me.name : '';
                m.reactions = (payload.reactions || []).map((r) => ({
                    ...r,
                    me: Array.isArray(r.users) && r.users.includes(myName),
                }));
                updateMessageInDom(m.id);
            }
            return;
        }

        if (type === 'read_receipt' && cid === state.activeConvId) {
            if (state.me && Number(payload.user_id) !== Number(state.me.user_id)) {
                const conv = getActiveConv();
                if (conv && conv.type === 'dm') {
                    state.otherLastReadId = Math.max(state.otherLastReadId, Number(payload.last_read_message_id || 0));
                    updateDmSeenIndicator();
                }
                if (state.openMessageInfoMsgId) {
                    openMessageInfoModal(state.openMessageInfoMsgId, true);
                }
            }
        }
    }

    function sortConversations() {
        state.conversations.sort((a, b) => {
            if ((b.is_pinned || 0) !== (a.is_pinned || 0)) return (b.is_pinned || 0) - (a.is_pinned || 0);
            const ta = new Date((a.last_message_at || '').replace(' ', 'T')).getTime() || 0;
            const tb = new Date((b.last_message_at || '').replace(' ', 'T')).getTime() || 0;
            return tb - ta;
        });
    }

    function recalcTotalUnread() {
        let total = 0;
        state.conversations.forEach((c) => {
            if (c.notify_level !== 'muted') total += Number(c.unread_count || 0);
        });
        updateGlobalBadge(total);
        if (state.bc) {
            try { state.bc.postMessage({ type: 'unread_sync', total_unread: total }); } catch (e) {}
        }
    }

    function getActiveConv() {
        return state.conversations.find((c) => c.id === state.activeConvId) || null;
    }

    // ── Rendering: Conversations Sidebar ──────────────────────────────────────
    function renderConversations() {
        const container = $('tcConvList');
        const q = ($('tcFilterInput').value || '').trim().toLowerCase();

        const filtered = state.conversations.filter((c) => {
            if (!q) return true;
            const hay = `${c.name} ${c.description || ''} ${c.dm_user ? c.dm_user.username + ' ' + c.dm_user.role_label : ''}`.toLowerCase();
            return hay.includes(q);
        });

        const pinned   = filtered.filter((c) => c.is_pinned);
        const channels = filtered.filter((c) => !c.is_pinned && (c.type === 'channel' || c.type === 'project'));
        const dms      = filtered.filter((c) => !c.is_pinned && (c.type === 'dm' || c.type === 'group'));

        let html = '';

        if (pinned.length > 0) {
            html += `<div class="tc-section-head"><span><i class="fas fa-thumbtack" style="margin-right:4px;"></i> Pinned</span></div>`;
            html += pinned.map(renderConvItem).join('');
        }

        html += `
            <div class="tc-section-head">
                <span>Channels</span>
                <span class="tc-section-actions">
                    <button type="button" class="tc-mini-btn" data-action="browse-channels" title="Browse public channels"><i class="fas fa-compass"></i></button>
                    <button type="button" class="tc-mini-btn" data-action="create-channel" title="Create channel"><i class="fas fa-plus"></i></button>
                </span>
            </div>
        `;
        html += channels.length ? channels.map(renderConvItem).join('') : `<div style="padding:6px 10px;font-size:12px;color:var(--tc-text-muted);">No channels match.</div>`;

        html += `
            <div class="tc-section-head" style="margin-top:6px;">
                <span>Direct Messages</span>
                <span class="tc-section-actions">
                    <button type="button" class="tc-mini-btn" data-action="new-dm" title="New DM or Group"><i class="fas fa-plus"></i></button>
                </span>
            </div>
        `;
        html += dms.length ? dms.map(renderConvItem).join('') : `<div style="padding:6px 10px;font-size:12px;color:var(--tc-text-muted);">Click + to message a teammate.</div>`;

        container.innerHTML = html;
    }

    function renderConvItem(c) {
        const isActive = c.id === state.activeConvId;
        const unread = Number(c.unread_count || 0);
        const isDm = c.type === 'dm';
        const isGroup = c.type === 'group';
        const presence = isDm && c.dm_user ? c.dm_user.presence : '';

        let avatarHtml = '#';
        let hasPhoto = false;
        if (c.type === 'project') avatarHtml = '<i class="fas fa-folder" style="font-size:13px;"></i>';
        else if (c.is_readonly) avatarHtml = '<i class="fas fa-bullhorn" style="font-size:13px;"></i>';
        else if (c.is_private && !isDm && !isGroup) avatarHtml = '<i class="fas fa-lock" style="font-size:12px;"></i>';
        else if (isGroup) avatarHtml = '<i class="fas fa-users" style="font-size:13px;"></i>';
        else if (isDm) {
            const dmAv = c.dm_user && c.dm_user.avatar ? c.dm_user.avatar : null;
            hasPhoto = !!dmAv;
            avatarHtml = avatarInner(dmAv, c.name);
        }

        const dotHtml = isDm ? `<span class="tc-avatar-dot tc-dot ${esc(presence || 'offline')}"></span>` : '';
        const mutedHtml = c.notify_level === 'muted' ? `<i class="fas fa-bell-slash tc-muted-icon"></i>` : '';
        const previewPrefix = c.last_msg_sender_name && c.last_msg_preview && !isDm ? `${c.last_msg_sender_name.split(' ')[0]}: ` : '';

        return `
            <div class="tc-conv-item ${isActive ? 'active' : ''} ${unread > 0 ? 'unread' : ''}" data-conv-id="${c.id}">
                <div class="tc-conv-avatar ${isDm ? 'dm' : ''} ${hasPhoto ? 'has-photo' : ''}">${avatarHtml}${dotHtml}</div>
                <div class="tc-conv-meta">
                    <div class="tc-conv-top">
                        <span class="tc-conv-name">${isDm || isGroup ? esc(c.name) : '#' + esc(c.name)}${mutedHtml}</span>
                        <span class="tc-conv-time">${esc(formatShortDate(c.last_message_at))}</span>
                    </div>
                    <div class="tc-conv-bottom">
                        <span class="tc-conv-preview">${esc(previewPrefix + (c.last_msg_preview || (c.description || 'No messages yet')))}</span>
                        ${unread > 0 ? `<span class="tc-unread-pill">${unread > 99 ? '99+' : unread}</span>` : ''}
                    </div>
                </div>
            </div>
        `;
    }

    // ── Open & Render Conversation ────────────────────────────────────────────
    async function openConversation(convId, opts = {}) {
        const conv = state.conversations.find((c) => c.id === convId);
        if (!conv) return;

        if (state.activeConvId && state.activeConvId !== convId) {
            saveConvToCache(state.activeConvId);
        }

        const token = ++state.openToken;
        state.activeConvId = convId;
        state.isLoadingOlder = false;
        state.lazyLoadReady = false;
        state.pinnedToBottom = !opts.scrollToMsgId;
        state.myLastReadOnOpen = conv.last_read_message_id || 0;
        clearContextBanner();
        clearStagedFiles();
        setOlderLoaderState(false);

        $('tcShell').classList.add('mobile-chat-open');
        $('tcEmptyState').style.display = 'none';
        $('tcHeaderActions').style.display = 'flex';
        $('tcComposerWrap').style.display = 'block';
        $('tcScrollBottomBtn').style.display = 'none';

        renderChatHeader(conv);
        renderComposerPermissions(conv);
        renderConversations();
        renderTypingBar();

        const list = $('tcMessagesList');
        const wrap = $('tcMessagesWrap');
        const cached = !opts.scrollToMsgId ? convCache.get(convId) : null;

        if (cached && cached.messages && cached.messages.length) {
            state.messages = [...cached.messages];
            state.hasMore = !!cached.hasMore;
            state.otherLastReadId = Number(cached.otherLastReadId || 0);
            list.style.visibility = 'hidden';
            renderMessages();
            wrap.scrollTop = wrap.scrollHeight;
            list.style.visibility = '';
            observeLazyImages(list);
        } else {
            state.messages = [];
            state.hasMore = false;
            state.otherLastReadId = 0;
            list.style.visibility = '';
            list.innerHTML = `<div class="tc-skeleton-wrap"><div class="tc-skeleton-line"></div><div class="tc-skeleton-line short"></div></div>`;
        }

        try {
            const lastCachedId = (cached && cached.messages && cached.messages.length)
                ? cached.messages[cached.messages.length - 1].id
                : 0;
            const params = {
                conversation_id: convId,
                limit: MESSAGE_PAGE_SIZE,
                active_conv_id: getActivelyViewedConvId() || convId,
            };
            if (lastCachedId > 0) params.after_id = lastCachedId;

            const data = await apiGet('get_messages', params);
            if (token !== state.openToken) return;
            if (!data.ok) {
                showNotice(data.message || 'Could not load messages.', true);
                return;
            }
            clearConversationNotifications(convId);
            state.myLastReadOnOpen = Number(data.my_last_read_id || 0);
            state.otherLastReadId = Number(data.other_last_read_id || 0);

            if (lastCachedId > 0) {
                const existing = new Set(state.messages.map((m) => m.id));
                const added = (data.messages || []).filter((m) => !existing.has(m.id));
                added.forEach((m) => {
                    state.messages.push(m);
                    appendMessageToDom(m);
                });
                updateDmSeenIndicator();
                if (added.length && state.pinnedToBottom) {
                    wrap.scrollTop = wrap.scrollHeight;
                }
            } else {
                state.messages = data.messages || [];
                state.hasMore = !!data.has_more;

                // Render hidden for 1 layout pass so we anchor directly at the bottom (no slide-from-top flash)
                list.style.visibility = 'hidden';
                renderMessages();

                if (opts.scrollToMsgId) {
                    scrollToMessage(opts.scrollToMsgId, true);
                } else {
                    wrap.scrollTop = wrap.scrollHeight;
                    $('tcScrollBottomBtn').style.display = 'none';
                }

                list.style.visibility = '';
            }

            saveConvToCache(convId);

            requestAnimationFrame(() => {
                if (token !== state.openToken) return;
                if (!opts.scrollToMsgId && state.pinnedToBottom) {
                    wrap.scrollTop = wrap.scrollHeight;
                }
                observeLazyImages(list);
                // Arm automatic reverse-infinite lazy loading only after initial bottom anchor settles
                setTimeout(() => {
                    if (token === state.openToken) {
                        state.lazyLoadReady = true;
                        // If content didn't even fill the viewport and server has more, top-up once
                        if (state.hasMore && wrap.scrollHeight <= wrap.clientHeight + 80) {
                            loadOlderMessages();
                        }
                    }
                }, 120);
            });

            // Mark read
            const latestId = state.messages.length ? state.messages[state.messages.length - 1].id : 0;
            if (latestId > 0 && (conv.unread_count > 0 || latestId > conv.last_read_message_id)) {
                markConversationRead(convId, latestId);
            }

            if ($('tcShell').classList.contains('details-open')) {
                loadConversationDetails(convId);
            }
        } catch (err) {
            if (token === state.openToken) {
                $('tcMessagesList').style.visibility = '';
                showNotice('Failed to load messages.', true);
            }
        }
    }

    function setOlderLoaderState(visible, text = 'Loading earlier messages…') {
        const loader = $('tcOlderLoader');
        if (!loader) return;
        loader.style.display = visible ? 'flex' : 'none';
        const txt = $('tcOlderLoaderText');
        if (txt) txt.textContent = text;
    }

    async function loadOlderMessages() {
        if (!state.activeConvId || !state.hasMore || state.isLoadingOlder || !state.messages.length) return;
        const convId = state.activeConvId;
        const token = state.openToken;
        const firstId = state.messages[0].id;
        const wrap = $('tcMessagesWrap');

        state.isLoadingOlder = true;
        setOlderLoaderState(true);

        try {
            const res = await apiGet('get_messages', {
                conversation_id: convId,
                before_id: firstId,
                limit: MESSAGE_PAGE_SIZE,
            });
            if (token !== state.openToken || convId !== state.activeConvId) return;

            if (res.ok && Array.isArray(res.messages) && res.messages.length) {
                const existingIds = new Set(state.messages.map((m) => m.id));
                const older = res.messages.filter((m) => !existingIds.has(m.id));
                state.hasMore = !!res.has_more;

                if (older.length) {
                    const prevScrollHeight = wrap.scrollHeight;
                    const prevScrollTop = wrap.scrollTop;
                    state.messages = [...older, ...state.messages];
                    prependOlderMessagesToDom(older);
                    // Preserve exact visual viewport position with zero jump
                    wrap.scrollTop = prevScrollTop + (wrap.scrollHeight - prevScrollHeight);
                    observeLazyImages($('tcMessagesList'));
                }
            } else {
                state.hasMore = false;
            }
        } catch (e) {
            // Allow retrying automatically on next scroll up
        } finally {
            if (token === state.openToken) {
                state.isLoadingOlder = false;
                setOlderLoaderState(false);
            }
        }
    }

    function canDeleteConversation(conv) {
        if (!conv || !state.me) return false;
        if (conv.is_default || conv.type === 'dm') return false;
        return !!(state.me.is_superadmin || conv.member_role === 'owner' || Number(conv.created_by) === Number(state.me.user_id));
    }

    async function handleDeleteConversation() {
        const conv = getActiveConv();
        if (!conv || !canDeleteConversation(conv)) return;
        const kind = conv.type === 'group' ? 'Group' : 'Channel';
        const ok = typeof window.showConfirmDialog === 'function'
            ? await window.showConfirmDialog({
                title: `Delete ${kind}`,
                message: `Are you sure you want to delete <strong>${esc(conv.name)}</strong>? All members will lose access to this ${kind.toLowerCase()}.`,
                confirmText: `Delete ${kind}`,
                confirmClass: 'btn-danger',
                icon: 'fas fa-trash-alt',
            })
            : confirm(`Delete ${kind} "${conv.name}" for all members?`);
        if (!ok) return;

        const res = await apiPost('delete_conversation', { conversation_id: conv.id });
        if (res.ok) {
            state.conversations = res.conversations || [];
            state.browseable = res.browseable || state.browseable;
            renderConversations();
            updateGlobalBadge(res.total_unread || 0);
            $('tcShell').classList.remove('details-open');
            $('tcBtnDetails').classList.remove('active');
            showNotice(`${kind} deleted.`);
            if (state.conversations[0]) {
                openConversation(state.conversations[0].id);
            } else {
                state.activeConvId = 0;
                $('tcEmptyState').style.display = 'flex';
                $('tcMessagesList').innerHTML = '';
                $('tcComposerWrap').style.display = 'none';
                $('tcHeaderActions').style.display = 'none';
            }
        } else {
            showNotice(res.message || `Could not delete ${kind.toLowerCase()}.`, true);
        }
    }

    function renderChatHeader(conv) {
        const av = $('tcHeaderAvatar');
        const isDm = conv.type === 'dm';
        const dmAv = isDm && conv.dm_user && conv.dm_user.avatar ? conv.dm_user.avatar : null;
        av.className = 'tc-header-avatar' + (isDm ? ' dm' : '') + (dmAv ? ' has-photo' : '');
        if (isDm) av.innerHTML = avatarInner(dmAv, conv.name);
        else if (conv.type === 'project') av.innerHTML = '<i class="fas fa-folder"></i>';
        else if (conv.is_readonly) av.innerHTML = '<i class="fas fa-bullhorn"></i>';
        else if (conv.type === 'group') av.innerHTML = '<i class="fas fa-users"></i>';
        else if (conv.is_private) av.innerHTML = '<i class="fas fa-lock"></i>';
        else av.textContent = '#';

        $('tcHeaderTitle').textContent = (isDm || conv.type === 'group') ? conv.name : '#' + conv.name;

        const badge = $('tcHeaderBadge');
        if (conv.type === 'project') {
            badge.textContent = 'Project Channel';
            badge.style.display = 'inline-block';
        } else if (conv.is_readonly) {
            badge.textContent = 'Announcements';
            badge.style.display = 'inline-block';
        } else if (isDm && conv.dm_user) {
            badge.textContent = conv.dm_user.role_label;
            badge.style.display = 'inline-block';
        } else {
            badge.style.display = 'none';
        }

        if (isDm && conv.dm_user) {
            const p = conv.dm_user.presence || 'offline';
            const statusText = p.charAt(0).toUpperCase() + p.slice(1);
            const custom = conv.dm_user.custom_status ? ` · ${conv.dm_user.custom_status}` : '';
            $('tcHeaderSub').innerHTML = `<span class="tc-dot ${esc(p)}" style="vertical-align:middle;margin-right:5px;"></span>${esc(statusText + custom)}`;
        } else {
            const desc = conv.description ? ` · ${conv.description}` : '';
            $('tcHeaderSub').textContent = `${conv.member_count || 1} member${conv.member_count === 1 ? '' : 's'}${desc}`;
        }

        $('tcBtnPinConv').classList.toggle('active', !!conv.is_pinned);
        $('tcBtnMuteConv').classList.toggle('active', conv.notify_level === 'muted');
        $('tcBtnMuteConv').innerHTML = conv.notify_level === 'muted' ? '<i class="fas fa-bell-slash"></i>' : '<i class="fas fa-bell"></i>';
        const delBtn = $('tcBtnDeleteConv');
        if (delBtn) {
            const canDel = canDeleteConversation(conv);
            delBtn.style.display = canDel ? 'inline-flex' : 'none';
            delBtn.title = conv.type === 'group' ? 'Delete group' : 'Delete channel';
        }
    }

    function renderComposerPermissions(conv) {
        const readonly = !conv.can_post;
        $('tcReadonlyBanner').style.display = readonly ? 'block' : 'none';
        $('tcComposerForm').style.display = readonly ? 'none' : 'flex';
    }

    // ── Image Lazy Loading, Aspect-Ratio Sizing & Progressive Lightbox ───────
    function computeThumbBox(rawW, rawH) {
        const w = Number(rawW) || 0;
        const h = Number(rawH) || 0;
        if (w <= 0 || h <= 0) {
            return { known: false, style: 'width:220px;aspect-ratio:4/3;', w: 220, h: 165 };
        }
        const maxW = 260;
        const maxH = 220;
        const scale = Math.min(1, maxW / w, maxH / h);
        const dispW = Math.max(110, Math.round(w * scale));
        const dispH = Math.max(80, Math.round(h * scale));
        return {
            known: true,
            style: `width:${dispW}px;aspect-ratio:${w}/${h};`,
            w: dispW,
            h: dispH,
        };
    }

    function activateLazyImage(img) {
        if (!img || !img.dataset.src) return;
        const src = img.dataset.src;
        img.removeAttribute('data-src');
        const wrap = img.closest('.tc-att-img-wrap');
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
            if (hadUnknownDims && state.pinnedToBottom) {
                const scroller = $('tcMessagesWrap');
                if (scroller) scroller.scrollTop = scroller.scrollHeight;
            }
        };

        img.addEventListener('load', () => {
            if (typeof img.decode === 'function') {
                img.decode().then(finish).catch(finish);
            } else {
                finish();
            }
        }, { once: true });

        img.addEventListener('error', () => {
            // Fallback to raw inline URL if thumbnail variant fails
            const fallback = img.dataset.fallbackSrc;
            if (fallback && img.src !== fallback) {
                img.removeAttribute('data-fallback-src');
                img.src = fallback;
                return;
            }
            if (wrap) {
                wrap.classList.remove('is-loading');
                wrap.classList.add('is-error');
            }
        }, { once: true });

        img.src = src;
        if (img.complete && img.naturalWidth > 0) {
            finish();
        }
    }

    function setupScrollObservers() {
        const wrap = $('tcMessagesWrap');
        const sentinel = $('tcTopSentinel');
        if (!wrap) return;

        if ('IntersectionObserver' in window) {
            state.imgObserver = new IntersectionObserver((entries) => {
                entries.forEach((entry) => {
                    if (entry.isIntersecting) {
                        const img = entry.target;
                        state.imgObserver.unobserve(img);
                        activateLazyImage(img);
                    }
                });
            }, {
                root: wrap,
                rootMargin: '320px 0px',
                threshold: 0.01,
            });

            if (sentinel) {
                state.topObserver = new IntersectionObserver((entries) => {
                    entries.forEach((entry) => {
                        if (entry.isIntersecting && state.lazyLoadReady && state.hasMore && !state.isLoadingOlder) {
                            loadOlderMessages();
                        }
                    });
                }, {
                    root: wrap,
                    rootMargin: '260px 0px 0px 0px',
                    threshold: 0,
                });
                state.topObserver.observe(sentinel);
            }
        }
    }

    function observeLazyImages(container) {
        if (!container) return;
        const imgs = container.querySelectorAll('img.tc-lazy-img[data-src]');
        if (!imgs.length) return;
        if (state.imgObserver) {
            imgs.forEach((img) => state.imgObserver.observe(img));
        } else {
            imgs.forEach((img) => activateLazyImage(img));
        }
    }

    function openLightbox(thumbSrc, fullSrc, name, dlUrl) {
        const token = ++state.lightboxToken;
        const imgEl = $('tcLightboxImg');
        const spinner = $('tcLightboxSpinner');
        $('tcLightboxCaption').textContent = name || '';
        $('tcLightboxDownload').href = dlUrl || fullSrc || thumbSrc;

        const targetFull = fullSrc || thumbSrc;
        if (thumbSrc && thumbSrc !== targetFull) {
            imgEl.src = thumbSrc;
            imgEl.classList.add('is-upgrading');
            if (spinner) spinner.style.display = 'inline-block';
            const loader = new Image();
            loader.onload = () => {
                if (token !== state.lightboxToken) return;
                imgEl.src = targetFull;
                imgEl.classList.remove('is-upgrading');
                if (spinner) spinner.style.display = 'none';
            };
            loader.onerror = () => {
                if (token !== state.lightboxToken) return;
                imgEl.classList.remove('is-upgrading');
                if (spinner) spinner.style.display = 'none';
            };
            loader.src = targetFull;
        } else {
            imgEl.classList.remove('is-upgrading');
            if (spinner) spinner.style.display = 'none';
            imgEl.src = targetFull;
        }
        openModal('tcLightbox');
    }

    // ── Message HTML Builder & Surgical DOM Updates ──────────────────────────
    function isGroupedWith(m, prevMsg) {
        if (!prevMsg || prevMsg.msg_type === 'system' || m.msg_type === 'system' || m.reply_to) return false;
        if (formatDayHeader(m.created_at) !== formatDayHeader(prevMsg.created_at)) return false;
        if (m.sender_id !== prevMsg.sender_id) return false;
        const ts = new Date((m.created_at || '').replace(' ', 'T')).getTime() || 0;
        const prevTs = new Date((prevMsg.created_at || '').replace(' ', 'T')).getTime() || 0;
        return (ts - prevTs) < 5 * 60 * 1000;
    }

    function buildSingleMessageHtml(m, isGrouped, conv) {
        if (m.msg_type === 'system') {
            return `<div class="tc-msg-system" id="tc-msg-${m.id}" data-msg-id="${m.id}">${esc(m.body)} · ${esc(formatTime(m.created_at))}</div>`;
        }

        const isMine = !!m.is_mine;
        const showSenderName = !isMine && !isGrouped && (!conv || conv.type !== 'dm');
        const canEdit = isMine && !m.is_deleted;
        const canDelete = !m.is_deleted && (isMine || (state.me && state.me.is_superadmin) || (conv && ['owner', 'admin'].includes(conv.member_role)));

        let replyHtml = '';
        if (m.reply_to && !m.is_deleted) {
            replyHtml = `
                <div class="tc-reply-quote" data-jump-msg="${m.reply_to.id}">
                    <strong>${esc(m.reply_to.sender_name)}</strong>
                    <span>${esc(m.reply_to.body || 'Attachment')}</span>
                </div>
            `;
        }

        let attHtml = '';
        if (!m.is_deleted && m.attachments && m.attachments.length) {
            attHtml = `<div class="tc-attachments-grid">` + m.attachments.map((a) => {
                const mime = String(a.mime_type || '').toLowerCase();
                if (a.is_image) {
                    const thumbSrc = a.thumb_url || a.inline_url;
                    const viewSrc  = a.view_url || a.inline_url;
                    const box      = computeThumbBox(a.image_width, a.image_height);
                    return `<div class="tc-att-img-wrap is-loading" style="${box.style}" ${box.known ? '' : 'data-dims-unknown="1"'} data-lightbox-thumb="${esc(thumbSrc)}" data-lightbox-src="${esc(viewSrc)}" data-lightbox-name="${esc(a.original_name)}" data-lightbox-dl="${esc(a.url)}">
                        <img class="tc-lazy-img" data-src="${esc(thumbSrc)}" data-fallback-src="${esc(a.inline_url)}" alt="${esc(a.original_name)}" width="${box.w}" height="${box.h}" decoding="async" loading="lazy">
                    </div>`;
                }
                if (mime === 'video/mp4' || mime === 'video/webm') {
                    return `<div class="tc-att-media-wrap">
                        <video controls preload="metadata" playsinline src="${esc(a.inline_url)}"></video>
                        <div class="tc-att-media-caption">
                            <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${esc(a.original_name)}</span>
                            <a href="${esc(a.url)}" download title="Download"><i class="fas fa-download"></i></a>
                        </div>
                    </div>`;
                }
                if (['audio/mpeg', 'audio/wav', 'audio/ogg', 'audio/mp4', 'audio/webm'].includes(mime)) {
                    return `<div class="tc-att-media-wrap" style="padding:6px 8px 4px;">
                        <audio controls preload="metadata" src="${esc(a.inline_url)}"></audio>
                        <div class="tc-att-media-caption" style="padding:4px 2px 2px;">
                            <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${esc(a.original_name)}</span>
                            <a href="${esc(a.url)}" download title="Download"><i class="fas fa-download"></i></a>
                        </div>
                    </div>`;
                }
                const ic = fileIconClass(a.original_name, a.mime_type);
                return `<a class="tc-att-file-card" href="${esc(a.url)}" target="_blank" rel="noopener">
                    <span class="tc-att-file-icon"><i class="fas ${ic}"></i></span>
                    <span style="min-width:0;">
                        <div class="tc-att-file-name">${esc(a.original_name)}</div>
                        <div class="tc-att-file-size">${esc(formatBytes(a.file_size))}</div>
                    </span>
                </a>`;
            }).join('') + `</div>`;
        }

        let reactHtml = '';
        if (!m.is_deleted && m.reactions && m.reactions.length) {
            reactHtml = `<div class="tc-reactions-row">` + m.reactions.map((r) => `
                <button type="button" class="tc-react-pill ${r.me ? 'me' : ''}" data-react-msg="${m.id}" data-react-emoji="${esc(r.emoji)}" title="${esc((r.users || []).join(', '))}">
                    <span>${esc(r.emoji)}</span><span>${r.count}</span>
                </button>
            `).join('') + `</div>`;
        }

        const quickReactBtns = ['👍', '❤️', '🔥', '✅'].map((em) =>
            `<button type="button" class="tc-msg-act-btn" data-react-msg="${m.id}" data-react-emoji="${em}" title="React ${em}">${em}</button>`
        ).join('');

        const showMsgInfo = !!(isMine && conv && conv.type !== 'dm');
        const toolbarHtml = m.is_deleted ? '' : `
            <div class="tc-msg-actions">
                ${quickReactBtns}
                <button type="button" class="tc-msg-act-btn" data-reply-msg="${m.id}" title="Reply"><i class="fas fa-reply"></i></button>
                ${showMsgInfo ? `<button type="button" class="tc-msg-act-btn" data-info-msg="${m.id}" title="Message info (Seen by)"><i class="fas fa-info-circle"></i></button>` : ''}
                <button type="button" class="tc-msg-act-btn" data-pin-msg="${m.id}" title="${m.is_pinned ? 'Unpin' : 'Pin'}"><i class="fas fa-thumbtack"></i></button>
                ${canEdit ? `<button type="button" class="tc-msg-act-btn" data-edit-msg="${m.id}" title="Edit"><i class="fas fa-pen"></i></button>` : ''}
                ${canDelete ? `<button type="button" class="tc-msg-act-btn danger" data-del-msg="${m.id}" title="Delete"><i class="fas fa-trash"></i></button>` : ''}
            </div>
        `;

        const bodyHtml = m.is_deleted
            ? `<div class="tc-msg-body deleted"><i class="fas fa-ban" style="font-size:11px;margin-right:4px;"></i>Message deleted</div>`
            : (m.body ? `<div class="tc-msg-body">${formatMessageBody(m.body)}</div>` : '');

        const metaLine = `
            <div class="tc-bubble-meta">
                ${m.is_pinned ? `<span class="tc-meta-pin" title="Pinned"><i class="fas fa-thumbtack"></i></span>` : ''}
                ${m.is_edited && !m.is_deleted ? `<span class="tc-edited-tag">edited</span>` : ''}
                <span class="tc-msg-time">${esc(formatTime(m.created_at))}</span>
            </div>
        `;

        const avatarCol = isMine
            ? ''
            : (isGrouped
                ? `<div class="tc-msg-avatar-spacer"></div>`
                : `<div class="tc-msg-avatar ${m.sender_avatar ? 'has-photo' : ''}" title="${esc(m.sender_name)}">${avatarInner(m.sender_avatar, m.sender_name)}</div>`);

        return `
            <div class="tc-msg-row ${isMine ? 'mine' : 'other'} ${isGrouped ? 'grouped' : ''}" id="tc-msg-${m.id}" data-msg-id="${m.id}">
                ${avatarCol}
                <div class="tc-msg-stack">
                    ${showSenderName ? `<div class="tc-msg-author">${esc(m.sender_name)}</div>` : ''}
                    <div class="tc-bubble-wrap">
                        <div class="tc-bubble ${m.is_deleted ? 'is-deleted' : ''}">
                            ${replyHtml}
                            ${bodyHtml}
                            ${attHtml}
                            ${metaLine}
                        </div>
                        ${toolbarHtml}
                    </div>
                    ${reactHtml}
                </div>
            </div>
        `;
    }

    function updateDmSeenIndicator() {
        const list = $('tcMessagesList');
        if (!list) return;
        list.querySelectorAll('.tc-seen-indicator').forEach((el) => el.remove());
        const conv = getActiveConv();
        if (!conv || conv.type !== 'dm') return;
        const lastMyMsg = [...state.messages].reverse().find((m) => m.is_mine && !m.is_deleted);
        if (!lastMyMsg || state.otherLastReadId < lastMyMsg.id) return;
        const row = document.getElementById('tc-msg-' + lastMyMsg.id);
        if (row) {
            row.insertAdjacentHTML('afterend', `<div class="tc-seen-indicator"><i class="fas fa-check-double"></i> Seen</div>`);
        }
    }

    function renderMessages() {
        const list = $('tcMessagesList');
        const conv = getActiveConv();
        if (!state.messages.length) {
            list.innerHTML = `<div class="tc-msg-system" style="padding:48px 12px;">No messages yet. Start the conversation.</div>`;
            return;
        }

        let html = '';
        let prevDay = '';
        let prevMsg = null;
        let insertedUnreadLine = false;

        state.messages.forEach((m) => {
            const day = formatDayHeader(m.created_at);
            if (day !== prevDay) {
                html += `<div class="tc-date-divider" data-day="${esc(day)}"><span>${esc(day)}</span></div>`;
                prevDay = day;
                prevMsg = null;
            }

            if (!insertedUnreadLine && state.myLastReadOnOpen > 0 && m.id > state.myLastReadOnOpen && !m.is_mine) {
                html += `<div class="tc-unread-divider"><span>New Messages</span></div>`;
                insertedUnreadLine = true;
                prevMsg = null;
            }

            const grouped = isGroupedWith(m, prevMsg);
            html += buildSingleMessageHtml(m, grouped, conv);
            prevMsg = m.msg_type === 'system' ? null : m;
        });

        list.innerHTML = html;
        updateDmSeenIndicator();
        state.activeActionsMsgId = 0;
    }

    function prependOlderMessagesToDom(olderMessages) {
        const list = $('tcMessagesList');
        const conv = getActiveConv();
        if (!list || !olderMessages.length) return;

        let html = '';
        let prevDay = '';
        let prevMsg = null;

        olderMessages.forEach((m) => {
            const day = formatDayHeader(m.created_at);
            if (day !== prevDay) {
                html += `<div class="tc-date-divider" data-day="${esc(day)}"><span>${esc(day)}</span></div>`;
                prevDay = day;
                prevMsg = null;
            }
            const grouped = isGroupedWith(m, prevMsg);
            html += buildSingleMessageHtml(m, grouped, conv);
            prevMsg = m.msg_type === 'system' ? null : m;
        });

        // Deduplicate date divider at the seam if the first existing divider matches the last prepended day
        const firstExisting = list.firstElementChild;
        if (firstExisting && firstExisting.classList.contains('tc-date-divider') && firstExisting.dataset.day === prevDay) {
            firstExisting.remove();
        }

        const tpl = document.createElement('template');
        tpl.innerHTML = html;
        list.insertBefore(tpl.content, list.firstChild);

        // Update grouping on the single seam message (previously index 0) if needed
        const seamIdx = olderMessages.length;
        if (state.messages[seamIdx] && isGroupedWith(state.messages[seamIdx], prevMsg)) {
            updateMessageInDom(state.messages[seamIdx].id);
        }
    }

    function appendMessageToDom(msg) {
        const list = $('tcMessagesList');
        const conv = getActiveConv();
        if (!list) return;

        // If empty-state notice was shown, do a clean render
        if (state.messages.length === 1) {
            renderMessages();
            observeLazyImages(list);
            return;
        }

        const prevMsg = state.messages.length >= 2 ? state.messages[state.messages.length - 2] : null;
        const day = formatDayHeader(msg.created_at);
        const prevDay = prevMsg ? formatDayHeader(prevMsg.created_at) : '';
        let html = '';

        if (day !== prevDay) {
            html += `<div class="tc-date-divider" data-day="${esc(day)}"><span>${esc(day)}</span></div>`;
        }
        const grouped = day === prevDay && isGroupedWith(msg, prevMsg);
        html += buildSingleMessageHtml(msg, grouped, conv);

        const tpl = document.createElement('template');
        tpl.innerHTML = html;
        const addedNodes = Array.from(tpl.content.children);
        list.appendChild(tpl.content);

        addedNodes.forEach((node) => observeLazyImages(node));
        updateDmSeenIndicator();
    }

    function updateMessageInDom(msgId) {
        const idx = state.messages.findIndex((x) => x.id === msgId);
        if (idx === -1) return;
        const m = state.messages[idx];
        const existing = document.getElementById('tc-msg-' + msgId);
        if (!existing) return;

        const conv = getActiveConv();
        const prevMsg = idx > 0 ? state.messages[idx - 1] : null;
        const grouped = isGroupedWith(m, prevMsg);

        const tpl = document.createElement('template');
        tpl.innerHTML = buildSingleMessageHtml(m, grouped, conv).trim();
        const nextEl = tpl.content.firstElementChild;
        if (nextEl) {
            existing.replaceWith(nextEl);
            observeLazyImages(nextEl);
        }
        updateDmSeenIndicator();
        saveConvToCache(state.activeConvId);
    }

    function closeMessageActions() {
        document.querySelectorAll('.tc-msg-row.actions-open, .tc-msg-row.actions-below, .tc-msg-row.pressing').forEach((el) => {
            el.classList.remove('actions-open', 'actions-below', 'pressing');
        });
        state.activeActionsMsgId = 0;
    }

    function formatSeenTimestamp(dtStr) {
        if (!dtStr) return 'Seen';
        const d = new Date(dtStr.replace(' ', 'T'));
        if (isNaN(d.getTime())) return 'Seen';
        const today = new Date();
        const yest = new Date();
        yest.setDate(today.getDate() - 1);
        const t = d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        if (d.toDateString() === today.toDateString()) return `Today, ${t}`;
        if (d.toDateString() === yest.toDateString()) return `Yesterday, ${t}`;
        return d.toLocaleDateString([], { month: 'short', day: 'numeric' }) + `, ${t}`;
    }

    async function openMessageInfoModal(msgId, silentRefresh = false) {
        if (!msgId) return;
        state.openMessageInfoMsgId = msgId;
        const body = $('tcMessageInfoBody');
        if (!silentRefresh) {
            body.innerHTML = `<div class="tc-skeleton-wrap"><div class="tc-skeleton-line"></div><div class="tc-skeleton-line short"></div></div>`;
            openModal('tcModalMessageInfo');
        }
        try {
            const res = await apiGet('message_info', { message_id: msgId });
            if (!res.ok || !res.message) {
                if (!silentRefresh) {
                    body.innerHTML = `<div class="tc-details-empty">${esc(res.message || 'Could not load message info.')}</div>`;
                }
                return;
            }
            if (state.openMessageInfoMsgId !== msgId) return;

            const m = res.message;
            const seenBy = res.seen_by || [];
            const notSeenBy = res.not_seen_by || [];
            const previewText = m.body
                ? m.body
                : (m.attachments_count > 0 ? `📎 ${m.attachments_count} attachment${m.attachments_count > 1 ? 's' : ''}` : 'Message');

            const renderMemberRow = (u, showTime) => `
                <div class="tc-msginfo-row">
                    <div class="tc-msginfo-row-left">
                        <span class="tc-msginfo-avatar ${u.avatar ? 'has-photo' : ''}">
                            ${avatarInner(u.avatar, u.name)}
                            <span class="tc-avatar-dot tc-dot ${esc(u.presence || 'offline')}"></span>
                        </span>
                        <div style="min-width:0;">
                            <div class="tc-msginfo-name">${esc(u.name)}</div>
                            <div class="tc-msginfo-sub">${esc(u.role_label)}</div>
                        </div>
                    </div>
                    ${showTime ? `<span class="tc-msginfo-time">${esc(formatSeenTimestamp(u.seen_at))}</span>` : ''}
                </div>
            `;

            let html = `
                <div class="tc-msginfo-preview">
                    <div class="tc-msginfo-preview-head">
                        <strong>${esc(m.sender_name)}</strong>
                        <span>${esc(formatSeenTimestamp(m.created_at))}${m.is_edited ? ' · edited' : ''}</span>
                    </div>
                    <div class="tc-msginfo-preview-body">${esc(previewText)}</div>
                </div>
                <div class="tc-msginfo-section">
                    <div class="tc-msginfo-heading seen">
                        <span><i class="fas fa-check-double" style="margin-right:5px;"></i>Seen by</span>
                        <span>${res.seen_count} of ${res.total_recipients}</span>
                    </div>
                    ${seenBy.length
                        ? seenBy.map((u) => renderMemberRow(u, true)).join('')
                        : `<div class="tc-details-empty" style="padding:12px 6px;">No one else has seen this message yet.</div>`
                    }
                </div>
            `;

            if (notSeenBy.length) {
                html += `
                    <div class="tc-msginfo-section">
                        <div class="tc-msginfo-heading">
                            <span><i class="far fa-clock" style="margin-right:5px;"></i>Not seen yet</span>
                            <span>${notSeenBy.length}</span>
                        </div>
                        ${notSeenBy.map((u) => renderMemberRow(u, false)).join('')}
                    </div>
                `;
            }

            body.innerHTML = html;
        } catch (err) {
            if (!silentRefresh) {
                body.innerHTML = `<div class="tc-details-empty">Could not load message info.</div>`;
            }
        }
    }

    function renderTypingBar() {
        const bar = $('tcTypingBar');
        const list = state.typers[state.activeConvId] || [];
        if (!list.length) {
            bar.textContent = '';
            return;
        }
        const names = list.map((t) => t.name.split(' ')[0]);
        if (names.length === 1) bar.textContent = `${names[0]} is typing…`;
        else if (names.length === 2) bar.textContent = `${names[0]} and ${names[1]} are typing…`;
        else bar.textContent = `${names[0]}, ${names[1]} and ${names.length - 2} others are typing…`;
    }

    function scrollToBottom() {
        const wrap = $('tcMessagesWrap');
        state.pinnedToBottom = true;
        wrap.scrollTop = wrap.scrollHeight;
        $('tcScrollBottomBtn').style.display = 'none';
    }

    function scrollToMessage(msgId, instant = false) {
        const el = document.getElementById('tc-msg-' + msgId);
        if (el) {
            el.scrollIntoView({ behavior: instant ? 'auto' : 'smooth', block: 'center' });
        }
    }

    // ── Message Actions ───────────────────────────────────────────────────────
    async function markConversationRead(convId, lastMsgId) {
        clearConversationNotifications(convId);
        const conv = state.conversations.find((c) => c.id === convId);
        if (conv) {
            conv.unread_count = 0;
            conv.last_read_message_id = Math.max(conv.last_read_message_id || 0, lastMsgId);
            renderConversations();
            recalcTotalUnread();
        }
        try {
            await apiPost('mark_read', { conversation_id: convId, last_message_id: lastMsgId });
        } catch (e) {}
    }

    async function handleSendSubmit(e) {
        e.preventDefault();
        if (!state.activeConvId || state.isSending) return;

        const input = $('tcMessageInput');
        const body = input.value.trim();

        // Edit mode
        if (state.editingMsg) {
            if (!body) return;
            state.isSending = true;
            const sendBtn = $('tcSendBtn');
            sendBtn.disabled = true;
            const msgId = state.editingMsg.id;
            clearContextBanner();
            input.value = '';
            autoGrowTextarea(input);
            try {
                const res = await apiPost('edit_message', { message_id: msgId, body });
                if (res.ok) {
                    const m = state.messages.find((x) => x.id === msgId);
                    if (m) { m.body = body; m.is_edited = 1; updateMessageInDom(msgId); }
                } else {
                    showNotice(res.message || 'Could not edit message.', true);
                }
            } catch (err) {
                showNotice('Network error while editing message.', true);
            } finally {
                state.isSending = false;
                sendBtn.disabled = false;
            }
            return;
        }

        if (!body && !state.stagedFiles.length) return;

        state.isSending = true;
        const sendBtn = $('tcSendBtn');
        sendBtn.disabled = true;

        // Wait for any in-flight client-side image compression before sending
        if (pendingImageOptimizations.size > 0) {
            try { await Promise.all(Array.from(pendingImageOptimizations)); } catch (err) {}
        }

        // Snapshot and clear composer immediately so held Enter / rapid clicks can NEVER duplicate-send
        const convId = state.activeConvId;
        const replySnap = state.replyTo;
        const filesSnap = [...state.stagedFiles];
        input.value = '';
        autoGrowTextarea(input);
        clearContextBanner();
        clearStagedFiles();

        try {
            let res;
            if (filesSnap.length) {
                const fd = new FormData();
                fd.append('conversation_id', convId);
                fd.append('body', body);
                if (replySnap) fd.append('reply_to_id', replySnap.id);
                filesSnap.forEach((f) => fd.append('files[]', f));
                res = await apiPostForm('send_message', fd);
            } else {
                res = await apiPost('send_message', {
                    conversation_id: convId,
                    body,
                    reply_to_id: replySnap ? replySnap.id : null,
                });
            }

            if (res.ok && res.message) {
                const msg = { ...res.message, is_mine: true };
                if (convId === state.activeConvId && !state.messages.some((m) => m.id === msg.id)) {
                    state.messages.push(msg);
                    appendMessageToDom(msg);
                    saveConvToCache(convId);
                }
                if (res.event_id && res.event_id > state.latestEventId) {
                    state.latestEventId = res.event_id;
                }
                const conv = state.conversations.find((c) => c.id === convId);
                if (conv) {
                    conv.last_message_id = msg.id;
                    conv.last_message_at = msg.created_at;
                    conv.last_msg_preview = msg.body ? msg.body.slice(0, 90) : '📎 Shared an attachment';
                    sortConversations();
                    renderConversations();
                }
                if (convId === state.activeConvId) scrollToBottom();
            } else {
                // Restore unsent draft on error
                if (!input.value) { input.value = body; autoGrowTextarea(input); }
                if (filesSnap.length && !state.stagedFiles.length) { state.stagedFiles = filesSnap; renderStagedFiles(); }
                showNotice(res.message || 'Failed to send message.', true);
            }
        } catch (err) {
            if (!input.value) { input.value = body; autoGrowTextarea(input); }
            if (filesSnap.length && !state.stagedFiles.length) { state.stagedFiles = filesSnap; renderStagedFiles(); }
            showNotice('Network error while sending message.', true);
        } finally {
            state.isSending = false;
            sendBtn.disabled = false;
            input.focus();
        }
    }

    function clearContextBanner() {
        state.replyTo = null;
        state.editingMsg = null;
        $('tcContextBanner').style.display = 'none';
    }

    const pendingImageOptimizations = new Set();

    function revokeStagedPreviews() {
        state.stagedPreviewUrls.forEach((url) => {
            try { URL.revokeObjectURL(url); } catch (e) {}
        });
        state.stagedPreviewUrls.clear();
    }

    function clearStagedFiles() {
        revokeStagedPreviews();
        state.stagedFiles = [];
        $('tcFileInput').value = '';
        renderStagedFiles();
    }

    const BLOCKED_FILE_EXTS = new Set([
        'php', 'phtml', 'phar', 'exe', 'msi', 'bat', 'cmd', 'com', 'scr', 'dll', 'sh', 'bash',
        'ps1', 'vbs', 'js', 'mjs', 'cjs', 'jar', 'html', 'htm', 'xhtml', 'hta', 'jsp', 'asp',
        'aspx', 'cgi', 'pl', 'py', 'rb', 'apk', 'ipa', 'dmg', 'app', 'lnk', 'reg', 'swf', 'svgz',
    ]);

    function swapFilenameExt(name, newExt) {
        const cleanName = String(name || 'image');
        const dot = cleanName.lastIndexOf('.');
        const base = dot > 0 ? cleanName.slice(0, dot) : cleanName;
        return `${base}.${newExt}`;
    }

    async function optimizeImageFileClient(file) {
        const mime = String(file.type || '').toLowerCase();
        if (!CLIENT_OPTIMIZABLE_MIMES.has(mime)) return file;
        // Skip already-tiny files unless BMP (uncompressed)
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
            const wasResized = scale < 1;
            if (!wasResized && mime !== 'image/bmp' && blob.size >= file.size * 0.95) {
                return file;
            }

            const optFile = new File([blob], swapFilenameExt(file.name, targetExt), {
                type: blob.type,
                lastModified: file.lastModified || Date.now(),
            });
            optFile._optimizedFrom = file.size;
            return optFile;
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

    function addStagedFiles(fileList) {
        const arr = Array.from(fileList || []);
        for (const f of arr) {
            if (state.stagedFiles.length >= 5) {
                showNotice('Maximum 5 attachments per message.', true);
                break;
            }
            const ext = String(f.name || '').split('.').pop().toLowerCase();
            if (!ext || BLOCKED_FILE_EXTS.has(ext)) {
                showNotice(`File type (.${ext || 'unknown'}) is blocked for security reasons.`, true);
                continue;
            }
            if (f.size > 25 * 1024 * 1024) {
                showNotice(`${f.name} exceeds 25 MB limit.`, true);
                continue;
            }
            state.stagedFiles.push(f);

            // Optimize raster images in the background for faster uploads
            const mime = String(f.type || '').toLowerCase();
            if (CLIENT_OPTIMIZABLE_MIMES.has(mime)) {
                const p = optimizeImageFileClient(f).then((opt) => {
                    if (opt !== f) {
                        const idx = state.stagedFiles.indexOf(f);
                        if (idx !== -1) {
                            const oldUrl = state.stagedPreviewUrls.get(f);
                            if (oldUrl) {
                                state.stagedPreviewUrls.delete(f);
                                state.stagedPreviewUrls.set(opt, oldUrl);
                            }
                            state.stagedFiles[idx] = opt;
                            renderStagedFiles();
                        }
                    }
                }).finally(() => {
                    pendingImageOptimizations.delete(p);
                });
                pendingImageOptimizations.add(p);
            }
        }
        renderStagedFiles();
    }

    function renderStagedFiles() {
        const strip = $('tcUploadStrip');
        if (!state.stagedFiles.length) {
            strip.style.display = 'none';
            strip.innerHTML = '';
            return;
        }
        strip.style.display = 'flex';
        strip.innerHTML = state.stagedFiles.map((f, idx) => {
            const isImg = String(f.type || '').startsWith('image/') && String(f.type || '') !== 'image/svg+xml';
            let previewHtml = `<i class="fas fa-paperclip" style="color:var(--tc-primary);"></i>`;
            if (isImg) {
                let url = state.stagedPreviewUrls.get(f);
                if (!url) {
                    url = URL.createObjectURL(f);
                    state.stagedPreviewUrls.set(f, url);
                }
                previewHtml = `<img class="tc-staged-thumb" src="${esc(url)}" alt="">`;
            }
            const optBadge = f._optimizedFrom && f.size < f._optimizedFrom
                ? `<span class="tc-staged-opt-tag" title="Optimized from ${esc(formatBytes(f._optimizedFrom))}">Optimized</span>`
                : '';
            return `
                <span class="tc-staged-file">
                    ${previewHtml}
                    <span>${esc(f.name)} (${esc(formatBytes(f.size))})</span>
                    ${optBadge}
                    <button type="button" data-remove-file="${idx}">&times;</button>
                </span>
            `;
        }).join('');
    }

    // ── Right Details Drawer ──────────────────────────────────────────────────
    async function loadConversationDetails(convId) {
        const body = $('tcDetailsBody');
        body.innerHTML = `<div class="tc-skeleton-wrap"><div class="tc-skeleton-line"></div><div class="tc-skeleton-line short"></div></div>`;
        try {
            const res = await apiGet('conversation_details', { conversation_id: convId });
            if (!res.ok) {
                body.innerHTML = `<div class="tc-details-empty">${esc(res.message || 'Unavailable')}</div>`;
                return;
            }
            state.detailsData = res;
            renderDetailsTab();
        } catch (e) {
            body.innerHTML = `<div class="tc-details-empty">Could not load details.</div>`;
        }
    }

    function renderDetailsTab() {
        const body = $('tcDetailsBody');
        const d = state.detailsData;
        const conv = getActiveConv();
        if (!d || !conv) return;

        let html = '';

        // Project card if linked
        if (d.project) {
            html += `
                <div class="tc-project-card">
                    <h4><i class="fas fa-folder-open"></i> ${esc(d.project.project_name)}</h4>
                    <div style="font-size:11.5px;color:var(--tc-text-secondary);display:flex;justify-content:space-between;">
                        <span>${esc(d.project.status)}</span>
                        <strong>${d.project.progress}%</strong>
                    </div>
                    <div class="tc-project-bar"><div style="width:${Math.min(100, d.project.progress)}%"></div></div>
                    <a href="${esc(d.project.url)}" style="font-size:12px;font-weight:700;color:var(--tc-primary);text-decoration:none;">Open Project Details &rarr;</a>
                </div>
            `;
        }

        if (state.detailsTab === 'members') {
            const canAdd = conv.type !== 'dm' && (state.me.is_superadmin || ['owner', 'admin'].includes(conv.member_role) || !conv.is_private);
            if (canAdd) {
                html += `<button type="button" class="tc-btn-primary" id="tcOpenAddMembersBtn" style="width:100%;margin-bottom:10px;font-size:12.5px;"><i class="fas fa-user-plus"></i> Add Team Members</button>`;
            }
            const canRemoveMembers = conv.type !== 'dm' && !conv.is_default && (
                state.me.is_superadmin
                || ['owner', 'admin'].includes(conv.member_role)
                || Number(conv.created_by) === Number(state.me.user_id)
            );
            const kindLabel = conv.type === 'group' ? 'group' : 'channel';
            html += (d.members || []).map((m) => `
                <div class="tc-detail-member">
                    <div class="tc-detail-member-left">
                        <span class="tc-member-av ${m.avatar ? 'has-photo' : ''}">
                            ${avatarInner(m.avatar, m.name)}
                            <span class="tc-avatar-dot tc-dot ${esc(m.presence || 'offline')}"></span>
                        </span>
                        <div style="min-width:0;">
                            <div class="tc-detail-member-name">${esc(m.name)} ${m.member_role === 'owner' ? '<span style="font-size:10px;color:var(--tc-primary);">(Owner)</span>' : ''}</div>
                            <div class="tc-detail-member-sub">@${esc(m.username)} · ${esc(m.role_label)}</div>
                        </div>
                    </div>
                    ${m.user_id !== state.me.user_id ? `
                        <div class="tc-detail-member-actions">
                            <button type="button" class="tc-mini-btn" data-quick-dm="${m.user_id}" title="Direct Message"><i class="fas fa-comment-dots"></i></button>
                            ${canRemoveMembers
                                ? `<button type="button" class="tc-remove-member-btn" data-remove-member="${m.user_id}" data-remove-name="${esc(m.name)}" title="Remove from ${kindLabel}"><i class="fas fa-user-minus"></i> Remove</button>`
                                : ''
                            }
                        </div>
                    ` : ''}
                </div>
            `).join('');

            if (conv.type !== 'dm' && !conv.is_default) {
                html += `<div class="tc-details-danger-zone">`;
                html += `<button type="button" class="tc-btn-secondary" id="tcLeaveConvBtn" style="width:100%;"><i class="fas fa-sign-out-alt"></i> Leave ${conv.type === 'group' ? 'Group' : 'Channel'}</button>`;
                if (canDeleteConversation(conv)) {
                    html += `<button type="button" class="tc-btn-danger" id="tcDeleteConvBtn" style="width:100%;"><i class="far fa-trash-alt"></i> Delete ${conv.type === 'group' ? 'Group' : 'Channel'}</button>`;
                }
                html += `</div>`;
            }
        } else if (state.detailsTab === 'pinned') {
            if (!d.pinned || !d.pinned.length) {
                html += `<div class="tc-details-empty"><i class="fas fa-thumbtack" style="font-size:20px;display:block;margin-bottom:6px;"></i>No pinned messages yet.</div>`;
            } else {
                html += d.pinned.map((p) => `
                    <div class="tc-detail-card" data-jump-msg="${p.id}">
                        <div style="font-size:11px;color:var(--tc-text-muted);margin-bottom:4px;"><strong>${esc(p.sender_name)}</strong> · ${esc(formatShortDate(p.created_at))}</div>
                        <div>${esc(p.body)}</div>
                    </div>
                `).join('');
            }
        } else if (state.detailsTab === 'files') {
            if (!d.files || !d.files.length) {
                html += `<div class="tc-details-empty"><i class="fas fa-paperclip" style="font-size:20px;display:block;margin-bottom:6px;"></i>No shared files yet.</div>`;
            } else {
                html += d.files.map((f) => {
                    if (f.is_image) {
                        const thumb = f.thumb_url || f.inline_url;
                        const view  = f.view_url || f.inline_url;
                        return `
                            <div class="tc-att-file-card" style="width:100%;margin-bottom:7px;box-sizing:border-box;cursor:pointer;" data-lightbox-thumb="${esc(thumb)}" data-lightbox-src="${esc(view)}" data-lightbox-name="${esc(f.original_name)}" data-lightbox-dl="${esc(f.url)}">
                                <img class="tc-file-thumb" src="${esc(thumb)}" alt="${esc(f.original_name)}" loading="lazy" decoding="async">
                                <span style="min-width:0;flex:1;">
                                    <div class="tc-att-file-name">${esc(f.original_name)}</div>
                                    <div class="tc-att-file-size">${esc(f.uploader_name)} · ${esc(formatBytes(f.file_size))}</div>
                                </span>
                                <a href="${esc(f.url)}" download title="Download" onclick="event.stopPropagation()" style="color:var(--tc-text-muted);padding:4px;"><i class="fas fa-download"></i></a>
                            </div>
                        `;
                    }
                    return `
                        <a class="tc-att-file-card" href="${esc(f.url)}" target="_blank" rel="noopener" style="width:100%;margin-bottom:7px;box-sizing:border-box;">
                            <span class="tc-att-file-icon"><i class="fas ${fileIconClass(f.original_name, f.mime_type)}"></i></span>
                            <span style="min-width:0;flex:1;">
                                <div class="tc-att-file-name">${esc(f.original_name)}</div>
                                <div class="tc-att-file-size">${esc(f.uploader_name)} · ${esc(formatBytes(f.file_size))}</div>
                            </span>
                        </a>
                    `;
                }).join('');
            }
        }

        body.innerHTML = html;
    }

    // ── Modals (Create Channel, Browse, New DM/Group, Add Members) ────────────
    function openModal(id) {
        const el = $(id);
        if (el) el.classList.add('open');
    }
    function closeAllModals() {
        document.querySelectorAll('.tc-modal-overlay.open').forEach((m) => m.classList.remove('open'));
        state.openMessageInfoMsgId = 0;
        state.lightboxToken++;
        const sp = $('tcLightboxSpinner');
        if (sp) sp.style.display = 'none';
    }

    async function openCreateChannelModal() {
        $('tcNewChName').value = '';
        $('tcNewChDesc').value = '';
        $('tcNewChPrivate').checked = false;
        if ($('tcNewChReadonly')) $('tcNewChReadonly').checked = false;

        // Populate staff checkboxes
        $('tcNewChMembers').innerHTML = state.users
            .filter((u) => u.user_id !== state.me.user_id)
            .map((u) => `
                <label class="tc-pick-row">
                    <span class="tc-pick-left">
                        <input type="checkbox" value="${u.user_id}" name="ch_members">
                        <span class="tc-member-av ${u.avatar ? 'has-photo' : ''}">${avatarInner(u.avatar, u.name)}<span class="tc-avatar-dot tc-dot ${esc(u.presence)}"></span></span>
                        <span><strong>${esc(u.name)}</strong> <span class="tc-pick-sub">${esc(u.role_label)}</span></span>
                    </span>
                </label>
            `).join('');

        // Load active projects for optional linking
        const projSel = $('tcNewChProject');
        projSel.innerHTML = `<option value="">— None (Standard Channel) —</option>`;
        try {
            const pRes = await apiGet('list_projects');
            if (pRes.ok && pRes.projects) {
                pRes.projects.forEach((p) => {
                    const opt = document.createElement('option');
                    opt.value = p.id;
                    opt.textContent = `#${p.id} ${p.project_name} (${p.status})`;
                    projSel.appendChild(opt);
                });
            }
        } catch (e) {}

        openModal('tcModalCreateChannel');
        $('tcNewChName').focus();
    }

    function openNewDmModal() {
        state.dmModalMode = 'dm';
        $('tcDmSearchInput').value = '';
        $('tcGroupNameInput').value = '';
        $('tcGroupNameWrap').style.display = 'none';
        $('tcGroupSubmitFoot').style.display = 'none';
        document.querySelectorAll('[data-dm-mode]').forEach((b) => b.classList.toggle('active', b.dataset.dmMode === 'dm'));
        renderDmUserPicker();
        openModal('tcModalNewDm');
        $('tcDmSearchInput').focus();
    }

    function renderDmUserPicker() {
        const q = ($('tcDmSearchInput').value || '').trim().toLowerCase();
        const isGroup = state.dmModalMode === 'group';
        const list = state.users.filter((u) => {
            if (u.user_id === state.me.user_id) return false;
            if (!q) return true;
            return `${u.name} ${u.username} ${u.role_label}`.toLowerCase().includes(q);
        });

        $('tcDmUserList').innerHTML = list.length ? list.map((u) => `
            <label class="tc-pick-row" ${!isGroup ? `data-start-dm="${u.user_id}"` : ''}>
                <span class="tc-pick-left">
                    ${isGroup ? `<input type="checkbox" value="${u.user_id}" name="grp_members">` : ''}
                    <span class="tc-member-av ${u.avatar ? 'has-photo' : ''}">${avatarInner(u.avatar, u.name)}<span class="tc-avatar-dot tc-dot ${esc(u.presence)}"></span></span>
                    <span>
                        <strong>${esc(u.name)}</strong>
                        <div class="tc-pick-sub">@${esc(u.username)} · ${esc(u.role_label)}${u.attendance_badge ? ' · ' + esc(u.attendance_badge) : ''}</div>
                    </span>
                </span>
                ${!isGroup ? '<i class="fas fa-chevron-right" style="font-size:11px;color:var(--tc-text-muted);"></i>' : ''}
            </label>
        `).join('') : `<div class="tc-details-empty">No staff members found.</div>`;
    }

    async function openBrowseChannelsModal() {
        $('tcBrowseChannelList').innerHTML = '<div class="tc-details-empty">Loading…</div>';
        openModal('tcModalBrowseChannels');
        const res = await apiGet('browse_channels');
        const list = (res.ok && res.channels) ? res.channels : [];
        $('tcBrowseChannelList').innerHTML = list.length ? list.map((ch) => `
            <div class="tc-detail-member">
                <div>
                    <div class="tc-detail-member-name">#${esc(ch.name)}</div>
                    <div class="tc-detail-member-sub">${esc(ch.description || 'Public channel')} · ${ch.member_count} members</div>
                </div>
                <button type="button" class="tc-btn-primary" style="padding:5px 12px;font-size:12px;" data-join-channel="${ch.id}">Join</button>
            </div>
        `).join('') : `<div class="tc-details-empty">You have joined all available public channels!</div>`;
    }

    function openAddMembersModal() {
        const currentIds = new Set((state.detailsData?.members || []).map((m) => m.user_id));
        const candidates = state.users.filter((u) => !currentIds.has(u.user_id));
        $('tcAddMembersList').innerHTML = candidates.length ? candidates.map((u) => `
            <label class="tc-pick-row">
                <span class="tc-pick-left">
                    <input type="checkbox" value="${u.user_id}" name="add_members">
                    <span class="tc-member-av ${u.avatar ? 'has-photo' : ''}">${avatarInner(u.avatar, u.name)}<span class="tc-avatar-dot tc-dot ${esc(u.presence)}"></span></span>
                    <span><strong>${esc(u.name)}</strong> <span class="tc-pick-sub">${esc(u.role_label)}</span></span>
                </span>
            </label>
        `).join('') : `<div class="tc-details-empty">All staff members are already in this conversation.</div>`;
        openModal('tcModalAddMembers');
    }

    // ── @Mention Autocomplete ─────────────────────────────────────────────────
    function handleMentionAutocomplete(textarea) {
        const pos = textarea.selectionStart;
        const before = textarea.value.slice(0, pos);
        const match = before.match(/(?:^|\s)@([a-zA-Z0-9_.\-]{0,30})$/);
        const menu = $('tcMentionMenu');

        if (!match) {
            menu.style.display = 'none';
            state.mentionMatches = [];
            return;
        }
        const query = match[1].toLowerCase();
        state.mentionStartPos = pos - match[1].length - 1;

        const pool = [
            { username: 'channel', name: 'Notify everyone in channel', role_label: 'Broadcast' },
            ...state.users.filter((u) => u.user_id !== state.me.user_id),
        ];

        state.mentionMatches = pool
            .filter((u) => u.username.toLowerCase().includes(query) || u.name.toLowerCase().includes(query))
            .slice(0, 7);

        if (!state.mentionMatches.length) {
            menu.style.display = 'none';
            return;
        }
        state.mentionIndex = 0;
        renderMentionMenu();
        menu.style.display = 'block';
    }

    function renderMentionMenu() {
        $('tcMentionMenu').innerHTML = state.mentionMatches.map((u, i) => `
            <div class="tc-mention-opt ${i === state.mentionIndex ? 'active' : ''}" data-mention-pick="${esc(u.username)}">
                <strong>@${esc(u.username)}</strong>
                <span style="font-size:11px;color:var(--tc-text-muted);">${esc(u.name)}</span>
            </div>
        `).join('');
    }

    function insertMention(username) {
        const input = $('tcMessageInput');
        const before = input.value.slice(0, state.mentionStartPos);
        const after = input.value.slice(input.selectionStart);
        input.value = `${before}@${username} ${after}`;
        const newPos = before.length + username.length + 2;
        input.setSelectionRange(newPos, newPos);
        $('tcMentionMenu').style.display = 'none';
        state.mentionMatches = [];
        input.focus();
    }

    // ── Presence & Sound Helpers ──────────────────────────────────────────────
    function updateSelfPresenceUI(status, customStatus) {
        const st = status || 'online';
        $('tcSelfDot').className = 'tc-dot ' + st;
        const labels = { online: 'Online', away: 'Away', busy: 'Busy', offline: 'Offline' };
        $('tcSelfStatusLabel').textContent = customStatus ? `${labels[st] || 'Online'} · ${customStatus}` : (labels[st] || 'Online');
        if ($('tcCustomStatusInput')) $('tcCustomStatusInput').value = customStatus || '';
    }

    function updateSoundIcon() {
        const btn = $('tcBtnSound');
        if (!btn) return;
        btn.innerHTML = state.soundEnabled ? '<i class="fas fa-volume-up"></i>' : '<i class="fas fa-volume-mute"></i>';
        btn.title = state.soundEnabled ? 'Sound notifications ON' : 'Sound notifications OFF';
    }

    function autoGrowTextarea(el) {
        el.style.height = 'auto';
        el.style.height = Math.min(130, el.scrollHeight) + 'px';
    }

    // ── Bind All UI Events ────────────────────────────────────────────────────
    function bindEvents() {
        setupScrollObservers();

        // Sound toggle
        $('tcBtnSound').addEventListener('click', () => {
            state.soundEnabled = !state.soundEnabled;
            localStorage.setItem('gfx_chat_sound', state.soundEnabled ? '1' : '0');
            updateSoundIcon();
            if (state.soundEnabled) playChime();
        });

        $('tcBtnNewDmTop').addEventListener('click', openNewDmModal);

        // Presence dropdown
        $('tcPresenceTrigger').addEventListener('click', (e) => {
            e.stopPropagation();
            $('tcPresenceMenu').classList.toggle('open');
        });
        document.addEventListener('click', (e) => {
            if (!e.target.closest('.tc-presence-bar')) $('tcPresenceMenu').classList.remove('open');
            if (!e.target.closest('#tcEmojiPopover') && !e.target.closest('#tcEmojiBtn')) $('tcEmojiPopover').style.display = 'none';
            if (state.activeActionsMsgId && !e.target.closest('.tc-msg-actions') && (Date.now() - state.longPressOpenedAt >= 400)) {
                closeMessageActions();
            }
        });
        $('tcPresenceMenu').querySelectorAll('button[data-status]').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const st = btn.dataset.status;
                const cs = $('tcCustomStatusInput').value.trim();
                $('tcPresenceMenu').classList.remove('open');
                updateSelfPresenceUI(st, cs);
                await apiPost('heartbeat', { status: st, custom_status: cs });
            });
        });
        $('tcSaveCustomStatus').addEventListener('click', async () => {
            const cs = $('tcCustomStatusInput').value.trim();
            const cur = state.me ? state.me.presence : 'online';
            $('tcPresenceMenu').classList.remove('open');
            updateSelfPresenceUI(cur, cs);
            await apiPost('heartbeat', { status: cur, custom_status: cs });
        });

        // Sidebar filter
        $('tcFilterInput').addEventListener('input', () => {
            $('tcFilterClear').classList.toggle('visible', $('tcFilterInput').value.length > 0);
            renderConversations();
        });
        $('tcFilterClear').addEventListener('click', () => {
            $('tcFilterInput').value = '';
            $('tcFilterClear').classList.remove('visible');
            renderConversations();
        });

        // Sidebar click delegation
        $('tcConvList').addEventListener('click', (e) => {
            const actBtn = e.target.closest('[data-action]');
            if (actBtn) {
                e.stopPropagation();
                if (actBtn.dataset.action === 'create-channel') openCreateChannelModal();
                else if (actBtn.dataset.action === 'browse-channels') openBrowseChannelsModal();
                else if (actBtn.dataset.action === 'new-dm') openNewDmModal();
                return;
            }
            const item = e.target.closest('[data-conv-id]');
            if (item) openConversation(Number(item.dataset.convId));
        });

        // Mobile back
        $('tcMobileBackBtn').addEventListener('click', () => {
            $('tcShell').classList.remove('mobile-chat-open');
            $('tcShell').classList.remove('details-open');
            $('tcBtnDetails').classList.remove('active');
            clearActiveBeacon();
        });

        // Header actions
        $('tcBtnPinConv').addEventListener('click', async () => {
            if (!state.activeConvId) return;
            const res = await apiPost('toggle_pin_conv', { conversation_id: state.activeConvId });
            if (res.ok) {
                const c = getActiveConv();
                if (c) { c.is_pinned = res.is_pinned; sortConversations(); renderConversations(); renderChatHeader(c); }
            }
        });

        $('tcBtnMuteConv').addEventListener('click', async () => {
            const c = getActiveConv();
            if (!c) return;
            const next = c.notify_level === 'muted' ? 'all' : 'muted';
            const res = await apiPost('set_notify_level', { conversation_id: c.id, notify_level: next });
            if (res.ok) {
                c.notify_level = next;
                renderConversations();
                renderChatHeader(c);
                recalcTotalUnread();
                showNotice(next === 'muted' ? 'Conversation muted.' : 'Notifications unmuted.');
            }
        });

        if ($('tcBtnDeleteConv')) {
            $('tcBtnDeleteConv').addEventListener('click', handleDeleteConversation);
        }

        $('tcBtnDetails').addEventListener('click', () => {
            const shell = $('tcShell');
            const opening = !shell.classList.contains('details-open');
            shell.classList.toggle('details-open', opening);
            $('tcBtnDetails').classList.toggle('active', opening);
            if (opening && state.activeConvId) loadConversationDetails(state.activeConvId);
        });
        $('tcCloseDetailsBtn').addEventListener('click', () => {
            $('tcShell').classList.remove('details-open');
            $('tcBtnDetails').classList.remove('active');
        });

        // Details tabs & actions
        document.querySelectorAll('.tc-tab-btn').forEach((btn) => {
            btn.addEventListener('click', () => {
                document.querySelectorAll('.tc-tab-btn').forEach((b) => b.classList.remove('active'));
                btn.classList.add('active');
                state.detailsTab = btn.dataset.tab;
                renderDetailsTab();
            });
        });

        $('tcDetailsBody').addEventListener('click', async (e) => {
            if (e.target.closest('#tcOpenAddMembersBtn')) {
                openAddMembersModal();
                return;
            }
            if (e.target.closest('#tcDeleteConvBtn')) {
                handleDeleteConversation();
                return;
            }
            if (e.target.closest('#tcLeaveConvBtn')) {
                const ok = typeof window.showConfirmDialog === 'function'
                    ? await window.showConfirmDialog({ title: 'Leave Conversation', message: 'Are you sure you want to leave this conversation?', confirmText: 'Leave', confirmClass: 'btn-danger' })
                    : confirm('Leave this conversation?');
                if (!ok) return;
                const res = await apiPost('leave_channel', { conversation_id: state.activeConvId });
                if (res.ok) {
                    state.conversations = res.conversations || [];
                    renderConversations();
                    $('tcShell').classList.remove('details-open');
                    if (state.conversations[0]) openConversation(state.conversations[0].id);
                } else showNotice(res.message || 'Could not leave.', true);
                return;
            }
            const remBtn = e.target.closest('[data-remove-member]');
            if (remBtn) {
                const uid = Number(remBtn.dataset.removeMember);
                const memberName = remBtn.dataset.removeName || 'this member';
                const conv = getActiveConv();
                const kind = conv && conv.type === 'group' ? 'group' : 'channel';
                const ok = typeof window.showConfirmDialog === 'function'
                    ? await window.showConfirmDialog({
                        title: `Remove from ${kind === 'group' ? 'Group' : 'Channel'}`,
                        message: `Remove <strong>${esc(memberName)}</strong> from <strong>${esc(conv ? conv.name : 'this ' + kind)}</strong>?`,
                        confirmText: 'Remove',
                        confirmClass: 'btn-danger',
                        icon: 'fas fa-user-minus',
                    })
                    : confirm(`Remove ${memberName} from this ${kind}?`);
                if (!ok) return;
                const res = await apiPost('remove_member', { conversation_id: state.activeConvId, user_id: uid });
                if (res.ok) {
                    if (conv && conv.member_count > 1) {
                        conv.member_count -= 1;
                        renderChatHeader(conv);
                    }
                    loadConversationDetails(state.activeConvId);
                    showNotice(`Removed ${memberName} from the ${kind}.`);
                } else {
                    showNotice(res.message || 'Could not remove member.', true);
                }
                return;
            }
            const dmBtn = e.target.closest('[data-quick-dm]');
            if (dmBtn) {
                const res = await apiPost('start_dm', { target_user_id: Number(dmBtn.dataset.quickDm) });
                if (res.ok) {
                    state.conversations = res.conversations || state.conversations;
                    renderConversations();
                    openConversation(res.conversation_id);
                }
                return;
            }
            const lb = e.target.closest('[data-lightbox-src]');
            if (lb) {
                openLightbox(
                    lb.dataset.lightboxThumb || lb.dataset.lightboxSrc,
                    lb.dataset.lightboxSrc,
                    lb.dataset.lightboxName || '',
                    lb.dataset.lightboxDl || lb.dataset.lightboxSrc
                );
                return;
            }
            const jump = e.target.closest('[data-jump-msg]');
            if (jump) scrollToMessage(Number(jump.dataset.jumpMsg));
        });

        // Message search
        let searchTimer = null;
        $('tcBtnToggleSearch').addEventListener('click', () => {
            const bar = $('tcMsgSearchBar');
            const open = bar.style.display === 'none';
            bar.style.display = open ? 'block' : 'none';
            if (open) $('tcMsgSearchInput').focus();
        });
        $('tcMsgSearchClose').addEventListener('click', () => {
            $('tcMsgSearchBar').style.display = 'none';
            $('tcMsgSearchInput').value = '';
            $('tcMsgSearchResults').innerHTML = '';
        });
        const runSearch = async () => {
            const q = $('tcMsgSearchInput').value.trim();
            const resBox = $('tcMsgSearchResults');
            if (q.length < 2) { resBox.innerHTML = ''; return; }
            const scope = $('tcMsgSearchScope').value;
            const res = await apiGet('search_messages', {
                q,
                conversation_id: scope === 'current' ? state.activeConvId : 0,
            });
            const hits = (res.ok && res.results) ? res.results : [];
            resBox.innerHTML = hits.length ? hits.map((h) => `
                <div class="tc-search-hit" data-hit-conv="${h.conversation_id}" data-hit-msg="${h.id}">
                    <div class="tc-search-hit-top">
                        <strong>${esc(h.sender_name)} in ${esc(h.conv_name)}</strong>
                        <span>${esc(formatShortDate(h.created_at))}</span>
                    </div>
                    <div>${esc(h.body)}</div>
                </div>
            `).join('') : `<div style="font-size:12px;color:var(--tc-text-muted);padding:6px 2px;">No matching messages found.</div>`;
        };
        $('tcMsgSearchInput').addEventListener('input', () => {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(runSearch, 280);
        });
        $('tcMsgSearchScope').addEventListener('change', runSearch);
        $('tcMsgSearchResults').addEventListener('click', (e) => {
            const hit = e.target.closest('.tc-search-hit');
            if (!hit) return;
            const cid = Number(hit.dataset.hitConv);
            const mid = Number(hit.dataset.hitMsg);
            $('tcMsgSearchBar').style.display = 'none';
            if (cid === state.activeConvId) scrollToMessage(mid);
            else openConversation(cid, { scrollToMsgId: mid });
        });

        $('tcScrollBottomBtn').addEventListener('click', () => {
            scrollToBottom();
            const latestId = state.messages.length ? state.messages[state.messages.length - 1].id : 0;
            if (latestId > 0) markConversationRead(state.activeConvId, latestId);
        });

        // Mobile press-and-hold to reveal message reactions/actions (single tap does NOT open actions)
        let pressTimer = null;
        let pressRow = null;
        let pressStartX = 0;
        let pressStartY = 0;

        function cancelLongPress() {
            if (pressTimer) {
                clearTimeout(pressTimer);
                pressTimer = null;
            }
            if (pressRow) {
                pressRow.classList.remove('pressing');
                pressRow = null;
            }
        }

        $('tcMessagesList').addEventListener('touchstart', (e) => {
            if (e.touches.length !== 1) { cancelLongPress(); return; }
            if (e.target.closest('.tc-msg-actions') || e.target.closest('.tc-react-pill')) return;
            const bubble = e.target.closest('.tc-bubble');
            const row = bubble ? bubble.closest('.tc-msg-row') : null;
            if (!row || bubble.classList.contains('is-deleted')) return;

            cancelLongPress();
            pressRow = row;
            pressStartX = e.touches[0].clientX;
            pressStartY = e.touches[0].clientY;
            row.classList.add('pressing');

            pressTimer = setTimeout(() => {
                pressTimer = null;
                if (!pressRow) return;
                const targetRow = pressRow;
                pressRow = null;
                targetRow.classList.remove('pressing');
                closeMessageActions();
                const wrapRect = $('tcMessagesWrap').getBoundingClientRect();
                const rowRect = targetRow.getBoundingClientRect();
                if ((rowRect.top - wrapRect.top) < 54) {
                    targetRow.classList.add('actions-below');
                }
                targetRow.classList.add('actions-open');
                state.activeActionsMsgId = Number(targetRow.dataset.msgId || 0);
                state.longPressOpenedAt = Date.now();
                if (navigator.vibrate) {
                    try { navigator.vibrate(15); } catch (err) {}
                }
            }, 400);
        }, { passive: true });

        $('tcMessagesList').addEventListener('touchmove', (e) => {
            if (!pressTimer || !e.touches.length) return;
            const dx = Math.abs(e.touches[0].clientX - pressStartX);
            const dy = Math.abs(e.touches[0].clientY - pressStartY);
            if (dx > 10 || dy > 10) cancelLongPress();
        }, { passive: true });

        $('tcMessagesList').addEventListener('touchend', cancelLongPress, { passive: true });
        $('tcMessagesList').addEventListener('touchcancel', cancelLongPress, { passive: true });

        $('tcMessagesList').addEventListener('contextmenu', (e) => {
            const isTouch = window.matchMedia('(hover: none)').matches || window.innerWidth < 768;
            if (isTouch && e.target.closest('.tc-bubble')) {
                e.preventDefault();
            }
        });

        $('tcMessagesWrap').addEventListener('scroll', () => {
            if (state.activeActionsMsgId) closeMessageActions();
            const wrap = $('tcMessagesWrap');
            const distFromBottom = wrap.scrollHeight - wrap.scrollTop - wrap.clientHeight;
            state.pinnedToBottom = distFromBottom < 80;
            if (state.pinnedToBottom && $('tcScrollBottomBtn').style.display !== 'none') {
                $('tcScrollBottomBtn').style.display = 'none';
                const latestId = state.messages.length ? state.messages[state.messages.length - 1].id : 0;
                if (latestId > 0 && state.activeConvId) markConversationRead(state.activeConvId, latestId);
            }
            if (state.lazyLoadReady && state.hasMore && !state.isLoadingOlder && wrap.scrollTop <= 220) {
                loadOlderMessages();
            }
        }, { passive: true });

        // Message list delegation (reactions, reply, info, pin, edit, delete, lightbox, jump)
        $('tcMessagesList').addEventListener('click', async (e) => {
            const insideActions = !!e.target.closest('.tc-msg-actions');
            if (state.activeActionsMsgId && !insideActions) {
                if (Date.now() - state.longPressOpenedAt < 400) {
                    e.preventDefault();
                    e.stopPropagation();
                    return;
                }
                closeMessageActions();
                e.preventDefault();
                e.stopPropagation();
                return;
            }

            const lb = e.target.closest('[data-lightbox-src]');
            if (lb) {
                openLightbox(
                    lb.dataset.lightboxThumb || lb.dataset.lightboxSrc,
                    lb.dataset.lightboxSrc,
                    lb.dataset.lightboxName || '',
                    lb.dataset.lightboxDl || lb.dataset.lightboxSrc
                );
                return;
            }
            const jump = e.target.closest('[data-jump-msg]');
            if (jump) { scrollToMessage(Number(jump.dataset.jumpMsg)); return; }

            const reactBtn = e.target.closest('[data-react-msg]');
            if (reactBtn) {
                closeMessageActions();
                const mid = Number(reactBtn.dataset.reactMsg);
                const em = reactBtn.dataset.reactEmoji;
                const res = await apiPost('toggle_reaction', { message_id: mid, emoji: em });
                if (res.ok) {
                    const m = state.messages.find((x) => x.id === mid);
                    if (m) { m.reactions = res.reactions || []; updateMessageInDom(mid); }
                }
                return;
            }

            const infoBtn = e.target.closest('[data-info-msg]');
            if (infoBtn) {
                closeMessageActions();
                openMessageInfoModal(Number(infoBtn.dataset.infoMsg));
                return;
            }

            const replyBtn = e.target.closest('[data-reply-msg]');
            if (replyBtn) {
                closeMessageActions();
                const m = state.messages.find((x) => x.id === Number(replyBtn.dataset.replyMsg));
                if (!m) return;
                state.editingMsg = null;
                state.replyTo = m;
                $('tcContextTitle').textContent = `Replying to ${m.sender_name}:`;
                $('tcContextSnippet').textContent = m.body ? m.body.slice(0, 100) : 'Attachment';
                $('tcContextBanner').style.display = 'flex';
                $('tcMessageInput').focus();
                return;
            }

            const pinBtn = e.target.closest('[data-pin-msg]');
            if (pinBtn) {
                closeMessageActions();
                const mid = Number(pinBtn.dataset.pinMsg);
                const res = await apiPost('toggle_pin_message', { message_id: mid });
                if (res.ok) {
                    const m = state.messages.find((x) => x.id === mid);
                    if (m) { m.is_pinned = res.is_pinned; updateMessageInDom(mid); }
                    showNotice(res.is_pinned ? 'Message pinned.' : 'Message unpinned.');
                }
                return;
            }

            const editBtn = e.target.closest('[data-edit-msg]');
            if (editBtn) {
                closeMessageActions();
                const m = state.messages.find((x) => x.id === Number(editBtn.dataset.editMsg));
                if (!m) return;
                state.replyTo = null;
                state.editingMsg = m;
                $('tcContextTitle').textContent = 'Editing message:';
                $('tcContextSnippet').textContent = m.body.slice(0, 90);
                $('tcContextBanner').style.display = 'flex';
                const inp = $('tcMessageInput');
                inp.value = m.body;
                autoGrowTextarea(inp);
                inp.focus();
                return;
            }

            const delBtn = e.target.closest('[data-del-msg]');
            if (delBtn) {
                closeMessageActions();
                const mid = Number(delBtn.dataset.delMsg);
                const ok = typeof window.showConfirmDialog === 'function'
                    ? await window.showConfirmDialog({ title: 'Delete Message', message: 'Remove this message for everyone in the conversation?', confirmText: 'Delete', confirmClass: 'btn-danger' })
                    : confirm('Delete this message?');
                if (!ok) return;
                const res = await apiPost('delete_message', { message_id: mid });
                if (res.ok) {
                    const m = state.messages.find((x) => x.id === mid);
                    if (m) { m.is_deleted = 1; m.body = ''; m.attachments = []; m.is_pinned = 0; updateMessageInDom(mid); }
                } else showNotice(res.message || 'Could not delete message.', true);
            }
        });

        // Composer events
        $('tcContextCancel').addEventListener('click', () => {
            if (state.editingMsg) { $('tcMessageInput').value = ''; autoGrowTextarea($('tcMessageInput')); }
            clearContextBanner();
        });
        $('tcComposerForm').addEventListener('submit', handleSendSubmit);

        const msgInput = $('tcMessageInput');
        msgInput.addEventListener('input', () => {
            autoGrowTextarea(msgInput);
            const len = msgInput.value.length;
            handleMentionAutocomplete(msgInput);

            // Throttled typing beacon (every 3s)
            const now = Date.now();
            if (state.activeConvId && len > 0 && (now - state.lastTypingSentAt) > 3000) {
                state.lastTypingSentAt = now;
                apiPost('typing', { conversation_id: state.activeConvId, is_typing: true }).catch(() => {});
            }
        });

        msgInput.addEventListener('keydown', (e) => {
            const menu = $('tcMentionMenu');
            if (menu.style.display === 'block' && state.mentionMatches.length) {
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    state.mentionIndex = (state.mentionIndex + 1) % state.mentionMatches.length;
                    renderMentionMenu();
                    return;
                }
                if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    state.mentionIndex = (state.mentionIndex - 1 + state.mentionMatches.length) % state.mentionMatches.length;
                    renderMentionMenu();
                    return;
                }
                if (e.key === 'Enter' || e.key === 'Tab') {
                    e.preventDefault();
                    insertMention(state.mentionMatches[state.mentionIndex].username);
                    return;
                }
                if (e.key === 'Escape') {
                    menu.style.display = 'none';
                    return;
                }
            }
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                if (e.repeat || e.isComposing || state.isSending) return;
                $('tcComposerForm').requestSubmit();
            }
        });

        // Clipboard image paste
        msgInput.addEventListener('paste', (e) => {
            const items = e.clipboardData?.items;
            if (!items) return;
            const pastedFiles = [];
            for (const item of items) {
                if (item.kind === 'file') {
                    const f = item.getAsFile();
                    if (f) pastedFiles.push(f);
                }
            }
            if (pastedFiles.length) addStagedFiles(pastedFiles);
        });

        $('tcMentionMenu').addEventListener('click', (e) => {
            const opt = e.target.closest('[data-mention-pick]');
            if (opt) insertMention(opt.dataset.mentionPick);
        });

        // Emoji picker
        $('tcEmojiBtn').addEventListener('click', (e) => {
            e.stopPropagation();
            const pop = $('tcEmojiPopover');
            if (pop.style.display === 'flex') { pop.style.display = 'none'; return; }
            const emojis = ['👍', '❤️', '🔥', '😂', '🎉', '👀', '✅', '🙏', '🚀', '👏', '💡', '⚡', '😊', '😎', '🤝', '📌', '🎨', '💻'];
            pop.innerHTML = emojis.map((em) => `<button type="button" data-ins-emoji="${em}">${em}</button>`).join('');
            pop.style.display = 'flex';
        });
        $('tcEmojiPopover').addEventListener('click', (e) => {
            const btn = e.target.closest('[data-ins-emoji]');
            if (!btn) return;
            const inp = $('tcMessageInput');
            inp.value += btn.dataset.insEmoji;
            $('tcEmojiPopover').style.display = 'none';
            inp.focus();
        });

        // File attach + drag-and-drop
        $('tcAttachBtn').addEventListener('click', () => $('tcFileInput').click());
        $('tcFileInput').addEventListener('change', (e) => addStagedFiles(e.target.files));
        $('tcUploadStrip').addEventListener('click', (e) => {
            const rem = e.target.closest('[data-remove-file]');
            if (rem) {
                const idx = Number(rem.dataset.removeFile);
                const removed = state.stagedFiles.splice(idx, 1)[0];
                if (removed && state.stagedPreviewUrls.has(removed)) {
                    try { URL.revokeObjectURL(state.stagedPreviewUrls.get(removed)); } catch (err) {}
                    state.stagedPreviewUrls.delete(removed);
                }
                renderStagedFiles();
            }
        });

        const mainPane = $('tcMain');
        let dragCounter = 0;
        mainPane.addEventListener('dragenter', (e) => {
            e.preventDefault();
            dragCounter++;
            if (state.activeConvId) $('tcDropOverlay').classList.add('visible');
        });
        mainPane.addEventListener('dragover', (e) => e.preventDefault());
        mainPane.addEventListener('dragleave', () => {
            dragCounter--;
            if (dragCounter <= 0) { dragCounter = 0; $('tcDropOverlay').classList.remove('visible'); }
        });
        mainPane.addEventListener('drop', (e) => {
            e.preventDefault();
            dragCounter = 0;
            $('tcDropOverlay').classList.remove('visible');
            if (state.activeConvId && e.dataTransfer?.files?.length) addStagedFiles(e.dataTransfer.files);
        });

        // Modals
        document.querySelectorAll('[data-close-modal]').forEach((b) => b.addEventListener('click', closeAllModals));
        document.querySelectorAll('.tc-modal-overlay').forEach((ov) => {
            ov.addEventListener('click', (e) => { if (e.target === ov) closeAllModals(); });
        });

        $('tcCreateChannelForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            const memberIds = Array.from(document.querySelectorAll('input[name="ch_members"]:checked')).map((el) => Number(el.value));
            const res = await apiPost('create_channel', {
                name: $('tcNewChName').value.trim(),
                description: $('tcNewChDesc').value.trim(),
                project_id: $('tcNewChProject').value ? Number($('tcNewChProject').value) : null,
                is_private: $('tcNewChPrivate').checked,
                is_readonly: $('tcNewChReadonly') ? $('tcNewChReadonly').checked : false,
                member_ids: memberIds,
            });
            if (res.ok) {
                closeAllModals();
                state.conversations = res.conversations || state.conversations;
                renderConversations();
                openConversation(res.conversation_id);
                showNotice('Channel created!');
            } else {
                showNotice(res.message || 'Could not create channel.', true);
            }
        });

        document.querySelectorAll('[data-dm-mode]').forEach((btn) => {
            btn.addEventListener('click', () => {
                state.dmModalMode = btn.dataset.dmMode;
                document.querySelectorAll('[data-dm-mode]').forEach((b) => b.classList.toggle('active', b === btn));
                $('tcGroupNameWrap').style.display = state.dmModalMode === 'group' ? 'block' : 'none';
                $('tcGroupSubmitFoot').style.display = state.dmModalMode === 'group' ? 'flex' : 'none';
                renderDmUserPicker();
            });
        });
        $('tcDmSearchInput').addEventListener('input', renderDmUserPicker);
        $('tcDmUserList').addEventListener('click', async (e) => {
            const row = e.target.closest('[data-start-dm]');
            if (!row) return;
            const res = await apiPost('start_dm', { target_user_id: Number(row.dataset.startDm) });
            if (res.ok) {
                closeAllModals();
                state.conversations = res.conversations || state.conversations;
                renderConversations();
                openConversation(res.conversation_id);
            } else {
                showNotice(res.message || 'Could not start DM.', true);
            }
        });
        $('tcCreateGroupBtn').addEventListener('click', async () => {
            const memberIds = Array.from(document.querySelectorAll('input[name="grp_members"]:checked')).map((el) => Number(el.value));
            const res = await apiPost('create_group', {
                name: $('tcGroupNameInput').value.trim(),
                member_ids: memberIds,
            });
            if (res.ok) {
                closeAllModals();
                state.conversations = res.conversations || state.conversations;
                renderConversations();
                openConversation(res.conversation_id);
                showNotice('Group chat created!');
            } else {
                showNotice(res.message || 'Could not create group.', true);
            }
        });

        $('tcBrowseChannelList').addEventListener('click', async (e) => {
            const btn = e.target.closest('[data-join-channel]');
            if (!btn) return;
            const res = await apiPost('join_channel', { conversation_id: Number(btn.dataset.joinChannel) });
            if (res.ok) {
                closeAllModals();
                state.conversations = res.conversations || state.conversations;
                renderConversations();
                openConversation(res.conversation_id);
                showNotice('Joined channel!');
            }
        });

        $('tcConfirmAddMembersBtn').addEventListener('click', async () => {
            const memberIds = Array.from(document.querySelectorAll('input[name="add_members"]:checked')).map((el) => Number(el.value));
            if (!memberIds.length) { showNotice('Select at least one team member.', true); return; }
            const res = await apiPost('add_members', { conversation_id: state.activeConvId, member_ids: memberIds });
            if (res.ok) {
                closeAllModals();
                loadConversationDetails(state.activeConvId);
                showNotice('Members added!');
            } else {
                showNotice(res.message || 'Could not add members.', true);
            }
        });

        // Keyboard shortcuts & visibility lifecycle
        document.addEventListener('keydown', (e) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                $('tcFilterInput').focus();
                $('tcFilterInput').select();
            } else if (e.key === 'Escape') {
                closeAllModals();
                closeMessageActions();
            }
        });

        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') {
                runDeltaSync();
                if (state.activeConvId) clearConversationNotifications(state.activeConvId);
            } else {
                clearActiveBeacon();
            }
        });
        window.addEventListener('blur', clearActiveBeacon);
        window.addEventListener('focus', () => {
            if (state.activeConvId) {
                clearConversationNotifications(state.activeConvId);
                runDeltaSync();
            }
        });
        window.addEventListener('beforeunload', clearActiveBeacon);
    }

    document.addEventListener('DOMContentLoaded', init);
})();
