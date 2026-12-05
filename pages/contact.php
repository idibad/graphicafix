<?php
// Hide errors to prevent visual 500 crashes
error_reporting(0);
ini_set('display_errors', '0');

require_once __DIR__ . '/../core/config.php';

$page_title = "Contact Graphicafix | Discuss Your Digital Project";
$meta_description = "Have a project in mind? Contact Graphicafix for branding, website development, software solutions, digital marketing, and AI automation services.";
$meta_keywords = "Contact digital agency, discuss digital project, hire digital solutions agency, software development enquiry, web development quote";
$canonical_url = "https://graphicafix.com/contact";

include __DIR__ . '/../templates/header.php';

// ── Auto-patch contacts table safely to support Phone and Subject ─────────────
$cCols = array();
$cResult = @$conn->query("SHOW COLUMNS FROM contacts");
if ($cResult) {
    while ($row = $cResult->fetch_assoc()) {
        $cCols[] = $row['Field'];
    }
}
if (!in_array('phone', $cCols)) { @$conn->query("ALTER TABLE contacts ADD COLUMN phone VARCHAR(100) DEFAULT NULL AFTER email"); }
if (!in_array('subject', $cCols)) { @$conn->query("ALTER TABLE contacts ADD COLUMN subject VARCHAR(255) DEFAULT NULL AFTER phone"); }

$status_msg = '';
$status_type = '';

// ── Handle form submission ────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_contact'])) {
    $name    = trim(htmlspecialchars($_POST['name'] ?? ''));
    $email   = trim(htmlspecialchars($_POST['email'] ?? ''));
    $phone   = trim(htmlspecialchars($_POST['phone'] ?? ''));
    $subject = trim(htmlspecialchars($_POST['subject'] ?? ''));
    $message = trim(htmlspecialchars($_POST['message'] ?? ''));

    // Anti-Spam Security Shield Verification
    $spam_check = gfx_verify_form_submission($conn, 'contact', [
        'name'    => $name,
        'email'   => $email,
        'phone'   => $phone,
        'subject' => $subject,
        'message' => $message
    ], [
        'require_csrf' => true,
        'require_time' => true,
        'max_attempts' => 5,
        'window_seconds' => 600
    ]);

    if (!$spam_check['success']) {
        if ($spam_check['is_bot']) {
            // Silently deflect bots with fake success
            $status_msg = "Message sent successfully! Our team will get back to you shortly.";
            $status_type = "success";
        } else {
            $status_msg = $spam_check['error'];
            $status_type = "error";
        }
    } elseif (!empty($name) && !empty($email) && !empty($message)) {
        // Updated insert to include phone and subject safely
        $stmt = $conn->prepare("INSERT INTO contacts (name, email, phone, subject, message) VALUES (?, ?, ?, ?, ?)");
        if ($stmt) {
            $stmt->bind_param("sssss", $name, $email, $phone, $subject, $message);
            if ($stmt->execute()) {
                $status_msg = "Message sent successfully! Our team will get back to you shortly.";
                $status_type = "success";
            } else {
                $status_msg = "Failed to send message. Please try again later.";
                $status_type = "error";
            }
            $stmt->close();
        } else {
            // Fallback for older database structures if the alter table failed
            $stmtFallback = $conn->prepare("INSERT INTO contacts (name, email, message) VALUES (?, ?, ?)");
            if ($stmtFallback) {
                $comboMessage = "Phone: $phone\nSubject: $subject\n\n$message";
                $stmtFallback->bind_param("sss", $name, $email, $comboMessage);
                if ($stmtFallback->execute()) {
                    $status_msg = "Message sent successfully! Our team will get back to you shortly.";
                    $status_type = "success";
                }
                $stmtFallback->close();
            }
        }
    } else {
        $status_msg = "Please fill in all required fields.";
        $status_type = "error";
    }
}
?>

<style>
    /* ── Contact Page Extensions (Universal Design System) ── */
    .info-card {
        display: flex; align-items: flex-start; gap: 18px;
        margin-bottom: 18px; height: auto;
    }
    .info-content h4 { font-size: 1.05rem; font-weight: 700; color: var(--gfx-primary); margin-bottom: 6px; }
    .info-content p, .info-content a { font-size: 0.92rem; color: var(--gfx-muted); margin: 0 0 4px; text-decoration: none; display: block; }
    .info-content a:hover { color: var(--gfx-primary); font-weight: 600; }

    .alert-msg { padding: 15px 18px; border-radius: var(--gfx-radius-sm); font-size: 0.92rem; font-weight: 600; margin-bottom: 24px; display: flex; align-items: center; gap: 10px; }
    .alert-success { background: var(--gfx-success-bg); color: #059669; border: 1px solid #a7f3d0; }
    .alert-error { background: var(--gfx-danger-bg); color: var(--gfx-danger); border: 1px solid #fecaca; }

    .map-container {
        width: 100%; height: 390px; border-radius: var(--gfx-radius-xl); overflow: hidden;
        border: 1px solid var(--gfx-border-subtle); margin-top: 48px; box-shadow: var(--gfx-shadow-sm);
    }
    .map-container iframe { width: 100%; height: 100%; border: 0; }
</style>

<section class="gfx-page-hero gfx-page-hero--centered">
    <div class="container gfx-page-hero__inner">
        <div class="gfx-eyebrow"><span class="gfx-eyebrow__dot"></span> Get In Touch</div>
        <h1 class="gfx-page-hero__title">Discuss Your <span>Digital Project</span></h1>
        <p class="gfx-page-hero__sub">Have a project in mind? Contact Graphicafix for branding, website development, software solutions, digital marketing, and AI automation services.</p>
    </div>
</section>

<section class="gfx-section gfx-section--alt">
    <div class="container">
        <div class="row g-5">

            <div class="col-lg-5" data-aos="fade-right">
                <div class="mb-4">
                    <div class="gfx-eyebrow"><span class="gfx-eyebrow__dot"></span> Direct Channels</div>
                    <h2 class="gfx-section-title" style="font-size: 2rem;">Contact <span class="gfx-highlight">Info</span></h2>
                    <p class="gfx-section-sub">Reach out to us directly through any of the channels below.</p>
                </div>

                <div class="gfx-card gfx-card--interactive info-card">
                    <div class="gfx-icon-box"><i class="fas fa-envelope"></i></div>
                    <div class="info-content">
                        <h4>Email Us</h4>
                        <a href="mailto:contact@graphicafix.com">contact@graphicafix.com</a>
                        <a href="mailto:support@graphicafix.com">support@graphicafix.com</a>
                    </div>
                </div>

                <div class="gfx-card gfx-card--interactive info-card">
                    <div class="gfx-icon-box"><i class="fab fa-whatsapp"></i></div>
                    <div class="info-content" style="width: 100%;">
                        <h4>Call / WhatsApp</h4>
                        <div style="display:flex; flex-direction:column; gap:10px; margin-top:8px;">
                            <a href="https://wa.me/923454568986" target="_blank" style="display:inline-flex; align-items:center; gap:10px; text-decoration:none;">
                                <img src="https://flagcdn.com/w20/pk.png" width="22" height="15" alt="Pakistan Flag" style="border-radius:3px; object-fit:cover;">
                                <span>+92 345 4568986 <small style="color:var(--gfx-muted-light); font-weight:400;">(Pakistan)</small></span>
                            </a>
                            <a href="https://wa.me/447903442499" target="_blank" style="display:inline-flex; align-items:center; gap:10px; text-decoration:none;">
                                <img src="https://flagcdn.com/w20/gb.png" width="22" height="15" alt="UK Flag" style="border-radius:3px; object-fit:cover;">
                                <span>+44 7903 442499 <small style="color:var(--gfx-muted-light); font-weight:400;">(UK)</small></span>
                            </a>
                        </div>
                        <p style="font-size: 0.8rem; margin-top: 10px; color:var(--gfx-muted-light);">Mon - Fri, 9am - 6pm (PKT / GMT)</p>
                    </div>
                </div>

                <div class="gfx-card gfx-card--interactive info-card">
                    <div class="gfx-icon-box"><i class="fas fa-map-marker-alt"></i></div>
                    <div class="info-content">
                        <h4>Our Offices &amp; Presence</h4>
                        <p style="margin-bottom:4px;"><strong>Pakistan:</strong> Rawalpindi / Islamabad</p>
                        <p style="margin-bottom:0;"><strong>United Kingdom:</strong> London, UK</p>
                    </div>
                </div>
            </div>

            <div class="col-lg-7" data-aos="fade-left">
                <div class="gfx-form-card">
                    <h3 style="font-size: 1.7rem; font-weight: 800; color: var(--gfx-primary); margin-bottom: 6px;">Send a Message</h3>
                    <p class="gfx-section-sub mb-4" style="font-size: 0.92rem;">Fill out the form below and we will get back to you within 24 hours.</p>

                    <?php if (!empty($status_msg)): ?>
                        <div class="alert-msg <?php echo $status_type === 'success' ? 'alert-success' : 'alert-error'; ?>">
                            <i class="<?php echo $status_type === 'success' ? 'fas fa-check-circle' : 'fas fa-exclamation-circle'; ?>"></i>
                            <?php echo $status_msg; ?>
                        </div>
                    <?php endif; ?>

                    <form id="contactForm" action="" method="POST">
                        <input type="hidden" name="submit_contact" value="1">
                        <?= gfx_render_anti_spam_fields('contact'); ?>
                        
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="gfx-label">Your Name <span style="color:#ef4444;">*</span></label>
                                <input type="text" class="gfx-input" name="name" placeholder="Full Name" required>
                            </div>
                            <div class="col-md-6">
                                <label class="gfx-label">Email Address <span style="color:#ef4444;">*</span></label>
                                <input type="email" class="gfx-input" name="email" placeholder="you@example.com" required>
                            </div>
                            <div class="col-md-6">
                                <label class="gfx-label">Phone Number</label>
                                <input type="text" class="gfx-input" name="phone" placeholder="+92 300 123 4567">
                            </div>
                            <div class="col-md-6">
                                <label class="gfx-label">Subject</label>
                                <input type="text" class="gfx-input" name="subject" placeholder="Project Inquiry">
                            </div>
                            <div class="col-12">
                                <label class="gfx-label">Your Message <span style="color:#ef4444;">*</span></label>
                                <textarea class="gfx-textarea" name="message" rows="5" placeholder="Tell us about your project or inquiry..." required></textarea>
                            </div>
                            <div class="col-12 mt-4">
                                <button type="submit" class="gfx-btn gfx-btn--primary gfx-btn--lg gfx-btn--block">
                                    <span>Send Message</span> <i class="fas fa-arrow-right"></i>
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

        </div>

        <div class="row mt-5" data-aos="fade-up">
            <div class="col-12">
                <div class="map-container">
                    <iframe 
                        src="https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d106300.2227181358!2d72.95543781525997!3d33.60333215288599!2m3!1f0!2f0!3f0!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s0x38df948974419acb%3A0x984357e1632d30f!2sRawalpindi%2C%20Punjab%2C%20Pakistan!5e0!3m2!1sen!2s!4v1700000000000!5m2!1sen!2s" 
                        loading="lazy" 
                        allowfullscreen="" 
                        referrerpolicy="no-referrer-when-downgrade">
                    </iframe>
                </div>
            </div>
        </div>

    </div>
</section>

<?php include __DIR__ . '/../templates/footer.php'; ?>