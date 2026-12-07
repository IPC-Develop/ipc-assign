<?php
// 契約(人材 × 案件。売上・仕入の条件、精算幅、更新・終了、派遣の抵触日)
if (!defined('IPCAS')) { http_response_code(403); exit; }

function assign_or_404($id)
{
    $a = row('SELECT a.*, p.name AS person_name, p.kind AS person_kind, c.name AS client_name, s.name AS supplier_name, pj.title AS project_title
              FROM assignments a JOIN people p ON p.id = a.person_id JOIN clients c ON c.id = a.client_id LEFT JOIN clients s ON s.id = a.supplier_id LEFT JOIN projects pj ON pj.id = a.project_id WHERE a.id = ?', [(int)$id]);
    if (!$a) { error_page('契約が見つかりません。', 404); }
    return $a;
}

// 契約の状態 [ラベル, 色]
function assign_state(array $a)
{
    $t = today();
    if ($a['start_date'] > $t) { return ['開始前', 'navy']; }
    if ($a['end_date'] < $t || (int)$a['ended']) { return ['終了', 'gray']; }
    if (days_until($a['end_date']) <= (int)setting('alert_days')) { return ['まもなく終了', 'orange']; }
    return ['稼働中', 'green'];
}
// 粗利(月額の基本条件で)
function assign_margin(array $a) { return (int)$a['s_rate'] - (int)$a['b_rate']; }
function same_type(array $a) { return $a['s_type'] === $a['b_type'] && $a['s_type'] !== 'hourly'; }

function page_assigns()
{
    $st = g('st', 'live'); $kw = trim(g('q'));
    $t = today(); $alertTo = add_days($t, (int)setting('alert_days'));
    $where = []; $args = [];
    if ($st === 'live') { $where[] = 'a.ended = 0 AND a.start_date <= ? AND a.end_date >= ?'; array_push($args, $t, $t); }
    elseif ($st === 'ending') { $where[] = 'a.ended = 0 AND a.end_date >= ? AND a.end_date <= ?'; array_push($args, $t, $alertTo); }
    elseif ($st === 'future') { $where[] = 'a.start_date > ?'; $args[] = $t; }
    elseif ($st === 'past') { $where[] = '(a.end_date < ? OR a.ended = 1)'; $args[] = $t; }
    elseif ($st === 'dispatch') { $where[] = "a.contract_type = 'dispatch' AND a.end_date >= ? AND a.ended = 0"; $args[] = $t; }
    if ($kw !== '') { $where[] = '(p.name LIKE ? OR c.name LIKE ? OR s.name LIKE ? OR pj.title LIKE ?)'; $l = '%' . $kw . '%'; array_push($args, $l, $l, $l, $l); }
    $list = rows('SELECT a.*, p.name AS person_name, c.name AS client_name, s.name AS supplier_name, pj.title AS project_title FROM assignments a JOIN people p ON p.id = a.person_id
                  JOIN clients c ON c.id = a.client_id LEFT JOIN clients s ON s.id = a.supplier_id LEFT JOIN projects pj ON pj.id = a.project_id'
                  . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY ' . ($st === 'past' ? 'a.end_date DESC' : 'a.end_date, p.kana') . ' LIMIT 1000', $args);
    if (g('csv')) {
        send_csv('契約一覧_' . date('Ymd') . '.csv', ['人材', '顧客', '案件', '形態', '開始日', '終了日', '支払先', '売上単価', '精算幅(下限)', '精算幅(上限)', '仕入・原価', '粗利', '更新の予定'],
            array_map(function ($a) { return [$a['person_name'], $a['client_name'], $a['project_title'], contract_short($a['contract_type']), $a['start_date'], $a['end_date'], $a['supplier_name'], $a['s_rate'], hrs($a['s_min']), hrs($a['s_max']), $a['b_rate'], assign_margin($a), renewal_labels()[$a['renewal']][0]]; }, $list));
    }
    $sumS = $sumB = 0;
    foreach ($list as $a) { if ($a['s_type'] !== 'hourly') { $sumS += (int)$a['s_rate']; } if ($a['b_type'] !== 'hourly') { $sumB += (int)$a['b_rate']; } }
    layout_start('契約', 'assigns');
    echo page_head('契約', '人材ごとの契約の条件(売上・仕入、精算幅)と期間を管理します。終了が近い契約は、更新するか終了するかを決めてください。',
        '<a class="btn" href="' . h(url('assigns', ['st' => $st, 'q' => $kw, 'csv' => 1])) . '">↓ CSV</a><a class="btn primary" href="' . h(url('assign_edit')) . '">+ 契約を登録</a>');
    echo '<div class="stat-tabs">';
    foreach (['live' => '稼働中', 'ending' => '終了が近い', 'future' => '開始前', 'dispatch' => '派遣', 'past' => '終了', 'all' => 'すべて'] as $k => $l) {
        echo '<a href="' . h(url('assigns', ['st' => $k] + ($kw !== '' ? ['q' => $kw] : []))) . '"' . ($st === $k ? ' class="on"' : '') . '>' . h($l) . '</a>';
    }
    echo '</div><form method="get" class="filters"><input type="hidden" name="p" value="assigns"><input type="hidden" name="st" value="' . h($st) . '"><input type="search" name="q" value="' . h($kw) . '" placeholder="人材・顧客・仕入先・案件で検索"><button class="btn">検索</button></form>';
    echo '<div class="card table-wrap"><table class="list"><thead><tr><th>人材</th><th>顧客・案件</th><th>期間</th><th>売上</th><th>仕入・原価</th><th class="r">粗利(月額)</th><th>更新</th></tr></thead><tbody>';
    foreach ($list as $a) {
        $state = assign_state($a);
        $m = same_type($a) ? assign_margin($a) : null;
        echo '<tr><td><a href="' . h(url('assign', ['id' => $a['id']])) . '"><b>' . h($a['person_name']) . '</b></a><div class="muted small">' . h(contract_short($a['contract_type'])) . ($a['supplier_name'] ? ' · ' . h($a['supplier_name']) : ' · 自社') . '</div></td>'
            . '<td>' . h($a['client_name']) . ($a['project_title'] ? '<div class="muted small">' . h($a['project_title']) . '</div>' : '') . '</td>'
            . '<td class="nowrap small">' . h(d($a['start_date'])) . ' 〜<br>' . h(d($a['end_date'])) . ' ' . tag($state[0], $state[1]) . '</td>'
            . '<td class="small">' . h(side_summary($a, 's')) . '</td><td class="small">' . h(side_summary($a, 'b')) . '</td>'
            . '<td class="r nowrap">' . ($m !== null ? yen($m) . '<div class="muted small">' . pct($m, $a['s_rate']) . '</div>' : '') . '</td>'
            . '<td>' . status_tag(renewal_labels(), $a['renewal']) . ($a['contract_type'] === 'dispatch' && $a['conflict_date'] ? '<div class="small' . (days_until($a['conflict_date']) <= (int)setting('conflict_days') ? ' warn' : ' muted') . '">抵触日 ' . h(d($a['conflict_date'])) . '</div>' : '') . '</td></tr>';
    }
    if (!$list) { echo '<tr><td colspan="7" class="muted">該当する契約はありません。</td></tr>'; }
    echo '</tbody>' . ($list ? '<tfoot><tr><th colspan="3">合計(月額の契約のみ・' . count($list) . '件)</th><th>' . yen($sumS) . '</th><th>' . yen($sumB) . '</th><th class="r">' . yen($sumS - $sumB) . '</th><th></th></tr></tfoot>' : '') . '</table></div>';
    layout_end();
}

function page_assign()
{
    $a = assign_or_404(gi('id'));
    $state = assign_state($a);
    $logs = rows('SELECT * FROM worklogs WHERE assignment_id = ? ORDER BY ym DESC', [(int)$a['id']]);
    $next = row('SELECT id, start_date, end_date FROM assignments WHERE prev_id = ?', [(int)$a['id']]);
    $prev = $a['prev_id'] ? row('SELECT id, start_date, end_date FROM assignments WHERE id = ?', [(int)$a['prev_id']]) : null;
    $act = url('assign_action', ['id' => $a['id']]);
    layout_start($a['person_name'] . ' の契約', 'assigns');
    echo page_head(h($a['person_name']) . ' の契約 ' . tag($state[0], $state[1]), h($a['client_name']) . ($a['project_title'] ? ' · <a href="' . h(url('project', ['id' => $a['project_id']])) . '">' . h($a['project_title']) . '</a>' : '') . ' · ' . h(contract_types()[$a['contract_type']] ?? ''),
        '<a class="btn" href="' . h(url('assign_edit', ['id' => $a['id']])) . '">編集</a><a class="btn" href="' . h(url('work', ['ym' => substr(min(today(), $a['end_date']), 0, 7)])) . '">稼働を入力</a>');
    echo '<div class="grid2"><div class="card"><h2>期間と更新</h2><table class="kv">'
        . '<tr><th>人材</th><td><a href="' . h(url('person', ['id' => $a['person_id']])) . '">' . h($a['person_name']) . '</a>(' . h(person_kinds()[$a['person_kind']] ?? '') . ')</td></tr>'
        . '<tr><th>期間</th><td>' . h(d($a['start_date'])) . ' 〜 ' . h(d($a['end_date'])) . ((int)$a['ended'] ? ' ' . tag('途中終了') : '') . ($a['end_date'] >= today() && !(int)$a['ended'] ? '<span class="muted small">(残り ' . max(0, days_until($a['end_date'])) . ' 日)</span>' : '') . '</td></tr>'
        . ($prev ? '<tr><th>更新元</th><td><a href="' . h(url('assign', ['id' => $prev['id']])) . '">' . h(d($prev['start_date'])) . ' 〜 ' . h(d($prev['end_date'])) . '</a></td></tr>' : '')
        . ($next ? '<tr><th>更新後の契約</th><td><a href="' . h(url('assign', ['id' => $next['id']])) . '">' . h(d($next['start_date'])) . ' 〜 ' . h(d($next['end_date'])) . '</a></td></tr>' : '')
        . '<tr><th>請求先</th><td><a href="' . h(url('client', ['id' => $a['client_id']])) . '">' . h($a['client_name']) . '</a></td></tr>'
        . '<tr><th>支払先</th><td>' . ($a['supplier_id'] ? '<a href="' . h(url('client', ['id' => $a['supplier_id']])) . '">' . h($a['supplier_name']) . '</a>' : '自社社員(支払なし)') . '</td></tr>'
        . ($a['contract_type'] === 'dispatch' ? '<tr><th>派遣先の組織単位</th><td>' . h($a['dispatch_unit']) . '</td></tr><tr><th>抵触日</th><td>' . h(d($a['conflict_date'])) . ($a['conflict_date'] ? '<span class="muted small">(あと ' . days_until($a['conflict_date']) . ' 日)</span>' : '') . '</td></tr>' : '')
        . '<tr><th>営業担当</th><td>' . h(user_name($a['sales_user_id'])) . '</td></tr></table>';
    if (!$next && !(int)$a['ended'] && $a['end_date'] >= add_days(today(), -31)) {
        echo '<div class="renew-box"><form method="post" action="' . h($act) . '" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="renewal"><span>更新の予定</span>'
            . '<select name="renewal" data-autosubmit>' . options(array_map(function ($x) { return $x[0]; }, renewal_labels()), $a['renewal']) . '</select></form>'
            . '<a class="btn primary small" href="' . h(url('assign_edit', ['copy' => $a['id']])) . '">更新して次の契約を作成</a>'
            . '<details class="mt"><summary class="small">途中で終了する</summary><form method="post" action="' . h($act) . '" class="inline mt" data-confirm="契約の終了日を変更して、終了扱いにしますか?">' . csrf_field()
            . '<input type="hidden" name="action" value="end"><input type="date" name="end_date" value="' . h(min($a['end_date'], max($a['start_date'], today()))) . '" required><button class="btn small danger">この日で終了する</button></form></details></div>';
    }
    echo '</div><div class="card"><h2>条件</h2><table class="kv">'
        . '<tr><th>売上(請求)</th><td>' . h(side_summary($a, 's')) . '</td></tr>'
        . '<tr><th>仕入(支払・原価)</th><td>' . h(side_summary($a, 'b')) . '</td></tr>'
        . (same_type($a) ? '<tr><th>粗利(月額)</th><td><b>' . yen(assign_margin($a)) . '</b>(粗利率 ' . pct(assign_margin($a), $a['s_rate']) . ')</td></tr>' : '')
        . '<tr><th>精算単位</th><td>' . hrs($a['hour_unit']) . ' 時間(' . (int)round($a['hour_unit'] * 60) . '分)</td></tr></table>'
        . ($a['memo'] !== '' ? '<div class="memo mt">' . text_html($a['memo']) . '</div>' : '') . '</div></div>';
    echo '<div class="card"><h2>月ごとの稼働と精算</h2>';
    if ($logs) {
        echo '<table class="list"><thead><tr><th>月</th><th class="r">稼働時間</th><th class="r">売上</th><th class="r">仕入・原価</th><th class="r">粗利</th><th>請求・支払</th></tr></thead><tbody>';
        foreach ($logs as $w) {
            $s = (int)$w['s_amount'] + (int)$w['s_adj']; $b = (int)$w['b_amount'] + (int)$w['b_adj'];
            echo '<tr><td><a href="' . h(url('work', ['ym' => $w['ym']])) . '">' . h(ym_label($w['ym'])) . '</a></td><td class="r">' . ($w['hours'] !== null ? hrs($w['hours']) . 'h' : '<span class="muted">未入力</span>') . '</td>'
                . '<td class="r" title="' . h($w['s_detail']) . '">' . yen($s) . '</td><td class="r" title="' . h($w['b_detail']) . '">' . yen($b) . '</td><td class="r">' . yen($s - $b) . '</td>'
                . '<td class="small">' . ($w['invoice_id'] ? '<a href="' . h(url('invoice', ['id' => $w['invoice_id']])) . '">請求書</a> ' : '') . ($w['payment_id'] ? '<a href="' . h(url('payment', ['id' => $w['payment_id']])) . '">支払通知書</a>' : '') . '</td></tr>';
        }
        echo '</tbody></table>';
    } else { echo '<p class="muted">まだ稼働の記録はありません。「稼働・精算」から月ごとに入力してください。</p>'; }
    echo '</div>';
    layout_end();
}

function page_assign_action()
{
    $a = assign_or_404(gi('id'));
    if (!is_post()) { redirect('assign', ['id' => $a['id']]); }
    $act = post_raw('action');
    if ($act === 'renewal' && isset(renewal_labels()[post_raw('renewal')])) {
        q('UPDATE assignments SET renewal = ?, updated_at = ? WHERE id = ?', [post_raw('renewal'), now(), (int)$a['id']]);
        log_action('更新の予定の変更', $a['person_name'] . ' / ' . renewal_labels()[post_raw('renewal')][0]);
        flash('更新の予定を「' . renewal_labels()[post_raw('renewal')][0] . '」にしました。');
    }
    if ($act === 'end') {
        $e = date_in('end_date');
        if ($e === '' || $e < $a['start_date']) { flash('終了日は開始日以降の日付を入力してください。', 'ng'); }
        else {
            q("UPDATE assignments SET end_date = ?, ended = 1, renewal = 'end', updated_at = ? WHERE id = ?", [$e, now(), (int)$a['id']]);
            log_action('契約の途中終了', $a['person_name'] . ' / ' . $e);
            flash('契約を ' . d($e) . ' で終了しました。');
        }
    }
    redirect('assign', ['id' => $a['id']]);
}

function page_assign_edit()
{
    $id = gi('id');
    $copy = gi('copy');
    $fields = ['person_id', 'project_id', 'client_id', 'supplier_id', 'contract_type', 'start_date', 'end_date', 'hour_unit', 's_type', 's_rate', 's_min', 's_max', 's_calc', 's_over', 's_under',
        'b_type', 'b_rate', 'b_min', 'b_max', 'b_calc', 'b_over', 'b_under', 'dispatch_unit', 'conflict_date', 'renewal', 'prev_id', 'sales_user_id', 'memo'];
    if ($id) { $a = assign_or_404($id); }
    else {
        $a = ['person_id' => gi('person') ?: null, 'project_id' => gi('project') ?: null, 'client_id' => null, 'supplier_id' => null, 'contract_type' => 'ses', 'start_date' => '', 'end_date' => '', 'hour_unit' => 0.25,
            's_type' => 'monthly', 's_rate' => '', 's_min' => 140, 's_max' => 180, 's_calc' => 'updown', 's_over' => '', 's_under' => '',
            'b_type' => 'monthly', 'b_rate' => '', 'b_min' => 140, 'b_max' => 180, 'b_calc' => 'updown', 'b_over' => '', 'b_under' => '',
            'dispatch_unit' => '', 'conflict_date' => '', 'renewal' => 'undecided', 'prev_id' => null, 'sales_user_id' => my_id(), 'memo' => ''];
        if ($copy) {
            // 更新:前の契約の条件を引き継ぎ、翌日から3か月
            $src = assign_or_404($copy);
            foreach ($fields as $f) { $a[$f] = $src[$f]; }
            $a['start_date'] = add_days($src['end_date'], 1);
            $a['end_date'] = date('Y-m-t', strtotime($a['start_date'] . ' +2 month'));
            $a['prev_id'] = (int)$src['id']; $a['renewal'] = 'undecided'; $a['memo'] = '';
        }
        if ($a['project_id'] && ($pj = row('SELECT * FROM projects WHERE id = ?', [(int)$a['project_id']]))) {
            if (!$copy) {
                $a['client_id'] = $pj['client_id']; $a['contract_type'] = $pj['contract_type'];
                $a['start_date'] = $pj['start_date'] ?: ''; $a['end_date'] = $pj['end_date'] ?: '';
                if ($a['person_id'] && ($pr = row('SELECT rate FROM proposals WHERE project_id = ? AND person_id = ?', [(int)$pj['id'], (int)$a['person_id']])) && $pr['rate']) { $a['s_rate'] = $pr['rate']; }
            }
        }
        if ($a['person_id'] && !$copy && ($pe = row('SELECT * FROM people WHERE id = ?', [(int)$a['person_id']]))) {
            if ($pe['kind'] !== 'employee') { $a['supplier_id'] = $pe['company_id']; }
            elseif ($pe['cost_monthly']) { $a['b_rate'] = $pe['cost_monthly']; $a['b_min'] = 0; $a['b_max'] = 0; }
        }
    }
    $errs = [];
    if (is_post()) {
        if (post_raw('action') === 'delete' && $id) {
            if ((int)val('SELECT COUNT(*) FROM worklogs WHERE assignment_id = ? AND (invoice_id IS NOT NULL OR payment_id IS NOT NULL)', [$id])) { flash('請求書・支払通知書に使われているため削除できません。', 'ng'); redirect('assign_edit', ['id' => $id]); }
            q('UPDATE assignments SET prev_id = NULL WHERE prev_id = ?', [$id]);
            q('DELETE FROM assignments WHERE id = ?', [$id]);
            log_action('契約の削除', $a['person_name'] . ' / ' . $a['client_name']);
            flash('契約を削除しました。');
            redirect('assigns');
        }
        $a['person_id'] = (int)post_raw('person_id');
        $a['project_id'] = (int)post_raw('project_id') ?: null;
        $a['client_id'] = (int)post_raw('client_id');
        $a['supplier_id'] = (int)post_raw('supplier_id') ?: null;
        $a['contract_type'] = isset(contract_types()[post_raw('contract_type')]) ? post_raw('contract_type') : 'ses';
        $a['start_date'] = date_in('start_date'); $a['end_date'] = date_in('end_date');
        $a['hour_unit'] = in_array(post_raw('hour_unit'), ['0.01', '0.25', '0.5', '1'], true) ? (float)post_raw('hour_unit') : 0.25;
        foreach (['s', 'b'] as $x) {
            $a[$x . '_type'] = isset(rate_types()[post_raw($x . '_type')]) ? post_raw($x . '_type') : 'monthly';
            $a[$x . '_rate'] = max(0, num_in($x . '_rate', 0));
            $a[$x . '_min'] = max(0, num_in($x . '_min', 0, true)); $a[$x . '_max'] = max(0, num_in($x . '_max', 0, true));
            $a[$x . '_calc'] = isset(calc_types()[post_raw($x . '_calc')]) ? post_raw($x . '_calc') : 'updown';
            $a[$x . '_over'] = max(0, num_in($x . '_over', 0)); $a[$x . '_under'] = max(0, num_in($x . '_under', 0));
        }
        $a['dispatch_unit'] = inl('dispatch_unit', 200);
        $a['conflict_date'] = date_in('conflict_date') ?: null;
        $a['sales_user_id'] = (int)post_raw('sales_user_id') ?: null;
        $a['memo'] = inp('memo', 10000);
        $a['prev_id'] = (int)post_raw('prev_id') ?: null;
        if (!$a['person_id'] || !val('SELECT 1 FROM people WHERE id = ?', [$a['person_id']])) { $errs[] = '人材を選択してください。'; }
        if (!$a['client_id'] || !val('SELECT 1 FROM clients WHERE id = ?', [$a['client_id']])) { $errs[] = '請求先の顧客を選択してください。'; }
        if ($a['start_date'] === '' || $a['end_date'] === '') { $errs[] = '契約の開始日と終了日を入力してください。'; }
        elseif ($a['end_date'] < $a['start_date']) { $errs[] = '終了日は開始日以降にしてください。'; }
        foreach (['s' => '売上', 'b' => '仕入'] as $x => $l) {
            if ($a[$x . '_type'] === 'monthly' && $a[$x . '_max'] > 0 && $a[$x . '_min'] > $a[$x . '_max']) { $errs[] = $l . 'の精算幅は、下限を上限以下にしてください。'; }
        }
        if (!$a['s_rate']) { $errs[] = '売上の単価を入力してください。'; }
        $pk = $a['person_id'] ? val('SELECT kind FROM people WHERE id = ?', [$a['person_id']]) : '';
        if ($pk && $pk !== 'employee' && !$a['supplier_id']) { $errs[] = 'BP・個人事業主の契約は、支払先を選択してください。'; }
        if ($a['contract_type'] === 'dispatch' && !$a['conflict_date'] && $a['start_date'] !== '') { $a['conflict_date'] = add_years($a['start_date'], 3); }
        if (!$errs && $a['start_date'] !== '') {
            $dup = row('SELECT id, start_date, end_date FROM assignments WHERE person_id = ? AND id <> ? AND ended = 0 AND start_date <= ? AND end_date >= ?', [$a['person_id'], (int)$id, $a['end_date'], $a['start_date']]);
            if ($dup && !isset($_POST['allow_overlap'])) { $errs[] = 'この人材には期間が重なる契約(' . d($dup['start_date']) . '〜' . d($dup['end_date']) . ')があります。兼務などで問題ない場合は「期間の重なりを許可する」にチェックを入れてください。'; }
        }
        if (!$errs) {
            $vals = array_map(function ($k) use ($a) { return $a[$k]; }, $fields);
            if ($id) {
                q('UPDATE assignments SET ' . implode(' = ?, ', $fields) . ' = ?, updated_at = ? WHERE id = ?', array_merge($vals, [now(), $id]));
                log_action('契約の変更', val('SELECT name FROM people WHERE id = ?', [$a['person_id']]) . ' / ' . client_name($a['client_id']));
                flash('契約を保存しました。条件を変更した場合、既に入力した月の金額は「稼働・精算」で再計算してください。');
            } else {
                q('INSERT INTO assignments(' . implode(', ', $fields) . ', created_at, updated_at) VALUES(' . str_repeat('?, ', count($fields)) . '?, ?)', array_merge($vals, [now(), now()]));
                $id = (int)db()->lastInsertId();
                if ($a['prev_id']) { q("UPDATE assignments SET renewal = 'renew', updated_at = ? WHERE id = ?", [now(), (int)$a['prev_id']]); }
                if ($a['project_id']) {
                    q("UPDATE projects SET status = 'active', updated_at = ? WHERE id = ? AND status IN ('open','proposing')", [now(), (int)$a['project_id']]);
                    q("UPDATE proposals SET status = 'accepted', updated_at = ? WHERE project_id = ? AND person_id = ?", [now(), (int)$a['project_id'], $a['person_id']]);
                }
                log_action('契約の登録', val('SELECT name FROM people WHERE id = ?', [$a['person_id']]) . ' / ' . client_name($a['client_id']));
                flash('契約を登録しました。');
            }
            redirect('assign', ['id' => $id]);
        }
    }
    $title = $id ? '契約の編集' : ($copy ? '契約の更新(次の契約の作成)' : '契約の登録');
    layout_start($title, 'assigns');
    echo page_head(h($title), $copy ? '前の契約の条件を引き継いでいます。期間と条件をご確認のうえ、登録してください。' : '');
    foreach ($errs as $e) { echo '<div class="flash ng">' . h($e) . '</div>'; }
    $peopleMap = [];
    foreach (rows('SELECT id, name, kind FROM people WHERE is_active = 1 OR id = ? ORDER BY kana, name', [(int)$a['person_id']]) as $r) { $peopleMap[$r['id']] = $r['name'] . '(' . (person_kinds()[$r['kind']] ?? '') . ')'; }
    $projMap = [];
    foreach (rows("SELECT p.id, p.title, c.name FROM projects p JOIN clients c ON c.id = p.client_id WHERE p.status IN ('open','proposing','active') OR p.id = ? ORDER BY c.kana, p.title", [(int)$a['project_id']]) as $r) { $projMap[$r['id']] = $r['name'] . ' / ' . $r['title']; }
    echo '<form method="post" action="' . h(url('assign_edit', $id ? ['id' => $id] : ($copy ? ['copy' => $copy] : []))) . '" class="assign-form" data-rate-round="' . h(setting('rate_round')) . '">' . csrf_field()
        . '<input type="hidden" name="prev_id" value="' . h($a['prev_id']) . '">';
    echo '<div class="grid2"><div class="card"><h2>人材と期間</h2>';
    echo '<label class="field"><span>人材</span><select name="person_id" required>' . options($peopleMap, $a['person_id'], '選択してください') . '</select></label>';
    echo '<label class="field"><span>案件(任意)</span><select name="project_id">' . options($projMap, $a['project_id'], '案件を選択しない') . '</select></label>';
    echo '<div class="row2"><label class="field"><span>請求先(顧客)</span><select name="client_id" required>' . options(clients_map('customer', (int)$a['client_id']), $a['client_id'], '選択してください') . '</select></label>'
        . '<label class="field"><span>支払先(BP 会社・個人事業主)</span><select name="supplier_id">' . options(clients_map('supplier', (int)$a['supplier_id']), $a['supplier_id'], '自社社員(支払なし)') . '</select></label></div>';
    echo '<div class="row2"><label class="field"><span>開始日</span><input type="date" name="start_date" value="' . h($a['start_date']) . '" required></label>'
        . '<label class="field"><span>終了日</span><input type="date" name="end_date" value="' . h($a['end_date']) . '" required></label></div>';
    echo '<div class="row2"><label class="field"><span>契約形態</span><select name="contract_type" data-ctype>' . options(contract_types(), $a['contract_type']) . '</select></label>'
        . '<label class="field"><span>営業担当</span><select name="sales_user_id">' . options(users_map(), $a['sales_user_id'], '未設定') . '</select></label></div>';
    echo '<div class="row2" data-dispatch><label class="field"><span>派遣先の組織単位(課など)</span><input type="text" name="dispatch_unit" value="' . h($a['dispatch_unit']) . '" maxlength="200"></label>'
        . '<label class="field"><span>抵触日(空欄なら開始日の3年後)</span><input type="date" name="conflict_date" value="' . h($a['conflict_date']) . '"></label></div>';
    echo '<label class="field"><span>稼働時間の精算単位</span><select name="hour_unit">' . options(['0.01' => '1分(端数処理なし)', '0.25' => '15分', '0.5' => '30分', '1' => '1時間'], (string)(float)$a['hour_unit'] === '0.25' ? '0.25' : (string)(float)$a['hour_unit']) . '</select></label>';
    echo '<label class="field"><span>メモ</span><textarea name="memo" rows="3" maxlength="10000">' . h($a['memo']) . '</textarea></label>';
    echo '<label class="check"><input type="checkbox" name="allow_overlap" value="1"> 期間の重なりを許可する(兼務など)</label>';
    echo '</div><div>';
    foreach (['s' => ['売上(顧客への請求)', ''], 'b' => ['仕入(支払先への支払・社員の原価)', '社員の場合は、月額原価を入力すると粗利を計算できます(支払は発生しません)。']] as $x => $lb) {
        echo '<div class="card side-card" data-side="' . $x . '"><h2>' . h($lb[0]) . '</h2>' . ($lb[1] !== '' ? '<p class="muted small">' . h($lb[1]) . '</p>' : '');
        echo '<div class="row2"><label class="field"><span>単価の種類</span><select name="' . $x . '_type" data-type>' . options(rate_types(), $a[$x . '_type']) . '</select></label>'
            . '<label class="field"><span>単価(円)</span><input type="text" name="' . $x . '_rate" value="' . h($a[$x . '_rate']) . '" inputmode="numeric" data-rate' . ($x === 's' ? ' required' : '') . '></label></div>';
        echo '<div data-range><div class="row2"><label class="field"><span>精算幅の下限(時間)</span><input type="text" name="' . $x . '_min" value="' . h(hrs($a[$x . '_min'])) . '" inputmode="decimal" data-min></label>'
            . '<label class="field"><span>精算幅の上限(時間)</span><input type="text" name="' . $x . '_max" value="' . h(hrs($a[$x . '_max'])) . '" inputmode="decimal" data-max></label></div>';
        echo '<label class="field"><span>超過・控除単価の計算</span><select name="' . $x . '_calc" data-calc>' . options(calc_types(), $a[$x . '_calc']) . '</select></label>';
        echo '<div class="row2" data-manual><label class="field"><span>超過単価(円/時間)</span><input type="text" name="' . $x . '_over" value="' . h($a[$x . '_over']) . '" inputmode="numeric"></label>'
            . '<label class="field"><span>控除単価(円/時間)</span><input type="text" name="' . $x . '_under" value="' . h($a[$x . '_under']) . '" inputmode="numeric"></label></div>';
        echo '<p class="calc-note" data-note></p><p class="muted small">精算幅を設けない場合は、下限・上限を 0 にしてください。</p></div></div>';
    }
    echo '<div class="card margin-card"><span>粗利(月額)</span><b data-margin>―</b></div>';
    echo '</div></div><div class="actions"><button type="submit" class="btn primary">' . ($id ? '保存する' : '登録する') . '</button><a class="btn" href="' . h($id ? url('assign', ['id' => $id]) : url('assigns')) . '">戻る</a></div></form>';
    if ($id) {
        echo '<form method="post" action="' . h(url('assign_edit', ['id' => $id])) . '" class="danger-zone" data-confirm="この契約を削除しますか?(稼働の記録も削除されます)">' . csrf_field()
            . '<input type="hidden" name="action" value="delete"><button type="submit" class="btn danger small">この契約を削除</button><span class="muted small">請求書・支払通知書に使われている場合は削除できません。終了した契約は削除せず残してください。</span></form>';
    }
    layout_end();
}
