<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

$user   = requireUser();
$pdo    = getDB();
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
$input  = bodyJson();

if ($method === 'POST' && ($action === 'book' || $action === 'walk_in')) {
    $isWalkIn = ($action === 'walk_in');
    if ($isWalkIn) {
        requireRole(['Staff', 'Admin']);
    }

    $doctorId  = (int)($input['doctor_id'] ?? 0);
    $serviceId = (int)($input['service_id'] ?? 0);
    $date      = $input['appointment_date'] ?? date('Y-m-d');
    $startTime = $input['start_time'] ?? ($isWalkIn ? date('H:i:s') : '');

    if ($doctorId <= 0 || $serviceId <= 0 || !$date || !$startTime) {
        jsonOut(['error' => 'Doctor, service, date, and time are required'], 422);
    }

    if ($isWalkIn) {
        $pName  = trim($input['patient_name'] ?? '');
        $pPhone = trim($input['phone'] ?? '');
        if ($pName === '') {
            jsonOut(['error' => 'Patient name is required for walk-ins'], 422);
        }
        $pCode = 'MQ-P' . random_int(1000, 9999);
        $dummyEmail = 'walkin.' . uniqid() . '@mediqueue.local';
        $pIns = $pdo->prepare(
            "INSERT INTO users (patient_code, full_name, email, password_hash, phone, role)
             VALUES (?, ?, ?, ?, ?, 'Patient')"
        );
        $pIns->execute([
            $pCode,
            $pName,
            $dummyEmail,
            password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT),
            $pPhone !== '' ? $pPhone : null,
        ]);
        $patientId   = (int)$pdo->lastInsertId();
        $patientName = $pName;
    } else {
        $patientId   = ($user['role'] === 'Patient') ? (int)$user['id'] : (int)($input['patient_id'] ?? $user['id']);
        $patientName = $user['full_name'];
    }

    $svc = $pdo->prepare('SELECT duration_minutes FROM services WHERE id = ? AND is_active = 1');
    $svc->execute([$serviceId]);
    $dur = (int)($svc->fetchColumn() ?: 30);

    $startTs = strtotime("{$date} {$startTime}");
    if ($startTs === false) {
        jsonOut(['error' => 'Invalid date or time'], 422);
    }
    $startNorm = date('H:i:s', $startTs);
    $endNorm   = date('H:i:s', $startTs + ($dur * 60));

    $pdo->beginTransaction();

    $conflict = $pdo->prepare(
        "SELECT id FROM appointments
         WHERE doctor_id = ? AND appointment_date = ?
           AND status NOT IN ('Cancelled', 'No-Show')
           AND start_time < ? AND end_time > ? FOR UPDATE"
    );
    $conflict->execute([$doctorId, $date, $endNorm, $startNorm]);
    if ($conflict->fetch()) {
        $pdo->rollBack();
        jsonOut(['error' => 'Time slot is already booked'], 409);
    }

    $seqStmt = $pdo->prepare(
        'SELECT COALESCE(MAX(queue_seq), 0) + 1 FROM appointments WHERE appointment_date = ?'
    );
    $seqStmt->execute([$date]);
    $nextSeq   = (int)$seqStmt->fetchColumn();
    $queueCode = sprintf('Q%03d', $nextSeq);
    $refCode   = 'MQ-' . date('Y', $startTs) . '-' . random_int(1000, 9999);
    $status    = $isWalkIn ? 'Waiting' : 'Confirmed';

    $ins = $pdo->prepare(
        "INSERT INTO appointments
         (reference_code, patient_id, doctor_id, service_id, appointment_date, start_time, end_time,
          checked_in_at, is_walk_in, queue_code, queue_seq, status, chief_concern)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $ins->execute([
        $refCode,
        $patientId,
        $doctorId,
        $serviceId,
        $date,
        $startNorm,
        $endNorm,
        $isWalkIn ? date('Y-m-d H:i:s') : null,
        $isWalkIn ? 1 : 0,
        $queueCode,
        $nextSeq,
        $status,
        trim($input['chief_concern'] ?? '') ?: null,
    ]);
    $apptId = (int)$pdo->lastInsertId();

    logClinicUpdate(
        $pdo,
        $isWalkIn
            ? "{$patientName} registered as walk-in ({$queueCode})"
            : "{$patientName} booked {$refCode} for {$date} at " . date('g:i A', $startTs)
    );

    $pdo->commit();
    jsonOut([
        'appointment_id' => $apptId,
        'reference_code' => $refCode,
        'queue_code'     => $queueCode,
        'status'         => $status,
    ], 201);
}

if ($method === 'PATCH' && in_array($action, ['reschedule', 'cancel'], true)) {
    $apptId = (int)($input['appointment_id'] ?? 0);
    $stmt = $pdo->prepare('SELECT * FROM appointments WHERE id = ?');
    $stmt->execute([$apptId]);
    $appt = $stmt->fetch();
    if (!$appt) {
        jsonOut(['error' => 'Not found'], 404);
    }

    $isOwner = ((int)$appt['patient_id'] === (int)$user['id']);
    $isStaff = in_array($user['role'], ['Staff', 'Admin'], true);
    if (!$isOwner && !$isStaff) {
        jsonOut(['error' => 'Forbidden'], 403);
    }

    if ($action === 'cancel') {
        $pdo->prepare("UPDATE appointments SET status = 'Cancelled' WHERE id = ?")->execute([$apptId]);
        logClinicUpdate($pdo, "Appointment {$appt['reference_code']} was cancelled");
        jsonOut(['message' => 'Cancelled']);
    }

    $newDate = $input['appointment_date'] ?? '';
    $newTime = $input['start_time'] ?? '';
    $svc = $pdo->prepare('SELECT duration_minutes FROM services WHERE id = ?');
    $svc->execute([$appt['service_id']]);
    $dur = (int)($svc->fetchColumn() ?: 30);

    $ts = strtotime("{$newDate} {$newTime}");
    if ($ts === false) {
        jsonOut(['error' => 'Invalid date or time'], 422);
    }
    $newStart = date('H:i:s', $ts);
    $newEnd   = date('H:i:s', $ts + ($dur * 60));

    $pdo->prepare(
        "UPDATE appointments SET appointment_date = ?, start_time = ?, end_time = ?, status = 'Confirmed'
         WHERE id = ?"
    )->execute([$newDate, $newStart, $newEnd, $apptId]);

    logClinicUpdate($pdo, "Appointment {$appt['reference_code']} rescheduled to {$newDate} " . date('g:i A', $ts));
    jsonOut(['message' => 'Rescheduled']);
}

jsonOut(['error' => 'Invalid request'], 400);