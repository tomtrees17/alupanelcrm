<?php

// ── SW-02 我的订单与欠款 (app/DeskSales.php, docs/任务卡-销售订单与欠款.md §七 验收) ──
// rian (sales) has an order in every stage, some written " Rian" / owner "Rian ";
// angga (sales) has his own; tania (general manager) switches desks read-only.

$savedAuth = $GLOBALS['auth'] ?? null;
$savedPerms = $GLOBALS['permissions'] ?? [];
$cfgFull = (array) (@include __DIR__ . '/../config.php');
$today = date('Y-m-d');
$ago = fn(int $d) => date('Y-m-d', strtotime("-{$d} days"));
$in = fn(int $d) => date('Y-m-d', strtotime("+{$d} days"));

$db = sys_get_temp_dir() . '/desko-' . bin2hex(random_bytes(4)) . '.sqlite';
$p = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$p->exec((string) file_get_contents(__DIR__ . '/../database/schema.sql'));
foreach (default_permissions() as $role => $mods) {
    foreach ($mods as $mod) {
        $p->prepare('INSERT OR IGNORE INTO role_permissions (role, module) VALUES (?,?)')->execute([$role, $mod]);
    }
}
$ins = $p->prepare('INSERT INTO users (id, name, email, password_hash, role) VALUES (?,?,?,?,?)');
foreach ([[1, 'Administrator', 'a@t', 'admin'], [2, 'rian', 'r@t', 'sales'], [3, 'angga', 'g@t', 'sales'], [4, 'tania', 't@t', 'manager'], [5, 'nasya', 'n@t', 'sales_assistant']] as [$id, $n, $m, $r]) {
    $ins->execute([$id, $n, $m, 'x', $r]);
}
Hr::migrate_users($p);
$emp = fn(string $u) => (int) $p->query('SELECT employee_id FROM users WHERE name = ' . $p->quote($u))->fetchColumn();
foreach (['rian', 'angga'] as $u) {
    $p->prepare("UPDATE employees SET attendance_mode = 'visit', department = 'sales' WHERE id = ?")->execute([$emp($u)]);
}
$RI = $emp('rian');

$p->exec("INSERT INTO customers (id, name, phone, owner) VALUES
    (1, 'Toko Rian Satu', '0812-1111-0001', 'Rian '), (2, 'Toko Angga Dua', '0812-2222-0002', 'angga'),
    (3, 'Toko Bersama', NULL, 'angga'), (4, 'Kaca Rumah', '021-555-0004', 'rian')");
$o = $p->prepare('INSERT INTO orders (id, order_no, co_no, customer_id, customer_name, submitter, created_by, status, created_at, co_sent_at, mgr_date, wh_date,
                  reject_by, reject_note, reject_date, do_number, invoice_number, delivery_service, shipping_cost) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
$order = function (int $id, int $cust, string $name, string $sub, string $status, array $x = []) use ($o, $ago): void {
    $o->execute([$id, sprintf('%04d/AMI-CO/11/26', $id), sprintf('%04d/AMI-CO/11/26', $id), $cust, $name, $sub, $x['by'] ?? 'nasya', $status, $x['created'] ?? $ago(30) . ' 09:00:00',
                 $x['co'] ?? null, $x['mgr'] ?? null, $x['wh'] ?? null, $x['rej_by'] ?? null, $x['rej_note'] ?? null, $x['rej_date'] ?? null, $x['do'] ?? null, $x['inv'] ?? null,
                 $x['svc'] ?? 'Self Pickup', $x['ship'] ?? 0]);
};
$order(1101, 1, 'Toko Rian Satu', 'rian', 'draft', ['created' => $ago(1) . ' 10:00:00']);
$order(1102, 1, 'Toko Rian Satu', ' Rian', 'draft', ['co' => $ago(3) . ' 10:00:00']);
$order(1103, 1, 'Toko Rian Satu', 'rian', 'pending_mgr');
$order(1104, 4, 'Kaca Rumah', 'rian', 'pending_wh', ['mgr' => $ago(2)]);
$order(1105, 1, 'Toko Rian Satu', 'rian', 'draft', ['rej_by' => 'ridwan', 'rej_note' => 'Harga 4mm salah, cek lagi', 'rej_date' => $ago(4)]);
$order(1106, 1, 'Toko Rian Satu', 'rian', 'approved', ['mgr' => $ago(7), 'wh' => $ago(5), 'do' => 'DO-1106', 'inv' => 'INV-1106', 'svc' => 'Truck', 'ship' => 50000]);
$order(1107, 1, 'Toko Rian Satu', 'rian', 'approved', ['wh' => $ago(20), 'do' => 'DO-1107', 'inv' => 'INV-1107']);
$order(1108, 2, 'Toko Angga Dua', 'angga', 'pending_mgr');
$order(1109, 3, 'Toko Bersama', 'rian', 'approved', ['wh' => $ago(2), 'inv' => 'INV-1109']);
$order(1110, 1, 'Toko Rian Satu', 'rian', 'approved', ['wh' => $ago(60), 'inv' => 'INV-1110']);
$order(1111, 1, 'Toko Rian Satu', 'rian', 'approved', ['wh' => $ago(90), 'inv' => 'INV-1111']);
$order(1112, 1, 'Toko Rian Satu', 'rian', 'approved', ['wh' => $ago(100), 'inv' => 'INV-1112']);
$order(1113, 2, 'Toko Angga Dua', 'angga', 'approved', ['wh' => $ago(40), 'inv' => 'INV-1113']);
$order(1114, 4, 'Kaca Rumah', 'rian', 'approved', ['wh' => $ago(40), 'inv' => 'INV-1114']);
$order(1115, 1, 'Toko Rian Satu', 'rian', 'rejected', ['rej_by' => 'tania', 'rej_note' => 'old style', 'rej_date' => $ago(6)]);
$p->exec("INSERT INTO order_items (order_id, sku, spec, color, size, qty, price) VALUES (1106, 'SJ8010', '3.0*0.06', 'Silver', '1220X2440', 4, 237500), (1101, 'SJ8001', '4.0*0.21', 'White', '1220X2440', 2, 400000)");
$p->exec("INSERT INTO audit_log (module, action, entity, entity_id, label, detail, created_at) VALUES ('orders', 'submit', 'order', 1103, '1103', 'x', '{$ago(1)} 15:30:00')");
$p->exec("INSERT INTO delivery_orders (do_no, order_id, delivery_service, pickup_date, driver, vehicle_plate) VALUES ('DO-1106', 1106, 'Truck', '{$ago(4)}', 'Pak Udin', 'B 1234 XY')");
$iv = $p->prepare('INSERT INTO invoices (id, invoice_no, order_id, customer, total, amount_paid, invoice_date, due_date, paid_date, voided_at) VALUES (?,?,?,?,?,?,?,?,?,?)');
$iv->execute([1, 'INV-1106', 1106, 'Toko Rian Satu', 1000000, 600000, $ago(5), $ago(10), null, null]);      // overdue 400.000, a reversal among its payments
$iv->execute([2, 'INV-1110', 1110, 'Toko Rian Satu', 500000, 0, $ago(60), $in(3), null, null]);              // due in 3 days
$iv->execute([3, 'INV-1111', 1111, 'Toko Rian Satu', 200000, 0, $ago(90), null, null, null]);                 // no due date
$iv->execute([4, 'INV-1107', 1107, 'Toko Rian Satu', 999000, 0, $ago(20), $ago(1), null, $ago(2) . ' 10:00:00']);   // voided
$iv->execute([5, 'INV-1112', 1112, 'Toko Rian Satu', 300000, 300000, $ago(100), $ago(70), $ago(72), null]);   // paid, closed with a non-cash difference
$iv->execute([6, 'INV-1113', 1113, 'Toko Angga Dua', 800000, 0, $ago(40), $ago(10), null, null]);            // angga's customer
$iv->execute([7, 'INV-1109', 1109, 'Toko Bersama', 450000, 0, $ago(2), $ago(1), null, null]);                 // rian's order, angga's customer
$iv->execute([8, 'INV-1114', 1114, 'Kaca Rumah', 250000, 0, $ago(40), $in(20), null, null]);                 // landline customer
$p->exec("INSERT INTO payments (id, invoice_id, amount, pay_date, method) VALUES (1, 1, 700000, '{$ago(6)}', 'transfer')");
$p->exec("INSERT INTO payments (id, invoice_id, amount, pay_date, method, reversal_of) VALUES (2, 1, -100000, '{$ago(5)}', 'transfer', 1)");
$p->exec("INSERT INTO payments (id, invoice_id, amount, pay_date, method) VALUES (3, 5, 290000, '{$ago(72)}', 'transfer')");
$p->exec("INSERT INTO payments (id, invoice_id, amount, pay_date, method, noncash) VALUES (4, 5, 10000, '{$ago(72)}', 'pph', 1)");
$perms = [];
foreach ($p->query('SELECT role, module FROM role_permissions') as $r) {
    $perms[$r['role']][] = $r['module'];
}
$GLOBALS['permissions'] = $perms;
$as = function (int $uid) use ($p): void {
    $GLOBALS['auth'] = new AuthStub($p->query("SELECT * FROM users WHERE id = {$uid}")->fetch());
};
$names = Desk::names($p, $RI);

// ── orders ──
$L = DeskSales::orders($p, $names, $today);
$ids = array_column($L['rows'], 'id');
$byId = array_column($L['rows'], null, 'id');
ok('ACCEPTANCE: my orders only (submitter), " Rian" counted as rian; angga\'s not there', in_array(1102, $ids, true) && !in_array(1108, $ids, true) && in_array(1109, $ids, true));
ok('ACCEPTANCE: finished within 14 days listed, older not', in_array(1106, $ids, true) && in_array(1109, $ids, true) && !in_array(1107, $ids, true) && !in_array(1110, $ids, true));
ok('six stages read from the data', $byId[1101]['stage']['stage'] === 'draft' && $byId[1102]['stage']['stage'] === 'co_sent' && $byId[1103]['stage']['stage'] === 'pending_mgr'
    && $byId[1104]['stage']['stage'] === 'pending_wh' && $byId[1105]['stage']['stage'] === 'rejected' && $byId[1106]['stage']['stage'] === 'done' && $byId[1115]['stage']['stage'] === 'rejected');
ok('draft: who keyed it in; CO sent: since when; submitted: the last submit (audit); warehouse: manager approval date',
    $byId[1101]['stage']['keyed_by'] === 'nasya' && substr($byId[1102]['stage']['since'], 0, 10) === $ago(3) && substr($byId[1103]['stage']['since'], 0, 10) === $ago(1)
    && $byId[1104]['stage']['since'] === $ago(2));
ok('ACCEPTANCE: a rejected order shows who sent it back and the reason, as written', $byId[1105]['stage']['by'] === 'ridwan' && $byId[1105]['stage']['reason'] === 'Harga 4mm salah, cek lagi');
ok('done: DO no., pickup date, service, driver and plate, invoice no., not paid yet', $byId[1106]['stage']['do_no'] === 'DO-1106' && $byId[1106]['stage']['pickup_date'] === $ago(4)
    && $byId[1106]['stage']['driver'] === 'Pak Udin' && $byId[1106]['stage']['plate'] === 'B 1234 XY' && $byId[1106]['stage']['invoice_no'] === 'INV-1106' && $byId[1106]['stage']['paid'] === false);
ok('amount = the order\'s stored lines + shipping (order_totals)', abs($byId[1106]['total'] - (4 * 237500 + 50000)) < 0.01);
ok('latest change first', $ids[0] === 1101 || $L['rows'][0]['stage']['since'] >= $L['rows'][1]['stage']['since']);
ok('at most 20 rows with the full count', DeskSales::orders($p, $names, $today, 3)['count'] === $L['count'] && count(DeskSales::orders($p, $names, $today, 3)['rows']) === 3);

// ── receivables ──
$R = DeskSales::receivables($p, $names, $today);
ok('ACCEPTANCE: only my customers (owner "Rian " counts); angga\'s customer not — even for an order I keyed', array_column($R['customers'], 'name') === ['Toko Rian Satu', 'Kaca Rumah']);
$c1 = $R['customers'][0];
ok('ACCEPTANCE: top figures = the invoices added up (owed, overdue, due within 7 days); voided ones left out',
    abs($R['top']['owed'] - (400000 + 500000 + 200000 + 250000)) < 0.01 && abs($R['top']['overdue'] - 400000) < 0.01 && abs($R['top']['due_soon'] - 500000) < 0.01
    && abs($c1['owed'] - 1100000) < 0.01 && $c1['first_due'] === $ago(10) && $c1['invoices'] === 3);
$sw01 = Desk::overdue($p, $names, $today);
refresh_invoice_statuses($p, $today);
$ar = (float) $p->query("SELECT COALESCE(SUM(i.total - i.amount_paid), 0) FROM invoices i JOIN orders o ON o.id = i.order_id WHERE o.customer_id = 1 AND i.payment_status = 'overdue' AND i.voided_at IS NULL")->fetchColumn();
ok('ACCEPTANCE: the same customer\'s overdue = SW-01 待收款 = finance AR', abs((float) $sw01[0]['amount'] - $c1['overdue']) < 0.01 && abs($ar - $c1['overdue']) < 0.01);
$D = DeskSales::customer($p, 1, $today);
$inv = array_column($D['unpaid'], null, 'no');
ok('customer detail: unpaid invoices with due states (overdue N days / due in N days / no due date); voided not shown', count($D['unpaid']) === 3 && !isset($inv['INV-1107'])
    && $inv['INV-1106']['state'] === ['overdue', 10] && $inv['INV-1110']['state'] === ['due_in', 3] && $inv['INV-1111']['state'] === ['no_due', 0]);
ok('ACCEPTANCE: several payments with a reversal: paid / unpaid right, the reversal row is there', abs($inv['INV-1106']['paid'] - 600000) < 0.01 && abs($inv['INV-1106']['owed'] - 400000) < 0.01
    && count($inv['INV-1106']['payments']) === 2 && (int) $inv['INV-1106']['payments'][1]['reversal_of'] === 1);
ok('paid section: the last paid invoices with their paid date', count($D['paid']) === 1 && $D['paid'][0]['invoice_no'] === 'INV-1112' && $D['paid'][0]['paid_on'] === $ago(72));

// ── reminder ──
$text = (string) DeskSales::reminder($cfgFull, $D, 'Rian', $today);
ok('reminder: the overdue template listing the overdue invoice (no., DD-MM-YYYY due date, amount) and the total', str_contains($text, 'sudah melewati jatuh tempo') && str_contains($text, 'INV-1106 · ' . Hr::dmy($ago(10)))
    && str_contains($text, 'Saya Rian dari ALUSIGNPANEL') && str_contains($text, 'Toko Rian Satu') && !str_contains($text, 'INV-1110') && !str_contains($text, '{'));
$D4 = DeskSales::customer($p, 4, $today);
ok('reminder: nothing overdue → the due-soon template', str_contains((string) DeskSales::reminder($cfgFull, $D4, 'Rian', $today), 'akan jatuh tempo'));
$offCfg = $cfgFull;
$offCfg['desk']['reminders_enabled'] = false;
ok('ACCEPTANCE: reminders_enabled = false → no reminder (no buttons)', DeskSales::reminder($offCfg, $D, 'Rian', $today) === null);
ok('reminder template: no bank account, no penalty words', !preg_match('/rekening|denda|stop|blokir|\d{8,}/i', implode(' ', $cfgFull['desk']['reminders'])));

// ── access ──
$as(2);
$self = Desk::self($p);
ok('ACCEPTANCE (rule): rian may open his orders and customers, not angga\'s', DeskSales::can_order($p, 1102, $self) && !DeskSales::can_order($p, 1108, $self)
    && DeskSales::can_customer($p, 1, $self) && !DeskSales::can_customer($p, 2, $self) && !DeskSales::can_customer($p, 3, $self));
$as(4);
ok('the general manager may open any', DeskSales::can_order($p, 1108, Desk::self($p)) && DeskSales::can_customer($p, 2, Desk::self($p)));

// ── pages ──
$harness = __DIR__ . '/support/run_controller.php';
if (function_exists('exec') && is_file($harness)) {
    $run = function (int $uid, string $ctl, string $action, array $get = []) use ($db, $harness): array {
        $args = [PHP_BINARY, $harness, $db, $ctl, $action, json_encode($get ?: new stdClass()), json_encode(['id' => $uid, 'real' => true])];
        $out = [];
        exec(implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out);
        $html = implode("\n", $out);
        preg_match('/<!--FLASH:(.*?)-->/s', $html, $fm);
        return [$html, json_decode($fm[1] ?? '[]', true) ?: [], $html];
    };
    $zh = fn(string $k) => I18N['zh'][$k];
    [$h] = $run(2, 'desk', 'orders');
    ok('ACCEPTANCE (page): the six stage sentences as in the card', str_contains($h, $zh('desk_st_draft')) && str_contains($h, $zh('desk_st_co_sent')) && str_contains($h, $zh('desk_st_pending_mgr'))
        && str_contains($h, $zh('desk_st_pending_wh')) && str_contains($h, $zh('desk_st_rejected')) && str_contains($h, $zh('desk_st_done'))
        && str_contains($h, 'Harga 4mm salah, cek lagi') && str_contains($h, 'Pak Udin') && str_contains($h, 'DO-1106') && !str_contains($h, '1108/AMI') && !str_contains($h, 'PHP:'));
    ok('dates DD-MM-YYYY', str_contains($h, Hr::dmy($ago(4))) && !str_contains($h, $ago(4)));
    [, $fl] = $run(2, 'desk', 'order', ['id' => 1108]);
    [, $fl2] = $run(2, 'desk', 'customer', ['id' => 2]);
    ok('ACCEPTANCE (page): changing the id in the URL to angga\'s order / customer → refused', ($fl[0]['message'] ?? '') === $zh('desk_no_access') && ($fl2[0]['message'] ?? '') === $zh('desk_no_access'));
    [$od] = $run(2, 'desk', 'order', ['id' => 1106]);
    ok('order page: lines, invoice owed and due date; no cost or margin anywhere', str_contains($od, 'SJ8010 3.0*0.06') && str_contains($od, 'INV-1106') && str_contains($od, Hr::dmy($ago(10)))
        && !preg_match('/成本|毛利|harga pokok|margin|\bHPP\b|cost_price/iu', strip_tags(preg_replace('#<(script|style)\b.*?</\1>#is', '', $od))));
    [$rv] = $run(2, 'desk', 'receivables');
    ok('receivables page: my two customers, overdue first, links to the detail', str_contains($rv, 'Toko Rian Satu') && str_contains($rv, 'Kaca Rumah') && !str_contains($rv, 'Toko Angga Dua')
        && strpos($rv, 'Toko Rian Satu') < strpos($rv, 'Kaca Rumah') && str_contains($rv, 'r=desk.customer&amp;id=1') || str_contains($rv, 'r=desk.customer&id=1'));
    [$cu] = $run(2, 'desk', 'customer', ['id' => 1]);
    ok('customer page: reversal marked, copy and WhatsApp (mobile number) buttons', str_contains($cu, $zh('desk_pay_reversal')) && str_contains($cu, $zh('desk_copy_reminder'))
        && str_contains($cu, 'https://wa.me/6281211110001?text=') && !str_contains($cu, 'INV-1107'));
    [$cu4] = $run(2, 'desk', 'customer', ['id' => 4]);
    ok('ACCEPTANCE: a landline customer gets only 复制提醒, no WhatsApp', str_contains($cu4, $zh('desk_copy_reminder')) && !str_contains($cu4, 'wa.me/'));
    [$ix] = $run(2, 'desk', 'index');
    ok('desk: 我的订单 (first 5, 全部 link) and 待收款 links to the full page', str_contains($ix, $zh('desk_orders')) && str_contains($ix, 'r=desk.orders') && str_contains($ix, 'r=desk.receivables'));
    [$br] = $run(2, 'desk', 'brief', ['kind' => 'customer', 'id' => 1]);
    ok('brief: 逾期未收 links to the customer\'s receivables', str_contains($br, 'r=desk.customer&amp;id=1') || str_contains($br, 'r=desk.customer&id=1'));
    [$mo] = $run(4, 'desk', 'orders', ['emp' => $RI]);
    [$mc] = $run(4, 'desk', 'customer', ['id' => 1]);
    // The sidebar's own 字号 switch (UI-01, every page, the viewer's own setting) is not a page action.
    $noFs = fn(string $h) => (string) preg_replace('/<form class="fs-toggle".*?<\/form>/s', '', $h);
    [$mo, $mc] = [$noFs($mo), $noFs($mc)];
    ok('ACCEPTANCE: the manager switched to rian sees the same, read-only, no extra buttons', str_contains($mo, 'Harga 4mm salah, cek lagi') && str_contains($mo, sprintf($zh('desk_viewing'), 'rian'))
        && !preg_match('/method="post"/i', $mo) && !preg_match('/method="post"/i', $mc) && str_contains($mc, 'INV-1106'));
    // The existing orders list matches the salesperson exactly; this card matches LOWER(TRIM()).
    [$ol] = $run(2, 'orders', 'index');
    ok('old orders page (exact match) misses " Rian"; the desk (LOWER(TRIM)) has it — reported, old page unchanged', !str_contains($ol, '1102/AMI') && str_contains($h, '1102/AMI'));
}

$GLOBALS['auth'] = $savedAuth;
$GLOBALS['permissions'] = $savedPerms;
@unlink($db);
