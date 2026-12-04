<?php
/**
 * chat.php — Legacy Group Chat entry point
 * Redirects authenticated internal staff to the new Real-Time Team Chat workspace.
 */
require_once __DIR__ . '/core/config.php';
require_once __DIR__ . '/core/chat/ChatService.php';

if (empty($_SESSION['user_id']) && empty($_SESSION['username'])) {
    header('Location: ' . BASE_URL . 'admin/login.php');
    exit();
}

$role = strtolower(trim((string)($_SESSION['role'] ?? '')));
if (ChatService::isInternalStaffRole($role)) {
    header('Location: ' . BASE_URL . 'admin/team_chat.php');
    exit();
}

header('Location: ' . BASE_URL . 'admin/index.php?error=unauthorized');
exit();
