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
        'key'      => 'Branding / Rebranding',
        'badge'    => 'Core Pillar 01',
        'icon'     => 'fa-palette',
        'title'    => 'Branding / Rebranding',
        'subtitle' => 'Start fresh or refresh your identity to stand out.',
        'items'    => [
            'Primary & secondary logo suite (multiple concepts & revisions)',
            'Curated brand color palette & typography pairing',
            'Concise Brand Style Guide for consistent usage',
            'Business card, letterhead & brand stationery essentials',
            'Print-ready & web-ready vector source files (SVG, PNG, PDF)'
        ]
    ],
    [
        'key'      => 'General Website',
        'badge'    => 'Core Pillar 02',
        'icon'     => 'fa-laptop-code',
        'title'    => 'General Business Website',
        'subtitle' => 'A fast, conversion-ready home for your brand online.',
        'items'    => [
            'Custom responsive 5–7 page website (Home, About, Services, Contact & more)',
            'Mobile-first modern UI/UX tailored to your new brand identity',
            'Lead capture contact form & one-click WhatsApp chat integration',
            'Performance optimization, SSL setup & clean semantic code',
            'Smooth domain/hosting connection & live launch handover'
        ]
    ],
    [
        'key'      => 'Social Media Launch Kit',
        'badge'    => 'Included Extra #1',
        'icon'     => 'fa-bullhorn',
        'title'    => 'Social Media Launch Kit',
        'subtitle' => 'Show up looking sharp across every channel from day one.',
        'items'    => [
            'Matching profile avatars & cover banners (Instagram, Facebook, LinkedIn)',
            '6 custom branded launch post & story templates',
            'Cohesive Instagram highlight covers & visual grid direction',
            'Editable source templates so your team can post effortlessly'
        ]
    ],
    [
        'key'      => 'SEO, Analytics & 30-Day Support',
        'badge'    => 'Included Extra #2',
        'icon'     => 'fa-rocket',
        'title'    => 'SEO, Analytics & 30-Day Launch Support',
        'subtitle' => 'Built to be found on Google and backed after launch.',
        'items'    => [
            'Foundational on-page SEO (meta titles, descriptions, sitemap & schema)',
            'Google Analytics & Google Search Console integration',
            'Google Business Profile setup checklist & launch guidance',
            '30 days of priority post-launch technical support & minor tweaks'
        ]
    ]
];

$optional_addons = [
    'E-Commerce / Online Store'     => 'Product catalog, cart & payment gateway integration',
    'AI Chatbot / WhatsApp Auto'    => '24/7 automated lead qualification & instant FAQs',
    'Pitch Deck / Company Profile'  => 'Investor-ready or client-ready branded PDF deck',
    'Monthly Social / Ad Management'=> 'Ongoing content calendar & paid growth campaigns'
];

// ── Handle Form Submission ───────────────────────────────────────────────────
$error_msg = '';
$submission_success = false;
$submitted_data = null;

// Preserve sticky form values on validation error
$old = [
    'brand_stage'   => 'new_brand',
    'full_name'     => '',
    'brand_name'    => '',
    'email'         => '',
    'phone'         => '',
    'industry'      => '',
    'existing_link' => '',
    'timeline'      => '2-4 Weeks',
    'budget_range'  => 'Let\'s Discuss',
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
    $budget_range  = $clean($_POST['budget_range'] ?? 'Let\'s Discuss');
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

    // Anti-Spam Security Shield Verification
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
        // Optional file upload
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

                    // Build plain-text summary (avoid raw http:// in project_requests to stay clear of legacy auto-spam regex)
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

                    // Sync into project_requests if table exists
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

                    // Sync into CRM leads table if it exists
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

                    // Send email notifications (non-blocking)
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
.onb-page {
    font-family: 'Poppins', Helvetica, Arial, sans-serif;
    background: #F8FAF8;
    color: #111827;
}
.onb-page * {
    font-family: 'Poppins', Helvetica, Arial, sans-serif;
}

/* ── Hero Section ── */
.onb-hero {
    position: relative;
    background: linear-gradient(135deg, #024442 0%, #01312f 58%, #024442 100%);
    padding: 132px 0 82px;
    overflow: hidden;
    color: #ffffff;
}
.onb-hero::before {
    content: '';
    position: absolute;
    inset: 0;
    background-image:
        radial-gradient(circle at 82% 24%, rgba(182, 247, 99, 0.22) 0%, transparent 46%),
        radial-gradient(circle at 12% 85%, rgba(182, 247, 99, 0.12) 0%, transparent 45%),
        linear-gradient(to right, rgba(255,255,255,0.03) 1px, transparent 1px),
        linear-gradient(to bottom, rgba(255,255,255,0.03) 1px, transparent 1px);
    background-size: 100% 100%, 100% 100%, 44px 44px, 44px 44px;
    pointer-events: none;
}
.onb-hero-inner {
    position: relative;
    z-index: 2;
}
.onb-promo-pill {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    background: rgba(182, 247, 99, 0.16);
    border: 1px solid rgba(182, 247, 99, 0.45);
    color: #B6F763;
    padding: 7px 18px;
    border-radius: 999px;
    font-size: 13px;
    font-weight: 600;
    letter-spacing: 0.03em;
    margin-bottom: 22px;
}
.onb-promo-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: #B6F763;
    box-shadow: 0 0 0 0 rgba(182, 247, 99, 0.7);
    animation: onbPulse 2s infinite;
}
@keyframes onbPulse {
    0% { box-shadow: 0 0 0 0 rgba(182, 247, 99, 0.7); }
    70% { box-shadow: 0 0 0 9px rgba(182, 247, 99, 0); }
    100% { box-shadow: 0 0 0 0 rgba(182, 247, 99, 0); }
}
.onb-hero-title {
    font-size: clamp(2.15rem, 4.4vw, 3.6rem);
    font-weight: 800;
    line-height: 1.12;
    letter-spacing: -0.03em;
    margin-bottom: 18px;
    color: #ffffff;
}
.onb-hero-title span {
    color: #B6F763;
}
.onb-hero-sub {
    font-size: 1.03rem;
    line-height: 1.72;
    color: rgba(255, 255, 255, 0.84);
    max-width: 570px;
    margin-bottom: 26px;
}
.onb-hero-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 30px;
}
.onb-hero-chip {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    background: rgba(255, 255, 255, 0.08);
    border: 1px solid rgba(255, 255, 255, 0.16);
    color: #f8fafc;
    padding: 8px 14px;
    border-radius: 10px;
    font-size: 13px;
    font-weight: 500;
}
.onb-hero-chip i {
    color: #B6F763;
}
.onb-hero-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 14px;
    align-items: center;
}
.onb-btn-lime {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    background: #B6F763;
    color: #024442 !important;
    font-weight: 700;
    font-size: 15px;
    padding: 14px 30px;
    border-radius: 999px;
    text-decoration: none !important;
    border: 2px solid #B6F763;
    box-shadow: 0 10px 26px rgba(0, 0, 0, 0.22);
    transition: all 0.25s ease;
}
.onb-btn-lime:hover {
    background: #c7fb82;
    transform: translateY(-2px);
    box-shadow: 0 14px 30px rgba(182, 247, 99, 0.3);
}
.onb-btn-ghost {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    background: rgba(255, 255, 255, 0.08);
    color: #ffffff !important;
    font-weight: 600;
    font-size: 15px;
    padding: 14px 26px;
    border-radius: 999px;
    text-decoration: none !important;
    border: 1.5px solid rgba(255, 255, 255, 0.3);
    transition: all 0.25s ease;
}
.onb-btn-ghost:hover {
    background: rgba(255, 255, 255, 0.16);
    border-color: #B6F763;
    transform: translateY(-2px);
}
.onb-btn-ghost i {
    color: #B6F763;
}

/* Poster visual card */
.onb-poster-wrap {
    position: relative;
    max-width: 410px;
    margin: 0 auto;
}
.onb-poster-card {
    background: rgba(255, 255, 255, 0.1);
    border: 1px solid rgba(182, 247, 99, 0.35);
    border-radius: 24px;
    padding: 12px;
    box-shadow: 0 28px 60px rgba(0, 0, 0, 0.35);
    backdrop-filter: blur(8px);
}
.onb-poster-card img {
    width: 100%;
    height: auto;
    border-radius: 16px;
    display: block;
}
.onb-poster-float {
    position: absolute;
    bottom: -16px;
    left: 20px;
    right: 20px;
    background: #ffffff;
    color: #024442;
    border-radius: 14px;
    padding: 12px 18px;
    box-shadow: 0 14px 32px rgba(2, 68, 66, 0.22);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    font-size: 12.5px;
}
.onb-poster-float strong {
    display: block;
    font-size: 13.5px;
    color: #024442;
}
.onb-poster-float span {
    color: #475569;
}
.onb-poster-tag {
    background: #024442;
    color: #B6F763;
    font-weight: 700;
    font-size: 11px;
    padding: 5px 11px;
    border-radius: 999px;
    white-space: nowrap;
}

/* ── Package Deliverables Section ── */
.onb-section {
    padding: 82px 0;
}
.onb-eyebrow {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    font-size: 12px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.12em;
    color: #024442;
    background: rgba(182, 247, 99, 0.45);
    padding: 6px 14px;
    border-radius: 999px;
    margin-bottom: 14px;
}
.onb-heading {
    font-size: clamp(1.75rem, 3.2vw, 2.55rem);
    font-weight: 800;
    color: #024442;
    letter-spacing: -0.025em;
    margin-bottom: 12px;
}
.onb-sub {
    color: #475569;
    font-size: 0.98rem;
    line-height: 1.7;
    max-width: 650px;
}

.onb-pillar-card {
    background: #ffffff;
    border: 1.5px solid rgba(2, 68, 66, 0.09);
    border-radius: 20px;
    padding: 28px;
    height: 100%;
    transition: all 0.28s cubic-bezier(0.16, 1, 0.3, 1);
    box-shadow: 0 6px 24px rgba(2, 68, 66, 0.04);
    display: flex;
    flex-direction: column;
}
.onb-pillar-card:hover {
    transform: translateY(-4px);
    border-color: #024442;
    box-shadow: 0 18px 38px rgba(2, 68, 66, 0.11);
}
.onb-pillar-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 18px;
}
.onb-pillar-icon {
    width: 52px;
    height: 52px;
    border-radius: 14px;
    background: #024442;
    color: #B6F763;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 20px;
    flex-shrink: 0;
}
.onb-pillar-badge {
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    padding: 5px 12px;
    border-radius: 999px;
    background: rgba(2, 68, 66, 0.07);
    color: #024442;
}
.onb-pillar-card.is-extra .onb-pillar-badge {
    background: rgba(182, 247, 99, 0.45);
    color: #024442;
}
.onb-pillar-title {
    font-size: 1.22rem;
    font-weight: 700;
    color: #0f172a;
    margin-bottom: 6px;
}
.onb-pillar-subtitle {
    font-size: 0.88rem;
    color: #64748b;
    margin-bottom: 18px;
}
.onb-pillar-list {
    list-style: none;
    padding: 0;
    margin: 0;
    display: flex;
    flex-direction: column;
    gap: 10px;
}
.onb-pillar-list li {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    font-size: 0.89rem;
    color: #334155;
    line-height: 1.5;
}
.onb-pillar-list li i {
    color: #024442;
    background: #B6F763;
    width: 20px;
    height: 20px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 10px;
    margin-top: 2px;
    flex-shrink: 0;
}

/* ── 3-Step Strip ── */
.onb-steps-strip {
    margin-top: 40px;
    background: #024442;
    color: #ffffff;
    border-radius: 22px;
    padding: 32px;
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 24px;
}
.onb-step-item {
    display: flex;
    gap: 14px;
    align-items: flex-start;
}
.onb-step-num {
    width: 38px;
    height: 38px;
    border-radius: 12px;
    background: #B6F763;
    color: #024442;
    font-weight: 800;
    font-size: 14px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}
.onb-step-item h4 {
    font-size: 0.98rem;
    font-weight: 700;
    margin: 0 0 4px 0;
    color: #ffffff;
}
.onb-step-item p {
    font-size: 0.84rem;
    color: rgba(255, 255, 255, 0.78);
    margin: 0;
    line-height: 1.55;
}

/* ── Onboarding Form Section ── */
.onb-form-section {
    padding: 30px 0 96px;
}
.onb-summary-card {
    background: #024442;
    color: #ffffff;
    border-radius: 22px;
    padding: 30px;
    position: sticky;
    top: 100px;
    box-shadow: 0 20px 44px rgba(2, 68, 66, 0.16);
}
.onb-summary-card h3 {
    font-size: 1.3rem;
    font-weight: 700;
    color: #ffffff;
    margin-bottom: 6px;
}
.onb-summary-sub {
    font-size: 0.86rem;
    color: rgba(255, 255, 255, 0.76);
    margin-bottom: 20px;
}
.onb-summary-divider {
    height: 1px;
    background: rgba(255, 255, 255, 0.14);
    margin: 18px 0;
}
.onb-summary-list {
    list-style: none;
    padding: 0;
    margin: 0;
    display: flex;
    flex-direction: column;
    gap: 10px;
}
.onb-summary-list li {
    display: flex;
    align-items: center;
    gap: 10px;
    font-size: 0.88rem;
    color: #f1f5f9;
}
.onb-summary-list li i {
    color: #B6F763;
    font-size: 13px;
}
.onb-summary-meta {
    background: rgba(255, 255, 255, 0.08);
    border: 1px solid rgba(182, 247, 99, 0.25);
    border-radius: 14px;
    padding: 14px 16px;
    margin-top: 20px;
    font-size: 0.84rem;
}
.onb-summary-meta div {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 4px 0;
}
.onb-summary-meta strong {
    color: #B6F763;
}
.onb-wa-direct {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
    width: 100%;
    margin-top: 18px;
    padding: 12px 18px;
    border-radius: 12px;
    background: rgba(182, 247, 99, 0.14);
    border: 1px solid rgba(182, 247, 99, 0.4);
    color: #B6F763 !important;
    font-weight: 600;
    font-size: 0.88rem;
    text-decoration: none !important;
    transition: all 0.2s ease;
}
.onb-wa-direct:hover {
    background: #B6F763;
    color: #024442 !important;
}

/* Main Form Card */
.onb-form-card {
    background: #ffffff;
    border: 1.5px solid rgba(2, 68, 66, 0.1);
    border-radius: 24px;
    padding: 36px;
    box-shadow: 0 14px 40px rgba(2, 68, 66, 0.06);
}
.onb-form-header {
    margin-bottom: 28px;
    padding-bottom: 18px;
    border-bottom: 1px solid #e2e8f0;
}
.onb-form-header h2 {
    font-size: 1.6rem;
    font-weight: 800;
    color: #024442;
    margin-bottom: 6px;
}
.onb-form-header p {
    font-size: 0.9rem;
    color: #64748b;
    margin: 0;
}
.onb-group-label {
    font-size: 0.78rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.09em;
    color: #024442;
    margin: 24px 0 14px;
    display: flex;
    align-items: center;
    gap: 8px;
}
.onb-group-label:first-of-type {
    margin-top: 0;
}
.onb-group-label span {
    width: 22px;
    height: 22px;
    border-radius: 6px;
    background: #B6F763;
    color: #024442;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 11px;
    font-weight: 800;
}

/* Toggle Pills for Brand Stage */
.onb-stage-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 12px;
    margin-bottom: 18px;
}
.onb-stage-option {
    position: relative;
    cursor: pointer;
    margin: 0;
}
.onb-stage-option input {
    position: absolute;
    opacity: 0;
    pointer-events: none;
}
.onb-stage-box {
    border: 1.5px solid #cbd5e1;
    border-radius: 14px;
    padding: 15px 16px;
    display: flex;
    align-items: center;
    gap: 12px;
    background: #ffffff;
    transition: all 0.2s ease;
}
.onb-stage-box i {
    width: 38px;
    height: 38px;
    border-radius: 10px;
    background: rgba(2, 68, 66, 0.07);
    color: #024442;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 16px;
    flex-shrink: 0;
}
.onb-stage-box strong {
    display: block;
    font-size: 0.92rem;
    color: #0f172a;
}
.onb-stage-box small {
    display: block;
    font-size: 0.77rem;
    color: #64748b;
}
.onb-stage-option input:checked + .onb-stage-box {
    border-color: #024442;
    background: rgba(182, 247, 99, 0.16);
    box-shadow: 0 6px 18px rgba(2, 68, 66, 0.08);
}
.onb-stage-option input:checked + .onb-stage-box i {
    background: #024442;
    color: #B6F763;
}

/* Selectable Check Chips */
.onb-check-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 10px;
}
.onb-check-card {
    position: relative;
    cursor: pointer;
    margin: 0;
}
.onb-check-card input {
    position: absolute;
    opacity: 0;
    pointer-events: none;
}
.onb-check-inner {
    border: 1.5px solid #e2e8f0;
    border-radius: 12px;
    padding: 12px 14px;
    display: flex;
    align-items: flex-start;
    gap: 10px;
    background: #f8fafc;
    transition: all 0.2s ease;
    height: 100%;
}
.onb-check-box {
    width: 20px;
    height: 20px;
    border-radius: 6px;
    border: 1.5px solid #94a3b8;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 10px;
    color: transparent;
    background: #ffffff;
    margin-top: 2px;
    flex-shrink: 0;
    transition: all 0.2s ease;
}
.onb-check-card input:checked + .onb-check-inner {
    border-color: #024442;
    background: #ffffff;
    box-shadow: 0 4px 12px rgba(2, 68, 66, 0.07);
}
.onb-check-card input:checked + .onb-check-inner .onb-check-box {
    background: #024442;
    border-color: #024442;
    color: #B6F763;
}
.onb-check-title {
    font-size: 0.87rem;
    font-weight: 600;
    color: #0f172a;
    display: block;
    line-height: 1.3;
}
.onb-check-desc {
    font-size: 0.75rem;
    color: #64748b;
    display: block;
    margin-top: 2px;
    line-height: 1.4;
}

/* Inputs */
.onb-field label {
    display: block;
    font-size: 0.84rem;
    font-weight: 600;
    color: #1e293b;
    margin-bottom: 6px;
}
.onb-field label .req {
    color: #dc2626;
}
.onb-input,
.onb-select,
.onb-textarea {
    width: 100%;
    padding: 12px 15px;
    border: 1.5px solid #cbd5e1;
    border-radius: 12px;
    font-size: 0.9rem;
    color: #0f172a;
    background: #ffffff;
    transition: all 0.2s ease;
    outline: none;
}
.onb-input:focus,
.onb-select:focus,
.onb-textarea:focus {
    border-color: #024442;
    box-shadow: 0 0 0 3px rgba(2, 68, 66, 0.1);
}
.onb-textarea {
    min-height: 112px;
    resize: vertical;
}
.onb-file-hint {
    font-size: 0.76rem;
    color: #64748b;
    margin-top: 5px;
}

.onb-submit-btn {
    width: 100%;
    padding: 15px 28px;
    border-radius: 999px;
    background: #024442;
    color: #ffffff;
    border: none;
    font-size: 1rem;
    font-weight: 700;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
    box-shadow: 0 10px 26px rgba(2, 68, 66, 0.22);
    transition: all 0.25s ease;
}
.onb-submit-btn:hover {
    background: #035a57;
    transform: translateY(-2px);
    box-shadow: 0 14px 30px rgba(2, 68, 66, 0.3);
}
.onb-submit-btn i {
    color: #B6F763;
}

.onb-alert-error {
    background: #fef2f2;
    border: 1px solid #fecaca;
    color: #b91c1c;
    border-radius: 14px;
    padding: 14px 18px;
    margin-bottom: 22px;
    font-size: 0.88rem;
    display: flex;
    align-items: center;
    gap: 10px;
}

/* Success State */
.onb-success-card {
    background: #ffffff;
    border: 2px solid #024442;
    border-radius: 24px;
    padding: 44px 36px;
    text-align: center;
    box-shadow: 0 20px 50px rgba(2, 68, 66, 0.1);
}
.onb-success-icon {
    width: 74px;
    height: 74px;
    border-radius: 50%;
    background: #B6F763;
    color: #024442;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 32px;
    margin-bottom: 18px;
}
.onb-ref-pill {
    display: inline-block;
    background: #f1f5f9;
    border: 1px dashed #024442;
    color: #024442;
    font-weight: 700;
    padding: 8px 18px;
    border-radius: 999px;
    font-size: 0.9rem;
    margin: 10px 0 22px;
}
.onb-success-summary {
    text-align: left;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 16px;
    padding: 20px;
    margin: 0 auto 24px;
    max-width: 520px;
    font-size: 0.88rem;
}
.onb-success-summary div {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    padding: 7px 0;
    border-bottom: 1px solid #e2e8f0;
}
.onb-success-summary div:last-child {
    border-bottom: none;
}

/* Responsive */
@media (max-width: 991.98px) {
    .onb-hero { padding: 112px 0 64px; }
    .onb-poster-wrap { margin-top: 38px; }
    .onb-steps-strip { grid-template-columns: 1fr; }
    .onb-summary-card { position: static; margin-bottom: 24px; }
}
@media (max-width: 575.98px) {
    .onb-stage-grid,
    .onb-check-grid { grid-template-columns: 1fr; }
    .onb-form-card { padding: 24px 18px; }
}
</style>

<div class="onb-page">

    <!-- ════════ HERO SECTION ════════ -->
    <section class="onb-hero">
        <div class="container onb-hero-inner">
            <div class="row align-items-center g-5">
                <div class="col-lg-7" data-aos="fade-up">
                    <div class="onb-promo-pill">
                        <span class="onb-promo-dot"></span>
                        <span>NEW PACKAGE &bull; Valid <?= htmlspecialchars($promo_window) ?></span>
                    </div>
                    <h1 class="onb-hero-title">
                        Startup &amp; Brand <span>Launch Package</span>
                    </h1>
                    <p class="onb-hero-sub">
                        Everything a startup or growing brand needs to look unforgettable and go live fast — combining <strong>Branding / Rebranding</strong>, a custom <strong>General Website</strong>, a <strong>Social Media Launch Kit</strong>, and <strong>SEO &amp; 30-Day Support</strong> in one streamlined bundle.
                    </p>

                    <div class="onb-hero-chips">
                        <span class="onb-hero-chip"><i class="fas fa-palette"></i> Branding / Rebranding</span>
                        <span class="onb-hero-chip"><i class="fas fa-laptop-code"></i> General Website</span>
                        <span class="onb-hero-chip"><i class="fas fa-bullhorn"></i> Social Media Launch Kit</span>
                        <span class="onb-hero-chip"><i class="fas fa-rocket"></i> SEO &amp; 30-Day Support</span>
                    </div>

                    <div class="onb-hero-actions">
                        <a href="#onboard-form" class="onb-btn-lime">
                            <span>Start Quick Onboarding</span>
                            <i class="fas fa-arrow-down"></i>
                        </a>
                        <a href="https://wa.me/923454568986?text=<?= rawurlencode('Hi Graphicafix! I want to book the New Startup & Brand Launch Package (Dec 01 - Dec 20).') ?>"
                           target="_blank" class="onb-btn-ghost">
                            <i class="fab fa-whatsapp"></i>
                            <span>Message Us to Book</span>
                        </a>
                    </div>
                </div>

                <div class="col-lg-5" data-aos="zoom-in">
                    <div class="onb-poster-wrap">
                        <div class="onb-poster-card">
                            <img src="<?= BASE_URL ?>assets/images/packages/startup-launch-package.jpg"
                                 alt="Graphicafix New Startup and Brand Launch Package — Valid Dec 01 to Dec 20">
                        </div>
                        <div class="onb-poster-float">
                            <div>
                                <strong>Grow Faster With Us</strong>
                                <span>Limited booking window: <?= htmlspecialchars($promo_window) ?></span>
                            </div>
                            <span class="onb-poster-tag">All-in-One</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- ════════ PACKAGE BREAKDOWN ════════ -->
    <section class="onb-section" id="package-details">
        <div class="container">
            <div class="row align-items-end mb-5">
                <div class="col-lg-7">
                    <span class="onb-eyebrow"><i class="fas fa-gift"></i> What's Inside The Package</span>
                    <h2 class="onb-heading">4 Launch-Ready Pillars Under One Roof</h2>
                    <p class="onb-sub mb-0">
                        Built specifically for founders, startups, and brands ready to launch cleanly or rebrand with confidence — without juggling multiple freelancers.
                    </p>
                </div>
                <div class="col-lg-5 text-lg-end mt-3 mt-lg-0">
                    <a href="#onboard-form" class="onb-btn-lime" style="padding: 12px 24px; font-size: 14px;">
                        <span>Book This Package</span>
                        <i class="fas fa-arrow-right"></i>
                    </a>
                </div>
            </div>

            <div class="row g-4">
                <?php foreach ($package_pillars as $idx => $pillar): ?>
                <div class="col-lg-6" data-aos="fade-up" data-aos-delay="<?= $idx * 60 ?>">
                    <div class="onb-pillar-card <?= $idx >= 2 ? 'is-extra' : '' ?>">
                        <div class="onb-pillar-top">
                            <div class="onb-pillar-icon">
                                <i class="fas <?= htmlspecialchars($pillar['icon']) ?>"></i>
                            </div>
                            <span class="onb-pillar-badge"><?= htmlspecialchars($pillar['badge']) ?></span>
                        </div>
                        <h3 class="onb-pillar-title"><?= htmlspecialchars($pillar['title']) ?></h3>
                        <p class="onb-pillar-subtitle"><?= htmlspecialchars($pillar['subtitle']) ?></p>
                        <ul class="onb-pillar-list">
                            <?php foreach ($pillar['items'] as $item): ?>
                            <li>
                                <i class="fas fa-check"></i>
                                <span><?= htmlspecialchars($item) ?></span>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <!-- 3-Step Onboarding Flow -->
            <div class="onb-steps-strip" data-aos="fade-up">
                <div class="onb-step-item">
                    <div class="onb-step-num">01</div>
                    <div>
                        <h4>2-Minute Onboarding</h4>
                        <p>Fill out the simple brief below with your brand details and goals.</p>
                    </div>
                </div>
                <div class="onb-step-item">
                    <div class="onb-step-num">02</div>
                    <div>
                        <h4>Discovery &amp; Kickoff Call</h4>
                        <p>We connect within 24 hours via WhatsApp or call to lock scope &amp; timeline.</p>
                    </div>
                </div>
                <div class="onb-step-item">
                    <div class="onb-step-num">03</div>
                    <div>
                        <h4>Design, Build &amp; Launch</h4>
                        <p>We craft your brand identity, website, and launch kit ready for growth.</p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- ════════ SIMPLE ONBOARDING FORM ════════ -->
    <section class="onb-form-section" id="onboard-form">
        <div class="container">
            <div class="row g-4 align-items-start">

                <!-- Left Sticky Live Bundle Summary -->
                <div class="col-lg-4">
                    <div class="onb-summary-card">
                        <span style="display:inline-block; background:#B6F763; color:#024442; font-size:11px; font-weight:800; padding:4px 12px; border-radius:999px; text-transform:uppercase; letter-spacing:0.06em; margin-bottom:12px;">
                            Your Selected Bundle
                        </span>
                        <h3><?= htmlspecialchars($package_title) ?></h3>
                        <p class="onb-summary-sub">Tailored for startups &amp; brands. Customize your checklist on the right.</p>

                        <div class="onb-summary-divider"></div>

                        <div style="font-size:11.5px; text-transform:uppercase; letter-spacing:0.08em; color:rgba(255,255,255,0.65); font-weight:700; margin-bottom:10px;">
                            Included Scope
                        </div>
                        <ul class="onb-summary-list" id="liveSummaryList">
                            <?php foreach ($old['included'] as $inc): ?>
                            <li><i class="fas fa-check-circle"></i> <span><?= htmlspecialchars($inc) ?></span></li>
                            <?php endforeach; ?>
                        </ul>

                        <div id="liveAddonsWrap" style="<?= empty($old['addons']) ? 'display:none;' : '' ?> margin-top:14px;">
                            <div style="font-size:11.5px; text-transform:uppercase; letter-spacing:0.08em; color:#B6F763; font-weight:700; margin-bottom:8px;">
                                Optional Add-Ons
                            </div>
                            <ul class="onb-summary-list" id="liveAddonsList">
                                <?php foreach ($old['addons'] as $add): ?>
                                <li><i class="fas fa-plus-circle"></i> <span><?= htmlspecialchars($add) ?></span></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>

                        <div class="onb-summary-meta">
                            <div><span>Offer Valid</span><strong><?= htmlspecialchars($promo_window) ?></strong></div>
                            <div><span>Mode</span><strong id="liveStageText"><?= $old['brand_stage'] === 'rebrand' ? 'Rebranding' : 'New Brand' ?></strong></div>
                            <div><span>Response Time</span><strong>Under 24 Hours</strong></div>
                        </div>

                        <a href="https://wa.me/923454568986?text=<?= rawurlencode('Hi Graphicafix! I have a quick question about the Startup & Brand Launch Package.') ?>"
                           target="_blank" class="onb-wa-direct">
                            <i class="fab fa-whatsapp"></i>
                            <span>Prefer WhatsApp? 0345 4568986</span>
                        </a>
                    </div>
                </div>

                <!-- Right Simple Onboarding Form or Confirmation -->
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
                        <div class="onb-success-card" data-aos="zoom-in">
                            <div class="onb-success-icon">
                                <i class="fas fa-check"></i>
                            </div>
                            <h2 style="font-size:1.8rem; font-weight:800; color:#024442; margin-bottom:8px;">
                                You're Onboarded, <?= htmlspecialchars($submitted_data['full_name']) ?>!
                            </h2>
                            <p style="color:#475569; max-width:500px; margin:0 auto 10px;">
                                We've received your brief for <strong><?= htmlspecialchars($submitted_data['brand_name']) ?></strong> and reserved your promo inquiry. Our team will reach out within 24 hours.
                            </p>
                            <div class="onb-ref-pill">
                                Ref ID: <?= htmlspecialchars($submitted_data['reference_id']) ?>
                            </div>

                            <div class="onb-success-summary">
                                <div>
                                    <span style="color:#64748b;">Package</span>
                                    <strong style="color:#024442;"><?= htmlspecialchars($package_title) ?></strong>
                                </div>
                                <div>
                                    <span style="color:#64748b;">Brand Type</span>
                                    <strong><?= htmlspecialchars($wa_stage) ?></strong>
                                </div>
                                <div>
                                    <span style="color:#64748b;">Included</span>
                                    <strong style="text-align:right;"><?= htmlspecialchars(implode(', ', $submitted_data['included'])) ?></strong>
                                </div>
                                <?php if (!empty($submitted_data['addons'])): ?>
                                <div>
                                    <span style="color:#64748b;">Add-Ons</span>
                                    <strong style="text-align:right;"><?= htmlspecialchars(implode(', ', $submitted_data['addons'])) ?></strong>
                                </div>
                                <?php endif; ?>
                                <div>
                                    <span style="color:#64748b;">Target Timeline</span>
                                    <strong><?= htmlspecialchars($submitted_data['timeline']) ?></strong>
                                </div>
                            </div>

                            <div class="d-flex flex-wrap justify-content-center gap-3">
                                <a href="<?= htmlspecialchars($wa_url) ?>" target="_blank" class="onb-btn-lime">
                                    <i class="fab fa-whatsapp"></i>
                                    <span>Fast-Track on WhatsApp</span>
                                </a>
                                <a href="<?= BASE_URL ?>" class="onb-btn-ghost" style="color:#024442 !important; border-color:rgba(2,68,66,0.25); background:#f8fafc;">
                                    <span>Back to Home</span>
                                </a>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="onb-form-card">
                            <div class="onb-form-header">
                                <h2>Quick Client Onboarding Form</h2>
                                <p>Takes less than 2 minutes. Share the essentials and we'll prepare your custom kickoff plan.</p>
                            </div>

                            <?php if ($error_msg !== ''): ?>
                            <div class="onb-alert-error">
                                <i class="fas fa-exclamation-circle"></i>
                                <span><?= htmlspecialchars($error_msg) ?></span>
                            </div>
                            <?php endif; ?>

                            <form method="POST" action="#onboard-form" enctype="multipart/form-data" id="startupOnboardForm">
                                <?= gfx_render_anti_spam_fields('startup_onboard') ?>

                                <!-- Step 1: Brand Stage & Scope -->
                                <div class="onb-group-label"><span>1</span> Brand Stage &amp; Package Scope</div>

                                <div class="onb-stage-grid">
                                    <label class="onb-stage-option">
                                        <input type="radio" name="brand_stage" value="new_brand" <?= $old['brand_stage'] === 'new_brand' ? 'checked' : '' ?>>
                                        <div class="onb-stage-box">
                                            <i class="fas fa-seedling"></i>
                                            <div>
                                                <strong>New Brand / Startup</strong>
                                                <small>Starting from scratch with a fresh identity</small>
                                            </div>
                                        </div>
                                    </label>
                                    <label class="onb-stage-option">
                                        <input type="radio" name="brand_stage" value="rebrand" <?= $old['brand_stage'] === 'rebrand' ? 'checked' : '' ?>>
                                        <div class="onb-stage-box">
                                            <i class="fas fa-sync-alt"></i>
                                            <div>
                                                <strong>Rebranding Existing Brand</strong>
                                                <small>Upgrading our current look &amp; website</small>
                                            </div>
                                        </div>
                                    </label>
                                </div>

                                <div class="mb-3">
                                    <label style="display:block; font-size:0.84rem; font-weight:600; color:#1e293b; margin-bottom:8px;">
                                        Included Package Deliverables <small style="color:#64748b; font-weight:400;">(all 4 included by default)</small>
                                    </label>
                                    <div class="onb-check-grid">
                                        <?php foreach ($package_pillars as $p): ?>
                                        <label class="onb-check-card">
                                            <input type="checkbox"
                                                   name="included_items[]"
                                                   value="<?= htmlspecialchars($p['key']) ?>"
                                                   class="onb-included-cb"
                                                   <?= in_array($p['key'], $old['included'], true) ? 'checked' : '' ?>>
                                            <div class="onb-check-inner">
                                                <span class="onb-check-box"><i class="fas fa-check"></i></span>
                                                <span>
                                                    <span class="onb-check-title"><?= htmlspecialchars($p['title']) ?></span>
                                                    <span class="onb-check-desc"><?= htmlspecialchars($p['badge']) ?></span>
                                                </span>
                                            </div>
                                        </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>

                                <div class="mb-4">
                                    <label style="display:block; font-size:0.84rem; font-weight:600; color:#1e293b; margin-bottom:8px;">
                                        Optional Add-Ons <small style="color:#64748b; font-weight:400;">(select if needed)</small>
                                    </label>
                                    <div class="onb-check-grid">
                                        <?php foreach ($optional_addons as $addon_name => $addon_desc): ?>
                                        <label class="onb-check-card">
                                            <input type="checkbox"
                                                   name="addon_items[]"
                                                   value="<?= htmlspecialchars($addon_name) ?>"
                                                   class="onb-addon-cb"
                                                   <?= in_array($addon_name, $old['addons'], true) ? 'checked' : '' ?>>
                                            <div class="onb-check-inner">
                                                <span class="onb-check-box"><i class="fas fa-check"></i></span>
                                                <span>
                                                    <span class="onb-check-title"><?= htmlspecialchars($addon_name) ?></span>
                                                    <span class="onb-check-desc"><?= htmlspecialchars($addon_desc) ?></span>
                                                </span>
                                            </div>
                                        </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>

                                <!-- Step 2: Founder & Brand Info -->
                                <div class="onb-group-label"><span>2</span> Your Contact &amp; Brand Info</div>

                                <div class="row g-3 mb-3">
                                    <div class="col-md-6 onb-field">
                                        <label for="full_name">Full Name <span class="req">*</span></label>
                                        <input type="text" id="full_name" name="full_name" class="onb-input"
                                               placeholder="e.g. Ali Raza" required value="<?= $old['full_name'] ?>">
                                    </div>
                                    <div class="col-md-6 onb-field">
                                        <label for="brand_name">Startup / Brand Name <span class="req">*</span></label>
                                        <input type="text" id="brand_name" name="brand_name" class="onb-input"
                                               placeholder="e.g. Nova Studio" required value="<?= $old['brand_name'] ?>">
                                    </div>
                                    <div class="col-md-6 onb-field">
                                        <label for="email">Email Address <span class="req">*</span></label>
                                        <input type="email" id="email" name="email" class="onb-input"
                                               placeholder="you@yourbrand.com" required value="<?= $old['email'] ?>">
                                    </div>
                                    <div class="col-md-6 onb-field">
                                        <label for="phone">WhatsApp / Phone Number <span class="req">*</span></label>
                                        <input type="tel" id="phone" name="phone" class="onb-input"
                                               placeholder="+92 3XX XXXXXXX" required value="<?= $old['phone'] ?>">
                                    </div>
                                    <div class="col-md-6 onb-field">
                                        <label for="industry">Industry / Niche</label>
                                        <input type="text" id="industry" name="industry" class="onb-input"
                                               placeholder="e.g. Tech SaaS, Fashion, Real Estate, Cafe" value="<?= $old['industry'] ?>">
                                    </div>
                                    <div class="col-md-6 onb-field">
                                        <label for="existing_link">Current Website or Social Handle <small style="color:#64748b; font-weight:400;">(optional)</small></label>
                                        <input type="text" id="existing_link" name="existing_link" class="onb-input"
                                               placeholder="e.g. @yourbrand or yourbrand.com" value="<?= $old['existing_link'] ?>">
                                    </div>
                                </div>

                                <!-- Step 3: Timeline & Quick Brief -->
                                <div class="onb-group-label"><span>3</span> Timeline &amp; Quick Brief</div>

                                <div class="row g-3 mb-3">
                                    <div class="col-md-6 onb-field">
                                        <label for="timeline">Target Launch Timeline</label>
                                        <select id="timeline" name="timeline" class="onb-select">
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
                                    <div class="col-md-6 onb-field">
                                        <label for="budget_range">Estimated Budget Range</label>
                                        <select id="budget_range" name="budget_range" class="onb-select">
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

                                <div class="onb-field mb-3">
                                    <label for="project_brief">Tell us about your brand &amp; goals <span class="req">*</span></label>
                                    <textarea id="project_brief" name="project_brief" class="onb-textarea" required
                                              placeholder="What does your startup/brand offer, who is your audience, and what would you love to achieve with this package?"><?= $old['project_brief'] ?></textarea>
                                </div>

                                <div class="onb-field mb-4">
                                    <label for="brand_file">Existing Logo, Pitch Deck, or Inspiration <small style="color:#64748b; font-weight:400;">(optional)</small></label>
                                    <input type="file" id="brand_file" name="brand_file" class="onb-input"
                                           accept=".pdf,.doc,.docx,.jpg,.jpeg,.png,.webp,.zip">
                                    <div class="onb-file-hint">Optional — PDF, DOC/DOCX, JPG, PNG, WEBP, or ZIP up to 5 MB.</div>
                                </div>

                                <button type="submit" name="submit_onboard" value="1" class="onb-submit-btn">
                                    <span>Submit Onboarding &amp; Reserve Package</span>
                                    <i class="fas fa-paper-plane"></i>
                                </button>
                                <p class="text-center mt-3 mb-0" style="font-size:0.78rem; color:#64748b;">
                                    <i class="fas fa-lock me-1" style="color:#024442;"></i>
                                    No payment required today &bull; Free 15-min kickoff consultation included.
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
                sumList.innerHTML = '<li><i class="fas fa-info-circle"></i> <span>Select at least one pillar</span></li>';
            } else {
                sumList.innerHTML = checkedInc.map(v =>
                    '<li><i class="fas fa-check-circle"></i> <span>' + escapeHtml(v) + '</span></li>'
                ).join('');
            }
        }
        if (addonsWrap && addonsList) {
            const checkedAdd = [...addonCbs].filter(c => c.checked).map(c => c.value);
            if (checkedAdd.length > 0) {
                addonsWrap.style.display = 'block';
                addonsList.innerHTML = checkedAdd.map(v =>
                    '<li><i class="fas fa-plus-circle"></i> <span>' + escapeHtml(v) + '</span></li>'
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
