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
    <div class="height-100" >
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
            <strong><?php echo $name; ?></strong>
        </div>

        <div class="profile-row">
            <span>Username</span>
            <strong><?php echo $username; ?></strong>
        </div>

        <div class="profile-row">
            <span>Email</span>
            <strong><?php echo $email; ?></strong>
        </div>

        <div class="profile-row">
            <span>Phone</span>
            <strong><?php echo $phone; ?></strong>
        </div>

        
    </div>
</div>

<?php if (!empty($is_push_eligible_staff)): ?>
<div class="profile-card" style="margin-top:20px;margin-bottom:60px;">
    <div class="profile-header" style="margin-bottom:12px;">
        <h3><i class="fas fa-bell" style="color:#024442;"></i> Push Notifications</h3>
        <button type="button" class="main-btn" onclick="if(window.GfxPush){GfxPush.openSettings();}" style="border:none;cursor:pointer;">Configure</button>
    </div>
    <div class="profile-body">
        <div class="profile-row">
            <span>This Device</span>
            <strong data-push-status-text style="color:#64748b;">Checking...</strong>
        </div>
        <div style="font-size:12.5px;color:#64748b;line-height:1.5;padding:2px 4px;">
            Manage Android &amp; iOS Home Screen App push alerts and toggle notifications per feature (Chat, Tasks, Announcements, DPR Reminders &amp; Approvals).
        </div>
    </div>
</div>
<?php endif; ?>

    </div>
    <style>
        .profile-card {
    background: #fff;
    border-radius: 16px;
    padding: 24px;
    box-shadow: 0 6px 20px rgba(0,0,0,0.06);
    max-width: 500px;
    margin:100px auto;
}

.profile-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 20px;
}

.profile-header h3 {
    font-size: 18px;
    font-weight: 600;
}

.profile-body {
    display: flex;
    flex-direction: column;
    gap: 12px;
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
    color: #888;
}

.profile-row strong {
    color: #222;
}

    </style>
<?php 
include('dashboard_footer.php');
?>