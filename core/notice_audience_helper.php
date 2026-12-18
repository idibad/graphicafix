<?php
/**
 * core/notice_audience_helper.php
 * Centralized schema auto-patching, audience resolution, visibility filtering,
 * and badge formatting for selectable Notice audiences.
 */

if (!function_exists('gfx_ensure_notices_audience_schema')) {
    function gfx_ensure_notices_audience_schema(?mysqli $conn): void {
        static $checked = false;
        if ($checked || !$conn) {
            return;
        }
        $checked = true;

        $res = @$conn->query("SHOW COLUMNS FROM notices");
        if (!$res) {
            return;
        }
        $cols = [];
        while ($row = $res->fetch_assoc()) {
            $cols[] = $row['Field'];
        }

        if (!in_array('created_by', $cols, true)) {
            @$conn->query("ALTER TABLE notices ADD COLUMN created_by VARCHAR(100) DEFAULT 'Admin'");
        }
        if (!in_array('audience_type', $cols, true)) {
            @$conn->query("ALTER TABLE notices ADD COLUMN audience_type VARCHAR(20) NOT NULL DEFAULT 'all'");
        }
        if (!in_array('audience_roles', $cols, true)) {
            @$conn->query("ALTER TABLE notices ADD COLUMN audience_roles TEXT DEFAULT NULL");
        }
        if (!in_array('audience_users', $cols, true)) {
            @$conn->query("ALTER TABLE notices ADD COLUMN audience_users TEXT DEFAULT NULL");
        }
    }
}

if (!function_exists('gfx_notice_role_options')) {
    /**
     * Selectable role groups for Notice audience targeting.
     */
    function gfx_notice_role_options(): array {
        return [
            'super_admin' => ['label' => 'Super Admins',          'short' => 'Super Admins', 'icon' => 'fa-crown'],
            'admin'       => ['label' => 'Admin Officers',        'short' => 'Admins',       'icon' => 'fa-user-shield'],
            'manager'     => ['label' => 'Managers',              'short' => 'Managers',     'icon' => 'fa-user-tie'],
            'pm'          => ['label' => 'Project Managers',      'short' => 'PMs',          'icon' => 'fa-project-diagram'],
            'hrm'         => ['label' => 'HR Management',         'short' => 'HR',           'icon' => 'fa-briefcase'],
            'sales'       => ['label' => 'Sales Team',            'short' => 'Sales',        'icon' => 'fa-handshake'],
            'user'        => ['label' => 'Staff / Employees',     'short' => 'Staff',        'icon' => 'fa-users'],
            'teacher'     => ['label' => 'Teachers / Instructors','short' => 'Teachers',     'icon' => 'fa-chalkboard-teacher'],
            'student'     => ['label' => 'Students',              'short' => 'Students',     'icon' => 'fa-user-graduate'],
            'client'      => ['label' => 'Clients',               'short' => 'Clients',      'icon' => 'fa-building'],
        ];
    }
}

if (!function_exists('gfx_notice_normalize_role')) {
    function gfx_notice_normalize_role(?string $role): string {
        $r = strtolower(trim((string)($role ?? '')));
        if ($r === 'superadmin') return 'super_admin';
        if ($r === 'client_sub') return 'client';
        return $r;
    }
}

if (!function_exists('gfx_normalize_notice_audience')) {
    /**
     * Sanitizes raw audience inputs from POST/API into clean DB-ready structures.
     */
    function gfx_normalize_notice_audience($audience_type, $audience_roles = [], $audience_users = []): array {
        $type = strtolower(trim((string)$audience_type));
        if (!in_array($type, ['all', 'roles', 'users'], true)) {
            $type = 'all';
        }

        $valid_roles = array_keys(gfx_notice_role_options());
        $clean_roles = [];
        if (is_string($audience_roles) && $audience_roles !== '') {
            $decoded = json_decode($audience_roles, true);
            $audience_roles = is_array($decoded) ? $decoded : explode(',', $audience_roles);
        }
        if (is_array($audience_roles)) {
            foreach ($audience_roles as $r) {
                $nr = gfx_notice_normalize_role((string)$r);
                if (in_array($nr, $valid_roles, true) && !in_array($nr, $clean_roles, true)) {
                    $clean_roles[] = $nr;
                }
            }
        }

        $clean_users = [];
        if (is_string($audience_users) && $audience_users !== '') {
            $decoded = json_decode($audience_users, true);
            $audience_users = is_array($decoded) ? $decoded : explode(',', $audience_users);
        }
        if (is_array($audience_users)) {
            foreach ($audience_users as $uid) {
                $id = intval($uid);
                if ($id > 0 && !in_array($id, $clean_users, true)) {
                    $clean_users[] = $id;
                }
            }
        }

        return [
            'audience_type'       => $type,
            'audience_roles'      => $type === 'roles' ? $clean_roles : [],
            'audience_users'      => $type === 'users' ? $clean_users : [],
            'audience_roles_json' => ($type === 'roles' && !empty($clean_roles)) ? json_encode(array_values($clean_roles)) : null,
            'audience_users_json' => ($type === 'users' && !empty($clean_users)) ? json_encode(array_values($clean_users)) : null,
        ];
    }
}

if (!function_exists('gfx_decode_notice_audience')) {
    /**
     * Decodes audience fields from a notices DB row.
     */
    function gfx_decode_notice_audience(array $notice): array {
        $type = strtolower(trim((string)($notice['audience_type'] ?? 'all')));
        if (!in_array($type, ['all', 'roles', 'users'], true)) {
            $type = 'all';
        }

        $roles = [];
        if (!empty($notice['audience_roles'])) {
            $decoded = json_decode((string)$notice['audience_roles'], true);
            if (is_array($decoded)) {
                foreach ($decoded as $r) {
                    $nr = gfx_notice_normalize_role((string)$r);
                    if ($nr !== '' && !in_array($nr, $roles, true)) {
                        $roles[] = $nr;
                    }
                }
            }
        }

        $users = [];
        if (!empty($notice['audience_users'])) {
            $decoded = json_decode((string)$notice['audience_users'], true);
            if (is_array($decoded)) {
                foreach ($decoded as $uid) {
                    $id = intval($uid);
                    if ($id > 0 && !in_array($id, $users, true)) {
                        $users[] = $id;
                    }
                }
            }
        }

        if ($type === 'roles' && empty($roles)) {
            $type = 'all';
        } elseif ($type === 'users' && empty($users)) {
            $type = 'all';
        }

        return [
            'type'  => $type,
            'roles' => $roles,
            'users' => $users,
        ];
    }
}

if (!function_exists('gfx_notice_visible_to_user')) {
    /**
     * Determines whether a notice row should be visible to a given user_id and role.
     *
     * @param array   $notice
     * @param int     $user_id
     * @param ?string $role
     * @param bool    $managers_see_all When true, users who can manage notices see all notices.
     */
    function gfx_notice_visible_to_user(array $notice, int $user_id, ?string $role, bool $managers_see_all = true): bool {
        if ($managers_see_all && function_exists('gfx_can_manage_notices') && gfx_can_manage_notices($role)) {
            return true;
        }

        $aud = gfx_decode_notice_audience($notice);
        if ($aud['type'] === 'all') {
            return true;
        }
        if ($aud['type'] === 'roles') {
            $norm = gfx_notice_normalize_role($role);
            return in_array($norm, $aud['roles'], true);
        }
        if ($aud['type'] === 'users') {
            return $user_id > 0 && in_array($user_id, $aud['users'], true);
        }
        return true;
    }
}

if (!function_exists('gfx_filter_notices_for_user')) {
    function gfx_filter_notices_for_user(array $notices, int $user_id, ?string $role, bool $managers_see_all = true): array {
        $filtered = [];
        foreach ($notices as $n) {
            if (gfx_notice_visible_to_user($n, $user_id, $role, $managers_see_all)) {
                $filtered[] = $n;
            }
        }
        return $filtered;
    }
}

if (!function_exists('gfx_resolve_notice_recipients')) {
    /**
     * Resolves active user records matching the notice audience for email, push, and in-app notifications.
     *
     * @return array<int, array{user_id:int, name:string, email:string, role:string}>
     */
    function gfx_resolve_notice_recipients(mysqli $conn, string $audience_type = 'all', array $audience_roles = [], array $audience_users = []): array {
        $type = strtolower(trim($audience_type));
        $recipients = [];

        if ($type === 'users' && !empty($audience_users)) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $audience_users), fn($v) => $v > 0)));
            if (empty($ids)) return [];
            $in = implode(',', $ids);
            $res = @$conn->query("
                SELECT user_id, name, email, role
                FROM users
                WHERE user_id IN ($in)
                  AND (status = 'active' OR status IS NULL OR status = '')
            ");
        } elseif ($type === 'roles' && !empty($audience_roles)) {
            $expanded = [];
            foreach ($audience_roles as $r) {
                $nr = gfx_notice_normalize_role((string)$r);
                if ($nr === 'super_admin') {
                    $expanded[] = 'super_admin';
                    $expanded[] = 'superadmin';
                } elseif ($nr === 'client') {
                    $expanded[] = 'client';
                    $expanded[] = 'client_sub';
                } elseif ($nr !== '') {
                    $expanded[] = $nr;
                }
            }
            $expanded = array_values(array_unique($expanded));
            if (empty($expanded)) return [];
            $escaped = array_map(fn($r) => "'" . $conn->real_escape_string($r) . "'", $expanded);
            $in = implode(',', $escaped);
            $res = @$conn->query("
                SELECT user_id, name, email, role
                FROM users
                WHERE LOWER(TRIM(role)) IN ($in)
                  AND (status = 'active' OR status IS NULL OR status = '')
            ");
        } else {
            // Default: All active internal staff
            $res = @$conn->query("
                SELECT user_id, name, email, role
                FROM users
                WHERE (status = 'active' OR status IS NULL OR status = '')
                  AND LOWER(TRIM(role)) IN ('super_admin', 'superadmin', 'admin', 'manager', 'pm', 'hrm', 'sales', 'user', 'teacher')
            ");
        }

        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $uid = intval($row['user_id']);
                if ($uid <= 0) continue;
                $recipients[$uid] = [
                    'user_id' => $uid,
                    'name'    => trim((string)($row['name'] ?? 'Team Member')),
                    'email'   => trim((string)($row['email'] ?? '')),
                    'role'    => trim((string)($row['role'] ?? '')),
                ];
            }
        }

        return array_values($recipients);
    }
}

if (!function_exists('gfx_format_notice_audience_badge')) {
    /**
     * Returns UI badge metadata (label, tooltip, icon, colors) for displaying a notice's audience.
     */
    function gfx_format_notice_audience_badge(array $notice, array $user_name_map = []): array {
        $aud = gfx_decode_notice_audience($notice);
        $role_opts = gfx_notice_role_options();

        if ($aud['type'] === 'roles' && !empty($aud['roles'])) {
            $names = [];
            $shorts = [];
            foreach ($aud['roles'] as $rk) {
                $names[]  = $role_opts[$rk]['label'] ?? ucfirst($rk);
                $shorts[] = $role_opts[$rk]['short'] ?? ucfirst($rk);
            }
            $count = count($names);
            $shortText = $count <= 2
                ? implode(', ', $shorts)
                : ($shorts[0] . ', ' . $shorts[1] . ' +' . ($count - 2));
            return [
                'type'    => 'roles',
                'label'   => implode(', ', $names),
                'short'   => $shortText,
                'tooltip' => 'Roles: ' . implode(', ', $names),
                'icon'    => 'fa-user-tag',
                'bg'      => '#eff6ff',
                'color'   => '#1d4ed8',
                'border'  => '#bfdbfe',
            ];
        }

        if ($aud['type'] === 'users' && !empty($aud['users'])) {
            $names = [];
            foreach ($aud['users'] as $uid) {
                $names[] = $user_name_map[$uid] ?? ('User #' . $uid);
            }
            $count = count($names);
            $shortText = $count === 1
                ? $names[0]
                : ($count === 2 ? ($names[0] . ', ' . $names[1]) : ($names[0] . ' +' . ($count - 1) . ' more'));
            return [
                'type'    => 'users',
                'label'   => implode(', ', $names),
                'short'   => $shortText,
                'tooltip' => 'Specific People: ' . implode(', ', $names),
                'icon'    => 'fa-user-check',
                'bg'      => '#f5f3ff',
                'color'   => '#6d28d9',
                'border'  => '#ddd6fe',
            ];
        }

        return [
            'type'    => 'all',
            'label'   => 'All Staff & Team',
            'short'   => 'All Staff',
            'tooltip' => 'Visible to all staff and team members',
            'icon'    => 'fa-globe',
            'bg'      => '#ecfdf5',
            'color'   => '#047857',
            'border'  => '#a7f3d0',
        ];
    }
}
