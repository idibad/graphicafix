<?php
    // Prevent 500 errors visually
    error_reporting(0);
    ini_set('display_errors', '0');

    require_once __DIR__ . '/../core/config.php';

    $page_title = "About Graphicafix | Your Digital Solutions Partner";
    $meta_description = "Discover Graphicafix, a full-service digital solutions agency combining creative design, technology, marketing, and automation to help businesses grow.";
    $meta_keywords = "Digital solutions company, full-service digital agency, technology agency, AI automation, branding agency, Graphicafix about";
    $canonical_url = "https://graphicafix.com/about";

    include __DIR__ . '/../templates/header.php';

    // Check available columns defensively
    $existing_cols = [];
    try {
        $c_res = $conn->query("SHOW COLUMNS FROM `team`");
        if ($c_res) {
            while ($cr = $c_res->fetch_assoc()) {
                $existing_cols[strtolower($cr['Field'])] = true;
            }
        }
    } catch (Throwable $e) {}

    $where_conds = ["1=1"];
    if (isset($existing_cols['show_on_about'])) {
        $where_conds[] = "(show_on_about = 1 OR show_on_about IS NULL)";
    }
    if (isset($existing_cols['status'])) {
        $where_conds[] = "(status = 'active' OR status IS NULL)";
    }
    $where_clause = implode(" AND ", $where_conds);

    $order_parts = [];
    if (isset($existing_cols['display_order'])) {
        $order_parts[] = "display_order ASC";
    }
    if (isset($existing_cols['role'])) {
        $order_parts[] = "CASE role WHEN 'CEO' THEN 1 WHEN 'Admin' THEN 2 WHEN 'Manager' THEN 3 ELSE 4 END";
    }
    $order_parts[] = "id ASC";
    $order_clause = implode(", ", $order_parts);

    $result = false;
    try {
        $result = $conn->query("SELECT * FROM team WHERE {$where_clause} ORDER BY {$order_clause}");
    } catch (Throwable $e) {}
?>
<style>
    /* ── About Page Extensions (Tokens from design-system.css) ── */
    .mv-card {
        background: var(--gfx-surface);
        padding: 40px 32px;
        border-radius: var(--gfx-radius-xl);
        text-align: center;
        transition: transform 0.3s var(--gfx-ease), box-shadow 0.3s ease, border-color 0.3s ease;
        height: 100%;
        position: relative;
        border: 1px solid var(--gfx-border-subtle);
        box-shadow: var(--gfx-shadow-xs);
    }
    .mv-card:hover {
        transform: translateY(-6px);
        box-shadow: var(--gfx-shadow-md);
        border-color: var(--gfx-primary);
    }
    .mv-icon {
        width: 64px; height: 64px; margin: 0 auto 22px;
        background: var(--gfx-accent-soft); color: var(--gfx-primary);
        border-radius: 18px; display: flex; align-items: center; justify-content: center;
        font-size: 1.55rem; transition: transform 0.3s var(--gfx-ease), background-color 0.25s ease;
    }
    .mv-card:hover .mv-icon { transform: scale(1.08); background: var(--gfx-accent); }
    .mv-card h3 { font-size: 1.35rem; font-weight: 800; margin-bottom: 12px; color: var(--gfx-primary); }
    .mv-card p { font-size: 0.92rem; color: var(--gfx-muted); line-height: 1.7; margin: 0; }

    .story-content { font-size: 1.02rem; color: var(--gfx-ink-secondary); line-height: 1.8; }
    .story-content strong { color: var(--gfx-primary); font-weight: 600; }

    .stat-item h4 { font-size: clamp(2.4rem, 4.5vw, 3.4rem); font-weight: 800; color: var(--gfx-accent); margin-bottom: 6px; line-height: 1; }
    .stat-item p { font-size: 0.86rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.12em; color: rgba(255,255,255,0.8); margin: 0; }

    .approach-card {
        padding: 30px;
        border-left: 3px solid var(--gfx-border-subtle);
        height: 100%;
        transition: border-color 0.25s ease, background-color 0.25s ease;
    }
    .approach-card:hover {
        border-left-color: var(--gfx-accent);
        background: var(--gfx-surface-alt);
        border-radius: 0 var(--gfx-radius-md) var(--gfx-radius-md) 0;
    }
    .approach-step { font-family: var(--gfx-font-mono); font-size: 0.8rem; font-weight: 700; color: var(--gfx-muted-light); margin-bottom: 10px; display: block; text-transform: uppercase; letter-spacing: 0.1em; }
    .approach-card:hover .approach-step { color: var(--gfx-primary); }
    .approach-card h3 { font-size: 1.22rem; font-weight: 700; color: var(--gfx-primary); margin-bottom: 10px; }
    .approach-card p { font-size: 0.92rem; color: var(--gfx-muted); line-height: 1.65; margin: 0; }

    .member-card {
        background: var(--gfx-surface);
        border-radius: var(--gfx-radius-lg);
        padding: 36px 28px;
        text-align: center;
        transition: transform 0.3s var(--gfx-ease), box-shadow 0.3s ease, border-color 0.3s ease;
        height: 100%;
        border: 1px solid var(--gfx-border-subtle);
        box-shadow: var(--gfx-shadow-xs);
    }
    .member-card:hover { transform: translateY(-6px); box-shadow: var(--gfx-shadow-md); border-color: var(--gfx-primary); }
    .member-avatar {
        width: 112px; height: 112px; border-radius: 50%; margin: 0 auto 22px;
        display: flex; align-items: center; justify-content: center;
        font-size: 52px; transition: transform 0.3s var(--gfx-ease);
        background: var(--gfx-primary-soft); overflow: hidden;
        border: 3px solid var(--gfx-accent-soft);
    }
    .member-avatar img { width: 100%; height: 100%; object-fit: cover; border-radius: 50%; display: block; }
    .member-card:hover .member-avatar { transform: scale(1.06); }
    .member-name { font-size: 1.2rem; font-weight: 700; color: var(--gfx-primary); margin-bottom: 6px; }
    .member-role {
        font-size: 0.72rem; color: var(--gfx-primary); font-weight: 700;
        text-transform: uppercase; letter-spacing: 0.08em; margin-bottom: 16px;
        background: var(--gfx-accent-soft); display: inline-block; padding: 4px 12px; border-radius: 999px;
    }
    .member-bio { font-size: 0.88rem; color: var(--gfx-muted); line-height: 1.65; margin: 0; }

    /* FAQ Accordion (Aligned with Universal Design System) */
    .faq-container { max-width: 820px; margin: 0 auto; padding: 0 12px; }
    .faq-item {
        background: var(--gfx-surface); border: 1px solid var(--gfx-border-subtle);
        border-radius: var(--gfx-radius-md); margin-bottom: 14px; overflow: hidden;
        transition: border-color 0.25s ease, box-shadow 0.25s ease;
    }
    .faq-item.active { border-color: var(--gfx-primary); box-shadow: var(--gfx-shadow-sm); }
    .faq-question {
        padding: 18px 22px; cursor: pointer; display: flex; justify-content: space-between; align-items: center;
        background: var(--gfx-surface-alt); transition: background-color 0.25s ease, color 0.25s ease;
    }
    .faq-item.active .faq-question { background: var(--gfx-primary); color: #fff; }
    .faq-question-text { font-size: 1.02rem; font-weight: 600; color: var(--gfx-primary); padding-right: 16px; }
    .faq-item.active .faq-question-text { color: #fff; }
    .faq-icon { width: 22px; height: 22px; position: relative; flex-shrink: 0; }
    .faq-icon::before, .faq-icon::after { content: ''; position: absolute; background: var(--gfx-primary); transition: all 0.25s ease; }
    .faq-icon::before { top: 10px; left: 3px; width: 16px; height: 2px; }
    .faq-icon::after { top: 3px; left: 10px; width: 2px; height: 16px; }
    .faq-item.active .faq-icon::before, .faq-item.active .faq-icon::after { background: var(--gfx-accent); }
    .faq-item.active .faq-icon::after { transform: rotate(90deg); opacity: 0; }
    .faq-answer { max-height: 0; overflow: hidden; transition: max-height 0.35s ease; }
    .faq-item.active .faq-answer { max-height: 500px; }
    .faq-answer-text { padding: 18px 22px; font-size: 0.94rem; color: var(--gfx-ink-secondary); line-height: 1.72; }
    .faq-empty { text-align: center; color: var(--gfx-muted); font-style: italic; }

    @media (max-width: 768px) {
        .stat-item { margin-bottom: 26px; }
        .approach-card { border-left: none; border-top: 3px solid var(--gfx-border-subtle); padding: 24px 16px; }
        .approach-card:hover { border-radius: 0 0 var(--gfx-radius-md) var(--gfx-radius-md); border-top-color: var(--gfx-accent); }
    }
</style>

<div class="about-wrapper">

    <section class="gfx-page-hero gfx-page-hero--centered">
        <div class="container gfx-page-hero__inner">
            <div class="gfx-eyebrow"><span class="gfx-eyebrow__dot"></span> Full-Service Digital Solutions Agency</div>
            <h1 class="gfx-page-hero__title">We Bring Creativity, Technology &amp; <span>Business Together.</span></h1>
            <p class="gfx-page-hero__sub" style="max-width: 740px;">
                Graphicafix is a full-service digital solutions agency providing businesses with the creative expertise and technical capabilities needed to succeed — spanning branding, creative design, web development, custom software, digital marketing, and AI automation.
            </p>
        </div>
    </section>

    <section class="gfx-section">
        <div class="container">
            <div class="row g-4">
                <div class="col-md-4">
                    <div class="mv-card">
                        <div class="mv-icon"><i class="fas fa-bullseye"></i></div>
                        <h3>Mission</h3>
                        <p>To empower modern businesses with creative, effective, and scalable digital design solutions that drive real ROI.</p>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="mv-card">
                        <div class="mv-icon"><i class="fas fa-eye"></i></div>
                        <h3>Vision</h3>
                        <p>To be the globally recognized creative agency partner for ambitious brands ready to scale their digital presence.</p>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="mv-card">
                        <div class="mv-icon"><i class="fas fa-gem"></i></div>
                        <h3>Values</h3>
                        <p>Driven by creativity, built on transparent integrity, and executed with absolute technical precision.</p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <section class="gfx-section gfx-section--alt">
        <div class="container">
            <div class="row align-items-center g-4">
                <div class="col-lg-5">
                    <div class="gfx-eyebrow"><span class="gfx-eyebrow__dot"></span> Our Agency Story</div>
                    <h2 class="gfx-section-title">Design That Actually <span class="gfx-highlight">Drives Business.</span></h2>
                </div>
                <div class="col-lg-7">
                    <p class="story-content mb-0">
                        Graphicafix began with a simple yet powerful idea: <strong>bridging the gap between beautiful aesthetics and functional business growth</strong>. What started as a dedicated graphic design studio has rapidly evolved into a comprehensive digital agency. 
                        <br><br>
                        Today, we provide end-to-end services including <strong>custom logo design, corporate branding, SEO-optimized web development, custom software, and AI automation</strong>. We proudly serve a diverse portfolio of clients worldwide, ensuring that every project we deliver is built on strategic clarity, fueled by bold creativity, and designed for market dominance.
                    </p>
                </div>
            </div>
        </div>
    </section>

    <section class="gfx-section gfx-section--dark text-center" style="padding: 64px 0;">
        <div class="container">
            <div class="row">
                <div class="col-md-4 stat-item">
                    <h4>100+</h4>
                    <p>Projects Completed</p>
                </div>
                <div class="col-md-4 stat-item">
                    <h4>5+</h4>
                    <p>Years of Expertise</p>
                </div>
                <div class="col-md-4 stat-item">
                    <h4>98%</h4>
                    <p>Client Satisfaction</p>
                </div>
            </div>
        </div>
    </section>

    <section class="gfx-section">
        <div class="container">
            <div class="gfx-section-head gfx-section-head--center">
                <div class="gfx-eyebrow"><span class="gfx-eyebrow__dot"></span> How We Work</div>
                <h2 class="gfx-section-title">Our Proven <span class="gfx-highlight">Creative Process</span></h2>
            </div>
            <div class="row g-0">
                <div class="col-md-4">
                    <div class="approach-card">
                        <span class="approach-step">Step 01</span>
                        <h3>Discovery &amp; Strategy</h3>
                        <p>We start by deeply understanding your brand, target audience, and market competitors. We build a strategic roadmap tailored to your specific business goals.</p>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="approach-card">
                        <span class="approach-step">Step 02</span>
                        <h3>Design &amp; Development</h3>
                        <p>Our UI/UX designers and developers bring the strategy to life. We craft visually stunning, responsive designs and robust code that performs seamlessly across all devices.</p>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="approach-card">
                        <span class="approach-step">Step 03</span>
                        <h3>Launch &amp; Optimization</h3>
                        <p>We don't just hand over files. We assist with deployment, conduct rigorous quality assurance, and provide ongoing support to ensure your brand continues to grow.</p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <section class="gfx-section gfx-section--alt">
        <div class="container">
            <div class="gfx-section-head gfx-section-head--center">
                <div class="gfx-eyebrow"><span class="gfx-eyebrow__dot"></span> The Experts</div>
                <h2 class="gfx-section-title">Meet the <span class="gfx-highlight">Minds</span></h2>
                <p class="gfx-section-sub">
                    A collective of talented digital professionals dedicated to bringing your brand's vision to life with passion and technical expertise.
                </p>
            </div>
            
            <div class="row g-4 justify-content-center">
            <?php
                if ($result && $result->num_rows > 0) {
                    while ($member = $result->fetch_assoc()):
                        $name = htmlspecialchars($member['member_name'] ?? '');
                        $role = htmlspecialchars($member['role'] ?? '');
                        $bio = htmlspecialchars(!empty($member['bio']) ? $member['bio'] : 'Dedicated professional bringing expertise and creativity to every project.');
                        $gender = $member['gender'] ?? ''; 
                        $photo = !empty($member['photo']) ? BASE_URL . ltrim($member['photo'], '/') : '';
                        
                        if ($gender === 'Male') {
                            $default_avatar = '👨‍🎨';
                        } elseif ($gender === 'Female') {
                            $default_avatar = '👩‍🎨';
                        } else {
                            $default_avatar = '🧑‍🎨'; 
                        }
            ?>
                <div class="col-lg-4 col-md-6">
                    <div class="member-card">
                        <div class="member-avatar">
                            <?php if (!empty($photo)): ?>
                                <img src="<?= $photo ?>" alt="<?= $name ?>" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
                                <span style="display:none; width:100%; height:100%; align-items:center; justify-content:center;"><?= $default_avatar ?></span>
                            <?php else: ?>
                                <span><?= $default_avatar ?></span>
                            <?php endif; ?>
                        </div>
                        <h3 class="member-name"><?= $name ?></h3>
                        <div class="member-role"><?= $role ?></div>
                        <p class="member-bio"><?= $bio ?></p>
                    </div>
                </div>
            <?php 
                    endwhile; 
                } else {
                    echo "<p class='text-center text-muted'>No team members found.</p>";
                }
            ?>
            </div>
        </div>
    </section>

    <section class="gfx-section">
        <div class="container">
            <div class="gfx-section-head gfx-section-head--center">
                <div class="gfx-eyebrow"><span class="gfx-eyebrow__dot"></span> FAQ</div>
                <h2 class="gfx-section-title">Frequently Asked <span class="gfx-highlight">Questions</span></h2>
            </div>

        <div class="faq-container">
            <?php
            // Fetch all FAQs
            $faqQuery = "SELECT id, question, answer FROM faqs ORDER BY created_at DESC";
            $faqResult = @$conn->query($faqQuery);
            if ($faqResult && $faqResult->num_rows > 0): 
                while ($faq = $faqResult->fetch_assoc()):
                    $faqQuestion = htmlspecialchars($faq['question']);
                    $faqAnswer = htmlspecialchars($faq['answer']);
            ?>
                <div class="faq-item">
                    <div class="faq-question">
                        <div class="faq-question-text"><?php echo $faqQuestion; ?></div>
                        <div class="faq-icon"></div>
                    </div>
                    <div class="faq-answer">
                        <div class="faq-answer-text">
                            <?php echo $faqAnswer; ?>
                        </div>
                    </div>
                </div>
            <?php 
                endwhile; 
            else: 
            ?>
                <p class="faq-empty">No FAQs available yet.</p>
            <?php endif; ?>
        </div>
        </div>
    </section>

    <!-- Markets Served Section -->
    <section class="gfx-section gfx-section--alt">
        <div class="container">
            <div class="gfx-section-head gfx-section-head--center">
                <div class="gfx-eyebrow"><span class="gfx-eyebrow__dot"></span> Global Reach</div>
                <h2 class="gfx-section-title">Markets We <span class="gfx-highlight">Proudly Serve</span></h2>
                <p class="gfx-section-sub">
                    Delivering agile digital solutions with established operational presence across Pakistan and the United Kingdom.
                </p>
            </div>
            <div class="row g-4 justify-content-center">
                <div class="col-md-5">
                    <div class="gfx-card gfx-card--interactive">
                        <div class="d-flex align-items-center gap-3 mb-3">
                            <img src="https://flagcdn.com/w40/pk.png" width="32" height="22" alt="Pakistan" style="border-radius:4px;">
                            <h3 style="font-size: 1.2rem; font-weight: 700; color: var(--gfx-primary); margin: 0;">Pakistan Operations</h3>
                        </div>
                        <p class="gfx-section-sub" style="font-size: 0.9rem;">
                            Serving fast-growing national businesses, industrial manufacturers, retail brands, and startups with comprehensive brand strategy, bespoke web platforms, custom ERP software, and high-engagement digital campaigns.
                        </p>
                    </div>
                </div>
                <div class="col-md-5">
                    <div class="gfx-card gfx-card--interactive">
                        <div class="d-flex align-items-center gap-3 mb-3">
                            <img src="https://flagcdn.com/w40/gb.png" width="32" height="22" alt="United Kingdom" style="border-radius:4px;">
                            <h3 style="font-size: 1.2rem; font-weight: 700; color: var(--gfx-primary); margin: 0;">United Kingdom &amp; Global</h3>
                        </div>
                        <p class="gfx-section-sub" style="font-size: 0.9rem;">
                            Partnering with international agencies, e-commerce brands, and educational institutions across the UK, Europe, and North America. Delivering cost-effective remote engineering, custom SaaS, and conversion design with rapid time-to-market.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <section class="gfx-section">
        <div class="container">
            <div class="gfx-cta-banner text-center">
                <div class="gfx-cta-banner__inner">
                    <h2 class="gfx-cta-banner__title mb-2">Ready to transform <span>your brand?</span></h2>
                    <p class="gfx-cta-banner__sub mb-4">Let's discuss your next big project and build something built to last.</p>
                    <a href="<?= BASE_URL ?>contact" class="gfx-btn gfx-btn--accent gfx-btn--lg">
                        <span>Start a Project</span> <i class="fas fa-arrow-right"></i>
                    </a>
                </div>
            </div>
        </div>
    </section>

</div>

<?php include __DIR__ . '/../templates/footer.php'; ?>

<script>
// Image Error Fallbacks
document.addEventListener('DOMContentLoaded', () => {
    const images = document.querySelectorAll('img');
    images.forEach(img => {
        img.addEventListener('error', () => {
            img.src = 'assets/images/placeholder.png';
        });
        if (!img.src || img.src.trim() === '') {
            img.src = 'assets/images/placeholder.png';
        }
    });
});

// FAQ Accordion Logic
document.addEventListener('DOMContentLoaded', () => {
    const faqItems = document.querySelectorAll('.faq-item');
    faqItems.forEach(item => {
        const question = item.querySelector('.faq-question');
        if (question) {
            question.addEventListener('click', () => {
                const isActive = item.classList.contains('active');
                faqItems.forEach(otherItem => {
                    if (otherItem !== item) {
                        otherItem.classList.remove('active');
                    }
                });
                item.classList.toggle('active', !isActive);
            });
        }
    });
});
</script>