<?php
declare(strict_types=1);

/**
 * Esemény-jelölt segédfüggvények: dedup-kulcs, ütközésvizsgálat, borvidék-mappelés.
 * Igényli: lib/events.php (foldText, toMysqlDatetime, slugify, uniqueEventSlug).
 */

require_once __DIR__ . '/events.php';

/**
 * A 006-os migráció futásidőben (a DB kívülről nem érhető el): koordináta- és
 * kategória-oszlopok a jelöltekhez, valamint a gyűjtések naplója. Csak bővít.
 */
function ensureCandidateSchema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $have = $pdo->query(
        "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'event_candidates'"
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ([
        'latitude'   => 'DECIMAL(10,7) DEFAULT NULL',
        'longitude'  => 'DECIMAL(10,7) DEFAULT NULL',
        'categories' => 'VARCHAR(255) DEFAULT NULL',
    ] as $col => $def) {
        if ($have && !in_array($col, $have, true)) {
            try {
                $pdo->exec("ALTER TABLE event_candidates ADD COLUMN {$col} {$def}");
            } catch (PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== 1060) { // 1060: egy párhuzamos kérés már felvette
                    throw $e;
                }
            }
        }
    }
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS collect_runs (
            id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
            file       VARCHAR(60)  NOT NULL,
            file_hash  CHAR(40)     NOT NULL,
            run_at     DATETIME     NOT NULL,
            found      INT UNSIGNED NOT NULL DEFAULT 0,
            added      INT UNSIGNED NOT NULL DEFAULT 0,
            published  INT UNSIGNED NOT NULL DEFAULT 0,
            errors     VARCHAR(500) DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_cr_file_hash (file, file_hash),
            KEY idx_cr_file_time (file, run_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $done = true;
}

/** Slug-alap a címből + évszám; ha a cím már az évszámmal végződik, nem duplázza. */
function eventSlugBase(string $title, ?string $start): string
{
    $year = $start ? (new DateTimeImmutable($start))->format('Y') : date('Y');
    $base = trim(substr(slugify($title), 0, 200), '-'); // a slug oszlop 255 karakteres
    return substr($base, -5) === '-' . $year ? $base : $base . '-' . $year;
}

/** Normalizált kulcs az ismétlődés-szűréshez: ékezettelen cím | nap | város. */
function candidateDedupKey(string $title, ?string $start, ?string $city): string
{
    $day = '';
    if (!empty($start)) {
        try {
            $day = (new DateTimeImmutable($start))->format('Y-m-d');
        } catch (Throwable $e) {
            $day = '';
        }
    }
    // Az oszlop 255 karakteres — a kulcsot itt vágjuk, hogy íráskor és kereséskor azonos legyen
    return mb_substr(foldText($title) . '|' . $day . '|' . foldText((string) $city), 0, 255);
}

/** Szerepel-e már ugyanez a jelölt a jelöltek táblában? */
function candidateDuplicate(PDO $pdo, string $dedupKey): bool
{
    $st = $pdo->prepare('SELECT 1 FROM event_candidates WHERE dedup_key = ? LIMIT 1');
    $st->execute([$dedupKey]);
    return (bool) $st->fetchColumn();
}

/** Szerepel-e már az events táblában (azonos nap + város + ékezettelen cím)? */
function eventDuplicate(PDO $pdo, string $title, ?string $start, ?string $city): bool
{
    if (empty($start)) {
        return false;
    }
    try {
        $day = (new DateTimeImmutable($start))->format('Y-m-d');
    } catch (Throwable $e) {
        return false;
    }
    $city = trim((string) $city);
    $sql = 'SELECT title FROM events WHERE DATE(start_datetime) = ?';
    $params = [$day];
    if ($city !== '') {
        $sql .= ' AND city = ?';
        $params[] = $city;
    }
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $needle = foldText($title);
    foreach ($st->fetchAll() as $r) {
        if (foldText((string) $r['title']) === $needle) {
            return true;
        }
    }
    return false;
}

/** Jelölt-sor → új esemény a megadott állapottal ('draft' | 'published'). Visszaadja az id-t. */
function createEventFromCandidate(PDO $pdo, array $cand, string $status): int
{
    $row = [
        'slug'      => uniqueEventSlug($pdo, eventSlugBase((string) $cand['title'], $cand['start_datetime'])),
        'latitude'  => $cand['latitude'] ?? null,
        'longitude' => $cand['longitude'] ?? null,
        'region_id' => regionIdByName($pdo, $cand['region_name']),
        'is_free'   => (int) $cand['is_free'],
        'status'    => $status,
    ];
    foreach (['title', 'short_description', 'description', 'start_datetime', 'end_datetime', 'venue_name',
              'city', 'website_url', 'facebook_url', 'ticket_url', 'price_info', 'image_url'] as $f) {
        $row[$f] = $cand[$f];
    }
    $cols = array_keys($row);
    $pdo->prepare(
        'INSERT INTO events (' . implode(', ', $cols) . ')
         VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')'
    )->execute(array_values($row));
    $id = (int) $pdo->lastInsertId();

    $st = $pdo->prepare(
        'INSERT IGNORE INTO event_categories (event_id, category_id) SELECT ?, id FROM categories WHERE slug = ?'
    );
    foreach (array_filter(explode(',', (string) ($cand['categories'] ?? ''))) as $slug) {
        $st->execute([$id, $slug]);
    }
    return $id;
}

/** Borvidék-név → wine_regions.id (ékezet-érzéketlen, részleges egyezés). */
function regionIdByName(PDO $pdo, ?string $name): ?int
{
    $name = trim((string) $name);
    if ($name === '') {
        return null;
    }
    $needle = foldText($name);
    // Ahol a településnév nem részszava a borvidék nevének (Eger ↔ Egri)
    $needle = ['eger' => 'egri', 'pannonhalma' => 'pannonhalmi'][$needle] ?? $needle;
    foreach ($pdo->query('SELECT id, name FROM wine_regions') as $r) {
        $rn = foldText((string) $r['name']);
        if ($rn === $needle || strpos($rn, $needle) !== false || strpos($needle, $rn) !== false) {
            return (int) $r['id'];
        }
    }
    return null;
}
