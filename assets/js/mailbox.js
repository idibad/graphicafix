/**
 * assets/js/mailbox.js
 * Clean, responsive AJAX client for Graphicafix Internal Hostinger Mailbox.
 */

(function () {
    'use strict';

    const state = {
        csrf: '',
        isSuperAdmin: false,
        accounts: [],
        activeAccountId: 0,
        folders: [],
        starredCount: 0,
        draftsCount: 0,
        signatureHtml: '',
        view: 'folder',        // folder | starred | drafts
        activeFolderId: 0,
        filter: 'all',         // all | unread | starred | attachments
        search: '',
        page: 1,
        hasMore: false,
        messages: [],
        drafts: [],
        selectedIds: new Set(),
        activeMessageId: 0,
        activeThread: [],
        syncing: false,
        compose: {
            open: false,
            expanded: false,
            mode: 'new',
            draftId: 0,
            replyToMessageId: 0,
            to: [],
            cc: [],
            bcc: [],
            files: [],
        },
        quill: null,
        draftTimer: null,
        pollTimer: null,
    };

    const $ = (id) => document.getElementById(id);

    // ── Utilities ─────────────────────────────────────────────────────────────
    function esc(str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function showToast(msg, isError = false) {
        const el = $('mbToast');
        if (!el) return;
        el.textContent = msg;
        el.className = 'mb-toast show' + (isError ? ' error' : '');
        clearTimeout(el._t);
        el._t = setTimeout(() => { el.className = 'mb-toast'; }, 3200);
    }

    function formatBytes(b) {
        if (!b || b < 1024) return (b || 0) + ' B';
        if (b < 1048576) return (b / 1024).toFixed(1) + ' KB';
        return (b / 1048576).toFixed(1) + ' MB';
    }

    function formatShortDate(dtStr) {
        if (!dtStr) return '';
        const d = new Date(dtStr.replace(' ', 'T'));
        if (isNaN(d.getTime())) return dtStr;
        const now = new Date();
        if (d.toDateString() === now.toDateString()) {
            return d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
        }
        if (d.getFullYear() === now.getFullYear()) {
            return d.toLocaleDateString([], { month: 'short', day: 'numeric' });
        }
        return d.toLocaleDateString([], { month: 'short', day: 'numeric', year: '2-digit' });
    }

    function formatFullDate(dtStr) {
        if (!dtStr) return '';
        const d = new Date(dtStr.replace(' ', 'T'));
        if (isNaN(d.getTime())) return dtStr;
        return d.toLocaleString([], { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' });
    }

    function initials(name, email) {
        const src = (name || email || '?').trim();
        const parts = src.split(/\s+/);
        if (parts.length >= 2) return (parts[0][0] + parts[1][0]).toUpperCase();
        return src.slice(0, 2).toUpperCase();
    }

    function folderIcon(specialUse) {
        switch (specialUse) {
            case 'inbox':   return 'fas fa-inbox';
            case 'sent':    return 'far fa-paper-plane';
            case 'drafts':  return 'far fa-file-alt';
            case 'archive': return 'fas fa-archive';
            case 'junk':    return 'fas fa-exclamation-circle';
            case 'trash':   return 'far fa-trash-alt';
            default:        return 'far fa-folder';
        }
    }

    async function apiGet(params) {
        const qs = new URLSearchParams(params).toString();
        const res = await fetch('mail_api.php?' + qs, { credentials: 'same-origin' });
        return res.json();
    }

    async function apiPost(action, body = {}) {
        const res = await fetch('mail_api.php?action=' + encodeURIComponent(action), {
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

    function activeAccount() {
        return state.accounts.find((a) => a.id === state.activeAccountId) || null;
    }

    function activeFolder() {
        return state.folders.find((f) => f.id === state.activeFolderId) || null;
    }

    // ── Bootstrap ─────────────────────────────────────────────────────────────
    async function init() {
        const urlParams = new URLSearchParams(window.location.search);
        const initAccount = parseInt(urlParams.get('account') || '0', 10);
        const initMsg = parseInt(urlParams.get('msg') || '0', 10);

        initComposeQuill();
        bindEvents();

        const data = await apiGet({ action: 'bootstrap', account_id: initAccount || '' });
        if (!data.ok) {
            showToast(data.message || 'Failed to load mailbox.', true);
            return;
        }

        state.csrf = data.csrf_token || '';
        state.isSuperAdmin = !!data.is_super_admin;
        state.accounts = data.accounts || [];
        state.activeAccountId = data.active_account || 0;
        state.folders = data.folders || [];
        state.starredCount = data.starred_count || 0;
        state.draftsCount = data.drafts_count || 0;
        state.signatureHtml = data.signature_html || '';

        renderAccountSwitcher();
        renderFolders();

        if (!state.accounts.length) {
            renderNoAccountsState();
            return;
        }

        // Default to Inbox
        const inbox = state.folders.find((f) => f.special_use === 'inbox') || state.folders[0];
        if (inbox) {
            state.activeFolderId = inbox.id;
            renderFolders();
        }

        await loadMessages(1);

        // Deep link: open specific message
        if (initMsg > 0) {
            openMessage(initMsg);
        }

        // Deep link: compose prefill (?compose=1&to=...&subject=...)
        if (urlParams.get('compose') === '1') {
            openCompose({
                to: urlParams.get('to') ? [{ email: urlParams.get('to'), name: '' }] : [],
                subject: urlParams.get('subject') || '',
            });
        }

        // Trigger background sync on open (if never synced or > 45s old)
        const acc = activeAccount();
        if (acc && (!acc.last_sync_at || isOlderThanSeconds(acc.last_sync_at, 45))) {
            syncActiveAccount(true);
        }

        // Silent background poll every 60 seconds
        state.pollTimer = setInterval(() => {
            if (!document.hidden && state.activeAccountId > 0 && !state.syncing) {
                syncActiveAccount(true);
            }
        }, 60000);
    }

    function isOlderThanSeconds(dtStr, sec) {
        if (!dtStr) return true;
        const d = new Date(dtStr.replace(' ', 'T'));
        if (isNaN(d.getTime())) return true;
        return (Date.now() - d.getTime()) > (sec * 1000);
    }

    // ── Rendering: Rail ───────────────────────────────────────────────────────
    function renderAccountSwitcher() {
        const sel = $('mbAccountSelect');
        const meta = $('mbAccountMeta');
        const composeBtn = $('mbComposeBtn');
        const fromSel = $('mbComposeFrom');

        if (!state.accounts.length) {
            sel.innerHTML = '<option value="">No mailboxes assigned</option>';
            sel.disabled = true;
            meta.innerHTML = '';
            composeBtn.disabled = true;
            return;
        }

        sel.disabled = false;
        sel.innerHTML = state.accounts.map((a) => {
            const unread = a.inbox_unread > 0 ? ` (${a.inbox_unread})` : '';
            return `<option value="${a.id}" ${a.id === state.activeAccountId ? 'selected' : ''}>${esc(a.email_address)}${unread}</option>`;
        }).join('');

        // Populate compose "From" with send-permitted accounts
        const sendable = state.accounts.filter((a) => a.can_send === 1);
        fromSel.innerHTML = sendable.map((a) =>
            `<option value="${a.id}">${esc(a.display_name)} &lt;${esc(a.email_address)}&gt;</option>`
        ).join('');

        const acc = activeAccount();
        composeBtn.disabled = !acc || !acc.can_send;

        if (acc) {
            const typeBadge = acc.account_type === 'shared'
                ? '<span class="mb-pill-type shared">Shared</span>'
                : '<span class="mb-pill-type">Personal</span>';
            meta.innerHTML = `${typeBadge}<span>${esc(acc.display_name)}</span>`;
            updateSyncStatus(acc.last_sync_error ? 'error' : 'idle', acc.last_sync_error || (acc.last_sync_at ? 'Synced ' + formatShortDate(acc.last_sync_at) : 'Not synced yet'));
        }
    }

    function renderFolders() {
        const wrap = $('mbFoldersList');
        if (!state.activeAccountId) {
            wrap.innerHTML = '';
            return;
        }

        const primaryUses = ['inbox', 'sent', 'archive', 'junk', 'trash'];
        const primary = [];
        const custom = [];

        state.folders.forEach((f) => {
            if (f.special_use === 'drafts') return; // We render unified Drafts right below Sent
            if (primaryUses.includes(f.special_use)) primary.push(f);
            else custom.push(f);
        });

        let html = '';

        // Inbox first
        const inbox = primary.find((f) => f.special_use === 'inbox');
        if (inbox) html += renderFolderBtn(inbox);

        // Starred virtual folder
        html += `
            <button type="button" class="mb-folder-item ${state.view === 'starred' ? 'active' : ''}" data-view="starred">
                <i class="far fa-star"></i>
                <span>Starred</span>
                ${state.starredCount > 0 ? `<span class="mb-folder-count">${state.starredCount}</span>` : ''}
            </button>
        `;

        // Sent
        const sent = primary.find((f) => f.special_use === 'sent');
        if (sent) html += renderFolderBtn(sent);

        // Drafts virtual folder
        html += `
            <button type="button" class="mb-folder-item ${state.view === 'drafts' ? 'active' : ''}" data-view="drafts">
                <i class="far fa-file-alt"></i>
                <span>Drafts</span>
                ${state.draftsCount > 0 ? `<span class="mb-folder-count">${state.draftsCount}</span>` : ''}
            </button>
        `;

        // Archive, Spam, Trash
        ['archive', 'junk', 'trash'].forEach((use) => {
            const f = primary.find((x) => x.special_use === use);
            if (f) html += renderFolderBtn(f);
        });

        if (custom.length) {
            html += '<div class="mb-folder-divider"></div>';
            custom.forEach((f) => { html += renderFolderBtn(f); });
        }

        wrap.innerHTML = html;

        // Bind folder clicks
        wrap.querySelectorAll('.mb-folder-item').forEach((btn) => {
            btn.addEventListener('click', () => {
                const v = btn.dataset.view;
                if (v === 'starred' || v === 'drafts') {
                    state.view = v;
                    state.activeFolderId = 0;
                } else {
                    state.view = 'folder';
                    state.activeFolderId = parseInt(btn.dataset.folderId, 10);
                }
                state.selectedIds.clear();
                updateBulkBar();
                renderFolders();
                loadMessages(1);
                $('mbShell').classList.remove('mobile-rail-open', 'mobile-reading');
            });
        });
    }

    function renderFolderBtn(f) {
        const isActive = state.view === 'folder' && state.activeFolderId === f.id;
        const badge = f.unread_count > 0 ? `<span class="mb-folder-count">${f.unread_count}</span>` : '';
        return `
            <button type="button" class="mb-folder-item ${isActive ? 'active' : ''}" data-folder-id="${f.id}">
                <i class="${folderIcon(f.special_use)}"></i>
                <span>${esc(f.display_name)}</span>
                ${badge}
            </button>
        `;
    }

    function updateSyncStatus(mode, text) {
        const dot = $('mbSyncDot');
        const lbl = $('mbSyncLabel');
        if (!dot || !lbl) return;
        dot.className = 'mb-sync-dot' + (mode === 'syncing' ? ' syncing' : mode === 'error' ? ' error' : '');
        lbl.textContent = text;
        lbl.title = text;
    }

    function renderNoAccountsState() {
        $('mbListScroll').innerHTML = `
            <div class="mb-empty-state">
                <div class="mb-empty-icon"><i class="far fa-envelope-open"></i></div>
                <div class="mb-empty-title">No Mailbox Connected</div>
                <div class="mb-empty-sub">
                    ${state.isSuperAdmin
                        ? 'Connect your first Hostinger mailbox in Settings to start sending and receiving emails.'
                        : 'Ask your Super Admin to assign a Hostinger mailbox to your account.'}
                </div>
                ${state.isSuperAdmin ? '<a href="mailbox_settings.php" class="mb-action-chip primary" style="margin-top:14px;text-decoration:none;"><i class="fas fa-plus"></i> Connect Mailbox</a>' : ''}
            </div>
        `;
    }

    // ── Load & Render Message List ────────────────────────────────────────────
    async function loadMessages(page = 1, append = false) {
        if (!state.activeAccountId) return;
        state.page = page;

        const scrollEl = $('mbListScroll');
        if (!append) {
            scrollEl.innerHTML = '<div class="mb-empty-state" style="height:220px;"><i class="fas fa-circle-notch fa-spin" style="font-size:20px;color:#94a3b8;"></i></div>';
        }

        const data = await apiGet({
            action: 'list_messages',
            account_id: state.activeAccountId,
            folder_id: state.activeFolderId || '',
            view: state.view,
            filter: state.filter,
            q: state.search,
            page: page,
        });

        if (!data.ok) {
            scrollEl.innerHTML = `<div class="mb-empty-state"><div class="mb-empty-sub">${esc(data.message || 'Could not load messages.')}</div></div>`;
            return;
        }

        if (data.view === 'drafts') {
            state.drafts = data.drafts || [];
            renderDraftsList();
            return;
        }

        const rows = data.messages || [];
        state.messages = append ? state.messages.concat(rows) : rows;
        state.hasMore = !!data.has_more;
        if (data.folder_id && state.view === 'folder') {
            state.activeFolderId = data.folder_id;
        }
        renderMessagesList();
    }

    function renderDraftsList() {
        const scrollEl = $('mbListScroll');
        if (!state.drafts.length) {
            scrollEl.innerHTML = `
                <div class="mb-empty-state">
                    <div class="mb-empty-icon"><i class="far fa-file-alt"></i></div>
                    <div class="mb-empty-title">No Drafts</div>
                    <div class="mb-empty-sub">Unfinished emails you write are automatically saved here.</div>
                </div>
            `;
            return;
        }

        scrollEl.innerHTML = state.drafts.map((d) => {
            const toNames = (d.to || []).map((t) => t.name || t.email).join(', ') || '(No recipient)';
            return `
                <div class="mb-msg-row" data-draft-id="${d.id}">
                    <div class="mb-row-body">
                        <div class="mb-row-top">
                            <span class="mb-row-sender"><span style="color:#dc2626;font-weight:600;margin-right:5px;">Draft</span>${esc(toNames)}</span>
                            <span class="mb-row-time">${esc(formatShortDate(d.updated_at))}</span>
                        </div>
                        <div class="mb-row-subj-line">
                            <span class="mb-row-subject">${esc(d.subject || '(No Subject)')}</span>
                            <button type="button" class="mb-star-mini mb-del-draft" data-id="${d.id}" title="Discard draft"><i class="far fa-trash-alt"></i></button>
                        </div>
                        <div class="mb-row-snippet">${esc(d.snippet || 'Empty draft')}</div>
                    </div>
                </div>
            `;
        }).join('');

        scrollEl.querySelectorAll('.mb-msg-row[data-draft-id]').forEach((row) => {
            row.addEventListener('click', (e) => {
                if (e.target.closest('.mb-del-draft')) return;
                const d = state.drafts.find((x) => x.id === parseInt(row.dataset.draftId, 10));
                if (d) {
                    openCompose({
                        draftId: d.id,
                        accountId: d.account_id,
                        mode: d.mode,
                        replyToMessageId: d.reply_to_message_id || 0,
                        to: d.to || [],
                        cc: d.cc || [],
                        bcc: d.bcc || [],
                        subject: d.subject || '',
                        bodyHtml: d.body_html || '',
                        skipSignature: true,
                    });
                }
            });
        });

        scrollEl.querySelectorAll('.mb-del-draft').forEach((btn) => {
            btn.addEventListener('click', async (e) => {
                e.stopPropagation();
                const id = parseInt(btn.dataset.id, 10);
                const r = await apiPost('delete_draft', { draft_id: id, account_id: state.activeAccountId });
                if (r.ok) {
                    state.draftsCount = r.drafts_count || 0;
                    renderFolders();
                    loadMessages(1);
                    showToast('Draft discarded');
                }
            });
        });
    }

    function renderMessagesList() {
        const scrollEl = $('mbListScroll');
        if (!state.messages.length) {
            scrollEl.innerHTML = `
                <div class="mb-empty-state">
                    <div class="mb-empty-icon"><i class="far fa-envelope-open"></i></div>
                    <div class="mb-empty-title">${state.search ? 'No matching emails' : 'All caught up'}</div>
                    <div class="mb-empty-sub">${state.search ? 'Try another search keyword or clear filters.' : 'No messages in this folder yet. Click Sync to fetch from Hostinger.'}</div>
                </div>
            `;
            return;
        }

        const f = activeFolder();
        const isSentView = (f && f.special_use === 'sent');

        let html = state.messages.map((m) => {
            const isSel = m.id === state.activeMessageId;
            const isUnread = m.is_seen === 0;
            const isChecked = state.selectedIds.has(m.id);

            let displayParty = m.from_name || m.from_email || 'Unknown';
            if (isSentView && m.to && m.to.length) {
                displayParty = 'To: ' + m.to.map((t) => t.name || t.email).join(', ');
            }

            return `
                <div class="mb-msg-row ${isUnread ? 'unread' : ''} ${isSel ? 'selected' : ''}" data-msg-id="${m.id}">
                    <div class="mb-row-left">
                        <input type="checkbox" class="mb-row-check" data-id="${m.id}" ${isChecked ? 'checked' : ''} aria-label="Select">
                        <span class="mb-unread-dot"></span>
                    </div>
                    <div class="mb-row-body">
                        <div class="mb-row-top">
                            <span class="mb-row-sender">
                                ${esc(displayParty)}
                                ${m.thread_count > 1 ? `<span class="mb-thread-pill">${m.thread_count}</span>` : ''}
                            </span>
                            <span class="mb-row-time">${esc(formatShortDate(m.email_date))}</span>
                        </div>
                        <div class="mb-row-subj-line">
                            <span class="mb-row-subject">${esc(m.subject)}</span>
                            ${m.has_attachments ? '<i class="fas fa-paperclip" style="font-size:11px;color:#94a3b8;"></i>' : ''}
                            <button type="button" class="mb-star-mini ${m.is_starred ? 'active' : ''}" data-star-id="${m.id}" title="Star">
                                <i class="${m.is_starred ? 'fas' : 'far'} fa-star"></i>
                            </button>
                        </div>
                        <div class="mb-row-snippet">${esc(m.snippet)}</div>
                    </div>
                </div>
            `;
        }).join('');

        if (state.hasMore) {
            html += `<button type="button" class="mb-load-more" id="mbLoadMoreBtn">Load older messages</button>`;
        }

        scrollEl.innerHTML = html;

        // Bind row clicks, checkboxes, and stars
        scrollEl.querySelectorAll('.mb-msg-row[data-msg-id]').forEach((row) => {
            row.addEventListener('click', (e) => {
                if (e.target.closest('.mb-row-check') || e.target.closest('.mb-star-mini')) return;
                openMessage(parseInt(row.dataset.msgId, 10));
            });
        });

        scrollEl.querySelectorAll('.mb-row-check').forEach((chk) => {
            chk.addEventListener('change', (e) => {
                const id = parseInt(chk.dataset.id, 10);
                if (chk.checked) state.selectedIds.add(id);
                else state.selectedIds.delete(id);
                updateBulkBar();
            });
        });

        scrollEl.querySelectorAll('.mb-star-mini[data-star-id]').forEach((btn) => {
            btn.addEventListener('click', (e) => {
                e.stopPropagation();
                toggleStar(parseInt(btn.dataset.starId, 10));
            });
        });

        const moreBtn = $('mbLoadMoreBtn');
        if (moreBtn) {
            moreBtn.addEventListener('click', () => loadMessages(state.page + 1, true));
        }
    }

    function updateBulkBar() {
        const bar = $('mbBulkBar');
        const cnt = $('mbBulkCount');
        if (state.selectedIds.size > 0) {
            bar.classList.add('visible');
            cnt.textContent = `${state.selectedIds.size} selected`;
        } else {
            bar.classList.remove('visible');
        }
    }

    // ── Reader & Thread View ──────────────────────────────────────────────────
    async function openMessage(messageId, allowRemote = false) {
        state.activeMessageId = messageId;
        $('mbShell').classList.add('mobile-reading');

        // Highlight row immediately & mark read optimistically
        const rowObj = state.messages.find((m) => m.id === messageId);
        if (rowObj) rowObj.is_seen = 1;
        renderMessagesList();

        const readerScroll = $('mbReaderScroll');
        $('mbReaderToolbar').style.display = 'flex';
        readerScroll.innerHTML = '<div class="mb-empty-state"><i class="fas fa-circle-notch fa-spin" style="font-size:22px;color:#94a3b8;"></i></div>';

        const data = await apiGet({
            action: 'get_message',
            message_id: messageId,
            allow_remote_images: allowRemote ? 1 : 0,
        });

        if (!data.ok) {
            readerScroll.innerHTML = `<div class="mb-empty-state"><div class="mb-empty-sub">${esc(data.message || 'Could not load message.')}</div></div>`;
            return;
        }

        state.activeThread = data.thread || [];
        if (data.folders) {
            state.folders = data.folders;
            state.starredCount = data.starred_count || 0;
            renderFolders();
            refreshHeaderMailBadge();
        }

        renderReader(data.subject || '(No Subject)', state.activeThread, allowRemote);
    }

    function renderReader(subject, thread, allowRemote) {
        const acc = activeAccount();
        const latest = thread[thread.length - 1];
        if (!latest) return;

        // Update toolbar state
        const starBtn = $('mbBtnStar');
        starBtn.className = 'mb-icon-btn' + (latest.is_starred ? ' starred' : '');
        starBtn.innerHTML = `<i class="${latest.is_starred ? 'fas' : 'far'} fa-star"></i>`;

        const canSend = acc && acc.can_send === 1;
        const canDel  = acc && acc.can_delete === 1;
        $('mbBtnReply').style.display = canSend ? 'inline-flex' : 'none';
        $('mbBtnReplyAll').style.display = canSend ? 'inline-flex' : 'none';
        $('mbBtnForward').style.display = canSend ? 'inline-flex' : 'none';
        $('mbBtnTrash').style.display = canDel ? 'inline-flex' : 'none';

        const f = activeFolder();
        const isTrash = (f && f.special_use === 'trash');
        $('mbBtnTrash').title = isTrash ? 'Delete permanently' : 'Move to Trash';

        let html = `<h2 class="mb-reader-subject">${esc(subject)}</h2>`;

        thread.forEach((m, idx) => {
            const isLast = (idx === thread.length - 1);
            const toList = (m.to || []).map((t) => t.name ? `${t.name} <${t.email}>` : t.email).join(', ');
            const ccList = (m.cc || []).map((t) => t.name ? `${t.name} <${t.email}>` : t.email).join(', ');
            const badgeHtml = m.crm_badge
                ? `<span class="mb-crm-badge ${esc(m.crm_badge.type)}">${esc(m.crm_badge.label)}</span>`
                : '';
            const sentByHtml = m.sent_by_name
                ? `<span class="mb-crm-badge staff" title="Sent from dashboard by ${esc(m.sent_by_name)}">Sent by ${esc(m.sent_by_name)}</span>`
                : '';

            html += `
                <div class="mb-thread-card ${isLast ? '' : 'collapsed'}" data-thread-idx="${idx}">
                    <div class="mb-msg-head">
                        <div class="mb-msg-head-left">
                            <div class="mb-avatar">${esc(initials(m.from_name, m.from_email))}</div>
                            <div style="min-width:0;">
                                <div class="mb-sender-line">
                                    <span>${esc(m.from_name || m.from_email)}</span>
                                    <span class="mb-sender-email">&lt;${esc(m.from_email)}&gt;</span>
                                    ${badgeHtml}${sentByHtml}
                                </div>
                                <div class="mb-recipients-line">
                                    To: ${esc(toList || 'me')}${ccList ? ' &middot; Cc: ' + esc(ccList) : ''}
                                </div>
                            </div>
                        </div>
                        <div class="mb-msg-date">${esc(formatFullDate(m.email_date))}</div>
                    </div>

                    <div class="mb-thread-body-wrap" style="${isLast ? '' : 'display:none;'}">
                        ${m.has_remote_images && !allowRemote ? `
                            <div class="mb-remote-banner">
                                <span><i class="fas fa-shield-alt" style="margin-right:6px;"></i>Remote images were hidden to protect your privacy.</span>
                                <button type="button" class="mb-allow-remote-btn">Show images</button>
                            </div>
                        ` : ''}

                        <div class="mb-iframe-wrap">
                            <iframe class="mb-body-iframe"
                                    id="mbFrame_${m.id}"
                                    sandbox="allow-popups allow-popups-to-escape-sandbox"
                                    referrerpolicy="no-referrer"></iframe>
                        </div>

                        ${(m.attachments && m.attachments.length) ? `
                            <div class="mb-attachments-bar">
                                ${m.attachments.map((att) => `
                                    <a class="mb-att-chip" href="mail_attachment.php?id=${att.id}" target="_blank" rel="noopener">
                                        <i class="far fa-file" style="color:var(--mb-accent);"></i>
                                        <span class="mb-att-name" title="${esc(att.filename)}">${esc(att.filename)}</span>
                                        <span class="mb-att-size">${esc(formatBytes(att.size_bytes))}</span>
                                    </a>
                                `).join('')}
                            </div>
                        ` : ''}
                    </div>
                </div>
            `;
        });

        if (canSend) {
            html += `
                <div class="mb-quick-reply-bar">
                    <button type="button" class="mb-action-chip" id="mbQuickReplyBtn"><i class="fas fa-reply"></i> Reply</button>
                    <button type="button" class="mb-action-chip" id="mbQuickReplyAllBtn"><i class="fas fa-reply-all"></i> Reply All</button>
                    <button type="button" class="mb-action-chip" id="mbQuickForwardBtn"><i class="fas fa-share"></i> Forward</button>
                </div>
            `;
        }

        const readerScroll = $('mbReaderScroll');
        readerScroll.innerHTML = html;

        // Populate sandboxed iframes safely via srcdoc and auto-height via resize
        thread.forEach((m) => {
            const frame = $('mbFrame_' + m.id);
            if (!frame) return;
            const docHtml = `<!DOCTYPE html><html><head><meta charset="utf-8"><base target="_blank"><style>
                body { margin: 0; padding: 4px 0; font-family: -apple-system, BlinkMacSystemFont, "Inter", "Segoe UI", Roboto, sans-serif; font-size: 14px; line-height: 1.65; color: #1e293b; word-wrap: break-word; overflow-x: auto; }
                img { max-width: 100%; height: auto; }
                a { color: #024442; }
                blockquote { margin: 10px 0; padding-left: 12px; border-left: 3px solid #cbd5e1; color: #64748b; }
                pre { background: #f8fafc; padding: 10px; border-radius: 6px; overflow-x: auto; }
                table { max-width: 100%; }
            </style></head><body>${m.safe_html || ''}</body></html>`;
            frame.setAttribute('srcdoc', docHtml);
            // Resize height cleanly once rendered (since sandbox omits allow-same-origin, estimate gracefully + allow scroll if huge)
            frame.style.height = estimateIframeHeight(m.safe_html || m.body_text || '') + 'px';
        });

        // Collapse/expand earlier thread cards
        readerScroll.querySelectorAll('.mb-thread-card .mb-msg-head').forEach((head) => {
            head.addEventListener('click', () => {
                const card = head.closest('.mb-thread-card');
                const bodyWrap = card.querySelector('.mb-thread-body-wrap');
                const collapsed = card.classList.toggle('collapsed');
                bodyWrap.style.display = collapsed ? 'none' : 'block';
            });
        });

        readerScroll.querySelectorAll('.mb-allow-remote-btn').forEach((b) => {
            b.addEventListener('click', () => openMessage(state.activeMessageId, true));
        });

        const qr = $('mbQuickReplyBtn');
        const qra = $('mbQuickReplyAllBtn');
        const qf = $('mbQuickForwardBtn');
        if (qr) qr.addEventListener('click', () => startReply('reply'));
        if (qra) qra.addEventListener('click', () => startReply('reply_all'));
        if (qf) qf.addEventListener('click', () => startReply('forward'));
    }

    function estimateIframeHeight(html) {
        const plain = html.replace(/<style[\s\S]*?<\/style>/gi, '').replace(/<[^>]+>/g, '\n');
        const lines = plain.split(/\n+/).filter((l) => l.trim().length > 0);
        let estLines = 0;
        lines.forEach((l) => { estLines += Math.max(1, Math.ceil(l.length / 82)); });
        const imgCount = (html.match(/<img\b/gi) || []).length;
        const h = Math.max(140, Math.min(900, estLines * 24 + imgCount * 160 + 50));
        return h;
    }

    // ── Message Actions (Two-Way Hostinger Sync) ──────────────────────────────
    async function syncActiveAccount(silent = false) {
        if (!state.activeAccountId || state.syncing) return;
        state.syncing = true;
        const icon = $('mbSyncIcon');
        if (icon) icon.classList.add('fa-spin');
        updateSyncStatus('syncing', 'Syncing with Hostinger...');

        try {
            const data = await apiPost('sync_account', { account_id: state.activeAccountId });
            if (data.ok) {
                if (data.accounts) state.accounts = data.accounts;
                if (data.folders) {
                    state.folders = data.folders;
                    state.starredCount = data.starred_count || 0;
                    state.draftsCount = data.drafts_count || 0;
                }
                renderAccountSwitcher();
                renderFolders();
                if (!silent || (data.sync && data.sync.new_messages > 0)) {
                    await loadMessages(1);
                }
                if (!silent) {
                    const n = data.sync ? (data.sync.new_messages || 0) : 0;
                    showToast(n > 0 ? `Synced ${n} new email${n > 1 ? 's' : ''}` : 'Inbox is up to date');
                }
                refreshHeaderMailBadge();
            } else {
                updateSyncStatus('error', (data.sync && data.sync.message) || data.message || 'Sync error');
                if (!silent) showToast((data.sync && data.sync.message) || 'Sync failed', true);
            }
        } catch (e) {
            updateSyncStatus('error', 'Network error during sync');
            if (!silent) showToast('Network error during sync', true);
        } finally {
            state.syncing = false;
            if (icon) icon.classList.remove('fa-spin');
        }
    }

    async function toggleStar(messageId) {
        const res = await apiPost('toggle_star', { message_id: messageId });
        if (!res.ok) return showToast(res.message || 'Failed to update star', true);

        const row = state.messages.find((m) => m.id === messageId);
        if (row) row.is_starred = res.is_starred;
        state.activeThread.forEach((t) => { if (t.id === messageId) t.is_starred = res.is_starred; });
        state.starredCount = res.starred_count || 0;
        renderFolders();
        renderMessagesList();

        if (state.activeMessageId === messageId) {
            const starBtn = $('mbBtnStar');
            starBtn.className = 'mb-icon-btn' + (res.is_starred ? ' starred' : '');
            starBtn.innerHTML = `<i class="${res.is_starred ? 'fas' : 'far'} fa-star"></i>`;
        }
    }

    async function markSeen(ids, isSeen) {
        const res = await apiPost('mark_seen', { message_ids: ids, is_seen: isSeen ? 1 : 0 });
        if (!res.ok) return showToast(res.message || 'Action failed', true);

        ids.forEach((id) => {
            const m = state.messages.find((x) => x.id === id);
            if (m) m.is_seen = isSeen ? 1 : 0;
        });
        if (res.folders) {
            state.folders = res.folders;
            renderFolders();
        }
        state.selectedIds.clear();
        updateBulkBar();
        renderMessagesList();
        refreshHeaderMailBadge();
        showToast(isSeen ? 'Marked as read' : 'Marked as unread');
    }

    async function moveMessages(ids, specialUse) {
        const res = await apiPost('move_messages', { message_ids: ids, target_special_use: specialUse });
        if (!res.ok) return showToast(res.message || 'Move failed', true);

        state.messages = state.messages.filter((m) => !ids.includes(m.id));
        if (ids.includes(state.activeMessageId)) {
            clearReader();
        }
        if (res.folders) {
            state.folders = res.folders;
            state.starredCount = res.starred_count || 0;
            renderFolders();
        }
        state.selectedIds.clear();
        updateBulkBar();
        renderMessagesList();
        refreshHeaderMailBadge();
        showToast(specialUse === 'trash' ? 'Moved to Trash' : specialUse === 'archive' ? 'Archived' : 'Moved');
    }

    async function deletePermanent(ids) {
        const ok = window.showConfirmDialog
            ? await window.showConfirmDialog({
                title: 'Delete Permanently?',
                message: `This will permanently delete ${ids.length} message(s) from both the dashboard and Hostinger.`,
                confirmText: 'Delete Forever',
                confirmClass: 'danger',
            })
            : confirm(`Permanently delete ${ids.length} message(s)?`);
        if (!ok) return;

        const res = await apiPost('delete_permanent', { message_ids: ids });
        if (!res.ok) return showToast(res.message || 'Delete failed', true);

        state.messages = state.messages.filter((m) => !ids.includes(m.id));
        if (ids.includes(state.activeMessageId)) clearReader();
        if (res.folders) {
            state.folders = res.folders;
            state.starredCount = res.starred_count || 0;
            renderFolders();
        }
        state.selectedIds.clear();
        updateBulkBar();
        renderMessagesList();
        showToast('Deleted permanently');
    }

    function clearReader() {
        state.activeMessageId = 0;
        state.activeThread = [];
        $('mbReaderToolbar').style.display = 'none';
        $('mbShell').classList.remove('mobile-reading');
        $('mbReaderScroll').innerHTML = `
            <div class="mb-empty-state">
                <div class="mb-empty-icon"><i class="far fa-envelope"></i></div>
                <div class="mb-empty-title">Select a conversation</div>
                <div class="mb-empty-sub">Choose an email from the list to read or compose a new message.</div>
                <div class="mb-shortcut-hints">
                    <span><kbd>C</kbd> Compose</span>
                    <span><kbd>/</kbd> Search</span>
                    <span><kbd>R</kbd> Reply</span>
                </div>
            </div>
        `;
    }

    // ── Compose / Reply / Forward ─────────────────────────────────────────────
    function initComposeQuill() {
        if (!window.Quill || !$('mbComposeEditor')) return;
        state.quill = new Quill('#mbComposeEditor', {
            theme: 'snow',
            placeholder: 'Write your message...',
            modules: {
                toolbar: [
                    ['bold', 'italic', 'underline'],
                    [{ list: 'ordered' }, { list: 'bullet' }],
                    ['link', 'blockquote', 'clean'],
                ],
            },
        });
        state.quill.on('text-change', scheduleDraftAutosave);
    }

    function openCompose(opts = {}) {
        const acc = activeAccount();
        if (!acc || !acc.can_send) {
            showToast('You do not have send permission on this mailbox.', true);
            return;
        }

        state.compose.open = true;
        state.compose.mode = opts.mode || 'new';
        state.compose.draftId = opts.draftId || 0;
        state.compose.replyToMessageId = opts.replyToMessageId || 0;
        state.compose.to = (opts.to || []).slice();
        state.compose.cc = (opts.cc || []).slice();
        state.compose.bcc = (opts.bcc || []).slice();
        state.compose.files = [];

        $('mbComposeTitle').textContent = opts.title || (opts.mode === 'reply' ? 'Reply' : opts.mode === 'reply_all' ? 'Reply All' : opts.mode === 'forward' ? 'Forward' : 'New Message');
        $('mbComposeFrom').value = String(opts.accountId || state.activeAccountId);
        $('mbComposeSubject').value = opts.subject || '';
        $('mbRowCc').style.display = state.compose.cc.length ? 'flex' : 'none';
        $('mbRowBcc').style.display = state.compose.bcc.length ? 'flex' : 'none';
        $('mbDraftStatus').textContent = '';

        renderChips('to');
        renderChips('cc');
        renderChips('bcc');
        renderComposeFiles();

        let initialHtml = opts.bodyHtml || '';
        if (!opts.skipSignature && state.signatureHtml && state.signatureHtml.trim() !== '') {
            initialHtml = '<p><br></p><p><br></p>' + state.signatureHtml + (initialHtml ? '<br>' + initialHtml : '');
        }
        if (state.quill) {
            state.quill.root.innerHTML = initialHtml;
        }

        $('mbComposeDock').classList.add('open');
        setTimeout(() => {
            if (!state.compose.to.length) $('mbInputTo').focus();
            else if (!opts.subject) $('mbComposeSubject').focus();
            else if (state.quill) state.quill.focus();
        }, 50);
    }

    function closeCompose() {
        state.compose.open = false;
        $('mbComposeDock').classList.remove('open', 'expanded');
        clearTimeout(state.draftTimer);
    }

    function startReply(mode) {
        const latest = state.activeThread[state.activeThread.length - 1];
        const acc = activeAccount();
        if (!latest || !acc) return;

        const myEmail = acc.email_address.toLowerCase();
        const origSubj = latest.subject || '';
        const cleanSubj = origSubj.replace(/^(Re|Fwd|FW):\s*/i, '');

        let to = [];
        let cc = [];
        let subject = '';

        if (mode === 'forward') {
            subject = 'Fwd: ' + cleanSubj;
        } else {
            subject = 'Re: ' + cleanSubj;
            const replyTarget = latest.reply_to || latest.from_email;
            if (replyTarget && replyTarget.toLowerCase() !== myEmail) {
                to.push({ email: replyTarget, name: latest.from_name || '' });
            } else if (latest.to && latest.to.length) {
                to = latest.to.filter((t) => t.email.toLowerCase() !== myEmail);
            }

            if (mode === 'reply_all') {
                const seen = new Set(to.map((x) => x.email.toLowerCase()));
                seen.add(myEmail);
                (latest.to || []).concat(latest.cc || []).forEach((p) => {
                    const k = (p.email || '').toLowerCase();
                    if (k && !seen.has(k)) {
                        seen.add(k);
                        cc.push({ email: p.email, name: p.name || '' });
                    }
                });
            }
        }

        const quoteHeader = mode === 'forward'
            ? `<p style="color:#64748b;font-size:12px;">---------- Forwarded message ----------<br>From: ${esc(latest.from_name)} &lt;${esc(latest.from_email)}&gt;<br>Date: ${esc(formatFullDate(latest.email_date))}<br>Subject: ${esc(latest.subject)}</p>`
            : `<p style="color:#64748b;font-size:12px;">On ${esc(formatFullDate(latest.email_date))}, ${esc(latest.from_name || latest.from_email)} wrote:</p>`;

        const quotedBody = `<br>${quoteHeader}<blockquote style="margin:6px 0;padding-left:12px;border-left:2px solid #cbd5e1;color:#475569;">${latest.safe_html || ''}</blockquote>`;

        openCompose({
            mode: mode,
            replyToMessageId: latest.id,
            to: to,
            cc: cc,
            subject: subject,
            bodyHtml: quotedBody,
        });
    }

    // Recipient Chips + Autocomplete
    function renderChips(field) {
        const wrap = $('mbChips' + field.charAt(0).toUpperCase() + field.slice(1));
        if (!wrap) return;
        const list = state.compose[field];
        wrap.innerHTML = list.map((item, i) => `
            <span class="mb-chip">
                <span>${esc(item.name ? `${item.name} <${item.email}>` : item.email)}</span>
                <button type="button" data-field="${field}" data-idx="${i}">&times;</button>
            </span>
        `).join('');
        wrap.querySelectorAll('button').forEach((b) => {
            b.addEventListener('click', () => {
                state.compose[b.dataset.field].splice(parseInt(b.dataset.idx, 10), 1);
                renderChips(b.dataset.field);
                scheduleDraftAutosave();
            });
        });
    }

    function addChip(field, rawEmail, name = '') {
        const email = rawEmail.trim().replace(/[,;]+$/, '');
        if (!email) return false;
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
            showToast(`Invalid email: ${email}`, true);
            return false;
        }
        const exists = state.compose[field].some((x) => x.email.toLowerCase() === email.toLowerCase());
        if (!exists) {
            state.compose[field].push({ email, name });
            renderChips(field);
            scheduleDraftAutosave();
        }
        return true;
    }

    function bindRecipientInput(field, inputId, menuId) {
        const inp = $(inputId);
        const menu = $(menuId);
        let acTimer = null;

        inp.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' || e.key === ',' || e.key === 'Tab') {
                if (inp.value.trim() !== '') {
                    e.preventDefault();
                    if (addChip(field, inp.value)) {
                        inp.value = '';
                        menu.style.display = 'none';
                    }
                }
            } else if (e.key === 'Backspace' && inp.value === '' && state.compose[field].length) {
                state.compose[field].pop();
                renderChips(field);
            }
        });

        inp.addEventListener('blur', () => {
            setTimeout(() => {
                if (inp.value.trim() !== '' && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(inp.value.trim())) {
                    addChip(field, inp.value);
                    inp.value = '';
                }
                menu.style.display = 'none';
            }, 180);
        });

        inp.addEventListener('input', () => {
            clearTimeout(acTimer);
            const q = inp.value.trim();
            if (q.length < 1) { menu.style.display = 'none'; return; }
            acTimer = setTimeout(async () => {
                const res = await apiGet({ action: 'autocomplete_contacts', q });
                const list = (res.ok && res.contacts) ? res.contacts : [];
                if (!list.length) { menu.style.display = 'none'; return; }
                menu.innerHTML = list.map((c) => `
                    <div class="mb-ac-item" data-email="${esc(c.email)}" data-name="${esc(c.name || '')}">
                        <div>
                            <div style="font-weight:600;color:#0f172a;">${esc(c.name || c.email)}</div>
                            <div style="font-size:11.5px;color:#64748b;">${esc(c.email)}</div>
                        </div>
                        <span class="mb-ac-tag">${esc(c.tag || '')}</span>
                    </div>
                `).join('');
                menu.style.display = 'block';
                menu.querySelectorAll('.mb-ac-item').forEach((item) => {
                    item.addEventListener('mousedown', (e) => {
                        e.preventDefault();
                        addChip(field, item.dataset.email, item.dataset.name);
                        inp.value = '';
                        menu.style.display = 'none';
                        inp.focus();
                    });
                });
            }, 180);
        });
    }

    function renderComposeFiles() {
        const wrap = $('mbComposeAtts');
        wrap.innerHTML = state.compose.files.map((f, i) => `
            <span class="mb-chip">
                <i class="fas fa-paperclip" style="font-size:10px;color:#64748b;"></i>
                <span>${esc(f.name)} (${esc(formatBytes(f.size))})</span>
                <button type="button" data-fidx="${i}">&times;</button>
            </span>
        `).join('');
        wrap.querySelectorAll('button').forEach((b) => {
            b.addEventListener('click', () => {
                state.compose.files.splice(parseInt(b.dataset.fidx, 10), 1);
                renderComposeFiles();
            });
        });
    }

    function scheduleDraftAutosave() {
        if (!state.compose.open) return;
        clearTimeout(state.draftTimer);
        state.draftTimer = setTimeout(saveDraftNow, 2500);
    }

    async function saveDraftNow() {
        if (!state.compose.open) return;
        const fromId = parseInt($('mbComposeFrom').value || state.activeAccountId, 10);
        const subj = $('mbComposeSubject').value.trim();
        const body = state.quill ? state.quill.root.innerHTML : '';
        if (!state.compose.to.length && !subj && body.replace(/<[^>]+>/g, '').trim() === '') return;

        const res = await apiPost('save_draft', {
            account_id: fromId,
            draft_id: state.compose.draftId,
            reply_to_message_id: state.compose.replyToMessageId,
            mode: state.compose.mode,
            to: state.compose.to,
            cc: state.compose.cc,
            bcc: state.compose.bcc,
            subject: subj,
            body_html: body,
        });
        if (res.ok) {
            state.compose.draftId = res.draft_id;
            state.draftsCount = res.drafts_count || 0;
            $('mbDraftStatus').textContent = 'Draft saved';
            renderFolders();
        }
    }

    async function sendEmailNow() {
        // Flush any typed but un-chipped recipient
        ['to', 'cc', 'bcc'].forEach((f) => {
            const inp = $('mbInput' + f.charAt(0).toUpperCase() + f.slice(1));
            if (inp && inp.value.trim()) {
                if (addChip(f, inp.value)) inp.value = '';
            }
        });

        if (!state.compose.to.length && !state.compose.cc.length && !state.compose.bcc.length) {
            showToast('Please add at least one recipient.', true);
            $('mbInputTo').focus();
            return;
        }

        const btn = $('mbSendBtn');
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-circle-notch fa-spin"></i> Sending...';

        try {
            const fd = new FormData();
            fd.append('action', 'send_email');
            fd.append('csrf_token', state.csrf);
            fd.append('account_id', $('mbComposeFrom').value || state.activeAccountId);
            fd.append('to', JSON.stringify(state.compose.to));
            fd.append('cc', JSON.stringify(state.compose.cc));
            fd.append('bcc', JSON.stringify(state.compose.bcc));
            fd.append('subject', $('mbComposeSubject').value.trim());
            fd.append('body_html', state.quill ? state.quill.root.innerHTML : '');
            fd.append('draft_id', String(state.compose.draftId || 0));
            fd.append('reply_to_message_id', String(state.compose.replyToMessageId || 0));

            state.compose.files.forEach((file) => fd.append('attachments[]', file, file.name));

            const res = await fetch('mail_api.php?action=send_email', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRF-Token': state.csrf },
                body: fd,
            });
            const data = await res.json();

            if (!data.ok) {
                showToast(data.message || 'Failed to send email.', true);
                return;
            }

            closeCompose();
            if (data.folders) {
                state.folders = data.folders;
                state.draftsCount = data.drafts_count || 0;
                renderFolders();
            }
            showToast('Email sent via Hostinger');
            if (state.view === 'drafts' || (activeFolder() && activeFolder().special_use === 'sent')) {
                loadMessages(1);
            }
        } catch (e) {
            showToast('Network error while sending.', true);
        } finally {
            btn.disabled = false;
            btn.innerHTML = '<i class="far fa-paper-plane"></i> Send';
        }
    }

    function refreshHeaderMailBadge() {
        const badge = document.getElementById('headerMailUnreadBadge');
        if (!badge) return;
        const total = state.accounts.reduce((sum, a) => sum + (a.inbox_unread || 0), 0);
        if (total > 0) {
            badge.textContent = total > 99 ? '99+' : String(total);
            badge.style.display = 'inline-flex';
        } else {
            badge.style.display = 'none';
        }
    }

    // ── Event Binding ─────────────────────────────────────────────────────────
    function bindEvents() {
        // Account switcher
        $('mbAccountSelect').addEventListener('change', async (e) => {
            state.activeAccountId = parseInt(e.target.value, 10);
            state.view = 'folder';
            state.activeFolderId = 0;
            state.selectedIds.clear();
            clearReader();
            renderAccountSwitcher();

            const res = await apiGet({ action: 'list_folders', account_id: state.activeAccountId });
            if (res.ok) {
                state.folders = res.folders || [];
                state.starredCount = res.starred_count || 0;
                state.draftsCount = res.drafts_count || 0;
                state.signatureHtml = res.signature_html || '';
                const inbox = state.folders.find((f) => f.special_use === 'inbox') || state.folders[0];
                state.activeFolderId = inbox ? inbox.id : 0;
                renderFolders();
                loadMessages(1);
            }
        });

        // Compose button
        $('mbComposeBtn').addEventListener('click', () => openCompose());
        $('mbComposeClose').addEventListener('click', () => { saveDraftNow(); closeCompose(); });
        $('mbComposeExpand').addEventListener('click', () => {
            $('mbComposeDock').classList.toggle('expanded');
        });
        $('mbSendBtn').addEventListener('click', sendEmailNow);
        $('mbDiscardBtn').addEventListener('click', async () => {
            if (state.compose.draftId > 0) {
                await apiPost('delete_draft', { draft_id: state.compose.draftId, account_id: state.activeAccountId });
            }
            closeCompose();
            showToast('Draft discarded');
        });

        $('mbAttachBtn').addEventListener('click', () => $('mbFileInput').click());
        $('mbFileInput').addEventListener('change', (e) => {
            const added = Array.from(e.target.files || []);
            const totalSize = state.compose.files.concat(added).reduce((s, f) => s + f.size, 0);
            if (totalSize > 25 * 1024 * 1024) {
                showToast('Total attachments cannot exceed 25 MB (Hostinger limit).', true);
                return;
            }
            state.compose.files = state.compose.files.concat(added);
            renderComposeFiles();
            e.target.value = '';
        });

        $('mbToggleCc').addEventListener('click', () => {
            $('mbRowCc').style.display = 'flex';
            $('mbInputCc').focus();
        });
        $('mbToggleBcc').addEventListener('click', () => {
            $('mbRowBcc').style.display = 'flex';
            $('mbInputBcc').focus();
        });
        $('mbComposeSubject').addEventListener('input', scheduleDraftAutosave);

        bindRecipientInput('to', 'mbInputTo', 'mbAcTo');
        bindRecipientInput('cc', 'mbInputCc', 'mbAcCc');
        bindRecipientInput('bcc', 'mbInputBcc', 'mbAcBcc');

        // Search
        let searchTimer = null;
        $('mbSearchInput').addEventListener('input', (e) => {
            state.search = e.target.value.trim();
            $('mbSearchClear').style.display = state.search ? 'block' : 'none';
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => loadMessages(1), 260);
        });
        $('mbSearchClear').addEventListener('click', () => {
            $('mbSearchInput').value = '';
            state.search = '';
            $('mbSearchClear').style.display = 'none';
            loadMessages(1);
        });

        // Filters
        document.querySelectorAll('.mb-filter-pill').forEach((p) => {
            p.addEventListener('click', () => {
                document.querySelectorAll('.mb-filter-pill').forEach((x) => x.classList.remove('active'));
                p.classList.add('active');
                state.filter = p.dataset.filter;
                loadMessages(1);
            });
        });

        // Sync button
        $('mbSyncBtn').addEventListener('click', () => syncActiveAccount(false));

        // Mobile nav toggle & back
        const railBtn = $('mbMobileRailBtn');
        if (railBtn) railBtn.addEventListener('click', () => $('mbShell').classList.toggle('mobile-rail-open'));
        const backBtn = $('mbMobileBackBtn');
        if (backBtn) backBtn.addEventListener('click', () => $('mbShell').classList.remove('mobile-reading'));

        // Bulk actions
        $('mbBulkRead').addEventListener('click', () => markSeen(Array.from(state.selectedIds), true));
        $('mbBulkUnread').addEventListener('click', () => markSeen(Array.from(state.selectedIds), false));
        $('mbBulkArchive').addEventListener('click', () => moveMessages(Array.from(state.selectedIds), 'archive'));
        $('mbBulkTrash').addEventListener('click', () => {
            const f = activeFolder();
            const ids = Array.from(state.selectedIds);
            if (f && f.special_use === 'trash') deletePermanent(ids);
            else moveMessages(ids, 'trash');
        });

        // Reader toolbar actions
        $('mbBtnReply').addEventListener('click', () => startReply('reply'));
        $('mbBtnReplyAll').addEventListener('click', () => startReply('reply_all'));
        $('mbBtnForward').addEventListener('click', () => startReply('forward'));
        $('mbBtnStar').addEventListener('click', () => {
            const latest = state.activeThread[state.activeThread.length - 1];
            if (latest) toggleStar(latest.id);
        });
        $('mbBtnUnread').addEventListener('click', () => {
            if (state.activeMessageId) markSeen([state.activeMessageId], false);
        });
        $('mbBtnArchive').addEventListener('click', () => {
            if (state.activeMessageId) moveMessages([state.activeMessageId], 'archive');
        });
        $('mbBtnTrash').addEventListener('click', () => {
            if (!state.activeMessageId) return;
            const f = activeFolder();
            if (f && f.special_use === 'trash') deletePermanent([state.activeMessageId]);
            else moveMessages([state.activeMessageId], 'trash');
        });

        // Keyboard shortcuts (when not typing in inputs)
        document.addEventListener('keydown', (e) => {
            const tag = (e.target && e.target.tagName) ? e.target.tagName.toLowerCase() : '';
            const isEditable = tag === 'input' || tag === 'textarea' || tag === 'select' || (e.target && e.target.isContentEditable);
            if (isEditable) return;

            if (e.key === 'c' && !e.ctrlKey && !e.metaKey) {
                e.preventDefault();
                openCompose();
            } else if (e.key === '/') {
                e.preventDefault();
                $('mbSearchInput').focus();
            } else if (e.key === 'r' && state.activeMessageId && !e.ctrlKey && !e.metaKey) {
                e.preventDefault();
                startReply('reply');
            }
        });
    }

    document.addEventListener('DOMContentLoaded', init);
})();
