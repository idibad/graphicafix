<?php
// Prevent any output before JSON
ob_start();

require_once __DIR__ . '/../core/config.php';

// Clear any previous output and set JSON header
ob_clean();
header('Content-Type: application/json');

// Check if user is logged in and is admin
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}
$user_id = intval($_SESSION['user_id']);
$u_st = $conn->prepare("SELECT role, status FROM users WHERE user_id = ? LIMIT 1");
$u_st->bind_param("i", $user_id);
$u_st->execute();
$user_data = $u_st->get_result()->fetch_assoc();
$u_st->close();
if (!$user_data || strtolower(trim($user_data['status'] ?? '')) === 'deactivated' || gfx_normalize_role($user_data['role'] ?? '') !== 'super_admin') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized: Super Admin access required']);
    exit();
}

$action = $_REQUEST['action'] ?? '';
if (in_array($action, ['save', 'delete', 'toggle_status'], true)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'POST method required']);
        exit();
    }
    gfx_require_csrf(true);
}

try {
    switch ($action) {
        case 'fetch':
            fetchUser($conn);
            break;
        case 'save':
            saveUser($conn);
            break;
        case 'delete':
            deleteUser($conn);
            break;
        case 'toggle_status':
            toggleUserStatus($conn);
            break;
        default:
            echo json_encode(['success' => false, 'message' => 'Invalid action']);
            break;
    }
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}

function toggleUserStatus($conn) {
    // Auto-patch status and gender columns check
    $cols = array_column($conn->query("SHOW COLUMNS FROM users")->fetch_all(MYSQLI_ASSOC), 'Field');
    if (!in_array('status', $cols)) {
        $conn->query("ALTER TABLE users ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'active'");
    }
    if (!in_array('gender', $cols)) {
        $conn->query("ALTER TABLE users ADD COLUMN gender VARCHAR(10) NOT NULL DEFAULT 'Male' AFTER name");
    }
    if (!in_array('work_mode', $cols)) {
        $conn->query("ALTER TABLE users ADD COLUMN work_mode VARCHAR(20) NOT NULL DEFAULT 'remote' AFTER job_title");
    }

    $user_id = intval($_GET['id'] ?? ($_POST['user_id'] ?? 0));
    
    if ($user_id <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid user ID']);
        return;
    }
    
    // Prevent deactivating logged-in account
    if ($user_id == $_SESSION['user_id']) {
        echo json_encode(['success' => false, 'message' => 'You cannot deactivate your own account']);
        return;
    }
    
    // Check current status
    $stmt = $conn->prepare("SELECT status FROM users WHERE user_id = ?");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($res->num_rows === 0) {
        echo json_encode(['success' => false, 'message' => 'User not found']);
        $stmt->close();
        return;
    }
    $row = $res->fetch_assoc();
    $stmt->close();
    
    $current_status = strtolower(trim($row['status'] ?? 'active'));
    if ($current_status === 'deactivate') {
        $current_status = 'deactivated';
    }

    $req_target = isset($_GET['target_status']) ? strtolower(trim($_GET['target_status'])) : '';
    if ($req_target === 'deactivate' || $req_target === 'deactivated') {
        $target_status = 'deactivated';
    } else if ($req_target === 'activate' || $req_target === 'active') {
        $target_status = 'active';
    } else {
        $target_status = ($current_status === 'deactivated') ? 'active' : 'deactivated';
    }
    
    $updateStmt = $conn->prepare("UPDATE users SET status = ? WHERE user_id = ?");
    $updateStmt->bind_param("si", $target_status, $user_id);
    
    if ($updateStmt->execute()) {
        $msg = ($target_status === 'deactivated') ? 'User account deactivated successfully' : 'User account activated successfully';
        echo json_encode(['success' => true, 'status' => $target_status, 'message' => $msg]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Failed to update user status: ' . $updateStmt->error]);
    }
    $updateStmt->close();
}

function fetchUser($conn) {
    $user_id = intval($_GET['id'] ?? 0);
    
    if ($user_id <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid user ID']);
        return;
    }
    
    // Auto-patch status and gender columns check
    $cols = array_column($conn->query("SHOW COLUMNS FROM users")->fetch_all(MYSQLI_ASSOC), 'Field');
    if (!in_array('status', $cols)) {
        $conn->query("ALTER TABLE users ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'active'");
    }
    if (!in_array('gender', $cols)) {
        $conn->query("ALTER TABLE users ADD COLUMN gender VARCHAR(10) NOT NULL DEFAULT 'Male' AFTER name");
    }
    if (!in_array('work_mode', $cols)) {
        $conn->query("ALTER TABLE users ADD COLUMN work_mode VARCHAR(20) NOT NULL DEFAULT 'remote' AFTER job_title");
    }
    if (function_exists('gfx_ensure_module_overrides_column')) {
        gfx_ensure_module_overrides_column($conn);
    }

    $query = "SELECT user_id, name, gender, work_mode, email, username, role, status, client_id, module_overrides FROM users WHERE user_id = ?";
        
    $stmt = $conn->prepare($query);
    if (!$stmt) {
        echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
        return;
    }
    
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows > 0) {
        $user = $result->fetch_assoc();
        if (!isset($user['status'])) {
            $user['status'] = 'active';
        }
        $user['gender'] = !empty($user['gender']) ? ucfirst(strtolower(trim($user['gender']))) : 'Male';
        $user['work_mode'] = (!empty($user['work_mode']) && strtolower(trim($user['work_mode'])) === 'onsite') ? 'onsite' : 'remote';
        $user['module_overrides'] = function_exists('gfx_parse_module_overrides')
            ? gfx_parse_module_overrides($user['module_overrides'] ?? null)
            : ['grant' => [], 'revoke' => []];
        $user['effective_modules'] = function_exists('gfx_effective_modules')
            ? gfx_effective_modules($user['role'] ?? 'user', $user['module_overrides'])
            : [];
        // Add success flag to the response
        $user['success'] = true;
        echo json_encode($user);
    } else {
        echo json_encode(['success' => false, 'message' => 'User not found']);
    }
    
    $stmt->close();
}

function saveUser($conn) {
    $user_id = intval($_POST['user_id'] ?? 0);
    $name = trim($_POST['name'] ?? '');
    $gender = (strcasecmp(trim($_POST['gender'] ?? ''), 'Female') === 0) ? 'Female' : 'Male';
    $work_mode = (isset($_POST['work_mode']) && strtolower(trim($_POST['work_mode'])) === 'onsite') ? 'onsite' : 'remote';
    $email = trim($_POST['email'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $role = trim($_POST['role'] ?? 'user');
    $allowed_roles = ['super_admin', 'admin', 'pm', 'manager', 'hrm', 'sales', 'user', 'teacher', 'student', 'client', 'client_sub'];
    if (!in_array(strtolower($role), $allowed_roles, true)) {
        echo json_encode(['success' => false, 'message' => 'Invalid role selected']);
        return;
    }
    $status = strtolower(trim($_POST['status'] ?? 'active'));
    if (!in_array($status, ['active', 'deactivated'], true)) {
        $status = 'active';
    }
    $password = trim($_POST['password'] ?? '');
    $client_id = !empty($_POST['client_id']) ? intval($_POST['client_id']) : null;
    
    // Validate required fields
    if (empty($name) || empty($email)) {
        echo json_encode(['success' => false, 'message' => 'Name and email are required']);
        return;
    }
    
    // Validate email format
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['success' => false, 'message' => 'Invalid email format']);
        return;
    }

    // Ensure status column exists in table
    $cols = array_column($conn->query("SHOW COLUMNS FROM users")->fetch_all(MYSQLI_ASSOC), 'Field');
    if (!in_array('status', $cols)) {
        $conn->query("ALTER TABLE users ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'active'");
    }
    if (!in_array('gender', $cols)) {
        $conn->query("ALTER TABLE users ADD COLUMN gender VARCHAR(10) NOT NULL DEFAULT 'Male' AFTER name");
    }
    if (!in_array('work_mode', $cols)) {
        $conn->query("ALTER TABLE users ADD COLUMN work_mode VARCHAR(20) NOT NULL DEFAULT 'remote' AFTER job_title");
    }
    if (function_exists('gfx_ensure_module_overrides_column')) {
        gfx_ensure_module_overrides_column($conn);
    }

    // Compute clean minimal module override deltas (classified modules & super_admin automatically protected)
    $module_access_submitted = (isset($_POST['module_access_submitted']) && $_POST['module_access_submitted'] === '1');
    $submitted_modules = (isset($_POST['modules']) && is_array($_POST['modules'])) ? $_POST['modules'] : [];
    $computed_deltas = null;
    if ($module_access_submitted && function_exists('gfx_compute_override_deltas')) {
        $computed_deltas = gfx_compute_override_deltas($role, $submitted_modules);
    }
    $module_overrides_json = ($computed_deltas !== null) ? json_encode($computed_deltas) : null;
    
    if ($user_id > 0) {
        // UPDATE existing user
        
        // Prevent self-deactivation via form
        if ($user_id == $_SESSION['user_id'] && strtolower($status) === 'deactivated') {
            echo json_encode(['success' => false, 'message' => 'You cannot deactivate your own account']);
            return;
        }

        // Preserve existing overrides only if the form did not submit module controls at all
        $prev_overrides_raw = null;
        $prev_stmt = $conn->prepare("SELECT username, role, module_overrides FROM users WHERE user_id = ? LIMIT 1");
        if ($prev_stmt) {
            $prev_stmt->bind_param("i", $user_id);
            $prev_stmt->execute();
            $prev_row = $prev_stmt->get_result()->fetch_assoc();
            $prev_stmt->close();
            if ($prev_row) {
                $prev_overrides_raw = $prev_row['module_overrides'] ?? null;
                if (!$module_access_submitted) {
                    $module_overrides_json = (strtolower($role) === 'super_admin' || in_array(strtolower($role), ['student', 'client', 'client_sub'], true))
                        ? null
                        : $prev_overrides_raw;
                }
            }
        }

        // Check if email is already taken by another user
        $stmt = $conn->prepare("SELECT user_id FROM users WHERE email = ? AND user_id != ?");
        $stmt->bind_param("si", $email, $user_id);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows > 0) {
            echo json_encode(['success' => false, 'message' => 'Email is already taken by another user']);
            $stmt->close();
            return;
        }
        $stmt->close();
        
        // Update with or without password
        if (!empty($password)) {
            // Validate password length
            if (strlen($password) < 8) {
                echo json_encode(['success' => false, 'message' => 'Password must be at least 8 characters']);
                return;
            }
            
            $hashed_password = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $conn->prepare("UPDATE users SET name = ?, gender = ?, work_mode = ?, email = ?, role = ?, status = ?, password = ?, client_id = ?, module_overrides = ? WHERE user_id = ?");
            $stmt->bind_param("sssssssisi", $name, $gender, $work_mode, $email, $role, $status, $hashed_password, $client_id, $module_overrides_json, $user_id);
        } else {
            $stmt = $conn->prepare("UPDATE users SET name = ?, gender = ?, work_mode = ?, email = ?, role = ?, status = ?, client_id = ?, module_overrides = ? WHERE user_id = ?");
            $stmt->bind_param("ssssssisi", $name, $gender, $work_mode, $email, $role, $status, $client_id, $module_overrides_json, $user_id);
        }
        
        if ($stmt->execute()) {
            if ($module_access_submitted && $prev_overrides_raw !== $module_overrides_json && function_exists('logActivity')) {
                $g_list = $computed_deltas['grant'] ?? [];
                $r_list = $computed_deltas['revoke'] ?? [];
                $desc = ($computed_deltas === null)
                    ? "Reset custom module access for user '{$name}' (#{$user_id}) to '{$role}' defaults."
                    : "Updated module overrides for '{$name}' (#{$user_id}, role: {$role}): +[" . implode(', ', $g_list) . "] -[" . implode(', ', $r_list) . "]";
                logActivity($conn, 'update_user_modules', $desc, 'user', $user_id);
            }
            echo json_encode(['success' => true, 'message' => 'User updated successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to update user: ' . $stmt->error]);
        }
        
        $stmt->close();
        
    } else {
        // INSERT new user
        
        // Validate username for new user
        if (empty($username)) {
            echo json_encode(['success' => false, 'message' => 'Username is required']);
            return;
        }
        
        // Validate password for new user
        if (empty($password)) {
            echo json_encode(['success' => false, 'message' => 'Password is required for new users']);
            return;
        }
        
        if (strlen($password) < 8) {
            echo json_encode(['success' => false, 'message' => 'Password must be at least 8 characters']);
            return;
        }
        
        // Check if email already exists
        $stmt = $conn->prepare("SELECT user_id FROM users WHERE email = ?");
        $stmt->bind_param("s", $email);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows > 0) {
            echo json_encode(['success' => false, 'message' => 'Email is already registered']);
            $stmt->close();
            return;
        }
        $stmt->close();
        
        // Check if username already exists
        $stmt = $conn->prepare("SELECT user_id FROM users WHERE username = ?");
        $stmt->bind_param("s", $username);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows > 0) {
            echo json_encode(['success' => false, 'message' => 'Username is already taken']);
            $stmt->close();
            return;
        }
        $stmt->close();
        
        // Hash password and insert
        $hashed_password = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $conn->prepare("INSERT INTO users (name, gender, work_mode, email, username, role, status, password, client_id, module_overrides, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
        $stmt->bind_param("ssssssssis", $name, $gender, $work_mode, $email, $username, $role, $status, $hashed_password, $client_id, $module_overrides_json);
        
        if ($stmt->execute()) {
            $new_uid = (int)$stmt->insert_id;
            if ($computed_deltas !== null && function_exists('logActivity')) {
                $g_list = $computed_deltas['grant'] ?? [];
                $r_list = $computed_deltas['revoke'] ?? [];
                logActivity(
                    $conn,
                    'update_user_modules',
                    "Created user '{$name}' (#{$new_uid}, role: {$role}) with module overrides: +[" . implode(', ', $g_list) . "] -[" . implode(', ', $r_list) . "]",
                    'user',
                    $new_uid
                );
            }
            // Send welcome email
            require_once __DIR__ . '/../core/task_email_helper.php';
            $heading = "Welcome to Graphicafix!";
            $subject = $heading;
            
            $loginUrl = 'https://graphicafix.com/login.php'; // Adjust based on portal
            if ($role === 'student' || $role === 'teacher') {
                $loginUrl = 'https://graphicafix.com/portal/login.php';
            } else {
                $loginUrl = 'https://graphicafix.com/admin/login.php';
            }
            
            $bodyHtml = "
<p style='margin: 0 0 20px 0; font-size: 16px; font-weight: 600; color: #0f172a;'>Hello " . htmlspecialchars($name) . ",</p>
<p style='margin: 0 0 24px 0; color: #475569;'>Your account has been successfully created on <strong style='color:#0f172a;'>Graphicafix</strong>.</p>

<div style='background: #f8fafc; border-radius: 12px; padding: 24px; border: 1px solid #e2e8f0; margin-bottom: 24px;'>
    <table style='width: 100%; border-collapse: collapse;'>
        <tr>
            <td style='padding: 8px 0; color: #64748b; font-weight: 600; font-size: 13.5px; width: 130px; border-bottom: 1px solid #f1f5f9;'>Name:</td>
            <td style='padding: 8px 0; color: #0f172a; font-weight: 700; font-size: 14.5px; border-bottom: 1px solid #f1f5f9;'>" . htmlspecialchars($name) . "</td>
        </tr>
        <tr>
            <td style='padding: 8px 0; color: #64748b; font-weight: 600; font-size: 13.5px; border-bottom: 1px solid #f1f5f9;'>Gender:</td>
            <td style='padding: 8px 0; color: #0f172a; font-weight: 700; font-size: 14.5px; border-bottom: 1px solid #f1f5f9;'>" . htmlspecialchars($gender) . "</td>
        </tr>
        <tr>
            <td style='padding: 8px 0; color: #64748b; font-weight: 600; font-size: 13.5px; border-bottom: 1px solid #f1f5f9;'>Username:</td>
            <td style='padding: 8px 0; color: #0f172a; font-weight: 700; font-size: 14.5px; border-bottom: 1px solid #f1f5f9;'>" . htmlspecialchars($username) . "</td>
        </tr>
        <tr>
            <td style='padding: 8px 0; color: #64748b; font-weight: 600; font-size: 13.5px; border-bottom: 1px solid #f1f5f9;'>Email:</td>
            <td style='padding: 8px 0; color: #0f172a; font-weight: 700; font-size: 14px; border-bottom: 1px solid #f1f5f9;'>" . htmlspecialchars($email) . "</td>
        </tr>
        <tr>
            <td style='padding: 8px 0; color: #64748b; font-weight: 600; font-size: 13.5px;'>Role:</td>
            <td style='padding: 8px 0; color: #0f172a; font-weight: 700; font-size: 14px;'>" . htmlspecialchars(ucfirst($role)) . "</td>
        </tr>
    </table>
</div>

<div style='margin: 32px 0 20px 0; text-align: center;'>
    <a href='{$loginUrl}' style='background: linear-gradient(135deg, #024442 0%, #035e5b 100%); color: #ffffff; text-decoration: none; padding: 14px 32px; border-radius: 8px; font-weight: 700; font-size: 14.5px; display: inline-block; box-shadow: 0 4px 14px rgba(2,68,66,0.25); letter-spacing: 0.3px;'>Login to Your Account &rarr;</a>
</div>

<p style='margin: 20px 0 0 0; color: #475569;'>We recommend changing your password after your first login for security purposes.</p>";
            
            sendTaskEmail($email, $subject, $heading, $bodyHtml, 0);

            echo json_encode(['success' => true, 'message' => 'User created successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to create user: ' . $stmt->error]);
        }
        
        $stmt->close();
    }
}

function deleteUser($conn) {
    $user_id = intval($_GET['id'] ?? 0);
    
    if ($user_id <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid user ID']);
        return;
    }
    
    // Prevent deleting yourself
    if ($user_id == $_SESSION['user_id']) {
        echo json_encode(['success' => false, 'message' => 'You cannot delete your own account']);
        return;
    }

    // Protect primary super admins
    $checkStmt = $conn->prepare("SELECT username FROM users WHERE user_id = ?");
    $checkStmt->bind_param("i", $user_id);
    $checkStmt->execute();
    $targetUser = $checkStmt->get_result()->fetch_assoc();
    $checkStmt->close();
    if ($targetUser && in_array(strtolower($targetUser['username']), ['sbano', 'ibad', 'ibadshalmany'])) {
        echo json_encode(['success' => false, 'message' => 'Primary Super Admin accounts cannot be deleted']);
        return;
    }

    $stmt = $conn->prepare("DELETE FROM users WHERE user_id = ?");
    $stmt->bind_param("i", $user_id);
    
    if ($stmt->execute()) {
        if ($stmt->affected_rows > 0) {
            echo json_encode(['success' => true, 'message' => 'User deleted successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'User not found']);
        }
    } else {
        echo json_encode(['success' => false, 'message' => 'Failed to delete user: ' . $stmt->error]);
    }
    
    $stmt->close();
}

$conn->close();
?>