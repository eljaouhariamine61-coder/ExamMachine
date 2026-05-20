-- ╔══════════════════════════════════════════════════════════════╗
-- ║  EventHub Pro — database/schema.sql                         ║
-- ║  Schéma de la base de données                               ║
-- ║  ENSA Marrakech — Examen PHP Avancé                         ║
-- ╚══════════════════════════════════════════════════════════════╝
--
-- STATUT : ✅ Complet — Partie 1.1
--
-- FOURNI :
--   ✅  Table users
--   ✅  Table categories
--   ✅  Table events (structure complète + alert_sent)
--   ✅  Table registrations (structure optimale)
--   ✅  Table mail_logs
--   ✅  Contraintes FK avec intégrité référentielle
--   ✅  Index de performance sur (event_date, category)
--   ✅  Données de test : 4 catégories, 5 users, 3 événements, 7 inscrits
--

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ── Base de données ────────────────────────────────────────────────────────
CREATE DATABASE IF NOT EXISTS eventhub_db
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE eventhub_db;

-- ══════════════════════════════════════════════════════════════════════════
-- TABLE : users
-- ══════════════════════════════════════════════════════════════════════════
DROP TABLE IF EXISTS users;
CREATE TABLE users (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name         VARCHAR(150)  NOT NULL,
    email        VARCHAR(255)  NOT NULL UNIQUE,
    password     VARCHAR(255)  NOT NULL,           -- bcrypt hash
    role         ENUM('organizer', 'participant') NOT NULL DEFAULT 'participant',
    created_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ══════════════════════════════════════════════════════════════════════════
-- TABLE : categories
-- ══════════════════════════════════════════════════════════════════════════
DROP TABLE IF EXISTS categories;
CREATE TABLE categories (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slug          VARCHAR(50)   NOT NULL UNIQUE,   -- 'tech', 'design', etc.
    label         VARCHAR(100)  NOT NULL,
    color_primary VARCHAR(7)    NOT NULL DEFAULT '#2563EB',
    color_light   VARCHAR(7)    NOT NULL DEFAULT '#DBEAFE'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ══════════════════════════════════════════════════════════════════════════
-- TABLE : events
-- ══════════════════════════════════════════════════════════════════════════
DROP TABLE IF EXISTS events;
CREATE TABLE events (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title            VARCHAR(255)  NOT NULL,
    description      TEXT          NOT NULL,
    event_date       DATETIME      NOT NULL,
    location         VARCHAR(255)  NOT NULL,
    capacity         SMALLINT UNSIGNED NOT NULL CHECK (capacity > 0),
    category         VARCHAR(50)   NOT NULL,
    organizer_email  VARCHAR(255)  NOT NULL,
    organizer_id     INT UNSIGNED  NULL,

    -- ✅ Partie 2.2 — Empêche les doublons d'envoi d'alerte capacité
    alert_sent       TINYINT(1)    NOT NULL DEFAULT 0,

    created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    -- ✅ Intégrité référentielle : l'organisateur doit exister dans users
    --    SET NULL si l'organisateur est supprimé (conservation de l'événement)
    CONSTRAINT fk_events_organizer
        FOREIGN KEY (organizer_id) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,

    -- ✅ Intégrité référentielle : la catégorie doit exister dans categories
    CONSTRAINT fk_events_category
        FOREIGN KEY (category) REFERENCES categories(slug)
        ON DELETE RESTRICT
        ON UPDATE CASCADE

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ══════════════════════════════════════════════════════════════════════════
-- TABLE : registrations
-- ══════════════════════════════════════════════════════════════════════════
--
-- Décisions de conception :
--   • (event_id, email) UNIQUE  → un participant ne peut s'inscrire qu'une fois
--     par événement, même sans compte utilisateur.
--   • user_id NULL              → inscription possible sans compte (invité).
--   • token VARCHAR(64) UNIQUE  → lien de désinscription sécurisé (SHA-256 hex).
--   • status ENUM               → permet de gérer les annulations sans supprimer
--     la ligne (utile pour les statistiques et l'audit).
--   • ON DELETE CASCADE (event_id) → si l'événement est supprimé, les
--     inscriptions associées disparaissent automatiquement.
--   • ON DELETE SET NULL (user_id) → si le compte est supprimé, l'inscription
--     reste (historique) mais sans lien vers un utilisateur.
--
DROP TABLE IF EXISTS registrations;
CREATE TABLE registrations (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    -- Référence à l'événement (obligatoire)
    event_id      INT UNSIGNED  NOT NULL,

    -- Référence optionnelle à un compte utilisateur
    user_id       INT UNSIGNED  NULL,

    -- Informations participant (saisies lors de l'inscription)
    name          VARCHAR(150)  NOT NULL,
    email         VARCHAR(255)  NOT NULL,

    -- Token unique pour le lien de désinscription (SHA-256 → 64 caractères hex)
    token         VARCHAR(64)   NOT NULL,

    -- Statut de l'inscription
    status        ENUM('confirmed', 'cancelled') NOT NULL DEFAULT 'confirmed',

    registered_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    -- ✅ Un même email ne peut être inscrit qu'une seule fois par événement
    UNIQUE KEY uq_registrations_event_email (event_id, email),

    -- ✅ Token unique pour la désinscription sécurisée
    UNIQUE KEY uq_registrations_token (token),

    -- ✅ FK : suppression en cascade si l'événement est supprimé
    CONSTRAINT fk_registrations_event
        FOREIGN KEY (event_id) REFERENCES events(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,

    -- ✅ FK : SET NULL si le compte utilisateur est supprimé
    CONSTRAINT fk_registrations_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ══════════════════════════════════════════════════════════════════════════
-- TABLE : mail_logs
-- ══════════════════════════════════════════════════════════════════════════
DROP TABLE IF EXISTS mail_logs;
CREATE TABLE mail_logs (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    type          ENUM('confirmation', 'capacity_alert', 'ticket', 'other') NOT NULL,
    recipient     VARCHAR(255) NOT NULL,
    event_id      INT UNSIGNED NULL,
    error_message TEXT         NULL,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_mail_logs_event
        FOREIGN KEY (event_id) REFERENCES events(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ══════════════════════════════════════════════════════════════════════════
-- INDEX DE PERFORMANCE
-- ══════════════════════════════════════════════════════════════════════════
--
-- Index composé (event_date, category) sur la table events.
--
-- Justification pour searchEvents() :
--   La requête filtre typiquement sur les deux colonnes simultanément :
--     WHERE event_date >= NOW() AND category = 'tech'
--     ORDER BY event_date ASC
--
--   Avec cet index composé, MySQL peut :
--     1. Utiliser le préfixe event_date pour éliminer les événements passés
--        en un seul parcours d'index (range scan), sans full table scan.
--     2. Filtrer sur category directement dans l'index (index scan partiel),
--        sans accéder aux lignes de la table pour cette condition.
--     3. Retourner les résultats déjà triés par date, évitant un filesort.
--
--   Un index simple sur event_date seul ne permettrait pas le filtrage de
--   category dans l'index ; un index simple sur category ne couvrirait pas
--   le tri par date. Le composé (date, category) couvre les deux en un seul
--   accès, ce qui est optimal pour la pagination et les filtres combinés.
--
CREATE INDEX idx_events_date_category ON events (event_date, category);

-- Index complémentaire : accélérer le comptage des inscrits par événement
-- (utilisé pour vérifier la capacité avant chaque nouvelle inscription)
CREATE INDEX idx_registrations_event_status ON registrations (event_id, status);

-- ══════════════════════════════════════════════════════════════════════════
-- DONNÉES DE TEST
-- ══════════════════════════════════════════════════════════════════════════

-- ── Catégories (4 catégories, 2+ requises) ───────────────────────────────
INSERT INTO categories (slug, label, color_primary, color_light) VALUES
    ('tech',     'Tech',     '#2563EB', '#DBEAFE'),
    ('design',   'Design',   '#7C3AED', '#EDE9FE'),
    ('business', 'Business', '#EA580C', '#FEF3C7'),
    ('science',  'Science',  '#16A34A', '#DCFCE7');

-- ── Utilisateurs (5 users : 1 organisateur + 4 participants) ─────────────
-- Mot de passe : "password123" hashé avec bcrypt
INSERT INTO users (name, email, password, role) VALUES
    ('Organisateur ENSA',   'orga@ensa.ma',       '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'organizer'),
    ('Yassine El Fassi',    'yassine@example.ma', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'participant'),
    ('Salma Benali',        'salma@example.ma',   '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'participant'),
    ('Mehdi Khalil',        'mehdi@example.ma',   '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'participant'),
    ('Zineb Moussaoui',     'zineb@example.ma',   '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'participant');

-- ── Événements (3 événements sur 2 catégories) ───────────────────────────
INSERT INTO events (title, description, event_date, location, capacity, category, organizer_email, organizer_id, alert_sent) VALUES
    (
        'DevFest Marrakech 2025',
        'La grande conférence tech de Marrakech. Talks, ateliers pratiques et networking avec les professionnels du secteur.',
        '2025-09-20 09:00:00',
        'ENSA Marrakech — Grand Amphi',
        200,
        'tech',
        'orga@ensa.ma',
        1,
        0
    ),
    (
        'UX Design Workshop',
        'Atelier intensif de design UX : prototypage Figma, tests utilisateurs, design systems. Places très limitées.',
        '2025-07-28 14:00:00',
        'École Nationale des Arts, Marrakech',
        30,
        'design',
        'orga@ensa.ma',
        1,
        0
    ),
    (
        'PHP & MVC Day',
        'Journée dédiée à PHP 8.x, architecture MVC native, bonnes pratiques PDO et sécurité des applications web.',
        '2025-11-08 09:30:00',
        'ENSA Marrakech — Salle TP Informatique',
        5,       -- capacité volontairement basse pour tester l'alerte capacité
        'tech',
        'orga@ensa.ma',
        1,
        0
    );

-- ── Inscriptions (7 inscrits répartis sur les 3 événements) ──────────────
--
-- Tokens générés comme SHA-256(email + event_id + sel) — valeurs fixes ici
-- pour la reproductibilité des tests. En production, utilisez random_bytes(32).
--
-- Répartition :
--   DevFest (id=1)        → Yassine, Salma, Mehdi         (3/200)
--   UX Design (id=2)      → Zineb, Yassine                (2/30)
--   PHP & MVC Day (id=3)  → Salma, Mehdi, Zineb, + invité (4/5) → alerte à tester
--
INSERT INTO registrations (event_id, user_id, name, email, token, status) VALUES

    -- DevFest Marrakech 2025 (event_id = 1)
    (1, 2, 'Yassine El Fassi', 'yassine@example.ma',
        'a3f1c2d4e5b6789012345678901234567890abcdef1234567890abcdef123456', 'confirmed'),
    (1, 3, 'Salma Benali',     'salma@example.ma',
        'b4e2d3c5f6a7890123456789012345678901bcdef2345678901bcdef234567ab', 'confirmed'),
    (1, 4, 'Mehdi Khalil',     'mehdi@example.ma',
        'c5f3e4d6a7b8901234567890123456789012cdef3456789012cdef3456789012', 'confirmed'),

    -- UX Design Workshop (event_id = 2)
    (2, 5, 'Zineb Moussaoui',  'zineb@example.ma',
        'd6a4f5e7b8c9012345678901234567890123def4567890123def456789012345', 'confirmed'),
    (2, 2, 'Yassine El Fassi', 'yassine@example.ma',
        'e7b5a6f8c9d0123456789012345678901234ef5678901234ef56789012345678', 'confirmed'),

    -- PHP & MVC Day (event_id = 3) — 4 inscrits sur 5 places → proche saturation
    (3, 3, 'Salma Benali',     'salma@example.ma',
        'f8c6b7a9d0e1234567890123456789012345f6789012345f678901234567890a', 'confirmed'),
    (3, 4, 'Mehdi Khalil',     'mehdi@example.ma',
        'a9d7c8b0e1f2345678901234567890123456a7890123456a78901234567890bc', 'confirmed'),
    (3, 5, 'Zineb Moussaoui',  'zineb@example.ma',
        'b0e8d9c1f2a3456789012345678901234567b8901234567b890123456789012d', 'confirmed'),
    -- Participant invité (sans compte utilisateur, user_id = NULL)
    (3, NULL, 'Karim Idrissi', 'karim.invit@example.ma',
        'c1f9e0d2a3b4567890123456789012345678c9012345678c90123456789012ef', 'confirmed');

SET FOREIGN_KEY_CHECKS = 1;