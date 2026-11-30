<?php
/**
 * admin/mailbox.php
 * Internal Graphicafix Mailbox (Hostinger IMAP/SMTP) — Clean 3-Pane Webmail Workspace
 */

require_once __DIR__ . '/dashboard_header.php';
require_once __DIR__ . '/../core/mail/MailSyncService.php';

if (!MailSyncService::isInternalStaffRole($role)) {
    header('Location: index.php?error=unauthorized');
    exit;
}

ensure_mail_schema($conn);
?>

<link rel="stylesheet" href="<?= BASE_URL ?>assets/css/mailbox.css?v=<?= time() ?>">

<div class="mb-page-wrap">
    <div class="mb-shell" id="mbShell">

        <!-- ── LEFT RAIL: Compose, Mailbox Switcher, Folders ── -->
        <aside class="mb-rail" id="mbRail">
            <button type="button" class="mb-compose-btn" id="mbComposeBtn">
                <i class="fas fa-pen" style="font-size:12px;"></i>
                <span>Compose</span>
                <span class="mb-kbd">C</span>
            </button>

            <div class="mb-account-box">
                <div class="mb-account-label">
                    <span>Mailbox</span>
                    <?php if ($is_super_admin): ?>
                        <a href="mailbox_settings.php" style="color:var(--mb-accent);text-decoration:none;font-size:11px;text-transform:none;letter-spacing:0;">Manage</a>
                    <?php endif; ?>
                </div>
                <select class="mb-account-select" id="mbAccountSelect" aria-label="Select Mailbox">
                    <option value="">Loading...</option>
                </select>
                <div class="mb-account-meta" id="mbAccountMeta"></div>
            </div>

            <nav class="mb-folders" id="mbFoldersList" aria-label="Mail Folders"></nav>

            <div class="mb-rail-footer">
                <div class="mb-sync-status">
                    <span class="mb-sync-dot" id="mbSyncDot"></span>
                    <span id="mbSyncLabel" style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">Ready</span>
                </div>
                <a href="mailbox_settings.php" class="mb-rail-link">
                    <i class="fas fa-sliders-h" style="font-size:12px;"></i>
                    <span><?= $is_super_admin ? 'Mailboxes & Settings' : 'Email Signature' ?></span>
                </a>
            </div>
        </aside>

        <!-- ── MIDDLE PANE: Search, Filters & Message List ── -->
        <section class="mb-list-pane">
            <div class="mb-list-top">
                <div class="mb-search-row">
                    <button type="button" class="mb-icon-btn bordered mb-mobile-back" id="mbMobileRailBtn" title="Folders">
                        <i class="fas fa-bars"></i>
                    </button>
                    <div class="mb-search-box">
                        <i class="fas fa-search"></i>
                        <input type="text" class="mb-search-input" id="mbSearchInput" placeholder="Search mail... (/)" autocomplete="off">
                        <button type="button" class="mb-search-clear" id="mbSearchClear" aria-label="Clear search">&times;</button>
                    </div>
                    <button type="button" class="mb-icon-btn bordered" id="mbSyncBtn" title="Sync with Hostinger">
                        <i class="fas fa-sync-alt" id="mbSyncIcon"></i>
                    </button>
                </div>

                <div class="mb-filter-bar" id="mbFilterBar">
                    <button type="button" class="mb-filter-pill active" data-filter="all">All</button>
                    <button type="button" class="mb-filter-pill" data-filter="unread">Unread</button>
                    <button type="button" class="mb-filter-pill" data-filter="starred">Starred</button>
                    <button type="button" class="mb-filter-pill" data-filter="attachments">Files</button>
                </div>

                <div class="mb-bulk-bar" id="mbBulkBar">
                    <span id="mbBulkCount">0 selected</span>
                    <div class="mb-bulk-actions">
                        <button type="button" class="mb-icon-btn" id="mbBulkRead" title="Mark read"><i class="far fa-envelope-open"></i></button>
                        <button type="button" class="mb-icon-btn" id="mbBulkUnread" title="Mark unread"><i class="far fa-envelope"></i></button>
                        <button type="button" class="mb-icon-btn" id="mbBulkArchive" title="Archive"><i class="fas fa-archive"></i></button>
                        <button type="button" class="mb-icon-btn danger" id="mbBulkTrash" title="Delete"><i class="far fa-trash-alt"></i></button>
                    </div>
                </div>
            </div>

            <div class="mb-list-scroll" id="mbListScroll"></div>
        </section>

        <!-- ── RIGHT PANE: Thread Reader ── -->
        <main class="mb-reader-pane">
            <div class="mb-reader-toolbar" id="mbReaderToolbar" style="display:none;">
                <div class="mb-reader-actions">
                    <button type="button" class="mb-icon-btn bordered mb-mobile-back" id="mbMobileBackBtn" title="Back to list">
                        <i class="fas fa-arrow-left"></i>
                    </button>
                    <button type="button" class="mb-action-chip primary" id="mbBtnReply"><i class="fas fa-reply"></i> Reply</button>
                    <button type="button" class="mb-action-chip" id="mbBtnReplyAll"><i class="fas fa-reply-all"></i> All</button>
                    <button type="button" class="mb-action-chip" id="mbBtnForward"><i class="fas fa-share"></i> Forward</button>
                </div>
                <div class="mb-reader-actions">
                    <button type="button" class="mb-icon-btn" id="mbBtnStar" title="Star"><i class="far fa-star"></i></button>
                    <button type="button" class="mb-icon-btn" id="mbBtnUnread" title="Mark unread"><i class="far fa-envelope"></i></button>
                    <button type="button" class="mb-icon-btn" id="mbBtnArchive" title="Archive"><i class="fas fa-archive"></i></button>
                    <button type="button" class="mb-icon-btn danger" id="mbBtnTrash" title="Move to Trash"><i class="far fa-trash-alt"></i></button>
                </div>
            </div>

            <div class="mb-reader-scroll" id="mbReaderScroll">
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
            </div>
        </main>
    </div>
</div>

<!-- ── FLOATING COMPOSE DRAWER ── -->
<div class="mb-compose-dock" id="mbComposeDock" role="dialog" aria-label="Compose Email">
    <div class="mb-compose-header">
        <span id="mbComposeTitle">New Message</span>
        <div class="mb-compose-header-btns">
            <button type="button" id="mbComposeExpand" title="Expand / Dock"><i class="fas fa-expand-alt"></i></button>
            <button type="button" id="mbComposeClose" title="Save draft & close"><i class="fas fa-times"></i></button>
        </div>
    </div>

    <div class="mb-compose-fields">
        <div class="mb-field-row">
            <span class="mb-field-lbl">From</span>
            <select class="mb-field-select" id="mbComposeFrom"></select>
        </div>

        <div class="mb-field-row">
            <span class="mb-field-lbl">To</span>
            <div class="mb-chip-wrap">
                <span id="mbChipsTo" style="display:contents;"></span>
                <input type="text" class="mb-chip-input" id="mbInputTo" placeholder="recipient@domain.com" autocomplete="off">
            </div>
            <div class="mb-cc-toggles">
                <button type="button" id="mbToggleCc">Cc</button>
                <button type="button" id="mbToggleBcc">Bcc</button>
            </div>
            <div class="mb-ac-menu" id="mbAcTo"></div>
        </div>

        <div class="mb-field-row" id="mbRowCc" style="display:none;">
            <span class="mb-field-lbl">Cc</span>
            <div class="mb-chip-wrap">
                <span id="mbChipsCc" style="display:contents;"></span>
                <input type="text" class="mb-chip-input" id="mbInputCc" placeholder="Add Cc..." autocomplete="off">
            </div>
            <div class="mb-ac-menu" id="mbAcCc"></div>
        </div>

        <div class="mb-field-row" id="mbRowBcc" style="display:none;">
            <span class="mb-field-lbl">Bcc</span>
            <div class="mb-chip-wrap">
                <span id="mbChipsBcc" style="display:contents;"></span>
                <input type="text" class="mb-chip-input" id="mbInputBcc" placeholder="Add Bcc..." autocomplete="off">
            </div>
            <div class="mb-ac-menu" id="mbAcBcc"></div>
        </div>

        <div class="mb-field-row">
            <span class="mb-field-lbl">Subject</span>
            <input type="text" class="mb-field-input" id="mbComposeSubject" placeholder="Subject">
        </div>
    </div>

    <div class="mb-compose-editor-wrap">
        <div id="mbComposeEditor"></div>
    </div>

    <div class="mb-compose-atts" id="mbComposeAtts"></div>

    <div class="mb-compose-footer">
        <div style="display:flex;align-items:center;gap:8px;">
            <button type="button" class="mb-send-btn" id="mbSendBtn">
                <i class="far fa-paper-plane"></i> Send
            </button>
            <button type="button" class="mb-icon-btn bordered" id="mbAttachBtn" title="Attach files (max 25 MB)">
                <i class="fas fa-paperclip"></i>
            </button>
            <input type="file" id="mbFileInput" multiple style="display:none;">
            <span class="mb-draft-status" id="mbDraftStatus"></span>
        </div>
        <button type="button" class="mb-icon-btn danger" id="mbDiscardBtn" title="Discard draft">
            <i class="far fa-trash-alt"></i>
        </button>
    </div>
</div>

<div class="mb-toast" id="mbToast"></div>

<script src="<?= BASE_URL ?>assets/js/mailbox.js?v=<?= time() ?>"></script>
<?php require_once __DIR__ . '/dashboard_footer.php'; ?>
