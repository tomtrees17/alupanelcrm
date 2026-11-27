<?php
/** @var array $d */ /** @var ?string $reminder */ /** @var ?string $wa */
$dmy = fn($x) => $x ? Hr::dmy(substr((string) $x, 0, 10)) : '—';
$state = function (array $s): string {
    [$k, $n] = $s;
    return match ($k) {
        'overdue' => '<span class="tag tag-red">' . sprintf(t('desk_due_overdue'), $n) . '</span>',
        'due_in' => '<span class="tag tag-yellow">' . ($n === 0 ? t('desk_due_today') : sprintf(t('desk_due_in'), $n)) . '</span>',
        default => '<span class="tag tag-gray">' . t('desk_due_none') . '</span>',
    };
};
?>
<div class="page-head">
    <h1><?= t('desk_recv_customer') ?> <span class="muted small"><?= e((string) $d['customer']['name']) ?></span></h1>
    <div class="head-actions"><a class="btn btn-ghost" href="<?= url('desk.receivables') ?>"><?= t('desk_recv') ?></a></div>
</div>
<?php if ($reminder !== null): ?>
<div class="desk-actions" style="margin-bottom:12px">
    <button class="btn btn-ghost btn-sm desk-copy" type="button" data-text="<?= e($reminder) ?>" data-done="<?= e(t('desk_copied')) ?>"><?= t('desk_copy_reminder') ?></button>
    <?php if ($wa): ?><a class="btn btn-success btn-sm" href="<?= e($wa) ?>" target="_blank" rel="noopener"><?= t('desk_wa') ?></a><?php endif; ?>
</div>
<?php endif; ?>
<?php if (!$d['unpaid']): ?><div class="card"><div class="card-body muted"><?= t('desk_recv_all_paid') ?></div></div><?php endif; ?>
<?php foreach ($d['unpaid'] as $i): ?>
<section class="card desk-inv">
    <div class="card-header"><span class="card-title">Invoice <?= e($i['no']) ?></span> <?= $state($i['state']) ?></div>
    <div class="card-body">
        <dl class="detail">
            <div><dt><?= t('desk_inv_date') ?></dt><dd><?= $dmy($i['date']) ?></dd></div>
            <div><dt><?= t('desk_inv_due') ?></dt><dd><?= $dmy($i['due']) ?></dd></div>
            <div><dt><?= t('desk_inv_total') ?></dt><dd><?= idr($i['total']) ?></dd></div>
            <div><dt><?= t('desk_inv_paid') ?></dt><dd><?= idr($i['paid']) ?></dd></div>
            <div><dt><?= t('desk_inv_owed') ?></dt><dd><strong><?= idr($i['owed']) ?></strong></dd></div>
        </dl>
        <?php if ($i['payments']): ?>
        <ul class="desk-rows desk-payments">
            <?php foreach ($i['payments'] as $p): ?>
                <li><span><?= $dmy($p['d']) ?> · <strong><?= idr($p['amount']) ?></strong>
                    <?php if ($p['reversal_of'] !== null || (float) $p['amount'] < 0): ?><span class="tag tag-red"><?= t('desk_pay_reversal') ?></span><?php endif; ?>
                    <?php if ((int) $p['noncash'] === 1): ?><span class="tag tag-gray"><?= t('desk_pay_noncash') ?></span><?php endif; ?></span></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </div>
</section>
<?php endforeach; ?>
<?php if ($d['paid']): ?>
<details class="card desk-paid"><summary class="card-header"><span class="card-title"><?= sprintf(t('desk_recv_paid_recent'), count($d['paid'])) ?></span></summary>
    <div class="card-body"><ul class="desk-rows">
        <?php foreach ($d['paid'] as $p): ?><li><span>Invoice <?= e((string) $p['invoice_no']) ?> · <?= idr($p['total']) ?> · <?= sprintf(t('desk_recv_paid_on'), $dmy($p['paid_on'])) ?></span></li><?php endforeach; ?>
    </ul></div>
</details>
<?php endif; ?>
<script>
document.querySelectorAll('.desk-copy').forEach(b => b.addEventListener('click', () => {
    const done = () => { const t = b.textContent; b.textContent = b.dataset.done; setTimeout(() => { b.textContent = t; }, 1500); };
    if (navigator.clipboard) { navigator.clipboard.writeText(b.dataset.text).then(done); return; }
    const a = document.createElement('textarea'); a.value = b.dataset.text; document.body.appendChild(a); a.select(); document.execCommand('copy'); a.remove(); done();
}));
</script>
