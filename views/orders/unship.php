<?php
/** @var array $order */ /** @var ?string $block */ /** @var array $lines */ /** @var ?array $invoice */ /** @var ?array $do */
// WH-01: what undoing the shipment will do; the reason is required. Blocked → only the reason why.
?>
<div class="page-head">
    <h1><?= t('unship_title') ?> <span class="muted small"><?= e((string) $order['order_no']) ?></span></h1>
    <div class="head-actions"><a class="btn btn-ghost" href="<?= url('orders.show', ['id' => $order['id']]) ?>"><?= t('unship_cancel') ?></a></div>
</div>
<?php if ($block !== null): ?>
    <div class="alert alert-error"><?= e($block) ?></div>
<?php else: ?>
<div class="card"><div class="card-body">
    <p><?= t('unship_intro') ?></p>
    <ul class="unship-list">
        <li><strong><?= t('unship_will_stock') ?></strong>
            <ul>
            <?php foreach ($lines as $l): ?>
                <li><?= e(trim((string) $l['sku'] . ' ' . (string) $l['spec'] . ' ' . (string) $l['color'])) ?> · <strong>+<?= (int) $l['qty'] ?></strong>
                    <?php if (!$l['matched']): ?><span class="muted small"> · <?= t('unship_will_stock_skip') ?></span><?php endif; ?></li>
            <?php endforeach; ?>
            </ul></li>
        <?php if ($do): ?><li><?= sprintf(t('unship_will_do'), '<code>' . e((string) $do['do_no']) . '</code>') ?></li><?php endif; ?>
        <?php if ($invoice): ?><li><?= sprintf(t('unship_will_inv'), '<code>' . e((string) $invoice['invoice_no']) . '</code>') ?></li><?php endif; ?>
        <li><?= t('unship_will_back') ?></li>
    </ul>
    <form method="post" action="<?= url('orders.unship') ?>" style="margin-top:12px">
        <?= Csrf::field() ?><input type="hidden" name="id" value="<?= (int) $order['id'] ?>">
        <div class="form-group"><label class="form-label"><?= t('unship_reason') ?></label><textarea class="form-textarea" name="reason" required maxlength="500"></textarea></div>
        <div class="form-actions"><button class="btn btn-danger" type="submit"><?= t('unship_confirm') ?></button></div>
    </form>
</div></div>
<?php endif; ?>
