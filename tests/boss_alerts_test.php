<?php

// ── MG-01 老板提醒 (app/BossAlerts.php, docs/任务卡-老板提醒.md §四 验收) ──
// "Today" is Monday 30-11-2026. Each type gets a hit, a non-hit and its release.

$savedAuth = $GLOBALS['auth'] ?? null;
$cfgFull = (array) (@include __DIR__ . '/../config.php');
$T = '2026-11-30';   // Monday
$WD = [1, 2, 3, 4, 5];

// ── working days ──
ok('working days: Friday → Monday is 1; Wednesday → Monday is 3', BossAlerts::workdays_between('2026-11-27 16:00:00', $T, $WD) === 1
    && BossAlerts::workdays_between('2026-11-25', $T, $WD) === 3);
ok('…with Saturday a working day, Friday → Monday is 2', BossAlerts::workdays_between('2026-11-27', $T, [1, 2, 3, 4, 5, 6]) === 2);
ok('last two working days up to Sunday: Thursday and Friday', BossAlerts::last_workdays('2026-11-29', 2, $WD) === ['2026-11-26', '2026-11-27']);

// ── a company ──
$db = sys_get_temp_dir() . '/boss-' . bin2hex(random_bytes(4)) . '.sqlite';
$p = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$p->exec((string) file_get_contents(__DIR__ . '/../database/schema.sql'));
foreach (default_permissions() as $role => $mods) {
    foreach ($mods as $mod) {
        $p->prepare('INSERT OR IGNORE INTO role_permissions (role, module) VALUES (?,?)')->execute([$role, $mod]);
    }
}
$ins = $p->prepare('INSERT INTO users (id, name, email, password_hash, role) VALUES (?,?,?,?,?)');
foreach ([[1, 'Administrator', 'a@t', 'admin'], [2, 'rian', 'r@t', 'sales'], [3, 'angga', 'g@t', 'sales'], [4, 'Hana HR', 'h@t', 'hr'],
          [5, 'ridwan', 'w@t', 'sales_manager'], [6, 'baru', 'b@t', 'sales']] as [$id, $n, $m, $r]) {
    $ins->execute([$id, $n, $m, 'x', $r]);
}
Hr::migrate_users($p);
$emp = fn(string $u) => (int) $p->query('SELECT employee_id FROM users WHERE name = ' . $p->quote($u))->fetchColumn();
foreach (['rian', 'angga', 'baru'] as $u) {
    $p->prepare("UPDATE employees SET attendance_mode = 'visit', department = 'sales', join_date = '2026-01-05' WHERE id = ?")->execute([$emp($u)]);
}
$p->prepare("UPDATE employees SET join_date = '2026-11-27' WHERE id = ?")->execute([$emp('baru')]);   // started Friday: 1 working day
$RI = $emp('rian');
$AN = $emp('angga');
$BA = $emp('baru');

$o = $p->prepare('INSERT INTO orders (id, order_no, co_no, customer_id, customer_name, submitter, status, created_at, co_sent_at, mgr_date) VALUES (?,?,?,?,?,?,?,?,?,?)');
$o->execute([1, '2001/AMI-CO/11/26', '2001/AMI-CO/11/26', 1, 'Toko Satu', 'rian', 'pending_mgr', '2026-11-20 09:00:00', null, null]);    // submitted Friday → 1 working day
$o->execute([2, '2002/AMI-CO/11/26', '2002/AMI-CO/11/26', 1, 'Toko Satu', 'rian', 'pending_wh', '2026-11-20 09:00:00', null, '2026-11-25']);   // approved Wednesday → 3
$o->execute([3, '2003/AMI-CO/11/26', '2003/AMI-CO/11/26', 1, 'Toko Satu', 'rian', 'pending_mgr', '2026-11-18 09:00:00', null, null]);    // submitted 20-11 → stuck
$o->execute([4, '2004/AMI-CO/11/26', '2004/AMI-CO/11/26', 1, 'Toko Satu', 'rian', 'draft', '2026-11-20 09:00:00', '2026-11-25 10:00:00', null]);   // CO 5 days
$o->execute([5, '2005/AMI-CO/11/26', '2005/AMI-CO/11/26', 1, 'Toko Satu', 'rian', 'draft', '2026-11-20 09:00:00', '2026-11-28 10:00:00', null]);   // CO 2 days
$o->execute([6, '2006/AMI-CO/11/26', '2006/AMI-CO/11/26', 1, 'Toko Satu', 'rian', 'pending_mgr', '2026-11-10 09:00:00', null, null]);    // stuck, then approved
$p->exec("INSERT INTO audit_log (module, action, entity, entity_id, label, detail, created_at) VALUES
    ('orders', 'submit', 'order', 1, '2001', 'x', '2026-11-27 16:00:00'), ('orders', 'submit', 'order', 3, '2003', 'x', '2026-11-20 10:00:00'),
    ('orders', 'submit', 'order', 6, '2006', 'x', '2026-11-12 10:00:00')");
$p->exec("INSERT INTO customers (id, name, owner) VALUES (1, 'Toko Satu', 'rian'), (2, 'PT Sinar', 'rian'), (3, 'CV Lama', 'angga'), (4, 'Toko Kecil', 'angga'), (5, 'Batal Jaya', 'angga')");
$o->execute([10, '3010/AMI-CO/10/26', null, 2, 'PT Sinar', 'rian', 'approved', '2026-10-01 09:00:00', null, null]);
$o->execute([11, '3011/AMI-CO/10/26', null, 3, 'CV Lama', 'angga', 'approved', '2026-09-01 09:00:00', null, null]);
$o->execute([12, '3012/AMI-CO/10/26', null, 4, 'Toko Kecil', 'angga', 'approved', '2026-11-01 09:00:00', null, null]);
$o->execute([13, '3013/AMI-CO/10/26', null, 5, 'Batal Jaya', 'angga', 'approved', '2026-09-01 09:00:00', null, null]);
$iv = $p->prepare('INSERT INTO invoices (id, invoice_no, order_id, customer, total, amount_paid, invoice_date, due_date, voided_at) VALUES (?,?,?,?,?,?,?,?,?)');
$iv->execute([1, 'INV-10', 10, 'PT Sinar', 34500000, 0, '2026-10-10', '2026-11-20', null]);     // big amount, 10 days late
$iv->execute([2, 'INV-11', 11, 'CV Lama', 1000000, 0, '2026-09-01', '2026-10-01', null]);       // small, 60 days late
$iv->execute([3, 'INV-12', 12, 'Toko Kecil', 1000000, 0, '2026-11-01', '2026-11-20', null]);    // small, 10 days late: no
$iv->execute([4, 'INV-13', 13, 'Batal Jaya', 50000000, 0, '2026-09-01', '2026-10-01', '2026-10-05 09:00:00']);   // voided
$pr = $p->prepare('INSERT INTO products (id, sku, name, stock, reserved, min_stock) VALUES (?,?,?,?,?,?)');
$pr->execute([1, 'A1', 'A1', 5, 0, 10]);
$pr->execute([2, 'A2', 'A2', 12, 4, 10]);   // 8 available
$pr->execute([3, 'A3', 'A3', 10, 0, 10]);   // at the minimum counts
$pr->execute([4, 'A4', 'A4', 0, 0, 0]);     // no safety stock set: never counted
$pr->execute([5, 'A5', 'A5', 50, 0, 10]);
$p->exec("INSERT INTO bank_accounts (id, bank, last4, parser, created_at) VALUES (1, 'BCA', '6865', 'bca_csv', '2026-10-01 09:00:00'),
          (2, 'ICBC', '1234', 'icbc_csv', '2026-10-01 09:00:00'), (3, 'BCA', '9999', 'bca_csv', '2026-11-20 09:00:00')");
$p->exec("INSERT INTO bank_imports (account_id, file_name, imported_at) VALUES (1, 'a.csv', '2026-11-24 10:00:00'), (2, 'b.csv', '2026-11-27 10:00:00')");
$vis = $p->prepare("INSERT INTO visits (visit_no, employee_id, visited_at, target_type, outcome, source, wa_message_ts) VALUES (?,?,?,'new','berminat',?,?)");
$vis->execute(['KV-1', $RI, '2026-11-24 10:00:00', 'wa_import', '2026-11-24 10:00:00']);
$vis->execute(['KV-2', $AN, '2026-11-27 10:00:00', 'wa_import', '2026-11-27 10:05:00']);   // the import covers Friday
$p->exec("INSERT INTO wa_imports (file_name, created_at) VALUES ('chat.zip', '2026-11-28 08:00:00')");
$p->exec("UPDATE employees SET employment_status = 'resigned', resign_date = '2026-11-20' WHERE id = " . $emp('ridwan'));

$open = fn(string $type) => $p->query("SELECT ref FROM hr_todos WHERE type = '{$type}' AND status = 'open' ORDER BY ref")->fetchAll(PDO::FETCH_COLUMN);
$cfg = $cfgFull;
$cfg['alerts'] = ['workdays' => $WD];   // the rest at the card's defaults
$r1 = BossAlerts::sync($p, $cfg, $T);
$n1 = (int) $p->query('SELECT COUNT(*) FROM hr_todos')->fetchColumn();
$r2 = BossAlerts::sync($p, $cfg, $T);
ok('ACCEPTANCE: one todo per hit; run again → nothing duplicated', $r1['created'] > 0 && $r2['created'] === 0 && (int) $p->query('SELECT COUNT(*) FROM hr_todos')->fetchColumn() === $n1);
ok('boss todos: no employee, due today', (int) $p->query("SELECT COUNT(*) FROM hr_todos WHERE employee_id IS NOT NULL OR due_date <> '{$T}'")->fetchColumn() === 0);

ok('order_stuck: Friday submit counts 1 working day (not stuck); 3 days at the warehouse and 6 at the manager are', $open('order_stuck') === ['2:pending_wh', '3:pending_mgr', '6:pending_mgr']);
$sat = $cfg;
$sat['alerts']['workdays'] = [1, 2, 3, 4, 5, 6];
ok('ACCEPTANCE: Saturday as a working day → Friday\'s order is stuck too', isset(BossAlerts::hits($p, $sat, $T)['order_stuck']['1:pending_mgr']));
ok('co_unconfirmed: CO sent 5 days ago, not the one sent 2 days ago', $open('co_unconfirmed') === ['4']);
ok('ACCEPTANCE overdue_big: amount reached → hit; small but 60 days late → hit; small and recent → no; voided → no', $open('overdue_big') === ['2:2026-11-20', '3:2026-10-01']);
ok('ACCEPTANCE stock_low: one todo for the company; 3 specs counted (min_stock 0 never)', $open('stock_low') === ['low'] && BossAlerts::low_stock_count($p) === 3);
ok('bank_stale: BCA 4 working days → hit; ICBC 1 → no; an account never imported counts from its creation', $open('bank_stale') === ['1:2026-11-24', '3:none']);
ok('ACCEPTANCE no_report: import covers Friday; rian no visit Thursday–Friday → hit (gap from Wednesday); angga visited; a new starter and a leaver are left out',
    $open('no_report') === [$RI . ':2026-11-25'] && $open('visit_import_stale') === []);

// ── titles (rendered from current data) ──
$title = fn(string $type, string $ref) => BossAlerts::title($p, $cfg, $type, $ref, $T);
$GLOBALS['config'] = $cfg;
ok('titles: one line with the key numbers', str_contains($title('order_stuck', '2:pending_wh')['text'], '2002/AMI-CO/11/26')
    && str_contains($title('order_stuck', '2:pending_wh')['text'], '3') && str_contains($title('co_unconfirmed', '4')['text'], '5')
    && str_contains($title('overdue_big', '2:2026-11-20')['text'], 'PT Sinar') && str_contains($title('overdue_big', '2:2026-11-20')['text'], '34.500.000')
    && str_contains($title('overdue_big', '2:2026-11-20')['text'], '20-11-2026') && $title('stock_low', 'low')['text'] === sprintf(I18N[current_lang()]['hrtodo_t_stock_low'], 3)
    && str_contains($title('no_report', $RI . ':2026-11-25')['text'], '25-11-2026'));
ok('…and a link to where to look', str_contains((string) $title('overdue_big', '2:2026-11-20')['link'], 'desk.customer') && str_contains((string) $title('stock_low', 'low')['link'], 'low=1')
    && str_contains((string) $title('no_report', $RI . ':2026-11-25')['link'], 'emp=' . $RI) && $title('order_stuck', '999:pending_mgr')['link'] === null);

// ── releases ──
$p->exec("UPDATE orders SET status = 'approved', wh_date = '{$T}' WHERE id = 6");
$p->exec("UPDATE orders SET status = 'pending_mgr' WHERE id = 4");
$p->exec("UPDATE invoices SET amount_paid = total WHERE id = 1");
$p->exec("UPDATE products SET stock = 100 WHERE id IN (1, 2)");
$p->exec("INSERT INTO bank_imports (account_id, file_name, imported_at) VALUES (1, 'c.csv', '{$T} 09:00:00')");
$vis->execute(['KV-3', $RI, '2026-11-27 15:00:00', 'manual', null]);
BossAlerts::sync($p, $cfg, $T);
$sys = fn(string $type, string $ref) => $p->query("SELECT status || '|' || handled_by FROM hr_todos WHERE type = '{$type}' AND ref = '{$ref}' ORDER BY id DESC LIMIT 1")->fetchColumn();
ok('ACCEPTANCE: released by itself (approved / submitted / paid / imported / visited) → done by system', $sys('order_stuck', '6:pending_mgr') === 'done|system'
    && $sys('co_unconfirmed', '4') === 'done|system' && $sys('overdue_big', '2:2026-11-20') === 'done|system' && $sys('bank_stale', '1:2026-11-24') === 'done|system'
    && $sys('no_report', $RI . ':2026-11-25') === 'done|system'
    && (string) $p->query("SELECT handled_note FROM hr_todos WHERE type = 'overdue_big' AND ref = '2:2026-11-20'")->fetchColumn() !== '');
ok('ACCEPTANCE stock_low: 3 → 1 low: still the same todo, its title now says 1', $open('stock_low') === ['low'] && (int) $p->query("SELECT COUNT(*) FROM hr_todos WHERE type = 'stock_low'")->fetchColumn() === 1
    && $title('stock_low', 'low')['text'] === sprintf(I18N[current_lang()]['hrtodo_t_stock_low'], 1));
$p->exec("UPDATE products SET stock = 100 WHERE id = 3");
BossAlerts::sync($p, $cfg, $T);
ok('…all topped up → gone by itself', $open('stock_low') === [] && $sys('stock_low', 'low') === 'done|system');

// ── manual handling, and the next round ──
$p->exec("UPDATE hr_todos SET status = 'done', handled_by = 'Administrator', handled_note = 'sudah ditelepon' WHERE type = 'order_stuck' AND ref = '2:pending_wh'");
BossAlerts::sync($p, $cfg, $T);
ok('ACCEPTANCE: handled by the boss → the same order in the same state is not raised again', (int) $p->query("SELECT COUNT(*) FROM hr_todos WHERE type = 'order_stuck' AND ref = '2:pending_wh'")->fetchColumn() === 1
    && !in_array('2:pending_wh', $open('order_stuck'), true));
$p->exec("UPDATE orders SET status = 'pending_wh', mgr_date = '2026-11-25' WHERE id = 3");
BossAlerts::sync($p, $cfg, $T);
ok('ACCEPTANCE: the order moves on and is stuck again → a new todo; the old one closes', in_array('3:pending_wh', $open('order_stuck'), true) && $sys('order_stuck', '3:pending_mgr') === 'done|system');

// ── import not covering the days → no blame, one "not imported yet" ──
$p->exec("DELETE FROM visits WHERE visit_no IN ('KV-2', 'KV-3')");
$p->exec("UPDATE wa_imports SET created_at = '2026-11-27 08:00:00'");
BossAlerts::sync($p, $cfg, $T);
ok('ACCEPTANCE: the group import last covers three days back → no no_report, one visit_import_stale', $open('no_report') === [] && $open('visit_import_stale') === ['2026-11-27']
    && str_contains($title('visit_import_stale', '2026-11-27')['text'], '24-11-2026'));
$vis->execute(['KV-4', $AN, '2026-11-27 11:00:00', 'wa_import', '2026-11-27 11:00:00']);
BossAlerts::sync($p, $cfg, $T);
ok('…imported again → visit_import_stale closes by itself', $open('visit_import_stale') === [] && $sys('visit_import_stale', '2026-11-27') === 'done|system');
ok('no AI: nothing in ai_calls', (int) $p->query('SELECT COUNT(*) FROM ai_calls')->fetchColumn() === 0);
ok('nightly runs the step', str_contains((string) file_get_contents(__DIR__ . '/../tools/nightly.php'), 'boss_alerts.php'));

// ── who sees them ──
$harness = __DIR__ . '/support/run_controller.php';
if (function_exists('exec') && is_file($harness)) {
    $run = function (int $uid) use ($db, $harness): array {
        $args = [PHP_BINARY, $harness, $db, 'hr', 'index', '{}', json_encode(['id' => $uid, 'real' => true])];
        $out = [];
        exec(implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out);
        $html = implode("\n", $out);
        preg_match('/<!--FLASH:(.*?)-->/s', $html, $fm);
        return [$html, json_decode($fm[1] ?? '[]', true) ?: []];
    };
    $zh = fn(string $k) => I18N['zh'][$k];
    [$boss] = $run(1);
    ok('the boss sees them in the todo centre, as sentences with links', str_contains($boss, $zh('hrtodo_order_stuck')) && str_contains($boss, '2003/AMI-CO/11/26')
        && str_contains($boss, $zh('hrtodo_bank_stale')) && !str_contains($boss, 'PHP:'));
    $seen = [];
    foreach ([4 => 'hr', 5 => 'sales manager', 2 => 'sales'] as $uid => $who) {
        [$h] = $run($uid);
        foreach (BossAlerts::TYPES as $type) {
            if (str_contains($h, $zh('hrtodo_' . $type))) {
                $seen[] = "{$who}: {$type}";
            }
        }
    }
    ok('ACCEPTANCE: HR, the sales manager and a salesperson see none of them', $seen === [], implode('; ', $seen));
}

$GLOBALS['config'] = $cfgFull;
$GLOBALS['auth'] = $savedAuth;
@unlink($db);
