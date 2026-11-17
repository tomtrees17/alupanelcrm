<?php

// ── Customer export follows the list's visibility (owner 2026-11-17) ──
// The 导出 permission had let a salesperson download every customer with phone
// numbers; now sales get only their own, everyone else the whole list.

$harness = __DIR__ . '/support/run_controller.php';
if (function_exists('shell_exec') && class_exists('ZipArchive') && is_file($harness)) {
    $db = tempnam(sys_get_temp_dir(), 'cexp');
    $f = new PDO('sqlite:' . $db);
    $f->exec((string) @file_get_contents(__DIR__ . '/../database/schema.sql'));
    $f->exec("INSERT INTO users (id, name, email, password_hash, role) VALUES
        (1, 'Admin', 'a@x', 'x', 'admin'), (2, 'rian', 'r@x', 'x', 'sales'), (3, 'nasya', 'n@x', 'x', 'sales_assistant')");
    $f->exec("INSERT INTO role_permissions (role, module) VALUES ('sales', 'customers'), ('sales', 'export'), ('sales_assistant', 'customers'), ('sales_assistant', 'export')");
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
    $sales = $export(2);
    ok('salesperson: the export holds only their own customers', str_contains($sales, 'Toko Rian Satu') && str_contains($sales, 'Toko Rian Dua')
        && !str_contains($sales, 'Toko Calvin') && !str_contains($sales, 'Toko Tanpa PIC') && !str_contains($sales, '081100000003'));
    $asst = $export(3);
    $admin = $export(1);
    ok('sales assistant and admin: still every customer', str_contains($asst, 'Toko Calvin') && str_contains($asst, 'Toko Tanpa PIC') && str_contains($admin, 'Toko Calvin') && str_contains($admin, 'Toko Rian Satu'));
    @unlink($db);
}
