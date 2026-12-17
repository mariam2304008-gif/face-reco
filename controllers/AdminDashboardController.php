<?php
declare(strict_types=1);

require_once __DIR__ . '/AdminGuard.php';
require_once __DIR__ . '/../models/AdminSupport.php';

/** AdminDash.html: today's classes, attendance rate, SLA watchlist, camera health, activity, CSV export. */
final class AdminDashboardController
{
    public function __construct(private PDO $db, private array $admin) {}

    /** GET ?action=dashboard */
    public function overview(): array
    {
        $courses = $this->todayCourses();

        $active = [];
        $upcoming = [];
        $completed = 0;
        $present = 0;
        $rostered = 0;
        foreach ($courses as $c) {
            if ($c['state'] === 'active') {
                $active[] = $c;
            } elseif ($c['state'] === 'completed') {
                $completed++;
            } else {
                $upcoming[] = $c;
            }
            if ($c['state'] !== 'upcoming') {
                $present  += $c['present'];
                $rostered += $c['rostered'];
            }
        }

        $rate = $rostered > 0 ? round($present / $rostered * 100, 1) : null;

        return [
            'today' => [
                'totalClasses'     => count($courses),
                'activeClasses'    => count($active),
                'completedClasses' => $completed,
                'upcomingClasses'  => count($upcoming),
                'present'          => $present,
                'rostered'         => $rostered,
                'attendanceRate'   => $rate,      // null until a class has started
                'requirement'      => 85,
            ],
            'pending'       => $this->pendingSummary(),
            'health'        => Camera::health($this->db),
            'activeClasses' => $active,
            'nextClass'     => $upcoming[0] ?? null,
            'slaWatchlist'  => $this->slaWatchlist(4),
            'activity'      => $this->activity(6),
        ];
    }

    /** GET ?action=badges  – tiny payload for the sidebar badges / bell dot (poll every 15s). */
    public function badges(): array
    {
        $unread = (int)$this->db->query("SELECT COUNT(*) FROM alerts WHERE audience = 'admin' AND is_read = 0")->fetchColumn();
        $p = $this->pendingSummary();
        return ['unreadAlerts' => $unread, 'pending' => $p['count'], 'breached' => $p['breached'], 'warning' => $p['warning']];
    }

    /** GET ?action=export-attendance[&date=YYYY-MM-DD]  – CSV download of one day's sessions. */
    public function exportAttendance(): never
    {
        $date = (string)($_GET['date'] ?? '');
        $parsed = DateTime::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            $date = (string)$this->db->query('SELECT CURDATE()')->fetchColumn();
        }
        $stmt = $this->db->prepare(
            "SELECT c.code, c.name, c.room, c.instructor,
                    TIME_FORMAT(c.start_time, '%H:%i') AS start_time, TIME_FORMAT(c.end_time, '%H:%i') AS end_time,
                    c.enrolled_count,
                    COUNT(a.id) AS rostered,
                    COALESCE(SUM(a.status = 'present'), 0) AS present,
                    COALESCE(SUM(a.status = 'late'), 0)    AS late,
                    COALESCE(SUM(a.status = 'absent'), 0)  AS absent
             FROM courses c
             LEFT JOIN attendance a ON a.course_id = c.id AND a.session_date = ?
             GROUP BY c.id ORDER BY c.start_time, c.code"
        );
        $stmt->execute([$date]);
        $rows = [];
        foreach ($stmt->fetchAll() as $r) {
            $rostered = (int)$r['rostered'];
            $attended = (int)$r['present'] + (int)$r['late'];
            $rows[] = [$date, $r['code'], $r['name'], $r['room'], $r['instructor'], $r['start_time'], $r['end_time'],
                       $r['enrolled_count'], $rostered, $r['present'], $r['late'], $r['absent'],
                       $rostered > 0 ? round($attended / $rostered * 100, 1) : ''];
        }
        SystemLog::write($this->db, 'info', 'Reports', 'Attendance CSV exported for ' . $date . ' (' . count($rows) . ' sessions) by ' . $this->admin['full_name']);
        AdminGuard::csv('campuslens-attendance-' . $date . '.csv',
            ['Date', 'Course Code', 'Course', 'Room', 'Instructor', 'Start', 'End', 'Enrolled', 'With attendance record', 'Present', 'Late', 'Absent', 'Attendance %'],
            $rows);
    }

    /** GET ?action=class-live&id=3  – who has checked in to this class today ("View live check-ins"). */
    public function liveClass(): array
    {
        $id = AdminGuard::intId($_GET['id'] ?? null);
        $course = null;
        foreach ($this->todayCourses() as $c) {
            if ($c['id'] === $id) {
                $course = $c;
            }
        }
        if ($course === null) {
            AdminGuard::fail(404, 'Class not found');
        }
        // A student takes every course of their department (see api/student_today.php).
        $stmt = $this->db->prepare(
            "SELECT u.full_name, u.university_id, a.status,
                    TIME_FORMAT(a.check_in_time, '%H:%i') AS check_in, TIME_FORMAT(a.check_out_time, '%H:%i') AS check_out
             FROM courses c
             JOIN users u ON u.role = 'student' AND u.status = 'active' AND u.department = c.department
             LEFT JOIN (SELECT student_id, MAX(id) AS id FROM attendance
                        WHERE course_id = ? AND session_date = CURDATE() GROUP BY student_id) m ON m.student_id = u.id
             LEFT JOIN attendance a ON a.id = m.id
             WHERE c.id = ?
             ORDER BY a.check_in_time IS NULL, a.check_in_time DESC, u.full_name"
        );
        $stmt->execute([$id, $id]);
        return [
            'class'    => $course,
            'students' => array_map(static fn(array $r): array => [
                'name' => $r['full_name'], 'universityId' => $r['university_id'], 'status' => $r['status'],
                'checkIn' => $r['check_in'], 'checkOut' => $r['check_out'],
            ], $stmt->fetchAll()),
        ];
    }

    /* ---------------------------------------------------------------- */

    private function todayCourses(): array
    {
        // "present" only counts students whose check-in time has already happened today.
        $rows = $this->db->query(
            "SELECT c.id, c.code, c.name, c.room, c.instructor,
                    TIME_FORMAT(c.start_time, '%H:%i') AS start_time,
                    TIME_FORMAT(c.end_time, '%H:%i')   AS end_time,
                    c.enrolled_count,
                    CASE WHEN CURTIME() < c.start_time THEN 'upcoming'
                         WHEN CURTIME() >= c.end_time  THEN 'completed'
                         ELSE 'active' END AS state,
                    CEIL(TIME_TO_SEC(TIMEDIFF(c.end_time, CURTIME())) / 60) AS minutes_left,
                    COUNT(a.id) AS rostered,
                    COALESCE(SUM(a.status IN ('present','late') AND a.check_in_time <= CURTIME()), 0) AS present
             FROM courses c
             LEFT JOIN attendance a ON a.course_id = c.id AND a.session_date = CURDATE()
             GROUP BY c.id
             ORDER BY c.start_time, c.code"
        )->fetchAll();

        return array_map(static function (array $r): array {
            $rostered = (int)$r['rostered'];
            $present  = (int)$r['present'];
            return [
                'id'           => (int)$r['id'],
                'code'         => $r['code'],
                'name'         => $r['name'],
                'room'         => $r['room'],
                'instructor'   => $r['instructor'],
                'start'        => $r['start_time'],
                'end'          => $r['end_time'],
                'enrolled'     => (int)$r['enrolled_count'],
                'rostered'     => $rostered,
                'present'      => $present,
                'percent'      => $rostered > 0 ? (int)round($present / $rostered * 100) : 0,
                'state'        => $r['state'],
                'minutesLeft'  => $r['state'] === 'active' ? max(0, (int)$r['minutes_left']) : null,
            ];
        }, $rows);
    }

    private function pendingSummary(): array
    {
        $ages = $this->db->query(
            "SELECT TIMESTAMPDIFF(SECOND, submitted_at, NOW()) FROM correction_requests WHERE status = 'pending'"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $out = ['count' => count($ages), 'breached' => 0, 'warning' => 0, 'slaHours' => Sla::HOURS];
        foreach ($ages as $age) {
            $state = Sla::info((int)$age)['state'];
            if ($state === 'breached') {
                $out['breached']++;
            } elseif ($state === 'warning') {
                $out['warning']++;
            }
        }
        return $out;
    }

    private function slaWatchlist(int $limit): array
    {
        $rows = $this->db->query(
            "SELECT cr.id, u.full_name AS student, c.name AS course, cr.session_date, cr.requested_status,
                    TIMESTAMPDIFF(SECOND, cr.submitted_at, NOW()) AS age_seconds
             FROM correction_requests cr
             JOIN users u ON u.id = cr.student_id
             JOIN courses c ON c.id = cr.course_id
             WHERE cr.status = 'pending'
             ORDER BY cr.submitted_at ASC
             LIMIT " . (int)$limit
        )->fetchAll();
        return array_map(static fn(array $r): array => [
            'id'              => (int)$r['id'],
            'student'         => $r['student'],
            'course'          => $r['course'],
            'date'            => $r['session_date'],
            'requestedStatus' => $r['requested_status'],
            'sla'             => Sla::info((int)$r['age_seconds']),
        ], $rows);
    }

    private function activity(int $limit): array
    {
        $rows = $this->db->query(
            "SELECT id, level, source, message, UNIX_TIMESTAMP(created_at) * 1000 AS time_ms,
                    TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_seconds
             FROM system_logs ORDER BY created_at DESC, id DESC LIMIT " . (int)$limit
        )->fetchAll();
        return array_map(static fn(array $r): array => [
            'id' => (int)$r['id'], 'level' => $r['level'], 'source' => $r['source'], 'message' => $r['message'],
            'time' => (int)$r['time_ms'], 'ageSeconds' => (int)$r['age_seconds'],
        ], $rows);
    }
}
