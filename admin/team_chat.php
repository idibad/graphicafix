<?php
/**
 * admin/team_chat.php
 * Graphicafix Real-Time Team Chat Workspace (3-Pane Enterprise Messaging)
 */

require_once __DIR__ . '/dashboard_header.php';
require_once __DIR__ . '/../core/chat/ChatService.php';

if (!ChatService::isInternalStaffRole($role)) {
    header('Location: index.php?error=unauthorized');
    exit;
}

ensure_chat_schema($conn);
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$initialConvId = isset($_GET['conv']) ? (int)$_GET['conv'] : 0;
$initialMsgId  = isset($_GET['msg']) ? (int)$_GET['msg'] : 0;
?>

<link rel="stylesheet" href="<?= BASE_URL ?>assets/css/team_chat.css?v=<?= time() ?>">

<div class="tc-page-wrap">
    <div class="tc-shell" id="tcShell">

        <!-- ── LEFT RAIL: Presence, Search, Channels & Direct Messages ── -->
        <aside class="tc-sidebar" id="tcSidebar">
            <div class="tc-sidebar-top">
                <div class="tc-brand-row">
                    <div class="tc-brand-title">
                        <span class="tc-brand-icon"><i class="fas fa-comments"></i></span>
                        <div>
                            <div class="tc-brand-heading">Team Chat</div>
                            <div class="tc-conn-pill" id="tcConnStatus">
                                <span class="tc-conn-dot" id="tcConnDot"></span>
                                <span id="tcConnLabel">Connecting…</span>
                            </div>
                        </div>
                    </div>
                    <div class="tc-brand-actions">
                        <button type="button" class="tc-icon-btn" id="tcBtnSound" title="Toggle notification sound">
                            <i class="fas fa-volume-up"></i>
                        </button>
                        <button type="button" class="tc-icon-btn" id="tcBtnNewDmTop" title="New Direct Message / Group">
                            <i class="fas fa-edit"></i>
                        </button>
                    </div>
                </div>

                <!-- Self Presence Selector -->
                <div class="tc-presence-bar">
                    <button type="button" class="tc-presence-trigger" id="tcPresenceTrigger" title="Change availability status">
                        <span class="tc-dot online" id="tcSelfDot"></span>
                        <span id="tcSelfStatusLabel">Online</span>
                        <i class="fas fa-chevron-down" style="font-size:10px;opacity:.6;margin-left:auto;"></i>
                    </button>
                    <div class="tc-presence-menu" id="tcPresenceMenu">
                        <button type="button" data-status="online"><span class="tc-dot online"></span> Online</button>
                        <button type="button" data-status="away"><span class="tc-dot away"></span> Away</button>
                        <button type="button" data-status="busy"><span class="tc-dot busy"></span> Busy / Do Not Disturb</button>
                        <div class="tc-presence-custom">
                            <input type="text" id="tcCustomStatusInput" maxlength="80" placeholder="Set a status note…">
                            <button type="button" id="tcSaveCustomStatus">Save</button>
                        </div>
                    </div>
                </div>

                <!-- Quick Filter / Jump -->
                <div class="tc-search-box">
                    <i class="fas fa-search"></i>
                    <input type="text" id="tcFilterInput" placeholder="Filter channels & people… (Ctrl+K)" autocomplete="off">
                    <button type="button" class="tc-search-clear" id="tcFilterClear" aria-label="Clear filter">&times;</button>
                </div>
            </div>

            <div class="tc-conv-scroll" id="tcConvList">
                <div class="tc-skeleton-wrap">
                    <div class="tc-skeleton-line"></div>
                    <div class="tc-skeleton-line short"></div>
                    <div class="tc-skeleton-line"></div>
                </div>
            </div>
        </aside>

        <!-- ── CENTER PANE: Active Conversation & Composer ── -->
        <main class="tc-main" id="tcMain">
            <div class="tc-drop-overlay" id="tcDropOverlay">
                <div class="tc-drop-box">
                    <i class="fas fa-cloud-upload-alt"></i>
                    <div>Drop files here to attach</div>
                    <small>Images, Video, Audio, PDF, Office, Design (PSD/AI/SVG/Figma), Fonts, ZIP/RAR (max 25 MB each)</small>
                </div>
            </div>

            <!-- Conversation Header -->
            <header class="tc-chat-header" id="tcChatHeader">
                <div class="tc-chat-header-left">
                    <button type="button" class="tc-icon-btn tc-mobile-only" id="tcMobileBackBtn" title="Conversations">
                        <i class="fas fa-arrow-left"></i>
                    </button>
                    <div class="tc-header-avatar" id="tcHeaderAvatar">#</div>
                    <div class="tc-header-meta">
                        <div class="tc-header-title-row">
                            <h2 id="tcHeaderTitle">Select a conversation</h2>
                            <span class="tc-header-badge" id="tcHeaderBadge" style="display:none;"></span>
                        </div>
                        <div class="tc-header-sub" id="tcHeaderSub">Choose a channel or teammate to start chatting</div>
                    </div>
                </div>
                <div class="tc-chat-header-actions" id="tcHeaderActions" style="display:none;">
                    <button type="button" class="tc-icon-btn" id="tcBtnToggleSearch" title="Search messages">
                        <i class="fas fa-search"></i>
                    </button>
                    <button type="button" class="tc-icon-btn" id="tcBtnPinConv" title="Pin conversation">
                        <i class="fas fa-thumbtack"></i>
                    </button>
                    <button type="button" class="tc-icon-btn" id="tcBtnMuteConv" title="Mute / Unmute">
                        <i class="fas fa-bell"></i>
                    </button>
                    <button type="button" class="tc-icon-btn tc-danger-btn" id="tcBtnDeleteConv" title="Delete group / channel" style="display:none;">
                        <i class="far fa-trash-alt"></i>
                    </button>
                    <button type="button" class="tc-icon-btn" id="tcBtnDetails" title="Conversation info, members & files">
                        <i class="fas fa-info-circle"></i>
                    </button>
                </div>
            </header>

            <!-- Collapsible Message Search Bar -->
            <div class="tc-msg-search-bar" id="tcMsgSearchBar" style="display:none;">
                <div class="tc-msg-search-inner">
                    <i class="fas fa-search"></i>
                    <input type="text" id="tcMsgSearchInput" placeholder="Search messages in this chat or across all chats…" autocomplete="off">
                    <select id="tcMsgSearchScope">
                        <option value="current">This chat</option>
                        <option value="all">All chats</option>
                    </select>
                    <button type="button" class="tc-icon-btn" id="tcMsgSearchClose" title="Close search">&times;</button>
                </div>
                <div class="tc-msg-search-results" id="tcMsgSearchResults"></div>
            </div>

            <!-- Message Feed -->
            <div class="tc-messages-wrap" id="tcMessagesWrap">
                <div class="tc-empty-state" id="tcEmptyState">
                    <div class="tc-empty-icon"><i class="far fa-comments"></i></div>
                    <div class="tc-empty-title">Welcome to Graphicafix Team Chat</div>
                    <div class="tc-empty-sub">Real-time channels, direct messages, file sharing, and project discussions.</div>
                </div>
                <div class="tc-top-sentinel" id="tcTopSentinel" aria-hidden="true"></div>
                <div class="tc-older-loader" id="tcOlderLoader" style="display:none;">
                    <span class="tc-spinner" aria-hidden="true"></span>
                    <span id="tcOlderLoaderText">Loading earlier messages…</span>
                </div>
                <div class="tc-messages-list" id="tcMessagesList"></div>
                <button type="button" class="tc-scroll-bottom-btn" id="tcScrollBottomBtn" style="display:none;">
                    <i class="fas fa-arrow-down"></i> New messages
                </button>
            </div>

            <!-- Typing Indicator Strip -->
            <div class="tc-typing-bar" id="tcTypingBar"></div>

            <!-- Composer Area -->
            <div class="tc-composer-wrap" id="tcComposerWrap" style="display:none;">
                <!-- Readonly Banner -->
                <div class="tc-readonly-banner" id="tcReadonlyBanner" style="display:none;">
                    <i class="fas fa-bullhorn"></i> Only admins and managers can post in this announcement channel.
                </div>

                <!-- Active Reply / Edit Banner -->
                <div class="tc-context-banner" id="tcContextBanner" style="display:none;">
                    <div class="tc-context-text">
                        <strong id="tcContextTitle">Replying to</strong>
                        <span id="tcContextSnippet"></span>
                    </div>
                    <button type="button" class="tc-icon-btn" id="tcContextCancel" title="Cancel">&times;</button>
                </div>

                <!-- Staged Attachments Preview -->
                <div class="tc-upload-strip" id="tcUploadStrip" style="display:none;"></div>

                <!-- @Mention Autocomplete Menu -->
                <div class="tc-mention-menu" id="tcMentionMenu" style="display:none;"></div>

                <!-- Quick Emoji Picker -->
                <div class="tc-emoji-popover" id="tcEmojiPopover" style="display:none;"></div>

                <form class="tc-composer" id="tcComposerForm">
                    <input type="file" id="tcFileInput" multiple style="display:none;" accept="image/*,video/mp4,video/webm,video/quicktime,audio/*,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.odt,.ods,.odp,.rtf,.txt,.csv,.md,.json,.xml,.zip,.rar,.7z,.tar,.gz,.svg,.psd,.ai,.eps,.cdr,.indd,.fig,.xd,.sketch,.aep,.prproj,.afdesign,.afphoto,.heic,.heif,.tif,.tiff,.ico,.ttf,.otf,.woff,.woff2">
                    <button type="button" class="tc-composer-btn" id="tcAttachBtn" title="Attach files (or drag & drop / paste image)">
                        <i class="fas fa-paperclip"></i>
                    </button>
                    <button type="button" class="tc-composer-btn" id="tcEmojiBtn" title="Insert emoji">
                        <i class="far fa-smile"></i>
                    </button>
                    <textarea id="tcMessageInput" rows="1" placeholder="Write a message…"></textarea>
                    <button type="submit" class="tc-send-btn" id="tcSendBtn" title="Send">
                        <i class="fas fa-paper-plane"></i>
                    </button>
                </form>
            </div>
        </main>

        <!-- ── RIGHT DRAWER: Channel/DM Info, Members, Pinned, Shared Files ── -->
        <aside class="tc-details" id="tcDetailsDrawer">
            <div class="tc-details-header">
                <span id="tcDetailsTitle">Conversation Info</span>
                <button type="button" class="tc-icon-btn" id="tcCloseDetailsBtn" title="Close">&times;</button>
            </div>

            <div class="tc-details-tabs">
                <button type="button" class="tc-tab-btn active" data-tab="members">Members</button>
                <button type="button" class="tc-tab-btn" data-tab="pinned">Pinned</button>
                <button type="button" class="tc-tab-btn" data-tab="files">Files</button>
            </div>

            <div class="tc-details-body" id="tcDetailsBody">
                <div class="tc-details-empty">Select a conversation to inspect details.</div>
            </div>
        </aside>
    </div>
</div>

<!-- ── MODAL: Create Channel ── -->
<div class="tc-modal-overlay" id="tcModalCreateChannel">
    <div class="tc-modal-card">
        <div class="tc-modal-head">
            <h3><i class="fas fa-hashtag"></i> Create Channel</h3>
            <button type="button" class="tc-modal-close" data-close-modal>&times;</button>
        </div>
        <form id="tcCreateChannelForm" class="tc-modal-body">
            <div class="tc-field">
                <label for="tcNewChName">Channel Name</label>
                <input type="text" id="tcNewChName" required maxlength="80" placeholder="e.g. design-team, marketing, project-alpha">
            </div>
            <div class="tc-field">
                <label for="tcNewChDesc">Topic / Description (optional)</label>
                <input type="text" id="tcNewChDesc" maxlength="240" placeholder="What is this channel about?">
            </div>
            <div class="tc-field">
                <label for="tcNewChProject">Link to Project (optional)</label>
                <select id="tcNewChProject">
                    <option value="">— None (Standard Channel) —</option>
                </select>
            </div>
            <div class="tc-field tc-checkbox-row">
                <label>
                    <input type="checkbox" id="tcNewChPrivate">
                    <span><strong>Private channel</strong> — Only invited members can view and join</span>
                </label>
            </div>
            <?php if (ChatService::canPostInReadonly($role)): ?>
            <div class="tc-field tc-checkbox-row">
                <label>
                    <input type="checkbox" id="tcNewChReadonly">
                    <span><strong>Announcement mode</strong> — Only admins &amp; managers can post</span>
                </label>
            </div>
            <?php endif; ?>
            <div class="tc-field">
                <label>Add Initial Members</label>
                <div class="tc-member-picker" id="tcNewChMembers"></div>
            </div>
            <div class="tc-modal-foot">
                <button type="button" class="tc-btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="tc-btn-primary">Create Channel</button>
            </div>
        </form>
    </div>
</div>

<!-- ── MODAL: New DM / Group Chat ── -->
<div class="tc-modal-overlay" id="tcModalNewDm">
    <div class="tc-modal-card">
        <div class="tc-modal-head">
            <h3><i class="fas fa-user-friends"></i> New Direct Message or Group</h3>
            <button type="button" class="tc-modal-close" data-close-modal>&times;</button>
        </div>
        <div class="tc-modal-body">
            <div class="tc-dm-mode-tabs">
                <button type="button" class="active" data-dm-mode="dm">1-on-1 Direct Message</button>
                <button type="button" data-dm-mode="group">Group Chat</button>
            </div>
            <div class="tc-field" id="tcGroupNameWrap" style="display:none;">
                <label for="tcGroupNameInput">Group Name</label>
                <input type="text" id="tcGroupNameInput" maxlength="100" placeholder="e.g. Q4 Launch Squad">
            </div>
            <div class="tc-field">
                <input type="text" id="tcDmSearchInput" placeholder="Search staff by name, role, or @username…" autocomplete="off">
            </div>
            <div class="tc-member-picker tall" id="tcDmUserList"></div>
            <div class="tc-modal-foot" id="tcGroupSubmitFoot" style="display:none;">
                <button type="button" class="tc-btn-secondary" data-close-modal>Cancel</button>
                <button type="button" class="tc-btn-primary" id="tcCreateGroupBtn">Create Group Chat</button>
            </div>
        </div>
    </div>
</div>

<!-- ── MODAL: Browse Public Channels ── -->
<div class="tc-modal-overlay" id="tcModalBrowseChannels">
    <div class="tc-modal-card">
        <div class="tc-modal-head">
            <h3><i class="fas fa-compass"></i> Browse Public Channels</h3>
            <button type="button" class="tc-modal-close" data-close-modal>&times;</button>
        </div>
        <div class="tc-modal-body">
            <div class="tc-browse-list" id="tcBrowseChannelList"></div>
        </div>
    </div>
</div>

<!-- ── MODAL: Add Members to Current Channel ── -->
<div class="tc-modal-overlay" id="tcModalAddMembers">
    <div class="tc-modal-card">
        <div class="tc-modal-head">
            <h3><i class="fas fa-user-plus"></i> Add Team Members</h3>
            <button type="button" class="tc-modal-close" data-close-modal>&times;</button>
        </div>
        <div class="tc-modal-body">
            <div class="tc-member-picker tall" id="tcAddMembersList"></div>
            <div class="tc-modal-foot">
                <button type="button" class="tc-btn-secondary" data-close-modal>Cancel</button>
                <button type="button" class="tc-btn-primary" id="tcConfirmAddMembersBtn">Add Selected</button>
            </div>
        </div>
    </div>
</div>

<!-- ── MODAL: Message Info (Seen By) ── -->
<div class="tc-modal-overlay" id="tcModalMessageInfo">
    <div class="tc-modal-card tc-msginfo-card">
        <div class="tc-modal-head">
            <h3><i class="fas fa-info-circle"></i> Message Info</h3>
            <button type="button" class="tc-modal-close" data-close-modal>&times;</button>
        </div>
        <div class="tc-modal-body" id="tcMessageInfoBody">
            <div class="tc-details-empty">Loading…</div>
        </div>
    </div>
</div>

<!-- ── MODAL: Image Lightbox ── -->
<div class="tc-modal-overlay tc-lightbox" id="tcLightbox">
    <button type="button" class="tc-lightbox-close" data-close-modal>&times;</button>
    <div class="tc-lightbox-inner">
        <div class="tc-lightbox-stage">
            <img id="tcLightboxImg" src="" alt="Preview">
            <span class="tc-lightbox-spinner" id="tcLightboxSpinner" style="display:none;" aria-hidden="true"></span>
        </div>
        <div class="tc-lightbox-bar">
            <span id="tcLightboxCaption"></span>
            <a id="tcLightboxDownload" href="#" download><i class="fas fa-download"></i> Download</a>
        </div>
    </div>
</div>

<script>
window.GFX_CHAT_BOOT = {
    csrfToken: <?= json_encode($_SESSION['csrf_token']) ?>,
    userId: <?= (int)$user_id ?>,
    initialConvId: <?= $initialConvId ?>,
    initialMsgId: <?= $initialMsgId ?>,
    baseUrl: <?= json_encode(BASE_URL) ?>
};
</script>
<script src="<?= BASE_URL ?>assets/js/team_chat.js?v=<?= time() ?>"></script>

<?php include 'dashboard_footer.php'; ?>
