<?php
declare(strict_types=1);

// Secrets (API keys, tokens) do NOT belong here: this file is tracked by git,
// and the server's nightly auto-deploy runs `git reset --hard`. Put them in
// .env (see .env.example) — gitignored, outside the web root, survives deploys.
// config.local.php (gitignored) can still override any other setting.
$config = [
    'app_name' => 'AluPanel CRM',
    'brand'    => 'AluPanel',
    'company'  => 'AMI',
    'tagline'  => 'Sales Platform',
    'currency' => 'Rp',
    'ppn_rate' => 11,           // effective PPN % of subtotal (12% VAT on DPP = subtotal×11/12)

    // Where the Pembulatan (rounding, ±Rp1–3) appears on invoices — print, Word
    // and the invoice screen alike (see invoice_display() in app/domain.php):
    // 'vat' = folded into the VAT line (finance's spreadsheet does this; chosen
    // 2026-10-21), 'line' = its own row, 'hide' = not shown.
    'invoice_rounding' => 'vat',          // invoices issued before 2026-10-21 only

    // How new invoices are calculated. 'coretax' = like DJP Coretax: 2 decimals
    // throughout, PPN = DPP Nilai Lain (11/12) × 12%, so the invoice matches the
    // tax invoice; 'legacy' = the old whole-rupiah method.
    'invoice_calc'      => 'coretax',
    'coretax_decimals'  => 'truncate',    // 'truncate' (Coretax drops the rest) or 'round'

    // ── Company letterhead (printed invoices / delivery orders) ──
    'company_full'  => 'PT ALUPANEL MULIA INDONESIA',
    'company_addr'  => 'JL Pinangsia Raya no 83, kecamatan taman sari, kelurahan pinangsia, kode pos 11110',
    'company_phone' => '',
    'company_logo'  => 'ALUSIGNPANEL',   // text logo; or drop a file at public/assets/img/logo.png
    // Seller tax ids for the Coretax Faktur import file (FA-TAX-01). Not secret (printed on
    // tax invoices); NPWP 16 digits, NITKU 22 digits (empty = NPWP + 000000, head office).
    'company_npwp'  => '1000000000213431',
    'company_nitku' => '',
    'signer_name'   => 'MUTIARA FARIANDA',
    'signer_title'  => 'Finance Manager',
    // CO "Approved By" (owner 2026-11-11): printed name and title; the signature
    // image is the one uploaded on this CRM account (用户管理 → 签名图片).
    'co_approver_name'    => 'YUAN SHUJIA',
    'co_approver_title'   => 'President Director',
    'co_approver_account' => 'Administrator',
    'banks' => [
        [
            'name' => 'Bank ICBC',
            'branch' => 'PT. Industrial and Commercial Bank Of China (Indonesia)',
            'account_name' => 'PT ALUPANEL MULIA INDONESIA',
            'account_no' => '0120010300000397082',
            'swift' => 'ICBKIDJA',
        ],
        [
            'name' => 'Bank BCA',
            'branch' => 'BCA JIEXPO KEMAYORAN',
            'account_name' => 'ALUPANEL MULIA INDONESIA PT',
            'account_no' => '7530306865',
            'swift' => 'CENAIDJA',
        ],
    ],

    // ── WhatsApp notifications ──
    // driver: 'log'    = queue + record only, nothing leaves the server (safe default)
    //         'fonnte' = Fonnte.com HTTP API (Indonesian provider)
    //         'cloud'  = Meta WhatsApp Cloud API
    // Switching provider is a config change; no business code knows the difference.
    'wa' => [
        'driver'   => 'log',
        'token'    => '',      // fonnte: API token | cloud: permanent access token
        'sender'   => '',      // cloud only: phone number ID
        'test_to'  => '',      // if set, EVERY message goes here instead of the real recipient
        'throttle' => 1,       // seconds to wait between sends (avoid provider rate limits)
    ],

    // ── AI assistant (natural-language inventory lookup) ──
    // driver: 'stub'   = deterministic keyword match, no API call, no cost (safe default)
    //         'claude' = Anthropic Messages API
    // The model only ever PICKS PRODUCTS from the catalog it is given; every stock
    // number shown to a user is read from the database afterwards, never from the model.
    'ai' => [
        'driver'      => 'stub',
        'key'         => '',                 // Anthropic API key (console.anthropic.com)
        'model'       => 'claude-sonnet-5-5',   // 库存助手 (Ai.php); cost adjustment 2026-11-27, was claude-opus-5-5
        'daily_limit' => 60,                 // inventory questions per user per day
        // Spending guards for EVERY AI call (enforced in app/Claude.php):
        'max_tokens'         => 4096,        // hard cap on output tokens per call
        'max_input_chars'    => 60000,       // requests larger than this are not sent
        'retries'            => 2,           // transient failures only (network / 429 / 5xx), with backoff
        'daily_token_budget' => 300000,      // all features + users per day; 0 = unlimited

        // ── Task layer (app/AiTask.php, FA-AI-00) ──
        // USD caps across every AI feature (inventory assistant included). Reached →
        // all AI calls are skipped until the day / month turns, features fall back
        // to manual, and the boss gets a todo. Kept under the Console workspace cap.
        'daily_usd_budget'       => 5.0,      // 0 = no cap
        'monthly_usd_budget'     => 50.0,     // 0 = no cap
        'per_record_daily_calls' => 2,        // same task on the same record within 24 h (bug guard)
        // Model tiers; each task picks a tier (or names a 'model'), never hard-coded.
        'tiers' => [
            'cheap'    => 'claude-haiku-5-5',
            'mid'      => 'claude-sonnet-5-5',
            'standard' => 'claude-opus-5-5',
        ],
        // Cost adjustment 2026-11-27: tiers per task chosen by cost; move a task back up
        // if its adoption rate (AI 使用情况) drops.
        // Per task: tier|model, effort, max_tokens, optional prompt_version
        // (default: newest prompts/{task}_v{n}.txt), optional max_input_chars.
        'tasks' => [
            'industry' => ['tier' => 'cheap', 'effort' => 'low', 'max_tokens' => 4096],   // 客户行业推断 (Enrich)
            'bank_match' => ['tier' => 'standard', 'effort' => 'medium', 'max_tokens' => 4096],   // 银行进账 ↔ 发票 (FA-AI-01)
            'order_parse' => ['tier' => 'mid', 'effort' => 'low', 'max_tokens' => 4096, 'max_input_chars' => 60000],   // 粘贴识别下单消息 (OrderParse)
            // HR-04 v3 拜访群聊 (VisitImport): free text, watermark photo, store matching, weekly digest
            'visit_parse'         => ['tier' => 'cheap', 'effort' => 'low', 'max_tokens' => 1024],
            'visit_photo_read'    => ['tier' => 'cheap', 'effort' => 'low', 'max_tokens' => 1024, 'max_input_chars' => 4000000],
            'visit_match'         => ['tier' => 'cheap', 'effort' => 'low', 'max_tokens' => 1024],
            'visit_weekly_digest' => ['tier' => 'mid', 'effort' => 'low', 'max_tokens' => 2048],
            // HR-07 销售周评 (SalesReview): team overview + two or three sentences per salesperson, once a week
            'sales_review'        => ['tier' => 'mid', 'effort' => 'low', 'max_tokens' => 8192],
            // SW-01 拜访前简报 (Desk): goal / bring / ask / caution for one store, on request
            'visit_brief'         => ['tier' => 'cheap', 'effort' => 'low', 'max_tokens' => 2048],
        ],
        // USD per million tokens (Anthropic list price, checked 2026-10). A model not
        // listed is priced as 'default' — the dearest tier, so the caps never under-count.
        'prices' => [
            'claude-opus-5-5'   => ['in' => 4.00, 'out' => 20.00, 'cache_read' => 0.20, 'cache_write' => 5.00],
            'claude-sonnet-5-5' => ['in' => 2.00, 'out' => 10.00, 'cache_read' => 0.10, 'cache_write' => 2.50],
            'claude-haiku-5-5'  => ['in' => 0.10, 'out' => 0.50, 'cache_read' => 0.01, 'cache_write' => 0.125],
            'default'           => ['in' => 10.00, 'out' => 50.00, 'cache_read' => 1.00, 'cache_write' => 12.50],
        ],
    ],

    // ── 拜访群聊导入 (HR-04 v3, app/VisitImport.php) ──
    'visits' => [
        // Competitor ACP brands read from the free text (whole words, case-insensitive). Add what the group writes.
        'competitor_brands' => ['Seven', 'Marks', 'Tajima', 'Alcopan', 'Toin', 'Alumax', 'Alpolic', 'Goodsense', 'Reynobond', 'Alcobond', 'Polybond', 'Alucobond', 'Superbond', 'Kingbond'],
        'own_brands'        => ['Alusign', 'Alusignpanel', 'Alupanel'],   // never a competitor
        'store_types'       => ['Toko', 'Workshop', 'Advertising', 'Distributor', 'Aplikator', 'Kontraktor', 'Interior'],
        // The repeated sentences of the old free-text reports (quality: "模板话占比"). Regex, case-insensitive.
        'template_patterns' => [
            'tertarik dengan alusign,?\s*sdh berikan katalog dan sample',
            'kunjungan dan perkenalan produk alusign',
            'menawarkan acp alusignpanel,?\s*untuk sementara belum ada kebutuhan',
            'perkenalan acp alusign memberikan katalog dan sampel',
        ],
        'match_auto'  => 0.95,   // unique candidate at or above → attached without asking
        'match_min'   => 0.60,   // below → no candidate: a new store, into the prospect pool
        'late_hours'  => 2,      // watermark vs message time beyond this → 补发, the watermark wins
        'ai_per_run'  => 15,     // visits per AI pass (import or button), keeps a request short
    ],

    // ── Coretax Faktur import template (FA-TAX-01, app/Faktur.php) ──
    'coretax' => [
        'kode_transaksi' => '04',        // DPP Nilai Lain
        'kode_barang'    => '760600',    // ACP sheets
        'satuan'         => 'UM.0021',   // Piece
        'tarif_ppn'      => 12,
        'negara'         => 'IDN',
        // Delivery charged on an invoice becomes its own DetailFaktur line. To confirm with finance.
        'shipping' => ['jenis' => 'B', 'kode' => '', 'nama' => 'Ongkos Kirim', 'satuan' => 'UM.0033'],
    ],

    // ── Bank statements and collection matching (FA-AI-01, app/Bank.php) ──
    'bank' => [
        'tolerance'      => 1000,   // Rp: a transfer this close to a balance counts as that balance (rounding)
        'candidate_days' => 120,    // invoices shown to the model: issued within this many days before the transfer
        'max_candidates' => 30,
        'ai_batch'       => 15,     // lines per click of 「AI 匹配」 (one model call each)
    ],

    // ── Geocoding (tools/enrich_customers.php: order address → lat/lng + kota) ──
    // driver '' = off: regions come from the address text alone (no coordinates,
    // so no map). 'google' = Google Geocoding API. Key goes in config.local.php.
    'geo' => [
        'driver' => '',
        'key'    => '',
    ],

    // ── Customer analysis (区域 / 行业 / 回访清单) ──
    'insights' => [
        // Industry classification for customers no rule matches. Uses ai.key;
        // off automatically while that key is empty.
        'industry_ai'    => true,         // model: ai.tasks.industry
        'min_confidence' => 0.7,      // below this the result is marked 待确认
        'ai_batch'       => 20,       // customers per model call
        'end_owner_max_qty' => 20,    // "personal name, no company, small orders" ⇒ 终端业主

        // Call lists (回访清单), see app/Insights.php
        'due_low'    => 0.9,          // A 该回访: days since ≥ 0.9 × usual interval …
        'due_high'   => 1.5,          // … and ≤ 1.5 ×; B 快流失: beyond 1.5 ×
        'red_factor' => 2.0,          // B: overdue by more than 2 × the interval → red
        'top_share'  => 0.2,          // C 值得多跑: top 20% by 12-month amount …
        'idle_days'  => 90,           // … and no purchase for more than 90 days
        'snooze_followup_days' => 7,  // after 记跟进 the customer leaves the lists for 7 days
        'snooze_no_need_days'  => 30, // after 无需求 for 30 days

        // kota / kabupaten (as Google or the address writes it, lowercase,
        // without the "Kota"/"Kabupaten"/"Adm." prefix) → region.
        // Anything geocoded to a kota not listed here becomes 'other'.
        'region_map' => [
            'jakarta utara' => 'jkt_utara', 'north jakarta' => 'jkt_utara', 'jakut' => 'jkt_utara',
            'jakarta barat' => 'jkt_barat', 'west jakarta' => 'jkt_barat', 'jakbar' => 'jkt_barat',
            'jakarta timur' => 'jkt_timur', 'east jakarta' => 'jkt_timur', 'jaktim' => 'jkt_timur',
            'jakarta selatan' => 'jkt_selatan', 'south jakarta' => 'jkt_selatan', 'jaksel' => 'jkt_selatan',
            'jakarta pusat' => 'jkt_pusat', 'central jakarta' => 'jkt_pusat', 'jakpus' => 'jkt_pusat',
            'tangerang' => 'tangerang', 'tangerang selatan' => 'tangerang', 'south tangerang' => 'tangerang', 'tangsel' => 'tangerang',
            'bekasi' => 'bekasi',
            'bogor' => 'bogor_depok', 'depok' => 'bogor_depok',
        ],
        // Places that are certainly outside the eight regions (address text only).
        'other_markers' => [
            'jawa tengah', 'jawa timur', 'yogyakarta', 'bali', 'sumatera', 'sumatra', 'kalimantan',
            'sulawesi', 'papua', 'lampung', 'riau', 'bandung', 'surabaya', 'semarang', 'medan',
            'makassar', 'karawang', 'purwakarta', 'serang', 'cilegon', 'sukabumi', 'cianjur', 'jember',
            'kepulauan seribu', 'tasikmalaya', 'garut', 'cirebon', 'indramayu', 'subang', 'majalengka',
            'kuningan', 'lebak', 'pandeglang', 'pontianak', 'balikpapan', 'palembang', 'batam', 'pekanbaru',
        ],
    ],

    // ── Offsite backup (tools/backup_db.php uploads each snapshot) ──
    // driver '' = off, 'oss' = Alibaba Cloud OSS. Credentials go in config.local.php.
    'offsite' => [
        'driver'     => '',
        'region'     => 'ap-southeast-5',   // Jakarta (bucket region is fixed at creation)
        'bucket'     => 'alupanel-backup-crm',
        'key_id'     => '',
        'key_secret' => '',
        'prefix'     => 'alupanel/',
    ],

    'db_path'  => __DIR__ . '/data/crm.sqlite',

    // WH-01 撤回发货: a non-admin may undo a shipment within N days of the warehouse
    // confirmation and in the same calendar month; the admin has no time limit.
    'orders' => [
        'ship_undo_days' => 7,
    ],

    // MG-01 老板提醒 (docs/任务卡-老板提醒.md): boss-only todos, rules only.
    // workdays: ISO weekday numbers (1 = Monday … 7 = Sunday); add 6 if Saturday is a working day.
    'alerts' => [
        'workdays'         => [1, 2, 3, 4, 5],
        'order_stuck_days' => 1,          // waiting on the sales manager / warehouse more than N working days
        'co_wait_days'     => 3,          // CO sent, customer not confirmed for more than N days
        'overdue_amount'   => 20000000,   // a customer's overdue sum at or above this (Rp) …
        'overdue_days'     => 30,         // … or its oldest overdue invoice at least N days late
        'bank_stale_days'  => 3,          // no statement import for more than N working days
        'no_report_days'   => 2,          // a field salesperson with no visit on the last N working days
    ],

    // SW-01 我的工作台 (docs/任务卡-销售工作台.md). Claim rules are the card's defaults
    // (owner may change): at most claim_cap self-claimed prospects at once; one with no
    // visit by its claimer for claim_days goes back to the pool overnight.
    // Openers: one Indonesian template per store kind — {toko} store, {sales} salesperson,
    // {brand} ALUSIGNPANEL. To be checked by Ridwan before go-live.
    'desk' => [
        'claim_cap'  => 30,
        'claim_days' => 30,
        'openers' => [
            'shop' => 'Selamat pagi, saya {sales} dari {brand} (PT Alupanel Mulia Indonesia), pabrikan Aluminium Composite Panel. Kami punya stok ACP siap di gudang Jakarta, lengkap warna solid, kayu, marmer dan brush. Kalau {toko} juga menjual ACP, boleh saya kirim katalog dan daftar harga untuk toko?',
            'signage' => 'Selamat pagi, saya {sales} dari {brand} (PT Alupanel Mulia Indonesia), pabrikan Aluminium Composite Panel. Untuk pekerjaan signage dan reklame kami punya ACP 3 mm stok siap di Jakarta, banyak pilihan warna. Boleh saya kirim katalog dan harga untuk {toko}? Sample juga bisa saya antar.',
            'contractor' => 'Selamat pagi, saya {sales} dari {brand} (PT Alupanel Mulia Indonesia), pabrikan Aluminium Composite Panel. Kami supply ACP 3 mm dan 4 mm untuk fasad dan interior, termasuk PVDF untuk eksterior. Kalau {toko} sedang ada proyek yang pakai ACP, boleh saya kirim katalog dan penawaran?',
            'interior' => 'Selamat pagi, saya {sales} dari {brand} (PT Alupanel Mulia Indonesia), pabrikan Aluminium Composite Panel. Kami punya ACP motif kayu, marmer dan warna solid yang banyak dipakai untuk interior dan kitchen set. Boleh saya kirim katalog untuk {toko}? Sample bisa saya antar.',
            'distributor' => 'Selamat pagi, saya {sales} dari {brand} (PT Alupanel Mulia Indonesia), pabrikan Aluminium Composite Panel dengan gudang di Jakarta. Kami sedang mencari mitra distributor. Boleh saya kirim katalog dan skema harga distributor untuk {toko}?',
            'other' => 'Selamat pagi, saya {sales} dari {brand} (PT Alupanel Mulia Indonesia), pabrikan Aluminium Composite Panel dengan stok siap di Jakarta. Boleh saya kirim katalog dan daftar harga untuk {toko}?',
        ],
        // SW-02 催款提醒: copied / sent by the salesperson themself, never automatically.
        // Facts only — no penalty, no stop of supply, no bank account (it is on the invoice).
        // {toko} customer, {sales}, {brand}, {invoices} one line each "No · due · owed", {total}.
        // To be checked by Ridwan and finance before go-live. Off → the buttons disappear.
        'reminders_enabled' => true,
        'reminders' => [
            'due_soon' => "Selamat pagi, {toko}. Saya {sales} dari {brand}. Sekadar mengingatkan, berikut invoice yang akan jatuh tempo:\n{invoices}\nTotal: {total}\nMohon konfirmasinya jika sudah dijadwalkan. Terima kasih.",
            'overdue'  => "Selamat pagi, {toko}. Saya {sales} dari {brand}. Mohon izin mengingatkan invoice berikut yang sudah melewati jatuh tempo:\n{invoices}\nTotal: {total}\nJika sudah dibayar, mohon kirim bukti transfernya supaya kami cek. Terima kasih.",
        ],
    ],
];

// .env: KEY=VALUE lines. Real environment variables work too.
$env = [];
if (is_file(__DIR__ . '/.env')) {
    foreach (file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = array_map('trim', explode('=', $line, 2));
        if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[-1] === $v[0]) {
            $v = substr($v, 1, -1);
        }
        $env[$k] = trim($v);
    }
}
$secret = fn(string $k): string => (string) ($env[$k] ?? (getenv($k) ?: ''));
if ($secret('ANTHROPIC_API_KEY') !== '') {
    $config['ai']['key'] = $secret('ANTHROPIC_API_KEY');
}
if ($secret('GOOGLE_MAPS_API_KEY') !== '') {
    $config['geo'] = ['driver' => 'google', 'key' => $secret('GOOGLE_MAPS_API_KEY')];
}
if ($secret('OSS_ACCESS_KEY_ID') !== '' && $secret('OSS_ACCESS_KEY_SECRET') !== '') {
    $config['offsite']['driver'] = 'oss';
    $config['offsite']['key_id'] = $secret('OSS_ACCESS_KEY_ID');
    $config['offsite']['key_secret'] = $secret('OSS_ACCESS_KEY_SECRET');
}
// 人力: salary encryption key (base64 of 32 random bytes). Kept out of the
// database and out of backups on purpose; losing it makes salaries unreadable.
$config['hr']['salary_key'] = $secret('HR_SALARY_KEY');
if ($secret('WA_TOKEN') !== '') {
    $config['wa']['token'] = $secret('WA_TOKEN');
}
unset($env, $secret);

$local = __DIR__ . '/config.local.php';
if (is_file($local)) {
    $override = require $local;
    if (is_array($override)) {
        $config = array_replace_recursive($config, $override);
    }
}
return $config;
