<?php
declare(strict_types=1);

/** Append-only system event log (system_logs table). */
final class SystemLog
{
    public const LEVELS = ['success', 'info', 'warn', 'error'];

    public static function write(PDO $db, string $level, string $source, string $message): void
    {
        if (!in_array($level, self::LEVELS, true)) {
            $level = 'info';
        }
        $stmt = $db->prepare('INSERT INTO system_logs (level, source, message) VALUES (?, ?, ?)');
        $stmt->execute([$level, mb_substr($source, 0, 40), mb_substr($message, 0, 255)]);
    }
}

/** Camera / facial-recognition health, derived from the cameras table. */
final class Camera
{
    public static function health(PDO $db): array
    {
        $rows = $db->query('SELECT room, online FROM cameras ORDER BY code')->fetchAll();
        $offline = [];
        foreach ($rows as $row) {
            if (!(int)$row['online']) {
                $offline[] = $row['room'];
            }
        }
        $state = count($offline) === 0 ? 'operational' : (count($offline) <= 2 ? 'degraded' : 'outage');
        $labels = ['operational' => 'Operational', 'degraded' => 'Degraded', 'outage' => 'Major outage'];
        return [
            'state'        => $state,
            'label'        => $labels[$state],
            'online'       => count($rows) - count($offline),
            'total'        => count($rows),
            'offlineRooms' => $offline,
        ];
    }
}

/** Correction-request service level: 48h to resolve, "due soon" inside the last 24h. */
final class Sla
{
    public const HOURS = 48;
    public const WARNING_HOURS = 24;

    public static function info(int $elapsedSeconds): array
    {
        $remaining = self::HOURS * 3600 - $elapsedSeconds;
        $state = $remaining < 0 ? 'breached' : ($remaining <= self::WARNING_HOURS * 3600 ? 'warning' : 'ok');
        return ['state' => $state, 'remainingSeconds' => $remaining];
    }
}
