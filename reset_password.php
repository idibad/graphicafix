<?php
error_reporting(0);
ini_set('display_errors', '0');

// Include database & security configuration
require_once __DIR__ . '/core/config.php';

$error_msg = '';
$success_msg = '';
$valid_token = false;
$user_email = '';

// ==============================================================================
// 1. VERIFY THE TOKEN FROM THE URL
// ==============================================================================
if (isset($_GET['token'])) {
    $token = $_GET['token'];
    
    // Check if token exists and isn't expired (Valid for 24 hours)
    if (isset($conn) && $conn instanceof mysqli) {
        $stmt = @$conn->prepare("SELECT email FROM password_resets WHERE token = ? AND created_at >= NOW() - INTERVAL 1 DAY");
        if ($stmt) {
            $stmt->bind_param("s", $token);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($result && $result->num_rows > 0) {
                $valid_token = true;
                $row = $result->fetch_assoc();
                $user_email = $row['email'];
            } else {
                $error_msg = "This password reset link is invalid or has expired. Please request a new one from the login page.";
            }
            $stmt->close();
        } else {
            $error_msg = "Unable to verify reset link right now. Please try again shortly.";
        }
    } else {
        $error_msg = "Database connection is temporarily unavailable. Please try again shortly.";
    }
} else {
    $error_msg = "No reset token provided. Please use the link sent to your email.";
}

// ==============================================================================
// 2. HANDLE THE PASSWORD UPDATE
// ==============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_password']) && $valid_token) {
    $new_password = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';
    
    if (!gfx_verify_csrf(false)) {
        $error_msg = "Invalid security token. Please reload the page and try again.";
    } elseif (strlen($new_password) < 8) {
        $error_msg = "Password must be at least 8 characters long.";
    } elseif ($new_password !== $confirm_password) {
        $error_msg = "Passwords do not match. Please type them carefully.";
    } else {
        // Hash the new password securely
        $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
        
        // Update the user's password in users table
        $update = $conn->prepare("UPDATE users SET password = ? WHERE email = ?");
        $update->bind_param("ss", $hashed_password, $user_email);
        
        if ($update->execute()) {
            // Delete the token so it cannot be reused (parameterized)
            $del_tok = $conn->prepare("DELETE FROM password_resets WHERE email = ?");
            $del_tok->bind_param("s", $user_email);
            $del_tok->execute();
            $del_tok->close();
            
            $success_msg = "Your password has been successfully updated!";
            $valid_token = false; // Hide the form now that it's done
        } else {
            $error_msg = "An error occurred while updating your password. Please try again.";
        }
        $update->close();
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Set New Password | Graphicafix</title>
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
    <a href="<?= BASE_URL ?>admin/login.php" class="gfx-auth-back">
        <i class="fas fa-arrow-left"></i>
        <span>Back to Sign In</span>
    </a>
</header>

<main class="gfx-auth-main">
    <div class="gfx-auth-card">
        <div class="gfx-auth-head">
            <h1 class="gfx-auth-title">Set New <span class="gfx-highlight">Password</span></h1>
            <p class="gfx-auth-sub">Choose a strong password of at least 8 characters.</p>
        </div>

        <?php if ($error_msg): ?>
            <div class="gfx-auth-alert gfx-auth-alert--danger" role="alert">
                <i class="fas fa-exclamation-circle"></i>
                <span><?= htmlspecialchars($error_msg) ?></span>
            </div>
            <?php if (!$valid_token): ?>
                <a href="<?= BASE_URL ?>admin/login.php" class="gfx-btn gfx-btn--outline gfx-btn--block">
                    <i class="fas fa-arrow-left"></i>
                    <span>Return to Sign In</span>
                </a>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($success_msg): ?>
            <div class="gfx-auth-alert gfx-auth-alert--success" role="status">
                <i class="fas fa-check-circle"></i>
                <span><?= htmlspecialchars($success_msg) ?></span>
            </div>
            <a href="<?= BASE_URL ?>admin/login.php" class="gfx-btn gfx-btn--primary gfx-btn--block gfx-btn--lg">
                <span>Sign In Now</span>
                <i class="fas fa-arrow-right"></i>
            </a>
        <?php endif; ?>

        <?php if ($valid_token): ?>
            <form method="POST" id="resetPassForm">
                <?= gfx_csrf_field() ?>
                <input type="hidden" name="update_password" value="1">

                <div class="gfx-auth-field">
                    <label for="newPass" class="gfx-label">New Password</label>
                    <div class="gfx-auth-pass-wrap">
                        <input type="password" id="newPass" name="new_password" class="gfx-input" placeholder="Min. 8 characters" autocomplete="new-password" minlength="8" required>
                        <button type="button" class="gfx-auth-eye" onclick="togglePass('newPass', this)" aria-label="Toggle password visibility">
                            <i class="fas fa-eye"></i>
                        </button>
                    </div>
                </div>

                <div class="gfx-auth-field">
                    <label for="confPass" class="gfx-label">Confirm Password</label>
                    <div class="gfx-auth-pass-wrap">
                        <input type="password" id="confPass" name="confirm_password" class="gfx-input" placeholder="Type password again" autocomplete="new-password" minlength="8" required>
                        <button type="button" class="gfx-auth-eye" onclick="togglePass('confPass', this)" aria-label="Toggle password visibility">
                            <i class="fas fa-eye"></i>
                        </button>
                    </div>
                </div>

                <button type="submit" name="update_password" value="1" id="updatePassBtn" class="gfx-btn gfx-btn--primary gfx-btn--block gfx-btn--lg">
                    <i class="fas fa-lock"></i>
                    <span>Update Password</span>
                </button>
            </form>
        <?php endif; ?>
    </div>
</main>

<script>
function togglePass(inputId, btn) {
    const input = document.getElementById(inputId);
    const icon = btn.querySelector('i');
    const isPass = input.type === 'password';
    input.type = isPass ? 'text' : 'password';
    icon.className = isPass ? 'fas fa-eye-slash' : 'fas fa-eye';
}

document.addEventListener('DOMContentLoaded', function() {
    const form = document.getElementById('resetPassForm');
    const btn  = document.getElementById('updatePassBtn');
    if (form && btn) {
        form.addEventListener('submit', function(e) {
            if (!form.checkValidity()) return;
            setTimeout(function () {
                if (e.defaultPrevented) return;
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> <span>Updating...</span>';
            }, 0);
        });
    }
});
</script>

<script src="assets/js/form-validator.js"></script>
</body>
</html>