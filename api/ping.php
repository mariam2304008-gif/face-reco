<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../config/Database.php';

$db = Database::getInstance()->getConnection();
$stmt = $db->query("SELECT COUNT(*) AS total FROM courses");
echo json_encode(['status' => 'connected', 'courses_loaded' => $stmt->fetch()['total']]);