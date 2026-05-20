<?php
/**
 * ╔══════════════════════════════════════════════════════════════╗
 * ║  EventHub Pro — mail/AlertMailer.php                        ║
 * ║  Email d'alerte organisateur (seuil 80%)                    ║
 * ║  ENSA Marrakech — Examen PHP Avancé                         ║
 * ╚══════════════════════════════════════════════════════════════╝
 *
 * STATUT : ✅ Complété — Partie 2.2
 *
 * IMPLÉMENTÉ :
 *   ✅  2.2.A — Anti-doublon via UPDATE atomique sur events.alert_sent
 *   ✅  2.2.B — Génération du rapport PDF en fichier temporaire
 *   ✅  2.2.C — Chargement template + envoi PHPMailer + pièce jointe PDF
 *   ✅  2.2.D — Log en base (succès et erreur) + nettoyage fichier temporaire
 *
 * ════════════════════════════════════════════════════════════════
 * QUESTION DE CONCEPTION : Comment éviter les doublons d'alerte ?
 * ════════════════════════════════════════════════════════════════
 *
 * PROBLÈME :
 *   Plusieurs participants peuvent s'inscrire simultanément (ex: race condition).
 *   Sans protection, deux requêtes concurrentes pourraient toutes les deux
 *   lire alert_sent = 0, décider d'envoyer l'alerte, et l'envoyer deux fois.
 *
 * SOLUTION CHOISIE — UPDATE atomique avec WHERE guard (approche 1 optimisée) :
 *
 *   UPDATE events SET alert_sent = 1
 *   WHERE id = :id AND alert_sent = 0
 *
 *   • Si rowCount() = 1 → c'est CETTE requête qui a "gagné" la mise à jour.
 *     On envoie l'email. Les requêtes concurrentes verront rowCount() = 0
 *     et retourneront false sans envoyer.
 *
 *   • Si rowCount() = 0 → alert_sent était déjà à 1 (envoyée par une autre
 *     requête concurrente). On abandonne silencieusement.
 *
 *   Pourquoi c'est sûr : MySQL garantit l'atomicité du UPDATE au niveau ligne
 *   (InnoDB row-level locking). Deux transactions concurrentes ne peuvent pas
 *   toutes les deux obtenir rowCount() = 1 pour le même événement.
 *
 * ALTERNATIVES ÉTUDIÉES :
 *
 *   Approche 2 — Vérifier mail_logs :
 *     SELECT COUNT(*) FROM mail_logs WHERE type='capacity_alert' AND event_id=X
 *     ❌ Race condition : deux requêtes lisent COUNT=0 simultanément → double envoi.
 *     ❌ Nécessite deux requêtes (SELECT + INSERT) non atomiques.
 *
 *   Approche 3 — Fichier lock /tmp/alert_lock_{id} :
 *     ❌ Non fiable en environnement multi-serveurs ou avec plusieurs workers PHP.
 *     ❌ Fichiers lock peuvent persister en cas de crash.
 *
 *   → L'approche 1 (UPDATE atomique + WHERE guard) est la plus robuste,
 *     compatible multi-processus, sans dépendance externe, et sans surcoût.
 */

require_once __DIR__ . '/../config/mailer.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../pdf/report.php';

class AlertMailer
{
    /**
     * Envoie l'email d'alerte de capacité à l'organisateur.
     *
     * Retourne true UNIQUEMENT si l'alerte vient d'être envoyée pour la
     * première fois (alert_sent est passé de 0 à 1 par cet appel).
     * Retourne false si l'alerte avait déjà été envoyée, ou en cas d'erreur.
     *
     * @param  PDO   $pdo
     * @param  array $event   Données complètes de l'événement (avec registered_count)
     * @return bool
     */
    public static function sendCapacityAlert(PDO $pdo, array $event): bool
    {
        // ════════════════════════════════════════════════════════════════
        // ÉTAPE 2.2.A — Anti-doublon : UPDATE atomique avec WHERE guard
        // ════════════════════════════════════════════════════════════════
        //
        // Cette requête est atomique au niveau InnoDB (row-level lock).
        // Elle ne met à jour la ligne que si alert_sent vaut encore 0.
        // rowCount() = 1 signifie que c'est cet appel qui a "verrouillé"
        // l'envoi — les appels concurrents obtiendront rowCount() = 0.
        try {
            $stmtLock = $pdo->prepare(
                'UPDATE events SET alert_sent = 1 WHERE id = :id AND alert_sent = 0'
            );
            $stmtLock->execute([':id' => (int)$event['id']]);

            if ($stmtLock->rowCount() === 0) {
                // alert_sent était déjà à 1 → alerte déjà envoyée, on abandonne.
                return false;
            }
        } catch (\PDOException $e) {
            error_log('[EventHub] AlertMailer lock PDO: ' . $e->getMessage());
            return false;
        }

        // ════════════════════════════════════════════════════════════════
        // ÉTAPE 2.2.B — Générer le rapport PDF en fichier temporaire
        // ════════════════════════════════════════════════════════════════
        //
        // generateReportPDF() est défini dans pdf/report.php.
        // Mode 'F' = écriture sur disque (File), retourne le chemin du fichier.
        $tempPdf   = sys_get_temp_dir() . '/report_event_' . (int)$event['id'] . '_' . time() . '.pdf';
        $pdfGenerated = false;

        try {
            generateReportPDF($pdo, (int)$event['id'], 'F', $tempPdf);
            $pdfGenerated = file_exists($tempPdf);
        } catch (\Exception $e) {
            // La génération PDF ne doit pas bloquer l'envoi de l'email.
            error_log('[EventHub] AlertMailer PDF generation failed: ' . $e->getMessage());
        }

        // ════════════════════════════════════════════════════════════════
        // ÉTAPE 2.2.C — Charger le template et envoyer l'email
        // ════════════════════════════════════════════════════════════════

        $templatePath = __DIR__ . '/templates/alert.html';

        // Fallback inline si le template est absent
        if (!file_exists($templatePath)) {
            $html = self::buildFallbackHtml($event);
        } else {
            $html = file_get_contents($templatePath);

            // Calcul du taux de remplissage pour l'affichage
            $registeredCount = (int)($event['registered_count'] ?? 0) + 1; // +1 inscription venant d'être faite
            $capacity        = (int)$event['capacity'];
            $fillPct         = $capacity > 0 ? round(($registeredCount / $capacity) * 100, 1) : 0;

            $baseUrl       = defined('BASE_URL') ? rtrim(BASE_URL, '/') : 'http://localhost';
            $dashboardLink = $baseUrl . '/dashboard.php?event=' . (int)$event['id'];

            // Remplacement des placeholders {{...}}
            $available = max(0, $capacity - $registeredCount);

            $placeholders = [
                '{{ORGANIZER_NAME}}'  => htmlspecialchars($event['organizer_email'], ENT_QUOTES, 'UTF-8'),
                '{{EVENT_TITLE}}'     => htmlspecialchars($event['title'],           ENT_QUOTES, 'UTF-8'),
                '{{FILL_PCT}}'        => $fillPct,
                '{{REGISTERED}}'      => $registeredCount,
                '{{CAPACITY}}'        => $capacity,
                '{{AVAILABLE}}'       => $available,   // places restantes
                '{{DASHBOARD_LINK}}' => $dashboardLink,
                '{{YEAR}}'            => date('Y'),
            ];

            $html = str_replace(
                array_keys($placeholders),
                array_values($placeholders),
                $html
            );
        }

        // ── Envoi via PHPMailer ───────────────────────────────────────────
        try {
            $mail = createMailer();

            // Destinataire : organisateur de l'événement
            $mail->addAddress($event['organizer_email']);

            $mail->Subject = '⚠️ Alerte capacité — ' . $event['title'];
            $mail->isHTML(true);
            $mail->Body    = $html;
            $mail->AltBody = wordwrap(
                strip_tags(str_replace(['<br>', '<br/>', '</p>', '</div>'], "\n", $html)),
                75
            );

            // ── Attacher le PDF s'il a été généré ────────────────────────
            if ($pdfGenerated) {
                $mail->addAttachment($tempPdf, 'rapport_event_' . (int)$event['id'] . '.pdf');
            }

            $mail->send();

            // ── Log de succès ─────────────────────────────────────────────
            self::logMail($pdo, 'capacity_alert', $event['organizer_email'], (int)$event['id'], null);

            return true;

        } catch (\Throwable $e) {
            // ── Rollback de alert_sent en cas d'échec d'envoi ─────────────
            // Si l'email échoue, on remet alert_sent à 0 pour permettre
            // une nouvelle tentative lors de la prochaine inscription.
            try {
                $pdo->prepare('UPDATE events SET alert_sent = 0 WHERE id = :id')
                    ->execute([':id' => (int)$event['id']]);
            } catch (\PDOException $rollbackEx) {
                error_log('[EventHub] AlertMailer rollback failed: ' . $rollbackEx->getMessage());
            }

            self::logMail($pdo, 'capacity_alert', $event['organizer_email'], (int)$event['id'], $e->getMessage());
            return false;

        } finally {
            // ── Nettoyage du fichier temporaire (toujours exécuté) ────────
            if ($pdfGenerated && file_exists($tempPdf)) {
                @unlink($tempPdf);
            }
        }
    }

    // ════════════════════════════════════════════════════════════════════
    // MÉTHODES PRIVÉES
    // ════════════════════════════════════════════════════════════════════

    /**
     * Insère une entrée dans mail_logs (succès ou erreur).
     *
     * @param PDO         $pdo
     * @param string      $type       'capacity_alert'
     * @param string      $recipient  Email destinataire
     * @param int         $eventId
     * @param string|null $error      null = succès, message = erreur
     */
    private static function logMail(PDO $pdo, string $type, string $recipient, int $eventId, ?string $error): void
    {
        try {
            $pdo->prepare(
                'INSERT INTO mail_logs (type, recipient, event_id, error_message, created_at)
                 VALUES (:type, :recipient, :event_id, :error, NOW())'
            )->execute([
                ':type'      => $type,
                ':recipient' => $recipient,
                ':event_id'  => $eventId,
                ':error'     => $error,
            ]);
        } catch (\PDOException $e) {
            error_log('[EventHub] AlertMailer logMail PDO: ' . $e->getMessage());
        }
    }

    /**
     * Génère un template HTML minimal si mail/templates/alert.html est absent.
     *
     * @param  array $event
     * @return string
     */
    private static function buildFallbackHtml(array $event): string
    {
        $registeredCount = (int)($event['registered_count'] ?? 0) + 1;
        $capacity        = (int)$event['capacity'];
        $fillPct         = $capacity > 0 ? round(($registeredCount / $capacity) * 100, 1) : 0;
        $title           = htmlspecialchars($event['title'],           ENT_QUOTES, 'UTF-8');
        $organizer       = htmlspecialchars($event['organizer_email'], ENT_QUOTES, 'UTF-8');
        $_year           = date('Y');

        return <<<HTML
        <!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8"></head>
        <body style="font-family:Arial,sans-serif;background:#f1f5f9;padding:32px">
          <div style="max-width:600px;margin:auto;background:#fff;border-radius:12px;padding:36px">
            <h1 style="color:#0f1f3d">⚠️ Alerte Capacité — EventHub Pro</h1>
            <p>Bonjour <strong>{$organizer}</strong>,</p>
            <p>L'événement <strong>{$title}</strong> a atteint
               <strong style="color:#f59e0b">{$fillPct}%</strong> de sa capacité.</p>
            <table style="border-collapse:collapse;width:100%">
              <tr>
                <td style="padding:8px;border:1px solid #e2e8f0">Inscrits</td>
                <td style="padding:8px;border:1px solid #e2e8f0"><strong>{$registeredCount} / {$capacity}</strong></td>
              </tr>
            </table>
            <p style="margin-top:24px;font-size:12px;color:#94a3b8">
              © {$_year} EventHub Pro — ENSA Marrakech
            </p>
          </div>
        </body></html>
        HTML;
    }
}
