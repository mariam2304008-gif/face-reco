<?php
declare(strict_types=1);

/**
 * Student dashboard + Mark attendance, backed by the database (replaces the old in-browser demo data).
 *   GET  ?action=today      today's classes for this student, with their attendance row for today
 *   POST ?action=check-in   {code}   records attendance using the SERVER clock
 *   POST ?action=check-out  {code}
 * Same session rules as api/student.php: $_SESSION['student_id'] + X-CSRF-Token on writes.
 * Check-in and check-out also need a face match from api/face_verify.php made in the last 2 minutes;
 * each match records one check-in or check-out.
 */
require_once __DIR__ . '/../config/Database.php';

function respond(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function fail(int $status, string $message): never
{
    respond($status, ['success' => false, 'error' => ['message' => $message]]);
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}
$studentId = $_SESSION['student_id'] ?? null;
if (!$studentId || !is_scalar($studentId)) {
    fail(401, 'Student login required');
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string)($_GET['action'] ?? '');
if ($method === 'POST') {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
        fail(403, 'Invalid CSRF token');
    }
} else {
    session_write_close();
}

try {
    $db = Database::getInstance()->getConnection();

    $stmt = $db->prepare("SELECT id, full_name, department, face_enrolled, UNIX_TIMESTAMP(face_enrolled_at) * 1000 AS enrolled_ms
                          FROM users WHERE id = ? AND role = 'student' AND status = 'active'");
    $stmt->execute([(int)$studentId]);
    $student = $stmt->fetch();
    if (!$student) {
        fail(401, 'Student session is invalid');
    }
    $sid = (int)$student['id'];

    $lateAfter = (int)($db->query('SELECT late_cutoff FROM system_settings WHERE id = 1')->fetchColumn() ?: 10);

    $today = static function () use ($db, $student, $sid, $lateAfter): array {
        // keeps the admin roster's "Last active" honest (at most one write per minute)
        $db->prepare('UPDATE users SET last_active = NOW() WHERE id = ? AND (last_active IS NULL OR last_active < NOW() - INTERVAL 1 MINUTE)')->execute([$sid]);

        $q = $db->prepare(
            "SELECT c.code, c.name AS course, c.room, c.instructor,
                    TIME_FORMAT(c.start_time, '%H:%i') AS start_time, TIME_FORMAT(c.end_time, '%H:%i') AS end_time,
                    CASE WHEN CURTIME() < c.start_time THEN 'upcoming'
                         WHEN CURTIME() >= c.end_time  THEN 'completed' ELSE 'active' END AS phase,
                    TIME_FORMAT(CURTIME(), '%H:%i:%s') AS server_time,
                    a.status AS att_status,
                    TIME_FORMAT(a.check_in_time, '%H:%i')  AS check_in,
                    TIME_FORMAT(a.check_out_time, '%H:%i') AS check_out
             FROM courses c
             LEFT JOIN (SELECT course_id, MAX(id) AS id FROM attendance
                        WHERE student_id = ? AND session_date = CURDATE() GROUP BY course_id) m ON m.course_id = c.id
             LEFT JOIN attendance a ON a.id = m.id
             WHERE c.department = ?
             ORDER BY c.start_time, c.code"
        );
        $q->execute([$sid, $student['department']]);
        $rows = $q->fetchAll();

        return [
            'student' => [
                'id' => $sid, 'name' => $student['full_name'], 'department' => $student['department'],
                'faceEnrolled' => (bool)(int)$student['face_enrolled'],
                'faceEnrolledAt' => $student['enrolled_ms'] !== null ? (int)$student['enrolled_ms'] : null,
            ],
            'lateAfterMinutes' => $lateAfter,
            'serverTime' => $rows[0]['server_time'] ?? null,
            'classes' => array_map(static fn(array $r): array => [
                'code' => $r['code'], 'course' => $r['course'], 'room' => $r['room'], 'instructor' => $r['instructor'],
                'start' => $r['start_time'], 'end' => $r['end_time'], 'phase' => $r['phase'],
                // a row with no check-in time is an "absent" placeholder, not an attendance entry
                'status' => $r['check_in'] !== null ? $r['att_status'] : ($r['att_status'] === 'absent' ? 'absent' : null),
                'checkIn' => $r['check_in'], 'checkOut' => $r['check_out'],
            ], $rows),
        ];
    };

    if ($method === 'GET' && $action === 'today') {
        respond(200, ['success' => true, 'data' => $today()]);
    }

    if ($method === 'POST' && in_array($action, ['check-in', 'check-out'], true)) {
        $in = json_decode((string)file_get_contents('php://input'), true);
        $code = is_array($in) ? trim((string)($in['code'] ?? '')) : '';
        if ($code === '') {
            fail(422, 'A class code is required');
        }
        if (!(int)$student['face_enrolled']) {
            fail(409, 'Your Face ID is pending, so check-in is turned off.');
        }
        // set by api/face_verify.php when the camera frames matched this student's Face ID
        $match = $_SESSION['face_verified'] ?? null;
        if (!is_array($match) || (int)($match['user_id'] ?? 0) !== $sid || time() - (int)($match['at'] ?? 0) > 120) {
            fail(403, 'Scan your face first. Attendance is only recorded after your face matches your Face ID.');
        }

        $q = $db->prepare(
            "SELECT id, name, TIME_TO_SEC(TIMEDIFF(CURTIME(), start_time)) / 60 AS since_start,
                    TIME_TO_SEC(TIMEDIFF(end_time, CURTIME())) / 60 AS to_end
             FROM courses WHERE code = ? AND department = ?"
        );
        $q->execute([$code, $student['department']]);
        $course = $q->fetch();
        if (!$course) {
            fail(404, 'That class is not on your timetable.');
        }
        $cid = (int)$course['id'];

        $db->beginTransaction();
        try {
            $q = $db->prepare('SELECT id, check_in_time, check_out_time FROM attendance WHERE student_id = ? AND course_id = ? AND session_date = CURDATE() ORDER BY id DESC LIMIT 1 FOR UPDATE');
            $q->execute([$sid, $cid]);
            $row = $q->fetch();

            if ($action === 'check-in') {
                if ((float)$course['since_start'] < -30) { throw new DomainException('Check-in opens 30 minutes before the class starts.'); }
                if ((float)$course['to_end'] <= 0)        { throw new DomainException('This class has already ended.'); }
                if ($row && $row['check_in_time'] !== null) { throw new DomainException('You are already checked in to this class.'); }

                $open = $db->prepare('SELECT 1 FROM attendance WHERE student_id = ? AND session_date = CURDATE() AND check_in_time IS NOT NULL AND check_out_time IS NULL LIMIT 1');
                $open->execute([$sid]);
                if ($open->fetchColumn()) { throw new DomainException('You are still checked in to another class. Check out of it first.'); }

                $status = (float)$course['since_start'] > $lateAfter ? 'late' : 'present';
                if ($row) {
                    $db->prepare('UPDATE attendance SET check_in_time = CURTIME(), check_out_time = NULL, status = ? WHERE id = ?')->execute([$status, $row['id']]);
                } else {
                    $db->prepare('INSERT INTO attendance (student_id, course_id, session_date, check_in_time, status) VALUES (?, ?, CURDATE(), CURTIME(), ?)')->execute([$sid, $cid, $status]);
                }
            } else {
                if (!$row || $row['check_in_time'] === null) { throw new DomainException('You have not checked in to this class.'); }
                if ($row['check_out_time'] !== null)         { throw new DomainException('You already checked out of this class.'); }
                $db->prepare('UPDATE attendance SET check_out_time = CURTIME() WHERE id = ?')->execute([$row['id']]);
                $status = null;
            }
            $db->commit();
            unset($_SESSION['face_verified']);   // one face match = one check-in or check-out
        } catch (DomainException $e) {
            $db->rollBack();
            fail(409, $e->getMessage());
        } catch (Throwable $e) {
            if ($db->inTransaction()) { $db->rollBack(); }
            throw $e;
        }
        respond(200, ['success' => true, 'data' => $today() + ['result' => ['code' => $code, 'course' => $course['name'], 'status' => $status ?? null]]]);
    }

    fail($method === 'GET' || $method === 'POST' ? 404 : 405, 'Unknown student API action');
} catch (Throwable $e) {
    error_log('student_today error: ' . $e->getMessage());
    fail(500, 'The request could not be completed');
}
