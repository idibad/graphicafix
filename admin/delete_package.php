<?php
include 'dashboard_header.php';

if (!gfx_can_manage_services($role)) {
    header("Location: manage_services.php?error=unauthorized");
    exit;
}

gfx_require_csrf(false, 'manage_services.php?error=csrf', true);

$package_id = intval($_POST['id'] ?? $_GET['id'] ?? 0);
$service_id = intval($_POST['service_id'] ?? $_GET['service_id'] ?? 0);

if (!$package_id) {
    echo "<script>alert('Invalid package ID.');window.location='manage_services.php';</script>";
    exit;
}

// Verify package exists and belongs to the given service
$stmt = $conn->prepare("SELECT id, name, service_id FROM service_packages WHERE id = ?");
$stmt->bind_param("i", $package_id);
$stmt->execute();
$package = $stmt->get_result()->fetch_assoc();

if (!$package) {
    echo "<script>alert('Package not found.');window.location='manage_services.php';</script>";
    exit;
}

// Use service_id from DB record (not just URL param) for security
$service_id = $package['service_id'];

// 1. Delete package features
$stmt = $conn->prepare("DELETE FROM service_package_features WHERE package_id = ?");
$stmt->bind_param("i", $package_id);
$stmt->execute();

// 2. Delete the package
$stmt = $conn->prepare("DELETE FROM service_packages WHERE id = ?");
$stmt->bind_param("i", $package_id);
$stmt->execute();

logActivity($conn, 'delete_package', "Deleted package #$package_id ('" . addslashes($package['name']) . "') for service #$service_id", 'package', $package_id);

if ($conn->affected_rows >= 0) {
    echo "<script>alert('Package \"" . addslashes($package['name']) . "\" has been deleted successfully.');window.location='service_details.php?id={$service_id}';</script>";
} else {
    echo "<script>alert('Something went wrong. Please try again.');window.location='service_details.php?id={$service_id}';</script>";
}
exit;
?>
