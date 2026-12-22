<?php
    require_once __DIR__ . '/../core/config.php';

// Check if user is logged in
$isLoggedIn = isset($_SESSION['user_id']); 

include(__DIR__ . '/../visitor_counter.php');

// Check if any courses are currently active/published
$has_active_courses = false;
if (isset($conn) && $conn instanceof mysqli) {
    $active_courses_check = $conn->query("SELECT id FROM courses WHERE is_published = 1 LIMIT 1");
    if ($active_courses_check && $active_courses_check->num_rows > 0) {
        $has_active_courses = true;
    }
}
?>
<!DOCTYPE html>

<html>

<head>
    <!-- Google tag (gtag.js) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=G-TZM2VBHLHQ"></script>
    <script>
      window.dataLayer = window.dataLayer || [];
      function gtag(){dataLayer.push(arguments);}
      gtag('js', new Date());
    
      gtag('config', 'G-TZM2VBHLHQ');
    </script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, shrink-to-fit=no">
    <?php
    // ── Dynamic SEO & Metadata Determination ────────────────────────────────
    $script_file = basename($_SERVER['PHP_SELF'], '.php');
    $detected_page = ($script_file === 'index') ? 'home' : $script_file;

    // Fallbacks per page
    $seo_defaults = [
        'home' => [
            'title'       => 'Graphicafix | Digital Solutions & Services Agency',
            'description' => 'Graphicafix delivers end-to-end digital solutions, including branding, web and software development, digital marketing, AI automation, and creative design.',
            'keywords'    => 'Digital services agency, digital solutions agency, software development company, web design and development, branding and graphic design, AI automation services, digital marketing agency',
            'canonical'   => 'https://graphicafix.com/'
        ],
        'services' => [
            'title'       => 'Digital Services | Web, Software, Marketing & AI – Graphicafix',
            'description' => 'Explore Graphicafix\'s complete digital services, including branding, graphic design, web development, custom software, digital marketing, and AI automation.',
            'keywords'    => 'Digital services, website development company, web design services, custom software development, digital marketing services, AI automation services, business automation, mobile app development, website maintenance services',
            'canonical'   => 'https://graphicafix.com/services'
        ],
        'portfolio' => [
            'title'       => 'Our Work & Projects | Graphicafix Portfolio',
            'description' => 'Explore Graphicafix\'s portfolio of branding, website development, graphic design, and digital projects delivered for businesses and organizations.',
            'keywords'    => 'Digital agency portfolio, branding portfolio, website development portfolio, case studies, graphic design projects, digital solutions showcase',
            'canonical'   => 'https://graphicafix.com/portfolio'
        ],
        'about' => [
            'title'       => 'About Graphicafix | Your Digital Solutions Partner',
            'description' => 'Discover Graphicafix, a full-service digital solutions agency combining creative design, technology, marketing, and automation to help businesses grow.',
            'keywords'    => 'Digital solutions company, full-service digital agency, technology agency, AI automation, branding agency, Graphicafix about',
            'canonical'   => 'https://graphicafix.com/about'
        ],
        'contact' => [
            'title'       => 'Contact Graphicafix | Discuss Your Digital Project',
            'description' => 'Have a project in mind? Contact Graphicafix for branding, website development, software solutions, digital marketing, and AI automation services.',
            'keywords'    => 'Contact digital agency, discuss digital project, hire digital solutions agency, software development enquiry, web development quote',
            'canonical'   => 'https://graphicafix.com/contact'
        ],
        'career' => [
            'title'       => 'Careers at Graphicafix | Join Our Team',
            'description' => 'Explore career opportunities at Graphicafix. Join our creative and technology team and contribute to branding, software, web development, and digital projects.',
            'keywords'    => 'Digital agency careers, tech jobs, software developer jobs, UI UX designer jobs, graphic design vacancies, join Graphicafix',
            'canonical'   => 'https://graphicafix.com/career'
        ],
        'courses' => [
            'title'       => 'Professional IT & Digital Skills Courses | Graphicafix',
            'description' => 'Explore professional courses at Graphicafix in programming, Python, artificial intelligence, and digital skills. Build practical skills for your career.',
            'keywords'    => 'IT courses, programming courses, Python courses, artificial intelligence training, digital skills courses, tech education',
            'canonical'   => 'https://graphicafix.com/courses'
        ],
        'privacy-policy' => [
            'title'       => 'Privacy Policy | Graphicafix',
            'description' => 'Read Graphicafix\'s Privacy Policy to understand how we collect, use, protect, and manage personal information submitted through our website.',
            'keywords'    => 'Privacy policy, data protection, personal information policy, Graphicafix legal',
            'canonical'   => 'https://graphicafix.com/privacy-policy'
        ],
        'terms' => [
            'title'       => 'Terms of Service | Graphicafix',
            'description' => 'Review Graphicafix\'s Terms of Service, including website usage conditions, service agreements, project responsibilities, and applicable policies.',
            'keywords'    => 'Terms of service, website terms, service agreements, project responsibilities, Graphicafix terms',
            'canonical'   => 'https://graphicafix.com/terms'
        ],
        'project_details' => [
            'title'       => 'Case Study & Project Details | Graphicafix',
            'description' => 'Explore detailed case studies and digital project deliverables by Graphicafix, spanning branding, custom software, and website development.',
            'keywords'    => 'Client case study, digital solutions project, branding portfolio, software development showcase',
            'canonical'   => 'https://graphicafix.com/portfolio'
        ],
        'onboard' => [
            'title'       => 'Startup & Brand Launch Package | Quick Onboarding – Graphicafix',
            'description' => 'Launch or rebrand your startup faster with Graphicafix\'s all-in-one package: Branding/Rebranding, General Website, Social Media Launch Kit, and SEO & 30-Day Support.',
            'keywords'    => 'startup package, branding and website package, rebranding package, startup launch bundle, client onboarding, Graphicafix',
            'canonical'   => 'https://graphicafix.com/onboard'
        ],
        'blogs' => [
            'title'       => 'Blog & Insights | Design, Web, Software & AI – Graphicafix',
            'description' => 'Read articles, guides, and insights from Graphicafix on branding, UI/UX, web development, custom software, digital marketing, and AI automation.',
            'keywords'    => 'Graphicafix blog, branding tips, web development insights, digital marketing articles, UI UX design blog, AI automation guides',
            'canonical'   => 'https://graphicafix.com/blogs'
        ],
        'blog_post' => [
            'title'       => 'Article | Graphicafix Blog',
            'description' => 'Read the latest insights and practical guides from Graphicafix.',
            'keywords'    => 'Graphicafix blog, digital agency insights, branding, web design, software development',
            'canonical'   => 'https://graphicafix.com/blogs'
        ]
    ];

    $cur_def = $seo_defaults[$detected_page] ?? [
        'title'       => ucfirst($detected_page) . ' | Graphicafix | Digital Solutions & Services Agency',
        'description' => 'Graphicafix delivers end-to-end digital solutions, including branding, web and software development, digital marketing, AI automation, and creative design.',
        'keywords'    => 'Digital services agency, digital solutions, software development, web design, AI automation, branding',
        'canonical'   => 'https://graphicafix.com/' . ($detected_page !== 'home' ? $detected_page : '')
    ];

    $resolved_title = !empty($page_title) ? $page_title : $cur_def['title'];
    $resolved_desc  = !empty($meta_description) ? $meta_description : (!empty($page_desc) ? $page_desc : $cur_def['description']);
    $resolved_keys  = !empty($meta_keywords) ? $meta_keywords : $cur_def['keywords'];
    $resolved_canon = !empty($canonical_url) ? $canonical_url : $cur_def['canonical'];

    // Robots meta determination
    $request_uri_str = $_SERVER['REQUEST_URI'] ?? '';
    $is_noindex = (
        strpos($request_uri_str, 'admin') !== false ||
        strpos($request_uri_str, 'portal') !== false ||
        strpos($request_uri_str, 'login') !== false ||
        strpos($request_uri_str, 'reset_password') !== false ||
        strpos($request_uri_str, 'forgot_password') !== false ||
        strpos($request_uri_str, 'download_form') !== false ||
        strpos($request_uri_str, '404') !== false ||
        strpos($request_uri_str, '403') !== false
    );
    $resolved_robots = !empty($robots_meta) ? $robots_meta : ($is_noindex ? 'noindex, nofollow' : 'index, follow, max-image-preview:large');

    // Social sharing meta
    $resolved_og_title = !empty($og_title) ? $og_title : $resolved_title;
    $resolved_og_desc  = !empty($og_description) ? $og_description : $resolved_desc;
    $resolved_og_image = !empty($og_image) ? $og_image : 'https://graphicafix.com/assets/images/social-preview.jpg';
    $resolved_og_url   = !empty($og_url) ? $og_url : $resolved_canon;
    $resolved_og_type  = !empty($og_type) ? $og_type : 'website';

    $resolved_tw_title = !empty($twitter_title) ? $twitter_title : $resolved_og_title;
    $resolved_tw_desc  = !empty($twitter_description) ? $twitter_description : $resolved_og_desc;
    $resolved_tw_image = !empty($twitter_image) ? $twitter_image : $resolved_og_image;
    ?>
    <title><?= htmlspecialchars($resolved_title) ?></title>

    <!-- SEO Meta Tags -->
    <meta name="description" content="<?= htmlspecialchars($resolved_desc) ?>">
    <meta name="keywords" content="<?= htmlspecialchars($resolved_keys) ?>">
    <meta name="author" content="Graphicafix">
    <meta name="robots" content="<?= htmlspecialchars($resolved_robots) ?>">
    <link rel="canonical" href="<?= htmlspecialchars($resolved_canon) ?>">

    <!-- Open Graph (Facebook, LinkedIn, etc.) -->
    <meta property="og:site_name" content="Graphicafix">
    <meta property="og:type" content="<?= htmlspecialchars($resolved_og_type) ?>">
    <meta property="og:title" content="<?= htmlspecialchars($resolved_og_title) ?>">
    <meta property="og:description" content="<?= htmlspecialchars($resolved_og_desc) ?>">
    <meta property="og:url" content="<?= htmlspecialchars($resolved_og_url) ?>">
    <meta property="og:image" content="<?= htmlspecialchars($resolved_og_image) ?>">
    <meta property="og:locale" content="en_US">
    <?php if ($resolved_og_type === 'article' && !empty($article_meta) && is_array($article_meta)): ?>
        <?php if (!empty($article_meta['published_time'])): ?>
        <meta property="article:published_time" content="<?= htmlspecialchars($article_meta['published_time']) ?>">
        <?php endif; ?>
        <?php if (!empty($article_meta['modified_time'])): ?>
        <meta property="article:modified_time" content="<?= htmlspecialchars($article_meta['modified_time']) ?>">
        <?php endif; ?>
        <?php if (!empty($article_meta['section'])): ?>
        <meta property="article:section" content="<?= htmlspecialchars($article_meta['section']) ?>">
        <?php endif; ?>
        <?php if (!empty($article_meta['author'])): ?>
        <meta property="article:author" content="<?= htmlspecialchars($article_meta['author']) ?>">
        <?php endif; ?>
        <?php if (!empty($article_meta['tags']) && is_array($article_meta['tags'])): ?>
            <?php foreach ($article_meta['tags'] as $og_tag): ?>
            <meta property="article:tag" content="<?= htmlspecialchars($og_tag) ?>">
            <?php endforeach; ?>
        <?php endif; ?>
    <?php endif; ?>

    <!-- Twitter / X Meta Tags -->
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:site" content="@graphicafix">
    <meta name="twitter:title" content="<?= htmlspecialchars($resolved_tw_title) ?>">
    <meta name="twitter:description" content="<?= htmlspecialchars($resolved_tw_desc) ?>">
    <meta name="twitter:image" content="<?= htmlspecialchars($resolved_tw_image) ?>">

    <!-- Theme & Mobile / PWA Settings -->
    <meta name="theme-color" content="#024442">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="Graphicafix">
    <link rel="manifest" href="<?= BASE_URL ?>manifest.json">
    <link rel="apple-touch-icon" sizes="180x180" href="<?= BASE_URL ?>assets/images/pwa/apple-touch-icon-180.png">
    <script defer src="<?= BASE_URL ?>assets/js/pwa-install.js?v=1"></script>

    <!-- Structured Data (Schema.org JSON-LD) -->
    <script type="application/ld+json">
    {
      "@context": "https://schema.org",
      "@graph": [
        {
          "@type": "Organization",
          "@id": "https://graphicafix.com/#organization",
          "name": "Graphicafix",
          "url": "https://graphicafix.com/",
          "logo": {
            "@type": "ImageObject",
            "url": "https://graphicafix.com/assets/images/logo.png"
          },
          "email": "contact@graphicafix.com",
          "description": "A full-service digital solutions agency providing branding, creative design, web development, custom software, digital marketing, and AI automation.",
          "sameAs": [
            "https://facebook.com/graphicafix",
            "https://instagram.com/graphicafix",
            "https://linkedin.com/company/graphicafix",
            "https://youtube.com/@graphicafix"
          ],
          "contactPoint": [
            {
              "@type": "ContactPoint",
              "telephone": "+92-345-4568986",
              "contactType": "customer service",
              "areaServed": ["PK", "GB", "US", "AE"],
              "availableLanguage": ["English", "Urdu"]
            },
            {
              "@type": "ContactPoint",
              "telephone": "+44-7903-442499",
              "contactType": "customer service",
              "areaServed": "GB",
              "availableLanguage": ["English"]
            }
          ]
        },
        <?php if ($detected_page === 'home'): ?>
        {
          "@type": "WebSite",
          "@id": "https://graphicafix.com/#website",
          "url": "https://graphicafix.com/",
          "name": "Graphicafix",
          "publisher": {
            "@id": "https://graphicafix.com/#organization"
          },
          "potentialAction": {
            "@type": "SearchAction",
            "target": "https://graphicafix.com/portfolio?search={search_term_string}",
            "query-input": "required name=search_term_string"
          }
        },
        {
          "@type": "ProfessionalService",
          "@id": "https://graphicafix.com/#service",
          "name": "Graphicafix - Digital Solutions Agency",
          "url": "https://graphicafix.com/",
          "image": "https://graphicafix.com/assets/images/social-preview.jpg",
          "priceRange": "$$",
          "email": "contact@graphicafix.com",
          "telephone": "+923454568986",
          "description": "End-to-end digital solutions, including branding, website design, custom software development, SaaS, digital marketing, and AI automation.",
          "areaServed": ["Pakistan", "United Kingdom", "United States", "Global"],
          "openingHours": "Mo-Fr 09:00-18:00"
        }
        <?php elseif (!empty($custom_breadcrumb_json)): ?>
        <?= $custom_breadcrumb_json ?>
        <?php else: ?>
        {
          "@type": "BreadcrumbList",
          "@id": "<?= htmlspecialchars($resolved_canon) ?>#breadcrumb",
          "itemListElement": [
            {
              "@type": "ListItem",
              "position": 1,
              "name": "Home",
              "item": "https://graphicafix.com/"
            },
            {
              "@type": "ListItem",
              "position": 2,
              "name": "<?= htmlspecialchars($resolved_title) ?>",
              "item": "<?= htmlspecialchars($resolved_canon) ?>"
            }
          ]
        }
        <?php endif; ?>
        <?php if (!empty($extra_schema_json)): ?>
        , <?= $extra_schema_json ?>
        <?php endif; ?>
      ]
    }
    </script>


    <!-- Linked Files -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css" referrerpolicy="no-referrer" />    
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/bootstrap.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/design-system.css?v=<?= filemtime(__DIR__ . '/../assets/css/design-system.css') ?>">
    <link rel="icon" type="image/png" href="<?= BASE_URL ?>assets/images/icon.png">
    <!-- iPhone / iPad home screen icon -->
    <link rel="apple-touch-icon" href="<?= BASE_URL ?>assets/images/icon2.png">

    <!-- Swiper CSS & JS -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/swiper@11/swiper-bundle.min.css">
    <script src="https://cdn.jsdelivr.net/npm/swiper@11/swiper-bundle.min.js"></script>
    <!-- Active Nav Link Detection -->
    <script>
      document.addEventListener("DOMContentLoaded", function () {
        const currentPath = window.location.pathname.replace(/\/+$/, "");
        const currentFile = currentPath.split("/").pop().replace(/\.php$/, "") || "home";

        const allNavLinks = document.querySelectorAll(".gfx-capsule-link, .gfx-menu-list a");
        allNavLinks.forEach(link => {
            const href = link.getAttribute("href");
            if (!href || href === "#") return;
            try {
                const url = new URL(href, window.location.origin);
                const linkPath = url.pathname.replace(/\/+$/, "");
                const linkFile = linkPath.split("/").pop().replace(/\.php$/, "") || "home";

                const isHomeCurrent = (currentFile === "home" || currentFile === "graphicafix" || currentFile === "index" || currentPath === "" || currentPath === "/graphicafix");
                const isHomeLink = (linkFile === "home" || linkFile === "graphicafix" || linkFile === "index" || linkPath === "" || linkPath === "/graphicafix");
                const isBlogCurrent = /(?:^|\/)(?:blog|blogs|blog_post)(?:\/|$)/i.test(currentPath);
                const isBlogLink = (linkFile === "blogs" || linkFile === "blog");

                if ((isHomeCurrent && isHomeLink) || (isBlogCurrent && isBlogLink) || (currentFile && currentFile === linkFile)) {
                    link.classList.add("active");
                } else {
                    link.classList.remove("active");
                }
            } catch (e) {
                // Ignore parsing errors for custom protocols
            }
        });
      });
    </script>
    
    <!-- Meta Pixel Code -->
<script>
!function(f,b,e,v,n,t,s)
{if(f.fbq)return;n=f.fbq=function(){n.callMethod?
n.callMethod.apply(n,arguments):n.queue.push(arguments)};
if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';
n.queue=[];t=b.createElement(e);t.async=!0;
t.src=v;s=b.getElementsByTagName(e)[0];
s.parentNode.insertBefore(t,s)}(window, document,'script',
'https://connect.facebook.net/en_US/fbevents.js');
fbq('init', '798320433152391');
fbq('track', 'PageView');
</script>
<noscript><img height="1" width="1" style="display:none"
src="https://www.facebook.com/tr?id=798320433152391&ev=PageView&noscript=1"
/></noscript>
<!-- End Meta Pixel Code -->


    <style>
    /* Force Font Awesome to render */
    .fas, .fa, .fab {
        display: inline-block;
        font-style: normal;
        font-variant: normal;
        text-rendering: auto;
        -webkit-font-smoothing: antialiased;
    }

    /* ── FLOATING CAPSULE NAVBAR & FROSTED OVERLAY MENU (ISOLATED FROM LEGACY CSS) ── */
    .gfx-capsule-nav {
        position: fixed;
        top: 14px;
        left: 0;
        right: 0;
        z-index: 1030;
        background: transparent !important;
        border: none !important;
        box-shadow: none !important;
        pointer-events: none;
        transition: top 0.25s ease;
    }
    .gfx-capsule-nav.scrolled {
        top: 10px;
    }
    .gfx-capsule-bar {
        position: relative;
        overflow: hidden;
        pointer-events: auto;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 14px;
        padding: 8px 12px 8px 20px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.54);
        backdrop-filter: blur(22px) saturate(165%);
        -webkit-backdrop-filter: blur(22px) saturate(165%);
        border: 1px solid rgba(255, 255, 255, 0.72);
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.9), 0 10px 30px rgba(2, 68, 66, 0.08);
        transition: background-color 0.25s ease, box-shadow 0.25s ease, border-color 0.25s ease;
    }
    .gfx-capsule-bar::before {
        content: '';
        position: absolute;
        inset: 0;
        border-radius: inherit;
        pointer-events: none;
        opacity: 0.065;
        background-image: url("data:image/svg+xml,%3Csvg viewBox='0 0 160 160' xmlns='http://www.w3.org/2000/svg'%3E%3Cfilter id='g'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='0.85' numOctaves='3' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23g)'/%3E%3C/svg%3E");
        z-index: 0;
    }
    .gfx-capsule-bar > * {
        position: relative;
        z-index: 1;
    }
    .gfx-capsule-nav.scrolled .gfx-capsule-bar {
        background: rgba(255, 255, 255, 0.7);
        border-color: rgba(2, 68, 66, 0.14);
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.95), 0 14px 36px rgba(2, 68, 66, 0.11);
    }
    .gfx-capsule-logo {
        display: inline-flex;
        align-items: center;
        text-decoration: none;
        flex-shrink: 0;
    }
    .gfx-capsule-logo img {
        height: 30px;
        width: auto;
        display: block;
        transition: opacity 0.2s ease;
    }
    .gfx-capsule-logo:hover img {
        opacity: 0.84;
    }

    /* ── DESKTOP CAPSULE NAVIGATION WITH SLIDING PILL ── */
    .gfx-capsule-menu {
        position: relative;
        display: flex;
        list-style: none;
        margin: 0;
        padding: 4px;
        gap: 2px;
        align-items: center;
        border-radius: 999px;
        background: rgba(2, 68, 66, 0.045);
        border: 1px solid rgba(2, 68, 66, 0.06);
    }
    .gfx-capsule-menu > .navbar-pill-thumb {
        position: absolute !important;
        top: 4px;
        bottom: 4px;
        left: 0;
        width: 0;
        border-radius: 999px;
        background: #ffffff;
        box-shadow: 0 2px 10px rgba(2, 68, 66, 0.09);
        transition: transform 0.26s cubic-bezier(0.22, 1, 0.36, 1), width 0.26s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.18s ease;
        opacity: 0;
        pointer-events: none;
        z-index: 0 !important;
        will-change: transform, width;
    }
    .gfx-capsule-menu > .navbar-pill-thumb.no-transition {
        transition: none !important;
    }
    .gfx-capsule-menu li {
        position: relative;
        z-index: 1;
        margin: 0;
        padding: 0;
        animation: none !important;
    }
    .gfx-capsule-link {
        display: block;
        color: #34524f !important;
        text-decoration: none !important;
        font-weight: 600;
        font-size: 13.5px;
        padding: 7px 13px;
        border-radius: 999px;
        background: transparent !important;
        box-shadow: none !important;
        transition: color 0.18s ease;
        letter-spacing: -0.01em;
        white-space: nowrap;
    }
    .gfx-capsule-link::after {
        display: none !important;
    }
    .gfx-capsule-link:hover,
    .gfx-capsule-link.active {
        color: #024442 !important;
    }

    /* ── DESKTOP ACTIONS ── */
    .gfx-capsule-actions {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-shrink: 0;
    }
    .gfx-capsule-cta {
        background: linear-gradient(135deg, #024442, #08635f);
        color: #ffffff !important;
        padding: 9px 18px;
        border-radius: 999px;
        font-size: 13.5px;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        gap: 8px;
        text-decoration: none !important;
        border: 1px solid rgba(255, 255, 255, 0.22);
        transition: transform 0.25s cubic-bezier(0.34, 1.56, 0.64, 1), box-shadow 0.25s ease;
        box-shadow: 0 8px 20px rgba(2, 68, 66, 0.18);
        white-space: nowrap;
    }
    .gfx-capsule-cta:hover {
        color: #ffffff !important;
        transform: translateY(-1px) scale(1.02);
        box-shadow: 0 12px 26px rgba(2, 68, 66, 0.24);
    }
    .gfx-capsule-cta i {
        color: #B6F763;
        font-size: 12px;
    }
    .gfx-capsule-ghost {
        background: rgba(255, 255, 255, 0.8);
        color: #024442 !important;
        padding: 8px 16px;
        border-radius: 999px;
        font-size: 13.5px;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        text-decoration: none !important;
        border: 1px solid rgba(2, 68, 66, 0.16);
        transition: all 0.22s ease;
        white-space: nowrap;
    }
    .gfx-capsule-ghost:hover {
        background: #ffffff;
        border-color: #024442;
        color: #024442 !important;
        transform: translateY(-1px);
    }

    /* ── CIRCULAR GLASS MENU TRIGGER (DESKTOP + MOBILE) ── */
    .gfx-menu-trigger {
        width: 38px;
        height: 38px;
        border-radius: 50%;
        border: 1px solid rgba(2, 68, 66, 0.14);
        background: rgba(255, 255, 255, 0.86);
        color: #024442;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 14px;
        cursor: pointer;
        box-shadow: 0 4px 12px rgba(2, 68, 66, 0.06);
        transition: transform 0.25s cubic-bezier(0.34, 1.56, 0.64, 1), background-color 0.2s ease, border-color 0.2s ease;
        flex-shrink: 0;
    }
    .gfx-menu-trigger:hover {
        transform: scale(1.07);
        border-color: #024442;
        background: #ffffff;
    }

    /* ── FULL-SCREEN FROSTED OVERLAY MENU ── */
    .gfx-menu-overlay {
        position: fixed;
        inset: 0;
        z-index: 1029;
        background: rgba(242, 247, 244, 0.72);
        backdrop-filter: blur(26px) saturate(170%);
        -webkit-backdrop-filter: blur(26px) saturate(170%);
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 96px 24px 36px;
        opacity: 0;
        pointer-events: none;
        transition: opacity 0.3s ease;
        overflow-y: auto;
    }
    .gfx-menu-overlay.is-open {
        opacity: 1;
        pointer-events: auto;
    }
    body.gfx-overlay-locked {
        overflow: hidden !important;
    }
    .gfx-menu-sheet {
        width: 100%;
        max-width: 920px;
        border-radius: 32px;
        background: rgba(255, 255, 255, 0.88);
        backdrop-filter: blur(18px);
        -webkit-backdrop-filter: blur(18px);
        border: 1px solid rgba(2, 68, 66, 0.1);
        box-shadow: inset 0 1px 0 #ffffff, 0 24px 60px rgba(2, 68, 66, 0.12);
        padding: clamp(26px, 4.5vw, 48px);
        display: grid;
        grid-template-columns: 1.2fr 0.8fr;
        gap: 36px;
        align-items: center;
    }
    .gfx-menu-list {
        list-style: none;
        margin: 0;
        padding: 0;
        display: flex;
        flex-direction: column;
        gap: 6px;
    }
    .gfx-menu-list a {
        display: inline-block;
        font-size: clamp(1.65rem, 3.4vw, 2.75rem);
        font-weight: 800;
        letter-spacing: -0.035em;
        color: #071e1d;
        text-decoration: none;
        line-height: 1.18;
        transition: transform 0.25s cubic-bezier(0.34, 1.56, 0.64, 1), color 0.2s ease;
    }
    .gfx-menu-list a:hover,
    .gfx-menu-list a.active {
        color: #024442;
        transform: translateX(10px);
    }
    .gfx-menu-side {
        display: flex;
        flex-direction: column;
        gap: 12px;
        border-left: 1px solid rgba(2, 68, 66, 0.09);
        padding-left: 32px;
    }
    .gfx-menu-eyebrow {
        display: inline-block;
        align-self: flex-start;
        padding: 5px 12px;
        border-radius: 999px;
        background: rgba(182, 247, 99, 0.35);
        color: #024442;
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 0.1em;
        text-transform: uppercase;
        margin-bottom: 4px;
    }
    .gfx-menu-channel {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 12px 16px;
        border-radius: 16px;
        background: rgba(2, 68, 66, 0.04);
        border: 1px solid rgba(2, 68, 66, 0.08);
        font-size: 14px;
        font-weight: 600;
        color: #024442;
        text-decoration: none;
        transition: transform 0.22s ease, background-color 0.2s ease;
    }
    .gfx-menu-channel:hover {
        transform: translateX(4px);
        background: rgba(182, 247, 99, 0.22);
        color: #024442;
    }
    .gfx-menu-pills {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin-top: 8px;
    }
    .gfx-menu-pill {
        padding: 8px 15px;
        border-radius: 999px;
        background: #ffffff;
        border: 1px solid rgba(2, 68, 66, 0.14);
        font-size: 13px;
        font-weight: 600;
        color: #024442;
        text-decoration: none;
        transition: all 0.2s ease;
    }
    .gfx-menu-pill:hover {
        background: #024442;
        color: #B6F763;
        border-color: #024442;
    }
    .gfx-menu-pill--cta {
        background: #024442;
        color: #ffffff !important;
        border-color: #024442;
    }

    /* ── RESPONSIVE BREAKPOINT ── */
    @media (max-width: 1199.98px) {
        .gfx-capsule-link {
            font-size: 13px;
            padding: 7px 10px;
        }
    }
    @media (max-width: 1080px) {
        .gfx-capsule-menu,
        .gfx-capsule-ghost {
            display: none !important;
        }
    }
    @media (max-width: 768px) {
        .gfx-capsule-nav {
            top: 10px;
        }
        .gfx-capsule-bar {
            padding: 6px 10px 6px 15px;
            gap: 10px;
        }
        .gfx-capsule-logo img {
            height: 26px;
        }
        .gfx-capsule-cta {
            display: none !important;
        }
        .gfx-menu-sheet {
            grid-template-columns: 1fr;
            gap: 24px;
            border-radius: 24px;
            padding: 24px 20px;
        }
        .gfx-menu-side {
            border-left: none;
            border-top: 1px solid rgba(2, 68, 66, 0.09);
            padding-left: 0;
            padding-top: 20px;
        }
    }
    </style>


</head>
<body>

<nav class="gfx-capsule-nav" id="gfxCapsuleNav">
    <div class="container">
        <div class="gfx-capsule-bar">
            <!-- Secondary Logo -->
            <a class="gfx-capsule-logo" href="<?= BASE_URL ?>" aria-label="Graphicafix Home">
                <img src="<?= BASE_URL ?>assets/images/logo-secondary.png" alt="Graphicafix digital solutions agency logo">
            </a>

            <!-- Desktop Capsule Menu with Sliding Pill -->
            <ul class="gfx-capsule-menu" id="gfxNavTrack">
                <span class="navbar-pill-thumb" id="gfxNavThumb" aria-hidden="true"></span>
                <li><a href="<?= BASE_URL ?>" class="gfx-capsule-link">Home</a></li>
                <li><a href="<?= BASE_URL ?>services" class="gfx-capsule-link">Services</a></li>
                <li><a href="<?= BASE_URL ?>onboard" class="gfx-capsule-link">Packages</a></li>
                <li><a href="<?= BASE_URL ?>portfolio" class="gfx-capsule-link">Portfolio</a></li>
                <li><a href="<?= BASE_URL ?>blogs" class="gfx-capsule-link">Blogs</a></li>
                <li><a href="<?= BASE_URL ?>career" class="gfx-capsule-link">Career</a></li>
                <?php if (!empty($has_active_courses)): ?>
                <li class="animated-beat"><a href="<?= BASE_URL ?>courses" class="gfx-capsule-link">Courses</a></li>
                <?php endif; ?>
                <li><a href="<?= BASE_URL ?>about" class="gfx-capsule-link">About</a></li>
                <li><a href="<?= BASE_URL ?>contact" class="gfx-capsule-link">Contact</a></li>
            </ul>

            <!-- Action Buttons + Circular Glass Menu Trigger -->
            <div class="gfx-capsule-actions">
                <a href="#" data-bs-toggle="modal" data-bs-target="#projectRequestModal" class="gfx-capsule-cta">
                    <span><i class="fas fa-star"></i></span> Request Project
                </a>
                <a href="<?= BASE_URL ?><?= $isLoggedIn ? 'admin/' : 'admin/login.php'; ?>"
                   class="<?= $isLoggedIn ? 'gfx-capsule-cta' : 'gfx-capsule-ghost'; ?>">
                    <?= $isLoggedIn ? 'Dashboard' : 'Login'; ?>
                </a>
                <button type="button" class="gfx-menu-trigger" id="gfxMenuBtn" aria-label="Open navigation menu" aria-expanded="false" aria-controls="gfxMenuOverlay">
                    <i class="fas fa-bars"></i>
                </button>
            </div>
        </div>
    </div>
</nav>

<!-- Full-Screen Frosted Overlay Menu -->
<div class="gfx-menu-overlay" id="gfxMenuOverlay" aria-hidden="true" role="dialog" aria-label="Site Navigation">
    <div class="gfx-menu-sheet">
        <ul class="gfx-menu-list">
            <li><a href="<?= BASE_URL ?>">Home</a></li>
            <li><a href="<?= BASE_URL ?>services">Services</a></li>
            <li><a href="<?= BASE_URL ?>portfolio">Portfolio</a></li>
            <li><a href="<?= BASE_URL ?>onboard">Packages</a></li>
            <li><a href="<?= BASE_URL ?>blogs">Blogs</a></li>
            <li><a href="<?= BASE_URL ?>about">About</a></li>
            <li><a href="<?= BASE_URL ?>contact">Contact</a></li>
        </ul>

        <div class="gfx-menu-side">
            <span class="gfx-menu-eyebrow">Direct Desks</span>
            <a href="mailto:contact@graphicafix.com" class="gfx-menu-channel">
                <span>contact@graphicafix.com</span>
                <i class="fas fa-envelope"></i>
            </a>
            <a href="https://wa.me/923454568986" target="_blank" rel="noopener noreferrer" class="gfx-menu-channel">
                <span>PK · +92 345 4568986</span>
                <i class="fab fa-whatsapp"></i>
            </a>
            <a href="https://wa.me/447903442499" target="_blank" rel="noopener noreferrer" class="gfx-menu-channel">
                <span>UK · +44 7903 442499</span>
                <i class="fab fa-whatsapp"></i>
            </a>

            <div class="gfx-menu-pills">
                <a href="#" data-bs-toggle="modal" data-bs-target="#projectRequestModal" class="gfx-menu-pill gfx-menu-pill--cta">
                    <i class="fas fa-star me-1" style="color:#B6F763;"></i> Request Project
                </a>
                <a href="<?= BASE_URL ?>career" class="gfx-menu-pill">Careers</a>
                <?php if (!empty($has_active_courses)): ?>
                <a href="<?= BASE_URL ?>courses" class="gfx-menu-pill">Courses</a>
                <?php endif; ?>
                <a href="<?= BASE_URL ?><?= $isLoggedIn ? 'admin/' : 'admin/login.php'; ?>" class="gfx-menu-pill">
                    <?= $isLoggedIn ? 'Dashboard' : 'Login'; ?>
                </a>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    // Smooth single-pill indicator on desktop capsule nav (snaps cleanly to active link, glides on hover)
    const track = document.getElementById('gfxNavTrack');
    const thumb = document.getElementById('gfxNavThumb');
    if (track && thumb) {
        function placeThumb(linkEl, instant) {
            if (!linkEl) {
                thumb.style.opacity = '0';
                return;
            }
            const li = linkEl.parentElement;
            if (!li || li.offsetWidth === 0) return;
            if (instant) thumb.classList.add('no-transition');
            thumb.style.width = li.offsetWidth + 'px';
            thumb.style.transform = 'translate3d(' + li.offsetLeft + 'px, 0, 0)';
            thumb.style.opacity = '1';
            if (instant) {
                void thumb.offsetWidth; // force reflow before re-enabling transition
                thumb.classList.remove('no-transition');
            }
        }

        function snapToActive(instant) {
            const activeLink = track.querySelector('.gfx-capsule-link.active');
            placeThumb(activeLink, instant);
        }

        // Wait one tick so the active-link script has marked .active
        requestAnimationFrame(() => snapToActive(true));
        window.addEventListener('resize', () => snapToActive(true), { passive: true });

        track.querySelectorAll('.gfx-capsule-link').forEach(link => {
            link.addEventListener('mouseenter', () => {
                const isFirstShow = thumb.style.opacity === '' || thumb.style.opacity === '0';
                placeThumb(link, isFirstShow);
            });
            link.addEventListener('focus', () => placeThumb(link, false));
        });
        track.addEventListener('mouseleave', () => snapToActive(false));
    }

    // Scroll state for isolated capsule nav
    const capsuleNav = document.getElementById('gfxCapsuleNav');
    if (capsuleNav) {
        window.addEventListener('scroll', () => {
            capsuleNav.classList.toggle('scrolled', window.scrollY > 36);
        }, { passive: true });
    }

    // Full-screen frosted overlay menu controller
    const btn = document.getElementById('gfxMenuBtn');
    const overlay = document.getElementById('gfxMenuOverlay');
    function setOverlay(open) {
        if (!btn || !overlay) return;
        overlay.classList.toggle('is-open', open);
        overlay.setAttribute('aria-hidden', open ? 'false' : 'true');
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        btn.innerHTML = open ? '<i class="fas fa-times"></i>' : '<i class="fas fa-bars"></i>';
        document.body.classList.toggle('gfx-overlay-locked', open);
    }
    if (btn && overlay) {
        btn.addEventListener('click', () => setOverlay(!overlay.classList.contains('is-open')));
        overlay.addEventListener('click', e => { if (e.target === overlay) setOverlay(false); });
        overlay.querySelectorAll('a').forEach(a => a.addEventListener('click', () => setOverlay(false)));
        document.addEventListener('keydown', e => { if (e.key === 'Escape') setOverlay(false); });
    }
});
</script>
   <div class="floating-btn-group">
    
    <div class="wp-btn-cont">
        <a class="whatsapp-btn" href="https://wa.me/+923454568986" target="_blank" aria-label="Chat on WhatsApp">
            <i class="fab fa-whatsapp"></i>
        </a>
    </div>

    <?php if (!empty($has_active_courses)): ?>
    <a href="<?= BASE_URL ?>courses" class="enroll-float-btn">
        <i class="fas fa-user-graduate"></i> Enroll to Courses
    </a>
    <?php endif; ?>

</div>

<style>
    /* Group Container handles the fixed positioning */
    .floating-btn-group {
        position: fixed;
        bottom: 30px;
        right: 30px;
        z-index: 9999;
        display: flex;
        flex-direction: column;
        align-items: flex-end; /* Keeps both buttons aligned to the right edge */
        gap: 15px; /* Space between the WhatsApp and Enroll button */
    }

    /* ── WhatsApp Button Styles ── */
    .wp-btn-cont {
        width: 60px;
        height: 60px;
        background: #25D366;
        color: white;
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        box-shadow: 0 4px 12px rgba(37, 211, 102, 0.4), 0 2px 4px rgba(0, 0, 0, 0.2);
        cursor: pointer;
        transition: all 0.3s ease;
        animation: pulse 2s infinite;
    }

    .wp-btn-cont:hover {
        transform: scale(1.1);
        box-shadow: 0 6px 20px rgba(37, 211, 102, 0.6), 0 4px 8px rgba(0, 0, 0, 0.3);
    }

    .wp-btn-cont:active {
        transform: scale(0.95);
    }

    .whatsapp-btn {
        color: white;
        text-decoration: none;
        font-size: 32px;
        display: flex;
        align-items: center;
        justify-content: center;
        width: 100%;
        height: 100%;
        transition: transform 0.3s ease;
    }

    .whatsapp-btn:hover {
        transform: rotate(15deg);
    }

    @keyframes pulse {
        0%, 100% {
            box-shadow: 0 4px 12px rgba(37, 211, 102, 0.4), 0 2px 4px rgba(0, 0, 0, 0.2);
        }
        50% {
            box-shadow: 0 4px 12px rgba(37, 211, 102, 0.4), 0 2px 4px rgba(0, 0, 0, 0.2), 
                        0 0 0 10px rgba(37, 211, 102, 0.1), 0 0 0 20px rgba(37, 211, 102, 0.05);
        }
    }

    /* ── Enroll Button Styles ── */
    .enroll-float-btn {
        background: var(--accent);
        color: var(--dark);
        text-decoration: none;
        padding: 12px 24px;
        border-radius: 50px; /* Rounded rectangular look */
        font-size: 15px;
        /*font-weight: 700;*/
        display: flex;
        align-items: center;
        gap: 8px;
        box-shadow: 0 4px 15px rgba(2, 132, 199, 0.4);
        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        white-space: nowrap;
    }

    .enroll-float-btn:hover {
        transform: translateY(-3px); /* Gentle lift on hover */
        box-shadow: 0 8px 20px rgba(2, 132, 199, 0.5);
        color: #000000 ;
    }

    /* ── Responsive Adjustments ── */
    /* Tablet */
    @media (max-width: 768px) {
        .floating-btn-group {
            bottom: 25px;
            right: 25px;
            gap: 12px;
        }
        .wp-btn-cont {
            width: 56px;
            height: 56px;
        }
        .whatsapp-btn {
            font-size: 28px;
        }
        .enroll-float-btn {
            padding: 10px 20px;
            font-size: 14px;
        }
    }

    /* Mobile */
    @media (max-width: 480px) {
        .floating-btn-group {
            bottom: 20px;
            right: 20px;
            gap: 10px;
        }
        .wp-btn-cont {
            width: 50px;
            height: 50px;
        }
        .whatsapp-btn {
            font-size: 26px;
        }
        .enroll-float-btn {
            padding: 10px 16px;
            font-size: 13px;
        }
    }

    /* Small mobile */
    @media (max-width: 360px) {
        .floating-btn-group {
            bottom: 15px;
            right: 15px;
        }
        .wp-btn-cont {
            width: 46px;
            height: 46px;
        }
        .whatsapp-btn {
            font-size: 24px;
        }
    }
</style>
<?php
    include(__DIR__ . '/../projects/project_request_popup.php');
?>

<!-- Navbar End -->

<script>
document.addEventListener("scroll", function () {
    const navbar = document.querySelector(".navbar");
    if (navbar) {
        if (window.scrollY > 50) {
            navbar.classList.add("scrolled");
        } else {
            navbar.classList.remove("scrolled");
        }
    }
});

</script>