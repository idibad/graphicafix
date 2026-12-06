<?php 
require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/functions.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$login_input = '';
$error_message = '';
$reset_success = '';
$reset_error = '';

// Check session expired or deactivated notice
if (isset($_GET['expired']) && $_GET['expired'] == '1') {
    $error_message = 'Your session has expired due to inactivity. Please sign in again.';
} elseif (isset($_GET['error']) && $_GET['error'] === 'deactivated') {
    $error_message = 'Your account has been deactivated. Please contact support.';
}

// Redirect if already logged in (unless displaying an expired notice)
if (!empty($_SESSION['user_id']) && empty($_GET['expired'])) {
    header("Location: index.php");
    exit();
}

// ==============================================================================
// 1. LOGIN LOGIC
// ==============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    $login_input = trim($_POST['login_input'] ?? '');
    $password = trim($_POST['password'] ?? '');
    $remember_me = !empty($_POST['remember_me']);

    if (!gfx_verify_csrf(false)) {
        $error_message = 'Invalid security token. Please refresh and try again.';
    } elseif (function_exists('gfx_check_rate_limit') && !gfx_check_rate_limit($conn, 'admin_login', 10, 900)) {
        $error_message = 'Too many login attempts. Please wait 15 minutes and try again.';
    } elseif (strlen($password) < 8) {
        $error_message = 'Invalid username, email, or password.';
    } else {
        $search_alias = ($login_input === 'ibad') ? 'ibadshalmany' : $login_input;
        $stmt = $conn->prepare("SELECT user_id, password, username, status FROM users WHERE username = ? OR username = ? OR email = ?");
        $stmt->bind_param("sss", $login_input, $search_alias, $login_input);
        $stmt->execute();
        $stmt->store_result();

        if ($stmt->num_rows >= 1) {
            $stmt->bind_result($user_id, $hashed_password, $username, $status);
            $found_user = false;
            $is_deactivated_account = false;

            while ($stmt->fetch()) {
                if (password_verify($password, $hashed_password)) {
                    $found_user = true;
                    $user_status = strtolower(trim($status ?? 'active'));
                    
                    if ($user_status !== 'active') {
                        $is_deactivated_account = true;
                        break;
                    }

                    // Prevent session fixation
                    session_regenerate_id(true);
                    // Rotate CSRF token on privilege escalation
                    unset($_SESSION['_csrf_token'], $_SESSION['csrf_token']);
                    gfx_csrf_token();

                    logLogin($conn, $user_id, 'success');
                    logActivity($conn, 'login_success', "User logged into admin portal", 'user', $user_id, $user_id, $username);

                    $_SESSION['user_id'] = $user_id;
                    $_SESSION['username'] = $username;

                    if ($remember_me && function_exists('createRememberToken')) {
                        createRememberToken($conn, $user_id);
                        $_SESSION['remember_me'] = true;
                    } else if (function_exists('clearRememberToken')) {
                        clearRememberToken($conn);
                        unset($_SESSION['remember_me']);
                    }

                    $updateStmt = $conn->prepare("UPDATE users SET last_login = NOW() WHERE user_id = ?");
                    $updateStmt->bind_param("i", $user_id);
                    $updateStmt->execute();
                    $updateStmt->close();

                    header("Location: index.php");
                    exit();
                }
            }

            if ($is_deactivated_account) {
                logLogin($conn, NULL, 'failed');
                logActivity($conn, 'login_failed', "Login failed: Account deactivated for '$login_input'", 'user', null, null, $login_input, 'guest');
                $error_message = 'Your account has been deactivated. Please contact support.';
            } else if (!$found_user && empty($error_message)) {
                logLogin($conn, NULL, 'failed');
                logActivity($conn, 'login_failed', "Login failed: Incorrect password for '$login_input'", 'user', null, null, $login_input, 'guest');
                $error_message = 'Invalid username, email, or password.';
            }
        } else {
            logLogin($conn, NULL, 'failed');
            logActivity($conn, 'login_failed', "Login failed: User not found for '$login_input'", 'user', null, null, $login_input, 'guest');
            $error_message = 'Invalid username, email, or password.';
        }
        $stmt->close();
    }
}

// ==============================================================================
// 2. FORGOT PASSWORD LOGIC
// ==============================================================================
if (isset($conn) && $conn instanceof mysqli) {
    @$conn->query("CREATE TABLE IF NOT EXISTS password_resets (
        id INT AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(255) NOT NULL,
        token VARCHAR(255) NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_reset'])) {
    $reset_email = trim($_POST['reset_email'] ?? '');
    
    if (!gfx_verify_csrf(false)) {
        $reset_error = 'Invalid security token. Please refresh and try again.';
    } elseif (function_exists('gfx_check_rate_limit') && !gfx_check_rate_limit($conn, 'admin_password_reset', 5, 900)) {
        $reset_error = 'Too many password reset requests. Please try again later.';
    } elseif (filter_var($reset_email, FILTER_VALIDATE_EMAIL)) {
        $stmt = $conn->prepare("SELECT user_id FROM users WHERE email = ? AND (status = 'active' OR status IS NULL)");
        $stmt->bind_param("s", $reset_email);
        $stmt->execute();
        
        if ($stmt->get_result()->num_rows > 0) {
            $token = bin2hex(random_bytes(32));
            
            $del_pr = $conn->prepare("DELETE FROM password_resets WHERE email = ?");
            $del_pr->bind_param("s", $reset_email);
            $del_pr->execute();
            $del_pr->close();
            
            $insert = $conn->prepare("INSERT INTO password_resets (email, token) VALUES (?, ?)");
            $insert->bind_param("ss", $reset_email, $token);
            $insert->execute();
            $insert->close();
            
            $resetLink = "https://graphicafix.com/reset_password.php?token=" . urlencode($token);

            $html_content = "<!DOCTYPE html><html><head><meta charset='utf-8'></head>
            <body style='margin:0;padding:0;background:#f4f6f8;font-family:Arial,sans-serif;'>
            <div style='max-width:580px;margin:36px auto;'>
                <div style='background:#024442;border-radius:16px 16px 0 0;padding:32px 40px;text-align:center;'>
                    <img src='https://graphicafix.com/images/logo.png' alt='Graphicafix' style='height:36px;margin-bottom:15px;'>
                    <h1 style='margin:0;color:#fff;font-size:1.45rem;font-weight:700;'>Password Reset</h1>
                </div>
                <div style='background:#fff;padding:32px 40px; font-size:15px; color:#333; line-height:1.7; text-align:center;'>
                    <p style='margin:0 0 20px;'>We received a request to reset your password. Click the button below to choose a new one. This link will expire in 24 hours.</p>
                    <a href='$resetLink' style='display:inline-block;background:#024442;color:#fff;text-decoration:none;padding:14px 32px;border-radius:8px;font-weight:bold;font-size:15px;'>Reset Password</a>
                    <p style='margin:24px 0 0;font-size:13px;color:#888;'>If you did not request this, please ignore this email. Your password will remain unchanged.</p>
                </div>
            </div></body></html>";
            
            $headers = "MIME-Version: 1.0\r\n";
            $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
            $headers .= "From: Graphicafix <noreply@graphicafix.com>\r\n";

            @mail($reset_email, "Reset Your Graphicafix Password", $html_content, $headers);
        }
        $stmt->close();
        // Generic response prevents email enumeration
        $reset_success = "If an active account is registered with that email address, a password reset link has been sent.";
    } else {
        $reset_error = "Please enter a valid email address.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Sign In | Graphicafix</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#024442">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<meta name="apple-mobile-web-app-title" content="Graphicafix">
<link rel="manifest" href="<?= BASE_URL ?>manifest.json">
<link rel="icon" type="image/png" href="<?= BASE_URL ?>assets/images/pwa/icon-192.png">
<link rel="apple-touch-icon" sizes="180x180" href="<?= BASE_URL ?>assets/images/pwa/apple-touch-icon-180.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link rel="stylesheet" href="<?= BASE_URL ?>assets/css/design-system.css?v=<?= filemtime(__DIR__ . '/../assets/css/design-system.css') ?>">
<link rel="stylesheet" href="<?= BASE_URL ?>assets/css/auth.css?v=<?= filemtime(__DIR__ . '/../assets/css/auth.css') ?>">
<script defer src="<?= BASE_URL ?>assets/js/pwa-install.js?v=1"></script>
</head>
<body class="gfx-auth-body">

<header class="gfx-auth-topbar">
    <a href="<?= BASE_URL ?>" class="gfx-auth-brand" aria-label="Graphicafix Home">
        <img src="<?= BASE_URL ?>assets/images/logo-secondary.png" alt="Graphicafix">
    </a>
    <a href="<?= BASE_URL ?>" class="gfx-auth-back">
        <i class="fas fa-arrow-left"></i>
        <span>Back to Website</span>
    </a>
</header>

<main class="gfx-auth-main">
    <div class="gfx-auth-card">

        <?php if (!empty($error_message) || !empty($reset_error)): ?>
        <div class="gfx-auth-alert gfx-auth-alert--danger" role="alert">
            <i class="fas fa-exclamation-circle"></i>
            <span><?= htmlspecialchars($error_message ?: $reset_error) ?></span>
        </div>
        <?php endif; ?>

        <?php if (!empty($reset_success)): ?>
        <div class="gfx-auth-alert gfx-auth-alert--success" role="status">
            <i class="fas fa-check-circle"></i>
            <span><?= htmlspecialchars($reset_success) ?></span>
        </div>
        <?php endif; ?>

        <!-- ── SIGN IN VIEW ── -->
        <div id="loginBlock" style="<?= isset($_POST['request_reset']) ? 'display:none;' : '' ?>">
            <div class="gfx-auth-head">
                <h1 class="gfx-auth-title">Welcome <span class="gfx-highlight">Back</span></h1>
                <p class="gfx-auth-sub">Sign in to access your Graphicafix account.</p>
            </div>

            <form method="POST" id="adminLoginForm">
                <?= gfx_csrf_field() ?>
                <input type="hidden" name="login" value="1">

                <div class="gfx-auth-field">
                    <label for="loginInput" class="gfx-label">Username or Email</label>
                    <input type="text"
                           id="loginInput"
                           name="login_input"
                           placeholder="you@graphicafix.com"
                           value="<?= htmlspecialchars($login_input ?? '') ?>"
                           class="gfx-input <?= !empty($error_message) ? 'gfx-auth-input-error' : '' ?>"
                           autocomplete="username"
                           required
                           autofocus>
                </div>

                <div class="gfx-auth-field">
                    <div class="gfx-auth-label-row">
                        <label for="passwordInput" class="gfx-label">Password</label>
                        <a href="javascript:void(0)" onclick="toggleForms()" class="gfx-auth-link">Forgot Password?</a>
                    </div>
                    <div class="gfx-auth-pass-wrap">
                        <input type="password"
                               id="passwordInput"
                               name="password"
                               placeholder="Enter your password"
                               class="gfx-input <?= !empty($error_message) ? 'gfx-auth-input-error' : '' ?>"
                               autocomplete="current-password"
                               required>
                        <button type="button" id="togglePassword" class="gfx-auth-eye" aria-label="Toggle password visibility">
                            <i class="fas fa-eye"></i>
                        </button>
                    </div>
                    <div id="capsHint" class="gfx-caps-hint" aria-live="polite">
                        <i class="fas fa-exclamation-triangle"></i>
                        <span>Caps Lock is on</span>
                    </div>
                </div>

                <div class="gfx-auth-remember">
                    <label class="gfx-auth-check" for="rememberMe">
                        <input type="checkbox" name="remember_me" id="rememberMe" value="1">
                        <span>Keep me signed in</span>
                    </label>
                </div>

                <button type="submit" name="login" value="1" id="loginSubmitBtn" class="gfx-btn gfx-btn--primary gfx-btn--block gfx-btn--lg">
                    <span>Sign In</span>
                    <i class="fas fa-arrow-right"></i>
                </button>
            </form>
        </div>

        <!-- ── FORGOT PASSWORD VIEW ── -->
        <div id="forgotBlock" style="<?= isset($_POST['request_reset']) ? '' : 'display:none;' ?>">
            <div class="gfx-auth-head">
                <h1 class="gfx-auth-title">Reset <span class="gfx-highlight">Password</span></h1>
                <p class="gfx-auth-sub">Enter your registered email and we'll send you a secure 24-hour reset link.</p>
            </div>

            <form method="POST" id="forgotForm">
                <?= gfx_csrf_field() ?>
                <input type="hidden" name="request_reset" value="1">

                <div class="gfx-auth-field">
                    <label for="resetEmailInput" class="gfx-label">Email Address</label>
                    <input type="email"
                           id="resetEmailInput"
                           name="reset_email"
                           class="gfx-input <?= !empty($reset_error) ? 'gfx-auth-input-error' : '' ?>"
                           placeholder="you@graphicafix.com"
                           autocomplete="email"
                           required>
                </div>

                <button type="submit" name="request_reset" value="1" id="resetSubmitBtn" class="gfx-btn gfx-btn--primary gfx-btn--block gfx-btn--lg">
                    <span>Send Reset Link</span>
                    <i class="fas fa-paper-plane"></i>
                </button>

                <div class="text-center" style="margin-top: 18px;">
                    <a href="javascript:void(0)" onclick="toggleForms()" class="gfx-auth-link" style="display:inline-flex; align-items:center; gap:6px; color:var(--gfx-muted);">
                        <i class="fas fa-arrow-left"></i>
                        <span>Back to Sign In</span>
                    </a>
                </div>
            </form>
        </div>
    </div>
</main>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const togglePassword = document.getElementById('togglePassword');
    const passwordInput  = document.getElementById('passwordInput');
    const capsHint       = document.getElementById('capsHint');
    const loginForm      = document.getElementById('adminLoginForm');
    const loginBtn       = document.getElementById('loginSubmitBtn');
    const forgotForm     = document.getElementById('forgotForm');
    const resetBtn       = document.getElementById('resetSubmitBtn');

    if (togglePassword && passwordInput) {
        const icon = togglePassword.querySelector('i');
        togglePassword.addEventListener('click', function () {
            const isPassword = passwordInput.getAttribute('type') === 'password';
            passwordInput.setAttribute('type', isPassword ? 'text' : 'password');
            icon.className = isPassword ? 'fas fa-eye-slash' : 'fas fa-eye';
        });
    }

    if (passwordInput && capsHint) {
        const checkCaps = (e) => {
            if (typeof e.getModifierState === 'function') {
                capsHint.classList.toggle('show', e.getModifierState('CapsLock'));
            }
        };
        passwordInput.addEventListener('keydown', checkCaps);
        passwordInput.addEventListener('keyup', checkCaps);
        passwordInput.addEventListener('blur', () => capsHint.classList.remove('show'));
    }

    if (loginForm && loginBtn) {
        loginForm.addEventListener('submit', function (e) {
            if (!loginForm.checkValidity()) return;
            setTimeout(function () {
                if (e.defaultPrevented) return;
                loginBtn.disabled = true;
                loginBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> <span>Signing in...</span>';
            }, 0);
        });
    }

    if (forgotForm && resetBtn) {
        forgotForm.addEventListener('submit', function (e) {
            if (!forgotForm.checkValidity()) return;
            setTimeout(function () {
                if (e.defaultPrevented) return;
                resetBtn.disabled = true;
                resetBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> <span>Sending link...</span>';
            }, 0);
        });
    }
});

function toggleForms() {
    const loginBlock  = document.getElementById('loginBlock');
    const forgotBlock = document.getElementById('forgotBlock');

    document.querySelectorAll('.gfx-auth-alert').forEach(a => a.style.display = 'none');

    if (loginBlock.style.display === 'none') {
        loginBlock.style.display = 'block';
        forgotBlock.style.display = 'none';
    } else {
        loginBlock.style.display = 'none';
        forgotBlock.style.display = 'block';
        const emailField = document.getElementById('resetEmailInput');
        if (emailField) emailField.focus();
    }
}
</script>

<?php
if (isset($conn) && $conn instanceof mysqli) {
    @$conn->close();
}
?>
<script src="../assets/js/form-validator.js"></script>
</body>
</html>
