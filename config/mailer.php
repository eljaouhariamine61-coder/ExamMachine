<?php
/**
 * ╔══════════════════════════════════════════════════════════════╗
 * ║  EventHub Pro — config/mailer.php                           ║
 * ║  Configuration PHPMailer                                    ║
 * ║  ENSA Marrakech — Examen PHP Avancé                         ║
 * ╚══════════════════════════════════════════════════════════════╝
 *
 * STATUT : ⚠️ Partiel — Variables SMTP manquantes à compléter
 *
 * PARTIE 2 — Complétez ce fichier :
 *   → Renseignez les constantes SMTP_* avec vos vraies valeurs
 *   → La fonction createMailer() est fournie et fonctionnelle
 *   → Vous devez créer les fonctions d'envoi dans mail/
 */

// ── TODO 2.0 — Complétez ces constantes avec vos paramètres SMTP ──────────
define('SMTP_HOST',       'smtp.gmail.com');          // Ex: smtp.gmail.com  ou  smtp.mailtrap.io
define('SMTP_PORT',       587);         // 587 (TLS) ou 465 (SSL)
define('SMTP_USER',       'eljaouhariamine61@gmail.com');          // Votre adresse email d'envoi
define('SMTP_PASS',       'ptnk vdau npvp gsjk');          // Votre mot de passe ou App Password
define('SMTP_FROM_NAME',  'EventHub Pro — ENSA Marrakech');
define('SMTP_ENCRYPTION', 'tls');       // 'tls' ou 'ssl'

// Conseil : utilisez Mailtrap (mailtrap.io) pour tester sans envoyer de vrais emails

// ── Chargement PHPMailer ───────────────────────────────────────────────────
// PHPMailer est disponible via composer dans vendor/ OU via inclusion directe
// Choisissez la méthode adaptée à votre installation :

// Option A — via Composer (recommandé)
$composerAutoload = __DIR__ . '/../vendor/autoload.php';

// Option B — inclusion directe (si pas de Composer)
$phpMailerFiles = [
    __DIR__ . '/../lib/PHPMailer/src/PHPMailer.php',
    __DIR__ . '/../lib/PHPMailer/src/SMTP.php',
    __DIR__ . '/../lib/PHPMailer/src/Exception.php',
];

if (file_exists($composerAutoload)) {
    require_once $composerAutoload;
} elseif (file_exists($phpMailerFiles[0]) && file_exists($phpMailerFiles[1]) && file_exists($phpMailerFiles[2])) {
    foreach ($phpMailerFiles as $file) {
        require_once $file;
    }
}

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

/**
 * Crée et retourne une instance PHPMailer préconfigurée.
 *
 * Paramètres SMTP déjà appliqués. Il reste à :
 *   → addAddress() — destinataire
 *   → Subject      — sujet
 *   → Body         — corps HTML
 *   → AltBody      — version texte brut
 *   → send()       — envoi
 *
 * @return PHPMailer
 */
function createMailer(): PHPMailer
{
    if (!class_exists(PHPMailer::class)) {
        throw new RuntimeException('PHPMailer non installé.');
    }

    if (SMTP_HOST === '' || SMTP_USER === '' || SMTP_PASS === '') {
        throw new RuntimeException('Configuration SMTP incomplète.');
    }

    $mail = new PHPMailer(true); // true = exceptions activées

    // Serveur SMTP
    $mail->isSMTP();
    $mail->Host       = SMTP_HOST;
    $mail->SMTPAuth   = true;
    $mail->Username   = SMTP_USER;
    $mail->Password   = SMTP_PASS;
    $mail->SMTPSecure = SMTP_ENCRYPTION;
    $mail->Port       = SMTP_PORT;
    $mail->CharSet    = 'UTF-8';

    // Expéditeur
    $mail->setFrom(SMTP_USER, SMTP_FROM_NAME);
    $mail->isHTML(true);

    return $mail;
}

/**
 * Enregistre une erreur d'email en base de données.
 *
 * STATUT : ✅ Fourni
 *
 * @param PDO    $pdo
 * @param string $type     Type d'email ('confirmation', 'alert', 'ticket')
 * @param string $to       Destinataire
 * @param string $error    Message d'erreur
 */
function logMailError(PDO $pdo, string $type, string $to, string $error): void
{
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO mail_logs (type, recipient, error_message, created_at)
             VALUES (:type, :to, :error, NOW())'
        );
        $stmt->execute([
            ':type'  => $type,
            ':to'    => $to,
            ':error' => $error,
        ]);
    } catch (PDOException $e) {
        error_log('[EventHub] logMailError DB failed: ' . $e->getMessage());
    }
}
