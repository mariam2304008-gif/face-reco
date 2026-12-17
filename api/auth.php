<?php
declare(strict_types=1);

header('Content-Type: application/json');
header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
require_once __DIR__ . '/../controllers/AuthController.php';

$input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
$action = $input['action'] ?? 'login';

$auth = new AuthController();

if ($action === 'logout') {
    echo json_encode($auth->logout());
    exit;
}

if ($action === 'session') {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (!isset($_SESSION['user_id'])) {
        echo json_encode(['authenticated' => false]);
    } else {
        echo json_encode([
            'authenticated' => true,
            'user_id'       => $_SESSION['user_id'],
            'university_id' => $_SESSION['university_id'],
            'full_name'     => $_SESSION['full_name'],
            'role'          => $_SESSION['role'],
            'department'    => $_SESSION['department']
        ]);
    }
    exit;
}

if ($action === 'register') {
    echo json_encode($auth->register($input));
    exit;
}

echo json_encode($auth->login($input));