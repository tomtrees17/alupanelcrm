<?php
declare(strict_types=1);

/**
 * SW-01: self-claimed prospects with no visit by the claimer for desk.claim_days
 * go back to the pool (docs/任务卡-销售工作台.md §三). Manager assignments stay.
 * A step of tools/nightly.php; each release is audited (visits / release).
 *
 *   php tools/desk_release.php                      # as of today (WIB)
 *   php tools/desk_release.php --date=2026-12-01    # as of another day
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
require __DIR__ . '/../app/Visits.php';
require __DIR__ . '/../app/Desk.php';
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

$ids = Desk::auto_release($pdo, $config, $today);
echo 'Desk: ' . count($ids) . ' self-claimed prospect(s) back to the pool' . ($ids ? ' (#' . implode(', #', $ids) . ')' : '') . "\n";
