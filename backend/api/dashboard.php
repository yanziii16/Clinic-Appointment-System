<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

$user  = requireUser();
$pdo   = getDB();
$role  = $_GET['role'] ?? $user['role'];
$today = $_GET['date'] ?? date('Y-m-d');

if ($role === 'Patient') {
    $patientId = ($user['role'] === 'Patient') ? (int)$user['id'] : (int)($_GET['patient_id'] ?? $user['id']);

    $upcomingCount = $pdo->prepare(
        "SELECT COUNT(*) FROM appointments
         WHERE patient_id = ? AND appointment_date >= ?
           AND status IN ('Pending', 'Confirmed', 'Waiting', 'Serving')"
    );
    $upcomingCount->execute([$patientId, $today]);

    $completedCount = $pdo->prepare(
        "SELECT COUNT(*) FROM appointments WHERE patient_id = ? AND status = 'Completed'"
    );
    $completedCount->execute([$patientId]);

    $nextApptStmt = $pdo->prepare(
        "SELECT a.*, s.name AS service_name, d.specialization, d.room_label,
                du.full_name AS doctor_name
         FROM appointments a
         JOIN services s ON s.id = a.service_id
         JOIN doctors d ON d.id = a.doctor_id
         JOIN users du ON du.id = d.user_id
         WHERE a.patient_id = ? AND a.appointment_date >= ?
           AND a.status NOT IN ('Completed', 'Cancelled', 'No-Show')
         ORDER BY a.appointment_date ASC, a.start_time ASC
         LIMIT 1"
    );
    $nextApptStmt->execute([$patientId, $today]);
    $nextAppt = $nextApptStmt->fetch() ?: null;

    $todayQueueStmt = $pdo->prepare(
        "SELECT queue_code FROM appointments
         WHERE patient_id = ? AND appointment_date = ?
           AND status NOT IN ('Cancelled', 'No-Show')
         ORDER BY start_time ASC LIMIT 1"
    );
    $todayQueueStmt->execute([$patientId, $today]);
    $queueCode = $todayQueueStmt->fetchColumn() ?: '—';

    $statusFilter = $_GET['status'] ?? '';
    $histSql = "SELECT a.id, a.reference_code, a.appointment_date, a.start_time, a.status,
                       du.full_name AS doctor_name, s.name AS service_name
                FROM appointments a
                JOIN doctors d ON d.id = a.doctor_id
                JOIN users du ON du.id = d.user_id
                JOIN services s ON s.id = a.service_id
                WHERE a.patient_id = ?";
    $params = [$patientId];
    if ($statusFilter !== '' && $statusFilter !== 'all') {
        $histSql .= " AND a.status = ?";
        $params[] = $statusFilter;
    }
    $histSql .= " ORDER BY a.appointment_date DESC, a.start_time DESC LIMIT 20";
    $histStmt = $pdo->prepare($histSql);
    $histStmt->execute($params);

    jsonOut([
        'kpis' => [
            'upcoming'        => (int)$upcomingCount->fetchColumn(),
            'completed_total' => (int)$completedCount->fetchColumn(),
            'queue_code'      => $queueCode,
        ],
        'next_appointment' => $nextAppt,
        'history'          => $histStmt->fetchAll(),
    ]);
}

if ($role === 'Staff') {
    requireRole(['Staff', 'Admin']);

    $kpiStmt = $pdo->prepare(
        "SELECT
            COUNT(*) AS total_today,
            SUM(status = 'Waiting') AS waiting_count,
            SUM(status = 'Serving') AS serving_count,
            SUM(status = 'Completed') AS completed_count,
            SUM(status = 'Cancelled') AS cancelled_count,
            AVG(CASE WHEN checked_in_at IS NOT NULL AND served_at IS NOT NULL
                THEN TIMESTAMPDIFF(MINUTE, checked_in_at, served_at) END) AS avg_wait_min
         FROM appointments WHERE appointment_date = ?"
    );
    $kpiStmt->execute([$today]);
    $kpis = $kpiStmt->fetch();

    $apptsStmt = $pdo->prepare(
        "SELECT a.id, a.start_time, a.queue_code, a.status, a.is_walk_in,
                pu.full_name AS patient_name, du.full_name AS doctor_name,
                d.room_label, s.name AS service_name
         FROM appointments a
         JOIN users pu ON pu.id = a.patient_id
         JOIN doctors d ON d.id = a.doctor_id
         JOIN users du ON du.id = d.user_id
         JOIN services s ON s.id = a.service_id
         WHERE a.appointment_date = ?
         ORDER BY a.start_time ASC, a.queue_seq ASC"
    );
    $apptsStmt->execute([$today]);
    $todayAppts = $apptsStmt->fetchAll();

    $nowServing = null;
    foreach ($todayAppts as $row) {
        if ($row['status'] === 'Serving') {
            $nowServing = $row;
            break;
        }
    }

    $updatesStmt = $pdo->query(
        'SELECT message, created_at FROM clinic_updates ORDER BY id DESC LIMIT 6'
    );

    jsonOut([
        'date'         => $today,
        'kpis'         => $kpis,
        'appointments' => $todayAppts,
        'now_serving'  => $nowServing,
        'updates'      => $updatesStmt->fetchAll(),
    ]);
}

if ($role === 'Doctor') {
    requireRole(['Doctor', 'Admin']);

    $docId = (int)($_GET['doctor_id'] ?? 0);
    if ($docId <= 0) {
        $dStmt = $pdo->prepare('SELECT id FROM doctors WHERE user_id = ?');
        $dStmt->execute([$user['id']]);
        $docId = (int)($dStmt->fetchColumn() ?: 0);
    }

    $docInfoStmt = $pdo->prepare(
        "SELECT d.id, d.specialization, d.room_label, d.availability_status, u.full_name AS doctor_name
         FROM doctors d JOIN users u ON u.id = d.user_id WHERE d.id = ?"
    );
    $docInfoStmt->execute([$docId]);
    $doctor = $docInfoStmt->fetch();

    $schedStmt = $pdo->prepare(
        "SELECT a.id, a.start_time, a.end_time, a.queue_code, a.status, a.chief_concern,
                s.name AS service_name,
                pu.id AS patient_id, pu.patient_code, pu.full_name AS patient_name,
                pu.age, pu.gender, pu.allergies
         FROM appointments a
         JOIN services s ON s.id = a.service_id
         JOIN users pu ON pu.id = a.patient_id
         WHERE a.doctor_id = ? AND a.appointment_date = ?
           AND a.status NOT IN ('Cancelled')
         ORDER BY a.start_time ASC, a.queue_seq ASC"
    );
    $schedStmt->execute([$docId, $today]);
    $schedule = $schedStmt->fetchAll();

    $currentPatient = null;
    foreach ($schedule as $item) {
        if ($item['status'] === 'Serving') {
            $currentPatient = $item;
            break;
        }
    }

    jsonOut([
        'doctor'           => $doctor,
        'schedule'         => $schedule,
        'current_patient'  => $currentPatient,
        'appointments_cnt' => count($schedule),
    ]);
}

if ($role === 'Admin') {
    requireRole(['Admin']);

    $monthStart = date('Y-m-01', strtotime($today));
    $totalPatients = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'Patient'")->fetchColumn();
    $newPatients   = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'Patient' AND created_at >= ?");
    $newPatients->execute([$monthStart . ' 00:00:00']);

    $activeDoctors = (int)$pdo->query("SELECT COUNT(*) FROM doctors WHERE is_active = 1")->fetchColumn();

    $monthAppts = $pdo->prepare(
        "SELECT COUNT(*) FROM appointments WHERE appointment_date BETWEEN ? AND ?"
    );
    $monthAppts->execute([$monthStart, $today]);

    $doctorsList = $pdo->query(
        "SELECT d.id, d.specialization, d.room_label, d.is_active, u.full_name
         FROM doctors d JOIN users u ON u.id = d.user_id ORDER BY u.full_name ASC"
    )->fetchAll();

    $staffList = $pdo->query(
        "SELECT id, full_name, staff_title, is_active
         FROM users WHERE role = 'Staff' ORDER BY full_name ASC"
    )->fetchAll();

    $servicesList = $pdo->query(
        "SELECT id, name, duration_minutes, visit_type, is_active FROM services ORDER BY id ASC"
    )->fetchAll();

    $schedulesList = $pdo->query(
        "SELECT ds.id, ds.doctor_id, ds.day_of_week, ds.start_time, ds.end_time,
                u.full_name AS doctor_name, d.room_label
         FROM doctor_schedules ds
         JOIN doctors d ON d.id = ds.doctor_id
         JOIN users u ON u.id = d.user_id
         ORDER BY u.full_name ASC, ds.day_of_week ASC"
    )->fetchAll();

    jsonOut([
        'kpis' => [
            'total_patients'     => $totalPatients,
            'new_patients_month' => (int)$newPatients->fetchColumn(),
            'active_doctors'     => $activeDoctors,
            'month_appointments' => (int)$monthAppts->fetchColumn(),
        ],
        'doctors'   => $doctorsList,
        'staff'     => $staffList,
        'services'  => $servicesList,
        'schedules' => $schedulesList,
    ]);
}

jsonOut(['error' => 'Invalid role'], 400);