<?php
declare(strict_types=1);

/**
 * MG-01 老板提醒 (docs/任务卡-老板提醒.md): raise / close the boss-only todos.
 * A step of tools/nightly.php; rules only, no AI.
 *
 *   php tools/boss_alerts.php                      # as of today (WIB)
 *   php tools/boss_alerts.php --date=2026-12-01    # as of another day
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run from the command line.\n");
}

$config = require __DIR__ . '/../config.php';
require __DIR__ . '/../app/i18n.php';
require __DIR__ . '/../app/helpers.php';
require __DIR__ . '/../app/domain.php';
require __DIR__ . '/../app/Database.php';
require __DIR__ . '/../app/Hr.php';
require __DIR__ . '/../app/HrContract.php';
require __DIR__ . '/../app/BossAlerts.php';
$GLOBALS['config'] = $config;

$opts = getopt('', ['date:']);
$today = (string) ($opts['date'] ?? (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $today)) {
    fwrite(STDERR, "--date must be YYYY-MM-DD\n");
    exit(64);
}
$pdo = Database::connect($config['db_path']);
Database::migrate($pdo);
$GLOBALS['pdo'] = $pdo;

$r = BossAlerts::sync($pdo, $config, $today);
$parts = [];
foreach ($r['by_type'] as $type => $n) {
    $parts[] = "{$type} {$n}";
}
echo "Boss alerts {$today}: hits " . implode(', ', $parts) . "; created {$r['created']}, closed {$r['closed']}\n";
