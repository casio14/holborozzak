<?php
declare(strict_types=1);

// Teendők — az admin nyitóoldala: minden, ami jóváhagyásra vár (gyűjtött jelöltek és
// beküldött/piszkozat események) egy listában, a leghamarabb kezdődővel elöl.

require __DIR__ . '/auth.php';
require __DIR__ . '/../lib/admin_ui.php';
require __DIR__ . '/../lib/ai.php';
require_admin();

$csrf = admin_csrf_token();

// --- Eszközök: URL-import és ismétlődés-szűrés (PRG) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    try {
        if (!admin_csrf_check($_POST['csrf'] ?? null)) {
            throw new RuntimeException('Lejárt munkamenet. Próbáld újra.');
        }
        $pdo = db();
        ensureCandidateSchema($pdo);

        if ($action === 'import') {
            $url = trim((string) ($_POST['url'] ?? ''));
            $c = candidateFromRaw(['source_url' => $url] + aiExtractEvent(fetchUrlText($url), $url));
            $dedup = candidateDedupKey($c['title'], $c['start_datetime'], $c['city']);
            if ($c['title'] === '') {
                throw new RuntimeException('Az AI nem talált a szövegben konkrét borrendezvényt.');
            }
            if ($c['start_datetime'] !== null && ($c['end_datetime'] ?? $c['start_datetime']) < date('Y-m-d 00:00:00')) {
                throw new RuntimeException('Ez az esemény már lezajlott, nem vettük fel: „' . $c['title'] . '”.');
            }
            if (candidateDuplicate($pdo, $dedup) || eventDuplicate($pdo, $c['title'], $c['start_datetime'], $c['city'])) {
                throw new RuntimeException('Ez az esemény már szerepel, nem vettük fel újra.');
            }
            $row = $c + ['dedup_key' => $dedup, 'status' => 'new'];
            $pdo->prepare(
                'INSERT INTO event_candidates (' . implode(', ', array_keys($row)) . ')
                 VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')'
            )->execute(array_values($row));
            adminFlash('Új jelölt felvéve: „' . $c['title'] . '”.');
        } elseif ($action === 'dedup') {
            // Azonos cím+nap+város: a legteljesebb jelölt marad; ami már esemény, az is ismétlődés.
            // Nem törlünk: status='duplicate'.
            $groups = [];
            foreach ($pdo->query("SELECT * FROM event_candidates WHERE status = 'new' ORDER BY id")->fetchAll() as $c) {
                $groups[candidateDedupKey((string) $c['title'], $c['start_datetime'], $c['city'])][] = $c;
            }
            $dup = [];
            foreach ($groups as $g) {
                usort($g, static function (array $a, array $b): int {
                    return [count(array_filter($b)), (int) $a['id']] <=> [count(array_filter($a)), (int) $b['id']];
                });
                if (!eventDuplicate($pdo, (string) $g[0]['title'], $g[0]['start_datetime'], $g[0]['city'])) {
                    array_shift($g);
                }
                $dup = array_merge($dup, $g);
            }
            $st = $pdo->prepare("UPDATE event_candidates SET status = 'duplicate' WHERE id = ? AND status = 'new'");
            foreach ($dup as $c) {
                $st->execute([(int) $c['id']]);
            }
            adminFlash($dup
                ? count($dup) . ' ismétlődés kiszűrve: ' . implode(', ', array_map(static function (array $c): string {
                    return '„' . $c['title'] . '”';
                }, $dup)) . '.'
                : 'Nem találtam ismétlődést a jelöltek között.');
        }
    } catch (Throwable $e) {
        error_log('admin/index.php hiba: ' . $e->getMessage());
        adminFlash($e instanceof PDOException ? 'Adatbázis-hiba, próbáld újra.' : $e->getMessage(), false);
    }
    header('Location: index.php');
    exit;
}

$items = $pool = $runs = $catNames = [];
$stats = ['upcoming' => 0, 'incomplete' => 0, 'views' => 0, 'clicks' => 0];
$importMsg = $dbErr = '';
try {
    $pdo = db();
    ensureCandidateSchema($pdo);
    // Ugyanezt a deploy végén a CI is lefuttatja (auto-import.php); itt tartalék.
    try {
        $imp = runAutoImport($pdo, __DIR__, 10);
        if ($imp['added'] > 0) {
            $importMsg = $imp['added'] . ' új tétel érkezett a gyűjtőtől, ebből '
                . count($imp['published']) . ' magától kikerült az oldalra.';
        }
    } catch (Throwable $e) {
        error_log('admin/index.php import hiba: ' . $e->getMessage());
    }

    $items = fetchTodoItems($pdo);
    $pool = similarityPool($pdo, $items);
    $runs = lastCollectRuns($pdo);
    $catNames = $pdo->query('SELECT slug, name FROM categories')->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($pdo->query(adminEventSelect() . " WHERE e.status = 'published' AND " . ADMIN_NOT_PAST)->fetchAll() as $e) {
        $stats['upcoming']++;
        $stats['incomplete'] += eventGaps($e) ? 1 : 0;
    }
    foreach ($pdo->query('SELECT type, COUNT(*) AS c FROM event_interactions
                           WHERE created_at >= NOW() - INTERVAL 7 DAY GROUP BY type') as $r) {
        $stats[$r['type'] === 'view' ? 'views' : 'clicks'] += (int) $r['c'];
    }
} catch (Throwable $e) {
    error_log('admin/index.php DB hiba: ' . $e->getMessage());
    $dbErr = 'Az adatok betöltése nem sikerült. Próbáld újra.';
}
$ADMIN_TODO = count($items);
$aiOn = (aiConfig()['api_key'] ?? '') !== '';
$cssVer = @filemtime(__DIR__ . '/../assets/style.css') ?: time();
?>
<!DOCTYPE html>
<html lang="hu">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <title>Teendők — admin</title>
  <link rel="stylesheet" href="../assets/style.css?v=<?= $cssVer ?>">
</head>
<body class="admin-body">
  <?php require __DIR__ . '/partials/nav.php'; ?>

  <main class="admin-main">
    <div class="admin-head">
      <h1>Teendők</h1>
      <a class="btn btn--primary" href="edit.php">+ Új esemény</a>
    </div>

    <?= renderAdminFlash($csrf, 'index.php') ?>
    <?php if ($importMsg !== ''): ?><div class="admin-msg"><?= h($importMsg) ?></div><?php endif; ?>
    <?php if ($dbErr !== ''): ?><div class="admin-error"><?= h($dbErr) ?></div><?php endif; ?>

    <section class="admin-stats" aria-label="Áttekintés">
      <?php foreach ($runs as $label => $run): ?>
        <?php $old = $run && strtotime($run['run_at']) < strtotime('-8 days'); ?>
        <div class="admin-stat<?= $run && ($old || $run['errors']) ? ' admin-stat--warn' : '' ?>">
          <span class="admin-stat__label"><?= h($label) ?></span>
          <?php if ($run): ?>
            <span class="admin-stat__num"><?= h(daysAgoLabel($run['run_at'])) ?></span>
            <span class="admin-stat__sub"><?= (int) $run['found'] ?> találat, ebből <?= (int) $run['added'] ?> új</span>
            <?php if ($run['errors']): ?><span class="admin-stat__warn">Hiba: <?= h($run['errors']) ?></span>
            <?php elseif ($old): ?><span class="admin-stat__warn">Több mint egy hete nem futott</span><?php endif; ?>
          <?php else: ?>
            <span class="admin-stat__num">—</span><span class="admin-stat__sub">Még nincs naplózott futás</span>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
      <a class="admin-stat" href="esemenyek.php<?= $stats['incomplete'] ? '?nezet=hianyos' : '' ?>">
        <span class="admin-stat__label">Fent lévő események</span>
        <span class="admin-stat__num"><?= $stats['upcoming'] ?></span>
        <span class="admin-stat__sub"><?= $stats['incomplete'] ? $stats['incomplete'] . ' hiányos' : 'Egyik sem hiányos' ?></span>
      </a>
      <a class="admin-stat" href="statisztika.php">
        <span class="admin-stat__label">Az elmúlt 7 napban</span>
        <span class="admin-stat__num"><?= $stats['views'] ?></span>
        <span class="admin-stat__sub">megtekintés, <?= $stats['clicks'] ?> továbbkattintás</span>
      </a>
    </section>

    <?php if (!$items && $dbErr === ''): ?>
      <div class="admin-empty">Nincs teendő, mindent átnéztél.</div>
    <?php endif; ?>

    <?php $submittedCount = count(array_filter($items, 'isSubmittedItem')); ?>
    <?php if ($submittedCount): ?>
      <div class="admin-msg admin-msg--submitted"><strong><?= $submittedCount ?> beküldött esemény</strong> vár elbírálásra: ezek állnak a lista elején.</div>
    <?php endif; ?>

    <div class="todo-list">
      <?php foreach ($items as $it):
          $id = (int) $it['id'];
          $isCand = $it['kind'] === 'candidate';
          $isSubmitted = isSubmittedItem($it);
          $gaps = eventGaps($it);
          $similar = similarItems($it, $pool);
          $days = $it['start_datetime'] ? (int) round((strtotime(substr($it['start_datetime'], 0, 10)) - strtotime('today')) / 86400) : null;
          $place = implode(', ', array_unique(array_filter([$it['venue_name'], $it['city']])));
          $source = $isCand ? cleanUrl($it['source_url']) : null;
          $host = $source ? preg_replace('/^www\./', '', (string) parse_url($source, PHP_URL_HOST)) : '';
          $cats = array_intersect_key($catNames, array_flip(explode(',', (string) ($it['categories'] ?? ''))));
          $editUrl = ($isCand ? 'edit.php?jelolt=' : 'edit.php?id=') . $id;
          $previewUrl = ($isCand ? 'jelolt-preview.php?id=' : 'esemeny-preview.php?id=') . $id;
      ?>
        <article class="todo<?= $isSubmitted ? ' todo--submitted' : '' ?>">
          <a class="todo__img" href="<?= h($previewUrl) ?>" target="_blank" rel="noopener" tabindex="-1" aria-hidden="true">
            <img src="<?= h(adminImg(eventImage($it))) ?>" alt="" loading="lazy">
          </a>
          <div class="todo__body">
            <?php if ($isSubmitted): ?>
              <p class="todo__flag">Beküldött esemény<?php if (!empty($it['created_at'])): ?> · <?= h(daysAgoLabel($it['created_at'])) ?> érkezett<?php endif; ?></p>
            <?php endif; ?>
            <div class="todo__when">
              <?= h(adminDate($it['start_datetime'], $it['end_datetime'])) ?>
              <?php if ($days !== null && $days <= 14): ?><span class="admin-pill admin-pill--soon"><?= $days <= 0 ? 'ma vagy most zajlik' : ($days === 1 ? 'holnap' : $days . ' nap múlva') ?></span><?php endif; ?>
            </div>
            <h2 class="todo__title"><?= h($it['title']) ?></h2>
            <p class="todo__place">
              <?= h($place !== '' ? $place : 'Nincs helyszín') ?><?php if ($it['region_label']): ?> · <?= h($it['region_label']) ?> borvidék<?php endif; ?>
              <?php if ($cats): ?> · <?= h(implode(', ', $cats)) ?><?php endif; ?>
            </p>
            <?php if (!empty($it['short_description'])): ?><p class="todo__desc"><?= h($it['short_description']) ?></p><?php endif; ?>
            <?php if ($similar): ?>
              <div class="todo__dup"><strong>Lehet, hogy ismétlődés:</strong>
                <?php foreach ($similar as $s): ?>
                  <br>„<?= h($s['title']) ?>” (<?= h(adminDate($s['start_datetime'], null)) ?><?= $s['city'] ? ', ' . h($s['city']) : '' ?>): <?= h($s['where']) ?>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
            <?php if ($gaps): ?>
              <ul class="todo__gaps" aria-label="Hiányok"><?php foreach ($gaps as $g): ?><li><?= h($g) ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
            <p class="todo__source">
              <?php if ($source): ?>Forrás: <a href="<?= h($source) ?>" target="_blank" rel="noopener noreferrer"><?= h($host) ?> ↗</a>
              <?php elseif (!$isCand && !empty($it['submitter_name'])): ?>Beküldte: <?= h($it['submitter_name']) ?><?php if (!empty($it['submitter_email'])): ?>, <a href="mailto:<?= h($it['submitter_email']) ?>"><?= h($it['submitter_email']) ?></a><?php endif; ?>
              <?php else: ?>Piszkozat<?php endif; ?>
            </p>
          </div>
          <div class="todo__actions">
            <?php if ($it['start_datetime']): ?>
              <?= adminActionButton($isCand ? 'cand_publish' : 'publish', $id, 'index.php', $csrf, 'Közzététel', 'admin-btn admin-btn--go') ?>
            <?php endif; ?>
            <a class="admin-btn" href="<?= h($editUrl) ?>">Javítás</a>
            <a class="admin-btn" href="<?= h($previewUrl) ?>" target="_blank" rel="noopener">Előnézet ↗</a>
            <?= adminActionButton($isCand ? 'cand_reject' : 'cancel', $id, 'index.php', $csrf, 'Elvetés', 'admin-btn admin-btn--danger') ?>
          </div>
        </article>
      <?php endforeach; ?>
    </div>

    <details class="admin-tools">
      <summary>Eszközök</summary>
      <form method="post" action="index.php" class="admin-dedup-form">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="dedup">
        <button class="admin-btn" type="submit">Ismétlődések kiszűrése</button>
        <span class="admin-note">Az azonos című, napú és településű jelöltekből a legteljesebbet tartja meg.</span>
      </form>
      <?php if ($aiOn): ?>
        <form method="post" action="index.php">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
          <input type="hidden" name="action" value="import">
          <label for="url">Esemény beolvasása egy weboldalról</label>
          <div class="admin-import__row">
            <input type="url" id="url" name="url" placeholder="https://…" required>
            <button type="submit" class="btn btn--primary">Beolvasás</button>
          </div>
        </form>
      <?php endif; ?>
    </details>
  </main>
</body>
</html>
