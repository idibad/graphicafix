<?php
require_once __DIR__ . '/../core/config.php';

// ── SEO & Structured Data Parameters ─────────────────────────────────────────
$page_title = "Digital Services | Web, Software, Marketing & AI – Graphicafix";
$meta_description = "Discover end-to-end digital services and transparent packages from Graphicafix, including branding, web development, software solutions, digital marketing, and AI automation.";
$meta_keywords = "Digital services, website development company, web design services, custom software development, digital marketing services, AI automation services, business automation, mobile app development, website maintenance services, branding agency, graphic design services";
$canonical_url = "https://graphicafix.com/services";

$extra_schema_json = json_encode([
    "@type" => "ItemList",
    "name" => "Graphicafix Digital Solutions & Services",
    "description" => "Complete digital solutions portfolio including branding, web design, software development, marketing, and AI automation.",
    "itemListElement" => [
        [
            "@type" => "Service",
            "position" => 1,
            "name" => "Branding & Creative Design",
            "description" => "Bespoke brand strategy, visual identities, logos, style guidelines, and marketing collaterals.",
            "provider" => ["@id" => "https://graphicafix.com/#organization"],
            "url" => "https://graphicafix.com/services#branding-creative-design"
        ],
        [
            "@type" => "Service",
            "position" => 2,
            "name" => "Website Design & Development",
            "description" => "High-performance, responsive websites and web applications built with modern frameworks and SEO.",
            "provider" => ["@id" => "https://graphicafix.com/#organization"],
            "url" => "https://graphicafix.com/services#website-design-development"
        ],
        [
            "@type" => "Service",
            "position" => 3,
            "name" => "Custom Software & SaaS Development",
            "description" => "Tailored business software, CRM systems, web applications, and scalable multi-tenant SaaS products.",
            "provider" => ["@id" => "https://graphicafix.com/#organization"],
            "url" => "https://graphicafix.com/services#custom-software-saas"
        ],
        [
            "@type" => "Service",
            "position" => 4,
            "name" => "Digital Marketing & Growth",
            "description" => "Targeted search engine optimization (SEO), performance campaigns, and strategic content pipelines.",
            "provider" => ["@id" => "https://graphicafix.com/#organization"],
            "url" => "https://graphicafix.com/services#digital-marketing-growth"
        ],
        [
            "@type" => "Service",
            "position" => 5,
            "name" => "AI & Business Automation",
            "description" => "Custom AI assistants, intelligent workflow automations, and operational integrations.",
            "provider" => ["@id" => "https://graphicafix.com/#organization"],
            "url" => "https://graphicafix.com/services#ai-business-automation"
        ],
        [
            "@type" => "Service",
            "position" => 6,
            "name" => "Mobile App Development",
            "description" => "Intuitive, cross-platform and native iOS and Android applications engineered for fluid user journeys.",
            "provider" => ["@id" => "https://graphicafix.com/#organization"],
            "url" => "https://graphicafix.com/services#mobile-app-development"
        ],
        [
            "@type" => "Service",
            "position" => 7,
            "name" => "Website Management & Support",
            "description" => "Proactive maintenance, 24/7 security monitoring, speed optimization, and ongoing technical support.",
            "provider" => ["@id" => "https://graphicafix.com/#organization"],
            "url" => "https://graphicafix.com/services#website-management-support"
        ]
    ]
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

include __DIR__ . '/../templates/header.php';

// ── Fetch all services with packages + features from database ─────────────────
$data = [];
if (isset($conn) && $conn instanceof mysqli) {
    $stmt = @$conn->prepare("
        SELECT 
            s.id AS service_id, s.title AS service_title, s.description AS service_desc, s.icon AS service_icon,
            p.id AS package_id, p.name AS package_name, p.price, p.is_featured,
            f.feature AS feature_text
        FROM services s
        LEFT JOIN service_packages p ON p.service_id = s.id
        LEFT JOIN service_package_features f ON f.package_id = p.id
        ORDER BY s.id ASC, p.id ASC, f.id ASC
    ");
    if ($stmt && $stmt->execute()) {
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $sid = $row['service_id'];
            $pid = $row['package_id'];
            if (!isset($data[$sid])) {
                $data[$sid] = [
                    'title'    => $row['service_title'],
                    'desc'     => $row['service_desc'] ?? '',
                    'icon'     => $row['service_icon'] ?? '',
                    'packages' => []
                ];
            }
            if ($pid && !isset($data[$sid]['packages'][$pid])) {
                $data[$sid]['packages'][$pid] = [
                    'id'          => $pid,
                    'name'        => $row['package_name'],
                    'price'       => $row['price'] ?? null,
                    'is_featured' => (bool)$row['is_featured'],
                    'features'    => []
                ];
            }
            if ($pid && !empty($row['feature_text'])) {
                $data[$sid]['packages'][$pid]['features'][] = $row['feature_text'];
            }
        }
        $stmt->close();
    }
}

// ── Active discounts ─────────────────────────────────────────────────────────
$discounts = [];
if (isset($conn) && $conn instanceof mysqli) {
    $disc_result = @$conn->query("
        SELECT * FROM discounts 
        WHERE status = 'active' 
          AND (
              expires_date IS NULL 
              OR expires_date = '' 
              OR expires_date = '0000-00-00' 
              OR expires_date = '0000-00-00 00:00:00' 
              OR expires_date >= CURDATE()
          )
        ORDER BY id DESC
    ");
    if ($disc_result) {
        while ($d = $disc_result->fetch_assoc()) {
            $discounts[] = $d;
        }
    }
}

$fallback_icons = ['fa-bullhorn','fa-pen-nib','fa-laptop-code','fa-feather-alt','fa-share-nodes','fa-bullseye','fa-star','fa-paint-brush'];
$fallback_descs = [
    'Branding'            => 'Complete identity systems that define your brand with clarity and long-term consistency.',
    'Logo Design'         => 'Minimal, modern and timeless logos built for strong recognition.',
    'Web Design'          => 'Clean responsive websites that convert visitors into customers.',
    'Content Writing'     => 'Professional content crafted for clarity, SEO, engagement and brand tone.',
    'Social Media'        => 'Consistent creative visuals and strategy for strong brand presence.',
    'Marketing Campaigns' => 'Creative, targeted campaigns that grab attention and deliver results.',
];

// ── Define 7 Core Pillars (SEO-Driven Architecture) ──────────────────────────
$core_pillars = [
    'branding-creative-design' => [
        'num'      => '01',
        'title'    => 'Branding & Creative Design',
        'keywords' => 'Branding agency, graphic design services',
        'tagline'  => 'Brand Strategy, Visual Identity & Creative Direction',
        'icon'     => 'fa-palette',
        'desc'     => 'We craft distinctive visual identities, bespoke logo systems, corporate style guidelines, and high-impact marketing collateral. Our branding agency approach balances psychological resonance with timeless design to ensure your business cuts through saturated markets.',
        'benefits' => [
            'Complete Brand Systems'      => 'Comprehensive logo marks, typography scales, color rules, and brand manuals.',
            'Omnichannel Consistency'     => 'Cohesive visual presentation across web platforms, social channels, and print.',
            'Vector & Print-Ready Assets' => 'Master SVGs, CMYK packaging files, and web-optimized PNGs delivered ready for production.',
            'Enhanced Customer Loyalty'   => 'Memorable brand recognition that creates long-term value and elevated perceived trust.'
        ],
        'process'  => [
            '1. Discovery & Strategy'     => 'Analyzing your audience, competitors, and value proposition to establish a definitive brand direction.',
            '2. Visual Prototyping'       => 'Exploring diverse logo concepts, typeface pairings, and visual moodboards.',
            '3. Refinement & Calibration' => 'Refining the chosen concept through structured review cycles for optimal impact.',
            '4. Style Guide & Delivery'   => 'Exporting complete asset kits accompanied by a practical corporate brand guideline.'
        ]
    ],
    'website-design-development' => [
        'num'      => '02',
        'title'    => 'Website Design & Development',
        'keywords' => 'Website development company, web design services',
        'tagline'  => 'High-Performance, Responsive & SEO-Ready Web Solutions',
        'icon'     => 'fa-laptop-code',
        'desc'     => 'As a full-service website development company, Graphicafix engineers ultra-responsive, accessible, and conversion-focused web properties. We build with clean architectures, ensuring rapid loading speeds, top-tier Core Web Vitals, and an intuitive user experience on every device.',
        'benefits' => [
            'Mobile-First Responsiveness'       => 'Fluid layouts designed to convert seamlessly across smartphones, tablets, and desktops.',
            'Core Web Vitals Optimized'         => 'Under-2-second page loads engineered with lightweight modern code and asset caching.',
            'Native Search Engine Optimization' => 'Semantic HTML5 structure, Open Graph tags, canonical links, and Schema.org markup.',
            'Empowered Content Control'         => 'Intuitive content management interfaces allowing your team to update content effortlessly.'
        ],
        'process'  => [
            '1. Information Architecture'  => 'Organizing page hierarchies, sitemaps, and user flow wireframes focused on conversions.',
            '2. UI/UX Design Mockups'      => 'High-fidelity Figma prototypes highlighting brand personality and interaction states.',
            '3. Clean Code Engineering'    => 'Building frontend layouts backed by performant, secure backend logic.',
            '4. Cross-Browser QA & Launch' => 'Comprehensive responsiveness, security, and speed testing followed by live deployment.'
        ]
    ],
    'custom-software-saas' => [
        'num'      => '03',
        'title'    => 'Custom Software & SaaS Development',
        'keywords' => 'Custom software development, SaaS development company',
        'tagline'  => 'Scalable Web Applications, Business Portals & Multi-Tenant SaaS',
        'icon'     => 'fa-cubes',
        'desc'     => 'We engineer custom business software, client portals, internal CRM/ERP platforms, and enterprise SaaS solutions designed around your exact business model. Eliminate the limitations of generic SaaS with purpose-built systems that scale seamlessly with your growth.',
        'benefits' => [
            'Tailored Business Logic'      => 'Software engineered to match your operational workflows without generic restrictions.',
            'Scalable Cloud Architecture'  => 'Multi-tenant database structures designed to handle expanding transaction volumes.',
            'Secure API Integrations'      => 'Robust integrations with payment gateways, third-party APIs, and automation webhooks.',
            'Role-Based Access & Security' => 'Enterprise-grade encryption, JWT/session authentication, and granular user roles.'
        ],
        'process'  => [
            '1. Architecture & Blueprint' => 'System requirements analysis, ERD database design, and technical stack specification.',
            '2. Agile Sprint Milestones'  => 'Incremental feature delivery with interactive sprint reviews and clear milestones.',
            '3. Rigorous Security Audits' => 'Penetration testing, load profiling, and automated edge-case validation.',
            '4. Production Cloud Rollout' => 'Automated CI/CD deployment, server hardening, and disaster recovery setups.'
        ]
    ],
    'digital-marketing-growth' => [
        'num'      => '04',
        'title'    => 'Digital Marketing & Growth',
        'keywords' => 'Digital marketing services, digital marketing agency',
        'tagline'  => 'Data-Driven SEO, Paid Advertising & Content Strategy',
        'icon'     => 'fa-bullhorn',
        'desc'     => 'Scale your business pipeline with data-driven digital marketing services. We combine organic search engine optimization (SEO), paid search and social campaigns, and persuasive content creation to attract high-intent leads and maximize your return on ad spend (ROAS).',
        'benefits' => [
            'High-Intent Lead Generation' => 'Campaigns crafted to target decision-makers actively searching for your solutions.',
            'Organic Search Dominance'    => 'Targeted keyword clustering, on-page optimization, and authoritative backlink strategies.',
            'Compelling Content Assets'   => 'SEO-optimized articles, whitepapers, social collateral, and high-conversion landing pages.',
            'Transparent Performance ROI' => 'Real-time performance analytics dashboards with honest attribution metrics.'
        ],
        'process'  => [
            '1. Market & Keyword Audit'    => 'Deep research into competitor vulnerabilities, search intent, and paid bid opportunities.',
            '2. Strategy & Funnel Setup'   => 'Configuring conversion tracking pixels, custom landing pages, and automated funnels.',
            '3. Campaign Launch & Testing' => 'Running multivariant A/B tests across creatives, hooks, and audience segments.',
            '4. Scaling & Optimization'    => 'Doubling down on top-performing ad sets and search queries for compounding returns.'
        ]
    ],
    'ai-business-automation' => [
        'num'      => '05',
        'title'    => 'AI & Business Automation',
        'keywords' => 'AI automation services, business automation',
        'tagline'  => 'Intelligent Workflows, AI Chatbots & Operational Automation',
        'icon'     => 'fa-robot',
        'desc'     => 'Empower your organization with cutting-edge AI automation services. From bespoke generative AI assistants and intelligent customer service agents to automated operational workflows between CRMs, databases, and emails, we eradicate manual busywork and lower operating costs.',
        'benefits' => [
            '24/7 AI Customer Concierge'   => 'Intelligent agents trained on your documentation resolving inquiries instantly.',
            'Zero-Touch Workflow Pipelines'=> 'Automated data handoffs across CRMs, invoicing software, spreadsheets, and emails.',
            'Document Processing at Scale' => 'Instant AI extraction, classification, and summarization of forms and contracts.',
            'Massive Productivity Gains'   => 'Reclaim hundreds of team hours per month while eliminating human error.'
        ],
        'process'  => [
            '1. Workflow Audit'             => 'Identifying high-friction manual operational bottlenecks across your business.',
            '2. Architecture & Model Match' => 'Selecting optimal LLMs (Gemini, Claude, OpenAI) and secure webhook architectures.',
            '3. Security & Sandboxing'      => 'Strict data privacy controls, hallucination guards, and rigorous testing.',
            '4. Live Integration & Training'=> 'Deploying into live production systems with comprehensive staff enablement.'
        ]
    ],
    'mobile-app-development' => [
        'num'      => '06',
        'title'    => 'Mobile App Development',
        'keywords' => 'Mobile app development, mobile applications',
        'tagline'  => 'Intuitive iOS & Android Mobile Applications',
        'icon'     => 'fa-mobile-alt',
        'desc'     => 'We engineer high-performance mobile applications that deliver smooth gesture navigation, rapid responsiveness, and elegant UI design. Whether creating a customer-facing app or a secure field-operations tool, our cross-platform and native builds maximize user retention.',
        'benefits' => [
            'Cost-Effective Cross-Platform' => 'Unified codebase efficiency across iOS and Android with native performance.',
            'Native Hardware Integrations'  => 'Seamless camera, GPS location, push notifications, and biometrics utilization.',
            'Offline-First Capability'      => 'Local data caching allowing users to work seamlessly even without network connectivity.',
            'App Store Publishing'          => 'Comprehensive management of Apple App Store and Google Play compliance and release.'
        ],
        'process'  => [
            '1. User Journey Mapping'       => 'Wireframing intuitive tap flows, navigation states, and screen transitions.',
            '2. Interactive Figma Preview'  => 'Full-screen mobile prototypes simulating actual device behavior.',
            '3. Agile Mobile Engineering'   => 'Modular frontend coding integrated with resilient cloud REST/GraphQL APIs.',
            '4. Beta Testing & Store Launch'=> 'Internal TestFlight testing, security review, and public app store publishing.'
        ]
    ],
    'website-management-support' => [
        'num'      => '07',
        'title'    => 'Website Management & Support',
        'keywords' => 'Website maintenance services, website support',
        'tagline'  => 'Proactive Maintenance, 24/7 Security & Performance Tuning',
        'icon'     => 'fa-tools',
        'desc'     => 'Keep your website fast, secure, and always accessible. Our website maintenance services provide 24/7 uptime monitoring, daily encrypted backups, proactive security patching, speed optimizations, and priority development support whenever you need an update.',
        'benefits' => [
            '24/7 Health & Uptime Checks' => 'Automated monitoring alerting our engineers before issues impact your users.',
            'Daily Encrypted Backups'     => 'Secure offsite restoration points ensuring zero risk of irreversible data loss.',
            'Continuous Speed Tuning'     => 'Database query optimization, image compression, and cache refreshing for maximum speed.',
            'Dedicated Priority Hours'    => 'Direct access to senior developers for emergency fixes, banners, and feature tweaks.'
        ],
        'process'  => [
            '1. Comprehensive Baseline'    => 'Full security, performance, and code audit to identify latent vulnerabilities.',
            '2. Hardening & Backup Setup'  => 'Configuring enterprise firewalls, malware scanners, and automated daily backups.',
            '3. Weekly Maintenance Cycles' => 'Applying updates, verifying plugin compatibility, and auditing server metrics.',
            '4. Monthly Executive Reports' => 'Clear summaries of site health, uptime percentages, and security interventions.'
        ]
    ]
];
?>

<style>
/* ── Services Page Extensions on Universal Design System ── */
html,
body {
    overflow-x: hidden !important;
    max-width: 100%;
}
.srv-page {
    overflow-x: hidden;
    width: 100%;
    max-width: 100%;
}

/* Discount Ticker */
.discount-strip {
    background: var(--gfx-accent);
    overflow: hidden;
    width: 100%;
    max-width: 100%;
    border-bottom: 1px solid rgba(2, 68, 66, 0.08);
}
.discount-track {
    display: flex;
    width: max-content;
    animation: scrollTrack 35s linear infinite;
}
.discount-strip:hover .discount-track { animation-play-state: paused; }
@keyframes scrollTrack {
    0%   { transform: translateX(0); }
    100% { transform: translateX(-50%); }
}
.discount-chip {
    display: inline-flex; align-items: center; gap: 10px;
    padding: 11px 28px; font-size: .8rem; font-weight: 700;
    color: var(--gfx-primary); border-right: 1px solid rgba(2, 68, 66, .12);
    flex-shrink: 0; white-space: nowrap;
}
.discount-chip .chip-pct {
    background: var(--gfx-primary); color: var(--gfx-accent);
    font-size: .64rem; font-weight: 800; padding: 2px 9px; border-radius: 999px;
}

/* Show Limit Controls */
.srv-show-row { display: flex; align-items: center; gap: 8px; flex-shrink: 0; }
.srv-show-label { font-size: .7rem; font-weight: 700; color: var(--gfx-muted-light); text-transform: uppercase; letter-spacing: .1em; }
.srv-show-btns { display: flex; gap: 5px; }
.srv-show-btn {
    min-width: 36px; height: 34px; padding: 0 10px; border-radius: 10px; font-size: .76rem; font-weight: 600;
    border: 1.5px solid var(--gfx-border-subtle); background: var(--gfx-surface); color: var(--gfx-muted);
    cursor: pointer; transition: all .2s; font-family: inherit;
    display: inline-flex; align-items: center; justify-content: center;
}
.srv-show-btn:hover { border-color: var(--gfx-primary); color: var(--gfx-primary); }
.srv-show-btn.active { background: var(--gfx-accent); border-color: var(--gfx-accent); color: var(--gfx-primary); font-weight: 700; }

/* Overview Card Extras */
.ov-title { font-size: 1.05rem; font-weight: 700; color: var(--gfx-primary); margin: 16px 0 8px; }
.ov-desc  { font-size: .85rem; color: var(--gfx-muted); line-height: 1.65; flex-grow: 1; margin-bottom: 18px; }
.ov-link {
    display: inline-flex; align-items: center; gap: 7px;
    font-size: .8rem; font-weight: 700; color: var(--gfx-primary);
    text-decoration: none; transition: gap .2s ease;
}
.ov-link:hover { gap: 11px; color: var(--gfx-primary-hover); }
.ov-pkg-count { font-size: .72rem; font-weight: 600; color: var(--gfx-muted-light); margin-top: 10px; }

/* Discount Cards */
.disc-card {
    background: linear-gradient(155deg, var(--gfx-primary) 0%, var(--gfx-primary-dark) 100%);
    border-radius: var(--gfx-radius-lg);
    padding: 28px 24px; height: 100%; display: flex; flex-direction: column;
    position: relative; overflow: hidden;
    box-shadow: var(--gfx-shadow-md);
    transition: transform .28s var(--gfx-ease), box-shadow .28s ease;
}
.disc-card::before {
    content: ''; position: absolute; inset: 0;
    background: radial-gradient(circle at 95% 5%, rgba(182, 247, 99, 0.14) 0%, transparent 50%);
    pointer-events: none;
}
.disc-card:hover { transform: translateY(-5px); box-shadow: var(--gfx-shadow-lg); }
.disc-pct  { font-size: 3rem; font-weight: 800; color: var(--gfx-accent); line-height: 1; margin-bottom: 4px; position: relative; }
.disc-off  { font-size: .65rem; font-weight: 700; letter-spacing: .16em; text-transform: uppercase; color: rgba(255,255,255,.5); margin-bottom: 12px; position: relative; }
.disc-title { font-size: 1rem; font-weight: 700; color: #fff; margin-bottom: 7px; position: relative; }
.disc-desc  { font-size: .84rem; color: rgba(255,255,255,.72); line-height: 1.6; flex-grow: 1; margin-bottom: 16px; position: relative; }
.disc-code-wrap {
    background: rgba(255, 255, 255, .06); border: 1px solid rgba(182, 247, 99, .26);
    border-radius: 12px; padding: 12px 14px; margin-bottom: 12px; position: relative;
}
.disc-code-label { font-size: .62rem; font-weight: 700; letter-spacing: .14em; text-transform: uppercase; color: rgba(255,255,255,.5); margin-bottom: 6px; }
.disc-code-row { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
.disc-code-val { font-size: .96rem; font-weight: 800; color: var(--gfx-accent); letter-spacing: .12em; font-family: var(--gfx-font-mono); }
.disc-copy-btn {
    display: inline-flex; align-items: center; gap: 6px;
    background: rgba(182, 247, 99, .18); border: 1px solid rgba(182, 247, 99, .35);
    color: var(--gfx-accent); padding: 5px 12px; border-radius: 8px;
    font-size: .72rem; font-weight: 700; cursor: pointer; transition: background-color .2s;
    font-family: inherit;
}
.disc-copy-btn:hover { background: rgba(182, 247, 99, .32); }
.disc-use-hint { font-size: .74rem; color: rgba(255,255,255,.6); line-height: 1.5; position: relative; }
.disc-use-hint i { color: var(--gfx-accent); margin-right: 4px; }
.disc-expiry { font-size: .7rem; color: rgba(255,255,255,.45); margin-top: 8px; position: relative; }

/* Package Sections */
.pkg-section {
    padding: 76px 0;
    border-bottom: 1px solid var(--gfx-border-subtle);
}
.pkg-section:nth-of-type(even) { background: var(--gfx-surface-alt); }
.pkg-section:nth-of-type(odd)  { background: var(--gfx-surface); }

.pkg-section-num {
    font-family: var(--gfx-font-mono);
    font-size: .82rem; font-weight: 700; letter-spacing: .1em;
    color: var(--gfx-primary); background: var(--gfx-accent-soft);
    display: inline-block; padding: 3px 11px; border-radius: 999px;
    margin-bottom: 12px;
}
.pkg-section-title { font-size: clamp(1.5rem, 2.8vw, 2.05rem); font-weight: 800; color: var(--gfx-primary); margin-bottom: 8px; }
.pkg-section-desc  { font-size: .9rem; color: var(--gfx-muted); line-height: 1.7; max-width: 480px; margin-bottom: 0; }

/* Mobile Package Tab Switcher */
.pkg-mobile-wrap { display: none; }
.pkg-tab-ribbon {
    display: flex; background: var(--gfx-surface-muted);
    border: 1px solid var(--gfx-border-subtle);
    border-radius: 14px; padding: 4px; margin-bottom: 16px; gap: 4px;
}
.pkg-tab-btn {
    flex: 1; padding: 10px 6px; border: none; background: transparent; border-radius: 10px;
    font-family: inherit; font-size: .74rem; font-weight: 600;
    color: var(--gfx-muted); cursor: pointer; transition: all .2s; text-align: center;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
.pkg-tab-btn.active { background: var(--gfx-primary); color: #fff; box-shadow: 0 3px 10px rgba(2, 68, 66, .2); }
.pkg-tab-btn.is-featured.active { color: var(--gfx-accent); }
.pkg-mobile-item { display: none; }
.pkg-mobile-item.active { display: block; }

/* Pillar Deep-Dive Sections */
.pillar-section {
    padding: 78px 0;
    border-bottom: 1px solid var(--gfx-border-subtle);
    position: relative;
}
.pillar-section:nth-child(even) { background: var(--gfx-surface); }
.pillar-section:nth-child(odd)  { background: var(--gfx-surface-alt); }

.pillar-header { margin-bottom: 30px; }
.pillar-h2 {
    font-size: clamp(1.65rem, 3vw, 2.25rem);
    font-weight: 800; color: var(--gfx-primary); margin-bottom: 8px;
}
.pillar-tagline {
    font-size: .92rem; font-weight: 600; color: var(--gfx-ink-secondary);
    margin-bottom: 10px; display: block;
}
.pillar-desc {
    font-size: .94rem; color: var(--gfx-muted);
    line-height: 1.75; max-width: 820px; margin-bottom: 18px;
}
.pillar-keywords {
    display: inline-flex; align-items: center; gap: 8px; flex-wrap: wrap;
    background: var(--gfx-surface); border: 1px solid var(--gfx-border-subtle);
    padding: 6px 14px; border-radius: 999px; font-size: .76rem; color: var(--gfx-muted);
}
.pillar-keywords strong { color: var(--gfx-primary); }

.benefits-grid {
    display: grid; grid-template-columns: repeat(auto-fit, minmax(235px, 1fr));
    gap: 18px; margin-bottom: 28px;
}
.benefit-card {
    background: var(--gfx-surface); border: 1px solid var(--gfx-border-subtle);
    border-radius: var(--gfx-radius-md); padding: 22px 20px;
    transition: transform .24s var(--gfx-ease), border-color .24s ease, box-shadow .24s ease;
}
.benefit-card:hover {
    border-color: var(--gfx-primary); box-shadow: var(--gfx-shadow-sm);
    transform: translateY(-3px);
}
.benefit-card h4 {
    font-size: .92rem; font-weight: 700; color: var(--gfx-primary);
    display: flex; align-items: center; gap: 9px; margin-bottom: 8px;
}
.benefit-card h4 i { color: var(--gfx-success); font-size: .85rem; }
.benefit-card p { font-size: .83rem; color: var(--gfx-muted); line-height: 1.6; margin: 0; }

.process-box {
    background: var(--gfx-surface); border: 1px solid var(--gfx-border-subtle);
    border-radius: var(--gfx-radius-lg); padding: 28px; margin-bottom: 28px;
    box-shadow: var(--gfx-shadow-xs);
}
.process-box-title {
    font-size: 1rem; font-weight: 700; color: var(--gfx-primary); margin-bottom: 18px;
    display: flex; align-items: center; gap: 10px;
}
.process-steps-row {
    display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 18px;
}
.process-step-item { border-left: 3px solid var(--gfx-accent); padding-left: 14px; }
.process-step-name { font-size: .86rem; font-weight: 700; color: var(--gfx-primary); margin-bottom: 4px; }
.process-step-desc { font-size: .8rem; color: var(--gfx-muted); line-height: 1.55; margin: 0; }

.pillar-action-bar {
    display: flex; align-items: center; justify-content: space-between;
    flex-wrap: wrap; gap: 14px; padding-top: 22px;
    border-top: 1px solid var(--gfx-border-subtle);
}

.cta-price-block { text-align: right; }
.cta-price-label { font-size: .68rem; font-weight: 700; letter-spacing: .16em; text-transform: uppercase; color: rgba(255,255,255,.55); margin-bottom: 4px; }
.cta-price-amount { font-size: 2.3rem; font-weight: 800; color: var(--gfx-accent); line-height: 1; margin-bottom: 14px; }

/* Clean Service Filter Selector */
.srv-filter-select-wrap {
    position: relative;
    display: inline-flex;
    align-items: center;
    gap: 10px;
    flex: 1 1 280px;
    max-width: 380px;
    min-width: 0;
}
.srv-filter-select-label {
    font-size: .72rem;
    font-weight: 700;
    color: var(--gfx-muted-light);
    text-transform: uppercase;
    letter-spacing: .1em;
    white-space: nowrap;
}
.srv-filter-select-box {
    position: relative;
    flex: 1;
    min-width: 0;
}
.srv-filter-select {
    width: 100%;
    appearance: none;
    -webkit-appearance: none;
    -moz-appearance: none;
    background: #ffffff;
    border: 1.5px solid rgba(2, 68, 66, 0.16);
    border-radius: 999px;
    padding: 10px 40px 10px 16px;
    font-size: .88rem;
    font-weight: 600;
    color: #024442;
    font-family: inherit;
    cursor: pointer;
    outline: none;
    box-shadow: 0 4px 14px rgba(2, 68, 66, 0.05);
    transition: border-color .2s ease, box-shadow .2s ease;
    text-overflow: ellipsis;
}
.srv-filter-select:hover,
.srv-filter-select:focus {
    border-color: #024442;
    box-shadow: 0 0 0 3px rgba(182, 247, 99, 0.35);
}
.srv-filter-select-icon {
    position: absolute;
    right: 15px;
    top: 50%;
    transform: translateY(-50%);
    color: #024442;
    font-size: 12px;
    pointer-events: none;
}

@media (max-width: 767.98px) {
    .gfx-filter-bar { flex-direction: column; align-items: stretch; gap: 12px; }
    .srv-filter-select-wrap { max-width: 100%; width: 100%; flex: 1 1 auto; }
    .srv-show-row { background: var(--gfx-surface-muted); border-radius: 10px; padding: 8px 12px; width: 100%; }
    .srv-show-btns { flex: 1; }
    .srv-show-btn { flex: 1; }

    .pkg-desktop-row { display: none !important; }
    .pkg-mobile-wrap { display: block; }
    .pkg-mobile-item .gfx-pkg-card { transform: none !important; height: auto; }

    .pkg-section, .pillar-section { padding: 54px 0; }
    .pillar-action-bar { flex-direction: column; align-items: stretch; text-align: center; }
    .pillar-action-bar .gfx-btn { width: 100%; }
    .cta-price-block { text-align: left; margin-top: 20px; }
}
</style>

<div class="srv-page">

<!-- ════════ HERO SECTION (Unified Clean Editorial Header) ════════ -->
<section class="gfx-page-hero gfx-page-hero--centered">
    <div class="container gfx-page-hero__inner">
        <div data-aos="fade-up">
            <div class="gfx-eyebrow"><span class="gfx-eyebrow__dot"></span> What We Offer</div>
            <h1 class="gfx-page-hero__title">Complete Digital Solutions &amp;<br><span>Transparent Packages</span></h1>
            <p class="gfx-page-hero__sub">Explore our ready-to-order service packages and full-stack digital disciplines — from branding and websites to custom software, marketing, and AI automation.</p>
            <div class="gfx-page-hero__actions">
                <a href="#projectRequestModal" data-bs-toggle="modal" data-bs-target="#projectRequestModal" onclick="setModalService('General Project Inquiry', '', '')" class="gfx-btn gfx-btn--primary">
                    <span>Start a Project</span> <i class="fas fa-arrow-right"></i>
                </a>
                <?php if (!empty($data)): ?>
                <a href="#packages" class="gfx-btn gfx-btn--outline srv-smooth">
                    <i class="fas fa-tags"></i> <span>Explore Packages</span>
                </a>
                <?php endif; ?>
                <a href="<?= BASE_URL ?>portfolio" class="gfx-btn gfx-btn--outline">
                    <span>View Portfolio</span>
                </a>
            </div>
        </div>
    </div>
</section>

<!-- ════════ DISCOUNT TICKER STRIP ════════ -->
<?php if (!empty($discounts)): ?>
<div class="discount-strip">
    <div class="discount-track">
        <?php
        for ($r = 0; $r < 4; $r++):
            foreach ($discounts as $d):
                $disc_pct = isset($d['discount_percent']) ? floatval($d['discount_percent']) : 0;
                $disc_title = !empty($d['title']) ? $d['title'] : (!empty($d['name']) ? $d['name'] : 'Special Offer');
        ?>
        <div class="discount-chip">
            <span class="chip-pct"><?= $disc_pct ?>% OFF</span>
            <?= htmlspecialchars($disc_title) ?>
            <?php if (!empty($d['code'])): ?>&mdash; Code: <strong><?= htmlspecialchars($d['code']) ?></strong><?php endif; ?>
        </div>
        <?php endforeach; endfor; ?>
    </div>
</div>
<?php endif; ?>

<!-- ════════ STARTUP & BRAND LAUNCH PACKAGE BANNER ════════ -->
<section style="background: var(--gfx-surface-alt); padding: 40px 0 0;">
    <div class="container">
        <div class="gfx-cta-banner" style="padding: 32px 38px;" data-aos="fade-up">
            <div class="row align-items-center g-3 gfx-cta-banner__inner">
                <div class="col-lg-8">
                    <div class="gfx-eyebrow gfx-eyebrow--dark" style="margin-bottom: 12px;">
                        <i class="fas fa-gift"></i> Featured Bundle &bull; Startup Launch
                    </div>
                    <h2 class="gfx-cta-banner__title" style="font-size: clamp(1.35rem, 2.4vw, 1.85rem);">
                        Startup &amp; Brand Launch Package &mdash; <span>Grow Faster With Us</span>
                    </h2>
                    <p class="gfx-cta-banner__sub" style="font-size: .9rem;">
                        All-in-one bundle: Branding / Rebranding, General Business Website, Social Media Launch Kit &amp; SEO + 30-Day Support.
                    </p>
                </div>
                <div class="col-lg-4 text-lg-end">
                    <a href="<?= BASE_URL ?>onboard" class="gfx-btn gfx-btn--accent">
                        <span>View Package &amp; Onboard</span> <i class="fas fa-arrow-right"></i>
                    </a>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ════════ RECOVERED SERVICE PACKAGES OVERVIEW & FILTER ════════ -->
<?php if (!empty($data)): ?>
<section class="gfx-section gfx-section--alt" id="packages" style="border-top: none;">
    <div class="container">
        <div class="row mb-4 align-items-end">
            <div class="col-lg-6">
                <div class="gfx-eyebrow"><span class="gfx-eyebrow__dot"></span> Ready-To-Order Packages</div>
                <h2 class="gfx-section-title">Everything Your <span class="gfx-highlight">Brand Needs</span></h2>
            </div>
            <div class="col-lg-6">
                <p class="gfx-section-sub">
                    Filter by service below and jump straight to transparent pricing packages tailored to your project scope.
                </p>
            </div>
        </div>

        <div class="gfx-filter-bar">
            <div class="srv-filter-select-wrap">
                <label for="srvFilterSelect" class="srv-filter-select-label">Service:</label>
                <div class="srv-filter-select-box">
                    <select id="srvFilterSelect" class="srv-filter-select" aria-label="Filter services">
                        <option value="all" selected>All Services (<?= count($data) ?>)</option>
                        <?php foreach ($data as $sid => $s): ?>
                        <option value="srv-<?= $sid ?>"><?= htmlspecialchars($s['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <i class="fas fa-chevron-down srv-filter-select-icon" aria-hidden="true"></i>
                </div>
            </div>
            <div class="srv-show-row">
                <span class="srv-show-label">Show:</span>
                <div class="srv-show-btns">
                    <button type="button" class="srv-show-btn active" data-show="4">4</button>
                    <button type="button" class="srv-show-btn" data-show="8">8</button>
                    <button type="button" class="srv-show-btn" data-show="12">12</button>
                    <button type="button" class="srv-show-btn" data-show="all">All</button>
                </div>
            </div>
        </div>

        <div class="row g-4" id="overviewGrid">
            <?php $oi = 0; foreach ($data as $sid => $service):
                $icon      = !empty($service['icon']) ? $service['icon'] : $fallback_icons[$oi % count($fallback_icons)];
                $desc      = !empty($service['desc']) ? $service['desc'] : ($fallback_descs[$service['title']] ?? 'Professional service tailored to your business needs.');
                $pkg_count = count($service['packages']);
            ?>
            <div class="col-lg-3 col-md-6 srv-ov-col" data-aos="fade-up" data-service="srv-<?= $sid ?>" data-index="<?= $oi ?>">
                <div class="gfx-card gfx-card--interactive d-flex flex-column">
                    <div class="gfx-icon-box"><i class="fas <?= htmlspecialchars($icon) ?>"></i></div>
                    <div class="ov-title"><?= htmlspecialchars($service['title']) ?></div>
                    <div class="ov-desc"><?= htmlspecialchars($desc) ?></div>
                    <a href="#service-<?= $sid ?>" class="ov-link srv-smooth">Explore Packages <i class="fas fa-arrow-right"></i></a>
                    <div class="ov-pkg-count"><?= $pkg_count ?> package<?= $pkg_count !== 1 ? 's' : '' ?> available</div>
                </div>
            </div>
            <?php $oi++; endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- ════════ ACTIVE DISCOUNT CARDS ════════ -->
<?php if (!empty($discounts)): ?>
<section class="gfx-section" data-aos="fade-up">
    <div class="container">
        <div class="row mb-4 align-items-end">
            <div class="col-lg-5">
                <div class="gfx-eyebrow gfx-eyebrow--soft"><i class="fas fa-bookmark"></i> Limited Time Offers</div>
                <h2 class="gfx-section-title">Save More on <span class="gfx-highlight">Every Service</span></h2>
            </div>
            <div class="col-lg-7">
                <p class="gfx-section-sub">
                    Copy any active code below and paste it into the <strong>Discount Code</strong> field when submitting your project request.
                </p>
            </div>
        </div>
        <div class="row g-4">
            <?php foreach ($discounts as $d):
                $disc_pct   = isset($d['discount_percent']) ? floatval($d['discount_percent']) : 0;
                $disc_title = !empty($d['title']) ? $d['title'] : (!empty($d['name']) ? $d['name'] : 'Special Offer');
                $disc_desc  = !empty($d['description']) ? $d['description'] : 'Apply this discount to any eligible service package.';
            ?>
            <div class="col-lg-4 col-md-6" data-aos="fade-up">
                <div class="disc-card">
                    <div class="disc-pct"><?= $disc_pct ?>%</div>
                    <div class="disc-off">OFF Your Project</div>
                    <div class="disc-title"><?= htmlspecialchars($disc_title) ?></div>
                    <div class="disc-desc"><?= htmlspecialchars($disc_desc) ?></div>
                    <?php if (!empty($d['code'])): ?>
                    <div class="disc-code-wrap">
                        <div class="disc-code-label">Your Discount Code</div>
                        <div class="disc-code-row">
                            <span class="disc-code-val"><?= htmlspecialchars($d['code']) ?></span>
                            <button type="button" class="disc-copy-btn" onclick="copyCode('<?= htmlspecialchars(addslashes($d['code'])) ?>', this)">
                                <i class="fas fa-copy"></i> Copy
                            </button>
                        </div>
                    </div>
                    <div class="disc-use-hint">
                        <i class="fas fa-info-circle"></i>
                        Paste this code in the <em>Discount Code</em> field when submitting your request.
                    </div>
                    <?php endif; ?>
                    <?php if (!empty($d['expires_date']) && $d['expires_date'] !== '0000-00-00' && $d['expires_date'] !== '0000-00-00 00:00:00'): ?>
                    <div class="disc-expiry"><i class="far fa-clock me-1"></i> Expires <?= date('M d, Y', strtotime($d['expires_date'])) ?></div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- ════════ RECOVERED PACKAGE CARDS BY SERVICE (DATABASE-DRIVEN) ════════ -->
<?php if (!empty($data)): ?>
<?php $idx = 0; foreach ($data as $sid => $service):
    $idx++;
    $icon     = !empty($service['icon']) ? $service['icon'] : $fallback_icons[($idx - 1) % count($fallback_icons)];
    $desc     = !empty($service['desc']) ? $service['desc'] : ($fallback_descs[$service['title']] ?? '');
    $pkg_list = array_values($service['packages']);
?>
<section class="pkg-section" data-aos="fade-up" id="service-<?= $sid ?>">
    <div class="container">
        <div class="row mb-4 align-items-end g-3">
            <div class="col-lg-7">
                <div class="d-flex align-items-center gap-3 mb-2">
                    <div class="gfx-icon-box"><i class="fas <?= htmlspecialchars($icon) ?>"></i></div>
                    <span class="pkg-section-num mb-0">Package <?= str_pad($idx, 2, '0', STR_PAD_LEFT) ?></span>
                </div>
                <h2 class="pkg-section-title"><?= htmlspecialchars($service['title']) ?></h2>
                <?php if ($desc): ?><p class="pkg-section-desc"><?= htmlspecialchars($desc) ?></p><?php endif; ?>
            </div>
            <div class="col-lg-5 text-lg-end">
                <a href="#projectRequestModal"
                   data-bs-toggle="modal" data-bs-target="#projectRequestModal"
                   data-service="<?= htmlspecialchars($service['title']) ?>"
                   onclick="setModalService('<?= addslashes($service['title']) ?>', 'Custom Scope', '')"
                   class="gfx-btn gfx-btn--outline gfx-btn--sm">
                    <i class="fas fa-paper-plane"></i> <span>Need a custom scope?</span>
                </a>
            </div>
        </div>

        <?php if (!empty($pkg_list)): ?>
        <!-- Desktop Grid -->
        <div class="row align-items-stretch justify-content-center g-4 pkg-desktop-row">
            <?php foreach ($pkg_list as $pkg):
                $is_feat = !empty($pkg['is_featured']);
            ?>
            <div class="col-lg-4 col-md-6" data-aos="fade-up">
                <div class="gfx-pkg-card <?= $is_feat ? 'featured' : '' ?>">
                    <?php if ($is_feat): ?>
                    <div class="gfx-pkg-badge"><i class="fas fa-star me-1"></i> Most Popular</div>
                    <?php endif; ?>
                    <div class="gfx-pkg-name"><?= htmlspecialchars($pkg['name']) ?></div>
                    <?php if (!empty($pkg['price']) && $pkg['price'] > 0): ?>
                    <div class="gfx-pkg-price">
                        $<?= number_format($pkg['price']) ?><span> / project</span>
                    </div>
                    <?php else: ?>
                    <div class="gfx-pkg-price">
                        Custom<span> / quote</span>
                    </div>
                    <?php endif; ?>
                    <div class="gfx-pkg-divider"></div>
                    <ul class="gfx-pkg-features">
                        <?php foreach ($pkg['features'] as $ft): ?>
                        <li><i class="fas fa-check"></i><span><?= htmlspecialchars($ft) ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                    <div class="mt-auto">
                        <a href="#projectRequestModal"
                           data-bs-toggle="modal" data-bs-target="#projectRequestModal"
                           class="gfx-btn gfx-btn--block <?= $is_feat ? 'gfx-btn--accent' : 'gfx-btn--outline' ?>"
                           onclick="setModalService('<?= addslashes($service['title']) ?>', '<?= addslashes($pkg['name']) ?>', '<?= !empty($pkg['price']) && $pkg['price'] > 0 ? '$' . number_format($pkg['price']) : '' ?>')">
                            <span>Get Started</span> <i class="fas fa-arrow-right"></i>
                        </a>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- Mobile Tab Switcher -->
        <div class="pkg-mobile-wrap">
            <div class="pkg-tab-ribbon" role="tablist">
                <?php foreach ($pkg_list as $pi => $pkg):
                    $is_feat = !empty($pkg['is_featured']);
                ?>
                <button type="button"
                        class="pkg-tab-btn <?= $is_feat ? 'is-featured' : '' ?> <?= $pi === 0 ? 'active' : '' ?>"
                        onclick="switchPkg('<?= $sid ?>', <?= $pi ?>)">
                    <?= htmlspecialchars($pkg['name']) ?>
                </button>
                <?php endforeach; ?>
            </div>
            <?php foreach ($pkg_list as $pi => $pkg):
                $is_feat = !empty($pkg['is_featured']);
            ?>
            <div class="pkg-mobile-item <?= $pi === 0 ? 'active' : '' ?>" id="pkgitem-<?= $sid ?>-<?= $pi ?>">
                <div class="gfx-pkg-card <?= $is_feat ? 'featured' : '' ?>">
                    <?php if ($is_feat): ?>
                    <div class="gfx-pkg-badge"><i class="fas fa-star me-1"></i> Most Popular</div>
                    <?php endif; ?>
                    <div class="gfx-pkg-name"><?= htmlspecialchars($pkg['name']) ?></div>
                    <?php if (!empty($pkg['price']) && $pkg['price'] > 0): ?>
                    <div class="gfx-pkg-price">$<?= number_format($pkg['price']) ?><span> / project</span></div>
                    <?php else: ?>
                    <div class="gfx-pkg-price">Custom<span> / quote</span></div>
                    <?php endif; ?>
                    <div class="gfx-pkg-divider"></div>
                    <ul class="gfx-pkg-features">
                        <?php foreach ($pkg['features'] as $ft): ?>
                        <li><i class="fas fa-check"></i><span><?= htmlspecialchars($ft) ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                    <div class="mt-auto">
                        <a href="#projectRequestModal"
                           data-bs-toggle="modal" data-bs-target="#projectRequestModal"
                           class="gfx-btn gfx-btn--block <?= $is_feat ? 'gfx-btn--accent' : 'gfx-btn--outline' ?>"
                           onclick="setModalService('<?= addslashes($service['title']) ?>', '<?= addslashes($pkg['name']) ?>', '<?= !empty($pkg['price']) && $pkg['price'] > 0 ? '$' . number_format($pkg['price']) : '' ?>')">
                            <span>Get Started</span> <i class="fas fa-arrow-right"></i>
                        </a>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="gfx-card text-center py-5">
            <p class="gfx-section-sub mb-3">Custom scopes and enterprise retainers are available on request for <?= htmlspecialchars($service['title']) ?>.</p>
            <a href="#projectRequestModal" data-bs-toggle="modal" data-bs-target="#projectRequestModal"
               class="gfx-btn gfx-btn--primary"
               onclick="setModalService('<?= addslashes($service['title']) ?>', 'Custom Scope', '')">
                <span>Request Custom Quote</span> <i class="fas fa-arrow-right"></i>
            </a>
        </div>
        <?php endif; ?>
    </div>
</section>
<?php endforeach; ?>
<?php endif; ?>

<!-- ════════ CORE DISCIPLINES JUMP BAR & OVERVIEW ════════ -->
<section class="gfx-section gfx-section--alt" id="disciplines">
    <div class="container">
        <div class="row mb-4 align-items-end">
            <div class="col-lg-6">
                <div class="gfx-eyebrow"><span class="gfx-eyebrow__dot"></span> Core Disciplines</div>
                <h2 class="gfx-section-title">7 Integrated <span class="gfx-highlight">Capabilities</span></h2>
            </div>
            <div class="col-lg-6">
                <p class="gfx-section-sub">
                    Explore our full methodology, deliverables, and step-by-step execution across all seven core digital disciplines.
                </p>
            </div>
        </div>

        <div class="gfx-filter-bar" style="margin-bottom: 0; padding-bottom: 0; border-bottom: none;">
            <div class="gfx-filter-pills">
                <?php foreach ($core_pillars as $p_id => $pillar): ?>
                <a href="#<?= $p_id ?>" class="gfx-pill-btn srv-smooth">
                    <i class="fas <?= $pillar['icon'] ?>"></i>
                    <span><?= htmlspecialchars($pillar['title']) ?></span>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</section>

<!-- ════════ 7 CORE SERVICE PILLAR DEEP-DIVES ════════ -->
<div>
<?php foreach ($core_pillars as $p_id => $pillar): ?>
<section class="pillar-section" id="<?= $p_id ?>" data-aos="fade-up">
    <div class="container">
        <div class="pillar-header">
            <div class="d-flex align-items-center gap-3 mb-3">
                <div class="gfx-icon-box"><i class="fas <?= $pillar['icon'] ?>"></i></div>
                <span class="pkg-section-num mb-0">Discipline <?= $pillar['num'] ?></span>
            </div>
            <span class="pillar-tagline"><?= htmlspecialchars($pillar['tagline']) ?></span>
            <h2 class="pillar-h2"><?= htmlspecialchars($pillar['title']) ?></h2>
            <p class="pillar-desc"><?= htmlspecialchars($pillar['desc']) ?></p>
            <div class="pillar-keywords">
                <i class="fas fa-search" style="color: var(--gfx-primary);"></i>
                <strong>Target Expertise:</strong> <?= htmlspecialchars($pillar['keywords']) ?>
            </div>
        </div>

        <div class="benefits-grid">
            <?php foreach ($pillar['benefits'] as $b_title => $b_desc): ?>
            <div class="benefit-card">
                <h4><i class="fas fa-check-circle"></i> <?= htmlspecialchars($b_title) ?></h4>
                <p><?= htmlspecialchars($b_desc) ?></p>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="process-box">
            <div class="process-box-title">
                <i class="fas fa-stream"></i>
                <span>Our <?= htmlspecialchars($pillar['title']) ?> Delivery Process</span>
            </div>
            <div class="process-steps-row">
                <?php foreach ($pillar['process'] as $step_title => $step_desc): ?>
                <div class="process-step-item">
                    <div class="process-step-name"><?= htmlspecialchars($step_title) ?></div>
                    <p class="process-step-desc"><?= htmlspecialchars($step_desc) ?></p>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="pillar-action-bar">
            <div class="d-flex flex-wrap gap-3">
                <a href="#projectRequestModal"
                   data-bs-toggle="modal" data-bs-target="#projectRequestModal"
                   class="gfx-btn gfx-btn--primary"
                   onclick="setModalService('<?= addslashes($pillar['title']) ?>', 'Custom Scope', '')">
                    <span>Enquire About <?= htmlspecialchars($pillar['title']) ?></span>
                    <i class="fas fa-arrow-right"></i>
                </a>
                <?php if (!empty($data)): ?>
                <a href="#packages" class="gfx-btn gfx-btn--outline srv-smooth">
                    <i class="fas fa-tags"></i> <span>View Packages</span>
                </a>
                <?php endif; ?>
            </div>
            <div>
                <a href="<?= BASE_URL ?>contact" class="ov-link">
                    <i class="fas fa-comments"></i> Need an enterprise consultation? Contact us
                </a>
            </div>
        </div>
    </div>
</section>
<?php endforeach; ?>
</div>

<!-- ════════ BOTTOM CTA BANNER ════════ -->
<div class="container my-5">
    <div class="gfx-cta-banner" data-aos="zoom-in">
        <div class="row align-items-center gfx-cta-banner__inner">
            <div class="col-lg-8">
                <h2 class="gfx-cta-banner__title">Ready to fix, enhance, and scale your <span>digital presence?</span></h2>
                <p class="gfx-cta-banner__sub">Graphicafix brings branding, websites, custom software, digital marketing, and AI automation together under one agile roof.</p>
            </div>
            <div class="col-lg-4">
                <div class="cta-price-block">
                    <div class="cta-price-label">Packages Starting From</div>
                    <div class="cta-price-amount">$250</div>
                    <a href="#projectRequestModal"
                       data-bs-toggle="modal"
                       data-bs-target="#projectRequestModal"
                       class="gfx-btn gfx-btn--accent"
                       onclick="setModalService('General Project Inquiry', '', '')">
                        <span>Start Your Project</span> <i class="fas fa-arrow-right"></i>
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

</div><!-- /.srv-page -->

<script>
// ── Pass service/package into modal ───────────────────────────────────────────
function setModalService(service, pkg, price) {
    const svcField = document.getElementById('modal_service_type');
    const pkgField = document.getElementById('modal_package_name');
    const prcField = document.getElementById('modal_package_price');
    if (svcField) svcField.value = service;
    if (pkgField) pkgField.value = pkg;
    if (prcField) prcField.value = price;

    const typeSelect = document.getElementById('projectType');
    if (typeSelect && service) {
        [...typeSelect.options].forEach(opt => {
            if (opt.text.toLowerCase().includes(service.toLowerCase().split(' ')[0])) {
                opt.selected = true;
            }
        });
    }

    const subtitle = document.querySelector('#projectRequestModal .modal-subtitle');
    if (subtitle) {
        if (pkg) {
            subtitle.textContent = `${service} — ${pkg}${price ? ' (' + price + ')' : ''}`;
        } else if (service) {
            subtitle.textContent = `${service}`;
        } else {
            subtitle.textContent = "Let's bring your vision to life";
        }
    }
}

// ── Mobile package tab switcher ───────────────────────────────────────────────
function switchPkg(sid, idx) {
    document.querySelectorAll('[id^="pkgitem-' + sid + '-"]').forEach(el => el.classList.remove('active'));
    document.querySelectorAll('#service-' + sid + ' .pkg-tab-btn').forEach(el => el.classList.remove('active'));
    const item = document.getElementById('pkgitem-' + sid + '-' + idx);
    const tabs = document.querySelectorAll('#service-' + sid + ' .pkg-tab-btn');
    if (item) item.classList.add('active');
    if (tabs[idx]) tabs[idx].classList.add('active');
}

// ── Smooth scroll for anchor links ────────────────────────────────────────────
document.querySelectorAll('.srv-smooth').forEach(a => {
    a.addEventListener('click', e => {
        const href = a.getAttribute('href');
        if (!href || !href.startsWith('#') || href === '#projectRequestModal') return;
        const target = document.querySelector(href);
        if (target) {
            e.preventDefault();
            target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    });
});

// ── Filter + show limit for Packages Overview Grid ────────────────────────────
const ovCols = document.querySelectorAll('.srv-ov-col');
let currentFilter = 'all';
let currentShow   = 4;

function applyGrid() {
    if (!ovCols.length) return;
    let visible = 0;
    ovCols.forEach(col => {
        const match = currentFilter === 'all' || col.dataset.service === currentFilter;
        const fits  = currentShow === 'all' || visible < currentShow;
        if (match && fits) { col.style.display = ''; visible++; }
        else               { col.style.display = 'none'; }
    });
}

const srvFilterSelect = document.getElementById('srvFilterSelect');
if (srvFilterSelect) {
    srvFilterSelect.addEventListener('change', () => {
        currentFilter = srvFilterSelect.value || 'all';
        applyGrid();
    });
}

document.querySelectorAll('.srv-show-btn').forEach(btn => {
    btn.addEventListener('click', () => {
        document.querySelectorAll('.srv-show-btn').forEach(b => b.classList.remove('active'));
        btn.classList.add('active');
        currentShow = btn.dataset.show === 'all' ? 'all' : parseInt(btn.dataset.show, 10);
        applyGrid();
    });
});

applyGrid();

// ── Copy discount code ────────────────────────────────────────────────────────
function copyCode(code, el) {
    navigator.clipboard.writeText(code).then(() => {
        const orig = el.innerHTML;
        el.innerHTML = '<i class="fas fa-check"></i> Copied!';
        el.style.background = 'rgba(182, 247, 99, 0.38)';
        setTimeout(() => { el.innerHTML = orig; el.style.background = ''; }, 2200);
    });
}
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>
