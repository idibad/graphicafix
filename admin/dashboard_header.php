<?php
// ── Prevent caching ───────────────────────────────────────────────────────────
header("Cache-Control: no-cache, no-store, must-revalidate");
header("Pragma: no-cache");
header("Expires: 0");

require_once __DIR__ . '/../core/config.php';
// ── Auth check ────────────────────────────────────────────────────────────────
if (!isset($_SESSION['username'])) {
    header("Location: login.php");
    exit;
}

// ── Fetch user ────────────────────────────────────────────────────────────────
$username = $_SESSION['username'];
$stmt_curr = $conn->prepare("SELECT * FROM users WHERE username = ?");
$stmt_curr->bind_param("s", $username);
$stmt_curr->execute();
$data = $stmt_curr->get_result()->fetch_assoc();
$stmt_curr->close();

$user_status = strtolower(trim($data['status'] ?? 'active'));
if (!$data || $user_status !== 'active') {
    session_unset();
    session_destroy();
    header("Location: login.php?error=deactivated");
    exit;
}

$name    = $data['name'];
$phone   = $data['phone'];
$email   = $data['email'];
$user_id = $data['user_id'];
$role    = strtolower($data['role']); // super_admin | admin | user | client | teacher | student
$_SESSION['user_id'] = $user_id;
$_SESSION['role']    = $role;
$_SESSION['name']    = $name;

// Initialize per-user module permission overrides (Role Defaults + Grants/Revokes)
$user_module_overrides_raw = $data['module_overrides'] ?? null;
if (function_exists('gfx_set_current_user_permissions')) {
    gfx_set_current_user_permissions((int)$user_id, $role, $user_module_overrides_raw);
}

$is_super_admin   = ($role === 'super_admin' || $role === 'superadmin');
$is_admin_officer = ($role === 'admin');
$is_admin         = ($is_super_admin || $is_admin_officer);
$is_manager       = ($role === 'manager');
$is_pm            = ($role === 'pm');
$is_hrm           = ($role === 'hrm');
$is_any_admin     = ($is_super_admin || $is_admin_officer);
$client_sub_can_view_invoices = ($role === 'client_sub' && !empty($data['can_view_invoices']));

$can_edit = ($is_super_admin || $is_admin_officer || $role === 'pm' || $role === 'manager');
$can_create_project = ($is_super_admin || $role === 'pm');

// ── Centralized Role-Based Access Control (RBAC) Enforcement ──────────────────
$current_admin_script = basename($_SERVER['PHP_SELF'] ?? '');

// 1. Students belong strictly to the LMS Portal (/portal/)
if ($role === 'student') {
    $portal_redirect = (defined('PORTAL_URL') ? PORTAL_URL : (defined('BASE_URL') ? BASE_URL . 'portal/' : '../portal/'));
    header("Location: " . $portal_redirect);
    exit;
}

// 2. Enforce centralized page-level role allowlist across ALL roles (clients, staff, HR, sales, PM, manager, admin, teacher)
$allow_client_sub_invoices = ($role === 'client_sub' && $current_admin_script === 'client_invoices.php' && $client_sub_can_view_invoices);
if (!$allow_client_sub_invoices && function_exists('gfx_is_admin_page_allowed') && !gfx_is_admin_page_allowed($role, $current_admin_script)) {
    if ($role === 'client' || $role === 'client_sub') {
        header("Location: index.php?error=unauthorized");
    } else {
        $_SESSION['toast_msg']  = 'Access denied: Your role does not have permission to view that section.';
        $_SESSION['toast_type'] = 'error';
        header("Location: index.php?error=unauthorized");
    }
    exit;
}

// Ensure unified CSRF token is initialized for this session
$gfx_csrf_token = function_exists('gfx_csrf_token') ? gfx_csrf_token() : '';

// Auto-patch notices table schema
$existing_not_cols = @array_column(
    @$conn->query("SHOW COLUMNS FROM notices")->fetch_all(MYSQLI_ASSOC),
    'Field'
);
if ($existing_not_cols && !in_array('created_by', $existing_not_cols)) {
    @$conn->query("ALTER TABLE notices ADD COLUMN created_by VARCHAR(100) DEFAULT 'Admin'");
}

// Attendance & Payroll Integration
require_once __DIR__ . '/../core/attendance_schema.php';
require_once __DIR__ . '/../core/attendance_helper.php';
ensure_attendance_schema($conn);
if (empty($_SESSION['gfx_att_ded_cleaned'])) {
    cleanupDuplicateAttendanceDeductions($conn);
    $_SESSION['gfx_att_ded_cleaned'] = 1;
}
$today_att_state  = getTodayAttendanceState($conn, $user_id);
$today_attendance = $today_att_state['record'];
$today_override   = $today_att_state['override'];
$user_meta        = getUserAttendanceMeta($conn, $user_id);

// Task Delay & Deductions Integration
require_once __DIR__ . '/../core/task_delay_schema.php';
require_once __DIR__ . '/../core/task_delay_helper.php';
ensure_task_delay_schema($conn);

// ── Helper: check active state for menu / subitems ────────────────────────────
if (!function_exists('isMenuItemActive')) {
    function isMenuItemActive($link) {
        if (empty($link) || $link === '#') return false;
        $current_file = basename($_SERVER['PHP_SELF']);
        $parsed_link = parse_url($link);
        $link_file = basename($parsed_link['path'] ?? '');
        
        if ($current_file !== $link_file) {
            return false;
        }
        
        if (isset($parsed_link['query'])) {
            parse_str($parsed_link['query'], $link_query);
            foreach ($link_query as $k => $v) {
                if (($_GET[$k] ?? '') !== $v) {
                    return false;
                }
            }
            return true;
        } else {
            if (isset($_GET['action']) && $_GET['action'] === 'add' && in_array($link_file, ['manage_users.php', 'manage_clients.php'])) {
                return false;
            }
            if (isset($_GET['log']) && $_GET['log'] === '1' && $link_file === 'sales_response_unit.php') {
                return false;
            }
            if (isset($_GET['add_user']) && $_GET['add_user'] === '1' && $link_file === 'manage_users.php') {
                return false;
            }
            if (isset($_GET['add_client']) && $_GET['add_client'] === '1' && $link_file === 'manage_clients.php') {
                return false;
            }
            return true;
        }
    }
}

// ── Role-based menus (Departmental Architecture) ──────────────────────────
$menus = [
    'super_admin' => [
        [
            'title' => 'Executive & Dashboard',
            'link'  => 'index.php',
            'icon'  => 'fas fa-tachometer-alt',
            'submenus' => [
                ['title' => 'Overview',             'link' => 'index.php',               'icon' => 'fas fa-home'],
                ['title' => 'Mailbox',              'link' => 'mailbox.php',             'icon' => 'fas fa-envelope'],
                ['title' => 'Team Chat',            'link' => 'team_chat.php',           'icon' => 'fas fa-comments'],
                ['title' => 'Daily Reports (DPR)',  'link' => 'dpr.php',                 'icon' => 'fas fa-calendar-check'],
                ['title' => 'Company Notices',      'link' => 'manage_notices.php',      'icon' => 'fas fa-bullhorn'],
                ['title' => 'Notifications',        'link' => 'manage_notifications.php', 'icon' => 'fas fa-bell'],
                ['title' => 'Entertainment Hub',    'link' => 'entertainment.php',       'icon' => 'fas fa-gamepad'],
            ]
        ],
        [
            'title' => 'Human Resources (HRM)',
            'link'  => '#',
            'icon'  => 'fas fa-users-cog',
            'submenus' => [
                ['title' => 'Staff Directory & Team', 'link' => 'manage_team.php',       'icon' => 'fas fa-id-badge'],
                ['title' => 'Staff Attendance',       'link' => 'attendance.php',        'icon' => 'fas fa-user-clock'],
                ['title' => 'Payroll & Salaries',     'link' => 'salaries.php',          'icon' => 'fas fa-file-invoice-dollar'],
                ['title' => 'Deduction Tickets',      'link' => 'deduction_tickets.php', 'icon' => 'fas fa-ticket-alt'],
                ['title' => 'Job Applications',      'link' => 'manage_applications.php','icon' => 'fas fa-file-alt'],
                ['title' => 'System User Accounts',   'link' => 'manage_users.php',      'icon' => 'fas fa-user-shield'],
                ['title' => 'Add User / Staff',       'link' => 'manage_users.php?action=add', 'icon' => 'fas fa-user-plus'],
                ['title' => 'Teacher Documents',      'link' => 'admin_teacher_docs.php','icon' => 'fas fa-folder-open'],
                ['title' => 'Activity Logs',          'link' => 'activity_logs.php',     'icon' => 'fas fa-clipboard-list'],
            ]
        ],
        [
            'title' => 'Projects & Operations',
            'link'  => '#',
            'icon'  => 'fas fa-tasks',
            'submenus' => [
                ['title' => 'All Projects',           'link' => 'manage_projects.php',   'icon' => 'fas fa-folder-open'],
                ['title' => 'Add New Project',        'link' => 'project_add.php',       'icon' => 'fas fa-folder-plus'],
                ['title' => 'Client Progress Reports','link' => 'manage_progress_reports.php', 'icon' => 'fas fa-chart-line'],
                ['title' => 'Project Requests',       'link' => 'project_requests.php',  'icon' => 'fas fa-paper-plane'],
                ['title' => 'Task Board',             'link' => 'tasks.php',             'icon' => 'fas fa-clipboard-list'],
                ['title' => 'Create New Task',        'link' => 'create_task.php',       'icon' => 'fas fa-plus-circle'],
                ['title' => 'Task Performance Reports','link' => 'task_reports.php',     'icon' => 'fas fa-chart-pie'],
                ['title' => 'Services Catalog',       'link' => 'manage_services.php',   'icon' => 'fas fa-concierge-bell'],
                ['title' => 'Add Service',            'link' => 'service_add.php',       'icon' => 'fas fa-plus-circle'],
            ]
        ],
        [
            'title' => 'Sales & CRM',
            'link'  => '#',
            'icon'  => 'fas fa-user-tie',
            'submenus' => [
                ['title' => 'Field Visits & Response','link' => 'sales_response_unit.php','icon' => 'fas fa-satellite-dish'],
                ['title' => 'Clients Database',       'link' => 'manage_clients.php',    'icon' => 'fas fa-building'],
                ['title' => 'Add Client',             'link' => 'manage_clients.php?action=add', 'icon' => 'fas fa-plus-square'],
                ['title' => 'Client Inquiries',       'link' => 'messages.php',          'icon' => 'fas fa-address-book'],
                ['title' => 'Client Reviews',         'link' => 'reviews.php',           'icon' => 'fas fa-star'],
                ['title' => 'Client Questionnaires',  'link' => 'client_questionnaires.php','icon' => 'fas fa-clipboard-check'],
                ['title' => 'Package Onboardings',    'link' => 'package_onboardings.php',  'icon' => 'fas fa-gift'],
            ]
        ],
        [
            'title' => 'Finance & Procurement',
            'link'  => '#',
            'icon'  => 'fas fa-file-invoice-dollar',
            'submenus' => [
                ['title' => 'Invoices Management',    'link' => 'manage_invoices.php',   'icon' => 'fas fa-file-invoice'],
                ['title' => 'Create Invoice',         'link' => 'create_invoice.php',    'icon' => 'fas fa-plus-circle'],
                ['title' => 'Create Quotation',       'link' => 'create_quotation.php',  'icon' => 'fas fa-file-signature'],
                ['title' => 'Price Calculator',       'link' => 'price_calculator.php',  'icon' => 'fas fa-calculator'],
                ['title' => 'Procurement Sheet',      'link' => 'print_procurement.php', 'icon' => 'fas fa-print'],
                ['title' => 'Vendors Directory',      'link' => 'print_vendors.php',     'icon' => 'fas fa-warehouse'],
                ['title' => 'Purchase Orders (POs)',  'link' => 'print_orders.php',      'icon' => 'fas fa-boxes'],
                ['title' => 'Vendor Rate Portal',     'link' => 'vendor_login.php',      'icon' => 'fas fa-sign-in-alt'],
                ['title' => 'Bank Accounts',          'link' => 'manage_bank_accounts.php','icon' => 'fas fa-university'],
            ]
        ],
        [
            'title' => 'Academics & LMS',
            'link'  => '#',
            'icon'  => 'fas fa-graduation-cap',
            'submenus' => [
                ['title' => 'Manage Courses',         'link' => 'manage_courses.php',    'icon' => 'fas fa-book-reader'],
                ['title' => 'Recorded Lectures',      'link' => 'admin_lectures.php',    'icon' => 'fas fa-video'],
                ['title' => 'LMS Student Portal',     'link' => '../portal/index.php',   'icon' => 'fas fa-external-link-alt'],
            ]
        ],
        [
            'title' => 'Media & Marketing',
            'link'  => '#',
            'icon'  => 'fas fa-bullhorn',
            'submenus' => [
                ['title' => 'Company Blogs',          'link' => 'manage_blogs.php',      'icon' => 'fas fa-newspaper'],
                ['title' => 'Write Blog',             'link' => 'create_blog.php',       'icon' => 'fas fa-plus-circle'],
                ['title' => 'Newsletter & Campaigns', 'link' => 'newsletter.php',        'icon' => 'fas fa-bullhorn'],
                ['title' => 'Official Correspondence','link' => 'correspondence.php',    'icon' => 'fas fa-envelope'],
            ]
        ],
        [
            'title' => 'Account & Settings',
            'link'  => 'profile.php',
            'icon'  => 'fas fa-cog',
            'submenus' => [
                ['title' => 'My Profile',             'link' => 'profile.php',           'icon' => 'fas fa-user-circle'],
                ['title' => 'Mailbox Settings',       'link' => 'mailbox_settings.php',  'icon' => 'fas fa-sliders-h'],
                ['title' => 'Login History',          'link' => 'login_history.php',     'icon' => 'fas fa-history'],
            ]
        ],
    ],
    'superadmin' => &$menus['super_admin'],
    'admin' => [ // Admin Officer (Operations, HR, Finance, Procurement, CRM)
        [
            'title' => 'Executive & Dashboard',
            'link'  => 'index.php',
            'icon'  => 'fas fa-tachometer-alt',
            'submenus' => [
                ['title' => 'Overview',             'link' => 'index.php',               'icon' => 'fas fa-home'],
                ['title' => 'Mailbox',              'link' => 'mailbox.php',             'icon' => 'fas fa-envelope'],
                ['title' => 'Team Chat',            'link' => 'team_chat.php',           'icon' => 'fas fa-comments'],
                ['title' => 'Daily Reports (DPR)',  'link' => 'dpr.php',                 'icon' => 'fas fa-calendar-check'],
                ['title' => 'Company Notices',      'link' => 'manage_notices.php',      'icon' => 'fas fa-bullhorn'],
                ['title' => 'Notifications',        'link' => 'manage_notifications.php', 'icon' => 'fas fa-bell'],
                ['title' => 'Entertainment Hub',    'link' => 'entertainment.php',       'icon' => 'fas fa-gamepad'],
            ]
        ],
        [
            'title' => 'Human Resources (HRM)',
            'link'  => '#',
            'icon'  => 'fas fa-users-cog',
            'submenus' => [
                ['title' => 'Staff Directory & Team', 'link' => 'manage_team.php',       'icon' => 'fas fa-id-badge'],
                ['title' => 'Staff Attendance',       'link' => 'attendance.php',        'icon' => 'fas fa-clock'],
                ['title' => 'Payroll & Salaries',     'link' => 'salaries.php',          'icon' => 'fas fa-file-invoice-dollar'],
                ['title' => 'Deduction Tickets',      'link' => 'deduction_tickets.php', 'icon' => 'fas fa-ticket-alt'],
                ['title' => 'Job Applications',      'link' => 'manage_applications.php','icon' => 'fas fa-file-alt'],
            ]
        ],
        [
            'title' => 'Projects & Operations',
            'link'  => '#',
            'icon'  => 'fas fa-tasks',
            'submenus' => [
                ['title' => 'Manage Projects',      'link' => 'manage_projects.php',     'icon' => 'fas fa-folder-open'],
                ['title' => 'Task Board',           'link' => 'tasks.php',               'icon' => 'fas fa-clipboard-list'],
                ['title' => 'Create Task',          'link' => 'create_task.php',         'icon' => 'fas fa-plus-circle'],
                ['title' => 'Task Reports',         'link' => 'task_reports.php',        'icon' => 'fas fa-chart-bar'],
                ['title' => 'Services Catalog',     'link' => 'manage_services.php',     'icon' => 'fas fa-concierge-bell'],
                ['title' => 'Office Resources & Files','link' => 'manage_resources.php', 'icon' => 'fas fa-archive'],
            ]
        ],
        [
            'title' => 'Sales & CRM',
            'link'  => '#',
            'icon'  => 'fas fa-user-tie',
            'submenus' => [
                ['title' => 'Field Visits & Response','link' => 'sales_response_unit.php', 'icon' => 'fas fa-satellite-dish'],
                ['title' => 'Customer Reviews',     'link' => 'reviews.php',             'icon' => 'fas fa-star'],
                ['title' => 'Package Onboardings',  'link' => 'package_onboardings.php', 'icon' => 'fas fa-gift'],
            ]
        ],
        [
            'title' => 'Finance & Procurement',
            'link'  => '#',
            'icon'  => 'fas fa-file-invoice-dollar',
            'submenus' => [
                ['title' => 'Create Quotation',     'link' => 'create_quotation.php',    'icon' => 'fas fa-file-signature'],
                ['title' => 'Price Calculator',     'link' => 'price_calculator.php',    'icon' => 'fas fa-calculator'],
                ['title' => 'Print Procurement',    'link' => 'print_procurement.php',   'icon' => 'fas fa-print'],
                ['title' => 'Print Vendors',        'link' => 'print_vendors.php',       'icon' => 'fas fa-warehouse'],
                ['title' => 'Print Orders (POs)',   'link' => 'print_orders.php',        'icon' => 'fas fa-boxes'],
                ['title' => 'Vendor Rate Portal',   'link' => 'vendor_login.php',        'icon' => 'fas fa-sign-in-alt'],
            ]
        ],
        [
            'title' => 'Media & Marketing',
            'link'  => '#',
            'icon'  => 'fas fa-bullhorn',
            'submenus' => [
                ['title' => 'Company Blogs',          'link' => 'manage_blogs.php',      'icon' => 'fas fa-newspaper'],
                ['title' => 'Write Blog',             'link' => 'create_blog.php',       'icon' => 'fas fa-plus-circle'],
                ['title' => 'Official Correspondence', 'link' => 'correspondence.php',   'icon' => 'fas fa-envelope-open-text'],
                ['title' => 'Newsletter & Announcements', 'link' => 'newsletter.php',    'icon' => 'fas fa-bullhorn'],
            ]
        ],
        [
            'title' => 'Account & Settings',
            'link'  => 'profile.php',
            'icon'  => 'fas fa-cog',
            'submenus' => [
                ['title' => 'My Profile',           'link' => 'profile.php',             'icon' => 'fas fa-user-circle'],
                ['title' => 'Login History',        'link' => 'login_history.php',       'icon' => 'fas fa-history'],
                ['title' => 'Activity Logs',        'link' => 'activity_logs.php',       'icon' => 'fas fa-clipboard-list'],
            ]
        ],
    ],
    'user' => [ // Standard Staff
        [
            'title' => 'Dashboard & Self-Service',
            'link'  => 'index.php',
            'icon'  => 'fas fa-tachometer-alt',
            'submenus' => [
                ['title' => 'Overview',             'link' => 'index.php',               'icon' => 'fas fa-home'],
                ['title' => 'Mailbox',              'link' => 'mailbox.php',             'icon' => 'fas fa-envelope'],
                ['title' => 'Team Chat',            'link' => 'team_chat.php',           'icon' => 'fas fa-comments'],
                ['title' => 'Daily Reports (DPR)',  'link' => 'dpr.php',                 'icon' => 'fas fa-calendar-check'],
                ['title' => 'My Attendance',        'link' => 'attendance.php',          'icon' => 'fas fa-user-clock'],
                ['title' => 'My Salary & Slips',    'link' => 'my_salary.php',           'icon' => 'fas fa-receipt'],
                ['title' => 'Dispute Tickets',      'link' => 'deduction_tickets.php',   'icon' => 'fas fa-ticket-alt'],
                ['title' => 'Entertainment Hub',    'link' => 'entertainment.php',       'icon' => 'fas fa-dice'],
            ]
        ],
        [
            'title' => 'Projects & Tasks',
            'link'  => '#',
            'icon'  => 'fas fa-tasks',
            'submenus' => [
                ['title' => 'My Projects',          'link' => 'manage_projects.php',     'icon' => 'fas fa-folder-open'],
                ['title' => 'My Tasks',             'link' => 'tasks.php',               'icon' => 'fas fa-clipboard-list'],
            ]
        ],
        [
            'title' => 'Account & Settings',
            'link'  => 'profile.php',
            'icon'  => 'fas fa-cog',
            'submenus' => [
                ['title' => 'My Profile',           'link' => 'profile.php',             'icon' => 'fas fa-user-circle'],
            ]
        ],
    ],
    'client' => [
        [
            'title' => 'Dashboard',
            'link'  => 'index.php',
            'icon'  => 'fas fa-tachometer-alt',
            'submenus' => [
                ['title' => 'Overview',         'link' => 'index.php',               'icon' => 'fas fa-home'],
            ]
        ],
        [
            'title' => 'My Projects',
            'link'  => '#',
            'icon'  => 'fas fa-tasks',
            'submenus' => [
                ['title' => 'Active Projects',  'link' => 'client_projects.php',     'icon' => 'fas fa-folder-open'],
                ['title' => 'Progress Reports', 'link' => 'client_progress_reports.php', 'icon' => 'fas fa-chart-line'],
            ]
        ],
        [
            'title' => 'Billing & Invoices',
            'link'  => '#',
            'icon'  => 'fas fa-file-invoice',
            'submenus' => [
                ['title' => 'My Invoices',      'link' => 'client_invoices.php',     'icon' => 'fas fa-file-invoice-dollar'],
            ]
        ],
        [
            'title' => 'Client Users',
            'link'  => '#',
            'icon'  => 'fas fa-users',
            'submenus' => [
                ['title' => 'Manage Users',     'link' => 'client_users.php',        'icon' => 'fas fa-user-friends'],
            ]
        ],
        [
            'title' => 'Settings',
            'link'  => '#',
            'icon'  => 'fas fa-cog',
            'submenus' => [
                ['title' => 'My Profile',       'link' => 'profile.php',             'icon' => 'fas fa-user-circle'],
                ['title' => 'Company Info',     'link' => 'client_info.php',         'icon' => 'fas fa-building'],
            ]
        ],
    ],
    'client_sub' => array_values(array_filter([
        [
            'title' => 'Dashboard',
            'link'  => 'index.php',
            'icon'  => 'fas fa-tachometer-alt',
            'submenus' => [
                ['title' => 'Overview',         'link' => 'index.php',               'icon' => 'fas fa-home'],
            ]
        ],
        [
            'title' => 'My Projects',
            'link'  => '#',
            'icon'  => 'fas fa-tasks',
            'submenus' => [
                ['title' => 'Active Projects',  'link' => 'client_projects.php',     'icon' => 'fas fa-folder-open'],
                ['title' => 'Progress Reports', 'link' => 'client_progress_reports.php', 'icon' => 'fas fa-chart-line'],
            ]
        ],
        $client_sub_can_view_invoices ? [
            'title' => 'Billing & Invoices',
            'link'  => '#',
            'icon'  => 'fas fa-file-invoice',
            'submenus' => [
                ['title' => 'My Invoices',      'link' => 'client_invoices.php',     'icon' => 'fas fa-file-invoice-dollar'],
            ]
        ] : null,
        [
            'title' => 'Settings',
            'link'  => '#',
            'icon'  => 'fas fa-cog',
            'submenus' => [
                ['title' => 'My Profile',       'link' => 'profile.php',             'icon' => 'fas fa-user-circle'],
            ]
        ],
    ])),
    'hrm' => [ // Human Resources Role
        [
            'title' => 'Executive & Dashboard',
            'link'  => 'index.php',
            'icon'  => 'fas fa-tachometer-alt',
            'submenus' => [
                ['title' => 'Overview',             'link' => 'index.php',               'icon' => 'fas fa-home'],
                ['title' => 'Mailbox',              'link' => 'mailbox.php',             'icon' => 'fas fa-envelope'],
                ['title' => 'Team Chat',            'link' => 'team_chat.php',           'icon' => 'fas fa-comments'],
                ['title' => 'Daily Reports (DPR)',  'link' => 'dpr.php',                 'icon' => 'fas fa-calendar-check'],
                ['title' => 'Entertainment Hub',    'link' => 'entertainment.php',       'icon' => 'fas fa-dice'],
            ]
        ],
        [
            'title' => 'Human Resources (HRM)',
            'link'  => '#',
            'icon'  => 'fas fa-users-cog',
            'submenus' => [
                ['title' => 'Staff Directory & Team', 'link' => 'manage_team.php',       'icon' => 'fas fa-id-badge'],
                ['title' => 'Staff Attendance',       'link' => 'attendance.php',        'icon' => 'fas fa-user-clock'],
                ['title' => 'Payroll & Salaries',     'link' => 'salaries.php',          'icon' => 'fas fa-file-invoice-dollar'],
                ['title' => 'Deduction Tickets',      'link' => 'deduction_tickets.php', 'icon' => 'fas fa-ticket-alt'],
                ['title' => 'Job Applications',      'link' => 'manage_applications.php','icon' => 'fas fa-file-alt'],
            ]
        ],
        [
            'title' => 'Account & Settings',
            'link'  => 'profile.php',
            'icon'  => 'fas fa-cog',
            'submenus' => [
                ['title' => 'My Profile',           'link' => 'profile.php',             'icon' => 'fas fa-user-circle'],
            ]
        ],
    ],
    'pm' => [ // Project Manager Role
        [
            'title' => 'Executive & Dashboard',
            'link'  => 'index.php',
            'icon'  => 'fas fa-tachometer-alt',
            'submenus' => [
                ['title' => 'Overview',             'link' => 'index.php',               'icon' => 'fas fa-home'],
                ['title' => 'Mailbox',              'link' => 'mailbox.php',             'icon' => 'fas fa-envelope'],
                ['title' => 'Team Chat',            'link' => 'team_chat.php',           'icon' => 'fas fa-comments'],
                ['title' => 'Daily Reports (DPR)',  'link' => 'dpr.php',                 'icon' => 'fas fa-calendar-check'],
                ['title' => 'Entertainment Hub',    'link' => 'entertainment.php',       'icon' => 'fas fa-gamepad'],
            ]
        ],
        [
            'title' => 'Projects & Operations',
            'link'  => '#',
            'icon'  => 'fas fa-tasks',
            'submenus' => [
                ['title' => 'Manage Projects',      'link' => 'manage_projects.php',     'icon' => 'fas fa-folder-open'],
                ['title' => 'Task Board',           'link' => 'tasks.php',               'icon' => 'fas fa-clipboard-list'],
                ['title' => 'Create New Task',      'link' => 'create_task.php',         'icon' => 'fas fa-plus-circle'],
            ]
        ],
        [
            'title' => 'Procurement & Vendors',
            'link'  => '#',
            'icon'  => 'fas fa-boxes',
            'submenus' => [
                ['title' => 'Price Calculator',     'link' => 'price_calculator.php',    'icon' => 'fas fa-calculator'],
                ['title' => 'Print Procurement',    'link' => 'print_procurement.php',   'icon' => 'fas fa-print'],
                ['title' => 'Print Vendors',        'link' => 'print_vendors.php',       'icon' => 'fas fa-warehouse'],
                ['title' => 'Print Orders (POs)',   'link' => 'print_orders.php',        'icon' => 'fas fa-boxes'],
                ['title' => 'Vendor Rate Portal',   'link' => 'vendor_login.php',        'icon' => 'fas fa-sign-in-alt'],
                ['title' => 'Client Reviews',       'link' => 'reviews.php',             'icon' => 'fas fa-star'],
            ]
        ],
        [
            'title' => 'Account & Settings',
            'link'  => 'profile.php',
            'icon'  => 'fas fa-cog',
            'submenus' => [
                ['title' => 'My Profile',           'link' => 'profile.php',             'icon' => 'fas fa-user-circle'],
            ]
        ],
    ],
    'manager' => [
        [
            'title' => 'Executive & Dashboard',
            'link'  => 'index.php',
            'icon'  => 'fas fa-tachometer-alt',
            'submenus' => [
                ['title' => 'Overview',             'link' => 'index.php',               'icon' => 'fas fa-home'],
                ['title' => 'Mailbox',              'link' => 'mailbox.php',             'icon' => 'fas fa-envelope'],
                ['title' => 'Team Chat',            'link' => 'team_chat.php',           'icon' => 'fas fa-comments'],
                ['title' => 'Daily Reports (DPR)',  'link' => 'dpr.php',                 'icon' => 'fas fa-calendar-check'],
                ['title' => 'Company Notices',      'link' => 'manage_notices.php',      'icon' => 'fas fa-bullhorn'],
                ['title' => 'Notifications',        'link' => 'manage_notifications.php', 'icon' => 'fas fa-bell'],
                ['title' => 'Entertainment Hub',    'link' => 'entertainment.php',       'icon' => 'fas fa-dice'],
            ]
        ],
        [
            'title' => 'Projects & Operations',
            'link'  => '#',
            'icon'  => 'fas fa-tasks',
            'submenus' => [
                ['title' => 'Manage Projects',      'link' => 'manage_projects.php',     'icon' => 'fas fa-folder-open'],
                ['title' => 'Task Board',           'link' => 'tasks.php',               'icon' => 'fas fa-clipboard-list'],
                ['title' => 'Create New Task',      'link' => 'create_task.php',         'icon' => 'fas fa-plus-circle'],
            ]
        ],
        [
            'title' => 'Human Resources (HRM)',
            'link'  => '#',
            'icon'  => 'fas fa-users-cog',
            'submenus' => [
                ['title' => 'Staff Attendance',     'link' => 'attendance.php',          'icon' => 'fas fa-user-clock'],
            ]
        ],
        [
            'title' => 'Finance & Procurement',
            'link'  => '#',
            'icon'  => 'fas fa-file-invoice-dollar',
            'submenus' => [
                ['title' => 'Price Calculator',     'link' => 'price_calculator.php',    'icon' => 'fas fa-calculator'],
                ['title' => 'Print Procurement',    'link' => 'print_procurement.php',   'icon' => 'fas fa-print'],
                ['title' => 'Print Vendors',        'link' => 'print_vendors.php',       'icon' => 'fas fa-warehouse'],
                ['title' => 'Print Orders (POs)',   'link' => 'print_orders.php',        'icon' => 'fas fa-boxes'],
                ['title' => 'Vendor Rate Portal',   'link' => 'vendor_login.php',        'icon' => 'fas fa-sign-in-alt'],
            ]
        ],
        [
            'title' => 'Media & Marketing',
            'link'  => '#',
            'icon'  => 'fas fa-bullhorn',
            'submenus' => [
                ['title' => 'Company Blogs',        'link' => 'manage_blogs.php',        'icon' => 'fas fa-newspaper'],
                ['title' => 'Create Blog',          'link' => 'create_blog.php',         'icon' => 'fas fa-plus-circle'],
                ['title' => 'Newsletter & Announcements', 'link' => 'newsletter.php',    'icon' => 'fas fa-bullhorn'],
                ['title' => 'Correspondence',       'link' => 'correspondence.php',      'icon' => 'fas fa-envelope'],
            ]
        ],
        [
            'title' => 'Account & Settings',
            'link'  => 'profile.php',
            'icon'  => 'fas fa-cog',
            'submenus' => [
                ['title' => 'My Profile',           'link' => 'profile.php',             'icon' => 'fas fa-user-circle'],
                ['title' => 'Login History',        'link' => 'login_history.php',       'icon' => 'fas fa-shield-alt'],
            ]
        ],
    ],
    'sales' => [
        [
            'title' => 'Self Service',
            'link'  => 'index.php',
            'icon'  => 'fas fa-tachometer-alt',
            'submenus' => [
                ['title' => 'Overview',             'link' => 'index.php',               'icon' => 'fas fa-home'],
                ['title' => 'Mailbox',              'link' => 'mailbox.php',             'icon' => 'fas fa-envelope'],
                ['title' => 'Team Chat',            'link' => 'team_chat.php',           'icon' => 'fas fa-comments'],
                ['title' => 'Daily Reports (DPR)',  'link' => 'dpr.php',                 'icon' => 'fas fa-calendar-check'],
                ['title' => 'Company Notices',      'link' => 'manage_notices.php',      'icon' => 'fas fa-bullhorn'],
                ['title' => 'My Attendance',        'link' => 'attendance.php',          'icon' => 'fas fa-user-clock'],
                ['title' => 'My Salary & Slips',    'link' => 'my_salary.php',           'icon' => 'fas fa-receipt'],
                ['title' => 'Entertainment Hub',    'link' => 'entertainment.php',       'icon' => 'fas fa-gamepad'],
            ]
        ],
        [
            'title' => 'Sales & CRM',
            'link'  => '#',
            'icon'  => 'fas fa-user-tie',
            'submenus' => [
                ['title' => 'Field Visits & Response','link' => 'sales_response_unit.php',       'icon' => 'fas fa-satellite-dish'],
                ['title' => 'Log Client Visit',     'link' => 'sales_response_unit.php?log=1',   'icon' => 'fas fa-plus-circle'],
                ['title' => 'Package Onboardings',  'link' => 'package_onboardings.php', 'icon' => 'fas fa-gift'],
                ['title' => 'Client Reviews',       'link' => 'reviews.php',             'icon' => 'fas fa-star'],
            ]
        ],
        [
            'title' => 'Quotations & Finance',
            'link'  => '#',
            'icon'  => 'fas fa-file-invoice-dollar',
            'submenus' => [
                ['title' => 'Create Quotation',     'link' => 'create_quotation.php',    'icon' => 'fas fa-plus-circle'],
                ['title' => 'Price Calculator',     'link' => 'price_calculator.php',    'icon' => 'fas fa-calculator'],
                ['title' => 'Print Procurement',    'link' => 'print_procurement.php',   'icon' => 'fas fa-print'],
                ['title' => 'Print Vendors',        'link' => 'print_vendors.php',       'icon' => 'fas fa-warehouse'],
                ['title' => 'Print Orders (POs)',   'link' => 'print_orders.php',        'icon' => 'fas fa-boxes'],
                ['title' => 'Vendor Rate Portal',   'link' => 'vendor_login.php',        'icon' => 'fas fa-sign-in-alt'],
            ]
        ],
        [
            'title' => 'Projects & Tasks',
            'link'  => '#',
            'icon'  => 'fas fa-tasks',
            'submenus' => [
                ['title' => 'My Tasks',             'link' => 'tasks.php',               'icon' => 'fas fa-clipboard-list'],
                ['title' => 'Projects List',        'link' => 'manage_projects.php',     'icon' => 'fas fa-folder-open'],
            ]
        ],
        [
            'title' => 'Account & Settings',
            'link'  => 'profile.php',
            'icon'  => 'fas fa-cog',
            'submenus' => [
                ['title' => 'My Profile',           'link' => 'profile.php',             'icon' => 'fas fa-user-circle'],
                ['title' => 'Login History',        'link' => 'login_history.php',       'icon' => 'fas fa-shield-alt'],
            ]
        ],
    ],
    'teacher' => [
        [
            'title' => 'Dashboard & LMS',
            'link'  => 'index.php',
            'icon'  => 'fas fa-chalkboard-teacher',
            'submenus' => [
                ['title' => 'Overview',             'link' => 'index.php',               'icon' => 'fas fa-home'],
                ['title' => 'My Courses',           'link' => 'teacher_courses.php',     'icon' => 'fas fa-book-open'],
                ['title' => 'Assignments',          'link' => 'teacher_assignments.php', 'icon' => 'fas fa-tasks'],
                ['title' => 'Recorded Lectures',    'link' => 'teacher_lectures.php',    'icon' => 'fas fa-video'],
                ['title' => 'Student Queries',      'link' => 'student_queries.php',     'icon' => 'fas fa-question-circle'],
                ['title' => 'My Documents',         'link' => 'teacher_documents.php',   'icon' => 'fas fa-folder-open'],
                ['title' => 'Notices',              'link' => 'teacher_notices.php',     'icon' => 'fas fa-bullhorn'],
            ]
        ],
        [
            'title' => 'Workspace',
            'link'  => '#',
            'icon'  => 'fas fa-briefcase',
            'submenus' => [
                ['title' => 'Mailbox',              'link' => 'mailbox.php',             'icon' => 'fas fa-envelope'],
                ['title' => 'Team Chat',            'link' => 'team_chat.php',           'icon' => 'fas fa-comments'],
                ['title' => 'Daily Reports (DPR)',  'link' => 'dpr.php',                 'icon' => 'fas fa-calendar-check'],
                ['title' => 'My Attendance',        'link' => 'attendance.php',          'icon' => 'fas fa-user-clock'],
                ['title' => 'My Salary & Slips',    'link' => 'my_salary.php',           'icon' => 'fas fa-receipt'],
                ['title' => 'Entertainment Hub',    'link' => 'entertainment.php',       'icon' => 'fas fa-gamepad'],
            ]
        ],
        [
            'title' => 'Account & Settings',
            'link'  => 'profile.php',
            'icon'  => 'fas fa-cog',
            'submenus' => [
                ['title' => 'My Profile',           'link' => 'profile.php',             'icon' => 'fas fa-user-circle'],
            ]
        ],
    ],
];

// ── Capture notifications HTML ────────────────────────────────────────────────
ob_start();
include('notifications.php');
$notifications_html = ob_get_clean();
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset='utf-8'>
    <script>
    (function(){try{var p=localStorage.getItem('gfx_theme');if(p!=='dark'&&p!=='light'){p='system';}var t=(p==='system')?(window.matchMedia&&window.matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light'):p;document.documentElement.setAttribute('data-theme',t);document.documentElement.setAttribute('data-theme-pref',p);document.documentElement.style.colorScheme=t;}catch(e){}})();
    </script>
    <meta name='viewport' content='width=device-width, initial-scale=1, shrink-to-fit=no'>
    <meta name="csrf-token" content="<?= htmlspecialchars($gfx_csrf_token, ENT_QUOTES, 'UTF-8') ?>">
    <title>Graphicafix - Dashboard</title>
    <script>
    (function(){
        var token = <?= json_encode($gfx_csrf_token) ?>;
        window.GFX_CSRF_TOKEN = token;
        if (!token) return;

        function injectFormCsrf(form) {
            if (!form || !form.tagName || form.tagName.toUpperCase() !== 'FORM') return;
            var method = (form.getAttribute('method') || 'GET').toUpperCase();
            if (method !== 'POST') return;
            var existing = form.querySelector('input[name="_csrf_token"], input[name="csrf_token"]');
            if (existing) {
                if (!existing.value) existing.value = token;
                return;
            }
            var inp = document.createElement('input');
            inp.type = 'hidden';
            inp.name = '_csrf_token';
            inp.value = token;
            form.appendChild(inp);
        }

        document.addEventListener('DOMContentLoaded', function() {
            document.querySelectorAll('form').forEach(injectFormCsrf);
        });
        document.addEventListener('submit', function(e) {
            if (e.target) injectFormCsrf(e.target);
        }, true);

        // Auto-attach X-CSRF-Token on same-origin mutating fetch() calls
        if (typeof window.fetch === 'function') {
            var origFetch = window.fetch;
            window.fetch = function(input, init) {
                init = init || {};
                var method = (init.method || (input && input.method) || 'GET').toUpperCase();
                if (method !== 'GET' && method !== 'HEAD') {
                    var url = (typeof input === 'string') ? input : (input && input.url ? input.url : '');
                    var isSameOrigin = !url || url.indexOf('http') !== 0 || url.indexOf(window.location.origin) === 0;
                    if (isSameOrigin) {
                        var hdrs = new Headers(init.headers || (input && input.headers) || {});
                        if (!hdrs.has('X-CSRF-Token')) {
                            hdrs.set('X-CSRF-Token', token);
                        }
                        init.headers = hdrs;
                    }
                }
                return origFetch.call(this, input, init);
            };
        }

        // Auto-attach X-CSRF-Token on same-origin mutating XMLHttpRequest / jQuery.ajax calls
        if (typeof XMLHttpRequest !== 'undefined') {
            var origOpen = XMLHttpRequest.prototype.open;
            var origSend = XMLHttpRequest.prototype.send;
            XMLHttpRequest.prototype.open = function(method, url) {
                this._gfxMethod = (method || 'GET').toUpperCase();
                this._gfxUrl = url || '';
                return origOpen.apply(this, arguments);
            };
            XMLHttpRequest.prototype.send = function(body) {
                if (this._gfxMethod && this._gfxMethod !== 'GET' && this._gfxMethod !== 'HEAD') {
                    var u = String(this._gfxUrl || '');
                    var isSameOrigin = !u || u.indexOf('http') !== 0 || u.indexOf(window.location.origin) === 0;
                    if (isSameOrigin) {
                        try { this.setRequestHeader('X-CSRF-Token', token); } catch(e) {}
                    }
                }
                return origSend.apply(this, arguments);
            };
        }
    })();
    </script>
    <meta name="theme-color" content="#024442">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="Graphicafix">
    <link rel="manifest" href="<?= BASE_URL ?>manifest.json">
    <link rel="apple-touch-icon" sizes="180x180" href="<?= BASE_URL ?>assets/images/pwa/apple-touch-icon-180.png">
    <link href="<?= BASE_URL ?>assets/css/bootstrap.css" rel="stylesheet">
    <link href="<?= BASE_URL ?>assets/css/style.css?v=<?= time() ?>" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css" referrerpolicy="no-referrer" />
    <link rel="icon" type="image/png" href="<?= BASE_URL ?>assets/images/pwa/icon-192.png">
    <?php
    $is_push_eligible_staff = in_array($role, ['super_admin', 'superadmin', 'admin', 'manager', 'pm', 'hrm', 'sales', 'user', 'teacher'], true);
    if ($is_push_eligible_staff):
    ?>
    <script>
        window.GFX_PUSH_ELIGIBLE = true;
        window.GFX_PWA_BASE = <?= json_encode(rtrim(BASE_URL, '/') . '/') ?>;
        window.GFX_ADMIN_BASE = <?= json_encode(rtrim(BASE_URL, '/') . '/admin/') ?>;
    </script>
    <script defer src="<?= BASE_URL ?>assets/js/push-notifications.js?v=2"></script>
    <?php endif; ?>
    <script defer src="<?= BASE_URL ?>assets/js/pwa-install.js?v=2"></script>
    <script defer src="<?= BASE_URL ?>assets/js/offline-sync.js?v=1"></script>
    <link href='https://cdn.jsdelivr.net/npm/bootstrap@5.0.0-beta1/dist/css/bootstrap.min.css' rel='stylesheet'>
    <link href='https://cdn.jsdelivr.net/npm/boxicons@latest/css/boxicons.min.css' rel='stylesheet'>
    <script src='https://cdnjs.cloudflare.com/ajax/libs/jquery/3.2.1/jquery.min.js'></script>
    <link href="<?= BASE_URL ?>assets/css/dashboard.css?v=<?= time() ?>" rel="stylesheet">
    <link href="<?= BASE_URL ?>assets/css/tasks_workspace.css?v=<?= time() ?>" rel="stylesheet">
    <link href="<?= BASE_URL ?>assets/css/dark-mode.css?v=<?= filemtime(__DIR__ . '/../assets/css/dark-mode.css') ?>" rel="stylesheet">
    <?php if ($role === 'client' || $role === 'client_sub'): ?>
    <link href="<?= BASE_URL ?>assets/css/client-mobile.css?v=<?= filemtime(__DIR__ . '/../assets/css/client-mobile.css') ?>" rel="stylesheet">
    <?php endif; ?>
    <script defer src="<?= BASE_URL ?>assets/js/theme-toggle.js?v=<?= filemtime(__DIR__ . '/../assets/js/theme-toggle.js') ?>"></script>
    <link href="https://cdn.quilljs.com/1.3.6/quill.snow.css" rel="stylesheet">
    <script src="https://cdn.quilljs.com/1.3.6/quill.min.js"></script>

    <style>
        /* ── Mobile sidebar ── */
        @media (max-width: 767px) {
            body, body.body-pd                { padding-left: 1rem !important; margin-left: 0 !important; }
            #header, #header.body-pd          { left: 0 !important; width: 100% !important; padding-left: 1rem !important; padding-right: 1rem !important; }
            #nav-bar                          { left: -100% !important; width: 240px !important; z-index: 200 !important; transition: left 0.3s ease !important; }
            #nav-bar.show                     { left: 0 !important; }
            #navBackdrop                      { display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.5); z-index: 150; }
            #navBackdrop.visible              { display: block; }
        }

        /* ── Header right ── */
        .header-right {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: nowrap;
            min-width: 0;
        }
        .header-right .notif-bell {
            width: 38px;
            height: 38px;
            padding: 0;
            border-radius: 50%;
            background: rgba(255, 255, 255, 0.1);
            border: 1px solid rgba(255, 255, 255, 0.16);
            color: #ffffff;
        }
        .header-right .notif-bell i {
            color: #ffffff !important;
            font-size: 16px;
        }
        .header-right .notif-bell:hover {
            background: rgba(255, 255, 255, 0.18);
        }

        /* ── Unified Attendance Pill Control (Check-In / Sign-In Time / Check-Out) ── */
        .header-attendance-widget {
            display: inline-flex;
            align-items: center;
            flex-shrink: 0;
        }
        .att-header-pill {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            height: 38px;
            padding: 3px;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.11);
            border: 1px solid rgba(255, 255, 255, 0.2);
            box-sizing: border-box;
        }
        .att-time-chip {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            height: 30px;
            padding: 0 11px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
            color: #ffffff;
            white-space: nowrap;
            line-height: 1;
            font-variant-numeric: tabular-nums;
        }
        .att-status-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            flex-shrink: 0;
            background: #b8f35a;
            box-shadow: 0 0 0 3px rgba(184, 243, 90, 0.25);
        }
        .att-status-dot.is-late {
            background: #f87171;
            box-shadow: 0 0 0 3px rgba(248, 113, 113, 0.28);
        }
        .att-loc-tag {
            font-size: 11px;
            font-weight: 600;
            color: rgba(255, 255, 255, 0.72);
            padding-left: 2px;
        }
        .att-checkout-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            height: 30px;
            padding: 0 13px;
            border-radius: 999px;
            background: #ffffff;
            color: #0f172a;
            border: none;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            line-height: 1;
            white-space: nowrap;
            cursor: pointer;
            transition: background 0.16s ease, color 0.16s ease, transform 0.16s ease;
        }
        .att-checkout-btn i {
            color: #475569 !important;
            font-size: 11.5px;
            transition: color 0.16s ease;
        }
        .att-checkout-btn:hover {
            background: #fee2e2;
            color: #b91c1c;
        }
        .att-checkout-btn:hover i {
            color: #b91c1c !important;
        }
        .att-out-chip {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            height: 30px;
            padding: 0 11px;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.16);
            color: #f8fafc;
            font-size: 12px;
            font-weight: 700;
            line-height: 1;
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }
        .att-checkin-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            height: 38px;
            padding: 0 16px;
            border-radius: 999px;
            background: #b8f35a;
            color: #142600;
            border: 1px solid #a3e635;
            font-family: inherit;
            font-size: 12.5px;
            font-weight: 800;
            line-height: 1;
            white-space: nowrap;
            cursor: pointer;
            box-shadow: 0 2px 8px rgba(184, 243, 90, 0.32);
            transition: background 0.16s ease, transform 0.16s ease;
        }
        .att-checkin-btn i {
            color: #142600 !important;
            font-size: 12px;
        }
        .att-checkin-btn:hover {
            background: #a8e846;
            transform: translateY(-1px);
        }

        /* ── Profile button ── */
        .header-profile-wrap  { position: relative; flex-shrink: 0; }
        .header-profile-btn   { display: inline-flex; align-items: center; gap: 8px; height: 38px; background: #f4f6f8; border: 1.5px solid #e8eaed; border-radius: 50px; padding: 3px 12px 3px 4px; cursor: pointer; transition: background .2s, border-color .2s; font-family: inherit; font-size: 13.5px; font-weight: 600; color: #333; box-sizing: border-box; }
        .header-profile-btn:hover,
        .header-profile-wrap.open .header-profile-btn { background: #fff; border-color: var(--accent); }
        .header-avatar        { width: 30px; height: 30px; border-radius: 50%; background: linear-gradient(135deg, var(--accent, #b8f35a) 0%, #87bd0aff 100%); display: flex; align-items: center; justify-content: center; font-size: 13px; font-weight: 700; color: #1a1a1a; flex-shrink: 0; }
        .header-name          { max-width: 100px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .header-chevron       { color: #888; flex-shrink: 0; transition: transform .25s; pointer-events: none; }
        .header-profile-wrap.open .header-chevron { transform: rotate(180deg); }

        @media (max-width: 767px) {
            .header-right { gap: 6px; }
            .header-right .notif-bell { width: 34px; height: 34px; }
            .att-header-pill { height: 34px; padding: 2px; }
            .att-time-chip { height: 28px; padding: 0 9px; font-size: 11.5px; gap: 5px; }
            .att-checkout-btn, .att-out-chip { height: 28px; padding: 0 10px; font-size: 11.5px; }
            .att-checkin-btn { height: 34px; padding: 0 12px; font-size: 12px; }
            .header-profile-btn { height: 34px; }
            .header-avatar { width: 26px; height: 26px; font-size: 12px; }
        }
        @media (max-width: 768px) {
            .header {
                background: rgba(255, 255, 255, 0.65) !important;
                backdrop-filter: blur(18px) saturate(160%) !important;
                -webkit-backdrop-filter: blur(18px) saturate(160%) !important;
                border-bottom: 1px solid rgba(255, 255, 255, 0.55) !important;
                box-shadow: 0 4px 24px rgba(2, 68, 66, 0.05) !important;
                color: #024442 !important;
            }
            .header .header_toggle,
            .header .header_toggle i {
                color: #0f172a !important;
            }
            .header-right .notif-bell {
                background: rgba(2, 68, 66, 0.07) !important;
                color: #024442 !important;
                border: 1px solid rgba(2, 68, 66, 0.12) !important;
            }
            .header-right .notif-bell i {
                color: #024442 !important;
            }
            .att-header-pill {
                background: rgba(2, 68, 66, 0.07) !important;
                border: 1px solid rgba(2, 68, 66, 0.12) !important;
            }
            .att-time-chip {
                color: #024442 !important;
                background: transparent !important;
            }
            .att-checkout-btn {
                background: rgba(2, 68, 66, 0.1) !important;
                color: #024442 !important;
            }
            .att-checkout-btn i {
                color: #024442 !important;
            }
            .att-checkin-btn {
                width: 34px !important;
                height: 34px !important;
                padding: 0 !important;
                border-radius: 50% !important;
                justify-content: center !important;
            }
            .att-checkin-btn span {
                display: none !important;
            }
            .header-profile-btn {
                background: rgba(15, 23, 42, 0.05) !important;
                border: 1px solid rgba(15, 23, 42, 0.08) !important;
                color: #0f172a !important;
            }
            .header-chevron {
                color: #0f172a !important;
            }
        }
        @media (max-width: 640px) {
            .att-loc-tag { display: none; }
        }
        @media (max-width: 480px) {
            .header-name { display: none; }
            .header-profile-btn { padding: 3px; width: 34px; justify-content: center; border-radius: 50%; }
            .header-chevron { display: none; }
            .att-checkout-label { display: none; }
            .att-checkout-btn { padding: 0 9px; }
        }

        /* ── Dropdown panel ── */
        .header-dropdown      { display: none; position: absolute; top: calc(100% + 10px); right: 0; min-width: 200px; background: #fff; border: 1px solid #e5e7eb; border-radius: 14px; box-shadow: 0 16px 48px rgba(0,0,0,.13); z-index: 9998; overflow: hidden; animation: profileSlideIn .2s cubic-bezier(.22,.88,.36,1) both; }
        .header-profile-wrap.open .header-dropdown { display: block; }

        @keyframes profileSlideIn {
            from { opacity: 0; transform: translateY(-6px) scale(.98); }
            to   { opacity: 1; transform: translateY(0)    scale(1);   }
        }

        .header-dropdown-top    { display: flex; align-items: center; gap: 10px; padding: 14px 14px 10px; }
        .header-dropdown-avatar { width: 38px; height: 38px; border-radius: 50%; background: linear-gradient(135deg, var(--accent, #b8f35a) 0%, #87bd0aff 100%); display: flex; align-items: center; justify-content: center; font-size: 15px; font-weight: 700; color: #1a1a1a; flex-shrink: 0; }
        .header-dropdown-name   { font-size: 13.5px; font-weight: 700; color: #111; }
        .header-dropdown-role   { font-size: 11.5px; color: #888; margin-top: 1px; }
        .header-dropdown-divider { height: 1px; background: #f0f0f0; margin: 2px 0; }
        .header-dropdown-item   { display: flex; align-items: center; gap: 10px; padding: 10px 14px; font-size: 13.5px; color: #374151; text-decoration: none; font-weight: 500; transition: background .15s; }
        .header-dropdown-item:hover          { background: #f4f6f8; color: #111; }
        .header-dropdown-logout              { color: #e53e3e; }
        .header-dropdown-logout:hover        { background: #fef2f2; color: #c53030; }
    </style>
</head>

<body id="body-pd"<?= ($role === 'client' || $role === 'client_sub') ? ' class="is-client-portal"' : '' ?>>

<div id="navBackdrop"></div>

<div class="header mb-5" id="header">

    <div class="header_toggle">
        <button type="button" id="sidebarToggleBtn"
            style="background:none;border:none;cursor:pointer;padding:6px 8px;line-height:1;display:flex;align-items:center;color:inherit;">
            <i class='bx bx-menu' style="font-size:1.5rem;pointer-events:none;"></i>
        </button>
    </div>

    <div class="header-right">

        <?php if (!in_array($role, ['client', 'client_sub', 'student'], true)): 
            $user_work_mode = strtolower($user_meta['work_mode'] ?? 'remote');
            $att_is_checked_in = !empty($today_att_state['is_checked_in']);
            $att_is_covered = !empty($today_att_state['is_covered']);
            $att_is_checked_out = !empty($today_att_state['is_checked_out']);
            $att_loc_raw = $today_attendance['location_type'] ?? ($today_override['attendance_type'] ?? ($user_work_mode === 'onsite' ? 'onsite' : 'remote'));
            if ($att_loc_raw === 'unknown') {
                $att_loc_raw = ($user_work_mode === 'onsite') ? 'onsite' : 'remote';
            }
            $att_loc_display = (!empty($today_attendance['location_denied']) && $user_work_mode === 'onsite')
                ? 'Denied Loc'
                : ucfirst(str_replace('_', ' ', $att_loc_raw));
        ?>
        <div class="header-attendance-widget" id="headerAttWidget">
            <?php if (!$att_is_covered): ?>
                <button type="button" class="att-checkin-btn" onclick="openDailyCheckInModal()">
                    <i class="fas fa-map-marker-alt"></i>
                    <span>Check In Today</span>
                </button>
            <?php elseif ($att_is_checked_in): ?>
                <div class="att-header-pill">
                    <div class="att-time-chip" title="Checked in at <?= date('h:i A', strtotime($today_attendance['check_in_time'])) ?> (<?= htmlspecialchars($att_loc_display) ?>)">
                        <span class="att-status-dot <?= !empty($today_attendance['is_late']) ? 'is-late' : '' ?>"></span>
                        <span>In: <?= date('h:i A', strtotime($today_attendance['check_in_time'])) ?></span>
                        <span class="att-loc-tag">&middot; <?= htmlspecialchars($att_loc_display) ?></span>
                    </div>
                    <?php if (!$att_is_checked_out): ?>
                        <button type="button" class="att-checkout-btn" onclick="doHeaderCheckOut()" id="headerCheckoutBtn" title="Sign out / Check out for today">
                            <i class="fas fa-sign-out-alt"></i>
                            <span class="att-checkout-label">Check Out</span>
                        </button>
                    <?php else: ?>
                        <div class="att-out-chip" title="Checked out at <?= date('h:i A', strtotime($today_attendance['check_out_time'])) ?>">
                            Out: <?= date('h:i A', strtotime($today_attendance['check_out_time'])) ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="att-header-pill">
                    <div class="att-time-chip" title="<?= !empty($today_att_state['is_on_leave']) ? 'Approved Leave Today' : 'Attendance Override Active Today' ?>">
                        <span class="att-status-dot"></span>
                        <span><?= !empty($today_att_state['is_on_leave']) ? 'On Leave' : htmlspecialchars($att_loc_display) ?></span>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($role !== 'client' && $role !== 'client_sub' && $role !== 'student'):
            $can_header_chat = !function_exists('gfx_has_module_access') || gfx_has_module_access($role, 'team_chat');
            $can_header_mail = !function_exists('gfx_has_module_access') || gfx_has_module_access($role, 'mailbox');
            if ($can_header_mail) {
                require_once __DIR__ . '/../core/mail/MailSyncService.php';
                $header_mail_unread = ($conn instanceof mysqli) ? MailSyncService::getTotalUnreadForUser($conn, (int)$user_id, (bool)$is_super_admin) : 0;
            }
            if ($can_header_chat) {
                require_once __DIR__ . '/../core/chat/ChatService.php';
                $header_chat_unread = ($conn instanceof mysqli) ? ChatService::getTotalUnreadCount($conn, (int)$user_id, (string)$role) : 0;
            }
            $is_on_team_chat = ($current_admin_script === 'team_chat.php');
        ?>
        <?php if ($can_header_chat): ?>
        <a href="team_chat.php" <?= $is_on_team_chat ? '' : 'id="headerChatBtn"' ?> class="notif-bell" title="Team Chat" style="position:relative;display:inline-flex;align-items:center;justify-content:center;text-decoration:none;">
            <i class="fas fa-comments"></i>
            <span id="headerChatUnreadBadge" style="position:absolute;top:-3px;right:-4px;min-width:17px;height:17px;padding:0 4px;border-radius:999px;background:#ef4444;color:#fff;font-size:10px;font-weight:700;align-items:center;justify-content:center;line-height:1;box-shadow:0 2px 5px rgba(0,0,0,0.25);display:<?= $header_chat_unread > 0 ? 'inline-flex' : 'none' ?>;">
                <?= $header_chat_unread > 99 ? '99+' : $header_chat_unread ?>
            </span>
        </a>
        <?php if (!$is_on_team_chat): ?>
        <script defer src="<?= BASE_URL ?>assets/js/chat_global_badge.js?v=<?= time() ?>"></script>
        <?php endif; ?>
        <?php endif; ?>
        <?php endif; ?>

        <?= $notifications_html ?>

        <?php
        $role_badge_title = 'Member';
        if ($is_super_admin) $role_badge_title = 'Super Admin';
        elseif ($role === 'admin') $role_badge_title = 'Admin Officer';
        elseif ($role === 'pm') $role_badge_title = 'Project Manager';
        elseif ($role === 'manager') $role_badge_title = 'Manager';
        elseif ($role === 'sales') $role_badge_title = 'Sales Executive';
        elseif ($role === 'hrm') $role_badge_title = 'HR Officer';
        elseif ($role === 'teacher') $role_badge_title = 'Teacher';
        elseif ($role === 'student') $role_badge_title = 'Student';
        else $role_badge_title = ucfirst($role ?? 'Member');

        $avatar_style = $is_super_admin 
            ? 'background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%) !important; color: #fff !important; box-shadow: 0 2px 8px rgba(245, 158, 11, 0.4);' 
            : ($role === 'admin' ? 'background: linear-gradient(135deg, #024442 0%, #035e5b 100%) !important; color: #fff !important;' : ($role === 'sales' ? 'background: linear-gradient(135deg, #059669 0%, #047857 100%) !important; color: #fff !important;' : ''));
        $header_avatar_url = null;
        if (class_exists('ChatService') && $conn instanceof mysqli && is_array($data)) {
            $header_avatar_url = ChatService::resolveUserAvatar($conn, $data);
        }
        $header_avatar_inner = $header_avatar_url
            ? '<img src="' . htmlspecialchars($header_avatar_url, ENT_QUOTES, 'UTF-8') . '" alt="' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '" style="width:100%;height:100%;object-fit:cover;border-radius:50%;display:block;">'
            : ($is_super_admin ? '👑' : htmlspecialchars(strtoupper(substr($name, 0, 1)), ENT_QUOTES, 'UTF-8'));
        $header_avatar_box_style = $header_avatar_url
            ? 'overflow:hidden;padding:0;background:#e2e8f0;'
            : $avatar_style;
        ?>
        <div class="header-profile-wrap" id="headerProfileWrap">
            <button type="button" class="header-profile-btn" onclick="toggleProfileMenu()">
                <div class="header-avatar" style="<?= $header_avatar_box_style ?>"><?= $header_avatar_inner ?></div>
                <span class="header-name"><?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?></span>
                <svg class="header-chevron" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="6 9 12 15 18 9"/>
                </svg>
            </button>

            <div class="header-dropdown">
                <div class="header-dropdown-top">
                    <div class="header-dropdown-avatar" style="<?= $header_avatar_box_style ?>"><?= $header_avatar_inner ?></div>
                    <div>
                        <div class="header-dropdown-name"><?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="header-dropdown-role"><span style="<?= $is_super_admin ? 'color:#b45309;font-weight:700;' : '' ?>"><?= htmlspecialchars($role_badge_title, ENT_QUOTES, 'UTF-8') ?></span></div>
                    </div>
                </div>
                <div class="header-dropdown-divider"></div>
                <a class="header-dropdown-item" href="profile.php"><i class="fas fa-user"></i> My Profile</a>
                <?php if (!empty($can_header_mail)): ?>
                <a class="header-dropdown-item" href="mailbox.php" style="display:flex;align-items:center;justify-content:space-between;">
                    <span><i class="fas fa-envelope"></i> Mailbox</span>
                    <?php if (!empty($header_mail_unread)): ?>
                    <span id="headerMailUnreadBadge" style="min-width:18px;height:18px;padding:0 5px;border-radius:999px;background:#ef4444;color:#fff;font-size:10px;font-weight:700;display:inline-flex;align-items:center;justify-content:center;"><?= $header_mail_unread > 99 ? '99+' : $header_mail_unread ?></span>
                    <?php endif; ?>
                </a>
                <?php endif; ?>
                <?php if (!empty($is_push_eligible_staff)): ?>
                <a class="header-dropdown-item" href="javascript:void(0)" onclick="if(window.GfxPush){GfxPush.openSettings();}" style="display:flex;align-items:center;justify-content:space-between;">
                    <span><i class="fas fa-bell"></i> Push Alerts</span>
                    <span data-push-status-dot style="width:8px;height:8px;border-radius:999px;background:#94a3b8;display:inline-block;"></span>
                </a>
                <?php endif; ?>
                <?php if (function_exists('gfx_is_internal_staff') && gfx_is_internal_staff($role)): ?>
                <a class="header-dropdown-item" href="login_history.php"><i class="fas fa-clock"></i> Login History</a>
                <?php endif; ?>
                <?php if (function_exists('gfx_has_module_access') ? gfx_has_module_access($role, 'activity_logs') : (!empty($is_admin) || !empty($is_super_admin) || !empty($is_manager) || !empty($is_pm))): ?>
                <a class="header-dropdown-item" href="activity_logs.php"><i class="fas fa-clipboard-list"></i> Activity Logs</a>
                <?php endif; ?>
                <a class="header-dropdown-item" href="javascript:void(0)" data-pwa-install data-pwa-display="flex" onclick="triggerGfxPwaInstall()" style="display:none; color:#365314; font-weight:700;">
                    <i class="fas fa-download" style="color:#65a30d !important;"></i> Install App
                </a>
                <div class="header-dropdown-divider"></div>
                <a class="header-dropdown-item header-dropdown-logout" href="logout.php">🚪 Logout</a>
            </div>
        </div>

    </div>
</div>

<div class="l-navbar" id="nav-bar">
    <nav class="nav">
        <div>
            <a href="#" class="nav_logo">
                <img src="<?= BASE_URL ?>assets/images/icon.png" class="nav_logo-icon-img" width="32px" alt="G">
                <span class="nav_logo-name">
                    <img src="<?= BASE_URL ?>assets/images/logo-secondary.png" width='100px'>
                </span>
            </a>
            <div class="nav_search_wrap" id="navMenuSearchWrap">
                <button type="button" class="nav_search_collapsed_btn" id="navMenuSearchTrigger" data-tooltip="Search Menu" aria-label="Search menu">
                    <i class="fas fa-search nav_icon"></i>
                </button>
                <div class="nav_search_box">
                    <i class="fas fa-search nav_search_icon" aria-hidden="true"></i>
                    <input type="text" id="navMenuSearchInput" class="nav_search_input" placeholder="Search menu..." autocomplete="off" aria-label="Search dashboard menu">
                    <button type="button" id="navMenuSearchClear" class="nav_search_clear" aria-label="Clear search" title="Clear search">&times;</button>
                </div>
            </div>
            <div class="nav_list" id="navMenuList">
                <?php
                $active_sidebar_menus = function_exists('gfx_build_sidebar_menus')
                    ? gfx_build_sidebar_menus($role, $menus[$role] ?? [], $user_module_overrides_raw ?? null)
                    : ($menus[$role] ?? []);
                foreach ($active_sidebar_menus as $menu):
                    if (!empty($menu['submenus'])) {
                        $is_group_active = false;
                        if (isMenuItemActive($menu['link'])) {
                            $is_group_active = true;
                        } else {
                            foreach ($menu['submenus'] as $sub) {
                                if (isMenuItemActive($sub['link'])) {
                                    $is_group_active = true;
                                    break;
                                }
                            }
                        }
                ?>
                <div class="nav_group <?= $is_group_active ? 'open' : '' ?>">
                    <div class="nav_group-toggle <?= $is_group_active ? 'active' : '' ?>" onclick="toggleNavGroup(this)">
                        <div style="display: flex; align-items: center; gap: 1rem;">
                            <i class="<?= $menu['icon'] ?> nav_icon"></i>
                            <span class="nav_name"><?= $menu['title'] ?></span>
                        </div>
                        <i class="fas fa-chevron-down nav_chevron"></i>
                    </div>
                    <div class="nav_submenus">
                        <?php foreach ($menu['submenus'] as $sub): 
                            $sub_active = isMenuItemActive($sub['link']) ? 'active' : '';
                        ?>
                        <a class="nav_sublink <?= $sub_active ?>" href="<?= $sub['link'] ?>">
                            <span class="nav_subname"><?= $sub['title'] ?></span>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php } else {
                    $active = isMenuItemActive($menu['link']) ? 'active' : '';
                ?>
                <a class="nav_link <?= $active ?>" href="<?= $menu['link'] ?>">
                    <i class="<?= $menu['icon'] ?> nav_icon"></i>
                    <span class="nav_name"><?= $menu['title'] ?></span>
                </a>
                <?php } endforeach; ?>
                <div class="nav_search_empty" id="navMenuSearchEmpty" style="display:none;">
                    <i class="fas fa-search"></i>
                    <span>No matching menu items</span>
                </div>
                <a href="logout.php" class="nav_link" data-nav-keep="1">
                    <i class="fas fa-sign-out-alt nav_icon"></i>
                    <span class="nav_name">Sign Out</span>
                </a>
            </div>
        </div>
    </nav>
</div>

<script>
// Global Right-Side Drawer Modal Enhancer
document.addEventListener('click', function(e) {
    if (e.target && (e.target.classList.contains('modal-overlay') || e.target.classList.contains('modal-overlay-client') || e.target.classList.contains('att-modal-overlay') || e.target.id === 'taskFormModal' || e.target.id === 'revisionModal' || (e.target.id && (e.target.id.startsWith('modalAdd') || e.target.id.startsWith('modalReject'))) || e.target.id === 'directAssignModalWrap' || e.target.id === 'screenshotModal' || e.target.id === 'userFormModal')) {
        e.target.classList.remove('active');
        if (e.target.style.display === 'flex' || e.target.style.display === 'block') {
            e.target.style.display = 'none';
        }
        document.body.style.overflow = '';
    }
});
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        document.querySelectorAll('.modal-overlay, .modal-overlay-client, .att-modal-overlay, [id^="modalAdd"], [id^="modalReject"], #taskFormModal, #revisionModal, #dailyCheckInModal, #overrideModal, #screenshotModal, #userFormModal, #directAssignModalWrap').forEach(function(m) {
            m.classList.remove('active');
            if (m.style.display === 'flex' || m.style.display === 'block') {
                m.style.display = 'none';
            }
        });
        document.body.style.overflow = '';
    }
});

function toggleNavGroup(el) {
    var navbar = document.getElementById('nav-bar');
    var group  = el.parentElement;
    if (navbar && !navbar.classList.contains('show')) {
        navbar.classList.add('show');
        var header = document.getElementById('header');
        var bodyEl = document.getElementById('body-pd');
        if (header) header.classList.add('body-pd');
        if (bodyEl) bodyEl.classList.add('body-pd');
    }
    group.classList.toggle('open');
}

// Dashboard Sidebar Menu Search
(function () {
    var input = document.getElementById('navMenuSearchInput');
    var clearBtn = document.getElementById('navMenuSearchClear');
    var triggerBtn = document.getElementById('navMenuSearchTrigger');
    var navList = document.getElementById('navMenuList');
    var emptyEl = document.getElementById('navMenuSearchEmpty');
    var navbar = document.getElementById('nav-bar');
    if (!input || !navList) return;

    var groups = Array.prototype.slice.call(navList.querySelectorAll('.nav_group'));
    var flatLinks = Array.prototype.slice.call(navList.querySelectorAll(':scope > .nav_link:not([data-nav-keep])'));
    var savedOpenState = null;

    function snapshotOpenState() {
        if (savedOpenState !== null) return;
        savedOpenState = groups.map(function (g) { return g.classList.contains('open'); });
    }

    function restoreOpenState() {
        if (savedOpenState === null) return;
        groups.forEach(function (g, idx) {
            g.classList.toggle('open', !!savedOpenState[idx]);
        });
        savedOpenState = null;
    }

    function applyFilter() {
        var q = (input.value || '').trim().toLowerCase();
        if (clearBtn) {
            clearBtn.style.display = q.length > 0 ? 'flex' : 'none';
        }

        if (!q) {
            groups.forEach(function (g) {
                g.style.display = '';
                var subs = g.querySelectorAll('.nav_sublink');
                for (var i = 0; i < subs.length; i++) {
                    subs[i].style.display = '';
                }
            });
            flatLinks.forEach(function (lnk) { lnk.style.display = ''; });
            if (emptyEl) emptyEl.style.display = 'none';
            restoreOpenState();
            return;
        }

        snapshotOpenState();
        var anyMatch = false;

        groups.forEach(function (g) {
            var toggleEl = g.querySelector('.nav_group-toggle .nav_name');
            var groupTitle = toggleEl ? toggleEl.textContent.toLowerCase() : '';
            var groupMatches = groupTitle.indexOf(q) !== -1;
            var subs = Array.prototype.slice.call(g.querySelectorAll('.nav_sublink'));
            var subMatchCount = 0;

            subs.forEach(function (sub) {
                var text = (sub.textContent || '').toLowerCase();
                var matched = groupMatches || text.indexOf(q) !== -1;
                sub.style.display = matched ? '' : 'none';
                if (matched) subMatchCount++;
            });

            if (groupMatches || subMatchCount > 0) {
                g.style.display = '';
                g.classList.add('open');
                anyMatch = true;
            } else {
                g.style.display = 'none';
                g.classList.remove('open');
            }
        });

        flatLinks.forEach(function (lnk) {
            var text = (lnk.textContent || '').toLowerCase();
            var matched = text.indexOf(q) !== -1;
            lnk.style.display = matched ? '' : 'none';
            if (matched) anyMatch = true;
        });

        if (emptyEl) {
            emptyEl.style.display = anyMatch ? 'none' : 'flex';
        }
    }

    input.addEventListener('input', applyFilter);

    input.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            if (input.value) {
                input.value = '';
                applyFilter();
            } else {
                input.blur();
            }
        } else if (e.key === 'Enter') {
            var q = (input.value || '').trim();
            if (!q) return;
            var firstLink = navList.querySelector('.nav_group:not([style*="display: none"]) .nav_sublink:not([style*="display: none"]), :scope > .nav_link:not([data-nav-keep]):not([style*="display: none"])');
            if (firstLink && firstLink.getAttribute('href') && firstLink.getAttribute('href') !== '#') {
                window.location.href = firstLink.getAttribute('href');
            }
        }
    });

    if (clearBtn) {
        clearBtn.addEventListener('click', function () {
            input.value = '';
            applyFilter();
            input.focus();
        });
    }

    if (triggerBtn) {
        triggerBtn.addEventListener('click', function () {
            if (navbar && !navbar.classList.contains('show')) {
                navbar.classList.add('show');
                var header = document.getElementById('header');
                var bodyEl = document.getElementById('body-pd');
                if (header) header.classList.add('body-pd');
                if (bodyEl) bodyEl.classList.add('body-pd');
                if (window.innerWidth < 768) {
                    var backdrop = document.getElementById('navBackdrop');
                    if (backdrop) backdrop.classList.add('visible');
                    document.body.style.overflow = 'hidden';
                }
            }
            setTimeout(function () { input.focus(); }, 120);
        });
    }
})();

(function () {
    var btn      = document.getElementById('sidebarToggleBtn');
    var navbar   = document.getElementById('nav-bar');
    var header   = document.getElementById('header');
    var bodyEl   = document.getElementById('body-pd');
    var backdrop = document.getElementById('navBackdrop');

    if (!btn || !navbar || !header || !bodyEl) return;

    function isMobile() { return window.innerWidth < 768; }

    function openSidebar() {
        navbar.classList.add('show');
        if (isMobile()) {
            if (backdrop) backdrop.classList.add('visible');
            document.body.style.overflow = 'hidden';
        } else {
            header.classList.add('body-pd');
            bodyEl.classList.add('body-pd');
        }
    }

    function closeSidebar() {
        navbar.classList.remove('show');
        if (backdrop) backdrop.classList.remove('visible');
        document.body.style.overflow = '';
        if (!isMobile()) {
            header.classList.remove('body-pd');
            bodyEl.classList.remove('body-pd');
        }
    }

    function toggleSidebar(e) {
        e.stopPropagation();
        navbar.classList.contains('show') ? closeSidebar() : openSidebar();
    }

    isMobile() ? (
        navbar.classList.remove('show'),
        header.classList.remove('body-pd'),
        bodyEl.classList.remove('body-pd')
    ) : (
        navbar.classList.add('show'),
        header.classList.add('body-pd'),
        bodyEl.classList.add('body-pd')
    );

    btn.addEventListener('click', toggleSidebar);
    if (backdrop) backdrop.addEventListener('click', closeSidebar);

    window.addEventListener('resize', function () {
        if (isMobile()) {
            navbar.classList.remove('show');
            if (backdrop) backdrop.classList.remove('visible');
            header.classList.remove('body-pd');
            bodyEl.classList.remove('body-pd');
            document.body.style.overflow = '';
        } else {
            navbar.classList.add('show');
            if (backdrop) backdrop.classList.remove('visible');
            header.classList.add('body-pd');
            bodyEl.classList.add('body-pd');
            document.body.style.overflow = '';
        }
    });
})();

function toggleProfileMenu() {
    document.getElementById('headerProfileWrap').classList.toggle('open');
}

document.addEventListener('click', function (e) {
    var wrap = document.getElementById('headerProfileWrap');
    if (wrap && !wrap.contains(e.target)) wrap.classList.remove('open');
});
</script>

<!-- ══════════════════════════════════════════════════════════════════════════════
     GLOBAL REAL-TIME SALES RADAR ENGINE (Sales & Management Roles Only)
     ══════════════════════════════════════════════════════════════════════════════ -->
<?php if (function_exists('gfx_can_access_sales_radar') && gfx_can_access_sales_radar($role)): ?>
<?php
// Initialize latest sales visit ID
$global_last_id_q = @$conn->query("SELECT MAX(id) AS mid FROM sales_visits");
$global_sales_init_id = intval(($global_last_id_q && $r = $global_last_id_q->fetch_assoc()) ? ($r['mid'] ?? 0) : 0);
?>
<div id="globalSalesToastContainer" style="position:fixed; top:20px; right:20px; z-index:9999999; display:flex; flex-direction:column; gap:10px; max-width:390px; width:calc(100% - 40px); pointer-events:none;"></div>

<style>
@keyframes slideInSalesToast {
    from { opacity: 0; transform: translateY(-16px) scale(0.96); }
    to   { opacity: 1; transform: translateY(0) scale(1); }
}
.sales-toast-card {
    pointer-events: auto;
    background: #ffffff;
    border-radius: 12px;
    box-shadow: 0 12px 32px rgba(15, 23, 42, 0.12), 0 4px 8px rgba(15, 23, 42, 0.05);
    padding: 14px 16px;
    display: flex;
    flex-direction: column;
    gap: 8px;
    animation: slideInSalesToast 0.25s cubic-bezier(0.16, 1, 0.3, 1) forwards;
    border: 1px solid #e2e8f0;
    transition: all 0.25s ease;
}
.sales-toast-card:hover {
    box-shadow: 0 16px 40px rgba(15, 23, 42, 0.16);
}
</style>

<script>
(function() {
    let globalSalesLastId = <?= $global_sales_init_id ?>;
    let globalSalesAudio  = null;
    const isCurrentResponseUnit = window.location.pathname.endsWith('sales_response_unit.php');

    function playGlobalChime() {
        try {
            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            if (!AudioCtx) return;
            if (!globalSalesAudio) globalSalesAudio = new AudioCtx();
            if (globalSalesAudio.state === 'suspended') globalSalesAudio.resume();

            const now = globalSalesAudio.currentTime;
            const osc1 = globalSalesAudio.createOscillator();
            const gain1 = globalSalesAudio.createGain();
            osc1.type = 'sine';
            osc1.frequency.setValueAtTime(880, now);
            osc1.frequency.exponentialRampToValueAtTime(1760, now + 0.15);
            gain1.gain.setValueAtTime(0.3, now);
            gain1.gain.exponentialRampToValueAtTime(0.001, now + 0.45);
            osc1.connect(gain1);
            gain1.connect(globalSalesAudio.destination);
            osc1.start(now);
            osc1.stop(now + 0.45);

            const osc2 = globalSalesAudio.createOscillator();
            const gain2 = globalSalesAudio.createGain();
            osc2.type = 'triangle';
            osc2.frequency.setValueAtTime(1318.5, now + 0.12);
            gain2.gain.setValueAtTime(0.25, now + 0.12);
            gain2.gain.exponentialRampToValueAtTime(0.001, now + 0.55);
            osc2.connect(gain2);
            gain2.connect(globalSalesAudio.destination);
            osc2.start(now + 0.12);
            osc2.stop(now + 0.55);
        } catch(e) {}
    }

    function renderGlobalToast(v) {
        const container = document.getElementById('globalSalesToastContainer');
        if (!container) return;

        const isUrgent = (v.is_urgent == 1);
        const priorityLabel = v.interest_level === 'hot' ? 'High Priority' : (v.interest_level === 'warm' ? 'Medium' : 'Standard');
        const badgeColor = v.interest_level === 'hot' ? '#991b1b' : (v.interest_level === 'warm' ? '#92400e' : '#475569');
        const badgeBg    = v.interest_level === 'hot' ? '#fee2e2' : (v.interest_level === 'warm' ? '#fef3c7' : '#f1f5f9');

        const toast = document.createElement('div');
        toast.className = 'sales-toast-card';
        toast.style.borderLeft = isUrgent ? '4px solid #ef4444' : '4px solid #16a34a';

        toast.innerHTML = `
            <div style="display:flex; justify-content:space-between; align-items:center; gap:8px;">
                <div style="display:flex; align-items:center; gap:6px; min-width:0;">
                    <span style="display:inline-block; width:8px; height:8px; border-radius:50%; background:${isUrgent ? '#ef4444' : '#16a34a'}; flex-shrink:0;"></span>
                    <strong style="color:#0f172a; font-size:13.5px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">${escapeHtmlGlobal(v.company_name)}</strong>
                </div>
                <div style="display:flex; gap:4px; align-items:center; flex-shrink:0;">
                    ${isUrgent ? '<span style="background:#fee2e2; color:#ef4444; font-size:10px; font-weight:800; padding:2px 6px; border-radius:4px;">URGENT</span>' : ''}
                    <span style="background:${badgeBg}; color:${badgeColor}; font-size:11px; font-weight:700; padding:2px 7px; border-radius:10px;">${priorityLabel}</span>
                    <button type="button" style="background:none; border:none; color:#94a3b8; cursor:pointer; font-size:16px; line-height:1; padding:0 0 0 6px;" onclick="this.closest('.sales-toast-card').remove()">×</button>
                </div>
            </div>
            <div style="font-size:12px; color:#64748b; line-height:1.4;">
                <div><i class="fas fa-user" style="font-size:10px; margin-right:4px;"></i> Client: <strong style="color:#334155;">${escapeHtmlGlobal(v.client_name)}</strong></div>
                <div><i class="fas fa-street-view" style="font-size:10px; margin-right:4px;"></i> Rep: ${escapeHtmlGlobal(v.sales_rep_name)}</div>
            </div>
            <div style="display:flex; justify-content:space-between; align-items:center; margin-top:2px; padding-top:6px; border-top:1px solid #f1f5f9;">
                <span style="font-size:11px; color:#94a3b8;">Field visit logged</span>
                <a href="sales_response_unit.php" style="background:var(--primary, #024442); color:#fff; font-size:11.5px; font-weight:600; padding:4px 12px; border-radius:6px; text-decoration:none; display:inline-flex; align-items:center; gap:4px;">
                    <span>Open Visits &amp; Response</span> <i class="fas fa-arrow-right" style="font-size:10px;"></i>
                </a>
            </div>
        `;

        container.appendChild(toast);

        setTimeout(() => {
            if (toast.parentElement) {
                toast.style.opacity = '0';
                toast.style.transform = 'translateY(-10px)';
                toast.style.transition = 'all 0.25s ease';
                setTimeout(() => toast.remove(), 250);
            }
        }, 9000);
    }

    function triggerGlobalDesktopAlert(v) {
        if (!("Notification" in window) || Notification.permission !== "granted") return;
        try {
            const isUrgent = (v.is_urgent == 1);
            const title = (isUrgent ? 'URGENT: ' : '') + 'New Client Visit - ' + v.company_name;
            const notif = new Notification(title, {
                body: `Client: ${v.client_name}\nPriority: ${v.interest_level.toUpperCase()}\nSales Rep: ${v.sales_rep_name}`,
                icon: '../assets/images/icon.png',
                tag: 'sales_visit_' + v.id
            });
            notif.onclick = function() {
                window.focus();
                window.location.href = 'sales_response_unit.php';
            };
        } catch(e) {}
    }

    function escapeHtmlGlobal(str) {
        if (!str) return '';
        return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    }

    function pollGlobalRadar() {
        fetch(`sales_visits_api.php?action=poll&last_id=${globalSalesLastId}`)
            .then(r => r.json())
            .then(data => {
                if (data.success && (data.has_new || (data.items && data.items.length > 0))) {
                    const items = data.items || data.new_records || [];
                    
                    if (data.latest_id && data.latest_id > globalSalesLastId) {
                        globalSalesLastId = data.latest_id;
                    } else if (items.length > 0) {
                        items.forEach(it => {
                            const vid = parseInt(it.id);
                            if (vid > globalSalesLastId) globalSalesLastId = vid;
                        });
                    }

                    // Chime, desktop alert & toast only when NOT already on sales_response_unit page (which has its own mute/pause controls)
                    if (!isCurrentResponseUnit) {
                        playGlobalChime();
                        items.forEach(v => {
                            triggerGlobalDesktopAlert(v);
                            renderGlobalToast(v);
                        });
                    }

                    // Update top header bell badge
                    const bellBadge = document.getElementById('notifBadge');
                    if (bellBadge) {
                        let cnt = parseInt(bellBadge.textContent) || 0;
                        cnt += items.length;
                        bellBadge.textContent = cnt > 99 ? '99+' : cnt;
                        bellBadge.classList.remove('notif-badge-hidden');
                        bellBadge.style.transform = 'scale(1.25)';
                        setTimeout(() => bellBadge.style.transform = '', 300);
                    }

                    // Dispatch custom event for sales_response_unit page to catch without double polling
                    window.dispatchEvent(new CustomEvent('globalSalesVisitArrived', { detail: { items: items, stats: data.stats } }));
                }
            })
            .catch(() => {});
    }

    // Run polling every 4 seconds across all pages
    setInterval(pollGlobalRadar, 4000);
})();
</script>
<?php endif; ?>

<!-- Daily Attendance Geolocation Modal & Engine -->
<?php if (!in_array($role, ['client', 'client_sub', 'student'], true)): 
    $user_work_mode = strtolower($user_meta['work_mode'] ?? 'remote');
    $att_needs_checkin = !empty($today_att_state['needs_checkin']);
    $user_gender = $user_meta['gender'] ?? 'Male';
    $user_shift_in_label = date('h:i A', strtotime(!empty($user_meta['in_time']) ? $user_meta['in_time'] : '09:00:00'));
    $att_today_date_str = $today_att_state['date'] ?? date('Y-m-d');
?>
<div id="dailyCheckInModal" class="modal-overlay att-modal-overlay" style="display:none;">
    <div class="modal-content" style="text-align:center;">
        <div style="background:linear-gradient(135deg, var(--primary, #024442) 0%, #035e5b 100%); color:#fff; padding:24px 20px;">
            <div style="width:54px; height:54px; border-radius:50%; background:rgba(255,255,255,0.15); display:inline-flex; align-items:center; justify-content:center; font-size:24px; margin-bottom:10px;">
                <?= ($user_work_mode === 'onsite') ? '🏢' : '🏠' ?>
            </div>
            <h3 style="margin:0; font-size:1.3rem; font-weight:800; color:#fff;">Daily Attendance Check-In</h3>
            <div style="font-size:13px; opacity:0.85; margin-top:4px;"><?= date('l, d F Y') ?></div>
        </div>

        <div style="padding:24px 22px;">
            <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:12px; padding:14px; margin-bottom:18px; text-align:left; font-size:13px;">
                <div style="display:flex; justify-content:space-between; margin-bottom:6px;">
                    <span style="color:#64748b;">Employee:</span>
                    <strong style="color:#0f172a;"><?= htmlspecialchars($name) ?></strong>
                </div>
                <div style="display:flex; justify-content:space-between; margin-bottom:6px;">
                    <span style="color:#64748b;">Work Mode:</span>
                    <strong style="color:<?= $user_work_mode === 'onsite' ? '#166534' : '#0369a1' ?>;">
                        <?= $user_work_mode === 'onsite' ? '🏢 On-site (Office Presence Required)' : '🏠 Remote Employee' ?>
                    </strong>
                </div>
                <div style="display:flex; justify-content:space-between;">
                    <span style="color:#64748b;">Scheduled Sign-In:</span>
                    <strong style="color:#0f172a;"><?= htmlspecialchars($user_shift_in_label) ?></strong>
                </div>
            </div>

            <?php if ($user_work_mode === 'onsite'): ?>
                <p style="font-size:13.5px; color:#475569; margin:0 0 16px; line-height:1.45;">
                    You are registered as an <strong>On-site Employee</strong>. Location access is required to verify your office presence. If location is denied or off-site, attendance is recorded with a <strong>PKR 100 penalty</strong>.
                </p>

                <div id="checkInLoadingStatus" style="display:none; font-size:13px; color:#0284c7; font-weight:700; margin-bottom:14px;">
                    <i class="fas fa-spinner fa-spin"></i> Verifying office coordinates...
                </div>

                <div style="display:flex; flex-direction:column; gap:10px;">
                    <button type="button" id="allowLocCheckInBtn" onclick="executeDailyCheckIn(true)" style="background:linear-gradient(135deg, var(--accent, #b8f35a), #87bd0a); color:var(--primary, #024442); font-weight:800; font-size:14px; padding:12px 20px; border-radius:10px; border:none; cursor:pointer; display:inline-flex; align-items:center; justify-content:center; gap:8px; box-shadow:0 4px 12px rgba(184,243,90,0.35);">
                        <i class="fas fa-location-arrow"></i> Allow Location & Check In
                    </button>
                    <button type="button" id="denyLocCheckInBtn" onclick="executeDailyCheckIn(false)" style="background:#fef2f2; color:#dc2626; font-weight:600; font-size:13px; padding:9px 16px; border-radius:10px; border:1px solid #fca5a5; cursor:pointer;">
                        Deny Location Access (Incur PKR 100 Penalty)
                    </button>
                </div>
            <?php else: ?>
                <p style="font-size:13.5px; color:#475569; margin:0 0 16px; line-height:1.45;">
                    You are registered as a <strong>Remote Employee</strong>. Location verification is not required and remote employees do not receive location penalties.
                </p>

                <div id="checkInLoadingStatus" style="display:none; font-size:13px; color:#0284c7; font-weight:700; margin-bottom:14px;">
                    <i class="fas fa-spinner fa-spin"></i> Checking you in...
                </div>

                <div style="display:flex; flex-direction:column; gap:10px;">
                    <button type="button" id="allowLocCheckInBtn" onclick="executeDailyCheckIn(false)" style="background:linear-gradient(135deg, var(--accent, #b8f35a), #87bd0a); color:var(--primary, #024442); font-weight:800; font-size:14px; padding:12px 20px; border-radius:10px; border:none; cursor:pointer; display:inline-flex; align-items:center; justify-content:center; gap:8px; box-shadow:0 4px 12px rgba(184,243,90,0.35);">
                        <i class="fas fa-check-circle"></i> Check In as Remote Employee
                    </button>
                    <button type="button" id="denyLocCheckInBtn" onclick="executeDailyCheckIn(true)" style="background:#f8fafc; color:#64748b; font-weight:600; font-size:13px; padding:9px 16px; border-radius:10px; border:1px solid #e2e8f0; cursor:pointer;">
                        Share Location (Optional) & Check In
                    </button>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
(function() {
    const shouldPromptCheckIn = <?= $att_needs_checkin ? 'true' : 'false' ?>;
    const attDoneStorageKey = <?= json_encode('gfx_att_done_' . (int)$user_id . '_' . $att_today_date_str) ?>;
    let checkInInFlight = false;

    function notifyAttUser(msg, type) {
        if (typeof window.showToast === 'function') {
            window.showToast(msg, type || 'success');
        } else if (typeof window.showAlertDialog === 'function') {
            return window.showAlertDialog({
                title: type === 'error' ? 'Attendance Notice' : 'Attendance Recorded',
                message: msg,
                type: type || 'success'
            });
        } else {
            alert(msg);
        }
        return Promise.resolve();
    }

    function escapeAttHtml(s) {
        return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function markCheckedInLocally() {
        try {
            localStorage.setItem(attDoneStorageKey, '1');
            sessionStorage.setItem('att_prompt_dismissed', '1');
        } catch (e) {}
    }

    function isMarkedCheckedInLocally() {
        try {
            return localStorage.getItem(attDoneStorageKey) === '1';
        } catch (e) {
            return false;
        }
    }

    function syncHeaderPillFromStatus(data) {
        if (!data || data.needs_checkin) return;
        markCheckedInLocally();
        closeDailyCheckInModal();
        const widget = document.getElementById('headerAttWidget');
        if (!widget) return;

        if (data.is_checked_in && data.check_in_label) {
            const isLate = !!(data.record && Number(data.record.is_late) === 1);
            const locLbl = escapeAttHtml(data.location_label || 'Recorded');
            const inLbl = escapeAttHtml(data.check_in_label);
            const outPart = (data.is_checked_out && data.check_out_label)
                ? `<div class="att-out-chip" title="Checked out at ${escapeAttHtml(data.check_out_label)}">Out: ${escapeAttHtml(data.check_out_label)}</div>`
                : `<button type="button" class="att-checkout-btn" onclick="doHeaderCheckOut()" id="headerCheckoutBtn" title="Sign out / Check out for today"><i class="fas fa-sign-out-alt"></i><span class="att-checkout-label">Check Out</span></button>`;
            widget.innerHTML = `
                <div class="att-header-pill">
                    <div class="att-time-chip" title="Checked in at ${inLbl} (${locLbl})">
                        <span class="att-status-dot ${isLate ? 'is-late' : ''}"></span>
                        <span>In: ${inLbl}</span>
                        <span class="att-loc-tag">&middot; ${locLbl}</span>
                    </div>
                    ${outPart}
                </div>`;
        } else if (data.is_covered) {
            const lbl = data.is_on_leave ? 'On Leave' : escapeAttHtml(data.location_label || 'Recorded');
            widget.innerHTML = `
                <div class="att-header-pill">
                    <div class="att-time-chip">
                        <span class="att-status-dot"></span>
                        <span>${lbl}</span>
                    </div>
                </div>`;
        }
    }

    // If PHP already confirmed today's check-in / leave / override, persist cross-tab flag immediately
    if (!shouldPromptCheckIn) {
        markCheckedInLocally();
    }

    window.openDailyCheckInModal = function() {
        if (navigator.onLine === false) return;
        // Verify live status before opening so multi-tab / mobile check-ins / cached PWA pages never re-prompt
        fetch('attendance_api.php?action=get_today_status&_t=' + Date.now(), { cache: 'no-store' })
            .then(r => r.json())
            .then(data => {
                if (data && data.success && data.needs_checkin === false) {
                    syncHeaderPillFromStatus(data);
                    return;
                }
                const m = document.getElementById('dailyCheckInModal');
                if (m) m.style.display = 'flex';
            })
            .catch(() => {
                if (!isMarkedCheckedInLocally()) {
                    const m = document.getElementById('dailyCheckInModal');
                    if (m) m.style.display = 'flex';
                }
            });
    };

    window.closeDailyCheckInModal = function() {
        const m = document.getElementById('dailyCheckInModal');
        if (m) m.style.display = 'none';
    };

    document.addEventListener('DOMContentLoaded', function() {
        if (!shouldPromptCheckIn) return;
        if (isMarkedCheckedInLocally()) {
            // Another tab already checked in today; refresh header pill silently
            fetch('attendance_api.php?action=get_today_status&_t=' + Date.now(), { cache: 'no-store' })
                .then(r => r.json())
                .then(data => { if (data && data.success) syncHeaderPillFromStatus(data); })
                .catch(() => {});
            return;
        }
        if (!sessionStorage.getItem('att_prompt_dismissed')) {
            window.openDailyCheckInModal();
        }
    });

    // Cross-tab instant sync: when check-in completes in Tab A, immediately close modal in Tab B/C
    window.addEventListener('storage', function(e) {
        if (e && e.key === attDoneStorageKey && e.newValue === '1') {
            closeDailyCheckInModal();
            fetch('attendance_api.php?action=get_today_status&_t=' + Date.now(), { cache: 'no-store' })
                .then(r => r.json())
                .then(data => { if (data && data.success) syncHeaderPillFromStatus(data); })
                .catch(() => {});
        }
    });

    // Handle browser back-forward cache (bfcache) restoration without stale check-in prompts
    window.addEventListener('pageshow', function(e) {
        if (e && e.persisted && isMarkedCheckedInLocally()) {
            closeDailyCheckInModal();
        }
    });

    function resetCheckInButtons() {
        checkInInFlight = false;
        const loading = document.getElementById('checkInLoadingStatus');
        const btnAllow = document.getElementById('allowLocCheckInBtn');
        const btnDeny = document.getElementById('denyLocCheckInBtn');
        if (btnAllow) btnAllow.disabled = false;
        if (btnDeny) btnDeny.disabled = false;
        if (loading) loading.style.display = 'none';
    }

    window.executeDailyCheckIn = function(requestLocation) {
        if (checkInInFlight) return;
        if (isMarkedCheckedInLocally()) {
            closeDailyCheckInModal();
            window.location.reload();
            return;
        }
        checkInInFlight = true;

        const loading = document.getElementById('checkInLoadingStatus');
        const btnAllow = document.getElementById('allowLocCheckInBtn');
        const btnDeny = document.getElementById('denyLocCheckInBtn');

        if (btnAllow) btnAllow.disabled = true;
        if (btnDeny) btnDeny.disabled = true;
        if (loading) loading.style.display = 'block';

        if (requestLocation && ("geolocation" in navigator)) {
            navigator.geolocation.getCurrentPosition(
                function(pos) {
                    sendCheckInPayload({
                        lat: pos.coords.latitude,
                        lng: pos.coords.longitude,
                        accuracy: pos.coords.accuracy,
                        denied: 0
                    });
                },
                function(err) {
                    // Check actual error code:
                    // err.code === 1: PERMISSION_DENIED (User clicked Block in browser prompt)
                    // err.code === 2: POSITION_UNAVAILABLE (Desktop PC without GPS hardware)
                    // err.code === 3: TIMEOUT (Timed out querying network geolocation)
                    if (err.code === 1) {
                        sendCheckInPayload({ denied: 1, lat: null, lng: null });
                    } else {
                        // User allowed, but device/network lacked GPS chip: verify via office network IP!
                        sendCheckInPayload({ denied: 0, lat: null, lng: null, hardware_unsupported: 1 });
                    }
                },
                { enableHighAccuracy: false, timeout: 8000, maximumAge: 60000 }
            );
        } else {
            sendCheckInPayload({ denied: requestLocation ? 0 : 1, lat: null, lng: null });
        }
    };

    function sendCheckInPayload(payload) {
        const fd = new FormData();
        fd.append('action', 'check_in');
        if (payload.lat) fd.append('lat', payload.lat);
        if (payload.lng) fd.append('lng', payload.lng);
        if (payload.accuracy) fd.append('accuracy', payload.accuracy);
        if (payload.denied) fd.append('denied', '1');
        if (payload.hardware_unsupported) fd.append('hardware_unsupported', '1');

        fetch('attendance_api.php', {
            method: 'POST',
            body: fd
        })
        .then(r => r.json())
        .then(async data => {
            if (data && data.success) {
                markCheckedInLocally();
                closeDailyCheckInModal();
                let msg = data.message || 'Attendance recorded successfully';
                if (!data.already_checked_in && Number(data.penalty_amount) > 0) {
                    const reasonTxt = data.penalty_reason ? data.penalty_reason : 'Attendance infraction';
                    msg += ' (' + reasonTxt + ' — PKR ' + data.penalty_amount + ' penalty recorded)';
                }
                await notifyAttUser(msg, (!data.already_checked_in && Number(data.penalty_amount) > 0) ? 'warning' : 'success');
                window.location.reload();
            } else {
                resetCheckInButtons();
                await notifyAttUser((data && data.message) ? data.message : 'Check-in could not be completed. Please try again.', 'error');
            }
        })
        .catch(async () => {
            resetCheckInButtons();
            await notifyAttUser('Network error while recording check-in. Please verify your internet connection and try again.', 'error');
        });
    }

    window.doHeaderCheckOut = async function() {
        const confirmed = await showConfirmDialog({
            title: 'Sign Out / Check Out',
            message: 'Are you ready to record your sign out for today?',
            confirmText: 'Yes, Sign Out',
            confirmClass: 'btn-primary',
            icon: 'fas fa-sign-out-alt'
        });
        if (!confirmed) return;
        const btn = document.getElementById('headerCheckoutBtn');
        if (btn) btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Checking out...';

        fetch('attendance_api.php?action=check_out', { method: 'POST' })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    notifyAttUser('Sign out time recorded: ' + (data.check_out_time || 'Done'), 'success');
                    setTimeout(() => window.location.reload(), 900);
                } else {
                    notifyAttUser('Could not record sign out.', 'error');
                }
            })
            .catch(() => window.location.reload());
    };

    // Periodic Heartbeat every 3 minutes
    setInterval(function() {
        fetch('attendance_api.php?action=heartbeat', { method: 'POST' }).catch(() => {});
    }, 180000);

    // Send beacon on page unload to ensure latest activity is preserved
    window.addEventListener('beforeunload', function() {
        try {
            if (navigator.sendBeacon) {
                const fd = new FormData();
                fd.append('action', 'heartbeat');
                navigator.sendBeacon('attendance_api.php', fd);
            }
        } catch(e) {}
    });
})();
</script>
<?php endif; ?>

<!-- ============================================================
     GRAPHICAFIX ENTERPRISE MODAL DIALOG SYSTEM (CONFIRM & REMARKS)
     ============================================================ -->
<div id="gfGlobalModalOverlay" style="display:none; position:fixed; inset:0; z-index:10999; background:rgba(15, 23, 42, 0.65); backdrop-filter:blur(6px); -webkit-backdrop-filter:blur(6px); align-items:center; justify-content:center; padding:16px; box-sizing:border-box;">
    <div id="gfGlobalModalBox" style="background:#ffffff; border-radius:20px; width:100%; max-width:480px; box-shadow:0 25px 50px -12px rgba(0, 0, 0, 0.25); border:1px solid #e2e8f0; overflow:hidden; transform:scale(0.95); opacity:0; transition:all 0.22s cubic-bezier(0.16, 1, 0.3, 1); box-sizing:border-box;">
        
        <div style="padding:28px 26px 18px 26px; text-align:center;">
            <!-- Icon Badge -->
            <div id="gfModalIconWrap" style="width:58px; height:58px; border-radius:50%; margin:0 auto 16px; display:inline-flex; align-items:center; justify-content:center; font-size:24px; background:#e0f2fe; color:#0284c7; transition:all 0.2s;">
                <i id="gfModalIcon" class="fas fa-question-circle"></i>
            </div>
            
            <h3 id="gfModalTitle" style="margin:0 0 8px 0; font-size:18px; font-weight:800; color:#0f172a; line-height:1.3;">Confirm Action</h3>
            <div id="gfModalMessage" style="font-size:13.5px; color:#64748b; line-height:1.55; margin-bottom:16px; word-break:break-word;">Are you sure you want to proceed?</div>
            
            <!-- Prompt / Remark Input Container (Hidden in confirm/alert mode) -->
            <div id="gfModalInputWrap" style="display:none; text-align:left; margin-bottom:16px;">
                <label id="gfModalInputLabel" for="gfModalInput" style="display:block; font-size:11.5px; font-weight:800; text-transform:uppercase; color:#475569; margin-bottom:6px; letter-spacing:0.5px;">Remarks / Reason</label>
                <textarea id="gfModalInput" rows="3" style="width:100%; border:1px solid #cbd5e1; border-radius:10px; padding:10px 14px; font-size:13.5px; color:#0f172a; resize:vertical; outline:none; font-family:inherit; transition:border 0.2s; box-sizing:border-box;" placeholder="Enter details..."></textarea>
                <div id="gfModalInputError" style="display:none; color:#dc2626; font-size:12px; margin-top:4px; font-weight:600;">This field is required.</div>
            </div>
        </div>
        
        <!-- Modal Footer Actions -->
        <div style="padding:16px 26px; background:#f8fafc; border-top:1px solid #f1f5f9; display:flex; justify-content:flex-end; gap:10px; box-sizing:border-box;">
            <button type="button" id="gfModalCancelBtn" style="padding:9px 18px; border-radius:10px; font-size:13.5px; font-weight:700; color:#64748b; background:#ffffff; border:1px solid #cbd5e1; cursor:pointer; transition:all 0.15s;">
                Cancel
            </button>
            <button type="button" id="gfModalConfirmBtn" style="padding:9px 22px; border-radius:10px; font-size:13.5px; font-weight:700; color:#ffffff; background:#024442; border:none; cursor:pointer; transition:all 0.15s; box-shadow:0 4px 10px rgba(2,68,66,0.25);">
                Confirm
            </button>
        </div>
    </div>
</div>

<script>
// ── Global Modal System API ──────────────────────────────────────────────────
(function() {
    let currentResolver = null;
    let isRemarkMode = false;
    let isRequiredRemark = false;

    const overlay     = document.getElementById('gfGlobalModalOverlay');
    const box         = document.getElementById('gfGlobalModalBox');
    const titleEl     = document.getElementById('gfModalTitle');
    const msgEl       = document.getElementById('gfModalMessage');
    const iconWrap    = document.getElementById('gfModalIconWrap');
    const iconEl      = document.getElementById('gfModalIcon');
    const inputWrap   = document.getElementById('gfModalInputWrap');
    const inputEl     = document.getElementById('gfModalInput');
    const inputError  = document.getElementById('gfModalInputError');
    const cancelBtn   = document.getElementById('gfModalCancelBtn');
    const confirmBtn  = document.getElementById('gfModalConfirmBtn');

    function openModal() {
        if (!overlay || !box) return;
        overlay.style.display = 'flex';
        document.body.style.overflow = 'hidden';
        requestAnimationFrame(() => {
            box.style.opacity = '1';
            box.style.transform = 'scale(1)';
        });
    }

    function closeModal(result) {
        if (!overlay || !box) return;
        box.style.opacity = '0';
        box.style.transform = 'scale(0.95)';
        setTimeout(() => {
            overlay.style.display = 'none';
            document.body.style.overflow = '';
            if (currentResolver) {
                currentResolver(result);
                currentResolver = null;
            }
        }, 180);
    }

    // Set contextual theme colors based on action
    function applyIconTheme(theme, customIcon) {
        if (theme === 'danger') {
            iconWrap.style.background = '#fee2e2';
            iconWrap.style.color = '#dc2626';
            confirmBtn.style.background = '#dc2626';
            confirmBtn.style.boxShadow = '0 4px 10px rgba(220,38,38,0.25)';
            iconEl.className = customIcon || 'fas fa-exclamation-triangle';
        } else if (theme === 'success') {
            iconWrap.style.background = '#dcfce7';
            iconWrap.style.color = '#16a34a';
            confirmBtn.style.background = '#16a34a';
            confirmBtn.style.boxShadow = '0 4px 10px rgba(22,163,74,0.25)';
            iconEl.className = customIcon || 'fas fa-check-circle';
        } else if (theme === 'warning') {
            iconWrap.style.background = '#fef3c7';
            iconWrap.style.color = '#d97706';
            confirmBtn.style.background = '#d97706';
            confirmBtn.style.boxShadow = '0 4px 10px rgba(217,119,6,0.25)';
            iconEl.className = customIcon || 'fas fa-exclamation-circle';
        } else {
            // Default primary
            iconWrap.style.background = '#e6f4f2';
            iconWrap.style.color = '#024442';
            confirmBtn.style.background = '#024442';
            confirmBtn.style.boxShadow = '0 4px 10px rgba(2,68,66,0.25)';
            iconEl.className = customIcon || 'fas fa-question-circle';
        }
    }

    // 1. Show Confirmation Dialog
    window.showConfirmDialog = function(opts) {
        opts = opts || {};
        return new Promise((resolve) => {
            currentResolver = resolve;
            isRemarkMode = false;

            titleEl.textContent = opts.title || 'Please Confirm';
            msgEl.innerHTML = opts.message || 'Are you sure you want to proceed?';
            cancelBtn.textContent = opts.cancelText || 'Cancel';
            cancelBtn.style.display = 'inline-block';
            confirmBtn.textContent = opts.confirmText || 'Confirm';

            inputWrap.style.display = 'none';
            inputError.style.display = 'none';

            const theme = (opts.confirmClass && opts.confirmClass.includes('danger')) ? 'danger' 
                        : (opts.confirmClass && opts.confirmClass.includes('success')) ? 'success' : 'primary';
            applyIconTheme(theme, opts.icon);

            openModal();
            confirmBtn.focus();
        });
    };

    // 2. Show Remark / Prompt Dialog
    window.showRemarkDialog = function(opts) {
        opts = opts || {};
        return new Promise((resolve) => {
            currentResolver = resolve;
            isRemarkMode = true;
            isRequiredRemark = !!opts.required;

            titleEl.textContent = opts.title || 'Enter Details';
            msgEl.innerHTML = opts.message || 'Please provide any remarks or notes:';
            cancelBtn.textContent = opts.cancelText || 'Cancel';
            cancelBtn.style.display = 'inline-block';
            confirmBtn.textContent = opts.confirmText || 'Submit';

            inputWrap.style.display = 'block';
            inputError.style.display = 'none';
            inputEl.value = opts.defaultValue || '';
            inputEl.placeholder = opts.placeholder || 'Type here...';

            const theme = (opts.confirmClass && opts.confirmClass.includes('danger')) ? 'danger' 
                        : (opts.confirmClass && opts.confirmClass.includes('success')) ? 'success' : 'primary';
            applyIconTheme(theme, opts.icon || 'fas fa-comment-alt');

            openModal();
            setTimeout(() => {
                inputEl.focus();
                inputEl.select();
            }, 50);
        });
    };

    // 3. Show Alert Dialog (replaces browser alert())
    window.showAlertDialog = function(opts) {
        opts = typeof opts === 'string' ? { message: opts } : (opts || {});
        return new Promise((resolve) => {
            currentResolver = resolve;
            isRemarkMode = false;

            titleEl.textContent = opts.title || 'Notification';
            msgEl.innerHTML = opts.message || '';
            cancelBtn.style.display = 'none';
            confirmBtn.textContent = opts.okText || 'OK';

            inputWrap.style.display = 'none';
            inputError.style.display = 'none';

            const theme = opts.type === 'error' ? 'danger' : opts.type === 'warning' ? 'warning' : 'success';
            applyIconTheme(theme, opts.icon || (theme === 'danger' ? 'fas fa-times-circle' : 'fas fa-info-circle'));

            openModal();
            confirmBtn.focus();
        });
    };

    // Event handlers
    cancelBtn.addEventListener('click', () => closeModal(isRemarkMode ? null : false));

    confirmBtn.addEventListener('click', () => {
        if (isRemarkMode) {
            const val = inputEl.value.trim();
            if (isRequiredRemark && val === '') {
                inputError.style.display = 'block';
                inputEl.focus();
                return;
            }
            closeModal(val);
        } else {
            closeModal(true);
        }
    });

    // Close on backdrop click
    overlay.addEventListener('click', (e) => {
        if (e.target === overlay) {
            closeModal(isRemarkMode ? null : false);
        }
    });

    // Keyboard support: Escape cancels, Ctrl+Enter or Enter in input submits
    document.addEventListener('keydown', (e) => {
        if (overlay.style.display === 'flex') {
            if (e.key === 'Escape') {
                closeModal(isRemarkMode ? null : false);
            } else if (e.key === 'Enter' && (e.ctrlKey || e.metaKey || !isRemarkMode)) {
                e.preventDefault();
                confirmBtn.click();
            }
        }
    });
})();
</script>