<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

requireRole(['Staff', 'Admin']);
$pdo = getDB();

$startDate = $_GET['start_date'] ?? date('Y-m-01');
$endDate   = $_GET['end_date'] ?? date('Y-m-d');
$doctorId  = (int)($_GET['doctor_id'] ?? 0);

$where = 'WHERE appointment_date BETWEEN ? AND ?';
$params = [$startDate, $endDate];
if ($doctorId > 0) {
    $where .= ' AND doctor_id = ?';
    $params[] = $doctorId;
}

$kpiStmt = $pdo->prepare(
    "SELECT
        COUNT(*) AS total_appointments,
        SUM(status = 'Completed') AS completed_count,
        SUM(status = 'Cancelled') AS cancelled_count,
        SUM(status = 'No-Show') AS no_show_count,
        AVG(CASE WHEN checked_in_at IS NOT NULL AND served_at IS NOT NULL
            THEN TIMESTAMPDIFF(MINUTE, checked_in_at, served_at) END) AS avg_wait_min
     FROM appointments {$where}"
);
$kpiStmt->execute($params);
$kpis = $kpiStmt->fetch();
$total = max(1, (int)($kpis['total_appointments'] ?? 0));
$kpis['completion_rate'] = round(((int)($kpis['completed_count'] ?? 0) / $total) * 100, 1);

$dailyStmt = $pdo->prepare(
    "SELECT appointment_date AS day, COUNT(*) AS count
     FROM appointments {$where}
     GROUP BY appointment_date ORDER BY appointment_date ASC"
);
$dailyStmt->execute($params);

$docStmt = $pdo->prepare(
    "SELECT d.id, u.full_name AS doctor_name, COUNT(a.id) AS count
     FROM doctors d
     JOIN users u ON u.id = d.user_id
     LEFT JOIN appointments a
       ON a.doctor_id = d.id AND a.appointment_date BETWEEN ? AND ?
     GROUP BY d.id, u.full_name ORDER BY count DESC"
);
$docStmt->execute([$startDate, $endDate]);

$sixMonthsAgo = date('Y-m-01', strtotime('-5 months', strtotime($endDate)));
$monthlyStmt = $pdo->prepare(
    "SELECT DATE_FORMAT(appointment_date, '%b') AS month_label,
            DATE_FORMAT(appointment_date, '%Y-%m') AS ym,
            COUNT(*) AS count
     FROM appointments
     WHERE appointment_date >= ? AND appointment_date <= ?
     GROUP BY ym, month_label ORDER BY ym ASC"
);
$monthlyStmt->execute([$sixMonthsAgo, $endDate]);

jsonOut([
    'kpis'          => $kpis,
    'daily_volume'  => $dailyStmt->fetchAll(),
    'by_doctor'     => $docStmt->fetchAll(),
    'monthly_trend' => $monthlyStmt->fetchAll(),
]);