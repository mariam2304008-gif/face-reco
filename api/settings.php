<?php
declare(strict_types=1);

header('Content-Type: application/json');
require_once __DIR__ . '/../controllers/SettingsController.php';

$controller = new SettingsController();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    echo json_encode($controller->save($input));
    exit;
}

echo json_encode($controller->fetch());