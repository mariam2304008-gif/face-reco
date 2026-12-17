<?php
declare(strict_types=1);

require_once __DIR__ . '/AdminGuard.php';
require_once __DIR__ . '/../models/AdminSupport.php';

/** MangAlerts.html: admin alert feed, student broadcasts and the system event log. */
final class AdminAlertsController
{
    private const PRIORITY_TYPE = ['normal' => 'info', 'urgent' => 'reminder', 'emergency' => 'emergency'];

    public function __construct(private PDO $db, private array $admin) {}

    /** GET ?action=alerts */
    public function overview(): array
    {
        $this->syncRequestAlerts();

        $alerts = array_map(static function (array $r): array {
            $ref = null;
            if (preg_match('/^(req|sla)-(\d+)$/', (string)$r['ref_key'], $m)) {
                $ref = ['kind' => $m[1], 'requestId' => (int)$m[2]];
            }
            return [
                'id' => (int)$r['id'], 'type' => $r['type'], 'title' => $r['title'], 'message' => $r['message'],
                'unread' => !(int)$r['is_read'], 'time' => (int)$r['time_ms'], 'ageSeconds' => (int)$r['age_seconds'], 'ref' => $ref,
            ];
        }, $this->db->query(
            "SELECT id, type, title, message, is_read, ref_key, UNIX_TIMESTAMP(created_at) * 1000 AS time_ms,
                    TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_seconds
             FROM alerts WHERE audience = 'admin' ORDER BY created_at DESC, id DESC LIMIT 50"
        )->fetchAll());

        $announcements = array_map(static fn(array $r): array => [
            'id' => (int)$r['id'], 'title' => $r['title'], 'message' => $r['message'],
            'priority' => $r['priority'] ?? 'normal', 'time' => (int)$r['time_ms'],
            'ageSeconds' => (int)$r['age_seconds'], 'author' => $r['author'] ?? 'Admin',
        ], $this->db->query(
            "SELECT a.id, a.title, a.message, a.priority, UNIX_TIMESTAMP(a.created_at) * 1000 AS time_ms,
                    TIMESTAMPDIFF(SECOND, a.created_at, NOW()) AS age_seconds, u.full_name AS author
             FROM alerts a LEFT JOIN users u ON u.id = a.created_by
             WHERE a.audience = 'student' AND a.user_id IS NULL AND a.created_by IS NOT NULL
             ORDER BY a.created_at DESC, a.id DESC LIMIT 20"
        )->fetchAll());

        $sent = (int)$this->db->query(
            "SELECT COUNT(*) FROM alerts WHERE audience = 'student' AND user_id IS NULL AND created_by IS NOT NULL"
        )->fetchColumn();

        $issues = ['warn' => 0, 'error' => 0];
        foreach ($this->db->query(
            "SELECT level, COUNT(*) AS n FROM system_logs
             WHERE level IN ('warn','error') AND created_at >= NOW() - INTERVAL 24 HOUR GROUP BY level"
        )->fetchAll() as $r) {
            $issues[$r['level']] = (int)$r['n'];
        }

        return [
            'summary' => [
                'announcementsSent' => $sent,
                'unreadAlerts'      => count(array_filter($alerts, static fn($a) => $a['unread'])),
                'totalAlerts'       => count($alerts),
                'issues24h'         => ['warnings' => $issues['warn'], 'errors' => $issues['error']],
                'cameras'           => Camera::health($this->db),
            ],
            'alerts'        => $alerts,
            'announcements' => array_slice($announcements, 0, 6),
        ];
    }

    /** POST ?action=announce   body: {title, message, priority: normal|urgent|emergency} */
    public function announce(): array
    {
        $in = AdminGuard::input();
        $title = trim((string)($in['title'] ?? ''));
        $message = trim((string)($in['message'] ?? ''));
        $priority = (string)($in['priority'] ?? 'normal');

        if (mb_strlen($title) < 3 || mb_strlen($title) > 150) {
            AdminGuard::fail(422, 'Add a short title (3 to 150 characters).', 'title');
        }
        if (mb_strlen($message) < 10 || mb_strlen($message) > 1000) {
            AdminGuard::fail(422, 'Write a little more detail (10 to 1000 characters).', 'message');
        }
        if (!isset(self::PRIORITY_TYPE[$priority])) {
            AdminGuard::fail(422, 'Priority must be normal, urgent or emergency.', 'priority');
        }

        // user_id NULL + audience 'student' = broadcast to every student (see STUDENT_BACKEND_SETUP.md on read state).
        $this->db->prepare(
            "INSERT INTO alerts (user_id, audience, type, title, message, tag, is_read, priority, created_by)
             VALUES (NULL, 'student', ?, ?, ?, ?, 0, ?, ?)"
        )->execute([
            self::PRIORITY_TYPE[$priority], $title, $message,
            $priority === 'emergency' ? 'Emergency alert' : 'Campus announcement',
            $priority, $this->admin['id'],
        ]);
        $id = (int)$this->db->lastInsertId();

        SystemLog::write($this->db, $priority === 'emergency' ? 'warn' : 'success', 'Announcements',
            ($priority === 'emergency' ? 'EMERGENCY alert “' : 'Announcement “') . $title . '” sent to all students by ' . $this->admin['full_name']);

        return ['id' => $id, 'priority' => $priority];
    }

    /** POST ?action=alert-read   body: {id} or {all: true} */
    public function markRead(): array
    {
        $in = AdminGuard::input();
        if (!empty($in['all'])) {
            $stmt = $this->db->prepare("UPDATE alerts SET is_read = 1 WHERE audience = 'admin' AND is_read = 0");
            $stmt->execute();
            return ['updated' => $stmt->rowCount()];
        }
        $id = AdminGuard::intId($in['id'] ?? null);
        $stmt = $this->db->prepare("UPDATE alerts SET is_read = 1 WHERE audience = 'admin' AND id = ?");
        $stmt->execute([$id]);
        return ['updated' => $stmt->rowCount()];
    }

    /** GET ?action=logs[&level=success|info|warn|error][&q=text][&limit=100] */
    public function logs(): array
    {
        $where = ['1 = 1'];
        $params = [];
        $level = (string)($_GET['level'] ?? 'all');
        if (in_array($level, SystemLog::LEVELS, true)) {
            $where[] = 'level = ?';
            $params[] = $level;
        }
        $q = trim((string)($_GET['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . addcslashes(mb_substr($q, 0, 80), '%_\\') . '%';
            $where[] = '(message LIKE ? OR source LIKE ?)';
            array_push($params, $like, $like);
        }
        $limit = max(1, min(500, (int)($_GET['limit'] ?? 100)));

        $stmt = $this->db->prepare(
            "SELECT id, level, source, message, UNIX_TIMESTAMP(created_at) * 1000 AS time_ms,
                    TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_seconds
             FROM system_logs WHERE " . implode(' AND ', $where) . " ORDER BY created_at DESC, id DESC LIMIT " . $limit
        );
        $stmt->execute($params);
        $logs = array_map(static fn(array $r): array => [
            'id' => (int)$r['id'], 'level' => $r['level'], 'source' => $r['source'], 'message' => $r['message'],
            'time' => (int)$r['time_ms'], 'ageSeconds' => (int)$r['age_seconds'],
        ], $stmt->fetchAll());

        $counts = ['all' => 0, 'success' => 0, 'info' => 0, 'warn' => 0, 'error' => 0];
        foreach ($this->db->query('SELECT level, COUNT(*) AS n FROM system_logs GROUP BY level')->fetchAll() as $r) {
            $counts[$r['level']] = (int)$r['n'];
            $counts['all'] += (int)$r['n'];
        }
        return ['logs' => $logs, 'counts' => $counts];
    }

    /** POST ?action=logs-clear */
    public function clearLogs(): array
    {
        $removed = $this->db->exec('DELETE FROM system_logs');
        SystemLog::write($this->db, 'info', 'Logs', 'Event log cleared by ' . $this->admin['full_name']);
        return ['removed' => (int)$removed];
    }

    /**
     * Turns student actions into admin alerts: one per pending request, one more when it passes the SLA.
     * INSERT IGNORE + the (audience, ref_key) unique index make this safe to call from any request.
     */
    public function syncRequestAlerts(): void
    {
        $this->db->exec(
            "INSERT IGNORE INTO alerts (user_id, audience, type, title, message, tag, is_read, created_at, ref_key)
             SELECT NULL, 'admin', 'request', 'New correction request',
                    CONCAT(u.full_name, ' asked to change ', c.name, ' (', DATE_FORMAT(cr.session_date, '%b %e'), ') to ', cr.requested_status, '.'),
                    NULL, 0, cr.submitted_at, CONCAT('req-', cr.id)
             FROM correction_requests cr
             JOIN users u ON u.id = cr.student_id
             JOIN courses c ON c.id = cr.course_id
             WHERE cr.status = 'pending'"
        );
        $this->db->exec(
            "INSERT IGNORE INTO alerts (user_id, audience, type, title, message, tag, is_read, created_at, ref_key)
             SELECT NULL, 'admin', 'sla', 'SLA breached',
                    CONCAT(u.full_name, '’s request for ', c.name, ' has waited more than " . Sla::HOURS . " hours.'),
                    NULL, 0, DATE_ADD(cr.submitted_at, INTERVAL " . Sla::HOURS . " HOUR), CONCAT('sla-', cr.id)
             FROM correction_requests cr
             JOIN users u ON u.id = cr.student_id
             JOIN courses c ON c.id = cr.course_id
             WHERE cr.status = 'pending' AND cr.submitted_at < NOW() - INTERVAL " . Sla::HOURS . " HOUR"
        );
    }
}
