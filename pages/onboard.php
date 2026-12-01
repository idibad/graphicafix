<?php
error_reporting(0);
ini_set('display_errors', '0');

require_once __DIR__ . '/../core/config.php';

// ── Auto-provision package_onboardings table ─────────────────────────────────
if ($conn) {
    $conn->query("CREATE TABLE IF NOT EXISTS package_onboardings (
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
        'badge'    => 'Core Pillar',
        'icon'     => 'fa-palette',
        'title'    => 'Branding / Rebranding',
        'subtitle' => 'Start fresh or elevate your existing identity to stand out with clarity.',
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
        'badge'    => 'Core Pillar',
        'icon'     => 'fa-laptop-code',
        'title'    => 'General Business Website',
        'subtitle' => 'A fast, responsive, conversion-focused digital home for your brand.',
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
        'badge'    => 'Included Bonus',
        'icon'     => 'fa-bullhorn',
        'title'    => 'Social Media Launch Kit',
        'subtitle' => 'Look cohesive across every social platform from day one.',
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
        'badge'    => 'Included Bonus',
        'icon'     => 'fa-rocket',
        'title'    => 'SEO, Analytics & 30-Day Support',
        'subtitle' => 'Engineered to be discovered on Google and backed after go-live.',
        'items'    => [
            'Foundational on-page SEO (meta tags, sitemap & Schema.org markup)',
            'Google Analytics & Google Search Console integration',
            'Google Business Profile setup checklist & launch guidance',
            '30 days of priority post-launch technical support & tweaks'
        ]
    ]
];

$optional_addons = [
    'E-Commerce / Online Store'      => 'Product catalog, cart & payment gateway integration',
    'AI Chatbot / WhatsApp Auto'     => '24/7 automated lead qualification & instant FAQs',
    'Pitch Deck / Company Profile'   => 'Investor-ready or client-ready branded PDF deck',
    'Monthly Social / Ad Management' => 'Ongoing content calendar & paid growth campaigns'
];

// ── Handle Form Submission ───────────────────────────────────────────────────
$error_msg = '';
$submission_success = false;
$submitted_data = null;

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

    $spam_check = gfx_verify_form_submission($conn, 'startup_onboard', [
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
    ]);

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
        }
    } elseif ($full_name === '' || $brand_name === '' || $email === '' || $phone === '' || $project_brief === '') {
        $error_msg = 'Please complete all required fields marked with *.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error_msg = 'Please enter a valid email address.';
    } elseif (mb_strlen($project_brief) < 10) {
        $error_msg = 'Please share a quick sentence or two about your brand and goals (at least 10 characters).';
    } else {
        $attachment_path = null;
        if (!empty($_FILES['brand_file']['name']) && $_FILES['brand_file']['error'] === UPLOAD_ERR_OK) {
            $file = $_FILES['brand_file'];
            $max_size = 5 * 1024 * 1024;
            $allowed_ext = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png', 'webp', 'zip'];
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if ($file['size'] > $max_size) {
                $error_msg = 'Uploaded file must be 5 MB or smaller.';
            } elseif (!in_array($ext, $allowed_ext, true)) {
                $error_msg = 'Allowed file formats: PDF, DOC, DOCX, JPG, PNG, WEBP, or ZIP.';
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

        if ($error_msg === '' && $conn) {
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
                    $error_msg = 'Could not save your onboarding request right now. Please try again or message us directly on WhatsApp.';
                    $stmt->close();
                }
            } else {
                $error_msg = 'Unable to prepare your submission. Please try again or reach out via WhatsApp.';
            }
        }
    }
}

// ── SEO Parameters ───────────────────────────────────────────────────────────
$page_title       = "Startup & Brand Launch Package | Quick Onboarding – Graphicafix";
$meta_description = "Launch or rebrand your startup faster with Graphicafix's all-in-one package: Branding/Rebranding, General Website, Social Media Launch Kit, and SEO & 30-Day Support. Valid Dec 01 – Dec 20.";
$meta_keywords    = "startup package, branding and website package, rebranding package, startup launch bundle, brand onboarding, Graphicafix package";
$canonical_url    = "https://graphicafix.com/onboard";
$og_image         = "https://graphicafix.com/assets/images/packages/startup-launch-package.jpg";

include __DIR__ . '/../templates/header.php';
?>

<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

<style>
.pkg-page * {
    font-family: 'Poppins', Helvetica, Arial, sans-serif;
}

/* ── HERO SECTION (Aligned with Services / About / Contact) ── */
.pkg-hero {
    background: var(--primary);
    padding: 135px 0 72px;
    position: relative;
    overflow: hidden;
    color: #ffffff;
}
.pkg-hero::before {
    content: '';
    position: absolute;
    inset: 0;
    background-image:
        radial-gradient(circle at 80% 35%, rgba(182, 247, 99, 0.14) 0%, transparent 50%),
        radial-gradient(rgba(255, 255, 255, 0.1) 1px, transparent 1px);
    background-size: 100% 100%, 30px 30px;
    opacity: 0.7;
    pointer-events: none;
}
.pkg-hero-inner {
    position: relative;
    z-index: 2;
}
.pkg-eyebrow {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    background: rgba(182, 247, 99, 0.1);
    border: 1px solid rgba(182, 247, 99, 0.28);
    color: var(--accent);
    font-size: 0.68rem;
    font-weight: 700;
    letter-spacing: 2px;
    text-transform: uppercase;
    padding: 6px 16px;
    border-radius: 30px;
    margin-bottom: 18px;
}
.pkg-eyebrow-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--accent);
    box-shadow: 0 0 0 0 rgba(182, 247, 99, 0.7);
    animation: pkgPulse 2s infinite;
}
@keyframes pkgPulse {
    0%   { box-shadow: 0 0 0 0 rgba(182, 247, 99, 0.7); }
    70%  { box-shadow: 0 0 0 8px rgba(182, 247, 99, 0); }
    100% { box-shadow: 0 0 0 0 rgba(182, 247, 99, 0); }
}
.pkg-hero-title {
    font-size: clamp(2.1rem, 4.2vw, 3.35rem);
    font-weight: 800;
    color: #ffffff;
    line-height: 1.14;
    letter-spacing: -0.025em;
    margin-bottom: 16px;
}
.pkg-hero-title span {
    color: var(--accent);
}
.pkg-hero-sub {
    font-size: 1.02rem;
    font-weight: 300;
    color: rgba(255, 255, 255, 0.8);
    max-width: 590px;
    line-height: 1.72;
    margin-bottom: 24px;
}
.pkg-hero-highlights {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, max-content));
    gap: 10px 26px;
    margin-bottom: 30px;
}
.pkg-hero-hl-item {
    display: inline-flex;
    align-items: center;
    gap: 9px;
    font-size: 0.86rem;
    font-weight: 500;
    color: rgba(255, 255, 255, 0.92);
}
.pkg-hero-hl-item i {
    color: var(--accent);
    font-size: 0.8rem;
}
.pkg-hero-actions {
    display: flex;
    gap: 14px;
    flex-wrap: wrap;
    align-items: center;
}
.pkg-btn-primary {
    background: var(--accent);
    color: var(--primary) !important;
    font-weight: 700;
    padding: 12px 28px;
    border-radius: 50px;
    text-decoration: none !important;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    font-size: 0.88rem;
    transition: transform 0.2s ease, box-shadow 0.2s ease;
}
.pkg-btn-primary:hover {
    transform: translateY(-2px);
    box-shadow: 0 8px 24px rgba(182, 247, 99, 0.32);
    color: var(--primary) !important;
}
.pkg-btn-secondary {
    background: transparent;
    color: #ffffff !important;
    border: 1.5px solid rgba(255, 255, 255, 0.3);
    font-weight: 600;
    padding: 12px 26px;
    border-radius: 50px;
    text-decoration: none !important;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    font-size: 0.88rem;
    transition: all 0.2s ease;
}
.pkg-btn-secondary:hover {
    background: rgba(255, 255, 255, 0.1);
    border-color: #ffffff;
    color: #ffffff !important;
}
.pkg-btn-secondary i {
    color: var(--accent);
}

/* Poster Frame (Clean & Minimal) */
.pkg-poster-wrap {
    position: relative;
    max-width: 375px;
    margin: 0 auto;
}
.pkg-poster-frame {
    background: rgba(255, 255, 255, 0.08);
    border: 1px solid rgba(255, 255, 255, 0.18);
    border-radius: 22px;
    padding: 10px;
    box-shadow: 0 24px 54px rgba(0, 0, 0, 0.28);
    transition: transform 0.35s cubic-bezier(0.16, 1, 0.3, 1);
}
.pkg-poster-frame:hover {
    transform: translateY(-4px);
}
.pkg-poster-frame img {
    width: 100%;
    height: auto;
    border-radius: 14px;
    display: block;
}
.pkg-poster-pill {
    position: absolute;
    top: -12px;
    right: 18px;
    background: var(--accent);
    color: var(--primary);
    font-size: 0.65rem;
    font-weight: 800;
    letter-spacing: 1.2px;
    text-transform: uppercase;
    padding: 5px 14px;
    border-radius: 999px;
    box-shadow: 0 6px 18px rgba(0, 0, 0, 0.22);
}

/* ── LIME PROMO TICKER STRIP (Signature Graphicafix Motif) ── */
.pkg-ticker-strip {
    background: var(--accent);
    overflow: hidden;
    border-bottom: 1px solid rgba(2, 68, 66, 0.08);
}
.pkg-ticker-track {
    display: flex;
    width: max-content;
    animation: pkgTickerScroll 34s linear infinite;
}
.pkg-ticker-strip:hover .pkg-ticker-track {
    animation-play-state: paused;
}
@keyframes pkgTickerScroll {
    0%   { transform: translateX(0); }
    100% { transform: translateX(-50%); }
}
.pkg-ticker-chip {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    padding: 11px 28px;
    font-size: 0.78rem;
    font-weight: 700;
    color: var(--primary);
    border-right: 1px solid rgba(2, 68, 66, 0.12);
    flex-shrink: 0;
    white-space: nowrap;
}
.pkg-ticker-chip .chip-tag {
    background: var(--primary);
    color: var(--accent);
    font-size: 0.62rem;
    font-weight: 800;
    letter-spacing: 0.6px;
    text-transform: uppercase;
    padding: 2px 9px;
    border-radius: 20px;
}

/* ── EDITORIAL SECTION HEADERS (Aligned with index.php) ── */
.pkg-pill-badge {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 6px 16px;
    background: #ffffff;
    border: 1px solid rgba(2, 68, 66, 0.12);
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 700;
    letter-spacing: 0.12em;
    text-transform: uppercase;
    color: var(--primary);
    margin-bottom: 14px;
    box-shadow: 0 2px 8px rgba(2, 68, 66, 0.04);
}
.pkg-pill-badge .pill-dot {
    width: 7px;
    height: 7px;
    background: var(--accent);
    border-radius: 50%;
    box-shadow: 0 0 6px rgba(182, 247, 99, 0.9);
}
.pkg-section-title {
    font-size: clamp(1.85rem, 3.4vw, 2.65rem);
    font-weight: 800;
    color: #111111;
    letter-spacing: -0.03em;
    line-height: 1.18;
    margin-bottom: 12px;
}
.pkg-hl {
    position: relative;
    display: inline-block;
    color: var(--primary);
    z-index: 1;
}
.pkg-hl::after {
    content: '';
    position: absolute;
    left: -3%;
    bottom: 0.08em;
    width: 106%;
    height: 0.3em;
    background: var(--accent);
    z-index: -1;
    border-radius: 3px;
}
.pkg-section-sub {
    font-size: 0.96rem;
    font-weight: 300;
    color: #555555;
    line-height: 1.7;
    max-width: 620px;
}

/* ── DELIVERABLES SECTION (Matching index.php .service-clean-card) ── */
.pkg-deliverables {
    background: #F8FAF8;
    padding: 85px 0 80px;
    border-bottom: 1px solid #e8e8e8;
}
.pkg-pillar-card {
    position: relative;
    background: #ffffff;
    border: 1px solid rgba(2, 68, 66, 0.09);
    border-radius: 22px;
    padding: 32px 28px 28px;
    height: 100%;
    display: flex;
    flex-direction: column;
    box-shadow: 0 4px 20px -2px rgba(2, 68, 66, 0.04);
    transition: transform 0.3s cubic-bezier(0.16, 1, 0.3, 1), box-shadow 0.3s ease, border-color 0.3s ease;
    overflow: hidden;
}
.pkg-pillar-card::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    height: 3.5px;
    background: var(--accent);
    opacity: 0;
    transition: opacity 0.3s ease;
}
.pkg-pillar-card:hover {
    transform: translateY(-6px);
    border-color: rgba(2, 68, 66, 0.22);
    box-shadow: 0 20px 42px -10px rgba(2, 68, 66, 0.11);
}
.pkg-pillar-card:hover::before {
    opacity: 1;
}
.pkg-card-num {
    position: absolute;
    top: 24px;
    right: 26px;
    font-family: monospace;
    font-size: 13px;
    font-weight: 700;
    color: rgba(2, 68, 66, 0.24);
    letter-spacing: 1px;
}
.pkg-card-head {
    display: flex;
    align-items: center;
    gap: 14px;
    margin-bottom: 18px;
}
.pkg-icon-box {
    width: 54px;
    height: 54px;
    border-radius: 14px;
    background: rgba(182, 247, 99, 0.2);
    color: var(--primary);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.2rem;
    flex-shrink: 0;
    transition: all 0.3s ease;
}
.pkg-pillar-card:hover .pkg-icon-box {
    background: var(--primary);
    color: var(--accent);
    transform: scale(1.06);
}
.pkg-tag-chip {
    display: inline-block;
    font-size: 0.66rem;
    font-weight: 700;
    letter-spacing: 1.2px;
    text-transform: uppercase;
    padding: 4px 11px;
    border-radius: 20px;
    background: rgba(2, 68, 66, 0.06);
    color: var(--primary);
}
.pkg-pillar-card.is-bonus .pkg-tag-chip {
    background: rgba(182, 247, 99, 0.35);
    color: var(--primary);
}
.pkg-pillar-title {
    font-size: 1.18rem;
    font-weight: 700;
    color: var(--primary);
    margin-bottom: 6px;
    letter-spacing: -0.015em;
}
.pkg-pillar-sub {
    font-size: 0.85rem;
    font-weight: 300;
    color: #666666;
    line-height: 1.6;
    margin-bottom: 18px;
}
.pkg-check-list {
    list-style: none;
    padding: 0;
    margin: 0;
    display: flex;
    flex-direction: column;
    gap: 9px;
}
.pkg-check-list li {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    font-size: 0.84rem;
    font-weight: 400;
    color: #444444;
    line-height: 1.55;
}
.pkg-check-list li i {
    color: #10b981;
    font-size: 0.82rem;
    margin-top: 4px;
    flex-shrink: 0;
}

/* ── PROCESS BOX (Identical to services.php .process-box) ── */
.pkg-process-box {
    margin-top: 38px;
    background: #ffffff;
    border: 1px solid #e5e9e2;
    border-radius: 18px;
    padding: 30px;
    box-shadow: 0 4px 18px rgba(2, 68, 66, 0.03);
}
.pkg-process-title {
    font-size: 1.05rem;
    font-weight: 700;
    color: var(--primary);
    margin-bottom: 20px;
    display: flex;
    align-items: center;
    gap: 10px;
}
.pkg-process-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 24px;
}
.pkg-process-step {
    border-left: 2.5px solid var(--accent);
    padding-left: 16px;
}
.pkg-process-step-name {
    font-size: 0.9rem;
    font-weight: 700;
    color: var(--primary);
    margin-bottom: 4px;
}
.pkg-process-step-desc {
    font-size: 0.81rem;
    font-weight: 300;
    color: #666666;
    line-height: 1.55;
    margin: 0;
}

/* ── ONBOARDING SECTION (Aligned with contact.php + services.php) ── */
.pkg-onboard-section {
    padding: 85px 0 95px;
    background: #ffffff;
}

/* Featured Sticky Bundle Card (Matches services.php .pkg-card.featured) */
.pkg-bundle-sidebar {
    position: sticky;
    top: 100px;
    display: flex;
    flex-direction: column;
    gap: 20px;
}
.pkg-featured-card {
    background: var(--primary);
    border: 1.5px solid var(--primary);
    border-radius: 20px;
    padding: 34px 26px 28px;
    color: #ffffff;
    position: relative;
    box-shadow: 0 18px 44px rgba(2, 68, 66, 0.16);
}
.pkg-featured-pill {
    position: absolute;
    top: -12px;
    left: 50%;
    transform: translateX(-50%);
    background: var(--accent);
    color: var(--primary);
    font-size: 0.62rem;
    font-weight: 800;
    letter-spacing: 1.4px;
    text-transform: uppercase;
    padding: 4px 14px;
    border-radius: 20px;
    white-space: nowrap;
}
.pkg-featured-card h3 {
    font-size: 1.2rem;
    font-weight: 700;
    color: #ffffff;
    margin-bottom: 5px;
}
.pkg-featured-sub {
    font-size: 0.82rem;
    font-weight: 300;
    color: rgba(255, 255, 255, 0.72);
    margin-bottom: 18px;
}
.pkg-featured-divider {
    height: 1px;
    background: rgba(255, 255, 255, 0.12);
    margin: 16px 0;
}
.pkg-featured-label {
    font-size: 0.66rem;
    font-weight: 700;
    letter-spacing: 1.5px;
    text-transform: uppercase;
    color: var(--accent);
    margin-bottom: 10px;
}
.pkg-featured-list {
    list-style: none;
    padding: 0;
    margin: 0;
    display: flex;
    flex-direction: column;
    gap: 9px;
}
.pkg-featured-list li {
    display: flex;
    align-items: flex-start;
    gap: 9px;
    font-size: 0.83rem;
    font-weight: 300;
    color: rgba(255, 255, 255, 0.88);
    line-height: 1.45;
}
.pkg-featured-list li i {
    color: var(--accent);
    font-size: 0.78rem;
    margin-top: 3px;
    flex-shrink: 0;
}
.pkg-featured-meta {
    background: rgba(255, 255, 255, 0.06);
    border: 1px solid rgba(255, 255, 255, 0.1);
    border-radius: 12px;
    padding: 12px 14px;
    margin-top: 18px;
    font-size: 0.8rem;
}
.pkg-featured-meta-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 4px 0;
    color: rgba(255, 255, 255, 0.75);
}
.pkg-featured-meta-row strong {
    color: var(--accent);
    font-weight: 600;
}

/* Contact Info Card (Matches contact.php .info-card) */
.pkg-contact-card {
    background: #ffffff;
    border: 1px solid #ebebeb;
    border-radius: 18px;
    padding: 22px;
    display: flex;
    align-items: flex-start;
    gap: 16px;
    transition: all 0.28s ease;
    box-shadow: 0 4px 16px rgba(2, 68, 66, 0.03);
}
.pkg-contact-card:hover {
    border-color: var(--primary);
    transform: translateY(-3px);
    box-shadow: 0 12px 28px rgba(2, 68, 66, 0.07);
}
.pkg-contact-icon {
    width: 48px;
    height: 48px;
    border-radius: 14px;
    background: rgba(182, 247, 99, 0.18);
    color: var(--primary);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.25rem;
    flex-shrink: 0;
    transition: background 0.25s ease;
}
.pkg-contact-card:hover .pkg-contact-icon {
    background: var(--accent);
}
.pkg-contact-body h4 {
    font-size: 0.95rem;
    font-weight: 700;
    color: var(--primary);
    margin-bottom: 6px;
}
.pkg-contact-body a {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    font-size: 0.84rem;
    color: #555555;
    text-decoration: none;
    margin-bottom: 4px;
}
.pkg-contact-body a:hover {
    color: var(--primary);
    font-weight: 600;
}

/* Main Onboarding Form Card (Matches contact.php .form-wrapper) */
.pkg-form-wrapper {
    background: #ffffff;
    border-radius: 24px;
    padding: 40px;
    box-shadow: 0 20px 50px rgba(2, 68, 66, 0.05);
    border: 1px solid #ebebeb;
}
.pkg-form-head {
    margin-bottom: 28px;
    padding-bottom: 18px;
    border-bottom: 1px solid #f0f0f0;
}
.pkg-form-head h3 {
    font-size: 1.55rem;
    font-weight: 800;
    color: var(--primary);
    margin-bottom: 6px;
}
.pkg-form-head p {
    color: #666666;
    font-size: 0.88rem;
    font-weight: 300;
    margin: 0;
}
.pkg-step-label {
    font-size: 0.72rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 1.4px;
    color: var(--primary);
    margin: 26px 0 14px;
    display: flex;
    align-items: center;
    gap: 10px;
}
.pkg-step-label:first-of-type {
    margin-top: 0;
}
.pkg-step-num {
    width: 24px;
    height: 24px;
    border-radius: 7px;
    background: rgba(182, 247, 99, 0.35);
    color: var(--primary);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 0.72rem;
    font-weight: 800;
}

/* Brand Stage Selector */
.pkg-stage-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 12px;
    margin-bottom: 20px;
}
.pkg-stage-opt {
    position: relative;
    cursor: pointer;
    margin: 0;
}
.pkg-stage-opt input {
    position: absolute;
    opacity: 0;
    pointer-events: none;
}
.pkg-stage-box {
    border: 1.5px solid #e5e7eb;
    border-radius: 14px;
    padding: 15px 16px;
    display: flex;
    align-items: center;
    gap: 12px;
    background: #f9fafb;
    transition: all 0.22s ease;
}
.pkg-stage-box i {
    width: 38px;
    height: 38px;
    border-radius: 10px;
    background: rgba(182, 247, 99, 0.2);
    color: var(--primary);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 0.95rem;
    flex-shrink: 0;
    transition: all 0.22s ease;
}
.pkg-stage-box strong {
    display: block;
    font-size: 0.88rem;
    color: var(--primary);
}
.pkg-stage-box small {
    display: block;
    font-size: 0.75rem;
    font-weight: 300;
    color: #666666;
}
.pkg-stage-opt input:checked + .pkg-stage-box {
    border-color: var(--primary);
    background: #ffffff;
    box-shadow: 0 8px 20px rgba(2, 68, 66, 0.08);
}
.pkg-stage-opt input:checked + .pkg-stage-box i {
    background: var(--primary);
    color: var(--accent);
}

/* Selectable Deliverables & Add-ons */
.pkg-check-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 10px;
}
.pkg-check-opt {
    position: relative;
    cursor: pointer;
    margin: 0;
}
.pkg-check-opt input {
    position: absolute;
    opacity: 0;
    pointer-events: none;
}
.pkg-check-box-card {
    border: 1.5px solid #e5e7eb;
    border-radius: 12px;
    padding: 12px 14px;
    display: flex;
    align-items: flex-start;
    gap: 10px;
    background: #f9fafb;
    transition: all 0.2s ease;
    height: 100%;
}
.pkg-check-tick {
    width: 19px;
    height: 19px;
    border-radius: 6px;
    border: 1.5px solid #cbd5e1;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 9px;
    color: transparent;
    background: #ffffff;
    margin-top: 2px;
    flex-shrink: 0;
    transition: all 0.2s ease;
}
.pkg-check-opt input:checked + .pkg-check-box-card {
    border-color: var(--primary);
    background: #ffffff;
    box-shadow: 0 4px 12px rgba(2, 68, 66, 0.06);
}
.pkg-check-opt input:checked + .pkg-check-box-card .pkg-check-tick {
    background: var(--primary);
    border-color: var(--primary);
    color: var(--accent);
}
.pkg-check-title {
    font-size: 0.84rem;
    font-weight: 600;
    color: var(--primary);
    display: block;
    line-height: 1.35;
}
.pkg-check-desc {
    font-size: 0.74rem;
    font-weight: 300;
    color: #666666;
    display: block;
    margin-top: 2px;
    line-height: 1.4;
}

/* Inputs (Exact contact.php tokens) */
.pkg-field label {
    display: block;
    font-size: 0.84rem;
    font-weight: 600;
    color: var(--primary);
    margin-bottom: 7px;
}
.pkg-field label .req {
    color: #ef4444;
}
.pkg-control {
    width: 100%;
    border: 1.5px solid #e5e7eb;
    border-radius: 12px;
    padding: 13px 16px;
    font-size: 0.9rem;
    color: #1f2937;
    background: #f9fafb;
    transition: all 0.2s ease;
    outline: none;
}
.pkg-control:focus {
    border-color: var(--primary);
    box-shadow: 0 0 0 4px rgba(2, 68, 66, 0.09);
    background: #ffffff;
}
textarea.pkg-control {
    min-height: 112px;
    resize: vertical;
}
.pkg-file-note {
    font-size: 0.75rem;
    font-weight: 300;
    color: #777777;
    margin-top: 5px;
}

/* Submit Button (Exact contact.php hover flip) */
.pkg-submit-btn {
    width: 100%;
    background: var(--primary);
    color: #ffffff;
    border: none;
    padding: 14px 30px;
    border-radius: 50px;
    font-weight: 700;
    font-size: 0.95rem;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
    transition: all 0.22s ease;
}
.pkg-submit-btn:hover {
    background: var(--accent);
    color: var(--primary);
    transform: translateY(-2px);
    box-shadow: 0 10px 24px rgba(2, 68, 66, 0.14);
}

.pkg-alert-error {
    background: #fee2e2;
    border: 1px solid #fecaca;
    color: #dc2626;
    border-radius: 12px;
    padding: 14px 18px;
    margin-bottom: 22px;
    font-size: 0.88rem;
    font-weight: 500;
    display: flex;
    align-items: center;
    gap: 10px;
}

/* Success State */
.pkg-success-box {
    background: #ffffff;
    border: 1.5px solid var(--primary);
    border-radius: 24px;
    padding: 44px 36px;
    text-align: center;
    box-shadow: 0 20px 50px rgba(2, 68, 66, 0.08);
}
.pkg-success-icon {
    width: 72px;
    height: 72px;
    border-radius: 50%;
    background: var(--accent);
    color: var(--primary);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 28px;
    margin-bottom: 18px;
}
.pkg-ref-badge {
    display: inline-block;
    background: #f7f9f5;
    border: 1px dashed var(--primary);
    color: var(--primary);
    font-weight: 700;
    padding: 7px 18px;
    border-radius: 30px;
    font-size: 0.86rem;
    margin: 8px 0 22px;
}
.pkg-success-list {
    text-align: left;
    background: #f7f9f5;
    border: 1px solid #e8e8e8;
    border-radius: 16px;
    padding: 18px 20px;
    margin: 0 auto 26px;
    max-width: 520px;
    font-size: 0.86rem;
}
.pkg-success-list div {
    display: flex;
    justify-content: space-between;
    gap: 14px;
    padding: 7px 0;
    border-bottom: 1px solid #e8e8e8;
}
.pkg-success-list div:last-child {
    border-bottom: none;
}

/* Responsive */
@media (max-width: 991.98px) {
    .pkg-hero { padding: 112px 0 56px; }
    .pkg-poster-wrap { margin-top: 34px; }
    .pkg-process-grid { grid-template-columns: 1fr; gap: 18px; }
    .pkg-bundle-sidebar { position: static; margin-bottom: 24px; }
}
@media (max-width: 575.98px) {
    .pkg-hero-highlights,
    .pkg-stage-grid,
    .pkg-check-grid { grid-template-columns: 1fr; }
    .pkg-form-wrapper { padding: 26px 20px; }
    .pkg-deliverables,
    .pkg-onboard-section { padding: 60px 0; }
}
</style>

<div class="pkg-page">

    <!-- ════════ HERO SECTION ════════ -->
    <section class="pkg-hero">
        <div class="container pkg-hero-inner">
            <div class="row align-items-center g-5">
                <div class="col-lg-7" data-aos="fade-up">
                    <div class="pkg-eyebrow">
                        <span class="pkg-eyebrow-dot"></span>
                        <span>New Package &bull; Valid <?= htmlspecialchars($promo_window) ?></span>
                    </div>
                    <h1 class="pkg-hero-title">
                        Startup &amp; Brand<br><span>Launch Package</span>
                    </h1>
                    <p class="pkg-hero-sub">
                        Everything a startup or growing brand needs to launch cleanly or rebrand with confidence — combining visual identity, a custom responsive website, social launch assets, and post-launch SEO support under one agile roof.
                    </p>

                    <div class="pkg-hero-highlights">
                        <div class="pkg-hero-hl-item"><i class="fas fa-check-circle"></i> Branding / Rebranding</div>
                        <div class="pkg-hero-hl-item"><i class="fas fa-check-circle"></i> General Business Website</div>
                        <div class="pkg-hero-hl-item"><i class="fas fa-check-circle"></i> Social Media Launch Kit</div>
                        <div class="pkg-hero-hl-item"><i class="fas fa-check-circle"></i> SEO &amp; 30-Day Support</div>
                    </div>

                    <div class="pkg-hero-actions">
                        <a href="#onboard-form" class="pkg-btn-primary">
                            <span>Start Quick Onboarding</span>
                            <i class="fas fa-arrow-right"></i>
                        </a>
                        <a href="https://wa.me/923454568986?text=<?= rawurlencode('Hi Graphicafix! I want to book the Startup & Brand Launch Package (Dec 01 - Dec 20).') ?>"
                           target="_blank" class="pkg-btn-secondary">
                            <i class="fab fa-whatsapp"></i>
                            <span>Message Us to Book</span>
                        </a>
                    </div>
                </div>

                <div class="col-lg-5" data-aos="zoom-in">
                    <div class="pkg-poster-wrap">
                        <span class="pkg-poster-pill">Grow Faster With Us</span>
                        <div class="pkg-poster-frame">
                            <img src="<?= BASE_URL ?>assets/images/packages/startup-launch-package.jpg"
                                 alt="Graphicafix New Startup and Brand Launch Package — Valid Dec 01 to Dec 20">
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- ════════ LIME TICKER STRIP ════════ -->
    <div class="pkg-ticker-strip">
        <div class="pkg-ticker-track">
            <?php
            $ticker_items = [
                ['NEW PACKAGE', 'Valid Dec 01 – Dec 20'],
                ['CORE 01',     'Branding / Rebranding'],
                ['CORE 02',     'General Business Website'],
                ['BONUS 01',    'Social Media Launch Kit'],
                ['BONUS 02',    'SEO, Analytics & 30-Day Support'],
                ['BOOK NOW',    'WhatsApp: 0345 4568986']
            ];
            for ($rep = 0; $rep < 4; $rep++):
                foreach ($ticker_items as $ti):
            ?>
            <div class="pkg-ticker-chip">
                <span class="chip-tag"><?= htmlspecialchars($ti[0]) ?></span>
                <span><?= htmlspecialchars($ti[1]) ?></span>
            </div>
            <?php endforeach; endfor; ?>
        </div>
    </div>

    <!-- ════════ PACKAGE DELIVERABLES ════════ -->
    <section class="pkg-deliverables" id="package-details">
        <div class="container">
            <div class="text-center mb-5" data-aos="fade-up">
                <div class="pkg-pill-badge">
                    <span class="pill-dot"></span>
                    <span>All-in-One Launch Bundle</span>
                </div>
                <h2 class="pkg-section-title">
                    4 Launch-Ready Pillars <span class="pkg-hl">Under One Roof</span>
                </h2>
                <p class="pkg-section-sub mx-auto mb-0">
                    Designed for founders, startups, and brands that want a cohesive identity and high-performing website without juggling multiple agencies.
                </p>
            </div>

            <div class="row g-4">
                <?php foreach ($package_pillars as $idx => $pillar): ?>
                <div class="col-lg-6" data-aos="fade-up" data-aos-delay="<?= $idx * 60 ?>">
                    <div class="pkg-pillar-card <?= $idx >= 2 ? 'is-bonus' : '' ?>">
                        <span class="pkg-card-num"><?= htmlspecialchars($pillar['num']) ?></span>
                        <div class="pkg-card-head">
                            <div class="pkg-icon-box">
                                <i class="fas <?= htmlspecialchars($pillar['icon']) ?>"></i>
                            </div>
                            <span class="pkg-tag-chip"><?= htmlspecialchars($pillar['badge']) ?></span>
                        </div>
                        <h3 class="pkg-pillar-title"><?= htmlspecialchars($pillar['title']) ?></h3>
                        <p class="pkg-pillar-sub"><?= htmlspecialchars($pillar['subtitle']) ?></p>
                        <ul class="pkg-check-list">
                            <?php foreach ($pillar['items'] as $item): ?>
                            <li>
                                <i class="fas fa-check-circle"></i>
                                <span><?= htmlspecialchars($item) ?></span>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <!-- Delivery Process Row (Exact services.php pattern) -->
            <div class="pkg-process-box" data-aos="fade-up">
                <div class="pkg-process-title">
                    <i class="fas fa-stream"></i>
                    <span>Simple 3-Step Onboarding &amp; Delivery Flow</span>
                </div>
                <div class="pkg-process-grid">
                    <div class="pkg-process-step">
                        <div class="pkg-process-step-name">1. Quick 2-Minute Brief</div>
                        <p class="pkg-process-step-desc">Complete the lightweight onboarding form below with your brand stage, scope, and goals.</p>
                    </div>
                    <div class="pkg-process-step">
                        <div class="pkg-process-step-name">2. Discovery Call Within 24h</div>
                        <p class="pkg-process-step-desc">We connect on WhatsApp or call to finalize your creative direction, timeline, and offer slot.</p>
                    </div>
                    <div class="pkg-process-step">
                        <div class="pkg-process-step-name">3. Design, Build &amp; Go Live</div>
                        <p class="pkg-process-step-desc">We craft your brand identity, website, and launch kit — delivered with 30 days of support.</p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- ════════ ONBOARDING FORM SECTION ════════ -->
    <section class="pkg-onboard-section" id="onboard-form">
        <div class="container">
            <div class="text-center mb-5" data-aos="fade-up">
                <div class="pkg-pill-badge">
                    <span class="pill-dot"></span>
                    <span>Quick Client Onboarding</span>
                </div>
                <h2 class="pkg-section-title">
                    Reserve Your <span class="pkg-hl">Launch Package</span>
                </h2>
                <p class="pkg-section-sub mx-auto mb-0">
                    Share a few quick details below — no payment required today. We'll follow up within 24 hours with your tailored kickoff plan.
                </p>
            </div>

            <div class="row g-4 align-items-start">

                <!-- Left Sticky Sidebar: Live Featured Card + Direct Contact Card -->
                <div class="col-lg-4">
                    <div class="pkg-bundle-sidebar">
                        <div class="pkg-featured-card">
                            <span class="pkg-featured-pill"><i class="fas fa-star me-1"></i> Valid <?= htmlspecialchars($promo_window) ?></span>
                            <h3><?= htmlspecialchars($package_title) ?></h3>
                            <p class="pkg-featured-sub">Customize your checklist on the right — your summary updates live.</p>

                            <div class="pkg-featured-divider"></div>

                            <div class="pkg-featured-label">Included Scope</div>
                            <ul class="pkg-featured-list" id="liveSummaryList">
                                <?php foreach ($old['included'] as $inc): ?>
                                <li><i class="fas fa-check"></i><span><?= htmlspecialchars($inc) ?></span></li>
                                <?php endforeach; ?>
                            </ul>

                            <div id="liveAddonsWrap" style="<?= empty($old['addons']) ? 'display:none;' : '' ?> margin-top:14px;">
                                <div class="pkg-featured-label">Optional Add-Ons</div>
                                <ul class="pkg-featured-list" id="liveAddonsList">
                                    <?php foreach ($old['addons'] as $add): ?>
                                    <li><i class="fas fa-plus"></i><span><?= htmlspecialchars($add) ?></span></li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>

                            <div class="pkg-featured-meta">
                                <div class="pkg-featured-meta-row">
                                    <span>Brand Mode</span>
                                    <strong id="liveStageText"><?= $old['brand_stage'] === 'rebrand' ? 'Rebranding' : 'New Brand' ?></strong>
                                </div>
                                <div class="pkg-featured-meta-row">
                                    <span>Offer Window</span>
                                    <strong><?= htmlspecialchars($promo_window) ?></strong>
                                </div>
                                <div class="pkg-featured-meta-row">
                                    <span>Kickoff Reply</span>
                                    <strong>Within 24 Hours</strong>
                                </div>
                            </div>
                        </div>

                        <!-- Direct WhatsApp & Email Card (Matches contact.php .info-card) -->
                        <div class="pkg-contact-card">
                            <div class="pkg-contact-icon">
                                <i class="fab fa-whatsapp"></i>
                            </div>
                            <div class="pkg-contact-body">
                                <h4>Prefer Direct WhatsApp?</h4>
                                <a href="https://wa.me/923454568986?text=<?= rawurlencode('Hi Graphicafix! I have a question about the Startup & Brand Launch Package.') ?>" target="_blank">
                                    <img src="https://flagcdn.com/w20/pk.png" width="20" height="14" alt="PK" style="border-radius:2px; object-fit:cover;">
                                    <span>+92 345 4568986</span>
                                </a>
                                <br>
                                <a href="https://wa.me/447903442499" target="_blank">
                                    <img src="https://flagcdn.com/w20/gb.png" width="20" height="14" alt="UK" style="border-radius:2px; object-fit:cover;">
                                    <span>+44 7903 442499</span>
                                </a>
                                <br>
                                <a href="mailto:contact@graphicafix.com" style="margin-top:2px;">
                                    <i class="fas fa-envelope" style="color:var(--primary); font-size:0.78rem;"></i>
                                    <span>contact@graphicafix.com</span>
                                </a>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Right Main Form Card -->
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
                        <div class="pkg-success-box" data-aos="zoom-in">
                            <div class="pkg-success-icon">
                                <i class="fas fa-check"></i>
                            </div>
                            <h3 style="font-size:1.7rem; font-weight:800; color:var(--primary); margin-bottom:8px;">
                                Onboarding Received, <?= htmlspecialchars($submitted_data['full_name']) ?>!
                            </h3>
                            <p style="color:#666; font-weight:300; max-width:480px; margin:0 auto 10px; line-height:1.65;">
                                We've logged your brief for <strong style="color:var(--primary); font-weight:600;"><?= htmlspecialchars($submitted_data['brand_name']) ?></strong> and reserved your promo slot. Our team will reach out within 24 hours.
                            </p>
                            <div class="pkg-ref-badge">
                                Reference ID: <?= htmlspecialchars($submitted_data['reference_id']) ?>
                            </div>

                            <div class="pkg-success-list">
                                <div>
                                    <span style="color:#666;">Package</span>
                                    <strong style="color:var(--primary);"><?= htmlspecialchars($package_title) ?></strong>
                                </div>
                                <div>
                                    <span style="color:#666;">Brand Stage</span>
                                    <strong><?= htmlspecialchars($wa_stage) ?></strong>
                                </div>
                                <div>
                                    <span style="color:#666;">Included</span>
                                    <strong style="text-align:right;"><?= htmlspecialchars(implode(', ', $submitted_data['included'])) ?></strong>
                                </div>
                                <?php if (!empty($submitted_data['addons'])): ?>
                                <div>
                                    <span style="color:#666;">Add-Ons</span>
                                    <strong style="text-align:right;"><?= htmlspecialchars(implode(', ', $submitted_data['addons'])) ?></strong>
                                </div>
                                <?php endif; ?>
                                <div>
                                    <span style="color:#666;">Target Timeline</span>
                                    <strong><?= htmlspecialchars($submitted_data['timeline']) ?></strong>
                                </div>
                            </div>

                            <div class="d-flex flex-wrap justify-content-center gap-3">
                                <a href="<?= htmlspecialchars($wa_url) ?>" target="_blank" class="pkg-btn-primary">
                                    <i class="fab fa-whatsapp"></i>
                                    <span>Fast-Track on WhatsApp</span>
                                </a>
                                <a href="<?= BASE_URL ?>" class="pkg-btn-secondary" style="color:var(--primary) !important; border-color:rgba(2,68,66,0.25);">
                                    <span>Back to Home</span>
                                </a>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="pkg-form-wrapper">
                            <div class="pkg-form-head">
                                <h3>Quick Client Onboarding</h3>
                                <p>Tell us the essentials about your startup or brand — takes under 2 minutes.</p>
                            </div>

                            <?php if ($error_msg !== ''): ?>
                            <div class="pkg-alert-error">
                                <i class="fas fa-exclamation-circle"></i>
                                <span><?= htmlspecialchars($error_msg) ?></span>
                            </div>
                            <?php endif; ?>

                            <form method="POST" action="#onboard-form" enctype="multipart/form-data" id="startupOnboardForm">
                                <?= gfx_render_anti_spam_fields('startup_onboard') ?>

                                <!-- 01: Brand Stage & Scope -->
                                <div class="pkg-step-label"><span class="pkg-step-num">01</span> Brand Stage &amp; Package Scope</div>

                                <div class="pkg-stage-grid">
                                    <label class="pkg-stage-opt">
                                        <input type="radio" name="brand_stage" value="new_brand" <?= $old['brand_stage'] === 'new_brand' ? 'checked' : '' ?>>
                                        <div class="pkg-stage-box">
                                            <i class="fas fa-seedling"></i>
                                            <div>
                                                <strong>New Brand / Startup</strong>
                                                <small>Starting fresh with a new visual identity</small>
                                            </div>
                                        </div>
                                    </label>
                                    <label class="pkg-stage-opt">
                                        <input type="radio" name="brand_stage" value="rebrand" <?= $old['brand_stage'] === 'rebrand' ? 'checked' : '' ?>>
                                        <div class="pkg-stage-box">
                                            <i class="fas fa-sync-alt"></i>
                                            <div>
                                                <strong>Rebranding Existing Brand</strong>
                                                <small>Refreshing our current identity &amp; site</small>
                                            </div>
                                        </div>
                                    </label>
                                </div>

                                <div class="mb-3">
                                    <label style="display:block; font-size:0.84rem; font-weight:600; color:var(--primary); margin-bottom:8px;">
                                        Included Package Deliverables <small style="color:#777; font-weight:300;">(all 4 included by default)</small>
                                    </label>
                                    <div class="pkg-check-grid">
                                        <?php foreach ($package_pillars as $p): ?>
                                        <label class="pkg-check-opt">
                                            <input type="checkbox"
                                                   name="included_items[]"
                                                   value="<?= htmlspecialchars($p['key']) ?>"
                                                   class="onb-included-cb"
                                                   <?= in_array($p['key'], $old['included'], true) ? 'checked' : '' ?>>
                                            <div class="pkg-check-box-card">
                                                <span class="pkg-check-tick"><i class="fas fa-check"></i></span>
                                                <span>
                                                    <span class="pkg-check-title"><?= htmlspecialchars($p['title']) ?></span>
                                                    <span class="pkg-check-desc"><?= htmlspecialchars($p['badge']) ?></span>
                                                </span>
                                            </div>
                                        </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>

                                <div class="mb-4">
                                    <label style="display:block; font-size:0.84rem; font-weight:600; color:var(--primary); margin-bottom:8px;">
                                        Optional Add-Ons <small style="color:#777; font-weight:300;">(select if needed)</small>
                                    </label>
                                    <div class="pkg-check-grid">
                                        <?php foreach ($optional_addons as $addon_name => $addon_desc): ?>
                                        <label class="pkg-check-opt">
                                            <input type="checkbox"
                                                   name="addon_items[]"
                                                   value="<?= htmlspecialchars($addon_name) ?>"
                                                   class="onb-addon-cb"
                                                   <?= in_array($addon_name, $old['addons'], true) ? 'checked' : '' ?>>
                                            <div class="pkg-check-box-card">
                                                <span class="pkg-check-tick"><i class="fas fa-check"></i></span>
                                                <span>
                                                    <span class="pkg-check-title"><?= htmlspecialchars($addon_name) ?></span>
                                                    <span class="pkg-check-desc"><?= htmlspecialchars($addon_desc) ?></span>
                                                </span>
                                            </div>
                                        </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>

                                <!-- 02: Founder & Brand Info -->
                                <div class="pkg-step-label"><span class="pkg-step-num">02</span> Your Contact &amp; Brand Info</div>

                                <div class="row g-3 mb-3">
                                    <div class="col-md-6 pkg-field">
                                        <label for="full_name">Full Name <span class="req">*</span></label>
                                        <input type="text" id="full_name" name="full_name" class="pkg-control"
                                               placeholder="e.g. Ali Raza" required value="<?= $old['full_name'] ?>">
                                    </div>
                                    <div class="col-md-6 pkg-field">
                                        <label for="brand_name">Startup / Brand Name <span class="req">*</span></label>
                                        <input type="text" id="brand_name" name="brand_name" class="pkg-control"
                                               placeholder="e.g. Nova Studio" required value="<?= $old['brand_name'] ?>">
                                    </div>
                                    <div class="col-md-6 pkg-field">
                                        <label for="email">Email Address <span class="req">*</span></label>
                                        <input type="email" id="email" name="email" class="pkg-control"
                                               placeholder="you@yourbrand.com" required value="<?= $old['email'] ?>">
                                    </div>
                                    <div class="col-md-6 pkg-field">
                                        <label for="phone">WhatsApp / Phone Number <span class="req">*</span></label>
                                        <input type="tel" id="phone" name="phone" class="pkg-control"
                                               placeholder="+92 3XX XXXXXXX" required value="<?= $old['phone'] ?>">
                                    </div>
                                    <div class="col-md-6 pkg-field">
                                        <label for="industry">Industry / Niche</label>
                                        <input type="text" id="industry" name="industry" class="pkg-control"
                                               placeholder="e.g. Tech SaaS, Fashion, Real Estate" value="<?= $old['industry'] ?>">
                                    </div>
                                    <div class="col-md-6 pkg-field">
                                        <label for="existing_link">Current Website or Social Handle <small style="color:#777; font-weight:300;">(optional)</small></label>
                                        <input type="text" id="existing_link" name="existing_link" class="pkg-control"
                                               placeholder="e.g. @yourbrand or yourbrand.com" value="<?= $old['existing_link'] ?>">
                                    </div>
                                </div>

                                <!-- 03: Timeline & Quick Brief -->
                                <div class="pkg-step-label"><span class="pkg-step-num">03</span> Timeline &amp; Quick Brief</div>

                                <div class="row g-3 mb-3">
                                    <div class="col-md-6 pkg-field">
                                        <label for="timeline">Target Launch Timeline</label>
                                        <select id="timeline" name="timeline" class="pkg-control">
                                            <?php
                                            $timelines = ['ASAP (Urgent)', '2-4 Weeks', '1-2 Months', 'Flexible'];
                                            foreach ($timelines as $tl):
                                            ?>
                                            <option value="<?= htmlspecialchars($tl) ?>" <?= $old['timeline'] === $tl ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($tl) ?>
                                            </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-6 pkg-field">
                                        <label for="budget_range">Estimated Budget Range</label>
                                        <select id="budget_range" name="budget_range" class="pkg-control">
                                            <?php
                                            $budgets = ["Let's Discuss", 'Under $500 / PKR 150k', '$500 – $1,200 / PKR 150k – 350k', '$1,200 – $2,500', '$2,500+'];
                                            foreach ($budgets as $bg):
                                            ?>
                                            <option value="<?= htmlspecialchars($bg) ?>" <?= $old['budget_range'] === $bg ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($bg) ?>
                                            </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>

                                <div class="pkg-field mb-3">
                                    <label for="project_brief">Tell us about your brand &amp; goals <span class="req">*</span></label>
                                    <textarea id="project_brief" name="project_brief" class="pkg-control" required
                                              placeholder="What does your startup/brand offer, who is your audience, and what would you love to achieve with this package?"><?= $old['project_brief'] ?></textarea>
                                </div>

                                <div class="pkg-field mb-4">
                                    <label for="brand_file">Existing Logo, Pitch Deck, or Inspiration <small style="color:#777; font-weight:300;">(optional)</small></label>
                                    <input type="file" id="brand_file" name="brand_file" class="pkg-control"
                                           accept=".pdf,.doc,.docx,.jpg,.jpeg,.png,.webp,.zip">
                                    <div class="pkg-file-note">PDF, DOC/DOCX, JPG, PNG, WEBP, or ZIP up to 5 MB.</div>
                                </div>

                                <button type="submit" name="submit_onboard" value="1" class="pkg-submit-btn">
                                    <span>Submit Onboarding &amp; Reserve Package</span>
                                    <i class="fas fa-arrow-right"></i>
                                </button>
                                <p class="text-center mt-3 mb-0" style="font-size:0.78rem; font-weight:300; color:#777;">
                                    <i class="fas fa-lock me-1" style="color:var(--primary);"></i>
                                    No payment required today &bull; Free 15-minute kickoff consultation included.
                                </p>
                            </form>
                        </div>
                    <?php endif; ?>
                </div>

            </div>
        </div>
    </section>

</div>

<script>
(function () {
    const includedCbs = document.querySelectorAll('.onb-included-cb');
    const addonCbs    = document.querySelectorAll('.onb-addon-cb');
    const stageRadios = document.querySelectorAll('input[name="brand_stage"]');
    const sumList     = document.getElementById('liveSummaryList');
    const addonsWrap  = document.getElementById('liveAddonsWrap');
    const addonsList  = document.getElementById('liveAddonsList');
    const stageText   = document.getElementById('liveStageText');

    function escapeHtml(str) {
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    function updateSummary() {
        if (sumList) {
            const checkedInc = [...includedCbs].filter(c => c.checked).map(c => c.value);
            if (checkedInc.length === 0) {
                sumList.innerHTML = '<li><i class="fas fa-info-circle"></i><span>Select at least one pillar</span></li>';
            } else {
                sumList.innerHTML = checkedInc.map(v =>
                    '<li><i class="fas fa-check"></i><span>' + escapeHtml(v) + '</span></li>'
                ).join('');
            }
        }
        if (addonsWrap && addonsList) {
            const checkedAdd = [...addonCbs].filter(c => c.checked).map(c => c.value);
            if (checkedAdd.length > 0) {
                addonsWrap.style.display = 'block';
                addonsList.innerHTML = checkedAdd.map(v =>
                    '<li><i class="fas fa-plus"></i><span>' + escapeHtml(v) + '</span></li>'
                ).join('');
            } else {
                addonsWrap.style.display = 'none';
                addonsList.innerHTML = '';
            }
        }
        if (stageText) {
            const activeStage = [...stageRadios].find(r => r.checked);
            stageText.textContent = (activeStage && activeStage.value === 'rebrand') ? 'Rebranding' : 'New Brand';
        }
    }

    includedCbs.forEach(cb => cb.addEventListener('change', updateSummary));
    addonCbs.forEach(cb => cb.addEventListener('change', updateSummary));
    stageRadios.forEach(r => r.addEventListener('change', updateSummary));
})();
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>
