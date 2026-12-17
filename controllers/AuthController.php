<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/User.php';

class AuthController
{
    private User $userModel;

    public function __construct()
    {
        $this->userModel = new User();
    }

    private function resolveRoleFromEmail(string $email): ?string
    {
        // Must be a valid @miuegypt.edu.eg email starting with letters
        if (!preg_match('/^[a-zA-Z]+[a-zA-Z0-9._-]*@miuegypt\.edu\.eg$/', $email)) {
            return null;
        }
        // Student: ends with exactly 7 digits before @ (e.g., reem2304178@miuegypt.edu.eg)
        if (preg_match('/^[a-zA-Z]+\d{7}@miuegypt\.edu\.eg$/', $email)) {
            return 'student';
        }
        // Admin: any other valid @miuegypt.edu.eg email (e.g., mohamed@miuegypt.edu.eg or ahmedhany61@miuegypt.edu.eg)
        return 'admin';
    }

    public function login(array $data): array
    {
        $email = strtolower(trim($data['email'] ?? ''));
        $password = $data['password'] ?? '';

        if ($email === '' || $password === '') {
            return ['success' => false, 'message' => 'Email and password are required.'];
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Invalid email format. Use organization email.'];
        }

        $role = $this->resolveRoleFromEmail($email);
        if ($role === null) {
            return [
                'success' => false,
                'message' => 'Invalid email format. Use organization email.'
            ];
        }

        $user = $this->userModel->findByEmail($email);

        if (!$user) {
            return ['success' => false, 'message' => 'Account not found. Please sign up first.'];
        }

        if (!password_verify($password, $user['password_hash'])) {
            return ['success' => false, 'message' => 'Incorrect password for this account.'];
        }

        if ($user['status'] === 'suspended') {
            return ['success' => false, 'message' => 'Your account is suspended. Contact administration.'];
        }

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        session_regenerate_id(true);

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        session_regenerate_id(true);
        $_SESSION['user_id']       = $user['id'];
        $_SESSION['university_id'] = $user['university_id'];
        $_SESSION['full_name']     = $user['full_name'];
        $_SESSION['role']          = $user['role'];
        $_SESSION['department']    = $user['department'];

        if ($user['role'] === 'student') {
            $_SESSION['student_id'] = (int)$user['id'];
        }

        $this->userModel->updateLastActive((int)$user['id']);

        return [
            'success'  => true,
            'role'     => $user['role'],
            'redirect' => $user['role'] === 'admin' ? 'AdminDash.html' : 'Userdash.html',
            'user'     => [
                'id'            => $user['id'],
                'university_id' => $user['university_id'],
                'full_name'     => $user['full_name'],
                'department'    => $user['department']
            ]
        ];
    }

    public function register(array $data): array
    {
        $fullName = trim($data['full_name'] ?? '');
        $email    = strtolower(trim($data['email'] ?? ''));
        $password = $data['password'] ?? '';
        $dept     = trim($data['department'] ?? 'Computer Science');

        if ($fullName === '' || $email === '' || $password === '') {
            return ['success' => false, 'message' => 'All fields are required.'];
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Invalid email format. Use organization email.'];
        }
        if (strlen($password) < 8) {
            return ['success' => false, 'message' => 'Password must be at least 8 characters.'];
        }

        $role = $this->resolveRoleFromEmail($email);
        if ($role === null) {
            return [
                'success' => false,
                'message' => 'Invalid email format. Use organization email.'
            ];
        }

        if ($this->userModel->findByEmail($email)) {
            return ['success' => false, 'message' => 'An account with this email already exists.'];
        }

        // Extract the 7-digit ID from student email if not explicitly passed
        preg_match('/\d{7}/', strstr($email, '@', true), $matches);
        $uniId = trim($data['university_id'] ?? '') ?: ($matches[0] ?? ('ADM' . random_int(100, 999)));

        $newId = $this->userModel->create($uniId, $fullName, $email, $password, $dept, $role);

        return [
            'success'  => true,
            'role'     => $role,
            'redirect' => 'Login.html',
            'user_id'  => $newId
        ];
    }

    public function logout(): array
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        session_unset();
        session_destroy();
        return ['success' => true];
    }
}
