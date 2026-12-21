<?php
declare(strict_types=1);

// Admin módosító műveletek: esemény státusza/kiemelése, jelölt közzététele/elvetése.
// POST + CSRF, PRG; az eredmény egyszeri üzenetként jelenik meg, ahol lehet, visszavonással.

require __DIR__ . '/auth.php';
require __DIR__ . '/../lib/admin_ui.php';
require_admin();

$back = adminBack($_POST['back'] ?? null);

/** Vissza a kiinduló oldalra. */
function done(string $back): void
{
    header('Location: ' . $back);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !admin_csrf_check($_POST['csrf'] ?? null)) {
    adminFlash('A művelet nem sikerült (lejárt munkamenet). Próbáld újra.', false);
    done($back);
}

$id     = (int) ($_POST['id'] ?? 0);
$action = (string) ($_POST['action'] ?? '');

// Esemény-művelet → [SQL, üzenet, visszavonó művelet]
$eventActions = [
    'publish'    => ["UPDATE events SET status = 'published' WHERE id = ?", 'Közzétéve', 'draft'],
    'cancel'     => ["UPDATE events SET status = 'cancelled' WHERE id = ?", 'Elvetve', 'draft'],
    'cancel_pub' => ["UPDATE events SET status = 'cancelled' WHERE id = ?", 'Lemondottra állítva', 'publish'],
    'draft'      => ["UPDATE events SET status = 'draft' WHERE id = ?", 'Visszakerült a teendők közé', null],
    'feature'    => ['UPDATE events SET is_featured = 1 - is_featured WHERE id = ?', 'Kiemelés átállítva', 'feature'],
];

try {
    $pdo = db();
    if (isset($eventActions[$action])) {
        $st = $pdo->prepare('SELECT title, slug FROM events WHERE id = ?');
        $st->execute([$id]);
        $ev = $st->fetch();
        if (!$ev) {
            adminFlash('Az esemény nem található.', false);
            done($back);
        }
        [$sql, $label, $undo] = $eventActions[$action];
        $pdo->prepare($sql)->execute([$id]);
        adminFlash(
            $label . ': „' . $ev['title'] . '”.', true,
            $undo !== null ? ['action' => $undo, 'id' => $id] : null,
            $action === 'publish' ? ['../esemeny/' . $ev['slug'], 'Megnézem ↗'] : null
        );
        done($back);
    }

    if ($action === 'cand_publish') {
        ensureCandidateSchema($pdo);
        $pdo->beginTransaction();
        // A státuszváltás a zár: dupla kattintásból nem lesz két esemény
        $upd = $pdo->prepare("UPDATE event_candidates SET status = 'approved' WHERE id = ? AND status = 'new' AND start_datetime IS NOT NULL");
        $upd->execute([$id]);
        if ($upd->rowCount() !== 1) {
            $pdo->rollBack();
            adminFlash('A jelölt már nem vár jóváhagyásra, vagy nincs dátuma.', false);
            done($back);
        }
        $st = $pdo->prepare('SELECT * FROM event_candidates WHERE id = ?');
        $st->execute([$id]);
        $c = $st->fetch();
        $eventId = createEventFromCandidate($pdo, $c, 'published');
        $pdo->commit();
        $st = $pdo->prepare('SELECT slug FROM events WHERE id = ?');
        $st->execute([$eventId]);
        adminFlash('Közzétéve: „' . $c['title'] . '”.', true, ['action' => 'draft', 'id' => $eventId],
            ['../esemeny/' . $st->fetchColumn(), 'Megnézem ↗']);
        done($back);
    }

    if ($action === 'cand_reject' || $action === 'cand_restore') {
        [$from, $to] = $action === 'cand_reject' ? ['new', 'rejected'] : ['rejected', 'new'];
        $st = $pdo->prepare('UPDATE event_candidates SET status = ? WHERE id = ? AND status = ?');
        $st->execute([$to, $id, $from]);
        if ($st->rowCount() !== 1) {
            adminFlash('A jelölt állapota közben megváltozott.', false);
        } elseif ($to === 'rejected') {
            adminFlash('Elvetve. A gyűjtő nem hozza vissza.', true, ['action' => 'cand_restore', 'id' => $id]);
        } else {
            adminFlash('A jelölt visszakerült a teendők közé.');
        }
        done($back);
    }

    adminFlash('Ismeretlen művelet.', false);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('admin/action.php hiba: ' . $e->getMessage());
    adminFlash('A művelet nem sikerült (adatbázis-hiba). Próbáld újra.', false);
}
done($back);
