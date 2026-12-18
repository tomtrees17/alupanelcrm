<?php

// ── OR-01 分配权 (owner, 2026-12-18) ──
// Changing an existing customer's owner needs the 'assign' permission (none by
// default, admin always). Without it the owner is shown read-only on the edit
// form and a posted change is ignored while the rest of the edit saves.
// Entering an order is not a reassignment: a new customer created from an
// order still belongs to the salesperson picked on that order.

$harness = __DIR__ . '/support/run_controller.php';
if (function_exists('exec') && is_file($harness)) {
    $db = tempnam(sys_get_temp_dir(), 'asg');
    $f = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $f->exec((string) @file_get_contents(__DIR__ . '/../database/schema.sql'));
    $f->exec("INSERT INTO users (id, name, email, password_hash, role) VALUES
        (1, 'Admin', 'a@x', 'x', 'admin'), (2, 'ridwan', 'w@x', 'x', 'sales_manager'), (3, 'tania', 't@x', 'x', 'manager'),
        (4, 'nasya', 'n@x', 'x', 'sales_assistant'), (5, 'rian', 'r@x', 'x', 'sales'), (6, 'angga', 'g@x', 'x', 'sales')");
    foreach (default_permissions() as $role => $mods) {
        foreach ($mods as $mod) {
            $f->prepare('INSERT OR IGNORE INTO role_permissions (role, module) VALUES (?,?)')->execute([$role, $mod]);
        }
    }
    $f->exec("INSERT INTO customers (id, name, company, phone, owner, tag) VALUES (1, 'Toko Satu', '', '081100000001', 'rian', '潜在')");
    $f = null;
    $q = fn(string $sql) => (new PDO('sqlite:' . $db, null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]))->query($sql)->fetchAll();
    $run = function (int $uid, string $ctl, string $action, array $get, ?array $post) use ($db, $harness): array {
        $args = [PHP_BINARY, $harness, $db, $ctl, $action, json_encode($get ?: new stdClass()), json_encode(['id' => $uid, 'real' => true])];
        if ($post !== null) {
            $args[] = json_encode($post);
        }
        $out = [];
        exec(implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out);
        $html = implode("\n", $out);
        preg_match('/<!--FLASH:(.*?)-->/s', $html, $fm);
        return [$html, json_decode($fm[1] ?? '[]', true) ?: []];
    };
    $owner = fn() => (string) $q('SELECT owner FROM customers WHERE id = 1')[0]['owner'];
    $name = fn() => (string) $q('SELECT name FROM customers WHERE id = 1')[0]['name'];
    $edit = fn(int $uid, string $newName, string $newOwner) => $run($uid, 'customers', 'update', [], [
        'id' => '1', 'name' => $newName, 'company' => '', 'phone' => '081100000001', 'email' => '', 'city' => '', 'tag' => '潜在', 'value' => '0', 'note' => '', 'last_contact' => '', 'owner' => $newOwner,
    ]);
    $hasSelect = fn(string $h) => (bool) preg_match('/<select[^>]*name="owner"/', $h);

    // sales manager: no assign by default
    [$h] = $run(2, 'customers', 'edit', ['id' => 1], null);
    ok('sales manager: owner read-only on the edit form', !$hasSelect($h) && str_contains($h, 'value="rian" readonly'));
    $edit(2, 'Toko Satu A', 'angga');
    ok('sales manager: a posted owner change is ignored, the rest of the edit saves', $owner() === 'rian' && $name() === 'Toko Satu A');
    $lastDetail = fn() => (string) ($q("SELECT detail FROM audit_log WHERE action = 'update' ORDER BY id DESC LIMIT 1")[0]['detail'] ?? '');
    ok('OR-01: …and the audit line does not claim an owner change ("X → (空)")', !str_contains($lastDetail(), '负责销售') && str_contains($lastDetail(), '姓名'));

    // GM: none by default either
    $edit(3, 'Toko Satu B', 'angga');
    ok('GM without assign: owner unchanged', $owner() === 'rian' && $name() === 'Toko Satu B');
    (new PDO('sqlite:' . $db))->exec("INSERT INTO role_permissions (role, module) VALUES ('manager', 'assign')");
    [$h] = $run(3, 'customers', 'edit', ['id' => 1], null);
    $edit(3, 'Toko Satu B', 'angga');
    ok('GM once assign is ticked: owner selectable and changed, audited', $hasSelect($h) && $owner() === 'angga'
        && str_contains((string) ($q("SELECT detail FROM audit_log WHERE action = 'update' ORDER BY id DESC LIMIT 1")[0]['detail'] ?? ''), '负责销售'));

    // admin: always
    $edit(1, 'Toko Satu', 'rian');
    ok('admin: owner changed back', $owner() === 'rian');

    // salesperson on their own customer, and the sales assistant
    [$h] = $run(5, 'customers', 'edit', ['id' => 1], null);
    $edit(5, 'Toko Satu', 'angga');
    $edit(4, 'Toko Satu C', 'angga');
    ok('sales / sales assistant: owner read-only and unchanged, no false owner change in the audit', !$hasSelect($h) && $owner() === 'rian' && !str_contains($lastDetail(), '负责销售'));

    // a new customer from the customer form: the sales manager owns it (OR-01); the sales assistant and the GM pick
    $new = fn(int $uid, string $n) => $run($uid, 'customers', 'store', [], ['name' => $n, 'company' => '', 'phone' => '', 'email' => '', 'city' => '', 'tag' => '潜在', 'value' => '0', 'note' => '', 'last_contact' => '', 'owner' => 'angga']);
    $ownerOf = fn(string $n) => (string) ($q('SELECT owner FROM customers WHERE name = ' . (new PDO('sqlite::memory:'))->quote($n))[0]['owner'] ?? '?');
    [$hc] = $run(2, 'customers', 'create', [], null);
    $new(2, 'Toko Baru SM');
    ok('OR-01: sales manager creating a customer: no owner choice, owner is himself even if one is posted', !$hasSelect($hc) && $ownerOf('Toko Baru SM') === 'ridwan');
    [$ha] = $run(4, 'customers', 'create', [], null);
    $new(4, 'Toko Baru SA');
    $new(3, 'Toko Baru GM');
    ok('sales assistant and GM creating a customer: owner as picked', $hasSelect($ha) && $ownerOf('Toko Baru SA') === 'angga' && $ownerOf('Toko Baru GM') === 'angga');

    // order entry: the sales assistant picks the salesperson; a new customer belongs to them
    $run(4, 'orders', 'store', [], ['do' => 'draft', 'save_customer' => '1', 'customer_name' => 'Toko Dari Order', 'phone' => '089900000001', 'submitter' => 'angga', 'sales_name' => 'angga',
        'product_id' => [''], 'sku' => [''], 'qty' => ['0'], 'price' => ['0'], 'price_basis' => 'incl']);
    $o = $q("SELECT submitter, customer_id FROM orders WHERE customer_name = 'Toko Dari Order'")[0] ?? [];
    ok('order entry: salesperson as picked, new customer owned by them', ($o['submitter'] ?? '') === 'angga'
        && ($q('SELECT owner FROM customers WHERE id = ' . (int) ($o['customer_id'] ?? 0))[0]['owner'] ?? '') === 'angga');
    @unlink($db);
}
