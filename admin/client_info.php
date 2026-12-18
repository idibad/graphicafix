<?php
include 'dashboard_header.php';

// Verify role access
if ($role !== 'client') {
    header("Location: index.php");
    exit;
}

$client_id = intval($data['client_id'] ?? 0);
if ($client_id <= 0) {
    echo "<div class='alert alert-warning' style='margin: 40px;'>Your account is not linked to any client company. Please contact the administrator.</div>";
    include 'dashboard_footer.php';
    exit;
}

// ── Handle Update Submission ─────────────────────────────────────────────────
if (isset($_POST['update_client_info'])) {
    gfx_require_csrf(false, 'client_info.php');
    $client_name = trim($_POST['client_name'] ?? '');
    $company     = trim($_POST['company'] ?? '');
    $email       = trim($_POST['email'] ?? '');
    $phone       = trim($_POST['phone'] ?? '');
    $address     = trim($_POST['address'] ?? '');
    
    // Validate required fields
    if (empty($client_name)) {
        $error = "Client Name is required.";
    } else {
        // Handle logo upload (strict image whitelist — SVG blocked to prevent stored XSS)
        $logo_path = null;
        if (!empty($_FILES['logo']['name']) && ($_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $up = gfx_handle_safe_upload(
                $_FILES['logo'],
                ['jpg', 'jpeg', 'png', 'gif', 'webp'],
                5 * 1024 * 1024,
                __DIR__ . '/uploads/logos/',
                'logo_' . $client_id
            );
            if (!$up['ok']) {
                $error = $up['error'];
            } else {
                $logo_path = 'uploads/logos/' . $up['filename'];
            }
        }
        
        if (empty($error)) {
            if ($logo_path) {
                $stmt_upd = $conn->prepare("UPDATE clients SET client_name = ?, company = ?, email = ?, phone = ?, address = ?, logo = ? WHERE id = ?");
                $stmt_upd->bind_param("ssssssi", $client_name, $company, $email, $phone, $address, $logo_path, $client_id);
            } else {
                $stmt_upd = $conn->prepare("UPDATE clients SET client_name = ?, company = ?, email = ?, phone = ?, address = ? WHERE id = ?");
                $stmt_upd->bind_param("sssssi", $client_name, $company, $email, $phone, $address, $client_id);
            }
            
            if ($stmt_upd->execute()) {
                echo "<script>alert('Company Profile Updated Successfully!'); window.location='client_info.php';</script>";
                exit;
            } else {
                $error = "Error updating database.";
            }
        }
    }
}

// Fetch current client info
$stmt_cli = $conn->prepare("SELECT * FROM clients WHERE id = ?");
$stmt_cli->bind_param("i", $client_id);
$stmt_cli->execute();
$client = $stmt_cli->get_result()->fetch_assoc();
?>

<div class="height-100">
    <div class="projects-container">
        <!-- Page Header -->
        <div class="cm-page-head">
            <div>
                <h1><i class="fas fa-building" style="color:var(--cm-primary);"></i> Company Information</h1>
                <p>Keep your corporate profile, contact details, and logo up to date</p>
            </div>
        </div>

        <?php if (isset($error)): ?>
            <div class="alert alert-danger" style="margin-bottom: 16px; border-radius:10px;"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <!-- Edit Profile Form -->
        <div class="cm-card" style="max-width: 800px; margin: 0 auto;">
            <form method="POST" enctype="multipart/form-data">
                <?= gfx_csrf_field() ?>
                <input type="hidden" name="update_client_info" value="1">
                
                <h3 style="margin: 0 0 18px 0; font-size: 17px; font-weight: 800; color: var(--cm-text); border-bottom: 1px solid var(--cm-border-soft); padding-bottom: 12px;">
                    <i class="fas fa-building" style="color: var(--cm-primary); margin-right: 8px;"></i> Company Profile Details
                </h3>

                <!-- Logo Section -->
                <div style="display: flex; gap: 18px; align-items: center; margin-bottom: 20px; flex-wrap: wrap; background: var(--cm-surface-2); padding: 14px; border-radius: 12px; border: 1px solid var(--cm-border-soft);">
                    <div style="flex-shrink: 0;">
                        <?php if (!empty($client['logo'])): ?>
                            <img src="<?= htmlspecialchars($client['logo']) ?>" alt="Current Logo" style="width: 84px; height: 84px; object-fit: contain; background: white; border-radius: 10px; border: 1px solid var(--cm-border); padding: 4px;">
                        <?php else: ?>
                            <div style="width: 84px; height: 84px; background: var(--cm-border-soft); border-radius: 10px; border: 1px solid var(--cm-border); display:flex; align-items:center; justify-content:center; color:var(--cm-muted); font-size:24px;">
                                <i class="fas fa-image"></i>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div style="flex:1; min-width:180px;">
                        <label style="font-weight: 700; display: block; margin-bottom: 6px; font-size: 13.5px; color:var(--cm-text);">Upload Corporate Logo</label>
                        <input type="file" name="logo" accept="image/*" style="font-size: 13px; max-width:100%;">
                        <small style="color: var(--cm-muted); display: block; margin-top: 4px;">PNG, JPG, GIF, or WEBP. Max size 5MB.</small>
                    </div>
                </div>

                <!-- Form Fields (2-col on desktop, 1-col on mobile) -->
                <div class="cm-form-grid-2">
                    <div class="form-group" style="margin: 0;">
                        <label style="font-weight: 700; display: block; margin-bottom: 6px; font-size: 13px; color:var(--cm-text-2);">Client/Contact Name <span style="color:var(--cm-danger);">*</span></label>
                        <input type="text" name="client_name" value="<?= htmlspecialchars($client['client_name']) ?>" style="width: 100%; border: 1px solid var(--cm-border); border-radius: 10px; padding: 10px 12px; font-size: 14.5px; background:var(--cm-surface); color:var(--cm-text); font-family: inherit;" required>
                    </div>
                    <div class="form-group" style="margin: 0;">
                        <label style="font-weight: 700; display: block; margin-bottom: 6px; font-size: 13px; color:var(--cm-text-2);">Company Name</label>
                        <input type="text" name="company" value="<?= htmlspecialchars($client['company']) ?>" style="width: 100%; border: 1px solid var(--cm-border); border-radius: 10px; padding: 10px 12px; font-size: 14.5px; background:var(--cm-surface); color:var(--cm-text); font-family: inherit;">
                    </div>
                </div>

                <div class="cm-form-grid-2">
                    <div class="form-group" style="margin: 0;">
                        <label style="font-weight: 700; display: block; margin-bottom: 6px; font-size: 13px; color:var(--cm-text-2);">Contact Email Address</label>
                        <input type="email" name="email" value="<?= htmlspecialchars($client['email']) ?>" style="width: 100%; border: 1px solid var(--cm-border); border-radius: 10px; padding: 10px 12px; font-size: 14.5px; background:var(--cm-surface); color:var(--cm-text); font-family: inherit;">
                    </div>
                    <div class="form-group" style="margin: 0;">
                        <label style="font-weight: 700; display: block; margin-bottom: 6px; font-size: 13px; color:var(--cm-text-2);">Contact Phone Number</label>
                        <input type="tel" name="phone" value="<?= htmlspecialchars($client['phone']) ?>" style="width: 100%; border: 1px solid var(--cm-border); border-radius: 10px; padding: 10px 12px; font-size: 14.5px; background:var(--cm-surface); color:var(--cm-text); font-family: inherit;">
                    </div>
                </div>

                <div class="form-group" style="margin-bottom: 20px;">
                    <label style="font-weight: 700; display: block; margin-bottom: 6px; font-size: 13px; color:var(--cm-text-2);">Company Address</label>
                    <textarea name="address" rows="3" style="width: 100%; border: 1px solid var(--cm-border); border-radius: 10px; padding: 10px 12px; font-size: 14.5px; background:var(--cm-surface); color:var(--cm-text); font-family: inherit;"><?= htmlspecialchars($client['address']) ?></textarea>
                </div>

                <div style="border-top: 1px solid var(--cm-border-soft); padding-top: 16px; display: flex; justify-content: flex-end; gap: 10px; flex-wrap: wrap;">
                    <button type="button" class="cm-btn cm-btn--outline" onclick="window.location='index.php'" style="width:auto; min-width:100px;">Cancel</button>
                    <button type="submit" class="cm-btn cm-btn--primary" style="width:auto; min-width:170px;">Save Company Info</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include 'dashboard_footer.php'; ?>
