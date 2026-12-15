<?php
   
include 'dashboard_header.php';
    
    if(isset($_SESSION['username'])){
		$username = $_SESSION['username'];
        $query = "SELECT * FROM users WHERE username = '$username'";
        $result = mysqli_query($conn, $query);

    $data = mysqli_fetch_assoc($result);
        $name = $data['name'];
        $phone = $data['phone'];
        $email = $data['email'];
        $role = $data['role'];
        
	}else{
		header("Location: login.php");
	}

?>

    <!-- Page content-->
    <div class="height-100">
    <div class="settings-stack">
    <div class="profile-card">
    <div class="profile-header">
        <div style="display:flex;align-items:center;gap:12px;">
            <?php if (!empty($header_avatar_url)): ?>
            <img src="<?= htmlspecialchars($header_avatar_url, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>" style="width:48px;height:48px;border-radius:50%;object-fit:cover;border:2px solid #e2e8f0;flex-shrink:0;">
            <?php endif; ?>
            <h3 style="margin:0;"><i class="fas fa-user"></i> Your Profile</h3>
        </div>
        <a href="profile_edit.php" class="main-btn">Edit</a>
    </div>

    <div class="profile-body">
        <div class="profile-row">
            <span>Name</span>
            <strong><?php echo htmlspecialchars($name ?? '', ENT_QUOTES, 'UTF-8'); ?></strong>
        </div>

        <div class="profile-row">
            <span>Username</span>
            <strong><?php echo htmlspecialchars($username ?? '', ENT_QUOTES, 'UTF-8'); ?></strong>
        </div>

        <div class="profile-row">
            <span>Email</span>
            <strong><?php echo htmlspecialchars($email ?? '', ENT_QUOTES, 'UTF-8'); ?></strong>
        </div>

        <div class="profile-row">
            <span>Phone</span>
            <strong><?php echo htmlspecialchars($phone ?? '', ENT_QUOTES, 'UTF-8'); ?></strong>
        </div>
    </div>
    </div>

    <div class="profile-card">
        <div class="profile-header" style="margin-bottom:14px;">
            <h3 style="margin:0;"><i class="fas fa-adjust"></i> Appearance &amp; Theme</h3>
            <span class="gfx-theme-status-badge" data-gfx-theme-status-text>Following device theme</span>
        </div>
        <div class="gfx-theme-grid" role="radiogroup" aria-label="Theme preference">
            <button type="button" class="gfx-theme-option" role="radio" aria-checked="false" data-gfx-theme-option="system">
                <div class="gfx-theme-preview gfx-theme-preview--system" aria-hidden="true">
                    <i class="fas fa-desktop"></i>
                </div>
                <div class="gfx-theme-opt-head">
                    <span class="gfx-theme-opt-title">System</span>
                    <span class="gfx-theme-opt-check"><i class="fas fa-check"></i></span>
                </div>
                <span class="gfx-theme-opt-desc">Matches your device or browser theme automatically.</span>
            </button>

            <button type="button" class="gfx-theme-option" role="radio" aria-checked="false" data-gfx-theme-option="light">
                <div class="gfx-theme-preview gfx-theme-preview--light" aria-hidden="true">
                    <div class="gfx-tp-side"></div>
                    <div class="gfx-tp-body">
                        <div class="gfx-tp-bar"></div>
                        <div class="gfx-tp-card"></div>
                    </div>
                </div>
                <div class="gfx-theme-opt-head">
                    <span class="gfx-theme-opt-title">Light</span>
                    <span class="gfx-theme-opt-check"><i class="fas fa-check"></i></span>
                </div>
                <span class="gfx-theme-opt-desc">Clean light workspace with brand teal accents.</span>
            </button>

            <button type="button" class="gfx-theme-option" role="radio" aria-checked="false" data-gfx-theme-option="dark">
                <div class="gfx-theme-preview gfx-theme-preview--dark" aria-hidden="true">
                    <div class="gfx-tp-side"></div>
                    <div class="gfx-tp-body">
                        <div class="gfx-tp-bar"></div>
                        <div class="gfx-tp-card"></div>
                    </div>
                </div>
                <div class="gfx-theme-opt-head">
                    <span class="gfx-theme-opt-title">Dark</span>
                    <span class="gfx-theme-opt-check"><i class="fas fa-check"></i></span>
                </div>
                <span class="gfx-theme-opt-desc">Plain dark workspace with crisp white text.</span>
            </button>
        </div>
    </div>

<?php if (!empty($is_push_eligible_staff)): ?>
    <div class="profile-card">
        <div class="profile-header" style="margin-bottom:12px;">
            <h3 style="margin:0;"><i class="fas fa-bell"></i> Push Notifications</h3>
            <button type="button" class="main-btn" onclick="if(window.GfxPush){GfxPush.openSettings();}" style="border:none;cursor:pointer;">Configure</button>
        </div>
        <div class="profile-body">
            <div class="profile-row">
                <span>This Device</span>
                <strong data-push-status-text>Checking...</strong>
            </div>
            <div style="font-size:12.5px;color:#737373;line-height:1.5;padding:2px 4px;">
                Manage Android &amp; iOS Home Screen App push alerts and toggle notifications per feature (Chat, Tasks, Announcements, DPR Reminders &amp; Approvals).
            </div>
        </div>
    </div>
<?php endif; ?>

    </div>
    </div>
    <style>
.settings-stack {
    max-width: 640px;
    margin: 28px auto 64px;
    display: flex;
    flex-direction: column;
    gap: 20px;
}

.profile-card {
    background: #fff;
    border: 1px solid #e5e5e5;
    border-radius: 16px;
    padding: 24px;
    box-shadow: 0 4px 14px rgba(0,0,0,0.04);
    width: 100%;
    margin: 0;
}

.profile-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 20px;
}

.profile-header h3 {
    font-size: 18px;
    font-weight: 700;
    display: inline-flex;
    align-items: center;
    gap: 8px;
}

.profile-body {
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.profile-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 12px 14px;
    background: #f7f7f7;
    border-radius: 10px;
    font-size: 14px;
}

.profile-row span {
    color: #737373;
}

.profile-row strong {
    color: #171717;
}
    </style>
<?php 
include('dashboard_footer.php');
?>