<?php
// 稼働・精算(月ごとに全契約の稼働時間を入力し、売上・仕入の金額を計算する)
if (!defined('IPCAS')) { http_response_code(403); exit; }

function page_work()
{
    $ym = valid_ym(g('ym')) ? g('ym') : add_months_ym(date('Y-m'), -1);
    $list = month_assignments($ym);
    $logs = [];
    foreach (rows('SELECT * FROM worklogs WHERE ym = ?', [$ym]) as $w) { $logs[(int)$w['assignment_id']] = $w; }

    if (is_post()) {
        $act = post_raw('action');
        $n = 0; $locked = 0;
        foreach ($list as $a) {
            $aid = (int)$a['id'];
            $w = isset($logs[$aid]) ? $logs[$aid] : null;
            if ($act === 'recalc') {
                if (!$w) { continue; }
                if ($w['invoice_id'] || $w['payment_id']) { $locked++; continue; }
                worklog_save($a, $ym, $w['hours'], (int)$w['s_adj'], (int)$w['b_adj'], $w['note']);
                $n++;
                continue;
            }
            if (!isset($_POST['h'][$aid])) { continue; }
            $hs = num_str(is_string($_POST['h'][$aid]) ? $_POST['h'][$aid] : '');
            $hours = $hs === null ? null : round(max(0, min(744, (float)$hs)), 2);
            $sAdj = (int)round((float)(num_str(isset($_POST['sa'][$aid]) && is_string($_POST['sa'][$aid]) ? $_POST['sa'][$aid] : '') ?? 0));
            $bAdj = (int)round((float)(num_str(isset($_POST['ba'][$aid]) && is_string($_POST['ba'][$aid]) ? $_POST['ba'][$aid] : '') ?? 0));
            $note = oneline(isset($_POST['n'][$aid]) && is_string($_POST['n'][$aid]) ? $_POST['n'][$aid] : '', 200);
            if (!$w && $hours === null && !$sAdj && !$bAdj && $note === '' && needs_hours($a)) { continue; }
            if ($w && ($w['invoice_id'] || $w['payment_id'])) {
                $same = (string)$w['hours'] === (string)$hours || ($w['hours'] !== null && $hours !== null && abs((float)$w['hours'] - $hours) < 0.001);
                if (!$same || (int)$w['s_adj'] !== $sAdj || (int)$w['b_adj'] !== $bAdj) { $locked++; }
                if ($note !== $w['note']) { q('UPDATE worklogs SET note = ? WHERE id = ?', [$note, (int)$w['id']]); }
                continue;
            }
            worklog_save($a, $ym, $hours, $sAdj, $bAdj, $note);
            $n++;
        }
        log_action($act === 'recalc' ? '精算の再計算' : '稼働の入力', ym_label($ym) . ' ' . $n . '件');
        flash(($act === 'recalc' ? '契約の条件で再計算しました(' : '稼働を保存し、金額を計算しました(') . $n . '件)。');
        if ($locked) { flash('請求書・支払通知書を作成済みの ' . $locked . ' 件は変更していません。変更する場合は、先に請求書・支払通知書を削除してください。', 'ng'); }
        redirect('work', ['ym' => $ym]);
    }

    if (g('csv')) {
        $out = [];
        foreach ($list as $a) {
            $w = $logs[(int)$a['id']] ?? null;
            $s = $w ? (int)$w['s_amount'] + (int)$w['s_adj'] : 0; $b = $w ? (int)$w['b_amount'] + (int)$w['b_adj'] : 0;
            $out[] = [$ym, $a['client_name'], $a['person_name'], $a['supplier_name'] ?: '自社', $w && $w['hours'] !== null ? hrs($w['hours']) : '', $s, $b, $s - $b, $w ? $w['s_detail'] : '', $w ? $w['b_detail'] : '', $w ? $w['note'] : ''];
        }
        send_csv('稼働精算_' . str_replace('-', '', $ym) . '.csv', ['対象月', '顧客', '人材', '支払先', '稼働時間', '売上', '仕入・原価', '粗利', '売上の内訳', '仕入の内訳', '備考'], $out);
    }

    $sumS = $sumB = 0; $missing = 0;
    foreach ($list as $a) {
        $w = $logs[(int)$a['id']] ?? null;
        if ($w) { $sumS += (int)$w['s_amount'] + (int)$w['s_adj']; $sumB += (int)$w['b_amount'] + (int)$w['b_adj']; }
        if (!$w || (needs_hours($a) && $w['hours'] === null)) { $missing++; }
    }
    layout_start('稼働・精算 ' . ym_label($ym), 'work');
    $nav = '<div class="month-nav"><a class="btn" href="' . h(url('work', ['ym' => add_months_ym($ym, -1)])) . '">‹ 前月</a>'
        . '<form method="get" class="inline"><input type="hidden" name="p" value="work"><input type="month" name="ym" value="' . h($ym) . '" data-autosubmit></form>'
        . '<a class="btn" href="' . h(url('work', ['ym' => add_months_ym($ym, 1)])) . '">翌月 ›</a></div>';
    echo page_head('稼働・精算 ' . h(ym_label($ym)), 'その月に契約がある人材の稼働時間を入力すると、契約の条件(精算幅・超過/控除単価)で売上と仕入の金額を計算します。', $nav);
    echo '<div class="kpis"><div class="kpi"><span>売上</span><b>' . yen($sumS) . '</b></div><div class="kpi"><span>仕入・原価</span><b>' . yen($sumB) . '</b></div>'
        . '<div class="kpi"><span>粗利</span><b>' . yen($sumS - $sumB) . '</b><small>' . pct($sumS - $sumB, $sumS) . '</small></div>'
        . '<div class="kpi' . ($missing ? ' alert' : '') . '"><span>未入力</span><b>' . $missing . '件</b><small>全 ' . count($list) . ' 件</small></div></div>';
    if (!$list) {
        echo '<div class="card"><p class="muted">' . h(ym_label($ym)) . 'に期間が重なる契約はありません。</p></div>';
        layout_end();
        return;
    }
    echo '<form method="post" action="' . h(url('work', ['ym' => $ym])) . '" class="work-form">' . csrf_field();
    echo '<div class="card table-wrap"><table class="list work"><thead><tr><th>人材</th><th>顧客 / 支払先</th><th class="r">稼働時間</th><th class="r">売上</th><th class="r">仕入・原価</th><th class="r">調整(売上 / 仕入)</th><th>備考</th></tr></thead><tbody>';
    $cur = '';
    foreach ($list as $a) {
        $aid = (int)$a['id'];
        $w = $logs[$aid] ?? null;
        $lock = $w && ($w['invoice_id'] || $w['payment_id']);
        if ($a['client_name'] !== $cur) { $cur = $a['client_name']; echo '<tr class="group"><th colspan="7">' . h($cur) . '</th></tr>'; }
        $partial = $a['start_date'] > ym_first($ym) || $a['end_date'] < ym_last($ym);
        $need = needs_hours($a);
        echo '<tr' . ($lock ? ' class="locked"' : ($need && (!$w || $w['hours'] === null) ? ' class="todo"' : '')) . '>'
            . '<td><a href="' . h(url('assign', ['id' => $aid])) . '"><b>' . h($a['person_name']) . '</b></a>' . ($partial ? '<div class="small warn">月の途中で開始・終了(' . h(d(max($a['start_date'], ym_first($ym)))) . '〜' . h(d(min($a['end_date'], ym_last($ym)))) . ')</div>' : '') . '</td>'
            . '<td class="small">' . h($a['project_title'] ?: contract_short($a['contract_type'])) . '<div class="muted">' . h($a['supplier_name'] ?: '自社社員') . '</div></td>'
            . '<td class="r"><input type="text" name="h[' . $aid . ']" value="' . h($w && $w['hours'] !== null ? hrs($w['hours']) : '') . '" class="hours" inputmode="decimal"' . ($need ? ' placeholder="時間"' : ' placeholder="不要"') . ($lock ? ' readonly' : '') . '></td>'
            . '<td class="r nowrap" title="' . h($w ? $w['s_detail'] : side_summary($a, 's')) . '">' . ($w ? yen((int)$w['s_amount'] + (int)$w['s_adj']) : '<span class="muted">―</span>') . '</td>'
            . '<td class="r nowrap" title="' . h($w ? $w['b_detail'] : side_summary($a, 'b')) . '">' . ($w ? yen((int)$w['b_amount'] + (int)$w['b_adj']) : '<span class="muted">―</span>') . '</td>'
            . '<td class="r nowrap"><input type="text" name="sa[' . $aid . ']" value="' . h($w && (int)$w['s_adj'] ? $w['s_adj'] : '') . '" class="adj" inputmode="numeric" placeholder="0"' . ($lock ? ' readonly' : '') . '>'
            . ' <input type="text" name="ba[' . $aid . ']" value="' . h($w && (int)$w['b_adj'] ? $w['b_adj'] : '') . '" class="adj" inputmode="numeric" placeholder="0"' . ($lock ? ' readonly' : '') . '></td>'
            . '<td><input type="text" name="n[' . $aid . ']" value="' . h($w ? $w['note'] : '') . '" maxlength="200" class="note">'
            . ($lock ? '<div class="small muted">' . ($w['invoice_id'] ? '請求書作成済み ' : '') . ($w['payment_id'] ? '支払通知書作成済み' : '') . '</div>' : '') . '</td></tr>';
        if ($w && ($w['s_detail'] !== '' || $w['b_detail'] !== '')) {
            echo '<tr class="detail"><td></td><td colspan="6" class="small muted">売上:' . h($w['s_detail']) . '<br>仕入:' . h($w['b_detail']) . '</td></tr>';
        }
    }
    echo '</tbody></table></div>';
    echo '<div class="actions sticky"><button type="submit" name="action" value="save" class="btn primary">保存して計算する</button>'
        . '<button type="submit" name="action" value="recalc" class="btn" data-confirm="入力済みの月を、現在の契約の条件で計算し直しますか?(請求書・支払通知書を作成済みのものは変わりません)">契約の条件で再計算</button>'
        . '<a class="btn" href="' . h(url('work', ['ym' => $ym, 'csv' => 1])) . '">↓ CSV</a>'
        . '<a class="btn" href="' . h(url('billing', ['ym' => $ym])) . '">請求・支払へ ›</a></div>';
    echo '<p class="muted small">調整には、交通費の立替・日割り・値引きなどの増減額を入力してください(減額はマイナス)。精算幅のない月額・固定額の契約は、稼働時間の入力がなくても保存すると金額が確定します。日割りが必要な月は調整で増減してください。</p>';
    echo '</form>';
    layout_end();
}
