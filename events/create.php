<?php
/**
 * ╔══════════════════════════════════════════════════════════════╗
 * ║  EventHub Pro — events/create.php                           ║
 * ║  Création d'un événement                                    ║
 * ║  ENSA Marrakech — Examen PHP Avancé                         ║
 * ╚══════════════════════════════════════════════════════════════╝
 *
 * STATUT : ✅ Corrigé — Partie 1.2
 *
 * BUGS CORRIGÉS :
 *   ✅  BUG 1 — Injection SQL : concaténation remplacée par requête préparée
 *   ✅  BUG 2 — query() remplacé par prepare() + execute()
 *   ✅  BUG 3 — Retour toujours true : remplacé par lastInsertId()
 *   ✅  BUG 4 — Aucune validation : champs obligatoires vérifiés + assainissement
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST');

require_once __DIR__ . '/../config/db.php';

// ── Point d'entrée ────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Méthode non autorisée.']);
    exit;
}

// Lecture du body JSON
$body = file_get_contents('php://input');
$data = json_decode($body, true);

if (!$data) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Données JSON invalides.']);
    exit;
}

// ── CORRECTION BUG 4 : Validation des champs obligatoires ────────────────
// Sans validation, un champ manquant provoquerait une erreur fatale lors de
// l'accès à $data['title'] etc., ou pire : insérerait une ligne incomplète.
$required = ['title', 'description', 'date', 'location', 'capacity', 'category', 'organizer_email'];

foreach ($required as $field) {
    // trim() pour rejeter les valeurs vides ou composées uniquement d'espaces
    if (empty($data[$field]) || trim((string) $data[$field]) === '') {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error'   => "Le champ « {$field} » est obligatoire."
        ]);
        exit;
    }
}

// ── Assainissement des données avant traitement ───────────────────────────
// htmlspecialchars() sur les chaînes pour neutraliser les balises HTML
// susceptibles d'être réaffichées côté client (XSS en sortie).
// Note : la protection contre l'injection SQL est garantie par les
// requêtes préparées dans createEvent() — les deux protections sont
// complémentaires et non substituables l'une à l'autre.
$data['title']           = htmlspecialchars(trim($data['title']),           ENT_QUOTES, 'UTF-8');
$data['description']     = htmlspecialchars(trim($data['description']),     ENT_QUOTES, 'UTF-8');
$data['location']        = htmlspecialchars(trim($data['location']),        ENT_QUOTES, 'UTF-8');
$data['category']        = htmlspecialchars(trim($data['category']),        ENT_QUOTES, 'UTF-8');
$data['organizer_email'] = filter_var(trim($data['organizer_email']), FILTER_SANITIZE_EMAIL);
$data['capacity']        = (int) $data['capacity']; // cast entier, rejette les non-numériques

// Validation supplémentaire : email et capacité
if (!filter_var($data['organizer_email'], FILTER_VALIDATE_EMAIL)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Adresse email invalide.']);
    exit;
}

if ($data['capacity'] <= 0) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'La capacité doit être un entier strictement positif.']);
    exit;
}

// Validation du format de date (YYYY-MM-DD HH:MM ou YYYY-MM-DDTHH:MM)
$date = DateTime::createFromFormat('Y-m-d H:i', str_replace('T', ' ', $data['date']));
if (!$date) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Format de date invalide. Attendu : YYYY-MM-DD HH:MM.']);
    exit;
}

// Normalisation du format de date pour MySQL (DATETIME)
$data['date'] = $date->format('Y-m-d H:i:s');

// ── Appel principal ───────────────────────────────────────────────────────
try {
    $pdo      = getDB();
    $event_id = createEvent($pdo, $data);

    echo json_encode([
        'success'  => true,
        'event_id' => $event_id,
        'message'  => 'Événement créé avec succès.'
    ]);

} catch (Exception $e) {
    http_response_code(500);
    // En production, ne jamais exposer $e->getMessage() directement.
    // Ici on le conserve pour faciliter le débogage en contexte d'examen.
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}


// ═════════════════════════════════════════════════════════════════════════
// FONCTION PRINCIPALE — BUGS CORRIGÉS (Partie 1.2)
// ═════════════════════════════════════════════════════════════════════════

/**
 * Insère un nouvel événement en base de données.
 *
 * @param  PDO   $pdo
 * @param  array $data  Données validées et assainies
 * @return int          ID de l'événement créé (lastInsertId)
 * @throws RuntimeException  Si l'insertion échoue
 */
function createEvent(PDO $pdo, array $data): int
{
    // ✅ CORRECTION BUG 1 — Requête préparée avec paramètres nommés
    //    La concaténation directe de $data['title'] etc. dans la chaîne SQL
    //    permettait à un attaquant d'injecter du SQL arbitraire.
    //    Ex : title = "x', NOW()); DROP TABLE events; --"
    //    Avec les placeholders (:title, :description…), le driver PDO
    //    envoie les valeurs séparément du code SQL : elles sont traitées
    //    comme de simples données, jamais interprétées comme du SQL.
    $sql = "INSERT INTO events
                (title, description, event_date, location, capacity, category, organizer_email, created_at)
            VALUES
                (:title, :description, :event_date, :location, :capacity, :category, :organizer_email, NOW())";

    // ✅ CORRECTION BUG 2 — prepare() + execute() au lieu de query()
    //    PDO::query() exécute une chaîne SQL brute sans paramétrage,
    //    ce qui rendait BUG 1 exploitable. PDO::prepare() compile la
    //    requête côté serveur MySQL, puis execute() lie les valeurs
    //    de façon sécurisée via le protocole client-serveur (binary protocol).
    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':title'           => $data['title'],
        ':description'     => $data['description'],
        ':event_date'      => $data['date'],       // format normalisé Y-m-d H:i:s
        ':location'        => $data['location'],
        ':capacity'        => $data['capacity'],   // int casté avant l'appel
        ':category'        => $data['category'],
        ':organizer_email' => $data['organizer_email'],
    ]);

    // ✅ CORRECTION BUG 3 — Retourner lastInsertId() au lieu de true
    //    Retourner true ne permettait pas à l'appelant de savoir si
    //    l'insertion avait réussi ni quel ID avait été assigné.
    //    lastInsertId() retourne l'AUTO_INCREMENT généré par MySQL.
    //    Si rowCount() vaut 0, l'insertion a silencieusement échoué
    //    (ex : contrainte IGNORE) — on lève alors une exception explicite.
    if ($stmt->rowCount() === 0) {
        throw new RuntimeException('L\'insertion en base a échoué sans exception PDO.');
    }

    return (int) $pdo->lastInsertId();
}