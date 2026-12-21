<?php
declare(strict_types=1);

/**
 * Automatikus esemény-import: a gyűjtő által deployolt JSON-fájlok → jelöltek, és a
 * szigorú szabályoknak megfelelő tételek azonnali közzététele.
 *
 * Hívja: auto-import.php (a deploy végén a CI) és admin/index.php (megnyitáskor).
 * Csak az ÚJONNAN beolvasott tétel kerülhet ki magától — a korábban várakozó
 * jelöltekhez nem nyúl.
 */

require_once __DIR__ . '/candidates.php';

/** A gyűjtő-fájlok (a két ütemezett futás külön fájlba ír, hogy ne írják felül egymást). */
const AUTO_IMPORT_FILES = ['jelolt-import.json', 'jelolt-import-facebook.json'];

/** Csak ezekről a honlapokról jövő esemény tehető közzé jóváhagyás nélkül. */
const AUTO_PUBLISH_HOSTS = ['boraszportal.hu', 'somloiborbirtok.hu', 'programturizmus.hu'];

/** Csak http(s) URL maradhat (az adat ellenőrizetlen weboldalról származik). */
function cleanUrl($v): ?string
{
    $v = is_string($v) ? trim($v) : '';
    if ($v === '' || mb_strlen($v) > 500 || !preg_match('#^https?://[^\s"\'<>]+$#i', $v)) {
        return null;
    }
    return $v;
}

/** Szöveg tisztítása + vágása az oszlop hosszára; üresből null. */
function cleanText($v, int $max): ?string
{
    $v = is_scalar($v) ? trim((string) $v) : '';
    return $v === '' ? null : mb_substr($v, 0, $max);
}

/** Megbízható forrás konkrét aloldala-e (nem a nyitóoldal)? */
function isTrustedSource(?string $url): bool
{
    $p = parse_url((string) $url);
    if (!is_array($p) || trim((string) ($p['path'] ?? ''), '/') === '') {
        return false;
    }
    $host = preg_replace('/^www\./', '', strtolower((string) ($p['host'] ?? '')));
    return in_array($host, AUTO_PUBLISH_HOSTS, true);
}

/** Él-e a forrásoldal? (200, és átirányítás után is a megbízható aloldalon maradunk) */
function sourceIsLive(string $url): bool
{
    if (!function_exists('curl_init')) {
        return false;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; holborozzak.hu link check)',
    ]);
    curl_exec($ch);
    $code  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $final = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);
    return $code === 200 && isTrustedSource($final);
}

/** Cím lényegi része összehasonlításhoz: ékezet, évszám és írásjelek nélkül. */
function titleCore(string $title): string
{
    $t = preg_replace('/\b(19|20)\d{2}\b/', ' ', foldText($title)) ?? '';
    return trim(preg_replace('/[^a-z0-9]+/', ' ', $t) ?? '');
}

/**
 * Duplikátumgyanú: ±60 napon belül azonos/nagyon hasonló cím (pl. áthelyezett dátum),
 * vagy ugyanabban a városban ±1 napon belül bármilyen esemény. Az elvetett és a várakozó
 * jelölteket is nézi. Téves riasztás belefér: olyankor csak kézi jóváhagyásra vár.
 */
function looksLikeKnownEvent(PDO $pdo, string $title, string $start, string $city): bool
{
    $day  = new DateTimeImmutable(substr($start, 0, 10));
    $from = $day->modify('-60 days')->format('Y-m-d 00:00:00');
    $to   = $day->modify('+60 days')->format('Y-m-d 23:59:59');
    $core = titleCore($title);
    $fc   = foldText($city);

    foreach ([
        'SELECT title, start_datetime, city FROM events WHERE start_datetime BETWEEN ? AND ?',
        "SELECT title, start_datetime, city FROM event_candidates
          WHERE status IN ('new','rejected') AND start_datetime BETWEEN ? AND ?",
    ] as $sql) {
        $st = $pdo->prepare($sql);
        $st->execute([$from, $to]);
        foreach ($st->fetchAll() as $r) {
            $c = titleCore((string) $r['title']);
            similar_text($core, $c, $pct);
            if ($c === $core || $pct >= 80) {
                return true;
            }
            $diff = (int) $day->diff(new DateTimeImmutable(substr((string) $r['start_datetime'], 0, 10)))->format('%a');
            if ($diff <= 1 && foldText((string) $r['city']) === $fc) {
                return true;
            }
        }
    }
    return false;
}

/** Miért NEM tehető közzé magától? null = minden szabálynak megfelel. */
function autoPublishBlocker(PDO $pdo, array $c, array $raw): ?string
{
    if (!empty($raw['needs_review'])) {
        return 'a gyűjtő bizonytalannak jelölte';
    }
    if (!isTrustedSource($c['source_url'])) {
        return 'nem megbízható forrás';
    }
    if (empty($c['city'])) {
        return 'nincs település';
    }
    if (empty($c['short_description']) && empty($c['description'])) {
        return 'nincs leírás';
    }
    if (empty($c['start_datetime'])) {
        return 'nincs dátum';
    }
    $start = new DateTimeImmutable($c['start_datetime']);
    if ($start < new DateTimeImmutable('tomorrow') || $start > new DateTimeImmutable('+400 days')) {
        return 'a dátum nem a következő bő egy évben van';
    }
    if (!empty($c['end_datetime'])) {
        $end = new DateTimeImmutable($c['end_datetime']);
        if ($end < $start || $end > $start->modify('+31 days')) {
            return 'gyanús befejezési dátum';
        }
    }
    if (looksLikeKnownEvent($pdo, $c['title'], $c['start_datetime'], $c['city'])) {
        return 'duplikátumgyanú';
    }
    if (!sourceIsLive($c['source_url'])) {
        return 'a forrásoldal nem érhető el';
    }
    return null;
}

/** A gyűjtő-fájl egy tétele → event_candidates mezők (tisztítva). */
function candidateFromRaw(array $d): array
{
    // Csak Magyarország befoglaló téglalapján belüli koordinátát fogadunk el.
    $lat = $d['latitude'] ?? null;
    $lng = $d['longitude'] ?? null;
    $geo = is_numeric($lat) && is_numeric($lng) && $lat >= 45.7 && $lat <= 48.6 && $lng >= 16.1 && $lng <= 22.95;
    $cats = array_filter((array) ($d['categories'] ?? []), static function ($c): bool {
        return is_string($c) && preg_match('/^[a-z0-9-]{1,40}$/', $c) === 1;
    });

    return [
        'source_url'        => cleanUrl($d['source_url'] ?? ''),
        'title'             => (string) cleanText($d['title'] ?? '', 255),
        'short_description' => cleanText($d['short_description'] ?? '', 500),
        'description'       => cleanText($d['description'] ?? '', 15000),
        'start_datetime'    => toMysqlDatetime((string) cleanText($d['start_datetime'] ?? '', 40)),
        'end_datetime'      => toMysqlDatetime((string) cleanText($d['end_datetime'] ?? '', 40)),
        'venue_name'        => cleanText($d['venue_name'] ?? '', 255),
        'city'              => cleanText($d['city'] ?? '', 120),
        'region_name'       => cleanText($d['region_name'] ?? '', 120),
        'website_url'       => cleanUrl($d['website_url'] ?? ''),
        'facebook_url'      => cleanUrl($d['facebook_url'] ?? ''),
        'ticket_url'        => cleanUrl($d['ticket_url'] ?? ''),
        'is_free'           => !empty($d['is_free']) ? 1 : 0,
        'price_info'        => cleanText($d['price_info'] ?? '', 255),
        'image_url'         => cleanUrl($d['image_url'] ?? ''),
        'latitude'          => $geo ? (float) $lat : null,
        'longitude'         => $geo ? (float) $lng : null,
        'categories'        => $cats ? implode(',', array_slice(array_unique($cats), 0, 6)) : null,
    ];
}

/** Várakozó jelölt pótlása: a régebben, koordináta/kategória nélkül felvett sorokhoz. */
function fillCandidateExtras(PDO $pdo, string $dedupKey, array $c): void
{
    if ($c['latitude'] === null && $c['categories'] === null) {
        return;
    }
    $pdo->prepare(
        "UPDATE event_candidates SET latitude = ?, longitude = ?, categories = ?
          WHERE dedup_key = ? AND status = 'new' AND latitude IS NULL AND categories IS NULL"
    )->execute([$c['latitude'], $c['longitude'], $c['categories'], $dedupKey]);
}

/**
 * Utólag kikeresett koordináták pótlása (admin/koordinatak.json: slug → [szélesség, hosszúság]).
 * Csak az üres koordinátát tölti ki, a meglévőt vagy kézzel megadottat sosem írja felül.
 * Várakozó jelöltnél a leendő slug a kulcs. Visszaadja, hány eseményt töltött ki.
 */
function fillMissingCoordinates(PDO $pdo, string $path): int
{
    $map = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    if (!is_array($map)) {
        return 0;
    }
    $filled = 0;
    foreach (['events', 'event_candidates'] as $table) {
        $rows = $pdo->query($table === 'events'
            ? 'SELECT id, slug FROM events WHERE latitude IS NULL OR longitude IS NULL'
            : "SELECT id, title, start_datetime FROM event_candidates
                WHERE status = 'new' AND (latitude IS NULL OR longitude IS NULL)")->fetchAll();
        $upd = $pdo->prepare("UPDATE {$table} SET latitude = ?, longitude = ?
                               WHERE id = ? AND (latitude IS NULL OR longitude IS NULL)");
        foreach ($rows as $row) {
            $geo = $map[$row['slug'] ?? eventSlugBase((string) $row['title'], $row['start_datetime'])] ?? null;
            if (is_array($geo) && count($geo) === 2) {
                $upd->execute([(float) $geo[0], (float) $geo[1], (int) $row['id']]);
                $filled += $table === 'events' ? 1 : 0;
            }
        }
    }
    return $filled;
}

/**
 * Gyűjtés-napló az admin áttekintőhöz. Egy fájl-tartalom = egy futás; ugyanannak az újbóli
 * beolvasása csak hozzáad. Időpont: a fájl feltöltése (a deploy csak a változott fájlt tölti fel).
 */
function logCollectRun(PDO $pdo, string $path, string $json, int $found, int $added, int $published, string $errors): void
{
    $pdo->prepare(
        'INSERT INTO collect_runs (file, file_hash, run_at, found, added, published, errors)
         VALUES (?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE added = added + VALUES(added), published = published + VALUES(published),
                                 errors = VALUES(errors)'
    )->execute([
        basename($path), sha1($json), date('Y-m-d H:i:s', (int) @filemtime($path) ?: time()),
        $found, $added, $published, $errors !== '' ? mb_substr($errors, 0, 500) : null,
    ]);
}

/**
 * Beolvassa a gyűjtő-fájlokat. Idempotens: az ismert tételt kihagyja. Az időkeret
 * lejártakor megáll, a maradékot a 'remaining' jelzi (a következő hívás folytatja).
 */
function runAutoImport(PDO $pdo, string $dir, int $budgetSec = 30): array
{
    $res = ['added' => 0, 'skipped' => 0, 'remaining' => 0, 'published' => [], 'held' => [], 'geo' => 0, 'errors' => []];

    ensureCandidateSchema($pdo);

    // Egyszerre csak egy import fusson (admin-oldal megnyitása + deploy egybeeshet)
    if ((int) $pdo->query("SELECT GET_LOCK('hb_auto_import', 5)")->fetchColumn() !== 1) {
        $res['errors'][] = 'másik import fut';
        return $res;
    }

    $deadline = microtime(true) + $budgetSec;
    $tomorrow = date('Y-m-d 00:00:00', strtotime('tomorrow'));
    try {
        foreach (AUTO_IMPORT_FILES as $file) {
            $path = $dir . '/' . $file;
            if (!is_file($path)) {
                continue;
            }
            $json = (string) file_get_contents($path);
            $before = [$res['added'], count($res['published']), count($res['errors'])];
            $data = json_decode($json, true);
            if (!is_array($data) || !is_array($data['events'] ?? null)) {
                $res['errors'][] = $file . ': hibás JSON';
                logCollectRun($pdo, $path, $json, 0, 0, 0, 'hibás JSON');
                continue;
            }
            foreach ($data['events'] as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $c = candidateFromRaw($raw);
                $start = $c['start_datetime'];
                // Csak jövőbeli esemény jöhet: a névtelen, dátum nélküli, már elkezdődött
                // vagy lezajlott tételből jelölt sem lesz
                if ($c['title'] === '' || $start === null || $start < $tomorrow) {
                    $res['skipped']++;
                    continue;
                }
                $dedup = candidateDedupKey($c['title'], $start, $c['city']);
                if (candidateDuplicate($pdo, $dedup) || eventDuplicate($pdo, $c['title'], $start, $c['city'])) {
                    fillCandidateExtras($pdo, $dedup, $c);
                    $res['skipped']++;
                    continue;
                }
                if (microtime(true) > $deadline) {
                    $res['remaining']++;
                    continue;
                }

                try {
                    $blocker = autoPublishBlocker($pdo, $c, $raw);
                    $row = $c + ['dedup_key' => $dedup, 'status' => $blocker === null ? 'approved' : 'new'];
                    $cols = array_keys($row);

                    $pdo->beginTransaction();
                    $pdo->prepare(
                        'INSERT INTO event_candidates (' . implode(', ', $cols) . ')
                         VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')'
                    )->execute(array_values($row));

                    if ($blocker === null) {
                        // „Ingyenes" jelvény csak akkor, ha a szöveg ki is mondja — a puszta
                        // jegylink-hiány nem bizonyíték, ellenőrzés nélkül félrevezető lenne.
                        $text = foldText($c['description'] . ' ' . $c['short_description'] . ' ' . $c['price_info']);
                        if ($c['is_free'] && !preg_match('/ingyenes|dijmentes|dijtalan|dij nelkul/', $text)) {
                            $c['is_free'] = 0;
                        }
                        createEventFromCandidate($pdo, $c, 'published');
                    }
                    $pdo->commit();

                    $res['added']++;
                    if ($blocker === null) {
                        $res['published'][] = $c['title'];
                    } else {
                        $res['held'][] = $c['title'] . ' — ' . $blocker;
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('auto_import hiba (' . $c['title'] . '): ' . $e->getMessage());
                    $res['errors'][] = $c['title'] . ': adatbázis-hiba';
                }
            }
            logCollectRun(
                $pdo, $path, $json, count($data['events']), $res['added'] - $before[0],
                count($res['published']) - $before[1], implode('; ', array_slice($res['errors'], $before[2]))
            );
        }
        $res['geo'] = fillMissingCoordinates($pdo, $dir . '/koordinatak.json');
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('hb_auto_import')")->fetchAll();
    }
    return $res;
}
