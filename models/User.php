<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/Database.php';

class User {
    private PDO $db;

    public function __construct() {
        $this->db = Database::getInstance()->getConnection();
    }

    public function findByEmail(string $email): ?array {
        $stmt = $this->db->prepare("SELECT * FROM users WHERE email = :email LIMIT 1");
        $stmt->execute([':email' => $email]);
        $user = $stmt->fetch();
        return $user ?: null;
    }

    public function updateLastActive(int $id): void {
        $stmt = $this->db->prepare("UPDATE users SET last_active = NOW() WHERE id = :id");
        $stmt->execute([':id' => $id]);
    }

    public function create(string $uniId, string $name, string $email, string $password, string $dept, string $role = 'student'): int {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $this->db->prepare(
            "INSERT INTO users (university_id, full_name, email, password_hash, role, department)
             VALUES (:uid, :name, :email, :hash, :role, :dept)"
        );
        $stmt->execute([
            ':uid'   => $uniId,
            ':name'  => $name,
            ':email' => $email,
            ':hash'  => $hash,
            ':role'  => $role,
            ':dept'  => $dept
        ]);
        return (int)$this->db->lastInsertId();
    }
}