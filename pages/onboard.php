<?php
error_reporting(0);
ini_set('display_errors', '0');

require_once __DIR__ . '/../core/config.php';

// ── Auto-provision package_onboardings table ─────────────────────────────────
if (isset($conn) && $conn instanceof mysqli) {
    @$conn->query("CREATE TABLE IF NOT EXISTS package_onboardings (
        id INT AUTO_INCREMENT PRIMARY KEY,
        reference_id VARCHAR(50) NOT NULL UNIQUE,
        package_name VARCHAR(150) NOT NULL DEFAULT 'Startup & Brand Launch Package',
        brand_stage ENUM('new_brand', 'rebrand') NOT NULL DEFAULT 'new_brand',
        full_name VARCHAR(150) NOT NULL,
        brand_name VARCHAR(180) NOT NULL,
        email VARCHAR(180) NOT NULL,
        phone VARCHAR(80) NOT NULL,
        industry VARCHAR(150) DEFAULT NULL,
        existing_link VARCHAR(255) DEFAULT NULL,
        included_items TEXT DEFAULT NULL,
        addon_items TEXT DEFAULT NULL,
        timeline VARCHAR(80) DEFAULT NULL,
        budget_range VARCHAR(80) DEFAULT NULL,
        project_brief TEXT NOT NULL,
        attachment_path VARCHAR(255) DEFAULT NULL,
        status ENUM('new', 'contacted', 'booked', 'in_progress', 'completed', 'archived') DEFAULT 'new',
        admin_notes TEXT DEFAULT NULL,
        ip_address VARCHAR(60) DEFAULT NULL,
        user_agent VARCHAR(255) DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// ── Package Definition ───────────────────────────────────────────────────────
$package_title = 'Startup & Brand Launch Package';
$promo_window  = 'Dec 01 – Dec 20';

$package_pillars = [
    [
        'num'      => '01',
        'key'      => 'Branding / Rebranding',
        'badge'    => 'Core',
        'icon'     => 'fa-palette',
        'title'    => 'Branding / Rebranding',
        'subtitle' => 'Logo suite, color system, typography & style guide.',
        'items'    => [
            'Primary & secondary logo suite with tailored concepts & revisions',
            'Curated brand color palette & modern typography system',
            'Concise Brand Style Guide for consistent omni-channel usage',
            'Business card, letterhead & corporate stationery essentials',
            'Print-ready & web-ready vector source files (SVG, PNG, PDF)'
        ]
    ],
    [
        'num'      => '02',
        'key'      => 'General Website',
        'badge'    => 'Core',
        'icon'     => 'fa-laptop-code',
        'title'    => 'General Business Website',
        'subtitle' => 'Fast 5–7 page responsive website built to convert.',
        'items'    => [
            'Custom responsive 5–7 page website (Home, About, Services, Contact & more)',
            'Mobile-first modern UI/UX aligned with your brand identity',
            'Lead-capture contact forms & direct WhatsApp chat integration',
            'Speed optimization, SSL security setup & clean semantic code',
            'Domain/hosting connection & smooth live launch handover'
        ]
    ],
    [
        'num'      => '03',
        'key'      => 'Social Media Launch Kit',
        'badge'    => 'Bonus',
        'icon'     => 'fa-bullhorn',
        'title'    => 'Social Media Launch Kit',
        'subtitle' => 'Branded profiles, covers & 6 launch post templates.',
        'items'    => [
            'Matching profile avatars & cover banners (Instagram, Facebook, LinkedIn)',
            '6 custom branded launch post & story templates',
            'Cohesive Instagram highlight covers & feed grid direction',
            'Editable source templates so your team can post effortlessly'
        ]
    ],
    [
        'num'      => '04',
        'key'      => 'SEO, Analytics & 30-Day Support',
        'badge'    => 'Bonus',
        'icon'     => 'fa-rocket',
        'title'    => 'SEO, Analytics & 30-Day Support',
        'subtitle' => 'On-page SEO, Analytics setup & 30 days of priority care.',
        'items'    => [
            'Foundational on-page SEO (meta tags, sitemap & Schema.org markup)',
            'Google Analytics & Google Search Console integration',
            'Google Business Profile setup checklist & launch guidance',
            '30 days of priority post-launch technical support & tweaks'
        ]
    ]
];

$optional_addons = [
    'E-Commerce / Online Store'      => 'Catalog, cart & payment gateway',
    'AI Chatbot / WhatsApp Auto'     => '24/7 automated lead capture & FAQs',
    'Pitch Deck / Company Profile'   => 'Investor or client-ready branded PDF',
    'Monthly Social / Ad Management' => 'Ongoing content & paid growth'
];

$timelines = ['ASAP (Urgent)', '2-4 Weeks', '1-2 Months', 'Flexible'];
$budgets   = ["Let's Discuss", 'Under $500', '$500 – $1,200', '$1,200 – $2,500', '$2,500+'];

// ── Handle Form Submission ───────────────────────────────────────────────────
$error_msg          = '';
$submission_success = false;
$submitted_data     = null;
$initial_step       = 1;

$old = [
    'brand_stage'   => 'new_brand',
    'full_name'     => '',
    'brand_name'    => '',
    'email'         => '',
    'phone'         => '',
    'industry'      => '',
    'existing_link' => '',
    'timeline'      => '2-4 Weeks',
    'budget_range'  => "Let's Discuss",
    'project_brief' => '',
    'included'      => array_column($package_pillars, 'key'),
    'addons'        => []
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_onboard'])) {
    $clean = static function ($val): string {
        return trim(htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8'));
    };

    $brand_stage   = ($_POST['brand_stage'] ?? '') === 'rebrand' ? 'rebrand' : 'new_brand';
    $full_name     = $clean($_POST['full_name'] ?? '');
    $brand_name    = $clean($_POST['brand_name'] ?? '');
    $email         = trim((string)($_POST['email'] ?? ''));
    $phone         = $clean($_POST['phone'] ?? '');
    $industry      = $clean($_POST['industry'] ?? '');
    $existing_link = trim((string)($_POST['existing_link'] ?? ''));
    $timeline      = $clean($_POST['timeline'] ?? '2-4 Weeks');
    $budget_range  = $clean($_POST['budget_range'] ?? "Let's Discuss");
    $project_brief = $clean($_POST['project_brief'] ?? '');

    $raw_included = is_array($_POST['included_items'] ?? null) ? $_POST['included_items'] : [];
    $valid_pillars = array_column($package_pillars, 'key');
    $selected_included = array_values(array_intersect($raw_included, $valid_pillars));
    if (empty($selected_included)) {
        $selected_included = $valid_pillars;
    }

    $raw_addons = is_array($_POST['addon_items'] ?? null) ? $_POST['addon_items'] : [];
    $selected_addons = array_values(array_intersect($raw_addons, array_keys($optional_addons)));

    $old = [
        'brand_stage'   => $brand_stage,
        'full_name'     => $full_name,
        'brand_name'    => $brand_name,
        'email'         => htmlspecialchars($email, ENT_QUOTES, 'UTF-8'),
        'phone'         => $phone,
        'industry'      => $industry,
        'existing_link' => htmlspecialchars($existing_link, ENT_QUOTES, 'UTF-8'),
        'timeline'      => $timeline,
        'budget_range'  => $budget_range,
        'project_brief' => $project_brief,
        'included'      => $selected_included,
        'addons'        => $selected_addons
    ];

    $spam_check = (isset($conn) && $conn instanceof mysqli)
        ? gfx_verify_form_submission($conn, 'startup_onboard', [
            'name'        => $full_name,
            'company'     => $brand_name,
            'email'       => $email,
            'phone'       => $phone,
            'description' => $project_brief
        ], [
            'require_csrf'   => true,
            'require_time'   => true,
            'max_attempts'   => 6,
            'window_seconds' => 600
        ])
        : ['success' => true, 'is_bot' => false, 'error' => ''];

    if (!$spam_check['success']) {
        if (!empty($spam_check['is_bot'])) {
            $submission_success = true;
            $submitted_data = [
                'reference_id' => 'PKG-' . date('Ymd') . '-OK',
                'full_name'    => $full_name ?: 'Friend',
                'brand_name'   => $brand_name ?: 'Your Brand',
                'brand_stage'  => $brand_stage,
                'included'     => $selected_included,
                'addons'       => $selected_addons,
                'timeline'     => $timeline
            ];
        } else {
            $error_msg = $spam_check['error'];
            $initial_step = 3;
        }
    } elseif ($full_name === '' || $brand_name === '' || $email === '' || $phone === '') {
        $error_msg = 'Please complete your contact and brand details.';
        $initial_step = 2;
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error_msg = 'Please enter a valid email address.';
        $initial_step = 2;
    } elseif ($project_brief === '' || mb_strlen($project_brief) < 10) {
        $error_msg = 'Please share a quick sentence or two about your brand and goals (at least 10 characters).';
        $initial_step = 3;
    } else {
        $attachment_path = null;
        if (!empty($_FILES['brand_file']['name']) && $_FILES['brand_file']['error'] === UPLOAD_ERR_OK) {
            $file = $_FILES['brand_file'];
            $max_size = 5 * 1024 * 1024;
            $allowed_ext = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png', 'webp', 'zip'];
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if ($file['size'] > $max_size) {
                $error_msg = 'Uploaded file must be 5 MB or smaller.';
                $initial_step = 3;
            } elseif (!in_array($ext, $allowed_ext, true)) {
                $error_msg = 'Allowed file formats: PDF, DOC, DOCX, JPG, PNG, WEBP, or ZIP.';
                $initial_step = 3;
            } else {
                $upload_dir_fs = __DIR__ . '/../uploads/onboardings/';
                if (!is_dir($upload_dir_fs)) {
                    @mkdir($upload_dir_fs, 0755, true);
                }
                $new_filename = 'onb_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                if (@move_uploaded_file($file['tmp_name'], $upload_dir_fs . $new_filename)) {
                    $attachment_path = 'uploads/onboardings/' . $new_filename;
                }
            }
        }

        if ($error_msg === '' && isset($conn) && $conn instanceof mysqli) {
            $reference_id  = 'PKG-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
            $included_str  = implode(', ', $selected_included);
            $addons_str    = implode(', ', $selected_addons);
            $clean_email   = trim($email);
            $clean_link    = filter_var($existing_link, FILTER_SANITIZE_URL);
            $ip_address    = $_SERVER['REMOTE_ADDR'] ?? '';
            $user_agent    = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 250);

            $stmt = $conn->prepare("
                INSERT INTO package_onboardings
                    (reference_id, package_name, brand_stage, full_name, brand_name, email, phone, industry, existing_link, included_items, addon_items, timeline, budget_range, project_brief, attachment_path, status, ip_address, user_agent)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'new', ?, ?)
            ");

            if ($stmt) {
                $stmt->bind_param(
                    'sssssssssssssssss',
                    $reference_id,
                    $package_title,
                    $brand_stage,
                    $full_name,
                    $brand_name,
                    $clean_email,
                    $phone,
                    $industry,
                    $clean_link,
                    $included_str,
                    $addons_str,
                    $timeline,
                    $budget_range,
                    $project_brief,
                    $attachment_path,
                    $ip_address,
                    $user_agent
                );

                if ($stmt->execute()) {
                    $stmt->close();

                    $stage_label = $brand_stage === 'rebrand' ? 'Rebranding Existing Brand' : 'New Brand / Startup';
                    $summary_lines = [
                        $project_brief,
                        '',
                        '--- Startup Package Onboarding ---',
                        'Reference: ' . $reference_id,
                        'Package: ' . $package_title . ' (' . $promo_window . ')',
                        'Brand Stage: ' . $stage_label,
                        'Included Deliverables: ' . $included_str
                    ];
                    if ($addons_str !== '') {
                        $summary_lines[] = 'Optional Add-Ons: ' . $addons_str;
                    }
                    if ($industry !== '') {
                        $summary_lines[] = 'Industry: ' . $industry;
                    }
                    if ($clean_link !== '') {
                        $safe_link_note = preg_replace('#^https?://(www\.)?#i', '', $clean_link);
                        $summary_lines[] = 'Existing Link/Handle: ' . $safe_link_note;
                    }
                    $summary_text = implode("\n", $summary_lines);

                    // Sync into project_requests
                    $pr_check = @$conn->query("SHOW TABLES LIKE 'project_requests'");
                    if ($pr_check && $pr_check->num_rows > 0) {
                        $pr_stmt = $conn->prepare("
                            INSERT INTO project_requests
                                (name, company, email, phone, project_type, budget, timeframe, description, attachment)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ");
                        if ($pr_stmt) {
                            $pr_type = 'Startup Launch Package';
                            $pr_stmt->bind_param(
                                'sssssssss',
                                $full_name,
                                $brand_name,
                                $clean_email,
                                $phone,
                                $pr_type,
                                $budget_range,
                                $timeline,
                                $summary_text,
                                $attachment_path
                            );
                            @$pr_stmt->execute();
                            $pr_stmt->close();
                        }
                    }

                    // Sync into CRM leads
                    $lead_check = @$conn->query("SHOW TABLES LIKE 'leads'");
                    if ($lead_check && $lead_check->num_rows > 0) {
                        $l_stmt = $conn->prepare("
                            INSERT INTO leads
                                (name, email, phone, company, source, service_interest, budget, pipeline_stage, priority, notes)
                            VALUES (?, ?, ?, ?, 'website', ?, ?, 'new', 'high', ?)
                        ");
                        if ($l_stmt) {
                            $l_service = $package_title . ' (' . $stage_label . ')';
                            $l_stmt->bind_param(
                                'sssssss',
                                $full_name,
                                $clean_email,
                                $phone,
                                $brand_name,
                                $l_service,
                                $budget_range,
                                $summary_text
                            );
                            @$l_stmt->execute();
                            $l_stmt->close();
                        }
                    }

                    // Send email notifications
                    if (file_exists(__DIR__ . '/../core/notification_mailer.php')) {
                        require_once __DIR__ . '/../core/notification_mailer.php';
                        if (function_exists('notifyInboundProjectLead')) {
                            @notifyInboundProjectLead(
                                $conn,
                                $full_name,
                                $clean_email,
                                $phone,
                                $package_title . ' [' . $reference_id . ']',
                                $budget_range,
                                $summary_text
                            );
                        }
                    }

                    $submission_success = true;
                    $submitted_data = [
                        'reference_id' => $reference_id,
                        'full_name'    => $full_name,
                        'brand_name'   => $brand_name,
                        'brand_stage'  => $brand_stage,
                        'included'     => $selected_included,
                        'addons'       => $selected_addons,
                        'timeline'     => $timeline
                    ];
                } else {
                    $error_msg = 'Could not save your onboarding request right now. Please try again or message us on WhatsApp.';
                    $initial_step = 3;
                    $stmt->close();
                }
            } else {
                $error_msg = 'Unable to prepare your submission. Please try again or reach out via WhatsApp.';
                $initial_step = 3;
            }
        } elseif ($error_msg === '') {
            $error_msg = 'Database connection is temporarily unavailable. Please try again shortly or reach us on WhatsApp.';
            $initial_step = 3;
        }
    }
}

// ── SEO Parameters ───────────────────────────────────────────────────────────
$page_title       = "Startup & Brand Launch Package | Quick Onboarding – Graphicafix";
$meta_description = "Launch or rebrand your startup faster with Graphicafix's all-in-one package: Branding/Rebranding, General Website, Social Media Launch Kit, and SEO & 30-Day Support.";
$meta_keywords    = "startup package, branding and website package, rebranding package, startup launch bundle, brand onboarding, Graphicafix package";
$canonical_url    = "https://graphicafix.com/onboard";
$og_image         = "https://graphicafix.com/assets/images/packages/startup-launch-package.jpg";

include __DIR__ . '/../templates/header.php';
?>

<style>
/* ── Clean, Low-Friction Onboarding UX ── */
.onb-trust-strip {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-wrap: wrap;
    gap: 10px 24px;
    margin-top: 22px;
    font-size: 0.84rem;
    font-weight: 500;
    color: var(--gfx-ink-secondary);
}
.onb-trust-strip span {
    display: inline-flex;
    align-items: center;
    gap: 7px;
}
.onb-trust-strip i {
    color: var(--gfx-primary);
    font-size: 0.82rem;
}

/* Main Onboarding Workspace */
.onb-workspace {
    padding: 56px 0 84px;
    background: var(--gfx-surface);
}

/* Stepper Header */
.onb-stepper {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin-bottom: 14px;
}
.onb-step-pill {
    flex: 1;
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px 14px;
    border-radius: var(--gfx-radius-sm);
    border: 1.5px solid var(--gfx-border-subtle);
    background: var(--gfx-surface-alt);
    color: var(--gfx-muted);
    font-size: 0.82rem;
    font-weight: 600;
    cursor: pointer;
    transition: all 0.22s ease;
    text-align: left;
}
.onb-step-pill:hover {
    border-color: var(--gfx-border-strong);
    color: var(--gfx-primary);
}
.onb-step-pill.is-active {
    background: var(--gfx-surface);
    border-color: var(--gfx-primary);
    color: var(--gfx-primary);
    box-shadow: var(--gfx-shadow-xs);
}
.onb-step-pill.is-done {
    background: var(--gfx-primary-soft);
    border-color: rgba(2, 68, 66, 0.2);
    color: var(--gfx-primary);
}
.onb-step-num {
    width: 26px;
    height: 26px;
    border-radius: 50%;
    background: var(--gfx-surface);
    border: 1.5px solid var(--gfx-border-subtle);
    color: var(--gfx-muted);
    font-size: 0.74rem;
    font-weight: 800;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    transition: all 0.22s ease;
}
.onb-step-pill.is-active .onb-step-num {
    background: var(--gfx-primary);
    border-color: var(--gfx-primary);
    color: var(--gfx-accent);
}
.onb-step-pill.is-done .onb-step-num {
    background: var(--gfx-accent);
    border-color: var(--gfx-accent);
    color: var(--gfx-primary);
}
.onb-progress-track {
    width: 100%;
    height: 4px;
    border-radius: 999px;
    background: var(--gfx-surface-muted);
    overflow: hidden;
    margin-bottom: 30px;
}
.onb-progress-fill {
    height: 100%;
    width: 33.33%;
    background: linear-gradient(90deg, var(--gfx-primary), #10b981);
    border-radius: 999px;
    transition: width 0.35s var(--gfx-ease);
}

/* Wizard Panels */
.onb-step-pane {
    display: none;
    animation: onbFadeIn 0.28s var(--gfx-ease);
}
.onb-step-pane.is-active {
    display: block;
}
@keyframes onbFadeIn {
    from { opacity: 0; transform: translateY(8px); }
    to   { opacity: 1; transform: translateY(0); }
}

.onb-pane-title {
    font-size: 1.38rem;
    font-weight: 800;
    color: var(--gfx-ink);
    margin: 0 0 4px;
}
.onb-pane-sub {
    font-size: 0.88rem;
    color: var(--gfx-muted);
    margin: 0 0 24px;
}
.onb-group-label {
    display: flex;
    align-items: center;
    justify-content: space-between;
    font-size: 0.82rem;
    font-weight: 700;
    color: var(--gfx-primary);
    margin-bottom: 10px;
}
.onb-group-label small {
    font-weight: 400;
    color: var(--gfx-muted-light);
    font-size: 0.76rem;
}

/* Interactive Radio Cards (Brand Stage) */
.onb-stage-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 12px;
    margin-bottom: 24px;
}
.onb-choice {
    position: relative;
    cursor: pointer;
    margin: 0;
    display: block;
}
.onb-choice input {
    position: absolute;
    opacity: 0;
    pointer-events: none;
}
.onb-stage-card {
    border: 1.5px solid var(--gfx-border-subtle);
    border-radius: var(--gfx-radius-md);
    padding: 16px;
    background: var(--gfx-surface-alt);
    display: flex;
    align-items: center;
    gap: 14px;
    transition: all 0.2s ease;
    height: 100%;
}
.onb-stage-card:hover {
    border-color: var(--gfx-border-strong);
    background: var(--gfx-surface);
}
.onb-stage-card i {
    width: 42px;
    height: 42px;
    border-radius: 12px;
    background: var(--gfx-accent-soft);
    color: var(--gfx-primary);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 1rem;
    flex-shrink: 0;
    transition: all 0.2s ease;
}
.onb-stage-card strong {
    display: block;
    font-size: 0.92rem;
    color: var(--gfx-ink);
    margin-bottom: 2px;
}
.onb-stage-card span {
    display: block;
    font-size: 0.76rem;
    color: var(--gfx-muted);
    line-height: 1.4;
}
.onb-choice input:checked + .onb-stage-card {
    border-color: var(--gfx-primary);
    background: var(--gfx-surface);
    box-shadow: 0 0 0 3px rgba(2, 68, 66, 0.08);
}
.onb-choice input:checked + .onb-stage-card i {
    background: var(--gfx-primary);
    color: var(--gfx-accent);
}

/* Included Deliverable Cards */
.onb-check-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 10px;
    margin-bottom: 24px;
}
.onb-check-card {
    border: 1.5px solid var(--gfx-border-subtle);
    border-radius: var(--gfx-radius-sm);
    padding: 13px 14px;
    background: var(--gfx-surface-alt);
    display: flex;
    align-items: flex-start;
    gap: 11px;
    height: 100%;
    transition: all 0.2s ease;
}
.onb-check-card:hover {
    border-color: var(--gfx-border-strong);
    background: var(--gfx-surface);
}
.onb-tick {
    width: 20px;
    height: 20px;
    border-radius: 6px;
    border: 1.5px solid #cbd5e1;
    background: #ffffff;
    color: transparent;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 9px;
    margin-top: 2px;
    flex-shrink: 0;
    transition: all 0.2s ease;
}
.onb-choice input:checked + .onb-check-card {
    border-color: var(--gfx-primary);
    background: var(--gfx-surface);
    box-shadow: var(--gfx-shadow-xs);
}
.onb-choice input:checked + .onb-check-card .onb-tick {
    background: var(--gfx-primary);
    border-color: var(--gfx-primary);
    color: var(--gfx-accent);
}
.onb-check-title {
    display: flex;
    align-items: center;
    gap: 7px;
    font-size: 0.85rem;
    font-weight: 700;
    color: var(--gfx-ink);
    line-height: 1.3;
}
.onb-mini-tag {
    font-size: 0.62rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    padding: 2px 7px;
    border-radius: 999px;
    background: var(--gfx-accent-soft);
    color: var(--gfx-primary);
}
.onb-check-desc {
    display: block;
    font-size: 0.75rem;
    color: var(--gfx-muted);
    margin-top: 3px;
    line-height: 1.4;
}

/* Pill Selectors (Add-ons, Timeline, Budget) */
.onb-chip-wrap {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 24px;
}
.onb-chip-pill {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 8px 15px;
    border-radius: 999px;
    border: 1.5px solid var(--gfx-border-subtle);
    background: var(--gfx-surface-alt);
    color: var(--gfx-ink-secondary);
    font-size: 0.8rem;
    font-weight: 600;
    transition: all 0.18s ease;
    user-select: none;
}
.onb-chip-pill:hover {
    border-color: var(--gfx-primary);
    color: var(--gfx-primary);
    background: var(--gfx-surface);
}
.onb-choice input:checked + .onb-chip-pill {
    background: var(--gfx-primary);
    border-color: var(--gfx-primary);
    color: #ffffff;
    box-shadow: 0 4px 12px rgba(2, 68, 66, 0.16);
}
.onb-choice input:checked + .onb-chip-pill i {
    color: var(--gfx-accent);
}

/* Drag & Drop File Upload */
.onb-dropzone {
    position: relative;
    border: 1.5px dashed #cbd5e1;
    border-radius: var(--gfx-radius-md);
    padding: 20px;
    text-align: center;
    background: var(--gfx-surface-alt);
    cursor: pointer;
    transition: all 0.2s ease;
}
.onb-dropzone:hover,
.onb-dropzone.is-dragover {
    border-color: var(--gfx-primary);
    background: var(--gfx-primary-soft);
}
.onb-dropzone input[type="file"] {
    position: absolute;
    inset: 0;
    opacity: 0;
    cursor: pointer;
    width: 100%;
    height: 100%;
}
.onb-dropzone-icon {
    width: 40px;
    height: 40px;
    border-radius: 12px;
    background: #ffffff;
    border: 1px solid var(--gfx-border-subtle);
    color: var(--gfx-primary);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 8px;
}
.onb-dropzone-title {
    font-size: 0.86rem;
    font-weight: 600;
    color: var(--gfx-ink);
}
.onb-dropzone-sub {
    font-size: 0.75rem;
    color: var(--gfx-muted-light);
    margin-top: 2px;
}
.onb-file-picked {
    display: none;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin-top: 10px;
    padding: 10px 14px;
    border-radius: var(--gfx-radius-sm);
    background: var(--gfx-primary-soft);
    border: 1px solid rgba(2, 68, 66, 0.16);
    font-size: 0.82rem;
    color: var(--gfx-primary);
    font-weight: 600;
}
.onb-file-clear {
    background: none;
    border: none;
    color: var(--gfx-muted);
    cursor: pointer;
    font-size: 0.9rem;
    padding: 2px 6px;
}
.onb-file-clear:hover { color: var(--gfx-danger); }

/* Wizard Navigation Footer */
.onb-nav-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding-top: 22px;
    margin-top: 26px;
    border-top: 1px solid var(--gfx-border-subtle);
}

/* Inline Validation Alert */
.onb-alert {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 13px 16px;
    border-radius: var(--gfx-radius-sm);
    font-size: 0.86rem;
    font-weight: 600;
    margin-bottom: 20px;
    background: var(--gfx-danger-bg);
    color: var(--gfx-danger);
    border: 1px solid #fecaca;
}
.onb-field-invalid {
    border-color: #ef4444 !important;
    background: #fffbfa !important;
    box-shadow: 0 0 0 3px rgba(239, 68, 68, 0.1) !important;
}

/* Right Sticky Live Summary Sidebar */
.onb-sidebar {
    position: sticky;
    top: calc(var(--gfx-nav-height, 70px) + 22px);
    display: flex;
    flex-direction: column;
    gap: 16px;
}
.onb-summary-card {
    background: var(--gfx-surface-alt);
    border: 1px solid var(--gfx-border-subtle);
    border-radius: var(--gfx-radius-xl);
    padding: 26px 24px;
}
.onb-summary-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin-bottom: 14px;
}
.onb-summary-head h3 {
    font-size: 1.05rem;
    font-weight: 800;
    color: var(--gfx-primary);
    margin: 0;
}
.onb-summary-badge {
    font-size: 0.66rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    padding: 4px 10px;
    border-radius: 999px;
    background: var(--gfx-accent);
    color: var(--gfx-primary);
}
.onb-summary-kv {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
    padding: 12px 0;
    margin-bottom: 14px;
    border-top: 1px solid var(--gfx-border-subtle);
    border-bottom: 1px solid var(--gfx-border-subtle);
}
.onb-kv-item small {
    display: block;
    font-size: 0.68rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--gfx-muted-light);
    margin-bottom: 2px;
}
.onb-kv-item strong {
    font-size: 0.84rem;
    font-weight: 700;
    color: var(--gfx-ink);
}
.onb-summary-section-label {
    font-size: 0.68rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--gfx-muted-light);
    margin-bottom: 8px;
}
.onb-summary-list {
    list-style: none;
    padding: 0;
    margin: 0 0 14px;
    display: flex;
    flex-direction: column;
    gap: 7px;
}
.onb-summary-list li {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 0.83rem;
    color: var(--gfx-ink-secondary);
    font-weight: 500;
}
.onb-summary-list li i {
    color: var(--gfx-primary);
    font-size: 0.74rem;
}
.onb-help-card {
    background: var(--gfx-surface);
    border: 1px solid var(--gfx-border-subtle);
    border-radius: var(--gfx-radius-lg);
    padding: 18px 20px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
}
.onb-help-card strong {
    display: block;
    font-size: 0.88rem;
    color: var(--gfx-ink);
}
.onb-help-card small {
    font-size: 0.76rem;
    color: var(--gfx-muted);
}

/* Success State */
.onb-success-card {
    text-align: center;
    padding: 44px 36px;
}
.onb-success-icon {
    width: 68px;
    height: 68px;
    border-radius: 50%;
    background: var(--gfx-accent);
    color: var(--gfx-primary);
    font-size: 1.7rem;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 18px;
    box-shadow: var(--gfx-shadow-accent);
}
.onb-ref-chip {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    background: var(--gfx-primary-soft);
    border: 1px solid rgba(2, 68, 66, 0.16);
    border-radius: 999px;
    padding: 7px 16px;
    font-family: var(--gfx-font-mono);
    font-size: 0.84rem;
    font-weight: 700;
    color: var(--gfx-primary);
    margin: 14px 0 24px;
}
.onb-ref-copy {
    background: var(--gfx-primary);
    color: var(--gfx-accent);
    border: none;
    border-radius: 999px;
    padding: 3px 10px;
    font-family: var(--gfx-font-sans);
    font-size: 0.7rem;
    font-weight: 700;
    cursor: pointer;
}
.onb-receipt {
    max-width: 520px;
    margin: 0 auto 28px;
    text-align: left;
    background: var(--gfx-surface-alt);
    border: 1px solid var(--gfx-border-subtle);
    border-radius: var(--gfx-radius-md);
    padding: 16px 20px;
    font-size: 0.85rem;
}
.onb-receipt-row {
    display: flex;
    justify-content: space-between;
    gap: 16px;
    padding: 8px 0;
    border-bottom: 1px solid var(--gfx-border-subtle);
}
.onb-receipt-row:last-child { border-bottom: none; }
.onb-receipt-row span { color: var(--gfx-muted); }
.onb-receipt-row strong { color: var(--gfx-ink); text-align: right; }

/* Deliverables Detail Grid */
.onb-detail-list {
    list-style: none;
    padding: 0;
    margin: 16px 0 0;
    display: flex;
    flex-direction: column;
    gap: 9px;
}
.onb-detail-list li {
    display: flex;
    align-items: flex-start;
    gap: 9px;
    font-size: 0.84rem;
    color: var(--gfx-ink-secondary);
    line-height: 1.5;
}
.onb-detail-list li i {
    color: var(--gfx-success);
    font-size: 0.8rem;
    margin-top: 4px;
    flex-shrink: 0;
}

@media (max-width: 991.98px) {
    .onb-sidebar { position: static; margin-top: 24px; }
}
@media (max-width: 575.98px) {
    .onb-workspace { padding: 36px 0 64px; }
    .onb-stepper { gap: 6px; }
    .onb-step-pill { padding: 8px 10px; font-size: 0.74rem; gap: 6px; }
    .onb-step-pill .step-text { display: none; }
    .onb-step-pill.is-active .step-text { display: inline; }
    .onb-stage-grid,
    .onb-check-grid { grid-template-columns: 1fr; }
    .onb-nav-row { flex-direction: column-reverse; align-items: stretch; }
    .onb-nav-row .gfx-btn { width: 100%; }
    .onb-success-card { padding: 30px 20px; }
}
</style>

<!-- ════════ CLEAN UNIFIED PAGE HEADER ════════ -->
<section class="gfx-page-hero gfx-page-hero--centered gfx-page-hero--compact">
    <div class="container gfx-page-hero__inner">
        <div class="gfx-eyebrow">
            <span class="gfx-eyebrow__dot"></span>
            <span>Startup &amp; Brand Launch &bull; <?= htmlspecialchars($promo_window) ?></span>
        </div>
        <h1 class="gfx-page-hero__title">Start Your Brand <span>Onboarding</span></h1>
        <p class="gfx-page-hero__sub">
            Branding, business website, social media launch kit, and 30-day SEO support under one roof — customize your scope and reserve your kickoff slot in 3 quick steps.
        </p>
        <div class="onb-trust-strip">
            <span><i class="fas fa-bolt"></i> Takes under 90 seconds</span>
            <span><i class="fas fa-lock"></i> No payment required today</span>
            <span><i class="fas fa-clock"></i> Kickoff plan within 24 hours</span>
        </div>
    </div>
</section>

<!-- ════════ INTERACTIVE 3-STEP ONBOARDING WORKSPACE ════════ -->
<section class="onb-workspace" id="onboard-form">
    <div class="container">
        <div class="row g-4 align-items-start">

            <!-- Main Interactive Wizard Column -->
            <div class="col-lg-8">
                <?php if ($submission_success && $submitted_data): ?>
                    <?php
                    $wa_stage = $submitted_data['brand_stage'] === 'rebrand' ? 'Rebranding' : 'New Brand / Startup';
                    $wa_msg = "Hi Graphicafix! I just submitted the Startup & Brand Launch Package onboarding form.\n"
                            . "Reference ID: {$submitted_data['reference_id']}\n"
                            . "Brand: {$submitted_data['brand_name']} ({$wa_stage})\n"
                            . "Scope: " . implode(', ', $submitted_data['included']);
                    if (!empty($submitted_data['addons'])) {
                        $wa_msg .= "\nAdd-ons: " . implode(', ', $submitted_data['addons']);
                    }
                    $wa_url = 'https://wa.me/923454568986?text=' . rawurlencode($wa_msg);
                    ?>
                    <div class="gfx-form-card onb-success-card" data-aos="zoom-in">
                        <div class="onb-success-icon"><i class="fas fa-check"></i></div>
                        <h2 style="font-size: 1.75rem; font-weight: 800; color: var(--gfx-ink); margin-bottom: 8px;">
                            You're All Set, <?= htmlspecialchars($submitted_data['full_name']) ?>!
                        </h2>
                        <p class="gfx-section-sub mx-auto" style="max-width: 480px;">
                            We've reserved your launch slot for <strong style="color: var(--gfx-primary);"><?= htmlspecialchars($submitted_data['brand_name']) ?></strong> and will reach out within 24 hours with your tailored kickoff plan.
                        </p>

                        <div class="onb-ref-chip">
                            <span>Ref: <?= htmlspecialchars($submitted_data['reference_id']) ?></span>
                            <button type="button" class="onb-ref-copy" onclick="copyOnbRef('<?= htmlspecialchars(addslashes($submitted_data['reference_id'])) ?>', this)">Copy</button>
                        </div>

                        <div class="onb-receipt">
                            <div class="onb-receipt-row">
                                <span>Package</span>
                                <strong><?= htmlspecialchars($package_title) ?></strong>
                            </div>
                            <div class="onb-receipt-row">
                                <span>Brand Stage</span>
                                <strong><?= htmlspecialchars($wa_stage) ?></strong>
                            </div>
                            <div class="onb-receipt-row">
                                <span>Included Scope</span>
                                <strong><?= htmlspecialchars(implode(', ', $submitted_data['included'])) ?></strong>
                            </div>
                            <?php if (!empty($submitted_data['addons'])): ?>
                            <div class="onb-receipt-row">
                                <span>Optional Add-Ons</span>
                                <strong><?= htmlspecialchars(implode(', ', $submitted_data['addons'])) ?></strong>
                            </div>
                            <?php endif; ?>
                            <div class="onb-receipt-row">
                                <span>Target Timeline</span>
                                <strong><?= htmlspecialchars($submitted_data['timeline']) ?></strong>
                            </div>
                        </div>

                        <div class="d-flex flex-wrap justify-content-center gap-3">
                            <a href="<?= htmlspecialchars($wa_url) ?>" target="_blank" class="gfx-btn gfx-btn--primary">
                                <i class="fab fa-whatsapp"></i>
                                <span>Fast-Track on WhatsApp</span>
                            </a>
                            <a href="<?= BASE_URL ?>" class="gfx-btn gfx-btn--outline">
                                <span>Back to Home</span>
                            </a>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="gfx-form-card">
                        <!-- Stepper Tabs -->
                        <div class="onb-stepper" role="tablist" aria-label="Onboarding progress">
                            <button type="button" class="onb-step-pill is-active" data-goto="1">
                                <span class="onb-step-num">1</span>
                                <span class="step-text">Brand &amp; Scope</span>
                            </button>
                            <button type="button" class="onb-step-pill" data-goto="2">
                                <span class="onb-step-num">2</span>
                                <span class="step-text">Your Details</span>
                            </button>
                            <button type="button" class="onb-step-pill" data-goto="3">
                                <span class="onb-step-num">3</span>
                                <span class="step-text">Timeline &amp; Brief</span>
                            </button>
                        </div>
                        <div class="onb-progress-track">
                            <div class="onb-progress-fill" id="onbProgressFill"></div>
                        </div>

                        <?php if ($error_msg !== ''): ?>
                        <div class="onb-alert" role="alert">
                            <i class="fas fa-exclamation-circle"></i>
                            <span><?= htmlspecialchars($error_msg) ?></span>
                        </div>
                        <?php endif; ?>
                        <div class="onb-alert" id="onbClientAlert" style="display:none;" role="alert">
                            <i class="fas fa-exclamation-circle"></i>
                            <span id="onbClientAlertText"></span>
                        </div>

                        <form method="POST" action="#onboard-form" enctype="multipart/form-data" id="startupOnboardForm" novalidate>
                            <input type="hidden" name="submit_onboard" value="1">
                            <?= gfx_render_anti_spam_fields('startup_onboard') ?>

                            <!-- ── STEP 1: BRAND STAGE & SCOPE ── -->
                            <div class="onb-step-pane is-active" data-step="1">
                                <h2 class="onb-pane-title">Choose Your Brand Stage &amp; Scope</h2>
                                <p class="onb-pane-sub">No typing needed here — just pick what fits your launch best.</p>

                                <div class="onb-group-label">
                                    <span>Where is your brand today?</span>
                                </div>
                                <div class="onb-stage-grid">
                                    <label class="onb-choice">
                                        <input type="radio" name="brand_stage" value="new_brand" <?= $old['brand_stage'] === 'new_brand' ? 'checked' : '' ?>>
                                        <div class="onb-stage-card">
                                            <i class="fas fa-seedling"></i>
                                            <div>
                                                <strong>New Brand / Startup</strong>
                                                <span>Launching fresh from scratch</span>
                                            </div>
                                        </div>
                                    </label>
                                    <label class="onb-choice">
                                        <input type="radio" name="brand_stage" value="rebrand" <?= $old['brand_stage'] === 'rebrand' ? 'checked' : '' ?>>
                                        <div class="onb-stage-card">
                                            <i class="fas fa-sync-alt"></i>
                                            <div>
                                                <strong>Rebranding Existing Brand</strong>
                                                <span>Upgrading identity &amp; website</span>
                                            </div>
                                        </div>
                                    </label>
                                </div>

                                <div class="onb-group-label">
                                    <span>Included Package Deliverables</span>
                                    <small>All 4 included &bull; uncheck any you don't need</small>
                                </div>
                                <div class="onb-check-grid">
                                    <?php foreach ($package_pillars as $p): ?>
                                    <label class="onb-choice">
                                        <input type="checkbox"
                                               name="included_items[]"
                                               value="<?= htmlspecialchars($p['key']) ?>"
                                               class="onb-included-cb"
                                               <?= in_array($p['key'], $old['included'], true) ? 'checked' : '' ?>>
                                        <div class="onb-check-card">
                                            <span class="onb-tick"><i class="fas fa-check"></i></span>
                                            <span>
                                                <span class="onb-check-title">
                                                    <?= htmlspecialchars($p['title']) ?>
                                                    <span class="onb-mini-tag"><?= htmlspecialchars($p['badge']) ?></span>
                                                </span>
                                                <span class="onb-check-desc"><?= htmlspecialchars($p['subtitle']) ?></span>
                                            </span>
                                        </div>
                                    </label>
                                    <?php endforeach; ?>
                                </div>

                                <div class="onb-group-label">
                                    <span>Optional Add-Ons</span>
                                    <small>Tap to include any extras</small>
                                </div>
                                <div class="onb-chip-wrap">
                                    <?php foreach ($optional_addons as $addon_name => $addon_desc): ?>
                                    <label class="onb-choice" title="<?= htmlspecialchars($addon_desc) ?>">
                                        <input type="checkbox"
                                               name="addon_items[]"
                                               value="<?= htmlspecialchars($addon_name) ?>"
                                               class="onb-addon-cb"
                                               <?= in_array($addon_name, $old['addons'], true) ? 'checked' : '' ?>>
                                        <span class="onb-chip-pill">
                                            <i class="fas fa-plus"></i>
                                            <span><?= htmlspecialchars($addon_name) ?></span>
                                        </span>
                                    </label>
                                    <?php endforeach; ?>
                                </div>

                                <div class="onb-nav-row justify-content-end">
                                    <button type="button" class="gfx-btn gfx-btn--primary" data-next="2">
                                        <span>Continue to Your Details</span>
                                        <i class="fas fa-arrow-right"></i>
                                    </button>
                                </div>
                            </div>

                            <!-- ── STEP 2: CONTACT & BRAND DETAILS ── -->
                            <div class="onb-step-pane" data-step="2">
                                <h2 class="onb-pane-title">Who Are We Building With?</h2>
                                <p class="onb-pane-sub">Just the essentials so we can send your kickoff plan and connect quickly.</p>

                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label for="full_name" class="gfx-label">Full Name <span style="color:#ef4444;">*</span></label>
                                        <input type="text" id="full_name" name="full_name" class="gfx-input"
                                               placeholder="e.g. Ali Raza" required autocomplete="name" value="<?= $old['full_name'] ?>">
                                    </div>
                                    <div class="col-md-6">
                                        <label for="brand_name" class="gfx-label">Startup / Brand Name <span style="color:#ef4444;">*</span></label>
                                        <input type="text" id="brand_name" name="brand_name" class="gfx-input"
                                               placeholder="e.g. Nova Studio" required autocomplete="organization" value="<?= $old['brand_name'] ?>">
                                    </div>
                                    <div class="col-md-6">
                                        <label for="email" class="gfx-label">Email Address <span style="color:#ef4444;">*</span></label>
                                        <input type="email" id="email" name="email" class="gfx-input"
                                               placeholder="you@yourbrand.com" required autocomplete="email" value="<?= $old['email'] ?>">
                                    </div>
                                    <div class="col-md-6">
                                        <label for="phone" class="gfx-label">WhatsApp / Phone <span style="color:#ef4444;">*</span></label>
                                        <input type="tel" id="phone" name="phone" class="gfx-input"
                                               placeholder="+92 3XX XXXXXXX" required autocomplete="tel" value="<?= $old['phone'] ?>">
                                    </div>
                                    <div class="col-md-6">
                                        <label for="industry" class="gfx-label">Industry / Niche <small style="font-weight:400; color:var(--gfx-muted-light);">(optional)</small></label>
                                        <input type="text" id="industry" name="industry" class="gfx-input"
                                               placeholder="e.g. SaaS, E-Commerce, Real Estate" value="<?= $old['industry'] ?>">
                                    </div>
                                    <div class="col-md-6">
                                        <label for="existing_link" class="gfx-label">Website or Social Link <small style="font-weight:400; color:var(--gfx-muted-light);">(optional)</small></label>
                                        <input type="text" id="existing_link" name="existing_link" class="gfx-input"
                                               placeholder="e.g. @yourbrand or yourbrand.com" value="<?= $old['existing_link'] ?>">
                                    </div>
                                </div>

                                <div class="onb-nav-row">
                                    <button type="button" class="gfx-btn gfx-btn--outline" data-prev="1">
                                        <i class="fas fa-arrow-left"></i>
                                        <span>Back</span>
                                    </button>
                                    <button type="button" class="gfx-btn gfx-btn--primary" data-next="3">
                                        <span>Continue to Timeline &amp; Brief</span>
                                        <i class="fas fa-arrow-right"></i>
                                    </button>
                                </div>
                            </div>

                            <!-- ── STEP 3: TIMELINE, BUDGET & QUICK BRIEF ── -->
                            <div class="onb-step-pane" data-step="3">
                                <h2 class="onb-pane-title">Timeline &amp; Quick Project Brief</h2>
                                <p class="onb-pane-sub">Pick your target window and tell us a couple of lines about your vision.</p>

                                <div class="onb-group-label">
                                    <span>Target Launch Timeline</span>
                                </div>
                                <div class="onb-chip-wrap">
                                    <?php foreach ($timelines as $tl): ?>
                                    <label class="onb-choice">
                                        <input type="radio" name="timeline" value="<?= htmlspecialchars($tl) ?>" <?= $old['timeline'] === $tl ? 'checked' : '' ?>>
                                        <span class="onb-chip-pill"><?= htmlspecialchars($tl) ?></span>
                                    </label>
                                    <?php endforeach; ?>
                                </div>

                                <div class="onb-group-label">
                                    <span>Estimated Budget Range</span>
                                </div>
                                <div class="onb-chip-wrap">
                                    <?php foreach ($budgets as $bg): ?>
                                    <label class="onb-choice">
                                        <input type="radio" name="budget_range" value="<?= htmlspecialchars($bg) ?>" <?= $old['budget_range'] === $bg ? 'checked' : '' ?>>
                                        <span class="onb-chip-pill"><?= htmlspecialchars($bg) ?></span>
                                    </label>
                                    <?php endforeach; ?>
                                </div>

                                <div class="mb-3">
                                    <label for="project_brief" class="gfx-label">Tell us about your brand &amp; goals <span style="color:#ef4444;">*</span></label>
                                    <textarea id="project_brief" name="project_brief" class="gfx-textarea" rows="4" required
                                              placeholder="What does your brand offer, who is your audience, and what would you love to achieve?"><?= $old['project_brief'] ?></textarea>
                                </div>

                                <div class="mb-2">
                                    <label class="gfx-label">Existing Logo, Deck, or Inspiration <small style="font-weight:400; color:var(--gfx-muted-light);">(optional)</small></label>
                                    <div class="onb-dropzone" id="onbDropzone">
                                        <input type="file" id="brand_file" name="brand_file" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png,.webp,.zip">
                                        <div class="onb-dropzone-icon"><i class="fas fa-cloud-upload-alt"></i></div>
                                        <div class="onb-dropzone-title">Drop a file here or click to browse</div>
                                        <div class="onb-dropzone-sub">PDF, DOC/DOCX, JPG, PNG, WEBP, or ZIP — up to 5 MB</div>
                                    </div>
                                    <div class="onb-file-picked" id="onbFilePicked">
                                        <span class="d-inline-flex align-items-center gap-2 text-truncate">
                                            <i class="fas fa-paperclip"></i>
                                            <span id="onbFileName"></span>
                                        </span>
                                        <button type="button" class="onb-file-clear" id="onbFileClear" aria-label="Remove file">
                                            <i class="fas fa-times"></i>
                                        </button>
                                    </div>
                                </div>

                                <div class="onb-nav-row">
                                    <button type="button" class="gfx-btn gfx-btn--outline" data-prev="2">
                                        <i class="fas fa-arrow-left"></i>
                                        <span>Back</span>
                                    </button>
                                    <button type="submit" name="submit_onboard" value="1" class="gfx-btn gfx-btn--primary gfx-btn--lg" id="onbSubmitBtn">
                                        <span>Reserve Launch Package</span>
                                        <i class="fas fa-arrow-right"></i>
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Right Sticky Live Summary Sidebar -->
            <div class="col-lg-4">
                <aside class="onb-sidebar">
                    <div class="onb-summary-card">
                        <div class="onb-summary-head">
                            <h3>Your Launch Summary</h3>
                            <span class="onb-summary-badge">Live</span>
                        </div>

                        <div class="onb-summary-kv">
                            <div class="onb-kv-item">
                                <small>Brand Stage</small>
                                <strong id="liveStageText"><?= $old['brand_stage'] === 'rebrand' ? 'Rebranding' : 'New Brand' ?></strong>
                            </div>
                            <div class="onb-kv-item">
                                <small>Timeline</small>
                                <strong id="liveTimelineText"><?= htmlspecialchars($old['timeline']) ?></strong>
                            </div>
                        </div>

                        <div class="onb-summary-section-label">Included Scope</div>
                        <ul class="onb-summary-list" id="liveSummaryList">
                            <?php foreach ($old['included'] as $inc): ?>
                            <li><i class="fas fa-check-circle"></i><span><?= htmlspecialchars($inc) ?></span></li>
                            <?php endforeach; ?>
                        </ul>

                        <div id="liveAddonsWrap" style="<?= empty($old['addons']) ? 'display:none;' : '' ?>">
                            <div class="onb-summary-section-label">Optional Add-Ons</div>
                            <ul class="onb-summary-list" id="liveAddonsList">
                                <?php foreach ($old['addons'] as $add): ?>
                                <li><i class="fas fa-plus-circle"></i><span><?= htmlspecialchars($add) ?></span></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>

                        <a href="#package-details" class="gfx-btn gfx-btn--outline gfx-btn--sm gfx-btn--block mt-2">
                            <i class="fas fa-list-ul"></i>
                            <span>See Full Deliverables</span>
                        </a>
                    </div>

                    <div class="onb-help-card">
                        <div>
                            <strong>Prefer to chat first?</strong>
                            <small>Direct reply on WhatsApp</small>
                        </div>
                        <a href="https://wa.me/923454568986?text=<?= rawurlencode('Hi Graphicafix! I have a question about the Startup & Brand Launch Package.') ?>"
                           target="_blank" class="gfx-btn gfx-btn--primary gfx-btn--sm">
                            <i class="fab fa-whatsapp"></i>
                            <span>WhatsApp</span>
                        </a>
                    </div>
                </aside>
            </div>

        </div>
    </div>
</section>

<!-- ════════ FULL PACKAGE DELIVERABLES (CLEAN REFERENCE BELOW FLOW) ════════ -->
<section class="gfx-section gfx-section--alt" id="package-details">
    <div class="container">
        <div class="gfx-section-head gfx-section-head--center">
            <div class="gfx-eyebrow"><span class="gfx-eyebrow__dot"></span> What's Included</div>
            <h2 class="gfx-section-title">4 Launch-Ready Pillars <span class="gfx-highlight">Under One Roof</span></h2>
            <p class="gfx-section-sub">Everything your startup or growing brand needs to launch cleanly without juggling multiple agencies.</p>
        </div>

        <div class="row g-4">
            <?php foreach ($package_pillars as $pillar): ?>
            <div class="col-md-6" data-aos="fade-up">
                <div class="gfx-card gfx-card--interactive">
                    <div class="d-flex align-items-center justify-content-between gap-2 mb-3">
                        <div class="gfx-icon-box"><i class="fas <?= htmlspecialchars($pillar['icon']) ?>"></i></div>
                        <span class="onb-mini-tag"><?= htmlspecialchars($pillar['badge']) ?> &bull; <?= htmlspecialchars($pillar['num']) ?></span>
                    </div>
                    <h3 style="font-size: 1.18rem; font-weight: 800; color: var(--gfx-primary); margin-bottom: 6px;">
                        <?= htmlspecialchars($pillar['title']) ?>
                    </h3>
                    <p style="font-size: 0.88rem; color: var(--gfx-muted); margin-bottom: 0;">
                        <?= htmlspecialchars($pillar['subtitle']) ?>
                    </p>
                    <ul class="onb-detail-list">
                        <?php foreach ($pillar['items'] as $item): ?>
                        <li><i class="fas fa-check-circle"></i><span><?= htmlspecialchars($item) ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<script>
(function () {
    const form         = document.getElementById('startupOnboardForm');
    if (!form) return;

    const panes        = [...form.querySelectorAll('.onb-step-pane')];
    const stepPills    = [...document.querySelectorAll('.onb-step-pill')];
    const progressFill = document.getElementById('onbProgressFill');
    const clientAlert  = document.getElementById('onbClientAlert');
    const alertText    = document.getElementById('onbClientAlertText');
    const submitBtn    = document.getElementById('onbSubmitBtn');

    const includedCbs  = form.querySelectorAll('.onb-included-cb');
    const addonCbs     = form.querySelectorAll('.onb-addon-cb');
    const stageRadios  = form.querySelectorAll('input[name="brand_stage"]');
    const tlRadios     = form.querySelectorAll('input[name="timeline"]');
    const sumList      = document.getElementById('liveSummaryList');
    const addonsWrap   = document.getElementById('liveAddonsWrap');
    const addonsList   = document.getElementById('liveAddonsList');
    const stageText    = document.getElementById('liveStageText');
    const tlText       = document.getElementById('liveTimelineText');

    let currentStep = <?= (int)$initial_step ?>;

    function escapeHtml(str) {
        const d = document.createElement('div');
        d.textContent = str;
        return d.innerHTML;
    }

    function showError(msg, focusEl) {
        if (!clientAlert || !alertText) return;
        alertText.textContent = msg;
        clientAlert.style.display = 'flex';
        if (focusEl) {
            focusEl.classList.add('onb-field-invalid');
            focusEl.focus();
        }
    }

    function clearError() {
        if (clientAlert) clientAlert.style.display = 'none';
        form.querySelectorAll('.onb-field-invalid').forEach(el => el.classList.remove('onb-field-invalid'));
    }

    function validateStep(step) {
        clearError();
        if (step === 1) {
            const anyChecked = [...includedCbs].some(c => c.checked);
            if (!anyChecked) {
                showError('Please select at least one package deliverable to continue.');
                return false;
            }
        }
        if (step === 2) {
            const fullName  = document.getElementById('full_name');
            const brandName = document.getElementById('brand_name');
            const email     = document.getElementById('email');
            const phone     = document.getElementById('phone');
            if (!fullName.value.trim())  { showError('Please enter your full name.', fullName); return false; }
            if (!brandName.value.trim()) { showError('Please enter your startup or brand name.', brandName); return false; }
            if (!email.value.trim() || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim())) {
                showError('Please enter a valid email address.', email);
                return false;
            }
            if (!phone.value.trim()) { showError('Please enter your WhatsApp or phone number.', phone); return false; }
        }
        if (step === 3) {
            const brief = document.getElementById('project_brief');
            if (!brief.value.trim() || brief.value.trim().length < 10) {
                showError('Please share at least a short sentence about your brand and goals (10+ characters).', brief);
                return false;
            }
        }
        return true;
    }

    function goToStep(step, skipValidation) {
        if (!skipValidation && step > currentStep) {
            for (let s = currentStep; s < step; s++) {
                if (!validateStep(s)) return;
            }
        } else {
            clearError();
        }

        currentStep = Math.max(1, Math.min(3, step));
        panes.forEach(p => p.classList.toggle('is-active', parseInt(p.dataset.step, 10) === currentStep));
        stepPills.forEach(pill => {
            const s = parseInt(pill.dataset.goto, 10);
            pill.classList.toggle('is-active', s === currentStep);
            pill.classList.toggle('is-done', s < currentStep);
            const num = pill.querySelector('.onb-step-num');
            if (num) num.innerHTML = s < currentStep ? '<i class="fas fa-check"></i>' : String(s);
        });
        if (progressFill) {
            progressFill.style.width = (currentStep / 3 * 100) + '%';
        }
        const anchor = document.getElementById('onboard-form');
        if (anchor && window.scrollY > anchor.offsetTop) {
            anchor.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    form.querySelectorAll('[data-next]').forEach(btn => {
        btn.addEventListener('click', () => goToStep(parseInt(btn.dataset.next, 10), false));
    });
    form.querySelectorAll('[data-prev]').forEach(btn => {
        btn.addEventListener('click', () => goToStep(parseInt(btn.dataset.prev, 10), true));
    });
    stepPills.forEach(pill => {
        pill.addEventListener('click', () => goToStep(parseInt(pill.dataset.goto, 10), false));
    });

    form.addEventListener('submit', e => {
        if (!validateStep(1)) { e.preventDefault(); goToStep(1, true); return; }
        if (!validateStep(2)) { e.preventDefault(); goToStep(2, true); return; }
        if (!validateStep(3)) { e.preventDefault(); return; }
        if (submitBtn) {
            setTimeout(() => {
                if (e.defaultPrevented) return;
                submitBtn.disabled = true;
                submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> <span>Submitting...</span>';
            }, 0);
        }
    });

    // Clear invalid state as user types
    form.querySelectorAll('input, textarea').forEach(el => {
        el.addEventListener('input', () => el.classList.remove('onb-field-invalid'));
    });

    // Live Summary Sync
    function updateSummary() {
        if (sumList) {
            const checkedInc = [...includedCbs].filter(c => c.checked).map(c => c.value);
            sumList.innerHTML = checkedInc.length
                ? checkedInc.map(v => '<li><i class="fas fa-check-circle"></i><span>' + escapeHtml(v) + '</span></li>').join('')
                : '<li><i class="fas fa-info-circle"></i><span>Select at least one deliverable</span></li>';
        }
        if (addonsWrap && addonsList) {
            const checkedAdd = [...addonCbs].filter(c => c.checked).map(c => c.value);
            if (checkedAdd.length) {
                addonsWrap.style.display = 'block';
                addonsList.innerHTML = checkedAdd.map(v => '<li><i class="fas fa-plus-circle"></i><span>' + escapeHtml(v) + '</span></li>').join('');
            } else {
                addonsWrap.style.display = 'none';
                addonsList.innerHTML = '';
            }
        }
        if (stageText) {
            const st = [...stageRadios].find(r => r.checked);
            stageText.textContent = (st && st.value === 'rebrand') ? 'Rebranding' : 'New Brand';
        }
        if (tlText) {
            const tl = [...tlRadios].find(r => r.checked);
            if (tl) tlText.textContent = tl.value;
        }
    }
    [...includedCbs, ...addonCbs, ...stageRadios, ...tlRadios].forEach(el => {
        el.addEventListener('change', updateSummary);
    });

    // File Upload Dropzone UX
    const fileInput  = document.getElementById('brand_file');
    const dropzone   = document.getElementById('onbDropzone');
    const filePicked = document.getElementById('onbFilePicked');
    const fileNameEl = document.getElementById('onbFileName');
    const fileClear  = document.getElementById('onbFileClear');

    function renderFile() {
        if (!fileInput || !filePicked || !fileNameEl) return;
        const f = fileInput.files && fileInput.files[0];
        if (f) {
            const kb = f.size < 1048576 ? Math.round(f.size / 1024) + ' KB' : (f.size / 1048576).toFixed(1) + ' MB';
            fileNameEl.textContent = f.name + ' (' + kb + ')';
            filePicked.style.display = 'flex';
        } else {
            filePicked.style.display = 'none';
            fileNameEl.textContent = '';
        }
    }
    if (fileInput) fileInput.addEventListener('change', renderFile);
    if (fileClear) fileClear.addEventListener('click', () => { fileInput.value = ''; renderFile(); });
    if (dropzone) {
        ['dragenter', 'dragover'].forEach(evt => dropzone.addEventListener(evt, () => dropzone.classList.add('is-dragover')));
        ['dragleave', 'drop'].forEach(evt => dropzone.addEventListener(evt, () => dropzone.classList.remove('is-dragover')));
    }

    // Initialize starting step & live summary
    goToStep(currentStep, true);
    updateSummary();
})();

function copyOnbRef(ref, btn) {
    navigator.clipboard.writeText(ref).then(() => {
        const orig = btn.textContent;
        btn.textContent = 'Copied!';
        setTimeout(() => { btn.textContent = orig; }, 1800);
    });
}
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>
