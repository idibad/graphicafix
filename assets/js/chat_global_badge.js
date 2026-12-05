/**
 * assets/js/chat_global_badge.js
 * Keeps the top-bar Team Chat unread badge live across all dashboard pages
 * and powers the slide-over Quick-Chat Drawer without leaving the current page.
 */
(function () {
    'use strict';

    // On the full team_chat.php page, team_chat.js owns live sync & badge updates.
    if (window.GFX_CHAT_BOOT) return;

    const API_URL = 'chat_api.php';
    let csrfToken = '';
    let conversations = [];
    let activeConvId = 0;
    let drawerOpen = false;
    let pollTimer = null;
    let bc = null;

    function esc(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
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

    function ensureDrawerDOM() {
        if (document.getElementById('tcQuickDrawer')) return;

        // Inject isolated quick-drawer styles once
        if (!document.getElementById('tcQuickStyle')) {
            const st = document.createElement('style');
            st.id = 'tcQuickStyle';
            st.textContent = `
                .tc-quick-backdrop{display:none;position:fixed;inset:0;background:rgba(15,23,42,.35);z-index:10400}
                .tc-quick-backdrop.open{display:block}
                .tc-quick-drawer{position:fixed;top:0;right:-420px;width:390px;max-width:95vw;height:100vh;background:#fff;box-shadow:-8px 0 32px rgba(15,23,42,.18);z-index:10401;display:flex;flex-direction:column;transition:right .22s cubic-bezier(.16,1,.3,1);font-family:-apple-system,BlinkMacSystemFont,"Inter","Segoe UI",Roboto,sans-serif;color:#0f172a}
                .tc-quick-drawer.open{right:0}
                .tc-quick-head{padding:14px 16px;background:#024442;color:#fff;display:flex;align-items:center;justify-content:space-between}
                .tc-quick-head-title{font-size:14.5px;font-weight:800;display:flex;align-items:center;gap:8px}
                .tc-quick-head-actions{display:flex;align-items:center;gap:6px}
                .tc-quick-head-actions a,.tc-quick-head-actions button{border:none;background:rgba(255,255,255,.14);color:#fff;border-radius:8px;padding:5px 10px;font-size:12px;font-weight:700;cursor:pointer;text-decoration:none}
                .tc-quick-head-actions a:hover,.tc-quick-head-actions button:hover{background:rgba(255,255,255,.25)}
                .tc-quick-body{flex:1;overflow-y:auto;display:flex;flex-direction:column;min-height:0}
                .tc-quick-list{padding:8px}
                .tc-quick-row{display:flex;align-items:center;gap:10px;padding:9px 10px;border-radius:10px;cursor:pointer;margin-bottom:3px;transition:background .12s}
                .tc-quick-row:hover{background:#f1f5f9}
                .tc-quick-av{width:34px;height:34px;border-radius:10px;background:#eaf5f4;color:#024442;font-weight:800;font-size:12.5px;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;overflow:hidden}
                .tc-quick-av.dm{border-radius:50%}
                .tc-quick-av img{width:100%;height:100%;object-fit:cover;display:block}
                .tc-quick-meta{flex:1;min-width:0}
                .tc-quick-name{font-size:13px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
                .tc-quick-prev{font-size:11.5px;color:#64748b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;margin-top:2px}
                .tc-quick-pill{min-width:19px;height:19px;padding:0 5px;border-radius:999px;background:#024442;color:#b8f35a;font-size:10.5px;font-weight:800;display:inline-flex;align-items:center;justify-content:center}
                .tc-quick-thread{display:none;flex-direction:column;height:100%;min-height:0}
                .tc-quick-thread.active{display:flex}
                .tc-quick-tbar{padding:10px 12px;border-bottom:1px solid #e6ecf1;display:flex;align-items:center;justify-content:space-between;background:#f8fafc}
                .tc-quick-tbar-left{display:flex;align-items:center;gap:8px;min-width:0}
                .tc-quick-back{border:none;background:#e2e8f0;color:#0f172a;width:28px;height:28px;border-radius:8px;cursor:pointer}
                .tc-quick-msgs{flex:1;overflow-y:auto;padding:12px;background:#fbfcfd;display:flex;flex-direction:column;gap:8px}
                .tc-qmsg{max-width:85%;padding:8px 11px;border-radius:11px;font-size:13px;line-height:1.45;word-break:break-word;background:#fff;border:1px solid #e6ecf1;align-self:flex-start}
                .tc-qmsg.mine{background:#024442;color:#fff;border-color:#024442;align-self:flex-end}
                .tc-qmsg-author{font-size:10.5px;font-weight:800;opacity:.75;margin-bottom:2px}
                .tc-qmsg-system{text-align:center;font-size:11px;color:#94a3b8;margin:4px 0;padding:0 8px;line-height:1.4;align-self:center}
                .tc-quick-form{padding:10px;border-top:1px solid #e6ecf1;display:flex;gap:6px;background:#fff}
                .tc-quick-form input{flex:1;height:36px;border:1px solid #cbd5e1;border-radius:9px;padding:0 11px;font-size:16px;outline:none}
                .tc-quick-form input:focus{border-color:#024442}
                .tc-quick-form button{border:none;background:transparent;color:#024442;width:36px;height:36px;border-radius:9px;cursor:pointer;font-size:16px}
                .tc-quick-form button:hover{color:#035c59}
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
                <div class="tc-quick-list" id="tcQuickList"></div>
                <div class="tc-quick-thread" id="tcQuickThread">
                    <div class="tc-quick-tbar">
                        <div class="tc-quick-tbar-left">
                            <button type="button" class="tc-quick-back" id="tcQuickBackBtn"><i class="fas fa-arrow-left"></i></button>
                            <strong id="tcQuickThreadTitle" style="font-size:13.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">Chat</strong>
                        </div>
                        <a id="tcQuickOpenConv" href="team_chat.php" style="font-size:11.5px;font-weight:700;color:#024442;text-decoration:none;">Open &rarr;</a>
                    </div>
                    <div class="tc-quick-msgs" id="tcQuickMsgs"></div>
                    <form class="tc-quick-form" id="tcQuickForm">
                        <input type="text" id="tcQuickInput" placeholder="Write a quick reply…" autocomplete="off">
                        <button type="submit" title="Send"><i class="fas fa-paper-plane"></i></button>
                    </form>
                </div>
            </div>
        `;

        document.body.appendChild(backdrop);
        document.body.appendChild(drawer);

        document.getElementById('tcQuickCloseBtn').addEventListener('click', closeDrawer);
        document.getElementById('tcQuickBackBtn').addEventListener('click', () => {
            activeConvId = 0;
            document.getElementById('tcQuickThread').classList.remove('active');
            document.getElementById('tcQuickList').style.display = 'block';
            fetchSummary();
        });

        document.getElementById('tcQuickList').addEventListener('click', (e) => {
            const row = e.target.closest('[data-qconv]');
            if (row) openQuickThread(Number(row.dataset.qconv));
        });

        let quickSending = false;
        document.getElementById('tcQuickForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            if (!activeConvId || quickSending) return;
            const inp = document.getElementById('tcQuickInput');
            const body = inp.value.trim();
            if (!body) return;
            quickSending = true;
            inp.value = '';
            inp.disabled = true;
            try {
                const res = await fetch(`${API_URL}?action=send_message`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': csrfToken,
                    },
                    body: JSON.stringify({ conversation_id: activeConvId, body }),
                }).then((r) => r.json());
                if (res.ok) {
                    await loadQuickMessages(activeConvId);
                } else {
                    inp.value = body;
                }
            } catch (err) {
                inp.value = body;
            } finally {
                quickSending = false;
                inp.disabled = false;
                inp.focus();
            }
        });
    }

    function openDrawer() {
        ensureDrawerDOM();
        drawerOpen = true;
        document.getElementById('tcQuickBackdrop').classList.add('open');
        document.getElementById('tcQuickDrawer').classList.add('open');
        fetchSummary();
    }

    function closeDrawer() {
        drawerOpen = false;
        activeConvId = 0;
        const bd = document.getElementById('tcQuickBackdrop');
        const dr = document.getElementById('tcQuickDrawer');
        if (bd) bd.classList.remove('open');
        if (dr) dr.classList.remove('open');
    }

    function renderQuickList() {
        const el = document.getElementById('tcQuickList');
        if (!el) return;
        if (!conversations.length) {
            el.innerHTML = `<div style="text-align:center;padding:30px 14px;color:#94a3b8;font-size:13px;">No conversations yet.<br><a href="team_chat.php" style="color:#024442;font-weight:700;">Open Team Chat</a></div>`;
            return;
        }
        el.innerHTML = conversations.map((c) => {
            const isDm = c.type === 'dm';
            const label = isDm || c.type === 'group' ? c.name : '#' + c.name;
            const dmAv = isDm && c.dm_user && c.dm_user.avatar ? c.dm_user.avatar : null;
            const avHtml = dmAv
                ? `<img src="${esc(dmAv)}" alt="${esc(c.name || '')}" loading="lazy">`
                : esc(isDm ? (c.name || '?').slice(0, 2).toUpperCase() : '#');
            return `
                <div class="tc-quick-row" data-qconv="${c.id}">
                    <div class="tc-quick-av ${isDm ? 'dm' : ''}">${avHtml}</div>
                    <div class="tc-quick-meta">
                        <div class="tc-quick-name">${esc(label)}</div>
                        <div class="tc-quick-prev">${esc(c.last_msg_preview || 'No messages yet')}</div>
                    </div>
                    ${c.unread_count > 0 ? `<span class="tc-quick-pill">${c.unread_count > 99 ? '99+' : c.unread_count}</span>` : ''}
                </div>
            `;
        }).join('');
    }

    async function openQuickThread(convId) {
        const c = conversations.find((x) => x.id === convId);
        activeConvId = convId;
        document.getElementById('tcQuickList').style.display = 'none';
        document.getElementById('tcQuickThread').classList.add('active');
        document.getElementById('tcQuickThreadTitle').textContent = c ? ((c.type === 'dm' || c.type === 'group') ? c.name : '#' + c.name) : 'Chat';
        document.getElementById('tcQuickOpenConv').href = `team_chat.php?conv=${convId}`;
        document.getElementById('tcQuickForm').style.display = (c && !c.can_post) ? 'none' : 'flex';
        await loadQuickMessages(convId);
        document.getElementById('tcQuickInput').focus();
    }

    async function loadQuickMessages(convId) {
        const box = document.getElementById('tcQuickMsgs');
        if (!box) return;
        try {
            const res = await fetch(`${API_URL}?action=get_messages&conversation_id=${convId}&limit=25`, { credentials: 'same-origin' }).then((r) => r.json());
            if (!res.ok) return;
            const msgs = res.messages || [];
            box.innerHTML = msgs.length ? msgs.map((m) => {
                if (m.msg_type === 'system') {
                    return `<div class="tc-qmsg-system">${esc(m.body)}</div>`;
                }
                if (m.is_deleted) {
                    const who = m.is_mine ? 'You' : (m.sender_name || 'Someone');
                    return `<div class="tc-qmsg-system">${esc(who)} deleted a message</div>`;
                }
                return `
                    <div class="tc-qmsg ${m.is_mine ? 'mine' : ''}">
                        ${m.is_mine ? '' : `<div class="tc-qmsg-author">${esc(m.sender_name)}</div>`}
                        <div>${esc(m.body || '📎 Attachment')}</div>
                    </div>
                `;
            }).join('') : `<div class="tc-qmsg-system" style="padding:24px;">No messages yet.</div>`;
            box.scrollTop = box.scrollHeight;

            if (msgs.length && csrfToken) {
                const lastId = msgs[msgs.length - 1].id;
                fetch(`${API_URL}?action=mark_read`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                    body: JSON.stringify({ conversation_id: convId, last_message_id: lastId }),
                }).then((r) => r.json()).then((d) => {
                    if (d && typeof d.total_unread !== 'undefined') updateBadge(d.total_unread);
                }).catch(() => {});
            }
        } catch (e) {}
    }

    let inFlight = false;

    async function fetchSummary() {
        if (inFlight) return;
        if (document.visibilityState === 'hidden' && !drawerOpen) return;
        inFlight = true;
        const ctrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
        const timer = ctrl ? setTimeout(() => ctrl.abort(), 8000) : null;
        try {
            const data = await fetch(`${API_URL}?action=unread_summary`, {
                credentials: 'same-origin',
                signal: ctrl ? ctrl.signal : undefined,
            }).then((r) => r.json());
            if (data && data.ok) {
                csrfToken = data.csrf_token || csrfToken;
                conversations = data.conversations || [];
                updateBadge(data.total_unread || 0);
                if (drawerOpen) {
                    if (activeConvId) loadQuickMessages(activeConvId);
                    else renderQuickList();
                }
            }
        } catch (e) {
        } finally {
            if (timer) clearTimeout(timer);
            inFlight = false;
        }
    }

    function schedulePoll() {
        if (pollTimer) clearTimeout(pollTimer);
        const interval = drawerOpen ? 5000 : 30000;
        pollTimer = setTimeout(async () => {
            await fetchSummary();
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
                    if (ev.data && ev.data.type === 'unread_sync') {
                        updateBadge(ev.data.total_unread || 0);
                    }
                };
            } catch (e) {}
        }

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && drawerOpen) closeDrawer();
        });

        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') fetchSummary();
        });

        schedulePoll();
    });
})();
