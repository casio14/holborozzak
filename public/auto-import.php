<?php
declare(strict_types=1);

// holborozzak.hu — automatikus esemény-import (a deploy.yml hívja minden deploy végén).
// Token: a CI deployonként új véletlen értéket generál, a szerverre csak a SHA-256
// lenyomata kerül (import-token.sha256) — így nem kell GitHub secret, és a config.php
// gyorsítótárazása sem zavar be. A Rackhost proxy az egyéni fejléceket eldobja, ezért
// a token a POST-törzsben jön.

require __DIR__ . '/db.php';
require __DIR__ . '/lib/auto_import.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');

$expected = trim((string) @file_get_contents(__DIR__ . '/import-token.sha256'));
$given = $_POST['token'] ?? '';
if (strlen($expected) !== 64 || !is_string($given) || !hash_equals($expected, hash('sha256', $given))) {
    http_response_code(403);
    echo json_encode(['error' => 'forbidden']);
    exit;
}

try {
    @set_time_limit(90);
    $res = runAutoImport(db(), __DIR__ . '/admin');
    if ($res['errors']) {
        http_response_code(500);
    }
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    error_log('auto-import.php hiba: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'internal']);
}
