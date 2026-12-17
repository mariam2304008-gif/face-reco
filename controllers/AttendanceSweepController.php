<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../models/AdminSupport.php';

/**
 * Marks students absent for classes they never checked in to (System Settings › Mark "absent" after N min).
 * Writes the 'absent' placeholder rows that api/student_today.php, the admin dashboard, Analytics and the
 * roster history already read, and sends each student a personal alert. Nobody is ever marked twice, and a
 * check-in after the cut-off still turns the placeholder into 'late' (api/student_today.php).
 * Started by api/mark_absences.php.
 */
final class AttendanceSweepController
{
    public function __construct(private PDO $db, private string $runBy) {}

    /** $date: 'YYYY-MM-DD', today or earlier. Today only covers classes past their cut-off; an earlier day covers every class. */
    public function run(?string $date = null): array
    {
        $today = (string)$this->db->query('SELECT CURDATE()')->fetchColumn();
        $date = ($date === null || $date === '') ? $today : $date;
        $parsed = DateTime::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date || $date > $today) {
            throw new InvalidArgumentException('Choose today or an earlier date (YYYY-MM-DD).');
        }
        $absentAfter = (int)($this->db->query('SELECT absent_cutoff FROM system_settings WHERE id = 1')->fetchColumn() ?: 20);

        $sql = "SELECT id, code, name, department, TIME_FORMAT(start_time, '%H:%i:%s') AS start_time FROM courses";
        $params = [];
        if ($date === $today) {
            // the cut-off, or the end of the class if that comes first
            $sql .= ' WHERE LEAST(end_time, ADDTIME(start_time, SEC_TO_TIME(? * 60))) <= CURTIME()';
            $params[] = $absentAfter;
        }
        $stmt = $this->db->prepare($sql . ' ORDER BY start_time, code');
        $stmt->execute($params);
        $courses = $stmt->fetchAll();

        // Active students of the course's department who already had an account when the class started.
        $missing = $this->db->prepare(
            "SELECT u.id FROM users u
             WHERE u.role = 'student' AND u.status = 'active' AND u.department = ?
               AND u.created_at <= TIMESTAMP(?, ?)
               AND NOT EXISTS (SELECT 1 FROM attendance a
                               WHERE a.student_id = u.id AND a.course_id = ? AND a.session_date = ?)"
        );
        // Checked again inside the INSERT, so a check-in that lands in between is never doubled.
        $mark = $this->db->prepare(
            "INSERT INTO attendance (student_id, course_id, session_date, status)
             SELECT ?, ?, ?, 'absent' FROM DUAL
             WHERE NOT EXISTS (SELECT 1 FROM attendance WHERE student_id = ? AND course_id = ? AND session_date = ?)"
        );
        $notify = $this->db->prepare(
            "INSERT INTO alerts (user_id, audience, type, title, message, tag, is_read)
             VALUES (?, 'student', 'absent', 'Marked absent', ?, ?, 0)"
        );
        $niceDate = date('F j, Y', strtotime($date));

        $marked = 0;
        $classes = [];
        foreach ($courses as $c) {
            $courseId = (int)$c['id'];
            $missing->execute([$c['department'], $date, $c['start_time'], $courseId, $date]);
            $count = 0;
            foreach ($missing->fetchAll(PDO::FETCH_COLUMN) as $studentId) {
                $studentId = (int)$studentId;
                $this->db->beginTransaction();
                try {
                    $mark->execute([$studentId, $courseId, $date, $studentId, $courseId, $date]);
                    if ($mark->rowCount() === 1) {
                        $notify->execute([
                            $studentId,
                            "No check-in was recorded for {$c['name']} on {$niceDate}, so you were marked absent. If you were there, send a correction request.",
                            $c['name'] . ' · ' . $c['code'],
                        ]);
                        $count++;
                    }
                    $this->db->commit();
                } catch (Throwable $e) {
                    if ($this->db->inTransaction()) {
                        $this->db->rollBack();
                    }
                    throw $e;
                }
            }
            $marked += $count;
            $classes[] = ['code' => $c['code'], 'course' => $c['name'], 'marked' => $count];
        }

        if ($marked > 0) {
            $withAbsences = count(array_filter($classes, static fn(array $c): bool => $c['marked'] > 0));
            SystemLog::write($this->db, 'info', 'Attendance',
                $marked . ' student' . ($marked === 1 ? '' : 's') . ' marked absent for ' . $niceDate . ' across ' .
                $withAbsences . ' class' . ($withAbsences === 1 ? '' : 'es') . ' (' . $this->runBy . ')');
        }

        return [
            'date'               => $date,
            'absentAfterMinutes' => $absentAfter,
            'classesChecked'     => count($courses),
            'marked'             => $marked,
            'classes'            => $classes,
        ];
    }
}
