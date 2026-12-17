<?php
require_once __DIR__ . '/common.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST only.', 405);

$d     = body();
$name  = trim($d['full_name'] ?? '');
$sid   = trim($d['university_id'] ?? '');
$email = strtolower(trim($d['email'] ?? ''));
$dept  = $d['department'] ?? '';
$pass  = $d['password'] ?? '';
$conf  = $d['confirm'] ?? '';

if (mb_strlen($name) < 3 || !preg_match("/^[\p{L}\s'-]+$/u", $name))
    fail('Please enter your full name (letters only).', 422, ['field' => 'name']);
if (!preg_match('#^\d{4}/\d{5}$#', $sid))
    fail('Use the format 2024/01693.', 422, ['field' => 'student-id']);
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !str_ends_with($email, ALLOWED_EMAIL_DOMAIN))
    fail('Use your university email (' . ALLOWED_EMAIL_DOMAIN . ').', 422, ['field' => 'email']);
if (!in_array($dept, FACULTIES, true))
    fail('Please select your faculty.', 422, ['field' => 'department']);
if (strlen($pass) < 8 || !preg_match('/[A-Za-z]/', $pass) || !preg_match('/\d/', $pass))
    fail('Password must be 8+ characters with a letter and a number.', 422, ['field' => 'password']);
if ($pass !== $conf)
    fail('Passwords do not match.', 422, ['field' => 'confirm']);
if (empty($d['consent']))
    fail('You must agree to continue.', 422, ['field' => 'consent']);

$chk = db()->prepare('SELECT email FROM users WHERE email = ? OR university_id = ?');
$chk->execute([$email, $sid]);
if ($row = $chk->fetch()) {
    $isEmail = ($row['email'] === $email);
    fail($isEmail ? 'This email is already registered.' : 'This student ID is already registered.',
         409, ['field' => $isEmail ? 'email' : 'student-id']);
}

try {
    db()->prepare('INSERT INTO users (university_id, full_name, email, password_hash, role, department, face_enrolled)
                   VALUES (?, ?, ?, ?, "student", ?, 0)')
        ->execute([$sid, $name, $email, password_hash($pass, PASSWORD_DEFAULT), $dept]);
} catch (PDOException $e) {
    if ($e->getCode() === '23000') fail('Account already exists.', 409);
    throw $e;
}

// Log in with the SAME session keys the login code uses
session_regenerate_id(true);
$id = (int)db()->lastInsertId();
$_SESSION['user_id']       = $id;
$_SESSION['university_id'] = $sid;
$_SESSION['full_name']     = $name;
$_SESSION['role']          = 'student';
$_SESSION['department']    = $dept;
$_SESSION['student_id'] = $id;

out(['success' => true, 'redirect' => 'RegFace.html', 'user' => [
    'id' => $id, 'university_id' => $sid, 'full_name' => $name, 'email' => $email,
    'role' => 'student', 'department' => $dept, 'face_enrolled' => 0
]]);