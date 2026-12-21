<?php
declare(strict_types=1);

/**
 * Esemény-jelölt segédfüggvények: dedup-kulcs, ütközésvizsgálat, borvidék-mappelés.
 * Igényli: lib/events.php (foldText, toMysqlDatetime, slugify, uniqueEventSlug).
 */

require_once __DIR__ . '/events.php';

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
    $year = $cand['start_datetime'] ? (new DateTimeImmutable($cand['start_datetime']))->format('Y') : date('Y');
    $base = trim(substr(slugify($cand['title']), 0, 200), '-'); // a slug oszlop 255 karakteres
    // Ha a cím már évszámmal végződik, ne duplázzuk (…-2027-2027)
    if (substr($base, -5) !== '-' . $year) {
        $base .= '-' . $year;
    }

    $row = [
        'slug'      => uniqueEventSlug($pdo, $base),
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
    return (int) $pdo->lastInsertId();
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
