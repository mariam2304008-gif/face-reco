<?php
declare(strict_types=1);

class Database {
    private static ?Database $instance = null;
    private PDO $conn;

    private string $host;
    private string $db;
    private string $user;
    private string $pass;

    private function __construct() {
        $this->host = getenv('CAMPUSLENS_DB_HOST') ?: '127.0.0.1';
        $this->db = getenv('CAMPUSLENS_DB_NAME') ?: 'campuslens';
        $this->user = getenv('CAMPUSLENS_DB_USER') ?: 'root';
        $this->pass = getenv('CAMPUSLENS_DB_PASS') ?: '';
        $dsn = "mysql:host={$this->host};dbname={$this->db};charset=utf8mb4";
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        $this->conn = new PDO($dsn, $this->user, $this->pass, $options);
    }

    private function __clone() {}

    public static function getInstance(): Database {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function getConnection(): PDO {
        return $this->conn;
    }
}
