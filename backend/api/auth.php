<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

$action = $_GET['action'] ?? '';
$input  = bodyJson();
$pdo    = getDB();

switch ($action) {
    case 'register':
        $name     = trim($input['full_name'] ?? '');
        $email    = strtolower(trim($input['email'] ?? ''));
        $password = (string)($input['password'] ?? '');
        $phone    = trim($input['phone'] ?? '');

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 6) {
            jsonOut(['error' => 'Valid name, email, and password (min 6 chars) required'], 422);
        }

        $check = $pdo->prepare('SELECT id FROM users WHERE email = ?');
        $check->execute([$email]);
        if ($check->fetch()) {
            jsonOut(['error' => 'Email is already registered'], 409);
        }

        $pCode = 'MQ-P' . random_int(1000, 9999);
        $hash  = password_hash($password, PASSWORD_DEFAULT);
        $stmt  = $pdo->prepare(
            "INSERT INTO users (patient_code, full_name, email, password_hash, phone, role)
             VALUES (?, ?, ?, ?, ?, 'Patient')"
        );
        $stmt->execute([$pCode, $name, $email, $hash, $phone !== '' ? $phone : null]);
        $userId = (int)$pdo->lastInsertId();

        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id'           => $userId,
            'patient_code' => $pCode,
            'full_name'    => $name,
            'email'        => $email,
            'role'         => 'Patient',
            'staff_title'  => null,
        ];
        jsonOut(['message' => 'Registered successfully', 'user' => $_SESSION['user']], 201);

    case 'login':
        $email    = strtolower(trim($input['email'] ?? ''));
        $password = (string)($input['password'] ?? '');

        $stmt = $pdo->prepare(
            'SELECT id, patient_code, full_name, email, password_hash, role, staff_title, is_active
             FROM users WHERE email = ?'
        );
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user || !$user['is_active'] || !password_verify($password, $user['password_hash'])) {
            jsonOut(['error' => 'Invalid credentials'], 401);
        }

        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id'           => (int)$user['id'],
            'patient_code' => $user['patient_code'],
            'full_name'    => $user['full_name'],
            'email'        => $user['email'],
            'role'         => $user['role'],
            'staff_title'  => $user['staff_title'],
        ];
        jsonOut(['message' => 'Logged in', 'user' => $_SESSION['user']]);

    case 'logout':
        $_SESSION = [];
        session_destroy();
        jsonOut(['message' => 'Logged out']);

    case 'me':
        $user = requireUser();
        jsonOut(['user' => $user]);

    default:
        jsonOut(['error' => 'Unsupported action'], 400);
}