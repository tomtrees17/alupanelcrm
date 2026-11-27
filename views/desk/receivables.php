<?php
/** @var array $emp */ /** @var bool $readOnly */ /** @var array $recv */
$dmy = fn($d) => $d ? Hr::dmy(substr((string) $d, 0, 10)) : '—';
$top = $recv['top'];
?>
<div class="page-head">
    <h1><?= t('desk_recv') ?> <span class="muted small"><?= e((string) $emp['full_name']) ?></span></h1>
    <div class="head-actions"><a class="btn btn-ghost" href="<?= url('desk.index', $readOnly ? ['emp' => (int) $emp['id']] : []) ?>"><?= t('desk_title') ?></a></div>
</div>
<?php if ($readOnly): ?><div class="alert alert-info"><?= sprintf(t('desk_viewing'), e((string) $emp['full_name'])) ?></div><?php endif; ?>
<div class="stats-grid desk-stats">
    <div class="stat-card"><div class="stat-label"><?= t('desk_recv_owed') ?></div><div class="stat-value desk-amt"><?= idr($top['owed']) ?></div></div>
    <div class="stat-card"><div class="stat-label"><?= t('desk_recv_overdue') ?></div><div class="stat-value desk-amt"><?= idr($top['overdue']) ?></div></div>
    <div class="stat-card"><div class="stat-label"><?= sprintf(t('desk_recv_due_soon'), DeskSales::DUE_SOON_DAYS) ?></div><div class="stat-value desk-amt"><?= idr($top['due_soon']) ?></div></div>
</div>
<?php if (!$recv['customers']): ?><div class="card"><div class="card-body muted"><?= t('desk_none') ?></div></div><?php endif; ?>
<ul class="desk-rows desk-recv-list">
<?php foreach ($recv['customers'] as $c): ?>
    <li class="card"><div class="card-body">
        <a href="<?= url('desk.customer', ['id' => $c['id']]) ?>"><strong><?= e($c['name']) ?></strong></a>
        <div class="small"><?= t('desk_recv_owed') ?> <strong class="nowrap"><?= idr($c['owed']) ?></strong>
            <?php if ($c['overdue'] > 0): ?> · <span class="tag tag-red"><?= t('desk_recv_overdue') ?> <?= idr($c['overdue']) ?></span><?php endif; ?></div>
        <div class="muted small"><?= sprintf(t('desk_recv_first_due'), $dmy($c['first_due'])) ?> · <?= sprintf(t('desk_recv_invoices'), (int) $c['invoices']) ?></div>
    </div></li>
<?php endforeach; ?>
</ul>
