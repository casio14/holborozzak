<?php
declare(strict_types=1);

// Eseménylista: nézetek (fent lévő / hiányos / lezajlott / piszkozat / elvetett) + kereső.

require __DIR__ . '/auth.php';
require __DIR__ . '/../lib/admin_ui.php';
require_admin();

$PAST = 'COALESCE(e.end_datetime, e.start_datetime) < CURDATE()';
$VIEWS = [
    'jovo'      => ['Fent lévők', "e.status = 'published' AND NOT ({$PAST})", 'ASC'],
    'hianyos'   => ['Hiányosak', "e.status = 'published' AND NOT ({$PAST})", 'ASC'],
    'lezajlott' => ['Lezajlottak', "e.status = 'published' AND {$PAST}", 'DESC'],
    'piszkozat' => ['Piszkozatok', "e.status = 'draft'", 'DESC'],
    'elvetett'  => ['Elvetettek, lemondottak', "e.status = 'cancelled'", 'DESC'],
];
$STATUS = ['draft' => 'Piszkozat', 'published' => 'Fent van', 'cancelled' => 'Elvetett / lemondott'];
const LIST_LIMIT = 200;

$view = (string) ($_GET['nezet'] ?? 'jovo');
if (!isset($VIEWS[$view])) {
    $view = 'jovo';
}
$q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
$back = 'esemenyek.php?' . http_build_query($q !== '' ? ['q' => $q] : ['nezet' => $view]);
$csrf = admin_csrf_token();

$rows = [];
$counts = array_fill_keys(array_keys($VIEWS), 0);
$dbErr = false;
try {
    $pdo = db();
    foreach ($VIEWS as $k => $v) {
        if ($k !== 'hianyos') {
            $counts[$k] = (int) $pdo->query("SELECT COUNT(*) FROM events e WHERE {$v[1]}")->fetchColumn();
        }
    }
    $live = $pdo->query(adminEventSelect() . " WHERE {$VIEWS['hianyos'][1]} ORDER BY e.start_datetime")->fetchAll();
    $incomplete = array_values(array_filter($live, static function (array $e): bool {
        return (bool) eventGaps($e);
    }));
    $counts['hianyos'] = count($incomplete);

    if ($q !== '') {
        // Minden állapotban keres
        $like = '%' . addcslashes($q, '\\%_') . '%';
        $st = $pdo->prepare(adminEventSelect() . ' WHERE e.title LIKE ? OR e.city LIKE ? OR e.venue_name LIKE ?
            ORDER BY e.start_datetime DESC LIMIT ' . LIST_LIMIT);
        $st->execute([$like, $like, $like]);
        $rows = $st->fetchAll();
    } elseif ($view === 'hianyos') {
        $rows = $incomplete;
    } else {
        [, $where, $dir] = $VIEWS[$view];
        $rows = $pdo->query(adminEventSelect() . " WHERE {$where} ORDER BY e.start_datetime {$dir} LIMIT " . LIST_LIMIT)->fetchAll();
    }
} catch (Throwable $e) {
    error_log('admin/esemenyek.php DB hiba: ' . $e->getMessage());
    $dbErr = true;
}
$today = date('Y-m-d 00:00:00');
$cssVer = @filemtime(__DIR__ . '/../assets/style.css') ?: time();
?>
<!DOCTYPE html>
<html lang="hu">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <title>Események — admin</title>
  <link rel="stylesheet" href="../assets/style.css?v=<?= $cssVer ?>">
</head>
<body class="admin-body">
  <?php require __DIR__ . '/partials/nav.php'; ?>

  <main class="admin-main">
    <div class="admin-head">
      <h1>Események</h1>
      <a class="btn btn--primary" href="edit.php">+ Új esemény</a>
    </div>

    <?= renderAdminFlash($csrf, $back) ?>
    <?php if ($dbErr): ?><div class="admin-error">Az adatok betöltése nem sikerült. Próbáld újra.</div><?php endif; ?>

    <form class="admin-search" method="get" action="esemenyek.php" role="search">
      <input type="search" name="q" value="<?= h($q) ?>" placeholder="Keresés cím, település vagy helyszín szerint" aria-label="Keresés az események között">
      <button class="admin-btn" type="submit">Keresés</button>
      <?php if ($q !== ''): ?><a class="admin-btn" href="esemenyek.php">Törlés</a><?php endif; ?>
    </form>

    <nav class="admin-tabs" aria-label="Nézetek">
      <?php foreach ($VIEWS as $key => $v): $on = $q === '' && $view === $key; ?>
        <a class="admin-tab<?= $on ? ' is-active' : '' ?>"<?= $on ? ' aria-current="page"' : '' ?> href="esemenyek.php?nezet=<?= h($key) ?>"><?= h($v[0]) ?> (<?= $counts[$key] ?>)</a>
      <?php endforeach; ?>
    </nav>

    <?php if (!$rows && !$dbErr): ?>
      <div class="admin-empty"><?= $q !== '' ? 'Nincs találat erre: „' . h($q) . '”.' : 'Ebben a nézetben nincs esemény.' ?></div>
    <?php elseif ($rows): ?>
      <table class="admin-table admin-table--cards">
        <thead><tr><th>Esemény</th><th>Időpont</th><th>Műveletek</th></tr></thead>
        <tbody>
          <?php foreach ($rows as $r):
              $id = (int) $r['id'];
              $past = ($r['end_datetime'] ?? $r['start_datetime']) < $today;
              $gaps = $past || $r['status'] === 'cancelled' ? [] : eventGaps($r);
          ?>
            <tr>
              <td>
                <?php if ((int) $r['is_featured'] === 1): ?><span class="admin-star" title="Kiemelt">★</span> <?php endif; ?>
                <strong><a class="admin-title" href="edit.php?id=<?= $id ?>"><?= h($r['title']) ?></a></strong>
                <?php if ($q !== ''): ?><span class="admin-pill admin-pill--draft"><?= h($past && $r['status'] === 'published' ? 'Lezajlott' : $STATUS[$r['status']]) ?></span><?php endif; ?>
                <br><span class="admin-sub"><?= h(implode(', ', array_filter([$r['venue_name'], $r['city']])) ?: 'Nincs helyszín') ?></span>
                <?php if ($gaps): ?><ul class="todo__gaps"><?php foreach ($gaps as $g): ?><li><?= h($g) ?></li><?php endforeach; ?></ul><?php endif; ?>
              </td>
              <td><?= h(adminDate($r['start_datetime'], $r['end_datetime'])) ?></td>
              <td class="admin-actions-cell">
                <a class="admin-btn" href="edit.php?id=<?= $id ?>">Szerkesztés</a>
                <?php if ($r['status'] === 'published'): ?>
                  <a class="admin-btn" href="../esemeny/<?= h($r['slug']) ?>" target="_blank" rel="noopener">Megnézem ↗</a>
                  <?php if ($past): ?>
                    <a class="admin-btn" href="edit.php?masolat=<?= $id ?>">Másolás jövő évre</a>
                  <?php else: ?>
                    <?= adminActionButton('feature', $id, $back, $csrf, (int) $r['is_featured'] === 1 ? 'Kiemelés le' : 'Kiemelés') ?>
                    <?= adminActionButton('draft', $id, $back, $csrf, 'Levétel') ?>
                    <?= adminActionButton('cancel_pub', $id, $back, $csrf, 'Lemondták', 'admin-btn admin-btn--danger') ?>
                  <?php endif; ?>
                <?php elseif ($r['status'] === 'draft'): ?>
                  <?= adminActionButton('publish', $id, $back, $csrf, 'Közzététel', 'admin-btn admin-btn--go') ?>
                  <?= adminActionButton('cancel', $id, $back, $csrf, 'Elvetés', 'admin-btn admin-btn--danger') ?>
                <?php else: ?>
                  <?= adminActionButton('draft', $id, $back, $csrf, 'Visszaállítás') ?>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php if (count($rows) === LIST_LIMIT): ?><p class="admin-note">Csak az első <?= LIST_LIMIT ?> esemény látszik. A többit a keresővel találod meg.</p><?php endif; ?>
    <?php endif; ?>
  </main>
</body>
</html>
