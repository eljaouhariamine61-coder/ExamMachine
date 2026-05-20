<?php
/**
 * EventHub Pro - events/unregister.php
 * Désinscription via lien unique envoyé par email.
 */

require_once __DIR__ . '/../config/db.php';

$token = isset($_GET['token']) ? trim((string)$_GET['token']) : '';
$status = 'error';
$title = 'Lien invalide';
$message = 'Le lien de désinscription est invalide ou incomplet.';
$eventId = null;

if ($token !== '') {
    try {
        $pdo = getDB();

        $stmt = $pdo->prepare(
            'SELECT r.id,
                    r.status,
                    r.name,
                    r.email,
                    e.id AS event_id,
                    e.title AS event_title
             FROM registrations r
             JOIN events e ON e.id = r.event_id
             WHERE r.token = :token
             LIMIT 1'
        );
        $stmt->execute([':token' => $token]);
        $registration = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$registration) {
            http_response_code(404);
            $message = 'Aucune inscription ne correspond à ce lien.';
        } elseif ($registration['status'] === 'cancelled') {
            $status = 'info';
            $title = 'Déjà désinscrit';
            $eventId = (int)$registration['event_id'];
            $message = 'Votre inscription à « ' . $registration['event_title'] . ' » était déjà annulée.';
        } else {
            $stmt = $pdo->prepare(
                "UPDATE registrations
                 SET status = 'cancelled', updated_at = NOW()
                 WHERE id = :id"
            );
            $stmt->execute([':id' => (int)$registration['id']]);

            $status = 'success';
            $title = 'Désinscription confirmée';
            $eventId = (int)$registration['event_id'];
            $message = 'Votre place pour « ' . $registration['event_title'] . ' » a été libérée.';
        }
    } catch (Throwable $e) {
        error_log('[EventHub] unregister.php: ' . $e->getMessage());
        http_response_code(500);
        $message = 'Erreur serveur pendant la désinscription.';
    }
}

$homeUrl = '../index.html';
$eventUrl = $eventId ? '../pdf/report.php?event_id=' . urlencode((string)$eventId) : null;
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?> - EventHub Pro</title>
    <style>
        body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f1f5f9;color:#0f172a;font-family:Arial,sans-serif}
        .box{width:min(560px,92vw);background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:30px;box-shadow:0 22px 52px rgba(15,23,42,.14)}
        .badge{display:inline-flex;align-items:center;justify-content:center;width:44px;height:44px;border-radius:14px;margin-bottom:16px;font-weight:800}
        .success{background:#dcfce7;color:#166534}.error{background:#fee2e2;color:#991b1b}.info{background:#dbeafe;color:#1d4ed8}
        h1{margin:0 0 10px;font-size:25px}p{margin:0 0 22px;color:#475569;line-height:1.6}
        a{display:inline-block;text-decoration:none;background:#2563eb;color:#fff;border-radius:10px;padding:11px 16px;font-weight:700}
    </style>
</head>
<body>
    <main class="box">
        <div class="badge <?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>">
            <?= $status === 'success' ? 'OK' : ($status === 'info' ? 'i' : '!') ?>
        </div>
        <h1><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></h1>
        <p><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
        <a href="<?= htmlspecialchars($homeUrl, ENT_QUOTES, 'UTF-8') ?>">Retour aux événements</a>
    </main>
</body>
</html>
