<?php
declare(strict_types=1);

require_once __DIR__ . '/AdminGuard.php';
require_once __DIR__ . '/../models/AdminSupport.php';

/** UserMang.html: student roster, attendance history, suspend / restore, face-scan requests, CSV export.
 *  Enrollment itself is done by the student (RegFace -> api/enroll_face.php); admins can only request a new scan. */
final class AdminUsersController
{
    private const COLUMNS = "id, university_id, full_name, email, department, face_enrolled, status,
        UNIX_TIMESTAMP(last_active) * 1000 AS last_active_ms,
        TIMESTAMPDIFF(SECOND, last_active, NOW()) AS last_active_age,
        UNIX_TIMESTAMP(face_enrolled_at) * 1000 AS enrolled_ms,
        UNIX_TIMESTAMP(suspended_at) * 1000 AS suspended_ms, suspend_reason";

    public function __construct(private PDO $db, private array $admin) {}

    /**
     * GET ?action=users[&filter=all|enrolled|pending|suspended][&dept=...][&q=...][&limit=200]
     * Tab counts are always for the whole roster; the list honours the filters.
     */
    public function list(): array
    {
        [$where, $params] = $this->filters();
        $limit = max(1, min(500, (int)($_GET['limit'] ?? 200)));

        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM users WHERE ' . implode(' AND ', $where) .
            ' ORDER BY full_name ASC LIMIT ' . $limit
        );
        $stmt->execute($params);
        $students = array_map([$this, 'shape'], $stmt->fetchAll());

        $counts = $this->db->query(
            "SELECT COUNT(*) AS total, COALESCE(SUM(face_enrolled = 1), 0) AS enrolled,
                    COALESCE(SUM(face_enrolled = 0), 0) AS pending, COALESCE(SUM(status = 'suspended'), 0) AS suspended
             FROM users WHERE role = 'student'"
        )->fetch();
        $depts = $this->db->query("SELECT DISTINCT department FROM users WHERE role = 'student' ORDER BY department")
                          ->fetchAll(\PDO::FETCH_COLUMN);

        return [
            'students'    => $students,
            'counts'      => array_map('intval', $counts),
            'departments' => $depts,
            'truncated'   => count($students) === $limit,
        ];
    }

    /** GET ?action=user-history&id=5 */
    public function history(): array
    {
        $student = $this->student(AdminGuard::intId($_GET['id'] ?? null));

        $stmt = $this->db->prepare(
            "SELECT a.session_date, c.name AS course, c.code, c.room, a.status,
                    TIME_FORMAT(a.check_in_time, '%h:%i %p')  AS check_in,
                    TIME_FORMAT(a.check_out_time, '%h:%i %p') AS check_out,
                    EXISTS (SELECT 1 FROM correction_requests cr
                            WHERE cr.student_id = a.student_id AND cr.course_id = a.course_id
                              AND cr.session_date = a.session_date AND cr.status = 'approved') AS corrected
             FROM attendance a JOIN courses c ON c.id = a.course_id
             WHERE a.student_id = ?
             ORDER BY a.session_date DESC, a.id DESC LIMIT 100"
        );
        $stmt->execute([$student['id']]);
        $records = array_map(static fn(array $r): array => [
            'date' => $r['session_date'], 'course' => $r['course'], 'code' => $r['code'], 'room' => $r['room'],
            'status' => $r['status'], 'checkIn' => $r['check_in'] ?? '—', 'checkOut' => $r['check_out'] ?? '—',
            'corrected' => (bool)$r['corrected'],
        ], $stmt->fetchAll());

        $tally = ['present' => 0, 'late' => 0, 'absent' => 0];
        foreach ($records as $r) {
            $tally[$r['status']]++;
        }
        return ['student' => $this->shape($student), 'records' => $records, 'summary' => $tally];
    }

    /** POST ?action=user-suspend   body: {id, reason?} */
    public function suspend(): array
    {
        $in = AdminGuard::input();
        $student = $this->student(AdminGuard::intId($in['id'] ?? null));
        $reason = trim((string)($in['reason'] ?? ''));
        if (mb_strlen($reason) > 255) {
            AdminGuard::fail(422, 'Reason must be 255 characters or fewer', 'reason');
        }
        if ($student['status'] === 'suspended') {
            AdminGuard::fail(409, 'This account is already suspended.');
        }
        $this->db->prepare("UPDATE users SET status = 'suspended', suspended_at = NOW(), suspend_reason = ? WHERE id = ? AND role = 'student'")
                 ->execute([$reason !== '' ? $reason : null, $student['id']]);
        SystemLog::write($this->db, 'warn', 'Accounts',
            "{$student['full_name']} (ID {$student['university_id']}) suspended" . ($reason !== '' ? ': ' . $reason : '') . ' by ' . $this->admin['full_name']);
        return ['student' => $this->shape($this->student((int)$student['id']))];
    }

    /** POST ?action=user-restore   body: {id} */
    public function restore(): array
    {
        $in = AdminGuard::input();
        $student = $this->student(AdminGuard::intId($in['id'] ?? null));
        if ($student['status'] !== 'suspended') {
            AdminGuard::fail(409, 'This account is not suspended.');
        }
        $this->db->prepare("UPDATE users SET status = 'active', suspended_at = NULL, suspend_reason = NULL WHERE id = ? AND role = 'student'")
                 ->execute([$student['id']]);
        SystemLog::write($this->db, 'success', 'Accounts', "{$student['full_name']} (ID {$student['university_id']}) reactivated by " . $this->admin['full_name']);
        return ['student' => $this->shape($this->student((int)$student['id']))];
    }

    /** POST ?action=user-scan-request   body: {id}   – asks the student to (re)do the face scan. */
    public function requestScan(): array
    {
        $in = AdminGuard::input();
        $student = $this->student(AdminGuard::intId($in['id'] ?? null));
        if ($student['status'] === 'suspended') {
            AdminGuard::fail(409, 'This account is suspended. Reactivate it before sending an onboarding request.');
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE users SET face_enrolled = 0, face_enrolled_at = NULL WHERE id = ?')->execute([$student['id']]);
            $this->db->prepare(
                "INSERT INTO alerts (user_id, audience, type, title, message, tag, is_read)
                 VALUES (?, 'student', 'reminder', 'New face scan requested', ?, 'Face enrollment', 0)"
            )->execute([$student['id'], 'An administrator asked you to complete a new face scan so your attendance can be recorded by the classroom cameras.']);
            SystemLog::write($this->db, 'info', 'Face data', "Onboarding requested for {$student['full_name']} (ID {$student['university_id']})");
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['student' => $this->shape($this->student((int)$student['id']))];
    }

    /** GET ?action=users-export */
    public function export(): never
    {
        $rows = [];
        foreach ($this->db->query("SELECT " . self::COLUMNS . " FROM users WHERE role = 'student' ORDER BY full_name")->fetchAll() as $r) {
            $rows[] = [
                $r['university_id'], $r['full_name'], $r['email'], $r['department'],
                (int)$r['face_enrolled'] ? 'Enrolled' : 'Pending',
                $r['status'] === 'active' ? 'Active' : 'Suspended',
                $r['enrolled_ms'] ? date('Y-m-d', (int)($r['enrolled_ms'] / 1000)) : '',
                $r['last_active_ms'] ? date('Y-m-d H:i', (int)($r['last_active_ms'] / 1000)) : '',
            ];
        }
        SystemLog::write($this->db, 'info', 'Reports', 'Student roster exported (' . count($rows) . ' students) by ' . $this->admin['full_name']);
        AdminGuard::csv('campuslens-roster-' . date('Y-m-d') . '.csv',
            ['Student ID', 'Name', 'Email', 'Department', 'Face Data Status', 'Account Status', 'Enrolled On', 'Last Active'], $rows);
    }

    /* ---------------------------------------------------------------- */

    /** Only students can be targeted: an admin id returns 404, so admins cannot be suspended through this API. */
    private function student(int $id): array
    {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . " FROM users WHERE id = ? AND role = 'student'");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            AdminGuard::fail(404, 'Student not found');
        }
        return $row;
    }

    private function filters(): array
    {
        $where = ["role = 'student'"];
        $params = [];
        $filter = $_GET['filter'] ?? 'all';
        if ($filter === 'enrolled')  { $where[] = 'face_enrolled = 1'; }
        if ($filter === 'pending')   { $where[] = 'face_enrolled = 0'; }
        if ($filter === 'suspended') { $where[] = "status = 'suspended'"; }

        $dept = trim((string)($_GET['dept'] ?? ''));
        if ($dept !== '' && $dept !== 'all') {
            $where[] = 'department = ?';
            $params[] = $dept;
        }
        $q = trim((string)($_GET['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . addcslashes(mb_substr($q, 0, 80), '%_\\') . '%';
            $where[] = '(full_name LIKE ? OR university_id LIKE ? OR email LIKE ? OR department LIKE ?)';
            array_push($params, $like, $like, $like, $like);
        }
        return [$where, $params];
    }

    private function shape(array $r): array
    {
        return [
            'id'            => (int)$r['id'],              // database id: use this in action requests
            'universityId'  => $r['university_id'],         // what the UI shows as "Student ID"
            'name'          => $r['full_name'],
            'email'         => $r['email'],
            'department'    => $r['department'],
            'faceStatus'    => (int)$r['face_enrolled'] ? 'enrolled' : 'pending',
            'enrolledAt'    => $r['enrolled_ms'] !== null ? (int)$r['enrolled_ms'] : null,
            'active'        => $r['status'] === 'active',
            'suspendReason' => $r['suspend_reason'],
            'suspendedAt'   => $r['suspended_ms'] !== null ? (int)$r['suspended_ms'] : null,
            'lastActive'    => $r['last_active_ms'] !== null ? (int)$r['last_active_ms'] : null,
            'lastActiveAgeSeconds' => $r['last_active_age'] !== null ? (int)$r['last_active_age'] : null,
        ];
    }
}
