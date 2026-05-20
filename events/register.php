<?php
/**
 * ╔══════════════════════════════════════════════════════════════╗
 * ║  EventHub Pro — events/register.php                         ║
 * ║  Inscription d'un participant à un événement                ║
 * ║  ENSA Marrakech — Examen PHP Avancé                         ║
 * ╚══════════════════════════════════════════════════════════════╝
 *
 * STATUT : ✅ Complété — Parties 2.1 + 2.2
 *
 * IMPLÉMENTÉ :
 *   ✅  Insertion en BD avec token unique (bin2hex + random_bytes)
 *   ✅  Email de confirmation via SendConfirmation::send()
 *   ✅  Détection seuil 80% + alerte organisateur via AlertMailer
 *   ✅  Anti-doublon d'alerte via colonne events.alert_sent (UPDATE atomique)
 *   ✅  Réponse JSON complète pour mise à jour temps réel côté JS
 */

header('Content-Type: application/json');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/mailer.php';
require_once __DIR__ . '/../mail/SendConfirmation.php';
require_once __DIR__ . '/../mail/AlertMailer.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Méthode non autorisée.']);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);

// ── Validation basique (fournie) ──────────────────────────────────────────
$eventId = isset($data['event_id']) ? (int)$data['event_id'] : 0;
$name    = isset($data['name'])     ? trim($data['name'])     : '';
$email   = isset($data['email'])    ? trim($data['email'])    : '';

if (!$eventId || !$name || !$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Données manquantes ou invalides.']);
    exit;
}

try {
    $pdo = getDB();

    // ── Récupérer l'événement + comptage des inscrits confirmés (fourni) ──
    $stmt = $pdo->prepare(
        'SELECT e.*,
                COUNT(r.id) AS registered_count
         FROM events e
         LEFT JOIN registrations r
               ON r.event_id = e.id AND r.status = \'confirmed\'
         WHERE e.id = :id
         GROUP BY e.id'
    );
    $stmt->execute([':id' => $eventId]);
    $event = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$event) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Événement introuvable.']);
        exit;
    }

    // ── Vérifier capacité (fourni) ────────────────────────────────────────
    if ((int)$event['registered_count'] >= (int)$event['capacity']) {
        echo json_encode(['success' => false, 'error' => 'Événement complet.', 'full' => true]);
        exit;
    }

    // ── Vérifier doublon (fourni) ─────────────────────────────────────────
    $stmt = $pdo->prepare(
        'SELECT id FROM registrations WHERE event_id = :eid AND email = :email'
    );
    $stmt->execute([':eid' => $eventId, ':email' => $email]);
    if ($stmt->fetch()) {
        echo json_encode(['success' => false, 'error' => 'Vous êtes déjà inscrit(e) à cet événement.']);
        exit;
    }

    // ════════════════════════════════════════════════════════════════════
    // PARTIE 2.1 — Insérer l'inscription avec token unique
    // ════════════════════════════════════════════════════════════════════
    //
    // random_bytes(32) génère 32 octets cryptographiquement sécurisés
    // (source : CSPRNG du système — /dev/urandom sous Linux).
    // bin2hex() les convertit en 64 caractères hexadécimaux → VARCHAR(64).
    // Chaque token est statistiquement unique et non prévisible :
    // il sert de lien de désinscription sécurisé sans exposer l'ID en base.
    $token = bin2hex(random_bytes(32));

    $stmt = $pdo->prepare(
        'INSERT INTO registrations (event_id, name, email, token, status, registered_at)
         VALUES (:event_id, :name, :email, :token, \'confirmed\', NOW())'
    );
    $stmt->execute([
        ':event_id' => $eventId,
        ':name'     => $name,
        ':email'    => $email,
        ':token'    => $token,
    ]);

    $registrationId = (int) $pdo->lastInsertId();

    // ════════════════════════════════════════════════════════════════════
    // PARTIE 2.1 — Envoyer l'email de confirmation
    // ════════════════════════════════════════════════════════════════════
    //
    // L'échec d'envoi d'email ne doit PAS annuler l'inscription déjà
    // enregistrée en BD. SendConfirmation::send() retourne false en cas
    // d'erreur et logue dans mail_logs — on continue dans tous les cas.
    try {
        $mailSent = SendConfirmation::send($pdo, $event, $name, $email, $token, $registrationId);
    } catch (Throwable $e) {
        error_log('[EventHub] confirmation email failed: ' . $e->getMessage());
        $mailSent = false;
    }

    // ════════════════════════════════════════════════════════════════════
    // PARTIE 2.2 — Détecter le seuil 80% et envoyer l'alerte organisateur
    // ════════════════════════════════════════════════════════════════════
    //
    // On incrémente registered_count de 1 (inscription qui vient d'être faite).
    $newCount   = (int)$event['registered_count'] + 1;
    $capacity   = (int)$event['capacity'];
    $fillPct    = ($capacity > 0) ? round(($newCount / $capacity) * 100, 1) : 0;
    $isFull     = ($newCount >= $capacity);
    $alertSent  = false;

    if ($fillPct >= 80.0) {
        try {
            // AlertMailer::sendCapacityAlert() gère lui-même l'anti-doublon
            // via UPDATE atomique sur events.alert_sent.
            $alertSent = AlertMailer::sendCapacityAlert($pdo, $event);
        } catch (Throwable $e) {
            error_log('[EventHub] capacity alert failed: ' . $e->getMessage());
            $alertSent = false;
        }
    }

    // ════════════════════════════════════════════════════════════════════
    // Réponse JSON — utilisée par registerToEvent() dans app.js (Partie 4.1)
    // ════════════════════════════════════════════════════════════════════
    //
    // capacity_pct  → met à jour la barre de progression côté JS
    // is_full       → désactive le bouton "S'inscrire" si complet
    // alert_sent    → affiche un toast info si seuil 80% atteint
    // mail_sent     → info de débogage (ticket envoyé ?)
    echo json_encode([
        'success'         => true,
        'registration_id' => $registrationId,
        'token'           => $token,
        'capacity_pct'    => $fillPct,
        'registered'      => $newCount,
        'capacity'        => $capacity,
        'available'       => max(0, $capacity - $newCount),
        'is_full'         => $isFull,
        'alert_sent'      => $alertSent,
        'mail_sent'       => $mailSent,
        'message'         => 'Inscription enregistrée.' . ($mailSent ? ' Ticket envoyé par email.' : ' (Email non envoyé — vérifiez les logs.)'),
    ]);

} catch (PDOException $e) {
    error_log('[EventHub] register.php PDO: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Erreur serveur.']);
}
