<?php

// ── WH-01 撤回发货 (docs/任务卡-撤回发货.md §七 验收) ──
// liuxian (warehouse) confirms shipments and undoes them; the admin has no time
// limit; sales, sales assistant and finance have no ship_undo.

$savedAuth = $GLOBALS['auth'] ?? null;
$savedPerms = $GLOBALS['permissions'] ?? [];
$today = date('Y-m-d');

// ── migration: an old database ──
$mig = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
Database::migrate($mig);
foreach (['voided_at', 'voided_by', 'void_reason'] as $c) {
    $mig->exec("ALTER TABLE delivery_orders DROP COLUMN {$c}");
}
$mig->exec("DELETE FROM role_permissions WHERE module = 'ship_undo'");
$mig->exec("DELETE FROM app_meta WHERE k = 'perm_ship_undo_v1'");
Database::migrate($mig);
$cols = array_column($mig->query('PRAGMA table_info(delivery_orders)')->fetchAll(), 'name');
ok('migrate: delivery_orders gains voided_at / voided_by / void_reason; the warehouse gets ship_undo',
    count(array_intersect(['voided_at', 'voided_by', 'void_reason'], $cols)) === 3
    && $mig->query("SELECT role FROM role_permissions WHERE module = 'ship_undo'")->fetchAll(PDO::FETCH_COLUMN) === ['warehouse']);
$mig->exec("DELETE FROM role_permissions WHERE module = 'ship_undo'");   // the admin takes it away
Database::migrate($mig);
ok('…runs once: a later revocation in 权限设置 sticks', (int) $mig->query("SELECT COUNT(*) FROM role_permissions WHERE module = 'ship_undo'")->fetchColumn() === 0);
ok('fresh install: warehouse has ship_undo by default; it is in the 权限设置 matrix', in_array('ship_undo', default_permissions()['warehouse'], true)
    && in_array('ship_undo', permission_keys(), true) && !in_array('ship_undo', default_permissions()['finance_manager'], true));

// ── a company ──
$db = sys_get_temp_dir() . '/unship-' . bin2hex(random_bytes(4)) . '.sqlite';
$p = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$p->exec((string) file_get_contents(__DIR__ . '/../database/schema.sql'));
foreach (default_permissions() as $role => $mods) {
    foreach ($mods as $mod) {
        $p->prepare('INSERT OR IGNORE INTO role_permissions (role, module) VALUES (?,?)')->execute([$role, $mod]);
    }
}
$ins = $p->prepare('INSERT INTO users (id, name, email, password_hash, role) VALUES (?,?,?,?,?)');
foreach ([[1, 'Administrator', 'a@t', 'admin'], [2, 'liuxian', 'l@t', 'warehouse'], [3, 'rian', 'r@t', 'sales'], [4, 'nasya', 'n@t', 'sales_assistant'],
          [5, 'Mutiara Farianda', 'm@t', 'finance_manager'], [6, 'tania', 't@t', 'manager']] as [$id, $n, $m, $r]) {
    $ins->execute([$id, $n, $m, 'x', $r]);
}
$p->exec("INSERT INTO customers (id, name, owner, tax_npwp) VALUES (1, 'Toko Satu', 'rian', NULL), (2, 'PT Pajak', 'rian', '0123456789012345')");
$p->exec("INSERT INTO products (id, sku, name, spec, stock, reserved, min_stock, price) VALUES (1, 'SJ8001', 'Putih', '3.0*0.04背涂', 100, 0, 0, 200000), (2, 'SJ8010', 'Kuning', '3.0*0.06背涂', 50, 0, 0, 200000)");
$o = $p->prepare("INSERT INTO orders (id, order_no, co_no, customer_id, customer_name, submitter, status, payment_term, price_basis, created_at, mgr_date, mgr_approver)
                  VALUES (?,?,?,?,?, 'rian', 'pending_wh', 'CBD', 'incl', ?, ?, 'ridwan')");
$it = $p->prepare('INSERT INTO order_items (order_id, product_id, sku, spec, color, size, qty, price) VALUES (?,?,?,?,?,?,?,?)');
foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $n) {
    $o->execute([$n, sprintf('%04d/AMI-CO/12/26', 5000 + $n), sprintf('%04d/AMI-CO/12/26', 5000 + $n), $n === 6 ? 2 : 1, $n === 6 ? 'PT Pajak' : 'Toko Satu', $today . ' 08:00:00', $today]);
    $it->execute([$n, 1, 'SJ8001', '3.0*0.04背涂', 'Putih', '1220X2440', $n === 1 ? 10 : 1, 200000]);
    if ($n === 1) {
        $it->execute([1, 2, 'SJ8010', '3.0*0.06背涂', 'Kuning', '1220X2440', 5, 200000]);
        $it->execute([1, null, 'ZZZ9', '9.9*9.9', 'Tidak ada', '1220X2440', 3, 100000]);   // not in the catalogue: never deducted
    }
}
recompute_reservations($p);
$p = null;

$harness = __DIR__ . '/support/run_controller.php';
if (!function_exists('exec') || !is_file($harness)) {
    return;
}
$run = function (int $uid, string $ctl, string $action, array $get = [], ?array $post = null) use ($db, $harness): array {
    $args = [PHP_BINARY, $harness, $db, $ctl, $action, json_encode($get ?: new stdClass()), json_encode(['id' => $uid, 'real' => true]), $post === null ? '' : json_encode($post)];
    $out = [];
    exec(implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out);
    $html = implode("\n", $out);
    preg_match('/<!--FLASH:(.*?)-->/s', $html, $fm);
    return [$html, json_decode($fm[1] ?? '[]', true) ?: []];
};
$q = fn() => new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$stock = fn(int $id) => (int) $q()->query("SELECT stock FROM products WHERE id = {$id}")->fetchColumn();
$order = fn(int $id) => $q()->query("SELECT * FROM orders WHERE id = {$id}")->fetch();
$zh = fn(string $k) => I18N['zh'][$k];
$ship = fn(int $id) => $run(2, 'orders', 'approve', [], ['id' => $id, 'note' => '']);

// ── ship, then undo ──
$ship(1);
$o1 = $order(1);
$do1 = (string) $o1['do_number'];
$inv1 = (string) $o1['invoice_number'];
ok('warehouse confirms: stock deducted, DO and invoice made', $o1['status'] === 'approved' && $stock(1) === 90 && $stock(2) === 45 && $do1 !== '' && $inv1 !== '');
$P = $q();
$P->exec("INSERT OR IGNORE INTO role_permissions (role, module) SELECT 'x', 'x' WHERE 0");
$perms = [];
foreach ($P->query('SELECT role, module FROM role_permissions') as $r) {
    $perms[$r['role']][] = $r['module'];
}
$GLOBALS['permissions'] = $perms;
$salesBefore = 0.0;
foreach (Dashboard::ranking($P, substr($today, 0, 8) . '01', $today, $today, true) as $r) {
    $salesBefore += $r['name'] === 'rian' ? (float) $r['sales'] : 0.0;
}
$recvBefore = DeskSales::receivables($P, ['rian'], $today)['top']['owed'];

[$show] = $run(2, 'orders', 'show', ['id' => 1]);
ok('the warehouse sees 撤回发货 on the shipped order', str_contains($show, 'r=orders.unship_form') && str_contains($show, $zh('unship_btn')));
[$form] = $run(2, 'orders', 'unship_form', [], ['id' => 1]);
ok('confirm page: stock lines to add back (the unmatched line says it is skipped), the DO and invoice to void, reason required',
    str_contains($form, '+10') && str_contains($form, '+5') && str_contains($form, $zh('unship_will_stock_skip')) && str_contains($form, $do1) && str_contains($form, $inv1)
    && str_contains($form, 'name="reason" required') && !str_contains($form, 'PHP:'));
[, $fl] = $run(2, 'orders', 'unship', [], ['id' => 1, 'reason' => '  ']);
ok('ACCEPTANCE: no reason → not submitted, nothing changed', ($fl[0]['message'] ?? '') === $zh('unship_need_reason') && $order(1)['status'] === 'approved' && $stock(1) === 90);
[, $fl] = $run(2, 'orders', 'unship', [], ['id' => 1, 'reason' => 'jumlah salah, harusnya 8']);
$o1 = $order(1);
$P = $q();
$doRow = $P->query("SELECT * FROM delivery_orders WHERE do_no = '{$do1}'")->fetch();
$invRow = $P->query("SELECT * FROM invoices WHERE invoice_no = '{$inv1}'")->fetch();
ok('ACCEPTANCE: undone — stock back to before shipping, the unmatched line not added', ($fl[0]['type'] ?? '') === 'success' && $stock(1) === 100 && $stock(2) === 50, json_encode($fl));
ok('…DO and invoice voided and still there; order back to 等仓库 with the shipping fields cleared; manager approval kept',
    $doRow['voided_at'] !== null && $doRow['voided_by'] === 'liuxian' && str_contains((string) $invRow['void_reason'], 'jumlah salah')
    && $o1['status'] === 'pending_wh' && $o1['wh_date'] === null && $o1['do_number'] === null && $o1['invoice_number'] === null && $o1['mgr_approver'] === 'ridwan');
ok('…reservation back to before shipping (10 for this order + 1 each for #2–#8); stock_txn in_undo ×2 (not "in"); one audit unfulfill', (int) $P->query('SELECT reserved FROM products WHERE id = 1')->fetchColumn() === 17
    && (int) $P->query("SELECT COUNT(*) FROM stock_txn WHERE type = 'in_undo' AND ref = '5001/AMI-CO/12/26'")->fetchColumn() === 2
    && (int) $P->query("SELECT COUNT(*) FROM stock_txn WHERE type = 'in'")->fetchColumn() === 0
    && (int) $P->query("SELECT COUNT(*) FROM audit_log WHERE action = 'unfulfill' AND entity_id = 1")->fetchColumn() === 1);
ok('finance and the GM are told', (int) $P->query("SELECT COUNT(*) FROM notifications WHERE event = 'order_unfulfilled'")->fetchColumn() >= 2);
$salesAfter = 0.0;
foreach (Dashboard::ranking($P, substr($today, 0, 8) . '01', $today, $today, true) as $r) {
    $salesAfter += $r['name'] === 'rian' ? (float) $r['sales'] : 0.0;
}
ok('ACCEPTANCE: this month\'s sales and the customer\'s receivable drop by the voided invoice; SW-02 shows 等仓库',
    abs(($salesBefore - $salesAfter) - (float) $invRow['total']) < 0.01 && abs(($recvBefore - DeskSales::receivables($P, ['rian'], $today)['top']['owed']) - (float) $invRow['total']) < 0.01
    && array_column(array_column(DeskSales::orders($P, ['rian'], $today)['rows'], 'stage', 'id'), 'stage', null)[0] !== null
    && array_column(DeskSales::orders($P, ['rian'], $today)['rows'], null, 'id')[1]['stage']['stage'] === 'pending_wh');
[$show] = $run(2, 'orders', 'show', ['id' => 1]);
ok('order page timeline: 出货已撤回 with who and why', str_contains($show, $zh('unship_history')) && str_contains($show, 'jumlah salah, harusnya 8') && str_contains($show, 'liuxian'));
[$pr] = $run(2, 'delivery', 'print', ['id' => (int) $doRow['id']]);
[$dl] = $run(2, 'delivery', 'index');
ok('ACCEPTANCE: the voided DO prints VOID / BATAL and is marked in the list', str_contains($pr, 'VOID / BATAL') && str_contains($dl, 'BATAL'));
[, $fl] = $run(2, 'orders', 'unship', [], ['id' => 1, 'reason' => 'lagi']);
ok('ACCEPTANCE: undone twice → the second is refused, stock added back once', ($fl[0]['type'] ?? '') === 'error' && $stock(1) === 100);

// ── ship again ──
$ship(1);
$o1b = $order(1);
ok('ACCEPTANCE: re-shipped → new DO and invoice numbers; stock = shipped once', $o1b['status'] === 'approved' && $o1b['do_number'] !== $do1 && $o1b['invoice_number'] !== $inv1
    && $stock(1) === 90 && $stock(2) === 45);
$P = $q();
$sheets = 0.0;
foreach (Dashboard::ranking($P, substr($today, 0, 8) . '01', $today, $today, false) as $r) {
    $sheets += $r['name'] === 'rian' ? (float) $r['sheets'] : 0.0;
}
ok('the re-shipped order (one void + one live invoice) counts in sheets once', abs($sheets - 18) < 0.01, (string) $sheets);
ok('SW-02 shows the new DO', array_column(DeskSales::orders($P, ['rian'], $today)['rows'], null, 'id')[1]['stage']['do_no'] === $o1b['do_number']);

// ── what stops an undo ──
foreach ([2, 3, 4, 5, 6, 7, 8] as $n) {
    $ship($n);
}
$P = $q();
$inv = fn(int $n) => $P->query("SELECT * FROM invoices WHERE invoice_no = (SELECT invoice_number FROM orders WHERE id = {$n})")->fetch();
$P->prepare("INSERT INTO payments (invoice_id, amount, pay_date, method) VALUES (?, 100000, ?, 'transfer')")->execute([$inv(2)['id'], $today]);
$P->exec("UPDATE invoices SET amount_paid = 100000 WHERE id = " . (int) $inv(2)['id']);
$P->exec("INSERT INTO bank_accounts (id, bank, last4, parser) VALUES (1, 'BCA', '6865', 'bca_csv')");
$P->exec("INSERT INTO payment_allocations (transaction_id, invoice_id, amount) VALUES (1, " . (int) $inv(3)['id'] . ", 1)");
$P->exec("UPDATE invoices SET tax_invoice_no = '04002600000001' WHERE id = " . (int) $inv(4)['id']);
$P->exec("UPDATE invoices SET voided_at = datetime('now','localtime'), voided_by = 'Mutiara', void_reason = 'salah' WHERE id = " . (int) $inv(5)['id']);
$P->prepare("INSERT INTO faktur_exports (kind, period_from, period_to, stored, file_name, created_at) VALUES ('faktur', ?, ?, 'x', 'x', datetime('now','localtime','+1 minute'))")
    ->execute([substr($today, 0, 8) . '01', $today]);
$before = [$stock(1), $stock(2)];
$expect = [2 => 'unship_err_paid', 3 => 'unship_err_paid', 4 => 'unship_err_tax', 5 => 'unship_err_voided', 6 => 'unship_err_tax'];
$bad = [];
foreach ($expect as $n => $key) {
    [, $fl] = $run(2, 'orders', 'unship', [], ['id' => $n, 'reason' => 'coba']);
    if (($fl[0]['message'] ?? '') !== $zh($key) || $order($n)['status'] !== 'approved') {
        $bad[] = "#{$n}: " . ($fl[0]['message'] ?? '-');
    }
}
ok('ACCEPTANCE: payment / bank allocation / tax invoice no. / already voided / in a Coretax Faktur export (FAKTUR buyer) → refused, stock and documents unchanged',
    $bad === [] && [$stock(1), $stock(2)] === $before, implode('; ', $bad));
[, $fl] = $run(2, 'orders', 'unship', [], ['id' => 7, 'reason' => 'pelanggan batal']);
ok('…a GUNGGUNG (retail) invoice inside the same Faktur period is not in the Coretax file → can be undone', ($fl[0]['type'] ?? '') === 'success' && $order(7)['status'] === 'pending_wh');

// ── the time limit (in-process, any "today") ──
$GLOBALS['config']['orders']['ship_undo_days'] = 7;
$P = $q();
$o8 = $order(8);
$wh = new AuthStub(['id' => 2, 'name' => 'liuxian', 'role' => 'warehouse']);
$adm = new AuthStub(['id' => 1, 'name' => 'Administrator', 'role' => 'admin']);
$at = fn(string $whDate) => $o8 === false ? [] : array_merge($o8, ['wh_date' => $whDate]);
ok('ACCEPTANCE time limit: day 7 allowed, day 8 refused for the warehouse; the admin may', ship_undo_block($P, $wh, $at('2026-12-01'), '2026-12-08') === null
    && ship_undo_block($P, $wh, $at('2026-12-01'), '2026-12-09') === sprintf($zh('unship_err_late'), 7) && ship_undo_block($P, $adm, $at('2026-12-01'), '2026-12-09') === null);
ok('…across a month end the warehouse is refused even after 2 days; the admin may', ship_undo_block($P, $wh, $at('2026-11-30'), '2026-12-02') === sprintf($zh('unship_err_late'), 7)
    && ship_undo_block($P, $adm, $at('2026-11-30'), '2026-12-02') === null);
ok('…the admin is still stopped by a payment', ship_undo_block($P, $adm, $order(2), $today) === $zh('unship_err_paid'));

// ── who may ──
$seen = [];
foreach ([3 => 'sales', 4 => 'sales assistant', 5 => 'finance manager'] as $uid => $who) {
    [$h] = $run($uid, 'orders', 'show', ['id' => 8]);
    [, $fl] = $run($uid, 'orders', 'unship', [], ['id' => 8, 'reason' => 'x']);
    if (str_contains($h, 'r=orders.unship_form') || ($fl[0]['message'] ?? '') !== $zh('unship_no_access')) {
        $seen[] = $who;
    }
}
ok('ACCEPTANCE: without ship_undo (sales, sales assistant, finance): no button, the request is refused', $seen === [] && $order(8)['status'] === 'approved', implode(', ', $seen));
[, $fl] = $run(1, 'orders', 'unship', [], ['id' => 8, 'reason' => 'admin']);
ok('the admin may always (no ship_undo row needed)', ($fl[0]['type'] ?? '') === 'success');
[$tx] = $run(2, 'inventory', 'txns');
ok('stock movements page shows 撤回发货回库', str_contains($tx, $zh('txn_in_undo')));

$GLOBALS['auth'] = $savedAuth;
$GLOBALS['permissions'] = $savedPerms;
@unlink($db);
