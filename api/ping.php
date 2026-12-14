<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/Database.php';
header('Content-Type: application/json; charset=utf-8');
try {
    $db = Database::getInstance()->getConnection();
    $db->query('SELECT 1');
    echo json_encode(['success' => true, 'data' => ['status' => 'connected']]);
} catch (Throwable $e) {
    http_response_code(503);
    echo json_encode(['success' => false, 'error' => ['message' => 'Database unavailable']]);
}
