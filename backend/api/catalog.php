<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

$pdo    = getDB();
$method = $_SERVER['REQUEST_METHOD'];
$type   = $_GET['type'] ?? '';

if ($method === 'GET') {
    switch ($type) {
        case 'doctors':
            $stmt = $pdo->query(
                "SELECT d.id, d.user_id, d.specialization, d.room_label,
                        d.availability_status, d.is_active, u.full_name, u.email
                 FROM doctors d
                 JOIN users u ON u.id = d.user_id
                 ORDER BY u.full_name ASC"
            );
            jsonOut(['doctors' => $stmt->fetchAll()]);

        case 'staff':
            requireRole(['Admin']);
            $stmt = $pdo->query(
                "SELECT id, full_name, email, phone, staff_title, is_active, created_at
                 FROM users
                 WHERE role = 'Staff'
                 ORDER BY full_name ASC"
            );
            jsonOut(['staff' => $stmt->fetchAll()]);

        case 'services':
            $stmt = $pdo->query(
                "SELECT id, name, duration_minutes, visit_type, is_active
                 FROM services
                 ORDER BY id ASC"
            );
            jsonOut(['services' => $stmt->fetchAll()]);

        case 'schedules':
            $doctorId = (int)($_GET['doctor_id'] ?? 0);
            $sql = "SELECT ds.id, ds.doctor_id, ds.day_of_week, ds.start_time, ds.end_time,
                           ds.break_start, ds.break_end, ds.slot_minutes,
                           u.full_name AS doctor_name, d.specialization, d.room_label
                    FROM doctor_schedules ds
                    JOIN doctors d ON d.id = ds.doctor_id
                    JOIN users u ON u.id = d.user_id";
            $params = [];
            if ($doctorId > 0) {
                $sql .= " WHERE ds.doctor_id = ?";
                $params[] = $doctorId;
            }
            $sql .= " ORDER BY u.full_name ASC, ds.day_of_week ASC, ds.start_time ASC";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            jsonOut(['schedules' => $stmt->fetchAll()]);

        default:
            $doctors = $pdo->query(
                "SELECT d.id, d.specialization, d.room_label, d.availability_status, u.full_name
                 FROM doctors d
                 JOIN users u ON u.id = d.user_id
                 WHERE d.is_active = 1 AND u.is_active = 1
                 ORDER BY u.full_name ASC"
            )->fetchAll();

            $services = $pdo->query(
                "SELECT id, name, duration_minutes, visit_type
                 FROM services
                 WHERE is_active = 1
                 ORDER BY id ASC"
            )->fetchAll();

            $schedules = $pdo->query(
                "SELECT ds.id, ds.doctor_id, ds.day_of_week, ds.start_time, ds.end_time,
                        ds.break_start, ds.break_end, ds.slot_minutes
                 FROM doctor_schedules ds
                 ORDER BY ds.doctor_id ASC, ds.day_of_week ASC"
            )->fetchAll();

            jsonOut([
                'doctors'   => $doctors,
                'services'  => $services,
                'schedules' => $schedules,
            ]);
    }
}

$input = bodyJson();

if ($method === 'POST') {
    requireRole(['Admin']);

    switch ($type) {
        case 'doctor':
            $fullName       = trim($input['full_name'] ?? '');
            $email          = strtolower(trim($input['email'] ?? ''));
            $password       = (string)($input['password'] ?? 'ClinicPass123!');
            $specialization = trim($input['specialization'] ?? '');
            $roomLabel      = trim($input['room_label'] ?? 'Room 01');

            if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $specialization === '') {
                jsonOut(['error' => 'full_name, valid email, and specialization are required'], 422);
            }

            $pdo->beginTransaction();

            $existing = $pdo->prepare('SELECT id FROM users WHERE email = ?');
            $existing->execute([$email]);
            $userId = (int)($existing->fetchColumn() ?: 0);

            if ($userId === 0) {
                $insUser = $pdo->prepare(
                    "INSERT INTO users (full_name, email, password_hash, role)
                     VALUES (?, ?, ?, 'Doctor')"
                );
                $insUser->execute([$fullName, $email, password_hash($password, PASSWORD_DEFAULT)]);
                $userId = (int)$pdo->lastInsertId();
            } else {
                $pdo->prepare("UPDATE users SET full_name = ?, role = 'Doctor', is_active = 1 WHERE id = ?")
                    ->execute([$fullName, $userId]);
            }

            $insDoc = $pdo->prepare(
                "INSERT INTO doctors (user_id, specialization, room_label, availability_status, is_active)
                 VALUES (?, ?, ?, 'Available', 1)"
            );
            $insDoc->execute([$userId, $specialization, $roomLabel]);
            $docId = (int)$pdo->lastInsertId();

            logClinicUpdate($pdo, "Added practitioner {$fullName} ({$specialization}) in {$roomLabel}");
            $pdo->commit();

            jsonOut(['message' => 'Doctor added', 'doctor_id' => $docId, 'user_id' => $userId], 201);

        case 'staff':
            $fullName   = trim($input['full_name'] ?? '');
            $email      = strtolower(trim($input['email'] ?? ''));
            $password   = (string)($input['password'] ?? 'StaffPass123!');
            $phone      = trim($input['phone'] ?? '');
            $staffTitle = trim($input['staff_title'] ?? 'Front desk');

            if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                jsonOut(['error' => 'full_name and valid email are required'], 422);
            }

            $check = $pdo->prepare('SELECT id FROM users WHERE email = ?');
            $check->execute([$email]);
            if ($check->fetch()) {
                jsonOut(['error' => 'Email already exists'], 409);
            }

            $stmt = $pdo->prepare(
                "INSERT INTO users (full_name, email, password_hash, phone, role, staff_title)
                 VALUES (?, ?, ?, ?, 'Staff', ?)"
            );
            $stmt->execute([
                $fullName,
                $email,
                password_hash($password, PASSWORD_DEFAULT),
                $phone !== '' ? $phone : null,
                $staffTitle,
            ]);
            $staffId = (int)$pdo->lastInsertId();

            logClinicUpdate($pdo, "Added clinic staff {$fullName} ({$staffTitle})");
            jsonOut(['message' => 'Staff account created', 'staff_id' => $staffId], 201);

        case 'service':
            $name      = trim($input['name'] ?? '');
            $duration  = (int)($input['duration_minutes'] ?? 30);
            $visitType = trim($input['visit_type'] ?? 'In-clinic appointment');

            if ($name === '' || $duration < 5) {
                jsonOut(['error' => 'Service name and valid duration_minutes are required'], 422);
            }

            $stmt = $pdo->prepare(
                'INSERT INTO services (name, duration_minutes, visit_type, is_active) VALUES (?, ?, ?, 1)'
            );
            $stmt->execute([$name, $duration, $visitType]);
            $serviceId = (int)$pdo->lastInsertId();

            logClinicUpdate($pdo, "Added clinic service: {$name} ({$duration} min)");
            jsonOut(['message' => 'Service added', 'service_id' => $serviceId], 201);

        case 'schedule':
            $doctorId   = (int)($input['doctor_id'] ?? 0);
            $dayOfWeek  = (int)($input['day_of_week'] ?? -1);
            $startTime  = trim($input['start_time'] ?? '');
            $endTime    = trim($input['end_time'] ?? '');
            $breakStart = !empty($input['break_start']) ? trim($input['break_start']) : null;
            $breakEnd   = !empty($input['break_end']) ? trim($input['break_end']) : null;
            $slotMin    = max(10, (int)($input['slot_minutes'] ?? 30));

            if ($doctorId <= 0 || $dayOfWeek < 0 || $dayOfWeek > 6 || $startTime === '' || $endTime === '') {
                jsonOut(['error' => 'doctor_id, day_of_week (0-6), start_time, and end_time are required'], 422);
            }

            $stmt = $pdo->prepare(
                'INSERT INTO doctor_schedules
                 (doctor_id, day_of_week, start_time, end_time, break_start, break_end, slot_minutes)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([$doctorId, $dayOfWeek, $startTime, $endTime, $breakStart, $breakEnd, $slotMin]);
            $scheduleId = (int)$pdo->lastInsertId();

            jsonOut(['message' => 'Schedule saved', 'schedule_id' => $scheduleId], 201);

        default:
            jsonOut(['error' => 'Invalid catalog type'], 400);
    }
}

if ($method === 'PATCH') {
    $id = (int)($input['id'] ?? 0);
    if ($id <= 0) {
        jsonOut(['error' => 'Record id is required'], 422);
    }

    if ($type === 'doctor_availability') {
        requireRole(['Doctor', 'Staff', 'Admin']);
        $status  = $input['availability_status'] ?? '';
        $allowed = ['Available', 'In consultation', 'On break', 'Offline'];
        if (!in_array($status, $allowed, true)) {
            jsonOut(['error' => 'Invalid availability_status'], 422);
        }
        $pdo->prepare('UPDATE doctors SET availability_status = ? WHERE id = ?')->execute([$status, $id]);
        jsonOut(['message' => 'Availability updated', 'availability_status' => $status]);
    }

    requireRole(['Admin']);

    switch ($type) {
        case 'doctor':
            $fields = [];
            $params = [];
            if (isset($input['specialization'])) {
                $fields[] = 'specialization = ?';
                $params[] = trim((string)$input['specialization']);
            }
            if (isset($input['room_label'])) {
                $fields[] = 'room_label = ?';
                $params[] = trim((string)$input['room_label']);
            }
            if (isset($input['is_active'])) {
                $fields[] = 'is_active = ?';
                $params[] = (int)(bool)$input['is_active'];
            }
            if (!$fields) {
                jsonOut(['error' => 'No fields to update'], 422);
            }
            $params[] = $id;
            $pdo->prepare('UPDATE doctors SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);
            jsonOut(['message' => 'Doctor updated']);

        case 'staff':
            $fields = [];
            $params = [];
            if (isset($input['staff_title'])) {
                $fields[] = 'staff_title = ?';
                $params[] = trim((string)$input['staff_title']);
            }
            if (isset($input['is_active'])) {
                $fields[] = 'is_active = ?';
                $params[] = (int)(bool)$input['is_active'];
            }
            if (!$fields) {
                jsonOut(['error' => 'No fields to update'], 422);
            }
            $params[] = $id;
            $pdo->prepare("UPDATE users SET " . implode(', ', $fields) . " WHERE id = ? AND role = 'Staff'")
                ->execute($params);
            jsonOut(['message' => 'Staff updated']);

        case 'service':
            $fields = [];
            $params = [];
            if (isset($input['name'])) {
                $fields[] = 'name = ?';
                $params[] = trim((string)$input['name']);
            }
            if (isset($input['duration_minutes'])) {
                $fields[] = 'duration_minutes = ?';
                $params[] = max(5, (int)$input['duration_minutes']);
            }
            if (isset($input['is_active'])) {
                $fields[] = 'is_active = ?';
                $params[] = (int)(bool)$input['is_active'];
            }
            if (!$fields) {
                jsonOut(['error' => 'No fields to update'], 422);
            }
            $params[] = $id;
            $pdo->prepare('UPDATE services SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);
            jsonOut(['message' => 'Service updated']);

        case 'schedule':
            $fields = [];
            $params = [];
            foreach (['day_of_week', 'start_time', 'end_time', 'break_start', 'break_end', 'slot_minutes'] as $col) {
                if (array_key_exists($col, $input)) {
                    $fields[] = "{$col} = ?";
                    $params[] = $input[$col];
                }
            }
            if (!$fields) {
                jsonOut(['error' => 'No fields to update'], 422);
            }
            $params[] = $id;
            $pdo->prepare('UPDATE doctor_schedules SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);
            jsonOut(['message' => 'Schedule updated']);

        default:
            jsonOut(['error' => 'Invalid catalog type'], 400);
    }
}

if ($method === 'DELETE') {
    requireRole(['Admin']);
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) {
        jsonOut(['error' => 'id is required'], 422);
    }

    if ($type === 'schedule') {
        $pdo->prepare('DELETE FROM doctor_schedules WHERE id = ?')->execute([$id]);
        jsonOut(['message' => 'Schedule deleted']);
    }

    jsonOut(['error' => 'Unsupported delete type'], 400);
}

jsonOut(['error' => 'Endpoint not found'], 404);