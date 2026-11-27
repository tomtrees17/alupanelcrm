<?php
declare(strict_types=1);

/**
 * SW-01 我的工作台 / Meja Kerja Saya (docs/任务卡-销售工作台.md).
 *
 * A field salesperson's own desk: who to follow up today (rules, no AI),
 * new stores to claim from the prospect pool with a WhatsApp opener, and a
 * pre-visit brief (facts by rule, suggestions by AI on request). Nothing to
 * fill in; only their own data; no ranking. The boss and visits_all holders
 * may open anyone's desk read-only.
 *
 * Figures reuse the existing definitions: 报价没跟 = SalesReview::pending_quotes(),
 * 该回访 / 快流失 = Insights::lists() a / b, overdue = SalesReview's invoice condition.
 */
final class Desk
{
    public const LIST_MAX = 8;
    public const ROUTE_MAX = 9;
    /**
     * Store kinds for the opener templates, matched in this order on category + store type.
     * A keyword matches at the start of a word (SW-01b: "sign" is signage, "design" is not).
     */
    public const KINDS = [
        'signage' => ['advert', 'reklame', 'sign', 'neon', 'billboard', 'digital print', 'percetakan'],
        'distributor' => ['distribut', 'supplier', 'grosir', 'agen'],
        'contractor' => ['kontraktor', 'contractor', 'konstruksi', 'aplikator', 'fasad', 'facade'],
        'interior' => ['interior', 'furnitur', 'furniture', 'kitchen', 'mebel', 'desain'],
        'shop' => ['alumin', 'kaca', 'toko', 'bangunan', 'material'],
    ];
    /** Store kind → customers.industry, for "similar customers who bought". */
    public const KIND_INDUSTRY = ['shop' => 'aluminium_shop', 'signage' => 'signage', 'contractor' => 'contractor', 'interior' => 'renovation', 'distributor' => 'distributor'];

    // ───────────────────────────── who ─────────────────────────────

    /** The logged-in user's own field-sales employee record, or null. */
    public static function self(PDO $pdo): ?array
    {
        $auth = $GLOBALS['auth'] ?? null;
        $emp = $auth !== null ? Visits::employee_of($pdo, $auth->user()) : null;
        return Visits::can_record($emp) ? $emp : null;
    }

    public static function can_open(PDO $pdo): bool
    {
        return Visits::sees_all() || self::self($pdo) !== null;
    }

    /** Field salespeople whose desk a manager may switch to. */
    public static function people(PDO $pdo): array
    {
        return $pdo->query("SELECT id, full_name FROM employees WHERE attendance_mode = 'visit' AND employment_status <> 'resigned' ORDER BY full_name COLLATE NOCASE, id")->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Whose desk this request shows: [employee, read-only]. A salesperson only
     * ever gets their own; a manager may pick anyone (read-only unless it is
     * their own). Null when the viewer may not open a desk, or a manager has
     * no own desk and picked nobody (the caller then shows the picker).
     */
    public static function target(PDO $pdo, int $requested): ?array
    {
        $own = self::self($pdo);
        if (!Visits::sees_all()) {
            return $own ? [$own, false] : null;
        }
        if ($requested > 0 && (!$own || $requested !== (int) $own['id'])) {
            $st = $pdo->prepare("SELECT * FROM employees WHERE id = ? AND attendance_mode = 'visit'");
            $st->execute([$requested]);
            $e = $st->fetch(PDO::FETCH_ASSOC);
            return $e ? [$e, true] : null;
        }
        return $own ? [$own, false] : null;
    }

    /** The CRM account names of an employee (orders.submitter / customers.owner), lower-cased. */
    public static function names(PDO $pdo, int $empId): array
    {
        $st = $pdo->prepare("SELECT DISTINCT LOWER(TRIM(name)) FROM users WHERE employee_id = ? AND TRIM(name) <> ''");
        $st->execute([$empId]);
        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Display name for the opener: the account name, else the employee's full name. */
    public static function display_name(PDO $pdo, array $emp): string
    {
        $st = $pdo->prepare("SELECT TRIM(name) FROM users WHERE employee_id = ? AND TRIM(name) <> '' ORDER BY active DESC, id LIMIT 1");
        $st->execute([(int) $emp['id']]);
        $n = (string) ($st->fetchColumn() ?: $emp['full_name']);
        return mb_convert_case($n, MB_CASE_TITLE);
    }

    private static function in(array $names): string
    {
        return implode(',', array_fill(0, max(1, count($names)), '?'));
    }

    // ───────────────────────────── today ─────────────────────────────

    /** Top line: visits this week (and last week), orders and invoiced sales this month. */
    public static function summary(PDO $pdo, int $empId, array $names, string $today): array
    {
        $monday = HrContract::add_days($today, 1 - (int) date('N', strtotime($today)));
        $count = $pdo->prepare('SELECT COUNT(*) FROM visits WHERE employee_id = ? AND date(visited_at) BETWEEN ? AND ?');
        $count->execute([$empId, $monday, $today]);
        $week = (int) $count->fetchColumn();
        $count->execute([$empId, HrContract::add_days($monday, -7), HrContract::add_days($monday, -1)]);
        $prev = (int) $count->fetchColumn();
        $orders = 0;
        $sales = 0.0;
        foreach (Dashboard::ranking($pdo, substr($today, 0, 8) . '01', $today, $today, false) as $r) {
            if (in_array(mb_strtolower(trim((string) $r['name'])), $names, true)) {
                $orders += (int) $r['orders'];
                $sales += (float) $r['sales'];
            }
        }
        return ['week' => $week, 'last_week' => $prev, 'month_orders' => $orders, 'month_sales' => $sales];
    }

    /**
     * The four lists, each cut to LIST_MAX with its full count:
     * pending (报价没跟), a (该回访), b (快流失), overdue (待收款 per customer).
     */
    public static function lists(PDO $pdo, array $config, int $empId, array $names, string $today): array
    {
        $pending = SalesReview::pending_quotes($pdo, $today)[$empId] ?? [];
        $a = [];
        $b = [];
        foreach ($names as $n) {
            $l = Insights::lists($pdo, $config, $today, $n);
            $a = array_merge($a, $l['a']);
            $b = array_merge($b, $l['b']);
        }
        $overdue = self::overdue($pdo, $names, $today);
        $cut = fn(array $rows) => ['count' => count($rows), 'rows' => array_slice($rows, 0, self::LIST_MAX)];
        return ['pending' => $cut($pending), 'a' => $cut($a), 'b' => $cut($b), 'overdue' => $cut($overdue)];
    }

    /** Overdue unpaid invoices of my customers, grouped by customer (SalesReview's condition), largest first. */
    public static function overdue(PDO $pdo, array $names, string $today): array
    {
        if ($names === []) {
            return [];
        }
        $st = $pdo->prepare('SELECT c.id, c.name, COUNT(*) n, SUM(i.total - i.amount_paid) amount, MIN(i.due_date) first_due
                               FROM invoices i JOIN orders o ON o.id = i.order_id JOIN customers c ON c.id = o.customer_id
                              WHERE i.voided_at IS NULL AND i.total - i.amount_paid > 0.5 AND COALESCE(i.due_date, \'\') <> \'\' AND i.due_date < ?
                                AND LOWER(TRIM(c.owner)) IN (' . self::in($names) . ')
                              GROUP BY c.id ORDER BY amount DESC, c.id');
        $st->execute([$today, ...$names]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    // ───────────────────────────── prospects ─────────────────────────────

    /** Stores I claimed or was given, not yet customers; days left before a self-claim goes back. */
    public static function my_prospects(PDO $pdo, array $config, int $empId, string $today): array
    {
        $st = $pdo->prepare('SELECT * FROM prospects WHERE assigned_to = ? AND is_customer = 0 AND merged_into IS NULL ORDER BY claimed DESC, assigned_at, id');
        $st->execute([$empId]);
        $days = self::claim_days($config);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $p['days_left'] = null;
            if ((int) $p['claimed'] === 1 && !empty($p['assigned_at'])) {
                $since = self::last_own_visit($pdo, (int) $p['id'], $empId, (string) $p['assigned_at']);
                $from = $since ?? substr((string) $p['assigned_at'], 0, 10);
                $p['days_left'] = $since !== null ? null : max(0, $days - (int) ((strtotime($today) - strtotime($from)) / 86400));
            }
            $out[] = $p;
        }
        return $out;
    }

    private static function last_own_visit(PDO $pdo, int $pid, int $empId, string $since): ?string
    {
        $st = $pdo->prepare('SELECT MAX(date(visited_at)) FROM visits WHERE prospect_id = ? AND employee_id = ? AND visited_at >= ?');
        $st->execute([$pid, $empId, $since]);
        $d = $st->fetchColumn();
        return $d ? (string) $d : null;
    }

    public static function claim_cap(array $config): int
    {
        return max(1, (int) ($config['desk']['claim_cap'] ?? 30));
    }

    public static function claim_days(array $config): int
    {
        return max(1, (int) ($config['desk']['claim_days'] ?? 30));
    }

    public static function claimed_count(PDO $pdo, int $empId): int
    {
        $st = $pdo->prepare('SELECT COUNT(*) FROM prospects WHERE assigned_to = ? AND claimed = 1 AND is_customer = 0 AND merged_into IS NULL');
        $st->execute([$empId]);
        return (int) $st->fetchColumn();
    }

    /** The pool: unclaimed, not customers, not merged; best score first. Phones are not selected. */
    public static function pool(PDO $pdo, array $f, int $limit = 50): array
    {
        $where = ['assigned_to IS NULL', 'is_customer = 0', 'merged_into IS NULL'];
        $args = [];
        if ($f['q'] !== '') {
            $where[] = '(name LIKE ? OR address LIKE ?)';
            array_push($args, "%{$f['q']}%", "%{$f['q']}%");
        }
        foreach (['region', 'category'] as $k) {
            if ($f[$k] !== '') {
                $where[] = "{$k} = ?";
                $args[] = $f[$k];
            }
        }
        $w = implode(' AND ', $where);
        $n = $pdo->prepare("SELECT COUNT(*) FROM prospects WHERE {$w}");
        $n->execute($args);
        $st = $pdo->prepare("SELECT id, name, category, store_type, region, priority, rating, reviews, address, lat, lng, visit_count, last_visit_at
                               FROM prospects WHERE {$w} ORDER BY priority IS NULL, CAST(priority AS REAL) DESC, rating IS NULL, CAST(rating AS REAL) DESC, id LIMIT " . max(1, $limit));
        $st->execute($args);
        return ['total' => (int) $n->fetchColumn(), 'rows' => $st->fetchAll(PDO::FETCH_ASSOC)];
    }

    public static function pool_options(PDO $pdo): array
    {
        $base = 'FROM prospects WHERE assigned_to IS NULL AND is_customer = 0 AND merged_into IS NULL';
        return [
            'regions' => $pdo->query("SELECT DISTINCT region {$base} AND COALESCE(region, '') <> '' ORDER BY region")->fetchAll(PDO::FETCH_COLUMN),
            'categories' => $pdo->query("SELECT DISTINCT category {$base} AND COALESCE(category, '') <> '' ORDER BY category")->fetchAll(PDO::FETCH_COLUMN),
        ];
    }

    /**
     * 「我来跟」: one conditional UPDATE, so of two people claiming the same store
     * at once exactly one wins. Returns '' on success, else an i18n error key.
     */
    public static function claim(PDO $pdo, array $config, int $pid, int $empId, string $by): string
    {
        if (self::claimed_count($pdo, $empId) >= self::claim_cap($config)) {
            return 'desk_err_cap';
        }
        $st = $pdo->prepare("UPDATE prospects SET assigned_to = ?, assigned_at = ?, assigned_by = ?, claimed = 1
                              WHERE id = ? AND assigned_to IS NULL AND is_customer = 0 AND merged_into IS NULL");
        $st->execute([$empId, date('Y-m-d H:i:s'), $by, $pid]);
        if ($st->rowCount() !== 1) {
            return 'desk_err_taken';
        }
        audit($pdo, 'visits', 'claim', 'prospects', $pid, self::prospect_name($pdo, $pid), "prospects.assigned_to: (空) → employee #{$empId}; claimed = 1 (我来跟)");
        return '';
    }

    /** Give a store back to the pool: my own, or (nightly) a stale self-claim. */
    public static function release(PDO $pdo, int $pid, int $empId, string $by, string $why = '自己放回'): bool
    {
        $st = $pdo->prepare('UPDATE prospects SET assigned_to = NULL, assigned_at = NULL, assigned_by = NULL, claimed = 0 WHERE id = ? AND assigned_to = ?');
        $st->execute([$pid, $empId]);
        if ($st->rowCount() !== 1) {
            return false;
        }
        audit($pdo, 'visits', 'release', 'prospects', $pid, self::prospect_name($pdo, $pid), "prospects.assigned_to: employee #{$empId} → (空); {$why}" . ($by !== '' ? "; {$by}" : ''));
        return true;
    }

    /**
     * Nightly: self-claims older than claim_days with no visit by the claimer
     * since the claim go back to the pool. Manager assignments (claimed = 0) stay.
     * @return list<int> released prospect ids
     */
    public static function auto_release(PDO $pdo, array $config, string $today): array
    {
        $days = self::claim_days($config);
        $cut = HrContract::add_days($today, -$days) . ' 23:59:59';
        $st = $pdo->prepare('SELECT p.id, p.assigned_to FROM prospects p
                              WHERE p.claimed = 1 AND p.assigned_to IS NOT NULL AND p.assigned_at IS NOT NULL AND p.assigned_at <= ?
                                AND NOT EXISTS (SELECT 1 FROM visits v WHERE v.prospect_id = p.id AND v.employee_id = p.assigned_to AND v.visited_at >= p.assigned_at)');
        $st->execute([$cut]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (self::release($pdo, (int) $r['id'], (int) $r['assigned_to'], '', "认领满 {$days} 天无拜访，夜间自动放回")) {
                $out[] = (int) $r['id'];
            }
        }
        return $out;
    }

    private static function prospect_name(PDO $pdo, int $pid): string
    {
        $st = $pdo->prepare('SELECT name FROM prospects WHERE id = ?');
        $st->execute([$pid]);
        return (string) ($st->fetchColumn() ?: "#{$pid}");
    }

    // ───────────────────────────── WhatsApp & route ─────────────────────────────

    public static function store_kind(?string $category, ?string $storeType): string
    {
        $text = trim((string) $category . ' ' . (string) $storeType);
        foreach (self::KINDS as $kind => $words) {
            foreach ($words as $w) {
                // From the start of a word, any ending: no letter or digit right before it.
                if ($text !== '' && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '/iu', $text) === 1) {
                    return $kind;
                }
            }
        }
        return 'other';
    }

    public static function opener(array $config, string $kind, string $store, string $sales): string
    {
        $tpl = (string) ($config['desk']['openers'][$kind] ?? $config['desk']['openers']['other'] ?? '');
        return strtr($tpl, ['{toko}' => trim($store), '{sales}' => trim($sales), '{brand}' => (string) ($config['company_logo'] ?? 'ALUSIGNPANEL')]);
    }

    /** 62… digits for an Indonesian number (0812… / +62 812… / 812…); '' when there are none. */
    public static function wa_number(?string $phone): string
    {
        $first = preg_split('/[\/,;]| atau | or /i', (string) $phone)[0] ?? '';
        $d = preg_replace('/\D+/', '', $first) ?? '';
        if (str_starts_with($d, '0')) {
            $d = '62' . substr($d, 1);
        } elseif (str_starts_with($d, '8')) {
            $d = '62' . $d;
        }
        return strlen($d) >= 9 ? $d : '';
    }

    /** wa.me link with the text prefilled — only for a mobile number (628…); landlines get copy only. */
    public static function wa_link(?string $phone, string $text): ?string
    {
        $n = self::wa_number($phone);
        return str_starts_with($n, '628') ? 'https://wa.me/' . $n . '?text=' . rawurlencode($text) : null;
    }

    /** Google Maps multi-stop link through up to ROUTE_MAX stores that have coordinates; null when none. */
    public static function route_url(array $prospects): ?string
    {
        $pts = [];
        foreach ($prospects as $p) {
            if ($p['lat'] !== null && $p['lng'] !== null && (float) $p['lat'] != 0.0) {
                $pts[] = round((float) $p['lat'], 6) . ',' . round((float) $p['lng'], 6);
            }
        }
        $pts = array_slice($pts, 0, self::ROUTE_MAX);
        if ($pts === []) {
            return null;
        }
        $dest = array_pop($pts);
        $q = ['api' => '1', 'destination' => $dest, 'travelmode' => 'driving'];
        if ($pts !== []) {
            $q['waypoints'] = implode('|', $pts);
        }
        return 'https://www.google.com/maps/dir/?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }

    // ───────────────────────────── pre-visit brief ─────────────────────────────

    /**
     * May this viewer open the brief of that store? A customer: owned by the desk's
     * salesperson. A prospect: theirs or still in the pool. Managers: any.
     */
    public static function can_brief(PDO $pdo, string $kind, int $id, ?array $selfEmp): bool
    {
        if (Visits::sees_all()) {
            return true;
        }
        if ($selfEmp === null) {
            return false;
        }
        if ($kind === 'customer') {
            $names = self::names($pdo, (int) $selfEmp['id']);
            $st = $pdo->prepare('SELECT 1 FROM customers WHERE id = ? AND merged_into IS NULL AND LOWER(TRIM(owner)) IN (' . self::in($names) . ')');
            $st->execute([$id, ...($names ?: [''])]);
            return (bool) $st->fetchColumn();
        }
        $st = $pdo->prepare('SELECT 1 FROM prospects WHERE id = ? AND merged_into IS NULL AND (assigned_to IS NULL OR assigned_to = ?)');
        $st->execute([$id, (int) $selfEmp['id']]);
        return (bool) $st->fetchColumn();
    }

    /** Facts by rule: the part of the brief always shown, and (minus private fields) what the model reads. */
    public static function facts(PDO $pdo, string $kind, int $id, string $today): ?array
    {
        return $kind === 'customer' ? self::customer_facts($pdo, $id, $today) : self::prospect_facts($pdo, $id);
    }

    private static function visits_of(PDO $pdo, string $col, int $id): array
    {
        $st = $pdo->prepare("SELECT date(visited_at) d, outcome, COALESCE(note, caption) note, needs, COALESCE(competitor_brand, current_supplier) brand,
                                    COALESCE(CAST(competitor_price AS TEXT), current_price) price
                               FROM visits WHERE {$col} = ? ORDER BY visited_at DESC, id DESC LIMIT 5");
        $st->execute([$id]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $out[] = ['date' => $v['d'], 'result' => $v['outcome'], 'talk' => mb_substr(trim((string) ($v['note'] ?? '')), 0, 300),
                      'needs' => $v['needs'] ? mb_substr((string) $v['needs'], 0, 200) : null, 'brand' => $v['brand'] ?: null, 'price' => $v['price'] ?: null];
        }
        return $out;
    }

    private static function customer_facts(PDO $pdo, int $id, string $today): ?array
    {
        $st = $pdo->prepare('SELECT c.*, i.last_order_date, i.last_items, i.order_count, i.total_amount, i.avg_interval, i.days_since, i.top_specs
                               FROM customers c LEFT JOIN customer_insights i ON i.customer_id = c.id WHERE c.id = ? AND c.merged_into IS NULL');
        $st->execute([$id]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) {
            return null;
        }
        $fu = $pdo->prepare('SELECT date(created_at) d, note FROM customer_followups WHERE customer_id = ? ORDER BY id DESC LIMIT 1');
        $fu->execute([$id]);
        $f = $fu->fetch(PDO::FETCH_ASSOC) ?: null;
        $od = $pdo->prepare('SELECT COUNT(*) n, COALESCE(SUM(i.total - i.amount_paid), 0) s, MIN(i.due_date) first_due FROM invoices i JOIN orders o ON o.id = i.order_id
                              WHERE o.customer_id = ? AND i.voided_at IS NULL AND i.total - i.amount_paid > 0.5 AND COALESCE(i.due_date, \'\') <> \'\' AND i.due_date < ?');
        $od->execute([$id, $today]);
        $o = $od->fetch(PDO::FETCH_ASSOC);
        return [
            'kind' => 'customer', 'id' => $id, 'name' => (string) $c['name'], 'company' => (string) ($c['company'] ?? ''),
            'industry' => $c['industry'] ?: null, 'region' => $c['region'] ?: null,
            'last_purchase' => $c['last_order_date'] ?: null, 'last_items' => $c['last_items'] ?: null,
            'usual_interval_days' => $c['avg_interval'] !== null ? (int) round((float) $c['avg_interval']) : null,
            'days_since_purchase' => $c['days_since'] !== null ? (int) $c['days_since'] : null,
            'orders_12m' => (int) ($c['order_count'] ?? 0), 'amount_12m' => round((float) ($c['total_amount'] ?? 0)),
            'top_specs' => $c['top_specs'] ?: null,
            'visits' => self::visits_of($pdo, 'customer_id', $id),
            'last_followup' => $f ? ['date' => $f['d'], 'note' => mb_substr((string) $f['note'], 0, 300)] : null,
            'overdue' => (int) $o['n'] > 0 ? ['invoices' => (int) $o['n'], 'amount' => round((float) $o['s']), 'first_due' => $o['first_due']] : null,
        ];
    }

    private static function prospect_facts(PDO $pdo, int $id): ?array
    {
        $st = $pdo->prepare('SELECT * FROM prospects WHERE id = ? AND merged_into IS NULL');
        $st->execute([$id]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) {
            return null;
        }
        $kind = self::store_kind($p['category'], $p['store_type']);
        $similar = ['industry' => self::KIND_INDUSTRY[$kind] ?? null, 'customers' => 0, 'top_specs' => []];
        if ($similar['industry'] !== null) {
            $s = $pdo->prepare('SELECT i.top_specs FROM customer_insights i JOIN customers c ON c.id = i.customer_id
                                 WHERE c.industry = ? AND c.merged_into IS NULL AND i.order_count > 0');
            $s->execute([$similar['industry']]);
            $specs = [];
            foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $row) {
                $similar['customers']++;
                foreach (explode(' / ', (string) $row) as $part) {
                    if (preg_match('/^(.+?)\s*×\s*([\d.,]+)\s*$/u', trim($part), $m)) {
                        $specs[trim($m[1])] = ($specs[trim($m[1])] ?? 0) + (float) str_replace(',', '.', $m[2]);   // Insights writes "SKU spec ×20" / "×2.5"
                    }
                }
            }
            arsort($specs);
            $similar['top_specs'] = array_slice(array_keys($specs), 0, 3);
        }
        return [
            'kind' => 'prospect', 'id' => $id, 'name' => (string) $p['name'], 'category' => $p['category'] ?: null, 'store_type' => $p['store_type'] ?: null,
            'store_kind' => $kind, 'region' => $p['region'] ?: null, 'rating' => $p['rating'] !== null ? (float) $p['rating'] : null,
            'reviews' => $p['reviews'] !== null ? (int) $p['reviews'] : null, 'priority' => $p['priority'] !== null ? (float) $p['priority'] : null,
            'visits' => self::visits_of($pdo, 'prospect_id', $id), 'similar' => $similar,
        ];
    }

    /** What the model reads: the facts without ids (no phone, address or tax data are in the facts at all). */
    public static function ai_input(array $facts, string $lang): array
    {
        unset($facts['id']);
        return ['language' => $lang === 'zh' ? 'Chinese' : 'Indonesian', 'today_store' => $facts];
    }

    public static function schema(): array
    {
        $list = ['type' => 'array', 'items' => ['type' => 'string']];
        return ['type' => 'object', 'additionalProperties' => false, 'required' => ['focus', 'bring', 'ask', 'caution'], 'properties' => [
            'focus' => ['type' => 'string'], 'bring' => $list, 'ask' => $list, 'caution' => ['type' => 'string'],
        ]];
    }

    /**
     * The facts the cache key is computed from (SW-01b). Fields that drift on their own
     * without the situation changing are left out: a customer's days since the last
     * purchase (kept only as "past the usual interval or not", so the brief is redone
     * once, the day the interval is passed) and, for a prospect, how many similar
     * customers bought (their top specifications stay). Page and model get the full facts.
     */
    public static function hash_facts(array $facts): array
    {
        if (($facts['kind'] ?? '') === 'customer') {
            $days = $facts['days_since_purchase'] ?? null;
            $usual = $facts['usual_interval_days'] ?? null;
            unset($facts['days_since_purchase']);
            $facts['past_interval'] = $days !== null && $usual !== null && $days > $usual;
        } elseif (isset($facts['similar']) && is_array($facts['similar'])) {
            unset($facts['similar']['customers']);
        }
        return $facts;
    }

    public static function facts_hash(array $facts): string
    {
        return sha1((string) json_encode(self::hash_facts($facts), JSON_UNESCAPED_UNICODE));
    }

    /** The stored suggestion for exactly these facts in this language, if any. */
    public static function cached(PDO $pdo, string $kind, int $id, string $lang, string $hash): ?array
    {
        $st = $pdo->prepare('SELECT data_json, created_at FROM visit_briefs WHERE kind = ? AND ref_id = ? AND lang = ? AND facts_hash = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$kind, $id, $lang, $hash]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? ((array) json_decode((string) $r['data_json'], true)) + ['_at' => (string) $r['created_at']] : null;
    }

    /**
     * Generate the suggestion (button press). Unchanged facts reuse the last one
     * without a call; the call layer caps a store at two calls per 24 h.
     * @return array{status:string, data:?array, error:string}
     */
    public static function generate(PDO $pdo, array $config, array $facts, string $lang, ?int $empId, string $by): array
    {
        $kind = (string) $facts['kind'];
        $id = (int) $facts['id'];
        $hash = self::facts_hash($facts);
        if (($hit = self::cached($pdo, $kind, $id, $lang, $hash)) !== null) {
            return ['status' => 'cached', 'data' => $hit, 'error' => ''];
        }
        if (!AiTask::enabled($config)) {
            return ['status' => 'off', 'data' => null, 'error' => 'AI off'];
        }
        $r = AiTask::run($pdo, $config, 'visit_brief', [
            'ref_table' => $kind === 'customer' ? 'customers' : 'prospects', 'ref_id' => $id,
            'content' => json_encode(self::ai_input($facts, $lang), JSON_UNESCAPED_UNICODE), 'schema' => self::schema(),
            'check' => fn(array $d): string => trim($d['focus']) === '' ? 'focus is empty'
                : (count($d['bring']) > 3 || count($d['ask']) > 3 ? 'bring and ask: at most 3 each' : ''),
        ]);
        if ($r['status'] !== 'ok') {
            return ['status' => $r['status'], 'data' => null, 'error' => (string) $r['error']];
        }
        $data = ['focus' => trim($r['data']['focus']), 'bring' => array_values(array_filter(array_map('trim', $r['data']['bring']))),
                 'ask' => array_values(array_filter(array_map('trim', $r['data']['ask']))), 'caution' => trim($r['data']['caution'])];
        $pdo->prepare('INSERT INTO visit_briefs (kind, ref_id, employee_id, lang, facts_hash, data_json, ai_call_id, created_by) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$kind, $id, $empId, $lang, $hash, json_encode($data, JSON_UNESCAPED_UNICODE), $r['call_id'], $by]);
        return ['status' => 'ok', 'data' => $data + ['_at' => date('Y-m-d H:i:s')], 'error' => ''];
    }
}
