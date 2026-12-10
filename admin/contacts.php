<?php
require_once __DIR__ . '/../core/config.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$role = strtolower($_SESSION['role'] ?? '');
if (!gfx_has_module_access($role, 'inquiries')) {
    header("Location: index.php?error=unauthorized");
    exit;
}

header("Location: messages.php");
exit;
