<?php
require_once __DIR__ . '/../config/db.php';

$user   = requireRole(['Staff', 'Doctor', 'Admin']);
$pdo    = getDB();
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $date     = $_GET['date'] ?? date('Y-m-d');
    $doctorId = (int)($_GET['doctor_id'] ?? 0);

    $sql = "SELECT a.id, a.queue_code, a.queue_seq, a.start_time, a.checked_in_at,
                   a.status, a.is_walk_in, d.room_label,
                   pu.full_name AS patient_name, du.full_name AS doctor_name,
                   s.name AS service_name
            FROM appointments a
            JOIN users pu ON pu.id = a.patient_id
            JOIN doctors d ON d.id = a.doctor_id
            JOIN users du ON du.id = d.user_id
            JOIN services s ON s.id = a.service_id
            WHERE a.appointment_date = ?
              AND a.status NOT IN ('Cancelled', 'No-Show')";
    $params = [$date];
    if ($doctorId > 0) {
        $sql .= " AND a.doctor_id = ?";
        $params[] = $doctorId;
    }
    $sql .= " ORDER BY a.queue_seq ASC, a.start_time ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $nextSeqStmt = $pdo->prepare(
        'SELECT COALESCE(MAX(queue_seq), 0) + 1 FROM appointments WHERE appointment_date = ?'
    );
    $nextSeqStmt->execute([$date]);
    $nextNum = (int)$nextSeqStmt->fetchColumn();

    jsonOut([
        'date'             => $date,
        'queue'            => $rows,
        'next_queue_code'  => sprintf('Q%03d', $nextNum),
    ]);
}

if ($method === 'POST' && ($_GET['action'] ?? '') === 'call_next') {
    $input    = bodyJson();
    $date     = $input['date'] ?? date('Y-m-d');
    $doctorId = (int)($input['doctor_id'] ?? 0);

    $pdo->beginTransaction();

    // Complete currently serving patient(s) for that doctor (or all if doctor_id omitted)
    if ($doctorId > 0) {
        $comp = $pdo->prepare(
            "UPDATE appointments SET status = 'Completed', completed_at = NOW()
             WHERE appointment_date = ? AND doctor_id = ? AND status = 'Serving'"
        );
        $comp->execute([$date, $doctorId]);

        $nextStmt = $pdo->prepare(
            "SELECT a.id, a.queue_code, pu.full_name AS patient_name
             FROM appointments a JOIN users pu ON pu.id = a.patient_id
             WHERE a.appointment_date = ? AND a.doctor_id = ?
               AND status IN ('Waiting', 'Confirmed')
             ORDER BY a.queue_seq ASC, a.start_time ASC LIMIT 1 FOR UPDATE"
        );
        $nextStmt->execute([$date, $doctorId]);
    } else {
        $comp = $pdo->prepare(
            "UPDATE appointments SET status = 'Completed', completed_at = NOW()
             WHERE appointment_date = ? AND status = 'Serving'"
        );
        $comp->execute([$date]);

        $nextStmt = $pdo->prepare(
            "SELECT a.id, a.queue_code, pu.full_name AS patient_name
             FROM appointments a JOIN users pu ON pu.id = a.patient_id
             WHERE a.appointment_date = ? AND status IN ('Waiting', 'Confirmed')
             ORDER BY a.queue_seq ASC, a.start_time ASC LIMIT 1 FOR UPDATE"
        );
        $nextStmt->execute([$date]);
    }

    $nextPatient = $nextStmt->fetch();
    if ($nextPatient) {
        $serve = $pdo->prepare(
            "UPDATE appointments SET status = 'Serving', served_at = COALESCE(served_at, NOW())
             WHERE id = ?"
        );
        $serve->execute([$nextPatient['id']]);
        logClinicUpdate($pdo, "{$nextPatient['queue_code']} ({$nextPatient['patient_name']}) is now being served");
    }

    $pdo->commit();
    jsonOut(['called' => $nextPatient ?: null]);
}

if ($method === 'PATCH') {
    $input  = bodyJson();
    $apptId = (int)($input['appointment_id'] ?? 0);
    $status = $input['status'] ?? '';

    $allowed = ['Pending', 'Confirmed', 'Waiting', 'Serving', 'Completed', 'Cancelled', 'No-Show'];
    if ($apptId <= 0 || !in_array($status, $allowed, true)) {
        jsonOut(['error' => 'Invalid appointment_id or status'], 422);
    }

    $extraSql = '';
    if ($status === 'Waiting')   $extraSql = ', checked_in_at = COALESCE(checked_in_at, NOW())';
    if ($status === 'Serving')   $extraSql = ', served_at = COALESCE(served_at, NOW())';
    if ($status === 'Completed') $extraSql = ', completed_at = COALESCE(completed_at, NOW())';

    $stmt = $pdo->prepare("UPDATE appointments SET status = ?{$extraSql} WHERE id = ?");
    $stmt->execute([$status, $apptId]);

    $info = $pdo->prepare(
        'SELECT a.queue_code, u.full_name FROM appointments a JOIN users u ON u.id = a.patient_id WHERE a.id = ?'
    );
    $info->execute([$apptId]);
    if ($row = $info->fetch()) {
        logClinicUpdate($pdo, "{$row['patient_name']} ({$row['queue_code']}) marked as {$status}");
    }

    jsonOut(['message' => 'Status updated', 'status' => $status]);
}

jsonOut(['error' => 'Method not allowed'], 405);