<?php
declare(strict_types=1);

/**
 * SQLite connection + schema bootstrap + seed.
 */
final class Database
{
    public static function connect(string $path): PDO
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        // Concurrency: wait up to 5s on a lock instead of failing immediately,
        // and use WAL so readers don't block the writer (and vice-versa).
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $pdo->exec('PRAGMA foreign_keys = ON');

        return $pdo;
    }

    public static function migrate(PDO $pdo): void
    {
        $exists = $pdo->query(
            "SELECT name FROM sqlite_master WHERE type='table' AND name='users'"
        )->fetchColumn();

        if ($exists) {
            self::ensureSchema($pdo);
            return;
        }

        $pdo->exec(file_get_contents(__DIR__ . '/../database/schema.sql'));

        $catalog = __DIR__ . '/../database/seed_products.sql';
        if (is_file($catalog)) {
            $pdo->exec(file_get_contents($catalog));
        }

        self::seed($pdo);
    }

    /** Idempotent upgrades for databases created before a column existed. */
    private static function ensureSchema(PDO $pdo): void
    {
        $cols = $pdo->query('PRAGMA table_info(products)')->fetchAll();
        $hasReserved = false;
        foreach ($cols as $c) {
            if ($c['name'] === 'reserved') {
                $hasReserved = true;
                break;
            }
        }
        if (!$hasReserved) {
            $pdo->exec('ALTER TABLE products ADD COLUMN reserved INTEGER NOT NULL DEFAULT 0');
            // Backfill product links + reservations from existing data.
            $pdo->exec(
                "UPDATE order_items SET product_id = (
                     SELECT id FROM products p WHERE p.sku = order_items.sku AND p.spec = order_items.spec LIMIT 1
                 ) WHERE product_id IS NULL"
            );
            $pdo->exec(
                "UPDATE products SET reserved = COALESCE((
                     SELECT SUM(oi.qty) FROM order_items oi JOIN orders o ON o.id = oi.order_id
                     WHERE oi.product_id = products.id AND o.status LIKE 'pending_%'
                 ), 0)"
            );
        }

        // customers.owner column (added later) — add + backfill on existing DBs.
        $ccols = $pdo->query('PRAGMA table_info(customers)')->fetchAll();
        $hasOwner = false;
        foreach ($ccols as $c) {
            if ($c['name'] === 'owner') {
                $hasOwner = true;
                break;
            }
        }
        if (!$hasOwner) {
            $pdo->exec('ALTER TABLE customers ADD COLUMN owner TEXT');
            $pdo->exec(
                "UPDATE customers SET owner = (
                     SELECT o.submitter FROM orders o
                     WHERE o.customer_id = customers.id AND COALESCE(o.submitter, '') <> ''
                     ORDER BY o.id DESC LIMIT 1
                 ) WHERE owner IS NULL OR owner = ''"
            );
        }

        // orders rejection columns (added later) — add on existing DBs.
        $ocols = array_column($pdo->query('PRAGMA table_info(orders)')->fetchAll(), 'name');
        foreach (['reject_note', 'reject_by', 'reject_date'] as $col) {
            if (!in_array($col, $ocols, true)) {
                $pdo->exec("ALTER TABLE orders ADD COLUMN $col TEXT");
            }
        }

        // role_permissions table (added later) — create + seed defaults on existing DBs.
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS role_permissions (role TEXT NOT NULL, module TEXT NOT NULL, PRIMARY KEY (role, module))'
        );
        if ((int) $pdo->query('SELECT COUNT(*) FROM role_permissions')->fetchColumn() === 0) {
            self::seedPermissions($pdo);
        }

        // One-time migration: grant 'performance' (全员销售业绩) to manager/finance_manager.
        $pdo->exec('CREATE TABLE IF NOT EXISTS app_meta (k TEXT PRIMARY KEY, v TEXT)');
        if (!$pdo->query("SELECT 1 FROM app_meta WHERE k = 'perm_performance'")->fetchColumn()) {
            $pdo->exec("INSERT OR IGNORE INTO role_permissions (role, module) VALUES ('manager','performance'),('finance_manager','performance')");
            $pdo->exec("INSERT OR IGNORE INTO app_meta (k, v) VALUES ('perm_performance', '1')");
        }

        // One-time migration: seed default permissions for newly added roles (HR / ops / clerk).
        if (!$pdo->query("SELECT 1 FROM app_meta WHERE k = 'perm_roles_v2'")->fetchColumn()) {
            $ins = $pdo->prepare('INSERT OR IGNORE INTO role_permissions (role, module) VALUES (?, ?)');
            $defs = default_permissions();
            foreach (['ops_supervisor', 'hr', 'clerk'] as $role) {
                foreach ($defs[$role] ?? [] as $m) {
                    $ins->execute([$role, $m]);
                }
            }
            $pdo->exec("INSERT OR IGNORE INTO app_meta (k, v) VALUES ('perm_roles_v2', '1')");
        }

        // One-time migration: grant 'export' (导出 Excel) to manager.
        if (!$pdo->query("SELECT 1 FROM app_meta WHERE k = 'perm_export'")->fetchColumn()) {
            $pdo->exec("INSERT OR IGNORE INTO role_permissions (role, module) VALUES ('manager','export')");
            $pdo->exec("INSERT OR IGNORE INTO app_meta (k, v) VALUES ('perm_export', '1')");
        }

        // admin_requests table (行政审批, added later) — create + grant module to all roles once.
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS admin_requests (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                req_no TEXT UNIQUE, type TEXT NOT NULL DEFAULT 'expense',
                applicant TEXT, title TEXT, destination TEXT, category TEXT, ref_no TEXT,
                start_date TEXT, end_date TEXT, amount REAL DEFAULT 0, reason TEXT,
                status TEXT NOT NULL DEFAULT 'draft',
                hr_note TEXT, hr_approver TEXT, hr_date TEXT,
                mgr_note TEXT, mgr_approver TEXT, mgr_date TEXT,
                fin_note TEXT, fin_approver TEXT, fin_date TEXT,
                reject_note TEXT, reject_by TEXT, reject_date TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            )"
        );
        // request_files table (申请附件, added later).
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS request_files (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                request_id INTEGER NOT NULL REFERENCES admin_requests(id) ON DELETE CASCADE,
                stored TEXT NOT NULL, orig_name TEXT, mime TEXT, size INTEGER DEFAULT 0,
                uploaded_by TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            )"
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_reqfiles_req ON request_files(request_id)');

        // admin_requests late-added columns: ref_no (关联单号), hr_* (人事审批).
        $acols = array_column($pdo->query('PRAGMA table_info(admin_requests)')->fetchAll(), 'name');
        foreach (['ref_no', 'hr_note', 'hr_approver', 'hr_date'] as $col) {
            if (!in_array($col, $acols, true)) {
                $pdo->exec("ALTER TABLE admin_requests ADD COLUMN $col TEXT");
            }
        }

        if (!$pdo->query("SELECT 1 FROM app_meta WHERE k = 'perm_approvals'")->fetchColumn()) {
            $ins = $pdo->prepare('INSERT OR IGNORE INTO role_permissions (role, module) VALUES (?, ?)');
            foreach (all_roles() as $role) {
                if ($role !== 'admin') {
                    $ins->execute([$role, 'approvals']);
                }
            }
            $pdo->exec("INSERT OR IGNORE INTO app_meta (k, v) VALUES ('perm_approvals', '1')");
        }

        // users.phone / users.lang (WhatsApp notifications, added later).
        $upcols = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
        if (!in_array('phone', $upcols, true)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN phone TEXT');
        }
        if (!in_array('lang', $upcols, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN lang TEXT NOT NULL DEFAULT 'id'");
        }

        // orders.created_by — the sales assistant who keys the order in, which is
        // not the salesperson it belongs to (submitter). Added later.
        if (!in_array('created_by', $ocols, true)) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN created_by TEXT');
        }

        // invoices void columns (作废, added later).
        $ivcols = array_column($pdo->query('PRAGMA table_info(invoices)')->fetchAll(), 'name');
        foreach (['voided_at', 'voided_by', 'void_reason'] as $col) {
            if (!in_array($col, $ivcols, true)) {
                $pdo->exec("ALTER TABLE invoices ADD COLUMN {$col} TEXT");
            }
        }
        // invoices.rounding (Pembulatan). Existing invoices stay 0 until
        // tools/fix_invoice_rounding.php corrects them — financial records are
        // not rewritten silently on a page load.
        if (!in_array('rounding', $ivcols, true)) {
            $pdo->exec('ALTER TABLE invoices ADD COLUMN rounding REAL NOT NULL DEFAULT 0');
        }
        // orders.price_basis + order_items.price_excl (含税/不含税单价, added 2026-10-21).
        if (!in_array('price_basis', array_column($pdo->query('PRAGMA table_info(orders)')->fetchAll(), 'name'), true)) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN price_basis TEXT NOT NULL DEFAULT 'incl'");
        }
        if (!in_array('price_excl', array_column($pdo->query('PRAGMA table_info(order_items)')->fetchAll(), 'name'), true)) {
            $pdo->exec('ALTER TABLE order_items ADD COLUMN price_excl REAL');
        }
        // invoices.calc / dpp (Coretax-aligned invoices, added 2026-10-21).
        // Existing invoices stay 'legacy': already issued, never recomputed.
        if (!in_array('calc', $ivcols, true)) {
            $pdo->exec("ALTER TABLE invoices ADD COLUMN calc TEXT NOT NULL DEFAULT 'legacy'");
        }
        if (!in_array('dpp', $ivcols, true)) {
            $pdo->exec('ALTER TABLE invoices ADD COLUMN dpp REAL');
        }

        // ai_queries (AI 库存查询用量与限流, added later).
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS ai_queries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER, user_name TEXT, question TEXT NOT NULL, matched TEXT,
                ok INTEGER NOT NULL DEFAULT 1, error TEXT,
                in_tokens INTEGER DEFAULT 0, cached_tokens INTEGER DEFAULT 0, out_tokens INTEGER DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            )"
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_ai_user_day ON ai_queries(user_id, created_at)');

        // notifications queue (WhatsApp, added later).
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS notifications (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER, phone TEXT, event TEXT NOT NULL,
                entity TEXT, entity_id INTEGER, label TEXT, body TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'queued', attempts INTEGER NOT NULL DEFAULT 0, error TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')), sent_at TEXT
            )"
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_notif_pending ON notifications(status, id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_notif_user ON notifications(user_id, id)');

        // payments: created_by + reversal_of (收款冲销, added later).
        $pcols = array_column($pdo->query('PRAGMA table_info(payments)')->fetchAll(), 'name');
        if (!in_array('created_by', $pcols, true)) {
            $pdo->exec('ALTER TABLE payments ADD COLUMN created_by TEXT');
        }
        if (!in_array('reversal_of', $pcols, true)) {
            // No REFERENCES here: SQLite cannot add a column with a foreign key.
            $pdo->exec('ALTER TABLE payments ADD COLUMN reversal_of INTEGER');
        }
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_payments_invoice ON payments(invoice_id)');

        // audit_log table (审计日志, added later) — append-only trail of who changed what.
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS audit_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
                user_id INTEGER, user_name TEXT, user_role TEXT,
                module TEXT NOT NULL, action TEXT NOT NULL,
                entity TEXT, entity_id INTEGER, label TEXT, detail TEXT, ip TEXT
            )"
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_created ON audit_log(created_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_user ON audit_log(user_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_entity ON audit_log(entity, entity_id)');
        // No permission seeding on purpose: 'audit' stays admin-only until granted in 权限设置.

        // Customer analysis inputs (区域 / 行业, added later). New columns start
        // NULL; tools/enrich_customers.php fills them — nothing is inferred on a page load.
        $ccols2 = array_column($pdo->query('PRAGMA table_info(customers)')->fetchAll(), 'name');
        foreach ([
            'industry' => 'TEXT', 'industry_source' => 'TEXT', 'industry_confidence' => 'REAL',
            'industry_pending' => 'INTEGER NOT NULL DEFAULT 0', 'industry_note' => 'TEXT',
            'region' => 'TEXT', 'delivery_regions' => 'TEXT', 'enriched_at' => 'TEXT',
        ] as $col => $type) {
            if (!in_array($col, $ccols2, true)) {
                $pdo->exec("ALTER TABLE customers ADD COLUMN {$col} {$type}");
            }
        }
        $ocols2 = array_column($pdo->query('PRAGMA table_info(orders)')->fetchAll(), 'name');
        foreach (['delivery_lat' => 'REAL', 'delivery_lng' => 'REAL', 'delivery_region' => 'TEXT', 'geo_source' => 'TEXT'] as $col => $type) {
            if (!in_array($col, $ocols2, true)) {
                $pdo->exec("ALTER TABLE orders ADD COLUMN {$col} {$type}");
            }
        }
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS geocode_cache (
                addr_key TEXT PRIMARY KEY, query TEXT, status TEXT NOT NULL,
                lat REAL, lng REAL, kota TEXT, kecamatan TEXT, error TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            )"
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_orders_customer ON orders(customer_id)');

        // Call lists + follow-ups (回访清单, added later). Lists are rebuilt
        // nightly; an empty table just means no list until the first run.
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS customer_followups (
                id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER NOT NULL,
                user_id INTEGER, user_name TEXT, kind TEXT NOT NULL DEFAULT 'followup', note TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            )"
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_followups_customer ON customer_followups(customer_id, created_at)');
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS customer_insights (
                customer_id INTEGER PRIMARY KEY, computed_on TEXT NOT NULL, last_order_date TEXT, last_order_id INTEGER,
                last_items TEXT, order_count INTEGER, purchase_days INTEGER, total_amount REAL, avg_interval REAL,
                interval_source TEXT, days_since INTEGER, in_a INTEGER NOT NULL DEFAULT 0, in_b INTEGER NOT NULL DEFAULT 0,
                in_c INTEGER NOT NULL DEFAULT 0, overdue_days INTEGER, overdue_red INTEGER NOT NULL DEFAULT 0, top_specs TEXT
            )'
        );

        $pdo->exec('CREATE TABLE IF NOT EXISTS insights_history (day TEXT NOT NULL, customer_id INTEGER NOT NULL, lists TEXT NOT NULL, PRIMARY KEY (day, customer_id))');

        // 回访清单 module: one-time grant to every role that can already see
        // customers. Marker-guarded so an admin's later revocation sticks.
        if (!$pdo->query("SELECT 1 FROM app_meta WHERE k = 'perm_insights'")->fetchColumn()) {
            $pdo->exec("INSERT OR IGNORE INTO role_permissions (role, module) SELECT role, 'insights' FROM role_permissions WHERE module = 'customers'");
            $pdo->exec("INSERT OR IGNORE INTO app_meta (k, v) VALUES ('perm_insights', '1')");
        }

        // Customer-analysis permissions, final (第四部分): sales get 回访清单
        // (their own customers only — they have no 客户管理 here), and the
        // supervisory roles get 全部客户分析. Once; later admin edits stick.
        if (!$pdo->query("SELECT 1 FROM app_meta WHERE k = 'perm_insights_v2'")->fetchColumn()) {
            $pdo->exec("INSERT OR IGNORE INTO role_permissions (role, module) VALUES ('sales', 'insights')");
            $pdo->exec("INSERT OR IGNORE INTO role_permissions (role, module) VALUES ('manager', 'insights_all'), ('supervisor', 'insights_all'), ('ops_supervisor', 'insights_all')");
            $pdo->exec("INSERT OR IGNORE INTO app_meta (k, v) VALUES ('perm_insights_v2', '1')");
        }

        // 人力 / SDM (HR-00, HR-01, added 2026-10-21).
        $ucols3 = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
        if (!in_array('employee_id', $ucols3, true)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN employee_id INTEGER');
        }
        if (!in_array('active', $ucols3, true)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN active INTEGER NOT NULL DEFAULT 1');
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS employees (
            id INTEGER PRIMARY KEY AUTOINCREMENT, employee_no TEXT UNIQUE, full_name TEXT NOT NULL, nik TEXT UNIQUE,
            npwp TEXT, birth_place TEXT, birth_date TEXT, gender TEXT, religion TEXT, marital_status TEXT,
            ktp_address TEXT, current_address TEXT, phone TEXT, personal_email TEXT,
            emergency_contact_name TEXT, emergency_contact_relation TEXT, emergency_contact_phone TEXT,
            bank_name TEXT, bank_account_no TEXT, bank_account_name TEXT, ptkp_status TEXT,
            department TEXT, position TEXT, work_location TEXT, supervisor_id INTEGER, is_dept_head INTEGER NOT NULL DEFAULT 0,
            join_date TEXT, employment_status TEXT NOT NULL DEFAULT 'active', resign_date TEXT, resign_reason TEXT,
            base_salary_enc TEXT, salary_effective_date TEXT,
            created_by TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')), updated_by TEXT, updated_at TEXT)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS employee_attachments (
            id INTEGER PRIMARY KEY AUTOINCREMENT, employee_id INTEGER NOT NULL, doc_type TEXT NOT NULL, file_path TEXT NOT NULL,
            file_name TEXT, mime TEXT, size INTEGER, uploaded_by TEXT, uploaded_at TEXT NOT NULL DEFAULT (datetime('now','localtime')))");
        $pdo->exec("CREATE TABLE IF NOT EXISTS employee_changes (
            id INTEGER PRIMARY KEY AUTOINCREMENT, employee_id INTEGER NOT NULL, change_type TEXT NOT NULL,
            field TEXT, old_value TEXT, new_value TEXT, effective_date TEXT NOT NULL, note TEXT NOT NULL, operator TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')))");
        $pdo->exec("CREATE TABLE IF NOT EXISTS hr_todos (
            id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT NOT NULL, employee_id INTEGER, ref TEXT NOT NULL DEFAULT '',
            due_date TEXT, status TEXT NOT NULL DEFAULT 'open', handled_by TEXT, handled_at TEXT, handled_note TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')), UNIQUE (type, employee_id, ref))");
        // HR-02 contracts (added 2026-10-21).
        $pdo->exec("CREATE TABLE IF NOT EXISTS employment_contracts (
            id INTEGER PRIMARY KEY AUTOINCREMENT, contract_no TEXT UNIQUE, employee_id INTEGER NOT NULL, contract_type TEXT NOT NULL,
            is_probation INTEGER NOT NULL DEFAULT 0, probation_months INTEGER, start_date TEXT NOT NULL, end_date TEXT,
            position TEXT, work_location TEXT, salary_enc TEXT, signed_date TEXT, status TEXT NOT NULL DEFAULT 'draft',
            previous_contract_id INTEGER, renewal_count INTEGER NOT NULL DEFAULT 0,
            file_path TEXT, file_name TEXT, file_mime TEXT, file_size INTEGER, termination_date TEXT, termination_reason TEXT, synced_at TEXT,
            created_by TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')), updated_by TEXT, updated_at TEXT)");
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_contracts_emp ON employment_contracts(employee_id, status)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_contracts_end ON employment_contracts(status, end_date)');
        // HR-03 BPJS (added 2026-10-21).
        $pdo->exec("CREATE TABLE IF NOT EXISTS bpjs_kesehatan (
            id INTEGER PRIMARY KEY AUTOINCREMENT, employee_id INTEGER NOT NULL UNIQUE, bpjs_no TEXT, registered_date TEXT,
            status TEXT NOT NULL DEFAULT 'pending', class TEXT, salary_base_enc TEXT, base_note TEXT, deactivated_date TEXT,
            created_by TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')), updated_by TEXT, updated_at TEXT)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS bpjs_kesehatan_dependents (
            id INTEGER PRIMARY KEY AUTOINCREMENT, employee_id INTEGER NOT NULL, name TEXT NOT NULL, relation TEXT NOT NULL,
            nik TEXT, birth_date TEXT, bpjs_no TEXT, active INTEGER NOT NULL DEFAULT 1,
            created_by TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')), removed_by TEXT, removed_at TEXT, removed_note TEXT)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS bpjs_ketenagakerjaan (
            id INTEGER PRIMARY KEY AUTOINCREMENT, employee_id INTEGER NOT NULL UNIQUE, bpjs_no TEXT, registered_date TEXT,
            status TEXT NOT NULL DEFAULT 'pending', jp_enrolled INTEGER NOT NULL DEFAULT 1, salary_base_enc TEXT, base_note TEXT, deactivated_date TEXT,
            created_by TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')), updated_by TEXT, updated_at TEXT)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS bpjs_rates (
            id INTEGER PRIMARY KEY AUTOINCREMENT, effective_from TEXT NOT NULL UNIQUE,
            kes_company REAL NOT NULL, kes_employee REAL NOT NULL, jht_company REAL NOT NULL, jht_employee REAL NOT NULL,
            jkk REAL NOT NULL, jkm REAL NOT NULL, jp_company REAL NOT NULL, jp_employee REAL NOT NULL, kes_cap REAL, jp_cap REAL, note TEXT,
            created_by TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')), updated_by TEXT, updated_at TEXT)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS bpjs_monthly (
            id INTEGER PRIMARY KEY AUTOINCREMENT, period TEXT NOT NULL, run INTEGER NOT NULL DEFAULT 1, employee_id INTEGER NOT NULL, program TEXT NOT NULL,
            salary_base_enc TEXT, company_amount_enc TEXT, employee_amount_enc TEXT, total_enc TEXT, breakdown_enc TEXT, rates_id INTEGER,
            generated_by TEXT, generated_at TEXT NOT NULL DEFAULT (datetime('now','localtime')), UNIQUE (period, run, employee_id, program))");
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_bpjs_deps ON bpjs_kesehatan_dependents(employee_id)');
        // HR-04 拜访记录 (added 2026-10-24).
        if (!in_array('attendance_mode', array_column($pdo->query('PRAGMA table_info(employees)')->fetchAll(), 'name'), true)) {
            $pdo->exec('ALTER TABLE employees ADD COLUMN attendance_mode TEXT');
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS prospects (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, category TEXT, region TEXT, priority REAL, phone TEXT, rating REAL, reviews INTEGER,
            is_customer INTEGER NOT NULL DEFAULT 0, address TEXT, lat REAL, lng REAL, assigned_to INTEGER, assigned_at TEXT, assigned_by TEXT,
            last_visit_at TEXT, last_outcome TEXT, visit_count INTEGER NOT NULL DEFAULT 0, source TEXT, source_key TEXT UNIQUE,
            created_by TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')), updated_by TEXT, updated_at TEXT)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS visits (
            id INTEGER PRIMARY KEY AUTOINCREMENT, visit_no TEXT UNIQUE, employee_id INTEGER, visited_at TEXT NOT NULL,
            target_type TEXT NOT NULL, customer_id INTEGER, prospect_id INTEGER, new_customer_name TEXT, outcome TEXT NOT NULL,
            note TEXT, current_supplier TEXT, current_price TEXT, photo_path TEXT, photo_name TEXT, photo_mime TEXT, photos TEXT,
            lat REAL, lng REAL, accuracy REAL, distance_m INTEGER, distance_flag TEXT NOT NULL DEFAULT 'none', followup_id INTEGER,
            source TEXT NOT NULL DEFAULT 'manual', wa_sender TEXT, wa_message_ts TEXT, wa_hash TEXT UNIQUE, wa_import_id INTEGER, caption TEXT,
            store_name_raw TEXT, store_type TEXT, pic_name TEXT, needs TEXT, status_lama_baru TEXT, system_lama_baru TEXT,
            address_text TEXT, watermark_at TEXT, late_flag INTEGER NOT NULL DEFAULT 0, photo_is_store TEXT,
            competitor_brand TEXT, competitor_price INTEGER, format_ok INTEGER NOT NULL DEFAULT 0, has_tags INTEGER NOT NULL DEFAULT 0, unknown_tags TEXT, template_text INTEGER NOT NULL DEFAULT 0,
            match_status TEXT, match_score REAL, match_candidates TEXT,
            ai_parse TEXT, ai_outcome_guess TEXT, ai_photo TEXT, ai_match TEXT, ai_parse_status TEXT, ai_photo_status TEXT, ai_match_status TEXT,
            created_by TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')), updated_by TEXT, updated_at TEXT)");
        $vcols = array_column($pdo->query('PRAGMA table_info(visits)')->fetchAll(), 'name');   // rule v2 tags (added 2026-10-24, after the first deploy)
        if (!in_array('has_tags', $vcols, true)) {
            $pdo->exec('ALTER TABLE visits ADD COLUMN has_tags INTEGER NOT NULL DEFAULT 0');
        }
        if (!in_array('unknown_tags', $vcols, true)) {
            $pdo->exec('ALTER TABLE visits ADD COLUMN unknown_tags TEXT');
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS visit_tags (
            id INTEGER PRIMARY KEY AUTOINCREMENT, tag_key TEXT NOT NULL UNIQUE, label TEXT NOT NULL, kind TEXT NOT NULL,
            created_by TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')))");
        if (!in_array('store_type', array_column($pdo->query('PRAGMA table_info(prospects)')->fetchAll(), 'name'), true)) {
            $pdo->exec('ALTER TABLE prospects ADD COLUMN store_type TEXT');
        }
        if (!in_array('merged_into', array_column($pdo->query('PRAGMA table_info(prospects)')->fetchAll(), 'name'), true)) {
            $pdo->exec('ALTER TABLE prospects ADD COLUMN merged_into INTEGER');   // duplicates merged (2026-10-28)
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS employee_wa_ids (
            id INTEGER PRIMARY KEY AUTOINCREMENT, employee_id INTEGER NOT NULL, wa_key TEXT NOT NULL UNIQUE, wa_display TEXT,
            created_by TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')))");
        $pdo->exec("CREATE TABLE IF NOT EXISTS customer_name_aliases (
            id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER, prospect_id INTEGER, alias TEXT NOT NULL, alias_key TEXT NOT NULL UNIQUE,
            source TEXT NOT NULL, confirmed_by TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')))");
        $pdo->exec("CREATE TABLE IF NOT EXISTS wa_imports (
            id INTEGER PRIMARY KEY AUTOINCREMENT, file_name TEXT, file_hash TEXT, messages INTEGER NOT NULL DEFAULT 0,
            visits_found INTEGER NOT NULL DEFAULT 0, visits_new INTEGER NOT NULL DEFAULT 0, photos_added INTEGER NOT NULL DEFAULT 0,
            ignored INTEGER NOT NULL DEFAULT 0, unmapped TEXT, created_by TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')))");
        $pdo->exec("CREATE TABLE IF NOT EXISTS visit_digests (
            id INTEGER PRIMARY KEY AUTOINCREMENT, week TEXT NOT NULL, text_zh TEXT, text_id TEXT, ai_call_id INTEGER,
            created_by TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')))");
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_visits_match ON visits(match_status)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_visits_sender ON visits(wa_sender)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_digests_week ON visit_digests(week, id)');
        // HR-07 销售周评
        $pdo->exec("CREATE TABLE IF NOT EXISTS sales_reviews (
            id INTEGER PRIMARY KEY AUTOINCREMENT, week TEXT NOT NULL, generated_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
            generated_by TEXT NOT NULL, team_zh TEXT, team_id TEXT, data_json TEXT NOT NULL, ai_call_id INTEGER, status TEXT NOT NULL)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS sales_review_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT, review_id INTEGER NOT NULL, employee_id INTEGER NOT NULL, metrics_json TEXT NOT NULL,
            comment_zh TEXT, comment_id TEXT, UNIQUE (review_id, employee_id))");
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_sales_reviews_week ON sales_reviews(week, id)');
        // CM-01 重复客户合并
        $ccols3 = array_column($pdo->query('PRAGMA table_info(customers)')->fetchAll(), 'name');
        foreach (['merged_into' => 'INTEGER', 'merged_at' => 'TEXT', 'merged_by' => 'TEXT', 'merge_log' => 'TEXT'] as $col => $type) {
            if (!in_array($col, $ccols3, true)) {
                $pdo->exec("ALTER TABLE customers ADD COLUMN {$col} {$type}");
            }
        }
        if (!in_array('customer_matched', array_column($pdo->query('PRAGMA table_info(orders)')->fetchAll(), 'name'), true)) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN customer_matched TEXT');
        }
        // WH-01 撤回发货: a voided DO is kept; the warehouse gets ship_undo once (later admin edits stick)
        $dcols = array_column($pdo->query('PRAGMA table_info(delivery_orders)')->fetchAll(), 'name');
        foreach (['voided_at', 'voided_by', 'void_reason'] as $col) {
            if (!in_array($col, $dcols, true)) {
                $pdo->exec("ALTER TABLE delivery_orders ADD COLUMN {$col} TEXT");
            }
        }
        if (!$pdo->query("SELECT 1 FROM app_meta WHERE k = 'perm_ship_undo_v1'")->fetchColumn()) {
            $pdo->exec("INSERT OR IGNORE INTO role_permissions (role, module) VALUES ('warehouse', 'ship_undo')");
            $pdo->exec("INSERT OR IGNORE INTO app_meta (k, v) VALUES ('perm_ship_undo_v1', '1')");
        }
        // SW-01 我的工作台: self-claimed prospects, cached visit briefs
        if (!in_array('claimed', array_column($pdo->query('PRAGMA table_info(prospects)')->fetchAll(), 'name'), true)) {
            $pdo->exec('ALTER TABLE prospects ADD COLUMN claimed INTEGER NOT NULL DEFAULT 0');
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS visit_briefs (
            id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, ref_id INTEGER NOT NULL, employee_id INTEGER, lang TEXT NOT NULL,
            facts_hash TEXT NOT NULL, data_json TEXT NOT NULL, ai_call_id INTEGER, created_by TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')))");
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_visit_briefs_ref ON visit_briefs(kind, ref_id, lang, facts_hash)');
        // CO-02 客户确认截图
        if (!class_exists('OrderFiles')) {
            require_once __DIR__ . '/OrderFiles.php';
        }
        OrderFiles::ensure_schema($pdo);

        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_visits_emp ON visits(employee_id, visited_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_visits_day ON visits(visited_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_visits_prospect ON visits(prospect_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_prospects_assigned ON prospects(assigned_to)');
        // Once: sales staff record visits (card: 销售默认拜访); module for everyone (the page itself
        // checks the employee's mode), 'visits_all' (see everyone's visits) for the general manager.
        if (!$pdo->query("SELECT 1 FROM app_meta WHERE k = 'visits_v1'")->fetchColumn()) {
            $pdo->exec("UPDATE employees SET attendance_mode = 'visit' WHERE department = 'sales' AND attendance_mode IS NULL");
            foreach (all_roles() as $role) {
                if ($role !== 'admin') {
                    $pdo->prepare("INSERT OR IGNORE INTO role_permissions (role, module) VALUES (?, 'visits')")->execute([$role]);
                }
            }
            $pdo->exec("INSERT OR IGNORE INTO role_permissions (role, module) VALUES ('manager', 'visits_all'), ('manager', 'visits_import')");
            $pdo->exec("INSERT OR IGNORE INTO app_meta (k, v) VALUES ('visits_v1', '1')");
        }
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_emp_attach ON employee_attachments(employee_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_emp_changes ON employee_changes(employee_id, id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_hr_todos_open ON hr_todos(status, due_date)');
        // Module 'hr' for everyone (each person reads at least their own record);
        // 'hr_all' (read all, no salary) for the general manager. Once; later admin edits stick.
        if (!$pdo->query("SELECT 1 FROM app_meta WHERE k = 'perm_hr_v1'")->fetchColumn()) {
            foreach (all_roles() as $role) {
                if ($role !== 'admin') {
                    $pdo->prepare("INSERT OR IGNORE INTO role_permissions (role, module) VALUES (?, 'hr')")->execute([$role]);
                }
            }
            $pdo->exec("INSERT OR IGNORE INTO role_permissions (role, module) VALUES ('manager', 'hr_all')");
            $pdo->exec("INSERT OR IGNORE INTO app_meta (k, v) VALUES ('perm_hr_v1', '1')");
        }
        if (class_exists('Hr')) {
            Hr::migrate_users($pdo);
        }

        // Historical sales (pre-platform orders imported from the old bookkeeping app).
        if (!class_exists('SalesHistory')) {
            require_once __DIR__ . '/SalesHistory.php';
        }
        SalesHistory::ensure_schema($pdo);
        // CO numbers: Google-Form register + orders.co_no (one sequence from now on).
        if (!class_exists('CoNumbers')) {
            require_once __DIR__ . '/CoNumbers.php';
        }
        CoNumbers::ensure_schema($pdo);

        // AI task layer (FA-AI-00): the ai_calls ledger and ai_suggestions.
        if (!class_exists('AiTask')) {
            require_once __DIR__ . '/AiTask.php';
        }
        AiTask::ensure_schema($pdo);
        // Bank statements and collection matching (FA-AI-01), payments.noncash.
        if (!class_exists('Bank')) {
            require_once __DIR__ . '/Bank.php';
        }
        Bank::ensure_schema($pdo);
        // Output tax invoices for Coretax (FA-TAX-01): buyer tax data, per-invoice class, generated files.
        if (!class_exists('Faktur')) {
            require_once __DIR__ . '/Faktur.php';
        }
        Faktur::ensure_schema($pdo);
        // Screen font size per account (UI-01).
        if (!class_exists('FontSize')) {
            require_once __DIR__ . '/FontSize.php';
        }
        FontSize::ensure_schema($pdo);
        // 「AI 使用情况」 for the finance manager (the boss sees everything anyway). Once; later admin edits stick.
        if (!$pdo->query("SELECT 1 FROM app_meta WHERE k = 'perm_ai_usage_v1'")->fetchColumn()) {
            $pdo->exec("INSERT OR IGNORE INTO role_permissions (role, module) VALUES ('finance_manager', 'ai_usage')");
            $pdo->exec("INSERT OR IGNORE INTO app_meta (k, v) VALUES ('perm_ai_usage_v1', '1')");
        }

        // Roles added 2026-10-24 (财务助理 / 销售助理 / 销售经理): seed their default
        // permissions once; afterwards the 权限设置 page owns them.
        if (!$pdo->query("SELECT 1 FROM app_meta WHERE k = 'roles_v3'")->fetchColumn()) {
            $defaults = default_permissions();
            foreach (['finance_assistant', 'sales_assistant', 'sales_manager'] as $role) {
                foreach ($defaults[$role] ?? [] as $mod) {
                    $pdo->prepare('INSERT OR IGNORE INTO role_permissions (role, module) VALUES (?, ?)')->execute([$role, $mod]);
                }
            }
            $pdo->exec("INSERT OR IGNORE INTO app_meta (k, v) VALUES ('roles_v3', '1')");
        }

        // login_attempts table (brute-force throttle, added later).
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS login_attempts (id INTEGER PRIMARY KEY AUTOINCREMENT, ip TEXT, email TEXT, attempt_time INTEGER NOT NULL DEFAULT 0)'
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_login_ip ON login_attempts(ip, attempt_time)');

        // users.must_change_password column (added later) + flag accounts still on the default password.
        $ucols = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
        if (!in_array('must_change_password', $ucols, true)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN must_change_password INTEGER NOT NULL DEFAULT 0');
        }
        if (!$pdo->query("SELECT 1 FROM app_meta WHERE k = 'pwd_policy_v1'")->fetchColumn()) {
            $flag = $pdo->prepare('UPDATE users SET must_change_password = 1 WHERE id = ?');
            foreach ($pdo->query('SELECT id, password_hash FROM users') as $u) {
                if (password_verify('admin123', (string) $u['password_hash'])) {
                    $flag->execute([$u['id']]);
                }
            }
            $pdo->exec("INSERT OR IGNORE INTO app_meta (k, v) VALUES ('pwd_policy_v1', '1')");
        }
    }

    private static function seed(PDO $pdo): void
    {
        $pdo->beginTransaction();

        // ── Staff (password for all demo accounts: admin123) ──
        $hash = password_hash('admin123', PASSWORD_DEFAULT);
        $users = [
            ['Administrator',     'admin@alupanel.local', 'admin',      '系统管理员'],
            ['张经理',            'manager@alupanel.local', 'manager',  '销售总监'],
            ['Sari Dewi',         'sari@alupanel.local',    'supervisor', '销售主管'],
            ['Mutiara Farianda',  'mutiara@alupanel.local', 'manager',  '经理'],
            ['Ahmad Fauzi',       'ahmad@alupanel.local',   'sales',    '销售员'],
            ['Pak Joko',          'joko@alupanel.local',    'warehouse', '仓库管理员'],
            ['Rina Kusuma',       'rina@alupanel.local',    'hr',       '人事 HRD'],
        ];
        $us = $pdo->prepare('INSERT INTO users (name,email,password_hash,role,title) VALUES (?,?,?,?,?)');
        foreach ($users as $u) {
            $us->execute([$u[0], $u[1], $hash, $u[2], $u[3]]);
        }
        // Demo accounts ship with the shared default password → force a change on first login.
        $pdo->exec('UPDATE users SET must_change_password = 1');

        // ── Customers ──
        $customers = [
            ['Budi Santoso', 'PT Teknologi Maju', '+62 812-3456-7890', 'budi@tekno.co.id', 'Jakarta', '重点', 28000000, 'Pengambil keputusan utama, perlu dikelola dengan baik', '2026-05-20'],
            ['Siti Rahayu', 'CV Dagang Makmur', '+62 813-9876-5432', 'siti@dagangmakmur.com', 'Surabaya', '成交', 15000000, 'Kontrak tahunan sudah ditandatangani', '2026-05-18'],
            ['Eko Prasetyo', 'PT Belanja Online', '+62 815-2468-1357', 'eko@belanja.id', 'Bandung', '潜在', 8000000, 'Sedang evaluasi proposal, follow up minggu depan', '2026-05-15'],
            ['Dewi Anggraini', 'PT Grup Sejahtera', '+62 856-1111-2222', 'dewi@sejahtera.co.id', 'Jakarta', '重点', 50000000, 'Penanggung jawab pengadaan grup', '2026-05-22'],
            ['Rizky Firmansyah', 'Startup Nusantara', '+62 877-3333-4444', 'rizky@nusantara.io', 'Yogyakarta', '潜在', 6000000, 'Startup, dana terbatas', '2026-05-10'],
            ['Agus Widodo', 'PT Logistik Prima', '+62 833-5555-6666', 'agus@logistik.com', 'Semarang', '成交', 22000000, 'Pelanggan kerja sama jangka panjang', '2026-05-25'],
        ];
        $cs = $pdo->prepare('INSERT INTO customers (name,company,phone,email,city,tag,value,note,last_contact) VALUES (?,?,?,?,?,?,?,?,?)');
        foreach ($customers as $c) {
            $cs->execute($c);
        }
        // name → id map for the rest of the seed
        $cid = [];
        foreach ($pdo->query('SELECT id,name FROM customers') as $row) {
            $cid[$row['name']] = (int) $row['id'];
        }

        // ── Deals ──
        $deals = [
            ['Lisensi Tahunan PT Teknologi Maju', 'Budi Santoso', 28000000, '谈判中', '2026-06-15'],
            ['Pengadaan Q2 CV Dagang Makmur', 'Siti Rahayu', 8000000, '已成交', '2026-05-20'],
            ['Paket SaaS PT Belanja Online', 'Eko Prasetyo', 4800000, '方案报价', '2026-06-30'],
            ['Kerja Sama Strategis PT Grup Sejahtera', 'Dewi Anggraini', 50000000, '需求确认', '2026-07-01'],
            ['Paket Dasar Startup Nusantara', 'Rizky Firmansyah', 3600000, '初步接触', '2026-06-20'],
            ['Kontrak Tahunan PT Logistik Prima', 'Agus Widodo', 20000000, '已成交', '2026-04-30'],
            ['Order Percobaan Pelanggan Baru', 'Eko Prasetyo', 1200000, '初步接触', '2026-06-10'],
        ];
        $ds = $pdo->prepare('INSERT INTO deals (name,customer_id,value,stage,close_date) VALUES (?,?,?,?,?)');
        foreach ($deals as $d) {
            $ds->execute([$d[0], $cid[$d[1]] ?? null, $d[2], $d[3], $d[4]]);
        }

        // ── Tasks ──
        $tasks = [
            ['Follow up detail kontrak PT Teknologi Maju', '2026-05-27', '高', 'Budi Santoso', 0],
            ['Kirim PPT proposal ke PT Grup Sejahtera', '2026-05-26', '高', 'Dewi Anggraini', 0],
            ['Jadwalkan demo produk PT Belanja Online', '2026-05-28', '中', 'Eko Prasetyo', 0],
            ['Balas email konsultasi Rizky', '2026-05-26', '中', 'Rizky Firmansyah', 1],
            ['Susun laporan penjualan Mei', '2026-05-31', '低', '', 0],
            ['Kunjungi PIC baru CV Dagang Makmur', '2026-06-02', '中', 'Siti Rahayu', 0],
        ];
        $ts = $pdo->prepare('INSERT INTO tasks (title,due_date,priority,customer_id,done) VALUES (?,?,?,?,?)');
        foreach ($tasks as $t) {
            $ts->execute([$t[0], $t[1], $t[2], $cid[$t[3]] ?? null, $t[4]]);
        }

        // ── Stock transactions (productId in prototype maps to seeded product id) ──
        $txns = [
            [1, 'in', 20, 'Restok bulanan', '', '2026-05-10'],
            [2, 'out_auto', 5, 'ORD-2026-003', 'Auto deduct saat disetujui', '2026-05-19'],
            [3, 'out', 1, 'Sample demo', 'Demo ke PT Belanja Online', '2026-05-15'],
            [5, 'in', 10, 'Restok darurat', '', '2026-05-20'],
            [1, 'out_auto', 3, 'ORD-2026-001 (approved soon)', '', '2026-05-22'],
        ];
        $xs = $pdo->prepare('INSERT INTO stock_txn (product_id,type,qty,ref,note,txn_date) VALUES (?,?,?,?,?,?)');
        foreach ($txns as $x) {
            $xs->execute($x);
        }

        // ── Orders + items ──
        $orders = [
            [
                'no' => '0476/AMI-CO/05/26', 'customer' => 'David Afrianto', 'company' => 'David Afrianto',
                'address' => 'JLN. BARU ANCOL SELATAN NO.52.RT.004 RW06, SUNTER AGUNG TANJUNG PRIOK,KOTA ADM. JAKARTA UTARA, DKI JAKARTA,14350',
                'phone' => 'By WeChat', 'client_type' => 'Contractor', 'delivery_service' => 'Lala Move',
                'delivery_address' => 'Sama dengan alamat klien', 'submitter' => 'Ahmad Fauzi', 'shipping_cost' => 600000,
                'delivery_date' => '2026-05-29', 'note' => 'Pickup besok pagi', 'payment_term' => 'CBD', 'custom_days' => 0,
                'status' => 'pending_wh',
                'sup_note' => 'Stok mencukupi', 'sup_approver' => 'Sari Dewi', 'sup_date' => '2026-05-26',
                'mgr_note' => 'Disetujui, mohon segera siapkan barang', 'mgr_approver' => 'Mutiara Farianda', 'mgr_date' => '2026-05-26',
                'wh_note' => '', 'wh_approver' => '', 'wh_date' => '', 'do_number' => '', 'invoice_number' => '', 'created_at' => '2026-05-26',
                'items' => [['SJ8032', 'Dark Gray', '4.0*0.30PVDF', '1.220 x 2.440', 15, 'Unit', 480000]],
            ],
            [
                'no' => '0475/AMI-CO/05/26', 'customer' => 'David Afrianto', 'company' => 'David Afrianto',
                'address' => 'JLN. BARU ANCOL SELATAN NO.52.RT.004 RW06, SUNTER AGUNG TANJUNG PRIOK,KOTA ADM. JAKARTA UTARA, DKI JAKARTA,14350',
                'phone' => 'By WeChat', 'client_type' => 'Contractor', 'delivery_service' => 'Lala Move',
                'delivery_address' => 'JLN. BARU ANCOL SELATAN NO.52...', 'submitter' => 'Deni MS', 'shipping_cost' => 0,
                'delivery_date' => '2026-05-28', 'note' => '', 'payment_term' => 'custom', 'custom_days' => 30,
                'status' => 'pending_mgr',
                'sup_note' => 'Harga sudah sesuai standar, stok mencukupi', 'sup_approver' => 'Sari Dewi', 'sup_date' => '2026-05-26',
                'mgr_note' => '', 'mgr_approver' => '', 'mgr_date' => '',
                'wh_note' => '', 'wh_approver' => '', 'wh_date' => '', 'do_number' => '', 'invoice_number' => '', 'created_at' => '2026-05-26',
                'items' => [['SJ8032', 'Dark Gray', '4.0*0.21', '1.220 x 2.440', 35, 'Unit', 428828.83]],
            ],
            [
                'no' => '0473/AMI-CO/05/26', 'customer' => 'Budi Santoso', 'company' => 'PT Teknologi Maju',
                'address' => 'Jl. Sudirman Kav 52, Jakarta Selatan', 'phone' => '+62 812-3456-7890',
                'client_type' => 'Distributor', 'delivery_service' => 'Self Pickup',
                'delivery_address' => 'Jl. Sudirman Kav 52, Jakarta Selatan', 'submitter' => 'Ahmad Fauzi', 'shipping_cost' => 1500000,
                'delivery_date' => '2026-06-01', 'note' => 'Prioritas tinggi', 'payment_term' => 'custom', 'custom_days' => 30,
                'status' => 'pending_sup',
                'sup_note' => '', 'sup_approver' => '', 'sup_date' => '', 'mgr_note' => '', 'mgr_approver' => '', 'mgr_date' => '',
                'wh_note' => '', 'wh_approver' => '', 'wh_date' => '', 'do_number' => '', 'invoice_number' => '', 'created_at' => '2026-05-25',
                'items' => [
                    ['SJ8001', 'Pure White', '4.0*0.30', '1.220 x 2.440', 50, 'Unit', 520000],
                    ['SJ8019', 'Silver Grey', '4.0*0.30', '1.220 x 2.440', 30, 'Unit', 520000],
                ],
            ],
            [
                'no' => '0470/AMI-CO/05/26', 'customer' => 'Siti Rahayu', 'company' => 'CV Dagang Makmur',
                'address' => 'Jl. Pemuda 234, Surabaya', 'phone' => '+62 813-9876-5432',
                'client_type' => 'Retailer', 'delivery_service' => 'Lala Move',
                'delivery_address' => 'Jl. Pemuda 234, Surabaya', 'submitter' => 'Riko Prabowo', 'shipping_cost' => 800000,
                'delivery_date' => '2026-06-05', 'note' => '', 'payment_term' => 'CBD', 'custom_days' => 0,
                'status' => 'approved',
                'sup_note' => 'OK, stok cukup di gudang', 'sup_approver' => 'Sari Dewi', 'sup_date' => '2026-05-18',
                'mgr_note' => 'Disetujui, mohon segera diproses', 'mgr_approver' => 'Zhang Jing', 'mgr_date' => '2026-05-19',
                'wh_note' => 'Barang sudah dipersiapkan, pickup oleh Lala Move', 'wh_approver' => 'Pak Joko', 'wh_date' => '2026-05-20',
                'do_number' => 'DO-2026-001', 'invoice_number' => '128-AMI-05-26', 'created_at' => '2026-05-17',
                'items' => [['SJ8068', 'C-Red', '4.0*0.21', '1.220 x 2.440', 20, 'Unit', 380000]],
            ],
            [
                'no' => '0468/AMI-CO/05/26', 'customer' => 'Dewi Anggraini', 'company' => 'PT Grup Sejahtera',
                'address' => 'Jl. Gatot Subroto Kav 18, Jakarta', 'phone' => '+62 856-1111-2222',
                'client_type' => 'Contractor', 'delivery_service' => 'Truck',
                'delivery_address' => 'Lokasi Proyek - Karawang', 'submitter' => 'Ahmad Fauzi', 'shipping_cost' => 3500000,
                'delivery_date' => '2026-07-01', 'note' => 'Kontrak strategis grup', 'payment_term' => 'custom', 'custom_days' => 60,
                'status' => 'rejected',
                'sup_note' => 'Stok terbatas, perlu cek ulang', 'sup_approver' => 'Sari Dewi', 'sup_date' => '2026-05-20',
                'mgr_note' => 'Tolak - jumlah melebihi stok tersedia, ajukan ulang setelah restok', 'mgr_approver' => 'Zhang Jing', 'mgr_date' => '2026-05-21',
                'wh_note' => '', 'wh_approver' => '', 'wh_date' => '', 'do_number' => '', 'invoice_number' => '', 'created_at' => '2026-05-19',
                'items' => [['SJ8038', 'Black', '4.0*0.21', '1.220 x 2.440', 100, 'Unit', 380000]],
            ],
            [
                'no' => '0466/AMI-CO/05/26', 'customer' => 'Rizky Firmansyah', 'company' => 'Startup Nusantara',
                'address' => 'Jl. Malioboro 88, Yogyakarta', 'phone' => '+62 877-3333-4444',
                'client_type' => 'End User', 'delivery_service' => 'JNE Trucking',
                'delivery_address' => 'Jl. Malioboro 88, Yogyakarta', 'submitter' => 'Novi Susanti', 'shipping_cost' => 500000,
                'delivery_date' => '2026-06-20', 'note' => 'Paket percobaan', 'payment_term' => 'COD', 'custom_days' => 0,
                'status' => 'draft',
                'sup_note' => '', 'sup_approver' => '', 'sup_date' => '', 'mgr_note' => '', 'mgr_approver' => '', 'mgr_date' => '',
                'wh_note' => '', 'wh_approver' => '', 'wh_date' => '', 'do_number' => '', 'invoice_number' => '', 'created_at' => '2026-05-26',
                'items' => [['SJ8018', 'Silver Metallic', '4.0*0.10', '1.220 x 2.440', 10, 'Unit', 280000]],
            ],
        ];
        $os = $pdo->prepare(
            'INSERT INTO orders (order_no,customer_id,customer_name,company,address,phone,client_type,delivery_service,delivery_address,submitter,shipping_cost,delivery_date,note,payment_term,custom_days,status,sup_note,sup_approver,sup_date,mgr_note,mgr_approver,mgr_date,wh_note,wh_approver,wh_date,do_number,invoice_number,created_at)
             VALUES (:no,:cid,:customer,:company,:address,:phone,:ct,:ds,:da,:sub,:ship,:dd,:note,:pt,:cd,:st,:sn,:sa,:sdt,:mn,:ma,:mdt,:wn,:wa,:wdt,:do,:inv,:ca)'
        );
        $ois = $pdo->prepare('INSERT INTO order_items (order_id,sku,color,spec,size,qty,unit,price) VALUES (?,?,?,?,?,?,?,?)');
        foreach ($orders as $o) {
            $os->execute([
                ':no' => $o['no'], ':cid' => $cid[$o['customer']] ?? null, ':customer' => $o['customer'], ':company' => $o['company'],
                ':address' => $o['address'], ':phone' => $o['phone'], ':ct' => $o['client_type'], ':ds' => $o['delivery_service'],
                ':da' => $o['delivery_address'], ':sub' => $o['submitter'], ':ship' => $o['shipping_cost'], ':dd' => $o['delivery_date'],
                ':note' => $o['note'], ':pt' => $o['payment_term'], ':cd' => $o['custom_days'], ':st' => $o['status'],
                ':sn' => $o['sup_note'], ':sa' => $o['sup_approver'], ':sdt' => $o['sup_date'],
                ':mn' => $o['mgr_note'], ':ma' => $o['mgr_approver'], ':mdt' => $o['mgr_date'],
                ':wn' => $o['wh_note'], ':wa' => $o['wh_approver'], ':wdt' => $o['wh_date'],
                ':do' => $o['do_number'], ':inv' => $o['invoice_number'], ':ca' => $o['created_at'],
            ]);
            $oid = (int) $pdo->lastInsertId();
            foreach ($o['items'] as $it) {
                $ois->execute([$oid, $it[0], $it[1], $it[2], $it[3], $it[4], $it[5], $it[6]]);
            }
        }

        // ── Delivery order (one issued by warehouse) ──
        $pdo->prepare(
            'INSERT INTO delivery_orders (do_no,order_id,customer,company,address,phone,delivery_address,delivery_service,pickup_date,issued_by,note)
             SELECT ?,o.id,?,?,?,?,?,?,?,?,? FROM orders o WHERE o.order_no = ?'
        )->execute([
            'DO-2026-001', 'Siti Rahayu', 'CV Dagang Makmur', 'Jl. Pemuda 234, Surabaya', '+62 813-9876-5432',
            'Jl. Pemuda 234, Surabaya', 'Lala Move', '2026-05-20', 'Pak Joko', 'Pickup oleh Lala Move', '0470/AMI-CO/05/26',
        ]);

        // ── Invoices + items ──
        $invoices = [
            [
                'no' => '128-AMI-05-26', 'order' => '0470/AMI-CO/05/26', 'do' => 'DO-2026-001', 'customer' => 'CV Dagang Makmur',
                'bill_to' => 'Siti Rahayu', 'address' => 'Jl. Pemuda 234, Surabaya', 'npwp' => '', 'no_po' => '001/CDM-ACP/AMI/V/2026',
                'ship' => 800000, 'subtotal' => 8400000, 'ppn' => 924000, 'total' => 9324000,
                'inv_date' => '2026-05-20', 'due' => '2026-06-19', 'issued_by' => 'Mutiara Farianda', 'note' => 'Net 30天',
                'pt' => 'custom', 'cd' => 30, 'pstatus' => 'paid', 'paid' => 9324000, 'paid_date' => '2026-05-25',
                'receipt' => 'RC-2026-001', 'method' => 'BCA Transfer', 'pnote' => 'Lunas via BCA, sudah dikonfirmasi',
                'tax_no' => '010.000-26.12345678',
                'items' => [['SJ8068', 'C-Red', '4.0*0.21', '1.220 x 2.440', 20, 'Unit', 380000]],
            ],
            [
                'no' => '127-AMI-05-26', 'order' => '0469/AMI-CO/05/26', 'do' => 'DO-2026-000', 'customer' => 'PT Maju Bersama',
                'bill_to' => 'Indra Wijaya', 'address' => 'Jl. Sudirman 100, Jakarta', 'npwp' => '01.234.567.8-091.000', 'no_po' => 'PO-MB-2026-04',
                'ship' => 1500000, 'subtotal' => 17100000, 'ppn' => 1881000, 'total' => 18981000,
                'inv_date' => '2026-05-15', 'due' => '2026-05-28', 'issued_by' => 'Mutiara Farianda', 'note' => 'Net 14天',
                'pt' => 'custom', 'cd' => 14, 'pstatus' => 'pending', 'paid' => 0, 'paid_date' => '',
                'receipt' => '', 'method' => '', 'pnote' => '', 'tax_no' => '',
                'items' => [['SJ8001', 'Pure White', '4.0*0.30', '1.220 x 2.440', 30, 'Unit', 520000]],
            ],
            [
                'no' => '126-AMI-05-26', 'order' => '0468/AMI-CO/05/26', 'do' => 'DO-2026-001', 'customer' => 'CV Anugerah Jaya',
                'bill_to' => 'Hendra Kusuma', 'address' => 'Jl. Pahlawan 56, Bekasi', 'npwp' => '', 'no_po' => '',
                'ship' => 1200000, 'subtotal' => 10700000, 'ppn' => 1177000, 'total' => 11877000,
                'inv_date' => '2026-04-20', 'due' => '2026-05-20', 'issued_by' => 'Mutiara Farianda', 'note' => 'Net 30天',
                'pt' => 'custom', 'cd' => 30, 'pstatus' => 'overdue', 'paid' => 0, 'paid_date' => '',
                'receipt' => '', 'method' => '', 'pnote' => '', 'tax_no' => '010.000-26.87654321',
                'items' => [['SJ8038', 'Black', '4.0*0.21', '1.220 x 2.440', 25, 'Unit', 380000]],
            ],
            [
                'no' => '125-AMI-04-26', 'order' => '0465/AMI-04-26', 'do' => 'DO-2026-002', 'customer' => 'PT Konstruksi Prima',
                'bill_to' => 'Bapak Bambang', 'address' => 'Jl. Gatot Subroto 12, Jakarta', 'npwp' => '02.345.678.9-012.000', 'no_po' => 'PO-KP-2026-03',
                'ship' => 2500000, 'subtotal' => 28500000, 'ppn' => 3135000, 'total' => 31635000,
                'inv_date' => '2026-04-10', 'due' => '2026-05-10', 'issued_by' => 'Mutiara Farianda', 'note' => 'Net 30天',
                'pt' => 'custom', 'cd' => 30, 'pstatus' => 'overdue', 'paid' => 15000000, 'paid_date' => '2026-05-05',
                'receipt' => 'RC-2026-002', 'method' => 'BCA Transfer', 'pnote' => 'Cicilan pertama', 'tax_no' => '010.000-26.11223344',
                'items' => [['SJ8019', 'Silver Grey', '4.0*0.30', '1.220 x 2.440', 50, 'Unit', 520000]],
            ],
        ];
        $invStmt = $pdo->prepare(
            'INSERT INTO invoices (invoice_no,order_id,do_number,customer,bill_to_name,address,npwp,no_po,currency,shipping_cost,subtotal,ppn,total,invoice_date,due_date,issued_by,note,payment_term,custom_days,payment_status,amount_paid,paid_date,receipt_no,payment_method,payment_note,tax_invoice_no)
             VALUES (:no,(SELECT id FROM orders WHERE order_no=:ord),:do,:cust,:bill,:addr,:npwp,:po,:cur,:ship,:sub,:ppn,:tot,:idate,:due,:by,:note,:pt,:cd,:ps,:paid,:pdate,:rcpt,:method,:pnote,:taxno)'
        );
        $iis = $pdo->prepare('INSERT INTO invoice_items (invoice_id,sku,color,spec,size,qty,unit,price) VALUES (?,?,?,?,?,?,?,?)');
        $payStmt = $pdo->prepare('INSERT INTO payments (invoice_id,customer,amount,pay_date,method,receipt_no,note) VALUES (?,?,?,?,?,?,?)');
        foreach ($invoices as $iv) {
            $invStmt->execute([
                ':no' => $iv['no'], ':ord' => $iv['order'], ':do' => $iv['do'], ':cust' => $iv['customer'], ':bill' => $iv['bill_to'],
                ':addr' => $iv['address'], ':npwp' => $iv['npwp'], ':po' => $iv['no_po'], ':cur' => 'IDR', ':ship' => $iv['ship'],
                ':sub' => $iv['subtotal'], ':ppn' => $iv['ppn'], ':tot' => $iv['total'], ':idate' => $iv['inv_date'], ':due' => $iv['due'],
                ':by' => $iv['issued_by'], ':note' => $iv['note'], ':pt' => $iv['pt'], ':cd' => $iv['cd'], ':ps' => $iv['pstatus'],
                ':paid' => $iv['paid'], ':pdate' => $iv['paid_date'], ':rcpt' => $iv['receipt'], ':method' => $iv['method'],
                ':pnote' => $iv['pnote'], ':taxno' => $iv['tax_no'],
            ]);
            $ivId = (int) $pdo->lastInsertId();
            foreach ($iv['items'] as $it) {
                $iis->execute([$ivId, $it[0], $it[1], $it[2], $it[3], $it[4], $it[5], $it[6]]);
            }
            if ($iv['paid'] > 0) {
                $payStmt->execute([$ivId, $iv['customer'], $iv['paid'], $iv['paid_date'], $iv['method'], $iv['receipt'], $iv['pnote']]);
            }
        }

        // Link order items to products and reserve stock for pending orders.
        $pdo->exec(
            "UPDATE order_items SET product_id = (
                 SELECT id FROM products p WHERE p.sku = order_items.sku AND p.spec = order_items.spec LIMIT 1
             ) WHERE product_id IS NULL"
        );
        $pdo->exec(
            "UPDATE products SET reserved = COALESCE((
                 SELECT SUM(oi.qty) FROM order_items oi JOIN orders o ON o.id = oi.order_id
                 WHERE oi.product_id = products.id AND o.status LIKE 'pending_%'
             ), 0)"
        );

        // ── Administrative requests (trip / expense / leave demos) ──
        $reqs = [
            ['BT-2026-001', 'trip', 'Ahmad Fauzi', 'Kunjungan pelanggan Surabaya', 'Surabaya', '', '2026-06-10', '2026-06-12', 3500000, 'Kunjungi CV Dagang Makmur & prospek baru', 'approved', 'Data lengkap', 'Rina Kusuma', '2026-06-04', 'Disetujui, hati-hati di jalan', '张经理', '2026-06-05', '', '', '', '', '', ''],
            ['EX-2026-001', 'expense', 'Sari Dewi', '五月客户拜访交通费', '', '交通', '2026-05-28', '', 750000, 'Grab + tol kunjungan pelanggan Jakarta', 'pending_mgr', 'Bukti lengkap', 'Rina Kusuma', '2026-05-29', '', '', '', '', '', '', '', '', ''],
            ['EX-2026-002', 'expense', 'Ahmad Fauzi', 'Hotel perjalanan dinas Surabaya', '', '住宿', '2026-06-12', '', 1200000, 'Hotel 2 malam sesuai BT-2026-001', 'pending_fin', 'OK', 'Rina Kusuma', '2026-06-14', 'OK sesuai anggaran', '张经理', '2026-06-15', '', '', '', '', '', ''],
            ['LV-2026-001', 'leave', 'Pak Joko', 'Izin urusan keluarga', '', '事假', '2026-06-20', '2026-06-21', 0, '', 'pending_hr', '', '', '', '', '', '', '', '', '', '', '', ''],
        ];
        $rs = $pdo->prepare(
            'INSERT INTO admin_requests (req_no,type,applicant,title,destination,category,start_date,end_date,amount,reason,status,hr_note,hr_approver,hr_date,mgr_note,mgr_approver,mgr_date,fin_note,fin_approver,fin_date,reject_note,reject_by,reject_date)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        foreach ($reqs as $r) {
            $rs->execute($r);
        }

        // Assign each customer an owner (the salesperson who last ordered for them).
        $pdo->exec(
            "UPDATE customers SET owner = (
                 SELECT o.submitter FROM orders o
                 WHERE o.customer_id = customers.id AND COALESCE(o.submitter, '') <> ''
                 ORDER BY o.id DESC LIMIT 1
             ) WHERE owner IS NULL OR owner = ''"
        );

        self::seedPermissions($pdo);
        $pdo->exec('CREATE TABLE IF NOT EXISTS app_meta (k TEXT PRIMARY KEY, v TEXT)');
        $pdo->exec("INSERT OR IGNORE INTO app_meta (k, v) VALUES ('perm_performance', '1'), ('perm_roles_v2', '1'), ('perm_export', '1'), ('pwd_policy_v1', '1'), ('perm_approvals', '1'), ('perm_insights', '1'), ('perm_insights_v2', '1'), ('perm_hr_v1', '1'), ('perm_ai_usage_v1', '1'), ('visits_v1', '1'), ('roles_v3', '1')");

        $pdo->commit();
    }

    /** Insert default role → module permissions (idempotent). */
    private static function seedPermissions(PDO $pdo): void
    {
        $rp = $pdo->prepare('INSERT OR IGNORE INTO role_permissions (role, module) VALUES (?, ?)');
        foreach (default_permissions() as $role => $mods) {
            foreach ($mods as $m) {
                $rp->execute([$role, $m]);
            }
        }
    }
}
