<?php

// ── SW-01 我的工作台 (app/Desk.php, docs/任务卡-销售工作台.md §六 验收) ──
// A small company: rian and angga are field salespeople, ridwan is the sales
// manager who also visits, tania the general manager, nasya a sales assistant.
// Prospects to claim, a stale quotation, A/B-list customers, overdue invoices.

$savedAuth = $GLOBALS['auth'] ?? null;
$savedPerms = $GLOBALS['permissions'] ?? [];
$savedHttp = Claude::$http ?? null;
$savedSleep = Claude::$sleep ?? null;
$cfgFull = (array) (@include __DIR__ . '/../config.php');
$today = date('Y-m-d');
$ago = fn(int $d) => date('Y-m-d', strtotime("-{$d} days"));

// ── pure helpers ──
ok('store kind: by category / store type keywords, in the card\'s order', Desk::store_kind('Advertising', null) === 'signage' && Desk::store_kind('Toko Aluminium & Kaca', null) === 'shop'
    && Desk::store_kind('Kontraktor', null) === 'contractor' && Desk::store_kind('Interior', 'Workshop') === 'interior' && Desk::store_kind('Supplier Bahan', null) === 'distributor'
    && Desk::store_kind(null, null) === 'other' && Desk::store_kind('Sign & Kaca', null) === 'signage');
// SW-01b: keywords match at the start of a word — "sign" is signage, "design" is not.
$kindTable = [
    ['Interior Design', null, 'interior'], ['Desain Interior', null, 'interior'], ['Signage', null, 'signage'],
    ['Sign Board', 'Neon Box', 'signage'], ['Advertising Agency', null, 'signage'], ['Toko Aluminium & Kaca', null, 'shop'],
    ['Kontraktor Fasad', null, 'contractor'], ['Distributor ACP', null, 'distributor'], [null, null, 'other'],
];
$kindBad = [];
foreach ($kindTable as [$c, $t, $want]) {
    if (($got = Desk::store_kind($c, $t)) !== $want) {
        $kindBad[] = "{$c} {$t} → {$got}";
    }
}
ok('SW-01b store kind table: word-start keywords (Interior Design is interior, not signage)', $kindBad === [], implode('; ', $kindBad));
$op = Desk::opener($cfgFull, 'signage', 'Sinar Reklame', 'Rian');
ok('opener: the template of the kind with store, salesperson and brand filled in', str_contains($op, 'Sinar Reklame') && str_contains($op, 'saya Rian dari ALUSIGNPANEL') && !str_contains($op, '{'));
ok('WhatsApp number: 0812… / +62 812… / 812… → 62812…', Desk::wa_number('0812-3456-7890') === '6281234567890' && Desk::wa_number('+62 812 3456 7890') === '6281234567890'
    && Desk::wa_number('81234567890') === '6281234567890' && Desk::wa_number('') === '' && Desk::wa_number('0812-1111-2222 / 0813-3333-4444') === '6281211112222');
ok('wa.me link only for a mobile number; a landline gets none', str_starts_with((string) Desk::wa_link('0812-3456-7890', 'Halo Toko'), 'https://wa.me/6281234567890?text=Halo%20Toko')
    && Desk::wa_link('021-555-1234', 'x') === null && Desk::wa_link(null, 'x') === null);
$pts = array_map(fn($i) => ['lat' => -6.1 - $i / 100, 'lng' => 106.8], range(1, 12));
$route = (string) Desk::route_url(array_merge([['lat' => null, 'lng' => null]], $pts));
parse_str((string) parse_url($route, PHP_URL_QUERY), $rq);
ok('route: Google Maps directions through at most 9 stores with coordinates', str_starts_with($route, 'https://www.google.com/maps/dir/?api=1') && count(explode('|', $rq['waypoints'])) === 8
    && $rq['destination'] === '-6.19,106.8' && $rq['travelmode'] === 'driving' && Desk::route_url([['lat' => null, 'lng' => null]]) === null);

// ── migration ──
$mig = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
Database::migrate($mig);
$mig->exec("INSERT INTO prospects (name, assigned_to) VALUES ('Lama', 3)");
$mig->exec('ALTER TABLE prospects DROP COLUMN claimed');
$mig->exec('DROP TABLE visit_briefs');
Database::migrate($mig);
Database::migrate($mig);
ok('migrate: an old database gains prospects.claimed (= 0 for existing rows) and visit_briefs; re-running is harmless',
    in_array('claimed', array_column($mig->query('PRAGMA table_info(prospects)')->fetchAll(), 'name'), true)
    && (int) $mig->query("SELECT claimed FROM prospects WHERE name = 'Lama'")->fetchColumn() === 0
    && count($mig->query('PRAGMA table_info(visit_briefs)')->fetchAll()) === 10);

// ── a company ──
$db = sys_get_temp_dir() . '/desk-' . bin2hex(random_bytes(4)) . '.sqlite';
$p = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$p->exec((string) file_get_contents(__DIR__ . '/../database/schema.sql'));
foreach (default_permissions() as $role => $mods) {
    foreach ($mods as $mod) {
        $p->prepare('INSERT OR IGNORE INTO role_permissions (role, module) VALUES (?,?)')->execute([$role, $mod]);
    }
}
$ins = $p->prepare('INSERT INTO users (id, name, email, password_hash, role) VALUES (?,?,?,?,?)');
foreach ([[1, 'Administrator', 'a@t', 'admin'], [2, 'ridwan', 'r@t', 'sales_manager'], [3, 'rian', 'ri@t', 'sales'], [4, 'angga', 'an@t', 'sales'],
          [5, 'nasya', 'n@t', 'sales_assistant'], [6, 'tania', 't@t', 'manager']] as [$id, $n, $m, $r]) {
    $ins->execute([$id, $n, $m, 'x', $r]);
}
Hr::migrate_users($p);
$emp = fn(string $u) => (int) $p->query('SELECT employee_id FROM users WHERE name = ' . $p->quote($u))->fetchColumn();
foreach (['ridwan', 'rian', 'angga'] as $u) {
    $p->prepare("UPDATE employees SET attendance_mode = 'visit', department = 'sales' WHERE id = ?")->execute([$emp($u)]);
}
$p->prepare("UPDATE employees SET attendance_mode = NULL WHERE id IN (?, ?)")->execute([$emp('nasya'), $emp('tania')]);
$RI = $emp('rian');
$AN = $emp('angga');
$RW = $emp('ridwan');

$p->exec("INSERT INTO customers (id, name, phone, owner, industry) VALUES (1, 'Toko Rian Satu', '0812-1000-0001', 'rian', 'signage'), (2, 'Toko Angga Dua', '0812-2000-0002', 'angga', 'signage'),
          (3, 'Toko Rian Lama', NULL, 'Rian', 'aluminium_shop')");
$p->exec("INSERT INTO customer_insights (customer_id, computed_on, in_a, in_b, last_order_date, days_since, avg_interval, order_count, total_amount, top_specs, last_items) VALUES
          (1, '{$today}', 1, 0, '{$ago(40)}', 40, 35, 4, 12000000, 'SJ8010 3.0*0.06 ×20 / SJ8001 4.0*0.21 ×5', 'SJ8010 3.0*0.06 ×20'),
          (2, '{$today}', 1, 0, '{$ago(30)}', 30, 28, 2, 3000000, 'SJ8001 4.0*0.21 ×12', NULL),
          (3, '{$today}', 0, 1, '{$ago(200)}', 200, 60, 1, 900000, NULL, NULL)");
$p->exec("INSERT INTO orders (id, order_no, customer_id, customer_name, submitter, status, created_at) VALUES
          (1, '9001/AMI-CO/11/26', 1, 'Toko Rian Satu', 'rian', 'approved', '{$ago(60)} 10:00:00'), (2, '9002/AMI-CO/11/26', 2, 'Toko Angga Dua', 'angga', 'approved', '{$ago(60)} 10:00:00')");
$p->exec("INSERT INTO invoices (invoice_no, order_id, customer, subtotal, ppn, total, amount_paid, invoice_date, due_date) VALUES
          ('INV-R1', 1, 'Toko Rian Satu', 900000, 100000, 1000000, 200000, '{$ago(60)}', '{$ago(30)}'),
          ('INV-A1', 2, 'Toko Angga Dua', 4500000, 500000, 5000000, 0, '{$ago(60)}', '{$ago(30)}')");
$pi = $p->prepare('INSERT INTO prospects (id, name, category, region, priority, phone, lat, lng) VALUES (?,?,?,?,?,?,?,?)');
for ($i = 1; $i <= 34; $i++) {
    $pi->execute([$i, "Prospek {$i}", $i % 2 ? 'Advertising' : 'Toko Aluminium & Kaca', 'Jakarta Barat', 100 - $i, sprintf('0813-7700-%04d', $i), -6.15 - $i / 1000, 106.75]);
}
$p->exec("INSERT INTO prospects (id, name, category, region, phone) VALUES (40, 'Penawaran Lama', 'Advertising', 'Jakarta Utara', '021-5550-4040')");
$p->exec("INSERT INTO prospects (id, name, category, region, phone, is_customer) VALUES (41, 'Sudah Pelanggan', 'Advertising', 'Jakarta Utara', '0813-9999-0041', 1)");
$p->prepare("INSERT INTO visits (visit_no, employee_id, visited_at, target_type, prospect_id, outcome, note, competitor_brand, competitor_price) VALUES ('KV-1', ?, ?, 'prospect', 40, 'penawaran', 'minta harga 3mm, pakai Seven', 'Seven', 175000)")
    ->execute([$RI, $ago(10) . ' 10:00:00']);
$p->prepare("INSERT INTO visits (visit_no, employee_id, visited_at, target_type, customer_id, outcome, note) VALUES ('KV-2', ?, ?, 'customer', 1, 'berminat', 'ada proyek kanopi bulan depan')")
    ->execute([$RI, $today . ' 09:00:00']);
$perms = [];
foreach ($p->query('SELECT role, module FROM role_permissions') as $r) {
    $perms[$r['role']][] = $r['module'];
}
$GLOBALS['permissions'] = $perms;
$as = function (int $uid) use ($p): void {
    $GLOBALS['auth'] = new AuthStub($p->query("SELECT * FROM users WHERE id = {$uid}")->fetch());
};

// ── who ──
$as(3);
ok('a field salesperson has a desk; their own', Desk::can_open($p) && (int) Desk::target($p, 0)[0]['id'] === $RI && Desk::target($p, 0)[1] === false);
ok('…asking for someone else\'s desk still shows their own', (int) Desk::target($p, $AN)[0]['id'] === $RI);
$as(5);
ok('a sales assistant (no visit mode, no 看全部拜访) has none', !Desk::can_open($p));
$as(6);
ok('the general manager (visits_all) may open anyone\'s desk, read-only', Desk::can_open($p) && Desk::target($p, 0) === null && Desk::target($p, $RI)[1] === true);

// ── today: the four lists, only mine ──
$names = Desk::names($p, $RI);
$L = Desk::lists($p, $cfgFull, $RI, $names, $today);
ok('报价没跟: my quotation of 10 days ago with nothing since', $L['pending']['count'] === 1 && $L['pending']['rows'][0]['name'] === 'Penawaran Lama' && $L['pending']['rows'][0]['days'] === 10);
ok('该回访 / 快流失: my A and B customers (owner written "Rian" counts), not angga\'s', array_column($L['a']['rows'], 'name') === ['Toko Rian Satu']
    && array_column($L['b']['rows'], 'name') === ['Toko Rian Lama']);
ok('待收款: my overdue invoices per customer, not angga\'s', count($L['overdue']['rows']) === 1 && $L['overdue']['rows'][0]['name'] === 'Toko Rian Satu' && (float) $L['overdue']['rows'][0]['amount'] === 800000.0);
$S = Desk::summary($p, $RI, $names, $today);
ok('top line: visits this week', $S['week'] >= 1);

// ── claiming ──
$as(3);
$res = [];
for ($i = 1; $i <= 31; $i++) {
    $res[] = Desk::claim($p, $cfgFull, $i, $RI, 'rian');
}
ok('ACCEPTANCE: 30 claims go through, the 31st is refused (cap)', count(array_filter($res, fn($r) => $r === '')) === 30 && $res[30] === 'desk_err_cap'
    && Desk::claimed_count($p, $RI) === 30 && (int) $p->query('SELECT COUNT(*) FROM prospects WHERE claimed = 1')->fetchColumn() === 30);
ok('claims are audited (visits / claim)', (int) $p->query("SELECT COUNT(*) FROM audit_log WHERE module = 'visits' AND action = 'claim'")->fetchColumn() === 30);
$second = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$a1 = Desk::claim($p, $cfgFull, 32, $AN, 'angga');
$a2 = Desk::claim($second, $cfgFull, 32, $RW, 'ridwan');
ok('ACCEPTANCE: two people claim the same store — exactly one wins', $a1 === '' && $a2 === 'desk_err_taken' && (int) $p->query('SELECT assigned_to FROM prospects WHERE id = 32')->fetchColumn() === $AN);
ok('a customer or a store already held cannot be claimed', Desk::claim($p, $cfgFull, 41, $AN, 'angga') === 'desk_err_taken' && Desk::claim($p, $cfgFull, 1, $AN, 'angga') === 'desk_err_taken');
ok('I cannot give back someone else\'s store', !Desk::release($p, 1, $AN, 'angga') && (int) $p->query('SELECT assigned_to FROM prospects WHERE id = 1')->fetchColumn() === $RI);
ok('my own store goes back to the pool, audited', Desk::release($p, 30, $RI, 'rian') && $p->query('SELECT assigned_to FROM prospects WHERE id = 30')->fetchColumn() === null
    && (int) $p->query("SELECT COUNT(*) FROM audit_log WHERE action = 'release'")->fetchColumn() === 1);

// ── nightly release ──
$p->prepare('UPDATE prospects SET assigned_at = ? WHERE id IN (1, 2)')->execute([$ago(31) . ' 08:00:00']);
$p->prepare("INSERT INTO visits (visit_no, employee_id, visited_at, target_type, prospect_id, outcome) VALUES ('KV-3', ?, ?, 'prospect', 2, 'berminat')")->execute([$RI, $ago(20) . ' 10:00:00']);
$p->prepare("UPDATE prospects SET assigned_to = ?, assigned_at = ?, claimed = 0 WHERE id = 33")->execute([$AN, $ago(90) . ' 08:00:00']);   // a manager's assignment
$p->prepare('UPDATE prospects SET assigned_at = ? WHERE id = 3')->execute([$ago(29) . ' 08:00:00']);
$out = Desk::auto_release($p, $cfgFull, $today);
ok('ACCEPTANCE: claimed 31 days ago and not visited → back to the pool overnight, audited', $out === [1] && $p->query('SELECT assigned_to FROM prospects WHERE id = 1')->fetchColumn() === null
    && (int) $p->query("SELECT COUNT(*) FROM audit_log WHERE action = 'release' AND entity_id = 1 AND detail LIKE '%夜间自动放回%'")->fetchColumn() === 1);
ok('…visited by me since the claim → kept; 29 days → kept; a manager\'s assignment → never auto-released',
    (int) $p->query('SELECT assigned_to FROM prospects WHERE id = 2')->fetchColumn() === $RI && (int) $p->query('SELECT assigned_to FROM prospects WHERE id = 3')->fetchColumn() === $RI
    && (int) $p->query('SELECT assigned_to FROM prospects WHERE id = 33')->fetchColumn() === $AN);
ok('nightly runs the step', str_contains((string) file_get_contents(__DIR__ . '/../tools/nightly.php'), 'desk_release.php'));
$mine = Desk::my_prospects($p, $cfgFull, $RI, $today);
$byId = array_column($mine, null, 'id');
ok('my prospects: days left before a self-claim goes back; visited ones have none', $byId[3]['days_left'] === 1 && $byId[2]['days_left'] === null && !isset($byId[1]));

// ── brief ──
$as(3);
$self = Desk::self($p);
ok('ACCEPTANCE: the brief of someone else\'s customer is refused; mine and pool stores are open', !Desk::can_brief($p, 'customer', 2, $self) && Desk::can_brief($p, 'customer', 1, $self)
    && Desk::can_brief($p, 'customer', 3, $self) && Desk::can_brief($p, 'prospect', 30, $self) && !Desk::can_brief($p, 'prospect', 32, $self));
$F = Desk::facts($p, 'customer', 1, $today);
ok('customer facts by rule: last purchase, interval, 12 months, specs, visits, overdue', $F['last_purchase'] === $ago(40) && $F['usual_interval_days'] === 35 && $F['orders_12m'] === 4
    && $F['top_specs'] !== null && $F['visits'][0]['talk'] === 'ada proyek kanopi bulan depan' && $F['overdue']['amount'] === 800000.0);
$PF = Desk::facts($p, 'prospect', 40, $today);
ok('prospect facts: kind, visits with brand and price, similar customers who bought and their specs', $PF['store_kind'] === 'signage' && $PF['visits'][0]['brand'] === 'Seven'
    && $PF['similar']['customers'] === 2 && $PF['similar']['top_specs'][0] === 'SJ8010 3.0*0.06');
$off = $cfgFull;
$off['ai']['key'] = '';
$g = Desk::generate($p, $off, $F, 'id', $RI, 'rian');
ok('ACCEPTANCE: AI off → no call, the facts stand alone', $g['status'] === 'off' && (int) $p->query('SELECT COUNT(*) FROM ai_calls')->fetchColumn() === 0);

$on = $cfgFull;
$on['ai']['key'] = 'sk-test';
$on['ai']['retries'] = 0;
$sent = [];
Claude::$sleep = function (float $s): void {};
Claude::$http = function (string $url, string $body, array $headers) use (&$sent): array {
    $sent[] = $body;
    $ans = ['focus' => 'Tindak lanjuti proyek kanopi; tawarkan SJ8010 3 mm.', 'bring' => ['Katalog', 'Sample SJ8010'], 'ask' => ['Kapan proyek mulai?'], 'caution' => 'Ada tunggakan Rp 800.000.'];
    return [200, json_encode(['model' => 'claude-opus-5-5', 'content' => [['type' => 'text', 'text' => json_encode($ans)]], 'stop_reason' => 'end_turn',
                              'usage' => ['input_tokens' => 500, 'output_tokens' => 120]]), []];
};
$g1 = Desk::generate($p, $on, $F, 'id', $RI, 'rian');
$g2 = Desk::generate($p, $on, $F, 'id', $RI, 'rian');
ok('ACCEPTANCE: generated once; opened again with the same facts → reused, no second call', $g1['status'] === 'ok' && $g2['status'] === 'cached' && count($sent) === 1
    && $g2['data']['focus'] === $g1['data']['focus'] && (int) $p->query("SELECT COUNT(*) FROM ai_calls WHERE task_type = 'visit_brief'")->fetchColumn() === 1);
$req = json_decode($sent[0], true);
$userMsg = (string) $req['messages'][0]['content'];
ok('the model gets store name, numbers and visit notes in the asked language — no phone, address or tax data', str_contains($userMsg, 'Toko Rian Satu') && str_contains($userMsg, 'Indonesian')
    && !str_contains($userMsg, '0812') && !str_contains($userMsg, 'phone') && !str_contains($userMsg, 'npwp'));
$g3 = Desk::generate($p, $on, $F, 'zh', $RI, 'rian');
ok('another language is its own brief (one more call)', $g3['status'] === 'ok' && count($sent) === 2);

// ── SW-01b: the cache key leaves out what drifts by itself ──
ok('SW-01b: the brief prompt is v2 — dates, not day counts', str_contains((string) json_encode($req['system'] ?? ''), 'cite the date of the last purchase')
    && AiTask::prompt('visit_brief')[1] === 2 && is_file(__DIR__ . '/../prompts/visit_brief_v1.txt'));
$p->exec("INSERT INTO customers (id, name, owner, industry) VALUES (4, 'Toko Rian Empat', 'rian', 'signage')");
$p->exec("INSERT INTO orders (id, order_no, customer_id, customer_name, submitter, status, created_at) VALUES (4, '9004/AMI-CO/11/26', 4, 'Toko Rian Empat', 'rian', 'approved', '{$ago(20)} 10:00:00')");
$p->exec("INSERT INTO customer_insights (customer_id, computed_on, last_order_date, days_since, avg_interval, order_count, total_amount, top_specs) VALUES
          (4, '{$today}', '{$ago(20)}', 20, 30, 3, 6000000, 'SJ8010 3.0*0.06 ×20')");
$daysOn = fn(int $d) => $p->exec("UPDATE customer_insights SET days_since = {$d} WHERE customer_id = 4");   // what the nightly recompute does
$h4 = fn() => Desk::facts_hash(Desk::facts($p, 'customer', 4, $today));
$h0 = $h4();
$g4 = Desk::generate($p, $on, Desk::facts($p, 'customer', 4, $today), 'id', $RI, 'rian');
$calls4 = (int) $p->query("SELECT COUNT(*) FROM ai_calls WHERE task_type = 'visit_brief'")->fetchColumn();
$daysOn(21);
$h1 = $h4();
$daysOn(23);
$h3 = $h4();
$g4b = Desk::generate($p, $on, Desk::facts($p, 'customer', 4, $today), 'id', $RI, 'rian');
ok('ACCEPTANCE: a day or three later, nothing else changed → same key, the brief is reused, no new call', $g4['status'] === 'ok' && $h1 === $h0 && $h3 === $h0
    && $g4b['status'] === 'cached' && (int) $p->query("SELECT COUNT(*) FROM ai_calls WHERE task_type = 'visit_brief'")->fetchColumn() === $calls4);
ok('…the page still shows the real day count (only the key leaves it out)', Desk::facts($p, 'customer', 4, $today)['days_since_purchase'] === 23
    && !array_key_exists('days_since_purchase', Desk::hash_facts(Desk::facts($p, 'customer', 4, $today))));
$daysOn(30);
$h30 = $h4();
$daysOn(31);
$h31 = $h4();
$daysOn(32);
$h32 = $h4();
ok('ACCEPTANCE: the key changes once, the day the usual interval is passed; not again the day after', $h30 === $h0 && $h31 !== $h0 && $h32 === $h31);
$p->prepare("INSERT INTO visits (visit_no, employee_id, visited_at, target_type, customer_id, outcome, note) VALUES ('KV-9', ?, ?, 'customer', 4, 'berminat', 'minta sample')")->execute([$RI, $today . ' 11:00:00']);
$hVisit = $h4();
$p->exec("INSERT INTO invoices (invoice_no, order_id, customer, subtotal, ppn, total, amount_paid, invoice_date, due_date) VALUES ('INV-R4', 4, 'Toko Rian Empat', 900000, 100000, 1000000, 0, '{$ago(20)}', '{$ago(5)}')");
$hDebt = $h4();
$p->exec("UPDATE customer_insights SET last_order_date = '{$today}', days_since = 0, order_count = 4 WHERE customer_id = 4");
$hOrder = $h4();
ok('ACCEPTANCE: a new visit, a new overdue invoice, a new order → the key changes each time', $hVisit !== $h32 && $hDebt !== $hVisit && $hOrder !== $hDebt);
$hp = fn() => Desk::facts_hash(Desk::facts($p, 'prospect', 40, $today));
$hp0 = $hp();
$similar0 = Desk::facts($p, 'prospect', 40, $today)['similar'];
$p->exec("INSERT INTO customers (id, name, owner, industry) VALUES (5, 'Reklame Baru', 'angga', 'signage')");
$p->exec("INSERT INTO customer_insights (customer_id, computed_on, order_count, total_amount, top_specs) VALUES (5, '{$today}', 1, 500000, NULL)");
$similar1 = Desk::facts($p, 'prospect', 40, $today)['similar'];
ok('ACCEPTANCE: prospect — one more similar customer bought, top three specs unchanged → same key', $similar1['customers'] === $similar0['customers'] + 1
    && $similar1['top_specs'] === $similar0['top_specs'] && $hp() === $hp0);

// ── pages (as the logged-in users) ──
$harness = __DIR__ . '/support/run_controller.php';
if (function_exists('exec') && is_file($harness)) {
    $run = function (int $uid, string $action, array $get = [], ?array $post = null) use ($db, $harness): array {
        $args = [PHP_BINARY, $harness, $db, 'desk', $action, json_encode($get ?: new stdClass()), json_encode(['id' => $uid, 'real' => true]), $post === null ? '' : json_encode($post)];
        $out = [];
        exec(implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out);
        $html = implode("\n", $out);
        preg_match('/<!--FLASH:(.*?)-->/s', $html, $fm);
        return [$html, json_decode($fm[1] ?? '[]', true) ?: []];
    };
    [$h] = $run(3, 'index');
    ok('ACCEPTANCE: rian\'s desk shows his lists and prospects, nothing of angga\'s', str_contains($h, 'Toko Rian Satu') && str_contains($h, 'Toko Rian Lama') && str_contains($h, 'Penawaran Lama')
        && str_contains($h, 'Prospek 2') && !str_contains($h, 'Toko Angga Dua') && !str_contains($h, 'Prospek 32') && !str_contains($h, 'PHP:'), substr($h, 0, 300));
    ok('…a claimed store shows its phone and a WhatsApp button with the opener', str_contains($h, '0813-7700-0002') && str_contains($h, 'https://wa.me/6281377000002?text=')
        && str_contains($h, rawurlencode('Prospek 2')) && str_contains($h, 'r=desk.release'));
    [$pool] = $run(3, 'prospects');
    $p->exec("UPDATE prospects SET priority = '88' WHERE id = 31");   // imported as text: still sorts as a number
    $poolRows = Desk::pool($p, ['q' => '', 'region' => '', 'category' => ''])['rows'];
    ok('pool order: priority as a number, best first', (int) $poolRows[0]['id'] === 1 && (int) $poolRows[1]['id'] === 31 && (int) $poolRows[2]['id'] === 30, json_encode(array_column(array_slice($poolRows, 0, 3), 'priority')));
    ok('ACCEPTANCE: the pool shows unclaimed stores without phone numbers, with 我来跟', str_contains($pool, 'Prospek 1') && !str_contains($pool, '0813-7700-0001')
        && !str_contains($pool, 'Prospek 32') && !str_contains($pool, 'Sudah Pelanggan') && str_contains($pool, 'r=desk.claim'));
    [$h2] = $run(3, 'index', ['emp' => $AN]);
    ok('rian asking for angga\'s desk gets his own', !str_contains($h2, 'Toko Angga Dua') && str_contains($h2, 'Toko Rian Satu'));
    [, $fl] = $run(3, 'brief', ['kind' => 'customer', 'id' => 2]);
    ok('ACCEPTANCE (page): angga\'s customer brief is refused for rian', ($fl[0]['type'] ?? '') === 'error' && ($fl[0]['message'] ?? '') === I18N['zh']['desk_no_access'], json_encode($fl));
    [$b] = $run(3, 'brief', ['kind' => 'customer', 'id' => 3]);
    ok('ACCEPTANCE (page): with AI off the facts show and say so', str_contains($b, 'Toko Rian Lama') && str_contains($b, I18N['zh']['desk_f_last_buy']) && str_contains($b, I18N['zh']['desk_ai_off']));
    $calls = (int) $p->query('SELECT COUNT(*) FROM ai_calls')->fetchColumn();
    [$b1] = $run(3, 'brief', ['kind' => 'customer', 'id' => 1]);
    ok('ACCEPTANCE (page): a brief generated before opens with its suggestion and no new call', str_contains($b1, 'ada proyek kanopi bulan depan') && str_contains($b1, 'Tindak lanjuti proyek kanopi')
        && (int) $p->query('SELECT COUNT(*) FROM ai_calls')->fetchColumn() === $calls);
    [, $fl] = $run(5, 'index');
    ok('a sales assistant cannot open a desk', ($fl[0]['message'] ?? '') === I18N['zh']['desk_no_access']);
    [$m] = $run(6, 'index', ['emp' => $RI]);
    ok('ACCEPTANCE: the general manager sees rian\'s desk, read-only: no WhatsApp, no release', str_contains($m, 'Toko Rian Satu') && str_contains($m, 'Prospek 2')
        && str_contains($m, sprintf(I18N['zh']['desk_viewing'], 'rian')) && !str_contains($m, 'r=desk.release') && !str_contains($m, 'wa.me/'));
    [$mp] = $run(6, 'prospects');
    [, $fl] = $run(6, 'claim', [], ['id' => 31]);
    ok('ACCEPTANCE: …and in the pool no 我来跟; a claim posted anyway is refused', !str_contains($mp, 'r=desk.claim') && ($fl[0]['type'] ?? '') === 'error'
        && $p->query('SELECT assigned_to FROM prospects WHERE id = 31')->fetchColumn() === null);
    [$rw] = $run(2, 'index', ['emp' => $RI]);
    ok('the sales manager who also visits switches to rian read-only, and has his own desk too', str_contains($rw, sprintf(I18N['zh']['desk_viewing'], 'rian')) && !str_contains($rw, 'wa.me/')
        && str_contains($run(2, 'index')[0], I18N['zh']['desk_mine']));
    [$lay] = $run(3, 'index');
    ok('sidebar: 我的工作台 for the salesperson', str_contains($lay, 'r=desk.index') && str_contains($lay, I18N['zh']['nav_desk']));

    // a reassignment in 潜客 is not a self-claim. OR-01: the sales manager needs 'assign' for it.
    $args = [PHP_BINARY, $harness, $db, 'visits', 'assign', '{}', json_encode(['id' => 2, 'real' => true]), json_encode(['ids' => ['2'], 'employee_id' => (string) $AN])];
    exec(implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1');
    ok('OR-01: the sales manager (visits_all, no assign) cannot reassign in 潜客', (int) $p->query('SELECT assigned_to FROM prospects WHERE id = 2')->fetchColumn() === $RI);
    $p->exec("INSERT OR IGNORE INTO role_permissions (role, module) VALUES ('sales_manager', 'assign')");
    exec(implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1');
    $p->exec("DELETE FROM role_permissions WHERE role = 'sales_manager' AND module = 'assign'");
    ok('潜客 page reassignment once assign is ticked: claimed = 0 (no auto-release)', (int) $p->query('SELECT assigned_to FROM prospects WHERE id = 2')->fetchColumn() === $AN
        && (int) $p->query('SELECT claimed FROM prospects WHERE id = 2')->fetchColumn() === 0);
}

Claude::$http = $savedHttp;
Claude::$sleep = $savedSleep;
$GLOBALS['auth'] = $savedAuth;
$GLOBALS['permissions'] = $savedPerms;
@unlink($db);
