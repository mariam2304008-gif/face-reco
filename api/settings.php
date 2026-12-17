<?php
declare(strict_types=1);

header('Content-Type: application/json');
require_once __DIR__ . '/../controllers/AdminGuard.php';
require_once __DIR__ . '/../controllers/SettingsController.php';
require_once __DIR__ . '/../models/AdminSupport.php';

// System settings are admin-only (reads AND writes).
// CSRF header is not required here so the existing SystemSettings.js keeps working unchanged;
// POSTs must be application/json, which a cross-site form cannot send.
$admin = AdminGuard::requireAdmin(false, true);

$controller = new SettingsController();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'POST') {
    $input = AdminGuard::input();
    $result = $controller->save($input);
    if (!empty($result['success'])) {
        SystemLog::write(Database::getInstance()->getConnection(), 'info', 'Settings', 'System settings updated by ' . $admin['full_name']);
    }
    echo json_encode($result);
    exit;
}

echo json_encode($controller->fetch());
