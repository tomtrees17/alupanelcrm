<?php

// ── Customer export (owner 2026-11-17, tightened by OR-01 on 2026-12-18) ──
// The 导出 permission had let a salesperson download every customer with phone
// numbers. OR-01: customer data is the boss's alone — whoever holds 导出 (sales,
// sales assistant, sales manager, GM) gets nothing; admin gets the whole list.

$harness = __DIR__ . '/support/run_controller.php';
if (function_exists('shell_exec') && class_exists('ZipArchive') && is_file($harness)) {
    $db = tempnam(sys_get_temp_dir(), 'cexp');
    $f = new PDO('sqlite:' . $db);
    $f->exec((string) @file_get_contents(__DIR__ . '/../database/schema.sql'));
    $f->exec("INSERT INTO users (id, name, email, password_hash, role) VALUES
        (1, 'Admin', 'a@x', 'x', 'admin'), (2, 'rian', 'r@x', 'x', 'sales'), (3, 'nasya', 'n@x', 'x', 'sales_assistant'),
        (4, 'ridwan', 'w@x', 'x', 'sales_manager'), (5, 'tania', 't@x', 'x', 'manager')");
    $f->exec("INSERT INTO role_permissions (role, module) VALUES ('sales', 'customers'), ('sales', 'export'), ('sales_assistant', 'customers'), ('sales_assistant', 'export'),
        ('sales_manager', 'customers'), ('sales_manager', 'export'), ('manager', 'customers'), ('manager', 'export')");
    $f->exec("INSERT INTO customers (name, company, phone, owner, tag) VALUES
        ('Toko Rian Satu', '', '081100000001', 'rian', '潜在'), ('Toko Rian Dua', '', '081100000002', 'rian', '成交'),
        ('Toko Calvin', '', '081100000003', 'calvin', '成交'), ('Toko Tanpa PIC', '', '081100000004', '', '潜在')");
    $f = null;
    $export = function (int $uid) use ($db, $harness): string {
        $args = [PHP_BINARY, $harness, $db, 'customers', 'export', '{}', json_encode(['id' => $uid, 'real' => true])];
        $bin = (string) shell_exec(implode(' ', array_map('escapeshellarg', $args)) . ' 2>/dev/null');
        $bin = preg_replace('/\s*<!--FLASH:.*?-->\s*$/s', '', $bin);
        $tmp = tempnam(sys_get_temp_dir(), 'cexpx');
        file_put_contents($tmp, $bin);
        $text = '';
        $zip = new ZipArchive();
        if ($zip->open($tmp) === true) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $text .= (string) $zip->getFromIndex($i);
            }
            $zip->close();
        } else {
            $text = $bin;   // CSV fallback
        }
        @unlink($tmp);
        return $text;
    };
    $none = fn(string $x) => !str_contains($x, 'Toko ') && !str_contains($x, '0811000000');
    ok('OR-01: sales, sales assistant, sales manager, GM — 导出 ticked, yet no customer export', $none($export(2)) && $none($export(3)) && $none($export(4)) && $none($export(5)));
    $exAudit = fn() => (new PDO('sqlite:' . $db))->query("SELECT COUNT(*) FROM audit_log WHERE module = 'customers' AND action = 'export' AND entity = 'customers'")->fetchColumn();
    ok('OR-01: refused exports leave no audit line', (int) $exAudit() === 0);
    $admin = $export(1);
    ok('OR-01: the customer-list export is audited (who, when, how many rows)', (int) $exAudit() === 1
        && (new PDO('sqlite:' . $db))->query("SELECT user_name || '|' || detail FROM audit_log WHERE entity = 'customers' AND action = 'export'")->fetchColumn() === 'Admin|4 rows');
    ok('OR-01: admin still exports every customer with phone', str_contains($admin, 'Toko Calvin') && str_contains($admin, 'Toko Rian Satu') && str_contains($admin, 'Toko Tanpa PIC') && str_contains($admin, '081100000003'));
    // The list page shows the button to admin only.
    $page = function (int $uid) use ($db, $harness): string {
        $args = [PHP_BINARY, $harness, $db, 'customers', 'index', '{}', json_encode(['id' => $uid, 'real' => true])];
        return (string) shell_exec(implode(' ', array_map('escapeshellarg', $args)) . ' 2>/dev/null');
    };
    ok('OR-01: export button on the customer list for admin only', str_contains($page(1), 'customers.export') && !str_contains($page(4), 'customers.export') && !str_contains($page(5), 'customers.export'));
    @unlink($db);
}
