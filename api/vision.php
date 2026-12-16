<?php
declare(strict_types=1);

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'POST required']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$action = $input['action'] ?? 'check';
$imageData = $input['image'] ?? '';

if ($imageData === '') {
    echo json_encode(['success' => false, 'error' => 'No image frame provided.']);
    exit;
}

if (str_contains($imageData, ',')) {
    $imageData = explode(',', $imageData, 2)[1];
}

$binary = base64_decode($imageData, true);
if ($binary === false) {
    echo json_encode(['success' => false, 'error' => 'Invalid base64 image data.']);
    exit;
}

$uploadsDir = __DIR__ . '/../uploads';
if (!is_dir($uploadsDir)) {
    mkdir($uploadsDir, 0777, true);
}

$tempFile = $uploadsDir . '/frame_' . uniqid('', true) . '.jpg';
file_put_contents($tempFile, $binary);

$pythonScript = realpath(__DIR__ . '/../python/face_service.py');
// Map 'detect' to 'check' so both old and new callers work with face_service.py
$safeMode = match ($action) {
    'embed' => 'embed',
    default => 'check',
};

$cmd = 'python ' . escapeshellarg($pythonScript) . ' ' . escapeshellarg($safeMode) . ' ' . escapeshellarg(realpath($tempFile)) . ' 2>&1';
$rawOutput = shell_exec($cmd);

if (file_exists($tempFile)) {
    unlink($tempFile);
}

if (!$rawOutput) {
    echo json_encode(['success' => false, 'error' => 'No output from Python face service.']);
    exit;
}

$lines = array_filter(array_map('trim', explode("\n", trim($rawOutput))));
$lastLine = end($lines) ?: '{}';
$decoded = json_decode($lastLine, true);

if (!is_array($decoded)) {
    echo json_encode(['success' => false, 'error' => 'Python error: ' . $rawOutput]);
    exit;
}

echo json_encode($decoded);