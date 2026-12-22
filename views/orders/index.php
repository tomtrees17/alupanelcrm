<?php /** @var array $orders */ /** @var array $counts */ /** @var string $statusFilter */ /** @var string $q */ /** @var array $pg */ /** @var bool $batchMode UI-01 */ ?>
<div class="page-head">
    <h1><?= t('page_orders') ?></h1>
    <div class="head-actions">
        <a class="btn btn-ghost" href="<?= url('orders.co_index') ?>"><?= t('co_register') ?></a>
        <a class="btn btn-ghost" href="<?= url('delivery.index') ?>"><?= t('do_invoice') ?></a>
        <a class="btn btn-primary" href="<?= url('orders.create') ?>"><?= t('btn_add_order') ?></a>
    </div>
</div>

<form class="searchbar" method="get" action="index.php">
    <input type="hidden" name="r" value="orders.index">
    <?php if ($statusFilter !== ''): ?><input type="hidden" name="status" value="<?= e($statusFilter) ?>"><?php endif; ?>
    <input class="form-input" type="search" name="q" value="<?= e($q) ?>" placeholder="<?= t('search_orders') ?>">
    <button class="btn btn-ghost" type="submit"><?= t('btn_search') ?></button>
    <?php if ($q !== ''): ?><a class="btn btn-ghost" href="<?= url('orders.index', array_filter(['status' => $statusFilter])) ?>"><?= t('btn_clear') ?></a><?php endif; ?>
</form>

<div class="task-filters">
    <a class="filter-btn <?= $statusFilter === '' ? 'active' : '' ?>" href="<?= url('orders.index', array_filter(['q' => $q])) ?>"><?= t('filter_all') ?></a>
    <?php foreach (array_diff(order_statuses(), ['pending_sup']) as $s): ?>
        <a class="filter-btn <?= $statusFilter === $s ? 'active' : '' ?>" href="<?= url('orders.index', array_filter(['status' => $s, 'q' => $q])) ?>">
            <?= e(order_status_label($s)) ?><?php if (!empty($counts[$s])): ?> (<?= $counts[$s] ?>)<?php endif; ?>
        </a>
    <?php endforeach; ?>
</div>

<?php if (!empty($batchMode)): ?>
<?php include __DIR__ . '/_batch_list.php'; ?>
<?php else: ?>
<div class="card"><div class="table-wrap"><table>
    <thead><tr><th><?= t('th_order_no') ?></th><th><?= t('th_customer') ?></th><th><?= t('th_submitter') ?></th><th><?= t('th_payment') ?></th><th><?= t('th_status') ?></th><th class="right"><?= t('th_amount') ?></th></tr></thead>
    <tbody>
    <?php if (!$orders): ?><tr><td colspan="6" class="empty"><?= t('no_orders') ?></td></tr><?php endif; ?>
    <?php foreach ($orders as $o): ?>
        <tr class="clickable" onclick="location.href='<?= url('orders.show', ['id' => $o['id']]) ?>'">
            <td><code><?= e($o['order_no']) ?></code><?php if ($o['status'] === 'draft'): ?><div class="small"><?php if (!empty($o['co_sent_at'])): ?><span class="tag tag-blue"><?= e(sprintf(t('co_sent_tag'), (int) floor((time() - strtotime((string) $o['co_sent_at'])) / 86400))) ?></span><?php else: ?><span class="muted"><?= t('co_not_sent_tag') ?></span><?php endif; ?></div><?php endif; ?></td>
            <td><strong><?= trim((string) $o['customer_name']) !== '' ? e($o['customer_name']) : '<span class="muted">' . t('order_no_customer') . '</span>' ?></strong><br><span class="muted"><?= e($o['company']) ?></span></td>
            <td><?= e($o['submitter']) ?></td>
            <td><?= e($o['payment_term']) ?><?= $o['payment_term'] === 'custom' ? ' ' . (int) $o['custom_days'] . 'd' : '' ?></td>
            <td><span class="order-status-badge <?= order_status_class($o['status']) ?>"><?= e(order_status_label($o['status'])) ?></span></td>
            <td class="right"><?= idr($o['amount']) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table></div></div>
<?php endif; ?>
<?= pager('orders.index', ['status' => $statusFilter, 'q' => $q], $pg) ?>
