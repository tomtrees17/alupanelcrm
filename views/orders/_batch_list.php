<?php
/**
 * UI-01: the manager-stage list for its approver — tick boxes, 全选, 批量通过 and the
 * figures the decision needs. Rows still open the order on click.
 * @var array $orders     this page of the list (status pending_mgr)
 * @var array $batchRows  id => sheets / amount / payment / submitted_at
 */
?>
<form method="post" action="<?= url('orders.batch_confirm') ?>" id="aqForm">
    <?= Csrf::field() ?>
    <div class="aq-bar">
        <button class="btn btn-success" type="submit" id="aqSubmit"><?= t('aq_batch_btn') ?></button>
        <span class="aq-count" id="aqCount" data-tpl="<?= e(t('aq_selected')) ?>"></span>
        <span class="muted small"><?= t('aq_list_hint') ?></span>
    </div>
    <div class="card"><div class="table-wrap"><table class="aq-table">
        <thead><tr>
            <th class="aq-check"><input type="checkbox" id="aqAll" title="<?= e(t('aq_select_all')) ?>" aria-label="<?= e(t('aq_select_all')) ?>"></th>
            <th><?= t('th_order_no') ?></th><th><?= t('th_customer') ?></th><th><?= t('role_sales') ?></th>
            <th class="right"><?= t('th_sheets') ?></th><th class="right"><?= t('desk_order_total') ?></th>
            <th><?= t('th_payment') ?></th><th><?= t('th_submitted_at') ?></th>
        </tr></thead>
        <tbody>
        <?php if (!$orders): ?><tr><td colspan="8" class="empty"><?= t('no_orders') ?></td></tr><?php endif; ?>
        <?php foreach ($orders as $o): $b = $batchRows[(int) $o['id']] ?? []; ?>
            <tr class="clickable" onclick="location.href='<?= url('orders.show', ['id' => $o['id']]) ?>'">
                <td class="aq-check" onclick="event.stopPropagation()"><input class="aq-one" type="checkbox" name="ids[]" value="<?= (int) $o['id'] ?>" aria-label="<?= e($o['order_no']) ?>"></td>
                <td><code><?= e($o['order_no']) ?></code></td>
                <td><strong><?= trim((string) $o['customer_name']) !== '' ? e($o['customer_name']) : '<span class="muted">' . t('order_no_customer') . '</span>' ?></strong><br><span class="muted"><?= e($o['company']) ?></span></td>
                <td><?= e($o['submitter']) ?></td>
                <td class="right nw"><?= number_format((float) ($b['sheets'] ?? 0), 0, ',', '.') ?></td>
                <td class="right nw"><?= idr($b['amount'] ?? $o['amount']) ?></td>
                <td class="nw"><?= e(ApprovalQueue::pay_label($o['payment_term'], $o['custom_days'])) ?></td>
                <td class="nw"><?= e(ApprovalQueue::dmy_hm($b['submitted_at'] ?? $o['created_at'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div></div>
</form>
<?php include __DIR__ . '/../queue/_select_js.php'; ?>
