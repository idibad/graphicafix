<?php
require_once __DIR__ . '/../core/config.php';

$page_title = "Our Work & Projects | Graphicafix Portfolio";
$meta_description = "Explore Graphicafix's portfolio of branding, website development, graphic design, and digital projects delivered for businesses and organizations.";
$meta_keywords = "Digital agency portfolio, branding portfolio, website development portfolio, case studies, graphic design projects, software development showcase";
$canonical_url = "https://graphicafix.com/portfolio";

include __DIR__ . '/../templates/header.php';

// Fetch all active, public projects
$projects = [];
if (isset($conn) && $conn instanceof mysqli) {
    $projects_stmt = @$conn->prepare("
        SELECT id, project_name, category, public_description, thumbnail, show_home
        FROM projects
        WHERE visibility = 'public'
        ORDER BY created_at DESC
    ");
    if ($projects_stmt && $projects_stmt->execute()) {
        $projects_result = $projects_stmt->get_result();
        if ($projects_result) {
            while ($row = $projects_result->fetch_assoc()) {
                $projects[] = $row;
            }
        }
        $projects_stmt->close();
    }
}

// Filter featured projects if needed
$featured_projects = array_values(array_filter($projects, fn($p) => $p['show_home']));

?>

    <!-- Hero Banner (Universal Design System) -->
    <section class="gfx-page-hero gfx-page-hero--centered">
        <div class="container gfx-page-hero__inner">
            <div class="gfx-eyebrow"><span class="gfx-eyebrow__dot"></span> Selected Work</div>
            <h1 class="gfx-page-hero__title">Our Work &amp; <span>Projects</span></h1>
            <p class="gfx-page-hero__sub">Explore Graphicafix's portfolio of branding, website development, graphic design, and digital projects delivered for businesses and organizations.</p>
        </div>
    </section>

    <!-- Filter Section (Optimized Sticky Translucent Bar) -->
    <section class="filter-section gfx-glass-bar">
        <div class="container">
            <div class="filter-buttons">
                <button type="button" class="gfx-pill-btn filter-btn active" data-filter="all">All Projects</button>
                <button type="button" class="gfx-pill-btn filter-btn" data-filter="branding">Branding</button>
                <button type="button" class="gfx-pill-btn filter-btn" data-filter="web-design">Web Design</button>
                <button type="button" class="gfx-pill-btn filter-btn" data-filter="social-media">Social Media</button>
                <button type="button" class="gfx-pill-btn filter-btn" data-filter="marketing">Marketing</button>
                <button type="button" class="gfx-pill-btn filter-btn" data-filter="packaging">Packaging</button>
            </div>
        </div>
    </section>

    <style>
    .filter-section { padding: 18px 0; position: sticky; top: var(--gfx-nav-height, 70px); z-index: 100; }
    .filter-buttons { display: flex; justify-content: center; gap: 10px; flex-wrap: wrap; }
    
    .portfolio-gallery-section { padding: 64px 0 90px; background: var(--gfx-surface-alt); }
    .dynamic-portfolio-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); grid-auto-rows: 300px; gap: 24px; }
    @media (min-width: 768px) {
        .portfolio-item:nth-child(4n+1) { grid-column: span 2; grid-row: span 2; }
        .portfolio-item:nth-child(8n+5) { grid-column: span 2; }
    }
    .portfolio-item { position: relative; border-radius: var(--gfx-radius-lg); overflow: hidden; cursor: pointer; background: #e2e8f0; transition: transform 0.35s var(--gfx-ease), opacity 0.35s ease, box-shadow 0.35s ease; box-shadow: var(--gfx-shadow-sm); }
    .portfolio-item.hidden { display: none !important; }
    .portfolio-item img { width: 100%; height: 100%; object-fit: cover; transition: transform 0.55s var(--gfx-ease); }
    .portfolio-item:hover { transform: translateY(-6px); box-shadow: var(--gfx-shadow-lg); z-index: 2; }
    .portfolio-item:hover img { transform: scale(1.06); }
    
    .portfolio-item-overlay { position: absolute; inset: 0; background: linear-gradient(to top, rgba(2, 46, 44, 0.92) 0%, rgba(2, 68, 66, 0.36) 52%, transparent 100%); display: flex; flex-direction: column; justify-content: flex-end; padding: 28px; opacity: 0; transition: opacity 0.35s ease; }
    .portfolio-item:hover .portfolio-item-overlay { opacity: 1; }
    .portfolio-item-category { font-family: var(--gfx-font-mono); font-size: 11.5px; font-weight: 700; letter-spacing: 0.14em; text-transform: uppercase; color: var(--gfx-accent); margin-bottom: 6px; transform: translateY(14px); transition: transform 0.35s var(--gfx-ease) 0.06s; }
    .portfolio-item-title { font-size: 22px; font-weight: 700; color: white; margin-bottom: 0; line-height: 1.25; transform: translateY(14px); transition: transform 0.35s var(--gfx-ease) 0.1s; }
    .portfolio-item-arrow { position: absolute; bottom: 26px; right: 26px; width: 42px; height: 42px; background: rgba(2, 68, 66, 0.72); border: 1px solid rgba(255, 255, 255, 0.24); border-radius: 50%; display: flex; align-items: center; justify-content: center; color: white; opacity: 0; transform: translate(-12px, 12px); transition: opacity 0.3s ease, transform 0.35s var(--gfx-ease) 0.14s, background-color 0.22s ease, color 0.22s ease; }
    .portfolio-item:hover .portfolio-item-category, .portfolio-item:hover .portfolio-item-title { transform: translateY(0); }
    .portfolio-item:hover .portfolio-item-arrow { opacity: 1; transform: translate(0, 0); }
    .portfolio-item-arrow:hover { background: var(--gfx-accent); border-color: var(--gfx-accent); color: var(--gfx-primary); }
    
    @media (max-width: 768px) {
        .filter-section { padding: 14px 0; }
        .dynamic-portfolio-grid { grid-template-columns: 1fr; grid-auto-rows: 250px; gap: 16px; }
        @media (hover: none) {
            .portfolio-item-overlay { opacity: 1; background: linear-gradient(to top, rgba(2, 46, 44, 0.9) 0%, transparent 78%); }
            .portfolio-item-category, .portfolio-item-title { transform: translateY(0); }
            .portfolio-item-arrow { opacity: 1; transform: translate(0, 0); }
        }
    }
    </style>


<?php if (!empty($featured_projects)): ?>
<!-- Premium Swiper Featured Showcase (Light Theme) -->
<section class="featured-showcase-section" style="padding: 60px 0; background: #f8fafc; border-bottom: 1px solid #e2e8f0;">
    <div class="container">
        <div style="margin-bottom: 40px; display:flex; justify-content:space-between; align-items:flex-end; flex-wrap:wrap; gap:20px;">
            <div>
                <span style="color: #024442; font-family: 'Courier New', monospace; font-size: 13px; font-weight:700; letter-spacing: 3px; text-transform: uppercase;">Curated Highlights</span>
                <h2 style="color: #024442; font-size: clamp(32px, 4vw, 48px); font-weight: 800; margin: 10px 0 0; line-height: 1.1;">Featured Case Studies</h2>
            </div>
            <!-- Custom Swiper Navigation Controls -->
            <div style="display: flex; gap: 12px; z-index: 100; position: relative;">
                <div class="swiper-button-prev" style="width: 50px; height: 50px; background: #ffffff; border: 1px solid #cbd5e1; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: #475569; cursor: pointer; transition: all 0.3s; box-shadow: 0 2px 8px rgba(0,0,0,0.05);">
                    <i class="fas fa-chevron-left" style="pointer-events: none;"></i>
                </div>
                <div class="swiper-button-next" style="width: 50px; height: 50px; background: #ffffff; border: 1px solid #cbd5e1; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: #475569; cursor: pointer; transition: all 0.3s; box-shadow: 0 2px 8px rgba(0,0,0,0.05);">
                    <i class="fas fa-chevron-right" style="pointer-events: none;"></i>
                </div>
            </div>
        </div>

        <div class="featured-slider-container" style="position: relative; overflow: hidden; width: 100%;">
            <div class="featured-slider-track" style="display: flex; transition: transform 0.6s cubic-bezier(0.16, 1, 0.3, 1); width: 100%;">
                <?php foreach ($featured_projects as $index => $project): 
                    $f_alt = htmlspecialchars($project['project_name']);
                    if (stripos($f_alt, 'Qaswa') !== false) $f_alt = "Qaswa Elevators brand identity and logo design by Graphicafix";
                    elseif (stripos($f_alt, 'Zarmall') !== false) $f_alt = "Zarmall clothing brand identity designed by Graphicafix";
                    elseif (stripos($f_alt, 'Emanon') !== false) $f_alt = "Emanon Institute website and branding project by Graphicafix";
                    elseif (stripos($f_alt, 'Islamabad Elevators') !== false) $f_alt = "Islamabad Elevators visual identity project by Graphicafix";
                    elseif (stripos($f_alt, 'Bab-ul-Ilm') !== false) $f_alt = "Bab-ul-Ilm digital platform project by Graphicafix";
                    elseif (stripos($f_alt, 'Glowing Star') !== false) $f_alt = "Glowing Star Windows Design Project by Graphicafix";
                    elseif (stripos($f_alt, 'KBRose') !== false) $f_alt = "KBRose Foundation School branding by Graphicafix";
                    else $f_alt .= " by Graphicafix digital solutions agency";
                ?>
                    <div class="featured-slide" style="flex: 0 0 100%; width: 100%; box-sizing: border-box; padding: 10px;">
                        <div class="featured-card-grid" style="display: grid; grid-template-columns: 1.2fr 1fr; border-radius: 24px; overflow: hidden; background: #ffffff; box-shadow: 0 20px 40px rgba(2, 68, 66, 0.06); border: 1px solid #e2e8f0;">
                            <!-- Image side -->
                            <div style="position: relative; overflow: hidden; aspect-ratio: 16/10; background: #f1f5f9;">
                                <img src="<?= BASE_URL ?>admin/<?= htmlspecialchars($project['thumbnail']) ?>" alt="<?= htmlspecialchars($f_alt) ?>" style="width: 100%; height: 100%; object-fit: cover; transition: transform 0.6s ease;" class="showcase-img" loading="lazy">
                                <div style="position: absolute; inset: 0; background: linear-gradient(to right, rgba(255,255,255,0.2) 0%, transparent 100%);"></div>
                            </div>
                            <!-- Content side -->
                            <div style="padding: clamp(1.5rem, 4vw, 3.5rem); display: flex; flex-direction: column; justify-content: center; align-items: flex-start;">
                                <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 16px;">
                                    <span style="color: #024442; font-weight: 800; font-size: 14px;"><?= str_pad($index + 1, 2, '0', STR_PAD_LEFT) ?></span>
                                    <span style="width: 24px; height: 1px; background: #cbd5e1;"></span>
                                    <span style="color: #64748b; font-size: 12px; letter-spacing: 2px; text-transform: uppercase; font-weight: 700;"><?= htmlspecialchars($project['category']) ?></span>
                                </div>
                                <h3 style="color: #024442; font-size: clamp(24px, 3vw, 36px); font-weight: 800; margin: 0 0 16px; line-height: 1.2; text-transform: capitalize;"><?= htmlspecialchars($project['project_name']) ?></h3>
                                <?php if (!empty($project['public_description'])): ?>
                                    <p style="color: #475569; font-size: 15px; line-height: 1.7; margin-bottom: 28px; display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden;"><?= htmlspecialchars(strip_tags($project['public_description'])) ?></p>
                                <?php endif; ?>
                                <button class="main-btn" style="border-radius: 30px; padding: 12px 28px; font-weight: 700; font-size: 13px; letter-spacing: 1px; display: inline-flex; align-items: center; gap: 8px;" onclick="window.location.href='project_details.php?id=<?= $project['id'] ?>'">
                                    VIEW CASE STUDY <i class="fas fa-arrow-right"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <!-- Pagination dots -->
            <div class="swiper-pagination-custom" style="display: flex; justify-content: center; gap: 8px; margin-top: 30px;"></div>
        </div>
    </div>
</section>

<style>
/* Slider Transition Helpers */
.featured-slider-container { width: 100%; position: relative; overflow: hidden; }
.featured-slide { transition: transform 0.4s ease; }
.featured-slide:hover .showcase-img { transform: scale(1.05); }

.swiper-button-prev::after, .swiper-button-next::after { display: none !important; }
.swiper-button-prev, .swiper-button-next { position: static !important; width: 50px !important; height: 50px !important; background: #ffffff !important; border: 1px solid #cbd5e1 !important; border-radius: 50% !important; display: flex !important; align-items: center !important; justify-content: center !important; color: #475569 !important; cursor: pointer !important; transition: all 0.3s !important; box-shadow: 0 2px 8px rgba(0,0,0,0.05) !important; margin: 0 !important; }
.swiper-button-prev:hover, .swiper-button-next:hover { background: #024442 !important; color: #ffffff !important; border-color: #024442 !important; }
.swiper-pagination-bullet-custom { width: 10px; height: 10px; border-radius: 50%; background: #cbd5e1; cursor: pointer; transition: all 0.3s; }
.swiper-pagination-bullet-custom.active { background: #024442; transform: scale(1.3); }

@media (max-width: 991px) {
    .featured-card-grid { grid-template-columns: 1fr !important; }
    .featured-card-grid > div:first-child { aspect-ratio: 16/9; }
}
</style>
<?php endif; ?>


    <!-- Unified Dynamic Gallery Section -->
    <section class="portfolio-gallery-section">
        <div class="container-fluid" style="max-width: 1600px;">
            <?php if (!empty($projects)): ?>
                <div class="dynamic-portfolio-grid" id="portfolioGrid">
                    <?php foreach ($projects as $project): 
                        $g_alt = htmlspecialchars($project['project_name']);
                        if (stripos($g_alt, 'Qaswa') !== false) $g_alt = "Qaswa Elevators brand identity and logo design by Graphicafix";
                        elseif (stripos($g_alt, 'Zarmall') !== false) $g_alt = "Zarmall clothing brand identity designed by Graphicafix";
                        elseif (stripos($g_alt, 'Emanon') !== false) $g_alt = "Emanon Institute website and branding project by Graphicafix";
                        elseif (stripos($g_alt, 'Islamabad Elevators') !== false) $g_alt = "Islamabad Elevators visual identity project by Graphicafix";
                        elseif (stripos($g_alt, 'Bab-ul-Ilm') !== false) $g_alt = "Bab-ul-Ilm digital platform project by Graphicafix";
                        elseif (stripos($g_alt, 'Glowing Star') !== false) $g_alt = "Glowing Star Windows Design Project by Graphicafix";
                        elseif (stripos($g_alt, 'KBRose') !== false) $g_alt = "KBRose Foundation School branding by Graphicafix";
                        else $g_alt .= " by Graphicafix digital solutions agency";
                    ?>
                        <div class="portfolio-item" data-category="<?= htmlspecialchars($project['category']) ?>" onclick="window.location.href='project_details.php?id=<?= $project['id'] ?>'">
                            <img src="<?= BASE_URL ?>admin/<?= htmlspecialchars($project['thumbnail']) ?>" alt="<?= htmlspecialchars($g_alt) ?>" loading="lazy">
                            <div class="portfolio-item-overlay">
                                <div class="portfolio-item-category"><?= htmlspecialchars($project['category']) ?></div>
                                <h3 class="portfolio-item-title"><?= htmlspecialchars($project['project_name']) ?></h3>
                            </div>
                            <div class="portfolio-item-arrow">
                                <i class="fas fa-arrow-right"></i>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="text-center py-5">
                    <i class="fas fa-folder-open mb-3" style="font-size: 48px; color: #cbd5e1;"></i>
                    <p style="font-size: 18px; color: #64748b;">No projects available in the gallery.</p>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- CTA Section (Universal Design System) -->
    <section class="gfx-section">
        <div class="container">
            <div class="gfx-cta-banner text-center" data-aos="zoom-in">
                <div class="gfx-cta-banner__inner">
                    <div class="gfx-eyebrow gfx-eyebrow--dark mb-3"><i class="fas fa-sparkles"></i> Start Your Next Build</div>
                    <h2 class="gfx-cta-banner__title mb-2">Have a Project in <span>Mind?</span></h2>
                    <p class="gfx-cta-banner__sub mx-auto mb-4" style="max-width: 580px;">Let's work together to bring your vision to life and create something extraordinary.</p>
                    <div class="d-flex justify-content-center gap-3 flex-wrap">
                        <a href="#projectRequestModal" data-bs-toggle="modal" data-bs-target="#projectRequestModal" class="gfx-btn gfx-btn--accent gfx-btn--lg">
                            <span>Start Your Project</span> <i class="fas fa-arrow-right"></i>
                        </a>
                        <a href="<?= BASE_URL ?>contact" class="gfx-btn gfx-btn--ghost-light gfx-btn--lg">
                            <span>Contact Us</span>
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <script>
        // Filter functionality optimized for the CSS Grid layout
        document.addEventListener('DOMContentLoaded', () => {
            const filterBtns = document.querySelectorAll('.filter-btn');
            const projectCards = document.querySelectorAll('.portfolio-item');

            filterBtns.forEach(btn => {
                btn.addEventListener('click', () => {
                    // Remove active class from all buttons
                    filterBtns.forEach(b => b.classList.remove('active'));
                    // Add active class to clicked button
                    btn.classList.add('active');

                    const filter = btn.getAttribute('data-filter');

                    projectCards.forEach(card => {
                        // Reset animations
                        card.style.transition = 'none';
                        card.style.opacity = '0';
                        card.style.transform = 'scale(0.9)';
                        
                        if (filter === 'all' || card.getAttribute('data-category') === filter) {
                            card.classList.remove('hidden');
                            
                            // Trigger reflow
                            void card.offsetWidth;
                            
                            // Restore transitions and animate in
                            card.style.transition = 'transform 0.4s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.4s ease';
                            card.style.opacity = '1';
                            card.style.transform = 'scale(1)';
                        } else {
                            // First animate out
                            card.style.transition = 'transform 0.3s ease, opacity 0.3s ease';
                            card.style.opacity = '0';
                            card.style.transform = 'scale(0.9)';
                            
                            // Then hide completely from DOM flow after animation
                            setTimeout(() => {
                                if (!card.style.opacity || card.style.opacity === '0') {
                                    card.classList.add('hidden');
                                }
                            }, 300);
                        }
                    });
                });
            });
        });
    </script>

    <script>
    (function() {
        function initSlider() {
            const track = document.querySelector('.featured-slider-track');
            const slides = document.querySelectorAll('.featured-slide');
            const btnPrev = document.querySelector('.swiper-button-prev');
            const btnNext = document.querySelector('.swiper-button-next');
            const dotsContainer = document.querySelector('.swiper-pagination-custom');
            
            if (!slides || !slides.length || !track) {
                // Retry if DOM is still painting
                setTimeout(initSlider, 50);
                return;
            }
            
            let currentIndex = 0;
            let autoplayTimer = null;
            
            // Create pagination dots dynamically
            if (dotsContainer && slides.length > 1) {
                dotsContainer.innerHTML = '';
                slides.forEach((_, idx) => {
                    const dot = document.createElement('span');
                    dot.className = `swiper-pagination-bullet-custom ${idx === 0 ? 'active' : ''}`;
                    dot.addEventListener('click', (e) => {
                        e.preventDefault();
                        goToSlide(idx);
                        resetAutoplay();
                    });
                    dotsContainer.appendChild(dot);
                });
            }
            
            function goToSlide(index) {
                if (index < 0) index = slides.length - 1;
                if (index >= slides.length) index = 0;
                
                // Horizontal flex track translation
                const offset = -index * 100;
                track.style.transform = `translateX(${offset}%)`;
                
                // Toggle active flags
                slides.forEach((slide, idx) => {
                    if (idx === index) {
                        slide.classList.add('active');
                    } else {
                        slide.classList.remove('active');
                    }
                });
                
                // Update pagination dots
                if (dotsContainer) {
                    const dots = dotsContainer.querySelectorAll('.swiper-pagination-bullet-custom');
                    dots.forEach((dot, idx) => {
                        if (idx === index) {
                            dot.classList.add('active');
                        } else {
                            dot.classList.remove('active');
                        }
                    });
                }
                currentIndex = index;
            }
            
            function nextSlide() {
                goToSlide(currentIndex + 1);
            }
            
            function prevSlide() {
                goToSlide(currentIndex - 1);
            }
            
            if (btnPrev) {
                btnPrev.addEventListener('click', (e) => {
                    e.preventDefault();
                    prevSlide();
                    resetAutoplay();
                });
            }
            
            if (btnNext) {
                btnNext.addEventListener('click', (e) => {
                    e.preventDefault();
                    nextSlide();
                    resetAutoplay();
                });
            }
            
            function startAutoplay() {
                if (slides.length > 1) {
                    autoplayTimer = setInterval(nextSlide, 6000);
                }
            }
            
            function resetAutoplay() {
                if (autoplayTimer) {
                    clearInterval(autoplayTimer);
                    startAutoplay();
                }
            }
            
            goToSlide(0);
            startAutoplay();
        }
        
        // Execute immediately if DOM ready, otherwise wait for loading
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initSlider);
        } else {
            initSlider();
        }
    })();
</script>
<?php include __DIR__ . '/../templates/footer.php'; ?>