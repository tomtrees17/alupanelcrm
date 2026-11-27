<?php
/** @var ?array $emp */ /** @var array $people */ /** @var bool $readOnly */ /** @var array $sum */ /** @var array $lists */
/** @var array $orders */ /** @var array $mine */ /** @var ?string $route */ /** @var int $claimed */ /** @var int $cap */
$dmy = fn($d) => $d ? Hr::dmy(substr((string) $d, 0, 10)) : '—';
$brief = fn(string $kind, int $id) => url('desk.brief', ['kind' => $kind, 'id' => $id]);
$self = url('desk.index', $emp && !empty($readOnly) ? ['emp' => (int) $emp['id']] : []);
?>
<div class="page-head">
    <h1><?= t('desk_title') ?><?php if ($emp): ?> <span class="muted small"><?= e((string) $emp['full_name']) ?></span><?php endif; ?></h1>
    <div class="head-actions"><a class="btn btn-primary" href="<?= url('desk.prospects') ?>"><?= t('desk_pool') ?></a></div>
</div>

<?php if ($people): ?>
<nav class="ins-owners desk-people" aria-label="<?= t('desk_switch') ?>">
    <?php foreach ($people as $p): ?>
        <a class="ins-chip<?= $emp && (int) $emp['id'] === (int) $p['id'] ? ' active' : '' ?>" href="<?= url('desk.index', ['emp' => (int) $p['id']]) ?>"><?= e((string) $p['full_name']) ?></a>
    <?php endforeach; ?>
</nav>
<?php endif; ?>

<?php if (!$emp): ?>
    <div class="card"><div class="card-body muted"><?= t('desk_pick') ?></div></div>
<?php return; endif; ?>

<?php if (!empty($readOnly)): ?><div class="alert alert-info"><?= sprintf(t('desk_viewing'), e((string) $emp['full_name'])) ?></div><?php endif; ?>

<div class="stats-grid desk-stats">
    <div class="stat-card"><div class="stat-label"><?= t('desk_week_visits') ?></div><div class="stat-value"><?= (int) $sum['week'] ?></div><div class="stat-sub"><?= sprintf(t('desk_last_week'), (int) $sum['last_week']) ?></div></div>
    <div class="stat-card"><div class="stat-label"><?= t('desk_month_orders') ?></div><div class="stat-value"><?= (int) $sum['month_orders'] ?></div></div>
    <div class="stat-card"><div class="stat-label"><?= t('desk_month_sales') ?></div><div class="stat-value"><?= idr($sum['month_sales']) ?></div></div>
</div>

<?php
$cards = [
    'pending' => ['desk_l_pending', 'desk_l_pending_hint'], 'a' => ['desk_l_a', 'desk_l_a_hint'],
    'b' => ['desk_l_b', 'desk_l_b_hint'], 'overdue' => ['desk_l_overdue', 'desk_l_overdue_hint'],
];
?>
<div class="desk-grid">
<?php foreach ($cards as $key => [$title, $hint]): $l = $lists[$key]; ?>
    <section class="card desk-list desk-<?= $key ?>">
        <div class="card-header"><span class="card-title"><?= t($title) ?> <span class="muted">· <?= (int) $l['count'] ?></span></span>
            <?php if ($key === 'overdue'): ?><a class="small" href="<?= url('desk.receivables', !empty($readOnly) ? ['emp' => (int) $emp['id']] : []) ?>"><?= t('desk_all') ?> →</a><?php endif; ?></div>
        <div class="card-body">
            <p class="muted small"><?= t($hint) ?></p>
            <?php if (!$l['rows']): ?><p class="muted"><?= t('desk_none') ?></p><?php endif; ?>
            <ul class="desk-rows">
            <?php foreach ($l['rows'] as $r): ?>
                <?php if ($key === 'pending'): ?>
                    <li><a href="<?= $brief($r['kind'], (int) $r['id']) ?>"><?= e($r['name']) ?></a>
                        <span class="muted small"><?= sprintf(t('desk_quoted'), $dmy($r['quoted']), (int) $r['days']) ?></span></li>
                <?php elseif ($key === 'overdue'): ?>
                    <li><a href="<?= $brief('customer', (int) $r['id']) ?>"><?= e($r['name']) ?></a> <strong class="nowrap"><?= idr($r['amount']) ?></strong>
                        <span class="muted small"><?= sprintf(t('desk_invoices'), (int) $r['n'], $dmy($r['first_due'])) ?></span></li>
                <?php else: ?>
                    <li><a href="<?= $brief('customer', (int) $r['customer_id']) ?>"><?= e((string) $r['name']) ?></a><?= $r['company'] ? ' <span class="muted small">' . e((string) $r['company']) . '</span>' : '' ?>
                        <span class="muted small"><?= sprintf(t('desk_last_buy'), $dmy($r['last_order_date']), (int) $r['days_since']) ?></span></li>
                <?php endif; ?>
            <?php endforeach; ?>
            </ul>
            <?php if ($l['count'] > count($l['rows'])): ?><p class="muted small"><?= sprintf(t('desk_more'), (int) $l['count'], count($l['rows'])) ?></p><?php endif; ?>
        </div>
    </section>
<?php endforeach; ?>
</div>

<?php $stageLine = include __DIR__ . '/_stage.php'; ?>
<section class="card desk-my-orders">
    <div class="card-header"><span class="card-title"><?= t('desk_orders') ?> <span class="muted">· <?= (int) $orders['count'] ?></span></span>
        <a class="small" href="<?= url('desk.orders', !empty($readOnly) ? ['emp' => (int) $emp['id']] : []) ?>"><?= t('desk_all') ?> →</a></div>
    <div class="card-body">
        <?php if (!$orders['rows']): ?><p class="muted"><?= t('desk_none') ?></p><?php endif; ?>
        <ul class="desk-rows">
        <?php foreach ($orders['rows'] as $r): ?>
            <li><a href="<?= url('desk.order', ['id' => $r['id']]) ?>"><strong><?= e($r['no']) ?></strong> · <?= e($r['customer']) ?></a> <span class="small nowrap"><?= idr($r['total']) ?></span>
                <div><?= $stageLine($r['stage']) ?></div></li>
        <?php endforeach; ?>
        </ul>
    </div>
</section>

<section class="card desk-mine">
    <div class="card-header">
        <span class="card-title"><?= t('desk_mine') ?> <span class="muted">· <?= count($mine) ?></span></span>
        <span class="muted small"><?= sprintf(t('desk_mine_count'), $claimed, $cap) ?></span>
    </div>
    <div class="card-body">
        <?php if ($route): ?><p><a class="btn btn-ghost btn-sm" href="<?= e($route) ?>" target="_blank" rel="noopener"><?= t('desk_route') ?></a> <span class="muted small"><?= sprintf(t('desk_route_hint'), Desk::ROUTE_MAX) ?></span></p><?php endif; ?>
        <?php if (!$mine): ?><p class="muted"><?= t('desk_mine_none') ?></p><?php endif; ?>
        <ul class="desk-rows desk-prospects">
        <?php foreach ($mine as $p): ?>
            <li>
                <div><strong><?= e((string) $p['name']) ?></strong>
                    <span class="muted small"><?= e(trim(($p['category'] ?? '') . ' · ' . ($p['region'] ?? ''), ' ·')) ?></span>
                    <?php if ((int) $p['claimed'] !== 1): ?><span class="tag tag-blue"><?= t('desk_assigned') ?></span>
                    <?php elseif ($p['days_left'] === null): ?><span class="tag tag-green"><?= t('desk_visited') ?></span>
                    <?php else: ?><span class="tag <?= $p['days_left'] <= 7 ? 'tag-orange' : 'tag-gray' ?>"><?= sprintf(t('desk_days_left'), (int) $p['days_left']) ?></span><?php endif; ?>
                </div>
                <?php if ($p['phone']): ?><div class="small"><?= e((string) $p['phone']) ?></div><?php endif; ?>
                <div class="desk-actions">
                    <a class="btn btn-ghost btn-sm" href="<?= $brief('prospect', (int) $p['id']) ?>"><?= t('desk_prepare') ?></a>
                    <?php if (empty($readOnly)): ?>
                        <?php if ($p['wa']): ?><a class="btn btn-success btn-sm" href="<?= e($p['wa']) ?>" target="_blank" rel="noopener"><?= t('desk_wa') ?></a><?php endif; ?>
                        <button class="btn btn-ghost btn-sm desk-copy" type="button" data-text="<?= e($p['opener']) ?>" data-done="<?= e(t('desk_copied')) ?>"><?= t('desk_copy') ?></button>
                        <form method="post" action="<?= url('desk.release') ?>" onsubmit="return confirm('<?= e(t('desk_release_confirm')) ?>')">
                            <?= Csrf::field() ?><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>">
                            <button class="btn btn-ghost btn-sm" type="submit"><?= t('desk_release') ?></button>
                        </form>
                    <?php endif; ?>
                </div>
            </li>
        <?php endforeach; ?>
        </ul>
    </div>
</section>
<script>
document.querySelectorAll('.desk-copy').forEach(b => b.addEventListener('click', () => {
    const done = () => { const t = b.textContent; b.textContent = b.dataset.done; setTimeout(() => { b.textContent = t; }, 1500); };
    if (navigator.clipboard) { navigator.clipboard.writeText(b.dataset.text).then(done); return; }
    const a = document.createElement('textarea'); a.value = b.dataset.text; document.body.appendChild(a); a.select(); document.execCommand('copy'); a.remove(); done();
}));
</script>
