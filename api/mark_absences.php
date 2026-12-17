<?php
declare(strict_types=1);

/**
 * Marks students absent when they never checked in (System Settings › Mark "absent" after N min).
 * Safe to run as often as you like: nobody is marked twice.
 *
 *   Windows Task Scheduler, every 5 minutes on teaching days (the timetable has no weekdays, so do not
 *   schedule it on days without classes):
 *       C:\xampp\php\php.exe C:\xampp\htdocs\face-reco\api\mark_absences.php
 *   Finish an earlier day (every class of that day):
 *       C:\xampp\php\php.exe C:\xampp\htdocs\face-reco\api\mark_absences.php 2026-12-16
 *   From the browser, signed in as an admin:
 *       POST api/mark_absences.php   {"date": "2026-12-16"} (optional), header X-CSRF-Token from api/admin.php?action=bootstrap
 */
require_once __DIR__ . '/../controllers/AttendanceSweepController.php';

if (PHP_SAPI === 'cli') {
    try {
        $sweep = new AttendanceSweepController(Database::getInstance()->getConnection(), 'scheduled task');
        $result = $sweep->run($argv[1] ?? null);
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, $e->getMessage() . PHP_EOL);
        exit(2);
    } catch (Throwable $e) {
        fwrite(STDERR, 'Absence sweep failed: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
    echo json_encode(['success' => true, 'data' => $result], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    exit(0);
}

require_once __DIR__ . '/../controllers/AdminGuard.php';

$admin = AdminGuard::requireAdmin();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    AdminGuard::fail(405, 'Method not allowed for this action');
}
$in = AdminGuard::input();

try {
    $sweep = new AttendanceSweepController(Database::getInstance()->getConnection(), $admin['full_name']);
    $result = $sweep->run(isset($in['date']) ? (string)$in['date'] : null);
} catch (InvalidArgumentException $e) {
    AdminGuard::fail(422, $e->getMessage(), 'date');
} catch (Throwable $e) {
    error_log('Absence sweep error: ' . $e->getMessage());
    AdminGuard::fail(500, 'The request could not be completed');
}
AdminGuard::ok($result);
