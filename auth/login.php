<?php
declare(strict_types=1);

session_start();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/db.php';

function jsonResponse(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['success' => false, 'error' => 'Méthode non autorisée.'], 405);
}

$body = file_get_contents('php://input');
$data = json_decode($body, true);

if (!is_array($data)) {
    jsonResponse(['success' => false, 'error' => 'Requête JSON invalide.'], 400);
}

$email = trim((string) ($data['email'] ?? ''));
$password = trim((string) ($data['password'] ?? ''));

if ($email === '' || $password === '') {
    jsonResponse(['success' => false, 'error' => 'Email et mot de passe sont requis.'], 422);
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    jsonResponse(['success' => false, 'error' => 'Adresse email invalide.'], 422);
}

try {
    $pdo = getDB();
    $stmt = $pdo->prepare('SELECT id, name, email, password, role FROM users WHERE email = :email LIMIT 1');
    $stmt->execute([':email' => $email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (
        !$user ||
        !password_verify($password, $user['password']) ||
        ($user['role'] ?? '') !== 'organizer'
    ) {
        jsonResponse(['success' => false, 'error' => 'Identifiants invalides ou accès refusé.'], 401);
    }

    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['user_name'] = $user['name'];
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['user_role'] = $user['role'];

    jsonResponse(['success' => true, 'message' => 'Connexion réussie.']);
} catch (PDOException $e) {
    error_log('[EventHub] auth/login.php PDO: ' . $e->getMessage());
    jsonResponse(['success' => false, 'error' => 'Erreur serveur.'], 500);
}
