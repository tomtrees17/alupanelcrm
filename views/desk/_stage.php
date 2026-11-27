<?php
// SW-02: one order's stage as a plain sentence plus its facts (SW-02 §三 table).
// Usage: $stageLine = include __DIR__ . '/_stage.php'; echo $stageLine($row['stage']);
return function (array $s): string {
    $dmy = fn($d) => $d ? Hr::dmy(substr((string) $d, 0, 10)) : '—';
    $days = fn($d) => $d ? max(0, (int) floor((strtotime(date('Y-m-d')) - strtotime(substr((string) $d, 0, 10))) / 86400)) : 0;
    $facts = [];
    switch ($s['stage']) {
        case 'draft':
            $facts[] = sprintf(t('desk_st_keyed_by'), e($s['keyed_by']));
            break;
        case 'co_sent':
            $facts[] = sprintf(t('desk_st_co_sent_on'), $dmy($s['since']), $days($s['since']));
            break;
        case 'pending_mgr':
            $facts[] = sprintf(t('desk_st_submitted_on'), $dmy($s['since']));
            break;
        case 'pending_wh':
            $facts[] = sprintf(t('desk_st_approved_on'), $dmy($s['since']));
            break;
        case 'rejected':
            $facts[] = sprintf(t('desk_st_rejected_by'), e($s['by'] ?: '—'), $dmy($s['since']));
            if (trim($s['reason']) !== '') {
                $facts[] = '<span class="desk-reason">' . e($s['reason']) . '</span>';
            }
            break;
        case 'done':
            foreach (['do_no' => 'DO', 'invoice_no' => 'Invoice'] as $k => $label) {
                if (!empty($s[$k])) {
                    $facts[] = $label . ' ' . e((string) $s[$k]);
                }
            }
            if (!empty($s['pickup_date'])) {
                $facts[] = sprintf(t('desk_st_pickup'), $dmy($s['pickup_date']));
            }
            foreach (['service', 'driver', 'plate'] as $k) {
                if (!empty($s[$k])) {
                    $facts[] = e((string) $s[$k]);
                }
            }
            if ($s['paid'] !== null) {
                $facts[] = '<span class="tag ' . ($s['paid'] ? 'tag-green' : 'tag-orange') . '">' . t($s['paid'] ? 'desk_st_paid' : 'desk_st_unpaid') . '</span>';
            }
            break;
    }
    $cls = ['rejected' => 'tag-red', 'done' => 'tag-green', 'pending_mgr' => 'tag-blue', 'pending_wh' => 'tag-blue', 'co_sent' => 'tag-yellow', 'draft' => 'tag-gray'][$s['stage']] ?? 'tag-gray';
    return '<span class="tag ' . $cls . '">' . t('desk_st_' . $s['stage']) . '</span> <span class="muted small">' . implode(' · ', $facts) . '</span>';
};
