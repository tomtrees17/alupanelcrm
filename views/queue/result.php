<?php
/**
 * UI-01 批量通过结果 (orders and requests): how many went through, how many not, and why.
 * @var ?array  $results  list of ['id', 'label', 'ok', 'why']
 * @var string  $showRoute
 * @var string  $listUrl
 * @var int     $left     still waiting at the manager stage
 */
$okN = $results ? count(array_filter($results, fn($r) => $r['ok'])) : 0;
$failN = $results ? count($results) - $okN : 0;
?>
<div class="page-head">
    <h1><?= t('aq_result_title') ?></h1>
    <div class="head-actions"><a class="btn btn-ghost" href="<?= e($listUrl) ?>"><?= t('aq_back_list') ?></a></div>
</div>
<?php if (!$results): ?>
    <div class="card"><div class="card-body muted"><?= t('aq_result_none') ?></div></div>
<?php else: ?>
    <div class="card"><div class="card-body">
        <div class="aq-sum">
            <strong><?= e(sprintf(t('aq_result_sum'), $okN, $failN)) ?></strong>
            <?php if ($left > 0): ?><a href="<?= e($listUrl) ?>"><?= e(sprintf(t('aq_left'), $left)) ?></a><?php else: ?><span class="muted"><?= t('aq_all_done') ?></span><?php endif; ?>
        </div>
    </div></div>
    <div class="card"><div class="table-wrap"><table>
        <thead><tr><th><?= t('th_order_no') ?></th><th><?= t('th_result') ?></th><th><?= t('th_reason') ?></th></tr></thead>
        <tbody>
        <?php foreach ($results as $r): ?>
            <tr>
                <td><a href="<?= e(url($showRoute, ['id' => (int) $r['id']])) ?>"><?= e($r['label']) ?></a></td>
                <td><span class="<?= $r['ok'] ? 'aq-ok' : 'aq-fail' ?>"><?= $r['ok'] ? t('aq_result_ok') : t('aq_result_fail') ?></span></td>
                <td><?= $r['ok'] ? '' : e($r['why']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div></div>
<?php endif; ?>
