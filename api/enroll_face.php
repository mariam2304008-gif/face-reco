<?php
require_once __DIR__ . '/common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST only.', 405);
set_time_limit(120);
$user = require_login();

$samples = body()['samples'] ?? [];
if (!is_array($samples) || count($samples) !== 3) fail('Exactly 3 face samples are required.', 422);

// Runs even after exit(), so photos are always deleted
$tmpFiles = [];
register_shutdown_function(function () use (&$tmpFiles) {
    foreach ($tmpFiles as $f) @unlink($f);
});


function cosine(array $a, array $b): float {
    $dot = $na = $nb = 0.0;
    foreach ($a as $i => $v) { $dot += $v * $b[$i]; $na += $v * $v; $nb += $b[$i] * $b[$i]; }
    return $dot / (sqrt($na) * sqrt($nb) + 1e-12);
}

$embeddings = [];
foreach ($samples as $i => $dataUrl) {
    $n = $i + 1;
    if (!is_string($dataUrl) || !preg_match('#^data:image/(jpeg|png);base64,#', $dataUrl))
        fail("Sample $n is not a valid image.", 422);

    $bin = base64_decode(substr($dataUrl, strpos($dataUrl, ',') + 1), true);
    if ($bin === false || strlen($bin) > 5 * 1024 * 1024 || !getimagesizefromstring($bin))
        fail("Sample $n is not a valid image.", 422);

    $tmp = tempnam(sys_get_temp_dir(), 'face_');
    $tmpFiles[] = $tmp;
    file_put_contents($tmp, $bin);

    $res = run_face('embed', $tmp);
    if (empty($res['success']))
        fail("Sample $n: " . ($res['error'] ?? 'no clear face detected.'), 422);
    if (($res['faces_count'] ?? 1) > 1)
        fail("Sample $n has more than one face.", 422);

    $embeddings[] = $res['embedding'];
}

foreach ([[0,1],[0,2],[1,2]] as [$a, $b]) {
    if (cosine($embeddings[$a], $embeddings[$b]) < COSINE_THRESHOLD)
        fail('Your samples do not appear to be the same person. Please retake them.', 422);
}

$dim = count($embeddings[0]);
$avg = array_fill(0, $dim, 0.0);
foreach ($embeddings as $e) foreach ($e as $i => $v) $avg[$i] += $v / 3;
$norm = sqrt(array_sum(array_map(fn($v) => $v * $v, $avg))) ?: 1.0;
$avg  = array_map(fn($v) => $v / $norm, $avg);

$pdo = db();
$pdo->beginTransaction();
$pdo->prepare('INSERT INTO face_templates (user_id, template, samples_count) VALUES (?, ?, 3)
               ON DUPLICATE KEY UPDATE template = VALUES(template), samples_count = 3')
    ->execute([$user['id'], encrypt_template($avg)]);
$pdo->prepare('UPDATE users SET face_enrolled = 1, face_enrolled_at = NOW() WHERE id = ?')->execute([$user['id']]);
$pdo->commit();

out(['success' => true, 'message' => 'Face enrolled.']);