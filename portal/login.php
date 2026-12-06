<?php
require_once __DIR__ . '/config.php';
// functions.php is included via config.php when loaded from main core
if (!function_exists('logLogin') && file_exists(__DIR__ . '/../core/functions.php')) {
    require_once __DIR__ . '/../core/functions.php';
}

$login_input = '';
$error_message = '';

if (isset($_GET['expired']) && $_GET['expired'] == '1') {
    $error_message = 'Your session has expired due to inactivity. Please sign in again.';
}

// Redirect if already logged in (unless displaying an expired notice)
if (!empty($_SESSION['user_id']) && empty($_GET['expired'])) {
    header("Location: index.php");
    exit();
}

if (isset($_POST['login'])) {
    $login_input = trim($_POST['login_input']);
    $password = trim($_POST['password']);
    $remember_me = !empty($_POST['remember_me']);

    if (strlen($password) < 4) {
        $error_message = 'Please enter your account password.';
    } else {
        $stmt = $conn->prepare("SELECT user_id, password, username, role, name, status FROM users WHERE username = ? OR email = ?");
        $stmt->bind_param("ss", $login_input, $login_input);
        $stmt->execute();
        $stmt->store_result();

        if ($stmt->num_rows >= 1) {
            $stmt->bind_result($user_id, $hashed_password, $username, $role, $name, $status);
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

                    $role_lower = strtolower(trim($role ?? ''));
                    
                    // Allow students, teachers, admins, and PMs
                    if (in_array($role_lower, ['student', 'teacher', 'admin', 'pm'])) {
                        if (function_exists('logLogin')) {
                            logLogin($conn, $user_id, 'success');
                        }
                        if (function_exists('logActivity')) {
                            logActivity($conn, 'portal_login_success', "User '$username' logged into portal", 'user', $user_id, $user_id, $username, $role_lower);
                        }

                        $_SESSION['user_id'] = $user_id;
                        $_SESSION['username'] = $username;
                        $_SESSION['role'] = $role_lower;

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
                    } else {
                        $error_message = 'This portal is restricted to Students and Teachers.';
                    }
                }
            }

            if ($is_deactivated_account) {
                if (function_exists('logLogin')) logLogin($conn, NULL, 'failed');
                if (function_exists('logActivity')) logActivity($conn, 'portal_login_failed', "Portal login failed: Deactivated account '$login_input'", 'user', null, null, $login_input, 'guest');
                $error_message = 'Your account has been deactivated. Please contact support.';
            } else if (!$found_user && empty($error_message)) {
                if (function_exists('logLogin')) logLogin($conn, NULL, 'failed');
                if (function_exists('logActivity')) logActivity($conn, 'portal_login_failed', "Portal login failed: Incorrect password for '$login_input'", 'user', null, null, $login_input, 'guest');
                $error_message = 'Incorrect password. Please try again.';
            }
        } else {
            if (function_exists('logLogin')) logLogin($conn, NULL, 'failed');
            if (function_exists('logActivity')) logActivity($conn, 'portal_login_failed', "Portal login failed: Account not found for '$login_input'", 'user', null, null, $login_input, 'guest');
            $error_message = 'Account not found. Please check your username or email.';
        }

        $stmt->close();
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Education Portal Login | Graphicafix</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#024442">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<meta name="apple-mobile-web-app-title" content="Graphicafix">
<link rel="manifest" href="<?= MAIN_SITE_URL ?>manifest.json">
<link rel="icon" type="image/png" href="<?= MAIN_SITE_URL ?>assets/images/pwa/icon-192.png">
<link rel="apple-touch-icon" sizes="180x180" href="<?= MAIN_SITE_URL ?>assets/images/pwa/apple-touch-icon-180.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link rel="stylesheet" href="<?= MAIN_SITE_URL ?>assets/css/design-system.css?v=<?= filemtime(__DIR__ . '/../assets/css/design-system.css') ?>">
<link rel="stylesheet" href="<?= MAIN_SITE_URL ?>assets/css/auth.css?v=<?= filemtime(__DIR__ . '/../assets/css/auth.css') ?>">
<script defer src="<?= MAIN_SITE_URL ?>assets/js/pwa-install.js?v=1"></script>
</head>
<body class="gfx-auth-body">

<header class="gfx-auth-topbar">
    <a href="<?= MAIN_SITE_URL ?>" class="gfx-auth-brand" aria-label="Graphicafix Home">
        <img src="<?= MAIN_SITE_URL ?>assets/images/logo-secondary.png" alt="Graphicafix">
    </a>
    <a href="<?= MAIN_SITE_URL ?>" class="gfx-auth-back">
        <i class="fas fa-arrow-left"></i>
        <span>Back to Website</span>
    </a>
</header>

<main class="gfx-auth-main">
    <div class="gfx-auth-card">
        <div class="gfx-auth-head">
            <div class="gfx-eyebrow">
                <span class="gfx-eyebrow__dot"></span>
                <span>Education Portal</span>
            </div>
            <h1 class="gfx-auth-title">Student <span class="gfx-highlight">Sign In</span></h1>
            <p class="gfx-auth-sub">Access your courses, recorded lectures, quizzes, and certificates.</p>
        </div>

        <?php if (!empty($error_message)): ?>
        <div class="gfx-auth-alert gfx-auth-alert--danger" role="alert">
            <i class="fas fa-exclamation-circle"></i>
            <span><?= htmlspecialchars($error_message) ?></span>
        </div>
        <?php endif; ?>

        <form method="POST" id="portalLoginForm">
            <input type="hidden" name="login" value="1">
            <div class="gfx-auth-field">
                <label for="portalLoginInput" class="gfx-label">Username or Email</label>
                <input type="text"
                       id="portalLoginInput"
                       name="login_input"
                       placeholder="Enter username or registered email"
                       value="<?= htmlspecialchars($login_input) ?>"
                       class="gfx-input <?= !empty($error_message) ? 'gfx-auth-input-error' : '' ?>"
                       autocomplete="username"
                       required
                       autofocus>
            </div>

            <div class="gfx-auth-field">
                <div class="gfx-auth-label-row">
                    <label for="passwordInput" class="gfx-label">Password</label>
                    <a href="<?= MAIN_SITE_URL ?>forgot_password.php" class="gfx-auth-link">Forgot Password?</a>
                </div>
                <div class="gfx-auth-pass-wrap">
                    <input type="password"
                           id="passwordInput"
                           name="password"
                           placeholder="Enter password"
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
                <label class="gfx-auth-check" for="portal_remember_me">
                    <input type="checkbox" name="remember_me" id="portal_remember_me" value="1">
                    <span>Keep me signed in</span>
                </label>
            </div>

            <button type="submit" name="login" value="1" id="portalSubmitBtn" class="gfx-btn gfx-btn--primary gfx-btn--block gfx-btn--lg">
                <span>Sign In to Classroom</span>
                <i class="fas fa-arrow-right"></i>
            </button>
        </form>

        <div class="gfx-auth-card-foot">
            <i class="fas fa-shield-alt" style="color: var(--gfx-primary); margin-right: 4px;"></i>
            Secure Graphicafix Academic Gateway
        </div>
    </div>
</main>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const togglePassword = document.getElementById('togglePassword');
    const passwordInput  = document.getElementById('passwordInput');
    const capsHint       = document.getElementById('capsHint');
    const form           = document.getElementById('portalLoginForm');
    const btn            = document.getElementById('portalSubmitBtn');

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
    if (form && btn) {
        form.addEventListener('submit', function (e) {
            if (!form.checkValidity()) return;
            setTimeout(function () {
                if (e.defaultPrevented) return;
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> <span>Signing in...</span>';
            }, 0);
        });
    }
});
</script>
<?php
if (isset($conn) && $conn instanceof mysqli) {
    @$conn->close();
}
?>
<script src="../assets/js/form-validator.js"></script>
</body>
</html>
