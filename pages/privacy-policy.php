<?php 
require_once __DIR__ . '/../core/config.php';

$page_title = "Privacy Policy | Graphicafix";
$meta_description = "Read Graphicafix's Privacy Policy to understand how we collect, use, protect, and manage personal information submitted through our website.";
$meta_keywords = "Privacy policy, data protection, personal information policy, Graphicafix legal";
$canonical_url = "https://graphicafix.com/privacy-policy";

include __DIR__ . '/../templates/header.php'; ?>

<main class="policy-page">
    <section class="gfx-page-hero gfx-page-hero--centered gfx-page-hero--compact">
        <div class="container gfx-page-hero__inner">
            <div class="gfx-eyebrow"><span class="gfx-eyebrow__dot"></span> Legal &amp; Compliance</div>
            <h1 class="gfx-page-hero__title">Privacy <span>Policy</span></h1>
            <p class="gfx-page-hero__sub">Your privacy matters. Learn how Graphicafix collects, uses, and protects your data.</p>
        </div>
    </section>

    <section class="gfx-section gfx-section--alt">
        <div class="container">
            <div class="gfx-prose-card">
                <article class="gfx-prose-section">
                    <h2>Information We Collect</h2>
                    <p>We collect information when you interact with our website:</p>
                    <ul>
                        <li>Personal details like name, email, phone, and project info.</li>
                        <li>Non-personal details such as browser type, IP address, and page visits.</li>
                    </ul>
                </article>

                <article class="gfx-prose-section">
                    <h2>How We Use Your Information</h2>
                    <p>Your data helps us improve our services, communicate with you, and provide better user experience.</p>
                    <ul>
                        <li>Respond to inquiries and provide support.</li>
                        <li>Send occasional updates (only if opted in).</li>
                        <li>Analyze site usage to improve features and content.</li>
                    </ul>
                </article>

                <article class="gfx-prose-section">
                    <h2>Cookies</h2>
                    <p>We use cookies to enhance browsing experience. You can disable cookies, but some features may not work properly.</p>
                </article>

                <article class="gfx-prose-section">
                    <h2>Data Security</h2>
                    <p>We implement industry-standard measures to protect your data. However, no system is completely secure online.</p>
                </article>

                <article class="gfx-prose-section">
                    <h2>Third-Party Links</h2>
                    <p>Links to external sites are not under our control. Please review their privacy policies separately.</p>
                </article>

                <article class="gfx-prose-section">
                    <h2>Changes to This Policy</h2>
                    <p>We may update this policy occasionally. The latest version will always appear here.</p>
                    <p style="font-size: 0.84rem; color: var(--gfx-muted-light); text-align: right; margin: 16px 0 0;">Last updated: February 28, 2026</p>
                </article>
            </div>
        </div>
    </section>
</main>

<?php include __DIR__ . '/../templates/footer.php'; ?>