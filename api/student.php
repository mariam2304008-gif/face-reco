<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/Database.php';

function respond(int $status, array $body): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function startStudentSession(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}

startStudentSession();
$studentId = $_SESSION['student_id'] ?? null;
if (!$studentId || !is_scalar($studentId)) respond(401, ['success' => false, 'error' => ['message' => 'Student login required']]);

if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (in_array($method, ['POST', 'PATCH', 'DELETE'], true)) {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) respond(403, ['success' => false, 'error' => ['message' => 'Invalid CSRF token']]);
}

$action = $_GET['action'] ?? '';
try {
    $db = Database::getInstance()->getConnection();
    $identity = $db->prepare("SELECT id FROM users WHERE id=? AND role='student'");
    $identity->execute([$studentId]);
    if (!$identity->fetch()) {
        unset($_SESSION['student_id']);
        respond(401, ['success' => false, 'error' => ['message' => 'Student session is invalid']]);
    }
    if ($method === 'GET' && $action === 'bootstrap') {
        $stmt = $db->prepare('SELECT id, full_name, department FROM users WHERE id = ? AND role = \'student\'');
        $stmt->execute([$studentId]);
        $user = $stmt->fetch();
        if (!$user) respond(401, ['success' => false, 'error' => ['message' => 'Student session is invalid']]);
        respond(200, ['success' => true, 'data' => ['csrfToken' => $_SESSION['csrf_token'], 'student' => $user]]);
    }
    if ($method === 'GET' && $action === 'history') {
        $stmt = $db->prepare("SELECT s.id AS sessionId, c.name AS course, c.code, s.room, s.session_date AS date,
            COALESCE(ar.attendance_status, 'absent') AS status, ar.check_in_at AS checkInRaw, ar.check_out_at AS checkOutRaw
            FROM class_sessions s JOIN courses c ON c.id=s.course_id
            LEFT JOIN attendance_records ar ON ar.class_session_id=s.id AND ar.student_id=?
            WHERE (ar.id IS NOT NULL OR EXISTS (SELECT 1 FROM course_enrollments ce WHERE ce.student_id=? AND ce.course_id=c.id))
            AND s.session_date <= CURRENT_DATE ORDER BY s.session_date DESC, s.start_time DESC");
        $stmt->execute([$studentId, $studentId]);
        $rows = array_map(static function (array $r): array {
            return ['sessionId'=>(int)$r['sessionId'], 'course'=>$r['course'], 'code'=>$r['code'], 'room'=>$r['room'] ?? '', 'date'=>$r['date'], 'status'=>strtolower($r['status']), 'checkIn'=>$r['checkInRaw'] ? date('h:i A', strtotime($r['checkInRaw'])) : '—', 'checkOut'=>$r['checkOutRaw'] ? date('h:i A', strtotime($r['checkOutRaw'])) : '—'];
        }, $stmt->fetchAll());
        respond(200, ['success'=>true, 'data'=>['records'=>$rows]]);
    }
    if ($method === 'GET' && $action === 'notifications') {
        $stmt = $db->prepare('SELECT id,type,title,message,tag,is_read,created_at FROM notifications WHERE student_id=? ORDER BY created_at DESC, id DESC');
        $stmt->execute([$studentId]);
        $rows = array_map(static function (array $r): array {
            return ['id'=>(int)$r['id'], 'type'=>$r['type'], 'title'=>$r['title'], 'message'=>$r['message'], 'tag'=>$r['tag'] ?? '', 'unread'=>!(bool)$r['is_read'], 'time'=>date('M j · g:i A', strtotime($r['created_at'])), 'action'=>in_array($r['type'], ['correction','request'], true) ? 'Correction request' : 'History'];
        }, $stmt->fetchAll());
        respond(200, ['success'=>true, 'data'=>['notifications'=>$rows, 'unreadCount'=>count(array_filter($rows, static fn($n)=>$n['unread']))]]);
    }
    if ($method === 'POST' && $action === 'notification-read') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        if (!isset($input['id']) || !ctype_digit((string)$input['id'])) respond(422, ['success'=>false, 'error'=>['message'=>'A valid notification id is required']]);
        $stmt = $db->prepare('UPDATE notifications SET is_read=1 WHERE id=? AND student_id=?');
        $stmt->execute([(int)$input['id'], $studentId]);
        if (!$stmt->rowCount()) {
            $check=$db->prepare('SELECT id FROM notifications WHERE id=? AND student_id=?'); $check->execute([(int)$input['id'],$studentId]);
            if (!$check->fetch()) respond(404, ['success'=>false,'error'=>['message'=>'Notification not found']]);
        }
        respond(200, ['success'=>true,'data'=>['updated'=>true]]);
    }
    if ($method === 'POST' && $action === 'notifications-read-all') {
        $stmt=$db->prepare('UPDATE notifications SET is_read=1 WHERE student_id=? AND is_read=0'); $stmt->execute([$studentId]);
        respond(200,['success'=>true,'data'=>['updated'=>$stmt->rowCount()]]);
    }
    if ($method === 'GET' && $action === 'requests') {
        $stmt=$db->prepare("SELECT cr.id,cr.student_id AS studentId,u.full_name AS student,cr.class_session_id AS sessionId,cr.requested_status AS requestedStatus,cr.reason,cr.status,cr.submitted_at AS submittedAt,cr.resolved_at AS resolvedAt,cr.resolved_by AS resolvedById,reviewer.full_name AS resolvedBy,cr.review_note AS reviewNote,c.name AS course,s.session_date AS date
            FROM correction_requests cr JOIN users u ON u.id=cr.student_id JOIN class_sessions s ON s.id=cr.class_session_id JOIN courses c ON c.id=s.course_id LEFT JOIN users reviewer ON reviewer.id=cr.resolved_by WHERE cr.student_id=? ORDER BY cr.submitted_at DESC,cr.id DESC");
        $stmt->execute([$studentId]);
        $rows=array_map(static function(array $r):array { $submitted=strtotime($r['submittedAt']); $resolved=$r['resolvedAt']?strtotime($r['resolvedAt']):null; $detail='Submitted '.date('F j, Y',$submitted).($r['status']==='pending'?' · Waiting for instructor review.':($resolved?' · Reviewed '.date('F j, Y',$resolved):'')); if($r['reviewNote'])$detail.=' '.$r['reviewNote']; return ['id'=>(int)$r['id'],'studentId'=>(string)$r['studentId'],'student'=>$r['student'],'sessionId'=>(int)$r['sessionId'],'course'=>$r['course'],'date'=>$r['date'],'requestedStatus'=>ucfirst($r['requestedStatus']),'reason'=>$r['reason'],'status'=>$r['status'],'submittedAt'=>$submitted*1000,'resolvedAt'=>$resolved?$resolved*1000:null,'resolvedById'=>$r['resolvedById']?(int)$r['resolvedById']:null,'resolvedBy'=>$r['resolvedBy'],'reviewNote'=>$r['reviewNote'],'detail'=>$detail]; },$stmt->fetchAll());
        respond(200,['success'=>true,'data'=>['requests'=>$rows]]);
    }
    if ($method === 'GET' && $action === 'courses') {
        $stmt=$db->prepare('SELECT DISTINCT c.id,c.name,c.code FROM courses c JOIN course_enrollments ce ON ce.course_id=c.id WHERE ce.student_id=? ORDER BY c.name'); $stmt->execute([$studentId]);
        respond(200,['success'=>true,'data'=>['courses'=>$stmt->fetchAll()]]);
    }
    if ($method === 'POST' && $action === 'requests') {
        $input=json_decode(file_get_contents('php://input'),true) ?: [];
        $date=(string)($input['date']??''); $courseId=(string)($input['courseId']??''); $status=strtolower((string)($input['status']??'')); $reason=trim((string)($input['reason']??''));
        $dateObj=DateTime::createFromFormat('!Y-m-d',$date);
        $today=(string)$db->query('SELECT CURRENT_DATE')->fetchColumn();
        if (!$dateObj || $dateObj->format('Y-m-d')!==$date || $date>$today) respond(422,['success'=>false,'error'=>['field'=>'date','message'=>'Choose a valid class date that is not in the future']]);
        if (!ctype_digit($courseId)) respond(422,['success'=>false,'error'=>['field'=>'course','message'=>'Choose a valid course']]);
        if (!in_array($status,['present','late','absent'],true)) respond(422,['success'=>false,'error'=>['field'=>'status','message'=>'Choose a valid attendance status']]);
        if (mb_strlen($reason)<12 || mb_strlen($reason)>400) respond(422,['success'=>false,'error'=>['field'=>'reason','message'=>'Reason must be between 12 and 400 characters']]);
        $stmt=$db->prepare("SELECT s.id,s.course_id FROM class_sessions s WHERE s.course_id=? AND s.session_date=? AND (EXISTS(SELECT 1 FROM course_enrollments ce WHERE ce.student_id=? AND ce.course_id=s.course_id) OR EXISTS(SELECT 1 FROM attendance_records ar WHERE ar.student_id=? AND ar.class_session_id=s.id)) LIMIT 1");
        $stmt->execute([(int)$courseId,$date,$studentId,$studentId]); $session=$stmt->fetch();
        if (!$session) respond(422,['success'=>false,'error'=>['field'=>'course','message'=>'No eligible class session was found for that course and date']]);
        $db->beginTransaction();
        try {
            $stmt=$db->prepare("INSERT INTO correction_requests(student_id,class_session_id,requested_status,reason,status,submitted_at) VALUES(?,?,?,?,'pending',CURRENT_TIMESTAMP)");
            $stmt->execute([$studentId,$session['id'],$status,$reason]); $requestId=(int)$db->lastInsertId();
            $courseStmt=$db->prepare('SELECT name,code FROM courses WHERE id=?'); $courseStmt->execute([$session['course_id']]); $course=$courseStmt->fetch();
            $message='Your correction request for '.$course['name'].' on '.date('F j, Y',strtotime($date)).' is pending review.';
            $notice=$db->prepare("INSERT INTO notifications(student_id,type,title,message,tag,is_read,created_at) VALUES(?, 'correction', 'Correction request received', ?, ?, 0, CURRENT_TIMESTAMP)");
            $notice->execute([$studentId,$message,$course['name'].' · '.$course['code']]);
            $db->commit();
        } catch (PDOException $e) {
            $db->rollBack();
            if ($e->getCode()==='23000') respond(409,['success'=>false,'error'=>['message'=>'A pending request already exists for this class session']]);
            throw $e;
        }
        respond(201,['success'=>true,'data'=>['id'=>$requestId,'status'=>'pending']]);
    }
    respond(404,['success'=>false,'error'=>['message'=>'Unknown student API action']]);
} catch (Throwable $e) {
    error_log('Student API error: '.$e->getMessage());
    respond(500,['success'=>false,'error'=>['message'=>'The request could not be completed']]);
}
