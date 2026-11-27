<?php
/** @var array $emp */ /** @var bool $readOnly */ /** @var array $list */
$stageLine = include __DIR__ . '/_stage.php';
?>
<div class="page-head">
    <h1><?= t('desk_orders') ?> <span class="muted small"><?= e((string) $emp['full_name']) ?></span></h1>
    <div class="head-actions"><a class="btn btn-ghost" href="<?= url('desk.index', $readOnly ? ['emp' => (int) $emp['id']] : []) ?>"><?= t('desk_title') ?></a></div>
</div>
<?php if ($readOnly): ?><div class="alert alert-info"><?= sprintf(t('desk_viewing'), e((string) $emp['full_name'])) ?></div><?php endif; ?>
<p class="muted small"><?= sprintf(t('desk_orders_hint'), DeskSales::DONE_DAYS) ?></p>
<?php if ($list['count'] > count($list['rows'])): ?><p class="muted small"><?= sprintf(t('desk_orders_more'), (int) $list['count'], count($list['rows'])) ?></p><?php endif; ?>
<?php if (!$list['rows']): ?><div class="card"><div class="card-body muted"><?= t('desk_none') ?></div></div><?php endif; ?>
<ul class="desk-rows desk-order-list">
<?php foreach ($list['rows'] as $r): ?>
    <li class="card"><div class="card-body">
        <a class="desk-order-head" href="<?= url('desk.order', ['id' => $r['id']]) ?>"><strong><?= e($r['no']) ?></strong> · <?= e($r['customer']) ?> <span class="nowrap"><?= idr($r['total']) ?></span></a>
        <div><?= $stageLine($r['stage']) ?></div>
    </div></li>
<?php endforeach; ?>
</ul>
