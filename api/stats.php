<?php
/**
 * EventHub Pro - api/stats.php
 * Endpoint AJAX pour le dashboard organisateur.
 *
 * Retourne les KPI, le Top 3, les statistiques par evenement et une watchlist
 * capacite. Toutes les donnees sont agregees en SQL, sans boucle N+1.
 */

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

if (($_SESSION['user_role'] ?? null) !== 'organizer') {
    jsonResponse([
        'success' => false,
        'error' => 'Acces reserve aux organisateurs connectes.',
    ], 403);
}

try {
    $pdo = getDB();

    $eventStatsSql = "
        SELECT e.id,
               e.title,
               e.capacity,
               e.category,
               e.event_date,
               e.location,
               COUNT(r.id) AS registered,
               GREATEST(e.capacity - COUNT(r.id), 0) AS available,
               ROUND(COUNT(r.id) / e.capacity * 100) AS fill_pct,
               CASE WHEN COUNT(r.id) >= e.capacity THEN 1 ELSE 0 END AS is_full
        FROM events e
        LEFT JOIN registrations r
               ON r.event_id = e.id
              AND r.status = 'confirmed'
        GROUP BY e.id, e.title, e.capacity, e.category, e.event_date, e.location
    ";

    $stmt = $pdo->prepare($eventStatsSql . ' ORDER BY e.event_date ASC');
    $stmt->execute();
    $perEvent = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($perEvent as &$event) {
        $event['id'] = (int)$event['id'];
        $event['capacity'] = (int)$event['capacity'];
        $event['registered'] = (int)$event['registered'];
        $event['available'] = (int)$event['available'];
        $event['fill_pct'] = (int)$event['fill_pct'];
        $event['is_full'] = (bool)$event['is_full'];
    }
    unset($event);

    $totalEvents = count($perEvent);
    $totalRegistered = array_sum(array_column($perEvent, 'registered'));
    $avgFillPct = $totalEvents > 0
        ? (int)round(array_sum(array_column($perEvent, 'fill_pct')) / $totalEvents)
        : 0;
    $alertCount = count(array_filter($perEvent, static fn(array $event): bool => $event['fill_pct'] >= 80));

    $stmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM registrations
         WHERE status = 'confirmed'
           AND registered_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)"
    );
    $stmt->execute();
    $newLast24h = (int)$stmt->fetchColumn();

    $top3 = $perEvent;
    usort($top3, static function (array $a, array $b): int {
        return [$b['fill_pct'], $b['registered']] <=> [$a['fill_pct'], $a['registered']];
    });
    $top3 = array_slice(array_map(static fn(array $event): array => [
        'id' => $event['id'],
        'title' => $event['title'],
        'fill_pct' => $event['fill_pct'],
        'reg' => $event['registered'],
        'capacity' => $event['capacity'],
        'is_full' => $event['is_full'],
    ], $top3), 0, 3);

    $stmt = $pdo->prepare(
        "SELECT DATE(registered_at) AS day,
                COUNT(*) AS count
         FROM registrations
         WHERE status = 'confirmed'
           AND registered_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
         GROUP BY DATE(registered_at)
         ORDER BY day ASC"
    );
    $stmt->execute();
    $rawByDay = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

    $registrationsByDay = [];
    for ($i = 6; $i >= 0; $i--) {
        $day = (new DateTimeImmutable())->modify("-{$i} day")->format('Y-m-d');
        $registrationsByDay[] = [
            'day' => $day,
            'count' => (int)($rawByDay[$day] ?? 0),
        ];
    }

    $watchlist = array_values(array_filter($perEvent, static fn(array $event): bool => !$event['is_full'] && $event['fill_pct'] >= 80));
    usort($watchlist, static fn(array $a, array $b): int => $b['fill_pct'] <=> $a['fill_pct']);
    $watchlist = array_slice($watchlist, 0, 5);

    jsonResponse([
        'success' => true,
        'generated_at' => date('Y-m-d H:i:s'),
        'summary' => [
            'total_events' => $totalEvents,
            'total_registered' => $totalRegistered,
            'new_last_24h' => $newLast24h,
            'avg_fill_pct' => $avgFillPct,
            'alert_count' => $alertCount,
        ],
        'top3' => $top3,
        'per_event' => $perEvent,
        'registrations_by_day' => $registrationsByDay,
        'watchlist' => $watchlist,
    ]);
} catch (Throwable $e) {
    error_log('[EventHub] api/stats.php: ' . $e->getMessage());
    jsonResponse([
        'success' => false,
        'error' => 'Erreur serveur lors du chargement des statistiques.',
    ], 500);
}
