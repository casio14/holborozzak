<?php
declare(strict_types=1);

/**
 * Az admin felület közös lekérdezései és megjelenítői: teendők (jelöltek + beküldések),
 * hiány-jelzések, hasonló események, gyűjtés-állapot, egyszeri üzenet.
 */

require_once __DIR__ . '/auto_import.php';

/** Admin (/admin/) alól a relatív kép-utakat egy szinttel feljebbre igazítjuk. */
function adminImg(string $src): string
{
    return preg_match('#^https?://#i', $src) ? $src : '../' . ltrim($src, '/');
}

/** Egyszer megjelenő üzenet a következő oldalra. $undo: ['action' => …, 'id' => …]; $link: [url, felirat]. */
function adminFlash(string $text, bool $ok = true, ?array $undo = null, ?array $link = null): void
{
    admin_session_start();
    $_SESSION['flash'] = compact('text', 'ok', 'undo', 'link');
}

/** Az egyszeri üzenet kirajzolása (és törlése). */
function renderAdminFlash(string $csrf, string $back): string
{
    admin_session_start();
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    if (!is_array($f)) {
        return '';
    }
    $html = '<div class="' . ($f['ok'] ? 'admin-msg' : 'admin-error') . ' admin-flash" role="status"><span>' . h($f['text']) . '</span>';
    if ($f['link']) {
        $html .= ' <a href="' . h($f['link'][0]) . '" target="_blank" rel="noopener">' . h($f['link'][1]) . '</a>';
    }
    if ($f['undo']) {
        $html .= ' ' . adminActionButton($f['undo']['action'], (int) $f['undo']['id'], $back, $csrf, 'Visszavonás');
    }
    return $html . '</div>';
}

/** Egy művelet-gomb (POST + CSRF) az action.php-hoz. $back: a visszatérési oldal relatív címe. */
function adminActionButton(string $action, int $id, string $back, string $csrf, string $label, string $cls = 'admin-btn', string $confirm = ''): string
{
    $oc = $confirm !== '' ? ' onsubmit="return confirm(' . h((string) json_encode($confirm, JSON_UNESCAPED_UNICODE)) . ')"' : '';
    return '<form method="post" action="action.php" class="admin-actform"' . $oc . '>'
        . '<input type="hidden" name="csrf" value="' . h($csrf) . '">'
        . '<input type="hidden" name="action" value="' . h($action) . '">'
        . '<input type="hidden" name="id" value="' . $id . '">'
        . '<input type="hidden" name="back" value="' . h($back) . '">'
        . '<button class="' . h($cls) . '" type="submit">' . h($label) . '</button></form>';
}

/** SQL-feltétel: még nem zajlott le (dátum nélküli jelölt is ide tartozik). */
const ADMIN_NOT_PAST = '(start_datetime IS NULL OR COALESCE(end_datetime, start_datetime) >= CURDATE())';

/** Hány teendő vár (a menü jelvényéhez). */
function adminTodoCount(PDO $pdo): int
{
    return (int) $pdo->query(
        "SELECT (SELECT COUNT(*) FROM event_candidates WHERE status = 'new' AND " . ADMIN_NOT_PAST . ")
              + (SELECT COUNT(*) FROM events WHERE status = 'draft' AND " . ADMIN_NOT_PAST . ')'
    )->fetchColumn();
}

/** Az események közös SELECT-je az admin-listákhoz (borvidék + kategóriák). */
function adminEventSelect(): string
{
    return "SELECT e.*, r.name AS region_name, r.slug AS region_slug, r.image_url AS region_image_url,
                   (SELECT GROUP_CONCAT(c.slug) FROM event_categories ec
                      JOIN categories c ON c.id = ec.category_id WHERE ec.event_id = e.id) AS categories
              FROM events e LEFT JOIN wine_regions r ON r.id = e.region_id";
}

/** A jelölt borvidékének feloldása, és a várható slug (ez alapján kap szabad képet). */
function decorateCandidate(array $c, array $regionsById, ?int $regionId): array
{
    $r = $regionId !== null ? ($regionsById[$regionId] ?? null) : null;
    $c['region_slug'] = $r['slug'] ?? null;
    $c['region_image_url'] = $r['image_url'] ?? null;
    $c['region_label'] = $r['name'] ?? null;
    $c['slug'] = eventSlugBase((string) $c['title'], $c['start_datetime']);
    return $c;
}

/** Minden, ami jóváhagyásra vár: gyűjtött jelöltek + beküldött/piszkozat események, dátum szerint. */
function fetchTodoItems(PDO $pdo): array
{
    $regions = [];
    foreach ($pdo->query('SELECT id, name, slug, image_url FROM wine_regions') as $r) {
        $regions[(int) $r['id']] = $r;
    }
    $regionIds = []; // név → id, hogy ne kérdezzük le jelöltenként
    $items = [];
    foreach ($pdo->query("SELECT * FROM event_candidates WHERE status = 'new' AND " . ADMIN_NOT_PAST)->fetchAll() as $c) {
        $name = (string) $c['region_name'];
        if (!array_key_exists($name, $regionIds)) {
            $regionIds[$name] = regionIdByName($pdo, $name);
        }
        $items[] = decorateCandidate($c, $regions, $regionIds[$name]) + ['kind' => 'candidate'];
    }
    foreach ($pdo->query(adminEventSelect() . " WHERE e.status = 'draft' AND " . ADMIN_NOT_PAST)->fetchAll() as $e) {
        $items[] = $e + ['kind' => 'event', 'region_label' => $e['region_name']];
    }
    // A látogatók által beküldött események előre kerülnek: ezeket mielőbb el kell bírálni.
    usort($items, static function (array $a, array $b): int {
        return [isSubmittedItem($a) ? 0 : 1, $a['start_datetime'] ?? '9999', $a['title']]
           <=> [isSubmittedItem($b) ? 0 : 1, $b['start_datetime'] ?? '9999', $b['title']];
    });
    return $items;
}

/** Látogató küldte be az űrlapon (esemeny-bekuldes.php)? A beküldő e-mailje kötelező mező. */
function isSubmittedItem(array $it): bool
{
    return ($it['kind'] ?? '') === 'event' && trim((string) ($it['submitter_email'] ?? '')) !== '';
}

/** Mi hiányzik az eseményből? Rövid feliratok. */
function eventGaps(array $e): array
{
    $gaps = [];
    if (empty($e['start_datetime'])) {
        $gaps[] = 'nincs dátum';
    } elseif (substr((string) $e['start_datetime'], 11, 5) === '00:00') {
        $gaps[] = 'nincs kezdési időpont';
    }
    if (empty($e['city'])) {
        $gaps[] = 'nincs település';
    }
    if (empty($e['latitude']) || empty($e['longitude'])) {
        $gaps[] = 'nincs koordináta (a térképen nem látszik)';
    }
    if (trim(strip_tags((string) $e['description'])) === '') {
        $gaps[] = 'nincs részletes leírás';
    }
    if (empty($e['categories'])) {
        $gaps[] = 'nincs kategória';
    }
    return $gaps;
}

/** Az összehasonlítás alapja: a fent lévő és a várakozó, le nem zajlott tételek. */
function similarityPool(PDO $pdo, array $todo): array
{
    $pool = [];
    $rows = $pdo->query(
        "SELECT id, title, city, start_datetime FROM events WHERE status = 'published' AND " . ADMIN_NOT_PAST
    )->fetchAll();
    foreach ($rows as $r) {
        $pool[] = $r + ['kind' => 'event', 'where' => 'már fent van'];
    }
    foreach ($todo as $t) {
        $pool[] = ['id' => $t['id'], 'title' => $t['title'], 'city' => $t['city'],
                   'start_datetime' => $t['start_datetime'], 'kind' => $t['kind'], 'where' => 'szintén itt vár'];
    }
    foreach ($pool as &$p) {
        $p['core'] = titleCore((string) $p['title']);
        $p['fcity'] = foldText((string) $p['city']);
        $p['ts'] = $p['start_datetime'] ? strtotime(substr((string) $p['start_datetime'], 0, 10)) : null;
    }
    return $pool;
}

/** Hasonló tételek: nagyon hasonló cím ±60 napon belül, vagy azonos város ±1 napon belül. */
function similarItems(array $item, array $pool): array
{
    if (empty($item['start_datetime'])) {
        return [];
    }
    $core = titleCore((string) $item['title']);
    $city = foldText((string) $item['city']);
    $ts = strtotime(substr((string) $item['start_datetime'], 0, 10));
    $out = [];
    foreach ($pool as $p) {
        if (($p['kind'] === $item['kind'] && (int) $p['id'] === (int) $item['id']) || $p['ts'] === null) {
            continue;
        }
        $days = abs($p['ts'] - $ts) / 86400;
        similar_text($core, $p['core'], $pct);
        if (($days <= 60.5 && $pct >= 80) || ($days <= 1.1 && $city !== '' && $p['fcity'] === $city)) {
            $out[] = $p;
        }
    }
    return array_slice($out, 0, 3);
}

/** A gyűjtések legutóbbi futása forrásonként. */
function lastCollectRuns(PDO $pdo): array
{
    $out = [];
    foreach (['jelolt-import-facebook.json' => 'Facebook-gyűjtés', 'jelolt-import.json' => 'Honlapok gyűjtése'] as $file => $label) {
        $st = $pdo->prepare('SELECT * FROM collect_runs WHERE file = ? ORDER BY run_at DESC, id DESC LIMIT 1');
        $st->execute([$file]);
        $out[$label] = $st->fetch() ?: null;
    }
    return $out;
}

/** „ma", „tegnap", „5 napja". */
function daysAgoLabel(string $dt): string
{
    $d = (int) (new DateTimeImmutable('today'))->diff(new DateTimeImmutable(substr($dt, 0, 10)))->format('%a');
    return $d === 0 ? 'ma' : ($d === 1 ? 'tegnap' : $d . ' napja');
}

/** Dátum az admin-listákhoz: a kezdési idővel, ha ismert. */
function adminDate(?string $start, ?string $end): string
{
    if (empty($start)) {
        return 'Nincs dátum';
    }
    $t = substr($start, 11, 5);
    return formatDateRange($start, $end) . ($t !== '00:00' ? ' ' . $t : '');
}

/** Biztonságos, helyi visszatérési cím (nyílt átirányítás ellen). */
function adminBack($v): string
{
    return is_string($v) && preg_match('#^(index|esemenyek)\.php(\?[A-Za-z0-9_=&%.+~-]*)?$#', $v) ? $v : 'index.php';
}
