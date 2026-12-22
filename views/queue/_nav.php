<?php
/**
 * UI-01 连续审批: 待审批 3 / 7 · 上一单 · 下一单 · 回列表 (order and request detail pages).
 * @var array $nav ['pos', 'total', 'prev', 'next', 'list']
 */
?>
<nav class="aq-nav no-print" aria-label="<?= e(sprintf(t('aq_progress'), $nav['pos'], $nav['total'])) ?>">
    <span class="aq-pos"><?= e(sprintf(t('aq_progress'), $nav['pos'], $nav['total'])) ?></span>
    <?php if ($nav['total'] > 1): ?>
        <a class="btn btn-ghost btn-sm" href="<?= e($nav['prev']) ?>"><?= t('aq_prev') ?></a>
        <a class="btn btn-ghost btn-sm" href="<?= e($nav['next']) ?>"><?= t('aq_next') ?></a>
    <?php endif; ?>
    <a class="btn btn-ghost btn-sm" href="<?= e($nav['list']) ?>"><?= t('aq_back_list') ?></a>
</nav>
