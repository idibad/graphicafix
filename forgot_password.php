<?php
require_once __DIR__ . '/core/config.php';
require_once __DIR__ . '/core/task_email_helper.php';

$error_message = '';
$success_message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    
    if (!gfx_verify_csrf(false)) {
        $error_message = 'Invalid security token. Please refresh and try again.';
    } elseif (function_exists('gfx_check_rate_limit') && !gfx_check_rate_limit($conn, 'forgot_password', 5, 900)) {
        $error_message = 'Too many reset attempts. Please wait a few minutes and try again.';
    } elseif (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error_message = 'Please enter a valid email address.';
    } else {
        $stmt = $conn->prepare("SELECT user_id, name FROM users WHERE email = ? AND (status = 'active' OR status IS NULL)");
        if ($stmt) {
            $stmt->bind_param("s", $email);
            $stmt->execute();
            $stmt->store_result();
            
            if ($stmt->num_rows > 0) {
                $stmt->bind_result($user_id, $name);
                $stmt->fetch();
                
                // Generate a secure token
                $token = bin2hex(random_bytes(32));
                $hashed_token = hash('sha256', $token);
                $expires_at = date('Y-m-d H:i:s', strtotime('+1 hour'));
                
                $update_stmt = $conn->prepare("UPDATE users SET reset_token = ?, reset_expires_at = ? WHERE user_id = ?");
                if ($update_stmt) {
                    $update_stmt->bind_param("ssi", $hashed_token, $expires_at, $user_id);
                    $update_stmt->execute();
                    $update_stmt->close();
                    
                    // Send Email
                    $reset_link = BASE_URL . "reset_password.php?token=" . $token . "&email=" . urlencode($email);
                    
                    $subject = "Password Reset Request";
                    $heading = "Reset Your Password";
                    $bodyHtml = "
<p style='margin: 0 0 20px 0; font-size: 16px; font-weight: 600; color: #0f172a;'>Hello " . htmlspecialchars($name) . ",</p>
<p style='margin: 0 0 24px 0; color: #475569;'>We received a request to reset your password for your Graphicafix account. Click the button below to set a new password.</p>
<div style='margin: 32px 0 20px 0; text-align: center;'>
    <a href='{$reset_link}' style='background: linear-gradient(135deg, #024442 0%, #035e5b 100%); color: #ffffff; text-decoration: none; padding: 14px 32px; border-radius: 8px; font-weight: 700; font-size: 14.5px; display: inline-block; box-shadow: 0 4px 14px rgba(2,68,66,0.25); letter-spacing: 0.3px;'>Reset Password &rarr;</a>
</div>
<p style='margin: 20px 0 0 0; color: #475569; font-size: 13px;'>If you did not request this, you can safely ignore this email. This link will expire in 1 hour.</p>";
                    
                    sendTaskEmail($email, $subject, $heading, $bodyHtml, 0);
                    $success_message = 'If this email exists in our system, a password reset link has been sent.';
                }
            } else {
                // Prevent email enumeration
                $success_message = 'If this email exists in our system, a password reset link has been sent.';
            }
            $stmt->close();
        } else {
            $error_message = 'Unable to process password reset request right now. Please try again later.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Forgot Password | Graphicafix</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#024442">
<link rel="icon" type="image/png" href="<?= BASE_URL ?>assets/images/icon.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link rel="stylesheet" href="<?= BASE_URL ?>assets/css/design-system.css?v=<?= filemtime(__DIR__ . '/assets/css/design-system.css') ?>">
<link rel="stylesheet" href="<?= BASE_URL ?>assets/css/auth.css?v=<?= filemtime(__DIR__ . '/assets/css/auth.css') ?>">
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
        <div class="gfx-auth-head">
            <h1 class="gfx-auth-title">Forgot <span class="gfx-highlight">Password?</span></h1>
            <p class="gfx-auth-sub">Enter your registered email address and we'll send you a secure reset link.</p>
        </div>

        <?php if ($error_message): ?>
        <div class="gfx-auth-alert gfx-auth-alert--danger" role="alert">
            <i class="fas fa-exclamation-circle"></i>
            <span><?= htmlspecialchars($error_message) ?></span>
        </div>
        <?php endif; ?>

        <?php if ($success_message): ?>
        <div class="gfx-auth-alert gfx-auth-alert--success" role="status">
            <i class="fas fa-check-circle"></i>
            <span><?= htmlspecialchars($success_message) ?></span>
        </div>
        <?php else: ?>
        <form action="forgot_password.php" method="POST" id="forgotStandaloneForm">
            <?= gfx_csrf_field() ?>
            <div class="gfx-auth-field">
                <label for="email" class="gfx-label">Email Address</label>
                <input type="email"
                       id="email"
                       name="email"
                       class="gfx-input <?= $error_message ? 'gfx-auth-input-error' : '' ?>"
                       placeholder="you@graphicafix.com"
                       autocomplete="email"
                       required
                       autofocus>
            </div>

            <button type="submit" id="forgotSubmitBtn" class="gfx-btn gfx-btn--primary gfx-btn--block gfx-btn--lg">
                <span>Send Reset Link</span>
                <i class="fas fa-paper-plane"></i>
            </button>
        </form>
        <?php endif; ?>

        <div class="gfx-auth-card-foot">
            <a href="<?= BASE_URL ?>admin/login.php" class="gfx-auth-link" style="display:inline-flex; align-items:center; gap:6px;">
                <i class="fas fa-arrow-left"></i>
                <span>Back to Sign In</span>
            </a>
        </div>
    </div>
</main>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const form = document.getElementById('forgotStandaloneForm');
    const btn  = document.getElementById('forgotSubmitBtn');
    if (form && btn) {
        form.addEventListener('submit', function(e) {
            if (!form.checkValidity()) return;
            setTimeout(function () {
                if (e.defaultPrevented) return;
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> <span>Sending link...</span>';
            }, 0);
        });
    }
});
</script>
<script src="assets/js/form-validator.js"></script>
</body>
</html>
