<?php
/**
 * core/chat/ChatService.php
 * Core domain service for Graphicafix Real-Time Team Chat.
 * Handles RBAC, channels/DMs/groups, messages, attachments, reactions,
 * @mentions, presence, typing indicators, search, and Graphicafix entity linking.
 */

require_once __DIR__ . '/../chat_schema.php';
require_once __DIR__ . '/ChatBroadcaster.php';
require_once __DIR__ . '/ChatImageOptimizer.php';

class ChatService {
    public const MAX_ATTACHMENT_BYTES = 25 * 1024 * 1024; // 25 MB per file
    public const MAX_FILES_PER_MESSAGE = 5;
    public const MAX_MESSAGE_LENGTH = 5000;
    public const ATTACHMENT_DIR = __DIR__ . '/../../uploads/chat';
    public const THUMB_CACHE_DIR = __DIR__ . '/../../uploads/chat/thumbs';
    public const ONLINE_TTL_SECONDS = 90;
    public const AWAY_TTL_SECONDS = 300;

    /**
     * Inline-safe raster image MIME types (rendered in <img> / lightbox).
     * SVG is intentionally excluded so it can never execute scripts in-origin.
     */
    public const INLINE_IMAGE_MIMES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/bmp',
        'image/x-ms-bmp',
        'image/avif',
    ];

    /**
     * Explicitly blocked dangerous extensions (never permitted under any MIME).
     */
    public const BLOCKED_EXTENSIONS = [
        'php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps',
        'exe', 'msi', 'msp', 'bat', 'cmd', 'com', 'scr', 'dll', 'so', 'dylib',
        'sh', 'bash', 'zsh', 'csh', 'ksh', 'ps1', 'psm1', 'vbs', 'vbe', 'wsf', 'wsh',
        'js', 'mjs', 'cjs', 'jsx', 'ts', 'tsx', 'jar', 'war', 'ear', 'class',
        'html', 'htm', 'xhtml', 'shtml', 'hta', 'mht', 'mhtml', 'svgz',
        'jsp', 'jspx', 'asp', 'aspx', 'ascx', 'ashx', 'cgi', 'pl', 'py', 'rb',
        'app', 'dmg', 'pkg', 'deb', 'rpm', 'apk', 'ipa', 'lnk', 'reg', 'inf', 'swf',
        'htaccess', 'htpasswd', 'ini', 'env',
    ];

    /**
     * Explicitly blocked finfo-detected executable/script MIME types.
     */
    public const BLOCKED_MIMES = [
        'text/x-php',
        'application/x-php',
        'application/x-httpd-php',
        'application/x-httpd-php-source',
        'text/html',
        'application/xhtml+xml',
        'text/javascript',
        'application/javascript',
        'application/x-javascript',
        'application/x-executable',
        'application/x-dosexec',
        'application/x-msdownload',
        'application/x-msdos-program',
        'application/x-sharedlib',
        'application/x-mach-binary',
        'application/x-elf',
        'application/x-sh',
        'application/x-shellscript',
        'text/x-shellscript',
        'application/x-csh',
        'application/x-perl',
        'text/x-python',
        'application/java-archive',
        'application/x-shockwave-flash',
    ];

    /**
     * Strict extension allowlist mapped to canonical MIME and accepted finfo MIMEs.
     * Covers images, creative design files, video/audio, documents, archives, and fonts.
     */
    public const ALLOWED_EXTENSIONS = [
        // Raster images (inline-safe)
        'jpg'  => ['mime' => 'image/jpeg', 'accept' => ['image/jpeg', 'image/pjpeg']],
        'jpeg' => ['mime' => 'image/jpeg', 'accept' => ['image/jpeg', 'image/pjpeg']],
        'png'  => ['mime' => 'image/png',  'accept' => ['image/png']],
        'gif'  => ['mime' => 'image/gif',  'accept' => ['image/gif']],
        'webp' => ['mime' => 'image/webp', 'accept' => ['image/webp']],
        'bmp'  => ['mime' => 'image/bmp',  'accept' => ['image/bmp', 'image/x-ms-bmp']],
        'avif' => ['mime' => 'image/avif', 'accept' => ['image/avif', 'application/octet-stream']],
        // Download-only images
        'heic' => ['mime' => 'image/heic', 'accept' => ['image/heic', 'image/heif', 'application/octet-stream']],
        'heif' => ['mime' => 'image/heif', 'accept' => ['image/heif', 'image/heic', 'application/octet-stream']],
        'tif'  => ['mime' => 'image/tiff', 'accept' => ['image/tiff']],
        'tiff' => ['mime' => 'image/tiff', 'accept' => ['image/tiff']],
        'ico'  => ['mime' => 'image/x-icon', 'accept' => ['image/x-icon', 'image/vnd.microsoft.icon', 'image/ico']],

        // Design & Creative Agency Files (ALWAYS served as Content-Disposition: attachment)
        'svg'      => ['mime' => 'image/svg+xml', 'accept' => ['image/svg+xml', 'image/svg', 'text/xml', 'application/xml', 'text/plain']],
        'psd'      => ['mime' => 'image/vnd.adobe.photoshop', 'accept' => ['image/vnd.adobe.photoshop', 'application/octet-stream', 'application/x-photoshop']],
        'ai'       => ['mime' => 'application/postscript', 'accept' => ['application/pdf', 'application/postscript', 'application/illustrator', 'application/octet-stream']],
        'eps'      => ['mime' => 'application/postscript', 'accept' => ['application/postscript', 'image/x-eps', 'application/eps', 'application/octet-stream', 'text/plain']],
        'cdr'      => ['mime' => 'application/vnd.corel-draw', 'accept' => ['application/vnd.corel-draw', 'application/cdr', 'application/zip', 'application/octet-stream']],
        'indd'     => ['mime' => 'application/x-indesign', 'accept' => ['application/x-indesign', 'application/octet-stream']],
        'fig'      => ['mime' => 'application/octet-stream', 'accept' => ['application/zip', 'application/octet-stream']],
        'xd'       => ['mime' => 'application/octet-stream', 'accept' => ['application/zip', 'application/octet-stream']],
        'sketch'   => ['mime' => 'application/octet-stream', 'accept' => ['application/zip', 'application/octet-stream']],
        'aep'      => ['mime' => 'application/octet-stream', 'accept' => ['application/octet-stream']],
        'prproj'   => ['mime' => 'application/octet-stream', 'accept' => ['application/gzip', 'application/x-gzip', 'application/xml', 'text/xml', 'application/octet-stream']],
        'afdesign' => ['mime' => 'application/octet-stream', 'accept' => ['application/octet-stream']],
        'afphoto'  => ['mime' => 'application/octet-stream', 'accept' => ['application/octet-stream']],

        // Documents & Office
        'pdf'  => ['mime' => 'application/pdf', 'accept' => ['application/pdf']],
        'doc'  => ['mime' => 'application/msword', 'accept' => ['application/msword', 'application/CDFV2', 'application/octet-stream']],
        'docx' => ['mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'accept' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream']],
        'xls'  => ['mime' => 'application/vnd.ms-excel', 'accept' => ['application/vnd.ms-excel', 'application/CDFV2', 'application/octet-stream']],
        'xlsx' => ['mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'accept' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream']],
        'ppt'  => ['mime' => 'application/vnd.ms-powerpoint', 'accept' => ['application/vnd.ms-powerpoint', 'application/CDFV2', 'application/octet-stream']],
        'pptx' => ['mime' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'accept' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream']],
        'odt'  => ['mime' => 'application/vnd.oasis.opendocument.text', 'accept' => ['application/vnd.oasis.opendocument.text', 'application/zip']],
        'ods'  => ['mime' => 'application/vnd.oasis.opendocument.spreadsheet', 'accept' => ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip']],
        'odp'  => ['mime' => 'application/vnd.oasis.opendocument.presentation', 'accept' => ['application/vnd.oasis.opendocument.presentation', 'application/zip']],
        'rtf'  => ['mime' => 'application/rtf', 'accept' => ['text/rtf', 'application/rtf', 'text/plain']],
        'txt'  => ['mime' => 'text/plain', 'accept' => ['text/plain', 'inode/x-empty']],
        'csv'  => ['mime' => 'text/csv', 'accept' => ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel']],
        'md'   => ['mime' => 'text/markdown', 'accept' => ['text/markdown', 'text/plain', 'text/x-markdown']],
        'json' => ['mime' => 'application/json', 'accept' => ['application/json', 'text/plain', 'text/json']],
        'xml'  => ['mime' => 'application/xml', 'accept' => ['application/xml', 'text/xml', 'text/plain']],

        // Video & Audio
        'mp4'  => ['mime' => 'video/mp4', 'accept' => ['video/mp4', 'application/mp4', 'video/x-m4v']],
        'webm' => ['mime' => 'video/webm', 'accept' => ['video/webm', 'audio/webm']],
        'mov'  => ['mime' => 'video/quicktime', 'accept' => ['video/quicktime', 'video/mp4']],
        'm4v'  => ['mime' => 'video/x-m4v', 'accept' => ['video/x-m4v', 'video/mp4']],
        'mp3'  => ['mime' => 'audio/mpeg', 'accept' => ['audio/mpeg', 'audio/mp3', 'application/octet-stream']],
        'wav'  => ['mime' => 'audio/wav', 'accept' => ['audio/wav', 'audio/x-wav', 'audio/vnd.wave']],
        'ogg'  => ['mime' => 'audio/ogg', 'accept' => ['audio/ogg', 'application/ogg', 'video/ogg']],
        'm4a'  => ['mime' => 'audio/mp4', 'accept' => ['audio/mp4', 'audio/x-m4a', 'video/mp4']],
        'aac'  => ['mime' => 'audio/aac', 'accept' => ['audio/aac', 'audio/x-aac', 'audio/x-hx-aac-adts', 'application/octet-stream']],
        'flac' => ['mime' => 'audio/flac', 'accept' => ['audio/flac', 'audio/x-flac']],

        // Archives (download-only)
        'zip' => ['mime' => 'application/zip', 'accept' => ['application/zip', 'application/x-zip-compressed', 'multipart/x-zip']],
        'rar' => ['mime' => 'application/vnd.rar', 'accept' => ['application/vnd.rar', 'application/x-rar', 'application/x-rar-compressed', 'application/octet-stream']],
        '7z'  => ['mime' => 'application/x-7z-compressed', 'accept' => ['application/x-7z-compressed', 'application/octet-stream']],
        'tar' => ['mime' => 'application/x-tar', 'accept' => ['application/x-tar', 'application/octet-stream']],
        'gz'  => ['mime' => 'application/gzip', 'accept' => ['application/gzip', 'application/x-gzip']],

        // Fonts (download-only)
        'ttf'   => ['mime' => 'font/ttf', 'accept' => ['font/ttf', 'font/sfnt', 'application/x-font-ttf', 'application/font-sfnt', 'application/octet-stream']],
        'otf'   => ['mime' => 'font/otf', 'accept' => ['font/otf', 'font/sfnt', 'application/vnd.ms-opentype', 'application/x-font-otf', 'application/octet-stream']],
        'woff'  => ['mime' => 'font/woff', 'accept' => ['font/woff', 'application/font-woff', 'application/octet-stream']],
        'woff2' => ['mime' => 'font/woff2', 'accept' => ['font/woff2', 'application/font-woff2', 'application/octet-stream']],
    ];

    /**
     * Validates a single uploaded file against extension allowlist, executable blocklist,
     * magic-byte MIME detection, binary signature checks, and SVG script sanitization.
     */
    public static function validateChatUpload(array $file, $finfo = null): array {
        $origName = basename(str_replace('\\', '/', (string)($file['name'] ?? 'file')));
        $origName = preg_replace('/[\x00-\x1F\x7F]/u', '', $origName);
        $origName = mb_substr(trim((string)$origName), 0, 200);
        if ($origName === '') {
            $origName = 'attachment';
        }

        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if ($ext === '' || in_array($ext, self::BLOCKED_EXTENSIONS, true) || !isset(self::ALLOWED_EXTENSIONS[$ext])) {
            return ['ok' => false, 'message' => "File type (.{$ext}) is not permitted for security reasons."];
        }

        // Guard against double-extension traps like payload.php.jpg -> check embedded server-script tokens
        $parts = explode('.', strtolower($origName));
        if (count($parts) > 2) {
            array_pop($parts); // remove final validated ext
            $serverDanger = ['php', 'phtml', 'phar', 'php5', 'exe', 'bat', 'cmd', 'sh', 'ps1', 'vbs', 'hta', 'jsp', 'asp', 'aspx'];
            foreach ($parts as $seg) {
                if (in_array($seg, $serverDanger, true)) {
                    return ['ok' => false, 'message' => 'Suspicious multi-extension filename blocked.'];
                }
            }
        }

        $tmpPath = (string)($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_file($tmpPath)) {
            return ['ok' => false, 'message' => 'Uploaded file could not be read.'];
        }

        $detectedMime = ($finfo) ? strtolower(trim((string)finfo_file($finfo, $tmpPath))) : 'application/octet-stream';
        if (in_array($detectedMime, self::BLOCKED_MIMES, true)) {
            return ['ok' => false, 'message' => "Executable or script content ({$detectedMime}) is blocked."];
        }

        $rule = self::ALLOWED_EXTENSIONS[$ext];
        if (!in_array($detectedMime, $rule['accept'], true)) {
            return ['ok' => false, 'message' => "File content ({$detectedMime}) does not match the .{$ext} extension."];
        }

        // Inspect header bytes for disguised executables / PHP scripts
        $head = @file_get_contents($tmpPath, false, null, 0, 4096);
        if (is_string($head) && $head !== '') {
            // Block Windows PE (MZ), Linux ELF (\x7fELF), Mach-O binaries
            if (str_starts_with($head, "\x7fELF") || (str_starts_with($head, 'MZ') && !in_array($ext, ['txt', 'csv', 'md'], true))) {
                return ['ok' => false, 'message' => 'Executable binary content is not permitted.'];
            }
            // Block PHP tags in text/vector/xml uploads
            if (in_array($ext, ['svg', 'txt', 'csv', 'md', 'json', 'xml', 'rtf', 'eps'], true)) {
                if (preg_match('/<\?(?:php|=)/i', $head)) {
                    return ['ok' => false, 'message' => 'Embedded script tags are not permitted in uploaded files.'];
                }
            }
        }

        // Extra hardening for SVG: block scripts, foreignObject, and inline event handlers
        if ($ext === 'svg') {
            $svgRaw = @file_get_contents($tmpPath, false, null, 0, 2 * 1024 * 1024);
            if (!is_string($svgRaw) || stripos($svgRaw, '<svg') === false) {
                return ['ok' => false, 'message' => 'Invalid SVG file.'];
            }
            if (preg_match('/<\s*(?:script|foreignObject|iframe|object|embed)\b|javascript\s*:|\bon[a-z]+\s*=/i', $svgRaw)) {
                return ['ok' => false, 'message' => 'SVG contains active scripts or event handlers and was blocked for security.'];
            }
        }

        $canonicalMime = $rule['mime'];
        $isInlineImage = in_array($canonicalMime, self::INLINE_IMAGE_MIMES, true) ? 1 : 0;

        // Extra check for raster images: verify via getimagesize when supported
        if ($isInlineImage && in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true)) {
            if (@getimagesize($tmpPath) === false) {
                return ['ok' => false, 'message' => "Corrupted or invalid .{$ext} image file."];
            }
        }

        return [
            'ok'            => true,
            'tmp_name'      => $tmpPath,
            'original_name' => $origName,
            'mime_type'     => $canonicalMime,
            'ext'           => $ext,
            'file_size'     => (int)($file['size'] ?? 0),
            'is_image'      => $isInlineImage,
        ];
    }

    public const ALLOWED_REACTIONS = ['👍', '❤️', '🔥', '😂', '🎉', '👀', '✅', '🙏', '🚀', '👏', '💡', '⚡'];

    private static ?array $teamRoleCache = null;
    private static ?array $usersColCache = null;

    public static function isInternalStaffRole(string $role): bool {
        $r = strtolower(trim($role));
        return in_array($r, ['super_admin', 'superadmin', 'admin', 'manager', 'pm', 'hrm', 'sales', 'user', 'teacher'], true);
    }

    public static function isSuperAdminRole(string $role): bool {
        $r = strtolower(trim($role));
        return ($r === 'super_admin' || $r === 'superadmin');
    }

    public static function canPostInReadonly(string $role): bool {
        $r = strtolower(trim($role));
        return in_array($r, ['super_admin', 'superadmin', 'admin', 'manager', 'hrm'], true);
    }

    public static function roleLabel(string $role): string {
        $map = [
            'super_admin' => 'Super Admin',
            'superadmin'  => 'Super Admin',
            'admin'       => 'Admin Officer',
            'pm'          => 'Project Manager',
            'manager'     => 'Manager',
            'hrm'         => 'HR Officer',
            'sales'       => 'Sales Executive',
            'teacher'     => 'Teacher',
            'user'        => 'Staff',
        ];
        $r = strtolower(trim($role));
        return $map[$r] ?? ucfirst($r ?: 'Staff');
    }

    /**
     * Checks and caches whether specific columns exist on `users`.
     */
    private static function usersHasColumn(mysqli $conn, string $column): bool {
        if (self::$usersColCache === null) {
            self::$usersColCache = [];
            $res = @$conn->query("SHOW COLUMNS FROM `users`");
            if ($res) {
                while ($r = $res->fetch_assoc()) {
                    self::$usersColCache[strtolower((string)$r['Field'])] = true;
                }
            }
        }
        return !empty(self::$usersColCache[strtolower($column)]);
    }

    /**
     * Returns optional SELECT expressions for `u.employee_id`, `u.email`, and `u.job_title`
     * safelyaliased with a given prefix (e.g. '' or 'sender_').
     */
    private static function userRoleSelectSql(mysqli $conn, string $tableAlias = 'u', string $colPrefix = ''): string {
        $empExpr = self::usersHasColumn($conn, 'employee_id') ? "{$tableAlias}.employee_id" : "NULL";
        $emailExpr = self::usersHasColumn($conn, 'email') ? "{$tableAlias}.email" : "NULL";
        $jobExpr = self::usersHasColumn($conn, 'job_title') ? "{$tableAlias}.job_title" : "NULL";
        return ", {$empExpr} AS {$colPrefix}employee_id, {$emailExpr} AS {$colPrefix}email, {$jobExpr} AS {$colPrefix}job_title";
    }

    private static function normalizeTeamName(string $name): string {
        $clean = preg_replace('/\s*\([^)]*\)\s*/', ' ', trim($name));
        $clean = preg_replace('/\s+/', ' ', trim((string)$clean));
        return strtolower($clean);
    }

    /**
     * Loads and caches roles and photos from the `team` (team members) table once per request.
     * Active team rows take precedence over inactive rows.
     */
    private static function getTeamRoleLookup(mysqli $conn): array {
        if (self::$teamRoleCache !== null) {
            return self::$teamRoleCache;
        }
        self::$teamRoleCache = [
            'by_emp_id'       => [],
            'by_email'        => [],
            'by_name'         => [],
            'photo_by_emp_id' => [],
            'photo_by_email'  => [],
            'photo_by_name'   => [],
        ];

        $tblChk = @$conn->query("SHOW TABLES LIKE 'team'");
        if (!$tblChk || $tblChk->num_rows === 0) {
            return self::$teamRoleCache;
        }

        $cols = [];
        $cRes = @$conn->query("SHOW COLUMNS FROM `team`");
        if ($cRes) {
            while ($c = $cRes->fetch_assoc()) {
                $cols[strtolower((string)$c['Field'])] = true;
            }
        }
        if (empty($cols['role']) && empty($cols['photo'])) {
            return self::$teamRoleCache;
        }

        $empSel    = !empty($cols['employee_id']) ? "`employee_id`" : "NULL AS `employee_id`";
        $nameSel   = !empty($cols['member_name']) ? "`member_name`" : "NULL AS `member_name`";
        $emailSel  = !empty($cols['email']) ? "`email`" : "NULL AS `email`";
        $roleSel   = !empty($cols['role']) ? "`role`" : "NULL AS `role`";
        $photoSel  = !empty($cols['photo']) ? "`photo`" : "NULL AS `photo`";
        $statusOrd = !empty($cols['status']) ? "(LOWER(COALESCE(`status`, 'active')) = 'active') DESC, " : "";

        $res = @$conn->query("
            SELECT {$empSel}, {$nameSel}, {$emailSel}, {$roleSel}, {$photoSel}
            FROM `team`
            ORDER BY {$statusOrd}`id` ASC
        ");
        if ($res) {
            $projectRoot = dirname(__DIR__, 2);
            $baseUrl = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') . '/' : '../';

            while ($row = $res->fetch_assoc()) {
                $empId    = strtolower(trim((string)($row['employee_id'] ?? '')));
                $email    = strtolower(trim((string)($row['email'] ?? '')));
                $normName = self::normalizeTeamName((string)($row['member_name'] ?? ''));

                $tRole = trim((string)($row['role'] ?? ''));
                if ($tRole !== '') {
                    if ($empId !== '' && !isset(self::$teamRoleCache['by_emp_id'][$empId])) {
                        self::$teamRoleCache['by_emp_id'][$empId] = $tRole;
                    }
                    if ($email !== '' && !isset(self::$teamRoleCache['by_email'][$email])) {
                        self::$teamRoleCache['by_email'][$email] = $tRole;
                    }
                    if ($normName !== '' && !isset(self::$teamRoleCache['by_name'][$normName])) {
                        self::$teamRoleCache['by_name'][$normName] = $tRole;
                    }
                }

                $rawPhoto = ltrim(str_replace('\\', '/', trim((string)($row['photo'] ?? ''))), '/');
                if ($rawPhoto !== '') {
                    $photoUrl = null;
                    if (preg_match('#^https?://#i', $rawPhoto)) {
                        $photoUrl = $rawPhoto;
                    } elseif (is_file($projectRoot . '/' . $rawPhoto)) {
                        $photoUrl = $baseUrl . $rawPhoto;
                    }
                    if ($photoUrl !== null) {
                        if ($empId !== '' && !isset(self::$teamRoleCache['photo_by_emp_id'][$empId])) {
                            self::$teamRoleCache['photo_by_emp_id'][$empId] = $photoUrl;
                        }
                        if ($email !== '' && !isset(self::$teamRoleCache['photo_by_email'][$email])) {
                            self::$teamRoleCache['photo_by_email'][$email] = $photoUrl;
                        }
                        if ($normName !== '' && !isset(self::$teamRoleCache['photo_by_name'][$normName])) {
                            self::$teamRoleCache['photo_by_name'][$normName] = $photoUrl;
                        }
                    }
                }
            }
        }
        return self::$teamRoleCache;
    }

    /**
     * Resolves a user's profile picture URL from the `team` table
     * (matching by employee_id -> email -> normalized member_name), or null if none.
     */
    public static function resolveUserAvatar(mysqli $conn, array $userRow, string $prefix = ''): ?string {
        $lookup = self::getTeamRoleLookup($conn);

        $empId = strtolower(trim((string)($userRow[$prefix . 'employee_id'] ?? '')));
        if ($empId !== '' && isset($lookup['photo_by_emp_id'][$empId])) {
            return $lookup['photo_by_emp_id'][$empId];
        }

        $email = strtolower(trim((string)($userRow[$prefix . 'email'] ?? '')));
        if ($email !== '' && isset($lookup['photo_by_email'][$email])) {
            return $lookup['photo_by_email'][$email];
        }

        $normName = self::normalizeTeamName((string)($userRow[$prefix . 'name'] ?? ''));
        if ($normName !== '' && isset($lookup['photo_by_name'][$normName])) {
            return $lookup['photo_by_name'][$normName];
        }

        return null;
    }

    /**
     * Resolves a user's display role for Team Chat from the `team` table first
     * (matching by employee_id -> email -> member_name), falling back to non-generic
     * `users.job_title` and finally `self::roleLabel(users.role)`.
     */
    public static function resolveUserRoleLabel(mysqli $conn, array $userRow, string $prefix = ''): string {
        $lookup = self::getTeamRoleLookup($conn);

        $empId = strtolower(trim((string)($userRow[$prefix . 'employee_id'] ?? '')));
        if ($empId !== '' && isset($lookup['by_emp_id'][$empId])) {
            return $lookup['by_emp_id'][$empId];
        }

        $email = strtolower(trim((string)($userRow[$prefix . 'email'] ?? '')));
        if ($email !== '' && isset($lookup['by_email'][$email])) {
            return $lookup['by_email'][$email];
        }

        $normName = self::normalizeTeamName((string)($userRow[$prefix . 'name'] ?? ''));
        if ($normName !== '' && isset($lookup['by_name'][$normName])) {
            return $lookup['by_name'][$normName];
        }

        $jobTitle = trim((string)($userRow[$prefix . 'job_title'] ?? ''));
        if ($jobTitle !== '' && strtolower($jobTitle) !== 'staff') {
            return $jobTitle;
        }

        return self::roleLabel((string)($userRow[$prefix . 'role'] ?? ''));
    }

    /**
     * Resolves the Team Chat display role label for a single user ID.
     */
    public static function resolveRoleLabelByUserId(mysqli $conn, int $userId, string $fallbackRole = ''): string {
        if ($userId <= 0) {
            return self::roleLabel($fallbackRole);
        }
        $roleSelect = self::userRoleSelectSql($conn, 'u', '');
        $stmt = @$conn->prepare("SELECT u.name, u.role{$roleSelect} FROM `users` u WHERE u.user_id = ? LIMIT 1");
        if (!$stmt) {
            return self::roleLabel($fallbackRole);
        }
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            return self::roleLabel($fallbackRole);
        }
        return self::resolveUserRoleLabel($conn, $row);
    }

    /**
     * Ensures the given staff user is enrolled in all default public channels (#general, #announcements).
     * Cached once per session to avoid unnecessary INSERT IGNORE writes on every dashboard page load.
     */
    public static function ensureUserInDefaultChannels(mysqli $conn, int $userId, string $role): void {
        if ($userId <= 0 || !self::isInternalStaffRole($role)) {
            return;
        }
        if (!empty($_SESSION['gfx_chat_enrolled_uid']) && (int)$_SESSION['gfx_chat_enrolled_uid'] === $userId) {
            return;
        }
        ensure_chat_schema($conn);
        $memberRole = self::isSuperAdminRole($role) ? 'owner' : 'member';
        $stmt = @$conn->prepare("
            INSERT IGNORE INTO `chat_members` (`conversation_id`, `user_id`, `member_role`)
            SELECT `id`, ?, ?
            FROM `chat_conversations`
            WHERE `is_default` = 1 AND `is_archived` = 0
        ");
        if ($stmt) {
            $stmt->bind_param('is', $userId, $memberRole);
            if (@$stmt->execute() && session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION['gfx_chat_enrolled_uid'] = $userId;
            }
            $stmt->close();
        }
    }

    /**
     * Fetches active internal staff directory with live presence and today's attendance status.
     */
    public static function getStaffDirectory(mysqli $conn, int $excludeUserId = 0): array {
        ensure_chat_schema($conn);

        $hasStatusCol = false;
        $colChk = @$conn->query("SHOW COLUMNS FROM `users` LIKE 'status'");
        if ($colChk && $colChk->num_rows > 0) {
            $hasStatusCol = true;
        }

        $statusWhere = $hasStatusCol ? "AND (u.status IS NULL OR LOWER(u.status) = 'active')" : "";
        $excludeWhere = $excludeUserId > 0 ? "AND u.user_id <> " . intval($excludeUserId) : "";

        $today = date('Y-m-d');
        $hasAttendance = false;
        $attChk = @$conn->query("SHOW TABLES LIKE 'attendance_records'");
        if ($attChk && $attChk->num_rows > 0) {
            $hasAttendance = true;
        }

        $attJoin = $hasAttendance
            ? "LEFT JOIN `attendance_records` ar ON ar.user_id = u.user_id AND ar.attendance_date = '{$today}'"
            : "";
        $attSelect = $hasAttendance
            ? ", ar.check_in_time, ar.check_out_time, ar.location_type"
            : ", NULL AS check_in_time, NULL AS check_out_time, NULL AS location_type";

        $roleSelect = self::userRoleSelectSql($conn, 'u', '');

        $sql = "
            SELECT u.user_id, u.name, u.username, u.role
                   {$roleSelect},
                   p.status AS presence_status, p.custom_status, p.last_seen_at
                   {$attSelect}
            FROM `users` u
            LEFT JOIN `chat_presence` p ON p.user_id = u.user_id
            {$attJoin}
            WHERE LOWER(u.role) IN ('super_admin','superadmin','admin','manager','pm','hrm','sales','user','teacher')
              {$statusWhere}
              {$excludeWhere}
            ORDER BY u.name ASC
        ";

        $res = @$conn->query($sql);
        $users = [];
        if ($res) {
            $now = time();
            while ($row = $res->fetch_assoc()) {
                $effectiveStatus = self::computeEffectivePresence(
                    $row['presence_status'] ?? null,
                    $row['last_seen_at'] ?? null,
                    $now
                );
                $attLabel = null;
                if (!empty($row['check_in_time']) && empty($row['check_out_time'])) {
                    $loc = ucfirst(strtolower((string)($row['location_type'] ?? 'active')));
                    $attLabel = ($loc === 'Unknown' || $loc === 'Denied') ? 'Checked In' : $loc;
                }
                $users[] = [
                    'user_id'          => (int)$row['user_id'],
                    'name'             => (string)($row['name'] ?: $row['username']),
                    'username'         => (string)$row['username'],
                    'email'            => (string)($row['email'] ?? ''),
                    'role'             => strtolower((string)$row['role']),
                    'role_label'       => self::resolveUserRoleLabel($conn, $row),
                    'avatar'           => self::resolveUserAvatar($conn, $row),
                    'presence'         => $effectiveStatus,
                    'custom_status'    => $row['custom_status'] ? (string)$row['custom_status'] : '',
                    'last_seen_at'     => $row['last_seen_at'],
                    'attendance_badge' => $attLabel,
                ];
            }
        }
        return $users;
    }

    public static function computeEffectivePresence(?string $storedStatus, ?string $lastSeenAt, ?int $nowTs = null): string {
        $now = $nowTs ?? time();
        if (empty($lastSeenAt)) {
            return 'offline';
        }
        $seen = strtotime($lastSeenAt);
        if (!$seen) {
            return 'offline';
        }
        $age = $now - $seen;
        if ($age > self::AWAY_TTL_SECONDS) {
            return 'offline';
        }
        if ($storedStatus === 'offline') {
            return 'offline';
        }
        if ($age > self::ONLINE_TTL_SECONDS) {
            return 'away';
        }
        return in_array($storedStatus, ['online', 'away', 'busy'], true) ? $storedStatus : 'online';
    }

    /**
     * Lists all conversations the user belongs to, enriched with unread counts,
     * DM counterpart info, last message preview, and project metadata.
     */
    public static function getUserConversations(mysqli $conn, int $userId, string $role): array {
        self::ensureUserInDefaultChannels($conn, $userId, $role);

        $sql = "
            SELECT c.*,
                   cm.member_role, cm.last_read_message_id, cm.notify_level, cm.is_pinned,
                   (
                       SELECT COUNT(*)
                       FROM `chat_messages` m2
                       WHERE m2.conversation_id = c.id
                         AND m2.id > cm.last_read_message_id
                         AND m2.sender_id <> ?
                         AND m2.is_deleted = 0
                   ) AS unread_count,
                   (
                       SELECT COUNT(*)
                       FROM `chat_members` cm2
                       WHERE cm2.conversation_id = c.id
                   ) AS member_count,
                   lm.body AS last_msg_body,
                   lm.msg_type AS last_msg_type,
                   lm.is_deleted AS last_msg_deleted,
                   lm.sender_id AS last_msg_sender_id,
                   lu.name AS last_msg_sender_name
            FROM `chat_conversations` c
            INNER JOIN `chat_members` cm ON cm.conversation_id = c.id AND cm.user_id = ?
            LEFT JOIN `chat_messages` lm ON lm.id = c.last_message_id
            LEFT JOIN `users` lu ON lu.user_id = lm.sender_id
            WHERE c.is_archived = 0
            ORDER BY cm.is_pinned DESC, COALESCE(c.last_message_at, c.created_at) DESC, c.id ASC
        ";

        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('ii', $userId, $userId);
        $stmt->execute();
        $res = $stmt->get_result();

        $conversations = [];
        $dmConvIds = [];
        while ($row = $res->fetch_assoc()) {
            $convId = (int)$row['id'];
            if ($row['type'] === 'dm') {
                $dmConvIds[] = $convId;
            }
            $preview = '';
            if (!empty($row['last_message_id'])) {
                if (!empty($row['last_msg_deleted'])) {
                    $preview = 'Message deleted';
                } elseif ($row['last_msg_type'] === 'file' && trim((string)$row['last_msg_body']) === '') {
                    $preview = '📎 Shared an attachment';
                } else {
                    $preview = mb_substr(preg_replace('/\s+/', ' ', trim((string)$row['last_msg_body'])), 0, 90);
                }
            }

            $conversations[$convId] = [
                'id'                   => $convId,
                'type'                 => (string)$row['type'],
                'name'                 => (string)($row['name'] ?? ''),
                'slug'                 => (string)($row['slug'] ?? ''),
                'description'          => (string)($row['description'] ?? ''),
                'project_id'           => $row['project_id'] ? (int)$row['project_id'] : null,
                'is_private'           => (int)$row['is_private'],
                'is_readonly'          => (int)$row['is_readonly'],
                'is_default'           => (int)$row['is_default'],
                'created_by'           => $row['created_by'] ? (int)$row['created_by'] : null,
                'member_role'          => (string)$row['member_role'],
                'member_count'         => (int)$row['member_count'],
                'last_read_message_id' => (int)$row['last_read_message_id'],
                'notify_level'         => (string)$row['notify_level'],
                'is_pinned'            => (int)$row['is_pinned'],
                'unread_count'         => (int)$row['unread_count'],
                'last_message_id'      => $row['last_message_id'] ? (int)$row['last_message_id'] : 0,
                'last_message_at'      => $row['last_message_at'] ?: $row['created_at'],
                'last_msg_preview'     => $preview,
                'last_msg_sender_id'   => $row['last_msg_sender_id'] ? (int)$row['last_msg_sender_id'] : 0,
                'last_msg_sender_name' => (string)($row['last_msg_sender_name'] ?? ''),
                'can_post'             => ($row['is_readonly'] ? self::canPostInReadonly($role) : true),
                'dm_user'              => null,
            ];
        }
        $stmt->close();

        // Resolve counterpart user for 1-on-1 DMs
        if (!empty($dmConvIds)) {
            $in = implode(',', array_map('intval', $dmConvIds));
            $dmRoleSelect = self::userRoleSelectSql($conn, 'u', '');
            $dmSql = "
                SELECT cm.conversation_id, u.user_id, u.name, u.username, u.role{$dmRoleSelect},
                       p.status AS presence_status, p.custom_status, p.last_seen_at
                FROM `chat_members` cm
                INNER JOIN `users` u ON u.user_id = cm.user_id
                LEFT JOIN `chat_presence` p ON p.user_id = u.user_id
                WHERE cm.conversation_id IN ({$in}) AND cm.user_id <> {$userId}
            ";
            $dmRes = @$conn->query($dmSql);
            if ($dmRes) {
                $now = time();
                while ($r = $dmRes->fetch_assoc()) {
                    $cid = (int)$r['conversation_id'];
                    if (isset($conversations[$cid])) {
                        $conversations[$cid]['name'] = (string)($r['name'] ?: $r['username']);
                        $conversations[$cid]['dm_user'] = [
                            'user_id'       => (int)$r['user_id'],
                            'name'          => (string)($r['name'] ?: $r['username']),
                            'username'      => (string)$r['username'],
                            'role'          => strtolower((string)$r['role']),
                            'role_label'    => self::resolveUserRoleLabel($conn, $r),
                            'avatar'        => self::resolveUserAvatar($conn, $r),
                            'presence'      => self::computeEffectivePresence($r['presence_status'] ?? null, $r['last_seen_at'] ?? null, $now),
                            'custom_status' => (string)($r['custom_status'] ?? ''),
                            'last_seen_at'  => $r['last_seen_at'],
                        ];
                    }
                }
            }
        }

        return array_values($conversations);
    }

    /**
     * Lists public channels that the user hasn't joined yet so they can browse & join.
     */
    public static function getBrowseablePublicChannels(mysqli $conn, int $userId): array {
        ensure_chat_schema($conn);
        $stmt = $conn->prepare("
            SELECT c.id, c.name, c.slug, c.description, c.is_readonly,
                   (SELECT COUNT(*) FROM `chat_members` cm2 WHERE cm2.conversation_id = c.id) AS member_count
            FROM `chat_conversations` c
            LEFT JOIN `chat_members` cm ON cm.conversation_id = c.id AND cm.user_id = ?
            WHERE c.type IN ('channel', 'project')
              AND c.is_private = 0
              AND c.is_archived = 0
              AND cm.user_id IS NULL
            ORDER BY c.name ASC
        ");
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $res = $stmt->get_result();
        $list = [];
        while ($row = $res->fetch_assoc()) {
            $list[] = [
                'id'           => (int)$row['id'],
                'name'         => (string)$row['name'],
                'slug'         => (string)$row['slug'],
                'description'  => (string)($row['description'] ?? ''),
                'is_readonly'  => (int)$row['is_readonly'],
                'member_count' => (int)$row['member_count'],
            ];
        }
        $stmt->close();
        return $list;
    }

    /**
     * Total unread message count across all non-muted conversations for a user.
     */
    public static function getTotalUnreadCount(mysqli $conn, int $userId, string $role): int {
        if ($userId <= 0 || !self::isInternalStaffRole($role)) {
            return 0;
        }
        try {
            self::ensureUserInDefaultChannels($conn, $userId, $role);

            $stmt = $conn->prepare("
                SELECT COUNT(m.id) AS total_unread
                FROM `chat_members` cm
                INNER JOIN `chat_conversations` c ON c.id = cm.conversation_id AND c.is_archived = 0
                INNER JOIN `chat_messages` m
                    ON m.conversation_id = cm.conversation_id
                   AND m.id > cm.last_read_message_id
                   AND m.sender_id <> ?
                   AND m.is_deleted = 0
                WHERE cm.user_id = ?
                  AND cm.notify_level <> 'muted'
            ");
            if (!$stmt) {
                return 0;
            }
            $stmt->bind_param('ii', $userId, $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return (int)($row['total_unread'] ?? 0);
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * Checks whether $userId is a member of $conversationId and returns their membership row.
     */
    public static function getMembership(mysqli $conn, int $conversationId, int $userId): ?array {
        $stmt = $conn->prepare("
            SELECT cm.*, c.type, c.name, c.slug, c.description, c.is_private, c.is_readonly, c.is_archived, c.is_default, c.project_id, c.created_by
            FROM `chat_members` cm
            INNER JOIN `chat_conversations` c ON c.id = cm.conversation_id
            WHERE cm.conversation_id = ? AND cm.user_id = ?
            LIMIT 1
        ");
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('ii', $conversationId, $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    /**
     * Lists conversation IDs the user belongs to (fast helper for SSE / sync).
     */
    public static function getUserConversationIds(mysqli $conn, int $userId): array {
        $stmt = $conn->prepare("
            SELECT cm.conversation_id
            FROM `chat_members` cm
            INNER JOIN `chat_conversations` c ON c.id = cm.conversation_id AND c.is_archived = 0
            WHERE cm.user_id = ?
        ");
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $res = $stmt->get_result();
        $ids = [];
        while ($row = $res->fetch_assoc()) {
            $ids[] = (int)$row['conversation_id'];
        }
        $stmt->close();
        return $ids;
    }

    /**
     * Creates a new channel (public, private, or project-linked).
     */
    public static function createChannel(
        mysqli $conn,
        int $creatorId,
        string $creatorRole,
        string $name,
        string $description = '',
        bool $isPrivate = false,
        array $memberIds = [],
        ?int $projectId = null,
        bool $isReadonly = false
    ): array {
        ensure_chat_schema($conn);

        $name = trim(preg_replace('/\s+/', ' ', $name));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
            return ['ok' => false, 'message' => 'Channel name must be between 2 and 80 characters.'];
        }

        $slugBase = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $name), '-'));
        if ($slugBase === '') {
            $slugBase = 'channel';
        }
        $slug = $slugBase;
        $suffix = 1;
        while (true) {
            $chk = $conn->prepare("SELECT id FROM `chat_conversations` WHERE `slug` = ? LIMIT 1");
            $chk->bind_param('s', $slug);
            $chk->execute();
            $exists = $chk->get_result()->num_rows > 0;
            $chk->close();
            if (!$exists) {
                break;
            }
            $suffix++;
            $slug = $slugBase . '-' . $suffix;
        }

        $type = ($projectId && $projectId > 0) ? 'project' : 'channel';
        $privInt = $isPrivate ? 1 : 0;
        $roInt = ($isReadonly && self::canPostInReadonly($creatorRole)) ? 1 : 0;
        $projVal = ($projectId && $projectId > 0) ? $projectId : null;
        $now = date('Y-m-d H:i:s');

        $stmt = $conn->prepare("
            INSERT INTO `chat_conversations`
                (`type`, `name`, `slug`, `description`, `project_id`, `is_private`, `is_readonly`, `created_by`, `last_message_at`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        if (!$stmt) {
            return ['ok' => false, 'message' => 'Failed to create channel.'];
        }
        $stmt->bind_param('ssssiiiis', $type, $name, $slug, $description, $projVal, $privInt, $roInt, $creatorId, $now);
        if (!$stmt->execute()) {
            $stmt->close();
            return ['ok' => false, 'message' => 'Could not save channel.'];
        }
        $convId = (int)$stmt->insert_id;
        $stmt->close();

        // Add creator as owner
        $insOwn = $conn->prepare("INSERT IGNORE INTO `chat_members` (`conversation_id`, `user_id`, `member_role`) VALUES (?, ?, 'owner')");
        $insOwn->bind_param('ii', $convId, $creatorId);
        $insOwn->execute();
        $insOwn->close();

        // Add invited staff members (or all active staff if public and no specific list provided)
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $memberIds), static fn($v) => $v > 0 && $v !== $creatorId)));
        if (!empty($cleanIds)) {
            $insMem = $conn->prepare("INSERT IGNORE INTO `chat_members` (`conversation_id`, `user_id`, `member_role`) VALUES (?, ?, 'member')");
            foreach ($cleanIds as $uid) {
                $insMem->bind_param('ii', $convId, $uid);
                $insMem->execute();
            }
            $insMem->close();
        }

        // System welcome message
        $creatorName = $_SESSION['name'] ?? ($_SESSION['username'] ?? 'Someone');
        self::insertSystemMessage($conn, $convId, $creatorId, "{$creatorName} created #{$name}.");

        ChatBroadcaster::publish($conn, 0, 'conversation_created', $creatorId, [
            'conversation_id' => $convId,
            'type'            => $type,
            'name'            => $name,
            'is_private'      => $privInt,
            'member_ids'      => array_merge([$creatorId], $cleanIds),
        ]);

        if (function_exists('logActivity')) {
            logActivity($conn, 'chat_create_channel', "Created team chat channel #{$name}", 'chat_conversation', $convId);
        }

        return ['ok' => true, 'conversation_id' => $convId, 'slug' => $slug];
    }

    /**
     * Starts or retrieves a deduplicated 1-on-1 Direct Message conversation.
     */
    public static function startDirectMessage(mysqli $conn, int $userId, int $targetUserId): array {
        ensure_chat_schema($conn);

        if ($targetUserId <= 0 || $targetUserId === $userId) {
            return ['ok' => false, 'message' => 'Select another staff member to message.'];
        }

        // Verify target is valid internal staff
        $uStmt = $conn->prepare("SELECT user_id, name, username, role FROM `users` WHERE user_id = ? LIMIT 1");
        $uStmt->bind_param('i', $targetUserId);
        $uStmt->execute();
        $target = $uStmt->get_result()->fetch_assoc();
        $uStmt->close();

        if (!$target || !self::isInternalStaffRole((string)$target['role'])) {
            return ['ok' => false, 'message' => 'Target user is not an active internal staff member.'];
        }

        $dmKey = min($userId, $targetUserId) . ':' . max($userId, $targetUserId);

        $chk = $conn->prepare("SELECT id FROM `chat_conversations` WHERE `dm_key` = ? LIMIT 1");
        $chk->bind_param('s', $dmKey);
        $chk->execute();
        $existing = $chk->get_result()->fetch_assoc();
        $chk->close();

        if ($existing) {
            $convId = (int)$existing['id'];
            // Ensure both memberships exist
            $ins = $conn->prepare("INSERT IGNORE INTO `chat_members` (`conversation_id`, `user_id`, `member_role`) VALUES (?, ?, 'member')");
            $ins->bind_param('ii', $convId, $userId);
            $ins->execute();
            $ins->bind_param('ii', $convId, $targetUserId);
            $ins->execute();
            $ins->close();
            return ['ok' => true, 'conversation_id' => $convId, 'created' => false];
        }

        $now = date('Y-m-d H:i:s');
        $stmt = $conn->prepare("
            INSERT INTO `chat_conversations` (`type`, `dm_key`, `is_private`, `created_by`, `last_message_at`)
            VALUES ('dm', ?, 1, ?, ?)
        ");
        $stmt->bind_param('sis', $dmKey, $userId, $now);
        if (!$stmt->execute()) {
            // Handle rare race condition via duplicate key
            $stmt->close();
            $chk2 = $conn->prepare("SELECT id FROM `chat_conversations` WHERE `dm_key` = ? LIMIT 1");
            $chk2->bind_param('s', $dmKey);
            $chk2->execute();
            $row2 = $chk2->get_result()->fetch_assoc();
            $chk2->close();
            if ($row2) {
                return ['ok' => true, 'conversation_id' => (int)$row2['id'], 'created' => false];
            }
            return ['ok' => false, 'message' => 'Unable to start direct message.'];
        }
        $convId = (int)$stmt->insert_id;
        $stmt->close();

        $ins = $conn->prepare("INSERT IGNORE INTO `chat_members` (`conversation_id`, `user_id`, `member_role`) VALUES (?, ?, 'member')");
        $ins->bind_param('ii', $convId, $userId);
        $ins->execute();
        $ins->bind_param('ii', $convId, $targetUserId);
        $ins->execute();
        $ins->close();

        ChatBroadcaster::publish($conn, 0, 'conversation_created', $userId, [
            'conversation_id' => $convId,
            'type'            => 'dm',
            'member_ids'      => [$userId, $targetUserId],
        ]);

        return ['ok' => true, 'conversation_id' => $convId, 'created' => true];
    }

    /**
     * Creates a private multi-person Group DM.
     */
    public static function createGroupChat(mysqli $conn, int $creatorId, string $name, array $memberIds): array {
        ensure_chat_schema($conn);
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $memberIds), static fn($v) => $v > 0 && $v !== $creatorId)));
        if (count($cleanIds) < 2) {
            return ['ok' => false, 'message' => 'Select at least 2 other team members for a group chat.'];
        }
        $name = trim(preg_replace('/\s+/', ' ', $name));
        if ($name === '') {
            $name = 'Team Group';
        }
        $name = mb_substr($name, 0, 100);
        $now = date('Y-m-d H:i:s');

        $stmt = $conn->prepare("
            INSERT INTO `chat_conversations` (`type`, `name`, `is_private`, `created_by`, `last_message_at`)
            VALUES ('group', ?, 1, ?, ?)
        ");
        $stmt->bind_param('sis', $name, $creatorId, $now);
        if (!$stmt->execute()) {
            $stmt->close();
            return ['ok' => false, 'message' => 'Failed to create group chat.'];
        }
        $convId = (int)$stmt->insert_id;
        $stmt->close();

        $insOwn = $conn->prepare("INSERT IGNORE INTO `chat_members` (`conversation_id`, `user_id`, `member_role`) VALUES (?, ?, 'owner')");
        $insOwn->bind_param('ii', $convId, $creatorId);
        $insOwn->execute();
        $insOwn->close();

        $insMem = $conn->prepare("INSERT IGNORE INTO `chat_members` (`conversation_id`, `user_id`, `member_role`) VALUES (?, ?, 'member')");
        foreach ($cleanIds as $uid) {
            $insMem->bind_param('ii', $convId, $uid);
            $insMem->execute();
        }
        $insMem->close();

        $creatorName = $_SESSION['name'] ?? ($_SESSION['username'] ?? 'Someone');
        self::insertSystemMessage($conn, $convId, $creatorId, "{$creatorName} started the group \"{$name}\".");

        ChatBroadcaster::publish($conn, 0, 'conversation_created', $creatorId, [
            'conversation_id' => $convId,
            'type'            => 'group',
            'name'            => $name,
            'member_ids'      => array_merge([$creatorId], $cleanIds),
        ]);

        return ['ok' => true, 'conversation_id' => $convId];
    }

    /**
     * Fetches paginated messages for a conversation with attachments, reactions, reply snippet, and read state.
     */
    public static function getMessages(
        mysqli $conn,
        int $conversationId,
        int $userId,
        int $beforeId = 0,
        int $afterId = 0,
        int $limit = 50
    ): array {
        $limit = max(1, min(100, $limit));
        $senderRoleSelect = self::userRoleSelectSql($conn, 'u', 'sender_');

        if ($afterId > 0) {
            $stmt = $conn->prepare("
                SELECT m.*, u.name AS sender_name, u.username AS sender_username, u.role AS sender_role{$senderRoleSelect},
                       rm.body AS reply_body, rm.is_deleted AS reply_deleted, ru.name AS reply_sender_name
                FROM `chat_messages` m
                INNER JOIN `users` u ON u.user_id = m.sender_id
                LEFT JOIN `chat_messages` rm ON rm.id = m.reply_to_id
                LEFT JOIN `users` ru ON ru.user_id = rm.sender_id
                WHERE m.conversation_id = ? AND m.id > ?
                ORDER BY m.id ASC
                LIMIT ?
            ");
            $stmt->bind_param('iii', $conversationId, $afterId, $limit);
        } elseif ($beforeId > 0) {
            $stmt = $conn->prepare("
                SELECT * FROM (
                    SELECT m.*, u.name AS sender_name, u.username AS sender_username, u.role AS sender_role{$senderRoleSelect},
                           rm.body AS reply_body, rm.is_deleted AS reply_deleted, ru.name AS reply_sender_name
                    FROM `chat_messages` m
                    INNER JOIN `users` u ON u.user_id = m.sender_id
                    LEFT JOIN `chat_messages` rm ON rm.id = m.reply_to_id
                    LEFT JOIN `users` ru ON ru.user_id = rm.sender_id
                    WHERE m.conversation_id = ? AND m.id < ?
                    ORDER BY m.id DESC
                    LIMIT ?
                ) sub ORDER BY sub.id ASC
            ");
            $stmt->bind_param('iii', $conversationId, $beforeId, $limit);
        } else {
            $stmt = $conn->prepare("
                SELECT * FROM (
                    SELECT m.*, u.name AS sender_name, u.username AS sender_username, u.role AS sender_role{$senderRoleSelect},
                           rm.body AS reply_body, rm.is_deleted AS reply_deleted, ru.name AS reply_sender_name
                    FROM `chat_messages` m
                    INNER JOIN `users` u ON u.user_id = m.sender_id
                    LEFT JOIN `chat_messages` rm ON rm.id = m.reply_to_id
                    LEFT JOIN `users` ru ON ru.user_id = rm.sender_id
                    WHERE m.conversation_id = ?
                    ORDER BY m.id DESC
                    LIMIT ?
                ) sub ORDER BY sub.id ASC
            ");
            $stmt->bind_param('ii', $conversationId, $limit);
        }

        if (!$stmt) {
            return [];
        }
        $stmt->execute();
        $res = $stmt->get_result();

        $messages = [];
        $msgIds = [];
        while ($row = $res->fetch_assoc()) {
            $mid = (int)$row['id'];
            $msgIds[] = $mid;
            $messages[$mid] = self::formatMessageRow($conn, $row, $userId);
        }
        $stmt->close();

        if (!empty($msgIds)) {
            self::hydrateAttachmentsAndReactions($conn, $messages, $msgIds, $userId);
        }

        return array_values($messages);
    }

    /**
     * Fetches a single hydrated message by ID.
     */
    public static function getMessageById(mysqli $conn, int $messageId, int $viewerId): ?array {
        $senderRoleSelect = self::userRoleSelectSql($conn, 'u', 'sender_');
        $stmt = $conn->prepare("
            SELECT m.*, u.name AS sender_name, u.username AS sender_username, u.role AS sender_role{$senderRoleSelect},
                   rm.body AS reply_body, rm.is_deleted AS reply_deleted, ru.name AS reply_sender_name
            FROM `chat_messages` m
            INNER JOIN `users` u ON u.user_id = m.sender_id
            LEFT JOIN `chat_messages` rm ON rm.id = m.reply_to_id
            LEFT JOIN `users` ru ON ru.user_id = rm.sender_id
            WHERE m.id = ?
            LIMIT 1
        ");
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('i', $messageId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            return null;
        }
        $map = [$messageId => self::formatMessageRow($conn, $row, $viewerId)];
        self::hydrateAttachmentsAndReactions($conn, $map, [$messageId], $viewerId);
        return $map[$messageId];
    }

    private static function formatMessageRow(mysqli $conn, array $row, int $viewerId): array {
        $isDeleted = (int)$row['is_deleted'] === 1;
        $reply = null;
        if (!empty($row['reply_to_id'])) {
            $reply = [
                'id'          => (int)$row['reply_to_id'],
                'sender_name' => (string)($row['reply_sender_name'] ?? 'Staff'),
                'body'        => !empty($row['reply_deleted'])
                    ? 'Message deleted'
                    : mb_substr(preg_replace('/\s+/', ' ', trim((string)($row['reply_body'] ?? ''))), 0, 120),
                'is_deleted'  => !empty($row['reply_deleted']) ? 1 : 0,
            ];
        }

        return [
            'id'              => (int)$row['id'],
            'conversation_id' => (int)$row['conversation_id'],
            'sender_id'       => (int)$row['sender_id'],
            'sender_name'     => (string)($row['sender_name'] ?: $row['sender_username']),
            'sender_username' => (string)$row['sender_username'],
            'sender_role'     => strtolower((string)$row['sender_role']),
            'sender_role_lbl' => self::resolveUserRoleLabel($conn, $row, 'sender_'),
            'sender_avatar'   => self::resolveUserAvatar($conn, $row, 'sender_'),
            'msg_type'        => (string)$row['msg_type'],
            'body'            => $isDeleted ? '' : (string)($row['body'] ?? ''),
            'is_edited'       => (int)$row['is_edited'],
            'edited_at'       => $row['edited_at'],
            'is_pinned'       => (int)$row['is_pinned'],
            'is_deleted'      => $isDeleted ? 1 : 0,
            'reply_to'        => $reply,
            'attachments'     => [],
            'reactions'       => [],
            'created_at'      => (string)$row['created_at'],
            'is_mine'         => ((int)$row['sender_id'] === $viewerId),
        ];
    }

    private static function hydrateAttachmentsAndReactions(mysqli $conn, array &$messages, array $msgIds, int $viewerId): void {
        $in = implode(',', array_map('intval', $msgIds));

        // Attachments
        $attRes = @$conn->query("
            SELECT id, message_id, original_name, storage_path, mime_type, file_size, is_image, image_width, image_height
            FROM `chat_attachments`
            WHERE message_id IN ({$in})
            ORDER BY id ASC
        ");
        if ($attRes) {
            $baseDir = realpath(self::ATTACHMENT_DIR);
            $dimUpd  = null;
            while ($a = $attRes->fetch_assoc()) {
                $mid = (int)$a['message_id'];
                if (isset($messages[$mid]) && !$messages[$mid]['is_deleted']) {
                    $aid   = (int)$a['id'];
                    $isImg = (int)$a['is_image'];
                    $imgW  = isset($a['image_width']) && $a['image_width'] !== null ? (int)$a['image_width'] : null;
                    $imgH  = isset($a['image_height']) && $a['image_height'] !== null ? (int)$a['image_height'] : null;

                    // Lazy one-time dimension backfill for legacy image attachments (prevents CLS/scroll jump)
                    if ($isImg && ($imgW === null || $imgH === null) && $baseDir !== false && !empty($a['storage_path'])) {
                        $relPath  = str_replace(['..', '\\'], ['', '/'], (string)$a['storage_path']);
                        $fullPath = realpath($baseDir . DIRECTORY_SEPARATOR . ltrim($relPath, '/'));
                        if ($fullPath !== false && str_starts_with($fullPath, $baseDir . DIRECTORY_SEPARATOR) && is_file($fullPath)) {
                            $dims = ChatImageOptimizer::detectDimensions($fullPath, (string)$a['mime_type']);
                            if ($dims['width'] && $dims['height']) {
                                $imgW = $dims['width'];
                                $imgH = $dims['height'];
                                if ($dimUpd === null) {
                                    $dimUpd = @$conn->prepare("UPDATE `chat_attachments` SET `image_width` = ?, `image_height` = ? WHERE `id` = ?");
                                }
                                if ($dimUpd) {
                                    $dimUpd->bind_param('iii', $imgW, $imgH, $aid);
                                    @$dimUpd->execute();
                                }
                            }
                        }
                    }

                    $messages[$mid]['attachments'][] = [
                        'id'            => $aid,
                        'original_name' => (string)$a['original_name'],
                        'mime_type'     => (string)$a['mime_type'],
                        'file_size'     => (int)$a['file_size'],
                        'is_image'      => $isImg,
                        'image_width'   => $imgW,
                        'image_height'  => $imgH,
                        'url'           => 'chat_attachment.php?id=' . $aid,
                        'inline_url'    => 'chat_attachment.php?id=' . $aid . '&inline=1',
                        'thumb_url'     => $isImg ? ('chat_attachment.php?id=' . $aid . '&inline=1&thumb=1') : null,
                        'view_url'      => $isImg ? ('chat_attachment.php?id=' . $aid . '&inline=1&view=1') : null,
                    ];
                }
            }
            if ($dimUpd) {
                $dimUpd->close();
            }
        }

        // Reactions grouped by emoji
        $reactRes = @$conn->query("
            SELECT r.message_id, r.emoji, r.user_id, u.name
            FROM `chat_reactions` r
            INNER JOIN `users` u ON u.user_id = r.user_id
            WHERE r.message_id IN ({$in})
            ORDER BY r.created_at ASC
        ");
        if ($reactRes) {
            $grouped = [];
            while ($r = $reactRes->fetch_assoc()) {
                $mid = (int)$r['message_id'];
                $em = (string)$r['emoji'];
                if (!isset($grouped[$mid][$em])) {
                    $grouped[$mid][$em] = [
                        'emoji' => $em,
                        'count' => 0,
                        'me'    => false,
                        'users' => [],
                    ];
                }
                $grouped[$mid][$em]['count']++;
                $grouped[$mid][$em]['users'][] = (string)$r['name'];
                if ((int)$r['user_id'] === $viewerId) {
                    $grouped[$mid][$em]['me'] = true;
                }
            }
            foreach ($grouped as $mid => $emojiMap) {
                if (isset($messages[$mid])) {
                    $messages[$mid]['reactions'] = array_values($emojiMap);
                }
            }
        }
    }

    /**
     * Sends a message (text and/or uploaded attachments), parses @mentions,
     * updates conversation metadata, and publishes a real-time event.
     */
    public static function sendMessage(
        mysqli $conn,
        int $conversationId,
        int $senderId,
        string $senderRole,
        string $body,
        ?int $replyToId = null,
        array $uploadedFiles = []
    ): array {
        $membership = self::getMembership($conn, $conversationId, $senderId);
        if (!$membership || !empty($membership['is_archived'])) {
            return ['ok' => false, 'message' => 'You do not have access to this conversation.', 'code' => 403];
        }

        if (!empty($membership['is_readonly']) && !self::canPostInReadonly($senderRole)) {
            return ['ok' => false, 'message' => 'Only admins and managers can post in this announcement channel.', 'code' => 403];
        }

        // Rate limit: max 20 messages per 10 seconds per user
        $rlStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM `chat_messages` WHERE sender_id = ? AND created_at >= (NOW() - INTERVAL 10 SECOND)");
        if ($rlStmt) {
            $rlStmt->bind_param('i', $senderId);
            $rlStmt->execute();
            $cnt = (int)($rlStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
            $rlStmt->close();
            if ($cnt >= 20) {
                return ['ok' => false, 'message' => 'You are sending messages too fast. Please pause a moment.', 'code' => 429];
            }
        }

        $body = trim($body);
        if (mb_strlen($body) > self::MAX_MESSAGE_LENGTH) {
            return ['ok' => false, 'message' => 'Message exceeds the 5,000 character limit.', 'code' => 422];
        }

        // Validate uploaded files before inserting message
        $validatedFiles = [];
        if (!empty($uploadedFiles)) {
            if (count($uploadedFiles) > self::MAX_FILES_PER_MESSAGE) {
                return ['ok' => false, 'message' => 'Maximum ' . self::MAX_FILES_PER_MESSAGE . ' files per message.', 'code' => 422];
            }
            $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : null;
            foreach ($uploadedFiles as $file) {
                if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
                    if ($finfo) finfo_close($finfo);
                    return ['ok' => false, 'message' => 'One of the files failed to upload.', 'code' => 400];
                }
                $size = (int)($file['size'] ?? 0);
                if ($size <= 0 || $size > self::MAX_ATTACHMENT_BYTES) {
                    if ($finfo) finfo_close($finfo);
                    $maxMb = (int)(self::MAX_ATTACHMENT_BYTES / (1024 * 1024));
                    return ['ok' => false, 'message' => "Each file must be under {$maxMb} MB.", 'code' => 422];
                }
                $check = self::validateChatUpload($file, $finfo);
                if (empty($check['ok'])) {
                    if ($finfo) finfo_close($finfo);
                    return ['ok' => false, 'message' => $check['message'] ?? 'File type is not permitted.', 'code' => 422];
                }
                $validatedFiles[] = $check;
            }
            if ($finfo) {
                finfo_close($finfo);
            }
        }

        if ($body === '' && empty($validatedFiles)) {
            return ['ok' => false, 'message' => 'Message cannot be empty.', 'code' => 422];
        }

        // Deduplicate accidental rapid double-submits (identical text within 2 seconds)
        if ($body !== '' && empty($validatedFiles)) {
            $dupStmt = $conn->prepare("
                SELECT id FROM `chat_messages`
                WHERE conversation_id = ? AND sender_id = ? AND is_deleted = 0 AND body = ?
                  AND created_at >= (NOW() - INTERVAL 2 SECOND)
                ORDER BY id DESC
                LIMIT 1
            ");
            if ($dupStmt) {
                $dupStmt->bind_param('iis', $conversationId, $senderId, $body);
                $dupStmt->execute();
                $dupRow = $dupStmt->get_result()->fetch_assoc();
                $dupStmt->close();
                if ($dupRow) {
                    $existing = self::getMessageById($conn, (int)$dupRow['id'], $senderId);
                    return ['ok' => true, 'message' => $existing, 'event_id' => ChatBroadcaster::getLatestEventId($conn), 'deduplicated' => true];
                }
            }
        }

        // Verify reply_to_id belongs to this conversation
        $validReplyId = null;
        if ($replyToId && $replyToId > 0) {
            $rChk = $conn->prepare("SELECT id FROM `chat_messages` WHERE id = ? AND conversation_id = ? LIMIT 1");
            $rChk->bind_param('ii', $replyToId, $conversationId);
            $rChk->execute();
            if ($rChk->get_result()->num_rows > 0) {
                $validReplyId = $replyToId;
            }
            $rChk->close();
        }

        $msgType = !empty($validatedFiles) ? 'file' : 'text';
        $now = date('Y-m-d H:i:s');

        $stmt = $conn->prepare("
            INSERT INTO `chat_messages` (`conversation_id`, `sender_id`, `reply_to_id`, `msg_type`, `body`, `created_at`, `updated_at`)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        if (!$stmt) {
            return ['ok' => false, 'message' => 'Database error while sending message.', 'code' => 500];
        }
        $stmt->bind_param('iiissss', $conversationId, $senderId, $validReplyId, $msgType, $body, $now, $now);
        if (!$stmt->execute()) {
            $stmt->close();
            return ['ok' => false, 'message' => 'Failed to save message.', 'code' => 500];
        }
        $msgId = (int)$stmt->insert_id;
        $stmt->close();

        // Store validated attachments securely (with automatic image optimization & thumbnail warm-up)
        if (!empty($validatedFiles)) {
            $subDir = date('Y/m');
            $targetDir = self::ATTACHMENT_DIR . '/' . $subDir;
            if (!is_dir($targetDir)) {
                @mkdir($targetDir, 0755, true);
            }
            $attStmt = $conn->prepare("
                INSERT INTO `chat_attachments`
                    (`message_id`, `conversation_id`, `uploaded_by`, `original_name`, `storage_path`, `mime_type`, `file_size`, `is_image`, `image_width`, `image_height`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            foreach ($validatedFiles as $vf) {
                // Store with inert .dat extension so uploaded files can never be executed even if .htaccess were bypassed
                $uuid = bin2hex(random_bytes(16)) . '.dat';
                $relPath = $subDir . '/' . $uuid;
                $destPath = self::ATTACHMENT_DIR . '/' . $relPath;

                $savedName = $vf['original_name'];
                $savedMime = $vf['mime_type'];
                $savedSize = (int)$vf['file_size'];
                $isImg     = (int)$vf['is_image'];
                $imgW      = null;
                $imgH      = null;
                $storedOk  = false;

                if ($isImg) {
                    $opt = ChatImageOptimizer::storeOptimizedUpload(
                        $vf['tmp_name'],
                        $destPath,
                        $vf['original_name'],
                        $vf['ext'],
                        $vf['mime_type']
                    );
                    if (!empty($opt['ok'])) {
                        $storedOk  = true;
                        $savedName = (string)$opt['original_name'];
                        $savedMime = (string)$opt['mime_type'];
                        $savedSize = (int)$opt['file_size'];
                        $imgW      = $opt['width'] ?? null;
                        $imgH      = $opt['height'] ?? null;
                    }
                } else {
                    $storedOk = @move_uploaded_file($vf['tmp_name'], $destPath) || @rename($vf['tmp_name'], $destPath);
                }

                if ($storedOk && $attStmt) {
                    $attStmt->bind_param(
                        'iiisssiiii',
                        $msgId,
                        $conversationId,
                        $senderId,
                        $savedName,
                        $relPath,
                        $savedMime,
                        $savedSize,
                        $isImg,
                        $imgW,
                        $imgH
                    );
                    $attStmt->execute();
                    $newAttId = (int)$attStmt->insert_id;

                    // Pre-generate the lightweight 520px WebP chat bubble thumbnail right away
                    if ($isImg && $newAttId > 0) {
                        ChatImageOptimizer::getOrCreateVariant(
                            $destPath,
                            $savedMime,
                            $newAttId,
                            'thumb',
                            self::THUMB_CACHE_DIR
                        );
                    }
                }
            }
            if ($attStmt) {
                $attStmt->close();
            }
        }

        // Update conversation last_message pointer and mark sender as having read up to $msgId
        $updConv = $conn->prepare("UPDATE `chat_conversations` SET `last_message_id` = ?, `last_message_at` = ? WHERE `id` = ?");
        $updConv->bind_param('isi', $msgId, $now, $conversationId);
        $updConv->execute();
        $updConv->close();

        $updRead = $conn->prepare("
            UPDATE `chat_members`
            SET `last_read_message_id` = GREATEST(`last_read_message_id`, ?), `last_read_at` = ?
            WHERE `conversation_id` = ? AND `user_id` = ?
        ");
        $updRead->bind_param('isii', $msgId, $now, $conversationId, $senderId);
        $updRead->execute();
        $updRead->close();

        // Clear sender typing state
        $clrTyp = $conn->prepare("UPDATE `chat_presence` SET `typing_conversation_id` = NULL, `typing_until` = NULL, `last_seen_at` = ? WHERE `user_id` = ?");
        if ($clrTyp) {
            $clrTyp->bind_param('si', $now, $senderId);
            $clrTyp->execute();
            $clrTyp->close();
        }

        // Process @mentions and push in-app notification bell entry
        $mentionedIds = self::processMentions($conn, $conversationId, $msgId, $senderId, $body, (string)($membership['name'] ?? 'Team Chat'));

        $hydrated = self::getMessageById($conn, $msgId, $senderId);

        // Broadcast real-time event (sender_id included so clients compute is_mine locally)
        $eventId = ChatBroadcaster::publish($conn, $conversationId, 'message_new', $senderId, [
            'message' => $hydrated,
        ]);

        // Dispatch Web Push notifications to conversation recipients (respecting per-channel mute & per-feature toggles)
        try {
            self::dispatchChatPush($conn, $conversationId, $msgId, $senderId, $body, $hydrated, $membership, $mentionedIds);
        } catch (Throwable $e) {
            error_log('[ChatService] Push dispatch error: ' . $e->getMessage());
        }

        return ['ok' => true, 'message' => $hydrated, 'event_id' => $eventId];
    }

    private static function dispatchChatPush(
        mysqli $conn,
        int $conversationId,
        int $messageId,
        int $senderId,
        string $body,
        ?array $hydrated,
        array $membership,
        array $mentionedIds = []
    ): void {
        $pushFile = __DIR__ . '/../push/PushService.php';
        if (!is_file($pushFile)) {
            return;
        }
        require_once $pushFile;

        $convType = strtolower((string)($membership['type'] ?? 'group'));
        $convName = trim((string)($membership['name'] ?? ''));
        $senderName = trim((string)($hydrated['sender_name'] ?? ($_SESSION['name'] ?? ($_SESSION['username'] ?? 'Teammate'))));

        $preview = trim((string)preg_replace('/\s+/', ' ', $body));
        if ($preview === '') {
            $attCount = is_array($hydrated['attachments'] ?? null) ? count($hydrated['attachments']) : 0;
            $preview = $attCount > 1 ? "Sent {$attCount} attachments" : 'Sent an attachment';
        }

        $mentionedSet = array_flip(array_map('intval', $mentionedIds));
        $normalTargets = [];
        $mentionTargets = [];
        $unreadCountsByUser = [];

        // Skip anyone currently viewing this exact conversation in a focused browser/PWA tab
        // (avoids notification spam AND keeps iOS APNs compliant since no silent push is sent).
        $mStmt = $conn->prepare("
            SELECT cm.user_id,
                   COALESCE(cm.notify_level, 'all') AS notify_level,
                   (p.active_conversation_id = cm.conversation_id AND p.active_until >= NOW()) AS is_actively_viewing,
                   (
                       SELECT COUNT(*)
                       FROM `chat_messages` m2
                       WHERE m2.conversation_id = cm.conversation_id
                         AND m2.id > cm.last_read_message_id
                         AND m2.sender_id <> cm.user_id
                         AND m2.is_deleted = 0
                   ) AS unread_in_conv
            FROM `chat_members` cm
            LEFT JOIN `chat_presence` p ON p.user_id = cm.user_id
            WHERE cm.conversation_id = ? AND cm.user_id <> ?
        ");
        if (!$mStmt) return;
        $mStmt->bind_param('ii', $conversationId, $senderId);
        $mStmt->execute();
        $res = $mStmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $uid = (int)$row['user_id'];
            if (!empty($row['is_actively_viewing'])) {
                continue; // User is actively looking at this chat right now — suppress push silently
            }
            $lvl = strtolower((string)$row['notify_level']);
            if ($lvl === 'muted' || $lvl === 'mute') {
                continue;
            }
            $isMentioned = isset($mentionedSet[$uid]);
            if ($lvl === 'mentions' && !$isMentioned) {
                continue;
            }
            $unreadCountsByUser[$uid] = max(1, (int)($row['unread_in_conv'] ?? 1));
            if ($isMentioned) {
                $mentionTargets[] = $uid;
            } else {
                $normalTargets[] = $uid;
            }
        }
        $mStmt->close();

        $targetUrl = "admin/team_chat.php?conv={$conversationId}&msg={$messageId}";
        $tag = "chat-conv-{$conversationId}";
        $extraData = ['conversation_id' => $conversationId, 'message_id' => $messageId];

        // Same `tag` per conversation causes OS Notification Center to stack/replace into 1 clean card
        foreach ($mentionTargets as $uid) {
            $cnt = $unreadCountsByUser[$uid] ?? 1;
            $suffix = $cnt > 1 ? " ({$cnt} new)" : '';
            $mTitle = (($convType === 'dm')
                ? "{$senderName} mentioned you"
                : "{$senderName} mentioned you in " . ($convName !== '' ? "#{$convName}" : 'Team Chat')) . $suffix;
            PushService::sendToUsers($conn, [$uid], 'chat_messages', $mTitle, $preview, $targetUrl, [
                'exclude_user_id' => $senderId,
                'tag'             => $tag,
                'urgency'         => 'high',
                'data'            => array_merge($extraData, ['badge' => $cnt]),
            ]);
        }

        foreach ($normalTargets as $uid) {
            $cnt = $unreadCountsByUser[$uid] ?? 1;
            $suffix = $cnt > 1 ? " ({$cnt} new)" : '';
            $nTitle = (($convType === 'dm')
                ? $senderName
                : ($convName !== '' ? "{$senderName} • #{$convName}" : "{$senderName} • Team Chat")) . $suffix;
            PushService::sendToUsers($conn, [$uid], 'chat_messages', $nTitle, $preview, $targetUrl, [
                'exclude_user_id' => $senderId,
                'tag'             => $tag,
                'urgency'         => 'high',
                'data'            => array_merge($extraData, ['badge' => $cnt]),
            ]);
        }
    }

    private static function processMentions(
        mysqli $conn,
        int $conversationId,
        int $messageId,
        int $senderId,
        string $body,
        string $convName
    ): array {
        if ($body === '' || strpos($body, '@') === false) {
            return [];
        }
        if (!preg_match_all('/@([a-zA-Z0-9_.\-]{2,50})/', $body, $matches)) {
            return [];
        }
        $tokens = array_unique(array_map('strtolower', $matches[1]));
        if (empty($tokens)) {
            return [];
        }

        $senderName = $_SESSION['name'] ?? ($_SESSION['username'] ?? 'A teammate');
        $snippet = mb_substr(preg_replace('/\s+/', ' ', $body), 0, 110);
        $notifTitle = "Mentioned in " . ($convName !== '' ? "#{$convName}" : "Team Chat");
        $notifMsg = "{$senderName}: {$snippet}";
        $notifLink = "team_chat.php?conv={$conversationId}&msg={$messageId}";
        $now = date('Y-m-d H:i:s');

        $mentionedUserIds = [];

        if (in_array('channel', $tokens, true) || in_array('here', $tokens, true)) {
            $mStmt = $conn->prepare("INSERT INTO `chat_mentions` (`message_id`, `conversation_id`, `mentioned_user_id`) VALUES (?, ?, 0)");
            if ($mStmt) {
                $mStmt->bind_param('ii', $messageId, $conversationId);
                $mStmt->execute();
                $mStmt->close();
            }
            $memRes = $conn->prepare("SELECT user_id FROM `chat_members` WHERE conversation_id = ? AND user_id <> ? AND notify_level <> 'muted'");
            if ($memRes) {
                $memRes->bind_param('ii', $conversationId, $senderId);
                $memRes->execute();
                $r = $memRes->get_result();
                while ($row = $r->fetch_assoc()) {
                    $mentionedUserIds[] = (int)$row['user_id'];
                }
                $memRes->close();
            }
        }

        // Resolve individual @username mentions among conversation members
        $userTokens = array_diff($tokens, ['channel', 'here']);
        if (!empty($userTokens)) {
            $uStmt = $conn->prepare("
                SELECT u.user_id, LOWER(u.username) AS uname
                FROM `chat_members` cm
                INNER JOIN `users` u ON u.user_id = cm.user_id
                WHERE cm.conversation_id = ? AND u.user_id <> ?
            ");
            if ($uStmt) {
                $uStmt->bind_param('ii', $conversationId, $senderId);
                $uStmt->execute();
                $res = $uStmt->get_result();
                while ($row = $res->fetch_assoc()) {
                    if (in_array($row['uname'], $userTokens, true)) {
                        $uid = (int)$row['user_id'];
                        $mentionedUserIds[] = $uid;
                        $insM = $conn->prepare("INSERT INTO `chat_mentions` (`message_id`, `conversation_id`, `mentioned_user_id`) VALUES (?, ?, ?)");
                        if ($insM) {
                            $insM->bind_param('iii', $messageId, $conversationId, $uid);
                            $insM->execute();
                            $insM->close();
                        }
                    }
                }
                $uStmt->close();
            }
        }

        // Insert into existing notifications bell table (if present)
        $mentionedUserIds = array_unique($mentionedUserIds);
        if (!empty($mentionedUserIds)) {
            $tblChk = @$conn->query("SHOW TABLES LIKE 'notifications'");
            if ($tblChk && $tblChk->num_rows > 0) {
                $nIns = @$conn->prepare("
                    INSERT INTO `notifications` (`type`, `title`, `message`, `link`, `reference_id`, `user_id`, `created_at`)
                    VALUES ('chat_mention', ?, ?, ?, ?, ?, ?)
                ");
                if ($nIns) {
                    foreach ($mentionedUserIds as $uid) {
                        $refStr = (string)$messageId;
                        $nIns->bind_param('ssssis', $notifTitle, $notifMsg, $notifLink, $refStr, $uid, $now);
                        @$nIns->execute();
                    }
                    $nIns->close();
                }
            }
        }

        return array_values($mentionedUserIds);
    }

    public static function insertSystemMessage(mysqli $conn, int $conversationId, int $actorId, string $text): int {
        $now = date('Y-m-d H:i:s');
        $stmt = $conn->prepare("
            INSERT INTO `chat_messages` (`conversation_id`, `sender_id`, `msg_type`, `body`, `created_at`, `updated_at`)
            VALUES (?, ?, 'system', ?, ?, ?)
        ");
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('iisss', $conversationId, $actorId, $text, $now, $now);
        $stmt->execute();
        $id = (int)$stmt->insert_id;
        $stmt->close();
        if ($id > 0) {
            $upd = $conn->prepare("UPDATE `chat_conversations` SET `last_message_id` = ?, `last_message_at` = ? WHERE `id` = ?");
            $upd->bind_param('isi', $id, $now, $conversationId);
            $upd->execute();
            $upd->close();
        }
        return $id;
    }

    public static function editMessage(mysqli $conn, int $messageId, int $userId, string $newBody): array {
        $newBody = trim($newBody);
        if ($newBody === '' || mb_strlen($newBody) > self::MAX_MESSAGE_LENGTH) {
            return ['ok' => false, 'message' => 'Message must be between 1 and 5,000 characters.'];
        }

        $stmt = $conn->prepare("SELECT conversation_id, sender_id, is_deleted, msg_type FROM `chat_messages` WHERE id = ? LIMIT 1");
        $stmt->bind_param('i', $messageId);
        $stmt->execute();
        $msg = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$msg || !empty($msg['is_deleted']) || $msg['msg_type'] === 'system') {
            return ['ok' => false, 'message' => 'Message cannot be edited.'];
        }
        if ((int)$msg['sender_id'] !== $userId) {
            return ['ok' => false, 'message' => 'You can only edit your own messages.'];
        }

        $now = date('Y-m-d H:i:s');
        $upd = $conn->prepare("UPDATE `chat_messages` SET `body` = ?, `is_edited` = 1, `edited_at` = ?, `updated_at` = ? WHERE `id` = ?");
        $upd->bind_param('sssi', $newBody, $now, $now, $messageId);
        $upd->execute();
        $upd->close();

        $convId = (int)$msg['conversation_id'];
        ChatBroadcaster::publish($conn, $convId, 'message_edited', $userId, [
            'message_id' => $messageId,
            'body'       => $newBody,
            'edited_at'  => $now,
        ]);

        return ['ok' => true, 'message_id' => $messageId, 'body' => $newBody, 'edited_at' => $now];
    }

    public static function deleteMessage(mysqli $conn, int $messageId, int $userId, string $role): array {
        $stmt = $conn->prepare("SELECT conversation_id, sender_id, is_deleted FROM `chat_messages` WHERE id = ? LIMIT 1");
        $stmt->bind_param('i', $messageId);
        $stmt->execute();
        $msg = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$msg || !empty($msg['is_deleted'])) {
            return ['ok' => false, 'message' => 'Message not found.'];
        }

        $convId = (int)$msg['conversation_id'];
        $membership = self::getMembership($conn, $convId, $userId);
        if (!$membership) {
            return ['ok' => false, 'message' => 'Access denied.'];
        }

        $canDelete = ((int)$msg['sender_id'] === $userId)
            || self::isSuperAdminRole($role)
            || in_array($membership['member_role'], ['owner', 'admin'], true);

        if (!$canDelete) {
            return ['ok' => false, 'message' => 'You do not have permission to delete this message.'];
        }

        $now = date('Y-m-d H:i:s');
        $upd = $conn->prepare("UPDATE `chat_messages` SET `is_deleted` = 1, `deleted_at` = ?, `is_pinned` = 0 WHERE `id` = ?");
        $upd->bind_param('si', $now, $messageId);
        $upd->execute();
        $upd->close();

        ChatBroadcaster::publish($conn, $convId, 'message_deleted', $userId, [
            'message_id' => $messageId,
        ]);

        if ((int)$msg['sender_id'] !== $userId && function_exists('logActivity')) {
            logActivity($conn, 'chat_moderate_delete', "Moderated/deleted chat message #{$messageId}", 'chat_message', $messageId);
        }

        return ['ok' => true, 'message_id' => $messageId];
    }

    public static function togglePinMessage(mysqli $conn, int $messageId, int $userId): array {
        $stmt = $conn->prepare("SELECT conversation_id, is_pinned, is_deleted FROM `chat_messages` WHERE id = ? LIMIT 1");
        $stmt->bind_param('i', $messageId);
        $stmt->execute();
        $msg = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$msg || !empty($msg['is_deleted'])) {
            return ['ok' => false, 'message' => 'Message not found.'];
        }
        $convId = (int)$msg['conversation_id'];
        if (!self::getMembership($conn, $convId, $userId)) {
            return ['ok' => false, 'message' => 'Access denied.'];
        }

        $newPinned = ((int)$msg['is_pinned'] === 1) ? 0 : 1;
        $upd = $conn->prepare("UPDATE `chat_messages` SET `is_pinned` = ? WHERE `id` = ?");
        $upd->bind_param('ii', $newPinned, $messageId);
        $upd->execute();
        $upd->close();

        ChatBroadcaster::publish($conn, $convId, 'message_pinned', $userId, [
            'message_id' => $messageId,
            'is_pinned'  => $newPinned,
        ]);

        return ['ok' => true, 'message_id' => $messageId, 'is_pinned' => $newPinned];
    }

    public static function toggleReaction(mysqli $conn, int $messageId, int $userId, string $emoji): array {
        $emoji = trim($emoji);
        if ($emoji === '' || mb_strlen($emoji) > 16) {
            return ['ok' => false, 'message' => 'Invalid reaction.'];
        }

        $stmt = $conn->prepare("SELECT conversation_id, is_deleted FROM `chat_messages` WHERE id = ? LIMIT 1");
        $stmt->bind_param('i', $messageId);
        $stmt->execute();
        $msg = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$msg || !empty($msg['is_deleted'])) {
            return ['ok' => false, 'message' => 'Message not found.'];
        }
        $convId = (int)$msg['conversation_id'];
        if (!self::getMembership($conn, $convId, $userId)) {
            return ['ok' => false, 'message' => 'Access denied.'];
        }

        $chk = $conn->prepare("SELECT 1 FROM `chat_reactions` WHERE message_id = ? AND user_id = ? AND emoji = ? LIMIT 1");
        $chk->bind_param('iis', $messageId, $userId, $emoji);
        $chk->execute();
        $exists = $chk->get_result()->num_rows > 0;
        $chk->close();

        if ($exists) {
            $del = $conn->prepare("DELETE FROM `chat_reactions` WHERE message_id = ? AND user_id = ? AND emoji = ?");
            $del->bind_param('iis', $messageId, $userId, $emoji);
            $del->execute();
            $del->close();
        } else {
            $ins = $conn->prepare("INSERT IGNORE INTO `chat_reactions` (`message_id`, `user_id`, `emoji`) VALUES (?, ?, ?)");
            $ins->bind_param('iis', $messageId, $userId, $emoji);
            $ins->execute();
            $ins->close();
        }

        // Rebuild grouped reactions for this message
        $map = [$messageId => ['is_deleted' => 0, 'attachments' => [], 'reactions' => []]];
        self::hydrateAttachmentsAndReactions($conn, $map, [$messageId], $userId);
        $reactions = $map[$messageId]['reactions'];

        // Broadcast raw reaction state (clients recalculate 'me' flag via actor or refetch)
        ChatBroadcaster::publish($conn, $convId, 'reaction_updated', $userId, [
            'message_id' => $messageId,
            'reactions'  => $reactions,
        ]);

        return ['ok' => true, 'message_id' => $messageId, 'reactions' => $reactions];
    }

    public static function markRead(mysqli $conn, int $conversationId, int $userId, int $lastMessageId = 0): array {
        $membership = self::getMembership($conn, $conversationId, $userId);
        if (!$membership) {
            return ['ok' => false, 'message' => 'Access denied.'];
        }

        if ($lastMessageId <= 0) {
            $mRes = $conn->prepare("SELECT COALESCE(MAX(id), 0) AS max_id FROM `chat_messages` WHERE conversation_id = ?");
            $mRes->bind_param('i', $conversationId);
            $mRes->execute();
            $lastMessageId = (int)($mRes->get_result()->fetch_assoc()['max_id'] ?? 0);
            $mRes->close();
        }

        $now = date('Y-m-d H:i:s');
        $upd = $conn->prepare("
            UPDATE `chat_members`
            SET `last_read_at` = IF(? > `last_read_message_id` OR `last_read_at` IS NULL, ?, `last_read_at`),
                `last_read_message_id` = GREATEST(`last_read_message_id`, ?)
            WHERE `conversation_id` = ? AND `user_id` = ?
        ");
        $upd->bind_param('isiii', $lastMessageId, $now, $lastMessageId, $conversationId, $userId);
        $upd->execute();
        $upd->close();

        // Mark mentions read for this user in this conversation
        $mUpd = $conn->prepare("UPDATE `chat_mentions` SET `is_read` = 1 WHERE `conversation_id` = ? AND `mentioned_user_id` = ? AND `is_read` = 0");
        if ($mUpd) {
            $mUpd->bind_param('ii', $conversationId, $userId);
            $mUpd->execute();
            $mUpd->close();
        }

        // Also silently mark matching in-app bell notifications for this conversation as read
        $likeLink = "team_chat.php?conv={$conversationId}&%";
        $nUpd = @$conn->prepare("UPDATE `notifications` SET `is_read` = 1 WHERE `type` = 'chat_mention' AND `user_id` = ? AND `is_read` = 0 AND `link` LIKE ?");
        if ($nUpd) {
            $nUpd->bind_param('is', $userId, $likeLink);
            @$nUpd->execute();
            $nUpd->close();
        }

        if ($lastMessageId > (int)$membership['last_read_message_id']) {
            ChatBroadcaster::publish($conn, $conversationId, 'read_receipt', $userId, [
                'user_id'              => $userId,
                'last_read_message_id' => $lastMessageId,
                'read_at'              => $now,
            ]);
        }

        return ['ok' => true, 'last_read_message_id' => $lastMessageId];
    }

    /**
     * Returns detailed read-receipt ("Seen by") information for a specific message
     * in group/channel/project conversations.
     */
    public static function getMessageInfo(mysqli $conn, int $messageId, int $viewerId): array {
        if ($messageId <= 0) {
            return ['ok' => false, 'message' => 'Invalid message ID.'];
        }

        $stmt = $conn->prepare("
            SELECT m.id, m.conversation_id, m.sender_id, m.msg_type, m.body,
                   m.is_edited, m.edited_at, m.is_deleted, m.created_at,
                   u.name AS sender_name, u.username AS sender_username,
                   c.type AS conv_type, c.name AS conv_name,
                   (SELECT COUNT(*) FROM `chat_attachments` a WHERE a.message_id = m.id) AS attachments_count
            FROM `chat_messages` m
            INNER JOIN `users` u ON u.user_id = m.sender_id
            INNER JOIN `chat_conversations` c ON c.id = m.conversation_id
            WHERE m.id = ?
            LIMIT 1
        ");
        if (!$stmt) {
            return ['ok' => false, 'message' => 'Database error.'];
        }
        $stmt->bind_param('i', $messageId);
        $stmt->execute();
        $msg = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$msg) {
            return ['ok' => false, 'message' => 'Message not found.'];
        }

        $convId = (int)$msg['conversation_id'];
        if (!self::getMembership($conn, $convId, $viewerId)) {
            return ['ok' => false, 'message' => 'Access denied.'];
        }

        $senderId = (int)$msg['sender_id'];
        if ($senderId !== $viewerId) {
            return ['ok' => false, 'message' => 'Message info is only available for your own messages.'];
        }
        $infoRoleSelect = self::userRoleSelectSql($conn, 'u', '');
        $memStmt = $conn->prepare("
            SELECT cm.user_id, cm.last_read_message_id, cm.last_read_at, cm.joined_at,
                   u.name, u.username, u.role{$infoRoleSelect},
                   p.status AS presence_status, p.last_seen_at
            FROM `chat_members` cm
            INNER JOIN `users` u ON u.user_id = cm.user_id
            LEFT JOIN `chat_presence` p ON p.user_id = u.user_id
            WHERE cm.conversation_id = ? AND cm.user_id <> ?
            ORDER BY (cm.last_read_message_id >= ?) DESC, cm.last_read_at DESC, u.name ASC
        ");
        if (!$memStmt) {
            return ['ok' => false, 'message' => 'Database error.'];
        }
        $memStmt->bind_param('iii', $convId, $senderId, $messageId);
        $memStmt->execute();
        $memRes = $memStmt->get_result();

        $seenBy = [];
        $notSeenBy = [];
        $now = time();

        while ($row = $memRes->fetch_assoc()) {
            $entry = [
                'user_id'    => (int)$row['user_id'],
                'name'       => (string)($row['name'] ?: $row['username']),
                'username'   => (string)$row['username'],
                'role_label' => self::resolveUserRoleLabel($conn, $row),
                'avatar'     => self::resolveUserAvatar($conn, $row),
                'presence'   => self::computeEffectivePresence($row['presence_status'] ?? null, $row['last_seen_at'] ?? null, $now),
                'seen_at'    => $row['last_read_at'] ? (string)$row['last_read_at'] : null,
            ];
            if ((int)$row['last_read_message_id'] >= $messageId) {
                $seenBy[] = $entry;
            } else {
                $entry['seen_at'] = null;
                $notSeenBy[] = $entry;
            }
        }
        $memStmt->close();

        return [
            'ok' => true,
            'message' => [
                'id'                => (int)$msg['id'],
                'conversation_id'   => $convId,
                'conv_type'         => (string)$msg['conv_type'],
                'conv_name'         => (string)($msg['conv_name'] ?? ''),
                'sender_id'         => $senderId,
                'sender_name'       => (string)($msg['sender_name'] ?: $msg['sender_username']),
                'body'              => !empty($msg['is_deleted']) ? '' : (string)($msg['body'] ?? ''),
                'is_edited'         => (int)$msg['is_edited'],
                'edited_at'         => $msg['edited_at'] ? (string)$msg['edited_at'] : null,
                'is_deleted'        => (int)$msg['is_deleted'],
                'attachments_count' => (int)$msg['attachments_count'],
                'created_at'        => (string)$msg['created_at'],
            ],
            'seen_by'          => $seenBy,
            'not_seen_by'      => $notSeenBy,
            'seen_count'       => count($seenBy),
            'total_recipients' => count($seenBy) + count($notSeenBy),
        ];
    }

    /**
     * Records which conversation the user is actively viewing in a focused tab (or clears it when 0).
     * Used by dispatchChatPush() to suppress redundant Web Push notifications while actively chatting.
     */
    public static function touchActiveConversation(mysqli $conn, int $userId, int $conversationId = 0): void {
        if ($userId <= 0) return;
        $now = date('Y-m-d H:i:s');
        $convVal = $conversationId > 0 ? $conversationId : null;
        $until   = $conversationId > 0 ? date('Y-m-d H:i:s', time() + 12) : null;

        try {
            $stmt = @$conn->prepare("
                INSERT INTO `chat_presence` (`user_id`, `status`, `active_conversation_id`, `active_until`, `last_seen_at`)
                VALUES (?, 'online', ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    `active_conversation_id` = VALUES(`active_conversation_id`),
                    `active_until` = VALUES(`active_until`),
                    `last_seen_at` = VALUES(`last_seen_at`)
            ");
            if ($stmt) {
                $stmt->bind_param('iiss', $userId, $convVal, $until, $now);
                @$stmt->execute();
                $stmt->close();
            }
        } catch (Throwable $e) {
            // Silently ignore if column is mid-migration
        }
    }

    public static function updatePresence(mysqli $conn, int $userId, ?string $status = null, ?string $customStatus = null): void {
        ensure_chat_schema($conn);
        $now = date('Y-m-d H:i:s');
        $validStatus = ($status !== null && in_array($status, ['online', 'away', 'busy', 'offline'], true)) ? $status : null;

        if ($validStatus !== null && $customStatus !== null) {
            $cs = mb_substr(trim($customStatus), 0, 100);
            $stmt = $conn->prepare("
                INSERT INTO `chat_presence` (`user_id`, `status`, `custom_status`, `last_seen_at`)
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE `status` = VALUES(`status`), `custom_status` = VALUES(`custom_status`), `last_seen_at` = VALUES(`last_seen_at`)
            ");
            $stmt->bind_param('isss', $userId, $validStatus, $cs, $now);
            $stmt->execute();
            $stmt->close();
        } elseif ($validStatus !== null) {
            $stmt = $conn->prepare("
                INSERT INTO `chat_presence` (`user_id`, `status`, `last_seen_at`)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE `status` = VALUES(`status`), `last_seen_at` = VALUES(`last_seen_at`)
            ");
            $stmt->bind_param('iss', $userId, $validStatus, $now);
            $stmt->execute();
            $stmt->close();
        } else {
            $stmt = $conn->prepare("
                INSERT INTO `chat_presence` (`user_id`, `status`, `last_seen_at`)
                VALUES (?, 'online', ?)
                ON DUPLICATE KEY UPDATE `last_seen_at` = VALUES(`last_seen_at`)
            ");
            $stmt->bind_param('is', $userId, $now);
            $stmt->execute();
            $stmt->close();
        }
    }

    public static function setTyping(mysqli $conn, int $userId, int $conversationId, bool $isTyping = true): void {
        $now = date('Y-m-d H:i:s');
        $until = $isTyping ? date('Y-m-d H:i:s', time() + 5) : null;
        $convVal = $isTyping ? $conversationId : null;

        $stmt = $conn->prepare("
            INSERT INTO `chat_presence` (`user_id`, `status`, `typing_conversation_id`, `typing_until`, `last_seen_at`)
            VALUES (?, 'online', ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                `typing_conversation_id` = VALUES(`typing_conversation_id`),
                `typing_until` = VALUES(`typing_until`),
                `last_seen_at` = VALUES(`last_seen_at`)
        ");
        if ($stmt) {
            $stmt->bind_param('iiss', $userId, $convVal, $until, $now);
            $stmt->execute();
            $stmt->close();
        }
    }

    /**
     * Returns currently typing users across the viewer's conversations.
     */
    public static function getActiveTypers(mysqli $conn, array $conversationIds, int $excludeUserId): array {
        if (empty($conversationIds)) {
            return [];
        }
        $in = implode(',', array_map('intval', $conversationIds));
        $sql = "
            SELECT p.typing_conversation_id AS conversation_id, u.user_id, u.name
            FROM `chat_presence` p
            INNER JOIN `users` u ON u.user_id = p.user_id
            WHERE p.typing_conversation_id IN ({$in})
              AND p.typing_until >= NOW()
              AND p.user_id <> {$excludeUserId}
        ";
        $res = @$conn->query($sql);
        $out = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $cid = (int)$row['conversation_id'];
                $out[$cid][] = [
                    'user_id' => (int)$row['user_id'],
                    'name'    => (string)$row['name'],
                ];
            }
        }
        return $out;
    }

    /**
     * Conversation details for right-hand drawer: members, pinned messages, shared files, and optional project metadata.
     */
    public static function getConversationDetails(mysqli $conn, int $conversationId, int $userId): array {
        $membership = self::getMembership($conn, $conversationId, $userId);
        if (!$membership) {
            return ['ok' => false, 'message' => 'Access denied.'];
        }

        // Members with live presence
        $detRoleSelect = self::userRoleSelectSql($conn, 'u', '');
        $memStmt = $conn->prepare("
            SELECT cm.user_id, cm.member_role, cm.last_read_message_id, cm.joined_at,
                   u.name, u.username, u.role{$detRoleSelect},
                   p.status AS presence_status, p.custom_status, p.last_seen_at
            FROM `chat_members` cm
            INNER JOIN `users` u ON u.user_id = cm.user_id
            LEFT JOIN `chat_presence` p ON p.user_id = u.user_id
            WHERE cm.conversation_id = ?
            ORDER BY FIELD(cm.member_role, 'owner', 'admin', 'member'), u.name ASC
        ");
        $memStmt->bind_param('i', $conversationId);
        $memStmt->execute();
        $memRes = $memStmt->get_result();
        $members = [];
        $now = time();
        while ($row = $memRes->fetch_assoc()) {
            $members[] = [
                'user_id'              => (int)$row['user_id'],
                'name'                 => (string)($row['name'] ?: $row['username']),
                'username'             => (string)$row['username'],
                'role'                 => strtolower((string)$row['role']),
                'role_label'           => self::resolveUserRoleLabel($conn, $row),
                'avatar'               => self::resolveUserAvatar($conn, $row),
                'member_role'          => (string)$row['member_role'],
                'last_read_message_id' => (int)$row['last_read_message_id'],
                'presence'             => self::computeEffectivePresence($row['presence_status'] ?? null, $row['last_seen_at'] ?? null, $now),
                'custom_status'        => (string)($row['custom_status'] ?? ''),
            ];
        }
        $memStmt->close();

        // Pinned messages
        $pinStmt = $conn->prepare("
            SELECT m.id, m.body, m.created_at, u.name AS sender_name
            FROM `chat_messages` m
            INNER JOIN `users` u ON u.user_id = m.sender_id
            WHERE m.conversation_id = ? AND m.is_pinned = 1 AND m.is_deleted = 0
            ORDER BY m.id DESC
            LIMIT 25
        ");
        $pinStmt->bind_param('i', $conversationId);
        $pinStmt->execute();
        $pinRes = $pinStmt->get_result();
        $pinned = [];
        while ($row = $pinRes->fetch_assoc()) {
            $pinned[] = [
                'id'          => (int)$row['id'],
                'body'        => (string)$row['body'],
                'sender_name' => (string)$row['sender_name'],
                'created_at'  => (string)$row['created_at'],
            ];
        }
        $pinStmt->close();

        // Shared files
        $fileStmt = $conn->prepare("
            SELECT a.id, a.message_id, a.original_name, a.mime_type, a.file_size, a.is_image, a.image_width, a.image_height, a.created_at, u.name AS uploader_name
            FROM `chat_attachments` a
            INNER JOIN `chat_messages` m ON m.id = a.message_id AND m.is_deleted = 0
            INNER JOIN `users` u ON u.user_id = a.uploaded_by
            WHERE a.conversation_id = ?
            ORDER BY a.id DESC
            LIMIT 40
        ");
        $fileStmt->bind_param('i', $conversationId);
        $fileStmt->execute();
        $fileRes = $fileStmt->get_result();
        $files = [];
        while ($row = $fileRes->fetch_assoc()) {
            $aid   = (int)$row['id'];
            $isImg = (int)$row['is_image'];
            $files[] = [
                'id'            => $aid,
                'message_id'    => (int)$row['message_id'],
                'original_name' => (string)$row['original_name'],
                'mime_type'     => (string)$row['mime_type'],
                'file_size'     => (int)$row['file_size'],
                'is_image'      => $isImg,
                'image_width'   => isset($row['image_width']) && $row['image_width'] !== null ? (int)$row['image_width'] : null,
                'image_height'  => isset($row['image_height']) && $row['image_height'] !== null ? (int)$row['image_height'] : null,
                'uploader_name' => (string)$row['uploader_name'],
                'created_at'    => (string)$row['created_at'],
                'url'           => 'chat_attachment.php?id=' . $aid,
                'inline_url'    => 'chat_attachment.php?id=' . $aid . '&inline=1',
                'thumb_url'     => $isImg ? ('chat_attachment.php?id=' . $aid . '&inline=1&thumb=1') : null,
                'view_url'      => $isImg ? ('chat_attachment.php?id=' . $aid . '&inline=1&view=1') : null,
            ];
        }
        $fileStmt->close();

        // Optional linked project info
        $project = null;
        if (!empty($membership['project_id'])) {
            $pStmt = @$conn->prepare("SELECT id, project_name, status, progress, priority FROM `projects` WHERE id = ? LIMIT 1");
            if ($pStmt) {
                $pid = (int)$membership['project_id'];
                $pStmt->bind_param('i', $pid);
                $pStmt->execute();
                if ($pr = $pStmt->get_result()->fetch_assoc()) {
                    $project = [
                        'id'           => (int)$pr['id'],
                        'project_name' => (string)$pr['project_name'],
                        'status'       => (string)$pr['status'],
                        'progress'     => (int)($pr['progress'] ?? 0),
                        'priority'     => (string)($pr['priority'] ?? 'Medium'),
                        'url'          => 'project_details.php?id=' . (int)$pr['id'],
                    ];
                }
                $pStmt->close();
            }
        }

        return [
            'ok'      => true,
            'members' => $members,
            'pinned'  => $pinned,
            'files'   => $files,
            'project' => $project,
        ];
    }

    /**
     * Searches messages across all conversations the user is a member of (or within one conversation).
     */
    public static function searchMessages(mysqli $conn, int $userId, string $query, int $conversationId = 0): array {
        $query = trim($query);
        if (mb_strlen($query) < 2) {
            return [];
        }

        $like = '%' . $query . '%';
        if ($conversationId > 0) {
            if (!self::getMembership($conn, $conversationId, $userId)) {
                return [];
            }
            $stmt = $conn->prepare("
                SELECT m.id, m.conversation_id, m.body, m.created_at, u.name AS sender_name, c.name AS conv_name, c.type AS conv_type
                FROM `chat_messages` m
                INNER JOIN `users` u ON u.user_id = m.sender_id
                INNER JOIN `chat_conversations` c ON c.id = m.conversation_id
                WHERE m.conversation_id = ?
                  AND m.is_deleted = 0
                  AND m.body LIKE ?
                ORDER BY m.id DESC
                LIMIT 30
            ");
            $stmt->bind_param('is', $conversationId, $like);
        } else {
            $stmt = $conn->prepare("
                SELECT m.id, m.conversation_id, m.body, m.created_at, u.name AS sender_name, c.name AS conv_name, c.type AS conv_type
                FROM `chat_messages` m
                INNER JOIN `chat_members` cm ON cm.conversation_id = m.conversation_id AND cm.user_id = ?
                INNER JOIN `users` u ON u.user_id = m.sender_id
                INNER JOIN `chat_conversations` c ON c.id = m.conversation_id AND c.is_archived = 0
                WHERE m.is_deleted = 0
                  AND m.body LIKE ?
                ORDER BY m.id DESC
                LIMIT 35
            ");
            $stmt->bind_param('is', $userId, $like);
        }

        if (!$stmt) {
            return [];
        }
        $stmt->execute();
        $res = $stmt->get_result();
        $results = [];
        while ($row = $res->fetch_assoc()) {
            $results[] = [
                'id'              => (int)$row['id'],
                'conversation_id' => (int)$row['conversation_id'],
                'conv_name'       => (string)($row['conv_name'] ?: ($row['conv_type'] === 'dm' ? 'Direct Message' : 'Channel')),
                'conv_type'       => (string)$row['conv_type'],
                'sender_name'     => (string)$row['sender_name'],
                'body'            => mb_substr((string)$row['body'], 0, 180),
                'created_at'      => (string)$row['created_at'],
            ];
        }
        $stmt->close();
        return $results;
    }

    /**
     * Soft-deletes (archives) a group chat or custom channel.
     * Allowed for the conversation owner/creator or Super Admin.
     * Default channels (#general, #announcements) and 1-on-1 DMs cannot be deleted.
     */
    public static function deleteConversation(mysqli $conn, int $conversationId, int $userId, string $role): array {
        if ($conversationId <= 0) {
            return ['ok' => false, 'message' => 'Invalid conversation ID.'];
        }

        $stmt = $conn->prepare("
            SELECT c.id, c.type, c.name, c.is_default, c.is_archived, c.created_by, cm.member_role
            FROM `chat_conversations` c
            LEFT JOIN `chat_members` cm ON cm.conversation_id = c.id AND cm.user_id = ?
            WHERE c.id = ?
            LIMIT 1
        ");
        if (!$stmt) {
            return ['ok' => false, 'message' => 'Database error.'];
        }
        $stmt->bind_param('ii', $userId, $conversationId);
        $stmt->execute();
        $conv = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$conv || !empty($conv['is_archived'])) {
            return ['ok' => false, 'message' => 'Conversation not found.'];
        }
        if (!empty($conv['is_default'])) {
            return ['ok' => false, 'message' => 'Default company channels cannot be deleted.'];
        }
        if ($conv['type'] === 'dm') {
            return ['ok' => false, 'message' => 'Direct messages cannot be deleted.'];
        }

        $isOwner = (($conv['member_role'] ?? '') === 'owner') || ((int)($conv['created_by'] ?? 0) === $userId);
        if (!$isOwner && !self::isSuperAdminRole($role)) {
            return ['ok' => false, 'message' => 'Only the creator/owner or a Super Admin can delete this ' . ($conv['type'] === 'group' ? 'group.' : 'channel.')];
        }

        $upd = $conn->prepare("UPDATE `chat_conversations` SET `is_archived` = 1, `slug` = NULL WHERE `id` = ?");
        if (!$upd) {
            return ['ok' => false, 'message' => 'Failed to delete conversation.'];
        }
        $upd->bind_param('i', $conversationId);
        $ok = $upd->execute();
        $upd->close();

        if (!$ok) {
            return ['ok' => false, 'message' => 'Failed to delete conversation.'];
        }

        ChatBroadcaster::publish($conn, 0, 'conversation_deleted', $userId, [
            'conversation_id' => $conversationId,
            'name'            => (string)($conv['name'] ?? ''),
            'type'            => (string)$conv['type'],
        ]);

        if (function_exists('logActivity')) {
            $kind = $conv['type'] === 'group' ? 'group' : 'channel';
            logActivity($conn, 'chat_delete_conversation', "Deleted team chat {$kind} \"{$conv['name']}\"", 'chat_conversation', $conversationId);
        }

        return ['ok' => true, 'conversation_id' => $conversationId];
    }

    /**
     * Lists active projects so staff can optionally create a project-linked channel.
     */
    public static function getActiveProjects(mysqli $conn): array {
        $res = @$conn->query("SELECT id, project_name, status FROM `projects` ORDER BY id DESC LIMIT 60");
        $projects = [];
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $projects[] = [
                    'id'           => (int)$r['id'],
                    'project_name' => (string)$r['project_name'],
                    'status'       => (string)($r['status'] ?? ''),
                ];
            }
        }
        return $projects;
    }
}
