<?php
    $page_title = "Graphicafix | Digital Solutions & Services Agency";
    $meta_description = "Graphicafix delivers end-to-end digital solutions, including branding, web and software development, digital marketing, AI automation, and creative design.";
    $meta_keywords = "Digital services agency, digital solutions agency, software development company, web design and development, branding and graphic design, AI automation services, digital marketing agency";
    $canonical_url = "https://graphicafix.com/";

    include 'templates/header.php';

    $quote_success = '';
    $quote_error   = '';
    $quote_old     = [
        'name'    => '',
        'email'   => '',
        'message' => '',
    ];

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['submit_contact'])) {
        $raw_name    = trim((string)($_POST['name'] ?? ''));
        $raw_email   = trim((string)($_POST['email'] ?? ''));
        $raw_message = trim((string)($_POST['message'] ?? ''));

        $quote_old = [
            'name'    => $raw_name,
            'email'   => $raw_email,
            'message' => $raw_message,
        ];

        $name    = htmlspecialchars($raw_name, ENT_QUOTES, 'UTF-8');
        $email   = htmlspecialchars($raw_email, ENT_QUOTES, 'UTF-8');
        $message = htmlspecialchars($raw_message, ENT_QUOTES, 'UTF-8');

        // Anti-Spam Security Shield Verification
        $spam_check = (isset($conn) && $conn instanceof mysqli)
            ? gfx_verify_form_submission($conn, 'home_quote', [
                'name'    => $name,
                'email'   => $email,
                'message' => $message
            ], [
                'require_csrf'   => true,
                'require_time'   => true,
                'max_attempts'   => 5,
                'window_seconds' => 600
            ])
            : ['success' => false, 'is_bot' => false, 'error' => 'Service temporarily unavailable. Please try again shortly.'];

        if (!$spam_check['success']) {
            if (!empty($spam_check['is_bot'])) {
                $quote_success = "Thanks! Your quote request has been received. We'll reply within 24 hours.";
                $quote_old = ['name' => '', 'email' => '', 'message' => ''];
            } else {
                $quote_error = $spam_check['error'] ?: 'Security check failed. Please refresh and try again.';
            }
        } elseif ($raw_name === '' || $raw_email === '' || $raw_message === '') {
            $quote_error = 'Please fill in all fields.';
        } elseif (!filter_var($raw_email, FILTER_VALIDATE_EMAIL)) {
            $quote_error = 'Please enter a valid email address.';
        } elseif (isset($conn) && $conn instanceof mysqli) {
            $stmt = $conn->prepare("INSERT INTO contacts (name, email, message) VALUES (?, ?, ?)");
            if ($stmt) {
                $stmt->bind_param("sss", $name, $email, $message);
                if ($stmt->execute()) {
                    $quote_success = "Thanks, " . $raw_name . "! Your request has been sent — we'll reply within 24 hours.";
                    $quote_old = ['name' => '', 'email' => '', 'message' => ''];
                } else {
                    $quote_error = 'Failed to send message. Please try again.';
                }
                $stmt->close();
            } else {
                $quote_error = 'Failed to send message. Please try again shortly.';
            }
        } else {
            $quote_error = 'Service temporarily unavailable. Please try again shortly.';
        }
    }

    $logoFolder = 'assets/images/client_logo/';
    $logos = glob($logoFolder . '*.png'); // get all logos


    $projectQuery = "SELECT id, project_name, category, thumbnail FROM projects WHERE visibility = 'public' AND show_home = '1' ORDER BY created_at DESC";
    $result = ($conn instanceof mysqli) ? @$conn->query($projectQuery) : false;
    $counter = 0;

// ── 1. DYNAMIC FETCH: Get the top featured/active course ──
$promo_query = ($conn instanceof mysqli) ? @$conn->query("
    SELECT * FROM courses 
    WHERE is_published = 1 
    ORDER BY is_featured DESC, created_at DESC 
    LIMIT 1
") : false;

if ($promo_query && $promo_query->num_rows > 0):
    $promoCourse = $promo_query->fetch_assoc();
    
    // Calculate display variables
    $p_title = htmlspecialchars($promoCourse['title']);
    $p_img = !empty($promoCourse['thumbnail']) ? htmlspecialchars($promoCourse['thumbnail']) : 'https://images.unsplash.com/photo-1651608671719-fcccf959672f?q=80&w=1170&auto=format&fit=crop&ixlib=rb-4.1.0&ixid=M3wxMjA3fDB8MHxwaG90by1wYWdlfHx8fGVufDB8fHx8fA%3D%3D'; // Fallback image
    $p_price = floatval($promoCourse['price']);
    $p_disc = intval($promoCourse['discount_percent'] ?? 0);
    if (!empty($promoCourse['start_date'])) {
        $start_ts = strtotime($promoCourse['start_date']);
        $p_start = ($start_ts < time()) ? 'Next Cohort Enrolling Now' : date('F j, Y', $start_ts);
    } else {
        $p_start = 'Start Immediately';
    }
    
    // The link can go to the course details or the enrollment page directly
    $p_link = "courses.php?course_id=" . $promoCourse['id'];
?>


<style>
/* ── Promo Popup Styles ── */
:root {
    --promo-primary: #024442;
    --promo-accent: #b8f35a;
}

.promo-overlay {
    position: fixed;
    inset: 0;
    background: var(--gfx-glass-backdrop, rgba(2, 34, 33, 0.56));
    z-index: 99999;
    display: none; /* Hidden by default, revealed by JS */
    align-items: center;
    justify-content: center;
    padding: 20px;
    backdrop-filter: var(--gfx-blur-sm, blur(6px));
    -webkit-backdrop-filter: var(--gfx-blur-sm, blur(6px));
}

.promo-overlay.active {
    display: flex;
    animation: promoFadeIn 0.3s ease forwards;
}

.promo-content {
    background: #ffffff;
    width: 100%;
    max-width: 450px;
    border-radius: 20px;
    position: relative;
    overflow: hidden;
    box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.5);
    animation: promoPopIn 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275) forwards;
}

/* Image Section */
.promo-img-wrapper {
    position: relative;
    width: 100%;
    height: 200px;
    background: #eee;
}

.promo-img-wrapper img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.promo-close {
    position: absolute;
    top: 12px;
    right: 12px;
    background: rgba(2, 34, 33, 0.65);
    border: 1px solid rgba(255, 255, 255, 0.2);
    width: 32px;
    height: 32px;
    border-radius: 50%;
    font-size: 20px;
    line-height: 1;
    color: #fff;
    cursor: pointer;
    z-index: 10;
    transition: background-color 0.2s ease, transform 0.2s ease;
    display: flex;
    align-items: center;
    justify-content: center;
}

.promo-close:hover {
    background: var(--promo-primary);
    transform: scale(1.1);
}

.promo-badge {
    position: absolute;
    bottom: -14px;
    left: 24px;
    background: var(--promo-accent);
    color: var(--promo-primary);
    padding: 6px 16px;
    border-radius: 50px;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 1px;
    box-shadow: 0 4px 10px rgba(0,0,0,0.15);
    z-index: 5;
}

/* Body Section */
.promo-body {
    padding: 35px 24px 24px;
    text-align: center;
}

.promo-title {
    color: var(--promo-primary);
    font-size: 22px;
    font-weight: 800;
    margin-bottom: 12px;
    line-height: 1.3;
}

.promo-meta {
    background: #f8fafc;
    border: 1px dashed #e2e8f0;
    border-radius: 12px;
    padding: 14px;
    margin-bottom: 24px;
    text-align: left;
}

.promo-meta-item {
    display: flex;
    align-items: center;
    gap: 10px;
    font-size: 13px;
    font-weight: 600;
    color: #444;
    margin-bottom: 8px;
}

.promo-meta-item:last-child { 
    margin-bottom: 0; 
}

.promo-meta-item i {
    color: var(--promo-primary);
    font-size: 14px;
    width: 16px;
    text-align: center;
}

/* Buttons */
.promo-actions {
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.promo-btn-primary {
    background: var(--promo-primary);
    color: #fff;
    padding: 14px;
    border-radius: 50px;
    text-decoration: none;
    font-weight: 700;
    font-size: 14px;
    transition: all 0.25s ease;
    border: none;
    display: block;
}

.promo-btn-primary:hover {
    background: #035b58;
    transform: translateY(-2px);
    box-shadow: 0 8px 20px rgba(2, 68, 66, 0.25);
    color: #fff;
}

.promo-btn-link {
    background: transparent;
    border: none;
    color: #888;
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
    text-decoration: underline;
    padding: 8px;
    transition: color 0.2s ease;
}

.promo-btn-link:hover {
    color: #555;
}

/* Animations */
@keyframes promoFadeIn {
    from { opacity: 0; }
    to { opacity: 1; }
}

@keyframes promoPopIn {
    from { opacity: 0; transform: scale(0.9) translateY(10px); }
    to { opacity: 1; transform: scale(1) translateY(0); }
}
</style>

<div id="promoPopup" class="promo-overlay">
    <div class="promo-content">
        <div class="promo-img-wrapper">
            <button class="promo-close" onclick="closePromo()">&times;</button>
            <img src="<?= $p_img ?>" alt="<?= $p_title ?>">
            <div class="promo-badge">Now Enrolling</div>
        </div>
        
        <div class="promo-body">
            <h2 class="promo-title"><?= $p_title ?></h2>
            
            <div class="promo-meta">
                <div class="promo-meta-item">
                    <i class="fas fa-calendar-alt"></i>
                    <span><strong>Starts:</strong> <?= $p_start ?></span>
                </div>
                <div class="promo-meta-item">
                                       <!--<span>
                    <i class="fas fa-tag"></i>

                        <?php if ($promoCourse['is_free']): ?>
                            <strong style="color:#10b981;">100% Free Course</strong>
                        <?php elseif ($p_disc > 0): ?>
                            <strong>$<?= number_format($p_price - ($p_price * $p_disc / 100)) ?></strong> 
                            <small style="text-decoration:line-through; color:#aaa;">$<?= number_format($p_price) ?></small>
                        <?php else: ?>
                            <strong>$<?= number_format($p_price) ?> USD</strong>
                        <?php endif; ?>
                    </span>-->
                </div>
                <!--<div class="promo-meta-item">-->
                <!--    <i class="fas fa-check"></i>-->
                <!--    <span><strong>7 Day Free Trial</strong></span>-->
                <!--</div>-->
                <div class="promo-meta-item">
                    <i class="fas fa-graduation-cap"></i>
                    <span><strong>10% Extra Student Discount</strong> </span>
                </div>
                
               
            </div>

            <div class="promo-actions">
                <a href="<?= $p_link ?>" class="promo-btn-primary">View Details & Enroll</a>
                <button type="button" onclick="closePromo()" class="promo-btn-link">Maybe Later</button>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Only show the popup if they haven't closed it in this browsing session
    if (!sessionStorage.getItem('graphicafixPromoClosed')) {
        setTimeout(function() {
            document.getElementById('promoPopup').classList.add('active');
            document.body.style.overflow = 'hidden'; // Prevent background scrolling
        }, 2000); // Waits 2 seconds before popping up
    }
});

function closePromo() {
    const popup = document.getElementById('promoPopup');
    popup.classList.remove('active');
    document.body.style.overflow = ''; // Restore scrolling
    
    // Remember that the user closed it so it doesn't bother them again
    sessionStorage.setItem('graphicafixPromoClosed', 'true');
    
    // Slight delay to allow CSS animation to finish before hiding display
    setTimeout(() => {
        popup.style.display = 'none';
    }, 300);
}
</script>
<?php endif; ?>


<style>
/* ── GRAPHICAFIX EDITORIAL AGENCY HERO ── */
.hero-section {
    position: relative;
    background-color: #F8FAF8;
    padding: 140px 0 25px;
    overflow: hidden;
    color: #111111;
    text-align: center;
}

/* Subtle architectural drafting grid & ambient brand glow */
.hero-section::before {
    content: '';
    position: absolute;
    inset: 0;
    background-image: 
        radial-gradient(circle at 50% 20%, rgba(182, 247, 99, 0.16) 0%, rgba(2, 68, 66, 0.04) 45%, transparent 70%),
        linear-gradient(to right, rgba(2, 68, 66, 0.025) 1px, transparent 1px),
        linear-gradient(to bottom, rgba(2, 68, 66, 0.025) 1px, transparent 1px);
    background-size: 100% 100%, 48px 48px, 48px 48px;
    pointer-events: none;
    z-index: 1;
}

.hero-container {
    position: relative;
    z-index: 2;
    max-width: 1080px;
    margin: 0 auto;
    padding: 0 24px;
}

/* Floating Interactive 4-Point Sparkles (Playable Physics Toy) */
.hero-star-canvas {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    pointer-events: none;
    z-index: 5;
}
.hero-sparkle {
    position: absolute;
    pointer-events: auto;
    z-index: 6;
    cursor: grab;
    touch-action: none;
    user-select: none;
    -webkit-user-select: none;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 8px;
    margin: -8px;
    border-radius: 50%;
    outline: none;
    transition: filter 0.2s ease;
    will-change: transform;
}
.hero-sparkle svg {
    width: 100%;
    height: 100%;
    display: block;
    transition: fill 0.2s ease, transform 0.2s ease;
    filter: drop-shadow(0 4px 10px rgba(2, 68, 66, 0.16));
}
.hero-sparkle:hover svg,
.hero-sparkle:focus-visible svg {
    filter: drop-shadow(0 0 12px rgba(182, 247, 99, 0.85)) drop-shadow(0 4px 12px rgba(2, 68, 66, 0.25));
}
.hero-sparkle.is-dragging {
    cursor: grabbing;
    z-index: 8;
}
.hero-sparkle.is-dragging svg {
    fill: #03605d;
    filter: drop-shadow(0 0 16px rgba(182, 247, 99, 0.95)) drop-shadow(0 10px 20px rgba(2, 68, 66, 0.28));
}
.hero-sparkle::after {
    content: attr(data-hint);
    position: absolute;
    bottom: calc(100% + 6px);
    left: 50%;
    transform: translateX(-50%) translateY(4px);
    background: #024442;
    color: #B6F763;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.02em;
    padding: 4px 10px;
    border-radius: 999px;
    white-space: nowrap;
    opacity: 0;
    pointer-events: none;
    transition: opacity 0.2s ease, transform 0.2s ease;
    box-shadow: 0 6px 16px rgba(2, 68, 66, 0.22);
}
.hero-sparkle:not(.has-played):hover::after,
.hero-sparkle:not(.has-played):focus-visible::after {
    opacity: 1;
    transform: translateX(-50%) translateY(0);
}
.sparkle-left {
    top: 120px;
    left: 5%;
    width: 40px;
    height: 40px;
    fill: #024442;
    opacity: 0.92;
}
.sparkle-right {
    top: 46%;
    right: 5%;
    width: 42px;
    height: 42px;
    fill: #024442;
    opacity: 0.94;
}
.hero-sparkle.is-mini {
    width: 24px;
    height: 24px;
    fill: #0d9488;
    opacity: 0.92;
}

@keyframes sparkleFloat {
    0% { transform: translateY(0) rotate(0deg) scale(0.95); }
    100% { transform: translateY(-12px) rotate(15deg) scale(1.05); }
}

/* Centered Copy */
.hero-copy-centered {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    margin: 0 auto;
    animation: heroTextReveal 0.75s cubic-bezier(0.16, 1, 0.3, 1) forwards;
}

/* Status / Pill Badge */
.hero-badge {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 7px 18px;
    background: #ffffff;
    border: 1px solid rgba(2, 68, 66, 0.12);
    border-radius: 999px;
    box-shadow: 0 2px 10px rgba(2, 68, 66, 0.04);
    font-size: 13.5px;
    font-weight: 600;
    color: #024442;
    margin-bottom: 24px;
}

.hero-badge-pulse {
    width: 8px;
    height: 8px;
    background: #10b981;
    border-radius: 50%;
    box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7);
    animation: pulseDot 2s infinite;
}

@keyframes pulseDot {
    0% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7); }
    70% { box-shadow: 0 0 0 8px rgba(16, 185, 129, 0); }
    100% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
}

/* Main Heading */
.hero-title {
    font-size: clamp(2.75rem, 6.2vw, 5.2rem);
    font-weight: 850;
    line-height: 1.08;
    letter-spacing: -0.04em;
    color: #111111;
    margin: 0 0 16px 0;
    max-width: 900px;
}

.hero-support-title {
    font-size: clamp(1.15rem, 2.2vw, 1.65rem);
    font-weight: 700;
    color: #024442;
    margin: 0 0 16px 0;
    letter-spacing: -0.02em;
    max-width: 800px;
}

.hero-accent {
    position: relative;
    display: inline-block;
    color: #024442;
    z-index: 1;
}

.hero-accent::after {
    content: '';
    position: absolute;
    left: -4%;
    bottom: 0.06em;
    width: 108%;
    height: 0.34em;
    background: #B6F763;
    z-index: -1;
    border-radius: 4px;
}

/* Subtext */
.hero-subtext {
    font-size: clamp(1.05rem, 1.35vw, 1.25rem);
    color: #4a5568;
    line-height: 1.65;
    max-width: 600px;
    margin: 0 auto 34px auto;
    letter-spacing: -0.01em;
}

/* Actions */
.hero-actions {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 16px;
    flex-wrap: wrap;
    margin-bottom: 25px;
}

.hero-btn-primary {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
    background: #024442;
    color: #ffffff !important;
    font-size: 15.5px;
    font-weight: 600;
    padding: 16px 36px;
    border-radius: 999px;
    text-decoration: none !important;
    transition: all 0.25s cubic-bezier(0.16, 1, 0.3, 1);
    border: 1px solid #024442;
    box-shadow: 0 6px 20px rgba(2, 68, 66, 0.18);
}

.hero-btn-primary:hover {
    background: #035a57;
    transform: translateY(-2px);
    box-shadow: 0 10px 28px rgba(2, 68, 66, 0.28);
}

.hero-btn-primary i {
    color: #B6F763;
    font-size: 13px;
    transition: transform 0.2s ease;
}

.hero-btn-primary:hover i {
    transform: translateX(3px);
}

.hero-btn-secondary {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
    background: #ffffff;
    color: #024442 !important;
    font-size: 15.5px;
    font-weight: 600;
    padding: 15px 32px;
    border-radius: 999px;
    text-decoration: none !important;
    transition: all 0.25s ease;
    border: 1.5px solid rgba(2, 68, 66, 0.25);
    box-shadow: 0 2px 8px rgba(2, 68, 66, 0.04);
}

.hero-btn-secondary:hover {
    background: rgba(2, 68, 66, 0.05);
    border-color: #024442;
    transform: translateY(-2px);
}

/* ── STATIC DIAGONAL STRIPES WITH SCROLL-DRIVEN TEXT (CRISP, CLUTTER-FREE) ── */
.hero-stripes-container {
    position: relative;
    width: 100%;
    margin-top: 48px;
    padding: 40px 0 32px;
    overflow: hidden;
    user-select: none;
    -webkit-user-select: none;
}

/* The stripe containers remain 100% static at all times */
.hero-stripe {
    width: 124vw;
    margin-left: -12vw;
    padding: 14px 0;
    white-space: nowrap;
    overflow: hidden;
    display: flex;
    align-items: center;
    position: relative;
    transform-origin: center center;
    pointer-events: auto;
}

/* Stripe 1: Deep Teal (Clean subtle tilt) */
.stripe-teal {
    background: var(--gfx-primary, #024442);
    color: #ffffff;
    transform: rotate(-1.7deg) !important;
    box-shadow: 0 10px 26px rgba(2, 68, 66, 0.18);
    z-index: 2;
    margin-bottom: -6px;
}

/* Stripe 2: Vibrant Electric Lime (Clean counter tilt) */
.stripe-lime {
    background: var(--gfx-accent, #B6F763);
    color: var(--gfx-primary, #024442);
    transform: rotate(1.5deg) !important;
    box-shadow: 0 10px 28px rgba(2, 68, 66, 0.1);
    z-index: 3;
}

/* Scroll track: text is static when idle, moves ONLY on scroll */
.stripe-scroll-track {
    display: flex;
    width: max-content;
    will-change: transform;
    animation: none !important;
}

.stripe-unit {
    display: flex;
    align-items: center;
    gap: 28px;
    padding-right: 28px;
    font-size: clamp(0.9rem, 1.3vw, 1.15rem);
    font-weight: 700;
    letter-spacing: 0.08em;
    text-transform: uppercase;
}

/* 4-point Sparkle Star Divider */
.stripe-star {
    width: 14px;
    height: 14px;
    flex-shrink: 0;
    fill: currentColor;
    opacity: 0.85;
}
.stripe-teal .stripe-star {
    fill: var(--gfx-accent, #B6F763);
}
.stripe-lime .stripe-star {
    fill: var(--gfx-primary, #024442);
}

/* Crisp solid alternating accents (replaces hollow outline-only text) */
.stripe-accent {
    color: var(--gfx-accent, #B6F763);
    font-weight: 700;
}
.stripe-muted {
    color: rgba(2, 68, 66, 0.72);
    font-weight: 600;
}

.stripe-unit span {
    transition: opacity 0.2s ease, color 0.2s ease;
    cursor: default;
}
.stripe-teal .stripe-unit span:hover {
    color: var(--gfx-accent, #B6F763);
}
.stripe-lime .stripe-unit span:hover {
    color: #012e2c;
}

/* ── UNIFIED FULL-PAGE SEAMLESS BACKGROUND ── */
html,
body {
    background-color: #F8FAF8 !important;
}

.hero-section,
.trusted-by,
.services-clean-section,
.work-cards,
.process-section,
.why-choose-us,
.project-showcase-section,
.quote-clean-section,
.gfx-section,
.gfx-section--alt,
.reviews-section,
.gfx-reviews-stage-section,
.faq-section {
    background-color: #F8FAF8 !important;
    background-image: none;
    border-top: none !important;
    border-bottom: none !important;
}

/* Keep the subtle hero radial glow without creating a boxed seam */
.hero-section::before {
    background-image:
        radial-gradient(circle at 50% 18%, rgba(182, 247, 99, 0.14) 0%, rgba(2, 68, 66, 0.03) 45%, transparent 72%) !important;
    background-size: 100% 100% !important;
}

/* ── CLEAN MOBILE OPTIMIZATIONS FOR LANDING PAGE & CARDS ── */
@media (max-width: 768px) {
    html,
    body {
        overflow-x: hidden !important;
    }
    .hero-section {
        padding: 92px 0 18px !important;
    }
    .hero-title {
        font-size: 2.15rem !important;
        line-height: 1.1 !important;
        margin-bottom: 10px !important;
    }
    .hero-support-title {
        font-size: 1.02rem !important;
        margin-bottom: 10px !important;
    }
    .hero-subtext {
        font-size: 0.9rem !important;
        line-height: 1.55 !important;
        margin-bottom: 20px !important;
    }
    .hero-actions .gfx-btn {
        padding: 12px 20px !important;
        font-size: 14px !important;
    }
    .trusted-by {
        padding: 28px 0 24px !important;
    }
    .trusted-header {
        margin-bottom: 16px !important;
    }
    .services-clean-section,
    .work-cards,
    .process-section,
    .gfx-proc-section,
    .why-choose-us,
    .project-showcase-section,
    .quote-clean-section,
    .gfx-reviews-stage-section,
    .faq-section {
        padding-top: 40px !important;
        padding-bottom: 40px !important;
    }
    .services-clean-header,
    .gfx-proc-head,
    .work-section-header,
    .project-showcase-header,
    .faq-header {
        margin-bottom: 22px !important;
    }
    .services-clean-title,
    .work-section-title,
    .gfx-proc-title,
    .why-choose-us h2,
    .project-showcase-title,
    .quote-info-title,
    .faq-header-title {
        font-size: 1.65rem !important;
        line-height: 1.18 !important;
        margin-bottom: 8px !important;
    }
    .services-clean-subtext,
    .work-section-sub,
    .gfx-proc-sub,
    .project-showcase-sub,
    .quote-info-sub {
        font-size: 0.88rem !important;
        line-height: 1.55 !important;
    }
    .scroll-text-wrapper {
        padding: 14px 0 !important;
    }
    .scroll-text .line {
        font-size: 1.35rem !important;
    }
    .work-section-header,
    .project-showcase-header {
        flex-direction: column !important;
        align-items: flex-start !important;
        gap: 12px !important;
    }
    .work-header-actions {
        width: 100%;
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
    }
    .work-header-actions .gfx-btn {
        flex: 1 1 auto;
        justify-content: center;
        padding: 10px 16px !important;
        font-size: 13.5px !important;
    }
    .work-card-single,
    .work-card-more,
    .project-bento-card,
    .wcu-card,
    .gfx-proc-step,
    .gfx-review-stage-card {
        border-radius: 18px !important;
    }
    .project-grid {
        grid-template-columns: 1fr !important;
        gap: 14px !important;
    }
    .project-span-wide,
    .project-span-compact {
        grid-column: span 1 !important;
    }
    .wcu-grid {
        grid-template-columns: 1fr !important;
        gap: 12px !important;
    }
    .wcu-card {
        padding: 18px 16px !important;
    }
    .wcu-card h3 {
        font-size: 1.05rem !important;
        margin-bottom: 6px !important;
    }
    .wcu-card p {
        font-size: 0.86rem !important;
        line-height: 1.52 !important;
    }
    .quote-split-shell {
        border-radius: 18px !important;
        overflow: hidden;
    }
    .quote-info-panel,
    .quote-form-panel {
        padding: 20px 16px !important;
    }
    .gfx-input,
    .gfx-textarea {
        padding: 11px 13px !important;
        font-size: 14px !important;
    }
    .gfx-review-stage-card {
        padding: 20px 16px !important;
    }
    .gfx-review-stage-quote {
        font-size: 1.02rem !important;
        line-height: 1.5 !important;
        margin-bottom: 18px !important;
    }
    .gfx-review-stage-avatar {
        width: 38px !important;
        height: 38px !important;
        font-size: 0.95rem !important;
    }
    .gfx-review-stage-name {
        font-size: 0.95rem !important;
    }
    .gfx-review-nav-btn {
        width: 36px !important;
        height: 36px !important;
    }
    .faq-container {
        padding: 0 14px !important;
    }
    .faq-question {
        padding: 14px !important;
    }
    .faq-question-text {
        font-size: 0.94rem !important;
    }
    .faq-answer-text {
        font-size: 0.86rem !important;
        line-height: 1.55 !important;
    }
}

@media (max-width: 576px) {
    .service-clean-card {
        padding: 18px 16px !important;
        border-radius: 16px !important;
    }
    .service-card-index {
        font-size: 11px !important;
        margin-bottom: 10px !important;
    }
    .service-card-title {
        font-size: 1.06rem !important;
        margin-bottom: 8px !important;
    }
    .service-card-desc {
        font-size: 0.86rem !important;
        line-height: 1.55 !important;
        margin-bottom: 16px !important;
    }
    .gfx-proc-step {
        padding: 18px 16px 15px !important;
        border-radius: 16px !important;
    }
    .gfx-proc-step-top {
        margin-bottom: 14px !important;
    }
    .gfx-proc-step-title {
        font-size: 1.08rem !important;
    }
    .gfx-proc-step-desc {
        font-size: 0.86rem !important;
        margin-bottom: 14px !important;
    }
    .gfx-proc-num {
        font-size: 1.35rem !important;
    }
    .work-card-body,
    .project-bento-body {
        padding: 14px !important;
    }
    .work-card-title,
    .project-bento-title {
        font-size: 1.02rem !important;
    }
    .project-bento-desc {
        font-size: 0.84rem !important;
    }
    .quote-clean-actions .gfx-btn {
        width: 100%;
        justify-content: center;
        padding: 12px 18px !important;
        font-size: 14px !important;
    }
}

/* ── UPGRADED CLIENT LOGOS SECTION ── */
.trusted-by {
    position: relative;
    background: #F8FAF8;
    padding: 50px 0 45px;
    width: 100%;
    overflow: hidden;
}

.trusted-header {
    margin-bottom: 28px;
}

.trusted-label {
    display: inline-flex;
    align-items: center;
    gap: 16px;
    font-size: 12.5px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.14em;
    color: #024442;
    opacity: 0.75;
    margin: 0;
}

.trusted-line {
    width: 40px;
    height: 1px;
    background: rgba(2, 68, 66, 0.2);
    display: inline-block;
}

.logo-slider {
    position: relative;
    overflow: hidden;
    width: 100%;
    padding: 6px 0;
}

/* Luxury edge gradient dissolve masks */
.logo-fade {
    position: absolute;
    top: 0;
    bottom: 0;
    width: 160px;
    z-index: 4;
    pointer-events: none;
}
.logo-fade-left {
    left: 0;
    background: linear-gradient(to right, #F8FAF8 15%, rgba(248, 250, 248, 0) 100%);
}
.logo-fade-right {
    right: 0;
    background: linear-gradient(to left, #F8FAF8 15%, rgba(248, 250, 248, 0) 100%);
}

.logo-track {
    display: flex;
    align-items: center;
    gap: 50px;
    width: max-content;
    will-change: transform;
    animation: clientLogoGlide 30s linear infinite;
}

.logo-slider:hover .logo-track {
    animation-play-state: paused;
}

.client-logo-wrapper {
    display: flex;
    align-items: center;
    justify-content: center;
    height: 52px;
    min-width: 140px;
    padding: 4px 14px;
    border-radius: 12px;
    transition: all 0.25s ease;
}

.client-logo-wrapper:hover {
    background: rgba(2, 68, 66, 0.03);
}

.client-logo {
    max-height: 42px;
    width: auto;
    max-width: 130px;
    object-fit: contain;
    filter: grayscale(100%);
    opacity: 0.55;
    transition: all 0.3s cubic-bezier(0.16, 1, 0.3, 1);
    display: block;
}

.client-logo:hover,
.client-logo-wrapper:hover .client-logo {
    filter: grayscale(0%);
    opacity: 1;
    transform: scale(1.08);
}

@keyframes clientLogoGlide {
    0% { transform: translateX(0); }
    100% { transform: translateX(-50%); }
}

/* ── ANIMATIONS ── */
@keyframes heroTextReveal {
    from {
        opacity: 0;
        transform: translateY(22px);
    }
    to {
        opacity: 1;
        transform: translateY(0);
    }
}

/* ── ACCESSIBILITY ── */
@media (prefers-reduced-motion: reduce) {
    .hero-copy-centered,
    .hero-sparkle,
    .hero-badge-pulse,
    .logo-track {
        animation: none !important;
    }
    .hero-btn-primary,
    .hero-btn-secondary {
        transition: none !important;
    }
}

/* ── RESPONSIVE ── */
@media (max-width: 991px) {
    .hero-section {
        padding: 120px 0 25px;
    }
    .hero-title {
        font-size: clamp(2.5rem, 6.8vw, 3.8rem);
    }
    .hero-subtext {
        font-size: 1.05rem;
        margin-bottom: 28px;
    }
    .sparkle-left {
        top: 20px;
        left: 2%;
        width: 28px;
        height: 28px;
    }
    .sparkle-right {
        right: 2%;
        width: 30px;
        height: 30px;
    }
    .stripe-teal {
        transform: rotate(-1.1deg) !important;
        margin-bottom: 4px;
    }
    .stripe-lime {
        transform: rotate(1deg) !important;
    }
    .stripe-unit {
        gap: 22px;
        padding-right: 22px;
        font-size: 0.94rem;
    }
    .stripe-star {
        width: 13px;
        height: 13px;
    }
    .trusted-by {
        padding: 40px 0 35px;
    }
    .logo-fade {
        width: 80px;
    }
    .logo-track {
        gap: 36px;
    }
    .client-logo {
        max-height: 36px;
        max-width: 110px;
    }
}

@media (max-width: 576px) {
    .hero-section {
        padding: 100px 0 20px;
    }
    .hero-badge {
        font-size: 12px;
        padding: 6px 14px;
        margin-bottom: 18px;
    }
    .hero-title {
        font-size: clamp(2.15rem, 9.5vw, 2.85rem);
        line-height: 1.12;
        margin-bottom: 16px;
    }
    .hero-subtext {
        font-size: 0.98rem;
        line-height: 1.55;
        margin-bottom: 24px;
    }
    .hero-actions {
        flex-direction: column;
        align-items: stretch;
        gap: 12px;
        width: 100%;
        max-width: 340px;
        margin: 0 auto 15px auto;
    }
    .hero-btn-primary,
    .hero-btn-secondary {
        width: 100%;
        padding: 15px 24px;
        font-size: 15px;
    }
    .sparkle-left {
        top: 94px;
        left: 14px;
        width: 28px;
        height: 28px;
    }
    .sparkle-right {
        top: 108px;
        right: 14px;
        width: 30px;
        height: 30px;
    }
    .hero-stripes-container {
        margin-top: 28px;
        padding: 12px 0 16px;
    }
    .hero-stripe {
        width: 100%;
        margin-left: 0;
        padding: 10px 0;
        transform: none !important;
    }
    .stripe-teal {
        transform: none !important;
        margin-bottom: 6px;
        box-shadow: none;
    }
    .stripe-lime {
        transform: none !important;
        box-shadow: none;
    }
    .stripe-unit {
        gap: 18px;
        padding-right: 18px;
        font-size: 0.82rem;
        letter-spacing: 0.06em;
    }
    .stripe-star {
        width: 12px;
        height: 12px;
    }
    .trusted-label {
        font-size: 11px;
        gap: 10px;
    }
    .trusted-line {
        width: 20px;
    }
}
</style>

<section class="hero-section" id="hero">
    <!-- Interactive Sparkle Particle Canvas (sleeps when idle) -->
    <canvas class="hero-star-canvas" id="heroStarCanvas" aria-hidden="true"></canvas>

    <!-- Playable 4-Point Design Stars (drag, flick, swat, bounce, collide & double-click to split!) -->
    <div class="hero-sparkle sparkle-left" id="heroStarLeft" role="button" tabindex="0" aria-label="Interactive design star — drag, flick, swat, or double-click" data-hint="Flick, swat or 2× click ✦">
        <svg viewBox="0 0 24 24"><path d="M12 0L14.5 9.5L24 12L14.5 14.5L12 24L9.5 14.5L0 12L9.5 9.5Z"/></svg>
    </div>
    <div class="hero-sparkle sparkle-right" id="heroStarRight" role="button" tabindex="0" aria-label="Interactive design star — drag, flick, swat, or double-click" data-hint="Flick, swat or 2× click ✦">
        <svg viewBox="0 0 24 24"><path d="M12 0L14.5 9.5L24 12L14.5 14.5L12 24L9.5 14.5L0 12L9.5 9.5Z"/></svg>
    </div>

    <div class="container hero-container">
        <div class="hero-copy-centered">
            <!-- Primary H1 -->
            <h1 class="hero-title">
                Don't worry,<br>
                we will fix <span class="hero-accent">IT.</span>
            </h1>

            <!-- Supporting Heading -->
            <h2 class="hero-support-title">Your End-to-End Digital Solutions Partner</h2>
            
            <!-- Supporting Description -->
            <p class="hero-subtext">
                From branding and creative design to websites, custom software, digital marketing, and AI automation, Graphicafix brings everything together to help businesses build, operate, and grow.
            </p>
            
            <div class="hero-actions">
                <a href="#" data-bs-toggle="modal" data-bs-target="#projectRequestModal" class="gfx-btn gfx-btn--primary gfx-btn--lg">
                    <span>Start a Project</span>
                    <i class="fas fa-arrow-right"></i>
                </a>
                
                <a href="<?= BASE_URL ?>portfolio" class="gfx-btn gfx-btn--outline gfx-btn--lg">
                    <span>Explore Work</span>
                </a>
            </div>
        </div>
    </div>

    <!-- Diagonal Ribbon Stripes (Static Stripes, Crisp Solid Typography, Scrolls With Page Scroll) -->
    <div class="hero-stripes-container" id="heroStripesContainer">
        <!-- Stripe 1: Deep Forest Teal Ribbon (Static Container) -->
        <div class="hero-stripe stripe-teal" id="stripeTeal">
            <div class="stripe-scroll-track" id="trackTeal">
                <?php for ($s = 0; $s < 4; $s++): ?>
                <div class="stripe-unit" <?= ($s > 0) ? 'aria-hidden="true"' : ''; ?>>
                    <span>BRAND IDENTITY</span>
                    <svg class="stripe-star" viewBox="0 0 24 24"><path d="M12 0L14.5 9.5L24 12L14.5 14.5L12 24L9.5 14.5L0 12L9.5 9.5Z"/></svg>
                    <span class="stripe-accent">VISUAL STORYTELLING</span>
                    <svg class="stripe-star" viewBox="0 0 24 24"><path d="M12 0L14.5 9.5L24 12L14.5 14.5L12 24L9.5 14.5L0 12L9.5 9.5Z"/></svg>
                    <span>UI/UX DESIGN</span>
                    <svg class="stripe-star" viewBox="0 0 24 24"><path d="M12 0L14.5 9.5L24 12L14.5 14.5L12 24L9.5 14.5L0 12L9.5 9.5Z"/></svg>
                    <span class="stripe-accent">WEB DEVELOPMENT</span>
                    <svg class="stripe-star" viewBox="0 0 24 24"><path d="M12 0L14.5 9.5L24 12L14.5 14.5L12 24L9.5 14.5L0 12L9.5 9.5Z"/></svg>
                    <span>CUSTOM SOFTWARE</span>
                    <svg class="stripe-star" viewBox="0 0 24 24"><path d="M12 0L14.5 9.5L24 12L14.5 14.5L12 24L9.5 14.5L0 12L9.5 9.5Z"/></svg>
                    <span class="stripe-accent">AI AUTOMATION</span>
                    <svg class="stripe-star" viewBox="0 0 24 24"><path d="M12 0L14.5 9.5L24 12L14.5 14.5L12 24L9.5 14.5L0 12L9.5 9.5Z"/></svg>
                    <span>CREATIVE DIRECTION</span>
                    <svg class="stripe-star" viewBox="0 0 24 24"><path d="M12 0L14.5 9.5L24 12L14.5 14.5L12 24L9.5 14.5L0 12L9.5 9.5Z"/></svg>
                </div>
                <?php endfor; ?>
            </div>
        </div>

        <!-- Stripe 2: Vibrant Electric Lime Ribbon (Static Container) -->
        <div class="hero-stripe stripe-lime" id="stripeLime">
            <div class="stripe-scroll-track" id="trackLime">
                <?php for ($s = 0; $s < 4; $s++): ?>
                <div class="stripe-unit" <?= ($s > 0) ? 'aria-hidden="true"' : ''; ?>>
                    <span>WE WILL FIX IT</span>
                    <svg class="stripe-star" viewBox="0 0 24 24"><path d="M12 0L14.5 9.5L24 12L14.5 14.5L12 24L9.5 14.5L0 12L9.5 9.5Z"/></svg>
                    <span class="stripe-muted">GRAPHICAFIX</span>
                    <svg class="stripe-star" viewBox="0 0 24 24"><path d="M12 0L14.5 9.5L24 12L14.5 14.5L12 24L9.5 14.5L0 12L9.5 9.5Z"/></svg>
                    <span>PIXEL PERFECT</span>
                    <svg class="stripe-star" viewBox="0 0 24 24"><path d="M12 0L14.5 9.5L24 12L14.5 14.5L12 24L9.5 14.5L0 12L9.5 9.5Z"/></svg>
                    <span class="stripe-muted">DIGITAL CRAFT</span>
                    <svg class="stripe-star" viewBox="0 0 24 24"><path d="M12 0L14.5 9.5L24 12L14.5 14.5L12 24L9.5 14.5L0 12L9.5 9.5Z"/></svg>
                    <span>BESPOKE DESIGN STUDIO</span>
                    <svg class="stripe-star" viewBox="0 0 24 24"><path d="M12 0L14.5 9.5L24 12L14.5 14.5L12 24L9.5 14.5L0 12L9.5 9.5Z"/></svg>
                    <span class="stripe-muted">MOVE BUSINESS FORWARD</span>
                    <svg class="stripe-star" viewBox="0 0 24 24"><path d="M12 0L14.5 9.5L24 12L14.5 14.5L12 24L9.5 14.5L0 12L9.5 9.5Z"/></svg>
                </div>
                <?php endfor; ?>
            </div>
        </div>
    </div>
</section>

<!-- Scroll-Linked Parallax Script: Buttery-Smooth Lerp Physics -->
<script>
(function() {
    const trackTeal = document.getElementById('trackTeal');
    const trackLime = document.getElementById('trackLime');
    if (!trackTeal || !trackLime) return;

    let targetScrollY = window.pageYOffset || document.documentElement.scrollTop;
    let currentScrollY = targetScrollY;
    let isTicking = false;

    // Cache repeating unit widths to eliminate layout thrashing
    let widthTeal = 1350;
    let widthLime = 1350;

    function measureWidths() {
        const unitTeal = trackTeal.querySelector('.stripe-unit');
        const unitLime = trackLime.querySelector('.stripe-unit');
        if (unitTeal && unitTeal.offsetWidth > 100) widthTeal = unitTeal.offsetWidth;
        if (unitLime && unitLime.offsetWidth > 100) widthLime = unitLime.offsetWidth;
    }
    measureWidths();
    window.addEventListener('resize', measureWidths, { passive: true });
    window.addEventListener('load', measureWidths, { passive: true });
    if (document.fonts && document.fonts.ready) {
        document.fonts.ready.then(measureWidths);
    }

    function renderScroll() {
        // Smooth linear interpolation (lerp) for liquid ease-out inertia
        const diff = targetScrollY - currentScrollY;
        currentScrollY += diff * 0.085;

        // Modulo calculations for seamless wrapping
        const offsetTeal = - ((currentScrollY * 0.85) % widthTeal);
        const offsetLime = -widthLime + ((currentScrollY * 0.85) % widthLime);

        trackTeal.style.transform = `translate3d(${offsetTeal.toFixed(2)}px, 0, 0)`;
        trackLime.style.transform = `translate3d(${offsetLime.toFixed(2)}px, 0, 0)`;

        // Continue RAF loop while there is momentum
        if (Math.abs(diff) > 0.08) {
            requestAnimationFrame(renderScroll);
        } else {
            currentScrollY = targetScrollY;
            isTicking = false;
        }
    }

    window.addEventListener('scroll', function() {
        targetScrollY = window.pageYOffset || document.documentElement.scrollTop;
        if (!isTicking) {
            isTicking = true;
            requestAnimationFrame(renderScroll);
        }
    }, { passive: true });

    // Initial render
    renderScroll();
})();
</script>

<!-- Upgraded Client Logos Section (Balanced Architectural Hairline Logo Wall) -->
<style>
.gfx-clients-section {
    padding: 56px 0 48px;
    background: #F8FAF8;
}
.gfx-clients-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 22px;
}
.gfx-clients-eyebrow {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    font-size: 11.5px;
    font-weight: 700;
    letter-spacing: 0.12em;
    text-transform: uppercase;
    color: #024442;
}
.gfx-clients-eyebrow::before {
    content: '';
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: #B6F763;
    box-shadow: 0 0 0 2px #024442;
}
.gfx-clients-controls {
    display: inline-flex;
    align-items: center;
    gap: 8px;
}
.gfx-client-ctrl-btn {
    height: 36px;
    min-width: 36px;
    padding: 0 12px;
    border-radius: 999px;
    background: #ffffff;
    border: 1px solid rgba(2, 68, 66, 0.14);
    color: #024442;
    font-size: 12.5px;
    font-weight: 700;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    cursor: pointer;
    transition: background-color 0.2s ease, color 0.2s ease, border-color 0.2s ease, transform 0.2s ease;
}
.gfx-client-ctrl-btn--icon {
    width: 36px;
    padding: 0;
}
.gfx-client-ctrl-btn:hover {
    background: #024442;
    border-color: #024442;
    color: #B6F763;
    transform: translateY(-1px);
}
.gfx-logo-cell img.is-swapping {
    opacity: 0 !important;
    transform: scale(0.9) !important;
}
.gfx-logo-wall {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    background: rgba(2, 68, 66, 0.09);
    gap: 1px;
    border: 1px solid rgba(2, 68, 66, 0.09);
    border-radius: 22px;
    overflow: hidden;
}
.gfx-logo-cell {
    background: #ffffff;
    height: 108px;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 20px 24px;
    transition: background-color 0.25s ease;
}
.gfx-logo-cell:hover {
    background: #f3f9f1;
}
.gfx-logo-cell img {
    max-height: 40px;
    max-width: 132px;
    width: auto;
    object-fit: contain;
    filter: grayscale(100%);
    opacity: 0.62;
    transition: filter 0.28s ease, opacity 0.28s ease, transform 0.28s ease;
}
.gfx-logo-cell:hover img {
    filter: grayscale(0%);
    opacity: 1;
    transform: scale(1.06);
}
.gfx-logo-cell--cta {
    background: #024442;
    color: #ffffff !important;
    text-decoration: none !important;
    flex-direction: column;
    gap: 4px;
    text-align: center;
    transition: background-color 0.25s ease;
}
.gfx-logo-cell--cta:hover {
    background: #035a57;
}
.gfx-logo-cell--cta span {
    font-size: 13.5px;
    font-weight: 700;
    color: #ffffff;
    display: inline-flex;
    align-items: center;
    gap: 7px;
}
.gfx-logo-cell--cta span i {
    color: #B6F763;
    font-size: 12px;
    transition: transform 0.2s ease;
}
.gfx-logo-cell--cta:hover span i {
    transform: translateX(3px);
}
.gfx-logo-cell--cta small {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 10.5px;
    color: rgba(182, 247, 99, 0.85);
    letter-spacing: 0.06em;
    text-transform: uppercase;
}
@media (max-width: 991.98px) {
    .gfx-logo-wall {
        grid-template-columns: repeat(2, 1fr);
    }
}
@media (max-width: 575.98px) {
    .gfx-clients-section {
        padding: 32px 0 28px !important;
    }
    .gfx-clients-head {
        margin-bottom: 14px;
    }
    .gfx-client-ctrl-btn {
        height: 32px;
        min-width: 32px;
        font-size: 11.5px;
        padding: 0 10px;
    }
    .gfx-client-ctrl-btn--icon {
        width: 32px;
        padding: 0;
    }
    .gfx-logo-wall {
        border-radius: 16px;
    }
    .gfx-logo-cell {
        height: 76px;
        padding: 14px 16px;
    }
    .gfx-logo-cell img {
        max-height: 28px;
        max-width: 100px;
    }
    .gfx-logo-cell--cta span {
        font-size: 12px;
    }
    .gfx-logo-cell--cta small {
        font-size: 9.5px;
    }
}
</style>

<section class="trusted-by gfx-clients-section" id="trustedBy">
    <div class="container">
        <div class="gfx-clients-head" data-aos="fade-up">
            <span class="gfx-clients-eyebrow">Trusted By Industry Leaders &amp; Growing Brands</span>
            <div class="gfx-clients-controls" aria-label="Explore client logos">
                <button type="button" class="gfx-client-ctrl-btn" id="gfxLogosShuffle" title="Shuffle clients">
                    <i class="fas fa-random"></i>
                    <span>Shuffle</span>
                </button>
                <button type="button" class="gfx-client-ctrl-btn gfx-client-ctrl-btn--icon" id="gfxLogosPrev" aria-label="Previous clients">
                    <i class="fas fa-arrow-left"></i>
                </button>
                <button type="button" class="gfx-client-ctrl-btn gfx-client-ctrl-btn--icon" id="gfxLogosNext" aria-label="Next clients">
                    <i class="fas fa-arrow-right"></i>
                </button>
            </div>
        </div>

        <div class="gfx-logo-wall" id="gfxLogoWall" data-aos="fade-up">
            <?php
            $initialLogos = array_slice($logos, 0, 7);
            foreach ($initialLogos as $logoPath):
            ?>
            <div class="gfx-logo-cell gfx-logo-slot">
                <img src="<?= htmlspecialchars($logoPath) ?>" alt="Client partner brand logo" loading="lazy">
            </div>
            <?php endforeach; ?>

            <a href="#" data-bs-toggle="modal" data-bs-target="#projectRequestModal" class="gfx-logo-cell gfx-logo-cell--cta">
                <span>Your Brand Next? <i class="fas fa-arrow-right"></i></span>
                <small>Start a Project</small>
            </a>
        </div>
        <script type="application/json" id="gfxAllClientLogos"><?= json_encode(array_values($logos), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
    </div>
</section>

<script>
(function () {
    const dataEl = document.getElementById('gfxAllClientLogos');
    const slots = Array.from(document.querySelectorAll('#gfxLogoWall .gfx-logo-slot img'));
    if (!dataEl || !slots.length) return;

    let pool = [];
    try { pool = JSON.parse(dataEl.textContent || '[]'); } catch (_) {}
    if (pool.length <= 1) return;

    let order = pool.slice();
    let offset = 0;

    function renderSlots() {
        slots.forEach(img => img.classList.add('is-swapping'));
        setTimeout(() => {
            slots.forEach((img, idx) => {
                const src = order[(offset + idx) % order.length];
                if (src) img.src = src;
            });
            requestAnimationFrame(() => {
                slots.forEach(img => img.classList.remove('is-swapping'));
            });
        }, 160);
    }

    const prevBtn = document.getElementById('gfxLogosPrev');
    const nextBtn = document.getElementById('gfxLogosNext');
    const shufBtn = document.getElementById('gfxLogosShuffle');

    if (prevBtn) {
        prevBtn.addEventListener('click', () => {
            offset = (offset - 1 + order.length) % order.length;
            renderSlots();
        });
    }
    if (nextBtn) {
        nextBtn.addEventListener('click', () => {
            offset = (offset + 1) % order.length;
            renderSlots();
        });
    }
    if (shufBtn) {
        shufBtn.addEventListener('click', () => {
            for (let i = order.length - 1; i > 0; i--) {
                const j = Math.floor(Math.random() * (i + 1));
                const tmp = order[i];
                order[i] = order[j];
                order[j] = tmp;
            }
            offset = 0;
            renderSlots();
        });
    }
})();
</script>

<!-- ── UPGRADED CREATIVE SOLUTIONS SECTION ── -->
<style>
.services-clean-section {
    background-color: #F8FAF8;
    padding: 95px 0 90px;
    position: relative;
    overflow: hidden;
}

.services-clean-header {
    margin-bottom: 50px;
}

.services-pill-badge {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 6px 16px;
    background: #ffffff;
    border: 1px solid rgba(2, 68, 66, 0.12);
    border-radius: 999px;
    font-size: 12px;
    font-weight: 700;
    letter-spacing: 0.12em;
    color: #024442;
    margin-bottom: 16px;
    box-shadow: 0 2px 8px rgba(2, 68, 66, 0.04);
}

.services-pill-badge .pill-dot {
    width: 7px;
    height: 7px;
    background: #B6F763;
    border-radius: 50%;
    box-shadow: 0 0 6px rgba(182, 247, 99, 0.9);
}

.services-clean-title {
    font-size: clamp(2.3rem, 4.4vw, 3.4rem);
    font-weight: 850;
    color: #111111;
    letter-spacing: -0.035em;
    margin-bottom: 14px;
    line-height: 1.15;
}

.services-clean-accent {
    position: relative;
    display: inline-block;
    color: #024442;
    z-index: 1;
}

.services-clean-accent::after {
    content: '';
    position: absolute;
    left: -3%;
    bottom: 0.08em;
    width: 106%;
    height: 0.3em;
    background: #B6F763;
    z-index: -1;
    border-radius: 3px;
}

.services-clean-subtext {
    font-size: clamp(1rem, 1.25vw, 1.14rem);
    color: #64748b;
    max-width: 560px;
    margin: 0 auto;
    line-height: 1.6;
}

/* Clean Minimal Accent Service Cards (Icon-Free) */
.service-clean-card {
    position: relative;
    background: #B6F763;
    border: 1px solid rgba(2, 68, 66, 0.08);
    border-radius: 20px;
    padding: 34px 30px 30px;
    height: 100%;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    text-align: left;
    transition: background-color 0.28s ease,
                transform 0.28s cubic-bezier(0.16, 1, 0.3, 1),
                box-shadow 0.28s ease,
                border-color 0.28s ease;
}

.service-clean-card:hover {
    background: #024442;
    border-color: #024442;
    transform: translateY(-6px);
    box-shadow: 0 18px 36px -10px rgba(2, 68, 66, 0.22);
}

.service-card-index {
    display: block;
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: 13px;
    font-weight: 700;
    letter-spacing: 0.08em;
    color: rgba(2, 68, 66, 0.55);
    margin-bottom: 20px;
    transition: color 0.28s ease;
}

.service-clean-card:hover .service-card-index {
    color: rgba(182, 247, 99, 0.72);
}

.service-card-body {
    display: flex;
    flex-direction: column;
    flex-grow: 1;
}

.service-card-title {
    font-size: 1.32rem;
    font-weight: 800;
    color: #024442;
    line-height: 1.25;
    letter-spacing: -0.025em;
    margin: 0 0 12px 0;
    transition: color 0.28s ease;
}

.service-clean-card:hover .service-card-title {
    color: #ffffff;
}

.service-card-desc {
    font-size: 0.94rem;
    color: rgba(2, 68, 66, 0.82);
    line-height: 1.65;
    margin: 0 0 28px 0;
    flex-grow: 1;
    transition: color 0.28s ease;
}

.service-clean-card:hover .service-card-desc {
    color: rgba(255, 255, 255, 0.8);
}

.service-card-link {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    font-size: 14px;
    font-weight: 700;
    color: #024442 !important;
    text-decoration: none !important;
    margin-top: auto;
    transition: color 0.28s ease, gap 0.25s ease;
}

.service-card-link::after {
    content: '';
    position: absolute;
    inset: 0;
}

.service-card-arrow {
    display: inline-block;
    transition: transform 0.25s ease;
}

.service-clean-card:hover .service-card-link {
    color: #B6F763 !important;
    gap: 12px;
}

.service-clean-card:hover .service-card-arrow {
    transform: translateX(3px);
}

/* Explore all services button */
.services-btn-explore {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    background: #024442;
    color: #ffffff !important;
    font-size: 15px;
    font-weight: 600;
    padding: 15px 36px;
    border-radius: 999px;
    text-decoration: none !important;
    box-shadow: 0 4px 18px rgba(2, 68, 66, 0.16);
    transition: all 0.25s ease;
    border: 1px solid #024442;
}

.services-btn-explore:hover {
    background: #035a57;
    transform: translateY(-2px);
    box-shadow: 0 8px 24px rgba(2, 68, 66, 0.24);
}

.services-btn-explore i {
    color: #B6F763;
    font-size: 13px;
    transition: transform 0.2s ease;
}

.services-btn-explore:hover i {
    transform: translateX(3px);
}

@media (prefers-reduced-motion: reduce) {
    .service-clean-card,
    .service-card-index,
    .service-card-title,
    .service-card-desc,
    .service-card-link,
    .service-card-arrow {
        transition: none !important;
    }
    .service-clean-card:hover {
        transform: none;
    }
}

@media (max-width: 768px) {
    .services-clean-section {
        padding: 65px 0 60px;
    }
    .service-clean-card {
        padding: 28px 22px 26px;
        border-radius: 18px;
    }
    .service-card-title {
        font-size: 1.22rem;
    }
}
</style>

<section class="services-clean-section text-center" id="services">
    <div class="container">
        <!-- Section Header -->
        <div class="services-clean-header" data-aos="fade-up">
            <div class="services-pill-badge">
                <span class="pill-dot"></span>
                <span>WHAT WE DO</span>
            </div>
            <h2 class="services-clean-title">Our Digital <span class="services-clean-accent">Services.</span></h2>
            <p class="services-clean-subtext">Complete digital solutions for modern businesses — from branding and custom websites to scalable software, performance marketing, and AI automation.</p>
        </div>

        <!-- Clean Accent Service Cards Grid (Icon-Free) -->
        <div class="row g-4" data-aos="fade-up">
            <!-- Card 1: Branding & Creative Design -->
            <div class="col-lg-4 col-md-6">
                <article class="service-clean-card">
                    <span class="service-card-index">01</span>
                    <div class="service-card-body">
                        <h3 class="service-card-title">Branding &amp; Creative Design</h3>
                        <p class="service-card-desc">Bespoke brand strategy, visual identities, logos, style guidelines, and marketing collaterals that distinguish your business.</p>
                        <a href="<?= BASE_URL ?>services#branding-creative-design" class="service-card-link">
                            <span>Explore Service</span>
                            <span class="service-card-arrow" aria-hidden="true">&rarr;</span>
                        </a>
                    </div>
                </article>
            </div>

            <!-- Card 2: Website Design & Development -->
            <div class="col-lg-4 col-md-6">
                <article class="service-clean-card">
                    <span class="service-card-index">02</span>
                    <div class="service-card-body">
                        <h3 class="service-card-title">Website Design &amp; Development</h3>
                        <p class="service-card-desc">High-speed, conversion-focused, and SEO-optimized responsive websites built on modern architectures that drive sustainable growth.</p>
                        <a href="<?= BASE_URL ?>services#website-design-development" class="service-card-link">
                            <span>Explore Service</span>
                            <span class="service-card-arrow" aria-hidden="true">&rarr;</span>
                        </a>
                    </div>
                </article>
            </div>

            <!-- Card 3: Custom Software & SaaS Development -->
            <div class="col-lg-4 col-md-6">
                <article class="service-clean-card">
                    <span class="service-card-index">03</span>
                    <div class="service-card-body">
                        <h3 class="service-card-title">Custom Software &amp; SaaS</h3>
                        <p class="service-card-desc">End-to-end custom software development, cloud web applications, CRM/ERP platforms, and scalable multi-tenant SaaS products.</p>
                        <a href="<?= BASE_URL ?>services#custom-software-saas" class="service-card-link">
                            <span>Explore Service</span>
                            <span class="service-card-arrow" aria-hidden="true">&rarr;</span>
                        </a>
                    </div>
                </article>
            </div>

            <!-- Card 4: Digital Marketing & Content -->
            <div class="col-lg-4 col-md-6">
                <article class="service-clean-card">
                    <span class="service-card-index">04</span>
                    <div class="service-card-body">
                        <h3 class="service-card-title">Digital Marketing &amp; Content</h3>
                        <p class="service-card-desc">Targeted search engine optimization (SEO), paid ads, brand storytelling, and strategic content pipelines that convert prospects into clients.</p>
                        <a href="<?= BASE_URL ?>services#digital-marketing-growth" class="service-card-link">
                            <span>Explore Service</span>
                            <span class="service-card-arrow" aria-hidden="true">&rarr;</span>
                        </a>
                    </div>
                </article>
            </div>

            <!-- Card 5: AI & Business Automation -->
            <div class="col-lg-4 col-md-6">
                <article class="service-clean-card">
                    <span class="service-card-index">05</span>
                    <div class="service-card-body">
                        <h3 class="service-card-title">AI &amp; Business Automation</h3>
                        <p class="service-card-desc">Custom AI assistants, intelligent workflow automations, API integrations, and operational tools that streamline work and eliminate bottlenecks.</p>
                        <a href="<?= BASE_URL ?>services#ai-business-automation" class="service-card-link">
                            <span>Explore Service</span>
                            <span class="service-card-arrow" aria-hidden="true">&rarr;</span>
                        </a>
                    </div>
                </article>
            </div>

            <!-- Card 6: Mobile App Development -->
            <div class="col-lg-4 col-md-6">
                <article class="service-clean-card">
                    <span class="service-card-index">06</span>
                    <div class="service-card-body">
                        <h3 class="service-card-title">Mobile App Development</h3>
                        <p class="service-card-desc">Intuitive, cross-platform and native iOS and Android applications engineered for fluid user journeys and high customer retention.</p>
                        <a href="<?= BASE_URL ?>services#mobile-app-development" class="service-card-link">
                            <span>Explore Service</span>
                            <span class="service-card-arrow" aria-hidden="true">&rarr;</span>
                        </a>
                    </div>
                </article>
            </div>

            <!-- Action Button -->
            <div class="col-12 text-center mt-5">
                <a href="<?= BASE_URL ?>services" class="gfx-btn gfx-btn--primary gfx-btn--lg">
                    <span>Explore All Services &amp; Packages</span>
                    <i class="fas fa-arrow-right"></i>
                </a>
            </div>
        </div>
    </div>
</section>
        <section class="work-cards" id="portfolio">
            <div class="container">
                <div class="work-section-header" data-aos="fade-up">
                    <div class="work-header-copy">
                        <div class="gfx-eyebrow">
                            <span class="gfx-eyebrow__dot"></span>
                            <span>Featured Work</span>
                        </div>
                        <h2 class="work-section-title">Creative <span class="gfx-highlight">Portfolio.</span></h2>
                        <p class="work-section-sub">Selected branding, custom websites, and digital products we have delivered for growing businesses.</p>
                    </div>
                    <div class="work-header-actions">
                        <a href="<?= BASE_URL ?>portfolio" class="gfx-btn gfx-btn--outline">
                            <span>All Projects</span>
                            <i class="fas fa-arrow-right"></i>
                        </a>
                        <a href="#" class="gfx-btn gfx-btn--primary" data-bs-toggle="modal" data-bs-target="#projectRequestModal">
                            <span>Request Project</span>
                            <i class="fas fa-arrow-right"></i>
                        </a>
                    </div>
                </div>

                <div class="row g-4 align-items-stretch" data-aos="fade-up">
                    <?php
                    if ($result && $result->num_rows > 0):
                    while ($project = $result->fetch_assoc()):
                        $p_name = htmlspecialchars($project['project_name']);
                        $raw_cat = trim((string)($project['category'] ?? ''));
                        $p_cat = $raw_cat !== '' ? ucwords(str_replace(['-', '_'], ' ', $raw_cat)) : 'Featured Project';
                        $p_alt = $p_name . " by Graphicafix digital solutions agency";
                        if (stripos($p_name, 'Qaswa') !== false) {
                            $p_alt = "Qaswa Elevators brand identity and logo design by Graphicafix";
                        } elseif (stripos($p_name, 'Zarmall') !== false) {
                            $p_alt = "Zarmall clothing brand identity designed by Graphicafix";
                        } elseif (stripos($p_name, 'Emanon') !== false) {
                            $p_alt = "Emanon Institute website and branding project by Graphicafix";
                        } elseif (stripos($p_name, 'Islamabad Elevators') !== false) {
                            $p_alt = "Islamabad Elevators visual identity project by Graphicafix";
                        } elseif (stripos($p_name, 'Bab-ul-Ilm') !== false) {
                            $p_alt = "Bab-ul-Ilm digital platform project by Graphicafix";
                        } elseif (stripos($p_name, 'Glowing Star') !== false) {
                            $p_alt = "Glowing Star Windows Design Project by Graphicafix";
                        } elseif (stripos($p_name, 'KBRose') !== false) {
                            $p_alt = "KBRose Foundation School branding project by Graphicafix";
                        }
                    ?>
                        <div class="col-lg-3 col-md-6">
                            <a href="project_details.php?id=<?= intval($project['id']) ?>" class="work-card-link" aria-label="<?= $p_name ?>">
                                <article class="work-card-single">
                                    <div class="work-card-media">
                                        <img src="<?= !empty($project['thumbnail']) ? 'admin/' . htmlspecialchars($project['thumbnail']) : 'assets/images/placeholder.png' ?>" alt="<?= htmlspecialchars($p_alt) ?>" loading="lazy">
                                    </div>
                                    <div class="work-card-body">
                                        <div class="work-card-info">
                                            <span class="work-card-cat"><?= htmlspecialchars($p_cat) ?></span>
                                            <h3 class="work-card-title"><?= $p_name ?></h3>
                                        </div>
                                        <span class="work-card-arrow" aria-hidden="true">
                                            <i class="fas fa-arrow-right"></i>
                                        </span>
                                    </div>
                                </article>
                            </a>
                        </div>
                    <?php
                        $counter++;
                        if ($counter >= 7) break;
                    endwhile;
                    endif;
                    ?>

                    <div class="col-lg-3 col-md-6">
                        <a href="<?= BASE_URL ?>portfolio" class="work-card-link" aria-label="Explore full Graphicafix portfolio">
                            <div class="work-card-more">
                                <span class="work-more-icon" aria-hidden="true">
                                    <i class="fas fa-th-large"></i>
                                </span>
                                <div class="work-more-copy">
                                    <h3 class="work-more-title">Explore Full Portfolio</h3>
                                    <p class="work-more-desc">Browse all case studies and recent creative work.</p>
                                </div>
                                <span class="work-more-cta">
                                    <span>View All Work</span>
                                    <i class="fas fa-arrow-right"></i>
                                </span>
                            </div>
                        </a>
                    </div>
                </div>
            </div>
        </section>
            <!-- Infinite Marquee Text Section (Continuous Loop) -->
            <div class="scroll-text-wrapper" id="marqueeWrapper">
                <div class="scroll-text" id="marqueeScrollTrack">
                    <?php for ($m = 0; $m < 6; $m++): ?>
                    <span class="line" <?= ($m > 0) ? 'aria-hidden="true"' : ''; ?>>
                        <span class="w1">FIX</span>
                        <span class="w2">ENHANCE</span>
                        <span class="w3">AND</span>
                        <span class="w4">ELEVATE</span>
                        <span class="w5">YOUR</span>
                        <span class="w6">BRANDS</span>
                        <svg class="scroll-star" viewBox="0 0 24 24"><path d="M12 0L14.5 9.5L24 12L14.5 14.5L12 24L9.5 14.5L0 12L9.5 9.5Z"/></svg>
                    </span>
                    <?php endfor; ?>
                </div>
            </div>
<style>
/* ── UNIQUE SCROLL-ILLUMINATING EDITORIAL WORKFLOW TIMELINE ── */
.gfx-proc-section {
    padding: 96px 0;
    background: #F8FAF8;
}
.gfx-proc-layout {
    display: grid;
    grid-template-columns: 0.85fr 1.15fr;
    gap: clamp(32px, 5vw, 72px);
    align-items: start;
}
.gfx-proc-sticky {
    position: sticky;
    top: 112px;
}
.gfx-proc-eyebrow {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 6px 14px;
    border-radius: 999px;
    background: #edf7ea;
    color: #024442;
    font-size: 11.5px;
    font-weight: 700;
    letter-spacing: 0.12em;
    text-transform: uppercase;
    margin-bottom: 14px;
}
.gfx-proc-title {
    font-size: clamp(2rem, 4vw, 3.1rem);
    font-weight: 800;
    letter-spacing: -0.035em;
    line-height: 1.08;
    color: #0b1f1e;
    margin: 0 0 16px 0;
}
.gfx-proc-title span {
    position: relative;
    display: inline-block;
    color: #024442;
    z-index: 1;
}
.gfx-proc-title span::after {
    content: '';
    position: absolute;
    left: -2%;
    bottom: 0.08em;
    width: 104%;
    height: 0.28em;
    background: #B6F763;
    border-radius: 4px;
    z-index: -1;
}
.gfx-proc-sub {
    font-size: 0.98rem;
    line-height: 1.65;
    color: #556b68;
    margin: 0 0 28px 0;
    max-width: 390px;
}
.gfx-proc-readout {
    display: inline-flex;
    align-items: baseline;
    gap: 10px;
    padding-top: 18px;
    border-top: 1px solid rgba(2, 68, 66, 0.12);
}
.gfx-proc-readout-num {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 2.6rem;
    font-weight: 800;
    line-height: 1;
    letter-spacing: -0.04em;
    color: #024442;
}
.gfx-proc-readout-total {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 0.9rem;
    font-weight: 600;
    color: #7a908d;
}
.gfx-proc-readout-name {
    margin-left: 8px;
    font-size: 0.92rem;
    font-weight: 700;
    color: #024442;
    background: #edf7ea;
    padding: 4px 12px;
    border-radius: 999px;
}

/* Right-side Continuous Spine */
.gfx-spine {
    position: relative;
    padding-left: 52px;
}
.gfx-spine-rail {
    position: absolute;
    top: 18px;
    bottom: 18px;
    left: 19px;
    width: 2px;
    background: rgba(2, 68, 66, 0.12);
    border-radius: 2px;
}
.gfx-spine-fill {
    position: absolute;
    top: 0;
    left: 0;
    width: 100%;
    height: 16%;
    background: linear-gradient(180deg, #024442 0%, #B6F763 100%);
    border-radius: 2px;
    transition: height 0.45s cubic-bezier(0.22, 1, 0.36, 1);
}
.gfx-spine-step {
    position: relative;
    padding: 6px 0 34px 0;
    border-bottom: 1px solid rgba(2, 68, 66, 0.09);
    margin-bottom: 28px;
    cursor: pointer;
    opacity: 0.62;
    transition: opacity 0.3s ease, transform 0.3s ease;
}
.gfx-spine-step:last-child {
    border-bottom: none;
    margin-bottom: 0;
    padding-bottom: 6px;
}
.gfx-spine-step.is-active,
.gfx-spine-step:hover {
    opacity: 1;
}
.gfx-spine-node {
    position: absolute;
    left: -52px;
    top: 4px;
    width: 40px;
    height: 40px;
    border-radius: 50%;
    background: #ffffff;
    border: 2px solid rgba(2, 68, 66, 0.22);
    color: #024442;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 12px;
    font-weight: 800;
    display: flex;
    align-items: center;
    justify-content: center;
    z-index: 2;
    transition: background-color 0.28s ease, border-color 0.28s ease, color 0.28s ease, box-shadow 0.28s ease, transform 0.28s ease;
}
.gfx-spine-step.is-active .gfx-spine-node,
.gfx-spine-step:hover .gfx-spine-node {
    background: #024442;
    border-color: #024442;
    color: #B6F763;
    box-shadow: 0 0 0 5px rgba(182, 247, 99, 0.42);
    transform: scale(1.06);
}
.gfx-spine-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 8px;
}
.gfx-spine-title {
    font-size: clamp(1.25rem, 2.1vw, 1.55rem);
    font-weight: 800;
    letter-spacing: -0.025em;
    color: #0b1f1e;
    margin: 0;
}
.gfx-spine-tag {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11px;
    font-weight: 700;
    color: #024442;
    background: #ffffff;
    border: 1px solid rgba(2, 68, 66, 0.12);
    padding: 4px 10px;
    border-radius: 999px;
}
.gfx-spine-desc {
    font-size: 0.96rem;
    line-height: 1.65;
    color: #4f6663;
    margin: 0 0 12px 0;
}
.gfx-spine-deliverable {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    font-size: 12.5px;
    font-weight: 700;
    color: #024442;
}
.gfx-spine-deliverable i {
    color: #0a7a75;
    font-size: 11px;
}

@media (max-width: 991.98px) {
    .gfx-proc-layout {
        grid-template-columns: 1fr;
        gap: 28px;
    }
    .gfx-proc-sticky {
        position: static;
    }
    .gfx-proc-readout {
        display: none;
    }
}
@media (max-width: 575.98px) {
    .gfx-proc-section {
        padding: 40px 0 !important;
    }
    .gfx-spine {
        padding-left: 38px;
    }
    .gfx-spine-rail {
        left: 13px;
    }
    .gfx-spine-node {
        left: -38px;
        width: 28px;
        height: 28px;
        font-size: 10.5px;
    }
    .gfx-spine-step {
        opacity: 1;
        padding: 2px 0 22px 0;
        margin-bottom: 20px;
    }
    .gfx-spine-title {
        font-size: 1.1rem;
    }
    .gfx-spine-desc {
        font-size: 0.86rem;
        line-height: 1.55;
        margin-bottom: 8px;
    }
    .gfx-spine-tag {
        font-size: 10px;
        padding: 3px 8px;
    }
    .gfx-spine-deliverable {
        font-size: 12px;
    }
}
</style>

<?php
$gfxProcessSteps = [
    ['01', 'Planning',    'We analyze your business objectives, target audience, and project scope to map out an agile, goal-driven roadmap.', 'Sprint Roadmap',         'Week 1'],
    ['02', 'Design',      'Our creative team crafts bespoke, high-conversion UI/UX wireframes, visual prototypes, and brand identities tailored to your audience.', 'Visual Prototypes',      'Weeks 1–2'],
    ['03', 'Development', 'We engineer scalable, secure, and clean-code architectures using modern frameworks and performance-optimized standards.', 'Production Codebase',    'Weeks 2–5'],
    ['04', 'Testing',     'Rigorous quality assurance, cross-browser compatibility, security audits, and performance testing ensure flawless execution.', 'QA & Security Sign-Off', 'Week 5'],
    ['05', 'Launch',      'Seamless deployment to production environments with zero downtime, comprehensive SEO setup, and live monitoring.', 'Live Launch & SEO',      'Week 6'],
    ['06', 'Support',     'Continuous maintenance, security patches, performance tuning, and scalable feature updates to ensure long-term growth.', 'SLA & Feature Upgrades', 'Ongoing'],
];
?>

<section class="process-section gfx-proc-section" id="process">
    <div class="container">
        <div class="gfx-proc-layout">
            <!-- Sticky Left Editorial Column -->
            <div class="gfx-proc-sticky" data-aos="fade-up">
                <div class="gfx-proc-eyebrow">Step By Step Process</div>
                <h2 class="gfx-proc-title">We Complete Every <span>Step Carefully.</span></h2>
                <p class="gfx-proc-sub">From initial strategy to post-launch scaling, every milestone follows a transparent, disciplined path — zero guesswork.</p>

                <div class="gfx-proc-readout" aria-live="polite">
                    <span class="gfx-proc-readout-num" id="gfxSpineNum">01</span>
                    <span class="gfx-proc-readout-total">/ 06</span>
                    <span class="gfx-proc-readout-name" id="gfxSpineName">Planning</span>
                </div>
            </div>

            <!-- Right Living Vertical Spine -->
            <div class="gfx-spine" id="gfxSpine">
                <div class="gfx-spine-rail" aria-hidden="true">
                    <div class="gfx-spine-fill" id="gfxSpineFill"></div>
                </div>

                <?php foreach ($gfxProcessSteps as $i => $st): ?>
                <div class="gfx-spine-step <?= $i === 0 ? 'is-active' : '' ?>"
                     data-idx="<?= $i ?>"
                     data-num="<?= $st[0] ?>"
                     data-name="<?= htmlspecialchars($st[1]) ?>">
                    <div class="gfx-spine-node" aria-hidden="true"><?= $st[0] ?></div>
                    <div class="gfx-spine-top">
                        <h3 class="gfx-spine-title"><?= htmlspecialchars($st[1]) ?></h3>
                        <span class="gfx-spine-tag"><?= htmlspecialchars($st[4]) ?></span>
                    </div>
                    <p class="gfx-spine-desc"><?= htmlspecialchars($st[2]) ?></p>
                    <div class="gfx-spine-deliverable">
                        <i class="fas fa-check-circle"></i>
                        <span>Deliverable: <?= htmlspecialchars($st[3]) ?></span>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</section>

<script>
(function () {
    const steps = Array.from(document.querySelectorAll('.gfx-spine-step'));
    const fill = document.getElementById('gfxSpineFill');
    const numEl = document.getElementById('gfxSpineNum');
    const nameEl = document.getElementById('gfxSpineName');
    if (!steps.length) return;

    function activate(idx) {
        steps.forEach((s, i) => s.classList.toggle('is-active', i === idx));
        const active = steps[idx];
        if (fill) fill.style.height = (((idx + 1) / steps.length) * 100).toFixed(1) + '%';
        if (numEl && active) numEl.textContent = active.dataset.num;
        if (nameEl && active) nameEl.textContent = active.dataset.name;
    }

    steps.forEach((step, idx) => {
        step.addEventListener('click', () => activate(idx));
        step.addEventListener('mouseenter', () => activate(idx));
    });

    if ('IntersectionObserver' in window) {
        const obs = new IntersectionObserver(entries => {
            entries.forEach(en => {
                if (en.isIntersecting) {
                    const idx = parseInt(en.target.dataset.idx || '0', 10);
                    activate(idx);
                }
            });
        }, { rootMargin: '-32% 0px -45% 0px', threshold: 0.1 });
        steps.forEach(s => obs.observe(s));
    }
})();
</script>
        <section class="why-choose-us">
    <h2>Why Businesses Choose Graphicafix</h2>
    <div class="container">
    <div class="wcu-grid">
        <div class="wcu-card">
            <i class="far fa-lightbulb"></i>
            <h3>Integrated Expertise</h3>
            <p>From visual branding to custom code and AI, we bring all digital capabilities under one agile roof.</p>
        </div>

        <div class="wcu-card">
            <i class="far fa-gem"></i>
            <h3>High Standards</h3>
            <p>Every digital product is engineered with precision, exceptional UX, clean code, and search visibility.</p>
        </div>

        <div class="wcu-card">
            <i class="far fa-clock"></i>
            <h3>On-Time Delivery</h3>
            <p>Transparent sprint planning and agile communication ensure your projects launch reliably on schedule.</p>
        </div>

        <div class="wcu-card">
            <i class="far fa-handshake"></i>
            <h3>Long-Term Partnership</h3>
            <p>We serve as an ongoing technology and growth partner for businesses across Pakistan, the UK, and globally.</p>
        </div>
    </div>
    </div>
</section>

<section class="project-showcase-section" id="featured-case-studies">
    <div class="container">
        <div class="project-showcase-header" data-aos="fade-up">
            <div class="project-showcase-copy">
                <div class="gfx-eyebrow">
                    <span class="gfx-eyebrow__dot"></span>
                    <span>Case Studies</span>
                </div>
                <h2 class="project-showcase-title">Selected <span class="gfx-highlight">Projects.</span></h2>
                <p class="project-showcase-sub">A closer look at how we pair strategy, design, and engineering for real client outcomes.</p>
            </div>
            <a href="<?= BASE_URL ?>portfolio" class="gfx-btn gfx-btn--outline">
                <span>View Full Portfolio</span>
                <i class="fas fa-arrow-right"></i>
            </a>
        </div>

        <div class="project-grid" data-aos="fade-up">
        <?php
        // Fetch 4 spotlight projects
        $projectQuery = "SELECT id, project_name, category, public_description, thumbnail FROM projects WHERE visibility = 'public' ORDER BY created_at LIMIT 4";
        $result = ($conn instanceof mysqli) ? @$conn->query($projectQuery) : false;

        // Alternating 12-col architectural bento spans: Row 1 (7 + 5), Row 2 (5 + 7)
        $layoutClasses = ['project-span-wide', 'project-span-compact', 'project-span-compact', 'project-span-wide'];

        $index = 0;
        if ($result && $result->num_rows > 0):
        while ($project = $result->fetch_assoc()):
            $projectName = htmlspecialchars($project['project_name']);
            $rawCategory = trim((string)($project['category'] ?? ''));
            $projectCategory = $rawCategory !== '' ? ucwords(str_replace(['-', '_'], ' ', $rawCategory)) : 'Case Study';
            $rawDesc = trim((string)preg_replace('/\s+/', ' ', strip_tags((string)($project['public_description'] ?? ''))));
            $projectImgSrc = !empty($project['thumbnail'])
                ? 'admin/' . htmlspecialchars($project['thumbnail'])
                : 'assets/images/placeholder.png';
            $projectID = intval($project['id']);
            $class = $layoutClasses[$index] ?? 'project-span-compact';
            $projectNum = str_pad((string)($index + 1), 2, '0', STR_PAD_LEFT);

            $p_alt_thumb = $projectName . " by Graphicafix digital solutions agency";
            if (stripos($projectName, 'Qaswa') !== false) {
                $p_alt_thumb = "Qaswa Elevators brand identity and logo design by Graphicafix";
            } elseif (stripos($projectName, 'Zarmall') !== false) {
                $p_alt_thumb = "Zarmall clothing brand identity designed by Graphicafix";
            } elseif (stripos($projectName, 'Emanon') !== false) {
                $p_alt_thumb = "Emanon Institute website and branding project by Graphicafix";
            } elseif (stripos($projectName, 'Islamabad Elevators') !== false) {
                $p_alt_thumb = "Islamabad Elevators visual identity project by Graphicafix";
            } elseif (stripos($projectName, 'Bab-ul-Ilm') !== false) {
                $p_alt_thumb = "Bab-ul-Ilm digital platform project by Graphicafix";
            } elseif (stripos($projectName, 'Glowing Star') !== false) {
                $p_alt_thumb = "Glowing Star Windows Design Project by Graphicafix";
            } elseif (stripos($projectName, 'KBRose') !== false) {
                $p_alt_thumb = "KBRose Foundation School branding project by Graphicafix";
            }
        ?>
            <a href="project_details.php?id=<?= $projectID ?>" class="project-item <?= $class ?>" aria-label="<?= $projectName ?>">
                <article class="project-bento-card">
                    <div class="project-bento-media">
                        <img src="<?= $projectImgSrc ?>" alt="<?= htmlspecialchars($p_alt_thumb) ?>" loading="lazy">
                    </div>
                    <div class="project-bento-body">
                        <div class="project-bento-top">
                            <div class="project-bento-meta">
                                <span class="project-bento-num"><?= $projectNum ?></span>
                                <span class="project-bento-sep" aria-hidden="true"></span>
                                <span class="project-bento-cat"><?= htmlspecialchars($projectCategory) ?></span>
                            </div>
                            <span class="project-bento-arrow" aria-hidden="true">
                                <i class="fas fa-arrow-right"></i>
                            </span>
                        </div>
                        <h3 class="project-bento-title"><?= $projectName ?></h3>
                        <?php if ($rawDesc !== ''): ?>
                            <p class="project-bento-desc"><?= htmlspecialchars($rawDesc) ?></p>
                        <?php endif; ?>
                    </div>
                </article>
            </a>
        <?php
            $index++;
        endwhile;
        endif;
        ?>
        </div>
    </div>
</section>

<section id="contact" class="gfx-section gfx-section--alt quote-clean-section">
  <div class="container">
    <div class="quote-split-shell" data-aos="fade-up">
      <div class="row g-0 align-items-stretch">
        <!-- Left Soft-Accent Column (Decluttered) -->
        <div class="col-lg-5">
          <div class="quote-info-panel">
            <div class="quote-info-top">
              <div class="gfx-eyebrow">
                <span class="gfx-eyebrow__dot"></span>
                <span>Free Estimate</span>
              </div>
              <h2 class="quote-info-title">Get a Free <span class="gfx-highlight">Quote.</span></h2>
              <p class="quote-info-sub">
                Tell us briefly about your project and we'll get back to you within 24 hours with a clear plan.
              </p>
            </div>

            <div class="quote-direct-channels">
              <a href="https://wa.me/923454568986" target="_blank" rel="noopener noreferrer" class="quote-channel-link">
                <i class="fab fa-whatsapp"></i>
                <span>+92 345 4568986</span>
              </a>
              <a href="mailto:contact@graphicafix.com" class="quote-channel-link">
                <i class="fas fa-envelope"></i>
                <span>contact@graphicafix.com</span>
              </a>
            </div>
          </div>
        </div>

        <!-- Right Clean White Form Column -->
        <div class="col-lg-7">
          <div class="quote-form-panel">
            <?php if ($quote_success !== ''): ?>
              <div class="quote-success-state" role="status">
                <div class="quote-success-icon">
                  <i class="fas fa-check"></i>
                </div>
                <h3>Request Sent</h3>
                <p><?= htmlspecialchars($quote_success) ?></p>
                <a href="<?= BASE_URL ?>#contact" class="gfx-btn gfx-btn--outline">
                  <span>Send Another Message</span>
                </a>
              </div>
            <?php else: ?>
              <?php if ($quote_error !== ''): ?>
                <div class="quote-alert quote-alert--danger" role="alert">
                  <i class="fas fa-exclamation-circle"></i>
                  <span><?= htmlspecialchars($quote_error) ?></span>
                </div>
              <?php endif; ?>

              <form id="homeQuoteForm" action="#contact" method="POST">
                <?= gfx_render_anti_spam_fields('home_quote'); ?>
                <input type="hidden" name="submit_contact" value="1">

                <div class="row g-3">
                  <div class="col-md-6">
                    <label for="quoteName" class="gfx-label">Name</label>
                    <input type="text"
                           class="gfx-input"
                           id="quoteName"
                           name="name"
                           value="<?= htmlspecialchars($quote_old['name']) ?>"
                           placeholder="Your full name"
                           autocomplete="name"
                           required>
                  </div>
                  <div class="col-md-6">
                    <label for="quoteEmail" class="gfx-label">Email</label>
                    <input type="email"
                           class="gfx-input"
                           id="quoteEmail"
                           name="email"
                           value="<?= htmlspecialchars($quote_old['email']) ?>"
                           placeholder="you@example.com"
                           autocomplete="email"
                           required>
                  </div>
                  <div class="col-12">
                    <label for="quoteMessage" class="gfx-label">Project Brief</label>
                    <textarea class="gfx-textarea"
                              id="quoteMessage"
                              name="message"
                              rows="5"
                              placeholder="Tell us about your project, timeline, and goals..."
                              required><?= htmlspecialchars($quote_old['message']) ?></textarea>
                  </div>
                  <div class="col-12 quote-clean-actions">
                    <button type="submit" id="homeQuoteSubmitBtn" class="gfx-btn gfx-btn--primary gfx-btn--lg">
                      <span>Request Free Quote</span>
                      <i class="fas fa-arrow-right"></i>
                    </button>
                  </div>
                </div>
              </form>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>
  </div>

  <script>
  (function() {
    const qForm = document.getElementById('homeQuoteForm');
    const qBtn  = document.getElementById('homeQuoteSubmitBtn');
    if (qForm && qBtn) {
      qForm.addEventListener('submit', function(e) {
        if (!qForm.checkValidity()) return;
        setTimeout(function() {
          if (e.defaultPrevented) return;
          qBtn.disabled = true;
          qBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> <span>Sending...</span>';
        }, 0);
      });
    }
  })();
  </script>

  <style>
  /* ── CLEAN EDITORIAL REVIEWS STAGE (NON-GLASSY SOLID CARD) ── */
  .gfx-reviews-stage-section {
      padding: 84px 0;
      background: #F8FAF8;
  }
  .gfx-review-stage-card {
      background: #ffffff;
      border: 1px solid rgba(2, 68, 66, 0.11);
      border-radius: 28px;
      padding: clamp(28px, 4.5vw, 54px);
      box-shadow: 0 14px 36px rgba(2, 68, 66, 0.06);
      max-width: 1080px;
      margin: 0 auto;
  }
  .gfx-review-stage-eyebrow {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      padding: 6px 14px;
      border-radius: 999px;
      background: #edf7ea;
      color: #024442;
      font-size: 11.5px;
      font-weight: 700;
      letter-spacing: 0.12em;
      text-transform: uppercase;
      margin-bottom: 18px;
  }
  .gfx-review-stage-stars {
      color: #024442;
      font-size: 15px;
      letter-spacing: 3px;
      margin-bottom: 14px;
  }
  .gfx-review-stage-quote {
      font-size: clamp(1.3rem, 2.4vw, 2.05rem);
      font-weight: 600;
      line-height: 1.42;
      letter-spacing: -0.02em;
      color: #0b1f1e;
      margin: 0 0 32px 0;
      transition: opacity 0.2s ease;
  }
  .gfx-review-stage-foot {
      display: flex;
      align-items: center;
      justify-content: space-between;
      flex-wrap: wrap;
      gap: 18px;
      padding-top: 22px;
      border-top: 1px solid rgba(2, 68, 66, 0.1);
  }
  .gfx-review-stage-author {
      display: flex;
      align-items: center;
      gap: 14px;
  }
  .gfx-review-stage-avatar {
      width: 46px;
      height: 46px;
      border-radius: 50%;
      background: #024442;
      color: #B6F763;
      font-weight: 800;
      font-size: 1.1rem;
      display: flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
  }
  .gfx-review-stage-name {
      font-size: 1.05rem;
      font-weight: 700;
      color: #0b1f1e;
      line-height: 1.25;
  }
  .gfx-review-stage-company {
      font-size: 0.86rem;
      color: #64748b;
  }
  .gfx-review-stage-controls {
      display: flex;
      align-items: center;
      gap: 10px;
  }
  .gfx-review-nav-btn {
      width: 42px;
      height: 42px;
      border-radius: 50%;
      background: #F4F7F5;
      border: 1px solid rgba(2, 68, 66, 0.14);
      color: #024442;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      cursor: pointer;
      transition: background-color 0.2s ease, color 0.2s ease, border-color 0.2s ease, transform 0.2s ease;
  }
  .gfx-review-nav-btn:hover {
      background: #024442;
      border-color: #024442;
      color: #B6F763;
      transform: translateY(-1px);
  }
  .gfx-review-stage-counter {
      font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
      font-size: 12px;
      font-weight: 700;
      color: #64748b;
      padding: 0 6px;
  }
  </style>

  <section class="reviews-section gfx-reviews-stage-section">
    <?php
    $reviewsQuery  = "SELECT client_name, company, rating, review FROM reviews WHERE visible = 1 ORDER BY created_at DESC";
    $reviewsResult = ($conn instanceof mysqli) ? @$conn->query($reviewsQuery) : false;
    $allReviews    = $reviewsResult ? $reviewsResult->fetch_all(MYSQLI_ASSOC) : [];
    $totalReviews  = count($allReviews);
    ?>

    <div class="container">
      <?php if ($totalReviews > 0):
          $firstRev      = $allReviews[0];
          $firstStars    = max(1, min(5, intval($firstRev['rating'] ?? 5)));
          $firstInitial  = strtoupper(substr((string)$firstRev['client_name'], 0, 1));
      ?>
      <div class="gfx-review-stage-card" data-aos="fade-up">
          <div class="gfx-review-stage-eyebrow">Testimonials</div>
          <div class="gfx-review-stage-stars" id="gfxVoiceStars" aria-label="<?= $firstStars ?> out of 5 stars">
              <?= str_repeat('★', $firstStars) . str_repeat('☆', 5 - $firstStars) ?>
          </div>
          <blockquote class="gfx-review-stage-quote" id="gfxVoiceQuote">
              “<?= htmlspecialchars($firstRev['review']) ?>”
          </blockquote>

          <div class="gfx-review-stage-foot">
              <div class="gfx-review-stage-author">
                  <div class="gfx-review-stage-avatar" id="gfxVoiceAvatar"><?= $firstInitial ?></div>
                  <div>
                      <div class="gfx-review-stage-name" id="gfxVoiceName"><?= htmlspecialchars($firstRev['client_name']) ?></div>
                      <div class="gfx-review-stage-company" id="gfxVoiceCompany"><?= htmlspecialchars(!empty($firstRev['company']) ? $firstRev['company'] : 'Verified Client') ?></div>
                  </div>
              </div>

              <?php if ($totalReviews > 1): ?>
              <div class="gfx-review-stage-controls">
                  <button type="button" class="gfx-review-nav-btn" id="gfxVoicePrev" aria-label="Previous review">
                      <i class="fas fa-arrow-left"></i>
                  </button>
                  <span class="gfx-review-stage-counter" id="gfxVoiceCounter">01 / <?= str_pad((string)$totalReviews, 2, '0', STR_PAD_LEFT) ?></span>
                  <button type="button" class="gfx-review-nav-btn" id="gfxVoiceNext" aria-label="Next review">
                      <i class="fas fa-arrow-right"></i>
                  </button>
              </div>
              <?php endif; ?>
          </div>
      </div>
      <script type="application/json" id="gfxReviewsStageData"><?= json_encode($allReviews, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
      <?php else: ?>
          <p class="faq-empty text-center">No reviews available yet.</p>
      <?php endif; ?>
    </div>
  </section>

</section>
<style>
/* ── UPGRADED SPLIT EDITORIAL FAQ SECTION ── */
.gfx-faq-section {
    padding: 84px 0 64px;
    background: #F8FAF8;
}
.gfx-faq-grid {
    display: grid;
    grid-template-columns: 0.78fr 1.22fr;
    gap: clamp(28px, 5vw, 64px);
    align-items: start;
}
.gfx-faq-sticky {
    position: sticky;
    top: 112px;
}
.gfx-faq-eyebrow {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 6px 14px;
    border-radius: 999px;
    background: #edf7ea;
    color: #024442;
    font-size: 11.5px;
    font-weight: 700;
    letter-spacing: 0.12em;
    text-transform: uppercase;
    margin-bottom: 14px;
}
.gfx-faq-title {
    font-size: clamp(1.85rem, 3.6vw, 2.85rem);
    font-weight: 800;
    letter-spacing: -0.035em;
    line-height: 1.1;
    color: #0b1f1e;
    margin: 0 0 14px 0;
}
.gfx-faq-title span {
    position: relative;
    display: inline-block;
    color: #024442;
    z-index: 1;
}
.gfx-faq-title span::after {
    content: '';
    position: absolute;
    left: -2%;
    bottom: 0.08em;
    width: 104%;
    height: 0.28em;
    background: #B6F763;
    border-radius: 4px;
    z-index: -1;
}
.gfx-faq-sub {
    font-size: 0.96rem;
    line-height: 1.62;
    color: #556b68;
    margin: 0 0 22px 0;
    max-width: 360px;
}
.gfx-faq-cta {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 10px 18px;
    border-radius: 999px;
    background: #ffffff;
    border: 1px solid rgba(2, 68, 66, 0.16);
    color: #024442 !important;
    font-size: 13.5px;
    font-weight: 700;
    text-decoration: none !important;
    transition: background-color 0.2s ease, border-color 0.2s ease, transform 0.2s ease;
}
.gfx-faq-cta:hover {
    background: #024442;
    border-color: #024442;
    color: #B6F763 !important;
    transform: translateY(-1px);
}
.gfx-faq-list {
    display: flex;
    flex-direction: column;
    gap: 12px;
}
.gfx-faq-section .faq-item {
    background: #ffffff !important;
    border: 1px solid rgba(2, 68, 66, 0.1) !important;
    border-radius: 20px !important;
    margin: 0 !important;
    box-shadow: 0 6px 20px rgba(2, 68, 66, 0.04) !important;
    overflow: hidden;
    transition: border-color 0.22s ease, box-shadow 0.22s ease;
}
.gfx-faq-section .faq-item.active {
    border-color: #024442 !important;
    box-shadow: 0 14px 32px rgba(2, 68, 66, 0.08) !important;
}
.gfx-faq-section .faq-question {
    display: grid !important;
    grid-template-columns: 34px 1fr 32px;
    align-items: center;
    gap: 12px;
    padding: 20px 22px !important;
    cursor: pointer;
    background: transparent !important;
}
.gfx-faq-num {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 12px;
    font-weight: 700;
    color: #0a635f;
}
.gfx-faq-section .faq-question-text {
    font-size: 1.04rem !important;
    font-weight: 700 !important;
    color: #0b1f1e !important;
    line-height: 1.38;
}
.gfx-faq-plus {
    width: 32px;
    height: 32px;
    border-radius: 50%;
    background: #F4F7F5;
    color: #024442;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 16px;
    font-weight: 700;
    transition: transform 0.28s cubic-bezier(0.22, 1, 0.36, 1), background-color 0.2s ease, color 0.2s ease;
}
.gfx-faq-section .faq-item.active .gfx-faq-plus {
    transform: rotate(45deg);
    background: #024442;
    color: #B6F763;
}
.gfx-faq-section .faq-answer {
    max-height: 0;
    overflow: hidden;
    transition: max-height 0.35s ease;
}
.gfx-faq-section .faq-item.active .faq-answer {
    max-height: 500px;
}
.gfx-faq-section .faq-answer-text {
    padding: 0 22px 20px 68px !important;
    font-size: 0.94rem !important;
    line-height: 1.66 !important;
    color: #4f6663 !important;
}
@media (max-width: 991.98px) {
    .gfx-faq-grid {
        grid-template-columns: 1fr;
        gap: 24px;
    }
    .gfx-faq-sticky {
        position: static;
    }
}
@media (max-width: 575.98px) {
    .gfx-faq-section {
        padding: 40px 0 28px !important;
    }
    .gfx-faq-title {
        font-size: 1.6rem !important;
    }
    .gfx-faq-sub {
        font-size: 0.86rem;
        margin-bottom: 16px;
    }
    .gfx-faq-section .faq-item {
        border-radius: 16px !important;
    }
    .gfx-faq-section .faq-question {
        grid-template-columns: 26px 1fr 28px;
        gap: 10px;
        padding: 15px 14px !important;
    }
    .gfx-faq-section .faq-question-text {
        font-size: 0.93rem !important;
    }
    .gfx-faq-plus {
        width: 28px;
        height: 28px;
        font-size: 14px;
    }
    .gfx-faq-section .faq-answer-text {
        padding: 0 14px 16px 50px !important;
        font-size: 0.86rem !important;
    }
}
</style>

    <section class="faq-section gfx-faq-section" id="faq">
        <div class="container">
            <div class="gfx-faq-grid">
                <div class="gfx-faq-sticky" data-aos="fade-up">
                    <div class="gfx-faq-eyebrow">FAQ</div>
                    <h2 class="gfx-faq-title">Questions &amp; <span>Clarity.</span></h2>
                    <p class="gfx-faq-sub">Everything you need to know about our services, timelines, pricing, and ongoing support.</p>
                    <a href="https://wa.me/923454568986" target="_blank" rel="noopener noreferrer" class="gfx-faq-cta">
                        <i class="fab fa-whatsapp"></i>
                        <span>Ask Us Directly</span>
                    </a>
                </div>

                <div class="gfx-faq-list" data-aos="fade-up">
                    <?php
                    $faqQuery = "SELECT id, question, answer FROM faqs ORDER BY created_at DESC";
                    $result = ($conn instanceof mysqli) ? @$conn->query($faqQuery) : false;
                    $faqIdx = 1;
                    if ($result && $result->num_rows > 0):
                    while ($faq = $result->fetch_assoc()):
                        $faqQuestion = htmlspecialchars($faq['question']);
                        $faqAnswer = htmlspecialchars($faq['answer']);
                        $faqNum = str_pad((string)$faqIdx++, 2, '0', STR_PAD_LEFT);
                    ?>
                    <div class="faq-item">
                        <div class="faq-question">
                            <span class="gfx-faq-num"><?= $faqNum ?></span>
                            <div class="faq-question-text"><?= $faqQuestion ?></div>
                            <span class="gfx-faq-plus" aria-hidden="true">+</span>
                        </div>
                        <div class="faq-answer">
                            <div class="faq-answer-text">
                                <?= nl2br($faqAnswer) ?>
                            </div>
                        </div>
                    </div>
                    <?php endwhile; ?>
                    <?php else: ?>
                      <div class="faq-item" style="padding:20px;text-align:center;color:#64748b;">No FAQs available yet.</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>
<!-- ════ HIGH-CONVERSION NEWSLETTER MODAL ════ -->
<div id="gfxNewsletterOverlay" class="gfx-popup-overlay" onclick="if(event.target===this)closeGfxPopup()">
    <div class="gfx-popup-modal">
        <button class="gfx-popup-close" onclick="closeGfxPopup()" aria-label="Close">&times;</button>
        
        <!-- Left Side: Visual Hook -->
        <div class="gfx-popup-visual">
            <div class="gfx-visual-content">
                <i class="fas fa-rocket"></i>
                <h3>Level Up.</h3>
            </div>
        </div>
        
        <!-- Right Side: Conversion Copy & Form -->
        <div class="gfx-popup-content">
            <span class="gfx-badge">Exclusive Offer</span>
            <h2>Unlock 10% Off Your First Course</h2>
            <p>Join the Graphicafix community. Get insider branding tips, development tutorials, and early access to upcoming programs like our Applied AI launch.</p>
            
            <form id="gfxSubscribeForm" class="gfx-form">
                <div style="position:absolute;left:-9999px;top:-9999px;width:1px;height:1px;overflow:hidden;opacity:0;pointer-events:none;" aria-hidden="true" tabindex="-1">
                    <input type="text" name="_hp_website_title" value="" autocomplete="off" tabindex="-1">
                </div>
                <div class="gfx-input-group">
                    <i class="fas fa-envelope"></i>
                    <input type="email" name="email" id="gfxSubEmail" placeholder="Enter your best email..." required>
                </div>
                <button type="submit" id="gfxSubBtn">Claim My Discount <i class="fas fa-arrow-right"></i></button>
            </form>
            
            <div id="gfxSubMessage" class="gfx-message"></div>
            <p class="gfx-spam-notice"><i class="fas fa-shield-alt"></i> 100% Secure. We respect your inbox.</p>
        </div>
    </div>
</div>
<!-- ════ NEWSLETTER MODAL CSS ════ -->
<style>
    /* Overlay Background (Right-Side Full-Height Slide-In) */
    .gfx-popup-overlay {
        position: fixed !important;
        inset: 0 !important;
        width: 100vw !important;
        height: 100vh !important;
        background: var(--gfx-glass-backdrop, rgba(2, 34, 33, 0.52)) !important;
        backdrop-filter: var(--gfx-blur-sm, blur(6px));
        -webkit-backdrop-filter: var(--gfx-blur-sm, blur(6px));
        z-index: 10500 !important;
        display: flex !important;
        align-items: stretch !important;
        justify-content: flex-end !important;
        opacity: 0;
        pointer-events: none;
        transition: opacity 0.3s ease;
        padding: 0 !important;
        margin: 0 !important;
        overflow: hidden !important;
    }

    /* Active State */
    .gfx-popup-overlay.show {
        opacity: 1 !important;
        pointer-events: auto !important;
    }

    /* Modal Container (Full-Height Right Drawer) */
    .gfx-popup-modal {
        background: #fff;
        width: 100% !important;
        max-width: 540px !important;
        height: 100vh !important;
        min-height: 100vh !important;
        max-height: 100vh !important;
        margin: 0 0 0 auto !important;
        border-radius: 0 !important;
        box-shadow: -12px 0 45px rgba(0, 0, 0, 0.25);
        display: flex !important;
        flex-direction: column !important;
        overflow-y: auto !important;
        overflow-x: hidden !important;
        -webkit-overflow-scrolling: touch;
        position: relative;
        transform: translateX(100%);
        transition: transform 0.35s cubic-bezier(0.16, 1, 0.3, 1);
    }

    .gfx-popup-overlay.show .gfx-popup-modal {
        transform: translateX(0);
    }

    /* Close Button */
    .gfx-popup-close {
        position: absolute;
        top: 16px; right: 20px;
        background: #f1f5f9;
        border: none;
        width: 32px; height: 32px;
        border-radius: 50%;
        font-size: 20px;
        color: #64748b;
        cursor: pointer;
        display: flex; align-items: center; justify-content: center;
        transition: all 0.2s;
        z-index: 10;
    }
    .gfx-popup-close:hover { background: #fee2e2; color: #ef4444; }

    /* Left Visual Pane */
    .gfx-popup-visual { flex: 0 0 160px !important; padding: 25px 20px !important; border-radius: 0 !important; flex-shrink: 0;
        flex: 0 0 40%;
        background: linear-gradient(135deg, var(--primary), #026652);
        display: flex;
        align-items: center;
        justify-content: center;
        color: #fff;
        position: relative;
        overflow: hidden;
    }
    
    /* Decorative Background Pattern for the visual pane */
    .gfx-popup-visual::after {
        content: ''; position: absolute; top: -50%; left: -50%; width: 200%; height: 200%;
        background: radial-gradient(circle, rgba(255,255,255,0.1) 10%, transparent 10%), radial-gradient(circle, rgba(255,255,255,0.1) 10%, transparent 10%);
        background-size: 20px 20px; background-position: 0 0, 10px 10px;
        opacity: 0.3; transform: rotate(30deg);
    }

    .gfx-visual-content {
        text-align: center; z-index: 1;
    }
    .gfx-visual-content i { font-size: 3.5rem; margin-bottom: 15px; opacity: 0.9; }
    .gfx-visual-content h3 { font-size: 1.8rem; font-weight: 800; margin: 0; letter-spacing: -0.5px; }

    /* Right Content Pane */
    .gfx-popup-content {
        flex: 1;
        padding: 48px 40px;
        display: flex;
        flex-direction: column;
        justify-content: center;
    }

    .gfx-badge {
        display: inline-block;
        background: #fef2f2; color: #ef4444;
        padding: 4px 12px; border-radius: 20px;
        font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.5px;
        align-self: flex-start; margin-bottom: 16px;
    }

    .gfx-popup-content h2 { margin: 0 0 12px 0; font-size: 1.8rem; color: #0f172a; font-weight: 800; line-height: 1.2; letter-spacing: -0.5px; }
    .gfx-popup-content p { margin: 0 0 24px 0; font-size: 0.95rem; color: #64748b; line-height: 1.6; }

    /* Form Styles */
    .gfx-form { display: flex; flex-direction: column; gap: 12px; }

    .gfx-input-group {
        position: relative;
        display: flex; align-items: center;
    }
    .gfx-input-group i {
        position: absolute; left: 16px; color: #94a3b8; font-size: 14px;
    }
    .gfx-input-group input {
        width: 100%; padding: 14px 14px 14px 42px;
        border: 2px solid #e2e8f0; border-radius: 12px;
        font-size: 14.5px; outline: none; background: #f8fafc;
        transition: all 0.2s; font-family: inherit;
    }
    .gfx-input-group input:focus { border-color: var(--primary); background: #fff; box-shadow: 0 0 0 4px rgba(2, 132, 199, 0.1); }

    .gfx-form button {
        background: var(--primary); color: #fff;
        border: none; padding: 15px; border-radius: 12px;
        font-size: 15px; font-weight: 700; cursor: pointer;
        display: flex; align-items: center; justify-content: center; gap: 8px;
        transition: all 0.2s;
    }
    .gfx-form button:hover { transform: translateY(-2px); box-shadow: 0 8px 20px rgba(2, 132, 199, 0.3); }
    .gfx-form button:active { transform: translateY(0); }

    .gfx-message { text-align: center; font-size: 13.5px; font-weight: 600; margin-top: 12px; display: none; padding: 10px; border-radius: 8px; }
    
    .gfx-spam-notice {
        margin: 16px 0 0 0 !important; text-align: center; font-size: 11.5px !important; color: #94a3b8 !important;
    }

    /* Mobile Responsiveness */
    @media (max-width: 768px) {
        .gfx-popup-modal { flex-direction: column; }
        .gfx-popup-visual { flex: 0 0 160px !important; padding: 25px 20px !important; border-radius: 0 !important; flex-shrink: 0; display: none; /* Hide visual pane on mobile for better usability */ }
        .gfx-popup-content { padding: 32px 24px; }
        .gfx-popup-content h2 { font-size: 1.5rem; }
    }
</style>
<!-- ════ NEWSLETTER MODAL JS ════ -->
<script>
document.addEventListener('DOMContentLoaded', () => {
    const overlay = document.getElementById('gfxNewsletterOverlay');
    
    // Check if the user has already handled the popup
    if (!localStorage.getItem('gfx_newsletter_handled')) {
        // Trigger the modal after 4 seconds to let them digest the page first
        setTimeout(() => {
            overlay.classList.add('show');
        }, 4000); 
    }

    // Allow closing by clicking the dark overlay background
    overlay.addEventListener('click', function(e) {
        if (e.target === overlay) {
            closeGfxPopup();
        }
    });
});

function closeGfxPopup() {
    document.getElementById('gfxNewsletterOverlay').classList.remove('show');
    // Set storage so it doesn't bother them again
    localStorage.setItem('gfx_newsletter_handled', 'true');
}

document.getElementById('gfxSubscribeForm').addEventListener('submit', function(e) {
    e.preventDefault();
    
    const btn = document.getElementById('gfxSubBtn');
    const msg = document.getElementById('gfxSubMessage');
    const email = document.getElementById('gfxSubEmail').value;
    const originalBtnText = btn.innerHTML;
    
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Processing...';
    btn.disabled = true;

    const formData = new FormData(this);
    if (!formData.has('email')) {
        formData.append('email', email);
    }

    // Keep this pointing to your standalone PHP file
    fetch('api/subscribe_handler.php', {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        msg.style.display = 'block';
        if (data.success) {
            msg.style.background = '#ecfdf5';
            msg.style.color = '#059669';
            msg.innerHTML = '<i class="fas fa-check-circle"></i> ' + data.message;
            document.getElementById('gfxSubEmail').value = ''; 
            localStorage.setItem('gfx_newsletter_handled', 'true'); 
            
            // Auto close after 3 seconds on success
            setTimeout(() => { closeGfxPopup(); }, 3000);
        } else {
            msg.style.background = '#fef2f2';
            msg.style.color = '#dc2626';
            msg.innerHTML = '<i class="fas fa-exclamation-circle"></i> ' + data.message;
            btn.innerHTML = originalBtnText;
            btn.disabled = false;
        }
    })
    .catch(error => {
        msg.style.display = 'block';
        msg.style.background = '#fef2f2';
        msg.style.color = '#dc2626';
        msg.textContent = 'A network error occurred. Please try again.';
        btn.innerHTML = originalBtnText;
        btn.disabled = false;
    });
});
</script>
<script>
(function () {
    const dataEl = document.getElementById('gfxReviewsStageData');
    if (!dataEl) return;
    let reviews = [];
    try { reviews = JSON.parse(dataEl.textContent || '[]'); } catch (_) {}
    if (!reviews.length) return;

    let idx = 0;
    const qEl = document.getElementById('gfxVoiceQuote');
    const nEl = document.getElementById('gfxVoiceName');
    const cEl = document.getElementById('gfxVoiceCompany');
    const aEl = document.getElementById('gfxVoiceAvatar');
    const sEl = document.getElementById('gfxVoiceStars');
    const cntEl = document.getElementById('gfxVoiceCounter');

    function renderReview(i) {
        const r = reviews[i];
        if (!r) return;
        if (qEl) {
            qEl.style.opacity = '0';
            setTimeout(() => {
                qEl.textContent = '“' + r.review + '”';
                qEl.style.opacity = '1';
            }, 140);
        }
        if (nEl) nEl.textContent = r.client_name || '';
        if (cEl) cEl.textContent = r.company || 'Verified Client';
        if (aEl) aEl.textContent = (r.client_name || 'G').charAt(0).toUpperCase();
        if (sEl) {
            const stars = Math.max(1, Math.min(5, parseInt(r.rating || 5, 10)));
            sEl.textContent = '★'.repeat(stars) + '☆'.repeat(5 - stars);
        }
        if (cntEl) {
            cntEl.textContent = String(i + 1).padStart(2, '0') + ' / ' + String(reviews.length).padStart(2, '0');
        }
    }

    const prev = document.getElementById('gfxVoicePrev');
    const next = document.getElementById('gfxVoiceNext');
    if (prev) prev.addEventListener('click', () => { idx = (idx - 1 + reviews.length) % reviews.length; renderReview(idx); });
    if (next) next.addEventListener('click', () => { idx = (idx + 1) % reviews.length; renderReview(idx); });
})();
</script>
<script>
// ── PLAYABLE INTERACTIVE HERO STARS (Drag, Flick, Swat, Bounce, Collide & Split!) ──
(function initPlayableHeroStars() {
    const hero   = document.getElementById('hero');
    const canvas = document.getElementById('heroStarCanvas');
    const initialEls = [
        document.getElementById('heroStarLeft'),
        document.getElementById('heroStarRight')
    ].filter(Boolean);

    if (!hero || !canvas || !initialEls.length) return;
    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

    const ctx = canvas.getContext('2d');
    const COLORS = ['#024442', '#B6F763', '#0d9488', '#84cc16', '#065f46'];
    const BUBBLE_BASES = [210, 235, 260, 290, 245, 275];
    let audioCtx = null;
    let noteIdx = 0;
    let particles = [];
    let ripples = [];
    let rafId = null;
    let pointer = { x: -9999, y: -9999, vx: 0, vy: 0, inside: false, lastTs: 0 };

    function playChime(intensity = 1, doublePop = false) {
        try {
            const AC = window.AudioContext || window.webkitAudioContext;
            if (!AC) return;
            if (!audioCtx) audioCtx = new AC();
            if (audioCtx.state === 'suspended') audioCtx.resume();
            const now = audioCtx.currentTime;
            const pops = doublePop ? [0, 0.055] : [0];

            pops.forEach((offset, idx) => {
                const start = now + offset;
                const base = BUBBLE_BASES[(noteIdx + idx) % BUBBLE_BASES.length] * (0.94 + Math.random() * 0.12);
                const peak = base * (2.15 + Math.random() * 0.35);

                const osc = audioCtx.createOscillator();
                const filter = audioCtx.createBiquadFilter();
                const gain = audioCtx.createGain();

                // Pure sine + warm low-pass filter -> soft rounded water-bubble pop
                osc.type = 'sine';
                osc.frequency.setValueAtTime(base, start);
                osc.frequency.exponentialRampToValueAtTime(peak, start + 0.068);

                filter.type = 'lowpass';
                filter.frequency.setValueAtTime(950, start);
                filter.Q.setValueAtTime(1.2, start);

                const vol = Math.min(0.085, (0.038 + intensity * 0.028) * (idx === 1 ? 0.78 : 1));
                gain.gain.setValueAtTime(0.0001, start);
                gain.gain.linearRampToValueAtTime(vol, start + 0.009);
                gain.gain.exponentialRampToValueAtTime(0.0001, start + 0.095);

                osc.connect(filter);
                filter.connect(gain);
                gain.connect(audioCtx.destination);
                osc.start(start);
                osc.stop(start + 0.105);
            });

            noteIdx = (noteIdx + 1) % BUBBLE_BASES.length;
        } catch (_) {}
    }

    function resizeCanvas() {
        const rect = hero.getBoundingClientRect();
        const dpr = Math.min(window.devicePixelRatio || 1, 2);
        canvas.width = Math.max(1, Math.round(rect.width * dpr));
        canvas.height = Math.max(1, Math.round(rect.height * dpr));
        ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    }

    function drawFourPointStar(x, y, r, rot, color, alpha) {
        ctx.save();
        ctx.translate(x, y);
        ctx.rotate(rot);
        ctx.globalAlpha = Math.max(0, alpha);
        ctx.fillStyle = color;
        ctx.beginPath();
        const inner = r * 0.26;
        for (let i = 0; i < 8; i++) {
            const rad = (i % 2 === 0) ? r : inner;
            const ang = (i * Math.PI) / 4;
            const px = Math.cos(ang) * rad;
            const py = Math.sin(ang) * rad;
            if (i === 0) ctx.moveTo(px, py);
            else ctx.lineTo(px, py);
        }
        ctx.closePath();
        ctx.fill();
        ctx.restore();
    }

    function spawnRipple(x, y, maxR = 54, color = '#B6F763') {
        ripples.push({ x, y, r: 8, maxR, alpha: 0.75, color });
        ensureRunning();
    }

    function spawnBurst(x, y, count = 14, power = 1) {
        for (let i = 0; i < count; i++) {
            const ang = (Math.PI * 2 * i) / count + (Math.random() - 0.5) * 0.45;
            const spd = (1.8 + Math.random() * 4.4) * power;
            particles.push({
                x, y,
                vx: Math.cos(ang) * spd,
                vy: Math.sin(ang) * spd - 0.5,
                size: 3.5 + Math.random() * 5.5,
                rot: Math.random() * Math.PI,
                vrot: (Math.random() - 0.5) * 0.26,
                alpha: 1,
                decay: 0.022 + Math.random() * 0.018,
                color: COLORS[Math.floor(Math.random() * COLORS.length)]
            });
        }
        ensureRunning();
    }

    const stars = [];

    function createStarObj(el, isMini = false, initX = 0, initY = 0) {
        const s = {
            el,
            isMini,
            bornAt: performance.now(),
            ttl: isMini ? 18000 : Infinity,
            dx: 0,
            dy: 0,
            vx: 0,
            vy: 0,
            rot: 0,
            vrot: 0,
            scale: isMini ? 0.35 : 1,
            vscale: isMini ? 0.22 : 0,
            phase: Math.random() * Math.PI * 2,
            dragging: false,
            dragStartX: 0,
            dragStartY: 0,
            dragMoved: false,
            lastClientX: 0,
            lastClientY: 0,
            lastMoveTs: 0,
            lastTapAt: 0,
            lastSwatAt: 0,
            trailTick: 0,
            anchorX: initX,
            anchorY: initY,
            radius: isMini ? 13 : 20,
            roaming: isMini
        };
        bindStarEvents(s);
        stars.push(s);
        return s;
    }

    function spawnMiniStar(x, y) {
        if (stars.length >= 6) return;
        const el = document.createElement('div');
        el.className = 'hero-sparkle is-mini has-played';
        el.setAttribute('role', 'button');
        el.setAttribute('tabindex', '0');
        el.setAttribute('aria-label', 'Mini playable star');
        el.style.left = (x - 12) + 'px';
        el.style.top  = (y - 12) + 'px';
        el.innerHTML  = '<svg viewBox="0 0 24 24"><path d="M12 0L14.5 9.5L24 12L14.5 14.5L12 24L9.5 14.5L0 12L9.5 9.5Z"/></svg>';
        hero.appendChild(el);

        const s = createStarObj(el, true, x, y);
        const ang = Math.random() * Math.PI * 2;
        s.vx = Math.cos(ang) * 9.5;
        s.vy = Math.sin(ang) * 9.5 - 2;
        s.vrot = (Math.random() > 0.5 ? 1 : -1) * 24;
        spawnRipple(x, y, 68, '#B6F763');
        spawnBurst(x, y, 20, 1.25);
        playChime(1.2, true);
    }

    function measureAnchors() {
        const hRect = hero.getBoundingClientRect();
        stars.forEach(s => {
            if (s.isMini) return;
            const prevTransform = s.el.style.transform;
            s.el.style.transform = 'none';
            const r = s.el.getBoundingClientRect();
            s.anchorX = (r.left - hRect.left) + r.width / 2;
            s.anchorY = (r.top - hRect.top) + r.height / 2;
            s.radius  = Math.max(16, Math.min(r.width, r.height) * 0.45);
            s.el.style.transform = prevTransform;
        });
    }

    function applyStarTransform(s, t) {
        const speed = Math.hypot(s.vx, s.vy);
        const floatY = (s.dragging || speed > 1.2) ? 0 : Math.sin(t * 0.002 + s.phase) * 6;
        const floatR = (s.dragging || speed > 1.2) ? 0 : Math.cos(t * 0.0015 + s.phase) * 9;
        // Subtle velocity stretch when flying fast
        const stretch = Math.min(0.18, speed * 0.009);
        const sx = s.scale * (1 + stretch);
        const sy = s.scale * (1 - stretch * 0.5);
        s.el.style.transform = `translate3d(${s.dx.toFixed(2)}px, ${(s.dy + floatY).toFixed(2)}px, 0) rotate(${(s.rot + floatR).toFixed(1)}deg) scale(${sx.toFixed(3)}, ${sy.toFixed(3)})`;
    }

    function bindStarEvents(s) {
        s.el.addEventListener('pointerdown', e => {
            e.preventDefault();
            s.el.setPointerCapture(e.pointerId);
            s.dragging    = true;
            s.roaming     = true;
            s.dragMoved   = false;
            s.dragStartX  = e.clientX;
            s.dragStartY  = e.clientY;
            s.lastClientX = e.clientX;
            s.lastClientY = e.clientY;
            s.lastMoveTs  = performance.now();
            s.vx = 0; s.vy = 0;
            s.scale = 1.2;
            s.el.classList.add('is-dragging', 'has-played');
            stars.forEach(st => st.el.classList.add('has-played'));
            ensureRunning();
        });

        s.el.addEventListener('pointermove', e => {
            if (!s.dragging) return;
            const now = performance.now();
            const dt  = Math.max(8, now - s.lastMoveTs);
            const mx  = e.clientX - s.lastClientX;
            const my  = e.clientY - s.lastClientY;
            if (Math.hypot(e.clientX - s.dragStartX, e.clientY - s.dragStartY) > 6) {
                s.dragMoved = true;
            }
            s.dx += mx;
            s.dy += my;
            s.vx = (mx / dt) * 18;
            s.vy = (my / dt) * 18;
            s.vrot = Math.max(-26, Math.min(26, mx * 0.95));
            s.lastClientX = e.clientX;
            s.lastClientY = e.clientY;
            s.lastMoveTs  = now;
        });

        function endDrag(e) {
            if (!s.dragging) return;
            s.dragging = false;
            s.el.classList.remove('is-dragging');
            try { s.el.releasePointerCapture(e.pointerId); } catch (_) {}

            const now  = performance.now();
            const curX = s.anchorX + s.dx;
            const curY = s.anchorY + s.dy;

            if (!s.dragMoved) {
                const isDoubleTap = (now - s.lastTapAt < 340);
                s.lastTapAt = now;

                if (isDoubleTap) {
                    // Double-tap / double-click splits out a mini playable star!
                    s.vrot = (Math.random() > 0.5 ? 1 : -1) * 34;
                    s.vscale = 0.34;
                    spawnMiniStar(curX, curY);
                } else {
                    const angle = Math.random() * Math.PI * 2;
                    s.vx = Math.cos(angle) * 8.5;
                    s.vy = Math.sin(angle) * 8.5 - 2;
                    s.vrot = (Math.random() > 0.5 ? 1 : -1) * 28;
                    s.vscale = 0.28;
                    spawnRipple(curX, curY, 46, '#024442');
                    spawnBurst(curX, curY, 14, 1.05);
                    playChime(0.85, false);
                }
            } else {
                const spd = Math.hypot(s.vx, s.vy);
                const maxSpd = 30;
                if (spd > maxSpd) {
                    s.vx = (s.vx / spd) * maxSpd;
                    s.vy = (s.vy / spd) * maxSpd;
                }
                if (spd > 6) {
                    spawnRipple(curX, curY, 52, '#B6F763');
                    spawnBurst(curX, curY, spd > 12 ? 18 : 10, 1.15);
                    playChime(Math.min(1.4, spd * 0.08), spd > 14);
                }
            }
            ensureRunning();
        }

        s.el.addEventListener('pointerup', endDrag);
        s.el.addEventListener('pointercancel', endDrag);

        s.el.addEventListener('keydown', e => {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                s.roaming = true;
                const angle = Math.random() * Math.PI * 2;
                s.vx = Math.cos(angle) * 10;
                s.vy = Math.sin(angle) * 10 - 2;
                s.vrot = 30;
                s.vscale = 0.3;
                const curX = s.anchorX + s.dx, curY = s.anchorY + s.dy;
                spawnRipple(curX, curY, 50, '#B6F763');
                spawnBurst(curX, curY, 16, 1.1);
                playChime(1, false);
                ensureRunning();
            }
        });
    }

    function step(t) {
        const hRect = hero.getBoundingClientRect();
        const W = hRect.width;
        const H = hRect.height;

        ctx.clearRect(0, 0, W, H);

        // Expire old mini stars gracefully into sparkles
        for (let i = stars.length - 1; i >= 0; i--) {
            const s = stars[i];
            if (s.isMini && !s.dragging && (t - s.bornAt) > s.ttl) {
                spawnBurst(s.anchorX + s.dx, s.anchorY + s.dy, 12, 0.9);
                s.el.remove();
                stars.splice(i, 1);
            }
        }

        const ptrSpeed = Math.hypot(pointer.vx, pointer.vy);

        stars.forEach(s => {
            const curX = s.anchorX + s.dx;
            const curY = s.anchorY + s.dy;

            if (s.dragging) {
                // Elastic neon trail while dragging
                const distFromAnchor = Math.hypot(s.dx, s.dy);
                if (!s.isMini && distFromAnchor > 10) {
                    ctx.save();
                    ctx.strokeStyle = distFromAnchor > 160 ? 'rgba(182, 247, 99, 0.7)' : 'rgba(2, 68, 66, 0.22)';
                    ctx.lineWidth = distFromAnchor > 160 ? 2 : 1.5;
                    ctx.setLineDash([4, 5]);
                    ctx.beginPath();
                    ctx.moveTo(s.anchorX, s.anchorY);
                    ctx.lineTo(curX, curY);
                    ctx.stroke();
                    ctx.restore();
                }

                s.trailTick++;
                if (s.trailTick % 2 === 0) {
                    particles.push({
                        x: curX + (Math.random() - 0.5) * 10,
                        y: curY + (Math.random() - 0.5) * 10,
                        vx: (Math.random() - 0.5) * 0.9,
                        vy: (Math.random() - 0.5) * 0.9,
                        size: 3 + Math.random() * 3.8,
                        rot: Math.random() * Math.PI,
                        vrot: (Math.random() - 0.5) * 0.16,
                        alpha: 0.9,
                        decay: 0.04,
                        color: Math.random() > 0.4 ? '#B6F763' : '#024442'
                    });
                }
            } else {
                // Interactive cursor physics: fast swipe = swat/bat! slow approach = gentle magnetic tug
                if (pointer.inside) {
                    const mx = pointer.x - curX;
                    const my = pointer.y - curY;
                    const dist = Math.hypot(mx, my);
                    if (dist < s.radius + 36 && ptrSpeed > 9 && (t - s.lastSwatAt) > 180) {
                        s.lastSwatAt = t;
                        s.roaming = true;
                        s.el.classList.add('has-played');
                        s.vx += Math.max(-18, Math.min(18, pointer.vx * 0.85));
                        s.vy += Math.max(-18, Math.min(18, pointer.vy * 0.85));
                        s.vrot += (pointer.vx >= 0 ? 1 : -1) * Math.min(28, ptrSpeed * 1.3);
                        s.vscale += 0.22;
                        spawnRipple(curX, curY, 44, '#B6F763');
                        spawnBurst(curX, curY, 10, 0.95);
                        playChime(0.65, false);
                    } else if (dist < 135 && dist > s.radius + 8 && ptrSpeed <= 9) {
                        const pull = (1 - dist / 135) * 0.35;
                        s.vx += (mx / dist) * pull;
                        s.vy += (my / dist) * pull;
                    }
                }

                // Free-roaming air-hockey glide (gentle return only if never moved far)
                if (!s.roaming) {
                    s.vx += -s.dx * 0.012;
                    s.vy += -s.dy * 0.012;
                }

                // Smooth silky air resistance
                s.vx *= 0.985;
                s.vy *= 0.985;

                // Keep a tiny lively drift when roaming so stars feel alive
                const spd = Math.hypot(s.vx, s.vy);
                if (spd > 6) {
                    s.trailTick++;
                    if (s.trailTick % 3 === 0) {
                        particles.push({
                            x: curX, y: curY,
                            vx: -s.vx * 0.08 + (Math.random() - 0.5) * 0.6,
                            vy: -s.vy * 0.08 + (Math.random() - 0.5) * 0.6,
                            size: 2.8 + Math.random() * 3,
                            rot: Math.random() * Math.PI,
                            vrot: 0.12,
                            alpha: 0.75,
                            decay: 0.045,
                            color: Math.random() > 0.45 ? '#B6F763' : '#0d9488'
                        });
                    }
                }

                s.dx += s.vx;
                s.dy += s.vy;

                // Bouncy hero walls
                const pad = s.radius + 10;
                const nx = s.anchorX + s.dx;
                const ny = s.anchorY + s.dy;
                let bounced = false;
                if (nx < pad) {
                    s.dx = pad - s.anchorX;
                    s.vx = Math.abs(s.vx) * 0.84;
                    bounced = true;
                } else if (nx > W - pad) {
                    s.dx = (W - pad) - s.anchorX;
                    s.vx = -Math.abs(s.vx) * 0.84;
                    bounced = true;
                }
                if (ny < pad + 58) {
                    s.dy = (pad + 58) - s.anchorY;
                    s.vy = Math.abs(s.vy) * 0.84;
                    bounced = true;
                } else if (ny > H - pad) {
                    s.dy = (H - pad) - s.anchorY;
                    s.vy = -Math.abs(s.vy) * 0.84;
                    bounced = true;
                }
                if (bounced && spd > 3.5) {
                    s.vrot += (Math.random() > 0.5 ? 1 : -1) * Math.min(20, spd * 1.4);
                    s.vscale += 0.16;
                    spawnRipple(s.anchorX + s.dx, s.anchorY + s.dy, 36, '#024442');
                    spawnBurst(s.anchorX + s.dx, s.anchorY + s.dy, 7, 0.8);
                    playChime(0.4, false);
                }
            }

            // Rotational & squash-stretch spring
            s.rot += s.vrot;
            s.vrot *= 0.955;
            s.vscale += (1 - s.scale) * 0.22;
            s.vscale *= 0.72;
            s.scale = Math.max(0.6, Math.min(1.55, s.scale + s.vscale));

            applyStarTransform(s, t);
        });

        // Pairwise elastic collisions between ALL stars (including split mini stars!)
        for (let i = 0; i < stars.length; i++) {
            for (let j = i + 1; j < stars.length; j++) {
                const a = stars[i], b = stars[j];
                const ax = a.anchorX + a.dx, ay = a.anchorY + a.dy;
                const bx = b.anchorX + b.dx, by = b.anchorY + b.dy;
                const dx = bx - ax, dy = by - ay;
                const dist = Math.hypot(dx, dy);
                const minDist = a.radius + b.radius + 4;
                if (dist > 0.1 && dist < minDist) {
                    const nx = dx / dist, ny = dy / dist;
                    const overlap = (minDist - dist) * 0.55;
                    if (!a.dragging) { a.dx -= nx * overlap; a.dy -= ny * overlap; a.roaming = true; }
                    if (!b.dragging) { b.dx += nx * overlap; b.dy += ny * overlap; b.roaming = true; }
                    const relSpeed = Math.hypot(a.vx - b.vx, a.vy - b.vy);
                    const push = Math.max(5.5, relSpeed * 0.88);
                    if (!a.dragging) { a.vx = -nx * push; a.vy = -ny * push; a.vrot += 24; a.vscale += 0.24; }
                    if (!b.dragging) { b.vx =  nx * push; b.vy =  ny * push; b.vrot -= 24; b.vscale += 0.24; }
                    const cx = (ax + bx) / 2, cy = (ay + by) / 2;
                    spawnRipple(cx, cy, 62, '#B6F763');
                    spawnBurst(cx, cy, 18, 1.25);
                    playChime(1.1, true);
                }
            }
        }

        // Draw expanding shockwave ripples
        for (let i = ripples.length - 1; i >= 0; i--) {
            const rp = ripples[i];
            rp.r += (rp.maxR - rp.r) * 0.14;
            rp.alpha -= 0.032;
            if (rp.alpha <= 0.02) {
                ripples.splice(i, 1);
            } else {
                ctx.save();
                ctx.beginPath();
                ctx.arc(rp.x, rp.y, rp.r, 0, Math.PI * 2);
                ctx.strokeStyle = rp.color;
                ctx.globalAlpha = rp.alpha;
                ctx.lineWidth = 2;
                ctx.stroke();
                ctx.restore();
            }
        }

        // Update & draw sparkle particles
        for (let i = particles.length - 1; i >= 0; i--) {
            const p = particles[i];
            p.x += p.vx;
            p.y += p.vy;
            p.vx *= 0.96;
            p.vy = p.vy * 0.96 + 0.05;
            p.rot += p.vrot;
            p.alpha -= p.decay;
            if (p.alpha <= 0.02) {
                particles.splice(i, 1);
            } else {
                drawFourPointStar(p.x, p.y, p.size, p.rot, p.color, p.alpha);
            }
        }

        // Decay pointer velocity so swatting only fires during active fast motion
        pointer.vx *= 0.78;
        pointer.vy *= 0.78;

        const heroInView = (hRect.bottom > 0 && hRect.top < window.innerHeight);
        if (heroInView || particles.length > 0 || ripples.length > 0) {
            rafId = requestAnimationFrame(step);
        } else {
            rafId = null;
        }
    }

    function ensureRunning() {
        if (!rafId) {
            rafId = requestAnimationFrame(step);
        }
    }

    initialEls.forEach(el => createStarObj(el, false));

    hero.addEventListener('pointermove', e => {
        const r = hero.getBoundingClientRect();
        const nx = e.clientX - r.left;
        const ny = e.clientY - r.top;
        const now = performance.now();
        if (pointer.inside) {
            const dt = Math.max(8, now - pointer.lastTs);
            pointer.vx = ((nx - pointer.x) / dt) * 16;
            pointer.vy = ((ny - pointer.y) / dt) * 16;
        }
        pointer.x = nx;
        pointer.y = ny;
        pointer.inside = true;
        pointer.lastTs = now;
    }, { passive: true });

    hero.addEventListener('pointerleave', () => {
        pointer.inside = false;
        pointer.vx = 0;
        pointer.vy = 0;
    }, { passive: true });

    window.addEventListener('resize', () => { resizeCanvas(); measureAnchors(); }, { passive: true });
    window.addEventListener('scroll', () => {
        const r = hero.getBoundingClientRect();
        if (r.bottom > 0 && r.top < window.innerHeight) ensureRunning();
    }, { passive: true });

    resizeCanvas();
    measureAnchors();
    ensureRunning();
})();
</script>
<?php

    include 'templates/footer.php';
?>
<script>
document.addEventListener('DOMContentLoaded', () => {
    // Select all images
    const images = document.querySelectorAll('img');

    images.forEach(img => {
        // If image fails to load, replace with placeholder
        img.addEventListener('error', () => {
            img.src = 'assets/images/placeholder.png';
        });

        // Optional: if src is empty/null, replace immediately
        if (!img.src || img.src.trim() === '') {
            img.src = 'assets/images/placeholder.png';
        }
    });
});

// FAQs
document.addEventListener('DOMContentLoaded', () => {
  const faqItems = document.querySelectorAll('.faq-item');

  faqItems.forEach(item => {
    const question = item.querySelector('.faq-question');

    question.addEventListener('click', () => {
      const isActive = item.classList.contains('active');

      faqItems.forEach(otherItem => {
        if (otherItem !== item) {
          otherItem.classList.remove('active');
        }
      });

      item.classList.toggle('active', !isActive);
    });
  });
});
</script>