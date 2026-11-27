<?php
/** @var array $o */
$stageLine = include __DIR__ . '/_stage.php';
$dmy = fn($d) => $d ? Hr::dmy(substr((string) $d, 0, 10)) : '—';
?>
<div class="page-head">
    <h1><?= t('desk_order') ?> <span class="muted small"><?= e($o['no']) ?></span></h1>
    <div class="head-actions"><a class="btn btn-ghost" href="<?= url('desk.orders') ?>"><?= t('desk_orders') ?></a></div>
</div>
<section class="card">
    <div class="card-body">
        <dl class="detail">
            <div><dt><?= t('th_customer') ?></dt><dd><?= e($o['customer']) ?></dd></div>
            <div><dt><?= t('desk_order_total') ?></dt><dd><strong><?= idr($o['total']) ?></strong></dd></div>
            <div><dt><?= t('th_submitter') ?></dt><dd><?= e($o['submitter']) ?></dd></div>
            <div><dt><?= t('desk_order_date') ?></dt><dd><?= $dmy($o['created_at']) ?></dd></div>
        </dl>
        <p style="margin-top:10px"><?= $stageLine($o['stage']) ?></p>
    </div>
</section>
<section class="card">
    <div class="card-header"><span class="card-title"><?= t('product_items') ?></span></div>
    <div class="card-body">
        <ul class="desk-rows">
        <?php foreach ($o['items'] as $it): ?>
            <li><div><strong><?= e(trim((string) $it['sku'] . ' ' . (string) $it['spec'])) ?></strong> <span class="muted small"><?= e(trim((string) $it['color'] . ' ' . (string) $it['size'])) ?></span></div>
                <div class="small"><?= rtrim(rtrim(number_format((float) $it['qty'], 2, ',', '.'), '0'), ',') ?> × <?= idr($it['price']) ?> = <strong><?= idr((float) $it['qty'] * (float) $it['price']) ?></strong></div></li>
        <?php endforeach; ?>
        <?php if ($o['shipping'] > 0): ?><li><div class="small"><?= t('shipping') ?>: <strong><?= idr($o['shipping']) ?></strong></div></li><?php endif; ?>
        </ul>
    </div>
</section>
<?php if ($o['invoice']): $i = $o['invoice']; ?>
<section class="card">
    <div class="card-header"><span class="card-title">Invoice <?= e((string) $i['no']) ?></span></div>
    <div class="card-body"><dl class="detail">
        <div><dt><?= t('desk_inv_total') ?></dt><dd><?= idr($i['total']) ?></dd></div>
        <div><dt><?= t('desk_inv_paid') ?></dt><dd><?= idr($i['paid']) ?></dd></div>
        <div><dt><?= t('desk_inv_owed') ?></dt><dd><strong><?= idr($i['owed']) ?></strong></dd></div>
        <div><dt><?= t('desk_inv_due') ?></dt><dd><?= $dmy($i['due']) ?></dd></div>
    </dl>
    <?php if ($o['customer_id'] !== null && $i['owed'] > DeskSales::OWED): ?><p><a href="<?= url('desk.customer', ['id' => $o['customer_id']]) ?>"><?= t('desk_recv_customer') ?> →</a></p><?php endif; ?>
    </div>
</section>
<?php endif; ?>
