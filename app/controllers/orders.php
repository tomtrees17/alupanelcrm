<?php
declare(strict_types=1);

/** @var string $action */
/** @var PDO $pdo */
/** @var Auth $auth */

switch ($action) {
    case 'index':
        $statusFilter = (string) input('status', '');
        $q = trim((string) input('q', ''));
        $cond = [];
        $args = [];
        if ($statusFilter !== '') {
            $cond[] = 'o.status = ?';
            $args[] = $statusFilter;
        }
        if ($q !== '') {
            $cond[] = '(o.order_no LIKE ? OR o.co_no LIKE ? OR o.customer_name LIKE ? OR o.company LIKE ? OR o.submitter LIKE ? OR o.invoice_number LIKE ?)';
            array_push($args, "%$q%", "%$q%", "%$q%", "%$q%", "%$q%", "%$q%");
        }
        if (sees_only_own()) {
            $cond[] = 'o.submitter = ?';
            $args[] = own_name();
        }
        $where = $cond ? ' WHERE ' . implode(' AND ', $cond) : '';
        $pg = paginate($pdo, 'SELECT COUNT(*) FROM orders o' . $where, $args);
        // Line totals are summed for the visible page only.
        $stmt = $pdo->prepare(
            'SELECT o.*, (SELECT COALESCE(SUM(qty*price),0) FROM order_items WHERE order_id=o.id)+o.shipping_cost AS amount FROM orders o'
            . $where . ' ORDER BY o.id DESC' . $pg['limit']
        );
        $stmt->execute($args);

        $counts = [];
        if (sees_only_own()) {
            $cs = $pdo->prepare('SELECT status, COUNT(*) c FROM orders WHERE submitter = ? GROUP BY status');
            $cs->execute([own_name()]);
            $countRows = $cs->fetchAll();
        } else {
            $countRows = $pdo->query('SELECT status, COUNT(*) c FROM orders GROUP BY status')->fetchAll();
        }
        foreach ($countRows as $r) {
            $counts[$r['status']] = (int) $r['c'];
        }
        $rows = $stmt->fetchAll();
        // UI-01: the manager-stage list, for whoever approves that stage, gets tick boxes,
        // 批量通过 and the figures the decision needs. Everyone else sees the list as before.
        $batchMode = $statusFilter === 'pending_mgr' && ApprovalQueue::can_orders($auth);
        view('orders.index', [
            'orders' => $rows, 'counts' => $counts, 'statusFilter' => $statusFilter,
            'q' => $q, 'pg' => $pg,
            'batchMode' => $batchMode,
            'batchRows' => $batchMode ? ApprovalQueue::order_rows($pdo, array_map('intval', array_column($rows, 'id'))) : [],
        ]);
        break;

    case 'show':
        $order = find_order($pdo, (int) input('id', 0));
        $items = $pdo->prepare('SELECT * FROM order_items WHERE order_id = ?');
        $items->execute([$order['id']]);
        $totals = order_totals($pdo, (int) $order['id']);
        $invoice = null;
        if ($order['invoice_number']) {
            $iv = $pdo->prepare('SELECT * FROM invoices WHERE invoice_no = ?');
            $iv->execute([$order['invoice_number']]);
            $invoice = $iv->fetch() ?: null;
        }
        $deliveryId = null;
        if ($order['do_number']) {
            $d = $pdo->prepare('SELECT id FROM delivery_orders WHERE do_no = ?');
            $d->execute([$order['do_number']]);
            $deliveryId = $d->fetchColumn() ?: null;
        }
        view('orders.show', [
            'pageTitle' => $order['order_no'], 'pageSub' => $order['company'],
            'canLinkCo' => co_can_link($auth, $order), 'coAvailable' => CoNumbers::available($pdo, 120, $order['co_no'] ?? null),
            'order' => $order, 'items' => $items->fetchAll(), 'totals' => $totals,
            'invoice' => $invoice, 'deliveryId' => $deliveryId, 'shots' => OrderFiles::list($pdo, (int) $order['id']),
            'canUnship' => $order['status'] === 'approved' && can_ship_undo($auth), 'unships' => unship_history($pdo, (int) $order['id']),
            'queueNav' => aq_order_nav($pdo, $auth, $order),
        ]);
        break;

    case 'create':
        view('orders.form', [
            'pageTitle' => t('btn_add_order'), 'pageSub' => '', 'order' => null, 'items' => [],
            'customers' => order_customer_list($pdo), 'products' => order_product_list($pdo),
            'canAssignSales' => !sees_only_own(), 'salesStaff' => order_sales_list($pdo),
            'coAvailable' => CoNumbers::available($pdo), 'nextNo' => next_order_no($pdo),
        ]);
        break;

    case 'store':
        Csrf::verify();
        $id = save_order($pdo, $auth, null);
        redirect('orders.show', ['id' => $id]);
        break;

    case 'edit':
        $order = find_order($pdo, (int) input('id', 0));
        if (!order_editable($order)) {
            flash(t('msg_order_locked_draft'), 'error');
            redirect('orders.show', ['id' => $order['id']]);
        }
        $its = $pdo->prepare('SELECT * FROM order_items WHERE order_id = ?');
        $its->execute([$order['id']]);
        view('orders.form', [
            'pageTitle' => t('btn_edit') . ' ' . $order['order_no'], 'pageSub' => '',
            'order' => $order, 'items' => $its->fetchAll(),
            'customers' => order_customer_list($pdo), 'products' => order_product_list($pdo),
            'canAssignSales' => !sees_only_own(), 'salesStaff' => order_sales_list($pdo, $order['submitter']),
            'coAvailable' => CoNumbers::available($pdo, 60, $order['co_no'] ?? null), 'nextNo' => null,
        ]);
        break;

    case 'update':
        Csrf::verify();
        $order = find_order($pdo, (int) input('id', 0));
        if (!order_editable($order)) {
            flash(t('msg_order_locked'), 'error');
            redirect('orders.show', ['id' => $order['id']]);
        }
        save_order($pdo, $auth, $order);
        redirect('orders.show', ['id' => $order['id']]);
        break;

    case 'submit':
        Csrf::verify();
        $order = find_order($pdo, (int) input('id', 0));
        if (!order_editable($order)) {
            flash(t('msg_order_no_submit'), 'error');
            redirect('orders.show', ['id' => $order['id']]);
        }
        submit_order($pdo, $order);
        redirect('orders.show', ['id' => $order['id']]);
        break;

    case 'approve':
        Csrf::verify();
        $order = find_order($pdo, (int) input('id', 0));
        $flashFrom = count($_SESSION['flash'] ?? []);
        approve_order($pdo, $auth, $order, trim((string) input('note', '')));
        aq_order_continue($pdo, $auth, $order, $flashFrom);   // UI-01: manager stage → straight to the next one
        redirect('orders.show', ['id' => $order['id']]);
        break;

    // CO-02 customer confirmation screenshots: add / hide while the order is editable, view with the order.
    case 'attach':
        Csrf::verify();
        $order = find_order($pdo, (int) input('id', 0));
        if (!order_editable($order)) {
            flash(t('oa_err_locked'), 'error');
            redirect('orders.show', ['id' => $order['id']]);
        }
        [$n, $errs] = OrderFiles::accept($pdo, $order, $_FILES['confirm_shots'] ?? null, own_name());
        foreach ($errs as $err) {
            flash(t($err), 'error');
        }
        if ($n > 0) {
            flash(sprintf(t('oa_msg_added'), $n));
        }
        redirect('orders.show', ['id' => $order['id']]);
        break;

    case 'detach':
        Csrf::verify();
        $order = find_order($pdo, (int) input('id', 0));
        if (!order_editable($order)) {
            flash(t('oa_err_locked'), 'error');
            redirect('orders.show', ['id' => $order['id']]);
        }
        if (OrderFiles::remove($pdo, $order, (int) input('att', 0), own_name())) {
            flash(t('oa_msg_removed'));
        }
        redirect('orders.show', ['id' => $order['id']]);
        break;

    case 'attachment':
        $order = find_order($pdo, (int) input('id', 0));
        $att = OrderFiles::find($pdo, (int) $order['id'], (int) input('att', 0));
        if ($att === null) {
            http_response_code(404);
            exit('Not found');
        }
        Hr::send_file(0, (string) $att['stored'], (string) $att['mime'], (string) $att['name'], OrderFiles::dir((int) $order['id']));
        break;

    // ── WH-01 撤回发货: confirm page (POST from the order page) and the undo ──
    case 'unship_form':
    case 'unship':
        Csrf::verify();
        $order = find_order($pdo, (int) input('id', 0));
        if (!can_ship_undo($auth)) {
            http_response_code(403);
            flash(t('unship_no_access'), 'error');
            redirect('orders.show', ['id' => $order['id']]);
        }
        $block = ship_undo_block($pdo, $auth, $order, date('Y-m-d'));
        if ($action === 'unship_form') {
            $its = $pdo->prepare('SELECT * FROM order_items WHERE order_id = ? ORDER BY id');
            $its->execute([$order['id']]);
            $lines = [];
            foreach ($its->fetchAll() as $it) {
                $pid = match_product_id($pdo, (string) $it['sku'], (string) $it['spec']);
                $lines[] = $it + ['matched' => $pid !== null];
            }
            view('orders.unship', ['pageTitle' => t('unship_title'), 'pageSub' => (string) $order['order_no'], 'order' => $order, 'block' => $block,
                'lines' => $lines, 'invoice' => shipped_invoice($pdo, $order), 'do' => shipped_do($pdo, $order)]);
            break;
        }
        if ($block !== null) {
            flash($block, 'error');
            redirect('orders.show', ['id' => $order['id']]);
        }
        $reason = trim((string) input('reason', ''));
        if ($reason === '') {
            flash(t('unship_need_reason'), 'error');
            redirect('orders.show', ['id' => $order['id']]);
        }
        $ok = unfulfill_order($pdo, $order, own_name(), mb_substr($reason, 0, 500));
        flash(t($ok ? 'unship_done' : 'unship_err_changed'), $ok ? 'success' : 'error');
        redirect('orders.show', ['id' => $order['id']]);
        break;

    case 'reject':
        Csrf::verify();
        $order = find_order($pdo, (int) input('id', 0));
        $flashFrom = count($_SESSION['flash'] ?? []);
        reject_order($pdo, $auth, $order, trim((string) input('note', '')));
        aq_order_continue($pdo, $auth, $order, $flashFrom);   // UI-01: manager stage → straight to the next one
        redirect('orders.show', ['id' => $order['id']]);
        break;

    case 'delete':
        Csrf::verify();
        $order = find_order($pdo, (int) input('id', 0));
        if (!$auth->isAdmin() && !order_editable($order)) {
            flash(t('msg_order_del_own'), 'error');
            redirect('orders.show', ['id' => $order['id']]);
        }
        // A shipped order has an invoice and a delivery note against it. Deleting
        // the order would only null their order_id, leaving orphaned paperwork on
        // the finance list forever — refuse, and point at the cleanup tool.
        $linked = $pdo->prepare('SELECT invoice_no FROM invoices WHERE order_id = ?');
        $linked->execute([$order['id']]);
        $invNo = (string) ($linked->fetchColumn() ?: '');
        if ($invNo !== '') {
            flash(sprintf(t('msg_order_has_invoice'), $invNo), 'error');
            redirect('orders.show', ['id' => $order['id']]);
        }
        CoNumbers::unlink($pdo, (int) $order['id']);   // the form number goes back to the pool
        $pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$order['id']]);
        recompute_reservations($pdo);   // release any reserved stock
        audit(
            $pdo,
            'orders',
            'delete',
            'order',
            (int) $order['id'],
            (string) $order['order_no'],
            sprintf('客户: %s; 状态: %s', (string) $order['customer_name'], order_status_label((string) $order['status']))
        );
        flash(t('msg_order_deleted'));
        redirect('orders.index');
        break;

    case 'parse':
        // 粘贴识别: the pasted sales message → form fields (JSON). Saves nothing.
        Csrf::verify();
        header('Content-Type: application/json; charset=utf-8');
        if (!AiTask::enabled($config)) {
            echo json_encode(['ok' => false, 'error' => t('parse_ai_off')], JSON_UNESCAPED_UNICODE);
            break;
        }
        $r = OrderParse::parse($pdo, $config, (string) input('text', ''));
        if ($r['ok'] && sees_only_own()) {
            $r['data']['sales_name'] = own_name();   // a salesperson can only key in their own orders
        }
        echo json_encode($r, JSON_UNESCAPED_UNICODE);
        break;

    case 'print_co':
        // Confirmation Order for the customer — replaces the Google-Sheet template.
        $order = find_order($pdo, (int) input('id', 0));
        $its = $pdo->prepare('SELECT * FROM order_items WHERE order_id = ? ORDER BY id');
        $its->execute([$order['id']]);
        // "Approved By": the owner signs every CO (2026-11-11; before that the sales manager) —
        // name and title from config, signature image from config co_approver_account.
        // The order's salesperson has their own "Sales Name" line.
        $ap = $pdo->prepare('SELECT id, signature_path FROM users WHERE lower(name) = lower(?) LIMIT 1');
        $ap->execute([trim((string) ($config['co_approver_account'] ?? ''))]);
        $approver = $ap->fetch() ?: [];
        $signer = $pdo->prepare('SELECT id, name, signature_path FROM users WHERE lower(name) = lower(?) LIMIT 1');
        $signer->execute([(string) ($config['signer_name'] ?? '')]);
        // A draft's first CO print is the moment it goes to the customer: remember it so the
        // assistant can see which drafts are waiting for a reply.
        if (($order['status'] ?? '') === 'draft' && empty($order['co_sent_at'])) {
            $pdo->prepare("UPDATE orders SET co_sent_at = datetime('now','localtime') WHERE id = ? AND co_sent_at IS NULL")->execute([(int) $order['id']]);
        }
        view('print.co', ['order' => $order, 'items' => $its->fetchAll(), 'approver' => $approver, 'signer' => $signer->fetch() ?: [],
            'confirmed' => OrderFiles::count($pdo, (int) $order['id']) > 0], false);
        break;

    // ── CO numbers (Google-Form register) ──────────────────────────────────
    case 'co_index':
        $q = trim((string) input('q', ''));
        $only = (string) input('only', '');
        $cond = [];
        $args = [];
        if ($q !== '') {
            $cond[] = '(r.co_no LIKE ? OR r.sales_name LIKE ? OR r.company LIKE ? OR r.client_name LIKE ? OR r.phone LIKE ? OR o.order_no LIKE ?)';
            array_push($args, "%$q%", "%$q%", "%$q%", "%$q%", "%$q%", "%$q%");
        }
        if ($only === 'open') {
            $cond[] = 'r.order_id IS NULL';
        } elseif ($only === 'linked') {
            $cond[] = 'r.order_id IS NOT NULL';
        }
        $where = $cond ? ' WHERE ' . implode(' AND ', $cond) : '';
        $base = ' FROM co_requests r LEFT JOIN orders o ON o.id = r.order_id' . $where;
        $pg = paginate($pdo, 'SELECT COUNT(*)' . $base, $args);
        $st = $pdo->prepare('SELECT r.*, o.order_no, o.status AS order_status' . $base . ' ORDER BY r.seq DESC' . $pg['limit']);
        $st->execute($args);
        $stats = $pdo->query('SELECT COUNT(*) total, SUM(order_id IS NULL) open, MAX(seq) max_seq, MAX(issued_at) last_issued FROM co_requests')->fetch() ?: [];
        view('orders.co_index', ['rows' => $st->fetchAll(), 'q' => $q, 'only' => $only, 'pg' => $pg, 'stats' => $stats, 'nextNo' => next_order_no($pdo),
                                 'canPickSales' => !sees_only_own(), 'salesStaff' => order_sales_list($pdo)]);
        break;

    case 'co_reserve':
        Csrf::verify();
        $company = trim((string) input('company', ''));
        $client = trim((string) input('client_name', ''));
        if ($company === '' && $client === '') {
            flash(t('msg_co_reserve_req'), 'error');
            redirect('orders.co_index');
        }
        $sales = sees_only_own() ? own_name() : (trim((string) input('sales_name', '')) ?: own_name());
        $r = CoNumbers::reserve($pdo, $sales, $company, $client, trim((string) input('phone', '')), own_name());
        audit($pdo, 'orders', 'create', 'co_request', $r['seq'], $r['co_no'], sprintf('领号: %s / %s (%s)', $company, $client, $sales));
        flash(sprintf(t('msg_co_reserved'), $r['co_no']));
        redirect('orders.co_index', ['q' => $r['co_no']]);
        break;

    case 'link_co':
        Csrf::verify();
        $order = find_order($pdo, (int) input('id', 0));
        if (!co_can_link($auth, $order)) {
            flash(t('msg_co_no_perm'), 'error');
            redirect('orders.show', ['id' => $order['id']]);
        }
        $coNo = trim((string) input('co_no', ''));
        if ($coNo !== '' && preg_match('/^\d{1,5}$/', $coNo)) {
            // Typing just the sequence is enough — the register knows the full number.
            $seqRow = $pdo->prepare('SELECT co_no FROM co_requests WHERE seq = ?');
            $seqRow->execute([(int) $coNo]);
            $coNo = (string) ($seqRow->fetchColumn() ?: $coNo);
        }
        try {
            if ($coNo === '') {
                $before = (string) ($order['co_no'] ?? '');
                CoNumbers::unlink($pdo, (int) $order['id']);
                audit($pdo, 'orders', 'update', 'order', (int) $order['id'], (string) $order['order_no'], 'CO 号解除: ' . $before);
                flash(t('msg_co_unlinked'));
            } else {
                // A draft has no paperwork yet, so it can take the CO number as its order number.
                $rename = order_editable($order);
                CoNumbers::link($pdo, (int) $order['id'], $coNo, own_name(), $rename, 'manual');
                audit($pdo, 'orders', 'update', 'order', (int) $order['id'], $rename ? $coNo : (string) $order['order_no'], 'CO 号挂接: ' . $coNo . ($rename ? '（订单号改为该号）' : ''));
                flash(t('msg_co_linked'));
            }
        } catch (RuntimeException $e) {
            flash(t($e->getMessage() === 'co_taken' ? 'msg_co_taken' : 'msg_co_not_found'), 'error');
        }
        redirect('orders.show', ['id' => $order['id']]);
        break;

    // ── UI-01 连续审批 (manager stage only; the warehouse step is unchanged) ──

    case 'aq_go':
        // 上一单 / 下一单, worked out when clicked: what someone else handled meanwhile is skipped.
        if (!ApprovalQueue::can_orders($auth)) {
            ApprovalQueue::refuse('orders.index');
        }
        $to = ApprovalQueue::step(ApprovalQueue::order_ids($pdo), (int) input('from', 0), input('dir') === 'prev' ? 'prev' : 'next');
        if ($to === null) {
            flash(t('aq_all_done'));
            redirect('orders.index', ['status' => 'pending_mgr']);
        }
        redirect('orders.show', ['id' => $to]);
        break;

    case 'batch_confirm':
        // The ticked orders and their totals, on a page of its own; nothing is changed here.
        Csrf::verify();
        if (!ApprovalQueue::can_orders($auth)) {
            ApprovalQueue::refuse('orders.index');
        }
        $ids = ApprovalQueue::clean_ids($_POST['ids'] ?? []);
        if (!$ids) {
            flash(t('aq_none_selected'), 'error');
            redirect('orders.index', ['status' => 'pending_mgr']);
        }
        view('orders.batch_confirm', [
            'pageTitle' => t('aq_confirm_title'), 'pageSub' => t('page_orders'),
            'rows' => ApprovalQueue::order_rows($pdo, $ids),
        ]);
        break;

    case 'batch_approve':
        // One by one through approve_order(): same checks, one audit line and the same
        // notifications per order. One failing (handled by someone else, stock short,
        // no permission) does not stop the others.
        Csrf::verify();
        if (!ApprovalQueue::can_orders($auth)) {
            ApprovalQueue::refuse('orders.index');
        }
        $load = function (int $id) use ($pdo): ?array {
            $st = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
            $st->execute([$id]);
            return $st->fetch() ?: null;
        };
        $_SESSION['aq_result']['orders'] = ApprovalQueue::run(
            $pdo,
            (array) ($_POST['ids'] ?? []),
            $load,
            fn(array $o): string => in_array($o['status'], ApprovalQueue::ORDER_STAGES, true) ? '' : ApprovalQueue::order_state_reason($o),
            fn(array $o) => approve_order($pdo, $auth, $o, ''),
            fn(array $before, array $after): bool => $after['status'] === 'pending_wh',
            fn(array $o): string => trim($o['order_no'] . ' · ' . $o['customer_name'], ' ·')
        );
        redirect('orders.batch_result');
        break;

    case 'batch_result':
        if (!ApprovalQueue::can_orders($auth)) {
            ApprovalQueue::refuse('orders.index');
        }
        view('queue.result', [
            'pageTitle' => t('aq_result_title'), 'pageSub' => t('page_orders'),
            'results' => $_SESSION['aq_result']['orders'] ?? null, 'showRoute' => 'orders.show',
            'listUrl' => url('orders.index', ['status' => 'pending_mgr']), 'left' => count(ApprovalQueue::order_ids($pdo)),
        ]);
        break;

    default:
        http_response_code(404);
        echo 'Not found';
}

/**
 * UI-01: 待审批 3 / 7 with 上一单 / 下一单 / 回列表 — on an order at the manager
 * stage, for whoever approves that stage. Null otherwise (the page is unchanged).
 */
function aq_order_nav(PDO $pdo, object $auth, array $order): ?array
{
    if (!in_array($order['status'], ApprovalQueue::ORDER_STAGES, true) || !ApprovalQueue::can_orders($auth)) {
        return null;
    }
    $pos = ApprovalQueue::position(ApprovalQueue::order_ids($pdo), (int) $order['id']);
    if ($pos === null) {
        return null;
    }
    return $pos + [
        'prev' => url('orders.aq_go', ['from' => (int) $order['id'], 'dir' => 'prev']),
        'next' => url('orders.aq_go', ['from' => (int) $order['id'], 'dir' => 'next']),
        'list' => url('orders.index', ['status' => 'pending_mgr']),
    ];
}

/**
 * UI-01: after 通过 / 退回 at the manager stage, open the next order waiting
 * (queried now, so what others handled is skipped); none left → the list with
 * 已全部处理. When the step did not go through (e.g. stock short) the approver
 * stays on this order to read why. Other stages return as before.
 */
function aq_order_continue(PDO $pdo, object $auth, array $before, int $flashFrom): void
{
    if (!in_array($before['status'], ApprovalQueue::ORDER_STAGES, true) || !ApprovalQueue::can_orders($auth)) {
        return;
    }
    $st = $pdo->prepare('SELECT status FROM orders WHERE id = ?');
    $st->execute([(int) $before['id']]);
    $now = $st->fetchColumn();
    if ($now !== false && in_array((string) $now, ApprovalQueue::ORDER_STAGES, true)) {
        return;
    }
    // The next page shows another order: say which one the message is about.
    ApprovalQueue::prefix_flash($flashFrom, (string) $before['order_no']);
    $next = ApprovalQueue::step(ApprovalQueue::order_ids($pdo), (int) $before['id'], 'next');
    if ($next !== null) {
        redirect('orders.show', ['id' => $next]);
    }
    flash(t('aq_all_done'));
    redirect('orders.index', ['status' => 'pending_mgr']);
}

/** Customer dropdown for the order form (sales: own customers only). */
function order_customer_list(PDO $pdo): array
{
    if (sees_only_own()) {
        $s = $pdo->prepare('SELECT id, name, company, phone FROM customers WHERE merged_into IS NULL AND owner = ? ORDER BY name');
        $s->execute([own_name()]);
        return $s->fetchAll();
    }
    return $pdo->query('SELECT id, name, company, phone FROM customers WHERE merged_into IS NULL ORDER BY name')->fetchAll();
}

function order_product_list(PDO $pdo): array
{
    return $pdo->query('SELECT id, sku, color_en, color_zh, spec, size, price, stock, reserved, min_stock FROM products ORDER BY sku LIMIT 400')->fetchAll();
}

/** Salespeople that an order can be assigned to (role=sales); include $keep if not listed. */
function order_sales_list(PDO $pdo, ?string $keep = null): array
{
    $names = array_column($pdo->query("SELECT name FROM users WHERE role = 'sales' ORDER BY name")->fetchAll(), 'name');
    // Also suggest names already used as submitters (even if not 'sales' users).
    foreach ($pdo->query("SELECT DISTINCT submitter FROM orders WHERE COALESCE(submitter,'') <> '' ORDER BY submitter") as $r) {
        if (!in_array($r['submitter'], $names, true)) {
            $names[] = $r['submitter'];
        }
    }
    if ($keep !== null && $keep !== '' && !in_array($keep, $names, true)) {
        array_unshift($names, $keep);
    }
    return $names;
}

/**
 * Create or update an order from the form. $existing = current row (update) or null (create).
 * The "do" field decides: "submit" → pending_sup (with stock check); else → draft.
 * Returns the order id.
 */
function save_order(PDO $pdo, object $auth, ?array $existing): int   // $auth unused; typed loosely so the test harness stub can drive this
{
    $isEdit = $existing !== null;
    $back = $isEdit ? ['orders.edit', ['id' => $existing['id']]] : ['orders.create', []];
    $submit = (string) input('do', 'submit') === 'submit';

    // Assigned salesperson (submitter): privileged roles may pick; sales = self.
    $submitter = own_name();
    if (!sees_only_own()) {
        $picked = trim((string) input('submitter', ''));
        $submitter = $picked !== '' ? $picked : ($isEdit ? (string) ($existing['submitter'] ?? own_name()) : own_name());
    }

    $customerId = ((int) input('customer_id', 0)) ?: null;
    $custName = trim((string) input('customer_name', ''));
    if ($customerId) {
        $c = $pdo->prepare('SELECT name FROM customers WHERE id = ?');
        $c->execute([$customerId]);
        $row = $c->fetch();
        if ($row) {
            $custName = $custName ?: $row['name'];
        } else {
            $customerId = null;
        }
    }
    // A draft may be saved half-filled (owner 2026-10-28); submitting needs the customer and the items.
    if ($custName === '' && $submit) {
        flash(t('msg_order_cust_req'), 'error');
        redirect($back[0], $back[1]);
    }
    // First-time customer: create it in the customers module, owned by the assigned sales —
    // unless the phone is exactly one existing customer's (CM-01): then it is that customer.
    $matchedBy = null;
    if (!$customerId && $custName !== '' && input('save_customer')) {
        $customerId = CustomerMerge::by_phone($pdo, trim((string) input('phone', '')));
        if ($customerId !== null) {
            $matchedBy = 'phone';
        } else {
            $pdo->prepare('INSERT INTO customers (name, company, phone, owner, tag) VALUES (?,?,?,?,?)')
                ->execute([$custName, trim((string) input('company', '')), trim((string) input('phone', '')), $submitter ?: own_name(), '潜在']);
            $customerId = (int) $pdo->lastInsertId();
        }
    }

    $skus = (array) input('sku', []);
    $colors = (array) input('color', []);
    $specs = (array) input('spec', []);
    $sizes = (array) input('size', []);
    $qtys = (array) input('qty', []);
    $prices = (array) input('price', []);
    $pricesExcl = (array) input('price_excl', []);
    $productIds = (array) input('product_id', []);
    // 含税 / 不含税: which price the customer was quoted. On a pre-tax order the
    // typed pre-tax price is authoritative (it is printed on the invoice as-is);
    // the inclusive price is derived from it, never the other way round.
    $basis = input('price_basis', 'incl') === 'excl' ? 'excl' : 'incl';
    $rate = 1 + ((float) ($GLOBALS['config']['ppn_rate'] ?? 11)) / 100;
    $items = [];
    foreach ($skus as $i => $sku) {
        $sku = trim((string) $sku);
        $qty = (float) ($qtys[$i] ?? 0);
        if ($sku === '' && $qty <= 0) {
            continue;
        }
        if ($basis === 'excl') {
            $excl = round((float) ($pricesExcl[$i] ?? 0), 2);
            $incl = round($excl * $rate, 2);
        } else {
            $incl = (float) ($prices[$i] ?? 0);
            $excl = null;
        }
        $items[] = [
            $sku, trim((string) ($colors[$i] ?? '')), trim((string) ($specs[$i] ?? '')),
            trim((string) ($sizes[$i] ?? '')), $qty, $incl,
            ((int) ($productIds[$i] ?? 0)) ?: null, $excl,
        ];
    }
    if (!$items && $submit) {
        flash(t('msg_order_item_req'), 'error');
        redirect($back[0], $back[1]);
    }

    // Only check stock when actually submitting for approval.
    if ($submit) {
        $short = available_shortages($pdo, array_map(
            fn($it) => ['product_id' => $it[6], 'sku' => $it[0], 'spec' => $it[2], 'qty' => $it[4]],
            $items
        ));
        if ($short) {
            flash(shortage_message($short), 'error');
            redirect($back[0], $back[1]);
        }
    }

    $status = $submit ? order_first_stage() : 'draft';

    $pdo->beginTransaction();
    try {
        if ($isEdit) {
            $oid = (int) $existing['id'];
            $sql = 'UPDATE orders SET customer_id=?,customer_name=?,company=?,address=?,phone=?,client_type=?,delivery_service=?,delivery_address=?,shipping_cost=?,delivery_date=?,note=?,payment_term=?,custom_days=?,status=?,price_basis=?';
            $params = [
                $customerId, $custName, trim((string) input('company', '')), trim((string) input('address', '')),
                trim((string) input('phone', '')), (string) input('client_type', 'End User'),
                (string) input('delivery_service', 'Self Pickup'), trim((string) input('delivery_address', '')),
                (float) input('shipping_cost', 0), (string) input('delivery_date', ''), trim((string) input('note', '')),
                (string) input('payment_term', 'CBD'), (int) input('custom_days', 0), $status, $basis,
            ];
            if (!sees_only_own()) {
                $sql .= ', submitter=?';
                $params[] = $submitter;
            }
            if ($submit) {
                // Fresh approval cycle: clear rejection + prior approvals.
                $sql .= ', reject_note=NULL, reject_by=NULL, reject_date=NULL, sup_note=NULL, sup_approver=NULL, sup_date=NULL, mgr_note=NULL, mgr_approver=NULL, mgr_date=NULL, wh_note=NULL, wh_approver=NULL, wh_date=NULL';
            }
            $sql .= ' WHERE id = ?';
            $params[] = $oid;
            $pdo->prepare($sql)->execute($params);
            $pdo->prepare('DELETE FROM order_items WHERE order_id = ?')->execute([$oid]);
        } else {
            $newNo = next_order_no($pdo);
            $pdo->prepare(
                'INSERT INTO orders (order_no,customer_id,customer_name,company,address,phone,client_type,delivery_service,delivery_address,submitter,shipping_cost,delivery_date,note,payment_term,custom_days,status,created_by,price_basis)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $newNo, $customerId, $custName, trim((string) input('company', '')),
                trim((string) input('address', '')), trim((string) input('phone', '')),
                (string) input('client_type', 'End User'), (string) input('delivery_service', 'Self Pickup'),
                trim((string) input('delivery_address', '')), $submitter,
                (float) input('shipping_cost', 0), (string) input('delivery_date', ''),
                trim((string) input('note', '')), (string) input('payment_term', 'CBD'),
                (int) input('custom_days', 0), $status, own_name(), $basis,
            ]);
            $oid = (int) $pdo->lastInsertId();
            // From now on the order number is the CO number the customer sees.
            $pdo->prepare('UPDATE orders SET co_no = ? WHERE id = ?')->execute([$newNo, $oid]);
        }
        // A number already requested through the old Google Form: the order takes it
        // instead of a fresh one (drafts only — nothing printed yet carries the number).
        $pickCo = trim((string) input('co_no', ''));
        if ($pickCo !== '' && $pickCo !== (string) ($existing['co_no'] ?? '')) {
            CoNumbers::link($pdo, $oid, $pickCo, own_name(), true, 'picked on order form');
        }

        $ins = $pdo->prepare('INSERT INTO order_items (order_id,product_id,sku,color,spec,size,qty,unit,price,price_excl) VALUES (?,?,?,?,?,?,?,?,?,?)');
        foreach ($items as $it) {
            $pid = $it[6] ?: match_product_id($pdo, $it[0], $it[2]);
            $ins->execute([$oid, $pid, $it[0], $it[1], $it[2], $it[3], $it[4], 'Unit', $it[5], $it[7]]);
        }
        if ($matchedBy !== null) {
            $pdo->prepare('UPDATE orders SET customer_matched = ? WHERE id = ?')->execute([$matchedBy, $oid]);
        }
        recompute_reservations($pdo);
        $pdo->commit();
    } catch (RuntimeException $ex) {
        $pdo->rollBack();
        if (in_array($ex->getMessage(), ['co_taken', 'co_not_found'], true)) {
            flash(t($ex->getMessage() === 'co_taken' ? 'msg_co_taken' : 'msg_co_not_found'), 'error');
            redirect($back[0], $back[1]);
        }
        throw $ex;
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }

    $orderNo = (string) ($existing['order_no'] ?? '');
    if ($orderNo === '' || $pickCo !== '') {
        $noStmt = $pdo->prepare('SELECT order_no FROM orders WHERE id = ?');
        $noStmt->execute([$oid]);
        $orderNo = (string) $noStmt->fetchColumn();
    }
    $totals = order_totals($pdo, $oid);
    audit(
        $pdo,
        'orders',
        $isEdit ? 'update' : 'create',
        'order',
        $oid,
        $orderNo,
        sprintf('客户: %s; 明细 %d 项; 合计 %s; 状态: %s', $custName, count($items), idr($totals['total'] ?? 0), order_status_label($status))
    );
    if ($submit) {
        audit($pdo, 'orders', 'submit', 'order', $oid, $orderNo, '提交主管审批');
        $fresh = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
        $fresh->execute([$oid]);
        $fo = $fresh->fetch() ?: [];
        notify_order_stage($pdo, $fo, order_first_stage());
        notify_order_watchers($pdo, $fo, 'order_submitted_cc', 'wa_order_submitted_cc',
            [(string) ($fo['order_no'] ?? ''), (string) ($fo['customer_name'] ?? ''), (string) ($fo['submitter'] ?? '')]);
    }

    flash($submit ? '订单已提交，进入主管审批。' : '草稿已保存。');
    // CO-02: screenshots picked on the form (optional).
    [$nShots, $shotErrs] = OrderFiles::accept($pdo, ['id' => $oid, 'order_no' => $orderNo], $_FILES['confirm_shots'] ?? null, own_name());
    foreach ($shotErrs as $err) {
        flash(t($err), 'error');
    }
    if ($nShots > 0) {
        flash(sprintf(t('oa_msg_added'), $nShots));
    }
    return $oid;
}

/** Submit a draft/rejected order into the approval flow (no item edits). */
function submit_order(PDO $pdo, array $order): void
{
    if (trim((string) $order['customer_name']) === '') {   // a half-filled draft
        flash(t('msg_order_cust_req'), 'error');
        return;
    }
    $oi = $pdo->prepare('SELECT sku, spec, qty, product_id FROM order_items WHERE order_id = ?');
    $oi->execute([$order['id']]);
    $rows = $oi->fetchAll();
    if (!$rows) {
        flash(t('msg_order_no_items'), 'error');
        return;
    }
    $short = available_shortages($pdo, $rows);
    if ($short) {
        flash(shortage_message($short), 'error');
        return;
    }
    $pdo->prepare("UPDATE orders SET status='" . order_first_stage() . "', reject_note=NULL, reject_by=NULL, reject_date=NULL WHERE id=?")
        ->execute([$order['id']]);
    recompute_reservations($pdo);
    audit($pdo, 'orders', 'submit', 'order', (int) $order['id'], (string) $order['order_no'], '草稿提交，进入主管审批');
    notify_order_stage($pdo, $order, order_first_stage());
    notify_order_watchers($pdo, $order, 'order_submitted_cc', 'wa_order_submitted_cc',
        [(string) $order['order_no'], (string) $order['customer_name'], (string) ($order['submitter'] ?? '')]);
    flash(t('msg_order_submitted'));
}

/** Check the current user may act on this order's pending stage. */
function can_act(Auth $auth, array $order): bool
{
    if ($auth->isAdmin()) {
        return true;
    }
    return in_array($auth->user()['role'] ?? '', order_action_roles((string) $order['status']), true);
}

function approve_order(PDO $pdo, Auth $auth, array $order, string $note): void
{
    if (!can_act($auth, $order)) {
        flash(t('msg_order_no_appr'), 'error');
        return;
    }

    // Re-check stock at every approval stage; the flow cannot pass if insufficient.
    $oi = $pdo->prepare('SELECT sku, spec, qty FROM order_items WHERE order_id = ?');
    $oi->execute([$order['id']]);
    $short = stock_shortages($pdo, $oi->fetchAll());
    if ($short) {
        flash(shortage_message($short), 'error');
        return;
    }

    $name = $auth->user()['name'] ?? '';
    $today = date('Y-m-d');

    $oid = (int) $order['id'];
    $ono = (string) $order['order_no'];
    $noteSuffix = $note !== '' ? '；批注: ' . $note : '';

    switch ($order['status']) {
        case 'pending_sup':   // legacy rows submitted under the old two-level flow
        case 'pending_mgr':
            $pdo->prepare('UPDATE orders SET status=?, mgr_note=?, mgr_approver=?, mgr_date=? WHERE id=?')
                ->execute(['pending_wh', $note, $name, $today, $oid]);
            audit($pdo, 'orders', 'approve', 'order', $oid, $ono, '审批通过 → 待仓库出货' . $noteSuffix);
            notify_order_stage($pdo, $order, 'pending_wh');
            // Finance (invoice, collection), the GM and the sales manager are told, not asked —
            // the approver is not copied on their own approval (OR-01).
            notify_roles_except($pdo, order_cc_roles(), [], 'order_approved', 'wa_order_approved',
                [(string) $order['order_no'], (string) $order['customer_name'], $name], 'order', $oid, $ono);
            flash(t('msg_order_mgr_ok'));
            break;
        case 'pending_wh':
            fulfill_order($pdo, $order, $name, $note, $today);
            flash(t('msg_order_ship_ok'));
            break;
        default:
            flash(t('msg_order_no_stage'), 'error');
    }
}

function reject_order(PDO $pdo, Auth $auth, array $order, string $note): void
{
    if (!can_act($auth, $order)) {
        flash(t('msg_order_no_act'), 'error');
        return;
    }
    if (!in_array($order['status'], ['pending_sup', 'pending_mgr', 'pending_wh'], true)) {
        flash(t('msg_order_no_reject'), 'error');
        return;
    }
    $name = $auth->user()['name'] ?? '';
    $today = date('Y-m-d');
    // Send back to draft for revision; record who rejected & why, void prior approvals.
    $pdo->prepare(
        "UPDATE orders SET status='draft', reject_note=?, reject_by=?, reject_date=?,
             sup_note=NULL, sup_approver=NULL, sup_date=NULL,
             mgr_note=NULL, mgr_approver=NULL, mgr_date=NULL,
             wh_note=NULL, wh_approver=NULL, wh_date=NULL
         WHERE id=?"
    )->execute([$note, $name, $today, $order['id']]);
    recompute_reservations($pdo);   // release reserved stock
    audit(
        $pdo,
        'orders',
        'reject',
        'order',
        (int) $order['id'],
        (string) $order['order_no'],
        sprintf('在 %s 阶段驳回，退回草稿；理由: %s', order_status_label((string) $order['status']), $note !== '' ? $note : '(未填)')
    );
    $told = [];
    foreach (order_stakeholders($pdo, $order) as $u) {
        notify_user(
            $pdo, $u, 'order_rejected', 'wa_order_rejected',
            [(string) $order['order_no'], $name, $note !== '' ? $note : '-'],
            'order', (int) $order['id'], (string) $order['order_no']
        );
        $told[] = (int) $u['id'];
    }
    notify_order_watchers($pdo, $order, 'order_rejected_cc', 'wa_order_rejected_cc',
        [(string) $order['order_no'], (string) $order['customer_name'], $name, $note !== '' ? $note : '-'], $told);
    flash(t('msg_order_rejected'));
}

/**
 * Undo a warehouse confirmation, in one transaction: stock back (stock_txn in_undo,
 * not an arrival), DO and invoice voided (kept), order back to 等仓库, reservation
 * restored. False when someone else changed the order first (conditional UPDATE).
 */
function unfulfill_order(PDO $pdo, array $order, string $name, string $reason): bool
{
    $inv = shipped_invoice($pdo, $order);
    $do = shipped_do($pdo, $order);
    $why = '撤回发货：' . $reason;
    $back = 0;
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("UPDATE orders SET status = 'pending_wh', wh_note = NULL, wh_approver = NULL, wh_date = NULL, do_number = NULL, invoice_number = NULL
                              WHERE id = ? AND status = 'approved'");
        $st->execute([(int) $order['id']]);
        if ($st->rowCount() !== 1) {
            $pdo->rollBack();
            return false;
        }
        $items = $pdo->prepare('SELECT * FROM order_items WHERE order_id = ?');
        $items->execute([(int) $order['id']]);
        foreach ($items->fetchAll() as $it) {
            // the same matching as fulfill_order(): a line that was not deducted is not added back
            $pid = match_product_id($pdo, (string) $it['sku'], (string) $it['spec']);
            if ($pid) {
                adjust_stock($pdo, $pid, 'in_undo', (int) $it['qty'], (string) $order['order_no'], '撤回发货回库');
                $back++;
            }
        }
        if ($do !== null) {
            $pdo->prepare("UPDATE delivery_orders SET voided_at = datetime('now','localtime'), voided_by = ?, void_reason = ? WHERE id = ? AND voided_at IS NULL")
                ->execute([$name, $why, (int) $do['id']]);
        }
        if ($inv !== null) {
            $pdo->prepare("UPDATE invoices SET voided_at = datetime('now','localtime'), voided_by = ?, void_reason = ? WHERE id = ? AND voided_at IS NULL")
                ->execute([$name, $why, (int) $inv['id']]);
        }
        recompute_reservations($pdo);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    audit($pdo, 'orders', 'unfulfill', 'order', (int) $order['id'], (string) $order['order_no'],
        sprintf('撤回发货：加回 %d 项库存，作废送货单 %s、发票 %s，订单退回等仓库；原因: %s', $back, (string) ($do['do_no'] ?? '—'), (string) ($inv['invoice_no'] ?? '—'), $reason));
    notify_roles_except($pdo, order_cc_roles(), [], 'order_unfulfilled', 'wa_order_unfulfilled',
        [(string) $order['order_no'], (string) $order['customer_name'], $name, $reason], 'order', (int) $order['id'], (string) $order['order_no']);
    return true;
}

/** 出货已撤回 entries of an order, for the order page's timeline (from the audit log). */
function unship_history(PDO $pdo, int $orderId): array
{
    $st = $pdo->prepare("SELECT created_at, user_name, detail FROM audit_log WHERE module = 'orders' AND action = 'unfulfill' AND entity = 'order' AND entity_id = ? ORDER BY id");
    $st->execute([$orderId]);
    return array_map(fn($r) => $r + ['reason' => (string) preg_replace('/^.*原因: /su', '', (string) $r['detail'])], $st->fetchAll());
}

/** Warehouse confirmation: deduct stock, create DO + invoice. */
function fulfill_order(PDO $pdo, array $order, string $name, string $note, string $today): void
{
    $items = $pdo->prepare('SELECT * FROM order_items WHERE order_id = ?');
    $items->execute([$order['id']]);
    $rows = $items->fetchAll();

    $pdo->beginTransaction();
    try {
        // 1) Auto-deduct stock
        foreach ($rows as $it) {
            $pid = match_product_id($pdo, (string) $it['sku'], (string) $it['spec']);
            if ($pid) {
                adjust_stock($pdo, $pid, 'out_auto', (int) $it['qty'], $order['order_no'], '订单批准自动扣减');
            }
        }

        // 2) Delivery order
        $doNo = next_do_no($pdo);
        $pdo->prepare(
            'INSERT INTO delivery_orders (do_no,order_id,customer,company,address,phone,delivery_address,delivery_service,pickup_date,issued_by,note)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $doNo, $order['id'], $order['customer_name'], $order['company'], $order['address'], $order['phone'],
            $order['delivery_address'], $order['delivery_service'], $today, $name, $order['note'],
        ]);

        // 3) Invoice — order prices are TAX-INCLUSIVE; see invoice_amounts() for
        //    how the tax is backed out and why the total carries a Pembulatan.
        $cfgAll = $GLOBALS['config'];
        $calc = ($cfgAll['invoice_calc'] ?? 'coretax') === 'legacy' ? 'legacy' : 'coretax';
        $amt = $calc === 'coretax'
            ? invoice_amounts_coretax($rows, (float) $order['shipping_cost'], (string) ($cfgAll['coretax_decimals'] ?? 'truncate'), ($order['price_basis'] ?? 'incl') === 'excl')
            : invoice_amounts($rows, (float) $order['shipping_cost'], (float) ($cfgAll['ppn_rate'] ?? 11));
        $lines = [];
        foreach ($rows as $k => $it) {
            $lines[] = [$it, $amt['units'][$k]];
        }
        $pretaxShip = $amt['pretax_ship'];
        $subtotal = $amt['subtotal'];
        $ppn = $amt['ppn'];
        $rounding = $amt['rounding'];
        $total = $amt['total'];               // = the order's tax-inclusive amount, exactly
        $days = $order['payment_term'] === 'custom' ? (int) $order['custom_days'] : 0;
        $due = date('Y-m-d', strtotime($today . " +{$days} days"));
        $invNo = next_invoice_no($pdo);

        $pdo->prepare(
            'INSERT INTO invoices (invoice_no,order_id,do_number,customer,bill_to_name,address,currency,shipping_cost,subtotal,ppn,rounding,total,calc,dpp,invoice_date,due_date,issued_by,payment_term,custom_days,payment_status)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $invNo, $order['id'], $doNo, $order['company'] ?: $order['customer_name'], $order['customer_name'],
            $order['address'], 'IDR', $pretaxShip, $subtotal, $ppn, $rounding, $total, $calc, $amt['dpp'] ?? null, $today, $due,
            $name, $order['payment_term'], $order['custom_days'], 'pending',
        ]);
        $invId = (int) $pdo->lastInsertId();
        $iis = $pdo->prepare('INSERT INTO invoice_items (invoice_id,sku,color,spec,size,qty,unit,price) VALUES (?,?,?,?,?,?,?,?)');
        foreach ($lines as [$it, $pretaxUnit]) {
            $iis->execute([$invId, $it['sku'], $it['color'], $it['spec'], $it['size'], $it['qty'], $it['unit'], $pretaxUnit]);
        }

        // 4) Mark order approved
        $pdo->prepare('UPDATE orders SET status=?, wh_note=?, wh_approver=?, wh_date=?, do_number=?, invoice_number=? WHERE id=?')
            ->execute(['approved', $note, $name, $today, $doNo, $invNo, $order['id']]);

        recompute_reservations($pdo);    // order no longer pending → release reservation (stock already deducted)
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }

    // Logged after commit: the trail must only record what actually persisted.
    audit(
        $pdo,
        'orders',
        'fulfill',
        'order',
        (int) $order['id'],
        (string) $order['order_no'],
        sprintf('确认出货：扣减 %d 项库存，生成送货单 %s、发票 %s（合计 %s）', count($rows), $doNo, $invNo, idr($total))
    );
    audit($pdo, 'finance', 'create', 'invoice', $invId, $invNo, sprintf('由订单 %s 自动生成；合计 %s', $order['order_no'], idr($total)));

    $told = [];
    foreach (order_stakeholders($pdo, $order) as $u) {
        notify_user(
            $pdo, $u, 'order_shipped', 'wa_order_shipped',
            [(string) $order['order_no'], $doNo, $invNo],
            'order', (int) $order['id'], (string) $order['order_no']
        );
        $told[] = (int) $u['id'];
    }
    notify_order_watchers($pdo, $order, 'order_shipped_cc', 'wa_order_shipped_cc',
        [(string) $order['order_no'], (string) $order['customer_name'], $name, $doNo, $invNo], $told);
}

function find_order(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        http_response_code(404);
        exit('订单不存在');
    }
    if (sees_only_own() && ($row['submitter'] ?? '') !== own_name()) {
        http_response_code(403);
        flash(t('msg_order_own_only'), 'error');
        redirect('orders.index');
    }
    return $row;
}

/** Who may tie an order to a Google-Form CO number: anyone who sees all orders, or the order's own sales while it is still a draft. */
function co_can_link(object $auth, array $order): bool
{
    if ($auth->isAdmin() || !sees_only_own() || can_access('finance')) {
        return true;
    }
    return order_editable($order);
}
