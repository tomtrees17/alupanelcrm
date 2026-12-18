<?php
declare(strict_types=1);

/**
 * SW-02 我的订单与欠款 / Order & Tagihan Saya (docs/任务卡-销售订单与欠款.md).
 *
 * Read-only views for the field salesperson on their desk: where each of my
 * orders stands, and what my customers still owe. "Mine" = orders.submitter /
 * customers.owner is one of my account names (LOWER(TRIM()), Desk::names()).
 * Nothing is written; amounts are the stored ones (order lines + shipping,
 * invoices.total / amount_paid), never recomputed.
 *
 * There is no "delivered / signed" field in the data (delivery_orders has the
 * pickup date, service, driver and plate only), so an order's last stage is
 * "DO & invoice issued".
 */
final class DeskSales
{
    public const ORDER_MAX = 20;
    public const DONE_DAYS = 14;
    public const PAID_SHOWN = 5;
    public const DUE_SOON_DAYS = 7;
    /** Unpaid = total − paid above this, as in SalesReview::overdue() / Desk::overdue(). */
    public const OWED = 0.5;

    private static function in(array $names): string
    {
        return implode(',', array_fill(0, max(1, count($names)), '?'));
    }

    // ───────────────────────────── orders ─────────────────────────────

    /**
     * Where an order stands: stage key, since (date or datetime) and extra facts.
     * A rejected order is sent back to draft with reject_by / reject_note set
     * (status 'rejected' is the older form); both read as 被退回.
     */
    public static function stage(PDO $pdo, array $o): array
    {
        $status = (string) $o['status'];
        if ($status === 'rejected' || ($status === 'draft' && trim((string) $o['reject_by']) !== '')) {
            return ['stage' => 'rejected', 'since' => $o['reject_date'] ?: $o['created_at'], 'by' => (string) $o['reject_by'], 'reason' => (string) $o['reject_note']];
        }
        if ($status === 'draft') {
            return empty($o['co_sent_at'])
                ? ['stage' => 'draft', 'since' => $o['created_at'], 'keyed_by' => (string) ($o['created_by'] ?: $o['submitter'])]
                : ['stage' => 'co_sent', 'since' => $o['co_sent_at']];
        }
        if ($status === 'pending_mgr' || $status === 'pending_sup') {
            $st = $pdo->prepare("SELECT MAX(created_at) FROM audit_log WHERE module = 'orders' AND action = 'submit' AND entity = 'order' AND entity_id = ?");
            $st->execute([(int) $o['id']]);
            return ['stage' => 'pending_mgr', 'since' => $st->fetchColumn() ?: $o['created_at']];
        }
        if ($status === 'pending_wh') {
            return ['stage' => 'pending_wh', 'since' => $o['mgr_date'] ?: $o['sup_date'] ?: $o['created_at']];
        }
        // approved: DO and invoice issued by the warehouse
        $do = $pdo->prepare('SELECT do_no, pickup_date, delivery_service, driver, vehicle_plate FROM delivery_orders WHERE order_id = ? AND voided_at IS NULL ORDER BY id DESC LIMIT 1');
        $do->execute([(int) $o['id']]);
        $d = $do->fetch(PDO::FETCH_ASSOC) ?: [];
        $inv = self::order_invoice($pdo, $o);
        return ['stage' => 'done', 'since' => $o['wh_date'] ?: $o['created_at'],
                'do_no' => $d['do_no'] ?? $o['do_number'], 'pickup_date' => ($d['pickup_date'] ?? '') ?: $o['delivery_date'],
                'service' => ($d['delivery_service'] ?? '') ?: $o['delivery_service'], 'driver' => $d['driver'] ?? null, 'plate' => $d['vehicle_plate'] ?? null,
                'invoice_no' => $inv['invoice_no'] ?? $o['invoice_number'],
                'paid' => $inv !== null ? (float) $inv['total'] - (float) $inv['amount_paid'] <= self::OWED : null];
    }

    /** The order's (non-void) invoice, if any. */
    public static function order_invoice(PDO $pdo, array $o): ?array
    {
        $st = $pdo->prepare('SELECT * FROM invoices WHERE voided_at IS NULL AND (order_id = ? OR (invoice_no = ? AND ? <> \'\')) ORDER BY id DESC LIMIT 1');
        $no = (string) ($o['invoice_number'] ?? '');
        $st->execute([(int) $o['id'], $no, $no]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * My orders still under way, plus those finished in the last DONE_DAYS days,
     * latest change first; at most $limit rows with the full count.
     */
    public static function orders(PDO $pdo, array $names, string $today, int $limit = self::ORDER_MAX): array
    {
        if ($names === []) {
            return ['count' => 0, 'rows' => []];
        }
        $cut = HrContract::add_days($today, -self::DONE_DAYS);
        $st = $pdo->prepare("SELECT * FROM orders WHERE LOWER(TRIM(submitter)) IN (" . self::in($names) . ")
                               AND (status IN ('draft', 'pending_sup', 'pending_mgr', 'pending_wh', 'rejected') OR (status = 'approved' AND COALESCE(wh_date, '') >= ?))");
        $st->execute([...$names, $cut]);
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
            $rows[] = self::row($pdo, $o);
        }
        usort($rows, fn($a, $b) => [$b['stage']['since'], $b['id']] <=> [$a['stage']['since'], $a['id']]);
        return ['count' => count($rows), 'rows' => array_slice($rows, 0, max(1, $limit))];
    }

    private static function row(PDO $pdo, array $o): array
    {
        return ['id' => (int) $o['id'], 'no' => (string) ($o['co_no'] ?: $o['order_no']), 'customer' => (string) ($o['company'] ?: $o['customer_name']),
                'total' => order_totals($pdo, (int) $o['id'])['total'], 'stage' => self::stage($pdo, $o)];
    }

    /** May the desk viewer open this order? Mine (submitter), or any for a manager. */
    public static function can_order(PDO $pdo, int $orderId, ?array $selfEmp): bool
    {
        if (Visits::sees_all()) {
            return true;
        }
        if ($selfEmp === null) {
            return false;
        }
        $names = Desk::names($pdo, (int) $selfEmp['id']);
        $st = $pdo->prepare('SELECT 1 FROM orders WHERE id = ? AND LOWER(TRIM(submitter)) IN (' . self::in($names) . ')');
        $st->execute([$orderId, ...($names ?: [''])]);
        return (bool) $st->fetchColumn();
    }

    /** One order for the read-only page: stage, lines, the invoice's amounts. No cost or margin. */
    public static function order(PDO $pdo, int $orderId): ?array
    {
        $st = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
        $st->execute([$orderId]);
        $o = $st->fetch(PDO::FETCH_ASSOC);
        if (!$o) {
            return null;
        }
        $it = $pdo->prepare('SELECT sku, spec, color, size, qty, price FROM order_items WHERE order_id = ? ORDER BY id');
        $it->execute([$orderId]);
        $inv = self::order_invoice($pdo, $o);
        return self::row($pdo, $o) + [
            'customer_id' => $o['customer_id'] !== null ? (int) $o['customer_id'] : null, 'submitter' => (string) $o['submitter'],
            'created_at' => (string) $o['created_at'], 'shipping' => (float) $o['shipping_cost'], 'items' => $it->fetchAll(PDO::FETCH_ASSOC),
            'invoice' => $inv ? ['no' => $inv['invoice_no'], 'total' => (float) $inv['total'], 'paid' => (float) $inv['amount_paid'],
                                 'owed' => max(0.0, (float) $inv['total'] - (float) $inv['amount_paid']), 'due' => $inv['due_date']] : null,
        ];
    }

    // ───────────────────────────── receivables ─────────────────────────────

    /** Unpaid, non-void invoices of my customers (through their orders). */
    private static function unpaid(PDO $pdo, array $names, ?int $customerId = null): array
    {
        $sql = 'SELECT i.*, c.id customer_id, c.name customer_name, i.total - i.amount_paid owed
                  FROM invoices i JOIN orders o ON o.id = i.order_id JOIN customers c ON c.id = o.customer_id
                 WHERE i.voided_at IS NULL AND i.total - i.amount_paid > ' . self::OWED;
        $args = [];
        if ($names !== null && $customerId === null) {
            $sql .= ' AND LOWER(TRIM(c.owner)) IN (' . self::in($names) . ')';
            $args = $names ?: [''];
        }
        if ($customerId !== null) {
            $sql .= ' AND c.id = ?';
            $args[] = $customerId;
        }
        $st = $pdo->prepare($sql . ' ORDER BY i.due_date IS NULL, i.due_date, i.id');
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function overdue_inv(array $i, string $today): bool
    {
        return (string) ($i['due_date'] ?? '') !== '' && (string) $i['due_date'] < $today;
    }

    /** Top figures and one row per customer, largest overdue first. */
    public static function receivables(PDO $pdo, array $names, string $today): array
    {
        $soon = HrContract::add_days($today, self::DUE_SOON_DAYS);
        $top = ['owed' => 0.0, 'overdue' => 0.0, 'due_soon' => 0.0];
        $by = [];
        foreach ($names === [] ? [] : self::unpaid($pdo, $names) as $i) {
            $owed = (float) $i['owed'];
            $late = self::overdue_inv($i, $today);
            $top['owed'] += $owed;
            $top['overdue'] += $late ? $owed : 0.0;
            $top['due_soon'] += !$late && (string) ($i['due_date'] ?? '') !== '' && $i['due_date'] <= $soon ? $owed : 0.0;
            $c = (int) $i['customer_id'];
            $by[$c] ??= ['id' => $c, 'name' => (string) $i['customer_name'], 'owed' => 0.0, 'overdue' => 0.0, 'first_due' => null, 'invoices' => 0];
            $by[$c]['owed'] += $owed;
            $by[$c]['overdue'] += $late ? $owed : 0.0;
            $by[$c]['invoices']++;
            if ((string) ($i['due_date'] ?? '') !== '' && ($by[$c]['first_due'] === null || $i['due_date'] < $by[$c]['first_due'])) {
                $by[$c]['first_due'] = $i['due_date'];
            }
        }
        $rows = array_values($by);
        usort($rows, fn($a, $b) => [$b['overdue'], $b['owed'], $a['id']] <=> [$a['overdue'], $a['owed'], $b['id']]);
        return ['top' => $top, 'customers' => $rows];
    }

    /** May the desk viewer open this customer's receivables? Mine (owner), or any for a manager. */
    public static function can_customer(PDO $pdo, int $customerId, ?array $selfEmp): bool
    {
        if (Visits::sees_all()) {
            return true;
        }
        if ($selfEmp === null) {
            return false;
        }
        $names = Desk::names($pdo, (int) $selfEmp['id']);
        $st = $pdo->prepare('SELECT 1 FROM customers WHERE id = ? AND merged_into IS NULL AND LOWER(TRIM(owner)) IN (' . self::in($names) . ')');
        $st->execute([$customerId, ...($names ?: [''])]);
        return (bool) $st->fetchColumn();
    }

    /** Due-state label of an unpaid invoice: [key, days]. */
    public static function due_state(?string $due, string $today): array
    {
        if ((string) $due === '') {
            return ['no_due', 0];
        }
        $days = (int) round((strtotime((string) $due) - strtotime($today)) / 86400);
        return $days < 0 ? ['overdue', -$days] : ['due_in', $days];
    }

    /** One customer: unpaid invoices with their payments, and the last PAID_SHOWN paid ones. */
    public static function customer(PDO $pdo, int $customerId, string $today): ?array
    {
        $st = $pdo->prepare('SELECT id, name, company, phone, owner FROM customers WHERE id = ?');
        $st->execute([$customerId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) {
            return null;
        }
        $pay = $pdo->prepare('SELECT COALESCE(NULLIF(pay_date, \'\'), date(created_at)) d, amount, reversal_of, noncash, note FROM payments WHERE invoice_id = ? ORDER BY d, id');
        $unpaid = [];
        foreach (self::unpaid($pdo, [], $customerId) as $i) {
            $pay->execute([(int) $i['id']]);
            $unpaid[] = ['id' => (int) $i['id'], 'no' => (string) $i['invoice_no'], 'date' => $i['invoice_date'], 'due' => $i['due_date'],
                         'total' => (float) $i['total'], 'paid' => (float) $i['amount_paid'], 'owed' => (float) $i['owed'],
                         'state' => self::due_state($i['due_date'], $today), 'payments' => $pay->fetchAll(PDO::FETCH_ASSOC)];
        }
        $paid = $pdo->prepare('SELECT i.id, i.invoice_no, i.total, COALESCE(NULLIF(i.paid_date, \'\'), (SELECT MAX(COALESCE(NULLIF(p.pay_date, \'\'), date(p.created_at))) FROM payments p WHERE p.invoice_id = i.id)) paid_on
                                 FROM invoices i JOIN orders o ON o.id = i.order_id
                                WHERE o.customer_id = ? AND i.voided_at IS NULL AND i.total - i.amount_paid <= ' . self::OWED . ' AND i.total > 0
                                ORDER BY paid_on DESC, i.id DESC LIMIT ' . self::PAID_SHOWN);
        $paid->execute([$customerId]);
        return ['customer' => $c, 'unpaid' => $unpaid, 'paid' => $paid->fetchAll(PDO::FETCH_ASSOC)];
    }

    // ───────────────────────────── reminder ─────────────────────────────

    /**
     * The reminder text for a customer (template from config desk.reminders, no AI):
     * the overdue one listing the overdue invoices when there are any, else the
     * due-soon one listing what is still open. Null when nothing is owed or reminders are off.
     */
    public static function reminder(array $config, array $detail, string $sales, string $today): ?string
    {
        if (empty($config['desk']['reminders_enabled'] ?? true) || $detail['unpaid'] === []) {
            return null;
        }
        $late = array_values(array_filter($detail['unpaid'], fn($i) => $i['state'][0] === 'overdue'));
        $kind = $late ? 'overdue' : 'due_soon';
        $list = $late ?: $detail['unpaid'];
        $tpl = (string) ($config['desk']['reminders'][$kind] ?? '');
        if ($tpl === '') {
            return null;
        }
        $lines = array_map(fn($i) => $i['no'] . ' · ' . ((string) $i['due'] !== '' ? Hr::dmy((string) $i['due']) : '-') . ' · ' . idr($i['owed']), $list);
        return strtr($tpl, [
            '{toko}' => trim((string) $detail['customer']['name']), '{sales}' => trim($sales), '{brand}' => (string) ($config['company_logo'] ?? 'ALUSIGNPANEL'),
            '{invoices}' => implode("\n", $lines), '{total}' => idr(array_sum(array_column($list, 'owed'))),
        ]);
    }
}
