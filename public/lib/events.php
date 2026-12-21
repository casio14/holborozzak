<?php
declare(strict_types=1);

/**
 * Esemény-lekérdezések és megjelenítési segédfüggvények.
 * Igényli: db.php (db() függvény).
 */

const HU_MONTHS = [
    1 => 'Január', 2 => 'Február', 3 => 'Március', 4 => 'Április',
    5 => 'Május', 6 => 'Június', 7 => 'Július', 8 => 'Augusztus',
    9 => 'Szeptember', 10 => 'Október', 11 => 'November', 12 => 'December',
];
const HU_MONTHS_SHORT = [
    1 => 'jan.', 2 => 'feb.', 3 => 'márc.', 4 => 'ápr.', 5 => 'máj.', 6 => 'jún.',
    7 => 'júl.', 8 => 'aug.', 9 => 'szept.', 10 => 'okt.', 11 => 'nov.', 12 => 'dec.',
];

/** Engedélyezett nézetek (tabok): kulcs => felirat. */
const EVENT_VIEWS = [
    'kozelgo'  => 'Közelgő',
    'het-vege' => 'E hétvégén',
    'ho'       => 'E hónapban',
    'ingyenes' => 'Ingyenes',
];

/** A nézet-kulcs ellenőrzése (ismeretlen → alapértelmezett). */
function normalizeView(?string $v): string
{
    return isset(EVENT_VIEWS[$v]) ? $v : 'kozelgo';
}

/** Rendezési lehetőségek: kulcs => felirat. */
const EVENT_SORTS = [
    'datum'      => 'Legközelebbi',
    'datum-desc' => 'Legkésőbbi',
    'nev'        => 'Név szerint',
];

/** A rendezés-kulcs ellenőrzése (ismeretlen → alapértelmezett). */
function normalizeSort(?string $s): string
{
    return isset(EVENT_SORTS[$s]) ? $s : 'datum';
}

/** A közelgő hétvége (szombat 00:00 – vasárnap 23:59). */
function weekendRange(DateTimeImmutable $now): array
{
    $dow = (int) $now->format('N');           // 1=hétfő .. 7=vasárnap
    $daysToSat = (6 - $dow + 7) % 7;          // hány nap a szombatig
    $satStart = $now->modify("+{$daysToSat} days")->setTime(0, 0, 0);
    $sunEnd   = $satStart->modify('+1 day')->setTime(23, 59, 59);
    return [$satStart, $sunEnd];
}

/** Az aktuális hónap eleje–vége. */
function monthRange(DateTimeImmutable $now): array
{
    return [
        $now->modify('first day of this month')->setTime(0, 0, 0),
        $now->modify('last day of this month')->setTime(23, 59, 59),
    ];
}

/** Átfedés-vizsgálat: az esemény beleér-e a [rs, re] időszakba. */
function eventOverlaps(array $e, DateTimeImmutable $rs, DateTimeImmutable $re): bool
{
    $s = new DateTimeImmutable($e['start_datetime']);
    $end = !empty($e['end_datetime']) ? new DateTimeImmutable($e['end_datetime']) : $s;
    return $s <= $re && $end >= $rs;
}

/** A nézet szerinti szűrés (a már betöltött közelgő eseményeken). */
function filterEvents(array $events, string $view): array
{
    if ($view === 'ingyenes') {
        return array_values(array_filter($events, static fn($e) => (int) $e['is_free'] === 1));
    }
    if ($view === 'het-vege' || $view === 'ho') {
        $now = new DateTimeImmutable('now');
        [$rs, $re] = $view === 'het-vege' ? weekendRange($now) : monthRange($now);
        return array_values(array_filter($events, static fn($e) => eventOverlaps($e, $rs, $re)));
    }
    return $events; // kozelgo
}

/** Az összes közelgő/most zajló, közzétett esemény, címkékkel és borvidékkel. */
function fetchUpcomingEvents(PDO $pdo): array
{
    $sql = "SELECT e.*, r.name AS region_name, r.slug AS region_slug, r.image_url AS region_image_url,
                   GROUP_CONCAT(DISTINCT CONCAT(c.slug, '\\t', c.name) ORDER BY c.name SEPARATOR '||') AS cat_pairs
            FROM events e
            LEFT JOIN wine_regions r ON r.id = e.region_id
            LEFT JOIN event_categories ec ON ec.event_id = e.id
            LEFT JOIN categories c ON c.id = ec.category_id
            WHERE e.status = 'published'
              AND COALESCE(e.end_datetime, e.start_datetime) >= NOW()
            GROUP BY e.id
            ORDER BY e.start_datetime ASC";
    $rows = $pdo->query($sql)->fetchAll();
    foreach ($rows as &$r) {
        $r['categories'] = [];
        if (!empty($r['cat_pairs'])) {
            foreach (explode('||', $r['cat_pairs']) as $pair) {
                $parts = explode("\t", $pair);
                if (count($parts) === 2) {
                    $r['categories'][] = ['slug' => $parts[0], 'name' => $parts[1]];
                }
            }
        }
    }
    unset($r);
    return $rows;
}

/** Egy időszakkal átfedő, közzétett események (naptárhoz; múltbeli is). */
function fetchEventsBetween(PDO $pdo, string $from, string $to): array
{
    $sql = "SELECT e.*, r.name AS region_name, r.slug AS region_slug, r.image_url AS region_image_url,
                   GROUP_CONCAT(DISTINCT CONCAT(c.slug, '\\t', c.name) ORDER BY c.name SEPARATOR '||') AS cat_pairs
            FROM events e
            LEFT JOIN wine_regions r ON r.id = e.region_id
            LEFT JOIN event_categories ec ON ec.event_id = e.id
            LEFT JOIN categories c ON c.id = ec.category_id
            WHERE e.status = 'published'
              AND e.start_datetime <= :to
              AND COALESCE(e.end_datetime, e.start_datetime) >= :from
            GROUP BY e.id
            ORDER BY e.start_datetime ASC";
    $st = $pdo->prepare($sql);
    $st->execute([':from' => $from, ':to' => $to]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $r['categories'] = [];
        if (!empty($r['cat_pairs'])) {
            foreach (explode('||', $r['cat_pairs']) as $pair) {
                $parts = explode("\t", $pair);
                if (count($parts) === 2) {
                    $r['categories'][] = ['slug' => $parts[0], 'name' => $parts[1]];
                }
            }
        }
    }
    unset($r);
    return $rows;
}

/** Borvidék + kategória (fazetta) szűrés — több érték is megadható (OR a fazettán belül). */
function applyFacets(array $events, array $regionSlugs, array $catSlugs): array
{
    if (!$regionSlugs && !$catSlugs) {
        return $events;
    }
    return array_values(array_filter($events, static function ($e) use ($regionSlugs, $catSlugs) {
        if ($regionSlugs && !in_array($e['region_slug'] ?? '', $regionSlugs, true)) {
            return false;
        }
        if ($catSlugs) {
            $slugs = array_map(static fn($c) => $c['slug'], $e['categories']);
            if (!array_intersect($catSlugs, $slugs)) {
                return false;
            }
        }
        return true;
    }));
}

/** Esemény kategória-nevei (megjelenítéshez). */
function categoryNames(array $e): array
{
    return array_map(static fn($c) => $c['name'], $e['categories']);
}

/** Kisbetűsít + magyar ékezetek eltávolítása (ékezet-érzéketlen kereséshez). */
function foldText(string $s): string
{
    $s = mb_strtolower($s, 'UTF-8');
    return strtr($s, [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ö' => 'o',
        'ő' => 'o', 'ú' => 'u', 'ü' => 'u', 'ű' => 'u',
    ]);
}

/** Szabadszavas keresés: név / helyszín / város / borvidék / kategória. */
function searchEvents(array $events, string $q): array
{
    $q = trim($q);
    if ($q === '') {
        return $events;
    }
    $needle = foldText($q);
    return array_values(array_filter($events, static function ($e) use ($needle) {
        $hay = $e['title'] . ' ' . ($e['venue_name'] ?? '') . ' ' . ($e['city'] ?? '') . ' ' . ($e['region_name'] ?? '');
        foreach ($e['categories'] as $c) {
            $hay .= ' ' . $c['name'];
        }
        return strpos(foldText($hay), $needle) !== false;
    }));
}

/** Kategória → [háttérszín, szövegszín] (naptári chipekhez, jelmagyarázathoz). */
const CAT_COLORS = [
    'borfesztival'       => ['#722f37', '#ffffff'], // burgundi
    'kostolo'            => ['#c8a14b', '#3a230f'], // arany
    'szureti-rendezveny' => ['#5a6b3b', '#ffffff'], // zöld
    'borvideki-program'  => ['#7a8450', '#ffffff'], // olíva
    'gasztronomia'       => ['#b5562a', '#ffffff'], // terrakotta
    'koncert'            => ['#8a4b6b', '#ffffff'], // szilva
    'csaladi-program'    => ['#9b6a2f', '#ffffff'], // borostyán
];
function categoryColorBySlug(string $slug): array
{
    return CAT_COLORS[$slug] ?? ['#722f37', '#ffffff'];
}
function categoryColor(array $e): array
{
    foreach ($e['categories'] as $c) {
        if (isset(CAT_COLORS[$c['slug']])) {
            return CAT_COLORS[$c['slug']];
        }
    }
    return ['#722f37', '#ffffff'];
}

/** Lista-URL építése a nézet + fazetták megőrzésével. */
function listUrl(string $view, array $regions = [], array $cats = [], string $sort = 'datum', string $q = ''): string
{
    $p = [];
    if ($view !== 'kozelgo') { $p['nezet'] = $view; }
    if ($regions)            { $p['borvidek'] = array_values($regions); }
    if ($cats)               { $p['kategoria'] = array_values($cats); }
    if ($sort !== 'datum')   { $p['rendezes'] = $sort; }
    if ($q !== '')           { $p['q'] = $q; }
    return 'esemenyek' . ($p ? ('?' . http_build_query($p)) : '');
}

/** Esemény részletoldalának URL-je (relatív vagy abszolút, ha base/dir adott).
 *  Szép URL: esemeny/<slug> — a .htaccess írja át az esemeny.php-ra. */
function eventUrl(array $e, string $base = '', string $dir = ''): string
{
    return ($base . $dir) . ($base ? '/' : '') . 'esemeny/' . rawurlencode($e['slug']);
}

/** Egy esemény Schema.org Event objektuma (@context nélkül; ItemList-be vagy önállóan). */
/**
 * Ár kinyerése a szabad szöveges price_info-ból — HUF egész, vagy null, ha nem
 * állapítható meg. Elsődlegesen Ft/HUF/forint utótagú számot keres (így egy
 * telefonszám vagy évszám nem lesz „ár"); ha a mező csak egy puszta szám, azt veszi.
 */
function parsePriceHuf(string $info): ?int
{
    $info = trim($info);
    if ($info === '') {
        return null;
    }
    if (preg_match('/\b(?:ingyenes|díjtalan|dijtalan|belépődíj nélkül)\b/iu', $info)) {
        return 0;
    }
    if (preg_match('/(\d[\d\s.\x{00A0}]*)\s*(?:Ft|HUF|forint)/iu', $info, $m)
        || preg_match('/^(\d[\d\s.\x{00A0}]*)$/u', $info, $m)) {
        $digits = preg_replace('/\D/', '', $m[1]);
        if ($digits !== '' && (int) $digits > 0) {
            return (int) $digits;
        }
    }
    return null;
}

function eventJsonLd(array $e, string $base, string $dir, ?string $url = null): array
{
    $img = eventImage($e);
    $imgAbs = $img !== 'assets/hero.jpg' ? absImageUrl($img, $base, $dir) : null;
    $event = [
        '@type'               => 'Event',
        'name'                => $e['title'],
        'startDate'           => isoDate($e['start_datetime']),
        'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
        'eventStatus'         => 'https://schema.org/EventScheduled',
        'location'            => [
            '@type'   => 'Place',
            'name'    => $e['venue_name'] ?: ($e['city'] ?? ''),
            'address' => [
                '@type'           => 'PostalAddress',
                'streetAddress'   => $e['address'] ?? '',
                'addressLocality' => $e['city'] ?? '',
                'addressCountry'  => 'HU',
            ],
        ],
    ];
    if (!empty($e['end_datetime']))      { $event['endDate'] = isoDate($e['end_datetime']); }
    if ($imgAbs)                         { $event['image'] = $imgAbs; }
    if (!empty($e['short_description'])) { $event['description'] = $e['short_description']; }
    if (!empty($e['latitude']) && !empty($e['longitude'])) {
        $event['location']['geo'] = [
            '@type'     => 'GeoCoordinates',
            'latitude'  => (float) $e['latitude'],
            'longitude' => (float) $e['longitude'],
        ];
    }
    if ($url) { $event['url'] = $url; }

    // Offers (jegy/ár) — a Google „Event" rich-resulthoz ajánlott mezők:
    // url (hol kaphatók jegyek), validFrom (mikortól érvényes), availability, ár.
    // A Google a price + priceCurrency párost együtt várja: ha az árat nem ismerjük
    // (nem ingyenes, és a price_info-ból nem nyerhető ki), inkább nem adunk offers-t,
    // mint egy hiányos Offer-t — az utóbbi „Hiányzó mező" figyelmeztetést kap.
    $price = (int) $e['is_free'] === 1 ? 0 : parsePriceHuf((string) ($e['price_info'] ?? ''));
    if ($price !== null) {
        $offerUrl = ($e['ticket_url'] ?? '') ?: (($e['website_url'] ?? '') ?: ($url ?? ''));
        $offer = [
            '@type'         => 'Offer',
            'price'         => (string) $price,
            'priceCurrency' => 'HUF',
            'availability'  => 'https://schema.org/InStock',
            'validFrom'     => !empty($e['created_at']) ? isoDate($e['created_at']) : date('c'),
        ];
        if ($offerUrl !== '') { $offer['url'] = $offerUrl; }
        $event['offers'] = $offer;
    }

    // Szervező + fellépő (ajánlott mezők) — a rendelkezésre álló adatból, legjobb tudásunk szerint.
    $orgName = ($e['venue_name'] ?? '') ?: (($e['city'] ?? '') ?: ($e['title'] ?? 'Szervező'));
    $orgUrl  = ($e['website_url'] ?? '') ?: (($e['facebook_url'] ?? '') ?: ($url ?? ''));
    $organizer = ['@type' => 'Organization', 'name' => $orgName];
    if ($orgUrl !== '') { $organizer['url'] = $orgUrl; }
    $event['organizer'] = $organizer;
    $event['performer'] = ['@type' => 'Organization', 'name' => $orgName];

    if (!empty($e['facebook_url'])) { $event['sameAs'] = [$e['facebook_url']]; }
    return $event;
}

/**
 * Schema.org ItemList + Event strukturált adat (SEO / AI-kereső).
 * Visszaad egy $jsonLd-be illeszthető tömböt, vagy null-t, ha nincs esemény.
 */
function eventsItemListJsonLd(array $events, string $base, string $dir, string $listName = 'Közelgő borrendezvények Magyarországon'): ?array
{
    $items = [];
    $pos = 1;
    foreach ($events as $e) {
        $items[] = [
            '@type'    => 'ListItem',
            'position' => $pos++,
            'item'     => eventJsonLd($e, $base, $dir, eventUrl($e, $base, $dir)),
        ];
    }
    if (!$items) {
        return null;
    }
    return [[
        '@context'        => 'https://schema.org',
        '@type'           => 'ItemList',
        'name'            => $listName,
        'itemListElement' => $items,
    ]];
}

/** Egy közzétett esemény lekérdezése slug alapján (címkékkel, borvidékkel). */
function fetchEventBySlug(PDO $pdo, string $slug): ?array
{
    $sql = "SELECT e.*, r.name AS region_name, r.slug AS region_slug, r.image_url AS region_image_url,
                   GROUP_CONCAT(DISTINCT CONCAT(c.slug, '\\t', c.name) ORDER BY c.name SEPARATOR '||') AS cat_pairs
            FROM events e
            LEFT JOIN wine_regions r ON r.id = e.region_id
            LEFT JOIN event_categories ec ON ec.event_id = e.id
            LEFT JOIN categories c ON c.id = ec.category_id
            WHERE e.slug = :slug AND e.status = 'published'
            GROUP BY e.id
            LIMIT 1";
    $st = $pdo->prepare($sql);
    $st->execute([':slug' => $slug]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $r['categories'] = [];
    if (!empty($r['cat_pairs'])) {
        foreach (explode('||', $r['cat_pairs']) as $pair) {
            $parts = explode("\t", $pair);
            if (count($parts) === 2) {
                $r['categories'][] = ['slug' => $parts[0], 'name' => $parts[1]];
            }
        }
    }
    return $r;
}

/** Egy esemény id alapján (BÁRMILYEN státusz), kategória-slug listával — adminhoz. */
function fetchEventByIdAdmin(PDO $pdo, int $id): ?array
{
    $sql = "SELECT e.*, GROUP_CONCAT(DISTINCT c.slug) AS cat_slugs
            FROM events e
            LEFT JOIN event_categories ec ON ec.event_id = e.id
            LEFT JOIN categories c ON c.id = ec.category_id
            WHERE e.id = :id
            GROUP BY e.id
            LIMIT 1";
    $st = $pdo->prepare($sql);
    $st->execute([':id' => $id]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $r['cat_slugs'] = !empty($r['cat_slugs']) ? explode(',', (string) $r['cat_slugs']) : [];
    return $r;
}

/** Státusz-pirula a dátumokból: Most zajlik / Utolsó napok / Hamarosan, vagy null. */
function eventStatus(string $start, ?string $end): ?array
{
    $now = new DateTimeImmutable('now');
    $s = new DateTimeImmutable($start);
    $e = $end ? new DateTimeImmutable($end) : $s;

    if ($s <= $now && $now <= $e) {
        $daysLeft = (int) $now->diff($e)->format('%a');
        if ($e > $s && $daysLeft <= 2) {
            return ['label' => 'Utolsó napok', 'class' => 'is-last'];
        }
        return ['label' => 'Most zajlik', 'class' => 'is-live'];
    }
    if ($s > $now) {
        $daysTo = (int) $now->diff($s)->format('%a');
        if ($daysTo <= 7) {
            return ['label' => 'Hamarosan', 'class' => 'is-soon'];
        }
    }
    return null;
}

/** Magyar dátum(tartomány): „2026. júl. 25–27.” / „2026. júl. 18.” */
function formatDateRange(string $start, ?string $end): string
{
    $s = new DateTimeImmutable($start);
    $sy = (int) $s->format('Y'); $sm = (int) $s->format('n'); $sd = (int) $s->format('j');

    if (!$end) {
        return "{$sy}. " . HU_MONTHS_SHORT[$sm] . " {$sd}.";
    }
    $e = new DateTimeImmutable($end);
    $ey = (int) $e->format('Y'); $em = (int) $e->format('n'); $ed = (int) $e->format('j');

    if ($sy === $ey && $sm === $em) {
        if ($sd === $ed) {
            return "{$sy}. " . HU_MONTHS_SHORT[$sm] . " {$sd}.";
        }
        return "{$sy}. " . HU_MONTHS_SHORT[$sm] . " {$sd}–{$ed}.";
    }
    if ($sy === $ey) {
        return "{$sy}. " . HU_MONTHS_SHORT[$sm] . " {$sd}. – " . HU_MONTHS_SHORT[$em] . " {$ed}.";
    }
    return "{$sy}. " . HU_MONTHS_SHORT[$sm] . " {$sd}. – {$ey}. " . HU_MONTHS_SHORT[$em] . " {$ed}.";
}

/** ISO 8601 dátum a <time datetime> és a JSON-LD számára (Europe/Budapest). */
function isoDate(string $dt): string
{
    return (new DateTimeImmutable($dt, new DateTimeZone('Europe/Budapest')))->format('c');
}

/** Hónap-csoport kulcs (rendezéshez) és felirat. */
function monthKey(string $start): string
{
    return (new DateTimeImmutable($start))->format('Y-m');
}
function monthLabel(string $start): string
{
    $s = new DateTimeImmutable($start);
    $m = (int) $s->format('n');
    $y = (int) $s->format('Y');
    $cur = (int) (new DateTimeImmutable('now'))->format('Y');
    return $y === $cur ? HU_MONTHS[$m] : (HU_MONTHS[$m] . " {$y}");
}
function monthDotColor(string $start): string
{
    $colors = ['#5a6b3b', '#c8a14b', '#b5562a', '#722f37', '#7a8450', '#9b6a2f'];
    $m = (int) (new DateTimeImmutable($start))->format('n');
    return $colors[$m % count($colors)];
}

/**
 * Lista-csoportok a rendezés szerint.
 * - dátum (asc/desc): hónapokra bontva (label = hónap)
 * - név: egyetlen lapos lista (label = null, nincs hónap-fejléc)
 * Visszaad: [['label'=>?string, 'dot'=>?string, 'events'=>array], ...]
 */
function groupEventsForList(array $events, string $sort): array
{
    if (!$events) {
        return [];
    }
    if ($sort === 'nev') {
        usort($events, static function ($a, $b) {
            return strcmp(mb_strtolower($a['title'], 'UTF-8'), mb_strtolower($b['title'], 'UTF-8'));
        });
        return [['label' => null, 'dot' => null, 'events' => $events]];
    }

    $byMonth = [];
    foreach ($events as $e) {
        $byMonth[monthKey($e['start_datetime'])][] = $e;
    }
    ksort($byMonth);
    if ($sort === 'datum-desc') {
        $byMonth = array_reverse($byMonth, true);
        foreach ($byMonth as $k => $evs) {
            $byMonth[$k] = array_reverse($evs);
        }
    }
    $groups = [];
    foreach ($byMonth as $evs) {
        $groups[] = [
            'label'  => monthLabel($evs[0]['start_datetime']),
            'dot'    => monthDotColor($evs[0]['start_datetime']),
            'events' => $evs,
        ];
    }
    return $groups;
}

/** A nap száma és rövid hónap a naptár-dátumkockához. */
function dayNumber(string $start): string
{
    return (new DateTimeImmutable($start))->format('j');
}
function shortMonthUpper(string $start): string
{
    $m = (int) (new DateTimeImmutable($start))->format('n');
    return mb_strtoupper(rtrim(HU_MONTHS_SHORT[$m], '.'), 'UTF-8');
}

/** Schema.org BreadcrumbList (SEO/AI morzsamenü). $items: [név => URL, …]. */
function breadcrumbJsonLd(array $items): array
{
    $list = [];
    $pos = 1;
    foreach ($items as $name => $url) {
        $entry = ['@type' => 'ListItem', 'position' => $pos++, 'name' => $name];
        if ($url !== null && $url !== '') {
            $entry['item'] = $url;
        }
        $list[] = $entry;
    }
    return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $list];
}

/**
 * A megjelenítendő kép: esemény képe (DB) → assets/events/<slug>.jpg (szabad licencű,
 * forrása: credits.json) → borvidék képe → generikus hero.
 */
function eventImage(array $e): string
{
    if (!empty($e['image_url'])) {
        return $e['image_url'];
    }
    if (eventImageCredit($e) !== null) {
        return 'assets/events/' . $e['slug'] . '.jpg';
    }
    $region = regionImage((string) ($e['region_slug'] ?? ''), $e['region_image_url'] ?? null);
    return $region['src'] !== '' ? $region['src'] : 'assets/hero.jpg';
}

/**
 * Az assets/events/ képének adatai (alt, author, license, license_url, source), vagy null,
 * ha az eseménynek nincs ilyen képe. Csak feltüntetett forrású kép jelenhet meg.
 */
function eventImageCredit(array $e): ?array
{
    static $credits = null;
    $dir = dirname(__DIR__) . '/assets/events/';
    if ($credits === null) {
        $credits = json_decode((string) @file_get_contents($dir . 'credits.json'), true) ?: [];
    }
    $slug = (string) ($e['slug'] ?? '');
    if (!empty($e['image_url']) || !isset($credits[$slug]) || !is_file($dir . $slug . '.jpg')) {
        return null;
    }
    return $credits[$slug];
}

/** A kép alt-szövege: kézzel megadott → a szabad kép leírása → az esemény címe. */
function eventImageAlt(array $e): string
{
    return ($e['image_alt'] ?? '') ?: (eventImageCredit($e)['alt'] ?? $e['title']);
}

/** Kép abszolút címe (og:image, JSON-LD); a külső URL-t változatlanul hagyja. */
function absImageUrl(string $img, string $base, string $dir): string
{
    return preg_match('#^https?://#i', $img) ? $img : $base . $dir . '/' . ltrim($img, '/');
}

/**
 * Borvidék hero-kép forrása: (1) a DB image_url, ha van; (2) konvenció szerinti fájl
 * assets/borvidek/<slug>.(webp|jpg|jpeg|png). Visszaad: ['src' => út vagy '', 'ver' => '?v=<mtime>' vagy ''].
 * A konvenciós fájlt a public/ gyökérhez képest keresi (a lib/ egy szinttel lejjebb van).
 */
function regionImage(string $slug, ?string $dbImageUrl = null): array
{
    $img = trim((string) $dbImageUrl);
    if ($img !== '') {
        return ['src' => $img, 'ver' => ''];
    }
    $pub = dirname(__DIR__); // public/
    foreach (['webp', 'jpg', 'jpeg', 'png'] as $ext) {
        $rel = 'assets/borvidek/' . $slug . '.' . $ext;
        if (is_file($pub . '/' . $rel)) {
            return ['src' => $rel, 'ver' => '?v=' . (@filemtime($pub . '/' . $rel) ?: '1')];
        }
    }
    return ['src' => '', 'ver' => ''];
}

/** Rövid HTML-escape segéd. */
function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

/**
 * Gazdag szöveg (részletes leírás) fertőtlenítése allowlist alapján — XSS ellen.
 * Csak biztonságos formázó tageket enged; minden mást „kicsomagol" (a szöveg marad),
 * a szövegcsomópontokat escape-eli. Az <a> csak http/https/mailto href-et tarthat,
 * és biztonsági rel/target attribútumot kap. DOMDocument-alapú, külső függőség nélkül.
 */
function sanitizeRichHtml(string $html): string
{
    $html = trim($html);
    if ($html === '') {
        return '';
    }
    if (!class_exists('DOMDocument')) {
        return nl2br(h($html)); // nincs dom kiterjesztés → biztonságos visszaesés
    }
    $doc = new DOMDocument('1.0', 'UTF-8');
    libxml_use_internal_errors(true);
    $doc->loadHTML(
        '<?xml encoding="UTF-8"><div>' . $html . '</div>',
        LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
    );
    libxml_clear_errors();
    $root = $doc->getElementsByTagName('div')->item(0);
    return $root ? sanitizeRichNodes($root) : '';
}

/** A sanitizeRichHtml rekurzív segédje: egy csomópont gyermekeit tisztítja. */
function sanitizeRichNodes(DOMNode $parent): string
{
    static $allowed = [
        'p' => true, 'br' => true, 'strong' => true, 'b' => true, 'em' => true,
        'i' => true, 'u' => true, 'ul' => true, 'ol' => true, 'li' => true,
        'h3' => true, 'h4' => true, 'blockquote' => true, 'a' => true,
    ];
    $out = '';
    foreach ($parent->childNodes as $node) {
        if ($node->nodeType === XML_TEXT_NODE) {
            $out .= h($node->nodeValue);
            continue;
        }
        if ($node->nodeType !== XML_ELEMENT_NODE) {
            continue;
        }
        $tag = strtolower($node->nodeName);
        if ($tag === 'div') {
            $tag = 'p'; // a szerkesztő sortörései → bekezdés
        }
        $inner = sanitizeRichNodes($node);
        if (!isset($allowed[$tag])) {
            $out .= $inner; // nem engedélyezett tag → kicsomagolás
            continue;
        }
        if ($tag === 'br') {
            $out .= '<br>';
            continue;
        }
        if ($tag === 'a') {
            $href = $node->getAttribute('href');
            if ($href !== '' && preg_match('#^(https?:|mailto:)#i', $href)) {
                $out .= '<a href="' . h($href) . '" target="_blank" rel="noopener nofollow">' . $inner . '</a>';
            } else {
                $out .= $inner; // rossz/hiányzó href → csak a szöveg marad
            }
            continue;
        }
        // Üres blokk-bekezdés eldobása (a szerkesztő gyakran hagy <p></p>-t).
        if (in_array($tag, ['p', 'h3', 'h4', 'blockquote'], true)
            && trim(strip_tags($inner)) === '' && strpos($inner, '<br') === false) {
            continue;
        }
        $out .= '<' . $tag . '>' . $inner . '</' . $tag . '>';
    }
    return $out;
}

/**
 * Részletes leírás megjelenítése. Ha (engedélyezett) HTML-formázást tartalmaz,
 * fertőtlenítve HTML-ként; egyébként sima szöveg escape-elve, sortöréssel.
 * Így a régi, sima szöveges leírások változatlanul jelennek meg, az újak formázottan.
 */
function renderDescription(?string $text): string
{
    $text = (string) $text;
    if (trim($text) === '') {
        return '';
    }
    if (preg_match('/<(p|div|br|ul|ol|li|strong|b|em|i|u|a|h3|h4|blockquote)\b/i', $text)) {
        return sanitizeRichHtml($text);
    }
    return nl2br(h($text));
}

/** Slug képzése szövegből: kisbetű, ékezetek nélkül, kötőjelekkel (beküldéshez). */
function slugify(string $s): string
{
    $s = foldText($s); // kisbetű + magyar ékezetek eltávolítása
    $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
    return trim($s, '-');
}

/** Ütközésmentes esemény-slug: ha foglalt, -2, -3, … utótaggal. */
function uniqueEventSlug(PDO $pdo, string $base): string
{
    $base = $base !== '' ? $base : 'esemeny';
    $st = $pdo->prepare('SELECT 1 FROM events WHERE slug = ? LIMIT 1');
    $slug = $base;
    $i = 2;
    while (true) {
        $st->execute([$slug]);
        if (!$st->fetchColumn()) {
            return $slug;
        }
        $slug = $base . '-' . $i++;
    }
}

/** HTML datetime-local (vagy más felismerhető) → MySQL DATETIME, vagy null. */
function toMysqlDatetime(?string $v): ?string
{
    $v = trim((string) $v);
    if ($v === '') {
        return null;
    }
    try {
        return (new DateTimeImmutable($v))->format('Y-m-d H:i:s');
    } catch (Throwable $e) {
        return null;
    }
}

/* =========================================================================
 *  Kattintás-naplózás (go.php) — kimenő kattintások az event_interactions-be
 * ========================================================================= */

/** A kimenő kattintás-átirányító URL-je (e=esemény id, t=típus: website|ticket). */
function goUrl(array $e, string $type): string
{
    return 'go.php?e=' . (int) $e['id'] . '&t=' . rawurlencode($type);
}

/** Titkos „só" az IP-hasheléshez (config.php → app_salt; van fallback). */
function appSalt(): string
{
    static $salt = null;
    if ($salt !== null) {
        return $salt;
    }
    $salt = '';
    $cfg = __DIR__ . '/../config.php';
    if (is_file($cfg)) {
        $c = require $cfg;
        $salt = (string) ($c['app_salt'] ?? '');
    }
    if ($salt === '') {
        $salt = 'holborozzak-fallback-salt'; // ha nincs APP_SALT secret beállítva
    }
    return $salt;
}

/**
 * A látogató valódi IP-je a naplózáshoz/hasheléshez.
 *
 * FONTOS: szándékosan NEM bízunk a kliens által küldhető X-Forwarded-For /
 * CF-Connecting-IP fejlécekben. A Rackhost sima hostingnál nincs előttünk
 * megbízható proxy, ezért ezek a fejlécek hamisíthatók: aki minden kéréshez más
 * (véletlen) X-Forwarded-For-t küld, az minden találatnál új ip_hash-t kapna →
 * felpumpált „látogatószám" (ténylegesen előfordult flood 2026-07-16-án). A
 * REMOTE_ADDR a TCP-partner címe, amit a kliens nem hamisíthat; a normál böngészők
 * amúgy sem küldenek XFF-et, tehát a valódi látogatók IP-je eddig is innen jött.
 * Ha a jövőben megbízható proxy (pl. Cloudflare) kerül elé, csak ezt az egy helyet
 * kell módosítani (a megbízható proxy IP ellenőrzésével).
 */
function clientIp(): string
{
    return trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
}

/** Egyszerű bot-szűrő: ismert crawler/eszköz user agent vagy üres UA → ne számoljuk. */
function isLikelyBot(string $ua): bool
{
    if (trim($ua) === '') {
        return true;
    }
    return (bool) preg_match(
        '/bot|crawl|spider|slurp|bingpreview|facebookexternalhit|embedly|preview|monitor|curl|wget|python-requests|httpclient|headless|phantom|lighthouse/i',
        $ua
    );
}

/**
 * Kizárta-e magát a látogató a mérésből? Az admin belépéskor kap egy tartós
 * `hb_notrack=1` sütit, hogy a saját (teszt) forgalma ne hígítsa a statisztikát.
 */
function trackingOptedOut(): bool
{
    return (string) ($_COOKIE['hb_notrack'] ?? '') === '1';
}

/** Létrehozza a page_views táblát, ha még nincs (futásidőben, mint az ai_referrals). */
function ensurePageViewsTable(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS page_views (
            id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            path       VARCHAR(255) DEFAULT NULL,
            session_id VARCHAR(64)  DEFAULT NULL,
            ip_hash    CHAR(64)     DEFAULT NULL,
            referrer   VARCHAR(255) DEFAULT NULL,
            user_agent VARCHAR(255) DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_pv_time (created_at),
            KEY idx_pv_sid (session_id),
            KEY idx_pv_ip (ip_hash)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

/**
 * Oldalmegnyitás naplózása MINDEN publikus oldalon (általános látogatottság —
 * „hányan tekintették meg a honlapot"). Bot- és admin-szűrt; GDPR: nyers IP helyett
 * napi sóval hashelt ip_hash, session_id csak hozzájárulással. Sosem dob kivételt.
 *
 * A hívás a view-beacon.php-ból jön (JS után), NEM szerveroldalról, hogy egy JS-t
 * nem futtató flood-script ne pumpálhassa fel az oldalmegnyitás/látogató számot.
 * Ezért a valódi oldal útvonalát és hivatkozóját a JS küldi (a beacon saját
 * REQUEST_URI/Referer-je a view-beacon.php lenne) — ezek a paraméterek. Ha nincs
 * felülírás (null), a $_SERVER-re esik vissza.
 */
function logPageView(?string $pathOverride = null, ?string $referrerOverride = null): void
{
    if (trackingOptedOut()) {
        return; // saját (admin) forgalom — nem mérjük
    }
    $ua = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    if (isLikelyBot($ua)) {
        return;
    }
    try {
        $pdo = db();
        ensurePageViewsTable($pdo);

        $sid = null;
        if ((string) ($_COOKIE['hb_consent'] ?? '') === '1') {
            $c = (string) ($_COOKIE['hb_sid'] ?? '');
            if (preg_match('/^[a-f0-9]{32}$/', $c)) {
                $sid = $c;
            }
        }
        $ip = clientIp();
        $ipHash = $ip !== '' ? hash('sha256', $ip . '|' . appSalt() . '|' . date('Y-m-d')) : null;
        $pathRaw = $pathOverride !== null ? $pathOverride : (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = substr((string) strtok($pathRaw, '?'), 0, 255);
        $refRaw = $referrerOverride !== null ? $referrerOverride : (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $ref = $refRaw !== '' ? substr($refRaw, 0, 255) : null;

        $st = $pdo->prepare(
            'INSERT INTO page_views (path, session_id, ip_hash, referrer, user_agent)
             VALUES (?, ?, ?, ?, ?)'
        );
        $st->execute([$path, $sid, $ipHash, $ref, $ua !== '' ? $ua : null]);
    } catch (Throwable $e) {
        error_log('logPageView hiba: ' . $e->getMessage());
    }
}

/**
 * Lista-megjelenés (impresszió) naplózása: a ténylegesen kirajzolt események napi
 * számlálóját növeli (event_impressions_daily, napi összesítés — nem soronkénti napló).
 * Bot- és admin-szűrt; személyes adatot NEM tárol (csak esemény + nap + darabszám).
 * Sosem dob kivételt.
 */
function logEventImpressions(array $events): void
{
    if (!$events || trackingOptedOut()) {
        return;
    }
    if (isLikelyBot(substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255))) {
        return;
    }
    $ids = [];
    foreach ($events as $e) {
        $id = (int) (is_array($e) ? ($e['id'] ?? 0) : $e);
        if ($id > 0) {
            $ids[$id] = true; // dedup: egy renderben egy esemény egyszer számít
        }
    }
    if (!$ids) {
        return;
    }
    try {
        $values = implode(',', array_map(
            static fn(int $id): string => "({$id}, CURDATE(), 1)",
            array_keys($ids)
        ));
        db()->exec(
            "INSERT INTO event_impressions_daily (event_id, stat_date, impressions)
             VALUES {$values}
             ON DUPLICATE KEY UPDATE impressions = impressions + 1"
        );
    } catch (Throwable $e) {
        error_log('logEventImpressions hiba: ' . $e->getMessage());
    }
}

/**
 * Interakció (view/kattintás) naplózása. GDPR: nyers IP-t NEM tárolunk, csak napi
 * sóval hashelt értéket (napon belüli dedup-hoz, napok közt nem összeköthető).
 * Ha a látogató hozzájárult a mérési sütihez (hb_consent=1), az anonim
 * session-azonosítót (hb_sid) is eltároljuk — ez adja a pontos egyedi/visszatérő
 * mérést. Botokat nem számolunk. Soha nem dob kifelé — a hívó (go.php) így
 * mindig át tud irányítani.
 */
function logInteraction(PDO $pdo, int $eventId, string $type): void
{
    if (trackingOptedOut()) {
        return; // saját (admin) forgalom — nem mérjük
    }
    $ua = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    if (isLikelyBot($ua)) {
        return;
    }

    // Mérési süti — CSAK érvényes hozzájárulás mellett, szigorú formátum-ellenőrzéssel
    $sid = null;
    if ((string) ($_COOKIE['hb_consent'] ?? '') === '1') {
        $c = (string) ($_COOKIE['hb_sid'] ?? '');
        if (preg_match('/^[a-f0-9]{32}$/', $c)) {
            $sid = $c;
        }
    }

    $ip = clientIp();
    $ipHash = $ip !== '' ? hash('sha256', $ip . '|' . appSalt() . '|' . date('Y-m-d')) : null;
    $referrer = isset($_SERVER['HTTP_REFERER'])
        ? substr((string) $_SERVER['HTTP_REFERER'], 0, 255)
        : null;

    // Dedup / flood-védelem: ugyanaz az IP egy eseményre adott típusból naponta
    // egyszer számít. Az ip_hash már napi sóval készül (aznap ugyanaz az IP → azonos
    // hash, más napon más), így a CURDATE()-szűrés a napi egyediséget adja. Ez fogja
    // meg a felpumpálást; a valódi statisztikát alig érinti (egy látogató amúgy is
    // ~1-nek számít naponta). Ha nincs IP (ipHash null), nem dedupálunk.
    if ($ipHash !== null) {
        $dup = $pdo->prepare(
            'SELECT 1 FROM event_interactions
             WHERE event_id = ? AND type = ? AND ip_hash = ? AND created_at >= CURDATE()
             LIMIT 1'
        );
        $dup->execute([$eventId, $type, $ipHash]);
        if ($dup->fetchColumn()) {
            return; // ma ettől az IP-től ezt a típust már számoltuk
        }
    }

    $st = $pdo->prepare(
        'INSERT INTO event_interactions (event_id, type, session_id, referrer, ip_hash, user_agent)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $st->execute([$eventId, $type, $sid, $referrer, $ipHash, $ua !== '' ? $ua : null]);
}

/**
 * AI-asszisztens forrásának felismerése utm_source és/vagy referrer alapján.
 * Visszatérés: normalizált platformnév, vagy null ha nem AI-forrás.
 */
function detectAiSource(string $utmSource, string $referrer): ?string
{
    $hay = strtolower(trim($utmSource . ' ' . $referrer));
    if ($hay === '') {
        return null;
    }
    if (strpos($hay, 'chatgpt') !== false || strpos($hay, 'openai') !== false) {
        return 'ChatGPT';
    }
    if (strpos($hay, 'perplexity') !== false) {
        return 'Perplexity';
    }
    if (strpos($hay, 'gemini') !== false || strpos($hay, 'bard') !== false) {
        return 'Google Gemini';
    }
    if (strpos($hay, 'copilot') !== false) {
        return 'Microsoft Copilot';
    }
    if (strpos($hay, 'claude') !== false) {
        return 'Claude';
    }
    return null;
}

/**
 * Keresőmotor-forrás felismerése a HTTP Referer alapján (a keresők ritkán adnak
 * utm-et, a hivatkozó host az árulkodó jel). Visszatérés: normalizált keresőnév,
 * vagy null ha nem keresőből jött. Megjegyzés: a Google AI Overviews is sima
 * google.com hivatkozóként érkezik → itt „Google"-ként számolódik.
 */
function detectSearchSource(string $referrer): ?string
{
    $host = strtolower((string) parse_url($referrer, PHP_URL_HOST));
    if ($host === '') {
        return null;
    }
    // Sorrend számít: a specifikusabb minták előbb.
    $map = [
        'google.'      => 'Google',
        'bing.'        => 'Bing',
        'duckduckgo.'  => 'DuckDuckGo',
        'search.yahoo' => 'Yahoo',
        'yahoo.'       => 'Yahoo',
        'yandex.'      => 'Yandex',
        'ecosia.'      => 'Ecosia',
        'startpage.'   => 'Startpage',
        'qwant.'       => 'Qwant',
        'search.brave' => 'Brave',
        'baidu.'       => 'Baidu',
        'seznam.'      => 'Seznam',
    ];
    foreach ($map as $needle => $name) {
        if (strpos($host, $needle) !== false) {
            return $name;
        }
    }
    return null;
}

/** Létrehozza a search_referrals táblát, ha még nincs (futásidőben, mint az ai_referrals). */
function ensureSearchReferralsTable(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS search_referrals (
            id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            source       VARCHAR(32)  NOT NULL,
            landing_path VARCHAR(255) DEFAULT NULL,
            referrer     VARCHAR(255) DEFAULT NULL,
            session_id   VARCHAR(64)  DEFAULT NULL,
            ip_hash      CHAR(64)     DEFAULT NULL,
            user_agent   VARCHAR(255) DEFAULT NULL,
            created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_sr_time (created_at),
            KEY idx_sr_source_time (source, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

/**
 * Keresőmotorból érkező látogató naplózása (Google, Bing, DuckDuckGo stb.).
 * Jelforrás: a HTTP Referer hostja. CSAK akkor ír sort, ha kereső-jel van — így
 * a tábla adatvédelmileg visszafogott marad. Botokat kihagy; a session_id csak
 * érvényes hozzájárulással kerül tárolásra. Sosem dob kivételt.
 */
function logSearchReferral(): void
{
    if (trackingOptedOut()) {
        return; // saját (admin) forgalom — nem mérjük
    }
    $ref = isset($_SERVER['HTTP_REFERER']) ? (string) $_SERVER['HTTP_REFERER'] : '';

    $source = detectSearchSource($ref);
    if ($source === null) {
        return; // nincs kereső-jel → a DB-t sem érintjük
    }

    $ua = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    if (isLikelyBot($ua)) {
        return;
    }

    try {
        $pdo = db();
        ensureSearchReferralsTable($pdo);

        // Mérési süti — csak érvényes hozzájárulással, szigorú formátum-ellenőrzéssel.
        $sid = null;
        if ((string) ($_COOKIE['hb_consent'] ?? '') === '1') {
            $c = (string) ($_COOKIE['hb_sid'] ?? '');
            if (preg_match('/^[a-f0-9]{32}$/', $c)) {
                $sid = $c;
            }
        }

        $ip = clientIp();
        $ipHash = $ip !== '' ? hash('sha256', $ip . '|' . appSalt() . '|' . date('Y-m-d')) : null;

        $path = substr((string) strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?'), 0, 255);

        $st = $pdo->prepare(
            'INSERT INTO search_referrals (source, landing_path, referrer, session_id, ip_hash, user_agent)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $source,
            $path,
            $ref !== '' ? substr($ref, 0, 255) : null,
            $sid,
            $ipHash,
            $ua !== '' ? $ua : null,
        ]);
    } catch (Throwable $e) {
        error_log('logSearchReferral hiba: ' . $e->getMessage());
    }
}

/** Létrehozza az ai_referrals táblát, ha még nincs (futásidőben, mint a subscribers). */
function ensureAiReferralsTable(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS ai_referrals (
            id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            source       VARCHAR(32)  NOT NULL,
            landing_path VARCHAR(255) DEFAULT NULL,
            utm_source   VARCHAR(128) DEFAULT NULL,
            referrer     VARCHAR(255) DEFAULT NULL,
            session_id   VARCHAR(64)  DEFAULT NULL,
            ip_hash      CHAR(64)     DEFAULT NULL,
            user_agent   VARCHAR(255) DEFAULT NULL,
            created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_air_time (created_at),
            KEY idx_air_source_time (source, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

/**
 * AI-asszisztensből érkező látogató naplózása (ChatGPT, Perplexity, Gemini, Claude,
 * Copilot). Jelforrás: a ?utm_source query paraméter VAGY a HTTP Referer. CSAK akkor
 * ír sort, ha AI-jel van — így a tábla kicsi és adatvédelmileg visszafogott marad.
 * Botokat kihagy; a session_id csak érvényes hozzájárulással kerül tárolásra.
 * Sosem dob kivételt: a mérés soha ne törje meg az oldal betöltését.
 */
function logAiReferral(): void
{
    if (trackingOptedOut()) {
        return; // saját (admin) forgalom — nem mérjük
    }
    $utm = isset($_GET['utm_source']) ? (string) $_GET['utm_source'] : '';
    $ref = isset($_SERVER['HTTP_REFERER']) ? (string) $_SERVER['HTTP_REFERER'] : '';

    $source = detectAiSource($utm, $ref);
    if ($source === null) {
        return; // nincs AI-jel → a DB-t sem érintjük
    }

    $ua = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    if (isLikelyBot($ua)) {
        return;
    }

    try {
        $pdo = db();
        ensureAiReferralsTable($pdo);

        // Mérési süti — csak érvényes hozzájárulással, szigorú formátum-ellenőrzéssel.
        $sid = null;
        if ((string) ($_COOKIE['hb_consent'] ?? '') === '1') {
            $c = (string) ($_COOKIE['hb_sid'] ?? '');
            if (preg_match('/^[a-f0-9]{32}$/', $c)) {
                $sid = $c;
            }
        }

        $ip = clientIp();
        $ipHash = $ip !== '' ? hash('sha256', $ip . '|' . appSalt() . '|' . date('Y-m-d')) : null;

        $path = substr((string) strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?'), 0, 255);

        $st = $pdo->prepare(
            'INSERT INTO ai_referrals (source, landing_path, utm_source, referrer, session_id, ip_hash, user_agent)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $source,
            $path,
            $utm !== '' ? substr($utm, 0, 128) : null,
            $ref !== '' ? substr($ref, 0, 255) : null,
            $sid,
            $ipHash,
            $ua !== '' ? $ua : null,
        ]);
    } catch (Throwable $e) {
        error_log('logAiReferral hiba: ' . $e->getMessage());
    }
}
