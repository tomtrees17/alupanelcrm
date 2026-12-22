<?php
/**
 * UI-01: the manager-stage request list for its approver — tick boxes, 全选, 批量通过.
 * One's own request gets no box (it can't be approved by oneself).
 * @var array $requests   this page of the list (status pending_mgr)
 * @var array $batchRows  id => row with submitted_at
 * @var Auth  $auth
 */
?>
<form method="post" action="<?= url('approvals.batch_confirm') ?>" id="aqForm">
    <?= Csrf::field() ?>
    <div class="aq-bar">
        <button class="btn btn-success" type="submit" id="aqSubmit"><?= t('aq_batch_btn') ?></button>
        <span class="aq-count" id="aqCount" data-tpl="<?= e(t('aq_selected')) ?>"></span>
        <span class="muted small"><?= t('aq_list_hint') ?></span>
    </div>
    <div class="card"><div class="table-wrap"><table class="aq-table">
        <thead><tr>
            <th class="aq-check"><input type="checkbox" id="aqAll" title="<?= e(t('aq_select_all')) ?>" aria-label="<?= e(t('aq_select_all')) ?>"></th>
            <th><?= t('th_req_no') ?></th><th><?= t('th_type') ?></th><th><?= t('applicant') ?></th>
            <th><?= t('th_subject') ?></th><th class="right"><?= t('th_amount') ?></th><th><?= t('th_submitted_at') ?></th>
        </tr></thead>
        <tbody>
        <?php if (!$requests): ?><tr><td colspan="7" class="empty"><?= t('no_requests') ?></td></tr><?php endif; ?>
        <?php foreach ($requests as $r): $b = $batchRows[(int) $r['id']] ?? $r; ?>
            <tr class="clickable" onclick="location.href='<?= url('approvals.show', ['id' => $r['id']]) ?>'">
                <td class="aq-check" onclick="event.stopPropagation()"><?php if (request_can_act($auth, $r)): ?><input class="aq-one" type="checkbox" name="ids[]" value="<?= (int) $r['id'] ?>" aria-label="<?= e($r['req_no']) ?>"><?php endif; ?></td>
                <td class="nw"><code><?= e($r['req_no']) ?></code></td>
                <td class="nw"><?= e(request_type_label($r['type'])) ?></td>
                <td><?= e($r['applicant']) ?></td>
                <td><strong><?= e($r['title']) ?></strong><?php $sub = array_filter([$r['destination'] ?? '', trim(($r['start_date'] ?? '') . (($r['end_date'] ?? '') !== '' ? ' → ' . $r['end_date'] : ''))]); if ($sub): ?><br><span class="muted"><?= e(implode(' · ', $sub)) ?></span><?php endif; ?></td>
                <td class="right nw"><?= $r['type'] === 'leave' || (float) $r['amount'] <= 0 ? '—' : idr($r['amount']) ?></td>
                <td class="nw"><?= e(ApprovalQueue::dmy_hm($b['submitted_at'] ?? $r['created_at'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div></div>
</form>
<?php include __DIR__ . '/../queue/_select_js.php'; ?>
