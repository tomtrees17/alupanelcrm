<?php
declare(strict_types=1);

/**
 * SW-01 我的工作台 (docs/任务卡-销售工作台.md). Not a controllable module:
 * a field salesperson (employees.attendance_mode = visit) opens their own
 * desk; the boss and visits_all holders may switch to anyone's, read-only.
 *
 * @var string $action
 * @var PDO $pdo
 * @var Auth $auth
 * @var array $config
 */

$today = date('Y-m-d');
$operator = own_name();
$self = Desk::self($pdo);
$deny = function (): void {
    http_response_code(403);
    flash(t('desk_no_access'), 'error');
    redirect('dashboard.index');
};
if (!Desk::can_open($pdo)) {
    $deny();
}
$back = function (string $fallback = 'desk.index'): void {
    $to = (string) input('back', '');
    if (str_starts_with($to, 'index.php?r=desk.')) {
        header('Location: ' . $to);
        exit;
    }
    redirect($fallback);
};

switch ($action) {
    case 'index':
        $t = Desk::target($pdo, (int) input('emp', 0));
        if ($t === null) {   // a manager without a desk of their own: pick someone
            view('desk.index', ['pageTitle' => t('desk_title'), 'pageSub' => '', 'emp' => null, 'people' => Desk::people($pdo)]);
            break;
        }
        [$emp, $readOnly] = $t;
        $eid = (int) $emp['id'];
        $names = Desk::names($pdo, $eid);
        $mine = Desk::my_prospects($pdo, $config, $eid, $today);
        $sales = Desk::display_name($pdo, $emp);
        foreach ($mine as &$p) {
            $p['opener'] = Desk::opener($config, Desk::store_kind($p['category'], $p['store_type']), (string) $p['name'], $sales);
            $p['wa'] = Desk::wa_link($p['phone'], $p['opener']);
        }
        unset($p);
        view('desk.index', [
            'pageTitle' => t('desk_title'), 'pageSub' => '', 'emp' => $emp, 'readOnly' => $readOnly,
            'people' => Visits::sees_all() ? Desk::people($pdo) : [],
            'sum' => Desk::summary($pdo, $eid, $names, $today), 'lists' => Desk::lists($pdo, $config, $eid, $names, $today),
            'orders' => DeskSales::orders($pdo, $names, $today, 5),
            'mine' => $mine, 'route' => Desk::route_url($mine), 'claimed' => Desk::claimed_count($pdo, $eid), 'cap' => Desk::claim_cap($config),
        ]);
        break;

    case 'prospects':
        $f = ['q' => trim((string) input('q', '')), 'region' => trim((string) input('region', '')), 'category' => trim((string) input('category', ''))];
        view('desk.prospects', [
            'pageTitle' => t('desk_pool'), 'pageSub' => '', 'f' => $f, 'pool' => Desk::pool($pdo, $f), 'opts' => Desk::pool_options($pdo),
            'canClaim' => $self !== null, 'claimed' => $self ? Desk::claimed_count($pdo, (int) $self['id']) : 0, 'cap' => Desk::claim_cap($config),
        ]);
        break;

    case 'claim':
        Csrf::verify();
        if ($self === null) {   // managers look, they do not claim for someone
            $deny();
        }
        $err = Desk::claim($pdo, $config, (int) input('id', 0), (int) $self['id'], $operator);
        if ($err !== '') {
            flash($err === 'desk_err_cap' ? sprintf(t($err), Desk::claim_cap($config)) : t($err), 'error');
        } else {
            flash(t('desk_msg_claimed'));
        }
        $back('desk.prospects');
        break;

    case 'release':
        Csrf::verify();
        if ($self === null) {
            $deny();
        }
        if (Desk::release($pdo, (int) input('id', 0), (int) $self['id'], $operator)) {
            flash(t('desk_msg_released'));
        }
        $back();
        break;

    // ── SW-02 我的订单与欠款 (read-only) ──
    case 'orders':
    case 'receivables':
        $t = Desk::target($pdo, (int) input('emp', 0));
        if ($t === null) {
            redirect('desk.index');
        }
        [$emp, $readOnly] = $t;
        $names = Desk::names($pdo, (int) $emp['id']);
        if ($action === 'orders') {
            view('desk.orders', ['pageTitle' => t('desk_orders'), 'pageSub' => '', 'emp' => $emp, 'readOnly' => $readOnly,
                'list' => DeskSales::orders($pdo, $names, $today)]);
        } else {
            view('desk.receivables', ['pageTitle' => t('desk_recv'), 'pageSub' => '', 'emp' => $emp, 'readOnly' => $readOnly,
                'recv' => DeskSales::receivables($pdo, $names, $today)]);
        }
        break;

    case 'order':
        $id = (int) input('id', 0);
        if (!DeskSales::can_order($pdo, $id, $self)) {
            $deny();
        }
        $o = DeskSales::order($pdo, $id);
        if ($o === null) {
            http_response_code(404);
            view('errors.404', [], false);
            exit;
        }
        view('desk.order', ['pageTitle' => t('desk_order'), 'pageSub' => $o['no'], 'o' => $o]);
        break;

    case 'customer':
        $id = (int) input('id', 0);
        if (!DeskSales::can_customer($pdo, $id, $self)) {
            $deny();
        }
        $d = DeskSales::customer($pdo, $id, $today);
        if ($d === null) {
            http_response_code(404);
            view('errors.404', [], false);
            exit;
        }
        // The reminder is signed by the customer's own salesperson (whose desk this is).
        $ownerEmp = null;
        $oe = $pdo->prepare("SELECT e.* FROM users u JOIN employees e ON e.id = u.employee_id WHERE LOWER(TRIM(u.name)) = LOWER(TRIM(?)) LIMIT 1");
        $oe->execute([(string) $d['customer']['owner']]);
        $ownerEmp = $oe->fetch(PDO::FETCH_ASSOC) ?: $self;
        $sales = $ownerEmp ? Desk::display_name($pdo, $ownerEmp) : mb_convert_case(trim((string) $d['customer']['owner']), MB_CASE_TITLE);
        $text = DeskSales::reminder($config, $d, $sales, $today);
        view('desk.customer', ['pageTitle' => t('desk_recv_customer'), 'pageSub' => (string) $d['customer']['name'], 'd' => $d,
            'reminder' => $text, 'wa' => $text !== null ? Desk::wa_link($d['customer']['phone'], $text) : null]);
        break;

    // 拜访前简报: facts by rule, suggestion by AI on request (POST = generate).
    case 'brief':
        $kind = input('kind') === 'prospect' ? 'prospect' : 'customer';
        $id = (int) input('id', 0);
        if (!Desk::can_brief($pdo, $kind, $id, $self)) {
            $deny();
        }
        $facts = Desk::facts($pdo, $kind, $id, $today);
        if ($facts === null) {
            http_response_code(404);
            view('errors.404', [], false);
            exit;
        }
        $lang = current_lang();
        $error = '';
        if (is_post()) {
            Csrf::verify();
            $r = Desk::generate($pdo, $config, $facts, $lang, $self ? (int) $self['id'] : null, $operator);
            if (!in_array($r['status'], ['ok', 'cached'], true)) {
                flash(t($r['status'] === 'repeat_skipped' ? 'desk_brief_limit' : ($r['status'] === 'over_budget' ? 'desk_brief_budget' : 'desk_brief_failed')), 'error');
            }
            redirect('desk.brief', ['kind' => $kind, 'id' => $id]);
        }
        view('desk.brief', [
            'pageTitle' => t('desk_brief'), 'pageSub' => $facts['name'], 'facts' => $facts,
            'ai' => Desk::cached($pdo, $kind, $id, $lang, Desk::facts_hash($facts)), 'aiOn' => AiTask::enabled($config),
        ]);
        break;

    default:
        http_response_code(404);
        view('errors.404', [], false);
}
