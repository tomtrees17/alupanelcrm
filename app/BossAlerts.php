<?php
declare(strict_types=1);

/**
 * MG-01 老板提醒 (docs/任务卡-老板提醒.md): exceptions the boss should know about,
 * as boss-only todos in the existing todo centre (hr_todos, employee_id NULL,
 * Hr::BOSS_TODO_TYPES). Rules only, no AI; nobody else sees them; nothing is
 * chased or acted on automatically.
 *
 * Each check returns [ref => facts]. sync() creates a todo for a new hit and
 * closes (done, handled_by 'system') an open one whose condition is gone. A ref
 * the boss closed by hand is never raised again; the ref carries the state that
 * makes it "the same thing" (order status, earliest due date, gap start …), so a
 * new round of the same problem gets a new ref. Titles are not stored: the todo
 * list renders them from current data (title()).
 */
final class BossAlerts
{
    public const TYPES = ['order_stuck', 'co_unconfirmed', 'overdue_big', 'stock_low', 'bank_stale', 'no_report', 'visit_import_stale'];

    /** Defaults; config alerts.* overrides. */
    public static function cfg(array $config): array
    {
        return array_replace([
            'workdays' => [1, 2, 3, 4, 5], 'order_stuck_days' => 1, 'co_wait_days' => 3,
            'overdue_amount' => 20000000, 'overdue_days' => 30, 'bank_stale_days' => 3, 'no_report_days' => 2,
        ], (array) ($config['alerts'] ?? []));
    }

    // ───────────────────────────── working days ─────────────────────────────

    public static function is_workday(string $date, array $workdays): bool
    {
        return in_array((int) date('N', strtotime($date)), array_map('intval', $workdays), true);
    }

    /** Working days after $from up to and including $to (Friday → Monday = 1). */
    public static function workdays_between(string $from, string $to, array $workdays): int
    {
        $n = 0;
        for ($d = HrContract::add_days(substr($from, 0, 10), 1); $d <= $to; $d = HrContract::add_days($d, 1)) {
            $n += self::is_workday($d, $workdays) ? 1 : 0;
        }
        return $n;
    }

    /** The last $n working days on or before $date, oldest first. */
    public static function last_workdays(string $date, int $n, array $workdays): array
    {
        $out = [];
        for ($d = $date, $guard = 0; count($out) < $n && $guard < 60; $d = HrContract::add_days($d, -1), $guard++) {
            if (self::is_workday($d, $workdays)) {
                array_unshift($out, $d);
            }
        }
        return $out;
    }

    // ───────────────────────────── the checks ─────────────────────────────

    /** Orders waiting on the sales manager or the warehouse for more than N working days. */
    public static function order_stuck(PDO $pdo, array $c, string $today): array
    {
        $out = [];
        $sub = $pdo->prepare("SELECT MAX(created_at) FROM audit_log WHERE module = 'orders' AND action = 'submit' AND entity = 'order' AND entity_id = ?");
        foreach ($pdo->query("SELECT id, order_no, co_no, company, customer_name, status, created_at, mgr_date, sup_date FROM orders
                               WHERE status IN ('pending_sup', 'pending_mgr', 'pending_wh')")->fetchAll(PDO::FETCH_ASSOC) as $o) {
            if ($o['status'] === 'pending_wh') {
                $since = (string) ($o['mgr_date'] ?: $o['sup_date'] ?: $o['created_at']);
            } else {
                $sub->execute([(int) $o['id']]);
                $since = (string) ($sub->fetchColumn() ?: $o['created_at']);
            }
            $days = self::workdays_between($since, $today, $c['workdays']);
            if ($days > (int) $c['order_stuck_days']) {
                $out[$o['id'] . ':' . $o['status']] = ['days' => $days];
            }
        }
        return $out;
    }

    /** Drafts whose CO went to the customer more than N days ago, still unconfirmed. */
    public static function co_unconfirmed(PDO $pdo, array $c, string $today): array
    {
        $out = [];
        $cut = HrContract::add_days($today, -(int) $c['co_wait_days']);
        $st = $pdo->prepare("SELECT id FROM orders WHERE status = 'draft' AND COALESCE(co_sent_at, '') <> '' AND date(co_sent_at) < ?");
        $st->execute([$cut]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $out[(string) $id] = [];
        }
        return $out;
    }

    /** Customers with a big overdue sum or an old overdue invoice (SalesReview / Desk overdue condition). */
    public static function overdue_big(PDO $pdo, array $c, string $today): array
    {
        $out = [];
        $old = HrContract::add_days($today, -(int) $c['overdue_days']);
        $st = $pdo->prepare('SELECT c.id, SUM(i.total - i.amount_paid) s, MIN(i.due_date) first_due
                               FROM invoices i JOIN orders o ON o.id = i.order_id JOIN customers c ON c.id = o.customer_id
                              WHERE i.voided_at IS NULL AND i.total - i.amount_paid > 0.5 AND COALESCE(i.due_date, \'\') <> \'\' AND i.due_date < ?
                              GROUP BY c.id');
        $st->execute([$today]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ((float) $r['s'] >= (float) $c['overdue_amount'] || $r['first_due'] <= $old) {
                $out[$r['id'] . ':' . $r['first_due']] = [];
            }
        }
        return $out;
    }

    public static function low_stock_count(PDO $pdo): int
    {
        return (int) $pdo->query('SELECT COUNT(*) FROM products WHERE min_stock > 0 AND stock - reserved <= min_stock')->fetchColumn();
    }

    /** One todo for the whole company while any specification is at or below its own safety stock. */
    public static function stock_low(PDO $pdo, array $c, string $today): array
    {
        return self::low_stock_count($pdo) > 0 ? ['low' => []] : [];
    }

    /**
     * Bank accounts with no statement import for more than N working days. An
     * account never imported counts from the day it was created (owner 2026-11-27: no preference, the default).
     */
    public static function bank_stale(PDO $pdo, array $c, string $today): array
    {
        $out = [];
        foreach ($pdo->query('SELECT a.id, date(a.created_at) created, (SELECT MAX(date(imported_at)) FROM bank_imports b WHERE b.account_id = a.id) last FROM bank_accounts a')->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $last = (string) ($a['last'] ?: $a['created']);
            if (self::workdays_between($last, $today, $c['workdays']) > (int) $c['bank_stale_days']) {
                $out[$a['id'] . ':' . ($a['last'] ?: 'none')] = [];
            }
        }
        return $out;
    }

    /**
     * The last day the WhatsApp group import covers: the date of the newest
     * imported visit message (owner 2026-11-27). Null when nothing was imported.
     */
    public static function import_coverage(PDO $pdo): ?string
    {
        $d = $pdo->query("SELECT MAX(date(wa_message_ts)) FROM visits WHERE source = 'wa_import' AND wa_message_ts IS NOT NULL")->fetchColumn();
        return $d ? (string) $d : null;
    }

    /**
     * Field salespeople with no visit on the last N working days up to yesterday.
     * Only judged when the group import covers those days; otherwise one
     * visit_import_stale ("not imported yet, cannot tell") instead. New staff with
     * fewer than N working days are left out. There is no leave data, so leave is not considered.
     * @return array{no_report: array, visit_import_stale: array}
     */
    public static function reports(PDO $pdo, array $c, string $today): array
    {
        $n = max(1, (int) $c['no_report_days']);
        $window = self::last_workdays(HrContract::add_days($today, -1), $n, $c['workdays']);
        if ($window === []) {
            return ['no_report' => [], 'visit_import_stale' => []];
        }
        $cover = self::import_coverage($pdo);
        $lastImport = (string) ($pdo->query('SELECT MAX(date(created_at)) FROM wa_imports')->fetchColumn() ?: '');
        if ($cover === null || $cover < end($window)) {
            return ['no_report' => [], 'visit_import_stale' => [($lastImport !== '' ? $lastImport : 'none') => ['cover' => $cover]]];
        }
        $out = [];
        $lastVisit = $pdo->prepare('SELECT MAX(date(visited_at)) FROM visits WHERE employee_id = ? AND date(visited_at) <= ?');
        foreach ($pdo->query("SELECT id, join_date, date(created_at) created FROM employees WHERE attendance_mode = 'visit' AND employment_status <> 'resigned'")->fetchAll(PDO::FETCH_ASSOC) as $e) {
            $start = (string) ($e['join_date'] ?: $e['created']);
            // new staff: fewer than N working days since they started (the start day counts)
            if (self::workdays_between(HrContract::add_days($start, -1), end($window), $c['workdays']) < $n) {
                continue;
            }
            $lastVisit->execute([(int) $e['id'], end($window)]);
            $last = (string) ($lastVisit->fetchColumn() ?: '');
            if ($last !== '' && $last >= $window[0]) {
                continue;   // a visit inside the window
            }
            // the gap starts on the first working day after the last visit (or after starting)
            $from = $last !== '' ? $last : HrContract::add_days($start, -1);
            $gap = HrContract::add_days($from, 1);
            while (!self::is_workday($gap, $c['workdays'])) {
                $gap = HrContract::add_days($gap, 1);
            }
            $out[$e['id'] . ':' . $gap] = ['days' => self::workdays_between($from, end($window), $c['workdays'])];
        }
        return ['no_report' => $out, 'visit_import_stale' => []];
    }

    /** All current hits, by type. */
    public static function hits(PDO $pdo, array $config, string $today): array
    {
        $c = self::cfg($config);
        $r = self::reports($pdo, $c, $today);
        return [
            'order_stuck' => self::order_stuck($pdo, $c, $today), 'co_unconfirmed' => self::co_unconfirmed($pdo, $c, $today),
            'overdue_big' => self::overdue_big($pdo, $c, $today), 'stock_low' => self::stock_low($pdo, $c, $today),
            'bank_stale' => self::bank_stale($pdo, $c, $today), 'no_report' => $r['no_report'], 'visit_import_stale' => $r['visit_import_stale'],
        ];
    }

    // ───────────────────────────── sync ─────────────────────────────

    /** Why an open todo closes by itself (handled_note). */
    private const RESOLVED = [
        'order_stuck' => '订单已进入下一步', 'co_unconfirmed' => '客户已确认 / 已提交', 'overdue_big' => '已收清或低于门槛',
        'stock_low' => '库存已补足', 'bank_stale' => '已导入流水', 'no_report' => '已有拜访记录，或群聊尚未导入无法判断', 'visit_import_stale' => '群聊已导入',
    ];

    /**
     * New hit → open todo (due today). Open todo no longer hit → done by 'system'.
     * A ref the boss closed by hand is never raised again; one closed by the system
     * may come back when the condition returns.
     * @return array{created:int, closed:int, by_type:array<string,int>}
     */
    public static function sync(PDO $pdo, array $config, string $today): array
    {
        $hits = self::hits($pdo, $config, $today);
        $open = $pdo->prepare("SELECT id FROM hr_todos WHERE type = ? AND employee_id IS NULL AND ref = ? AND status = 'open'");
        $manual = $pdo->prepare("SELECT 1 FROM hr_todos WHERE type = ? AND employee_id IS NULL AND ref = ? AND status <> 'open' AND COALESCE(handled_by, '') <> 'system'");
        $ins = $pdo->prepare('INSERT INTO hr_todos (type, employee_id, ref, due_date) VALUES (?, NULL, ?, ?)');
        $close = $pdo->prepare("UPDATE hr_todos SET status = 'done', handled_by = 'system', handled_at = datetime('now','localtime'), handled_note = ? WHERE id = ?");
        $created = 0;
        $closed = 0;
        $pdo->beginTransaction();
        foreach ($hits as $type => $refs) {
            foreach (array_keys($refs) as $ref) {
                $ref = (string) $ref;
                $open->execute([$type, $ref]);
                if ($open->fetchColumn()) {
                    continue;
                }
                $manual->execute([$type, $ref]);
                if ($manual->fetchColumn()) {
                    continue;
                }
                $ins->execute([$type, $ref, $today]);
                $created++;
            }
            $st = $pdo->prepare("SELECT id, ref FROM hr_todos WHERE type = ? AND employee_id IS NULL AND status = 'open'");
            $st->execute([$type]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) {
                if (!isset($refs[$t['ref']])) {
                    $close->execute([self::RESOLVED[$type], (int) $t['id']]);
                    $closed++;
                }
            }
        }
        $pdo->commit();
        return ['created' => $created, 'closed' => $closed, 'by_type' => array_map('count', $hits)];
    }

    // ───────────────────────────── display ─────────────────────────────

    /**
     * The todo's sentence and link, from current data (nothing stored but type + ref).
     * @return array{text:string, link:?string}
     */
    public static function title(PDO $pdo, array $config, string $type, string $ref, string $today): array
    {
        $c = self::cfg($config);
        $dmy = fn($d) => $d ? Hr::dmy(substr((string) $d, 0, 10)) : '—';
        [$a, $b] = array_pad(explode(':', $ref, 2), 2, '');
        $gone = ['text' => t('hrtodo_gone'), 'link' => null];
        switch ($type) {
            case 'order_stuck':
            case 'co_unconfirmed':
                $st = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
                $st->execute([(int) $a]);
                $o = $st->fetch(PDO::FETCH_ASSOC);
                if (!$o) {
                    return $gone;
                }
                $no = (string) ($o['co_no'] ?: $o['order_no']);
                $cust = (string) ($o['company'] ?: $o['customer_name']);
                if ($type === 'co_unconfirmed') {
                    $days = (int) ((strtotime($today) - strtotime(substr((string) $o['co_sent_at'], 0, 10))) / 86400);
                    return ['text' => sprintf(t('hrtodo_t_co_unconfirmed'), $no, $cust, $days, (string) $o['submitter']), 'link' => url('orders.show', ['id' => (int) $o['id']])];
                }
                $stuck = self::order_stuck($pdo, $c, $today)[$ref]['days'] ?? null;
                $where = t($b === 'pending_wh' ? 'hrtodo_at_wh' : 'hrtodo_at_mgr');
                return ['text' => $stuck !== null ? sprintf(t('hrtodo_t_order_stuck'), $no, $cust, $where, $stuck) : sprintf(t('hrtodo_t_order_moved'), $no, $cust),
                        'link' => url('orders.show', ['id' => (int) $o['id']])];
            case 'overdue_big':
                $st = $pdo->prepare('SELECT c.name, COALESCE(SUM(CASE WHEN i.due_date < ? THEN i.total - i.amount_paid END), 0) s
                                       FROM customers c LEFT JOIN orders o ON o.customer_id = c.id
                                       LEFT JOIN invoices i ON i.order_id = o.id AND i.voided_at IS NULL AND i.total - i.amount_paid > 0.5 AND COALESCE(i.due_date, \'\') <> \'\'
                                      WHERE c.id = ? GROUP BY c.id');
                $st->execute([$today, (int) $a]);
                $r = $st->fetch(PDO::FETCH_ASSOC);
                return $r ? ['text' => sprintf(t('hrtodo_t_overdue_big'), (string) $r['name'], idr((float) $r['s']), $dmy($b)), 'link' => url('desk.customer', ['id' => (int) $a])] : $gone;
            case 'stock_low':
                return ['text' => sprintf(t('hrtodo_t_stock_low'), self::low_stock_count($pdo)), 'link' => url('inventory.index', ['low' => 1])];
            case 'bank_stale':
                $st = $pdo->prepare('SELECT bank, last4 FROM bank_accounts WHERE id = ?');
                $st->execute([(int) $a]);
                $acc = $st->fetch(PDO::FETCH_ASSOC);
                if (!$acc) {
                    return $gone;
                }
                $last = $pdo->prepare('SELECT MAX(date(imported_at)) FROM bank_imports WHERE account_id = ?');
                $last->execute([(int) $a]);
                $l = (string) ($last->fetchColumn() ?: '');
                $since = $l !== '' ? $l : (string) $pdo->query('SELECT date(created_at) FROM bank_accounts WHERE id = ' . (int) $a)->fetchColumn();
                $acct = $acc['bank'] . ' ·' . $acc['last4'];
                return ['text' => $l !== '' ? sprintf(t('hrtodo_t_bank_stale'), $acct, self::workdays_between($since, $today, $c['workdays']), $dmy($l))
                                            : sprintf(t('hrtodo_t_bank_never'), $acct, $dmy($since)), 'link' => url('bank.index')];
            case 'no_report':
                $st = $pdo->prepare('SELECT full_name FROM employees WHERE id = ?');
                $st->execute([(int) $a]);
                $name = $st->fetchColumn();
                if ($name === false) {
                    return $gone;
                }
                $days = self::reports($pdo, $c, $today)['no_report'][$ref]['days'] ?? null;
                return ['text' => $days !== null ? sprintf(t('hrtodo_t_no_report'), (string) $name, $days, $dmy($b)) : sprintf(t('hrtodo_t_no_report_since'), (string) $name, $dmy($b)),
                        'link' => url('desk.index', ['emp' => (int) $a])];
            case 'visit_import_stale':
                $cover = self::import_coverage($pdo);
                return ['text' => sprintf(t('hrtodo_t_visit_import_stale'), $a === 'none' ? '—' : $dmy($a), $cover ? $dmy($cover) : '—'), 'link' => url('visits.import')];
        }
        return $gone;
    }
}
