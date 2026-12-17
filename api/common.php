<?php
declare(strict_types=1);

/* ---------- Settings ---------- */
define('PYTHON_BIN', find_python());   // needs opencv-python and numpy; set CAMPUSLENS_PYTHON to choose another Python
const FACE_SCRIPT = __DIR__ . '/../python/face_service.py';
const ALLOWED_EMAIL_DOMAIN = '@miuegypt.edu.eg';
const COSINE_THRESHOLD = 0.363;
const TEMPLATE_KEY_HEX = 'ef6bd1d9554c9e60e79f9fdbdd4a06244aaa34777dd3b05ffa279f7455a5e4c0';
const FACULTIES = ['Computer Science','Dentistry','Business Administration',
                   'Engineering','Architecture','Mass Communication','Law'];

require_once __DIR__ . '/../config/Database.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (session_status() === PHP_SESSION_NONE) session_start();

set_exception_handler(function ($e) {
    error_log((string)$e);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error. Please try again.']);
});

/* ---------- Helpers ---------- */
/** CAMPUSLENS_PYTHON, else the original computer's path, else a Python installed for the current Windows user. */
function find_python(): string {
    $default = 'C:\\Users\\Admin\\AppData\\Local\\Microsoft\\WindowsApps\\python.exe';   // from `where python`
    if ($env = getenv('CAMPUSLENS_PYTHON')) return $env;
    $home = str_replace('\\', '/', (string)getenv('USERPROFILE'));
    if ($home === '' || is_dir('C:/Users/Admin')) return $default;
    $found = array_merge(
        array_filter(["$home/miniconda3/python.exe", "$home/anaconda3/python.exe"], 'is_file'),
        array_reverse(glob("$home/AppData/Local/Programs/Python/Python3*/python.exe") ?: [])
    );
    return $found[0] ?? $default;
}
function db(): PDO { return Database::getInstance()->getConnection(); }
function out(array $d, int $code = 200) { http_response_code($code); echo json_encode($d); exit; }
function fail(string $m, int $code = 400, array $x = []) { out(['success' => false, 'message' => $m] + $x, $code); }
function body(): array { $j = json_decode(file_get_contents('php://input'), true); return is_array($j) ? $j : $_POST; }

function require_login(): array {
    if (empty($_SESSION['user_id'])) fail('Please sign in first.', 401);
    $st = db()->prepare('SELECT id, university_id, full_name, email, role, department, face_enrolled, status FROM users WHERE id = ?');
    $st->execute([$_SESSION['user_id']]);
    $u = $st->fetch();
    if (!$u || $u['status'] !== 'active') fail('Account unavailable.', 401);
    return $u;
}

/* ---------- Face template encryption ---------- */
function template_key(): string {
    if (!preg_match('/^[0-9a-f]{64}$/i', TEMPLATE_KEY_HEX))
        throw new RuntimeException('TEMPLATE_KEY_HEX is not set.');
    return hex2bin(TEMPLATE_KEY_HEX);
}

function encrypt_template(array $v): string {
    $iv = random_bytes(12);
    $ct = openssl_encrypt(json_encode($v), 'aes-256-gcm', template_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $ct);
}

function decrypt_template(string $blob): array {
    $raw  = base64_decode($blob);
    $json = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', template_key(),
                            OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    if ($json === false) throw new RuntimeException('Could not decrypt face template.');
    return json_decode($json, true);
}

/* ---------- Python face engine ---------- */
function run_face(string $mode, string $arg): array {
    $proc = proc_open([PYTHON_BIN, FACE_SCRIPT, $mode, $arg],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) return ['success' => false, 'error' => 'Could not start face engine.'];
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    proc_close($proc);

    $lines = array_values(array_filter(array_map('trim', explode("\n", $stdout))));
    $res = $lines ? json_decode(end($lines), true) : null;
    if (!is_array($res)) {
        error_log("face engine failed: $stderr");
        return ['success' => false, 'error' => 'Face engine error.'];
    }
    return $res;
}