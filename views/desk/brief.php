<?php
/** @var array $facts */ /** @var ?array $ai */ /** @var bool $aiOn */
$dmy = fn($d) => $d ? Hr::dmy(substr((string) $d, 0, 10)) : '—';
$isCust = $facts['kind'] === 'customer';
$row = fn(string $label, string $value) => '<div><dt>' . t($label) . '</dt><dd>' . $value . '</dd></div>';
$outcome = fn(?string $o) => e(Visits::OUTCOMES[(string) $o] ?? '—');
?>
<div class="page-head">
    <h1><?= t('desk_brief') ?> <span class="muted small"><?= e($facts['name']) ?></span></h1>
    <div class="head-actions"><a class="btn btn-ghost" href="<?= url('desk.index') ?>"><?= t('desk_title') ?></a></div>
</div>

<section class="card desk-facts">
    <div class="card-header"><span class="card-title"><?= t('desk_facts') ?></span></div>
    <div class="card-body"><dl class="detail">
    <?php if ($isCust): ?>
        <?= $row('desk_f_last_buy', $dmy($facts['last_purchase']) . ($facts['days_since_purchase'] !== null ? ' · ' . (int) $facts['days_since_purchase'] . ' ' . t('desk_f_days') : '')
            . ($facts['last_items'] ? '<br><span class="muted small">' . e($facts['last_items']) . '</span>' : '')) ?>
        <?= $row('desk_f_interval', $facts['usual_interval_days'] !== null ? (int) $facts['usual_interval_days'] . ' ' . t('desk_f_days') : '—') ?>
        <?= $row('desk_f_12m', sprintf(t('desk_f_orders_amount'), (int) $facts['orders_12m'], idr($facts['amount_12m']))) ?>
        <?= $row('desk_f_specs', $facts['top_specs'] ? e($facts['top_specs']) : '—') ?>
        <?= $row('desk_f_followup', $facts['last_followup'] ? $dmy($facts['last_followup']['date']) . ' · ' . e($facts['last_followup']['note']) : '—') ?>
        <?= $row('desk_f_overdue', $facts['overdue'] ? '<strong>' . idr($facts['overdue']['amount']) . '</strong> · ' . sprintf(t('desk_invoices'), (int) $facts['overdue']['invoices'], $dmy($facts['overdue']['first_due']))
            . ' · <a href="' . url('desk.customer', ['id' => (int) $facts['id']]) . '">' . t('desk_recv_detail') . ' →</a>' : '—') ?>
    <?php else: ?>
        <?= $row('desk_f_category', e(trim(($facts['category'] ?? '') . ' ' . ($facts['store_type'] ? '· ' . $facts['store_type'] : ''))) ?: '—') ?>
        <?= $row('desk_f_region', e((string) ($facts['region'] ?? '—'))) ?>
        <?= $row('desk_f_rating', $facts['rating'] !== null ? '★ ' . e((string) $facts['rating']) . ($facts['reviews'] ? ' (' . (int) $facts['reviews'] . ')' : '') : '—') ?>
        <?= $row('desk_f_similar', $facts['similar']['industry'] !== null
            ? sprintf(t('desk_f_similar_n'), (int) $facts['similar']['customers'], e(implode(', ', $facts['similar']['top_specs']) ?: '—')) : '—') ?>
    <?php endif; ?>
    </dl>
    <h3 class="desk-sub"><?= t('desk_f_visits') ?></h3>
    <?php if (!$facts['visits']): ?><p class="muted"><?= t('desk_none') ?></p><?php endif; ?>
    <ul class="desk-rows">
        <?php foreach ($facts['visits'] as $v): ?>
            <li><strong><?= $dmy($v['date']) ?></strong> · <?= $outcome($v['result']) ?>
                <?php if ($v['brand']): ?><span class="muted small"> · <?= t('desk_f_brand') ?> <?= e($v['brand']) ?><?= $v['price'] ? ' ' . e((string) $v['price']) : '' ?></span><?php endif; ?>
                <?php if ($v['talk'] !== ''): ?><div class="small"><?= nl2br(e($v['talk'])) ?></div><?php endif; ?>
                <?php if ($v['needs']): ?><div class="muted small"><?= e($v['needs']) ?></div><?php endif; ?></li>
        <?php endforeach; ?>
    </ul>
    </div>
</section>

<section class="card desk-ai">
    <div class="card-header"><span class="card-title"><?= t('desk_suggest') ?></span>
        <?php if ($ai): ?><span class="muted small"><?= sprintf(t('desk_generated'), e(Hr::dmy(substr($ai['_at'], 0, 10)) . substr($ai['_at'], 10, 6))) ?></span><?php endif; ?></div>
    <div class="card-body">
    <?php if ($ai): ?>
        <p><strong><?= t('desk_focus') ?>：</strong><?= e($ai['focus']) ?></p>
        <?php foreach (['bring' => 'desk_bring', 'ask' => 'desk_ask'] as $k => $label): ?>
            <?php if (!empty($ai[$k])): ?><p><strong><?= t($label) ?>：</strong></p><ul><?php foreach ($ai[$k] as $x): ?><li><?= e($x) ?></li><?php endforeach; ?></ul><?php endif; ?>
        <?php endforeach; ?>
        <?php if (trim((string) $ai['caution']) !== ''): ?><div class="alert alert-info"><strong><?= t('desk_caution') ?>：</strong><?= e($ai['caution']) ?></div><?php endif; ?>
    <?php elseif (!$aiOn): ?>
        <p class="muted"><?= t('desk_ai_off') ?></p>
    <?php else: ?>
        <p class="muted small"><?= t('desk_suggest_hint') ?></p>
        <form method="post" action="<?= url('desk.brief', ['kind' => $facts['kind'], 'id' => (int) $facts['id']]) ?>">
            <?= Csrf::field() ?><button class="btn btn-primary" type="submit"><?= t('desk_suggest_btn') ?></button>
        </form>
    <?php endif; ?>
    </div>
</section>
