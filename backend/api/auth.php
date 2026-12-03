<?php
require_once __DIR__ . '/../config/db.php';

$action = $_GET['action'] ?? '';
$input  = getJsonInput();
$pdo    = getDB();

switch ($action) {
    case 'register':
        $name     = trim($input['full_name'] ?? '');
        $email    = strtolower(trim($input['email'] ?? ''));
        $password = $input['password'] ?? '';
        $phone    = trim($input['phone'] ?? '');

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 6) {
            jsonResponse(['error' => 'Valid name, email, and password (min 6 chars) required'], 422);
        }

        $check = $pdo->prepare('SELECT id FROM users WHERE email = ?');
        $check->execute([$email]);
        if ($check->fetch()) {
            jsonResponse(['error' => 'Email is already registered'], 409);
        }

        // Public sign-ups always default to Patient; Admin creates Staff/Doctor accounts
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare(
            'INSERT INTO users (full_name, email, password_hash, phone, role) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$name, $email, $hash, $phone ?: null, 'Patient']);
        $userId = (int)$pdo->lastInsertId();

        $_SESSION['user'] = [
            'id'        => $userId,
            'full_name' => $name,
            'email'     => $email,
            'role'      => 'Patient',
        ];
        jsonResponse(['message' => 'Registered successfully', 'user' => $_SESSION['user']], 201);

    case 'login':
        $email    = strtolower(trim($input['email'] ?? ''));
        $password = $input['password'] ?? '';

        $stmt = $pdo->prepare(
            'SELECT id, full_name, email, password_hash, role, is_active FROM users WHERE email = ?'
        );
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user || !$user['is_active'] || !password_verify($password, $user['password_hash'])) {
            jsonResponse(['error' => 'Invalid credentials'], 401);
        }

        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id'        => (int)$user['id'],
            'full_name' => $user['full_name'],
            'email'     => $user['email'],
            'role'      => $user['role'],
        ];
        jsonResponse(['message' => 'Logged in', 'user' => $_SESSION['user']]);

    case 'logout':
        $_SESSION = [];
        session_destroy();
        jsonResponse(['message' => 'Logged out']);

    case 'me':
        $user = requireAuth();
        jsonResponse(['user' => $user]);

    default:
        jsonResponse(['error' => 'Unsupported action'], 400);
}