<?php
/**
 * core/security_helper.php
 * Centralized Security, CSRF, Input/Output Sanitization, Safe Upload, and RBAC Policy Engine
 * Graphicafix System
 */

// ══════════════════════════════════════════════════════════════════════════════
// 1. UNIFIED CSRF PROTECTION
// ══════════════════════════════════════════════════════════════════════════════

if (!function_exists('gfx_csrf_token')) {
    function gfx_csrf_token(): string {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            @session_start();
        }
        // Keep _csrf_token (anti_spam) and csrf_token (mail/chat/blogs) synchronized
        $existing = $_SESSION['_csrf_token'] ?? ($_SESSION['csrf_token'] ?? '');
        if (!is_string($existing) || strlen($existing) < 32) {
            $existing = bin2hex(random_bytes(32));
        }
        $_SESSION['_csrf_token'] = $existing;
        $_SESSION['csrf_token']  = $existing;
        return $existing;
    }
}

if (!function_exists('gfx_csrf_field')) {
    function gfx_csrf_field(): string {
        $token = htmlspecialchars(gfx_csrf_token(), ENT_QUOTES, 'UTF-8');
        return '<input type="hidden" name="_csrf_token" value="' . $token . '">';
    }
}

if (!function_exists('gfx_verify_csrf')) {
    function gfx_verify_csrf(bool $allow_get_token = false, ?array $json_body = null): bool {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            @session_start();
        }
        $expected = $_SESSION['_csrf_token'] ?? ($_SESSION['csrf_token'] ?? '');
        if (!is_string($expected) || $expected === '') {
            return false;
        }

        $candidates = [
            $_POST['_csrf_token'] ?? null,
            $_POST['csrf_token'] ?? null,
            $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null,
        ];
        if (is_array($json_body)) {
            $candidates[] = $json_body['_csrf_token'] ?? null;
            $candidates[] = $json_body['csrf_token'] ?? null;
        }
        if ($allow_get_token) {
            $candidates[] = $_GET['_csrf_token'] ?? null;
            $candidates[] = $_GET['csrf_token'] ?? null;
        }

        foreach ($candidates as $cand) {
            if (is_string($cand) && $cand !== '' && hash_equals($expected, trim($cand))) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('gfx_require_csrf')) {
    function gfx_require_csrf(bool $is_json = false, ?string $redirect_url = null, bool $allow_get_token = false, ?array $json_body = null): void {
        if (gfx_verify_csrf($allow_get_token, $json_body)) {
            return;
        }
        http_response_code(403);
        if ($is_json) {
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode([
                'success' => false,
                'ok'      => false,
                'message' => 'Security token invalid or expired. Please refresh the page and try again.'
            ]);
            exit;
        }
        $_SESSION['toast_msg']  = 'Security validation failed (invalid or expired CSRF token). Please refresh and try again.';
        $_SESSION['toast_type'] = 'error';
        if ($redirect_url && !headers_sent()) {
            header('Location: ' . $redirect_url);
            exit;
        }
        die('403 Forbidden: Invalid or expired security token. Please go back, refresh the page, and try again.');
    }
}

// ══════════════════════════════════════════════════════════════════════════════
// 2. OUTPUT & URL SANITIZATION
// ══════════════════════════════════════════════════════════════════════════════

if (!function_exists('gfx_h')) {
    function gfx_h($value): string {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('gfx_safe_url')) {
    /**
     * Sanitize a URL for safe use in href/src attributes (blocks javascript:, data:, vbscript: XSS).
     */
    function gfx_safe_url(?string $url, string $fallback = '#'): string {
        $url = trim((string)($url ?? ''));
        if ($url === '') {
            return $fallback;
        }
        // Strip ASCII control characters and whitespace tricks before protocol check
        $normalized = preg_replace('/[\x00-\x20\x7F]+/', '', $url);
        if (preg_match('/^(javascript|vbscript|data):/i', $normalized)) {
            return $fallback;
        }
        // Allow relative paths (not protocol-relative //evil.com)
        if (strpos($url, '/') === 0 && strpos($url, '//') !== 0) {
            return $url;
        }
        // Allow explicit safe schemes
        if (preg_match('/^(https?:|mailto:|tel:)/i', $normalized)) {
            return $url;
        }
        // Allow simple relative file paths without a colon before first slash
        if (preg_match('/^[a-zA-Z0-9_\-\.\/]+(\?[a-zA-Z0-9_\-\.=&%+]*)?(#[a-zA-Z0-9_\-]*)?$/', $url)) {
            return $url;
        }
        return $fallback;
    }
}

if (!function_exists('gfx_sanitize_month')) {
    function gfx_sanitize_month(?string $month, ?string $fallback = null): string {
        $m = trim((string)($month ?? ''));
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
            return $m;
        }
        return $fallback ?? date('Y-m');
    }
}

if (!function_exists('gfx_sanitize_date')) {
    function gfx_sanitize_date(?string $date, ?string $fallback = null): ?string {
        $d = trim((string)($date ?? ''));
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) {
            if (checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                return $d;
            }
        }
        return $fallback;
    }
}

// ══════════════════════════════════════════════════════════════════════════════
// 3. HARDENED FILE UPLOAD HANDLER
// ══════════════════════════════════════════════════════════════════════════════

if (!function_exists('gfx_handle_safe_upload')) {
    /**
     * Validate and safely store an uploaded file.
     *
     * @param array  $file         Single $_FILES entry
     * @param array  $allowed_exts Lowercase extension allowlist (e.g., ['jpg','png','pdf'])
     * @param int    $max_bytes    Maximum file size in bytes
     * @param string $dest_dir     Absolute or relative filesystem directory to write into
     * @param string $prefix       Filename prefix
     * @return array ['success' => bool, 'filename' => string, 'filepath' => string, 'orig_name' => string, 'size' => int, 'error' => string]
     */
    function gfx_handle_safe_upload(array $file, array $allowed_exts, int $max_bytes, string $dest_dir, string $prefix = 'file'): array {
        $fail = static function (string $msg): array {
            return ['ok' => false, 'success' => false, 'filename' => '', 'filepath' => '', 'orig_name' => '', 'size' => 0, 'error' => $msg];
        };

        if (empty($file['name']) || !isset($file['tmp_name'])) {
            return $fail('No file uploaded.');
        }
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return $fail('File upload failed (error code ' . intval($file['error'] ?? -1) . ').');
        }
        $size = intval($file['size'] ?? 0);
        if ($size <= 0 || $size > $max_bytes) {
            $max_mb = round($max_bytes / (1024 * 1024), 1);
            return $fail("File size must be between 1 byte and {$max_mb} MB.");
        }

        $orig_name = basename((string)$file['name']);
        $ext = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));
        $allowed_lower = array_map('strtolower', $allowed_exts);

        // Hard-block executable & active web extensions regardless of caller list
        $dangerous_exts = [
            'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'phps',
            'htaccess', 'htpasswd', 'ini', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash',
            'exe', 'bat', 'cmd', 'com', 'msi', 'dll', 'scr', 'vbs', 'js', 'mjs',
            'html', 'htm', 'xhtml', 'shtml', 'asp', 'aspx', 'jsp', 'jspx', 'svg'
        ];
        if ($ext === '' || in_array($ext, $dangerous_exts, true) || !in_array($ext, $allowed_lower, true)) {
            return $fail('File type .' . ($ext ?: 'unknown') . ' is not allowed.');
        }

        // Reject double extensions containing executable tokens (e.g., shell.php.jpg)
        if (preg_match('/\.(php\d?|phtml|phar|htaccess|asp|aspx|jsp|cgi|sh|exe|html?|svg)\./i', $orig_name)) {
            return $fail('Suspicious multi-extension filename rejected.');
        }

        // Verify uploaded temp file genuinely came via HTTP POST upload
        if (!is_uploaded_file($file['tmp_name'])) {
            return $fail('Invalid upload source.');
        }

        // For image uploads, verify actual image structure via getimagesize
        $image_exts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];
        if (in_array($ext, $image_exts, true)) {
            $img_info = @getimagesize($file['tmp_name']);
            if ($img_info === false) {
                return $fail('Uploaded file is not a valid image.');
            }
        }

        // Inspect first 4KB for embedded PHP tags in text/script-like uploads
        $head = @file_get_contents($file['tmp_name'], false, null, 0, 4096);
        if (is_string($head) && preg_match('/<\?(php|=)/i', $head)) {
            return $fail('File content rejected by security scan.');
        }

        if (!is_dir($dest_dir)) {
            @mkdir($dest_dir, 0755, true);
        }

        $safe_prefix = preg_replace('/[^a-zA-Z0-9_-]/', '', $prefix) ?: 'file';
        try {
            $rand = bin2hex(random_bytes(8));
        } catch (Throwable $e) {
            $rand = uniqid('', true);
        }
        $safe_filename = $safe_prefix . '_' . date('Ymd_His') . '_' . $rand . '.' . $ext;
        $target_path = rtrim($dest_dir, '/\\') . DIRECTORY_SEPARATOR . $safe_filename;

        if (!move_uploaded_file($file['tmp_name'], $target_path)) {
            return $fail('Failed to move uploaded file to destination.');
        }

        return [
            'ok'        => true,
            'success'   => true,
            'filename'  => $safe_filename,
            'filepath'  => $target_path,
            'orig_name' => $orig_name,
            'size'      => $size,
            'error'     => ''
        ];
    }
}

// ══════════════════════════════════════════════════════════════════════════════
// 4. CENTRALIZED ROLE-BASED ACCESS CONTROL (RBAC) POLICY MATRIX
// ══════════════════════════════════════════════════════════════════════════════

if (!function_exists('gfx_normalize_role')) {
    function gfx_normalize_role(?string $role): string {
        $r = strtolower(trim((string)($role ?? '')));
        if ($r === 'superadmin') return 'super_admin';
        return $r;
    }
}

// ── Tasks RBAC (Double-Validated: UI + Server) ──
if (!function_exists('gfx_can_create_task')) {
    function gfx_can_create_task(?string $role): bool {
        if (function_exists('gfx_has_module_access')) {
            return gfx_has_module_access($role, 'tasks_manage');
        }
        return in_array(gfx_normalize_role($role), ['super_admin', 'admin', 'pm', 'manager'], true);
    }
}

if (!function_exists('gfx_can_edit_task')) {
    function gfx_can_edit_task(?string $role): bool {
        if (function_exists('gfx_has_module_access')) {
            return gfx_has_module_access($role, 'tasks_manage');
        }
        return in_array(gfx_normalize_role($role), ['super_admin', 'admin', 'pm', 'manager'], true);
    }
}

if (!function_exists('gfx_can_delete_task')) {
    function gfx_can_delete_task(?string $role): bool {
        $r = gfx_normalize_role($role);
        if ($r === 'super_admin') return true;
        if (!in_array($r, ['admin', 'pm'], true)) return false;
        return !function_exists('gfx_has_module_access') || gfx_has_module_access($r, 'tasks_manage');
    }
}

if (!function_exists('gfx_can_complete_task')) {
    function gfx_can_complete_task(?string $role): bool {
        if (function_exists('gfx_has_module_access')) {
            return gfx_has_module_access($role, 'tasks_manage');
        }
        return in_array(gfx_normalize_role($role), ['super_admin', 'admin', 'pm', 'manager'], true);
    }
}

if (!function_exists('gfx_can_cancel_task')) {
    function gfx_can_cancel_task(?string $role): bool {
        if (function_exists('gfx_has_module_access')) {
            return gfx_has_module_access($role, 'tasks_manage');
        }
        return in_array(gfx_normalize_role($role), ['super_admin', 'admin', 'pm', 'manager'], true);
    }
}

if (!function_exists('gfx_can_edit_task_brief')) {
    function gfx_can_edit_task_brief(?string $role): bool {
        if (function_exists('gfx_has_module_access')) {
            return gfx_has_module_access($role, 'tasks_manage');
        }
        return in_array(gfx_normalize_role($role), ['super_admin', 'admin', 'pm', 'manager'], true);
    }
}

if (!function_exists('gfx_can_manage_task_types')) {
    function gfx_can_manage_task_types(?string $role): bool {
        if (function_exists('gfx_has_module_access')) {
            return gfx_has_module_access($role, 'task_types');
        }
        return in_array(gfx_normalize_role($role), ['super_admin', 'admin'], true);
    }
}

// ── Finance, Billing & Payroll RBAC (Double-Validated: UI + Server) ──
// CLASSIFIED: Strictly locked to super_admin only (immune to module overrides)
if (!function_exists('gfx_can_manage_invoices')) {
    function gfx_can_manage_invoices(?string $role): bool {
        return gfx_normalize_role($role) === 'super_admin';
    }
}

// CLASSIFIED: Strictly locked to super_admin only (immune to module overrides)
if (!function_exists('gfx_can_manage_bank_accounts')) {
    function gfx_can_manage_bank_accounts(?string $role): bool {
        return gfx_normalize_role($role) === 'super_admin';
    }
}

if (!function_exists('gfx_can_manage_quotations')) {
    function gfx_can_manage_quotations(?string $role): bool {
        if (function_exists('gfx_has_module_access')) {
            return gfx_has_module_access($role, 'quotations');
        }
        return in_array(gfx_normalize_role($role), ['super_admin', 'admin', 'sales'], true);
    }
}

if (!function_exists('gfx_can_approve_quotation')) {
    function gfx_can_approve_quotation(?string $role): bool {
        $r = gfx_normalize_role($role);
        if ($r === 'super_admin') return true;
        if ($r !== 'admin') return false;
        return !function_exists('gfx_has_module_access') || gfx_has_module_access($r, 'quotations');
    }
}

// CLASSIFIED: Strictly locked to super_admin only (immune to module overrides)
if (!function_exists('gfx_can_delete_quotation')) {
    function gfx_can_delete_quotation(?string $role): bool {
        return gfx_normalize_role($role) === 'super_admin';
    }
}

if (!function_exists('gfx_can_manage_payroll')) {
    function gfx_can_manage_payroll(?string $role): bool {
        if (function_exists('gfx_has_module_access')) {
            return gfx_has_module_access($role, 'payroll');
        }
        return in_array(gfx_normalize_role($role), ['super_admin', 'admin', 'hrm'], true);
    }
}

if (!function_exists('gfx_can_access_procurement')) {
    function gfx_can_access_procurement(?string $role): bool {
        if (function_exists('gfx_has_module_access')) {
            return gfx_has_module_access($role, 'procurement');
        }
        return in_array(gfx_normalize_role($role), ['super_admin', 'admin', 'pm', 'manager', 'sales'], true);
    }
}

// ── Operations, CRM, HR & Content RBAC ──
if (!function_exists('gfx_can_access_sales_radar')) {
    function gfx_can_access_sales_radar(?string $role): bool {
        if (function_exists('gfx_has_module_access')) {
            return gfx_has_module_access($role, 'sales_radar');
        }
        return in_array(gfx_normalize_role($role), ['super_admin', 'admin', 'manager', 'pm', 'sales'], true);
    }
}

if (!function_exists('gfx_can_manage_notices')) {
    function gfx_can_manage_notices(?string $role): bool {
        if (function_exists('gfx_has_module_access')) {
            return gfx_has_module_access($role, 'notices_manage');
        }
        return in_array(gfx_normalize_role($role), ['super_admin', 'admin', 'manager', 'hrm', 'pm'], true);
    }
}

if (!function_exists('gfx_can_manage_resources')) {
    function gfx_can_manage_resources(?string $role): bool {
        if (function_exists('gfx_has_module_access')) {
            return gfx_has_module_access($role, 'resources');
        }
        return in_array(gfx_normalize_role($role), ['super_admin', 'admin'], true);
    }
}

if (!function_exists('gfx_can_manage_services')) {
    function gfx_can_manage_services(?string $role): bool {
        $r = gfx_normalize_role($role);
        if ($r === 'super_admin') return true;
        if (function_exists('gfx_get_current_user_overrides')) {
            $ov = gfx_get_current_user_overrides($r);
            if (in_array('services', $ov['grant'], true)) return true;
            if (in_array('services', $ov['revoke'], true)) return false;
        }
        return in_array($r, ['admin', 'pm', 'manager'], true);
    }
}

// CLASSIFIED: Strictly locked to super_admin only (immune to module overrides)
if (!function_exists('gfx_can_manage_progress_reports')) {
    function gfx_can_manage_progress_reports(?string $role): bool {
        return gfx_normalize_role($role) === 'super_admin';
    }
}

if (!function_exists('gfx_can_manage_projects')) {
    function gfx_can_manage_projects(?string $role): bool {
        if (function_exists('gfx_has_module_access')) {
            return gfx_has_module_access($role, 'projects_manage');
        }
        return in_array(gfx_normalize_role($role), ['super_admin', 'admin', 'pm', 'manager'], true);
    }
}

if (!function_exists('gfx_can_delete_project')) {
    function gfx_can_delete_project(?string $role): bool {
        $r = gfx_normalize_role($role);
        if ($r === 'super_admin') return true;
        if (!in_array($r, ['admin', 'pm'], true)) return false;
        return !function_exists('gfx_has_module_access') || gfx_has_module_access($r, 'projects_manage');
    }
}

if (!function_exists('gfx_can_manage_team')) {
    function gfx_can_manage_team(?string $role): bool {
        if (function_exists('gfx_has_module_access')) {
            return gfx_has_module_access($role, 'team_hr');
        }
        return in_array(gfx_normalize_role($role), ['super_admin', 'admin', 'hrm'], true);
    }
}

if (!function_exists('gfx_can_view_all_login_history')) {
    function gfx_can_view_all_login_history(?string $role): bool {
        return in_array(gfx_normalize_role($role), ['super_admin', 'admin', 'manager'], true);
    }
}

if (!function_exists('gfx_is_internal_staff')) {
    function gfx_is_internal_staff(?string $role): bool {
        return in_array(gfx_normalize_role($role), ['super_admin', 'admin', 'pm', 'manager', 'hrm', 'sales', 'user', 'teacher'], true);
    }
}

if (!function_exists('gfx_ensure_client_sub_invoice_column')) {
    /**
     * Auto-add users.can_view_invoices TINYINT(1) DEFAULT 0 if missing.
     */
    function gfx_ensure_client_sub_invoice_column($conn): bool {
        if (!$conn || !($conn instanceof mysqli)) return false;
        static $checked = false;
        if ($checked) return true;
        try {
            $res = @$conn->query("SHOW COLUMNS FROM users LIKE 'can_view_invoices'");
            if ($res && $res->num_rows === 0) {
                @$conn->query("ALTER TABLE users ADD COLUMN can_view_invoices TINYINT(1) NOT NULL DEFAULT 0");
            }
            $checked = true;
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('gfx_is_admin_page_allowed')) {
    /**
     * Centralized Page-Level Access Distribution Matrix for /admin/*.php
     * Evaluates classified lockouts and per-user module overrides first, then falls back to role defaults.
     */
    function gfx_is_admin_page_allowed(?string $role, string $script, ?array $overrides = null): bool {
        $r = gfx_normalize_role($role);
        $script = basename($script);

        if ($r === 'super_admin') {
            return true;
        }

        if (function_exists('gfx_module_override_for_script')) {
            $override_decision = gfx_module_override_for_script($r, $script, $overrides);
            if ($override_decision !== null) {
                return $override_decision;
            }
        }

        // Common authenticated pages allowed for all internal staff roles
        $staff_common = [
            'index.php', 'profile.php', 'profile_edit.php', 'logout.php',
            'mailbox.php', 'mailbox_settings.php', 'team_chat.php',
            'dpr.php', 'attendance.php', 'my_salary.php', 'deduction_tickets.php',
            'entertainment.php', 'entertainment_api.php', 'notice_details.php', 'print_notice.php',
            'login_history.php', 'notifications.php', 'teacher_notices.php'
        ];

        $matrix = [
            'client' => [
                'index.php', 'client_projects.php', 'client_project_details.php',
                'client_progress_reports.php',
                'client_invoices.php', 'client_users.php', 'client_info.php',
                'client_approval.php', 'profile.php', 'profile_edit.php', 'logout.php'
            ],
            'client_sub' => [
                'index.php', 'client_projects.php', 'client_project_details.php',
                'client_progress_reports.php',
                'client_approval.php', 'profile.php', 'profile_edit.php', 'logout.php'
            ],
            'user' => array_merge($staff_common, [
                'manage_projects.php', 'project_details.php',
                'tasks.php', 'task_details.php', 'manage_notices.php'
            ]),
            'hrm' => array_merge($staff_common, [
                'manage_team.php', 'salaries.php', 'manage_applications.php',
                'manage_notices.php', 'manage_notifications.php', 'tasks.php', 'task_details.php'
            ]),
            'sales' => array_merge($staff_common, [
                'sales_visits.php', 'sales_response_unit.php',
                'package_onboardings.php', 'reviews.php',
                'create_quotation.php', 'edit_quotation.php', 'quotation_details.php',
                'price_calculator.php', 'print_procurement.php', 'print_vendors.php',
                'print_orders.php', 'vendor_login.php', 'print_vendor_portal.php',
                'manage_projects.php', 'project_details.php',
                'tasks.php', 'task_details.php', 'manage_notices.php',
                'manage_services.php', 'service_details.php', 'newsletter.php', 'correspondence.php'
            ]),
            'pm' => array_merge($staff_common, [
                'manage_projects.php', 'project_add.php', 'edit_project.php',
                'delete_project.php', 'project_details.php', 'client_approval.php',
                'tasks.php', 'create_task.php', 'task_details.php', 'task_reports.php',
                'manage_services.php', 'service_add.php', 'edit_service.php',
                'service_details.php', 'delete_service.php', 'delete_package.php',
                'price_calculator.php', 'print_procurement.php', 'print_vendors.php',
                'print_orders.php', 'vendor_login.php', 'print_vendor_portal.php',
                'reviews.php', 'sales_visits.php', 'sales_response_unit.php',
                'manage_notices.php', 'manage_notifications.php',
                'activity_logs.php', 'correspondence.php'
            ]),
            'manager' => array_merge($staff_common, [
                'manage_projects.php', 'edit_project.php', 'project_details.php',
                'tasks.php', 'create_task.php', 'task_details.php', 'task_reports.php',
                'manage_services.php', 'service_add.php', 'edit_service.php',
                'service_details.php', 'delete_service.php', 'delete_package.php',
                'price_calculator.php', 'print_procurement.php', 'print_vendors.php',
                'print_orders.php', 'vendor_login.php', 'print_vendor_portal.php',
                'manage_blogs.php', 'create_blog.php', 'edit_blog.php',
                'newsletter.php', 'correspondence.php',
                'manage_notices.php', 'manage_notifications.php',
                'sales_visits.php', 'sales_response_unit.php', 'activity_logs.php'
            ]),
            'admin' => array_merge($staff_common, [
                'manage_team.php', 'salaries.php', 'manage_applications.php',
                'admin_teacher_docs.php', 'activity_logs.php',
                'manage_projects.php', 'project_add.php', 'edit_project.php',
                'delete_project.php', 'project_details.php', 'client_approval.php',
                'tasks.php', 'create_task.php', 'task_details.php', 'task_reports.php', 'task_types.php',
                'manage_services.php', 'service_add.php', 'edit_service.php',
                'service_details.php', 'delete_service.php', 'delete_package.php',
                'manage_resources.php', 'manage_notices.php', 'manage_notifications.php',
                'sales_response_unit.php', 'sales_visits.php',
                'reviews.php', 'package_onboardings.php',
                'create_quotation.php', 'edit_quotation.php', 'quotation_details.php',
                'price_calculator.php', 'print_procurement.php', 'print_vendors.php',
                'print_orders.php', 'vendor_login.php', 'print_vendor_portal.php',
                'manage_courses.php',
                'manage_blogs.php', 'create_blog.php', 'edit_blog.php',
                'correspondence.php', 'newsletter.php'
            ]),
            'teacher' => array_merge($staff_common, [
                'teacher_courses.php', 'teacher_assignments.php', 'teacher_documents.php',
                'teacher_lectures.php', 'teacher_notices.php', 'student_queries.php',
                'manage_courses.php'
            ]),
        ];

        if (!isset($matrix[$r])) {
            return in_array($script, ['index.php', 'profile.php', 'profile_edit.php', 'logout.php'], true);
        }

        return in_array($script, $matrix[$r], true);
    }
}
