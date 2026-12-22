<?php
/**
 * UI-01 确认批量通过: the ticked orders and their totals. Nothing has changed yet;
 * the button below runs the approvals one by one.
 * @var array $rows id => order row (ApprovalQueue::order_rows)
 */
$pending = array_filter($rows, fn($r) => in_array($r['status'], ApprovalQueue::ORDER_STAGES, true));
$sheets = array_sum(array_map(fn($r) => (float) $r['sheets'], $pending));
$amount = array_sum(array_map(fn($r) => (float) $r['amount'], $pending));
$back = url('orders.index', ['status' => 'pending_mgr']);
?>
<div class="page-head">
    <h1><?= t('aq_confirm_title') ?></h1>
    <div class="head-actions"><a class="btn btn-ghost" href="<?= e($back) ?>"><?= t('aq_back_list') ?></a></div>
</div>
<div class="card"><div class="card-body">
    <p class="muted"><?= t('aq_confirm_hint') ?></p>
    <div class="aq-sum">
        <span><?= e(sprintf(t('aq_total_count'), count($pending))) ?></span>
        <span><?= t('aq_total_sheets') ?> <strong><?= number_format($sheets, 0, ',', '.') ?></strong></span>
        <span><?= t('aq_total_amount') ?> <strong><?= idr($amount) ?></strong></span>
    </div>
</div></div>
<div class="card"><div class="table-wrap"><table class="aq-table">
    <thead><tr>
        <th><?= t('th_order_no') ?></th><th><?= t('th_customer') ?></th><th><?= t('role_sales') ?></th>
        <th class="right"><?= t('th_sheets') ?></th><th class="right"><?= t('desk_order_total') ?></th>
        <th><?= t('th_payment') ?></th><th><?= t('th_submitted_at') ?></th>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $live = in_array($r['status'], ApprovalQueue::ORDER_STAGES, true); ?>
        <tr<?= $live ? '' : ' class="muted"' ?>>
            <td><code><?= e($r['order_no']) ?></code><?php if (!$live): ?><div class="small aq-fail"><?= t('aq_confirm_skip') ?>：<?= e(order_status_label((string) $r['status'])) ?></div><?php endif; ?></td>
            <td><strong><?= e($r['customer_name']) ?></strong><br><span class="muted"><?= e($r['company']) ?></span></td>
            <td><?= e($r['submitter']) ?></td>
            <td class="right nw"><?= number_format((float) $r['sheets'], 0, ',', '.') ?></td>
            <td class="right nw"><?= idr($r['amount']) ?></td>
            <td class="nw"><?= e(ApprovalQueue::pay_label($r['payment_term'], $r['custom_days'])) ?></td>
            <td class="nw"><?= e(ApprovalQueue::dmy_hm($r['submitted_at'])) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table></div></div>
<form method="post" action="<?= url('orders.batch_approve') ?>" class="form-actions">
    <?= Csrf::field() ?>
    <?php foreach ($rows as $r): ?><input type="hidden" name="ids[]" value="<?= (int) $r['id'] ?>"><?php endforeach; ?>
    <a class="btn btn-ghost" href="<?= e($back) ?>"><?= t('aq_back_list') ?></a>
    <?php if ($pending): ?><button class="btn btn-success" type="submit"><?= e(sprintf(t('aq_confirm_btn'), count($pending))) ?></button><?php endif; ?>
</form>
