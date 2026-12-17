<?php
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../models/Settings.php';
require_once __DIR__ . '/../models/FaceMatch.php';
require_once __DIR__ . '/../models/AdminSupport.php';
require_once __DIR__ . '/../controllers/ScanStrategy.php';

/**
 * Mark attendance: is the person in front of the camera the signed-in student?
 *   POST {frames: [dataUrl, ...]}   1 to 3 camera frames taken about half a second apart
 *                                   (at least 2 while "3D Liveness Detection" is on in System Settings)
 * Each frame is compared with the student's enrolled template (face_templates) using the same engine,
 * cosine threshold and key as api/enroll_face.php. The System Settings rules (confidence threshold,
 * liveness, automatic/manual mode) are applied through ScanStrategy.
 * A passed scan is kept in $_SESSION['face_verified'] = ['user_id' => id, 'at' => unix time],
 * so a check-in can require a recent match.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST only.', 405);
set_time_limit(90);
$user = require_login();
if ($user['role'] !== 'student') fail('Only students can scan for attendance.', 403);
if (!(int)$user['face_enrolled']) fail('Your Face ID is pending, so check-in is turned off.', 409);

$st = db()->prepare('SELECT template FROM face_templates WHERE user_id = ?');
$st->execute([$user['id']]);
$blob = $st->fetchColumn();
if ($blob === false) fail('No Face ID on file. Please register your face again.', 409);
$template = decrypt_template($blob);

$settings = (new Settings())->getSettings();
$livenessRequired = (int)$settings['liveness_enabled'] === 1;
$strategy = (new ScanContext((string)$settings['operating_mode']))->getStrategy();

$frames = body()['frames'] ?? [];
if (!is_array($frames) || count($frames) < 1 || count($frames) > 3)
    fail('Send 1 to 3 camera frames.', 422);
if ($livenessRequired && count($frames) < 2)
    fail('Liveness detection is on: send at least 2 frames taken a moment apart.', 422);

// Runs even after exit(), so frames are always deleted
$tmpFiles = [];
register_shutdown_function(function () use (&$tmpFiles) {
    foreach ($tmpFiles as $f) @unlink($f);
});

$scores = $confidences = $poses = [];
foreach (array_values($frames) as $i => $dataUrl) {
    $n = $i + 1;
    if (!is_string($dataUrl) || !preg_match('#^data:image/(jpeg|png);base64,#', $dataUrl))
        fail("Frame $n is not a valid image.", 422);

    $bin = base64_decode(substr($dataUrl, strpos($dataUrl, ',') + 1), true);
    if ($bin === false || strlen($bin) > 2 * 1024 * 1024 || !getimagesizefromstring($bin))
        fail("Frame $n is not a valid image.", 422);

    $tmp = tempnam(sys_get_temp_dir(), 'ver_');
    $tmpFiles[] = $tmp;
    file_put_contents($tmp, $bin);

    $res = run_face('embed', $tmp);
    if (empty($res['success']))
        fail("Frame $n: " . ($res['error'] ?? 'no clear face detected.'), 422);
    if (($res['faces_count'] ?? 1) > 1)
        fail("Frame $n has more than one face.", 422);

    $scores[]      = FaceMatch::cosine($res['embedding'], $template);
    $confidences[] = (float)($res['confidence'] ?? 0);

    if ($livenessRequired) {
        $chk = run_face('check', $tmp);
        if (!empty($chk['success']) && isset($chk['debug'])) $poses[] = $chk['debug'];
    }
}

$score      = min($scores);          // every frame must be the enrolled student
$confidence = min($confidences);
$matched    = $score >= COSINE_THRESHOLD;
$livenessPassed = !$livenessRequired
    || (count($poses) === count($frames) && FaceMatch::hasMicroMovement($poses));

$verdict = $matched
    ? $strategy->evaluateScan($confidence, (int)$settings['confidence_threshold'], $livenessPassed, $livenessRequired)
    : ['accepted' => false, 'reason' => 'This face does not match your enrolled Face ID.'];

if ($verdict['accepted']) {
    $_SESSION['face_verified'] = ['user_id' => (int)$user['id'], 'at' => time()];
} else {
    unset($_SESSION['face_verified']);
    SystemLog::write(db(), 'warn', 'Recognition',
        "Face scan refused for {$user['full_name']} (ID {$user['university_id']}): {$verdict['reason']}");
}

out([
    'success'    => true,
    'verified'   => $verdict['accepted'],
    'matched'    => $matched,
    'similarity' => FaceMatch::similarity($score),
    'confidence' => round($confidence, 1),
    'threshold'  => (int)$settings['confidence_threshold'],
    'liveness'   => $livenessRequired ? ($livenessPassed ? 'passed' : 'failed') : 'off',
    'mode'       => $strategy->getModeName(),
    'message'    => $verdict['reason'],
]);
