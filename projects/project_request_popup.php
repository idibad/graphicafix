<?php

if (empty($_SESSION['_csrf_token'])) {
    $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
}
?>
<style>
/* ============================================================================
   GRAPHICAFIX PROJECT REQUEST DRAWER (Scoped strictly to #projectRequestModal)
   Aligned with design-system.css v2.0 & Mobile-First Ergonomics
   ============================================================================ */
#projectRequestModal {
    background: var(--gfx-glass-backdrop, rgba(2, 34, 33, 0.52));
    backdrop-filter: var(--gfx-blur-sm, blur(6px));
    -webkit-backdrop-filter: var(--gfx-blur-sm, blur(6px));
    padding: 0 !important;
    z-index: 1060;
}

#projectRequestModal .modal-dialog {
    position: fixed !important;
    top: 0 !important;
    right: 0 !important;
    bottom: 0 !important;
    left: auto !important;
    margin: 0 !important;
    width: 100% !important;
    max-width: 560px !important;
    height: 100vh !important;
    height: 100dvh !important;
    max-height: 100dvh !important;
    display: flex !important;
    flex-direction: column !important;
    transform: translateX(100%) !important;
    transition: transform 0.34s var(--gfx-ease, cubic-bezier(0.16, 1, 0.3, 1)) !important;
}

#projectRequestModal.show .modal-dialog {
    transform: translateX(0) !important;
}

#projectRequestModal .modal-content {
    border-radius: 0 !important;
    background: var(--gfx-surface, #ffffff) !important;
    border: none !important;
    border-left: 1px solid var(--gfx-border-subtle, #e7eeec) !important;
    height: 100% !important;
    max-height: 100% !important;
    min-height: 0 !important;
    overflow: hidden !important;
    box-shadow: -16px 0 48px rgba(2, 34, 33, 0.22) !important;
    display: flex !important;
    flex-direction: column !important;
    font-family: var(--gfx-font-sans, 'Poppins', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif);
}

/* ── Mobile Sheet Grab Handle (hidden on desktop) ── */
.pr-sheet-handle {
    display: none;
    width: 40px;
    height: 4px;
    border-radius: 999px;
    background: rgba(2, 68, 66, 0.18);
    margin: 10px auto 2px;
    flex-shrink: 0;
}

/* ── Clean Editorial Header ── */
#projectRequestModal .modal-header {
    border-radius: 0 !important;
    flex-shrink: 0 !important;
    background: var(--gfx-surface-alt, #f7f9f7);
    border-bottom: 1px solid var(--gfx-border-subtle, #e7eeec);
    padding: 22px 26px 18px;
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 16px;
    position: relative;
}

.pr-header-text {
    min-width: 0;
    flex: 1;
}

.pr-eyebrow {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    font-size: 0.7rem;
    font-weight: 700;
    letter-spacing: 0.12em;
    text-transform: uppercase;
    color: var(--gfx-primary, #024442);
    margin-bottom: 6px;
}

.pr-eyebrow-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--gfx-accent, #B6F763);
    box-shadow: 0 0 0 3px rgba(182, 247, 99, 0.35);
    flex-shrink: 0;
}

#projectRequestModal .modal-title {
    font-size: 1.45rem;
    font-weight: 800;
    line-height: 1.2;
    letter-spacing: -0.025em;
    color: var(--gfx-ink, #0f172a);
    margin: 0;
}

#projectRequestModal .modal-subtitle {
    font-size: 0.875rem;
    color: var(--gfx-muted, #64748b);
    margin: 4px 0 0;
    line-height: 1.45;
}

#projectRequestModal .modal-subtitle.has-package {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    margin-top: 8px;
    padding: 4px 11px;
    border-radius: 999px;
    background: rgba(182, 247, 99, 0.28);
    border: 1px solid rgba(2, 68, 66, 0.14);
    color: var(--gfx-primary, #024442);
    font-size: 0.78rem;
    font-weight: 700;
}

#projectRequestModal .pr-close-btn {
    width: 38px;
    height: 38px;
    border-radius: 50%;
    border: 1px solid var(--gfx-border, rgba(2, 68, 66, 0.12));
    background: var(--gfx-surface, #ffffff);
    color: var(--gfx-ink-secondary, #334155);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 0.95rem;
    cursor: pointer;
    flex-shrink: 0;
    transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, transform 0.2s ease;
}

#projectRequestModal .pr-close-btn:hover {
    background: var(--gfx-primary, #024442);
    border-color: var(--gfx-primary, #024442);
    color: #ffffff;
    transform: rotate(90deg);
}

/* ── Form Container (Flex Column so Footer stays Sticky) ── */
#projectRequestModal .pr-form {
    display: flex;
    flex-direction: column;
    flex: 1 1 auto;
    min-height: 0;
    margin: 0;
}

#projectRequestModal .modal-body {
    padding: 22px 26px 24px;
    overflow-y: auto !important;
    overflow-x: hidden !important;
    flex: 1 1 auto !important;
    min-height: 0 !important;
    max-height: none !important;
    -webkit-overflow-scrolling: touch;
    overscroll-behavior: contain;
    background: var(--gfx-surface, #ffffff);
}

#projectRequestModal .modal-body::-webkit-scrollbar { width: 6px; }
#projectRequestModal .modal-body::-webkit-scrollbar-track { background: transparent; }
#projectRequestModal .modal-body::-webkit-scrollbar-thumb { background: rgba(2, 68, 66, 0.18); border-radius: 999px; }

/* ── Section Grouping ── */
.pr-section {
    margin-bottom: 22px;
}

.pr-section:last-of-type {
    margin-bottom: 4px;
}

.pr-section-head {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 14px;
}

.pr-step-num {
    font-size: 0.68rem;
    font-weight: 800;
    color: var(--gfx-primary, #024442);
    background: var(--gfx-primary-soft, #eef6f5);
    padding: 2px 7px;
    border-radius: 999px;
    letter-spacing: 0.04em;
}

.pr-section-label {
    font-size: 0.74rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--gfx-muted, #64748b);
}

.pr-section-line {
    flex: 1;
    height: 1px;
    background: var(--gfx-border-subtle, #e7eeec);
}

/* ── Clean 2-Col Responsive Grid ── */
.pr-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 14px;
}

.pr-field {
    min-width: 0;
    display: flex;
    flex-direction: column;
}

.pr-field--full {
    grid-column: 1 / -1;
}

.pr-label {
    font-size: 0.8125rem;
    font-weight: 600;
    color: var(--gfx-ink, #0f172a);
    margin: 0 0 6px;
    display: flex;
    align-items: center;
    gap: 4px;
}

.pr-req {
    color: var(--gfx-danger, #dc2626);
}

.pr-opt {
    font-size: 0.74rem;
    font-weight: 500;
    color: var(--gfx-muted-light, #94a3b8);
}

/* ── Inputs & Controls (Zero iOS Zoom, Crisp Focus) ── */
#projectRequestModal .pr-control {
    width: 100%;
    min-height: 44px;
    padding: 10px 13px;
    border: 1.5px solid var(--gfx-border-subtle, #e7eeec);
    border-radius: var(--gfx-radius-sm, 12px);
    background: var(--gfx-surface-alt, #f7f9f7);
    color: var(--gfx-ink, #0f172a);
    font-size: 0.92rem;
    font-family: inherit;
    line-height: 1.45;
    transition: border-color 0.2s ease, background-color 0.2s ease, box-shadow 0.2s ease;
    appearance: none;
    -webkit-appearance: none;
}

#projectRequestModal select.pr-control {
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%2364748b' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'%3E%3C/polyline%3E%3C/svg%3E");
    background-repeat: no-repeat;
    background-position: right 13px center;
    padding-right: 34px;
    cursor: pointer;
}

#projectRequestModal .pr-control::placeholder {
    color: var(--gfx-muted-light, #94a3b8);
}

#projectRequestModal .pr-control:hover {
    border-color: rgba(2, 68, 66, 0.22);
}

#projectRequestModal .pr-control:focus {
    outline: none;
    border-color: var(--gfx-primary, #024442);
    background: var(--gfx-surface, #ffffff);
    box-shadow: 0 0 0 3px rgba(2, 68, 66, 0.08);
}

#projectRequestModal textarea.pr-control {
    min-height: 104px;
    resize: vertical;
}

/* ── Attachment Control ── */
.pr-file-wrap {
    position: relative;
}

.pr-file-input {
    position: absolute;
    opacity: 0;
    width: 1px;
    height: 1px;
    pointer-events: none;
}

.pr-file-label {
    display: flex;
    align-items: center;
    gap: 9px;
    min-height: 44px;
    padding: 9px 13px;
    border: 1.5px dashed rgba(2, 68, 66, 0.22);
    border-radius: var(--gfx-radius-sm, 12px);
    background: var(--gfx-surface-alt, #f7f9f7);
    color: var(--gfx-muted, #64748b);
    font-size: 0.875rem;
    font-weight: 500;
    cursor: pointer;
    margin: 0;
    transition: border-color 0.2s ease, background-color 0.2s ease, color 0.2s ease;
    overflow: hidden;
}

.pr-file-label:hover {
    border-color: var(--gfx-primary, #024442);
    background: var(--gfx-surface, #ffffff);
    color: var(--gfx-primary, #024442);
}

.pr-file-label i {
    color: var(--gfx-primary, #024442);
    flex-shrink: 0;
}

.pr-file-label .file-text {
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

/* ── Collapsible Optional Discount Code ── */
.pr-discount-toggle {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: none;
    border: none;
    padding: 4px 0;
    font-size: 0.8125rem;
    font-weight: 600;
    color: var(--gfx-primary, #024442);
    cursor: pointer;
    transition: opacity 0.15s ease;
}

.pr-discount-toggle:hover {
    opacity: 0.8;
}

.pr-discount-toggle i {
    font-size: 0.78rem;
}

.pr-discount-panel {
    display: none;
    margin-top: 8px;
}

.pr-discount-panel.open {
    display: block;
}

.pr-discount-box {
    display: flex;
    align-items: center;
    gap: 10px;
    min-height: 44px;
    padding: 6px 13px;
    border: 1.5px dashed rgba(2, 68, 66, 0.24);
    border-radius: var(--gfx-radius-sm, 12px);
    background: rgba(182, 247, 99, 0.12);
}

.pr-discount-box i {
    color: var(--gfx-primary, #024442);
    flex-shrink: 0;
}

.pr-discount-box input {
    width: 100%;
    border: none;
    background: transparent;
    outline: none;
    font-size: 0.9rem;
    font-weight: 700;
    letter-spacing: 0.08em;
    color: var(--gfx-primary, #024442);
    font-family: inherit;
    text-transform: uppercase;
}

.pr-discount-box input::placeholder {
    font-weight: 400;
    letter-spacing: 0;
    text-transform: none;
    color: var(--gfx-muted-light, #94a3b8);
}

/* ── Sticky Action Footer ── */
#projectRequestModal .pr-footer {
    flex-shrink: 0;
    padding: 14px 26px;
    padding-bottom: max(14px, env(safe-area-inset-bottom));
    background: var(--gfx-surface, #ffffff);
    border-top: 1px solid var(--gfx-border-subtle, #e7eeec);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}

.pr-footer-note {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 0.78rem;
    color: var(--gfx-muted, #64748b);
    font-weight: 500;
}

.pr-footer-note i {
    color: var(--gfx-success, #10b981);
}

.pr-footer-btns {
    display: flex;
    align-items: center;
    gap: 10px;
}

.pr-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    min-height: 44px;
    padding: 10px 22px;
    border-radius: var(--gfx-radius-pill, 999px);
    font-size: 0.9rem;
    font-weight: 600;
    font-family: inherit;
    cursor: pointer;
    border: 1.5px solid transparent;
    transition: all 0.22s var(--gfx-ease, cubic-bezier(0.16, 1, 0.3, 1));
    white-space: nowrap;
}

.pr-btn--ghost {
    background: var(--gfx-surface-muted, #f1f5f3);
    color: var(--gfx-ink-secondary, #334155);
}

.pr-btn--ghost:hover {
    background: #e5ece9;
    color: var(--gfx-ink, #0f172a);
}

.pr-btn--primary {
    background: var(--gfx-primary, #024442);
    color: #ffffff;
    box-shadow: 0 6px 18px rgba(2, 68, 66, 0.2);
}

.pr-btn--primary:hover {
    background: var(--gfx-primary-hover, #035a57);
    transform: translateY(-1px);
    box-shadow: 0 10px 24px rgba(2, 68, 66, 0.26);
}

.pr-btn--primary i {
    color: var(--gfx-accent, #B6F763);
    font-size: 0.82rem;
    transition: transform 0.2s ease;
}

.pr-btn--primary:hover i {
    transform: translateX(2px);
}

.pr-btn--primary:disabled {
    opacity: 0.6;
    cursor: not-allowed;
    transform: none;
}

/* ── Success Toast ── */
.pr-toast {
    position: fixed;
    bottom: 24px;
    right: 24px;
    z-index: 1090;
    background: var(--gfx-primary, #024442);
    color: #ffffff;
    padding: 14px 20px;
    border-radius: 14px;
    box-shadow: 0 14px 36px rgba(2, 34, 33, 0.28);
    display: flex;
    align-items: center;
    gap: 10px;
    font-size: 0.9rem;
    font-weight: 600;
    font-family: var(--gfx-font-sans, 'Poppins', sans-serif);
    max-width: calc(100vw - 32px);
    animation: prToastIn 0.3s var(--gfx-ease, cubic-bezier(0.16, 1, 0.3, 1));
}
.pr-toast i { color: var(--gfx-accent, #B6F763); font-size: 1.05rem; }
@keyframes prToastIn {
    from { opacity: 0; transform: translateY(12px); }
    to   { opacity: 1; transform: translateY(0); }
}

/* ── Mobile Optimization (Clean Bottom Sheet + Zero iOS Auto-Zoom) ── */
@media (max-width: 640px) {
    #projectRequestModal .modal-dialog {
        top: auto !important;
        left: 0 !important;
        right: 0 !important;
        bottom: 0 !important;
        max-width: 100% !important;
        height: 92vh !important;
        height: 92dvh !important;
        max-height: 92dvh !important;
        transform: translateY(100%) !important;
    }

    #projectRequestModal.show .modal-dialog {
        transform: translateY(0) !important;
    }

    #projectRequestModal .modal-content {
        border-left: none !important;
        border-radius: 22px 22px 0 0 !important;
        box-shadow: 0 -12px 40px rgba(2, 34, 33, 0.24) !important;
    }

    .pr-sheet-handle {
        display: block;
    }

    #projectRequestModal .modal-header {
        padding: 10px 18px 14px;
    }

    #projectRequestModal .modal-title {
        font-size: 1.25rem;
    }

    #projectRequestModal .modal-subtitle {
        font-size: 0.82rem;
    }

    #projectRequestModal .modal-body {
        padding: 16px 18px 20px;
    }

    .pr-grid {
        grid-template-columns: minmax(0, 1fr);
        gap: 12px;
    }

    /* 16px prevents iOS Safari from auto-zooming on focus */
    #projectRequestModal .pr-control,
    .pr-discount-box input {
        font-size: 16px;
        min-height: 46px;
    }

    #projectRequestModal .pr-footer {
        padding: 12px 18px;
        padding-bottom: max(14px, env(safe-area-inset-bottom));
        flex-direction: column;
        align-items: stretch;
        gap: 8px;
    }

    .pr-footer-note {
        display: none;
    }

    .pr-footer-btns {
        width: 100%;
        display: grid;
        grid-template-columns: auto 1fr;
        gap: 10px;
    }

    .pr-btn {
        min-height: 46px;
        padding: 10px 18px;
    }
}
</style>

<script src="<?= BASE_URL ?>assets/js/scripts.js"></script>

<!-- Project Request Drawer / Mobile Bottom Sheet -->
<div class="modal fade" id="projectRequestModal" tabindex="-1" aria-labelledby="projectRequestModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="pr-sheet-handle" aria-hidden="true"></div>
            <div class="modal-header">
                <div class="pr-header-text">
                    <div class="pr-eyebrow">
                        <span class="pr-eyebrow-dot"></span>
                        <span>Start a Project</span>
                    </div>
                    <h5 class="modal-title" id="projectRequestModalLabel">Request a Project</h5>
                    <p class="modal-subtitle">Share a few details and we'll respond within 24 hours.</p>
                </div>
                <button type="button" class="pr-close-btn" data-bs-dismiss="modal" aria-label="Close">
                    <i class="fa fa-times"></i>
                </button>
            </div>

            <form id="projectRequestForm" class="pr-form" action="<?= BASE_URL ?>project_request_submission" method="POST" enctype="multipart/form-data" onsubmit="return validateForm(this)">
                <div class="modal-body">
                    <!-- ── Anti-Spam Security Shield ── -->
                    <?= gfx_render_anti_spam_fields('project_request'); ?>

                    <!-- Hidden: auto-filled from package selection -->
                    <input type="hidden" id="modal_service_type"  name="modal_service_type"  value="">
                    <input type="hidden" id="modal_package_name"  name="modal_package_name"  value="">
                    <input type="hidden" id="modal_package_price" name="modal_package_price" value="">

                    <!-- Section 1: Contact Details -->
                    <div class="pr-section">
                        <div class="pr-section-head">
                            <span class="pr-step-num">01</span>
                            <span class="pr-section-label">About You</span>
                            <span class="pr-section-line"></span>
                        </div>
                        <div class="pr-grid">
                            <div class="pr-field">
                                <label class="pr-label" for="pr_name">Full Name <span class="pr-req">*</span></label>
                                <input type="text" id="pr_name" class="pr-control" name="name" placeholder="Your full name" autocomplete="name" required>
                            </div>
                            <div class="pr-field">
                                <label class="pr-label" for="pr_company">Company <span class="pr-opt">(optional)</span></label>
                                <input type="text" id="pr_company" class="pr-control" name="company" placeholder="Company or brand" autocomplete="organization">
                            </div>
                            <div class="pr-field">
                                <label class="pr-label" for="pr_email">Email Address <span class="pr-req">*</span></label>
                                <input type="email" id="pr_email" class="pr-control" name="email" placeholder="you@company.com" autocomplete="email" inputmode="email" required>
                            </div>
                            <div class="pr-field">
                                <label class="pr-label" for="pr_phone">Phone / WhatsApp <span class="pr-req">*</span></label>
                                <input type="tel" id="pr_phone" class="pr-control" name="phone" placeholder="+92 300 1234567" autocomplete="tel" inputmode="tel" required>
                            </div>
                        </div>
                    </div>

                    <!-- Section 2: Project Brief -->
                    <div class="pr-section">
                        <div class="pr-section-head">
                            <span class="pr-step-num">02</span>
                            <span class="pr-section-label">Project Brief</span>
                            <span class="pr-section-line"></span>
                        </div>
                        <div class="pr-grid">
                            <div class="pr-field">
                                <label class="pr-label" for="projectType">Project Type <span class="pr-req">*</span></label>
                                <select class="pr-control" id="projectType" name="projectType" required>
                                    <option value="" selected disabled>Select project type</option>
                                    <option value="Website Design">Website Design</option>
                                    <option value="Mobile App">Mobile App</option>
                                    <option value="Graphic Design">Graphic Design</option>
                                    <option value="Branding">Branding &amp; Identity</option>
                                    <option value="Marketing Campaign">Marketing Campaign</option>
                                    <option value="Content Writing">Content Writing</option>
                                    <option value="Other">Other</option>
                                </select>
                            </div>
                            <div class="pr-field">
                                <label class="pr-label" for="pr_budget">Budget (USD) <span class="pr-opt">(optional)</span></label>
                                <input type="number" id="pr_budget" class="pr-control" name="budget" placeholder="e.g., 500" inputmode="numeric" min="0">
                            </div>
                            <div class="pr-field">
                                <label class="pr-label" for="pr_time">Estimated Timeframe <span class="pr-req">*</span></label>
                                <input type="text" id="pr_time" class="pr-control" name="time" placeholder="e.g., 2 weeks, 1 month" required>
                            </div>
                            <div class="pr-field">
                                <label class="pr-label" for="attachment">Brief / Reference <span class="pr-opt">(optional)</span></label>
                                <div class="pr-file-wrap">
                                    <input type="file" class="pr-file-input" id="attachment" name="attachment">
                                    <label for="attachment" class="pr-file-label">
                                        <i class="fa fa-paperclip"></i>
                                        <span class="file-text">Attach a file</span>
                                    </label>
                                </div>
                            </div>
                            <div class="pr-field pr-field--full">
                                <label class="pr-label" for="pr_description">Project Description <span class="pr-req">*</span></label>
                                <textarea id="pr_description" class="pr-control" name="description" rows="4" placeholder="Tell us about your goals, deliverables, or any reference links..." required></textarea>
                            </div>

                            <!-- Optional Collapsible Discount Code -->
                            <div class="pr-field pr-field--full">
                                <button type="button" class="pr-discount-toggle" id="prDiscountToggle" aria-expanded="false">
                                    <i class="fas fa-tag"></i>
                                    <span>Have a discount code?</span>
                                </button>
                                <div class="pr-discount-panel" id="prDiscountPanel">
                                    <div class="pr-discount-box">
                                        <i class="fas fa-tag"></i>
                                        <input type="text" name="discount_code" id="discountCode" placeholder="Enter your promo code" autocomplete="off">
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Sticky Footer -->
                <div class="pr-footer form-actions">
                    <span class="pr-footer-note">
                        <i class="fas fa-check-circle"></i> Reply within 24h
                    </span>
                    <div class="pr-footer-btns">
                        <button type="button" class="pr-btn pr-btn--ghost" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="pr-btn pr-btn--primary">
                            <span>Submit Request</span>
                            <i class="fa fa-arrow-right"></i>
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
// ── Anti-Spam & Form Validation ───────────────────────────────────────────────
function initFormProtection() {
    var timeField = document.getElementById('gfxFormTime_project_request') || document.getElementById('formTime');
    if (timeField) { timeField.value = Math.floor(Date.now() / 1000); }
    var hp = document.getElementById('_hp_website');
    if (hp) { hp.value = ''; }
}

function validateForm(form) {
    if (window.GfxValidator) {
        var isValid = window.GfxValidator.validateForm(form);
        if (!isValid) return false;
    }

    var csrf = (form.querySelector('[name="_csrf_token"]') || {}).value || '';
    if (!csrf) {
        if (typeof fetchCsrfToken === 'function') { fetchCsrfToken(1); }
        if (window.GfxValidator) {
            var submitBtn = form.querySelector('button[type="submit"]');
            window.GfxValidator.showError(submitBtn, 'Security check refreshing — please click Submit again.');
        }
        return false;
    }
    return true;
}

function showFormError(msg) {
    if (window.GfxValidator) {
        var form = document.getElementById('projectRequestForm');
        var submitBtn = form ? form.querySelector('button[type="submit"]') : null;
        if (submitBtn) { window.GfxValidator.showError(submitBtn, msg); return; }
    }
    var err = document.createElement('div');
    err.className = 'gfx-field-error show';
    err.style.margin = '12px 0 0';
    err.innerHTML = '<i class="fas fa-exclamation-circle"></i> <span>' + msg + '</span>';
    var body = document.querySelector('#projectRequestModal .modal-body');
    if (body) { body.appendChild(err); body.scrollTop = body.scrollHeight; }
    setTimeout(function() { if (err.parentNode) { err.remove(); } }, 5000);
}

document.addEventListener('DOMContentLoaded', function() {
    var prModal    = document.getElementById('projectRequestModal');
    var discToggle = document.getElementById('prDiscountToggle');
    var discPanel  = document.getElementById('prDiscountPanel');
    var discInput  = document.getElementById('discountCode');

    if (discToggle && discPanel) {
        discToggle.addEventListener('click', function() {
            var isOpen = discPanel.classList.toggle('open');
            discToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            if (isOpen && discInput) { discInput.focus(); }
        });
    }

    if (prModal) {
        prModal.addEventListener('show.bs.modal', function() {
            initFormProtection();
            if (discPanel && discInput && discInput.value.trim() !== '') {
                discPanel.classList.add('open');
                if (discToggle) discToggle.setAttribute('aria-expanded', 'true');
            }
            if (window.GfxValidator) {
                var form = document.getElementById('projectRequestForm');
                if (form) window.GfxValidator.clearErrors(form);
            }
        });
    }

    var _orig = window.setModalService;
    window.setModalService = function(service, pkg, price) {
        if (_orig) { _orig.apply(this, arguments); }
        var subtitle = document.querySelector('#projectRequestModal .modal-subtitle');
        if (subtitle) {
            subtitle.classList.toggle('has-package', !!(service || pkg));
        }
        initFormProtection();
    };

    // Clean branded success toast instead of raw browser alert()
    var params = new URLSearchParams(window.location.search);
    if (params.get('success') === '1') {
        var toast = document.createElement('div');
        toast.className = 'pr-toast';
        toast.innerHTML = '<i class="fas fa-check-circle"></i><span>Project request submitted! We will get back to you shortly.</span>';
        document.body.appendChild(toast);
        setTimeout(function() {
            toast.style.opacity = '0';
            toast.style.transition = 'opacity 0.3s ease';
            setTimeout(function() { toast.remove(); }, 320);
        }, 4500);
        window.history.replaceState({}, document.title, window.location.pathname);
    }
});
</script>
