<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/Database.php';

class Settings {
    private PDO $db;

    public function __construct() {
        $this->db = Database::getInstance()->getConnection();
    }

    public function getSettings(): array {
        $stmt = $this->db->query("SELECT * FROM system_settings WHERE id = 1 LIMIT 1");
        $row = $stmt->fetch();

        if (!$row) {
            $this->db->exec("INSERT INTO system_settings (id) VALUES (1)");
            $stmt = $this->db->query("SELECT * FROM system_settings WHERE id = 1 LIMIT 1");
            $row = $stmt->fetch();
        }

        return $row;
    }

    public function updateSettings(array $data): bool {
        $sql = "UPDATE system_settings SET
                    camera_source        = :camera_source,
                    resolution           = :resolution,
                    fps                  = :fps,
                    confidence_threshold = :confidence_threshold,
                    liveness_enabled     = :liveness_enabled,
                    late_cutoff          = :late_cutoff,
                    absent_cutoff        = :absent_cutoff,
                    operating_mode       = :operating_mode
                WHERE id = 1";

        $stmt = $this->db->prepare($sql);
        return $stmt->execute([
            ':camera_source'        => $data['camera_source'],
            ':resolution'           => $data['resolution'],
            ':fps'                  => (int)$data['fps'],
            ':confidence_threshold' => (int)$data['confidence_threshold'],
            ':liveness_enabled'     => (int)$data['liveness_enabled'],
            ':late_cutoff'          => (int)$data['late_cutoff'],
            ':absent_cutoff'        => (int)$data['absent_cutoff'],
            ':operating_mode'       => $data['operating_mode'],
        ]);
    }
}