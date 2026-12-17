<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/Database.php';

/**
 * Every admin endpoint goes through requireAdmin().
 *  - session must hold a user_id (set by AuthController::login)
 *  - that user is re-read from the DB on EVERY call: must exist, be role=admin and status=active
 *    (so demoting/suspending an admin takes effect immediately, and a student session is refused with 403)
 *  - state-changing requests must carry the X-CSRF-Token header returned by ?action=bootstrap
 */
final class AdminGuard
{
    public static function respond(int $status, array $body): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public static function ok(array $data = [], int $status = 200): never
    {
        self::respond($status, ['success' => true, 'data' => $data]);
    }

    public static function fail(int $status, string $message, ?string $field = null): never
    {
        $error = ['message' => $message];
        if ($field !== null) {
            $error['field'] = $field;
        }
        self::respond($status, ['success' => false, 'error' => $error]);
    }

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
        session_start();
    }

    /** @return array{id:int,full_name:string,university_id:string,department:string} */
    public static function requireAdmin(bool $checkCsrf = true, bool $jsonOnly = false): array
    {
        self::startSession();
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        $userId = $_SESSION['user_id'] ?? null;
        if (!$userId || !is_scalar($userId)) {
            self::fail(401, 'Admin login required');
        }

        try {
            $stmt = Database::getInstance()->getConnection()->prepare(
                'SELECT id, full_name, university_id, department, role, status FROM users WHERE id = ? LIMIT 1'
            );
            $stmt->execute([(int)$userId]);
            $user = $stmt->fetch();
        } catch (Throwable $e) {
            error_log('Admin guard DB error: ' . $e->getMessage());
            self::fail(500, 'The request could not be completed');
        }

        if (!$user || $user['status'] !== 'active') {
            session_unset();
            self::fail(401, 'Admin session is invalid');
        }
        if ($user['role'] !== 'admin') {
            self::fail(403, 'Administrator access required');
        }

        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        $writes = in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true);
        if ($writes && $jsonOnly && stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
            self::fail(415, 'Send JSON with Content-Type: application/json');
        }
        if ($writes && $checkCsrf) {
            $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
            if (!is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
                self::fail(403, 'Invalid CSRF token');
            }
        }

        // Release the session lock on reads so the 15-second dashboard polling never queues behind itself.
        if (!$writes) {
            session_write_close();
        }

        return [
            'id'            => (int)$user['id'],
            'full_name'     => $user['full_name'],
            'university_id' => $user['university_id'],
            'department'    => $user['department'],
        ];
    }

    public static function csrfToken(): string
    {
        return (string)($_SESSION['csrf_token'] ?? '');
    }

    public static function input(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            self::fail(400, 'Invalid JSON body');
        }
        return $data;
    }

    public static function intId(mixed $value, string $field = 'id'): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value) && (int)$value > 0) {
            return (int)$value;
        }
        self::fail(422, 'A valid ' . $field . ' is required', $field);
    }

    /** Streams a UTF-8 CSV (with BOM for Excel) and exits. Cells starting with = + - @ are neutralised. */
    public static function csv(string $filename, array $header, iterable $rows): never
    {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) . '"');
        header('Cache-Control: no-store');
        echo "\xEF\xBB\xBF";
        $out = fopen('php://output', 'w');
        $guard = static function ($value): string {
            $text = (string)($value ?? '');
            return preg_match('/^[=+\-@\t\r]/', $text) ? "'" . $text : $text;
        };
        fputcsv($out, array_map($guard, $header), ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($out, array_map($guard, $row), ',', '"', '');
        }
        fclose($out);
        exit;
    }
}
