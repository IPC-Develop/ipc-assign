<?php
// 人材(自社社員・BP 要員・個人事業主)
if (!defined('IPCAS')) { http_response_code(403); exit; }

// 人材の稼働状況 ['key' => working / ending / waiting / planned, 'label', 'color', 'until', 'client']
function person_status($pid)
{
    $t = today();
    $cur = row('SELECT a.*, c.name AS client_name FROM assignments a JOIN clients c ON c.id = a.client_id WHERE a.person_id = ? AND a.ended = 0 AND a.start_date <= ? AND a.end_date >= ? ORDER BY a.end_date DESC LIMIT 1', [(int)$pid, $t, $t]);
    $next = row('SELECT a.*, c.name AS client_name FROM assignments a JOIN clients c ON c.id = a.client_id WHERE a.person_id = ? AND a.ended = 0 AND a.start_date > ? ORDER BY a.start_date LIMIT 1', [(int)$pid, $t]);
    if ($cur) {
        $soon = days_until($cur['end_date']) <= (int)setting('alert_days');
        $cont = $next && $next['start_date'] <= add_days($cur['end_date'], 1);
        if ($soon && !$cont && $cur['renewal'] !== 'renew') { return ['key' => 'ending', 'label' => '終了予定', 'color' => 'orange', 'until' => $cur['end_date'], 'client' => $cur['client_name']]; }
        return ['key' => 'working', 'label' => '稼働中', 'color' => 'green', 'until' => $cont ? $next['end_date'] : $cur['end_date'], 'client' => $cur['client_name']];
    }
    if ($next) { return ['key' => 'planned', 'label' => '稼働予定', 'color' => 'navy', 'until' => $next['start_date'], 'client' => $next['client_name']]; }
    return ['key' => 'waiting', 'label' => '待機中', 'color' => 'red', 'until' => '', 'client' => ''];
}
function person_status_text(array $s)
{
    if ($s['key'] === 'waiting') { return ''; }
    if ($s['key'] === 'planned') { return h($s['client']) . '(' . h(d($s['until'])) . ' から)'; }
    return h($s['client']) . '(' . h(d($s['until'])) . ' まで)';
}

function page_people()
{
    $kw = trim(g('q')); $kind = g('kind'); $st = g('st');
    $where = ['p.is_active = 1']; $args = [];
    if (g('all')) { $where = ['1 = 1']; }
    if ($kw !== '') { $where[] = '(p.name LIKE ? OR p.kana LIKE ? OR p.skills LIKE ? OR p.memo LIKE ?)'; $l = '%' . $kw . '%'; array_push($args, $l, $l, $l, $l); }
    if (isset(person_kinds()[$kind])) { $where[] = 'p.kind = ?'; $args[] = $kind; }
    $list = rows('SELECT p.*, c.name AS company_name FROM people p LEFT JOIN clients c ON c.id = p.company_id WHERE ' . implode(' AND ', $where) . ' ORDER BY p.kana, p.name', $args);
    $counts = ['working' => 0, 'ending' => 0, 'waiting' => 0, 'planned' => 0];
    foreach ($list as $i => $p) { $s = person_status($p['id']); $list[$i]['st'] = $s; if ((int)$p['is_active']) { $counts[$s['key']]++; } }
    if (isset($counts[$st])) { $list = array_values(array_filter($list, function ($p) use ($st) { return $p['st']['key'] === $st; })); }
    layout_start('人材', 'people');
    echo page_head('人材', '自社社員・BP(協力会社)の要員・個人事業主を登録します。稼働状況は契約から自動で判定します。', '<a class="btn primary" href="' . h(url('person_edit')) . '">+ 人材を登録</a>');
    echo '<div class="stat-tabs">';
    foreach (['' => ['すべて', ''], 'working' => ['稼働中', 'green'], 'ending' => ['終了予定', 'orange'], 'waiting' => ['待機中', 'red'], 'planned' => ['稼働予定', 'navy']] as $k => $x) {
        echo '<a href="' . h(url('people', array_filter(['st' => $k, 'q' => $kw, 'kind' => $kind]))) . '"' . ($st === $k ? ' class="on"' : '') . '>' . h($x[0]) . ($k !== '' ? ' <b>' . $counts[$k] . '</b>' : '') . '</a>';
    }
    echo '</div>';
    echo '<form method="get" class="filters"><input type="hidden" name="p" value="people">' . ($st !== '' ? '<input type="hidden" name="st" value="' . h($st) . '">' : '')
        . '<input type="search" name="q" value="' . h($kw) . '" placeholder="名前・スキル(例:Java)で検索"><select name="kind" data-autosubmit>' . options(person_kinds(), $kind, 'すべての区分') . '</select>'
        . '<label class="check"><input type="checkbox" name="all" value="1"' . (g('all') ? ' checked' : '') . ' data-autosubmit> 登録を停止した人材も表示</label><button class="btn">検索</button></form>';
    echo '<div class="card table-wrap"><table class="list"><thead><tr><th>名前</th><th>区分・所属</th><th>スキル</th><th class="r">経験</th><th>状況</th><th>稼働先</th></tr></thead><tbody>';
    foreach ($list as $p) {
        echo '<tr' . ((int)$p['is_active'] ? '' : ' class="dim"') . '><td><a href="' . h(url('person', ['id' => $p['id']])) . '"><b>' . h($p['name']) . '</b></a></td>'
            . '<td class="small">' . h(person_kinds()[$p['kind']] ?? '') . ($p['company_name'] ? '<br><span class="muted">' . h($p['company_name']) . '</span>' : '') . '</td>'
            . '<td class="small skills">' . h(mb_strimwidth($p['skills'], 0, 80, '…')) . '</td><td class="r nowrap">' . ($p['years'] !== null ? (int)$p['years'] . '年' : '') . '</td>'
            . '<td>' . tag($p['st']['label'], $p['st']['color']) . '</td><td class="small">' . person_status_text($p['st'])
            . ($p['st']['key'] === 'waiting' && $p['available_from'] ? '稼働可能 ' . h(d($p['available_from'])) : '') . '</td></tr>';
    }
    if (!$list) { echo '<tr><td colspan="6" class="muted">該当する人材はいません。</td></tr>'; }
    echo '</tbody></table></div>';
    layout_end();
}

function person_or_404($id) { $p = row('SELECT * FROM people WHERE id = ?', [(int)$id]); if (!$p) { error_page('人材が見つかりません。', 404); } return $p; }

function page_person()
{
    $p = person_or_404(gi('id'));
    $s = person_status($p['id']);
    $as = rows('SELECT a.*, c.name AS client_name, pj.title AS project_title FROM assignments a JOIN clients c ON c.id = a.client_id LEFT JOIN projects pj ON pj.id = a.project_id WHERE a.person_id = ? ORDER BY a.start_date DESC', [(int)$p['id']]);
    $props = rows('SELECT pr.*, pj.title, pj.id AS pid, c.name AS client_name FROM proposals pr JOIN projects pj ON pj.id = pr.project_id JOIN clients c ON c.id = pj.client_id WHERE pr.person_id = ? ORDER BY pr.updated_at DESC LIMIT 30', [(int)$p['id']]);
    layout_start($p['name'], 'people');
    echo page_head(h($p['name']) . ' ' . tag($s['label'], $s['color']), h(person_kinds()[$p['kind']] ?? '') . ($p['company_id'] ? '・' . h(client_name($p['company_id'])) : ''),
        '<a class="btn" href="' . h(url('person_edit', ['id' => $p['id']])) . '">編集</a><a class="btn primary" href="' . h(url('assign_edit', ['person' => $p['id']])) . '">+ 契約を登録</a>');
    echo '<div class="grid2"><div class="card"><h2>プロフィール</h2><table class="kv">'
        . '<tr><th>よみがな</th><td>' . h($p['kana']) . '</td></tr>'
        . '<tr><th>経験年数</th><td>' . ($p['years'] !== null ? (int)$p['years'] . '年' : '') . '</td></tr>'
        . '<tr><th>生まれ年</th><td>' . ($p['birth_year'] ? (int)$p['birth_year'] . '年(' . ((int)date('Y') - (int)$p['birth_year']) . '歳前後)' : '') . '</td></tr>'
        . '<tr><th>最寄り駅・地域</th><td>' . h($p['station']) . '</td></tr>'
        . '<tr><th>希望単価</th><td>' . ($p['desired_rate'] ? yen($p['desired_rate']) . ' / 月' : '') . '</td></tr>'
        . ($p['kind'] === 'employee' ? '<tr><th>月額原価</th><td>' . ($p['cost_monthly'] ? yen($p['cost_monthly']) : '<span class="muted">未登録</span>') . '</td></tr>' : '')
        . '<tr><th>稼働可能日</th><td>' . h(d($p['available_from'])) . '</td></tr>'
        . '<tr><th>営業担当</th><td>' . h(user_name($p['sales_user_id'])) . '</td></tr>'
        . '<tr><th>稼働状況</th><td>' . person_status_text($s) . '</td></tr></table></div>';
    echo '<div class="card"><h2>スキル</h2><div class="memo">' . ($p['skills'] !== '' ? text_html($p['skills']) : '<span class="muted">未登録</span>') . '</div>'
        . ($p['memo'] !== '' ? '<h2 class="mt">メモ</h2><div class="memo">' . text_html($p['memo']) . '</div>' : '') . '</div></div>';
    echo '<div class="card"><h2>契約の履歴</h2>';
    if ($as) {
        echo '<table class="list"><thead><tr><th>期間</th><th>顧客・案件</th><th>形態</th><th>売上</th><th>仕入・原価</th></tr></thead><tbody>';
        foreach ($as as $a) {
            $past = $a['end_date'] < today() || (int)$a['ended'];
            echo '<tr' . ($past ? ' class="dim"' : '') . '><td class="nowrap"><a href="' . h(url('assign', ['id' => $a['id']])) . '">' . h(d($a['start_date'])) . ' 〜 ' . h(d($a['end_date'])) . '</a></td>'
                . '<td>' . h($a['client_name']) . ($a['project_title'] ? '<div class="muted small">' . h($a['project_title']) . '</div>' : '') . '</td><td class="nowrap">' . h(contract_short($a['contract_type'])) . '</td>'
                . '<td class="small">' . h(side_summary($a, 's')) . '</td><td class="small">' . h(side_summary($a, 'b')) . '</td></tr>';
        }
        echo '</tbody></table>';
    } else { echo '<p class="muted">まだ契約はありません。</p>'; }
    echo '</div>';
    if ($props) {
        echo '<div class="card"><h2>提案した案件</h2><table class="list"><thead><tr><th>案件</th><th>顧客</th><th>状態</th><th class="r">提案単価</th></tr></thead><tbody>';
        foreach ($props as $r) { echo '<tr><td><a href="' . h(url('project', ['id' => $r['pid']])) . '">' . h($r['title']) . '</a></td><td>' . h($r['client_name']) . '</td><td>' . status_tag(proposal_statuses(), $r['status']) . '</td><td class="r">' . ($r['rate'] ? yen($r['rate']) : '') . '</td></tr>'; }
        echo '</tbody></table></div>';
    }
    layout_end();
}

function page_person_edit()
{
    $id = gi('id');
    $p = $id ? person_or_404($id) : ['name' => '', 'kana' => '', 'kind' => 'employee', 'company_id' => null, 'skills' => '', 'years' => null, 'desired_rate' => null, 'cost_monthly' => null,
        'available_from' => null, 'station' => '', 'birth_year' => null, 'memo' => '', 'sales_user_id' => my_id(), 'is_active' => 1];
    $errs = [];
    if (is_post()) {
        if (post_raw('action') === 'delete' && $id) {
            if ((int)val('SELECT COUNT(*) FROM assignments WHERE person_id = ?', [$id])) { flash('契約があるため削除できません。登録を停止してください。', 'ng'); redirect('person_edit', ['id' => $id]); }
            q('DELETE FROM proposals WHERE person_id = ?', [$id]);
            q('DELETE FROM people WHERE id = ?', [$id]);
            log_action('人材の削除', $p['name']);
            flash('人材を削除しました。');
            redirect('people');
        }
        foreach (['name' => 50, 'kana' => 50, 'station' => 100] as $k => $max) { $p[$k] = inl($k, $max); }
        $p['skills'] = inp('skills', 5000); $p['memo'] = inp('memo', 10000);
        $p['kind'] = isset(person_kinds()[post_raw('kind')]) ? post_raw('kind') : 'employee';
        $p['company_id'] = (int)post_raw('company_id') ?: null;
        if ($p['kind'] === 'employee') { $p['company_id'] = null; }
        $p['years'] = num_in('years', null); $p['desired_rate'] = num_in('desired_rate', null); $p['cost_monthly'] = num_in('cost_monthly', null); $p['birth_year'] = num_in('birth_year', null);
        $p['available_from'] = date_in('available_from') ?: null;
        $p['sales_user_id'] = (int)post_raw('sales_user_id') ?: null;
        $p['is_active'] = isset($_POST['is_active']) ? 1 : 0;
        if ($p['name'] === '') { $errs[] = '名前を入力してください。'; }
        if ($p['kind'] !== 'employee' && !$p['company_id']) { $errs[] = 'BP・個人事業主の場合は、所属(支払先の取引先)を選択してください。個人事業主は、本人を仕入先の取引先として登録してください。'; }
        if (!$errs) {
            $f = ['name', 'kana', 'kind', 'company_id', 'skills', 'years', 'desired_rate', 'cost_monthly', 'available_from', 'station', 'birth_year', 'memo', 'sales_user_id', 'is_active'];
            $vals = array_map(function ($k) use ($p) { return $p[$k]; }, $f);
            if ($id) {
                q('UPDATE people SET ' . implode(' = ?, ', $f) . ' = ?, updated_at = ? WHERE id = ?', array_merge($vals, [now(), $id]));
                log_action('人材の変更', $p['name']);
            } else {
                q('INSERT INTO people(' . implode(', ', $f) . ', created_at, updated_at) VALUES(' . str_repeat('?, ', count($f)) . '?, ?)', array_merge($vals, [now(), now()]));
                $id = (int)db()->lastInsertId();
                log_action('人材の登録', $p['name']);
            }
            flash($p['name'] . ' さんを保存しました。');
            redirect('person', ['id' => $id]);
        }
    }
    $title = $id ? '人材の編集' : '人材の登録';
    layout_start($title, 'people');
    echo page_head(h($title));
    foreach ($errs as $e) { echo '<div class="flash ng">' . h($e) . '</div>'; }
    echo '<form method="post" action="' . h(url('person_edit', $id ? ['id' => $id] : [])) . '" class="grid2">' . csrf_field();
    echo '<div class="card"><h2>基本情報</h2>';
    echo '<div class="row2"><label class="field"><span>名前</span><input type="text" name="name" value="' . h($p['name']) . '" required maxlength="50"></label>'
        . '<label class="field"><span>よみがな</span><input type="text" name="kana" value="' . h($p['kana']) . '" maxlength="50"></label></div>';
    echo '<div class="row2"><label class="field"><span>区分</span><select name="kind" data-kind>' . options(person_kinds(), $p['kind']) . '</select></label>'
        . '<label class="field" data-company><span>所属(支払先)</span><select name="company_id">' . options(clients_map('supplier', (int)$p['company_id']), $p['company_id'], '選択してください') . '</select></label></div>';
    echo '<p class="muted small" data-company>所属の会社が一覧に無い場合は、先に<a href="' . h(url('client_edit', ['supplier' => 1])) . '">仕入先として取引先を登録</a>してください。</p>';
    echo '<div class="row2"><label class="field"><span>経験年数</span><input type="number" name="years" value="' . h($p['years']) . '" min="0" max="60" class="short"></label>'
        . '<label class="field"><span>生まれ年(西暦・任意)</span><input type="number" name="birth_year" value="' . h($p['birth_year']) . '" min="1940" max="2020" class="short"></label></div>';
    echo '<div class="row2"><label class="field"><span>最寄り駅・地域</span><input type="text" name="station" value="' . h($p['station']) . '" maxlength="100"></label>'
        . '<label class="field"><span>稼働可能日</span><input type="date" name="available_from" value="' . h($p['available_from']) . '"></label></div>';
    echo '<div class="row2"><label class="field"><span>希望単価(月額・円)</span><input type="text" name="desired_rate" value="' . h($p['desired_rate']) . '" inputmode="numeric"></label>'
        . '<label class="field" data-cost><span>月額原価(社員・粗利の計算用)</span><input type="text" name="cost_monthly" value="' . h($p['cost_monthly']) . '" inputmode="numeric"></label></div>';
    echo '<label class="field"><span>営業担当</span><select name="sales_user_id">' . options(users_map(), $p['sales_user_id'], '未設定') . '</select></label>';
    echo '</div><div class="card"><h2>スキル・メモ</h2>';
    echo '<label class="field"><span>スキル(言語・工程・業務知識など。検索に使います)</span><textarea name="skills" rows="6" maxlength="5000" placeholder="Java / Spring Boot / 基本設計〜テスト / 金融業務 5年">' . h($p['skills']) . '</textarea></label>';
    echo '<label class="field"><span>メモ(面談の所感・希望条件など)</span><textarea name="memo" rows="6" maxlength="10000">' . h($p['memo']) . '</textarea></label>';
    echo '<label class="check"><input type="checkbox" name="is_active" value="1"' . ((int)$p['is_active'] ? ' checked' : '') . '> 登録中(退職・取引終了の場合は外してください)</label>';
    echo '<p class="muted small">個人情報は御社のサーバーの中だけに保存されます。必要な範囲の情報のみを登録し、取り扱いには十分ご注意ください。</p>';
    echo '</div><div class="actions span2"><button type="submit" class="btn primary">保存する</button><a class="btn" href="' . h($id ? url('person', ['id' => $id]) : url('people')) . '">戻る</a></div></form>';
    if ($id) {
        echo '<form method="post" action="' . h(url('person_edit', ['id' => $id])) . '" class="danger-zone" data-confirm="この人材を削除しますか?">' . csrf_field()
            . '<input type="hidden" name="action" value="delete"><button type="submit" class="btn danger small">この人材を削除</button><span class="muted small">契約がある場合は削除できません。</span></form>';
    }
    layout_end();
}
