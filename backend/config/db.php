<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Allow local dev origins cleanly while supporting session cookies
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowedOrigins = [
    'http://localhost',
    'http://127.0.0.1',
    'http://localhost:5500',
    'http://127.0.0.1:5500',
    'http://localhost:3000',
];

if (in_array($origin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: {$origin}");
    header('Access-Control-Allow-Credentials: true');
}

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: GET, POST, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Convert uncaught PHP warnings/errors into clean JSON responses
set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

set_exception_handler(function (Throwable $e): void {
    jsonOut([
        'error' => 'Server error: ' . $e->getMessage(),
    ], 500);
});

function getDB(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $host = '127.0.0.1';
        $port = '3307'; // Matches phpMyAdmin server 127.0.0.1:3307
        $db   = 'mediqueue_db';
        $user = 'root';
        $pass = '';

        $dsn = "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4";
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
    return $pdo;
}

function jsonOut(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function bodyJson(): array {
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function requireUser(): array {
    if (empty($_SESSION['user']) || !is_array($_SESSION['user'])) {
        jsonOut(['error' => 'Unauthorized'], 401);
    }
    return $_SESSION['user'];
}

function requireRole(array $roles): array {
    $u = requireUser();
    $role = $u['role'] ?? '';
    if (!in_array($role, $roles, true)) {
        jsonOut(['error' => 'Forbidden'], 403);
    }
    return $u;
}

function logClinicUpdate(PDO $pdo, string $message): void {
    $stmt = $pdo->prepare('INSERT INTO clinic_updates (message) VALUES (?)');
    $stmt->execute([$message]);
}