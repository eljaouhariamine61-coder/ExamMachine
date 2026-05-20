<?php
/**
 * EventHub Pro - pdf/report.php
 * Rapport organisateur multi-pages.
 *
 * BIBLIOTHEQUE CHOISIE : TCPDF
 * Justification : le rapport demande une mise en page multi-pages avec
 * en-tetes, pieds de page, tableaux pagines et graphique en barres dessine en
 * PHP pur. TCPDF expose directement les primitives Cell(), Rect(), Line() et
 * SetFillColor(), ce qui permet de generer un PDF precis sans JavaScript ni
 * image externe.
 */

require_once __DIR__ . '/../config/db.php';

function eventhubReportLoadTcpdf(): void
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

function eventhubReportHexToRgb(string $hex): array
{
    $hex = ltrim($hex, '#');
    if (strlen($hex) !== 6 || !ctype_xdigit($hex)) {
        return [37, 99, 235];
    }

    return [
        hexdec(substr($hex, 0, 2)),
        hexdec(substr($hex, 2, 2)),
        hexdec(substr($hex, 4, 2)),
    ];
}

function eventhubReportFormatDate(?string $date): string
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

function eventhubReportColumnExists(PDO $pdo, string $table, string $column): bool
{
    try {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*)
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = :table
               AND COLUMN_NAME = :column'
        );
        $stmt->execute([':table' => $table, ':column' => $column]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (Throwable $e) {
        return false;
    }
}

function eventhubReportFirstColumn(PDO $pdo, string $table, array $candidates): ?string
{
    foreach ($candidates as $column) {
        if (eventhubReportColumnExists($pdo, $table, $column)) {
            return $column;
        }
    }

    return null;
}

function eventhubReportCurrency(float $amount): string
{
    return number_format($amount, 2, ',', ' ') . ' MAD';
}

function eventhubReportShorten(string $text, int $width): string
{
    if (function_exists('mb_strimwidth')) {
        return mb_strimwidth($text, 0, $width, '...', 'UTF-8');
    }

    return strlen($text) > $width ? substr($text, 0, max(0, $width - 3)) . '...' : $text;
}

function eventhubReportDrawHeader(TCPDF $pdf, array $event, string $generatedAt): void
{
    $logoPath = __DIR__ . '/../assets/img/logo.png';

    $pdf->SetFillColor(15, 31, 61);
    $pdf->Rect(0, 0, 210, 18, 'F');

    if (file_exists($logoPath)) {
        $pdf->Image($logoPath, 12, 4, 28, 0, '', '', '', false, 300);
    } else {
        $pdf->SetFont('dejavusans', 'B', 11);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetXY(12, 5);
        $pdf->Cell(45, 7, 'EventHub Pro', 0, 0, 'L');
    }

    $pdf->SetFont('dejavusans', 'B', 12);
    $pdf->SetTextColor(255, 255, 255);
    $pdf->SetXY(55, 4);
    $pdf->Cell(95, 6, 'Rapport organisateur', 0, 1, 'L');

    $pdf->SetFont('dejavusans', '', 7.5);
    $pdf->SetXY(55, 11);
    $pdf->Cell(95, 5, $event['title'], 0, 0, 'L');

    $pdf->SetXY(152, 6);
    $pdf->Cell(45, 5, 'Genere le ' . $generatedAt, 0, 0, 'R');
}

function eventhubReportDrawFooter(TCPDF $pdf, string $generatedAt): void
{
    $pdf->SetY(-14);
    $pdf->SetDrawColor(226, 232, 240);
    $pdf->Line(12, 283, 198, 283);
    $pdf->SetFont('dejavusans', '', 7);
    $pdf->SetTextColor(100, 116, 139);
    $pdf->SetXY(12, 286);
    $pdf->Cell(100, 5, 'EventHub Pro - Rapport genere le ' . $generatedAt, 0, 0, 'L');
    $pdf->SetXY(150, 286);
    $pdf->Cell(48, 5, 'Page ' . $pdf->getAliasNumPage() . ' / ' . $pdf->getAliasNbPages(), 0, 0, 'R');
}

function eventhubReportAddPage(TCPDF $pdf, array $event, string $generatedAt): void
{
    $pdf->AddPage();
    eventhubReportDrawHeader($pdf, $event, $generatedAt);
    eventhubReportDrawFooter($pdf, $generatedAt);
    $pdf->SetY(28);
}

function eventhubReportMetric(TCPDF $pdf, string $label, string $value, float $x, float $y, float $w, array $color): void
{
    [$r, $g, $b] = $color;
    $pdf->SetFillColor(248, 250, 252);
    $pdf->SetDrawColor(226, 232, 240);
    $pdf->RoundedRect($x, $y, $w, 28, 2, '1111', 'DF');

    $pdf->SetFont('dejavusans', '', 8);
    $pdf->SetTextColor(100, 116, 139);
    $pdf->SetXY($x + 5, $y + 5);
    $pdf->Cell($w - 10, 5, $label, 0, 1, 'L');

    $pdf->SetFont('dejavusans', 'B', 15);
    $pdf->SetTextColor($r, $g, $b);
    $pdf->SetXY($x + 5, $y + 14);
    $pdf->Cell($w - 10, 8, $value, 0, 1, 'L');
}

function eventhubReportDrawTableHeader(TCPDF $pdf, float $y): void
{
    $pdf->SetFillColor(15, 31, 61);
    $pdf->SetTextColor(255, 255, 255);
    $pdf->SetFont('dejavusans', 'B', 8);
    $pdf->SetXY(12, $y);
    $pdf->Cell(14, 8, 'N', 1, 0, 'C', true);
    $pdf->Cell(55, 8, 'Nom', 1, 0, 'L', true);
    $pdf->Cell(72, 8, 'Email', 1, 0, 'L', true);
    $pdf->Cell(45, 8, 'Date inscription', 1, 1, 'L', true);
}

function eventhubReportDrawBarChart(TCPDF $pdf, array $statsByDay, array $color): void
{
    [$r, $g, $b] = $color;

    $pdf->SetFont('dejavusans', 'B', 14);
    $pdf->SetTextColor(15, 23, 42);
    $pdf->SetXY(12, 30);
    $pdf->Cell(186, 8, 'Statistiques visuelles', 0, 1, 'L');

    $pdf->SetFont('dejavusans', '', 9);
    $pdf->SetTextColor(71, 85, 105);
    $pdf->SetXY(12, 40);
    $pdf->MultiCell(186, 6, 'Inscriptions par jour, generees en PHP pur avec les primitives TCPDF.', 0, 'L');

    if (!$statsByDay) {
        $pdf->SetFillColor(248, 250, 252);
        $pdf->SetDrawColor(226, 232, 240);
        $pdf->RoundedRect(35, 85, 140, 35, 2, '1111', 'DF');
        $pdf->SetFont('dejavusans', 'B', 11);
        $pdf->SetTextColor(100, 116, 139);
        $pdf->SetXY(35, 98);
        $pdf->Cell(140, 8, 'Aucune inscription recente', 0, 1, 'C');
        return;
    }

    $originX = 28;
    $originY = 215;
    $chartW = 160;
    $chartH = 120;
    $maxCount = max(1, max(array_map(static fn($row) => (int)$row['count'], $statsByDay)));
    $barCount = max(1, count($statsByDay));
    $gap = 5;
    $barWidth = min(18, ($chartW - (($barCount - 1) * $gap)) / $barCount);
    $step = $barWidth + $gap;

    $pdf->SetDrawColor(203, 213, 225);
    $pdf->SetLineWidth(0.2);
    for ($i = 0; $i <= 4; $i++) {
        $y = $originY - ($chartH / 4) * $i;
        $value = (int)round(($maxCount / 4) * $i);
        $pdf->Line($originX, $y, $originX + $chartW, $y);
        $pdf->SetFont('dejavusans', '', 7);
        $pdf->SetTextColor(100, 116, 139);
        $pdf->SetXY(12, $y - 3);
        $pdf->Cell(12, 5, (string)$value, 0, 0, 'R');
    }

    $pdf->SetDrawColor(15, 23, 42);
    $pdf->Line($originX, $originY, $originX + $chartW, $originY);
    $pdf->Line($originX, $originY, $originX, $originY - $chartH);

    foreach ($statsByDay as $i => $row) {
        $count = (int)$row['count'];
        $barH = $count > 0 ? ($count / $maxCount) * $chartH : 1;
        $x = $originX + ($i * $step) + 4;
        $y = $originY - $barH;

        $pdf->SetFillColor($r, $g, $b);
        $pdf->Rect($x, $y, $barWidth, $barH, 'F');

        $pdf->SetFont('dejavusans', 'B', 8);
        $pdf->SetTextColor(15, 23, 42);
        $pdf->SetXY($x, $y - 7);
        $pdf->Cell($barWidth, 5, (string)$count, 0, 0, 'C');

        $label = date('d/m', strtotime($row['day']));
        $pdf->SetFont('dejavusans', '', 7);
        $pdf->SetTextColor(71, 85, 105);
        $pdf->SetXY($x - 2, $originY + 3);
        $pdf->Cell($barWidth + 4, 5, $label, 0, 0, 'C');
    }

    $pdf->SetFont('dejavusans', '', 8);
    $pdf->SetTextColor(71, 85, 105);
    $pdf->SetXY(78, 235);
    $pdf->Cell(70, 5, 'Jours', 0, 0, 'C');
    $pdf->StartTransform();
    $pdf->Rotate(90, 10, 150);
    $pdf->SetXY(10, 150);
    $pdf->Cell(70, 5, 'Nombre d\'inscrits', 0, 0, 'C');
    $pdf->StopTransform();
}

/**
 * Genere le rapport PDF complet pour un evenement.
 *
 * @param  PDO    $pdo
 * @param  int    $eventId
 * @param  string $output    'D' = download | 'F' = save file | 'S' = string
 * @param  string $filePath  Chemin si output = 'F'
 * @return string|void
 */
function generateReportPDF(PDO $pdo, int $eventId, string $output = 'D', string $filePath = '')
{
    eventhubReportLoadTcpdf();

    $stmt = $pdo->prepare(
        'SELECT e.*,
                c.label AS category_label,
                c.color_primary,
                c.color_light,
                COUNT(r.id) AS registered_count,
                (e.capacity - COUNT(r.id)) AS available_places,
                ROUND(COUNT(r.id) / e.capacity * 100) AS fill_pct
         FROM events e
         LEFT JOIN categories c ON c.slug = e.category
         LEFT JOIN registrations r
                ON r.event_id = e.id AND r.status = \'confirmed\'
         WHERE e.id = :id
         GROUP BY e.id, c.label, c.color_primary, c.color_light'
    );
    $stmt->execute([':id' => $eventId]);
    $event = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$event) {
        http_response_code(404);
        die('Evenement introuvable.');
    }

    $sortMap = [
        'name' => 'name ASC',
        'email' => 'email ASC',
        'date' => 'registered_at ASC',
    ];
    $sort = $_GET['sort'] ?? 'name';
    $orderBy = $sortMap[$sort] ?? $sortMap['name'];

    $stmt = $pdo->prepare(
        "SELECT id, name, email, registered_at
         FROM registrations
         WHERE event_id = :id
           AND status = 'confirmed'
         ORDER BY $orderBy"
    );
    $stmt->execute([':id' => $eventId]);
    $registrations = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare(
        'SELECT DATE(registered_at) AS day, COUNT(*) AS count
         FROM registrations
         WHERE event_id = :id
           AND status = \'confirmed\'
         GROUP BY DATE(registered_at)
         ORDER BY day ASC'
    );
    $stmt->execute([':id' => $eventId]);
    $statsByDay = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (count($statsByDay) > 14) {
        $statsByDay = array_slice($statsByDay, -14);
    }

    $eventPriceColumn = eventhubReportFirstColumn($pdo, 'events', ['price', 'fee', 'amount', 'ticket_price', 'prix']);
    $registrationAmountColumn = eventhubReportFirstColumn($pdo, 'registrations', ['amount', 'price', 'fee', 'paid_amount']);
    $registeredCount = (int)$event['registered_count'];
    $revenueLabel = 'Gratuit / non renseigne';

    if ($eventPriceColumn && isset($event[$eventPriceColumn]) && (float)$event[$eventPriceColumn] > 0) {
        $revenueLabel = eventhubReportCurrency((float)$event[$eventPriceColumn] * $registeredCount);
    } elseif ($registrationAmountColumn) {
        $stmt = $pdo->prepare(
            "SELECT COALESCE(SUM($registrationAmountColumn), 0)
             FROM registrations
             WHERE event_id = :id
               AND status = 'confirmed'"
        );
        $stmt->execute([':id' => $eventId]);
        $revenueLabel = eventhubReportCurrency((float)$stmt->fetchColumn());
    }

    $colors = [
        'primary' => $event['color_primary'] ?: '#2563EB',
        'light' => $event['color_light'] ?: '#DBEAFE',
    ];
    $primary = eventhubReportHexToRgb($colors['primary']);
    $generatedAt = date('d/m/Y H:i');

    $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
    $pdf->SetCreator('EventHub Pro');
    $pdf->SetAuthor('EventHub Pro');
    $pdf->SetTitle('Rapport - ' . $event['title']);
    $pdf->SetSubject('Rapport organisateur');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(12, 28, 12);
    $pdf->SetAutoPageBreak(false, 18);

    eventhubReportAddPage($pdf, $event, $generatedAt);

    $pdf->SetFont('dejavusans', 'B', 17);
    $pdf->SetTextColor(15, 23, 42);
    $pdf->SetXY(12, 30);
    $pdf->MultiCell(186, 9, 'Resume executif', 0, 'L');

    [$lr, $lg, $lb] = eventhubReportHexToRgb($colors['light']);
    $pdf->SetFillColor($lr, $lg, $lb);
    $pdf->SetDrawColor($primary[0], $primary[1], $primary[2]);
    $pdf->RoundedRect(12, 48, 186, 48, 2, '1111', 'DF');

    $pdf->SetFont('dejavusans', 'B', 14);
    $pdf->SetTextColor(15, 23, 42);
    $pdf->SetXY(20, 56);
    $pdf->MultiCell(170, 8, $event['title'], 0, 'L');

    $pdf->SetFont('dejavusans', '', 9);
    $pdf->SetTextColor(51, 65, 85);
    $pdf->SetXY(20, 74);
    $pdf->Cell(90, 6, 'Date : ' . eventhubReportFormatDate($event['event_date']), 0, 1, 'L');
    $pdf->SetX(20);
    $pdf->Cell(90, 6, 'Lieu : ' . $event['location'], 0, 1, 'L');
    $pdf->SetX(20);
    $pdf->Cell(90, 6, 'Organisateur : ' . ($event['organizer_email'] ?? 'Non renseigne'), 0, 1, 'L');

    eventhubReportMetric($pdf, 'Capacite totale', (string)(int)$event['capacity'], 12, 112, 43, $primary);
    eventhubReportMetric($pdf, 'Inscrits confirmes', (string)$registeredCount, 60, 112, 43, $primary);
    eventhubReportMetric($pdf, 'Places disponibles', (string)max(0, (int)$event['available_places']), 108, 112, 43, $primary);
    eventhubReportMetric($pdf, 'Taux remplissage', (int)$event['fill_pct'] . ' %', 156, 112, 42, $primary);

    $pdf->SetFont('dejavusans', 'B', 12);
    $pdf->SetTextColor(15, 23, 42);
    $pdf->SetXY(12, 158);
    $pdf->Cell(186, 7, 'Revenus', 0, 1, 'L');

    $pdf->SetFillColor(255, 255, 255);
    $pdf->SetDrawColor(226, 232, 240);
    $pdf->RoundedRect(12, 168, 186, 24, 2, '1111', 'DF');
    $pdf->SetFont('dejavusans', 'B', 13);
    $pdf->SetTextColor($primary[0], $primary[1], $primary[2]);
    $pdf->SetXY(20, 176);
    $pdf->Cell(168, 8, $revenueLabel, 0, 1, 'L');

    $pdf->SetFont('dejavusans', '', 8);
    $pdf->SetTextColor(100, 116, 139);
    $pdf->SetXY(20, 186);
    $pdf->Cell(168, 5, 'Affiche automatiquement les revenus si une colonne price/amount existe dans la base.', 0, 1, 'L');

    eventhubReportAddPage($pdf, $event, $generatedAt);
    $pdf->SetFont('dejavusans', 'B', 14);
    $pdf->SetTextColor(15, 23, 42);
    $pdf->SetXY(12, 30);
    $pdf->Cell(186, 8, 'Liste des inscrits', 0, 1, 'L');

    $pdf->SetFont('dejavusans', '', 8);
    $pdf->SetTextColor(71, 85, 105);
    $pdf->SetXY(12, 39);
    $pdf->Cell(186, 5, 'Tableau trie par ' . ($sort === 'email' ? 'email' : ($sort === 'date' ? 'date' : 'nom')) . '.', 0, 1, 'L');

    $y = 50;
    eventhubReportDrawTableHeader($pdf, $y);
    $y += 8;
    $rowHeight = 8;
    $rowsPerPage = 25;
    $rowOnPage = 0;

    if (!$registrations) {
        $pdf->SetFont('dejavusans', '', 9);
        $pdf->SetTextColor(100, 116, 139);
        $pdf->SetXY(12, $y + 8);
        $pdf->Cell(186, 8, 'Aucun inscrit confirme pour cet evenement.', 0, 1, 'C');
    }

    foreach ($registrations as $index => $registration) {
        if ($rowOnPage >= $rowsPerPage) {
            eventhubReportAddPage($pdf, $event, $generatedAt);
            $pdf->SetFont('dejavusans', 'B', 14);
            $pdf->SetTextColor(15, 23, 42);
            $pdf->SetXY(12, 30);
            $pdf->Cell(186, 8, 'Liste des inscrits - suite', 0, 1, 'L');
            $y = 46;
            eventhubReportDrawTableHeader($pdf, $y);
            $y += 8;
            $rowOnPage = 0;
        }

        $fill = ($index % 2) === 0;
        $pdf->SetFillColor($fill ? 248 : 255, $fill ? 250 : 255, $fill ? 252 : 255);
        $pdf->SetDrawColor(226, 232, 240);
        $pdf->SetTextColor(15, 23, 42);
        $pdf->SetFont('dejavusans', '', 7.6);
        $pdf->SetXY(12, $y);
        $pdf->Cell(14, $rowHeight, (string)($index + 1), 1, 0, 'C', $fill);
        $pdf->Cell(55, $rowHeight, eventhubReportShorten($registration['name'], 33), 1, 0, 'L', $fill);
        $pdf->Cell(72, $rowHeight, eventhubReportShorten($registration['email'], 44), 1, 0, 'L', $fill);
        $pdf->Cell(45, $rowHeight, eventhubReportFormatDate($registration['registered_at']), 1, 1, 'L', $fill);

        $y += $rowHeight;
        $rowOnPage++;
    }

    eventhubReportAddPage($pdf, $event, $generatedAt);
    eventhubReportDrawBarChart($pdf, $statsByDay, $primary);

    $filename = 'rapport_event_' . $eventId . '.pdf';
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

if (php_sapi_name() !== 'cli' && isset($_GET['event_id'])) {
    try {
        $pdo = getDB();
        generateReportPDF($pdo, (int)$_GET['event_id'], 'D');
    } catch (Throwable $e) {
        error_log('[EventHub] report.php: ' . $e->getMessage());
        http_response_code(500);
        echo 'Impossible de generer le rapport PDF.';
    }
}
