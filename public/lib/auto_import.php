<?php
declare(strict_types=1);

/**
 * Automatikus esemény-import: a gyűjtő által deployolt JSON-fájlok → jelöltek, és a
 * szigorú szabályoknak megfelelő tételek azonnali közzététele.
 *
 * Hívja: auto-import.php (a deploy végén a CI) és admin/jeloltek.php (megnyitáskor).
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
    ];
}

/** Koordináta és címkék a közvetlenül közzétett eseményhez (a jelölt-táblában nincs helyük). */
function addPublishedExtras(PDO $pdo, int $eventId, array $raw): void
{
    $lat = $raw['latitude'] ?? null;
    $lng = $raw['longitude'] ?? null;
    // Csak Magyarország befoglaló téglalapján belüli koordinátát fogadunk el.
    if (is_numeric($lat) && is_numeric($lng)
        && $lat >= 45.7 && $lat <= 48.6 && $lng >= 16.1 && $lng <= 22.95) {
        $pdo->prepare('UPDATE events SET latitude = ?, longitude = ? WHERE id = ?')
            ->execute([(float) $lat, (float) $lng, $eventId]);
    }
    if (is_array($raw['categories'] ?? null)) {
        $st = $pdo->prepare(
            'INSERT IGNORE INTO event_categories (event_id, category_id) SELECT ?, id FROM categories WHERE slug = ?'
        );
        foreach ($raw['categories'] as $slug) {
            if (is_string($slug)) {
                $st->execute([$eventId, $slug]);
            }
        }
    }
}

/**
 * Beolvassa a gyűjtő-fájlokat. Idempotens: az ismert tételt kihagyja. Az időkeret
 * lejártakor megáll, a maradékot a 'remaining' jelzi (a következő hívás folytatja).
 */
function runAutoImport(PDO $pdo, string $dir, int $budgetSec = 30): array
{
    $res = ['added' => 0, 'skipped' => 0, 'remaining' => 0, 'published' => [], 'held' => [], 'errors' => []];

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
            $data = json_decode((string) file_get_contents($path), true);
            if (!is_array($data) || !is_array($data['events'] ?? null)) {
                $res['errors'][] = $file . ': hibás JSON';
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
                        $eventId = createEventFromCandidate($pdo, $c, 'published');
                        addPublishedExtras($pdo, $eventId, $raw);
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
        }
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('hb_auto_import')")->fetchAll();
    }
    return $res;
}
