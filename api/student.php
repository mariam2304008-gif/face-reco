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
    session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Lax']);
    session_start();
}

/** Saves that this student has read one announcement, or all of them. Other students keep their own read state. */
function markAnnouncementsRead(PDO $db, int $studentId, ?int $alertId = null): int {
    $q=$db->prepare("INSERT IGNORE INTO alerts(user_id,audience,type,title,message,is_read,ref_key) SELECT ?,'student','read-receipt','','',1,CONCAT('read-',a.id,'-',?) FROM alerts a WHERE a.audience='student' AND a.user_id IS NULL".($alertId!==null?' AND a.id=?':''));
    $q->execute($alertId!==null?[$studentId,$studentId,$alertId]:[$studentId,$studentId]);
    return $q->rowCount();
}

startStudentSession();
$studentId = $_SESSION['student_id'] ?? null;
if (!$studentId || !is_scalar($studentId)) respond(401,['success'=>false,'error'=>['message'=>'Student login required']]);
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token']=bin2hex(random_bytes(32));
$method=$_SERVER['REQUEST_METHOD'] ?? 'GET';
if (in_array($method,['POST','PATCH','DELETE'],true)) {
    $token=$_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'],$token)) respond(403,['success'=>false,'error'=>['message'=>'Invalid CSRF token']]);
}
$action=$_GET['action'] ?? '';
try {
    $db=Database::getInstance()->getConnection();
    $identity=$db->prepare("SELECT id FROM users WHERE id=? AND role='student' AND status='active'");
    $identity->execute([(int)$studentId]);
    if (!$identity->fetch()) { unset($_SESSION['student_id']); respond(401,['success'=>false,'error'=>['message'=>'Student session is invalid']]); }

    if ($method==='GET' && $action==='bootstrap') {
        $q=$db->prepare("SELECT id,full_name,department FROM users WHERE id=? AND role='student' AND status='active'");
        $q->execute([(int)$studentId]);
        respond(200,['success'=>true,'data'=>['csrfToken'=>$_SESSION['csrf_token'],'student'=>$q->fetch()]]);
    }
    if ($method==='GET' && $action==='history') {
        $q=$db->prepare('SELECT a.id AS sessionId,c.name AS course,c.code,c.room,a.session_date AS date,a.status,a.check_in_time AS checkInRaw,a.check_out_time AS checkOutRaw FROM attendance a JOIN courses c ON c.id=a.course_id WHERE a.student_id=? ORDER BY a.session_date DESC,a.id DESC');
        $q->execute([(int)$studentId]);
        $rows=array_map(static fn(array $r):array=>['sessionId'=>(int)$r['sessionId'],'course'=>$r['course'],'code'=>$r['code'],'room'=>$r['room'],'date'=>$r['date'],'status'=>strtolower($r['status']),'checkIn'=>$r['checkInRaw']?date('h:i A',strtotime($r['checkInRaw'])):'—','checkOut'=>$r['checkOutRaw']?date('h:i A',strtotime($r['checkOutRaw'])):'—'],$q->fetchAll());
        respond(200,['success'=>true,'data'=>['records'=>$rows]]);
    }
    if ($method==='GET' && $action==='notifications') {
        // An announcement is one shared row, so "read" is kept per student in a read-receipt row: ref_key read-<alert id>-<student id>.
        $q=$db->prepare("SELECT a.id,a.type,a.title,a.message,a.tag,(a.is_read=1 OR r.id IS NOT NULL) AS is_read,a.created_at FROM alerts a LEFT JOIN alerts r ON r.audience='student' AND r.ref_key=CONCAT('read-',a.id,'-',?) WHERE a.audience='student' AND a.type<>'read-receipt' AND (a.user_id=? OR a.user_id IS NULL) ORDER BY a.created_at DESC,a.id DESC");
        $q->execute([(int)$studentId,(int)$studentId]);
        $rows=array_map(static fn(array $r):array=>['id'=>(int)$r['id'],'type'=>$r['type'],'title'=>$r['title'],'message'=>$r['message'],'tag'=>$r['tag']??'','unread'=>!(bool)$r['is_read'],'time'=>date('M j · g:i A',strtotime($r['created_at'])),'action'=>in_array($r['type'],['correction','request'],true)?'Correction request':'History'],$q->fetchAll());
        respond(200,['success'=>true,'data'=>['notifications'=>$rows,'unreadCount'=>count(array_filter($rows,static fn($n)=>$n['unread']))]]);
    }
    if ($method==='POST' && $action==='notification-read') {
        $in=json_decode(file_get_contents('php://input'),true) ?: [];
        if (!isset($in['id']) || !ctype_digit((string)$in['id'])) respond(422,['success'=>false,'error'=>['message'=>'A valid alert id is required']]);
        $q=$db->prepare("UPDATE alerts SET is_read=1 WHERE id=? AND audience='student' AND user_id=?");
        $q->execute([(int)$in['id'],(int)$studentId]);
        if (!$q->rowCount()) {
            $check=$db->prepare("SELECT user_id FROM alerts WHERE id=? AND audience='student' AND (user_id=? OR user_id IS NULL)"); $check->execute([(int)$in['id'],(int)$studentId]); $alert=$check->fetch();
            if (!$alert) respond(404,['success'=>false,'error'=>['message'=>'Alert not found']]);
            if ($alert['user_id']===null) markAnnouncementsRead($db,(int)$studentId,(int)$in['id']);
        }
        respond(200,['success'=>true,'data'=>['updated'=>true]]);
    }
    if ($method==='POST' && $action==='notifications-read-all') {
        $q=$db->prepare("UPDATE alerts SET is_read=1 WHERE audience='student' AND user_id=? AND is_read=0"); $q->execute([(int)$studentId]);
        respond(200,['success'=>true,'data'=>['updated'=>$q->rowCount()+markAnnouncementsRead($db,(int)$studentId)]]);
    }
    if ($method==='GET' && $action==='requests') {
        $q=$db->prepare("SELECT cr.id,cr.student_id AS studentId,u.full_name AS student,cr.course_id AS courseId,cr.requested_status AS requestedStatus,cr.reason,cr.status,UNIX_TIMESTAMP(cr.submitted_at)*1000 AS submittedAt,UNIX_TIMESTAMP(cr.resolved_at)*1000 AS resolvedAt,cr.resolved_by AS resolvedById,rv.full_name AS resolvedBy,cr.review_note AS reviewNote,c.name AS course,cr.session_date AS date FROM correction_requests cr JOIN users u ON u.id=cr.student_id JOIN courses c ON c.id=cr.course_id LEFT JOIN users rv ON rv.id=cr.resolved_by WHERE cr.student_id=? ORDER BY cr.submitted_at DESC,cr.id DESC");
        $q->execute([(int)$studentId]);
        $rows=array_map(static function(array $r):array {
            $submitted=(int)($r['submittedAt']/1000);
            $note=$r['reviewNote']!==null && trim((string)$r['reviewNote'])!=='' ? ' Note: '.$r['reviewNote'] : '';
            if ($r['status']==='approved') { $detail='Approved '.date('F j, Y',(int)($r['resolvedAt']/1000)).' · Your attendance record was updated to '.$r['requestedStatus'].'.'.$note; }
            elseif ($r['status']==='rejected') { $detail='Reviewed '.date('F j, Y',(int)($r['resolvedAt']/1000)).' · The instructor could not confirm attendance for this session.'.$note; }
            else { $detail='Submitted '.date('F j, Y',$submitted).' · Waiting for instructor review.'; }
            return ['id'=>(int)$r['id'],'studentId'=>(string)$r['studentId'],'student'=>$r['student'],'courseId'=>(int)$r['courseId'],'course'=>$r['course'],'date'=>$r['date'],'requestedStatus'=>$r['requestedStatus'],'reason'=>$r['reason'],'status'=>$r['status'],'submittedAt'=>(int)$r['submittedAt'],'resolvedAt'=>$r['resolvedAt']!==null?(int)$r['resolvedAt']:null,'resolvedBy'=>$r['resolvedBy'],'reviewNote'=>$r['reviewNote'],'detail'=>$detail];
        },$q->fetchAll());
        respond(200,['success'=>true,'data'=>['requests'=>$rows]]);
    }
    if ($method==='GET' && $action==='courses') {
        $q=$db->prepare('SELECT DISTINCT c.id,c.name,c.code FROM courses c JOIN attendance a ON a.course_id=c.id WHERE a.student_id=? ORDER BY c.name'); $q->execute([(int)$studentId]);
        respond(200,['success'=>true,'data'=>['courses'=>$q->fetchAll()]]);
    }
    if ($method==='POST' && $action==='requests') {
        $in=json_decode(file_get_contents('php://input'),true) ?: [];
        $date=(string)($in['date']??''); $courseId=(string)($in['courseId']??''); $status=(string)($in['status']??''); $reason=trim((string)($in['reason']??''));
        $parsed=DateTime::createFromFormat('!Y-m-d',$date); $today=(string)$db->query('SELECT CURRENT_DATE')->fetchColumn();
        if (!$parsed || $parsed->format('Y-m-d')!==$date || $date>$today) respond(422,['success'=>false,'error'=>['field'=>'date','message'=>'Choose a valid past class date']]);
        if (!ctype_digit($courseId)) respond(422,['success'=>false,'error'=>['field'=>'course','message'=>'Choose a valid course']]);
        if (!in_array($status,['Present','Late'],true)) respond(422,['success'=>false,'error'=>['field'=>'status','message'=>'Choose Present or Late']]);
        if (mb_strlen($reason)<12 || mb_strlen($reason)>400) respond(422,['success'=>false,'error'=>['field'=>'reason','message'=>'Reason must be between 12 and 400 characters']]);
        $q=$db->prepare('SELECT id FROM attendance WHERE student_id=? AND course_id=? AND session_date=? LIMIT 1'); $q->execute([(int)$studentId,(int)$courseId,$date]);
        if (!$q->fetch()) respond(422,['success'=>false,'error'=>['field'=>'course','message'=>'No attendance session exists for this course and date']]);
        $q=$db->prepare("SELECT id FROM correction_requests WHERE student_id=? AND course_id=? AND session_date=? AND status='pending'"); $q->execute([(int)$studentId,(int)$courseId,$date]);
        if ($q->fetch()) respond(409,['success'=>false,'error'=>['message'=>'A pending request already exists for this class session']]);
        $q=$db->prepare("INSERT INTO correction_requests(student_id,course_id,session_date,requested_status,reason,status,submitted_at) VALUES(?,?,?,?,?,'pending',CURRENT_TIMESTAMP)");
        try { $q->execute([(int)$studentId,(int)$courseId,$date,$status,$reason]); }
        catch (PDOException $e) { if ($e->getCode()==='23000') respond(409,['success'=>false,'error'=>['message'=>'A pending request already exists for this class session']]); throw $e; }
        $requestId=(int)$db->lastInsertId();
        $course=$db->prepare('SELECT name,code FROM courses WHERE id=?'); $course->execute([(int)$courseId]); $c=$course->fetch();
        $notice=$db->prepare("INSERT INTO alerts(user_id,audience,type,title,message,tag,is_read,created_at) VALUES(?,'student','correction','Correction request received',?,?,0,CURRENT_TIMESTAMP)");
        $notice->execute([(int)$studentId,'Your correction request for '.$c['name'].' on '.date('F j, Y',strtotime($date)).' is pending review.',$c['name'].' · '.$c['code']]);
        respond(201,['success'=>true,'data'=>['id'=>$requestId,'status'=>'pending']]);
    }
    respond(404,['success'=>false,'error'=>['message'=>'Unknown student API action']]);
} catch (Throwable $e) {
    error_log('Student API error: '.$e->getMessage());
    respond(500,['success'=>false,'error'=>['message'=>'The request could not be completed']]);
}