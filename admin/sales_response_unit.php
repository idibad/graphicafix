<?php
include 'dashboard_header.php';

// Auth: Module-based RBAC (Unified Field Visits & Response Unit for Sales & Management)
if (!gfx_can_access_sales_radar($role)) {
    header("Location: index.php?error=unauthorized");
    exit;
}

$user_id_int   = intval($_SESSION['user_id'] ?? 0);
$is_admin_user = in_array($role, ['super_admin', 'superadmin', 'admin', 'manager', 'pm'], true);
?>

<div class="gfx-sales-page">

    <!-- ── Minimal Page Header ── -->
    <header class="gfx-page-head">
        <div class="gfx-head-left">
            <div class="gfx-title-row">
                <h1 class="gfx-h1">Field Visits &amp; Response</h1>
                <button type="button" id="radarStatusBtn" class="gfx-live-pill" onclick="toggleRadarPolling()" title="Toggle live updates">
                    <span class="gfx-live-dot"></span>
                    <span id="radarStatusText">Live</span>
                </button>
            </div>
            <p class="gfx-sub">Capture field visits, follow up on time, and track conversions from one workspace.</p>
        </div>

        <div class="gfx-head-actions">
            <div class="gfx-icon-group" role="group" aria-label="Workspace controls">
                <button type="button" class="gfx-ig-btn" onclick="refreshActiveTab()" title="Refresh">
                    <i class="fas fa-sync-alt" id="refreshIcon"></i>
                </button>
                <button type="button" id="audioMuteBtn" class="gfx-ig-btn" onclick="toggleAudioMute()" title="Alert sound on">
                    <i class="fas fa-volume-up"></i>
                </button>
                <button type="button" id="pushNotifyBtn" class="gfx-ig-btn" onclick="enablePushNotifications()" title="Desktop alerts">
                    <i class="fas fa-bell"></i>
                </button>
            </div>
            <button type="button" class="gfx-btn gfx-btn-outline" onclick="openExportModal()">
                <i class="fas fa-download"></i> <span>Export</span>
            </button>
            <button type="button" class="gfx-btn gfx-btn-primary" onclick="openVisitDrawer('add')">
                <i class="fas fa-plus"></i> <span>Log Visit</span>
            </button>
        </div>
    </header>

    <!-- ── Unified 4-Metric KPI Strip ── -->
    <section class="gfx-kpi-strip" aria-label="Key metrics">
        <button type="button" class="gfx-kpi-cell active" id="kpi_all" onclick="handleKpiClick('all')">
            <div class="gfx-kpi-meta">
                <span class="gfx-kpi-label">Total Visits</span>
                <span class="gfx-kpi-dot dot-slate"></span>
            </div>
            <div class="gfx-kpi-val" id="statTotal">--</div>
            <div class="gfx-kpi-hint">All logged prospects</div>
        </button>

        <button type="button" class="gfx-kpi-cell" id="kpi_overdue" onclick="handleKpiClick('overdue')">
            <div class="gfx-kpi-meta">
                <span class="gfx-kpi-label">Overdue</span>
                <span class="gfx-kpi-dot dot-red"></span>
            </div>
            <div class="gfx-kpi-val val-red" id="statOverdue">--</div>
            <div class="gfx-kpi-hint">Needs immediate action</div>
        </button>

        <button type="button" class="gfx-kpi-cell" id="kpi_due_today" onclick="handleKpiClick('due_today')">
            <div class="gfx-kpi-meta">
                <span class="gfx-kpi-label">Due Today</span>
                <span class="gfx-kpi-dot dot-amber"></span>
            </div>
            <div class="gfx-kpi-val val-amber" id="statDueToday">--</div>
            <div class="gfx-kpi-hint">Scheduled for today</div>
        </button>

        <button type="button" class="gfx-kpi-cell" id="kpi_converted" onclick="handleKpiClick('converted')">
            <div class="gfx-kpi-meta">
                <span class="gfx-kpi-label">Won / Converted</span>
                <span class="gfx-kpi-dot dot-green"></span>
            </div>
            <div class="gfx-kpi-val val-green" id="statConverted">--</div>
            <div class="gfx-kpi-hint">Closed deals</div>
        </button>
    </section>

    <!-- ── Workspace Navigation Bar ── -->
    <div class="gfx-nav-row">
        <nav class="gfx-nav-tabs" aria-label="Workspace sections">
            <button type="button" class="gfx-ntab active" id="tabBtnRadar" onclick="switchUnitTab('radar')">
                <i class="fas fa-stream"></i>
                <span>Visits Queue</span>
                <span class="gfx-ntab-badge" id="radarCountBadge" title="Pending visits">0</span>
            </button>
            <button type="button" class="gfx-ntab" id="tabBtnScheduled" onclick="switchUnitTab('scheduled')">
                <i class="far fa-calendar-check"></i>
                <span>Follow-Up Schedule</span>
                <span class="gfx-ntab-badge badge-alert" id="scheduledAlertBadge" style="display:none;">0</span>
            </button>
            <button type="button" class="gfx-ntab" id="tabBtnReporting" onclick="switchUnitTab('reporting')">
                <i class="fas fa-chart-bar"></i>
                <span>Performance</span>
            </button>
        </nav>

        <div class="gfx-search" id="globalSearchWrap">
            <i class="fas fa-search gfx-search-ico"></i>
            <input type="text" id="searchInput" oninput="handleSearch(this.value)" placeholder="Search company, client, phone...">
            <button type="button" id="searchClearBtn" class="gfx-search-clear" onclick="clearSearch()" style="display:none;" aria-label="Clear search">&times;</button>
        </div>
    </div>

    <!-- ══════════════════════════════════════════════════════════════════════════
         TAB 1: VISITS & RESPONSE QUEUE
         ══════════════════════════════════════════════════════════════════════════ -->
    <div id="tabContentRadar" class="gfx-tab-panel active">
        <div class="gfx-surface">
            <div class="gfx-toolbar">
                <div class="gfx-seg-tabs" id="radarFilterPills">
                    <button type="button" class="gfx-seg active" data-filter="all" onclick="setFilter('all')">All</button>
                    <button type="button" class="gfx-seg" data-filter="pending" onclick="setFilter('pending')">Pending <span class="gfx-seg-cnt" id="pillPendingCnt" style="display:none;">0</span></button>
                    <button type="button" class="gfx-seg" data-filter="in_discussion" onclick="setFilter('in_discussion')">In Discussion</button>
                    <button type="button" class="gfx-seg" data-filter="urgent" onclick="setFilter('urgent')">Urgent <span class="gfx-seg-cnt cnt-red" id="pillUrgentCnt" style="display:none;">0</span></button>
                    <button type="button" class="gfx-seg" data-filter="converted" onclick="setFilter('converted')">Won</button>
                </div>

                <div class="gfx-toolbar-right">
                    <select id="extraFilterSelect" class="gfx-select" onchange="handleExtraFilter(this.value)" title="More filters">
                        <option value="">More filters</option>
                        <option value="overdue">Overdue Follow-Ups</option>
                        <option value="due_today">Due Today</option>
                        <option value="hot">Hot Heat Only</option>
                        <option value="contacted">Contacted</option>
                        <option value="closed">Closed / Archived</option>
                    </select>

                    <?php if ($is_admin_user): ?>
                    <select id="queueRepSelect" class="gfx-select" onchange="handleRepFilter(this.value)" title="Filter by Sales Rep">
                        <option value="0">All Reps</option>
                    </select>
                    <?php endif; ?>

                    <select id="sortSelect" class="gfx-select" onchange="setSort(this.value)" title="Sort order">
                        <option value="urgency">Sort: Urgency</option>
                        <option value="followup_due">Sort: Due Date</option>
                        <option value="newest">Sort: Newest</option>
                        <option value="interest">Sort: Heat</option>
                    </select>
                </div>
            </div>

            <div class="gfx-table-wrap">
                <table class="gfx-table" id="radarTable">
                    <thead>
                        <tr>
                            <th style="width:29%;">Client &amp; Company</th>
                            <th style="width:16%;">Stage &amp; Heat</th>
                            <th style="width:22%;">Next Follow-Up</th>
                            <th style="width:17%;">Services &amp; Window</th>
                            <th style="width:16%; text-align:right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="radarTableBody">
                        <tr>
                            <td colspan="5" class="gfx-state-cell">
                                <div class="gfx-loader"><i class="fas fa-circle-notch fa-spin"></i> Loading visits...</div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="gfx-table-footer">
                <span id="visibleCountText">Showing 0 visits</span>
                <span class="gfx-footer-tip">Click any row to log calls, send WhatsApp templates, or edit details</span>
            </div>
        </div>
    </div>

    <!-- ══════════════════════════════════════════════════════════════════════════
         TAB 2: FOLLOW-UP SCHEDULE
         ══════════════════════════════════════════════════════════════════════════ -->
    <div id="tabContentScheduled" class="gfx-tab-panel">
        <div class="gfx-surface">
            <div class="gfx-toolbar">
                <div class="gfx-seg-tabs" id="schedFilterPills">
                    <button type="button" class="gfx-seg active" data-sched="all" onclick="setScheduledFilter('all', this)">All (<span id="schedCountAll">0</span>)</button>
                    <button type="button" class="gfx-seg" data-sched="overdue" onclick="setScheduledFilter('overdue', this)">Overdue (<span id="schedCountOverdue">0</span>)</button>
                    <button type="button" class="gfx-seg" data-sched="due_today" onclick="setScheduledFilter('due_today', this)">Due Today (<span id="schedCountDue">0</span>)</button>
                    <button type="button" class="gfx-seg" data-sched="upcoming" onclick="setScheduledFilter('upcoming', this)">Upcoming (<span id="schedCountUpcoming">0</span>)</button>
                </div>

                <button type="button" class="gfx-btn gfx-btn-outline gfx-btn-sm" onclick="loadScheduledFollowups(true)">
                    <i class="fas fa-sync-alt"></i> Refresh
                </button>
            </div>

            <div class="gfx-table-wrap">
                <table class="gfx-table" id="scheduledTable">
                    <thead>
                        <tr>
                            <th style="width:28%;">Client &amp; Company</th>
                            <th style="width:22%;">Due Schedule</th>
                            <th style="width:20%;">Last Interaction</th>
                            <th style="width:14%;">Sales Rep</th>
                            <th style="width:16%; text-align:right;">Action</th>
                        </tr>
                    </thead>
                    <tbody id="scheduledTableBody">
                        <tr>
                            <td colspan="5" class="gfx-state-cell">
                                <div class="gfx-loader"><i class="fas fa-circle-notch fa-spin"></i> Loading schedule...</div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- ══════════════════════════════════════════════════════════════════════════
         TAB 3: PERFORMANCE & CONVERSION REPORT
         ══════════════════════════════════════════════════════════════════════════ -->
    <div id="tabContentReporting" class="gfx-tab-panel">

        <!-- Clean Filter Bar -->
        <div class="gfx-surface gfx-report-bar">
            <div class="gfx-seg-tabs" id="reportPresetTabs">
                <button type="button" class="gfx-seg" data-preset="today" onclick="setReportPreset('today', this)">Today</button>
                <button type="button" class="gfx-seg" data-preset="week" onclick="setReportPreset('week', this)">7 Days</button>
                <button type="button" class="gfx-seg active" data-preset="month" onclick="setReportPreset('month', this)">This Month</button>
                <button type="button" class="gfx-seg" data-preset="last_month" onclick="setReportPreset('last_month', this)">Last Month</button>
                <button type="button" class="gfx-seg" data-preset="all" onclick="setReportPreset('all', this)">All Time</button>
                <button type="button" class="gfx-seg" data-preset="custom" onclick="setReportPreset('custom', this)">Custom</button>
            </div>

            <div class="gfx-toolbar-right">
                <div id="customDateRangeWrap" style="display:none; align-items:center; gap:6px;">
                    <input type="date" id="reportStartDate" class="gfx-select">
                    <span style="font-size:12px; color:#94a3b8;">to</span>
                    <input type="date" id="reportEndDate" class="gfx-select">
                    <button type="button" class="gfx-btn gfx-btn-primary gfx-btn-sm" onclick="loadReportingData()">Apply</button>
                </div>

                <?php if ($is_admin_user): ?>
                <select id="reportRepSelect" class="gfx-select" onchange="loadReportingData()">
                    <option value="0">All Reps</option>
                </select>
                <?php else: ?>
                <input type="hidden" id="reportRepSelect" value="<?= $user_id_int ?>">
                <?php endif; ?>

                <button type="button" class="gfx-btn gfx-btn-outline gfx-btn-sm" onclick="exportReportingCSV('visits')">
                    <i class="fas fa-file-excel" style="color:#16a34a !important;"></i> Visits CSV
                </button>
                <button type="button" class="gfx-btn gfx-btn-outline gfx-btn-sm" onclick="exportReportingCSV('followup_history')">
                    <i class="fas fa-history"></i> Follow-Ups CSV
                </button>
            </div>
        </div>

        <!-- Unified 5-Metric Strip -->
        <div class="gfx-report-strip">
            <div class="gfx-rkpi">
                <div class="gfx-kpi-label">Visits Logged</div>
                <div class="gfx-kpi-val" id="repKpiVisits">--</div>
                <div class="gfx-rkpi-sub">In selected range</div>
            </div>
            <div class="gfx-rkpi">
                <div class="gfx-kpi-label">Follow-Ups</div>
                <div class="gfx-kpi-val" style="color:#0284c7;" id="repKpiFollowups">--</div>
                <div class="gfx-rkpi-sub"><span id="repKpiAvgF">0</span> avg / visit</div>
            </div>
            <div class="gfx-rkpi">
                <div class="gfx-kpi-label">Engagement</div>
                <div class="gfx-kpi-val" style="color:#7c3aed;" id="repKpiEngagement">--%</div>
                <div class="gfx-rkpi-sub">Visits followed up</div>
            </div>
            <div class="gfx-rkpi">
                <div class="gfx-kpi-label">Won / Converted</div>
                <div class="gfx-kpi-val val-green" id="repKpiConverted">--</div>
                <div class="gfx-rkpi-sub" style="color:#16a34a;"><span id="repKpiWinRate">0%</span> win rate</div>
            </div>
            <div class="gfx-rkpi">
                <div class="gfx-kpi-label">Overdue</div>
                <div class="gfx-kpi-val val-red" id="repKpiOverdue">--</div>
                <div class="gfx-rkpi-sub">Missed schedule</div>
            </div>
        </div>

        <!-- Leaderboard & Breakdown -->
        <div class="gfx-report-grid">
            <div class="gfx-surface">
                <div class="gfx-card-bar">Sales Rep Leaderboard</div>
                <div class="gfx-table-wrap">
                    <table class="gfx-table" style="min-width:520px;">
                        <thead>
                            <tr>
                                <th>Representative</th>
                                <th style="text-align:center;">Visits</th>
                                <th style="text-align:center;">Follow-Ups</th>
                                <th style="text-align:center;">Won</th>
                                <th style="text-align:center;">Win Rate</th>
                                <th style="text-align:right;">Last Active</th>
                            </tr>
                        </thead>
                        <tbody id="leaderboardTableBody">
                            <tr><td colspan="6" class="gfx-state-cell">Loading leaderboard...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div style="display:flex; flex-direction:column; gap:16px;">
                <div class="gfx-surface" style="padding:18px 20px;">
                    <div class="gfx-section-heading" style="margin-bottom:14px;">Follow-Up Outcomes</div>
                    <div id="outcomeDistributionWrap" style="display:flex; flex-direction:column; gap:12px;">
                        <span style="font-size:12.5px; color:#94a3b8;">Loading...</span>
                    </div>
                </div>

                <div class="gfx-surface" style="padding:18px 20px;">
                    <div class="gfx-section-heading" style="margin-bottom:14px;">Contact Channels</div>
                    <div id="channelDistributionWrap" style="display:flex; flex-direction:column; gap:12px;">
                        <span style="font-size:12.5px; color:#94a3b8;">Loading...</span>
                    </div>
                </div>
            </div>
        </div>
    </div>

</div>

<!-- ══════════════════════════════════════════════════════════════════════════════
     DRAWER 1: UNIFIED CLIENT & RESPONSE WORKSPACE
     ══════════════════════════════════════════════════════════════════════════════ -->
<div id="responseDrawer" class="modal-overlay" onclick="if(event.target===this)closeResponseDrawer()">
    <div class="modal-content">
        <div class="modal-header">
            <div style="display:flex; align-items:center; gap:12px; min-width:0;">
                <div class="gfx-avatar-lg" id="rdAvatar">C</div>
                <div style="min-width:0;">
                    <h4 id="rdCompany" style="white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">Client Workspace</h4>
                    <div id="rdMeta" class="gfx-drawer-sub">Client · Phone · Rep</div>
                </div>
            </div>
            <button type="button" class="modal-close" onclick="closeResponseDrawer()">&times;</button>
        </div>

        <!-- Sticky Quick Contact & Stage Bar -->
        <div class="gfx-ws-quickbar">
            <div class="gfx-ws-actions" id="rdQuickActions"></div>
            <div class="gfx-ws-stage-row">
                <label class="gfx-micro-label">Stage</label>
                <div class="gfx-stage-switcher" id="rdStageSwitcher"></div>
            </div>
        </div>

        <!-- 3 Seamless Drawer Tabs -->
        <div class="gfx-drawer-tabs">
            <button type="button" class="gfx-dtab active" id="dtabLog" onclick="switchDrawerTab('log')">
                <i class="fas fa-phone-volume"></i> Log Follow-Up
            </button>
            <button type="button" class="gfx-dtab" id="dtabTemplates" onclick="switchDrawerTab('templates')">
                <i class="fab fa-whatsapp"></i> Quick Messages
            </button>
            <button type="button" class="gfx-dtab" id="dtabHistory" onclick="switchDrawerTab('history')">
                <i class="fas fa-history"></i> Details &amp; Timeline <span class="gfx-dtab-count" id="rdTouchCount">0</span>
            </button>
        </div>

        <!-- Drawer Body -->
        <div class="modal-body" style="padding:20px 24px !important;">

            <!-- PANEL 1: Fast Follow-Up Logger -->
            <div id="drawerPanelLog" class="gfx-dpanel active">
                <form id="followupForm" onsubmit="submitFollowupRecord(event)">
                    <input type="hidden" name="visit_id" id="fModalVisitId" value="">
                    <input type="hidden" name="status" id="fModalStatus" value="in_discussion">

                    <div class="gfx-field">
                        <label class="gfx-label">Contact Channel</label>
                        <div class="gfx-chip-row" id="channelChipGroup">
                            <label class="gfx-chip active"><input type="radio" name="contact_channel" value="call" checked onchange="syncChipGroup(this)"><i class="fas fa-phone-alt"></i> Call</label>
                            <label class="gfx-chip"><input type="radio" name="contact_channel" value="whatsapp" onchange="syncChipGroup(this)"><i class="fab fa-whatsapp"></i> WhatsApp</label>
                            <label class="gfx-chip"><input type="radio" name="contact_channel" value="meeting" onchange="syncChipGroup(this)"><i class="fas fa-handshake"></i> Meeting</label>
                            <label class="gfx-chip"><input type="radio" name="contact_channel" value="email" onchange="syncChipGroup(this)"><i class="fas fa-envelope"></i> Email</label>
                            <label class="gfx-chip"><input type="radio" name="contact_channel" value="office_visit" onchange="syncChipGroup(this)"><i class="fas fa-building"></i> Office</label>
                        </div>
                    </div>

                    <div class="gfx-field">
                        <label class="gfx-label">Outcome</label>
                        <div class="gfx-outcome-grid" id="outcomeChipGroup">
                            <label class="gfx-chip active"><input type="radio" name="outcome" value="followup_needed" checked onchange="syncOutcomeChip(this)">Follow-Up Needed</label>
                            <label class="gfx-chip"><input type="radio" name="outcome" value="interested" onchange="syncOutcomeChip(this)">Interested / Hot</label>
                            <label class="gfx-chip"><input type="radio" name="outcome" value="proposal_sent" onchange="syncOutcomeChip(this)">Proposal / Quote Sent</label>
                            <label class="gfx-chip"><input type="radio" name="outcome" value="meeting_scheduled" onchange="syncOutcomeChip(this)">Meeting Booked</label>
                            <label class="gfx-chip"><input type="radio" name="outcome" value="callback_requested" onchange="syncOutcomeChip(this)">Callback Requested</label>
                            <label class="gfx-chip"><input type="radio" name="outcome" value="no_answer" onchange="syncOutcomeChip(this)">No Answer</label>
                            <label class="gfx-chip chip-green"><input type="radio" name="outcome" value="converted" onchange="syncOutcomeChip(this)">Won / Converted</label>
                            <label class="gfx-chip chip-muted"><input type="radio" name="outcome" value="not_interested" onchange="syncOutcomeChip(this)">Not Interested</label>
                        </div>
                    </div>

                    <div class="gfx-field">
                        <label class="gfx-label">Discussion Notes <span class="req">*</span></label>
                        <div class="gfx-quick-notes">
                            <button type="button" class="gfx-mini-chip" onclick="appendFollowupNote('Called client and discussed scope of work.')">+ Discussed scope</button>
                            <button type="button" class="gfx-mini-chip" onclick="appendFollowupNote('Shared portfolio & pricing on WhatsApp.')">+ Sent quote</button>
                            <button type="button" class="gfx-mini-chip" onclick="appendFollowupNote('Client will confirm after checking with partner.')">+ Partner review</button>
                            <button type="button" class="gfx-mini-chip" onclick="appendFollowupNote('No answer — sent WhatsApp follow-up.')">+ No answer</button>
                        </div>
                        <textarea name="notes" id="fModalNotes" rows="3" required class="gfx-input" placeholder="Key takeaway, budget, or next commitment..."></textarea>
                    </div>

                    <div class="gfx-field gfx-schedule-box">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                            <label class="gfx-label" style="margin:0;"><i class="far fa-calendar-alt"></i> Next Follow-Up Reminder</label>
                            <button type="button" class="gfx-text-btn" onclick="document.getElementById('fModalNextDate').value=''">Clear</button>
                        </div>
                        <div class="gfx-quick-notes">
                            <button type="button" class="gfx-mini-chip" onclick="setNextDatePreset('fModalNextDate','today_pm')">Today 5 PM</button>
                            <button type="button" class="gfx-mini-chip" onclick="setNextDatePreset('fModalNextDate','tomorrow_am')">Tomorrow 11 AM</button>
                            <button type="button" class="gfx-mini-chip" onclick="setNextDatePreset('fModalNextDate','tomorrow_pm')">Tomorrow 4 PM</button>
                            <button type="button" class="gfx-mini-chip" onclick="setNextDatePreset('fModalNextDate','in_2_days')">In 2 Days</button>
                            <button type="button" class="gfx-mini-chip" onclick="setNextDatePreset('fModalNextDate','next_week')">Next Monday</button>
                        </div>
                        <input type="datetime-local" name="next_followup_date" id="fModalNextDate" class="gfx-input">
                    </div>

                    <button type="submit" class="gfx-btn gfx-btn-primary" id="fModalSubmitBtn" style="width:100%; justify-content:center; padding:11px 18px; margin-top:6px;">
                        <i class="fas fa-check"></i> <span>Save Follow-Up</span>
                    </button>
                </form>
            </div>

            <!-- PANEL 2: Personalized WhatsApp Templates -->
            <div id="drawerPanelTemplates" class="gfx-dpanel">
                <div id="rdTemplatesList"></div>
            </div>

            <!-- PANEL 3: Visit Details + Full Timeline -->
            <div id="drawerPanelHistory" class="gfx-dpanel">
                <div id="rdDetailsCard" class="gfx-info-card"></div>
                <div class="gfx-section-heading" style="margin-top:20px;">Interaction Timeline</div>
                <div id="rdTimelineBody">
                    <div class="gfx-loader"><i class="fas fa-circle-notch fa-spin"></i> Loading history...</div>
                </div>
            </div>

        </div>
    </div>
</div>

<!-- ══════════════════════════════════════════════════════════════════════════════
     DRAWER 2: LOG / EDIT FIELD VISIT
     ══════════════════════════════════════════════════════════════════════════════ -->
<div id="visitModal" class="modal-overlay" onclick="if(event.target===this)closeVisitDrawer()">
    <div class="modal-content">
        <div class="modal-header">
            <div style="display:flex; align-items:center; gap:12px;">
                <div class="modal-header-icon"><i class="fas fa-street-view"></i></div>
                <div>
                    <h4 id="visitModalTitle">Log Client Visit</h4>
                    <div class="gfx-drawer-sub">Quick field capture — takes less than 20 seconds</div>
                </div>
            </div>
            <button type="button" class="modal-close" onclick="closeVisitDrawer()">&times;</button>
        </div>

        <form id="visitForm" onsubmit="submitVisitForm(event)">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="visit_id" id="f_visit_id" value="">
            <input type="hidden" name="quick_remark" id="f_quick_remark" value="">

            <div class="modal-body" style="padding:20px 24px !important;">

                <!-- Step 1: Client Info -->
                <div class="gfx-form-block">
                    <div class="gfx-block-title"><span class="gfx-step-num">1</span> Client &amp; Business</div>
                    <div class="gfx-grid-2">
                        <div class="gfx-field">
                            <label class="gfx-label">Company / Brand <span class="req">*</span></label>
                            <input type="text" name="company_name" id="f_company_name" required class="gfx-input" placeholder="e.g. Acme Logistics">
                        </div>
                        <div class="gfx-field">
                            <label class="gfx-label">Contact Person <span class="req">*</span></label>
                            <input type="text" name="client_name" id="f_client_name" required class="gfx-input" placeholder="e.g. Ali Raza">
                        </div>
                    </div>
                    <div class="gfx-grid-2">
                        <div class="gfx-field" style="margin-bottom:0;">
                            <label class="gfx-label">Phone Number <span class="req">*</span></label>
                            <input type="tel" name="phone" id="f_phone" required class="gfx-input" placeholder="0300 1234567">
                        </div>
                        <div class="gfx-field" style="margin-bottom:0;">
                            <div style="display:flex; justify-content:space-between; align-items:center;">
                                <label class="gfx-label">WhatsApp <span class="gfx-opt">(optional)</span></label>
                                <button type="button" class="gfx-text-btn" style="color:#16a34a;" onclick="copyPhoneToWa()">Same as phone</button>
                            </div>
                            <input type="tel" name="whatsapp" id="f_whatsapp" class="gfx-input" placeholder="Leave blank if same">
                        </div>
                    </div>
                </div>

                <!-- Step 2: Prospect Heat & Timing -->
                <div class="gfx-form-block">
                    <div class="gfx-block-title"><span class="gfx-step-num">2</span> Priority &amp; Best Time to Call</div>
                    <div class="gfx-heat-grid">
                        <label class="gfx-heat-card heat-hot" id="chip_hot">
                            <input type="radio" name="interest_level" value="hot" onchange="setInterestUI('hot')">
                            <span class="heat-dot dot-red"></span>
                            <strong>Hot</strong>
                            <small>Ready to buy</small>
                        </label>
                        <label class="gfx-heat-card heat-warm active" id="chip_warm">
                            <input type="radio" name="interest_level" value="warm" checked onchange="setInterestUI('warm')">
                            <span class="heat-dot dot-amber"></span>
                            <strong>Warm</strong>
                            <small>Interested</small>
                        </label>
                        <label class="gfx-heat-card heat-cold" id="chip_cold">
                            <input type="radio" name="interest_level" value="cold" onchange="setInterestUI('cold')">
                            <span class="heat-dot dot-slate"></span>
                            <strong>Cold</strong>
                            <small>Exploring</small>
                        </label>
                    </div>

                    <label class="gfx-urgent-bar">
                        <input type="checkbox" name="is_urgent" id="f_is_urgent" value="1">
                        <div>
                            <strong>Flag as Urgent Priority</strong>
                            <span>Highlights at the top and alerts the team immediately</span>
                        </div>
                    </label>

                    <div class="gfx-field" style="margin-top:14px;">
                        <label class="gfx-label">When is the client free to talk? <span class="req">*</span></label>
                        <div class="gfx-quick-notes">
                            <button type="button" class="gfx-mini-chip" onclick="setAvailPreset('Call right now / Today')">Right Now</button>
                            <button type="button" class="gfx-mini-chip" onclick="setAvailPreset('Today Evening (5 PM - 8 PM)')">Today Evening</button>
                            <button type="button" class="gfx-mini-chip" onclick="setAvailPreset('Tomorrow Morning (10 AM - 1 PM)')">Tomorrow AM</button>
                            <button type="button" class="gfx-mini-chip" onclick="setAvailPreset('Tomorrow Afternoon (2 PM - 5 PM)')">Tomorrow PM</button>
                            <button type="button" class="gfx-mini-chip" onclick="setAvailPreset('Next Week')">Next Week</button>
                        </div>
                        <input type="text" name="contact_availability" id="f_contact_availability" required class="gfx-input" placeholder="e.g. Tomorrow afternoon around 3 PM">
                    </div>

                    <div class="gfx-field" style="margin-bottom:0;">
                        <div style="display:flex; justify-content:space-between; align-items:center;">
                            <label class="gfx-label">Schedule First Follow-Up <span class="gfx-opt">(optional)</span></label>
                            <button type="button" class="gfx-text-btn" onclick="document.getElementById('f_next_followup_date').value=''">Clear</button>
                        </div>
                        <div class="gfx-quick-notes">
                            <button type="button" class="gfx-mini-chip" onclick="setNextDatePreset('f_next_followup_date','tomorrow_am')">Tomorrow 11 AM</button>
                            <button type="button" class="gfx-mini-chip" onclick="setNextDatePreset('f_next_followup_date','tomorrow_pm')">Tomorrow 4 PM</button>
                            <button type="button" class="gfx-mini-chip" onclick="setNextDatePreset('f_next_followup_date','in_2_days')">In 2 Days</button>
                        </div>
                        <input type="datetime-local" name="next_followup_date" id="f_next_followup_date" class="gfx-input">
                    </div>
                </div>

                <!-- Step 3: Services & Remarks -->
                <div class="gfx-form-block">
                    <div class="gfx-block-title"><span class="gfx-step-num">3</span> Services &amp; Notes</div>
                    <div class="gfx-cat-list">
                        <div class="gfx-cat-item">
                            <label class="gfx-cat-toggle">
                                <input type="checkbox" name="categories[]" value="Website" onchange="toggleSub('sub_web', this.checked)">
                                <span>Website Development</span>
                            </label>
                            <div id="sub_web" class="gfx-sub-pills" style="display:none;">
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="Website: E-commerce Store"><span>E-commerce</span></label>
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="Website: Corporate / Portfolio"><span>Corporate</span></label>
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="Website: Custom Web App"><span>Web App</span></label>
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="Website: Redesign & Revamp"><span>Redesign</span></label>
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="Website: Maintenance & Speed"><span>Maintenance</span></label>
                            </div>
                        </div>

                        <div class="gfx-cat-item">
                            <label class="gfx-cat-toggle">
                                <input type="checkbox" name="categories[]" value="Printing" onchange="toggleSub('sub_print', this.checked)">
                                <span>Printing &amp; Packaging</span>
                            </label>
                            <div id="sub_print" class="gfx-sub-pills" style="display:none;">
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="Printing: Business Cards"><span>Business Cards</span></label>
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="Printing: Letterheads & Stationery"><span>Stationery</span></label>
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="Printing: Flyers & Brochures"><span>Flyers / Brochures</span></label>
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="Printing: Packaging Boxes"><span>Packaging</span></label>
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="Printing: Banners & Signboards"><span>Banners / Signs</span></label>
                            </div>
                        </div>

                        <div class="gfx-cat-item">
                            <label class="gfx-cat-toggle">
                                <input type="checkbox" name="categories[]" value="Design" onchange="toggleSub('sub_design', this.checked)">
                                <span>Design &amp; Branding</span>
                            </label>
                            <div id="sub_design" class="gfx-sub-pills" style="display:none;">
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="Design: Logo & Brand Identity"><span>Logo &amp; Brand</span></label>
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="Design: UI/UX App Design"><span>UI/UX Design</span></label>
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="Design: Social Media Graphics"><span>Social Posts</span></label>
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="Design: Catalogs & Company Profile"><span>Company Profile</span></label>
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="Design: Packaging Artworks"><span>Packaging Art</span></label>
                            </div>
                        </div>

                        <div class="gfx-cat-item">
                            <label class="gfx-cat-toggle">
                                <input type="checkbox" name="categories[]" value="Social Media Marketing" onchange="toggleSub('sub_smm', this.checked)">
                                <span>Paid Ads (SMM / PPC)</span>
                            </label>
                            <div id="sub_smm" class="gfx-sub-pills" style="display:none;">
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="SMM: Meta Ads (FB & IG)"><span>Meta Ads</span></label>
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="SMM: Google Ads PPC"><span>Google Ads</span></label>
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="SMM: TikTok Ads"><span>TikTok Ads</span></label>
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="SMM: Lead Generation Campaigns"><span>Lead Gen</span></label>
                            </div>
                        </div>

                        <div class="gfx-cat-item">
                            <label class="gfx-cat-toggle">
                                <input type="checkbox" name="categories[]" value="Managing Social Media" onchange="toggleSub('sub_manage', this.checked)">
                                <span>Social Media Management</span>
                            </label>
                            <div id="sub_manage" class="gfx-sub-pills" style="display:none;">
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="Management: Monthly Content Creation"><span>Content Creation</span></label>
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="Management: Daily Scheduling"><span>Scheduling</span></label>
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="Management: Community & DM Handling"><span>Inbox / DMs</span></label>
                                <label class="gfx-sub-pill"><input type="checkbox" name="subcategories[]" value="Management: Reels & Video Editing"><span>Reels &amp; Video</span></label>
                            </div>
                        </div>
                    </div>

                    <div class="gfx-field" style="margin-top:14px; margin-bottom:0;">
                        <label class="gfx-label">Remarks</label>
                        <div class="gfx-quick-notes">
                            <button type="button" class="gfx-mini-chip" onclick="addRemark('Contact owner directly')">+ Contact owner</button>
                            <button type="button" class="gfx-mini-chip" onclick="addRemark('Requested formal quotation')">+ Wants quote</button>
                            <button type="button" class="gfx-mini-chip" onclick="addRemark('Ready to close / High intent')">+ Ready to close</button>
                            <button type="button" class="gfx-mini-chip" onclick="addRemark('Budget sensitive')">+ Budget sensitive</button>
                        </div>
                        <textarea name="remarks" id="f_remarks" rows="3" class="gfx-input" placeholder="Key requirements, budget, or observations from your visit..."></textarea>
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="gfx-btn gfx-btn-outline" onclick="closeVisitDrawer()">Cancel</button>
                <button type="submit" class="gfx-btn gfx-btn-primary" id="submitBtn">
                    <i class="fas fa-check"></i> <span>Save Visit</span>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ══════════════════════════════════════════════════════════════════════════════
     DRAWER 3: EXPORT SPREADSHEET
     ══════════════════════════════════════════════════════════════════════════════ -->
<div id="exportModal" class="modal-overlay" onclick="if(event.target===this)closeExportModal()">
    <div class="modal-content modal-sm">
        <div class="modal-header">
            <div style="display:flex; align-items:center; gap:12px;">
                <div class="modal-header-icon"><i class="fas fa-file-excel"></i></div>
                <div>
                    <h4>Export Spreadsheet</h4>
                    <div class="gfx-drawer-sub">Download formatted Excel / CSV sheet</div>
                </div>
            </div>
            <button type="button" class="modal-close" onclick="closeExportModal()">&times;</button>
        </div>

        <form id="exportForm" onsubmit="executeExport(event)">
            <div class="modal-body" style="padding:20px 24px !important;">
                <div class="gfx-field">
                    <label class="gfx-label">Report Type</label>
                    <div class="gfx-chip-row">
                        <label class="gfx-chip active" style="flex:1; justify-content:center;"><input type="radio" name="export_type" value="visits" checked onchange="syncChipGroup(this)">Master Visits</label>
                        <label class="gfx-chip" style="flex:1; justify-content:center;"><input type="radio" name="export_type" value="followup_history" onchange="syncChipGroup(this)">Follow-Ups Log</label>
                    </div>
                </div>

                <?php if ($is_admin_user): ?>
                <div class="gfx-field">
                    <label class="gfx-label">Sales Representative</label>
                    <select id="exportRepSelect" class="gfx-input">
                        <option value="0">All Representatives</option>
                    </select>
                </div>
                <?php else: ?>
                <input type="hidden" id="exportRepSelect" value="<?= $user_id_int ?>">
                <?php endif; ?>

                <div class="gfx-field">
                    <label class="gfx-label">Date Range</label>
                    <div class="gfx-quick-notes" id="exportPresetGroup">
                        <button type="button" class="gfx-mini-chip active" onclick="setExportDatePreset('all', this)">All Time</button>
                        <button type="button" class="gfx-mini-chip" onclick="setExportDatePreset('today', this)">Today</button>
                        <button type="button" class="gfx-mini-chip" onclick="setExportDatePreset('week', this)">Last 7 Days</button>
                        <button type="button" class="gfx-mini-chip" onclick="setExportDatePreset('month', this)">This Month</button>
                    </div>
                </div>

                <div class="gfx-grid-2">
                    <div class="gfx-field" style="margin-bottom:0;">
                        <label class="gfx-label">From</label>
                        <input type="date" id="exportStartDate" class="gfx-input">
                    </div>
                    <div class="gfx-field" style="margin-bottom:0;">
                        <label class="gfx-label">To</label>
                        <input type="date" id="exportEndDate" class="gfx-input">
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="gfx-btn gfx-btn-outline" onclick="closeExportModal()">Cancel</button>
                <button type="submit" class="gfx-btn gfx-btn-primary">
                    <i class="fas fa-download"></i> <span>Download CSV</span>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Toast Host -->
<div id="gfxToastHost" class="gfx-toast-host"></div>

<style>
/* ══════════════════════════════════════════════════════════════════════════════
   CLEAN MINIMAL CRM WORKSPACE — FIELD VISITS & RESPONSE UNIT
   ══════════════════════════════════════════════════════════════════════════════ */
.gfx-sales-page {
    padding: 68px 8px 48px;
    max-width: 1380px;
    margin: 0 auto;
    color: #0f172a;
    -webkit-font-smoothing: antialiased;
}

/* Override dashboard.css global icon color inside colored/semantic controls */
.gfx-sales-page .gfx-btn-primary i,
.gfx-sales-page .gfx-wa-icon-btn i,
.gfx-sales-page .gfx-wa-pill-btn i,
.gfx-sales-page .gfx-chip.active i,
.gfx-sales-page .gfx-seg.active i,
.gfx-sales-page .gfx-ntab i,
.gfx-sales-page .gfx-pill i,
.gfx-sales-page .gfx-toast i,
.gfx-sales-page .gfx-ig-btn i,
.gfx-sales-page .gfx-icon-act i,
.modal-overlay .gfx-btn-primary i,
.modal-overlay .gfx-wa-pill-btn i,
.modal-overlay .gfx-chip.active i,
.modal-overlay .gfx-stage-btn.active i,
.modal-overlay .gfx-dtab i {
    color: inherit !important;
}

/* Keep Export Drawer compact (overrides dashboard.css #exportModal 820px rule) */
#exportModal .modal-content.modal-sm {
    max-width: 460px !important;
}

/* ── Header ── */
.gfx-page-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-end;
    gap: 16px;
    flex-wrap: wrap;
    margin-bottom: 22px;
}
.gfx-title-row {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
}
.gfx-h1 {
    margin: 0;
    font-size: 22px;
    font-weight: 800;
    color: #0f172a;
    letter-spacing: -0.025em;
    line-height: 1.2;
}
.gfx-sub {
    margin: 5px 0 0;
    font-size: 13.5px;
    color: #64748b;
    font-weight: 400;
}
.gfx-head-actions {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}

/* Compact Utility Icon Group */
.gfx-icon-group {
    display: inline-flex;
    align-items: center;
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    overflow: hidden;
    box-shadow: 0 1px 2px rgba(15, 23, 42, 0.03);
}
.gfx-ig-btn {
    width: 36px;
    height: 36px;
    border: none;
    border-right: 1px solid #f1f5f9;
    background: transparent;
    color: #64748b;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 13px;
    cursor: pointer;
    transition: background 0.14s ease, color 0.14s ease;
}
.gfx-ig-btn:last-child { border-right: none; }
.gfx-ig-btn:hover { background: #f8fafc; color: #0f172a; }

/* Live Status Pill */
.gfx-live-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 3px 10px;
    border-radius: 999px;
    border: 1px solid #d1fae5;
    background: #ecfdf5;
    color: #047857;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.02em;
    cursor: pointer;
    font-family: inherit;
    transition: all 0.15s ease;
}
.gfx-live-pill:hover { background: #d1fae5; }
.gfx-live-pill.paused {
    border-color: #fde68a;
    background: #fffbeb;
    color: #b45309;
}
.gfx-live-dot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: #10b981;
    animation: livePulse 2s infinite;
}
.gfx-live-pill.paused .gfx-live-dot { background: #d97706; animation: none; }
@keyframes livePulse {
    0%, 100% { opacity: 1; }
    50% { opacity: 0.35; }
}

/* Clean Buttons */
.gfx-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    height: 36px;
    padding: 0 14px;
    border-radius: 10px;
    font-size: 13px;
    font-weight: 600;
    font-family: inherit;
    cursor: pointer;
    border: 1px solid transparent;
    transition: all 0.15s ease;
    text-decoration: none !important;
    white-space: nowrap;
}
.gfx-btn-primary {
    background: #024442;
    color: #ffffff !important;
    border-color: #024442;
    box-shadow: 0 1px 2px rgba(2, 68, 66, 0.2);
}
.gfx-btn-primary:hover {
    background: #035a57;
    box-shadow: 0 4px 10px rgba(2, 68, 66, 0.22);
}
.gfx-btn-outline {
    background: #ffffff;
    color: #334155 !important;
    border-color: #e2e8f0;
    box-shadow: 0 1px 2px rgba(15, 23, 42, 0.03);
}
.gfx-btn-outline:hover {
    background: #f8fafc;
    border-color: #cbd5e1;
    color: #0f172a !important;
}
.gfx-btn-ghost {
    background: transparent;
    color: #64748b !important;
    border-color: transparent;
    padding: 0 10px;
}
.gfx-btn-ghost:hover { background: #f1f5f9; color: #0f172a !important; }
.gfx-btn-sm { height: 31px; padding: 0 11px; font-size: 12px; border-radius: 8px; }

/* ── Unified 4-Metric KPI Strip ── */
.gfx-kpi-strip {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    background: #ffffff;
    border: 1px solid #e5e7eb;
    border-radius: 14px;
    overflow: hidden;
    margin-bottom: 22px;
    box-shadow: 0 1px 3px rgba(15, 23, 42, 0.03);
}
.gfx-kpi-cell {
    position: relative;
    background: #ffffff;
    border: none;
    border-right: 1px solid #f1f5f9;
    padding: 16px 20px;
    text-align: left;
    cursor: pointer;
    font-family: inherit;
    transition: background 0.15s ease;
}
.gfx-kpi-cell:last-child { border-right: none; }
.gfx-kpi-cell:hover { background: #f8fafc; }
.gfx-kpi-cell.active { background: #f5faf9; }
.gfx-kpi-cell.active::after {
    content: '';
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    height: 2.5px;
    background: #024442;
}
.gfx-kpi-meta {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 6px;
}
.gfx-kpi-label {
    font-size: 11.5px;
    font-weight: 700;
    color: #64748b;
    text-transform: uppercase;
    letter-spacing: 0.045em;
}
.gfx-kpi-dot { width: 7px; height: 7px; border-radius: 50%; }
.dot-slate { background: #94a3b8; }
.dot-red   { background: #ef4444; }
.dot-amber { background: #f59e0b; }
.dot-green { background: #10b981; }
.gfx-kpi-val {
    font-size: 26px;
    font-weight: 800;
    color: #0f172a;
    line-height: 1.15;
    font-variant-numeric: tabular-nums;
}
.gfx-kpi-hint {
    font-size: 11.5px;
    color: #94a3b8;
    margin-top: 3px;
    font-weight: 500;
}
.val-red   { color: #dc2626; }
.val-amber { color: #d97706; }
.val-green { color: #059669; }

/* ── Navigation Row (Tabs + Search on One Line) ── */
.gfx-nav-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 14px;
    flex-wrap: wrap;
    border-bottom: 1px solid #e5e7eb;
    margin-bottom: 16px;
    padding-bottom: 0;
}
.gfx-nav-tabs {
    display: flex;
    gap: 4px;
    overflow-x: auto;
    margin-bottom: -1px;
}
.gfx-ntab {
    background: none;
    border: none;
    border-bottom: 2px solid transparent;
    padding: 10px 14px;
    font-size: 13.5px;
    font-weight: 600;
    color: #64748b;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 7px;
    white-space: nowrap;
    font-family: inherit;
    transition: color 0.15s ease, border-color 0.15s ease;
}
.gfx-ntab:hover { color: #0f172a; }
.gfx-ntab.active {
    color: #024442;
    font-weight: 700;
    border-bottom-color: #024442;
}
.gfx-ntab-badge {
    background: #f1f5f9;
    color: #475569;
    font-size: 11px;
    font-weight: 700;
    padding: 1px 7px;
    border-radius: 999px;
    font-variant-numeric: tabular-nums;
}
.gfx-ntab.active .gfx-ntab-badge {
    background: #e6f2f1;
    color: #024442;
}
.gfx-ntab-badge.badge-alert {
    background: #fee2e2;
    color: #dc2626;
}
.gfx-tab-panel { display: none; }
.gfx-tab-panel.active { display: block; }

/* Global Search Input in Nav Row */
.gfx-search {
    position: relative;
    width: 260px;
    margin-bottom: 8px;
}
.gfx-search-ico {
    position: absolute;
    left: 11px;
    top: 50%;
    transform: translateY(-50%);
    font-size: 12px;
    color: #94a3b8 !important;
    pointer-events: none;
}
.gfx-search input {
    width: 100%;
    height: 34px;
    padding: 0 28px 0 32px;
    border: 1px solid #e2e8f0;
    border-radius: 9px;
    background: #ffffff;
    font-size: 12.5px;
    color: #0f172a;
    font-family: inherit;
    outline: none;
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
}
.gfx-search input:focus {
    border-color: #024442;
    box-shadow: 0 0 0 3px rgba(2, 68, 66, 0.08);
}
.gfx-search-clear {
    position: absolute;
    right: 6px;
    top: 50%;
    transform: translateY(-50%);
    background: none;
    border: none;
    color: #94a3b8;
    font-size: 15px;
    cursor: pointer;
    padding: 0 4px;
}

/* ── Main Surface & Single-Line Toolbar ── */
.gfx-surface {
    background: #ffffff;
    border: 1px solid #e5e7eb;
    border-radius: 14px;
    box-shadow: 0 1px 4px rgba(15, 23, 42, 0.03);
    overflow: hidden;
}
.gfx-toolbar {
    padding: 12px 16px;
    border-bottom: 1px solid #f1f5f9;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    background: #fcfcfd;
}
.gfx-seg-tabs {
    display: inline-flex;
    background: #f1f5f9;
    padding: 3px;
    border-radius: 9px;
    gap: 2px;
    flex-wrap: wrap;
}
.gfx-seg {
    background: transparent;
    border: none;
    padding: 5px 12px;
    border-radius: 7px;
    font-size: 12.5px;
    font-weight: 600;
    color: #475569;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 5px;
    transition: all 0.14s ease;
    font-family: inherit;
}
.gfx-seg:hover { color: #0f172a; }
.gfx-seg.active {
    background: #ffffff;
    color: #024442;
    font-weight: 700;
    box-shadow: 0 1px 2px rgba(15, 23, 42, 0.08);
}
.gfx-seg-cnt {
    font-size: 10.5px;
    font-weight: 700;
    padding: 0 5px;
    border-radius: 999px;
    background: #e2e8f0;
    color: #334155;
    font-variant-numeric: tabular-nums;
}
.gfx-seg-cnt.cnt-red { background: #fee2e2; color: #dc2626; }

.gfx-toolbar-right {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}
.gfx-select {
    height: 33px;
    padding: 0 10px;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    background: #ffffff;
    color: #334155;
    font-size: 12.5px;
    font-weight: 600;
    font-family: inherit;
    cursor: pointer;
    outline: none;
    transition: border-color 0.14s ease;
}
.gfx-select:hover { border-color: #cbd5e1; }
.gfx-select:focus { border-color: #024442; }

/* ── Clean Airy Table ── */
.gfx-table-wrap { overflow-x: auto; }
.gfx-table {
    width: 100%;
    border-collapse: collapse;
    min-width: 780px;
}
.gfx-table th {
    padding: 11px 18px;
    text-align: left;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: #94a3b8;
    background: #ffffff;
    border-bottom: 1px solid #f1f5f9;
}
.gfx-table tbody tr {
    cursor: pointer;
    transition: background 0.12s ease;
}
.gfx-table td {
    padding: 14px 18px;
    border-bottom: 1px solid #f1f5f9;
    vertical-align: middle;
}
.gfx-table tbody tr:hover td { background: #f8fafc; }
.gfx-table tbody tr.row-urgent td:first-child { box-shadow: inset 3px 0 0 #ef4444; }
.gfx-table tbody tr:last-child td { border-bottom: none; }

.gfx-client-cell { display: flex; align-items: center; gap: 12px; min-width: 0; }
.gfx-avatar {
    width: 36px;
    height: 36px;
    border-radius: 10px;
    background: #eef6f5;
    color: #024442;
    font-weight: 700;
    font-size: 13.5px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}
.gfx-avatar.urgent { background: #fef2f2; color: #dc2626; }
.gfx-company-name {
    font-size: 13.5px;
    font-weight: 700;
    color: #0f172a;
    display: flex;
    align-items: center;
    gap: 6px;
    line-height: 1.3;
}
.gfx-urgent-pill {
    font-size: 10px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.03em;
    color: #dc2626;
    background: #fee2e2;
    padding: 1px 6px;
    border-radius: 999px;
}
.gfx-client-sub {
    font-size: 12px;
    color: #64748b;
    margin-top: 2px;
    font-variant-numeric: tabular-nums;
}
.gfx-rep-caption {
    font-size: 11px;
    color: #94a3b8;
    margin-top: 2px;
}

/* Soft Semantic Status Pills */
.gfx-pill {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 3px 9px;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 600;
    white-space: nowrap;
}
.gfx-pill-dot {
    width: 5.5px;
    height: 5.5px;
    border-radius: 50%;
    background: currentColor;
    opacity: 0.85;
}
.pill-pending    { background: #fef3c7; color: #b45309; }
.pill-contacted  { background: #e0f2fe; color: #0369a1; }
.pill-discussion { background: #ede9fe; color: #6d28d9; }
.pill-converted  { background: #dcfce7; color: #15803d; }
.pill-closed     { background: #f1f5f9; color: #64748b; }

.gfx-heat-tag {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    font-size: 11.5px;
    font-weight: 600;
    color: #64748b;
    margin-top: 5px;
}
.heat-dot { width: 6.5px; height: 6.5px; border-radius: 50%; display: inline-block; }

.gfx-due-line {
    font-size: 12.5px;
    font-weight: 600;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-variant-numeric: tabular-nums;
}
.due-overdue  { color: #dc2626; }
.due-today    { color: #d97706; }
.due-upcoming { color: #0284c7; }
.due-done     { color: #059669; }
.due-none     { color: #94a3b8; font-weight: 500; }
.gfx-touch-meta { font-size: 11.5px; color: #94a3b8; margin-top: 3px; }

.gfx-service-tag {
    display: inline-block;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    color: #475569;
    padding: 1px 7px;
    border-radius: 6px;
    font-size: 11px;
    font-weight: 600;
    margin-right: 4px;
    margin-bottom: 3px;
}
.gfx-window-text { font-size: 11.5px; color: #94a3b8; margin-top: 2px; }

/* Quiet Row Actions */
.gfx-row-actions {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    justify-content: flex-end;
}
.gfx-icon-act {
    width: 30px;
    height: 30px;
    border-radius: 8px;
    border: 1px solid transparent;
    background: transparent;
    color: #64748b !important;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 12.5px;
    cursor: pointer;
    transition: all 0.14s ease;
    text-decoration: none !important;
}
.gfx-table tbody tr:hover .gfx-icon-act {
    border-color: #e2e8f0;
    background: #ffffff;
}
.gfx-icon-act:hover {
    background: #f1f5f9 !important;
    color: #0f172a !important;
    border-color: #cbd5e1 !important;
}
.gfx-wa-icon-btn {
    color: #16a34a !important;
}
.gfx-wa-icon-btn:hover {
    background: #16a34a !important;
    border-color: #16a34a !important;
    color: #ffffff !important;
}

.gfx-table-footer {
    padding: 11px 18px;
    border-top: 1px solid #f1f5f9;
    background: #fcfcfd;
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 12px;
    color: #64748b;
}
.gfx-footer-tip { color: #94a3b8; }
.gfx-state-cell { text-align: center; padding: 54px 20px !important; color: #64748b; }
.gfx-loader { display: inline-flex; align-items: center; gap: 8px; font-size: 13px; color: #64748b; }
.gfx-empty-state { max-width: 340px; margin: 0 auto; text-align: center; }
.gfx-empty-state i { font-size: 28px; color: #cbd5e1 !important; margin-bottom: 10px; }
.gfx-empty-state h5 { margin: 0 0 4px; font-size: 14.5px; font-weight: 700; color: #334155; }
.gfx-empty-state p { margin: 0 0 14px; font-size: 12.5px; color: #94a3b8; }

/* ── Performance Reporting ── */
.gfx-report-bar {
    margin-bottom: 16px;
    padding: 12px 16px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
}
.gfx-report-strip {
    display: grid;
    grid-template-columns: repeat(5, 1fr);
    background: #ffffff;
    border: 1px solid #e5e7eb;
    border-radius: 14px;
    overflow: hidden;
    margin-bottom: 18px;
    box-shadow: 0 1px 3px rgba(15, 23, 42, 0.03);
}
.gfx-rkpi {
    padding: 16px 18px;
    border-right: 1px solid #f1f5f9;
}
.gfx-rkpi:last-child { border-right: none; }
.gfx-rkpi-sub { font-size: 11.5px; color: #94a3b8; margin-top: 3px; font-weight: 500; }
.gfx-report-grid {
    display: grid;
    grid-template-columns: 1.65fr 1fr;
    gap: 16px;
}
.gfx-card-bar {
    padding: 14px 18px;
    border-bottom: 1px solid #f1f5f9;
    font-size: 13.5px;
    font-weight: 700;
    color: #0f172a;
}
.gfx-rank-badge {
    width: 26px;
    height: 26px;
    border-radius: 8px;
    background: #f1f5f9;
    color: #475569;
    font-size: 11.5px;
    font-weight: 800;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}
.gfx-rank-badge.rank-1 { background: #fef3c7; color: #b45309; }
.gfx-rank-badge.rank-2 { background: #e2e8f0; color: #334155; }
.gfx-rank-badge.rank-3 { background: #ffedd5; color: #c2410c; }
.gfx-prog-track {
    height: 6px;
    background: #f1f5f9;
    border-radius: 999px;
    overflow: hidden;
    margin-top: 6px;
}
.gfx-prog-fill {
    height: 100%;
    border-radius: 999px;
    background: #024442;
    transition: width 0.3s ease;
}

/* ── Unified Slide-Over Drawers ── */
.gfx-drawer-sub { font-size: 12.5px; color: #64748b !important; margin-top: 2px; font-weight: 500; }
.gfx-avatar-lg {
    width: 40px;
    height: 40px;
    border-radius: 11px;
    background: #024442;
    color: #ffffff;
    font-size: 15px;
    font-weight: 800;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}
.gfx-ws-quickbar {
    padding: 12px 24px;
    background: #f8fafc;
    border-bottom: 1px solid #e5e7eb;
    display: flex;
    flex-direction: column;
    gap: 10px;
    flex-shrink: 0;
}
.gfx-ws-actions { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; }
.gfx-wa-pill-btn {
    background: #16a34a;
    color: #ffffff !important;
    border: 1px solid #16a34a;
    height: 31px;
    padding: 0 12px;
    border-radius: 8px;
    font-size: 12px;
    font-weight: 600;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    text-decoration: none !important;
    transition: background 0.14s ease;
}
.gfx-wa-pill-btn:hover { background: #15803d; color: #ffffff !important; }
.gfx-ws-stage-row { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.gfx-micro-label { font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: #94a3b8; margin: 0; }
.gfx-stage-switcher { display: flex; gap: 4px; flex-wrap: wrap; }
.gfx-stage-btn {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    color: #475569;
    padding: 4px 10px;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 600;
    cursor: pointer;
    transition: all 0.14s ease;
    font-family: inherit;
}
.gfx-stage-btn:hover { border-color: #94a3b8; color: #0f172a; }
.gfx-stage-btn.active { background: #024442; border-color: #024442; color: #ffffff; }

.gfx-drawer-tabs {
    display: flex;
    border-bottom: 1px solid #e5e7eb;
    background: #ffffff;
    padding: 0 24px;
    gap: 18px;
    flex-shrink: 0;
}
.gfx-dtab {
    background: none;
    border: none;
    border-bottom: 2px solid transparent;
    padding: 11px 2px;
    font-size: 13px;
    font-weight: 600;
    color: #64748b;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-family: inherit;
    transition: color 0.14s ease;
}
.gfx-dtab:hover { color: #0f172a; }
.gfx-dtab.active { color: #024442; font-weight: 700; border-bottom-color: #024442; }
.gfx-dtab-count { background: #f1f5f9; color: #475569; font-size: 11px; padding: 1px 7px; border-radius: 999px; font-weight: 700; }
.gfx-dpanel { display: none; }
.gfx-dpanel.active { display: block; }

/* ── Forms & Controls inside Drawers ── */
.gfx-form-block {
    margin-bottom: 20px;
    padding-bottom: 20px;
    border-bottom: 1px solid #f1f5f9;
}
.gfx-form-block:last-child { border-bottom: none; margin-bottom: 0; padding-bottom: 0; }
.gfx-block-title {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 12px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: #0f172a;
    margin-bottom: 14px;
}
.gfx-step-num {
    width: 20px;
    height: 20px;
    border-radius: 50%;
    background: #eef6f5;
    color: #024442;
    font-size: 11px;
    font-weight: 800;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}
.gfx-grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.gfx-field { margin-bottom: 14px; }
.gfx-label { display: block; font-size: 12px; font-weight: 600; color: #334155; margin-bottom: 6px; }
.gfx-label .req { color: #ef4444; }
.gfx-opt { color: #94a3b8; font-weight: 400; font-size: 11.5px; }
.gfx-input {
    width: 100%;
    padding: 9px 12px !important;
    border: 1px solid #dbe2ea;
    border-radius: 9px;
    font-size: 13px;
    color: #0f172a;
    background: #ffffff;
    font-family: inherit;
    outline: none;
    transition: border-color 0.14s ease, box-shadow 0.14s ease;
}
.gfx-input:focus { border-color: #024442; box-shadow: 0 0 0 3px rgba(2, 68, 66, 0.09); }
.gfx-text-btn { background: none; border: none; font-size: 11.5px; font-weight: 600; color: #ef4444; cursor: pointer; padding: 0; }
.gfx-chip-row { display: flex; flex-wrap: wrap; gap: 6px; }
.gfx-outcome-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 6px; }
.gfx-chip {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 7px 11px;
    border-radius: 8px;
    border: 1px solid #e2e8f0;
    background: #ffffff;
    color: #475569;
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    margin: 0;
    transition: all 0.14s ease;
}
.gfx-chip input { display: none; }
.gfx-chip:hover { border-color: #94a3b8; color: #0f172a; }
.gfx-chip.active { background: #024442; border-color: #024442; color: #ffffff; }
.gfx-chip.chip-green.active { background: #059669; border-color: #059669; }
.gfx-chip.chip-muted.active { background: #64748b; border-color: #64748b; }

.gfx-quick-notes { display: flex; flex-wrap: wrap; gap: 5px; margin-bottom: 8px; }
.gfx-mini-chip {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    color: #475569;
    padding: 3px 9px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 600;
    cursor: pointer;
    font-family: inherit;
    transition: all 0.13s ease;
}
.gfx-mini-chip:hover,
.gfx-mini-chip.active { background: #024442; border-color: #024442; color: #ffffff; }
.gfx-schedule-box { background: #f8fafc; border: 1px solid #e5e7eb; border-radius: 11px; padding: 13px 14px; }

/* Heat Selector Cards */
.gfx-heat-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 8px;
    margin-bottom: 12px;
}
.gfx-heat-card {
    border: 1.5px solid #e5e7eb;
    border-radius: 10px;
    padding: 10px 8px;
    text-align: center;
    cursor: pointer;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 3px;
    transition: all 0.14s ease;
    background: #ffffff;
    margin: 0;
}
.gfx-heat-card input { display: none; }
.gfx-heat-card strong { font-size: 12.5px; color: #0f172a; }
.gfx-heat-card small { font-size: 11px; color: #94a3b8; }
.gfx-heat-card.heat-hot.active  { border-color: #ef4444; background: #fef2f2; }
.gfx-heat-card.heat-warm.active { border-color: #f59e0b; background: #fffbeb; }
.gfx-heat-card.heat-cold.active { border-color: #64748b; background: #f8fafc; }

.gfx-urgent-bar {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px 12px;
    border-radius: 10px;
    background: #fff8f8;
    border: 1px solid #fecaca;
    cursor: pointer;
    margin: 0;
}
.gfx-urgent-bar input { width: 16px; height: 16px; accent-color: #dc2626; cursor: pointer; }
.gfx-urgent-bar strong { display: block; font-size: 12.5px; color: #b91c1c; }
.gfx-urgent-bar span { display: block; font-size: 11.5px; color: #991b1b; opacity: 0.85; }

.gfx-cat-list { display: flex; flex-direction: column; gap: 7px; }
.gfx-cat-item { border: 1px solid #e5e7eb; border-radius: 10px; padding: 9px 12px; background: #ffffff; }
.gfx-cat-toggle {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 12.5px;
    font-weight: 600;
    color: #0f172a;
    cursor: pointer;
    margin: 0;
}
.gfx-cat-toggle input { width: 15px; height: 15px; accent-color: #024442; cursor: pointer; }
.gfx-sub-pills {
    display: flex;
    flex-wrap: wrap;
    gap: 5px;
    margin-top: 9px;
    padding-top: 9px;
    border-top: 1px dashed #e5e7eb;
}
.gfx-sub-pill {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    padding: 3px 9px;
    border-radius: 999px;
    font-size: 11.5px;
    color: #475569;
    cursor: pointer;
    margin: 0;
}
.gfx-sub-pill input { accent-color: #024442; }

/* Template Cards */
.gfx-tpl-card {
    background: #ffffff;
    border: 1px solid #e5e7eb;
    border-radius: 11px;
    padding: 13px 14px;
    margin-bottom: 10px;
}
.gfx-tpl-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
    margin-bottom: 8px;
}
.gfx-tpl-title { font-size: 12.5px; font-weight: 700; color: #0f172a; }
.gfx-tpl-body {
    font-size: 12.5px;
    color: #475569;
    line-height: 1.55;
    background: #f8fafc;
    padding: 10px 12px;
    border-radius: 8px;
    border: 1px solid #f1f5f9;
}

/* Info Card & Timeline */
.gfx-info-card { background: #f8fafc; border: 1px solid #e5e7eb; border-radius: 11px; padding: 14px 16px; font-size: 13px; }
.gfx-info-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 10px; }
.gfx-info-k { font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: #94a3b8; }
.gfx-info-v { font-size: 13px; font-weight: 600; color: #0f172a; margin-top: 2px; }
.gfx-section-heading { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: #94a3b8; margin-bottom: 12px; }
.gfx-timeline { position: relative; padding-left: 22px; }
.gfx-timeline::before { content: ''; position: absolute; left: 6px; top: 6px; bottom: 6px; width: 1.5px; background: #e2e8f0; }
.gfx-tl-item { position: relative; margin-bottom: 12px; }
.gfx-tl-dot { position: absolute; left: -22px; top: 5px; width: 13px; height: 13px; border-radius: 50%; background: #ffffff; border: 2px solid #024442; }
.gfx-tl-dot.dot-init { border-color: #10b981; }
.gfx-tl-card { background: #ffffff; border: 1px solid #e5e7eb; border-radius: 10px; padding: 11px 13px; }
.gfx-tl-top { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 5px; }
.gfx-tl-note { font-size: 12.5px; color: #334155; line-height: 1.5; margin-bottom: 6px; }
.gfx-tl-meta { display: flex; justify-content: space-between; font-size: 11px; color: #94a3b8; }

/* Toasts */
.gfx-toast-host {
    position: fixed;
    bottom: 22px;
    right: 22px;
    z-index: 11000;
    display: flex;
    flex-direction: column;
    gap: 8px;
    pointer-events: none;
}
.gfx-toast {
    background: #0f172a;
    color: #ffffff;
    padding: 11px 15px;
    border-radius: 10px;
    font-size: 12.5px;
    font-weight: 600;
    display: flex;
    align-items: center;
    gap: 9px;
    box-shadow: 0 10px 25px rgba(15, 23, 42, 0.22);
    pointer-events: auto;
    animation: gfxToastIn 0.2s ease-out;
}
.gfx-toast.toast-success { background: #065f46; }
.gfx-toast.toast-error   { background: #991b1b; }
.gfx-toast.toast-warning { background: #92400e; }
@keyframes gfxToastIn {
    from { opacity: 0; transform: translateY(8px); }
    to   { opacity: 1; transform: translateY(0); }
}

@media (max-width: 1024px) {
    .gfx-report-strip { grid-template-columns: repeat(2, 1fr); }
    .gfx-rkpi { border-bottom: 1px solid #f1f5f9; }
    .gfx-report-grid { grid-template-columns: 1fr; }
}
@media (max-width: 900px) {
    .gfx-kpi-strip { grid-template-columns: repeat(2, 1fr); }
    .gfx-kpi-cell { border-bottom: 1px solid #f1f5f9; }
    .gfx-search { width: 100%; }
    .gfx-toolbar-right { width: 100%; }
}
@media (max-width: 640px) {
    .gfx-sales-page { padding: 62px 0 36px; }
    .gfx-grid-2, .gfx-outcome-grid, .gfx-info-grid { grid-template-columns: 1fr; }
    .gfx-footer-tip { display: none; }
}
</style>

<script>
const IS_ADMIN_USER     = <?= $is_admin_user ? 'true' : 'false' ?>;
let lastKnownId         = 0;
let pollingTimer        = null;
let syncTimer           = null;
let isPollingPaused     = false;
let isAudioMuted        = false;
let radarItems          = [];
let scheduledItems      = [];
let activeVisit         = null;
let currentTab          = 'radar';
let currentFilter       = 'all';
let currentRepFilter    = 0;
let currentSchedFilter  = 'all';
let currentSort         = 'urgency';
let currentReportPreset = 'month';
let searchQuery         = '';
let searchTimer         = null;
let audioCtx            = null;

document.addEventListener('DOMContentLoaded', () => {
    checkNotificationPermission();
    const params = new URLSearchParams(window.location.search);

    if (params.get('tab') === 'scheduled') {
        switchUnitTab('scheduled');
    } else if (params.get('tab') === 'reporting') {
        switchUnitTab('reporting');
    }

    fetchFullRadar(true).then(() => {
        const hlId = parseInt(params.get('highlight') || '0', 10);
        if (hlId > 0) {
            openResponseDrawer(hlId, 'log');
        }
    });

    startPolling();
    if (IS_ADMIN_USER) {
        loadSalesReps();
    }

    if (params.get('log') === '1') {
        openVisitDrawer('add');
    }

    window.addEventListener('globalSalesVisitArrived', () => {
        if (!isPollingPaused) {
            fetchFullRadar(false);
            if (currentTab === 'scheduled') loadScheduledFollowups(false);
        }
    });
});

function refreshActiveTab() {
    if (currentTab === 'radar') fetchFullRadar(true);
    else if (currentTab === 'scheduled') loadScheduledFollowups(true);
    else if (currentTab === 'reporting') loadReportingData();
}

/* ── Navigation & KPI Clicks ── */
function switchUnitTab(tabName) {
    currentTab = tabName;
    document.querySelectorAll('.gfx-ntab').forEach(b => b.classList.remove('active'));
    document.querySelectorAll('.gfx-tab-panel').forEach(p => p.classList.remove('active'));

    const searchWrap = document.getElementById('globalSearchWrap');
    if (searchWrap) {
        searchWrap.style.display = (tabName === 'reporting') ? 'none' : '';
    }

    if (tabName === 'radar') {
        document.getElementById('tabBtnRadar').classList.add('active');
        document.getElementById('tabContentRadar').classList.add('active');
        renderRadarTable();
    } else if (tabName === 'scheduled') {
        document.getElementById('tabBtnScheduled').classList.add('active');
        document.getElementById('tabContentScheduled').classList.add('active');
        loadScheduledFollowups(true);
    } else if (tabName === 'reporting') {
        document.getElementById('tabBtnReporting').classList.add('active');
        document.getElementById('tabContentReporting').classList.add('active');
        loadReportingData();
    }
}

function handleKpiClick(key) {
    ['all', 'overdue', 'due_today', 'converted'].forEach(k => {
        const el = document.getElementById('kpi_' + k);
        if (el) el.classList.toggle('active', k === key);
    });

    if (key === 'overdue' || key === 'due_today') {
        switchUnitTab('scheduled');
        const btn = document.querySelector(`#schedFilterPills [data-sched="${key}"]`);
        setScheduledFilter(key, btn);
    } else {
        switchUnitTab('radar');
        setFilter(key);
    }
}

/* ── Live Polling with 1-Click Pause/Resume ── */
function startPolling() {
    if (pollingTimer) clearInterval(pollingTimer);
    pollingTimer = setInterval(() => {
        if (!isPollingPaused) pollLatestVisits();
    }, 3500);

    if (syncTimer) clearInterval(syncTimer);
    syncTimer = setInterval(() => {
        if (!isPollingPaused) {
            if (currentTab === 'radar') fetchFullRadar(false);
            else if (currentTab === 'scheduled') loadScheduledFollowups(false);
        }
    }, 12000);
}

function toggleRadarPolling() {
    isPollingPaused = !isPollingPaused;
    const btn = document.getElementById('radarStatusBtn');
    const txt = document.getElementById('radarStatusText');
    if (isPollingPaused) {
        btn.classList.add('paused');
        txt.textContent = 'Paused';
        showToast('Live auto-refresh paused', 'warning');
    } else {
        btn.classList.remove('paused');
        txt.textContent = 'Live';
        showToast('Live updates resumed', 'success');
        fetchFullRadar(false);
    }
}

function pollLatestVisits() {
    fetch(`sales_visits_api.php?action=poll&last_id=${lastKnownId}`)
        .then(r => r.json())
        .then(data => {
            if (!data.success) return;
            if (data.has_new || (data.items && data.items.length > 0)) {
                playNotificationChime();
                const items = data.items || data.new_records || [];
                items.forEach(v => triggerDesktopAlert(v));
                if (data.latest_id && data.latest_id > lastKnownId) lastKnownId = data.latest_id;
                showToast(`New field visit: ${items[0]?.company_name || 'Incoming'}`, 'info');
                fetchFullRadar(false);
                if (currentTab === 'scheduled') loadScheduledFollowups(false);
            } else if (data.stats) {
                renderStats(data.stats);
            }
        })
        .catch(() => {});
}

function fetchFullRadar(showLoading = true) {
    const icon = document.getElementById('refreshIcon');
    if (showLoading && icon) icon.classList.add('fa-spin');

    if (showLoading && radarItems.length === 0) {
        document.getElementById('radarTableBody').innerHTML = `
            <tr><td colspan="5" class="gfx-state-cell"><div class="gfx-loader"><i class="fas fa-circle-notch fa-spin"></i> Loading visits...</div></td></tr>
        `;
    }

    let url = `sales_visits_api.php?action=fetch_all&filter=${encodeURIComponent(currentFilter)}&sort=${encodeURIComponent(currentSort)}`;
    if (IS_ADMIN_USER && currentRepFilter > 0) {
        url += `&rep_id=${encodeURIComponent(currentRepFilter)}`;
    }

    return fetch(url)
        .then(r => {
            if (!r.ok) throw new Error('Server error ' + r.status);
            return r.json();
        })
        .then(data => {
            if (icon) icon.classList.remove('fa-spin');
            if (!data.success) {
                renderRadarError(data.message || 'Could not load visits.');
                return;
            }
            radarItems = data.items || [];
            radarItems.forEach(v => { if (parseInt(v.id) > lastKnownId) lastKnownId = parseInt(v.id); });
            if (data.latest_id && data.latest_id > lastKnownId) lastKnownId = data.latest_id;

            renderStats(data.stats || {});
            renderRadarTable();

            if (activeVisit) {
                const updated = radarItems.find(x => x.id == activeVisit.id) || scheduledItems.find(x => x.id == activeVisit.id);
                if (updated) {
                    activeVisit = updated;
                    renderResponseHeader(updated);
                }
            }
        })
        .catch(() => {
            if (icon) icon.classList.remove('fa-spin');
            if (radarItems.length === 0) {
                renderRadarError('Connection interrupted. Please retry.');
            }
        });
}

function renderRadarError(msg) {
    document.getElementById('radarTableBody').innerHTML = `
        <tr>
            <td colspan="5" class="gfx-state-cell">
                <div class="gfx-empty-state">
                    <i class="fas fa-exclamation-circle" style="color:#ef4444 !important;"></i>
                    <h5>Unable to load visits</h5>
                    <p>${escapeHtml(msg)}</p>
                    <button type="button" class="gfx-btn gfx-btn-primary gfx-btn-sm" onclick="fetchFullRadar(true)">Retry</button>
                </div>
            </td>
        </tr>
    `;
}

function renderStats(s) {
    document.getElementById('statTotal').textContent       = s.total ?? 0;
    document.getElementById('statOverdue').textContent     = s.overdue ?? 0;
    document.getElementById('statDueToday').textContent    = s.due_today ?? 0;
    document.getElementById('statConverted').textContent   = s.converted ?? 0;
    document.getElementById('radarCountBadge').textContent = s.pending ?? 0;

    const pCnt = parseInt(s.pending || 0);
    const pEl  = document.getElementById('pillPendingCnt');
    if (pEl) { pEl.textContent = pCnt; pEl.style.display = pCnt > 0 ? 'inline-block' : 'none'; }

    const uCnt = parseInt(s.urgent || 0);
    const uEl  = document.getElementById('pillUrgentCnt');
    if (uEl) { uEl.textContent = uCnt; uEl.style.display = uCnt > 0 ? 'inline-block' : 'none'; }

    const alertCnt = (parseInt(s.overdue || 0) + parseInt(s.due_today || 0));
    const badge = document.getElementById('scheduledAlertBadge');
    badge.textContent = alertCnt;
    badge.style.display = alertCnt > 0 ? 'inline-block' : 'none';

    document.getElementById('schedCountAll').textContent      = parseInt(s.overdue || 0) + parseInt(s.due_today || 0) + parseInt(s.upcoming || 0);
    document.getElementById('schedCountOverdue').textContent  = s.overdue ?? 0;
    document.getElementById('schedCountDue').textContent      = s.due_today ?? 0;
    document.getElementById('schedCountUpcoming').textContent = s.upcoming ?? 0;
}

function setFilter(val) {
    currentFilter = val;
    document.querySelectorAll('#radarFilterPills .gfx-seg').forEach(b => {
        b.classList.toggle('active', b.dataset.filter === val);
    });
    const extraSel = document.getElementById('extraFilterSelect');
    if (extraSel) {
        extraSel.value = ['overdue', 'due_today', 'hot', 'contacted', 'closed'].includes(val) ? val : '';
    }
    ['all', 'overdue', 'due_today', 'converted'].forEach(k => {
        const card = document.getElementById('kpi_' + k);
        if (card) card.classList.toggle('active', k === val);
    });
    fetchFullRadar(true);
}

function handleExtraFilter(val) {
    if (val) setFilter(val);
    else setFilter('all');
}

function handleRepFilter(val) {
    currentRepFilter = parseInt(val || '0', 10);
    fetchFullRadar(true);
}

function setSort(val) {
    currentSort = val;
    renderRadarTable();
}

function handleSearch(val) {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
        searchQuery = val.trim().toLowerCase();
        document.getElementById('searchClearBtn').style.display = searchQuery ? 'block' : 'none';
        if (currentTab === 'scheduled') renderScheduledTable();
        else renderRadarTable();
    }, 150);
}

function clearSearch() {
    document.getElementById('searchInput').value = '';
    searchQuery = '';
    document.getElementById('searchClearBtn').style.display = 'none';
    if (currentTab === 'scheduled') renderScheduledTable();
    else renderRadarTable();
}

/* ── Render Tab 1: Visits Queue ── */
function renderRadarTable() {
    const tbody = document.getElementById('radarTableBody');
    let items = [...radarItems];

    if (searchQuery) {
        items = items.filter(v =>
            (v.company_name && v.company_name.toLowerCase().includes(searchQuery)) ||
            (v.client_name && v.client_name.toLowerCase().includes(searchQuery)) ||
            (v.phone && v.phone.toLowerCase().includes(searchQuery)) ||
            (v.sales_rep_name && v.sales_rep_name.toLowerCase().includes(searchQuery)) ||
            (v.categories && v.categories.toLowerCase().includes(searchQuery)) ||
            (v.remarks && v.remarks.toLowerCase().includes(searchQuery))
        );
    }

    if (currentSort === 'urgency') {
        const rank = { hot: 3, warm: 2, cold: 1 };
        items.sort((a, b) => (b.is_urgent - a.is_urgent) || ((rank[b.interest_level] || 0) - (rank[a.interest_level] || 0)));
    } else if (currentSort === 'followup_due') {
        items.sort((a, b) => {
            if (!a.next_followup_date && !b.next_followup_date) return 0;
            if (!a.next_followup_date) return 1;
            if (!b.next_followup_date) return -1;
            return new Date(a.next_followup_date) - new Date(b.next_followup_date);
        });
    } else if (currentSort === 'interest') {
        const rank = { hot: 3, warm: 2, cold: 1 };
        items.sort((a, b) => (rank[b.interest_level] || 0) - (rank[a.interest_level] || 0));
    } else if (currentSort === 'newest') {
        items.sort((a, b) => parseInt(b.id) - parseInt(a.id));
    }

    document.getElementById('visibleCountText').textContent = `Showing ${items.length} visit${items.length === 1 ? '' : 's'}`;

    if (items.length === 0) {
        tbody.innerHTML = `
            <tr>
                <td colspan="5" class="gfx-state-cell">
                    <div class="gfx-empty-state">
                        <i class="fas fa-inbox"></i>
                        <h5>No field visits found</h5>
                        <p>${searchQuery ? 'Try a different search keyword.' : 'Log a new client visit or adjust your filters.'}</p>
                        ${searchQuery
                            ? `<button type="button" class="gfx-btn gfx-btn-outline gfx-btn-sm" onclick="clearSearch()">Clear Search</button>`
                            : `<button type="button" class="gfx-btn gfx-btn-primary gfx-btn-sm" onclick="openVisitDrawer('add')"><i class="fas fa-plus"></i> Log Visit</button>`}
                    </div>
                </td>
            </tr>
        `;
        return;
    }

    const stageMap = {
        pending:       ['Pending', 'pill-pending'],
        contacted:     ['Contacted', 'pill-contacted'],
        in_discussion: ['In Discussion', 'pill-discussion'],
        converted:     ['Won', 'pill-converted'],
        closed:        ['Closed', 'pill-closed']
    };

    let html = '';
    items.forEach(v => {
        const isUrgent = v.is_urgent == 1;
        const initial  = (v.company_name || v.client_name || 'C').trim().charAt(0).toUpperCase();
        const cleanWa  = formatWhatsAppNumber((v.whatsapp || v.phone || '').trim());
        const waMsg    = encodeURIComponent(`Hello ${v.client_name}, following up from Graphicafix regarding ${v.company_name}.`);
        const fCount   = parseInt(v.followup_count || 0);
        const [stLabel, stClass] = stageMap[v.status] || ['Pending', 'pill-pending'];
        const heatDot  = v.interest_level === 'hot' ? 'dot-red' : (v.interest_level === 'warm' ? 'dot-amber' : 'dot-slate');
        const heatLbl  = v.interest_level === 'hot' ? 'Hot' : (v.interest_level === 'warm' ? 'Warm' : 'Cold');

        let dueHtml = '<span class="gfx-due-line due-none">Not scheduled</span>';
        if (v.status === 'converted' || v.status === 'closed') {
            dueHtml = `<span class="gfx-due-line due-done"><i class="fas fa-check-circle"></i> ${stLabel}</span>`;
        } else if (v.followup_status === 'overdue') {
            dueHtml = `<span class="gfx-due-line due-overdue"><i class="fas fa-exclamation-circle"></i> Overdue · ${escapeHtml(v.formatted_next_followup || '')}</span>`;
        } else if (v.followup_status === 'due_today') {
            dueHtml = `<span class="gfx-due-line due-today"><i class="fas fa-clock"></i> Today · ${escapeHtml(v.formatted_next_followup || '')}</span>`;
        } else if (v.followup_status === 'upcoming') {
            dueHtml = `<span class="gfx-due-line due-upcoming"><i class="far fa-calendar"></i> ${escapeHtml(v.formatted_next_followup || '')}</span>`;
        }

        const cats = (v.categories_arr || []);
        const catsHtml = cats.length
            ? cats.slice(0, 2).map(c => `<span class="gfx-service-tag">${escapeHtml(c)}</span>`).join('') + (cats.length > 2 ? `<span class="gfx-service-tag">+${cats.length - 2}</span>` : '')
            : `<span class="gfx-service-tag">General</span>`;

        html += `
            <tr class="${isUrgent ? 'row-urgent' : ''}" onclick="openResponseDrawer(${v.id}, 'log')">
                <td>
                    <div class="gfx-client-cell">
                        <div class="gfx-avatar ${isUrgent ? 'urgent' : ''}">${escapeHtml(initial)}</div>
                        <div style="min-width:0;">
                            <div class="gfx-company-name">
                                <span style="overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">${escapeHtml(v.company_name)}</span>
                                ${isUrgent ? '<span class="gfx-urgent-pill">Urgent</span>' : ''}
                            </div>
                            <div class="gfx-client-sub">${escapeHtml(v.client_name)} &middot; ${escapeHtml(v.phone)}</div>
                            <div class="gfx-rep-caption">${IS_ADMIN_USER ? escapeHtml(v.sales_rep_name) + ' &middot; ' : ''}${escapeHtml(v.time_ago || '')}</div>
                        </div>
                    </div>
                </td>
                <td>
                    <div><span class="gfx-pill ${stClass}"><span class="gfx-pill-dot"></span>${stLabel}</span></div>
                    <div class="gfx-heat-tag"><span class="heat-dot ${heatDot}"></span> ${heatLbl}</div>
                </td>
                <td>
                    ${dueHtml}
                    <div class="gfx-touch-meta">${fCount} touchpoint${fCount === 1 ? '' : 's'}${v.last_outcome ? ' &middot; ' + escapeHtml(v.last_outcome.replace(/_/g, ' ')) : ''}</div>
                </td>
                <td>
                    <div>${catsHtml}</div>
                    <div class="gfx-window-text">${escapeHtml(v.contact_availability || 'Anytime')}</div>
                </td>
                <td style="text-align:right;" onclick="event.stopPropagation()">
                    <div class="gfx-row-actions">
                        ${cleanWa ? `<a href="https://wa.me/${cleanWa}?text=${waMsg}" target="_blank" class="gfx-icon-act gfx-wa-icon-btn" title="WhatsApp"><i class="fab fa-whatsapp"></i></a>` : ''}
                        <a href="tel:${escapeHtml(v.phone)}" class="gfx-icon-act" title="Call ${escapeHtml(v.phone)}"><i class="fas fa-phone-alt"></i></a>
                        <button type="button" class="gfx-icon-act" onclick="openVisitDrawer('edit', ${v.id})" title="Edit Visit"><i class="fas fa-pen"></i></button>
                        <button type="button" class="gfx-btn gfx-btn-outline gfx-btn-sm" onclick="openResponseDrawer(${v.id}, 'log')">Follow Up</button>
                    </div>
                </td>
            </tr>
        `;
    });

    tbody.innerHTML = html;
}

/* ── Tab 2: Scheduled Follow-Ups ── */
function loadScheduledFollowups(showLoading = true) {
    const tbody = document.getElementById('scheduledTableBody');
    if (showLoading && scheduledItems.length === 0) {
        tbody.innerHTML = `<tr><td colspan="5" class="gfx-state-cell"><div class="gfx-loader"><i class="fas fa-circle-notch fa-spin"></i> Loading schedule...</div></td></tr>`;
    }

    fetch('sales_visits_api.php?action=fetch_all&filter=scheduled&sort=followup_due')
        .then(r => r.json())
        .then(data => {
            if (!data.success) return;
            scheduledItems = data.items || [];
            if (data.stats) renderStats(data.stats);
            renderScheduledTable();
        });
}

function setScheduledFilter(filter, btn) {
    currentSchedFilter = filter;
    document.querySelectorAll('#schedFilterPills .gfx-seg').forEach(b => b.classList.remove('active'));
    if (btn) btn.classList.add('active');
    renderScheduledTable();
}

function renderScheduledTable() {
    const tbody = document.getElementById('scheduledTableBody');
    let items = [...scheduledItems];

    if (currentSchedFilter !== 'all') {
        items = items.filter(v => v.followup_status === currentSchedFilter);
    }

    if (searchQuery) {
        items = items.filter(v =>
            (v.company_name && v.company_name.toLowerCase().includes(searchQuery)) ||
            (v.client_name && v.client_name.toLowerCase().includes(searchQuery)) ||
            (v.phone && v.phone.toLowerCase().includes(searchQuery)) ||
            (v.sales_rep_name && v.sales_rep_name.toLowerCase().includes(searchQuery))
        );
    }

    if (items.length === 0) {
        tbody.innerHTML = `<tr><td colspan="5" class="gfx-state-cell">No scheduled follow-ups under this filter.</td></tr>`;
        return;
    }

    let html = '';
    items.forEach(v => {
        const cleanWa = formatWhatsAppNumber((v.whatsapp || v.phone || '').trim());
        const initial = (v.company_name || 'C').trim().charAt(0).toUpperCase();
        const fCount  = parseInt(v.followup_count || 0);
        const isOver  = v.followup_status === 'overdue';

        let dueHtml = `<span class="gfx-due-line due-upcoming"><i class="far fa-calendar"></i> ${escapeHtml(v.formatted_next_followup || '')}</span>`;
        if (isOver) dueHtml = `<span class="gfx-due-line due-overdue"><i class="fas fa-exclamation-triangle"></i> Overdue · ${escapeHtml(v.formatted_next_followup || '')}</span>`;
        else if (v.followup_status === 'due_today') dueHtml = `<span class="gfx-due-line due-today"><i class="fas fa-clock"></i> Today · ${escapeHtml(v.formatted_next_followup || '')}</span>`;

        html += `
            <tr class="${isOver ? 'row-urgent' : ''}" onclick="openResponseDrawer(${v.id}, 'log')">
                <td>
                    <div class="gfx-client-cell">
                        <div class="gfx-avatar ${isOver ? 'urgent' : ''}">${escapeHtml(initial)}</div>
                        <div>
                            <div class="gfx-company-name">${escapeHtml(v.company_name)}</div>
                            <div class="gfx-client-sub">${escapeHtml(v.client_name)} &middot; ${escapeHtml(v.phone)}</div>
                        </div>
                    </div>
                </td>
                <td>${dueHtml}</td>
                <td>
                    <div style="font-size:12.5px; font-weight:600; color:#334155; text-transform:capitalize;">${v.last_outcome ? escapeHtml(v.last_outcome.replace(/_/g, ' ')) : 'Initial Visit'}</div>
                    <div class="gfx-touch-meta">${fCount} touchpoint${fCount === 1 ? '' : 's'}${v.last_followup_by ? ' &middot; ' + escapeHtml(v.last_followup_by) : ''}</div>
                </td>
                <td><span style="font-size:12.5px; font-weight:600; color:#475569;">${escapeHtml(v.sales_rep_name)}</span></td>
                <td style="text-align:right;" onclick="event.stopPropagation()">
                    <div class="gfx-row-actions">
                        ${cleanWa ? `<a href="https://wa.me/${cleanWa}" target="_blank" class="gfx-icon-act gfx-wa-icon-btn" title="WhatsApp"><i class="fab fa-whatsapp"></i></a>` : ''}
                        <a href="tel:${escapeHtml(v.phone)}" class="gfx-icon-act" title="Call ${escapeHtml(v.phone)}"><i class="fas fa-phone-alt"></i></a>
                        <button type="button" class="gfx-btn gfx-btn-outline gfx-btn-sm" onclick="openResponseDrawer(${v.id}, 'log')">Log Call</button>
                    </div>
                </td>
            </tr>
        `;
    });

    tbody.innerHTML = html;
}

/* ── Unified Client & Response Drawer ── */
function findVisitById(visitId) {
    return radarItems.find(x => x.id == visitId) || scheduledItems.find(x => x.id == visitId) || (activeVisit && activeVisit.id == visitId ? activeVisit : null);
}

function openResponseDrawer(visitId, defaultTab = 'log') {
    const v = findVisitById(visitId);
    if (!v) {
        fetch(`sales_visits_api.php?action=get_followups&visit_id=${visitId}`)
            .then(r => r.json())
            .then(data => {
                if (data.success && data.visit) {
                    activeVisit = data.visit;
                    renderResponseHeader(activeVisit);
                    renderTemplates(activeVisit);
                    resetFollowupForm(activeVisit);
                    switchDrawerTab(defaultTab);
                    renderTimelineFromData(data);
                    document.getElementById('responseDrawer').classList.add('active');
                    document.body.style.overflow = 'hidden';
                }
            })
            .catch(() => {});
        return;
    }

    activeVisit = v;
    renderResponseHeader(v);
    renderTemplates(v);
    resetFollowupForm(v);
    switchDrawerTab(defaultTab);
    loadDrawerTimeline(visitId);

    document.getElementById('responseDrawer').classList.add('active');
    document.body.style.overflow = 'hidden';
}

function closeResponseDrawer() {
    document.getElementById('responseDrawer').classList.remove('active');
    document.body.style.overflow = '';
    activeVisit = null;
}

function renderResponseHeader(v) {
    const initial  = (v.company_name || v.client_name || 'C').trim().charAt(0).toUpperCase();
    const isUrgent = v.is_urgent == 1;
    document.getElementById('rdAvatar').textContent     = initial;
    document.getElementById('rdCompany').textContent    = v.company_name;
    document.getElementById('rdMeta').textContent       = `${v.client_name} · ${v.phone} · Rep: ${v.sales_rep_name}`;
    document.getElementById('rdTouchCount').textContent = v.followup_count || 0;

    const cleanWa = formatWhatsAppNumber((v.whatsapp || v.phone || '').trim());
    const waMsg   = encodeURIComponent(`Hello ${v.client_name}, following up from Graphicafix regarding ${v.company_name}.`);

    let actions = '';
    if (cleanWa) {
        actions += `<a href="https://wa.me/${cleanWa}?text=${waMsg}" target="_blank" class="gfx-wa-pill-btn"><i class="fab fa-whatsapp"></i> WhatsApp</a>`;
    }
    actions += `
        <a href="tel:${escapeHtml(v.phone)}" class="gfx-btn gfx-btn-outline gfx-btn-sm"><i class="fas fa-phone-alt"></i> Call</a>
        <button type="button" class="gfx-btn gfx-btn-outline gfx-btn-sm" onclick="copyText('${escapeJsString(v.phone)}', 'Phone copied')"><i class="far fa-copy"></i> Copy</button>
        <button type="button" class="gfx-btn gfx-btn-outline gfx-btn-sm" onclick="closeResponseDrawer(); openVisitDrawer('edit', ${v.id})"><i class="fas fa-pen"></i> Edit</button>
        <button type="button" class="gfx-btn gfx-btn-outline gfx-btn-sm" style="${isUrgent ? 'background:#fef2f2; color:#dc2626 !important; border-color:#fca5a5;' : ''}" onclick="toggleUrgent(${v.id})">
            <i class="fas fa-bell"></i> ${isUrgent ? 'Urgent' : 'Mark Urgent'}
        </button>
    `;
    if (IS_ADMIN_USER) {
        actions += `<button type="button" class="gfx-btn gfx-btn-ghost gfx-btn-sm" style="color:#dc2626 !important; margin-left:auto;" onclick="deleteVisit(${v.id})" title="Delete visit"><i class="fas fa-trash-alt"></i></button>`;
    }
    document.getElementById('rdQuickActions').innerHTML = actions;

    const stages = [
        ['pending', 'Pending'],
        ['contacted', 'Contacted'],
        ['in_discussion', 'In Discussion'],
        ['converted', 'Won'],
        ['closed', 'Closed']
    ];
    document.getElementById('rdStageSwitcher').innerHTML = stages.map(([k, lbl]) => `
        <button type="button" class="gfx-stage-btn ${v.status === k ? 'active' : ''}" onclick="quickUpdateStage(${v.id}, '${k}')">${lbl}</button>
    `).join('');

    const cats = (v.categories_arr || []).join(', ') || 'General';
    const subs = (v.subcategories_arr || []).join(', ');
    document.getElementById('rdDetailsCard').innerHTML = `
        <div class="gfx-info-grid">
            <div><div class="gfx-info-k">Preferred Window</div><div class="gfx-info-v">${escapeHtml(v.contact_availability || 'Anytime')}</div></div>
            <div><div class="gfx-info-k">Priority Heat</div><div class="gfx-info-v" style="text-transform:capitalize;">${escapeHtml(v.interest_level)} ${isUrgent ? '· Urgent' : ''}</div></div>
            <div><div class="gfx-info-k">Sales Rep</div><div class="gfx-info-v">${escapeHtml(v.sales_rep_name)} (${escapeHtml(v.time_ago || '')})</div></div>
            <div><div class="gfx-info-k">Next Follow-Up</div><div class="gfx-info-v">${escapeHtml(v.formatted_next_followup || 'Not scheduled')}</div></div>
        </div>
        <div style="margin-top:8px;"><div class="gfx-info-k">Requirements</div><div class="gfx-info-v">${escapeHtml(cats)}${subs ? ' — ' + escapeHtml(subs) : ''}</div></div>
        ${v.remarks ? `<div style="margin-top:10px; padding-top:10px; border-top:1px solid #e5e7eb;"><div class="gfx-info-k">Field Remarks</div><div style="margin-top:4px; color:#334155; line-height:1.5;">${escapeHtml(v.remarks)}</div></div>` : ''}
    `;
}

function renderTemplates(v) {
    const cleanWa = formatWhatsAppNumber((v.whatsapp || v.phone || '').trim());
    const cats = (v.categories_arr && v.categories_arr.length) ? v.categories_arr.join(', ') : 'our creative & digital services';

    const templates = [
        {
            title: '1. Official Intro & Quick Call',
            text: `Hello ${v.client_name}, this is Graphicafix following up on our discussion with ${v.sales_rep_name} regarding ${v.company_name}. When is a good time for a quick 5-minute call?`
        },
        {
            title: '2. Portfolio & Pricing Packages',
            text: `Hello ${v.client_name}, regarding your interest in ${cats} for ${v.company_name}, our team at Graphicafix has prepared initial options for you. Would you like us to share our portfolio and packages here?`
        },
        {
            title: '3. Friendly Follow-Up Check-In',
            text: `Hi ${v.client_name}, just checking in regarding our discussion for ${v.company_name}. Please let us know if you need any updated quote or samples — happy to help!`
        }
    ];

    document.getElementById('rdTemplatesList').innerHTML = templates.map(t => `
        <div class="gfx-tpl-card">
            <div class="gfx-tpl-head">
                <span class="gfx-tpl-title">${escapeHtml(t.title)}</span>
                <div style="display:flex; gap:6px;">
                    <button type="button" class="gfx-btn gfx-btn-outline gfx-btn-sm" onclick="copyText('${escapeJsString(t.text)}', 'Message copied')">
                        <i class="far fa-copy"></i> Copy
                    </button>
                    ${cleanWa ? `<a href="https://wa.me/${cleanWa}?text=${encodeURIComponent(t.text)}" target="_blank" class="gfx-wa-pill-btn"><i class="fab fa-whatsapp"></i> Send</a>` : ''}
                </div>
            </div>
            <div class="gfx-tpl-body">${escapeHtml(t.text)}</div>
        </div>
    `).join('');
}

function switchDrawerTab(tab) {
    ['Log', 'Templates', 'History'].forEach(t => {
        const key = t.toLowerCase();
        document.getElementById('dtab' + t).classList.toggle('active', key === tab);
        document.getElementById('drawerPanel' + t).classList.toggle('active', key === tab);
    });
}

function resetFollowupForm(v) {
    document.getElementById('fModalVisitId').value  = v.id;
    document.getElementById('fModalStatus').value   = (v.status === 'pending') ? 'in_discussion' : v.status;
    document.getElementById('fModalNotes').value    = '';
    document.getElementById('fModalNextDate').value = '';

    const callRadio = document.querySelector('#channelChipGroup input[value="call"]');
    if (callRadio) { callRadio.checked = true; syncChipGroup(callRadio); }
    const outRadio = document.querySelector('#outcomeChipGroup input[value="followup_needed"]');
    if (outRadio) { outRadio.checked = true; syncOutcomeChip(outRadio); }
}

function syncChipGroup(input) {
    const wrap = input.closest('.gfx-chip-row, .gfx-outcome-grid');
    if (!wrap) return;
    wrap.querySelectorAll('.gfx-chip').forEach(c => c.classList.remove('active'));
    input.closest('.gfx-chip').classList.add('active');
}

function syncOutcomeChip(input) {
    syncChipGroup(input);
    const st = document.getElementById('fModalStatus');
    if (input.value === 'converted') st.value = 'converted';
    else if (input.value === 'not_interested' || input.value === 'closed') st.value = 'closed';
    else st.value = 'in_discussion';
}

function appendFollowupNote(text) {
    const ta = document.getElementById('fModalNotes');
    ta.value = ta.value ? ta.value.trim() + ' ' + text : text;
    ta.focus();
}

function submitFollowupRecord(e) {
    e.preventDefault();
    const btn = document.getElementById('fModalSubmitBtn');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-circle-notch fa-spin"></i> Saving...';

    const fd = new FormData(document.getElementById('followupForm'));
    fd.append('action', 'add_followup');

    fetch('sales_visits_api.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(data => {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-check"></i> <span>Save Follow-Up</span>';
            if (data.success) {
                showToast('Follow-up saved', 'success');
                const vid = document.getElementById('fModalVisitId').value;
                document.getElementById('fModalNotes').value = '';
                document.getElementById('fModalNextDate').value = '';
                fetchFullRadar(false);
                if (currentTab === 'scheduled') loadScheduledFollowups(false);
                else if (currentTab === 'reporting') loadReportingData();
                loadDrawerTimeline(vid);
                switchDrawerTab('history');
            } else {
                showToast(data.message || 'Failed to save follow-up', 'error');
            }
        })
        .catch(() => {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-check"></i> <span>Save Follow-Up</span>';
            showToast('Network error while saving', 'error');
        });
}

function loadDrawerTimeline(visitId) {
    const body = document.getElementById('rdTimelineBody');
    body.innerHTML = '<div class="gfx-loader"><i class="fas fa-circle-notch fa-spin"></i> Loading history...</div>';

    fetch(`sales_visits_api.php?action=get_followups&visit_id=${visitId}`)
        .then(r => r.json())
        .then(data => {
            if (!data.success) {
                body.innerHTML = `<p style="color:#dc2626; font-size:13px;">${escapeHtml(data.message)}</p>`;
                return;
            }
            renderTimelineFromData(data);
        });
}

function renderTimelineFromData(data) {
    const body = document.getElementById('rdTimelineBody');
    const list = data.followups || [];
    document.getElementById('rdTouchCount').textContent = list.length;

    let html = '<div class="gfx-timeline">';
    if (list.length === 0) {
        html += `<div style="padding:14px; background:#fff; border:1px dashed #cbd5e1; border-radius:10px; text-align:center; color:#64748b; font-size:12.5px; margin-bottom:14px;">No follow-ups logged yet. Use the <strong>Log Follow-Up</strong> tab to add the first touchpoint.</div>`;
    } else {
        list.forEach(f => {
            html += `
                <div class="gfx-tl-item">
                    <span class="gfx-tl-dot"></span>
                    <div class="gfx-tl-card">
                        <div class="gfx-tl-top">
                            <div>
                                <strong style="font-size:12.5px; color:#0f172a;">${escapeHtml(f.channel_label)}</strong>
                                <span class="gfx-pill pill-contacted" style="margin-left:6px;">${escapeHtml(f.outcome_label)}</span>
                            </div>
                            <span style="font-size:11px; color:#94a3b8;">${escapeHtml(f.time_ago)}</span>
                        </div>
                        <div class="gfx-tl-note">${escapeHtml(f.notes)}</div>
                        <div class="gfx-tl-meta">
                            <span>By ${escapeHtml(f.user_name)}</span>
                            ${f.formatted_next_date ? `<span style="color:#024442; font-weight:700;">Next: ${escapeHtml(f.formatted_next_date)}</span>` : `<span>${escapeHtml(f.formatted_date)}</span>`}
                        </div>
                    </div>
                </div>
            `;
        });
    }
    const v = data.visit || activeVisit;
    if (v) {
        html += `
            <div class="gfx-tl-item">
                <span class="gfx-tl-dot dot-init"></span>
                <div class="gfx-tl-card" style="background:#f8fafc;">
                    <div class="gfx-tl-top">
                        <strong style="font-size:12.5px; color:#065f46;">Initial Field Visit Logged</strong>
                        <span style="font-size:11px; color:#94a3b8;">${escapeHtml(v.time_ago || '')}</span>
                    </div>
                    <div class="gfx-tl-meta"><span>Logged by ${escapeHtml(v.sales_rep_name)}</span></div>
                </div>
            </div>
        `;
    }
    html += '</div>';
    body.innerHTML = html;
}

function quickUpdateStage(visitId, newStage) {
    const v = findVisitById(visitId);
    if (!v || v.status === newStage) return;

    const fd = new FormData();
    fd.append('action', 'update_status');
    fd.append('visit_id', visitId);
    fd.append('status', newStage);
    fd.append('interest_level', v.interest_level || 'warm');

    fetch('sales_visits_api.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                showToast(`Stage updated to ${newStage.replace(/_/g, ' ')}`, 'success');
                fetchFullRadar(false);
                if (currentTab === 'scheduled') loadScheduledFollowups(false);
                else if (currentTab === 'reporting') loadReportingData();
            } else {
                showToast(data.message || 'Stage update failed', 'error');
            }
        });
}

function toggleUrgent(id) {
    const fd = new FormData();
    fd.append('action', 'toggle_urgent');
    fd.append('visit_id', id);
    fetch('sales_visits_api.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                showToast(data.message || 'Urgent status updated', 'success');
                fetchFullRadar(false);
                if (currentTab === 'scheduled') loadScheduledFollowups(false);
            } else {
                showToast(data.message || 'Error updating urgent status', 'error');
            }
        });
}

function deleteVisit(visitId) {
    if (!confirm('Delete this visit record and its follow-up history?')) return;
    const fd = new FormData();
    fd.append('action', 'delete');
    fd.append('visit_id', visitId);

    fetch('sales_visits_api.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                closeResponseDrawer();
                showToast('Visit deleted', 'info');
                fetchFullRadar(false);
                if (currentTab === 'scheduled') loadScheduledFollowups(false);
                else if (currentTab === 'reporting') loadReportingData();
            } else {
                showToast(data.message || 'Delete failed', 'error');
            }
        });
}

/* ── Drawer 2: Log / Edit Field Visit ── */
function openVisitDrawer(mode, id = null) {
    document.getElementById('visitForm').reset();
    document.getElementById('f_visit_id').value = '';
    document.querySelectorAll('.gfx-sub-pills').forEach(el => el.style.display = 'none');
    setInterestUI('warm');

    if (mode === 'edit' && id) {
        const v = findVisitById(id);
        if (!v) return;
        document.getElementById('visitModalTitle').textContent  = 'Edit Client Visit';
        document.getElementById('f_visit_id').value             = v.id;
        document.getElementById('f_client_name').value          = v.client_name || '';
        document.getElementById('f_company_name').value         = v.company_name || '';
        document.getElementById('f_phone').value                = v.phone || '';
        document.getElementById('f_whatsapp').value             = v.whatsapp || '';
        document.getElementById('f_contact_availability').value = v.contact_availability || '';
        document.getElementById('f_remarks').value              = v.remarks || '';
        document.getElementById('f_is_urgent').checked          = (v.is_urgent == 1);
        if (v.next_followup_date) {
            document.getElementById('f_next_followup_date').value = v.next_followup_date.replace(' ', 'T').slice(0, 16);
        }
        setInterestUI(v.interest_level || 'warm');

        (v.categories_arr || []).forEach(cat => {
            const cb = document.querySelector(`input[name="categories[]"][value="${CSS.escape(cat)}"]`);
            if (cb) { cb.checked = true; cb.dispatchEvent(new Event('change')); }
        });
        (v.subcategories_arr || []).forEach(sub => {
            const cb = document.querySelector(`input[name="subcategories[]"][value="${CSS.escape(sub)}"]`);
            if (cb) cb.checked = true;
        });
    } else {
        document.getElementById('visitModalTitle').textContent = 'Log Client Visit';
    }

    document.getElementById('visitModal').classList.add('active');
    document.body.style.overflow = 'hidden';
}

function closeVisitDrawer() {
    document.getElementById('visitModal').classList.remove('active');
    document.body.style.overflow = '';
}

function setInterestUI(level) {
    ['hot', 'warm', 'cold'].forEach(k => {
        const el = document.getElementById('chip_' + k);
        if (el) el.classList.toggle('active', k === level);
    });
    const radio = document.querySelector(`input[name="interest_level"][value="${level}"]`);
    if (radio) radio.checked = true;
}

function copyPhoneToWa() {
    document.getElementById('f_whatsapp').value = document.getElementById('f_phone').value;
    showToast('Copied phone to WhatsApp', 'info');
}

function setAvailPreset(txt) {
    document.getElementById('f_contact_availability').value = txt;
}

function toggleSub(id, show) {
    const el = document.getElementById(id);
    if (el) el.style.display = show ? 'flex' : 'none';
}

function addRemark(txt) {
    const ta = document.getElementById('f_remarks');
    document.getElementById('f_quick_remark').value = txt;
    ta.value = ta.value ? ta.value.trim() + ' — ' + txt : txt;
}

function submitVisitForm(e) {
    e.preventDefault();
    const btn = document.getElementById('submitBtn');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-circle-notch fa-spin"></i> Saving...';

    const fd = new FormData(document.getElementById('visitForm'));
    fetch('sales_visits_api.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(data => {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-check"></i> <span>Save Visit</span>';
            if (data.success) {
                closeVisitDrawer();
                showToast(data.message || 'Visit saved!', 'success');
                fetchFullRadar(false);
                if (currentTab === 'scheduled') loadScheduledFollowups(false);
                else if (currentTab === 'reporting') loadReportingData();
            } else {
                showToast(data.message || 'Failed to save visit', 'error');
            }
        })
        .catch(() => {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-check"></i> <span>Save Visit</span>';
            showToast('Network error while saving visit', 'error');
        });
}

/* ── Tab 3: Reporting ── */
function setReportPreset(preset, btn) {
    currentReportPreset = preset;
    document.querySelectorAll('#reportPresetTabs .gfx-seg').forEach(b => b.classList.remove('active'));
    if (btn) btn.classList.add('active');
    const customWrap = document.getElementById('customDateRangeWrap');
    customWrap.style.display = (preset === 'custom') ? 'inline-flex' : 'none';
    if (preset !== 'custom') loadReportingData();
}

function loadReportingData() {
    const repEl = document.getElementById('reportRepSelect');
    const repId = repEl ? repEl.value : '0';
    let url = `sales_visits_api.php?action=get_reporting_metrics&date_range=${currentReportPreset}&rep_id=${repId}`;
    if (currentReportPreset === 'custom') {
        url += `&start_date=${document.getElementById('reportStartDate').value}&end_date=${document.getElementById('reportEndDate').value}`;
    }

    fetch(url)
        .then(r => r.json())
        .then(data => {
            if (!data.success) return;
            const k = data.kpis || {};
            document.getElementById('repKpiVisits').textContent     = k.total_visits ?? 0;
            document.getElementById('repKpiFollowups').textContent  = k.total_followups ?? 0;
            document.getElementById('repKpiAvgF').textContent       = k.avg_followups ?? 0;
            document.getElementById('repKpiEngagement').textContent = (k.engagement_rate ?? 0) + '%';
            document.getElementById('repKpiConverted').textContent  = k.converted_visits ?? 0;
            document.getElementById('repKpiWinRate').textContent    = (k.conversion_rate ?? 0) + '%';
            document.getElementById('repKpiOverdue').textContent    = k.overdue_count ?? 0;

            const lb = data.leaderboard || [];
            document.getElementById('leaderboardTableBody').innerHTML = lb.length === 0
                ? `<tr><td colspan="6" class="gfx-state-cell">No rep activity in this period.</td></tr>`
                : lb.map((r, i) => `
                    <tr style="cursor:default;">
                        <td>
                            <div style="display:flex; align-items:center; gap:10px;">
                                <span class="gfx-rank-badge ${i < 3 ? 'rank-' + (i + 1) : ''}">${i + 1}</span>
                                <strong style="color:#0f172a; font-size:13px;">${escapeHtml(r.sales_rep_name)}</strong>
                            </div>
                        </td>
                        <td style="text-align:center; font-weight:700; font-variant-numeric:tabular-nums;">${r.total_visits}</td>
                        <td style="text-align:center; font-weight:700; color:#0284c7; font-variant-numeric:tabular-nums;">${r.total_followups || 0}</td>
                        <td style="text-align:center; font-weight:700; color:#059669; font-variant-numeric:tabular-nums;">${r.converted_count}</td>
                        <td style="text-align:center;"><span class="gfx-pill pill-converted">${r.win_rate}%</span></td>
                        <td style="text-align:right; font-size:12px; color:#94a3b8;">${escapeHtml(r.last_activity)}</td>
                    </tr>
                `).join('');

            const outcomes = data.outcomes || [];
            document.getElementById('outcomeDistributionWrap').innerHTML = outcomes.length === 0
                ? `<span style="font-size:12.5px; color:#94a3b8;">No outcomes recorded yet.</span>`
                : outcomes.map(o => `
                    <div>
                        <div style="display:flex; justify-content:space-between; font-size:12.5px;">
                            <span style="font-weight:600; color:#334155;">${escapeHtml(o.label)}</span>
                            <span style="color:#64748b; font-variant-numeric:tabular-nums;"><strong>${o.count}</strong> (${o.percent}%)</span>
                        </div>
                        <div class="gfx-prog-track"><div class="gfx-prog-fill" style="width:${o.percent}%;"></div></div>
                    </div>
                `).join('');

            const channels = data.channels || [];
            document.getElementById('channelDistributionWrap').innerHTML = channels.length === 0
                ? `<span style="font-size:12.5px; color:#94a3b8;">No channels recorded yet.</span>`
                : channels.map(c => `
                    <div>
                        <div style="display:flex; justify-content:space-between; font-size:12.5px;">
                            <span style="font-weight:600; color:#334155;">${escapeHtml(c.label)}</span>
                            <span style="color:#64748b; font-variant-numeric:tabular-nums;"><strong>${c.count}</strong> (${c.percent}%)</span>
                        </div>
                        <div class="gfx-prog-track"><div class="gfx-prog-fill" style="width:${c.percent}%; background:#0284c7;"></div></div>
                    </div>
                `).join('');
        });
}

function exportReportingCSV(type) {
    const repEl = document.getElementById('reportRepSelect');
    const params = new URLSearchParams({
        action: 'export_sheet',
        export_type: type,
        rep_id: repEl ? repEl.value : '0'
    });
    if (currentReportPreset === 'custom') {
        params.append('start_date', document.getElementById('reportStartDate').value);
        params.append('end_date', document.getElementById('reportEndDate').value);
    } else if (currentReportPreset !== 'all') {
        params.append('preset', currentReportPreset);
    }
    window.location.href = `sales_visits_api.php?${params.toString()}`;
    showToast('Downloading CSV...', 'info');
}

/* ── Export Modal & Reps ── */
function loadSalesReps() {
    fetch('sales_visits_api.php?action=get_reps')
        .then(r => r.json())
        .then(data => {
            if (!data.success || !data.reps) return;
            const s1 = document.getElementById('exportRepSelect');
            const s2 = document.getElementById('reportRepSelect');
            const s3 = document.getElementById('queueRepSelect');
            data.reps.forEach(rep => {
                const opt = `<option value="${rep.id}">${escapeHtml(rep.name)}</option>`;
                if (s1 && s1.tagName === 'SELECT') s1.innerHTML += opt;
                if (s2 && s2.tagName === 'SELECT') s2.innerHTML += opt;
                if (s3 && s3.tagName === 'SELECT') s3.innerHTML += opt;
            });
        });
}
function openExportModal() {
    document.getElementById('exportModal').classList.add('active');
    document.body.style.overflow = 'hidden';
}
function closeExportModal() {
    document.getElementById('exportModal').classList.remove('active');
    document.body.style.overflow = '';
}
function setExportDatePreset(preset, btn) {
    document.querySelectorAll('#exportPresetGroup .gfx-mini-chip').forEach(b => b.classList.remove('active'));
    if (btn) btn.classList.add('active');
    const s = document.getElementById('exportStartDate');
    const e = document.getElementById('exportEndDate');
    const now = new Date();
    const fmt = d => d.toISOString().split('T')[0];

    if (preset === 'all') { s.value = ''; e.value = ''; }
    else if (preset === 'today') { s.value = fmt(now); e.value = fmt(now); }
    else if (preset === 'week') { const p = new Date(); p.setDate(p.getDate() - 7); s.value = fmt(p); e.value = fmt(now); }
    else if (preset === 'month') { s.value = fmt(new Date(now.getFullYear(), now.getMonth(), 1)); e.value = fmt(now); }
}
function executeExport(e) {
    e.preventDefault();
    const type = document.querySelector('input[name="export_type"]:checked').value;
    const params = new URLSearchParams({
        action: 'export_sheet',
        export_type: type,
        rep_id: document.getElementById('exportRepSelect').value,
        start_date: document.getElementById('exportStartDate').value,
        end_date: document.getElementById('exportEndDate').value
    });
    window.location.href = `sales_visits_api.php?${params.toString()}`;
    closeExportModal();
    showToast('Downloading spreadsheet...', 'info');
}

/* ── Audio & Desktop Alerts ── */
function toggleAudioMute() {
    isAudioMuted = !isAudioMuted;
    const btn = document.getElementById('audioMuteBtn');
    if (isAudioMuted) {
        btn.innerHTML = '<i class="fas fa-volume-mute" style="color:#dc2626 !important;"></i>';
        btn.title = 'Alert sound muted';
        showToast('Alert sound muted', 'warning');
    } else {
        btn.innerHTML = '<i class="fas fa-volume-up"></i>';
        btn.title = 'Alert sound on';
        playNotificationChime();
        showToast('Alert sound enabled', 'success');
    }
}

function playNotificationChime() {
    if (isAudioMuted) return;
    try {
        const Ctx = window.AudioContext || window.webkitAudioContext;
        if (!Ctx) return;
        if (!audioCtx) audioCtx = new Ctx();
        if (audioCtx.state === 'suspended') audioCtx.resume();
        const now = audioCtx.currentTime;
        const osc = audioCtx.createOscillator();
        const gain = audioCtx.createGain();
        osc.type = 'sine';
        osc.frequency.setValueAtTime(880, now);
        osc.frequency.exponentialRampToValueAtTime(1760, now + 0.15);
        gain.gain.setValueAtTime(0.25, now);
        gain.gain.exponentialRampToValueAtTime(0.001, now + 0.45);
        osc.connect(gain);
        gain.connect(audioCtx.destination);
        osc.start(now);
        osc.stop(now + 0.45);
    } catch (e) {}
}

function checkNotificationPermission() {
    const btn = document.getElementById('pushNotifyBtn');
    if (!('Notification' in window)) { if (btn) btn.style.display = 'none'; return; }
    if (Notification.permission === 'granted' && btn) {
        btn.innerHTML = '<i class="fas fa-bell" style="color:#059669 !important;"></i>';
        btn.title = 'Desktop alerts active';
    }
}

function enablePushNotifications() {
    if (!('Notification' in window)) { showToast('Browser does not support desktop alerts', 'warning'); return; }
    Notification.requestPermission().then(p => {
        checkNotificationPermission();
        if (p === 'granted') showToast('Desktop alerts enabled', 'success');
    });
}

function triggerDesktopAlert(v) {
    if ('Notification' in window && Notification.permission === 'granted') {
        const n = new Notification((v.is_urgent == 1 ? 'URGENT: ' : '') + 'New Visit — ' + v.company_name, {
            body: `${v.client_name} · ${v.contact_availability || 'Contact ASAP'}`,
            icon: '../assets/images/icon.png',
            tag: 'visit-' + v.id
        });
        n.onclick = () => { window.focus(); openResponseDrawer(v.id, 'log'); };
    }
}

/* ── Utilities ── */
function setNextDatePreset(inputId, preset) {
    const now = new Date();
    if (preset === 'today_pm') now.setHours(17, 0, 0, 0);
    else if (preset === 'tomorrow_am') { now.setDate(now.getDate() + 1); now.setHours(11, 0, 0, 0); }
    else if (preset === 'tomorrow_pm') { now.setDate(now.getDate() + 1); now.setHours(16, 0, 0, 0); }
    else if (preset === 'in_2_days') { now.setDate(now.getDate() + 2); now.setHours(15, 0, 0, 0); }
    else if (preset === 'next_week') { const d = now.getDay(); now.setDate(now.getDate() + (d === 0 ? 1 : 8 - d)); now.setHours(11, 0, 0, 0); }
    const pad = n => String(n).padStart(2, '0');
    document.getElementById(inputId).value = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}T${pad(now.getHours())}:${pad(now.getMinutes())}`;
}

function formatWhatsAppNumber(phone) {
    if (!phone) return '';
    let c = phone.replace(/[^0-9]/g, '');
    if (c.startsWith('03') && c.length === 11) c = '92' + c.substring(1);
    else if (c.startsWith('00')) c = c.substring(2);
    else if (c.length === 10 && c.startsWith('3')) c = '92' + c;
    return c;
}

function copyText(txt, label = 'Copied') {
    navigator.clipboard.writeText(txt).then(() => showToast(label, 'success'));
}

function showToast(msg, type = 'info') {
    const host = document.getElementById('gfxToastHost');
    const el = document.createElement('div');
    el.className = `gfx-toast toast-${type}`;
    const ico = type === 'success' ? 'fa-check-circle' : (type === 'error' ? 'fa-exclamation-circle' : 'fa-info-circle');
    el.innerHTML = `<i class="fas ${ico}"></i><span>${escapeHtml(msg)}</span>`;
    host.appendChild(el);
    setTimeout(() => { el.style.opacity = '0'; setTimeout(() => el.remove(), 220); }, 3200);
}

function escapeHtml(str) {
    if (!str) return '';
    return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
}
function escapeJsString(str) {
    if (!str) return '';
    return String(str).replace(/\\/g, '\\\\').replace(/'/g, "\\'").replace(/"/g, '\\"').replace(/\n/g, '\\n').replace(/\r/g, '');
}
</script>

<?php include 'dashboard_footer.php'; ?>
