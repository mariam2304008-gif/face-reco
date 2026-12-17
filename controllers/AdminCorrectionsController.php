<?php
declare(strict_types=1);

require_once __DIR__ . '/AdminGuard.php';
require_once __DIR__ . '/../models/AdminSupport.php';

/** AdminCorr.html: list, review, approve / reject attendance correction requests. */
final class AdminCorrectionsController
{
    private const SELECT = "
        SELECT cr.id, cr.student_id, u.full_name AS student, u.university_id AS student_uid,
               cr.course_id, c.name AS course, c.code AS course_code,
               cr.session_date, cr.requested_status, cr.reason, cr.status,
               UNIX_TIMESTAMP(cr.submitted_at) * 1000 AS submitted_ms,
               TIMESTAMPDIFF(SECOND, cr.submitted_at, NOW()) AS age_seconds,
               UNIX_TIMESTAMP(cr.resolved_at) * 1000 AS resolved_ms,
               TIMESTAMPDIFF(SECOND, cr.submitted_at, cr.resolved_at) AS resolved_in_seconds,
               r.full_name AS resolved_by_name, cr.review_note
        FROM correction_requests cr
        JOIN users u   ON u.id = cr.student_id
        JOIN courses c ON c.id = cr.course_id
        LEFT JOIN users r ON r.id = cr.resolved_by";

    public function __construct(private PDO $db, private array $admin) {}

    /** GET ?action=corrections[&status=pending|approved|rejected] */
    public function list(): array
    {
        $status = $_GET['status'] ?? '';
        $sql = self::SELECT;
        $params = [];
        if (in_array($status, ['pending', 'approved', 'rejected'], true)) {
            $sql .= ' WHERE cr.status = ?';
            $params[] = $status;
        }
        // pending first (closest to breach first), then resolved newest first
        $sql .= " ORDER BY (cr.status = 'pending') DESC,
                  CASE WHEN cr.status = 'pending' THEN cr.submitted_at END ASC,
                  COALESCE(cr.resolved_at, cr.submitted_at) DESC, cr.id DESC LIMIT 500";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $requests = array_map([$this, 'shape'], $stmt->fetchAll());

        $summary = ['pending' => 0, 'ok' => 0, 'warning' => 0, 'breached' => 0, 'resolved' => 0];
        foreach ($requests as $r) {
            if ($r['status'] === 'pending') {
                $summary['pending']++;
                $summary[$r['sla']['state']]++;
            } else {
                $summary['resolved']++;
            }
        }
        return ['requests' => $requests, 'summary' => $summary, 'slaHours' => Sla::HOURS];
    }

    /** GET ?action=correction&id=12 */
    public function get(): array
    {
        $id = AdminGuard::intId($_GET['id'] ?? null);
        $stmt = $this->db->prepare(self::SELECT . ' WHERE cr.id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            AdminGuard::fail(404, 'Request not found');
        }
        return ['request' => $this->shape($row)];
    }

    /** POST ?action=correction-resolve   body: {id, decision: "approved"|"rejected", note?} */
    public function resolve(): array
    {
        $in = AdminGuard::input();
        $id = AdminGuard::intId($in['id'] ?? null);
        $decision = (string)($in['decision'] ?? '');
        $note = trim((string)($in['note'] ?? ''));

        if (!in_array($decision, ['approved', 'rejected'], true)) {
            AdminGuard::fail(422, 'Decision must be approved or rejected', 'decision');
        }
        if (mb_strlen($note) > 500) {
            AdminGuard::fail(422, 'Note must be 500 characters or fewer', 'note');
        }
        if ($decision === 'rejected' && mb_strlen($note) < 5) {
            AdminGuard::fail(422, 'Add a short reason for the student (at least 5 characters).', 'note');
        }

        $db = $this->db;
        $db->beginTransaction();
        try {
            // Lock the row so two admins can never resolve the same request twice.
            $stmt = $db->prepare(
                'SELECT cr.*, u.full_name AS student, c.name AS course, c.code AS course_code
                 FROM correction_requests cr
                 JOIN users u ON u.id = cr.student_id
                 JOIN courses c ON c.id = cr.course_id
                 WHERE cr.id = ? FOR UPDATE'
            );
            $stmt->execute([$id]);
            $req = $stmt->fetch();
            if (!$req) {
                $db->rollBack();
                AdminGuard::fail(404, 'Request not found');
            }
            if ($req['status'] !== 'pending') {
                $db->rollBack();
                AdminGuard::fail(409, 'That request was already resolved.');
            }

            $db->prepare(
                "UPDATE correction_requests
                 SET status = ?, resolved_at = NOW(), resolved_by = ?, review_note = ?
                 WHERE id = ? AND status = 'pending'"
            )->execute([$decision, $this->admin['id'], $note !== '' ? $note : null, $id]);

            $approved = $decision === 'approved';
            $niceDate = date('F j, Y', strtotime($req['session_date']));

            if ($approved) {
                // Apply the correction to the real attendance record.
                $newStatus = strtolower($req['requested_status']);   // 'Present' | 'Late'  ->  enum value
                $find = $db->prepare('SELECT id FROM attendance WHERE student_id = ? AND course_id = ? AND session_date = ? FOR UPDATE');
                $find->execute([$req['student_id'], $req['course_id'], $req['session_date']]);
                $ids = $find->fetchAll(\PDO::FETCH_COLUMN);
                if ($ids) {
                    $db->prepare('UPDATE attendance SET status = ? WHERE student_id = ? AND course_id = ? AND session_date = ?')
                       ->execute([$newStatus, $req['student_id'], $req['course_id'], $req['session_date']]);
                } else {
                    $db->prepare('INSERT INTO attendance (student_id, course_id, session_date, status) VALUES (?, ?, ?, ?)')
                       ->execute([$req['student_id'], $req['course_id'], $req['session_date'], $newStatus]);
                }
            }

            // Tell the student (personal alert, shown on Alerts.html).
            $db->prepare(
                "INSERT INTO alerts (user_id, audience, type, title, message, tag, is_read)
                 VALUES (?, 'student', ?, ?, ?, ?, 0)"
            )->execute([
                $req['student_id'],
                $approved ? 'approved' : 'absent',
                $approved ? 'Correction request approved' : 'Correction request rejected',
                $approved
                    ? "Your attendance correction for {$req['course']} on {$niceDate} was approved. Your record now shows {$req['requested_status']}."
                    : "Your attendance correction for {$req['course']} on {$niceDate} was not approved." . ($note !== '' ? " Instructor note: {$note}" : ''),
                $req['course'] . ' · ' . $req['course_code'],
            ]);

            // The admin alerts raised for this request are handled now.
            $db->prepare("UPDATE alerts SET is_read = 1 WHERE audience = 'admin' AND ref_key IN (?, ?)")
               ->execute(['req-' . $id, 'sla-' . $id]);

            SystemLog::write($db, $approved ? 'success' : 'warn', 'Corrections',
                "{$req['student']}’s request for {$req['course']} " . ($approved ? 'approved' : 'rejected') . ' · student notified');

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        $stmt = $db->prepare(self::SELECT . ' WHERE cr.id = ?');
        $stmt->execute([$id]);
        return ['request' => $this->shape($stmt->fetch())];
    }

    private function shape(array $r): array
    {
        $pending = $r['status'] === 'pending';
        $out = [
            'id'              => (int)$r['id'],
            'studentDbId'     => (int)$r['student_id'],
            'studentId'       => $r['student_uid'],
            'student'         => $r['student'],
            'courseId'        => (int)$r['course_id'],
            'course'          => $r['course'],
            'courseCode'      => $r['course_code'],
            'date'            => $r['session_date'],
            'requestedStatus' => $r['requested_status'],
            'reason'          => $r['reason'],
            'status'          => $r['status'],
            'submittedAt'     => (int)$r['submitted_ms'],
            'ageSeconds'      => (int)$r['age_seconds'],
            'resolvedAt'      => $r['resolved_ms'] !== null ? (int)$r['resolved_ms'] : null,
            'resolvedBy'      => $r['resolved_by_name'],
            'reviewNote'      => $r['review_note'],
            'sla'             => null,
            'slaMet'          => null,
            'resolvedInSeconds' => null,
        ];
        if ($pending) {
            $out['sla'] = Sla::info((int)$r['age_seconds']);
        } elseif ($r['resolved_in_seconds'] !== null) {
            $out['resolvedInSeconds'] = (int)$r['resolved_in_seconds'];
            $out['slaMet'] = (int)$r['resolved_in_seconds'] <= Sla::HOURS * 3600;
        }
        return $out;
    }
}
