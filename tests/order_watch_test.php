<?php

// ── OR-01 补充 (owner, 2026-12-18): the sales manager is copied on every step of every order ──
// Submitted, returned, approved, shipped, shipment undone — someone else's order too.
// Only to know: no buttons. The approver is never copied on their own approval.

$harness = __DIR__ . '/support/run_controller.php';
if (!function_exists('exec') || !is_file($harness)) {
    return;
}
$today = date('Y-m-d');
$db = sys_get_temp_dir() . '/watch-' . bin2hex(random_bytes(4)) . '.sqlite';
$p = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$p->exec((string) file_get_contents(__DIR__ . '/../database/schema.sql'));
foreach (default_permissions() as $role => $mods) {
    foreach ($mods as $mod) {
        $p->prepare('INSERT OR IGNORE INTO role_permissions (role, module) VALUES (?,?)')->execute([$role, $mod]);
    }
}
$ins = $p->prepare('INSERT INTO users (id, name, email, password_hash, role, phone) VALUES (?,?,?,?,?,?)');
foreach ([[1, 'Administrator', 'a@t', 'admin'], [2, 'liuxian', 'l@t', 'warehouse'], [3, 'angga', 'g@t', 'sales'], [4, 'nasya', 'n@t', 'sales_assistant'],
          [5, 'Mutiara Farianda', 'm@t', 'finance_manager'], [6, 'tania', 't@t', 'manager'], [7, 'ridwan', 'r@t', 'sales_manager'], [8, 'rian', 'ri@t', 'sales_manager']] as [$id, $n, $m, $r]) {
    $ins->execute([$id, $n, $m, 'x', $r, '62812000000' . $id]);
}
$p->exec("INSERT INTO customers (id, name, owner) VALUES (1, 'Toko Angga', 'angga')");
$p->exec("INSERT INTO products (id, sku, name, spec, stock, reserved, min_stock, price) VALUES (1, 'SJ8001', 'Putih', '3.0*0.04背涂', 100, 0, 0, 200000)");
$p->exec("INSERT INTO orders (id, order_no, co_no, customer_id, customer_name, submitter, created_by, status, payment_term, price_basis, created_at)
          VALUES (1, '7001/AMI-CO/12/26', '7001/AMI-CO/12/26', 1, 'Toko Angga', 'angga', 'nasya', 'draft', 'CBD', 'incl', '{$today} 08:00:00')");
$p->exec("INSERT INTO order_items (order_id, product_id, sku, spec, color, size, qty, price) VALUES (1, 1, 'SJ8001', '3.0*0.04背涂', 'Putih', '1220X2440', 2, 200000)");
$p = null;

$run = function (int $uid, string $action, array $get = [], ?array $post = null) use ($db, $harness): string {
    $args = [PHP_BINARY, $harness, $db, 'orders', $action, json_encode($get ?: new stdClass()), json_encode(['id' => $uid, 'real' => true]), $post === null ? '' : json_encode($post)];
    $out = [];
    exec(implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out);
    return implode("\n", $out);
};
$q = fn() => new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$events = fn(int $uid) => $q()->query("SELECT event FROM notifications WHERE user_id = {$uid} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$status = fn() => (string) $q()->query('SELECT status FROM orders WHERE id = 1')->fetchColumn();
$noButtons = fn(string $h) => !str_contains($h, 'r=orders.approve') && !str_contains($h, 'r=orders.reject') && !str_contains($h, 'r=orders.unship_form');

// Each step: both sales managers get exactly one new message, of the expected kind.
$steps = [];
$step = function (string $label, callable $do, string $expectStatus, string $expectEvent) use (&$steps, $events, $status): void {
    $before = [7 => $events(7), 8 => $events(8)];
    $do();
    $after = [7 => $events(7), 8 => $events(8)];
    $new7 = array_slice($after[7], count($before[7]));
    $new8 = array_slice($after[8], count($before[8]));
    $steps[] = [$label, $status() === $expectStatus && $new7 === [$expectEvent] && $new8 === [$expectEvent], json_encode([$status(), $new7, $new8], JSON_UNESCAPED_UNICODE)];
};

$step('submit (nasya)', fn() => $run(4, 'submit', [], ['id' => 1]), 'pending_mgr', 'order_submitted_cc');
$h1 = $run(7, 'show', ['id' => 1]);
$step('return (tania)', fn() => $run(6, 'reject', [], ['id' => 1, 'note' => 'harga salah']), 'draft', 'order_rejected_cc');
$step('resubmit (nasya)', fn() => $run(4, 'submit', [], ['id' => 1]), 'pending_mgr', 'order_submitted_cc');
$step('approve (tania)', fn() => $run(6, 'approve', [], ['id' => 1, 'note' => '']), 'pending_wh', 'order_approved');
$h2 = $run(7, 'show', ['id' => 1]);
$step('ship (liuxian)', fn() => $run(2, 'approve', [], ['id' => 1, 'note' => '']), 'approved', 'order_shipped_cc');
$h3 = $run(7, 'show', ['id' => 1]);
$step('undo shipment (liuxian)', fn() => $run(2, 'unship', [], ['id' => 1, 'reason' => 'salah hitung']), 'pending_wh', 'order_unfulfilled');

foreach ($steps as [$label, $good, $why]) {
    ok("OR-01 watch: {$label} → each sales manager gets exactly one copy", $good, $why);
}
ok('OR-01 watch: someone else\'s order, six steps, six copies for ridwan', count($events(7)) === 6 && $q()->query('SELECT submitter FROM orders WHERE id = 1')->fetchColumn() === 'angga',
    json_encode($events(7)));
ok('OR-01 watch: the sales manager has no buttons at any step (approval, warehouse, shipped)', $noButtons($h1) && $noButtons($h2) && $noButtons($h3) && str_contains($h3, '7001/AMI-CO/12/26'));
ok('OR-01: the approver is not copied on her own approval; finance is', !in_array('order_approved', $events(6), true) && in_array('order_approved', $events(5), true));
ok('OR-01: the GM is still asked to approve on each submit', count(array_keys($events(6), 'order_pending_mgr', true)) === 2);
ok('OR-01 watch: the salesperson and the assistant get their usual notices, no copy', !array_intersect(['order_submitted_cc', 'order_rejected_cc', 'order_shipped_cc'], [...$events(3), ...$events(4)])
    && in_array('order_rejected', $events(3), true) && in_array('order_shipped', $events(4), true));
ok('OR-01 watch: copies are text, in the reader\'s language, naming order and actor', str_contains((string) $q()->query("SELECT body FROM notifications WHERE user_id = 7 AND event = 'order_rejected_cc'")->fetchColumn(), '7001/AMI-CO/12/26')
    && str_contains((string) $q()->query("SELECT body FROM notifications WHERE user_id = 7 AND event = 'order_shipped_cc'")->fetchColumn(), 'liuxian'));
@unlink($db);
