<?php
declare(strict_types=1);

/**
 * Single entry point for every admin page:   /api/admin.php?action=<name>
 * Auth, role check and CSRF are enforced by AdminGuard before any controller runs.
 */
require_once __DIR__ . '/../controllers/AdminGuard.php';
require_once __DIR__ . '/../controllers/AdminDashboardController.php';
require_once __DIR__ . '/../controllers/AdminCorrectionsController.php';
require_once __DIR__ . '/../controllers/AdminUsersController.php';
require_once __DIR__ . '/../controllers/AdminAlertsController.php';
require_once __DIR__ . '/../controllers/AdminAnalyticsController.php';

$admin  = AdminGuard::requireAdmin();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string)($_GET['action'] ?? '');

try {
    $db = Database::getInstance()->getConnection();
    $dashboard   = new AdminDashboardController($db, $admin);
    $corrections = new AdminCorrectionsController($db, $admin);
    $users       = new AdminUsersController($db, $admin);
    $alerts      = new AdminAlertsController($db, $admin);
    $analytics   = new AdminAnalyticsController($db, $admin);

    // 'METHOD action' => callable returning the "data" payload (export actions stream a CSV and exit)
    $routes = [
        'GET bootstrap' => static function () use ($alerts, $dashboard, $admin): array {
            $alerts->syncRequestAlerts();
            return [
                'csrfToken' => AdminGuard::csrfToken(),
                'admin'     => ['id' => $admin['id'], 'name' => $admin['full_name'], 'universityId' => $admin['university_id']],
                'badges'    => $dashboard->badges(),
            ];
        },
        // polled every ~15s by the sidebar; also turns new student requests into admin alerts
        'GET badges' => static function () use ($alerts, $dashboard): array {
            $alerts->syncRequestAlerts();
            return $dashboard->badges();
        },
        'GET dashboard'              => [$dashboard, 'overview'],
        'GET export-attendance'      => [$dashboard, 'exportAttendance'],
        'GET class-live'             => [$dashboard, 'liveClass'],

        'GET corrections'            => [$corrections, 'list'],
        'GET correction'             => [$corrections, 'get'],
        'POST correction-resolve'    => [$corrections, 'resolve'],

        'GET users'                  => [$users, 'list'],
        'GET user-history'           => [$users, 'history'],
        'GET users-export'           => [$users, 'export'],
        'POST user-suspend'          => [$users, 'suspend'],
        'POST user-restore'          => [$users, 'restore'],
        'POST user-scan-request'     => [$users, 'requestScan'],

        'GET alerts'                 => [$alerts, 'overview'],
        'POST announce'              => [$alerts, 'announce'],
        'POST alert-read'            => [$alerts, 'markRead'],
        'GET logs'                   => [$alerts, 'logs'],
        'POST logs-clear'            => [$alerts, 'clearLogs'],

        'GET analytics'              => [$analytics, 'overview'],
    ];

    $handler = $routes["$method $action"] ?? null;
    if ($handler === null) {
        $known = array_filter(array_keys($routes), static fn($key) => str_ends_with($key, ' ' . $action));
        if ($known) {
            AdminGuard::fail(405, 'Method not allowed for this action');
        }
        AdminGuard::fail(404, 'Unknown admin API action');
    }

    AdminGuard::ok($handler());
} catch (Throwable $e) {
    if ($db ?? null) {
        try { if ($db->inTransaction()) { $db->rollBack(); } } catch (Throwable $ignored) {}
    }
    error_log('Admin API error [' . $action . ']: ' . $e->getMessage());
    AdminGuard::fail(500, 'The request could not be completed');
}
