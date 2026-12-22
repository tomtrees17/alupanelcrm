<?php
/**
 * UI-01 确认批量通过 (requests): the ticked requests and their total amount.
 * Nothing has changed yet; the button below runs the approvals one by one.
 * @var array $rows id => request row (ApprovalQueue::request_rows)
 */
$pending = array_filter($rows, fn($r) => $r['status'] === ApprovalQueue::REQUEST_STAGE);
$amount = array_sum(array_map(fn($r) => $r['type'] === 'leave' ? 0.0 : (float) $r['amount'], $pending));
$back = url('approvals.index', ['status' => ApprovalQueue::REQUEST_STAGE]);
?>
<div class="page-head">
    <h1><?= t('aq_confirm_title') ?></h1>
    <div class="head-actions"><a class="btn btn-ghost" href="<?= e($back) ?>"><?= t('aq_back_list') ?></a></div>
</div>
<div class="card"><div class="card-body">
    <p class="muted"><?= t('aq_confirm_hint_req') ?></p>
    <div class="aq-sum">
        <span><?= e(sprintf(t('aq_total_count'), count($pending))) ?></span>
        <span><?= t('aq_total_amount') ?> <strong><?= idr($amount) ?></strong></span>
    </div>
</div></div>
<div class="card"><div class="table-wrap"><table class="aq-table">
    <thead><tr>
        <th><?= t('th_req_no') ?></th><th><?= t('th_type') ?></th><th><?= t('applicant') ?></th>
        <th><?= t('th_subject') ?></th><th class="right"><?= t('th_amount') ?></th><th><?= t('th_submitted_at') ?></th>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $live = $r['status'] === ApprovalQueue::REQUEST_STAGE; ?>
        <tr<?= $live ? '' : ' class="muted"' ?>>
            <td class="nw"><code><?= e($r['req_no']) ?></code><?php if (!$live): ?><div class="small aq-fail"><?= t('aq_confirm_skip') ?>：<?= e(request_status_label((string) $r['status'])) ?></div><?php endif; ?></td>
            <td class="nw"><?= e(request_type_label((string) $r['type'])) ?></td>
            <td><?= e($r['applicant']) ?></td>
            <td><strong><?= e($r['title']) ?></strong><?php if (!empty($r['destination'])): ?><br><span class="muted"><?= e($r['destination']) ?></span><?php endif; ?></td>
            <td class="right nw"><?= $r['type'] === 'leave' || (float) $r['amount'] <= 0 ? '—' : idr($r['amount']) ?></td>
            <td class="nw"><?= e(ApprovalQueue::dmy_hm($r['submitted_at'])) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table></div></div>
<form method="post" action="<?= url('approvals.batch_approve') ?>" class="form-actions">
    <?= Csrf::field() ?>
    <?php foreach ($rows as $r): ?><input type="hidden" name="ids[]" value="<?= (int) $r['id'] ?>"><?php endforeach; ?>
    <a class="btn btn-ghost" href="<?= e($back) ?>"><?= t('aq_back_list') ?></a>
    <?php if ($pending): ?><button class="btn btn-success" type="submit"><?= e(sprintf(t('aq_confirm_btn'), count($pending))) ?></button><?php endif; ?>
</form>
