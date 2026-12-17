<?php
require_once __DIR__ . '/common.php';

$u = require_login();
session_write_close();

$aud = $u['role'] === 'admin' ? 'admin' : 'student';
// announcements (user_id NULL) count as read once this student has a read-receipt row (api/student.php)
$st = db()->prepare("SELECT COUNT(*) FROM alerts a
                     WHERE a.is_read = 0 AND a.audience = ? AND (a.user_id = ? OR a.user_id IS NULL)
                       AND NOT EXISTS (SELECT 1 FROM alerts r WHERE r.audience = 'student'
                                       AND r.ref_key = CONCAT('read-', a.id, '-', ?))");
$st->execute([$aud, $u['id'], $u['id']]);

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