<?php
declare(strict_types=1);

require_once __DIR__ . '/AdminGuard.php';
require_once __DIR__ . '/../models/AdminSupport.php';

/**
 * Analytics.html: everything is computed from real attendance rows.
 * attendance rate = (present + late) / all attendance rows in the period.
 */
final class AdminAnalyticsController
{
    private const TARGET = 85;

    public function __construct(private PDO $db, private array $admin) {}

    /** GET ?action=analytics[&range=week|month] */
    public function overview(): array
    {
        $days = ($_GET['range'] ?? 'week') === 'month' ? 30 : 7;
        $today = new DateTimeImmutable((string)$this->db->query('SELECT CURDATE()')->fetchColumn());
        $from = $today->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $to = $today->format('Y-m-d');
        $prevFrom = $today->modify('-' . (2 * $days - 1) . ' days')->format('Y-m-d');
        $prevTo = $today->modify('-' . $days . ' days')->format('Y-m-d');

        $series = $this->trend($today, $days, $from, $to);
        $current = $this->periodRate($from, $to);
        $previous = $this->periodRate($prevFrom, $prevTo);
        $departments = $this->departments($from, $to, $prevFrom, $prevTo);
        $peak = $this->peakEntries($from, $to);

        $withData = array_values(array_filter($series, static fn($p) => $p['value'] !== null));
        $best = null;
        foreach ($withData as $p) {
            if ($best === null || $p['value'] > $best['value']) {
                $best = $p;
            }
        }
        $rated = array_values(array_filter($departments['rows'], static fn($d) => $d['rate'] !== null));
        $lowest = $rated ? $rated[count($rated) - 1] : null;   // rows are sorted best -> worst

        return [
            'range'  => $days === 7 ? 'week' : 'month',
            'target' => self::TARGET,
            'period' => ['from' => $from, 'to' => $to],
            'series' => $series,
            'departments' => $departments,
            'peak'   => $peak,
            'summary' => [
                'averageRate'     => $current,
                'previousAverage' => $previous,
                'delta'           => ($current !== null && $previous !== null) ? round($current - $previous, 1) : null,
                'bestDay'         => $best,
                'lowestDepartment' => $lowest ? ['name' => $lowest['name'], 'rate' => $lowest['rate']] : null,
                'busiestDoor'     => $peak['doors'][0] ?? null,
            ],
        ];
    }

    private function trend(DateTimeImmutable $today, int $days, string $from, string $to): array
    {
        $stmt = $this->db->prepare(
            "SELECT session_date, COUNT(*) AS total, SUM(status IN ('present','late')) AS attended
             FROM attendance WHERE session_date BETWEEN ? AND ? GROUP BY session_date"
        );
        $stmt->execute([$from, $to]);
        $byDate = [];
        foreach ($stmt->fetchAll() as $r) {
            $byDate[$r['session_date']] = $r;
        }
        $series = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = $today->modify("-{$i} days")->format('Y-m-d');
            $row = $byDate[$date] ?? null;
            $series[] = [
                'date'  => $date,
                'value' => $row ? round((int)$row['attended'] / (int)$row['total'] * 100, 1) : null,   // null = no classes that day
                'records' => $row ? (int)$row['total'] : 0,
            ];
        }
        return $series;
    }

    private function periodRate(string $from, string $to): ?float
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) AS total, COALESCE(SUM(status IN ('present','late')), 0) AS attended
             FROM attendance WHERE session_date BETWEEN ? AND ?"
        );
        $stmt->execute([$from, $to]);
        $r = $stmt->fetch();
        return (int)$r['total'] > 0 ? round((int)$r['attended'] / (int)$r['total'] * 100, 1) : null;
    }

    private function departments(string $from, string $to, string $prevFrom, string $prevTo): array
    {
        $students = $this->db->query("SELECT department, COUNT(*) FROM users WHERE role = 'student' GROUP BY department")
                             ->fetchAll(\PDO::FETCH_KEY_PAIR);

        $tally = function (string $a, string $b): array {
            $stmt = $this->db->prepare(
                "SELECT u.department, COUNT(*) AS total, SUM(x.status = 'present') AS present,
                        SUM(x.status = 'late') AS late, SUM(x.status = 'absent') AS absent
                 FROM attendance x JOIN users u ON u.id = x.student_id
                 WHERE x.session_date BETWEEN ? AND ? GROUP BY u.department"
            );
            $stmt->execute([$a, $b]);
            $out = [];
            foreach ($stmt->fetchAll() as $r) {
                $out[$r['department']] = $r;
            }
            return $out;
        };
        $now = $tally($from, $to);
        $before = $tally($prevFrom, $prevTo);

        $pct = static fn($part, $total): ?float => $total > 0 ? round($part / $total * 100, 1) : null;
        $rows = [];
        foreach ($students as $dept => $count) {
            $c = $now[$dept] ?? null;
            $p = $before[$dept] ?? null;
            $total = $c ? (int)$c['total'] : 0;
            $rate = $c ? $pct((int)$c['present'] + (int)$c['late'], $total) : null;
            $prevRate = $p ? $pct((int)$p['present'] + (int)$p['late'], (int)$p['total']) : null;
            $rows[] = [
                'name' => $dept, 'students' => (int)$count,
                'rate' => $rate,
                'onTime' => $c ? $pct((int)$c['present'], $total) : null,
                'late'   => $c ? $pct((int)$c['late'], $total) : null,
                'absent' => $c ? $pct((int)$c['absent'], $total) : null,
                'delta'  => ($rate !== null && $prevRate !== null) ? round($rate - $prevRate, 1) : null,
            ];
        }
        usort($rows, static fn($a, $b) => ($b['rate'] ?? -1) <=> ($a['rate'] ?? -1));

        $tot = ['total' => 0, 'present' => 0, 'late' => 0, 'absent' => 0];
        foreach ($now as $c) {
            foreach ($tot as $k => $_) {
                $tot[$k] += (int)$c[$k];
            }
        }
        $prevTotal = $this->periodRate($prevFrom, $prevTo);
        $rate = $pct($tot['present'] + $tot['late'], $tot['total']);
        return [
            'rows' => $rows,
            'university' => [
                'students' => array_sum(array_map('intval', $students)),
                'rate' => $rate, 'onTime' => $pct($tot['present'], $tot['total']),
                'late' => $pct($tot['late'], $tot['total']), 'absent' => $pct($tot['absent'], $tot['total']),
                'delta' => ($rate !== null && $prevTotal !== null) ? round($rate - $prevTotal, 1) : null,
            ],
        ];
    }

    /** Check-ins grouped into 10-minute windows (from real check_in_time values), plus the busiest doorway per room. */
    private function peakEntries(string $from, string $to): array
    {
        $stmt = $this->db->prepare(
            "SELECT c.room, c.code, a.session_date AS d, FLOOR(TIME_TO_SEC(a.check_in_time) / 600) AS bucket, COUNT(*) AS n
             FROM attendance a JOIN courses c ON c.id = a.course_id
             WHERE a.check_in_time IS NOT NULL AND a.session_date BETWEEN ? AND ?
             GROUP BY c.room, c.code, a.session_date, bucket"
        );
        $stmt->execute([$from, $to]);

        $dates = [];
        $bucketSum = [];
        $bucketTop = [];
        $rooms = [];
        foreach ($stmt->fetchAll() as $r) {
            $b = (int)$r['bucket'];
            $n = (int)$r['n'];
            $dates[$r['d']] = true;
            $bucketSum[$b] = ($bucketSum[$b] ?? 0) + $n;
            if (!isset($bucketTop[$b]) || $n > $bucketTop[$b]['n']) {
                $bucketTop[$b] = ['n' => $n, 'room' => $r['room']];
            }
            if (!isset($rooms[$r['room']]) || $n > $rooms[$r['room']]['n']) {
                $rooms[$r['room']] = ['n' => $n, 'code' => $r['code'], 'bucket' => $b];
            }
        }
        $dayCount = max(1, count($dates));
        ksort($bucketSum);

        $buckets = [];
        foreach ($bucketSum as $b => $sum) {
            $buckets[] = [
                'startMinute'   => $b * 10,
                'avgEntries'    => round($sum / $dayCount, 1),
                'busiestRoom'   => $bucketTop[$b]['room'],
                'busiestPerMin' => round($bucketTop[$b]['n'] / 10, 1),
            ];
        }

        $offline = Camera::health($this->db)['offlineRooms'];
        $doors = [];
        foreach ($rooms as $room => $info) {
            $perMin = round($info['n'] / 10, 1);
            $doors[] = [
                'room' => $room, 'code' => $info['code'], 'entries' => $info['n'], 'perMin' => $perMin,
                'windowStartMinute' => $info['bucket'] * 10,
                'level' => $perMin >= 5.5 ? 'congested' : ($perMin >= 3.5 ? 'busy' : 'normal'),
                'cameraOffline' => in_array($room, $offline, true),
            ];
        }
        usort($doors, static fn($a, $b) => $b['perMin'] <=> $a['perMin']);

        return ['buckets' => $buckets, 'doors' => $doors];
    }
}
