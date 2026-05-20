<?php
/**
 * EventHub Pro - pdf/ticket.php
 * Generation du ticket PDF d'inscription.
 *
 * BIBLIOTHEQUE CHOISIE : TCPDF
 * Justification : TCPDF est adapte ici car il permet de dessiner precisement un
 * ticket A5 paysage (rectangles, lignes, textes, couleurs) et fournit un QR Code
 * natif avec write2DBarcode(). On evite donc une dependance QR supplementaire
 * tout en gardant le meme PDF utilisable en telechargement et en piece jointe.
 */

require_once __DIR__ . '/../config/db.php';

/**
 * Charge TCPDF depuis les emplacements les plus courants du projet.
 */
function eventhubLoadTcpdf(): void
{
    if (class_exists('TCPDF')) {
        return;
    }

    $candidates = [
        __DIR__ . '/../lib/tcpdf/tcpdf.php',
        __DIR__ . '/../vendor/tecnickcom/tcpdf/tcpdf.php',
        __DIR__ . '/../vendor/autoload.php',
    ];

    foreach ($candidates as $path) {
        if (file_exists($path)) {
            require_once $path;
            if (class_exists('TCPDF')) {
                return;
            }
        }
    }

    throw new RuntimeException(
        'TCPDF introuvable. Placez la bibliotheque dans lib/tcpdf ou installez tecnickcom/tcpdf avec Composer.'
    );
}

function eventhubHexToRgb(string $hex): array
{
    $hex = ltrim($hex, '#');
    if (strlen($hex) !== 6 || !ctype_xdigit($hex)) {
        return [15, 31, 61];
    }

    return [
        hexdec(substr($hex, 0, 2)),
        hexdec(substr($hex, 2, 2)),
        hexdec(substr($hex, 4, 2)),
    ];
}

function eventhubFormatDate(?string $date): string
{
    if (!$date) {
        return 'Date a confirmer';
    }

    try {
        return (new DateTime($date))->format('d/m/Y a H\hi');
    } catch (Exception $e) {
        return $date;
    }
}

function eventhubAbsoluteUrl(string $path): string
{
    $baseUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : '';

    if ($baseUrl === '' && php_sapi_name() !== 'cli') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $baseUrl = $scheme . '://' . $host . '/eventhub_mvp';
    }

    if ($baseUrl === '') {
        $baseUrl = 'http://localhost/eventhub_mvp';
    }

    return $baseUrl . '/' . ltrim($path, '/');
}

function eventhubAddLabelValue(TCPDF $pdf, string $label, string $value, float $x, float $y, float $w): void
{
    $pdf->SetXY($x, $y);
    $pdf->SetFont('dejavusans', 'B', 8);
    $pdf->SetTextColor(71, 85, 105);
    $pdf->Cell(26, 5, $label, 0, 0, 'L');

    $pdf->SetFont('dejavusans', '', 8);
    $pdf->SetTextColor(15, 23, 42);
    $pdf->MultiCell($w - 26, 5, $value, 0, 'L', false, 1, $x + 26, $y);
}

/**
 * Genere le ticket PDF pour une inscription donnee.
 *
 * @param  PDO    $pdo
 * @param  int    $registrationId
 * @param  string $token           Token de desinscription
 * @param  string $output          'D' = download, 'F' = save to file, 'S' = string
 * @param  string $filePath        Chemin de sauvegarde si output = 'F'
 * @return string|void             Chemin/string selon le mode, sinon envoi direct
 */
function generateTicketPDF(
    PDO $pdo,
    int $registrationId,
    string $token,
    string $output = 'D',
    string $filePath = ''
) {
    eventhubLoadTcpdf();

    $stmt = $pdo->prepare(
        'SELECT r.id,
                r.event_id,
                r.name,
                r.email,
                r.registered_at,
                e.title,
                e.event_date,
                e.location,
                e.category,
                e.capacity,
                c.label AS category_label,
                c.color_primary,
                c.color_light,
                COUNT(reg2.id) AS registered_count
         FROM registrations r
         JOIN events e ON e.id = r.event_id
         LEFT JOIN categories c ON c.slug = e.category
         LEFT JOIN registrations reg2
                ON reg2.event_id = e.id AND reg2.status = \'confirmed\'
         WHERE r.id = :rid
           AND r.token = :token
           AND r.status = \'confirmed\'
         GROUP BY r.id, r.event_id, r.name, r.email, r.registered_at,
                  e.title, e.event_date, e.location, e.category, e.capacity,
                  c.label, c.color_primary, c.color_light'
    );
    $stmt->execute([':rid' => $registrationId, ':token' => $token]);
    $data = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$data) {
        http_response_code(404);
        die('Inscription introuvable ou token invalide.');
    }

    $categoryColors = [
        'tech'     => ['primary' => '#2563EB', 'light' => '#DBEAFE'],
        'design'   => ['primary' => '#7C3AED', 'light' => '#EDE9FE'],
        'business' => ['primary' => '#EA580C', 'light' => '#FEF3C7'],
        'science'  => ['primary' => '#16A34A', 'light' => '#DCFCE7'],
    ];

    $colors = $categoryColors[$data['category']] ?? ['primary' => '#0F1F3D', 'light' => '#F8FAFC'];
    if (!empty($data['color_primary']) && !empty($data['color_light'])) {
        $colors = ['primary' => $data['color_primary'], 'light' => $data['color_light']];
    }

    [$primaryR, $primaryG, $primaryB] = eventhubHexToRgb($colors['primary']);
    [$lightR, $lightG, $lightB] = eventhubHexToRgb($colors['light']);

    $qrData = $data['event_id'] . '|' . $registrationId . '|' . $token;
    $ticketNo = str_pad((string)$registrationId, 5, '0', STR_PAD_LEFT);
    $categoryLabel = $data['category_label'] ?: ucfirst((string)$data['category']);
    $unsubscribeUrl = eventhubAbsoluteUrl('events/unregister.php?token=' . urlencode($token));
    $downloadUrl = eventhubAbsoluteUrl('pdf/ticket.php?registration_id=' . $registrationId . '&token=' . urlencode($token));
    $logoPath = __DIR__ . '/../assets/img/logo.png';

    $pdf = new TCPDF('L', 'mm', 'A5', true, 'UTF-8', false);
    $pdf->SetCreator('EventHub Pro');
    $pdf->SetAuthor('EventHub Pro');
    $pdf->SetTitle('Ticket - ' . $data['title']);
    $pdf->SetSubject('Ticket inscription #' . $ticketNo);
    $pdf->SetKeywords('EventHub, ticket, inscription, QR Code');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(0, 0, 0);
    $pdf->SetAutoPageBreak(false, 0);
    $pdf->AddPage();

    $pdf->SetFillColor(248, 250, 252);
    $pdf->Rect(0, 0, 210, 148, 'F');

    $pdf->SetFillColor($lightR, $lightG, $lightB);
    $pdf->RoundedRect(8, 8, 194, 132, 3, '1111', 'F');

    $pdf->SetDrawColor($primaryR, $primaryG, $primaryB);
    $pdf->SetLineWidth(0.8);
    $pdf->RoundedRect(8, 8, 194, 132, 3, '1111', 'D');

    $pdf->SetFillColor($primaryR, $primaryG, $primaryB);
    $pdf->RoundedRect(8, 8, 194, 22, 3, '1100', 'F');

    if (file_exists($logoPath)) {
        $pdf->Image($logoPath, 14, 12, 34, 0, '', '', '', false, 300);
    } else {
        $pdf->SetXY(14, 13);
        $pdf->SetFont('dejavusans', 'B', 14);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->Cell(50, 8, 'EventHub Pro', 0, 0, 'L');
    }

    $pdf->SetFont('dejavusans', 'B', 14);
    $pdf->SetTextColor(255, 255, 255);
    $pdf->SetXY(135, 12);
    $pdf->Cell(58, 7, 'TICKET N ' . $ticketNo, 0, 1, 'R');
    $pdf->SetFont('dejavusans', '', 7);
    $pdf->SetXY(135, 20);
    $pdf->Cell(58, 5, 'Inscription confirmee', 0, 1, 'R');

    $pdf->SetFillColor(255, 255, 255);
    $pdf->RoundedRect(16, 38, 118, 45, 2, '1111', 'F');
    $pdf->RoundedRect(140, 38, 46, 45, 2, '1111', 'F');

    $pdf->SetXY(22, 44);
    $pdf->SetFont('dejavusans', 'B', 16);
    $pdf->SetTextColor(15, 23, 42);
    $pdf->MultiCell(104, 9, $data['title'], 0, 'L');

    eventhubAddLabelValue($pdf, 'Date :', eventhubFormatDate($data['event_date']), 22, 62, 104);
    eventhubAddLabelValue($pdf, 'Lieu :', $data['location'], 22, 71, 104);

    $style = [
        'border' => 0,
        'vpadding' => 'auto',
        'hpadding' => 'auto',
        'fgcolor' => [15, 23, 42],
        'bgcolor' => [255, 255, 255],
        'module_width' => 1,
        'module_height' => 1,
    ];
    $pdf->write2DBarcode($qrData, 'QRCODE,M', 145, 42, 36, 36, $style, 'N');
    $pdf->SetFont('dejavusans', '', 6.5);
    $pdf->SetTextColor(71, 85, 105);
    $pdf->SetXY(141, 78);
    $pdf->Cell(44, 4, 'QR: event|inscription|token', 0, 1, 'C');

    $pdf->SetFillColor(255, 255, 255);
    $pdf->RoundedRect(16, 89, 170, 25, 2, '1111', 'F');
    eventhubAddLabelValue($pdf, 'Participant :', $data['name'], 22, 94, 150);
    eventhubAddLabelValue($pdf, 'Email :', $data['email'], 22, 102, 150);
    eventhubAddLabelValue($pdf, 'Inscrit le :', eventhubFormatDate($data['registered_at']), 22, 110, 150);

    $pdf->SetFillColor($primaryR, $primaryG, $primaryB);
    $pdf->RoundedRect(16, 119, 170, 10, 2, '1111', 'F');
    $pdf->SetTextColor(255, 255, 255);
    $pdf->SetFont('dejavusans', 'B', 8);
    $pdf->SetXY(21, 121.5);
    $pdf->Cell(72, 5, strtoupper($categoryLabel), 0, 0, 'L');
    $pdf->SetFont('dejavusans', '', 8);
    $pdf->Cell(84, 5, 'Pass nominatif - places ' . (int)$data['registered_count'] . '/' . (int)$data['capacity'], 0, 0, 'R');

    $pdf->SetDrawColor($primaryR, $primaryG, $primaryB);
    $pdf->SetLineWidth(0.25);
    for ($x = 24; $x < 176; $x += 9) {
        $pdf->Line($x, 134, $x + 4, 134);
    }

    $pdf->SetFont('dejavusans', '', 6.4);
    $pdf->SetTextColor(71, 85, 105);
    $pdf->SetXY(16, 131.5);
    $pdf->Cell(170, 4, 'Desinscription : ' . $unsubscribeUrl, 0, 1, 'L');
    $pdf->SetXY(16, 136);
    $pdf->Cell(170, 4, 'Telechargement : ' . $downloadUrl, 0, 1, 'L');

    $filename = 'ticket_' . $registrationId . '.pdf';
    $output = strtoupper($output);

    if ($output === 'F') {
        if ($filePath === '') {
            $filePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $filename;
        }
        $pdf->Output($filePath, 'F');
        return $filePath;
    }

    if ($output === 'S') {
        return $pdf->Output($filename, 'S');
    }

    $pdf->Output($filename, 'D');
}

if (php_sapi_name() !== 'cli' && isset($_GET['registration_id'], $_GET['token'])) {
    try {
        $pdo = getDB();
        generateTicketPDF(
            $pdo,
            (int)$_GET['registration_id'],
            trim((string)$_GET['token']),
            'D'
        );
    } catch (Throwable $e) {
        error_log('[EventHub] ticket.php: ' . $e->getMessage());
        http_response_code(500);
        echo 'Impossible de generer le ticket PDF.';
    }
}
