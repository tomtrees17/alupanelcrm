<?php
/** @var array $f */ /** @var array $pool */ /** @var array $opts */ /** @var bool $canClaim */ /** @var int $claimed */ /** @var int $cap */
$self = url('desk.prospects', array_filter($f, fn($x) => $x !== ''));
?>
<div class="page-head">
    <h1><?= t('desk_pool') ?> <span class="muted small"><?= (int) $pool['total'] ?></span></h1>
    <div class="head-actions"><a class="btn btn-ghost" href="<?= url('desk.index') ?>"><?= t('desk_title') ?></a></div>
</div>
<p class="muted small"><?= sprintf(t('desk_pool_hint'), $cap, Desk::claim_days($GLOBALS['config'])) ?><?php if ($canClaim): ?> <strong><?= sprintf(t('desk_mine_count'), $claimed, $cap) ?></strong><?php endif; ?></p>
<form class="searchbar" method="get" action="index.php">
    <input type="hidden" name="r" value="desk.prospects">
    <input class="form-input" type="search" name="q" value="<?= e($f['q']) ?>" placeholder="<?= t('desk_pool_search') ?>">
    <select class="form-select filter-select" name="region" onchange="this.form.submit()"><option value=""><?= t('hr_all_locations') ?></option>
        <?php foreach ($opts['regions'] as $x): ?><option <?= $f['region'] === $x ? 'selected' : '' ?>><?= e((string) $x) ?></option><?php endforeach; ?></select>
    <select class="form-select filter-select" name="category" onchange="this.form.submit()"><option value=""><?= t('vis_all_categories') ?></option>
        <?php foreach ($opts['categories'] as $x): ?><option <?= $f['category'] === $x ? 'selected' : '' ?>><?= e((string) $x) ?></option><?php endforeach; ?></select>
    <button class="btn btn-ghost" type="submit"><?= t('btn_search') ?></button>
</form>
<?php if ($pool['total'] > count($pool['rows'])): ?><p class="muted small"><?= sprintf(t('desk_more'), (int) $pool['total'], count($pool['rows'])) ?></p><?php endif; ?>
<?php if (!$pool['rows']): ?><div class="card"><div class="card-body muted"><?= t('vis_no_prospects') ?></div></div><?php endif; ?>
<ul class="desk-rows desk-pool">
<?php foreach ($pool['rows'] as $p): ?>
    <li class="card"><div class="card-body">
        <div><strong><?= e((string) $p['name']) ?></strong>
            <?php if ($p['priority'] !== null): ?><span class="tag tag-gray"><?= (int) $p['priority'] ?></span><?php endif; ?></div>
        <div class="muted small"><?= e(trim(($p['category'] ?? '') . ' · ' . ($p['region'] ?? ''), ' ·')) ?>
            <?php if ($p['rating'] !== null): ?> · ★ <?= e((string) $p['rating']) ?><?= $p['reviews'] ? ' (' . (int) $p['reviews'] . ')' : '' ?><?php endif; ?></div>
        <?php if ($p['address']): ?><div class="muted small"><?= e((string) $p['address']) ?></div><?php endif; ?>
        <div class="desk-actions">
            <a class="btn btn-ghost btn-sm" href="<?= url('desk.brief', ['kind' => 'prospect', 'id' => (int) $p['id']]) ?>"><?= t('desk_prepare') ?></a>
            <?php if ($canClaim): ?>
                <form method="post" action="<?= url('desk.claim') ?>">
                    <?= Csrf::field() ?><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>">
                    <button class="btn btn-primary btn-sm desk-claim" type="submit"><?= t('desk_claim') ?></button>
                </form>
            <?php endif; ?>
        </div>
    </div></li>
<?php endforeach; ?>
</ul>
