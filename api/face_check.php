<?php
require_once __DIR__ . '/common.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST only.', 405);

require_login();
session_write_close();      // don't hold the session lock while Python runs
set_time_limit(30);

$img = body()['image'] ?? '';
if (!is_string($img) || !preg_match('#^data:image/(jpeg|png);base64,#', $img))
    fail('Invalid image.', 422);

$bin = base64_decode(substr($img, strpos($img, ',') + 1), true);
if ($bin === false || strlen($bin) > 2 * 1024 * 1024 || !getimagesizefromstring($bin))
    fail('Invalid image.', 422);

$tmp = tempnam(sys_get_temp_dir(), 'chk_');
register_shutdown_function(function () use ($tmp) { @unlink($tmp); });
file_put_contents($tmp, $bin);

$res = run_face('check', $tmp);
if (empty($res['success'])) fail($res['error'] ?? 'Face check failed.', 500);

out([
    'success'    => true,
    'ok'         => (bool)($res['ok'] ?? false),
    'face_state' => $res['face_state'] ?? 'none',
    'pose_label' => $res['pose_label'] ?? '—',
    'faces'      => (int)($res['faces_count'] ?? 0),
]);