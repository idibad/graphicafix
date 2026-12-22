<?php
/**
 * core/module_permissions.php
 * Single Source of Truth for Graphicafix Module-Based Access Control (Role Defaults + Per-User Overrides)
 *
 * Design:
 * - Existing roles retain 100% of their default permissions when users.module_overrides is NULL/empty.
 * - Per-user overrides are stored as minimal deltas in users.module_overrides JSON:
 *     {"grant": ["blogs", "clients"], "revoke": ["payroll"]}
 * - Classified modules (User Accounts, Bank Accounts, Invoices) are strictly locked to super_admin
 *   and cannot be granted to or revoked from any user via overrides.
 * - super_admin is always unrestricted and immune to overrides.
 */

// ══════════════════════════════════════════════════════════════════════════════
// 1. CLASSIFIED (SUPER ADMIN ONLY) LOCKED FEATURES
// ══════════════════════════════════════════════════════════════════════════════

if (!function_exists('gfx_classified_admin_scripts')) {
    /**
     * Admin scripts strictly locked to super_admin only (never grantable via module overrides).
     */
    function gfx_classified_admin_scripts(): array {
        return [
            'manage_users.php',
            'user_action.php',
            'manage_bank_accounts.php',
            'manage_invoices.php',
            'create_invoice.php',
            'edit_invoice.php',
            'invoice_details.php',
            'generate_invoice_pdf.php',
            'manage_progress_reports.php',
        ];
    }
}

if (!function_exists('gfx_classified_modules_info')) {
    /**
     * Metadata shown in the UI to clarify which classified modules remain locked to Super Admin.
     */
    function gfx_classified_modules_info(): array {
        return [
            ['label' => 'System User Accounts & Access', 'icon' => 'fas fa-user-shield'],
            ['label' => 'Invoices & Billing',            'icon' => 'fas fa-file-invoice-dollar'],
            ['label' => 'Bank Accounts',                 'icon' => 'fas fa-university'],
        ];
    }
}

// ══════════════════════════════════════════════════════════════════════════════
// 2. MODULE REGISTRY (GRANTABLE & REVOCABLE MODULES)
// ══════════════════════════════════════════════════════════════════════════════

if (!function_exists('gfx_module_groups')) {
    function gfx_module_groups(): array {
        return [
            'workspace'   => ['title' => 'Executive & Workspace',  'icon' => 'fas fa-tachometer-alt'],
            'hrm'         => ['title' => 'Human Resources (HRM)',  'icon' => 'fas fa-users-cog'],
            'operations'  => ['title' => 'Projects & Operations',  'icon' => 'fas fa-tasks'],
            'sales'       => ['title' => 'Sales & CRM',            'icon' => 'fas fa-user-tie'],
            'finance'     => ['title' => 'Finance & Procurement',  'icon' => 'fas fa-file-invoice-dollar'],
            'academics'   => ['title' => 'Academics & LMS',        'icon' => 'fas fa-graduation-cap'],
            'media'       => ['title' => 'Media & Marketing',      'icon' => 'fas fa-bullhorn'],
        ];
    }
}

if (!function_exists('gfx_module_registry')) {
    /**
     * Complete catalog of grantable/revocable modules.
     * default_roles matches the existing role allowlist in security_helper.php & dashboard_header.php.
     */
    function gfx_module_registry(): array {
        static $registry = null;
        if ($registry !== null) {
            return $registry;
        }

        $all_staff = ['super_admin', 'admin', 'manager', 'pm', 'hrm', 'sales', 'user', 'teacher'];

        $registry = [
            // ── Executive & Workspace ──
            'mailbox' => [
                'key'           => 'mailbox',
                'label'         => 'Mailbox',
                'description'   => 'Company email inbox & mailbox settings',
                'group'         => 'workspace',
                'icon'          => 'fas fa-envelope',
                'default_roles' => $all_staff,
                'pages'         => ['mailbox.php', 'mailbox_settings.php', 'mail_api.php', 'mail_attachment.php'],
                'sidebar'       => [
                    ['title' => 'Mailbox', 'link' => 'mailbox.php', 'icon' => 'fas fa-envelope'],
                ],
                'sidebar_links' => ['mailbox.php', 'mailbox_settings.php'],
            ],
            'team_chat' => [
                'key'           => 'team_chat',
                'label'         => 'Team Chat',
                'description'   => 'Internal direct messages, groups & channels',
                'group'         => 'workspace',
                'icon'          => 'fas fa-comments',
                'default_roles' => $all_staff,
                'pages'         => ['team_chat.php', 'chat_api.php', 'chat_attachment.php'],
                'sidebar'       => [
                    ['title' => 'Team Chat', 'link' => 'team_chat.php', 'icon' => 'fas fa-comments'],
                ],
                'sidebar_links' => ['team_chat.php'],
            ],
            'dpr' => [
                'key'           => 'dpr',
                'label'         => 'Daily Reports (DPR)',
                'description'   => 'Submit & track daily progress reports',
                'group'         => 'workspace',
                'icon'          => 'fas fa-calendar-check',
                'default_roles' => $all_staff,
                'pages'         => ['dpr.php', 'dpr_action.php', 'dpr_export.php'],
                'sidebar'       => [
                    ['title' => 'Daily Reports (DPR)', 'link' => 'dpr.php', 'icon' => 'fas fa-calendar-check'],
                ],
                'sidebar_links' => ['dpr.php'],
            ],
            'notices_manage' => [
                'key'           => 'notices_manage',
                'label'         => 'Notices & Notifications (Manage)',
                'description'   => 'Publish company notices & system alerts',
                'group'         => 'workspace',
                'icon'          => 'fas fa-bullhorn',
                'default_roles' => ['super_admin', 'admin', 'manager', 'pm', 'hrm'],
                'pages'         => ['manage_notices.php', 'manage_notifications.php', 'notice_action.php'],
                'sidebar'       => [
                    ['title' => 'Company Notices', 'link' => 'manage_notices.php',       'icon' => 'fas fa-bullhorn'],
                    ['title' => 'Notifications',   'link' => 'manage_notifications.php', 'icon' => 'fas fa-bell'],
                ],
                'sidebar_links' => ['manage_notifications.php'],
            ],
            'entertainment' => [
                'key'           => 'entertainment',
                'label'         => 'Entertainment Hub',
                'description'   => 'Break-time games & team entertainment',
                'group'         => 'workspace',
                'icon'          => 'fas fa-gamepad',
                'default_roles' => $all_staff,
                'pages'         => ['entertainment.php', 'entertainment_api.php'],
                'sidebar'       => [
                    ['title' => 'Entertainment Hub', 'link' => 'entertainment.php', 'icon' => 'fas fa-gamepad'],
                ],
                'sidebar_links' => ['entertainment.php'],
            ],

            // ── Human Resources (HRM) ──
            'team_hr' => [
                'key'           => 'team_hr',
                'label'         => 'Staff Directory & Team',
                'description'   => 'Manage employee records & team profiles',
                'group'         => 'hrm',
                'icon'          => 'fas fa-id-badge',
                'default_roles' => ['super_admin', 'admin', 'hrm'],
                'pages'         => ['manage_team.php'],
                'sidebar'       => [
                    ['title' => 'Staff Directory & Team', 'link' => 'manage_team.php', 'icon' => 'fas fa-id-badge'],
                ],
                'sidebar_links' => ['manage_team.php'],
            ],
            'payroll' => [
                'key'           => 'payroll',
                'label'         => 'Payroll, Salaries & HR Attendance',
                'description'   => 'Manage salaries, deductions & staff attendance',
                'group'         => 'hrm',
                'icon'          => 'fas fa-file-invoice-dollar',
                'default_roles' => ['super_admin', 'admin', 'hrm'],
                'pages'         => ['salaries.php'],
                'sidebar'       => [
                    ['title' => 'Payroll & Salaries', 'link' => 'salaries.php', 'icon' => 'fas fa-file-invoice-dollar'],
                ],
                'sidebar_links' => ['salaries.php'],
            ],
            'applications' => [
                'key'           => 'applications',
                'label'         => 'Job Applications & Hiring',
                'description'   => 'Review applicants, schedule interviews & manage hiring pipeline',
                'group'         => 'hrm',
                'icon'          => 'fas fa-file-alt',
                'default_roles' => ['super_admin', 'admin', 'hrm'],
                'pages'         => ['manage_applications.php', 'hiring_api.php'],
                'sidebar'       => [
                    ['title' => 'Job Applications', 'link' => 'manage_applications.php', 'icon' => 'fas fa-file-alt'],
                ],
                'sidebar_links' => ['manage_applications.php'],
            ],
            'teacher_docs' => [
                'key'           => 'teacher_docs',
                'label'         => 'Teacher Documents',
                'description'   => 'Approve & verify instructor documents',
                'group'         => 'hrm',
                'icon'          => 'fas fa-folder-open',
                'default_roles' => ['super_admin', 'admin'],
                'pages'         => ['admin_teacher_docs.php'],
                'sidebar'       => [
                    ['title' => 'Teacher Documents', 'link' => 'admin_teacher_docs.php', 'icon' => 'fas fa-folder-open'],
                ],
                'sidebar_links' => ['admin_teacher_docs.php'],
            ],
            'activity_logs' => [
                'key'           => 'activity_logs',
                'label'         => 'Activity Logs',
                'description'   => 'View system audit trail & user actions',
                'group'         => 'hrm',
                'icon'          => 'fas fa-clipboard-list',
                'default_roles' => ['super_admin', 'admin', 'manager', 'pm'],
                'pages'         => ['activity_logs.php'],
                'sidebar'       => [
                    ['title' => 'Activity Logs', 'link' => 'activity_logs.php', 'icon' => 'fas fa-clipboard-list'],
                ],
                'sidebar_links' => ['activity_logs.php'],
            ],

            // ── Projects & Operations ──
            'projects_view' => [
                'key'           => 'projects_view',
                'label'         => 'Projects (View)',
                'description'   => 'Browse projects list & project details',
                'group'         => 'operations',
                'icon'          => 'fas fa-folder-open',
                'default_roles' => ['super_admin', 'admin', 'manager', 'pm', 'sales', 'user'],
                'pages'         => ['manage_projects.php', 'project_details.php'],
                'sidebar'       => [
                    ['title' => 'Manage Projects', 'link' => 'manage_projects.php', 'icon' => 'fas fa-folder-open'],
                ],
                'sidebar_links' => ['manage_projects.php'],
            ],
            'projects_manage' => [
                'key'           => 'projects_manage',
                'label'         => 'Projects (Create & Edit)',
                'description'   => 'Add, edit & manage projects & client approvals',
                'group'         => 'operations',
                'icon'          => 'fas fa-folder-plus',
                'default_roles' => ['super_admin', 'admin', 'manager', 'pm'],
                'pages'         => ['manage_projects.php', 'project_details.php', 'project_add.php', 'edit_project.php', 'client_approval.php', 'export.php'],
                'sidebar'       => [
                    ['title' => 'Manage Projects', 'link' => 'manage_projects.php', 'icon' => 'fas fa-folder-open'],
                    ['title' => 'Add New Project', 'link' => 'project_add.php',     'icon' => 'fas fa-folder-plus'],
                ],
                'sidebar_links' => ['project_add.php'],
            ],
            'project_requests' => [
                'key'           => 'project_requests',
                'label'         => 'Project Requests',
                'description'   => 'Review incoming client project requests',
                'group'         => 'operations',
                'icon'          => 'fas fa-paper-plane',
                'default_roles' => ['super_admin'],
                'pages'         => ['project_requests.php'],
                'sidebar'       => [
                    ['title' => 'Project Requests', 'link' => 'project_requests.php', 'icon' => 'fas fa-paper-plane'],
                ],
                'sidebar_links' => ['project_requests.php'],
            ],
            'tasks_board' => [
                'key'           => 'tasks_board',
                'label'         => 'Task Board (Own Tasks)',
                'description'   => 'View & update assigned tasks',
                'group'         => 'operations',
                'icon'          => 'fas fa-clipboard-list',
                'default_roles' => ['super_admin', 'admin', 'manager', 'pm', 'hrm', 'sales', 'user'],
                'pages'         => ['tasks.php', 'task_details.php'],
                'sidebar'       => [
                    ['title' => 'Task Board', 'link' => 'tasks.php', 'icon' => 'fas fa-clipboard-list'],
                ],
                'sidebar_links' => ['tasks.php'],
            ],
            'tasks_manage' => [
                'key'           => 'tasks_manage',
                'label'         => 'Tasks Management & Reports',
                'description'   => 'Create, assign, complete tasks & view reports',
                'group'         => 'operations',
                'icon'          => 'fas fa-plus-circle',
                'default_roles' => ['super_admin', 'admin', 'manager', 'pm'],
                'pages'         => ['tasks.php', 'task_details.php', 'create_task.php', 'task_reports.php'],
                'sidebar'       => [
                    ['title' => 'Create New Task',          'link' => 'create_task.php',  'icon' => 'fas fa-plus-circle'],
                    ['title' => 'Task Performance Reports', 'link' => 'task_reports.php', 'icon' => 'fas fa-chart-pie'],
                ],
                'sidebar_links' => ['create_task.php', 'task_reports.php'],
            ],
            'task_types' => [
                'key'           => 'task_types',
                'label'         => 'Task Types Config',
                'description'   => 'Configure task categories & SLA types',
                'group'         => 'operations',
                'icon'          => 'fas fa-tags',
                'default_roles' => ['super_admin', 'admin'],
                'pages'         => ['task_types.php'],
                'sidebar'       => [
                    ['title' => 'Task Types', 'link' => 'task_types.php', 'icon' => 'fas fa-tags'],
                ],
                'sidebar_links' => ['task_types.php'],
            ],
            'services' => [
                'key'           => 'services',
                'label'         => 'Services Catalog',
                'description'   => 'View & manage agency services & packages',
                'group'         => 'operations',
                'icon'          => 'fas fa-concierge-bell',
                'default_roles' => ['super_admin', 'admin', 'manager', 'pm', 'sales'],
                'pages'         => ['manage_services.php', 'service_details.php', 'service_add.php', 'edit_service.php', 'delete_service.php', 'delete_package.php'],
                'sidebar'       => [
                    ['title' => 'Services Catalog', 'link' => 'manage_services.php', 'icon' => 'fas fa-concierge-bell'],
                ],
                'sidebar_links' => ['manage_services.php', 'service_add.php'],
            ],
            'resources' => [
                'key'           => 'resources',
                'label'         => 'Office Resources & Files',
                'description'   => 'Internal documents & shared asset library',
                'group'         => 'operations',
                'icon'          => 'fas fa-archive',
                'default_roles' => ['super_admin', 'admin'],
                'pages'         => ['manage_resources.php'],
                'sidebar'       => [
                    ['title' => 'Office Resources & Files', 'link' => 'manage_resources.php', 'icon' => 'fas fa-archive'],
                ],
                'sidebar_links' => ['manage_resources.php'],
            ],

            // ── Sales & CRM ──
            'sales_radar' => [
                'key'           => 'sales_radar',
                'label'         => 'Field Visits & Response Unit',
                'description'   => 'Log field visits, live response queue, follow-ups & reports',
                'group'         => 'sales',
                'icon'          => 'fas fa-satellite-dish',
                'default_roles' => ['super_admin', 'admin', 'manager', 'pm', 'sales'],
                'pages'         => ['sales_response_unit.php', 'sales_visits.php', 'sales_visits_api.php'],
                'sidebar'       => [
                    ['title' => 'Field Visits & Response', 'link' => 'sales_response_unit.php', 'icon' => 'fas fa-satellite-dish'],
                ],
                'sidebar_links' => ['sales_response_unit.php', 'sales_response_unit.php?log=1', 'sales_visits.php', 'sales_visits.php?log=1'],
            ],
            'clients' => [
                'key'           => 'clients',
                'label'         => 'Clients Database',
                'description'   => 'View, add & manage agency clients',
                'group'         => 'sales',
                'icon'          => 'fas fa-building',
                'default_roles' => ['super_admin'],
                'pages'         => ['manage_clients.php', 'clients.php'],
                'sidebar'       => [
                    ['title' => 'Clients Database', 'link' => 'manage_clients.php', 'icon' => 'fas fa-building'],
                ],
                'sidebar_links' => ['manage_clients.php', 'manage_clients.php?action=add'],
            ],
            'inquiries' => [
                'key'           => 'inquiries',
                'label'         => 'Client Inquiries & Questionnaires',
                'description'   => 'Website inquiries & onboarding questionnaires',
                'group'         => 'sales',
                'icon'          => 'fas fa-clipboard-check',
                'default_roles' => ['super_admin'],
                'pages'         => ['messages.php', 'contacts.php', 'client_questionnaires.php'],
                'sidebar'       => [
                    ['title' => 'Client Inquiries',      'link' => 'messages.php',              'icon' => 'fas fa-address-book'],
                    ['title' => 'Client Questionnaires', 'link' => 'client_questionnaires.php', 'icon' => 'fas fa-clipboard-check'],
                ],
                'sidebar_links' => ['messages.php', 'client_questionnaires.php'],
            ],
            'reviews' => [
                'key'           => 'reviews',
                'label'         => 'Client Reviews',
                'description'   => 'Moderate & publish client testimonials',
                'group'         => 'sales',
                'icon'          => 'fas fa-star',
                'default_roles' => ['super_admin', 'admin', 'pm', 'sales'],
                'pages'         => ['reviews.php', 'review_toggle.php'],
                'sidebar'       => [
                    ['title' => 'Client Reviews', 'link' => 'reviews.php', 'icon' => 'fas fa-star'],
                ],
                'sidebar_links' => ['reviews.php'],
            ],
            'package_onboardings' => [
                'key'           => 'package_onboardings',
                'label'         => 'Package Onboardings',
                'description'   => 'Manage startup & service package orders',
                'group'         => 'sales',
                'icon'          => 'fas fa-gift',
                'default_roles' => ['super_admin', 'admin', 'sales'],
                'pages'         => ['package_onboardings.php'],
                'sidebar'       => [
                    ['title' => 'Package Onboardings', 'link' => 'package_onboardings.php', 'icon' => 'fas fa-gift'],
                ],
                'sidebar_links' => ['package_onboardings.php'],
            ],

            // ── Finance & Procurement ──
            'quotations' => [
                'key'           => 'quotations',
                'label'         => 'Quotations',
                'description'   => 'Create, edit & send client quotations',
                'group'         => 'finance',
                'icon'          => 'fas fa-file-signature',
                'default_roles' => ['super_admin', 'admin', 'sales'],
                'pages'         => ['create_quotation.php', 'edit_quotation.php', 'quotation_details.php', 'generate_quotation_pdf.php'],
                'sidebar'       => [
                    ['title' => 'Create Quotation', 'link' => 'create_quotation.php', 'icon' => 'fas fa-file-signature'],
                ],
                'sidebar_links' => ['create_quotation.php'],
            ],
            'procurement' => [
                'key'           => 'procurement',
                'label'         => 'Print Procurement & Vendors',
                'description'   => 'Price calculator, vendors, POs & rate portal',
                'group'         => 'finance',
                'icon'          => 'fas fa-print',
                'default_roles' => ['super_admin', 'admin', 'manager', 'pm', 'sales'],
                'pages'         => ['price_calculator.php', 'print_procurement.php', 'print_vendors.php', 'print_orders.php', 'vendor_login.php', 'print_vendor_portal.php'],
                'sidebar'       => [
                    ['title' => 'Price Calculator',   'link' => 'price_calculator.php',  'icon' => 'fas fa-calculator'],
                    ['title' => 'Print Procurement',  'link' => 'print_procurement.php', 'icon' => 'fas fa-print'],
                    ['title' => 'Print Vendors',      'link' => 'print_vendors.php',     'icon' => 'fas fa-warehouse'],
                    ['title' => 'Print Orders (POs)', 'link' => 'print_orders.php',      'icon' => 'fas fa-boxes'],
                    ['title' => 'Vendor Rate Portal', 'link' => 'vendor_login.php',      'icon' => 'fas fa-sign-in-alt'],
                ],
                'sidebar_links' => ['price_calculator.php', 'print_procurement.php', 'print_vendors.php', 'print_orders.php', 'vendor_login.php'],
            ],

            // ── Academics & LMS ──
            'courses_lms' => [
                'key'           => 'courses_lms',
                'label'         => 'Courses & Lectures (LMS)',
                'description'   => 'Manage courses, enrollments & recorded lectures',
                'group'         => 'academics',
                'icon'          => 'fas fa-book-reader',
                'default_roles' => ['super_admin', 'admin', 'teacher'],
                'pages'         => ['manage_courses.php', 'admin_lectures.php'],
                'sidebar'       => [
                    ['title' => 'Manage Courses',    'link' => 'manage_courses.php', 'icon' => 'fas fa-book-reader'],
                    ['title' => 'Recorded Lectures', 'link' => 'admin_lectures.php', 'icon' => 'fas fa-video'],
                ],
                'sidebar_links' => ['manage_courses.php', 'admin_lectures.php'],
            ],

            // ── Media & Marketing ──
            'blogs' => [
                'key'           => 'blogs',
                'label'         => 'Company Blogs',
                'description'   => 'Write, edit & publish blog articles',
                'group'         => 'media',
                'icon'          => 'fas fa-newspaper',
                'default_roles' => ['super_admin', 'admin', 'manager'],
                'pages'         => ['manage_blogs.php', 'create_blog.php', 'edit_blog.php', 'blog_image_upload.php'],
                'sidebar'       => [
                    ['title' => 'Company Blogs', 'link' => 'manage_blogs.php', 'icon' => 'fas fa-newspaper'],
                    ['title' => 'Write Blog',    'link' => 'create_blog.php',  'icon' => 'fas fa-plus-circle'],
                ],
                'sidebar_links' => ['manage_blogs.php', 'create_blog.php'],
            ],
            'newsletter' => [
                'key'           => 'newsletter',
                'label'         => 'Newsletter & Campaigns',
                'description'   => 'Manage subscribers & email campaigns',
                'group'         => 'media',
                'icon'          => 'fas fa-bullhorn',
                'default_roles' => ['super_admin', 'admin', 'manager', 'sales'],
                'pages'         => ['newsletter.php', 'newsletter_api.php'],
                'sidebar'       => [
                    ['title' => 'Newsletter & Campaigns', 'link' => 'newsletter.php', 'icon' => 'fas fa-bullhorn'],
                ],
                'sidebar_links' => ['newsletter.php'],
            ],
            'correspondence' => [
                'key'           => 'correspondence',
                'label'         => 'Official Correspondence',
                'description'   => 'Generate & archive official company letters',
                'group'         => 'media',
                'icon'          => 'fas fa-envelope-open-text',
                'default_roles' => ['super_admin', 'admin', 'manager', 'pm', 'sales'],
                'pages'         => ['correspondence.php', 'generate_letter_pdf.php'],
                'sidebar'       => [
                    ['title' => 'Official Correspondence', 'link' => 'correspondence.php', 'icon' => 'fas fa-envelope-open-text'],
                ],
                'sidebar_links' => ['correspondence.php'],
            ],
        ];

        return $registry;
    }
}

// ══════════════════════════════════════════════════════════════════════════════
// 3. OVERRIDE PARSING, NORMALIZATION & RESOLUTION
// ══════════════════════════════════════════════════════════════════════════════

if (!function_exists('gfx_parse_module_overrides')) {
    /**
     * Parse raw JSON/array overrides into clean ['grant' => [...], 'revoke' => [...]] with valid keys only.
     */
    function gfx_parse_module_overrides($raw): array {
        $empty = ['grant' => [], 'revoke' => []];
        if (empty($raw)) {
            return $empty;
        }
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                return $empty;
            }
            $raw = $decoded;
        }
        if (!is_array($raw)) {
            return $empty;
        }

        $registry = gfx_module_registry();
        $grant  = [];
        $revoke = [];

        if (!empty($raw['grant']) && is_array($raw['grant'])) {
            foreach ($raw['grant'] as $k) {
                $k = trim((string)$k);
                if (isset($registry[$k])) {
                    $grant[$k] = $k;
                }
            }
        }
        if (!empty($raw['revoke']) && is_array($raw['revoke'])) {
            foreach ($raw['revoke'] as $k) {
                $k = trim((string)$k);
                if (isset($registry[$k]) && !isset($grant[$k])) {
                    $revoke[$k] = $k;
                }
            }
        }

        return [
            'grant'  => array_values($grant),
            'revoke' => array_values($revoke),
        ];
    }
}

if (!function_exists('gfx_role_default_modules')) {
    /**
     * Return list of module keys enabled by default for a given role.
     */
    function gfx_role_default_modules(?string $role): array {
        $r = function_exists('gfx_normalize_role') ? gfx_normalize_role($role) : strtolower(trim((string)$role));
        $registry = gfx_module_registry();
        if ($r === 'super_admin') {
            return array_keys($registry);
        }
        $defaults = [];
        foreach ($registry as $key => $mod) {
            if (in_array($r, $mod['default_roles'], true)) {
                $defaults[] = $key;
            }
        }
        return $defaults;
    }
}

if (!function_exists('gfx_compute_override_deltas')) {
    /**
     * Given a role and the full list of checked module keys submitted from the UI,
     * compute the minimal delta ['grant' => [...], 'revoke' => [...]] relative to role defaults.
     * Returns null when the selection matches role defaults exactly (or for super_admin / client / student).
     */
    function gfx_compute_override_deltas(?string $role, array $selected_keys): ?array {
        $r = function_exists('gfx_normalize_role') ? gfx_normalize_role($role) : strtolower(trim((string)$role));
        if (in_array($r, ['super_admin', 'student', 'client', 'client_sub'], true)) {
            return null;
        }

        $registry = gfx_module_registry();
        $clean_selected = [];
        foreach ($selected_keys as $k) {
            $k = trim((string)$k);
            if (isset($registry[$k])) {
                $clean_selected[$k] = $k;
            }
        }

        $defaults = array_flip(gfx_role_default_modules($r));
        $grant  = [];
        $revoke = [];

        foreach ($registry as $key => $_mod) {
            $is_default  = isset($defaults[$key]);
            $is_selected = isset($clean_selected[$key]);
            if ($is_selected && !$is_default) {
                $grant[] = $key;
            } elseif (!$is_selected && $is_default) {
                $revoke[] = $key;
            }
        }

        if (empty($grant) && empty($revoke)) {
            return null;
        }

        return ['grant' => $grant, 'revoke' => $revoke];
    }
}

// ══════════════════════════════════════════════════════════════════════════════
// 4. REQUEST-SCOPED AUTHENTICATED USER PERMISSION CONTEXT
// ══════════════════════════════════════════════════════════════════════════════

$GLOBALS['GFX_ACTIVE_USER_PERMS'] = $GLOBALS['GFX_ACTIVE_USER_PERMS'] ?? [
    'loaded'    => false,
    'user_id'   => 0,
    'role'      => '',
    'overrides' => ['grant' => [], 'revoke' => []],
];

if (!function_exists('gfx_set_current_user_permissions')) {
    function gfx_set_current_user_permissions(int $user_id, ?string $role, $raw_overrides = null): void {
        $r = function_exists('gfx_normalize_role') ? gfx_normalize_role($role) : strtolower(trim((string)$role));
        $GLOBALS['GFX_ACTIVE_USER_PERMS'] = [
            'loaded'    => true,
            'user_id'   => $user_id,
            'role'      => $r,
            'overrides' => ($r === 'super_admin')
                ? ['grant' => [], 'revoke' => []]
                : gfx_parse_module_overrides($raw_overrides),
        ];
    }
}

if (!function_exists('gfx_reset_current_user_permissions')) {
    function gfx_reset_current_user_permissions(): void {
        $GLOBALS['GFX_ACTIVE_USER_PERMS'] = [
            'loaded'    => false,
            'user_id'   => 0,
            'role'      => '',
            'overrides' => ['grant' => [], 'revoke' => []],
        ];
    }
}

if (!function_exists('gfx_get_current_user_overrides')) {
    /**
     * Returns parsed overrides for the currently authenticated user.
     * Lazy-loads from DB for standalone API scripts that do not include dashboard_header.php.
     */
    function gfx_get_current_user_overrides(?string $role_hint = null): array {
        $ctx = $GLOBALS['GFX_ACTIVE_USER_PERMS'] ?? null;
        $session_uid = intval($_SESSION['user_id'] ?? 0);

        if (is_array($ctx) && !empty($ctx['loaded'])) {
            // If a caller is testing a different role than the loaded user, don't bleed overrides
            if ($role_hint !== null) {
                $r_hint = function_exists('gfx_normalize_role') ? gfx_normalize_role($role_hint) : strtolower(trim((string)$role_hint));
                if ($r_hint !== '' && $ctx['role'] !== '' && $r_hint !== $ctx['role']) {
                    return ['grant' => [], 'revoke' => []];
                }
            }
            return $ctx['overrides'];
        }

        if ($session_uid > 0 && isset($GLOBALS['conn']) && ($GLOBALS['conn'] instanceof mysqli)) {
            static $has_col = null;
            $conn = $GLOBALS['conn'];
            if ($has_col === null) {
                $chk = @$conn->query("SHOW COLUMNS FROM `users` LIKE 'module_overrides'");
                $has_col = ($chk instanceof mysqli_result) && $chk->num_rows > 0;
            }
            if ($has_col) {
                $st = @$conn->prepare("SELECT role, module_overrides FROM `users` WHERE `user_id` = ? LIMIT 1");
                if ($st) {
                    $st->bind_param("i", $session_uid);
                    $st->execute();
                    $row = $st->get_result()->fetch_assoc();
                    $st->close();
                    if ($row) {
                        gfx_set_current_user_permissions($session_uid, $row['role'] ?? '', $row['module_overrides'] ?? null);
                        return gfx_get_current_user_overrides($role_hint);
                    }
                }
            } else {
                gfx_set_current_user_permissions($session_uid, (string)($_SESSION['role'] ?? ''), null);
            }
        }

        return ['grant' => [], 'revoke' => []];
    }
}

// ══════════════════════════════════════════════════════════════════════════════
// 5. EFFECTIVE MODULE & SCRIPT EVALUATION
// ══════════════════════════════════════════════════════════════════════════════

if (!function_exists('gfx_has_module_access')) {
    /**
     * Check whether a user (role + optional explicit overrides) has effective access to a module key.
     */
    function gfx_has_module_access(?string $role, string $module_key, ?array $overrides = null): bool {
        $r = function_exists('gfx_normalize_role') ? gfx_normalize_role($role) : strtolower(trim((string)$role));
        if ($r === 'super_admin') {
            return true;
        }
        $registry = gfx_module_registry();
        if (!isset($registry[$module_key])) {
            return false;
        }
        // Clients & students do not receive internal staff module overrides
        if (in_array($r, ['student', 'client', 'client_sub'], true)) {
            return false;
        }

        $ov = ($overrides !== null)
            ? gfx_parse_module_overrides($overrides)
            : gfx_get_current_user_overrides($r);

        if (in_array($module_key, $ov['grant'], true)) {
            return true;
        }
        if (in_array($module_key, $ov['revoke'], true)) {
            return false;
        }

        return in_array($r, $registry[$module_key]['default_roles'], true);
    }
}

if (!function_exists('gfx_effective_modules')) {
    /**
     * Return the list of effective module keys enabled for a given role + overrides.
     */
    function gfx_effective_modules(?string $role, $raw_overrides = null): array {
        $r = function_exists('gfx_normalize_role') ? gfx_normalize_role($role) : strtolower(trim((string)$role));
        $registry = gfx_module_registry();
        if ($r === 'super_admin') {
            return array_keys($registry);
        }
        if (in_array($r, ['student', 'client', 'client_sub'], true)) {
            return [];
        }
        $ov = gfx_parse_module_overrides($raw_overrides);
        $enabled = [];
        foreach ($registry as $key => $_mod) {
            if (gfx_has_module_access($r, $key, $ov)) {
                $enabled[] = $key;
            }
        }
        return $enabled;
    }
}

if (!function_exists('gfx_module_override_for_script')) {
    /**
     * Evaluate whether module overrides explicitly GRANT (true), REVOKE (false), or leave untouched (null)
     * a given admin script filename.
     * Classified scripts ALWAYS return false for non-super_admin.
     */
    function gfx_module_override_for_script(?string $role, string $script, ?array $overrides = null): ?bool {
        $r = function_exists('gfx_normalize_role') ? gfx_normalize_role($role) : strtolower(trim((string)$role));
        $script = basename($script);

        if ($r === 'super_admin') {
            return true;
        }
        if (in_array($script, gfx_classified_admin_scripts(), true)) {
            return false;
        }
        if (in_array($r, ['student', 'client', 'client_sub'], true)) {
            return null;
        }

        $ov = ($overrides !== null)
            ? gfx_parse_module_overrides($overrides)
            : gfx_get_current_user_overrides($r);

        if (empty($ov['grant']) && empty($ov['revoke'])) {
            return null;
        }

        $registry = gfx_module_registry();

        // Check grants first: if any granted module includes this script, allow it
        foreach ($ov['grant'] as $mod_key) {
            if (isset($registry[$mod_key]) && in_array($script, $registry[$mod_key]['pages'], true)) {
                return true;
            }
        }

        // Check revokes: if any revoked module owns this script, verify no OTHER still-active module also owns it
        $is_revoked = false;
        foreach ($ov['revoke'] as $mod_key) {
            if (isset($registry[$mod_key]) && in_array($script, $registry[$mod_key]['pages'], true)) {
                $is_revoked = true;
                break;
            }
        }
        if ($is_revoked) {
            // Check if another active module still grants this shared script (e.g., projects_view vs projects_manage)
            foreach ($registry as $mod_key => $mod) {
                if (in_array($script, $mod['pages'], true) && gfx_has_module_access($r, $mod_key, $ov)) {
                    return true;
                }
            }
            return false;
        }

        return null;
    }
}

// ══════════════════════════════════════════════════════════════════════════════
// 6. DYNAMIC SIDEBAR MENU BUILDER (PRESERVES ROLE DEFAULTS 100%)
// ══════════════════════════════════════════════════════════════════════════════

if (!function_exists('gfx_build_sidebar_menus')) {
    /**
     * Apply per-user module overrides on top of a role's base sidebar menu array.
     * - If overrides are empty (or role is super_admin/client/student), returns $base_menus untouched.
     * - Revoked modules have their links stripped cleanly; empty groups are dropped.
     * - Granted modules are inserted into their matching departmental group (deduplicated by link).
     */
    function gfx_build_sidebar_menus(?string $role, array $base_menus, $raw_overrides = null): array {
        $r = function_exists('gfx_normalize_role') ? gfx_normalize_role($role) : strtolower(trim((string)$role));
        if ($r === 'super_admin' || in_array($r, ['student', 'client', 'client_sub'], true)) {
            return $base_menus;
        }

        $ov = ($raw_overrides !== null)
            ? gfx_parse_module_overrides($raw_overrides)
            : gfx_get_current_user_overrides($r);

        if (empty($ov['grant']) && empty($ov['revoke'])) {
            return $base_menus;
        }

        $registry = gfx_module_registry();
        $groups   = gfx_module_groups();

        // 1. Collect links to remove for revoked modules (unless kept alive by another active module)
        $links_to_remove = [];
        foreach ($ov['revoke'] as $mod_key) {
            if (!isset($registry[$mod_key])) continue;
            foreach ($registry[$mod_key]['sidebar_links'] ?? [] as $lnk) {
                $kept_by_other = false;
                foreach ($registry as $other_key => $other_mod) {
                    if ($other_key === $mod_key) continue;
                    $other_links = $other_mod['sidebar_links'] ?? [];
                    foreach ($other_mod['sidebar'] ?? [] as $si) {
                        $other_links[] = $si['link'];
                    }
                    if (in_array($lnk, $other_links, true) && gfx_has_module_access($r, $other_key, $ov)) {
                        $kept_by_other = true;
                        break;
                    }
                }
                if (!$kept_by_other) {
                    $links_to_remove[$lnk] = true;
                }
            }
        }

        // Filter out revoked links from existing menus
        $menus = [];
        $existing_links = [];
        foreach ($base_menus as $group) {
            if (!empty($group['submenus'])) {
                $filtered_subs = [];
                foreach ($group['submenus'] as $sub) {
                    $lnk = $sub['link'] ?? '';
                    if (!isset($links_to_remove[$lnk])) {
                        $filtered_subs[] = $sub;
                        $existing_links[$lnk] = true;
                    }
                }
                if (!empty($filtered_subs)) {
                    $group['submenus'] = $filtered_subs;
                    $menus[] = $group;
                }
            } else {
                $lnk = $group['link'] ?? '';
                if (!isset($links_to_remove[$lnk])) {
                    $menus[] = $group;
                    $existing_links[$lnk] = true;
                }
            }
        }

        // 2. Append granted module links into matching groups
        // Map module group keys to candidate existing group title prefixes so items land naturally
        $group_title_aliases = [
            'workspace'  => ['Executive & Dashboard', 'Dashboard & Self-Service', 'Self Service', 'Workspace', 'Executive & Workspace'],
            'hrm'        => ['Human Resources (HRM)'],
            'operations' => ['Projects & Operations', 'Projects & Tasks'],
            'sales'      => ['Sales & CRM'],
            'finance'    => ['Finance & Procurement', 'Quotations & Finance', 'Procurement & Vendors'],
            'academics'  => ['Academics & LMS', 'Dashboard & LMS'],
            'media'      => ['Media & Marketing'],
        ];

        $new_groups = [];
        foreach ($ov['grant'] as $mod_key) {
            if (!isset($registry[$mod_key])) continue;
            $mod = $registry[$mod_key];
            $grp_key = $mod['group'] ?? 'workspace';
            $items_to_add = [];

            foreach ($mod['sidebar'] ?? [] as $item) {
                $lnk = $item['link'] ?? '';
                if ($lnk !== '' && !isset($existing_links[$lnk])) {
                    $items_to_add[] = $item;
                    $existing_links[$lnk] = true;
                }
            }
            if (empty($items_to_add)) {
                continue;
            }

            // Try to find an existing group in $menus matching this module's group
            $aliases = $group_title_aliases[$grp_key] ?? [];
            $placed  = false;
            foreach ($menus as $idx => $existing_grp) {
                if (!empty($existing_grp['submenus']) && in_array($existing_grp['title'] ?? '', $aliases, true)) {
                    foreach ($items_to_add as $it) {
                        $menus[$idx]['submenus'][] = $it;
                    }
                    $placed = true;
                    break;
                }
            }

            if (!$placed) {
                if (!isset($new_groups[$grp_key])) {
                    $gmeta = $groups[$grp_key] ?? ['title' => 'Additional Access', 'icon' => 'fas fa-layer-group'];
                    $new_groups[$grp_key] = [
                        'title'    => $gmeta['title'],
                        'link'     => '#',
                        'icon'     => $gmeta['icon'],
                        'submenus' => [],
                    ];
                }
                foreach ($items_to_add as $it) {
                    $new_groups[$grp_key]['submenus'][] = $it;
                }
            }
        }

        // Insert any newly created groups right before "Account & Settings"
        if (!empty($new_groups)) {
            $insert_at = count($menus);
            foreach ($menus as $idx => $grp) {
                if (stripos($grp['title'] ?? '', 'Account') !== false || stripos($grp['title'] ?? '', 'Settings') !== false) {
                    $insert_at = $idx;
                    break;
                }
            }
            array_splice($menus, $insert_at, 0, array_values($new_groups));
        }

        return $menus;
    }
}

// ══════════════════════════════════════════════════════════════════════════════
// 7. AUTO-SCHEMA HELPER
// ══════════════════════════════════════════════════════════════════════════════

if (!function_exists('gfx_ensure_module_overrides_column')) {
    function gfx_ensure_module_overrides_column($conn): bool {
        if (!$conn || !($conn instanceof mysqli)) {
            return false;
        }
        static $checked = false;
        if ($checked) {
            return true;
        }
        $chk = @$conn->query("SHOW COLUMNS FROM `users` LIKE 'module_overrides'");
        if ($chk instanceof mysqli_result && $chk->num_rows > 0) {
            $checked = true;
            return true;
        }
        $ok = (bool)@$conn->query("ALTER TABLE `users` ADD COLUMN `module_overrides` LONGTEXT NULL DEFAULT NULL");
        if ($ok) {
            $checked = true;
        }
        return $ok;
    }
}
