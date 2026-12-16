<?php
require_once __DIR__ . '/common.php';

$u = require_login();
session_write_close();

$aud = $u['role'] === 'admin' ? 'admin' : 'student';
$st = db()->prepare('SELECT COUNT(*) FROM alerts
                     WHERE is_read = 0 AND audience = ? AND (user_id = ? OR user_id IS NULL)');
$st->execute([$aud, $u['id']]);

out([
    'success' => true,
    'unread_alerts' => (int)$st->fetchColumn(),
    'user' => [
        'id' => (int)$u['id'], 'university_id' => $u['university_id'],
        'full_name' => $u['full_name'], 'email' => $u['email'],
        'role' => $u['role'], 'department' => $u['department'],
        'face_enrolled' => (int)$u['face_enrolled'],
    ],
]);