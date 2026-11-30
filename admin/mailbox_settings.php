<?php
/**
 * admin/mailbox_settings.php
 * Clean Mailbox Settings:
 *  - Super Admin ONLY: Connect, test, assign, and manage Hostinger / Titan mailboxes + System Notification SMTP sender
 *  - All Internal Staff: Edit personal HTML email signature
 */

require_once __DIR__ . '/dashboard_header.php';
require_once __DIR__ . '/../core/mail/MailSyncService.php';

if (!MailSyncService::isInternalStaffRole($role)) {
    header('Location: index.php?error=unauthorized');
    exit;
}

ensure_mail_schema($conn);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

// Load current user's default signature
$sigStmt = $conn->prepare("SELECT signature_html FROM mail_user_signatures WHERE user_id = ? AND account_id = 0 LIMIT 1");
$sigStmt->bind_param('i', $user_id);
$sigStmt->execute();
$sigRow = $sigStmt->get_result()->fetch_assoc();
$sigStmt->close();
$mySignatureHtml = $sigRow['signature_html'] ?? '';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>assets/css/mailbox.css?v=<?= time() ?>">

<div class="mb-settings-wrap">
    <div class="mb-settings-head">
        <div>
            <h1 class="mb-settings-title">Mailbox Settings</h1>
            <p class="mb-settings-sub">
                <?= $is_super_admin
                    ? 'Connect Hostinger mailboxes, assign team permissions, and configure system SMTP.'
                    : 'Customize your personal email signature.' ?>
            </p>
        </div>
        <div style="display:flex;gap:8px;align-items:center;">
            <a href="mailbox.php" class="mb-action-chip" style="text-decoration:none;">
                <i class="fas fa-arrow-left"></i> Back to Inbox
            </a>
            <?php if ($is_super_admin): ?>
                <button type="button" class="mb-action-chip primary" id="btnAddMailbox">
                    <i class="fas fa-plus"></i> Connect Hostinger Mailbox
                </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($is_super_admin): ?>
    <!-- ── SUPER ADMIN: Connected Mailboxes ── -->
    <div class="mb-card">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;">
            <div>
                <h2 class="mb-card-title">Connected Hostinger Mailboxes</h2>
                <p class="mb-card-desc" style="margin-bottom:0;">
                    Only Super Admins can create, edit, or assign mailboxes. Passwords are encrypted with AES-256-GCM.
                </p>
            </div>
        </div>

        <div id="adminAccountsList">
            <div style="padding:24px;text-align:center;color:#94a3b8;font-size:13px;">
                <i class="fas fa-circle-notch fa-spin"></i> Loading mailboxes...
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ── ALL INTERNAL STAFF: Personal Signature ── -->
    <div class="mb-card">
        <h2 class="mb-card-title">My Email Signature</h2>
        <p class="mb-card-desc">Automatically appended when you compose or reply to emails inside the dashboard.</p>

        <div style="border:1px solid var(--mb-border);border-radius:10px;overflow:hidden;margin-bottom:14px;">
            <div id="mySigEditor" style="min-height:110px;background:#fff;"></div>
        </div>

        <div style="display:flex;justify-content:flex-end;">
            <button type="button" class="mb-action-chip primary" id="btnSaveMySig">
                <i class="fas fa-check"></i> Save Signature
            </button>
        </div>
    </div>
</div>

<?php if ($is_super_admin): ?>
<!-- ── SUPER ADMIN MODAL: Connect / Edit Hostinger Mailbox ── -->
<div id="mailboxModalOverlay" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.45);z-index:1100;align-items:center;justify-content:center;padding:18px;overflow-y:auto;">
    <div style="background:#fff;width:100%;max-width:640px;border-radius:14px;border:1px solid var(--mb-border);box-shadow:0 24px 60px rgba(15,23,42,0.2);overflow:hidden;max-height:92vh;display:flex;flex-direction:column;">
        <div style="padding:16px 20px;border-bottom:1px solid var(--mb-border);display:flex;justify-content:space-between;align-items:center;">
            <h3 id="mbModalTitle" style="margin:0;font-size:16px;font-weight:700;color:var(--mb-text);">Connect Hostinger Mailbox</h3>
            <button type="button" id="mbModalClose" class="mb-icon-btn"><i class="fas fa-times"></i></button>
        </div>

        <div style="padding:18px 20px;overflow-y:auto;flex:1;">
            <input type="hidden" id="fAccId" value="0">

            <label style="display:block;font-size:11.5px;font-weight:600;color:var(--mb-text-secondary);margin-bottom:6px;">Hostinger Mail Provider</label>
            <div class="mb-preset-group" id="presetGroup">
                <button type="button" class="mb-preset-btn active" data-preset="hostinger">Hostinger Email</button>
                <button type="button" class="mb-preset-btn" data-preset="titan">Hostinger Titan</button>
                <button type="button" class="mb-preset-btn" data-preset="custom">Custom IMAP/SMTP</button>
            </div>

            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" style="font-size:12px;font-weight:600;">Mailbox Type</label>
                    <select class="form-select form-select-sm" id="fAccType">
                        <option value="personal">Personal (1 Staff Owner)</option>
                        <option value="shared">Shared Team Inbox (Multiple Staff)</option>
                    </select>
                </div>
                <div class="col-md-6" id="fOwnerWrap">
                    <label class="form-label" style="font-size:12px;font-weight:600;">Assigned Staff Owner</label>
                    <select class="form-select form-select-sm" id="fOwnerId"></select>
                </div>

                <div class="col-md-6">
                    <label class="form-label" style="font-size:12px;font-weight:600;">Display / Sender Name</label>
                    <input type="text" class="form-control form-control-sm" id="fDisplayName" placeholder="e.g. Graphicafix Sales">
                </div>
                <div class="col-md-6">
                    <label class="form-label" style="font-size:12px;font-weight:600;">Hostinger Email Address</label>
                    <input type="email" class="form-control form-control-sm" id="fEmail" placeholder="sales@graphicafix.com">
                </div>

                <div class="col-md-6">
                    <label class="form-label" style="font-size:12px;font-weight:600;">Mailbox Password</label>
                    <input type="password" class="form-control form-control-sm" id="fPassword" placeholder="Enter Hostinger password" autocomplete="new-password">
                    <div id="fPassHint" style="font-size:11px;color:#94a3b8;margin-top:3px;display:none;">Leave blank to keep existing encrypted password.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" style="font-size:12px;font-weight:600;">Login Username (usually same as email)</label>
                    <input type="text" class="form-control form-control-sm" id="fUsername" placeholder="Auto-filled from email">
                </div>
            </div>

            <!-- Collapsible Server Settings -->
            <details id="fServerDetails" style="margin-top:14px;padding:10px 12px;background:var(--mb-surface);border:1px solid var(--mb-border);border-radius:9px;">
                <summary style="font-size:12px;font-weight:600;color:var(--mb-text-secondary);cursor:pointer;">
                    Server Settings (<span id="fServerSummary">imap.hostinger.com:993 · smtp.hostinger.com:465</span>)
                </summary>
                <div class="row g-2 mt-2">
                    <div class="col-md-6">
                        <label class="form-label" style="font-size:11.5px;">IMAP Host</label>
                        <input type="text" class="form-control form-control-sm" id="fImapHost" value="imap.hostinger.com">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" style="font-size:11.5px;">IMAP Port</label>
                        <input type="number" class="form-control form-control-sm" id="fImapPort" value="993">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" style="font-size:11.5px;">Security</label>
                        <select class="form-select form-select-sm" id="fImapEnc">
                            <option value="ssl" selected>SSL</option>
                            <option value="tls">STARTTLS</option>
                            <option value="none">None</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" style="font-size:11.5px;">SMTP Host</label>
                        <input type="text" class="form-control form-control-sm" id="fSmtpHost" value="smtp.hostinger.com">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" style="font-size:11.5px;">SMTP Port</label>
                        <input type="number" class="form-control form-control-sm" id="fSmtpPort" value="465">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" style="font-size:11.5px;">Security</label>
                        <select class="form-select form-select-sm" id="fSmtpEnc">
                            <option value="ssl" selected>SSL</option>
                            <option value="tls">STARTTLS</option>
                            <option value="none">None</option>
                        </select>
                    </div>
                </div>
            </details>

            <!-- Toggles -->
            <div style="margin-top:14px;display:flex;flex-direction:column;gap:8px;">
                <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;cursor:pointer;">
                    <input type="checkbox" id="fSystemSender" style="accent-color:var(--mb-accent);">
                    <span><strong>Use for System Notifications</strong> <span style="color:#64748b;">(sends automated task, project &amp; portal emails via this Hostinger SMTP)</span></span>
                </label>
                <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;cursor:pointer;">
                    <input type="checkbox" id="fActive" checked style="accent-color:var(--mb-accent);">
                    <span>Active (sync and display in dashboard)</span>
                </label>
            </div>

            <!-- Shared Access Matrix -->
            <div id="fSharedAccessSection" style="margin-top:16px;">
                <div style="font-size:12px;font-weight:700;color:var(--mb-text);margin-bottom:6px;">
                    Team Access Permissions <span style="font-weight:400;color:#94a3b8;">(optional delegation)</span>
                </div>
                <div style="max-height:190px;overflow-y:auto;border:1px solid var(--mb-border);border-radius:9px;">
                    <table class="mb-perm-table">
                        <thead>
                            <tr>
                                <th>Staff Member</th>
                                <th style="text-align:center;width:62px;">Read</th>
                                <th style="text-align:center;width:62px;">Send</th>
                                <th style="text-align:center;width:62px;">Delete</th>
                            </tr>
                        </thead>
                        <tbody id="fPermBody"></tbody>
                    </table>
                </div>
            </div>

            <div class="mb-test-box" id="fTestResult"></div>
        </div>

        <div style="padding:14px 20px;border-top:1px solid var(--mb-border);background:var(--mb-surface);display:flex;justify-content:space-between;align-items:center;gap:10px;">
            <button type="button" class="mb-action-chip" id="btnTestConn">
                <i class="fas fa-plug"></i> Test IMAP &amp; SMTP
            </button>
            <div style="display:flex;gap:8px;">
                <button type="button" class="mb-action-chip" id="btnCancelModal">Cancel</button>
                <button type="button" class="mb-action-chip primary" id="btnSaveMailbox">
                    <i class="fas fa-check"></i> Save &amp; Sync
                </button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="mb-toast" id="mbToast"></div>

<script>
(function () {
    const CSRF = <?= json_encode($csrf) ?>;
    const IS_SUPER_ADMIN = <?= $is_super_admin ? 'true' : 'false' ?>;
    const MY_SIG_HTML = <?= json_encode($mySignatureHtml) ?>;

    let adminAccounts = [];
    let staffList = [];
    let activePreset = 'hostinger';

    const PRESETS = {
        hostinger: { imap_host: 'imap.hostinger.com', imap_port: 993, imap_enc: 'ssl', smtp_host: 'smtp.hostinger.com', smtp_port: 465, smtp_enc: 'ssl' },
        titan:     { imap_host: 'imap.titan.email',   imap_port: 993, imap_enc: 'ssl', smtp_host: 'smtp.titan.email',   smtp_port: 465, smtp_enc: 'ssl' },
    };

    function esc(s) {
        return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    function showToast(msg, isErr = false) {
        const el = document.getElementById('mbToast');
        el.textContent = msg;
        el.className = 'mb-toast show' + (isErr ? ' error' : '');
        clearTimeout(el._t);
        el._t = setTimeout(() => el.className = 'mb-toast', 3400);
    }

    async function apiPost(action, payload) {
        const res = await fetch('mail_api.php?action=' + encodeURIComponent(action), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
            body: JSON.stringify(payload || {}),
        });
        return res.json();
    }

    // ── Personal Signature Editor ─────────────────────────────────────────────
    const sigQuill = new Quill('#mySigEditor', {
        theme: 'snow',
        placeholder: 'Best regards,\nYour Name — Graphicafix',
        modules: {
            toolbar: [['bold', 'italic', 'underline'], ['link', 'clean']],
        },
    });
    if (MY_SIG_HTML) sigQuill.root.innerHTML = MY_SIG_HTML;

    document.getElementById('btnSaveMySig').addEventListener('click', async () => {
        const btn = document.getElementById('btnSaveMySig');
        btn.disabled = true;
        const r = await apiPost('save_signature', { account_id: 0, signature_html: sigQuill.root.innerHTML });
        btn.disabled = false;
        showToast(r.ok ? 'Signature saved' : (r.message || 'Failed'), !r.ok);
    });

    if (!IS_SUPER_ADMIN) return;

    // ── Super Admin: Load & Render Accounts ───────────────────────────────────
    async function loadAdminAccounts() {
        const res = await fetch('mail_api.php?action=admin_list_accounts', { credentials: 'same-origin' });
        const data = await res.json();
        if (!data.ok) {
            document.getElementById('adminAccountsList').innerHTML = `<div style="color:#dc2626;font-size:13px;">${esc(data.message)}</div>`;
            return;
        }
        adminAccounts = data.accounts || [];
        staffList = data.staff || [];
        renderAdminAccounts();
    }

    function renderAdminAccounts() {
        const wrap = document.getElementById('adminAccountsList');
        if (!adminAccounts.length) {
            wrap.innerHTML = `
                <div style="text-align:center;padding:28px 16px;color:#94a3b8;font-size:13px;">
                    No Hostinger mailboxes connected yet. Click <strong>Connect Hostinger Mailbox</strong> above to add your first one.
                </div>
            `;
            return;
        }

        wrap.innerHTML = adminAccounts.map((a) => {
            const typeBadge = a.account_type === 'shared'
                ? '<span class="mb-pill-type shared">Shared</span>'
                : `<span class="mb-pill-type">Personal${a.owner_name ? ' · ' + esc(a.owner_name) : ''}</span>`;
            const sysBadge = a.is_system_sender ? '<span class="mb-badge-sys"><i class="fas fa-bolt" style="margin-right:3px;"></i>System Sender</span>' : '';
            const statusDot = !a.is_active
                ? '<span style="color:#94a3b8;font-size:11.5px;">Inactive</span>'
                : (a.last_sync_error
                    ? `<span style="color:#dc2626;font-size:11.5px;" title="${esc(a.last_sync_error)}"><i class="fas fa-exclamation-triangle"></i> Sync error</span>`
                    : `<span style="color:#16a34a;font-size:11.5px;"><i class="fas fa-check-circle"></i> ${a.last_sync_at ? 'Synced ' + esc(a.last_sync_at) : 'Ready'}</span>`);
            const accessCount = (a.access_list || []).length;

            return `
                <div class="mb-account-card-row">
                    <div style="min-width:220px;">
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                            <strong style="font-size:14px;color:#0f172a;">${esc(a.email_address)}</strong>
                            ${typeBadge}
                            ${sysBadge}
                        </div>
                        <div style="font-size:12px;color:#64748b;margin-top:3px;">
                            ${esc(a.display_name)} &middot; ${esc(a.imap_host)} &middot; ${accessCount} user${accessCount === 1 ? '' : 's'} assigned &middot; ${a.cached_messages} cached
                        </div>
                        <div style="margin-top:4px;">${statusDot}</div>
                    </div>
                    <div style="display:flex;gap:6px;align-items:center;">
                        <button type="button" class="mb-action-chip js-sync-acc" data-id="${a.id}"><i class="fas fa-sync-alt"></i> Sync</button>
                        <button type="button" class="mb-action-chip js-edit-acc" data-id="${a.id}"><i class="fas fa-pen"></i> Edit</button>
                        <button type="button" class="mb-icon-btn bordered danger js-del-acc" data-id="${a.id}" title="Remove"><i class="far fa-trash-alt"></i></button>
                    </div>
                </div>
            `;
        }).join('');

        wrap.querySelectorAll('.js-edit-acc').forEach((b) => {
            b.addEventListener('click', () => {
                const acc = adminAccounts.find((x) => x.id === parseInt(b.dataset.id, 10));
                if (acc) openModal(acc);
            });
        });

        wrap.querySelectorAll('.js-sync-acc').forEach((b) => {
            b.addEventListener('click', async () => {
                const icon = b.querySelector('i');
                icon.classList.add('fa-spin');
                b.disabled = true;
                const r = await apiPost('sync_account', { account_id: parseInt(b.dataset.id, 10) });
                icon.classList.remove('fa-spin');
                b.disabled = false;
                showToast(r.ok ? `Synced (${(r.sync && r.sync.new_messages) || 0} new)` : ((r.sync && r.sync.message) || r.message || 'Sync failed'), !r.ok);
                loadAdminAccounts();
            });
        });

        wrap.querySelectorAll('.js-del-acc').forEach((b) => {
            b.addEventListener('click', async () => {
                const ok = window.showConfirmDialog
                    ? await window.showConfirmDialog({
                        title: 'Remove Mailbox from Dashboard?',
                        message: 'This disconnects the mailbox and deletes its local cache. Your emails on Hostinger remain untouched.',
                        confirmText: 'Remove',
                        confirmClass: 'danger',
                    })
                    : confirm('Remove this mailbox from the dashboard?');
                if (!ok) return;
                const r = await apiPost('admin_delete_account', { account_id: parseInt(b.dataset.id, 10) });
                showToast(r.message || 'Removed', !r.ok);
                loadAdminAccounts();
            });
        });
    }

    // ── Modal Management ──────────────────────────────────────────────────────
    const overlay = document.getElementById('mailboxModalOverlay');

    function applyPreset(name) {
        activePreset = name;
        document.querySelectorAll('#presetGroup .mb-preset-btn').forEach((b) => {
            b.classList.toggle('active', b.dataset.preset === name);
        });
        if (PRESETS[name]) {
            const p = PRESETS[name];
            document.getElementById('fImapHost').value = p.imap_host;
            document.getElementById('fImapPort').value = p.imap_port;
            document.getElementById('fImapEnc').value = p.imap_enc;
            document.getElementById('fSmtpHost').value = p.smtp_host;
            document.getElementById('fSmtpPort').value = p.smtp_port;
            document.getElementById('fSmtpEnc').value = p.smtp_enc;
        }
        if (name === 'custom') {
            document.getElementById('fServerDetails').open = true;
        }
        updateServerSummary();
    }

    function updateServerSummary() {
        document.getElementById('fServerSummary').textContent =
            `${document.getElementById('fImapHost').value}:${document.getElementById('fImapPort').value} · ${document.getElementById('fSmtpHost').value}:${document.getElementById('fSmtpPort').value}`;
    }

    function renderStaffPickers(acc) {
        const ownerSel = document.getElementById('fOwnerId');
        ownerSel.innerHTML = '<option value="">— Select Owner —</option>' + staffList.map((s) =>
            `<option value="${s.user_id}" ${acc && acc.owner_user_id == s.user_id ? 'selected' : ''}>${esc(s.name)} (${esc(s.role)})</option>`
        ).join('');

        const existingMap = {};
        if (acc && acc.access_list) {
            acc.access_list.forEach((x) => { existingMap[x.user_id] = x; });
        }

        const tbody = document.getElementById('fPermBody');
        tbody.innerHTML = staffList.map((s) => {
            const e = existingMap[s.user_id] || {};
            return `
                <tr data-uid="${s.user_id}">
                    <td><strong>${esc(s.name)}</strong> <span style="color:#94a3b8;font-size:11px;">${esc(s.role)}</span></td>
                    <td style="text-align:center;"><input type="checkbox" class="p-read" ${e.can_read ? 'checked' : ''} style="accent-color:var(--mb-accent);"></td>
                    <td style="text-align:center;"><input type="checkbox" class="p-send" ${e.can_send ? 'checked' : ''} style="accent-color:var(--mb-accent);"></td>
                    <td style="text-align:center;"><input type="checkbox" class="p-del" ${e.can_delete ? 'checked' : ''} style="accent-color:var(--mb-accent);"></td>
                </tr>
            `;
        }).join('');
    }

    function openModal(acc = null) {
        document.getElementById('mbModalTitle').textContent = acc ? 'Edit Mailbox' : 'Connect Hostinger Mailbox';
        document.getElementById('fAccId').value = acc ? acc.id : 0;
        document.getElementById('fAccType').value = acc ? acc.account_type : 'personal';
        document.getElementById('fDisplayName').value = acc ? acc.display_name : '';
        document.getElementById('fEmail').value = acc ? acc.email_address : '';
        document.getElementById('fUsername').value = acc ? acc.username : '';
        document.getElementById('fPassword').value = '';
        document.getElementById('fPassHint').style.display = acc ? 'block' : 'none';
        document.getElementById('fSystemSender').checked = !!(acc && acc.is_system_sender);
        document.getElementById('fActive').checked = acc ? !!acc.is_active : true;

        const testBox = document.getElementById('fTestResult');
        testBox.className = 'mb-test-box';
        testBox.innerHTML = '';

        if (acc) {
            applyPreset(acc.provider_preset || 'hostinger');
            document.getElementById('fImapHost').value = acc.imap_host;
            document.getElementById('fImapPort').value = acc.imap_port;
            document.getElementById('fImapEnc').value = acc.imap_encryption;
            document.getElementById('fSmtpHost').value = acc.smtp_host;
            document.getElementById('fSmtpPort').value = acc.smtp_port;
            document.getElementById('fSmtpEnc').value = acc.smtp_encryption;
            updateServerSummary();
        } else {
            applyPreset('hostinger');
        }

        renderStaffPickers(acc);
        toggleOwnerField();
        overlay.style.display = 'flex';
    }

    function toggleOwnerField() {
        const isPersonal = document.getElementById('fAccType').value === 'personal';
        document.getElementById('fOwnerWrap').style.display = isPersonal ? 'block' : 'none';
    }

    function collectFormPayload() {
        const accessList = [];
        document.querySelectorAll('#fPermBody tr').forEach((tr) => {
            const cr = tr.querySelector('.p-read').checked ? 1 : 0;
            const cs = tr.querySelector('.p-send').checked ? 1 : 0;
            const cd = tr.querySelector('.p-del').checked ? 1 : 0;
            if (cr || cs || cd) {
                accessList.push({ user_id: parseInt(tr.dataset.uid, 10), can_read: cr, can_send: cs, can_delete: cd });
            }
        });
        const email = document.getElementById('fEmail').value.trim();
        return {
            id: parseInt(document.getElementById('fAccId').value, 10) || 0,
            account_id: parseInt(document.getElementById('fAccId').value, 10) || 0,
            provider_preset: activePreset,
            account_type: document.getElementById('fAccType').value,
            owner_user_id: parseInt(document.getElementById('fOwnerId').value, 10) || null,
            display_name: document.getElementById('fDisplayName').value.trim(),
            email_address: email,
            username: document.getElementById('fUsername').value.trim() || email,
            password: document.getElementById('fPassword').value,
            imap_host: document.getElementById('fImapHost').value.trim(),
            imap_port: parseInt(document.getElementById('fImapPort').value, 10) || 993,
            imap_encryption: document.getElementById('fImapEnc').value,
            smtp_host: document.getElementById('fSmtpHost').value.trim(),
            smtp_port: parseInt(document.getElementById('fSmtpPort').value, 10) || 465,
            smtp_encryption: document.getElementById('fSmtpEnc').value,
            is_system_sender: document.getElementById('fSystemSender').checked ? 1 : 0,
            is_active: document.getElementById('fActive').checked ? 1 : 0,
            access_list: accessList,
            sync_now: 1,
        };
    }

    document.getElementById('btnAddMailbox').addEventListener('click', () => openModal(null));
    document.getElementById('mbModalClose').addEventListener('click', () => overlay.style.display = 'none');
    document.getElementById('btnCancelModal').addEventListener('click', () => overlay.style.display = 'none');
    document.getElementById('fAccType').addEventListener('change', toggleOwnerField);

    document.querySelectorAll('#presetGroup .mb-preset-btn').forEach((b) => {
        b.addEventListener('click', () => applyPreset(b.dataset.preset));
    });
    ['fImapHost', 'fImapPort', 'fSmtpHost', 'fSmtpPort'].forEach((id) => {
        document.getElementById(id).addEventListener('input', updateServerSummary);
    });

    document.getElementById('btnTestConn').addEventListener('click', async () => {
        const btn = document.getElementById('btnTestConn');
        const box = document.getElementById('fTestResult');
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-circle-notch fa-spin"></i> Testing...';
        box.className = 'mb-test-box';
        box.innerHTML = '';

        try {
            const r = await apiPost('admin_test_connection', collectFormPayload());
            if (r.imap && r.smtp) {
                box.className = 'mb-test-box ' + (r.ok ? 'ok' : 'fail');
                box.innerHTML = `
                    <div><strong>IMAP:</strong> ${r.imap.ok ? '✓' : '✗'} ${esc(r.imap.message)}</div>
                    <div style="margin-top:3px;"><strong>SMTP:</strong> ${r.smtp.ok ? '✓' : '✗'} ${esc(r.smtp.message)}</div>
                `;
            } else {
                box.className = 'mb-test-box fail';
                box.textContent = r.message || 'Connection test failed.';
            }
        } catch (e) {
            box.className = 'mb-test-box fail';
            box.textContent = 'Network error while testing connection.';
        } finally {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-plug"></i> Test IMAP & SMTP';
        }
    });

    document.getElementById('btnSaveMailbox').addEventListener('click', async () => {
        const btn = document.getElementById('btnSaveMailbox');
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-circle-notch fa-spin"></i> Saving...';
        try {
            const r = await apiPost('admin_save_account', collectFormPayload());
            if (!r.ok) {
                showToast(r.message || 'Could not save mailbox.', true);
                return;
            }
            overlay.style.display = 'none';
            showToast(r.sync && !r.sync.ok ? 'Saved (sync warning: ' + r.sync.message + ')' : 'Mailbox connected & synced!');
            loadAdminAccounts();
        } finally {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-check"></i> Save & Sync';
        }
    });

    loadAdminAccounts();
})();
</script>

<?php require_once __DIR__ . '/dashboard_footer.php'; ?>
