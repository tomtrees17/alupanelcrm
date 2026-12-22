<?php

// ── UI-01 字号可调 + 连续审批 (docs/任务卡-字号与连续审批.md) ──
// Font size per account (screen only, standard = page unchanged); at the manager
// stage of orders and requests: straight on to the next one after 通过 / 退回, and
// 批量通过 that runs the single approval per item (checks, audit, notifications).

(function (): void {
    // ── in-process: the pure parts ──
    ok('UI-01 font: standard is the default and puts no class on <html>', FontSize::of(null) === 'std' && FontSize::html_class(['font_size' => 'std']) === ''
        && FontSize::html_class([]) === '' && FontSize::html_class(['font_size' => 'nonsense']) === '');
    ok('UI-01 font: 大 / 特大 map to fs-lg / fs-xl (16px / 18px over 14px)', FontSize::html_class(['font_size' => 'lg']) === 'fs-lg' && FontSize::html_class(['font_size' => 'xl']) === 'fs-xl'
        && abs(FontSize::SIZES['lg'] * 14 - 16) < 0.001 && abs(FontSize::SIZES['xl'] * 14 - 18) < 0.001);
    $q = [9, 7, 5, 3];   // newest first, as the list
    ok('UI-01 queue: next follows list order, prev goes back, both wrap round', ApprovalQueue::step($q, 7) === 5 && ApprovalQueue::step($q, 7, 'prev') === 9
        && ApprovalQueue::step($q, 3) === 9 && ApprovalQueue::step($q, 9, 'prev') === 3);
    ok('UI-01 queue: from one already handled (left the queue) next is the one after it', ApprovalQueue::step([9, 5, 3], 7) === 5 && ApprovalQueue::step([9], 7) === 9
        && ApprovalQueue::step([], 7) === null && ApprovalQueue::step([7], 7) === null);
    ok('UI-01 queue: position 2 / 4', ApprovalQueue::position($q, 7) === ['pos' => 2, 'total' => 4] && ApprovalQueue::position($q, 8) === null);
    ok('UI-01 list: 现款 / 账期 and DD-MM-YYYY HH:MM', ApprovalQueue::pay_label('CBD', 0) === '现款 · CBD' && ApprovalQueue::pay_label('custom', 30) === '账期 30 天'
        && ApprovalQueue::dmy_hm('2026-12-22 09:58:12') === '22-12-2026 09:58' && ApprovalQueue::clean_ids(['3', 3, 'x', -1, 0, 4]) === [3, 4]);

    $css = (string) file_get_contents(__DIR__ . '/../public/assets/css/app.css');
    $printCss = (string) file_get_contents(__DIR__ . '/../public/assets/css/print.css');
    $printViews = implode('', array_map('file_get_contents', glob(__DIR__ . '/../views/print/*.php') ?: []));
    $screen = preg_match('/@media screen \{(.*?)\n\}/s', $css, $mm) ? $mm[1] : '';
    ok('UI-01 font: zoom only inside @media screen; print.css and the invoice / DO / CO pages untouched', str_contains($screen, 'html.fs-lg .content { zoom: 1.142857; }')
        && str_contains($screen, 'html.fs-xl .content { zoom: 1.285714; }') && substr_count($css, 'zoom:') === 2 && !preg_match('/zoom/i', $printCss) && !str_contains($printViews, 'FontSize') && !str_contains($printViews, 'fs-') && !str_contains($printViews, 'app.css'));

    // ── through the controllers ──
    $harness = __DIR__ . '/support/run_controller.php';
    if (!function_exists('exec') || !is_file($harness)) {
        return;
    }
    $db = sys_get_temp_dir() . '/ui01-' . bin2hex(random_bytes(4)) . '.sqlite';
    $p = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $p->exec((string) file_get_contents(__DIR__ . '/../database/schema.sql'));
    foreach (default_permissions() as $role => $mods) {
        foreach ($mods as $mod) {
            $p->prepare('INSERT OR IGNORE INTO role_permissions (role, module) VALUES (?,?)')->execute([$role, $mod]);
        }
    }
    foreach (['sales', 'sales_manager', 'warehouse'] as $role) {   // as in production: everyone may open 行政审批
        $p->prepare('INSERT OR IGNORE INTO role_permissions (role, module) VALUES (?,?)')->execute([$role, 'approvals']);
    }
    $ins = $p->prepare('INSERT INTO users (id, name, email, password_hash, role, phone) VALUES (?,?,?,?,?,?)');
    foreach ([[1, 'Administrator', 'admin'], [2, 'liuxian', 'warehouse'], [3, 'angga', 'sales'], [4, 'nasya', 'sales_assistant'], [5, 'Mutiara Farianda', 'finance_manager'],
              [6, 'tania', 'manager'], [7, 'ridwan', 'sales_manager'], [8, 'rian', 'sales_manager'], [9, 'antonni', 'finance_assistant']] as [$id, $n, $r]) {
        $ins->execute([$id, $n, $n . '@t', 'x', $r, '62812000000' . $id]);
    }
    $p->exec("INSERT INTO customers (id, name, owner) VALUES (1, 'Toko Angga', 'angga')");
    $p->exec("INSERT INTO products (id, sku, name, spec, stock, reserved, min_stock, price) VALUES (1, 'SJ8001', 'Putih', '3.0*0.06背涂', 5000, 0, 0, 150000)");
    $addOrder = function (int $id, string $status, int $qty = 10, string $term = 'CBD', int $days = 0) use ($p): void {
        $p->prepare("INSERT INTO orders (id, order_no, customer_id, customer_name, company, submitter, created_by, status, payment_term, custom_days, price_basis, shipping_cost, created_at)
                     VALUES (?, ?, 1, 'Toko Angga', 'CV Angga', 'angga', 'nasya', ?, ?, ?, 'incl', 50000, '2026-12-20 08:00:00')")
          ->execute([$id, sprintf('%04d/AMI-CO/12/26', 8000 + $id), $status, $term, $days]);
        $p->prepare("INSERT INTO order_items (order_id, product_id, sku, spec, color, size, qty, price) VALUES (?, 1, 'SJ8001', '3.0*0.06背涂', 'Putih', '1220X2440', ?, 150000)")->execute([$id, $qty]);
        $p->prepare("INSERT INTO audit_log (created_at, user_name, module, action, entity, entity_id, label, detail) VALUES ('2026-12-21 09:30:00', 'nasya', 'orders', 'submit', 'order', ?, '', '')")->execute([$id]);
    };
    foreach ([1, 2, 3] as $id) {
        $addOrder($id, 'pending_mgr');
    }
    $p = null;

    $run = function (int $uid, string $ctl, string $action, array $get = [], ?array $post = null, ?array $session = null) use ($db, $harness): string {
        $args = [PHP_BINARY, $harness, $db, $ctl, $action, json_encode($get ?: new stdClass()), json_encode($uid ? ['id' => $uid, 'real' => true] : new stdClass()),
                 $post === null ? '' : json_encode($post)];
        if ($session !== null) {
            $args[] = json_encode($session, JSON_UNESCAPED_UNICODE);
        }
        $out = [];
        exec(implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out);
        return implode("\n", $out);
    };
    $q = fn() => new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $flash = function (string $out): array {
        return preg_match('/<!--FLASH:(.*?)-->/s', $out, $m) ? array_column((array) json_decode($m[1], true), 'message') : [];
    };
    $aq = fn(string $out): array => preg_match('/<!--AQ:(.*?)-->/s', $out, $m) ? (array) json_decode($m[1], true) : [];
    $status = fn(int $id, string $t = 'orders') => (string) $q()->query("SELECT status FROM {$t} WHERE id = {$id}")->fetchColumn();
    $count = fn(string $sql) => (int) $q()->query($sql)->fetchColumn();
    $ono = fn(int $id) => sprintf('%04d/AMI-CO/12/26', 8000 + $id);

    // ── 1. 字号 ──
    $h0 = $run(1, 'orders', 'index');
    ok('UI-01 font: an account that never chose one gets <html> exactly as before', str_contains($h0, '<html lang="zh-CN">') && !str_contains($h0, 'fs-lg'));
    ok('UI-01 font: the switch sits in the personal menu, three sizes, one click each (a POST button)', substr_count($h0, 'name="size" value="') === 3
        && str_contains($h0, 'r=account.font_size') && str_contains($h0, '>标准</button>') && str_contains($h0, '>特大</button>'));
    $run(1, 'account', 'font_size', [], ['size' => 'lg']);
    $acc = $q()->query("SELECT detail FROM audit_log WHERE module = 'account' AND action = 'update' AND entity_id = 1")->fetchColumn();
    ok('UI-01 font: 大 saved on the admin account, audited', $q()->query('SELECT font_size FROM users WHERE id = 1')->fetchColumn() === 'lg' && $acc === '字号: 标准 → 大', (string) $acc);
    $h1 = $run(1, 'orders', 'index');   // a new process = a new session: as after logging in again
    $h6 = $run(6, 'orders', 'index');
    ok('UI-01 font: logged in again still 大; another account still 标准', str_contains($h1, '<html lang="zh-CN" class="fs-lg">') && str_contains($h1, 'value="lg" aria-pressed="true"')
        && str_contains($h6, '<html lang="zh-CN">') && $q()->query('SELECT font_size FROM users WHERE id = 6')->fetchColumn() === 'std');
    $run(1, 'account', 'font_size', [], ['size' => 'huge']);
    ok('UI-01 font: an unknown size changes nothing', $q()->query('SELECT font_size FROM users WHERE id = 1')->fetchColumn() === 'lg'
        && $count("SELECT COUNT(*) FROM audit_log WHERE module = 'account'") === 1);
    $hId = $run(1, 'orders', 'index', [], null, ['lang' => 'id']);
    ok('UI-01 font: Indonesian UI unaffected, the switch is translated', str_contains($hId, '<html lang="id" class="fs-lg">') && str_contains($hId, '>Terbesar</button>'));
    $run(1, 'account', 'font_size', [], ['size' => 'std']);

    // ── 2. 详情页批完进入下一单 (orders 3 → 2 → 1, newest first as the list) ──
    $s3 = $run(1, 'orders', 'show', ['id' => 3]);
    ok('UI-01 next: the first order shows 待审批 1 / 3 with 上一单 / 下一单 / 回列表', str_contains($s3, '待审批 1 / 3') && str_contains($s3, 'r=orders.aq_go&amp;from=3&amp;dir=next')
        && str_contains($s3, '回列表'));
    $o3 = $run(1, 'orders', 'approve', [], ['id' => 3, 'note' => '']);
    $f3 = $flash($o3);
    ok('UI-01 next: 通过 on #1 → pending_wh, and on to the next (the message names the order just done)', $status(3) === 'pending_wh'
        && ($f3[0] ?? '') === $ono(3) . '：经理已通过，进入仓库出货。' && ApprovalQueue::step(ApprovalQueue::order_ids($q()), 3) === 2, json_encode($f3, JSON_UNESCAPED_UNICODE));
    ok('UI-01 next: #2 now shows 待审批 1 / 2', str_contains($run(1, 'orders', 'show', ['id' => 2]), '待审批 1 / 2'));
    $o2 = $run(1, 'orders', 'reject', [], ['id' => 2, 'note' => 'harga salah']);
    ok('UI-01 next: 退回 moves on as well', $status(2) === 'draft' && str_starts_with($flash($o2)[0] ?? '', $ono(2) . '：'));
    $o1 = $run(1, 'orders', 'approve', [], ['id' => 1, 'note' => '']);
    ok('UI-01 next: after the last one, back to the list with 已全部处理', $status(1) === 'pending_wh' && in_array('待审批的单已全部处理。', $flash($o1), true), json_encode($flash($o1), JSON_UNESCAPED_UNICODE));
    $p = $q();
    $addOrder(20, 'pending_mgr', 99999);   // more than the stock
    $addOrder(21, 'pending_mgr');
    $p = null;
    $o20 = $run(1, 'orders', 'approve', [], ['id' => 20, 'note' => '']);
    ok('UI-01 next: when the approval does not go through (stock short) the approver stays on it', $status(20) === 'pending_mgr'
        && !in_array('待审批的单已全部处理。', $flash($o20), true) && !str_starts_with($flash($o20)[0] ?? '', $ono(20)), json_encode($flash($o20), JSON_UNESCAPED_UNICODE));
    $w = $run(2, 'orders', 'show', ['id' => 21]);
    ok('UI-01 next: no queue bar for the warehouse, sales manager or sales', !str_contains($w, 'aq-nav') && !str_contains($run(7, 'orders', 'show', ['id' => 21]), 'aq-nav')
        && !str_contains($run(3, 'orders', 'show', ['id' => 21]), 'aq-nav'));
    $p = $q();
    $p->exec('UPDATE orders SET status = \'draft\' WHERE id IN (20, 21)');
    $p = null;

    // ── 3. 批量通过 (orders) ──
    $p = $q();
    $addOrder(4, 'pending_mgr', 10);
    $addOrder(5, 'pending_mgr', 20, 'custom', 30);
    $addOrder(6, 'pending_mgr', 30, 'COD');
    $p = null;
    $li = $run(1, 'orders', 'index', ['status' => 'pending_mgr']);
    ok('UI-01 batch: the pending list has tick boxes, 全选, 批量通过 and the decision figures', str_contains($li, 'id="aqForm"') && substr_count($li, 'name="ids[]"') === 3
        && str_contains($li, 'id="aqAll"') && str_contains($li, '>批量通过<') && str_contains($li, '总张数') && str_contains($li, '提交时间')
        && str_contains($li, '账期 30 天') && str_contains($li, '现款 · COD') && str_contains($li, '21-12-2026 09:30') && str_contains($li, 'Rp 3.050.000'));
    ok('UI-01 batch: the plain list (no status filter) is unchanged for the approver too', !str_contains($run(1, 'orders', 'index'), 'aqForm'));
    $cf = $run(1, 'orders', 'batch_confirm', [], ['ids' => [4, 5, 6]]);
    ok('UI-01 batch: a confirmation page first — 3 orders, total sheets and amount; nothing changed yet', str_contains($cf, '共 3 张单据') && str_contains($cf, '<strong>60</strong>')
        && str_contains($cf, 'Rp 9.150.000') && str_contains($cf, '确认通过 3 张') && $status(4) === 'pending_mgr' && $status(6) === 'pending_mgr');
    $aud0 = $count('SELECT MAX(id) FROM audit_log');
    $n0 = $count('SELECT COUNT(*) FROM notifications');
    $ba = $run(1, 'orders', 'batch_approve', [], ['ids' => [4, 5, 6]]);
    $res = $aq($ba)['orders'] ?? [];
    $newAudit = $q()->query("SELECT entity_id, action FROM audit_log WHERE id > {$aud0} ORDER BY id")->fetchAll();
    $ev = fn(string $e) => $count("SELECT COUNT(*) FROM notifications WHERE event = '{$e}' AND entity_id IN (4,5,6)");
    ok('UI-01 batch: all 3 → pending_wh, one audit line each, nothing else', $status(4) === 'pending_wh' && $status(5) === 'pending_wh' && $status(6) === 'pending_wh'
        && count($newAudit) === 3 && array_column($newAudit, 'action') === ['approve', 'approve', 'approve'], json_encode($newAudit));
    ok('UI-01 batch: notices and copies, 3 each — warehouse asked 3×, finance/GM/sales managers copied 3× each (not merged)', $ev('order_pending_wh') === 3
        && $count("SELECT COUNT(*) FROM notifications WHERE event = 'order_approved' AND entity_id IN (4,5,6) AND user_id = 7") === 3
        && $count("SELECT COUNT(*) FROM notifications WHERE event = 'order_approved' AND entity_id IN (4,5,6) AND user_id = 5") === 3
        && $ev('order_approved') === 15 && $count('SELECT COUNT(*) FROM notifications') - $n0 === 18
        && $count("SELECT COUNT(*) FROM notifications WHERE entity_id IN (4,5,6) AND user_id = 1") === 0);
    ok('UI-01 batch: per-order messages go to the result page, not piled up as banners', $flash($ba) === [] && count($res) === 3 && count(array_filter($res, fn($r) => $r['ok'])) === 3);
    $rp = $run(1, 'orders', 'batch_result', [], null, ['aq_result' => ['orders' => $res]]);
    ok('UI-01 batch: result page 成功 3 单，失败 0 单', str_contains($rp, '成功 3 单，失败 0 单') && str_contains($rp, $ono(5)));

    // ── 4. one already approved by someone else ──
    $p = $q();
    foreach ([7, 8, 9] as $id) {
        $addOrder($id, 'pending_mgr');
    }
    $p = null;
    $run(6, 'orders', 'approve', [], ['id' => 8, 'note' => '']);   // tania first, on her own
    $aud8 = $count("SELECT COUNT(*) FROM audit_log WHERE module = 'orders' AND action = 'approve' AND entity_id = 8");
    $res2 = $aq($run(1, 'orders', 'batch_approve', [], ['ids' => [7, 8, 9]]))['orders'] ?? [];
    $fail = array_values(array_filter($res2, fn($r) => !$r['ok']));
    ok('UI-01 race: 2 succeed, 1 fails with the reason; #8 not approved twice', count($res2) === 3 && count($fail) === 1 && (int) $fail[0]['id'] === 8
        && str_contains($fail[0]['why'], '待仓库出货') && str_contains($fail[0]['why'], 'tania') && $status(7) === 'pending_wh' && $status(9) === 'pending_wh'
        && $count("SELECT COUNT(*) FROM audit_log WHERE module = 'orders' AND action = 'approve' AND entity_id = 8") === $aud8
        && $q()->query('SELECT mgr_approver FROM orders WHERE id = 8')->fetchColumn() === 'tania', json_encode($res2, JSON_UNESCAPED_UNICODE));
    ok('UI-01 race: result page 成功 2 单，失败 1 单 with the reason', str_contains($r2 = $run(1, 'orders', 'batch_result', [], null, ['aq_result' => ['orders' => $res2]]), '成功 2 单，失败 1 单')
        && str_contains($r2, 'tania 已处理'));
    $p = $q();
    $addOrder(10, 'pending_mgr', 99999);
    $addOrder(11, 'pending_mgr');
    $p = null;
    $res3 = $aq($run(6, 'orders', 'batch_approve', [], ['ids' => [10, 11]]))['orders'] ?? [];
    ok('UI-01 batch: the usual checks still apply (stock short fails, the other passes); the GM may batch too', $status(10) === 'pending_mgr' && $status(11) === 'pending_wh'
        && !($res3[0]['ok'] ?? true) && ($res3[1]['ok'] ?? false) && $res3[0]['why'] !== '', json_encode($res3, JSON_UNESCAPED_UNICODE));
    $p = $q();
    $p->exec("UPDATE orders SET status = 'draft' WHERE id = 10");
    $addOrder(12, 'pending_mgr');
    $p = null;

    // ── 5. not for sales manager / sales / warehouse, not even by address ──
    $refused = true;
    foreach ([7 => 'sales_manager', 3 => 'sales', 2 => 'warehouse'] as $uid => $role) {
        $l = $run($uid, 'orders', 'index', ['status' => 'pending_mgr']);
        $b = $run($uid, 'orders', 'batch_approve', [], ['ids' => [12]]);
        $c = $run($uid, 'orders', 'batch_confirm', [], ['ids' => [12]]);
        $g = $run($uid, 'orders', 'aq_go', ['from' => 12]);
        $refused = $refused && !str_contains($l, 'aqForm') && !str_contains($l, '批量通过') && $status(12) === 'pending_mgr'
            && in_array('只有经理审批环节的审批人可以批量通过。', $flash($b), true) && in_array('只有经理审批环节的审批人可以批量通过。', $flash($c), true)
            && !str_contains($c, '确认通过') && in_array('只有经理审批环节的审批人可以批量通过。', $flash($g), true);
    }
    ok('UI-01 perm: sales manager / sales / warehouse see no 批量通过 and are refused at the address', $refused);

    // ── 6. 审批模块: the same at the manager stage ──
    $p = $q();
    $addReq = function (int $id, string $type, string $applicant, float $amount, string $status = 'pending_mgr') use ($p): void {
        $p->prepare("INSERT INTO admin_requests (id, req_no, type, applicant, title, destination, category, start_date, end_date, amount, status, created_at)
                     VALUES (?, ?, ?, ?, ?, 'Surabaya', '', '2026-12-23', '2026-12-24', ?, ?, '2026-12-20 10:00:00')")
          ->execute([$id, sprintf('RQ-2026-%03d', $id), $type, $applicant, 'Keperluan ' . $id, $amount, $status]);
        $p->prepare("INSERT INTO audit_log (created_at, user_name, module, action, entity, entity_id, label, detail) VALUES ('2026-12-21 11:15:00', ?, 'approvals', 'submit', 'request', ?, '', '')")->execute([$applicant, $id]);
    };
    $addReq(1, 'trip', 'angga', 500000);
    $addReq(2, 'leave', 'liuxian', 0);
    $addReq(3, 'expense', 'nasya', 750000);
    $p = null;
    $r3 = $run(1, 'approvals', 'show', ['id' => 3]);
    ok('UI-01 requests next: 待审批 1 / 3 on the newest', str_contains($r3, '待审批 1 / 3') && str_contains($r3, 'r=approvals.aq_go&amp;from=3&amp;dir=next'));
    $a3 = $run(1, 'approvals', 'approve', [], ['id' => 3, 'note' => '']);
    $a2 = $run(1, 'approvals', 'approve', [], ['id' => 2, 'note' => '']);
    $a1 = $run(1, 'approvals', 'approve', [], ['id' => 1, 'note' => '']);
    ok('UI-01 requests next: each approval moves on; after the third, 已全部处理', $status(3, 'admin_requests') === 'pending_fin' && $status(2, 'admin_requests') === 'approved'
        && $status(1, 'admin_requests') === 'approved' && str_starts_with($flash($a3)[0] ?? '', 'RQ-2026-003：') && str_starts_with($flash($a2)[0] ?? '', 'RQ-2026-002：')
        && in_array('待审批的单已全部处理。', $flash($a1), true), json_encode([$flash($a3), $flash($a1)], JSON_UNESCAPED_UNICODE));
    $p = $q();
    $addReq(4, 'expense', 'angga', 120000);
    $addReq(5, 'trip', 'nasya', 300000);
    $addReq(6, 'payment', 'liuxian', 2000000);
    $addReq(7, 'leave', 'tania', 0);   // the GM's own request
    $p = null;
    $la = $run(1, 'approvals', 'index', ['status' => 'pending_mgr']);
    $lt = $run(6, 'approvals', 'index', ['status' => 'pending_mgr']);
    ok('UI-01 requests batch: tick boxes with type / applicant / subject / amount / submitted; none on one\'s own request', substr_count($la, 'name="ids[]"') === 4
        && str_contains($la, '21-12-2026 11:15') && str_contains($la, 'Rp 2.000.000') && substr_count($lt, 'name="ids[]"') === 3 && !str_contains($lt, 'value="7" aria-label'));
    $ca = $run(1, 'approvals', 'batch_confirm', [], ['ids' => [4, 5, 6]]);
    ok('UI-01 requests batch: confirmation lists 3 and the total amount', str_contains($ca, '共 3 张单据') && str_contains($ca, 'Rp 2.420.000') && str_contains($ca, '确认通过 3 张')
        && $status(4, 'admin_requests') === 'pending_mgr');
    $ra0 = $count("SELECT COUNT(*) FROM audit_log WHERE module = 'approvals' AND action = 'approve'");
    $rn0 = $count('SELECT COUNT(*) FROM notifications');
    $resR = $aq($run(6, 'approvals', 'batch_approve', [], ['ids' => [4, 5, 6, 7]]))['requests'] ?? [];
    ok('UI-01 requests batch: 3 approved by the GM (one audit line, one notice each); her own one refused', $status(4, 'admin_requests') === 'pending_fin' && $status(5, 'admin_requests') === 'approved'
        && $status(6, 'admin_requests') === 'pending_fin' && $status(7, 'admin_requests') === 'pending_mgr'
        && $count("SELECT COUNT(*) FROM audit_log WHERE module = 'approvals' AND action = 'approve'") - $ra0 === 3 && $count('SELECT COUNT(*) FROM notifications') - $rn0 === 3
        && count(array_filter($resR, fn($r) => $r['ok'])) === 3 && !end($resR)['ok'] && end($resR)['why'] !== '', json_encode($resR, JSON_UNESCAPED_UNICODE));
    $refusedR = true;
    foreach ([7, 3, 2] as $uid) {
        $b = $run($uid, 'approvals', 'batch_approve', [], ['ids' => [7]]);
        $refusedR = $refusedR && in_array('只有经理审批环节的审批人可以批量通过。', $flash($b), true) && !str_contains($run($uid, 'approvals', 'index', ['status' => 'pending_mgr']), 'aqForm');
    }
    ok('UI-01 requests perm: sales manager / sales / warehouse refused, no tick boxes', $refusedR && $status(7, 'admin_requests') === 'pending_mgr');
    ok('UI-01 requests: finance\'s own step keeps its page as before (no queue bar, no batch on 待财务确认)', !str_contains($run(5, 'approvals', 'show', ['id' => 4]), 'aq-nav')
        && !str_contains($run(5, 'approvals', 'index', ['status' => 'pending_fin']), 'aqForm'));

    @unlink($db);
})();
