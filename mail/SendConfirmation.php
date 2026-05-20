<?php
/**
 * ╔══════════════════════════════════════════════════════════════╗
 * ║  EventHub Pro — mail/SendConfirmation.php                   ║
 * ║  Email de confirmation d'inscription                        ║
 * ║  ENSA Marrakech — Examen PHP Avancé                         ║
 * ╚══════════════════════════════════════════════════════════════╝
 *
 * STATUT : ✅ Complété — Partie 2.1
 *
 * IMPLÉMENTÉ :
 *   ✅  2.1.A — Chargement et personnalisation du template HTML
 *   ✅  2.1.B — Envoi avec PHPMailer + version texte brut (AltBody)
 *   ✅  2.1.C — Lien de désinscription unique via token
 *   ✅  2.1.D — Gestion des exceptions + log en base via logMailError()
 */

require_once __DIR__ . '/../config/mailer.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../pdf/ticket.php';

class SendConfirmation
{
    /**
     * Envoie l'email de confirmation d'inscription.
     *
     * @param  PDO    $pdo
     * @param  array  $event   Données de l'événement (depuis la BD)
     * @param  string $name    Nom du participant
     * @param  string $email   Email du participant
     * @param  string $token   Token unique de désinscription (VARCHAR 64)
     * @param  int|null $registrationId ID de l'inscription pour joindre le ticket PDF
     * @return bool            true si envoi réussi, false sinon
     */
    public static function send(PDO $pdo, array $event, string $name, string $email, string $token, ?int $registrationId = null): bool
    {
        // ════════════════════════════════════════════════════════════════
        // ÉTAPE 2.1.A — Charger et personnaliser le template HTML
        // ════════════════════════════════════════════════════════════════

        $templatePath = __DIR__ . '/templates/confirmation.html';

        // Vérification préventive : si le template est absent, on logue et on abandonne
        if (!file_exists($templatePath)) {
            self::logError($pdo, $email, $event['id'] ?? null,
                'Template introuvable : ' . $templatePath);
            return false;
        }

        $html = file_get_contents($templatePath);

        // ── Formatage de la date en français ─────────────────────────────
        // ex : "Samedi 20 septembre 2025 à 09h00"
        // IntlDateFormatter nécessite l'extension intl (incluse par défaut en PHP 8+).
        // Fallback sans intl si l'extension est absente.
        $eventDate = $event['event_date'] ?? $event['date'] ?? 'N/A';

        if ($eventDate !== 'N/A') {
            $dateObj = new DateTime($eventDate);

            if (class_exists('IntlDateFormatter')) {
                $fmt = new IntlDateFormatter(
                    'fr_FR',
                    IntlDateFormatter::FULL,   // "samedi 20 septembre 2025"
                    IntlDateFormatter::SHORT,  // "09:00"
                    null,
                    IntlDateFormatter::GREGORIAN,
                    "EEEE d MMMM yyyy 'à' HH'h'mm"
                );
                $formattedDate = ucfirst($fmt->format($dateObj));
            } else {
                // Fallback simple sans IntlDateFormatter
                $formattedDate = $dateObj->format('d/m/Y à H\hi');
            }
        } else {
            $formattedDate = 'Date à confirmer';
        }

        // ── Construction des URLs dynamiques ──────────────────────────────
        // BASE_URL doit être définie dans config/app.php (ex : https://eventhub.ensa.ma)
        $baseUrl        = defined('BASE_URL') ? rtrim(BASE_URL, '/') : 'http://localhost';
        $unsubscribeUrl = $baseUrl . '/events/unregister.php?token=' . urlencode($token);
        $ticketUrl      = $baseUrl . '/events/ticket.php?token='      . urlencode($token);

        // ── Remplacement des placeholders {{...}} dans le template ────────
        // htmlspecialchars() sur toutes les données utilisateur pour prévenir
        // l'injection HTML dans le corps de l'email (XSS email).
        $placeholders = [
            '{{PARTICIPANT_NAME}}' => htmlspecialchars($name,              ENT_QUOTES, 'UTF-8'),
            '{{EVENT_TITLE}}'     => htmlspecialchars($event['title'],     ENT_QUOTES, 'UTF-8'),
            '{{EVENT_DATE}}'      => htmlspecialchars($formattedDate,      ENT_QUOTES, 'UTF-8'),
            '{{EVENT_LOCATION}}'  => htmlspecialchars($event['location'],  ENT_QUOTES, 'UTF-8'),
            '{{UNSUBSCRIBE_LINK}}' => $unsubscribeUrl,  // URL : pas d'échappement HTML ici
            '{{TICKET_LINK}}'     => $ticketUrl,        // URL : pas d'échappement HTML ici
            '{{YEAR}}'            => date('Y'),
        ];

        // str_replace accepte un tableau de recherches et remplacements en une seule passe
        $html = str_replace(
            array_keys($placeholders),
            array_values($placeholders),
            $html
        );

        // ════════════════════════════════════════════════════════════════
        // ÉTAPE 2.1.B — Envoyer avec PHPMailer
        // ════════════════════════════════════════════════════════════════

        try {
            // createMailer() est défini dans config/mailer.php :
            // configure SMTP (host, port, auth, TLS) et retourne une instance PHPMailer.
            $mail = createMailer();

            // Destinataire
            $mail->addAddress($email, $name);

            // Objet de l'email
            $mail->Subject = 'Votre inscription — ' . $event['title'];

            // Corps HTML
            $mail->isHTML(true);
            $mail->Body    = $html;

            // Version texte brut pour les clients qui n'affichent pas le HTML
            // strip_tags() supprime toutes les balises HTML et conserve le texte visible.
            $mail->AltBody = wordwrap(
                strip_tags(str_replace(['<br>', '<br/>', '</p>', '</div>'], "\n", $html)),
                75
            );

            if ($registrationId !== null) {
                try {
                    $tempPath = sys_get_temp_dir() . '/ticket_' . $registrationId . '_' . $token . '.pdf';
                    $pdfPath = generateTicketPDF($pdo, $registrationId, $token, 'F', $tempPath);
                    if ($pdfPath && file_exists($pdfPath)) {
                        $mail->addAttachment($pdfPath, 'ticket_' . $registrationId . '.pdf');
                    }
                } catch (\Throwable $e) {
                    self::logError($pdo, $email, $event['id'] ?? null, 'Ticket PDF non joint : ' . $e->getMessage());
                }
            }

            $mail->send();

            // ── Log de succès en base ──────────────────────────────────
            self::logSuccess($pdo, $email, $event['id'] ?? null);

            return true;

        } catch (\Throwable $e) {
            // ── Log de l'erreur en base de données ────────────────────
            // On ne propage pas l'exception vers l'appelant : un échec d'email
            // ne doit pas annuler l'inscription déjà enregistrée en BD.
            // L'appelant reçoit false et peut décider d'afficher un avertissement.
            self::logError($pdo, $email, $event['id'] ?? null, $e->getMessage());

            return false;
        }
    }

    // ════════════════════════════════════════════════════════════════════
    // MÉTHODES PRIVÉES — Logging en base de données
    // ════════════════════════════════════════════════════════════════════

    /**
     * Enregistre un succès d'envoi dans mail_logs.
     */
    private static function logSuccess(PDO $pdo, string $recipient, ?int $eventId): void
    {
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO mail_logs (type, recipient, event_id, error_message, created_at)
                 VALUES ('confirmation', :recipient, :event_id, NULL, NOW())"
            );
            $stmt->execute([
                ':recipient' => $recipient,
                ':event_id'  => $eventId,
            ]);
        } catch (\PDOException $e) {
            // Échec silencieux : le log ne doit jamais bloquer le flux principal.
            error_log('[EventHub] logSuccess PDO error: ' . $e->getMessage());
        }
    }

    /**
     * Enregistre une erreur d'envoi dans mail_logs.
     * Correspond à la fonction logMailError() attendue par l'examen.
     */
    private static function logError(PDO $pdo, string $recipient, ?int $eventId, string $errorMessage): void
    {
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO mail_logs (type, recipient, event_id, error_message, created_at)
                 VALUES ('confirmation', :recipient, :event_id, :error, NOW())"
            );
            $stmt->execute([
                ':recipient' => $recipient,
                ':event_id'  => $eventId,
                ':error'     => $errorMessage,
            ]);
        } catch (\PDOException $e) {
            // Fallback : si PDO échoue aussi, on écrit dans les logs PHP système.
            error_log('[EventHub] logMailError PDO error: ' . $e->getMessage());
            error_log('[EventHub] Original mail error: ' . $errorMessage);
        }
    }
}
