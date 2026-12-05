<?php 
require_once __DIR__ . '/../core/config.php';

$page_title = "Terms of Service | Graphicafix";
$meta_description = "Review Graphicafix's Terms of Service, including website usage conditions, service agreements, project responsibilities, and applicable policies.";
$meta_keywords = "Terms of service, website terms, service agreements, project responsibilities, Graphicafix terms";
$canonical_url = "https://graphicafix.com/terms";

include __DIR__ . '/../templates/header.php'; ?>

<main class="terms-page">
    <section class="gfx-page-hero gfx-page-hero--centered gfx-page-hero--compact">
        <div class="container gfx-page-hero__inner">
            <div class="gfx-eyebrow"><span class="gfx-eyebrow__dot"></span> Legal &amp; Agreements</div>
            <h1 class="gfx-page-hero__title">Terms &amp; <span>Conditions</span></h1>
            <p class="gfx-page-hero__sub">Please read these terms carefully before using Graphicafix services.</p>
        </div>
    </section>

    <section class="gfx-section gfx-section--alt">
        <div class="container">
            <div class="gfx-prose-card">
                <article class="gfx-prose-section">
                    <h2>Acceptance of Terms</h2>
                    <p>By accessing our website, you agree to comply with these terms. If you do not agree, please do not use our services.</p>
                </article>

                <article class="gfx-prose-section">
                    <h2>Use of Services</h2>
                    <ul>
                        <li>All content is provided for informational purposes only.</li>
                        <li>Unauthorized use of our materials is prohibited.</li>
                        <li>You must not misuse our website in any way.</li>
                    </ul>
                </article>

                <article class="gfx-prose-section">
                    <h2>Intellectual Property</h2>
                    <p>All designs, logos, content, and branding created by Graphicafix are the intellectual property of Graphicafix unless otherwise stated.</p>
                </article>

                <article class="gfx-prose-section">
                    <h2>Payment &amp; Refunds</h2>
                    <p>Payments for services are due as per invoices. Refunds are provided under specific conditions as described in project agreements.</p>
                </article>

                <article class="gfx-prose-section">
                    <h2>Limitation of Liability</h2>
                    <p>Graphicafix is not liable for indirect, incidental, or consequential damages arising from the use of our services or website.</p>
                </article>

                <article class="gfx-prose-section">
                    <h2>Changes to Terms</h2>
                    <p>We may update these terms from time to time. The latest version will always appear here.</p>
                    <p style="font-size: 0.84rem; color: var(--gfx-muted-light); text-align: right; margin: 16px 0 0;">Last updated: February 28, 2026</p>
                </article>
            </div>
        </div>
    </section>
</main>

<?php include __DIR__ . '/../templates/footer.php'; ?>
