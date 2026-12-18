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

if (function_exists('gfx_ensure_client_sub_invoice_column')) {
    gfx_ensure_client_sub_invoice_column($conn);
}

$error = '';
$success = '';

// ── CRUD Actions ─────────────────────────────────────────────────────────────
// 1. ADD SUB-USER
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_user'])) {
    gfx_require_csrf(false, 'client_users.php');
    $sub_name     = trim($_POST['name'] ?? '');
    $sub_gender   = (strcasecmp(trim($_POST['gender'] ?? 'Male'), 'Female') === 0) ? 'Female' : 'Male';
    $sub_email    = trim($_POST['email'] ?? '');
    $sub_phone    = trim($_POST['phone'] ?? '');
    $sub_username = trim($_POST['username'] ?? '');
    $sub_password = trim($_POST['password'] ?? '');
    $sub_can_inv  = !empty($_POST['can_view_invoices']) ? 1 : 0;

    if (empty($sub_name) || empty($sub_username) || empty($sub_password)) {
        $error = "Name, Username, and Password are required.";
    } else {
        // Check if username already exists
        $check = $conn->prepare("SELECT user_id FROM users WHERE username = ? OR email = ?");
        $check->bind_param("ss", $sub_username, $sub_email);
        $check->execute();
        if ($check->get_result()->num_rows > 0) {
            $error = "Username or Email is already registered.";
        } else {
            // Hash password
            $hashed_pass = password_hash($sub_password, PASSWORD_DEFAULT);
            $sub_role = 'client_sub';
            $status = 'active';

            $insert = $conn->prepare("
                INSERT INTO users (name, gender, email, phone, username, role, password, client_id, status, can_view_invoices, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $insert->bind_param("sssssssisi", $sub_name, $sub_gender, $sub_email, $sub_phone, $sub_username, $sub_role, $hashed_pass, $client_id, $status, $sub_can_inv);
            
            if ($insert->execute()) {
                $success = "Client User Added Successfully!";

                if (!empty($sub_email)) {
                    require_once __DIR__ . '/../core/notification_mailer.php';
                    $c_info = $conn->query("SELECT company, client_name FROM clients WHERE id = {$client_id}")->fetch_assoc();
                    $co_name = $c_info['company'] ?? ($c_info['client_name'] ?? '');
                    notifyClientUserWelcome($sub_email, $sub_name, $sub_username, $sub_password, $co_name);
                }
            } else {
                $error = "Error adding user: " . $conn->error;
            }
        }
    }
}

// 2. TOGGLE INVOICE VISIBILITY FOR SUB-USER
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_invoice_access' && isset($_POST['uid'])) {
    gfx_require_csrf(false, 'client_users.php');
    $uid = intval($_POST['uid']);
    $new_val = !empty($_POST['can_view_invoices']) ? 1 : 0;

    $stmt_upd = $conn->prepare("UPDATE users SET can_view_invoices = ? WHERE user_id = ? AND client_id = ? AND role = 'client_sub'");
    $stmt_upd->bind_param("iii", $new_val, $uid, $client_id);
    if ($stmt_upd->execute() && $stmt_upd->affected_rows >= 0) {
        $success = $new_val ? "Invoice access enabled for sub-user." : "Invoice access disabled for sub-user.";
    } else {
        $error = "Unable to update invoice access.";
    }
    $stmt_upd->close();
}

// 3. DELETE SUB-USER (POST + CSRF + ownership check)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_sub_user' && isset($_POST['uid'])) {
    gfx_require_csrf(false, 'client_users.php');
    $uid = intval($_POST['uid']);
    
    // Safety check: ensure target user is a sub-user of the logged-in client
    $stmt_check = $conn->prepare("SELECT user_id FROM users WHERE user_id = ? AND client_id = ? AND role = 'client_sub'");
    $stmt_check->bind_param("ii", $uid, $client_id);
    $stmt_check->execute();
    if ($stmt_check->get_result()->num_rows > 0) {
        $stmt_del = $conn->prepare("DELETE FROM users WHERE user_id = ? AND client_id = ? AND role = 'client_sub'");
        $stmt_del->bind_param("ii", $uid, $client_id);
        $stmt_del->execute();
        $stmt_del->close();
        $success = "User deleted successfully!";
    } else {
        $error = "Unauthorized action.";
    }
    $stmt_check->close();
}

// Fetch all sub-users for this client
$stmt_users = $conn->prepare("
    SELECT user_id, name, gender, email, phone, username, can_view_invoices, last_login, created_at 
    FROM users 
    WHERE client_id = ? AND role = 'client_sub'
    ORDER BY created_at DESC
");
$stmt_users->bind_param("i", $client_id);
$stmt_users->execute();
$sub_users_list = $stmt_users->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt_users->close();
?>

<div class="height-100">
    <div class="projects-container">
        <!-- Page Header -->
        <div class="cm-page-head">
            <div>
                <h1><i class="fas fa-users" style="color:var(--cm-primary);"></i> Manage Client Users</h1>
                <p>Add and manage team members from your company who participate in your projects</p>
            </div>
            <button type="button" class="cm-btn cm-btn--primary" onclick="document.getElementById('userFormModal').style.display='flex'" style="width:auto; min-height:42px; padding:8px 18px;">
                <i class="fas fa-user-plus"></i> Add User
            </button>
        </div>

        <?php if ($error): ?>
            <div class="alert alert-danger" style="margin-bottom: 16px; border-radius:10px;"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <?php if ($success): ?>
            <div class="alert alert-success" style="margin-bottom: 16px; color:#10b981; background:#ecfdf5; border:1px solid #a7f3d0; padding:12px; border-radius:10px;"><?= htmlspecialchars($success) ?></div>
        <?php endif; ?>

        <!-- Mobile Team Cards (<= 767px) -->
        <div class="cm-mobile-only">
            <?php if (!empty($sub_users_list)): ?>
                <div style="display:flex; flex-direction:column; gap:12px;">
                    <?php foreach ($sub_users_list as $usr):
                        $canInv = !empty($usr['can_view_invoices']);
                        $initials = strtoupper(substr(trim($usr['name'] ?? 'U'), 0, 1));
                    ?>
                    <div class="cm-user-card">
                        <div class="cm-user-head">
                            <div class="cm-user-avatar"><?= htmlspecialchars($initials) ?></div>
                            <div style="flex:1; min-width:0;">
                                <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                    <strong style="font-size:15px; color:var(--cm-text);"><?= htmlspecialchars($usr['name']) ?></strong>
                                    <span style="font-size:10.5px;font-weight:700;padding:2px 7px;border-radius:10px;background:<?= ($usr['gender']==='Female')?'#fce7f3':'#e0f2fe' ?>;color:<?= ($usr['gender']==='Female')?'#be185d':'#0369a1' ?>;">
                                        <?= htmlspecialchars($usr['gender'] ?? 'Male') ?>
                                    </span>
                                </div>
                                <div style="font-size:12.5px; color:var(--cm-muted);">@<?= htmlspecialchars($usr['username']) ?></div>
                            </div>
                        </div>

                        <div style="display:flex; flex-direction:column; gap:6px; font-size:13px; color:var(--cm-text-2); background:var(--cm-surface-2); border-radius:10px; padding:10px 12px;">
                            <div><i class="fas fa-envelope" style="width:18px; color:var(--cm-muted);"></i> <?= !empty($usr['email']) ? '<a href="mailto:' . htmlspecialchars($usr['email']) . '" style="color:inherit;text-decoration:none;">' . htmlspecialchars($usr['email']) . '</a>' : '—' ?></div>
                            <div><i class="fas fa-phone" style="width:18px; color:var(--cm-muted);"></i> <?= !empty($usr['phone']) ? '<a href="tel:' . htmlspecialchars($usr['phone']) . '" style="color:inherit;text-decoration:none;">' . htmlspecialchars($usr['phone']) . '</a>' : '—' ?></div>
                            <div style="font-size:12px; color:var(--cm-muted);"><i class="fas fa-clock" style="width:18px;"></i> Last login: <?= $usr['last_login'] ? date('M d, Y H:i', strtotime($usr['last_login'])) : 'Never' ?></div>
                        </div>

                        <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; padding-top:4px; border-top:1px solid var(--cm-border-soft);">
                            <form method="POST" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
                                <?= gfx_csrf_field() ?>
                                <input type="hidden" name="action" value="toggle_invoice_access">
                                <input type="hidden" name="uid" value="<?= (int)$usr['user_id'] ?>">
                                <label class="cu-switch">
                                    <input type="checkbox" name="can_view_invoices" value="1" <?= $canInv ? 'checked' : '' ?> onchange="this.form.submit()">
                                    <span class="cu-slider"></span>
                                </label>
                                <span style="font-size:12.5px; font-weight:700; color:<?= $canInv ? 'var(--cm-success)' : 'var(--cm-muted)' ?>;">
                                    Invoices: <?= $canInv ? 'Allowed' : 'Hidden' ?>
                                </span>
                            </form>

                            <form method="POST" style="margin:0;" onsubmit="return confirm('Are you sure you want to remove this user from your company profile?');">
                                <?= gfx_csrf_field() ?>
                                <input type="hidden" name="action" value="delete_sub_user">
                                <input type="hidden" name="uid" value="<?= (int)$usr['user_id'] ?>">
                                <button type="submit" class="cm-btn cm-btn--danger" style="width:auto; min-height:38px; padding:6px 14px; font-size:12.5px;">
                                    <i class="fas fa-trash-alt"></i> Delete
                                </button>
                            </form>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="cm-card" style="text-align: center; color: var(--cm-muted); padding: 40px 20px;">
                    <i class="fas fa-users-cog" style="font-size:40px; opacity:0.45; margin-bottom:12px; display:block;"></i>
                    <p style="margin:0;">No sub-users have been added yet. Give access to other people in your company using the button above.</p>
                </div>
            <?php endif; ?>
        </div>

        <!-- Desktop Users Table (>= 768px) -->
        <div class="cm-card cm-desktop-only">
            <?php if (!empty($sub_users_list)): ?>
                <div style="overflow-x:auto;">
                    <table class="table" style="width: 100%; border-collapse: collapse; font-size: 14.5px; margin-bottom:0;">
                        <thead>
                            <tr style="border-bottom: 2px solid var(--cm-border); text-align: left; color: var(--cm-text-2); font-weight:700;">
                                <th style="padding: 12px 10px;">Name</th>
                                <th style="padding: 12px 10px;">Username</th>
                                <th style="padding: 12px 10px;">Email</th>
                                <th style="padding: 12px 10px;">Phone</th>
                                <th style="padding: 12px 10px;">Joined Date</th>
                                <th style="padding: 12px 10px;">Last Login</th>
                                <th style="padding: 12px 10px; text-align: center;">Show Invoices</th>
                                <th style="padding: 12px 10px; text-align: center;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sub_users_list as $usr):
                                $canInv = !empty($usr['can_view_invoices']);
                            ?>
                                <tr style="border-bottom: 1px solid var(--cm-border-soft);">
                                    <td style="padding: 14px 10px; font-weight:700; color:var(--cm-text);">
                                        <?= htmlspecialchars($usr['name']) ?>
                                        <span style="font-size:11px;font-weight:600;padding:2px 7px;border-radius:10px;margin-left:6px;background:<?= ($usr['gender']==='Female')?'#fce7f3':'#e0f2fe' ?>;color:<?= ($usr['gender']==='Female')?'#be185d':'#0369a1' ?>;">
                                            <?= htmlspecialchars($usr['gender'] ?? 'Male') ?>
                                        </span>
                                    </td>
                                    <td style="padding: 14px 10px;"><?= htmlspecialchars($usr['username']) ?></td>
                                    <td style="padding: 14px 10px;"><?= htmlspecialchars($usr['email'] ?: '—') ?></td>
                                    <td style="padding: 14px 10px;"><?= htmlspecialchars($usr['phone'] ?: '—') ?></td>
                                    <td style="padding: 14px 10px;"><?= date('M d, Y', strtotime($usr['created_at'])) ?></td>
                                    <td style="padding: 14px 10px;"><?= $usr['last_login'] ? date('M d, Y H:i', strtotime($usr['last_login'])) : 'Never' ?></td>
                                    <td style="padding: 14px 10px; text-align: center;">
                                        <form method="POST" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
                                            <?= gfx_csrf_field() ?>
                                            <input type="hidden" name="action" value="toggle_invoice_access">
                                            <input type="hidden" name="uid" value="<?= (int)$usr['user_id'] ?>">
                                            <label class="cu-switch" title="<?= $canInv ? 'Click to hide invoices from this user' : 'Click to show invoices to this user' ?>">
                                                <input type="checkbox" name="can_view_invoices" value="1" <?= $canInv ? 'checked' : '' ?> onchange="this.form.submit()">
                                                <span class="cu-slider"></span>
                                            </label>
                                            <span style="font-size:12px; font-weight:700; color:<?= $canInv ? '#16a34a' : '#94a3b8' ?>;">
                                                <?= $canInv ? 'Allowed' : 'Hidden' ?>
                                            </span>
                                        </form>
                                    </td>
                                    <td style="padding: 14px 10px; text-align: center;">
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Are you sure you want to remove this user from your company profile?');">
                                            <?= gfx_csrf_field() ?>
                                            <input type="hidden" name="action" value="delete_sub_user">
                                            <input type="hidden" name="uid" value="<?= (int)$usr['user_id'] ?>">
                                            <button type="submit" class="btn btn-danger btn-sm" style="color:#ef4444; border:1px solid #fee2e2; background:#fef2f2; padding:6px 12px; border-radius:6px; font-weight:700; cursor:pointer;">
                                                Delete
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div style="text-align: center; color: var(--cm-muted); padding: 40px;">
                    <i class="fas fa-users-cog" style="font-size:40px; opacity:0.45; margin-bottom:12px; display:block;"></i>
                    <p>No sub-users have been added yet. Give access to other people in your company using the button above.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Add User Modal -->
<div id="userFormModal" class="modal-overlay" style="display:none;">
    <div class="modal-content">
        <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #e2e8f0; padding-bottom: 12px; margin-bottom: 20px;">
            <h3 style="margin: 0; color: #1e293b;"><i class="fas fa-user-plus"></i> Add Sub-User</h3>
            <span style="font-size: 24px; font-weight: bold; cursor: pointer;" onclick="document.getElementById('userFormModal').style.display='none'">&times;</span>
        </div>
        <form method="POST">
            <?= gfx_csrf_field() ?>
            <input type="hidden" name="add_user" value="1">
            <div class="form-group" style="margin-bottom: 16px;">
                <label style="font-weight: 700; display: block; margin-bottom: 6px; font-size: 13px;">Full Name <span style="color:#ef4444;">*</span></label>
                <input type="text" name="name" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px;" required placeholder="Full Name">
            </div>
            <div class="form-group" style="margin-bottom: 16px;">
                <label style="font-weight: 700; display: block; margin-bottom: 6px; font-size: 13px;">Gender <span style="color:#ef4444;">*</span></label>
                <select name="gender" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px;" required>
                    <option value="Male">Male</option>
                    <option value="Female">Female</option>
                </select>
            </div>
            <div class="form-group" style="margin-bottom: 16px;">
                <label style="font-weight: 700; display: block; margin-bottom: 6px; font-size: 13px;">Username <span style="color:#ef4444;">*</span></label>
                <input type="text" name="username" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px;" required placeholder="Username">
            </div>
            <div class="form-group" style="margin-bottom: 16px;">
                <label style="font-weight: 700; display: block; margin-bottom: 6px; font-size: 13px;">Email Address</label>
                <input type="email" name="email" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px;" placeholder="Email Address">
            </div>
            <div class="form-group" style="margin-bottom: 16px;">
                <label style="font-weight: 700; display: block; margin-bottom: 6px; font-size: 13px;">Phone Number</label>
                <input type="text" name="phone" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px;" placeholder="Phone Number">
            </div>
            <div class="form-group" style="margin-bottom: 16px;">
                <label style="font-weight: 700; display: block; margin-bottom: 6px; font-size: 13px;">Password <span style="color:#ef4444;">*</span></label>
                <input type="password" name="password" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px;" required placeholder="Enter a secure password">
            </div>
            <div class="form-group" style="margin-bottom: 24px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:12px;">
                <label style="display:flex; align-items:center; justify-content:space-between; gap:12px; cursor:pointer; margin:0;">
                    <div>
                        <div style="font-weight:700; font-size:13.5px; color:#1e293b;">Show Invoices to this Sub-User</div>
                        <div style="font-size:12px; color:#64748b; margin-top:2px;">Allow viewing company invoices, payment history, and downloading PDFs</div>
                    </div>
                    <span class="cu-switch">
                        <input type="checkbox" name="can_view_invoices" value="1">
                        <span class="cu-slider"></span>
                    </span>
                </label>
            </div>
            
            <div style="display: flex; justify-content: flex-end; gap: 12px; border-top: 1px solid #e2e8f0; padding-top: 16px;">
                <button type="button" class="btn btn-secondary" onclick="document.getElementById('userFormModal').style.display='none'">Cancel</button>
                <button type="submit" class="btn btn-primary" style="background: #024442; border: none; padding: 8px 20px; font-weight:700;">Save User</button>
            </div>
        </form>
    </div>
</div>

<style>
.cu-switch {
    position: relative;
    display: inline-block;
    width: 42px;
    height: 22px;
    flex-shrink: 0;
}
.cu-switch input {
    opacity: 0;
    width: 0;
    height: 0;
}
.cu-slider {
    position: absolute;
    cursor: pointer;
    inset: 0;
    background-color: #cbd5e1;
    transition: .25s;
    border-radius: 22px;
}
.cu-slider:before {
    position: absolute;
    content: "";
    height: 16px;
    width: 16px;
    left: 3px;
    bottom: 3px;
    background-color: #fff;
    transition: .25s;
    border-radius: 50%;
    box-shadow: 0 1px 3px rgba(0,0,0,0.2);
}
.cu-switch input:checked + .cu-slider {
    background-color: #024442;
}
.cu-switch input:checked + .cu-slider:before {
    transform: translateX(20px);
}
</style>

<?php include 'dashboard_footer.php'; ?>
