<?php
require_once __DIR__ . '/common.php';

/**
 * Camera test on SystemSettings.html (admins only).
 *   POST {action: "check" | "embed", image: dataUrl}   returns the answer of python/face_service.py
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST only.', 405);
$user = require_login();
if ($user['role'] !== 'admin') fail('Administrator access required.', 403);
session_write_close();      // don't hold the session lock while Python runs
set_time_limit(30);

$in  = body();
$img = $in['image'] ?? '';
if (!is_string($img) || !preg_match('#^data:image/(jpeg|png);base64,#', $img))
    fail('Invalid image.', 422);

$bin = base64_decode(substr($img, strpos($img, ',') + 1), true);
if ($bin === false || strlen($bin) > 2 * 1024 * 1024 || !getimagesizefromstring($bin))
    fail('Invalid image.', 422);

$tmp = tempnam(sys_get_temp_dir(), 'cam_');
register_shutdown_function(function () use ($tmp) { @unlink($tmp); });
file_put_contents($tmp, $bin);

out(run_face(($in['action'] ?? 'check') === 'embed' ? 'embed' : 'check', $tmp));
