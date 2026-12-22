

    <style>
    /* ── CLEAN LIGHT FLOATING CARD FOOTER (ALIGNED WITH CAPSULE NAVBAR) ── */
    .gfx-clean-footer {
        background: transparent !important;
        color: #0b1f1e !important;
        padding: 36px 0 40px !important;
        margin: 0 !important;
        border: none !important;
    }
    .gfx-clean-footer::before,
    .gfx-clean-footer::after {
        display: none !important;
        content: none !important;
    }
    .gfx-footer-shell {
        width: 100%;
        max-width: 100%;
        background: #ffffff;
        border: 1px solid rgba(2, 68, 66, 0.1);
        border-radius: 30px;
        padding: clamp(28px, 4.5vw, 52px);
        box-shadow: 0 14px 38px rgba(2, 68, 66, 0.06);
        overflow: hidden;
    }
    .gfx-footer-news {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 24px;
        padding-bottom: 34px;
        margin-bottom: 38px;
        border-bottom: 1px solid rgba(2, 68, 66, 0.09);
    }
    .gfx-footer-news-copy {
        max-width: 480px;
    }
    .gfx-footer-eyebrow {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        padding: 5px 13px;
        border-radius: 999px;
        background: #edf7ea;
        color: #024442;
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 0.1em;
        text-transform: uppercase;
        margin-bottom: 10px;
    }
    .gfx-footer-news-copy h4 {
        font-size: clamp(1.35rem, 2.2vw, 1.75rem);
        font-weight: 800;
        letter-spacing: -0.025em;
        color: #0b1f1e;
        margin: 0 0 6px 0;
    }
    .gfx-footer-news-copy p {
        font-size: 0.92rem;
        color: #556b68;
        margin: 0;
        line-height: 1.55;
    }
    .gfx-footer-news-box {
        flex: 1 1 320px;
        width: 100%;
        min-width: 0;
        max-width: 480px;
    }
    .gfx-footer-input-wrap {
        display: flex;
        align-items: center;
        gap: 8px;
        width: 100%;
        max-width: 100%;
        background: #F4F7F5;
        border: 1px solid rgba(2, 68, 66, 0.14);
        border-radius: 999px;
        padding: 5px 5px 5px 16px;
        transition: border-color 0.2s ease, background-color 0.2s ease;
    }
    .gfx-footer-input-wrap:focus-within {
        border-color: #024442;
        background: #ffffff;
    }
    .gfx-footer-input-wrap i.fa-envelope {
        color: #6b827f;
        font-size: 14px;
    }
    .gfx-footer-input-wrap input {
        flex: 1;
        border: none;
        background: transparent;
        outline: none;
        font-size: 14px;
        color: #0b1f1e;
        padding: 8px 6px;
        min-width: 0;
    }
    .gfx-footer-submit {
        background: #024442;
        color: #ffffff;
        border: none;
        border-radius: 999px;
        padding: 10px 20px;
        font-size: 13.5px;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        gap: 7px;
        cursor: pointer;
        white-space: nowrap;
        transition: background-color 0.2s ease, transform 0.2s ease;
    }
    .gfx-footer-submit:hover {
        background: #035a57;
        transform: translateY(-1px);
    }
    .gfx-footer-submit i {
        color: #B6F763;
        font-size: 12px;
    }
    .gfx-footer-privacy {
        margin-top: 8px;
        padding-left: 14px;
        font-size: 12px;
        color: #7c918e;
    }
    .gfx-footer-grid {
        display: grid;
        grid-template-columns: 1.35fr 0.72fr 0.9fr 1fr;
        gap: 34px;
        padding-bottom: 36px;
        border-bottom: 1px solid rgba(2, 68, 66, 0.09);
    }
    .gfx-footer-brand img {
        height: 32px;
        width: auto;
        display: block;
        margin-bottom: 14px;
    }
    .gfx-footer-brand p {
        font-size: 0.92rem;
        line-height: 1.65;
        color: #556b68;
        margin: 0 0 18px 0;
        max-width: 340px;
    }
    .gfx-footer-socials {
        display: flex;
        align-items: center;
        gap: 8px;
    }
    .gfx-footer-socials a {
        width: 36px;
        height: 36px;
        border-radius: 50%;
        background: #F4F7F5;
        border: 1px solid rgba(2, 68, 66, 0.1);
        color: #024442 !important;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 14px;
        text-decoration: none;
        transition: background-color 0.2s ease, color 0.2s ease, transform 0.2s ease;
    }
    .gfx-footer-socials a:hover {
        background: #024442;
        color: #B6F763 !important;
        transform: translateY(-2px);
    }
    .gfx-footer-col h5 {
        font-size: 11.5px;
        font-weight: 700;
        letter-spacing: 0.12em;
        text-transform: uppercase;
        color: #024442;
        margin: 0 0 16px 0;
    }
    .gfx-footer-col ul {
        list-style: none;
        padding: 0;
        margin: 0;
        display: flex;
        flex-direction: column;
        gap: 10px;
    }
    .gfx-footer-col ul a {
        font-size: 14px;
        font-weight: 500;
        color: #465d5a !important;
        text-decoration: none;
        transition: color 0.2s ease, padding-left 0.2s ease;
        display: inline-block;
    }
    .gfx-footer-col ul a:hover {
        color: #024442 !important;
        padding-left: 4px;
    }
    .gfx-footer-contact-list {
        display: flex;
        flex-direction: column;
        gap: 10px;
    }
    .gfx-footer-contact-pill {
        display: inline-flex;
        align-items: center;
        gap: 10px;
        font-size: 13.5px;
        font-weight: 600;
        color: #024442 !important;
        text-decoration: none;
        padding: 8px 12px;
        border-radius: 12px;
        background: #F4F7F5;
        border: 1px solid rgba(2, 68, 66, 0.08);
        transition: background-color 0.2s ease, border-color 0.2s ease;
    }
    .gfx-footer-contact-pill:hover {
        background: #edf7ea;
        border-color: rgba(2, 68, 66, 0.2);
    }
    .gfx-footer-bottom {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 14px;
        padding-top: 22px;
        font-size: 13px;
        color: #6b827f;
    }
    .gfx-footer-bottom p {
        margin: 0;
    }
    .gfx-footer-legal {
        display: flex;
        align-items: center;
        gap: 18px;
    }
    .gfx-footer-legal a {
        color: #556b68 !important;
        text-decoration: none;
        font-weight: 500;
    }
    .gfx-footer-legal a:hover {
        color: #024442 !important;
    }
    @media (max-width: 991.98px) {
        .gfx-footer-grid {
            grid-template-columns: repeat(2, 1fr);
        }
    }
    @media (max-width: 575.98px) {
        .gfx-clean-footer {
            padding: 22px 0 28px !important;
        }
        .gfx-footer-grid {
            grid-template-columns: 1fr;
            gap: 22px;
            padding-bottom: 24px;
        }
        .gfx-footer-shell {
            border-radius: 18px;
            padding: 20px 16px;
        }
        .gfx-footer-news {
            flex-direction: column;
            align-items: stretch;
            gap: 14px;
            padding-bottom: 22px;
            margin-bottom: 22px;
        }
        .gfx-footer-news-copy h4 {
            font-size: 1.25rem;
        }
        .gfx-footer-news-copy p,
        .gfx-footer-brand p {
            font-size: 0.85rem;
        }
        .gfx-footer-brand img {
            height: 26px;
        }
        .gfx-footer-news-box {
            flex: 1 1 auto;
            max-width: 100%;
        }
        .gfx-footer-input-wrap {
            flex-direction: column;
            align-items: stretch;
            border-radius: 14px;
            padding: 8px;
            gap: 8px;
        }
        .gfx-footer-input-wrap i.fa-envelope {
            display: none;
        }
        .gfx-footer-input-wrap input {
            width: 100%;
            padding: 6px 8px;
            font-size: 13.5px;
        }
        .gfx-footer-submit {
            width: 100%;
            justify-content: center;
            padding: 10px 16px;
            font-size: 13px;
        }
        .gfx-footer-privacy {
            padding-left: 2px;
            font-size: 11.5px;
        }
        .gfx-footer-col ul a {
            font-size: 13px;
        }
        .gfx-footer-contact-pill {
            font-size: 12.5px;
            padding: 7px 10px;
        }
        .gfx-footer-bottom {
            padding-top: 16px;
            font-size: 12px;
        }
    }
    </style>

    <!-- Footer -->
    <footer class="gfx-clean-footer">
        <div class="container">
            <div class="gfx-footer-shell">
                <!-- Newsletter Row -->
                <div class="gfx-footer-news">
                    <div class="gfx-footer-news-copy">
                        <span class="gfx-footer-eyebrow"><i class="fas fa-paper-plane"></i> Newsletter</span>
                        <h4>Subscribe to Graphicafix</h4>
                        <p>Get insider branding tips, latest project releases, and exclusive design insights straight to your inbox.</p>
                    </div>
                    <div class="gfx-footer-news-box">
                        <form id="footerSubscribeForm" class="footer-newsletter-form" onsubmit="handleFooterSubscribe(event)">
                            <div style="position:absolute;left:-9999px;top:-9999px;width:1px;height:1px;overflow:hidden;opacity:0;pointer-events:none;" aria-hidden="true" tabindex="-1">
                                <input type="text" name="_hp_website_title" value="" autocomplete="off" tabindex="-1">
                            </div>
                            <div class="gfx-footer-input-wrap">
                                <i class="fas fa-envelope"></i>
                                <input type="email" name="email" id="footerSubEmail" placeholder="Enter your email address..." required autocomplete="email">
                                <button type="submit" id="footerSubBtn" class="gfx-footer-submit">
                                    <span>Subscribe</span> <i class="fas fa-arrow-right"></i>
                                </button>
                            </div>
                            <div id="footerSubMsg" class="footer-newsletter-msg"></div>
                        </form>
                        <div class="gfx-footer-privacy">
                            <i class="fas fa-shield-alt"></i> 100% Secure. We respect your privacy.
                        </div>
                    </div>
                </div>

                <!-- Main Grid -->
                <div class="gfx-footer-grid">
                    <!-- Brand -->
                    <div class="gfx-footer-brand">
                        <img src="<?= BASE_URL ?>assets/images/logo-secondary.png" alt="Graphicafix digital solutions agency logo">
                        <p>Your end-to-end digital solutions partner. We combine creative design, custom software development, digital marketing, and AI automation to help ambitious businesses build, operate, and grow.</p>
                        <div class="gfx-footer-socials">
                            <a href="https://facebook.com/graphicafix" target="_blank" rel="noopener noreferrer" aria-label="Facebook"><i class="fab fa-facebook-f"></i></a>
                            <a href="https://instagram.com/graphicafix" target="_blank" rel="noopener noreferrer" aria-label="Instagram"><i class="fab fa-instagram"></i></a>
                            <a href="https://youtube.com/@graphicafix" target="_blank" rel="noopener noreferrer" aria-label="YouTube"><i class="fab fa-youtube"></i></a>
                            <a href="https://linkedin.com/company/graphicafix" target="_blank" rel="noopener noreferrer" aria-label="LinkedIn"><i class="fab fa-linkedin-in"></i></a>
                        </div>
                    </div>

                    <!-- Quick Links -->
                    <div class="gfx-footer-col">
                        <h5>Quick Links</h5>
                        <ul>
                            <li><a href="<?= BASE_URL ?>">Home</a></li>
                            <li><a href="<?= BASE_URL ?>services">Services</a></li>
                            <li><a href="<?= BASE_URL ?>portfolio">Portfolio</a></li>
                            <li><a href="<?= BASE_URL ?>blogs">Blogs</a></li>
                            <li><a href="<?= BASE_URL ?>about">About</a></li>
                            <li><a href="<?= BASE_URL ?>contact">Contact Us</a></li>
                        </ul>
                    </div>

                    <!-- Services -->
                    <div class="gfx-footer-col">
                        <h5>Our Services</h5>
                        <ul>
                            <li><a href="<?= BASE_URL ?>services#branding-creative-design">Branding &amp; Creative Design</a></li>
                            <li><a href="<?= BASE_URL ?>services#website-design-development">Website Design &amp; Development</a></li>
                            <li><a href="<?= BASE_URL ?>services#custom-software-saas">Custom Software &amp; SaaS</a></li>
                            <li><a href="<?= BASE_URL ?>services#digital-marketing-growth">Digital Marketing &amp; Growth</a></li>
                            <li><a href="<?= BASE_URL ?>services#ai-business-automation">AI &amp; Business Automation</a></li>
                        </ul>
                    </div>

                    <!-- Contact -->
                    <div class="gfx-footer-col">
                        <h5>Get In Touch</h5>
                        <div class="gfx-footer-contact-list">
                            <a href="mailto:contact@graphicafix.com" class="gfx-footer-contact-pill">
                                <i class="fas fa-envelope"></i>
                                <span>contact@graphicafix.com</span>
                            </a>
                            <a href="https://wa.me/923454568986" target="_blank" rel="noopener noreferrer" class="gfx-footer-contact-pill">
                                <img src="https://flagcdn.com/w20/pk.png" width="18" height="13" alt="PK Flag" style="border-radius:2px;object-fit:cover;">
                                <span>+92 345 4568986</span>
                            </a>
                            <a href="https://wa.me/447903442499" target="_blank" rel="noopener noreferrer" class="gfx-footer-contact-pill">
                                <img src="https://flagcdn.com/w20/gb.png" width="18" height="13" alt="UK Flag" style="border-radius:2px;object-fit:cover;">
                                <span>+44 7903 442499</span>
                            </a>
                        </div>
                    </div>
                </div>

                <!-- Bottom Copyright -->
                <div class="gfx-footer-bottom">
                    <p>© <?= date('Y') ?> Graphicafix. Crafted with creativity and dedication.</p>
                    <div class="gfx-footer-legal">
                        <a href="<?= BASE_URL ?>privacy-policy">Privacy Policy</a>
                        <a href="<?= BASE_URL ?>terms">Terms of Service</a>
                        <a href="<?= BASE_URL ?>sitemap.xml">Sitemap</a>
                    </div>
                </div>
            </div>
        </div>
    </footer>

    

    <!-- Scripts -->
    <script src="<?= BASE_URL ?>assets/js/scripts.js"></script>
    <script src="<?= BASE_URL ?>assets/js/bootstrap.bundle.js"></script>
    <script src="<?= BASE_URL ?>assets/js/form-validator.js"></script>

    <!-- Animation -->
    <link href="https://unpkg.com/aos@2.3.1/dist/aos.css" rel="stylesheet">
    <script src="https://unpkg.com/aos@2.3.1/dist/aos.js"></script>
    <script>AOS.init({ duration: 600, once: true });</script>

    <!--MENU -->
    <script>
       






// Mobile Menu Controller
(function() {
    const mobileToggle = document.getElementById('mobileToggle');
    const mobileMenu = document.getElementById('mobileMenu');
    const mobileBackdrop = document.getElementById('mobileBackdrop');

    if (!mobileToggle || !mobileMenu) return;

    function openMobileMenu() {
        mobileToggle.classList.add('active');
        mobileToggle.setAttribute('aria-expanded', 'true');
        mobileMenu.classList.add('active');
        mobileMenu.setAttribute('aria-hidden', 'false');
        if (mobileBackdrop) mobileBackdrop.classList.add('active');
        document.body.classList.add('mobile-nav-locked');
    }

    function closeMobileMenu() {
        mobileToggle.classList.remove('active');
        mobileToggle.setAttribute('aria-expanded', 'false');
        mobileMenu.classList.remove('active');
        mobileMenu.setAttribute('aria-hidden', 'true');
        if (mobileBackdrop) mobileBackdrop.classList.remove('active');
        document.body.classList.remove('mobile-nav-locked');
    }

    function toggleMobileMenu() {
        if (mobileMenu.classList.contains('active')) {
            closeMobileMenu();
        } else {
            openMobileMenu();
        }
    }

    mobileToggle.addEventListener('click', (e) => {
        e.stopPropagation();
        toggleMobileMenu();
    });

    if (mobileBackdrop) {
        mobileBackdrop.addEventListener('click', closeMobileMenu);
    }

    // Close when clicking outside of modern-navbar
    document.addEventListener('click', (e) => {
        if (!e.target.closest('.modern-navbar')) {
            closeMobileMenu();
        }
    });

    // Close on any mobile nav link or modal trigger click
    mobileMenu.querySelectorAll('a').forEach(link => {
        link.addEventListener('click', () => {
            closeMobileMenu();
        });
    });

    // Close on Escape key press
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && mobileMenu.classList.contains('active')) {
            closeMobileMenu();
        }
    });

    // Close when resizing to desktop viewport
    window.addEventListener('resize', () => {
        if (window.innerWidth >= 992 && mobileMenu.classList.contains('active')) {
            closeMobileMenu();
        }
    });
})();

// Navbar Scroll Effect
window.addEventListener('scroll', () => {
    const navbar = document.querySelector('.modern-navbar');
    if (navbar) {
        if (window.scrollY > 40) {
            navbar.classList.add('scrolled');
        } else {
            navbar.classList.remove('scrolled');
        }
    }
});
    </script>

<script>

    // Typing Animation
const words = ['Innovation', 'Creativity', 'Excellence', 'Quality', 'Design', 'Passion'];
let wordIndex = 0;
let charIndex = 0;
let isDeleting = false;
const typingElement = document.getElementById('changing-word');
const typingSpeed = 120;
const deletingSpeed = 80;
const pauseTime = 2000;

function type() {
    const currentWord = words[wordIndex];
    
    if (isDeleting) {
        typingElement.textContent = currentWord.substring(0, charIndex - 1);
        charIndex--;
    } else {
        typingElement.textContent = currentWord.substring(0, charIndex + 1);
        charIndex++;
    }
    
    if (!isDeleting && charIndex === currentWord.length) {
        isDeleting = true;
        setTimeout(type, pauseTime);
    } else if (isDeleting && charIndex === 0) {
        isDeleting = false;
        wordIndex = (wordIndex + 1) % words.length;
        setTimeout(type, 500);
    } else {
        setTimeout(type, isDeleting ? deletingSpeed : typingSpeed);
    }
}

// Start typing animation
document.addEventListener('DOMContentLoaded', () => {
    if (typingElement) {
        type();
    }
    animateCounters();
});

// Counter Animation
function animateCounters() {
    const counters = document.querySelectorAll('.stat-number');
    
    counters.forEach(counter => {
        const target = parseInt(counter.getAttribute('data-count'));
        const duration = 2000;
        const increment = target / (duration / 16);
        let current = 0;
        
        const updateCounter = () => {
            current += increment;
            if (current < target) {
                counter.textContent = Math.ceil(current) + (target > 10 ? '+' : '');
                requestAnimationFrame(updateCounter);
            } else {
                counter.textContent = target + (target > 10 ? '+' : '');
            }
        };
        
        // Start animation when element is in view
        const observer = new IntersectionObserver((entries) => {
            entries.forEach(entry => {
                if (entry.isIntersecting) {
                    updateCounter();
                    observer.unobserve(entry.target);
                }
            });
        });
        
        observer.observe(counter);
    });
}

// Footer Newsletter AJAX Subscription
function handleFooterSubscribe(e) {
    e.preventDefault();
    const form = document.getElementById('footerSubscribeForm');
    if (!form) return;

    if (window.GfxValidator && !window.GfxValidator.validateForm(form)) {
        return;
    }

    const emailInput = document.getElementById('footerSubEmail');
    const btn = document.getElementById('footerSubBtn');
    const msg = document.getElementById('footerSubMsg');
    const email = emailInput ? emailInput.value.trim() : '';

    if (!email) return;

    const originalBtnHtml = btn.innerHTML;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Subscribing...';
    btn.disabled = true;

    const formData = new FormData(form);
    if (!formData.has('email')) {
        formData.append('email', email);
    }

    fetch('<?= BASE_URL ?>api/subscribe_handler.php', {
        method: 'POST',
        body: formData
    })
    .then(r => r.json())
    .then(data => {
        msg.style.display = 'block';
        if (data.success) {
            msg.className = 'footer-newsletter-msg success';
            msg.innerHTML = '<i class="fas fa-check-circle"></i> ' + data.message;
            emailInput.value = '';
            if (window.GfxValidator) { window.GfxValidator.clearErrors(form); }
            localStorage.setItem('gfx_newsletter_handled', 'true');
        } else {
            msg.className = 'footer-newsletter-msg error';
            msg.innerHTML = '<i class="fas fa-exclamation-circle"></i> ' + data.message;
        }
    })
    .catch(() => {
        msg.style.display = 'block';
        msg.className = 'footer-newsletter-msg error';
        msg.innerHTML = '<i class="fas fa-exclamation-circle"></i> Connection error. Please try again.';
    })
    .finally(() => {
        btn.innerHTML = originalBtnHtml;
        btn.disabled = false;
        setTimeout(() => {
            if (msg && msg.classList.contains('success')) {
                msg.style.display = 'none';
            }
        }, 6000);
    });
}
</script>

</body>
</html>