<?php
/**
 * admin/vendor_login.php
 * Print Vendor Partner Login Interface
 * Bilingual (English & Urdu) Support with Graphicafix Global Design
 */

require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/print_db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Redirect if already logged in as vendor
if (!empty($_SESSION['vendor_logged_in']) && !empty($_SESSION['vendor_id'])) {
    header("Location: print_vendor_portal.php");
    exit;
}

if (isset($conn) && $conn instanceof mysqli) {
    init_print_database($conn);
}
?>
<!DOCTYPE html>
<html lang="en" id="htmlRoot">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Print Vendor Portal — Graphicafix</title>
    <meta name="theme-color" content="#024442">
    <link rel="icon" type="image/png" href="<?= BASE_URL ?>assets/images/icon.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Noto+Nastaliq+Urdu:wght@400;600;700&family=Poppins:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/design-system.css?v=<?= filemtime(__DIR__ . '/../assets/css/design-system.css') ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/auth.css?v=<?= filemtime(__DIR__ . '/../assets/css/auth.css') ?>">
    <style>
        .quick-vendor-pills {
            margin-top: 22px;
            padding-top: 18px;
            border-top: 1px dashed var(--gfx-border-subtle);
        }
        .vendor-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: var(--gfx-surface-alt);
            border: 1px solid var(--gfx-border-subtle);
            padding: 5px 11px;
            border-radius: 999px;
            font-size: 0.74rem;
            font-weight: 600;
            color: var(--gfx-ink-secondary);
            cursor: pointer;
            transition: all 0.18s ease;
            margin: 3px 3px 3px 0;
            font-family: inherit;
        }
        .vendor-pill i { color: var(--gfx-primary); }
        .vendor-pill:hover {
            background: var(--gfx-primary-soft);
            border-color: var(--gfx-primary);
            color: var(--gfx-primary);
        }
    </style>
</head>
<body class="gfx-auth-body">

<header class="gfx-auth-topbar">
    <a href="<?= BASE_URL ?>" class="gfx-auth-brand" aria-label="Graphicafix Home">
        <img src="<?= BASE_URL ?>assets/images/logo-secondary.png" alt="Graphicafix">
    </a>
    <div style="display:flex; align-items:center; gap:10px;">
        <div class="gfx-auth-lang-bar">
            <button type="button" class="gfx-auth-lang-btn active" id="btnEn" onclick="switchLang('en')">English</button>
            <button type="button" class="gfx-auth-lang-btn" id="btnUr" onclick="switchLang('ur')">اردو</button>
        </div>
        <a href="<?= BASE_URL ?>" class="gfx-auth-back">
            <i class="fas fa-arrow-left"></i>
            <span>Home</span>
        </a>
    </div>
</header>

<main class="gfx-auth-main">
    <div class="gfx-auth-card">
        <div class="gfx-auth-head">
            <h1 class="gfx-auth-title" id="tTitle">Vendor Rate Portal</h1>
            <p class="gfx-auth-sub" id="tSub">Graphicafix Commercial Printing Network</p>
        </div>

        <div id="loginAlert" class="gfx-auth-alert gfx-auth-alert--danger" style="display:none;" role="alert"></div>

        <form id="vendorLoginForm" onsubmit="handleVendorLogin(event)">
            <div class="gfx-auth-field">
                <label for="loginInput" class="gfx-label" id="tPhoneLabel">Phone Number / WhatsApp / Email</label>
                <input type="text" id="loginInput" class="gfx-input" placeholder="e.g. 03001234567" autocomplete="username" required autofocus>
            </div>

            <div class="gfx-auth-field">
                <label for="loginPassword" class="gfx-label" id="tPassLabel">Password</label>
                <div class="gfx-auth-pass-wrap">
                    <input type="password" id="loginPassword" class="gfx-input" placeholder="••••••••" autocomplete="current-password" required>
                    <button type="button" class="gfx-auth-eye" onclick="toggleVendorPass(this)" aria-label="Toggle password visibility">
                        <i class="fas fa-eye"></i>
                    </button>
                </div>
            </div>

            <button type="submit" id="btnLoginSubmit" class="gfx-btn gfx-btn--primary gfx-btn--block gfx-btn--lg" style="margin-top: 8px;">
                <span id="tBtnSignIn">Sign In to Update Prices</span>
                <i class="fas fa-arrow-right"></i>
            </button>
        </form>

        <div class="quick-vendor-pills">
            <div style="font-size: 0.74rem; font-weight: 700; color: var(--gfx-muted); margin-bottom: 8px;" id="tDemoTitle">
                <i class="fas fa-bolt" style="color: #d97706;"></i> 1-Click Demo Vendors:
            </div>
            <div style="display:flex; flex-wrap:wrap;">
                <button type="button" class="vendor-pill" onclick="quickFill('03001234567', 'vendor123')">
                    <i class="fas fa-industry"></i> Al-Madina Print
                </button>
                <button type="button" class="vendor-pill" onclick="quickFill('03219876543', 'vendor123')">
                    <i class="fas fa-print"></i> Royal Offset
                </button>
                <button type="button" class="vendor-pill" onclick="quickFill('03335557799', 'vendor123')">
                    <i class="fas fa-shipping-fast"></i> FastTrack Express
                </button>
                <button type="button" class="vendor-pill" onclick="quickFill('03452223344', 'vendor123')">
                    <i class="fas fa-box"></i> Apex Packaging
                </button>
            </div>
        </div>
    </div>

    <div class="gfx-auth-switcher">
        <a href="login.php"><i class="fas fa-arrow-left"></i> Back to Login</a>
    </div>
</main>

<script>
function toggleVendorPass(btn) {
    const inp = document.getElementById('loginPassword');
    const icon = btn.querySelector('i');
    const isPass = inp.type === 'password';
    inp.type = isPass ? 'text' : 'password';
    icon.className = isPass ? 'fas fa-eye-slash' : 'fas fa-eye';
}
let CURRENT_LANG = localStorage.getItem('graphicafix_vendor_lang') || 'en';

const TRANSLATIONS = {
    en: {
        title: "Vendor Rate Portal",
        sub: "Graphicafix Commercial Printing Network",
        phoneLabel: "Phone Number / WhatsApp / Email",
        phonePlaceholder: "e.g. 03001234567",
        passLabel: "Password",
        btnSignIn: "Sign In to Update Prices",
        demoTitle: "<i class='fas fa-bolt text-warning'></i> 1-Click Demo Vendors:",
        signingIn: "Verifying credentials..."
    },
    ur: {
        title: "پرنٹ وینڈر پورٹل",
        sub: "گرافیکافکس پرنٹنگ نیٹ ورک — ریٹ لسٹ و قیمتیں",
        phoneLabel: "فون نمبر / واٹس ایپ یا ای میل",
        phonePlaceholder: "مثلاً 03001234567",
        passLabel: "پاس ورڈ درج کریں",
        btnSignIn: "لاگ اِن کریں اور ریٹس تبدیل کریں",
        demoTitle: "<i class='fas fa-bolt text-warning'></i> ٹیسٹنگ کے لیے وینڈر منتخب کریں:",
        signingIn: "تصدیق کی جا رہی ہے..."
    }
};

document.addEventListener("DOMContentLoaded", () => {
    switchLang(CURRENT_LANG);
});

function switchLang(lang) {
    CURRENT_LANG = lang;
    localStorage.setItem('graphicafix_vendor_lang', lang);

    const body = document.body;
    const btnEn = document.getElementById("btnEn");
    const btnUr = document.getElementById("btnUr");

    if (lang === 'ur') {
        body.classList.add('lang-ur');
        btnUr.classList.add('active');
        btnEn.classList.remove('active');
    } else {
        body.classList.remove('lang-ur');
        btnEn.classList.add('active');
        btnUr.classList.remove('active');
    }

    const t = TRANSLATIONS[lang];
    document.getElementById("tTitle").innerText = t.title;
    document.getElementById("tSub").innerText = t.sub;
    document.getElementById("tPhoneLabel").innerText = t.phoneLabel;
    document.getElementById("loginInput").placeholder = t.phonePlaceholder;
    document.getElementById("tPassLabel").innerText = t.passLabel;
    document.getElementById("tBtnSignIn").innerText = t.btnSignIn;
    document.getElementById("tDemoTitle").innerHTML = t.demoTitle;
}

function quickFill(phone, pass) {
    document.getElementById("loginInput").value = phone;
    document.getElementById("loginPassword").value = pass;
    document.getElementById("btnLoginSubmit").click();
}

async function handleVendorLogin(e) {
    e.preventDefault();
    const alertBox = document.getElementById("loginAlert");
    alertBox.style.display = "none";

    const btn = document.getElementById("btnLoginSubmit");
    const originalText = document.getElementById("tBtnSignIn").innerText;
    btn.disabled = true;
    btn.innerHTML = `<i class="fas fa-spinner fa-spin"></i> ${TRANSLATIONS[CURRENT_LANG].signingIn}`;

    const formData = new FormData();
    formData.append("action", "vendor_login");
    formData.append("login_input", document.getElementById("loginInput").value.trim());
    formData.append("password", document.getElementById("loginPassword").value.trim());

    try {
        const res = await fetch("../api/print_vendor_api.php", {
            method: "POST",
            body: formData
        });
        const json = await res.json();

        if (json.success) {
            window.location.href = json.redirect_url;
        } else {
            alertBox.style.display = "block";
            alertBox.innerText = (CURRENT_LANG === 'ur' && json.message_ur) ? json.message_ur : json.message;
            btn.disabled = false;
            btn.innerHTML = `<i class="fas fa-sign-in-alt"></i> <span id="tBtnSignIn">${originalText}</span>`;
        }
    } catch (err) {
        alertBox.style.display = "block";
        alertBox.innerText = "Connection error. Please try again.";
        btn.disabled = false;
        btn.innerHTML = `<i class="fas fa-sign-in-alt"></i> <span id="tBtnSignIn">${originalText}</span>`;
    }
}
</script>
</body>
</html>