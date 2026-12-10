<?php
/**
 * unsubscribe.php
 * Public signed One-Click Unsubscribe endpoint (RFC 8058 compliant for Gmail / Yahoo / Apple Mail).
 *
 * - Automated email clients send POST with body `List-Unsubscribe=One-Click` -> returns HTTP 200 immediately.
 * - Human clicks link via GET -> shows clean branded confirmation page & unsubscribes immediately when token is valid.
 */
require_once __DIR__ . '/core/config.php';
require_once __DIR__ . '/core/marketing_mailer.php';

$email      = strtolower(trim((string)($_GET['e'] ?? ($_POST['e'] ?? ''))));
$token      = trim((string)($_GET['t'] ?? ($_POST['t'] ?? '')));
$campaignId = intval($_GET['c'] ?? ($_POST['c'] ?? 0));

$isValid = ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && gfx_marketing_verify_unsubscribe_token($email, $token));

// RFC 8058 One-Click POST handler (Gmail / Yahoo native Unsubscribe button)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!$isValid || !$conn) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Invalid unsubscribe request.';
        exit;
    }
    $src = $campaignId > 0 ? "one_click_post_campaign_{$campaignId}" : 'one_click_post';
    gfx_marketing_add_suppression($conn, $email, 'unsubscribed', $src);
    http_response_code(200);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Unsubscribed successfully.';
    exit;
}

// Browser GET visit
$unsubscribed = false;
$errorMsg     = '';
if ($isValid && $conn) {
    $src = $campaignId > 0 ? "link_campaign_{$campaignId}" : 'unsubscribe_link';
    $unsubscribed = gfx_marketing_add_suppression($conn, $email, 'unsubscribed', $src);
} else {
    $errorMsg = 'This unsubscribe link is invalid or has expired.';
}

$siteUrl = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') : 'https://graphicafix.com';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Unsubscribe | Graphicafix</title>
<style>
  body {
    margin: 0;
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #f4f6f8;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    color: #1e293b;
    padding: 20px;
    box-sizing: border-box;
  }
  .card {
    max-width: 480px;
    width: 100%;
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 16px;
    overflow: hidden;
    box-shadow: 0 12px 32px rgba(15, 23, 42, 0.08);
    text-align: center;
  }
  .top {
    background: #024442;
    padding: 26px 24px;
    color: #fff;
  }
  .top img {
    max-height: 38px;
    margin-bottom: 10px;
  }
  .top h1 {
    margin: 0;
    font-size: 19px;
    font-weight: 700;
  }
  .body {
    padding: 28px 26px 30px;
  }
  .icon {
    width: 54px;
    height: 54px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 24px;
    margin-bottom: 14px;
  }
  .icon.ok { background: #ecfdf5; color: #059669; }
  .icon.err { background: #fef2f2; color: #dc2626; }
  p {
    margin: 0 0 14px;
    font-size: 14.5px;
    line-height: 1.6;
    color: #475569;
  }
  .email-pill {
    display: inline-block;
    background: #f1f5f9;
    border: 1px solid #e2e8f0;
    padding: 5px 12px;
    border-radius: 999px;
    font-size: 13px;
    font-weight: 700;
    color: #0f172a;
    margin-bottom: 16px;
  }
  .btn {
    display: inline-block;
    background: #024442;
    color: #fff;
    text-decoration: none;
    padding: 10px 20px;
    border-radius: 9px;
    font-size: 13.5px;
    font-weight: 700;
  }
</style>
</head>
<body>
  <div class="card">
    <div class="top">
      <img src="<?= htmlspecialchars($siteUrl . '/assets/images/logo.png', ENT_QUOTES, 'UTF-8') ?>" alt="Graphicafix">
      <h1>Email Preferences</h1>
    </div>
    <div class="body">
      <?php if ($unsubscribed): ?>
        <div class="icon ok">&#10003;</div>
        <div class="email-pill"><?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?></div>
        <p>You have been unsubscribed from Graphicafix marketing emails and newsletters. You will no longer receive promotional campaigns from us.</p>
      <?php else: ?>
        <div class="icon err">!</div>
        <p><?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') ?></p>
      <?php endif; ?>
      <a class="btn" href="<?= htmlspecialchars($siteUrl, ENT_QUOTES, 'UTF-8') ?>">Return to Graphicafix</a>
    </div>
  </div>
</body>
</html>
