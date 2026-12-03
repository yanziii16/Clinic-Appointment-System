<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

$doctorId  = (int)($_GET['doctor_id'] ?? 0);
$serviceId = (int)($_GET['service_id'] ?? 0);
$date      = $_GET['date'] ?? '';

if ($doctorId <= 0 || $serviceId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    jsonOut(['error' => 'doctor_id, service_id, and valid date (YYYY-MM-DD) are required'], 422);
}

$pdo = getDB();

$svcStmt = $pdo->prepare('SELECT duration_minutes FROM services WHERE id = ? AND is_active = 1');
$svcStmt->execute([$serviceId]);
$service = $svcStmt->fetch();
if (!$service) {
    jsonOut(['error' => 'Service not found'], 404);
}
$duration = (int)$service['duration_minutes'];

$dayOfWeek = (int)date('w', strtotime($date));
$schedStmt = $pdo->prepare(
    'SELECT start_time, end_time, break_start, break_end, slot_minutes
     FROM doctor_schedules WHERE doctor_id = ? AND day_of_week = ?'
);
$schedStmt->execute([$doctorId, $dayOfWeek]);
$schedules = $schedStmt->fetchAll();

if (!$schedules) {
    jsonOut(['date' => $date, 'doctor_id' => $doctorId, 'slots' => []]);
}

$bookedStmt = $pdo->prepare(
    "SELECT start_time, end_time FROM appointments
     WHERE doctor_id = ? AND appointment_date = ?
       AND status NOT IN ('Cancelled', 'No-Show')"
);
$bookedStmt->execute([$doctorId, $date]);
$booked = $bookedStmt->fetchAll();

$availableSlots = [];
foreach ($schedules as $sch) {
    $step     = max(15, (int)$sch['slot_minutes']) * 60;
    $winStart = strtotime("{$date} {$sch['start_time']}");
    $winEnd   = strtotime("{$date} {$sch['end_time']}");

    $brkStart = !empty($sch['break_start']) ? strtotime("{$date} {$sch['break_start']}") : null;
    $brkEnd   = !empty($sch['break_end']) ? strtotime("{$date} {$sch['break_end']}") : null;

    for ($t = $winStart; $t + ($duration * 60) <= $winEnd; $t += $step) {
        $slotStart = $t;
        $slotEnd   = $t + ($duration * 60);

        if ($brkStart !== null && $brkEnd !== null && $slotStart < $brkEnd && $slotEnd > $brkStart) {
            continue;
        }

        $overlaps = false;
        foreach ($booked as $b) {
            $bStart = strtotime("{$date} {$b['start_time']}");
            $bEnd   = strtotime("{$date} {$b['end_time']}");
            if ($slotStart < $bEnd && $slotEnd > $bStart) {
                $overlaps = true;
                break;
            }
        }

        if (!$overlaps) {
            $availableSlots[] = [
                'start_time' => date('H:i:s', $slotStart),
                'end_time'   => date('H:i:s', $slotEnd),
                'label'      => date('g:i A', $slotStart) . ' - ' . date('g:i A', $slotEnd),
            ];
        }
    }
}

jsonOut(['date' => $date, 'doctor_id' => $doctorId, 'slots' => $availableSlots]);