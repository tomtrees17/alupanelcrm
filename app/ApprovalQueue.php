<?php
declare(strict_types=1);

/**
 * UI-01 连续审批 / Persetujuan beruntun (docs/任务卡-字号与连续审批.md).
 *
 * "等我批" for the two things the boss approves one after another:
 *   - sales orders at the manager stage (pending_mgr; pending_sup is its legacy name),
 *     approved by admin and the roles order_action_roles('pending_mgr') names;
 *   - administrative requests at the manager stage (pending_mgr), approved by admin
 *     and the role request_action_role('pending_mgr') names — never one's own.
 * The warehouse stage, finance's payment confirmation and HR's step are not here:
 * those pages stay exactly as they were.
 *
 * Nothing about who may approve or what an approval does changes: the batch runs
 * the existing single-approval function on each item (its permission check, stock
 * check, audit_log line and notifications included) and only adds a fresh stage
 * check under a write lock, so an item someone else already handled is skipped,
 * never approved twice.
 */
final class ApprovalQueue
{
    /** Order statuses that are the manager approval step. */
    public const ORDER_STAGES = ['pending_mgr', 'pending_sup'];
    /** The request status that is the manager approval step. */
    public const REQUEST_STAGE = 'pending_mgr';
    /** Upper bound on one batch (a page of the list holds 50). */
    public const BATCH_MAX = 200;

    // ───────────────────────────── who ─────────────────────────────

    /** May this user approve orders at the manager stage (and so use the queue)? */
    public static function can_orders(?object $auth): bool
    {
        if ($auth === null || !$auth->check()) {
            return false;
        }
        if ($auth->isAdmin()) {
            return true;
        }
        $role = (string) ($auth->user()['role'] ?? '');
        foreach (self::ORDER_STAGES as $s) {
            if (in_array($role, order_action_roles($s), true)) {
                return true;
            }
        }
        return false;
    }

    /** May this user approve requests at the manager stage? */
    public static function can_requests(?object $auth): bool
    {
        if ($auth === null || !$auth->check()) {
            return false;
        }
        return $auth->isAdmin() || (string) ($auth->user()['role'] ?? '') === (string) request_action_role(self::REQUEST_STAGE);
    }

    // ───────────────────────────── queues ─────────────────────────────

    /** Orders waiting for the manager approval, in the list's order (newest first). Queried fresh each call. */
    public static function order_ids(PDO $pdo): array
    {
        $in = implode(',', array_map(fn($s) => $pdo->quote($s), self::ORDER_STAGES));
        return array_map('intval', $pdo->query("SELECT id FROM orders WHERE status IN ({$in}) ORDER BY id DESC")->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Requests waiting for this user's manager approval, newest first; one's own never (separation of duties). */
    public static function request_ids(PDO $pdo, object $auth): array
    {
        $sql = 'SELECT id FROM admin_requests WHERE status = ?';
        $args = [self::REQUEST_STAGE];
        if (!$auth->isAdmin()) {
            $sql .= " AND COALESCE(applicant, '') <> ?";
            $args[] = (string) ($auth->user()['name'] ?? '');
        }
        $st = $pdo->prepare($sql . ' ORDER BY id DESC');
        $st->execute($args);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** ['pos' => 3, 'total' => 7] when $id is in the queue, else null. */
    public static function position(array $ids, int $id): ?array
    {
        $i = array_search($id, $ids, true);
        return $i === false ? null : ['pos' => $i + 1, 'total' => count($ids)];
    }

    /**
     * Where 下一单 / 上一单 leads from $fromId, which may already have left the
     * queue (just approved, or handled by someone else): the neighbour in list
     * order, wrapping round so a skipped one comes back. Null when nothing else waits.
     */
    public static function step(array $ids, int $fromId, string $dir = 'next'): ?int
    {
        $others = array_values(array_filter($ids, fn(int $i) => $i !== $fromId));
        if (!$others) {
            return null;
        }
        if ($dir === 'prev') {
            $above = array_filter($others, fn(int $i) => $i > $fromId);
            return $above ? min($above) : $others[count($others) - 1];
        }
        $below = array_filter($others, fn(int $i) => $i < $fromId);
        return $below ? max($below) : $others[0];
    }

    // ───────────────────────────── what the list shows ─────────────────────────────

    /** Positive unique ids from a posted list, capped. */
    public static function clean_ids($raw): array
    {
        $ids = [];
        foreach ((array) $raw as $v) {
            $n = (int) $v;
            if ($n > 0) {
                $ids[$n] = $n;
            }
        }
        return array_slice(array_values($ids), 0, self::BATCH_MAX);
    }

    private static function in_list(array $ids): string
    {
        return implode(',', array_map('intval', $ids)) ?: '0';
    }

    /**
     * What the approver decides on, per order (keyed by id, newest first): sheets,
     * amount incl. tax and shipping (as on the order), payment, submitted time.
     */
    public static function order_rows(PDO $pdo, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $out = [];
        foreach ($pdo->query(
            "SELECT o.id, o.order_no, o.customer_name, o.company, o.submitter, o.payment_term, o.custom_days, o.status,
                    o.mgr_approver, o.reject_by, o.created_at,
                    (SELECT COALESCE(SUM(qty), 0) FROM order_items WHERE order_id = o.id) AS sheets,
                    (SELECT COALESCE(SUM(qty * price), 0) FROM order_items WHERE order_id = o.id) + COALESCE(o.shipping_cost, 0) AS amount,
                    (SELECT MAX(created_at) FROM audit_log WHERE module = 'orders' AND action = 'submit' AND entity = 'order' AND entity_id = o.id) AS submitted_at
               FROM orders o WHERE o.id IN (" . self::in_list($ids) . ') ORDER BY o.id DESC'
        )->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $r['submitted_at'] = $r['submitted_at'] ?: $r['created_at'];
            $out[(int) $r['id']] = $r;
        }
        return $out;
    }

    /** Same for requests: type, applicant, subject, amount, submitted time. */
    public static function request_rows(PDO $pdo, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $out = [];
        foreach ($pdo->query(
            "SELECT r.*, (SELECT MAX(created_at) FROM audit_log WHERE module = 'approvals' AND action = 'submit' AND entity = 'request' AND entity_id = r.id) AS submitted_at
               FROM admin_requests r WHERE r.id IN (" . self::in_list($ids) . ') ORDER BY r.id DESC'
        )->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $r['submitted_at'] = $r['submitted_at'] ?: $r['created_at'];
            $out[(int) $r['id']] = $r;
        }
        return $out;
    }

    /** 现款 / 账期: CBD and COD are paid around delivery, a custom term is credit. */
    public static function pay_label(?string $term, $days): string
    {
        $term = (string) $term;
        if ($term === 'custom') {
            return sprintf(t('aq_pay_credit'), (int) $days);
        }
        return $term === '' ? '—' : t('aq_pay_cash') . ' · ' . $term;
    }

    /** "2026-12-22 09:58:12" → "22-12-2026 09:58" (dates on screen are DD-MM-YYYY). */
    public static function dmy_hm(?string $dt): string
    {
        if ($dt === null || !preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/', $dt, $m)) {
            return '';
        }
        return "{$m[3]}-{$m[2]}-{$m[1]}" . (isset($m[4]) ? " {$m[4]}:{$m[5]}" : '');
    }

    /** Why an order left the manager stage: "当前：待仓库出货（tania 已处理）". */
    public static function order_state_reason(array $o): string
    {
        $who = (string) (in_array($o['status'], ['draft', 'rejected'], true) ? ($o['reject_by'] ?? '') : ($o['mgr_approver'] ?? ''));
        return sprintf(t('aq_err_state'), order_status_label((string) $o['status'])) . ($who !== '' ? sprintf(t('aq_err_by'), $who) : '');
    }

    public static function request_state_reason(array $r): string
    {
        $who = (string) ($r['status'] === 'draft' ? ($r['reject_by'] ?? '') : ($r['mgr_approver'] ?? ''));
        return sprintf(t('aq_err_state'), request_status_label((string) $r['status'])) . ($who !== '' ? sprintf(t('aq_err_by'), $who) : '');
    }

    /** Not an approver of the manager stage: refused even by typing the address. */
    public static function refuse(string $route): never
    {
        http_response_code(403);
        flash(t('aq_no_perm'), 'error');
        redirect($route);
        exit;
    }

    /** Prefix the messages flashed since $from with the document number ("0123/AMI-CO/12/26：…"). */
    public static function prefix_flash(int $from, string $no): void
    {
        if ($no === '' || empty($_SESSION['flash'])) {
            return;
        }
        foreach (array_keys($_SESSION['flash']) as $i) {
            if ($i >= $from) {
                $_SESSION['flash'][$i]['message'] = $no . '：' . $_SESSION['flash'][$i]['message'];
            }
        }
    }

    // ───────────────────────────── batch ─────────────────────────────

    /**
     * Messages the single-approval function flashes while it runs, taken off the
     * queue (the batch reports them per item instead of piling them on the next page).
     */
    public static function capture_flash(callable $fn): array
    {
        $before = count($_SESSION['flash'] ?? []);
        $fn();
        $all = $_SESSION['flash'] ?? [];
        $new = array_slice($all, $before);
        $keep = array_slice($all, 0, $before);
        if ($keep) {
            $_SESSION['flash'] = $keep;
        } else {
            unset($_SESSION['flash']);
        }
        return $new;
    }

    /**
     * Approve each id with the existing single approval, one at a time, each under
     * its own write lock (BEGIN IMMEDIATE): read it fresh, check it is still at the
     * manager stage and the user may act, approve, read it back. One failing never
     * stops the rest.
     *
     * @param callable $load    fn(int $id): ?array      the row as it is now
     * @param callable $check   fn(array $row): string   '' = may approve, else why not
     * @param callable $approve fn(array $row): void     the existing single-approval function
     * @param callable $passed  fn(array $before, array $after): bool
     * @param callable $label   fn(array $row): string   how the result page names it
     * @return list<array{id:int, label:string, ok:bool, why:string}>
     */
    public static function run(PDO $pdo, array $ids, callable $load, callable $check, callable $approve, callable $passed, callable $label): array
    {
        $out = [];
        foreach (self::clean_ids($ids) as $id) {
            $row = null;
            $ok = false;
            $why = '';
            try {
                $pdo->exec('BEGIN IMMEDIATE');
                $row = $load($id);
                if ($row === null) {
                    $why = t('aq_err_gone');
                } else {
                    $why = $check($row);
                    if ($why === '') {
                        $msgs = self::capture_flash(fn() => $approve($row));
                        $after = $load($id);
                        $ok = $after !== null && $passed($row, $after);
                        if (!$ok) {
                            $errs = array_column(array_filter($msgs, fn($m) => ($m['type'] ?? '') === 'error'), 'message');
                            $why = $errs ? implode(' ', $errs) : t('aq_err_unknown');
                        }
                    }
                }
                $pdo->exec('COMMIT');
            } catch (Throwable $e) {
                try {
                    $pdo->exec('ROLLBACK');
                } catch (Throwable $ignored) {
                }
                $ok = false;
                $why = t('aq_err_unknown');
            }
            $out[] = ['id' => $id, 'label' => $row !== null ? $label($row) : '#' . $id, 'ok' => $ok, 'why' => $ok ? '' : $why];
        }
        return $out;
    }
}
