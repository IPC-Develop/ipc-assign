<?php
// 案件(募集・提案・稼働)
if (!defined('IPCAS')) { http_response_code(403); exit; }
require_once __DIR__ . '/people.php';   // person_status

function project_or_404($id) { $p = row('SELECT p.*, c.name AS client_name FROM projects p JOIN clients c ON c.id = p.client_id WHERE p.id = ?', [(int)$id]); if (!$p) { error_page('案件が見つかりません。', 404); } return $p; }
function rate_range($min, $max)
{
    if (!$min && !$max) { return ''; }
    if ($min && $max && $min != $max) { return num($min / 10000) . '〜' . num($max / 10000) . '万円'; }
    return num(($max ?: $min) / 10000) . '万円' . ($min && !$max ? '〜' : ($max && !$min ? 'まで' : ''));
}
// スキルの文字列を語に分ける
function skill_words($s)
{
    // 全角の英数字・記号は半角にそろえてから、空白・読点・スラッシュ・中黒などで区切る
    $w = preg_split('~[\s,、/・;()]+~u', mb_strtolower(mb_convert_kana((string)$s, 'as', 'UTF-8')), -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($w)) { return []; }
    return array_values(array_unique(array_filter($w, function ($x) { return mb_strlen($x) >= 2 || preg_match('/^[a-z0-9#+]+$/', $x); })));
}

function page_projects()
{
    $kw = trim(g('q'));
    $st = g('st', 'live');
    $where = []; $args = [];
    if ($st === 'live') { $where[] = "p.status IN ('open','proposing','active')"; } elseif (isset(project_statuses()[$st])) { $where[] = 'p.status = ?'; $args[] = $st; }
    if ($kw !== '') { $where[] = '(p.title LIKE ? OR p.skills LIKE ? OR c.name LIKE ? OR p.description LIKE ?)'; $l = '%' . $kw . '%'; array_push($args, $l, $l, $l, $l); }
    $list = rows('SELECT p.*, c.name AS client_name,
                  (SELECT COUNT(*) FROM proposals r WHERE r.project_id = p.id AND r.status IN (\'proposed\',\'interview\')) AS props,
                  (SELECT COUNT(*) FROM assignments a WHERE a.project_id = p.id AND a.ended = 0 AND a.end_date >= ?) AS members
                  FROM projects p JOIN clients c ON c.id = p.client_id' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . "
                  ORDER BY CASE p.status WHEN 'open' THEN 0 WHEN 'proposing' THEN 1 WHEN 'active' THEN 2 ELSE 3 END, p.start_date, p.id DESC", array_merge([today()], $args));
    layout_start('案件', 'projects');
    echo page_head('案件', '顧客からの案件を登録し、人材の提案から契約までを管理します。', '<a class="btn primary" href="' . h(url('project_edit')) . '">+ 案件を登録</a>');
    echo '<div class="stat-tabs">';
    foreach (['live' => '対応中', 'open' => '募集中', 'proposing' => '提案中', 'active' => '稼働中', 'closed' => '終了', 'lost' => '見送り', 'all' => 'すべて'] as $k => $l) {
        echo '<a href="' . h(url('projects', ['st' => $k] + ($kw !== '' ? ['q' => $kw] : []))) . '"' . ($st === $k ? ' class="on"' : '') . '>' . h($l) . '</a>';
    }
    echo '</div><form method="get" class="filters"><input type="hidden" name="p" value="projects"><input type="hidden" name="st" value="' . h($st) . '"><input type="search" name="q" value="' . h($kw) . '" placeholder="案件名・スキル・顧客で検索"><button class="btn">検索</button></form>';
    echo '<div class="card table-wrap"><table class="list"><thead><tr><th>案件</th><th>顧客</th><th>状態</th><th>単価</th><th>期間</th><th class="r">提案中</th><th class="r">稼働</th></tr></thead><tbody>';
    foreach ($list as $p) {
        echo '<tr><td><a href="' . h(url('project', ['id' => $p['id']])) . '"><b>' . h($p['title']) . '</b></a><div class="muted small skills">' . h(contract_short($p['contract_type'])) . ($p['skills'] !== '' ? ' · ' . h(mb_strimwidth($p['skills'], 0, 70, '…')) : '') . '</div></td>'
            . '<td>' . h($p['client_name']) . '</td><td>' . status_tag(project_statuses(), $p['status']) . '</td><td class="nowrap">' . h(rate_range($p['rate_min'], $p['rate_max'])) . '</td>'
            . '<td class="nowrap small">' . h(d($p['start_date'])) . ($p['end_date'] ? ' 〜 ' . h(d($p['end_date'])) : ($p['start_date'] ? ' 〜' : '')) . '</td>'
            . '<td class="r">' . ((int)$p['props'] ?: '') . '</td><td class="r">' . ((int)$p['members'] ? (int)$p['members'] . ' / ' . (int)$p['headcount'] : '') . '</td></tr>';
    }
    if (!$list) { echo '<tr><td colspan="7" class="muted">該当する案件はありません。</td></tr>'; }
    echo '</tbody></table></div>';
    layout_end();
}

function page_project()
{
    $p = project_or_404(gi('id'));
    $props = rows('SELECT r.*, pe.name, pe.kind, pe.skills, pe.desired_rate FROM proposals r JOIN people pe ON pe.id = r.person_id WHERE r.project_id = ? ORDER BY r.id', [(int)$p['id']]);
    $as = rows('SELECT a.*, pe.name AS person_name FROM assignments a JOIN people pe ON pe.id = a.person_id WHERE a.project_id = ? ORDER BY a.start_date DESC', [(int)$p['id']]);
    $act = url('project_action', ['id' => $p['id']]);
    layout_start($p['title'], 'projects');
    echo page_head(h($p['title']) . ' ' . status_tag(project_statuses(), $p['status']), '<a href="' . h(url('client', ['id' => $p['client_id']])) . '">' . h($p['client_name']) . '</a> · ' . h(contract_types()[$p['contract_type']] ?? ''),
        '<a class="btn" href="' . h(url('project_edit', ['id' => $p['id']])) . '">編集</a><a class="btn primary" href="' . h(url('assign_edit', ['project' => $p['id']])) . '">+ 契約を登録</a>');
    echo '<div class="grid2"><div class="card"><h2>案件の内容</h2><table class="kv">'
        . '<tr><th>単価</th><td>' . h(rate_range($p['rate_min'], $p['rate_max'])) . '</td></tr>'
        . '<tr><th>期間</th><td>' . h(d($p['start_date'])) . ' 〜 ' . h(d($p['end_date'])) . '</td></tr>'
        . '<tr><th>人数</th><td>' . (int)$p['headcount'] . '名</td></tr>'
        . '<tr><th>場所</th><td>' . h($p['location']) . '</td></tr>'
        . '<tr><th>エンドユーザー・商流</th><td>' . h($p['end_user']) . '</td></tr>'
        . '<tr><th>営業担当</th><td>' . h(user_name($p['sales_user_id'])) . '</td></tr></table>'
        . '<form method="post" action="' . h($act) . '" class="inline mt">' . csrf_field() . '<input type="hidden" name="action" value="status"><span class="muted small">状態</span><select name="status" data-autosubmit>'
        . options(array_map(function ($x) { return $x[0]; }, project_statuses()), $p['status']) . '</select></form></div>';
    echo '<div class="card"><h2>必要なスキル</h2><div class="memo">' . ($p['skills'] !== '' ? text_html($p['skills']) : '<span class="muted">未登録</span>') . '</div>'
        . ($p['description'] !== '' ? '<h2 class="mt">業務内容</h2><div class="memo">' . text_html($p['description']) . '</div>' : '')
        . ($p['memo'] !== '' ? '<h2 class="mt">メモ</h2><div class="memo">' . text_html($p['memo']) . '</div>' : '') . '</div></div>';

    // 提案
    echo '<div class="card"><h2>提案した人材</h2>';
    if ($props) {
        echo '<table class="list"><thead><tr><th>人材</th><th>状態</th><th class="r">提案単価</th><th>メモ</th><th></th></tr></thead><tbody>';
        foreach ($props as $r) {
            echo '<tr><td><a href="' . h(url('person', ['id' => $r['person_id']])) . '">' . h($r['name']) . '</a><div class="muted small">' . h(person_kinds()[$r['kind']] ?? '') . '</div></td>'
                . '<td><form method="post" action="' . h($act) . '">' . csrf_field() . '<input type="hidden" name="action" value="prop_status"><input type="hidden" name="rid" value="' . (int)$r['id'] . '">'
                . '<select name="status" data-autosubmit>' . options(array_map(function ($x) { return $x[0]; }, proposal_statuses()), $r['status']) . '</select></form></td>'
                . '<td class="r">' . ($r['rate'] ? yen($r['rate']) : '') . '</td><td class="small">' . h($r['memo']) . '</td><td class="nowrap">'
                . ($r['status'] === 'accepted' ? '<a class="btn small primary" href="' . h(url('assign_edit', ['project' => $p['id'], 'person' => $r['person_id']])) . '">契約を登録</a> ' : '')
                . '<form method="post" action="' . h($act) . '" class="inline" data-confirm="この提案の記録を削除しますか?">' . csrf_field() . '<input type="hidden" name="action" value="prop_delete"><input type="hidden" name="rid" value="' . (int)$r['id'] . '"><button class="btn small">削除</button></form></td></tr>';
        }
        echo '</tbody></table>';
    } else { echo '<p class="muted">まだ提案していません。下の「候補の人材」から追加できます。</p>'; }
    echo '</div>';

    // 候補(スキルの一致と稼働状況)
    $words = skill_words($p['skills'] . ' ' . $p['title']);
    $already = array_map('intval', array_column($props, 'person_id'));
    $cands = [];
    foreach (rows('SELECT pe.*, c.name AS company_name FROM people pe LEFT JOIN clients c ON c.id = pe.company_id WHERE pe.is_active = 1') as $pe) {
        if (in_array((int)$pe['id'], $already, true)) { continue; }
        $sk = mb_strtolower(mb_convert_kana($pe['skills'], 'as', 'UTF-8'));
        $hit = [];
        foreach ($words as $w) { if ($w !== '' && mb_strpos($sk, $w) !== false) { $hit[] = $w; } }
        $s = person_status($pe['id']);
        if (!$hit && $s['key'] !== 'waiting') { continue; }
        $score = count($hit) * 10 + ($s['key'] === 'waiting' ? 6 : ($s['key'] === 'ending' ? 4 : 0));
        $cands[] = ['p' => $pe, 'hit' => $hit, 'st' => $s, 'score' => $score];
    }
    usort($cands, function ($a, $b) { return $b['score'] - $a['score']; });
    $cands = array_slice($cands, 0, 15);
    echo '<div class="card"><h2>候補の人材</h2><p class="muted small">必要なスキルの語と人材のスキルの一致数、稼働状況(待機中・終了予定を優先)から候補を表示します。</p>';
    if ($cands) {
        echo '<table class="list"><thead><tr><th>人材</th><th>状況</th><th>一致したスキル</th><th class="r">希望単価</th><th></th></tr></thead><tbody>';
        foreach ($cands as $c) {
            $pe = $c['p'];
            echo '<tr><td><a href="' . h(url('person', ['id' => $pe['id']])) . '">' . h($pe['name']) . '</a><div class="muted small">' . h(person_kinds()[$pe['kind']] ?? '') . ($pe['company_name'] ? ' · ' . h($pe['company_name']) : '') . '</div></td>'
                . '<td>' . tag($c['st']['label'], $c['st']['color']) . ($c['st']['key'] === 'ending' ? '<div class="muted small">' . h(d($c['st']['until'])) . ' まで</div>' : '') . '</td>'
                . '<td class="small">' . ($c['hit'] ? h(implode('、', $c['hit'])) : '<span class="muted">―</span>') . '</td>'
                . '<td class="r nowrap' . ($pe['desired_rate'] && $p['rate_max'] && $pe['desired_rate'] > $p['rate_max'] ? ' warn' : '') . '">' . ($pe['desired_rate'] ? yen($pe['desired_rate']) : '') . '</td>'
                . '<td><form method="post" action="' . h($act) . '" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="propose"><input type="hidden" name="person" value="' . (int)$pe['id'] . '">'
                . '<input type="text" name="rate" placeholder="提案単価" class="short" inputmode="numeric"><button class="btn small">提案に追加</button></form></td></tr>';
        }
        echo '</tbody></table>';
    } else { echo '<p class="muted">条件に合う人材が見つかりません。人材のスキルの登録内容をご確認ください。</p>'; }
    echo '</div>';

    if ($as) {
        echo '<div class="card"><h2>この案件の契約</h2><table class="list"><thead><tr><th>人材</th><th>期間</th><th>売上</th><th>仕入・原価</th></tr></thead><tbody>';
        foreach ($as as $a) { echo '<tr><td><a href="' . h(url('assign', ['id' => $a['id']])) . '">' . h($a['person_name']) . '</a></td><td class="nowrap">' . h(d($a['start_date'])) . ' 〜 ' . h(d($a['end_date'])) . '</td><td class="small">' . h(side_summary($a, 's')) . '</td><td class="small">' . h(side_summary($a, 'b')) . '</td></tr>'; }
        echo '</tbody></table></div>';
    }
    layout_end();
}

function page_project_action()
{
    $p = project_or_404(gi('id'));
    if (!is_post()) { redirect('project', ['id' => $p['id']]); }
    $a = post_raw('action');
    if ($a === 'status' && isset(project_statuses()[post_raw('status')])) {
        q('UPDATE projects SET status = ?, updated_at = ? WHERE id = ?', [post_raw('status'), now(), (int)$p['id']]);
        log_action('案件の状態の変更', $p['title'] . ' → ' . project_statuses()[post_raw('status')][0]);
        flash('状態を「' . project_statuses()[post_raw('status')][0] . '」に変更しました。');
    }
    if ($a === 'propose') {
        $pe = row('SELECT * FROM people WHERE id = ? AND is_active = 1', [(int)post_raw('person')]);
        if ($pe) {
            q('INSERT OR IGNORE INTO proposals(project_id, person_id, status, rate, created_at, updated_at) VALUES(?, ?, ?, ?, ?, ?)', [(int)$p['id'], (int)$pe['id'], 'proposed', num_in('rate', null), now(), now()]);
            if ($p['status'] === 'open') { q("UPDATE projects SET status = 'proposing', updated_at = ? WHERE id = ?", [now(), (int)$p['id']]); }
            log_action('人材の提案', $p['title'] . ' / ' . $pe['name']);
            flash($pe['name'] . ' さんを提案に追加しました。');
        }
    }
    if ($a === 'prop_status' && isset(proposal_statuses()[post_raw('status')])) {
        q('UPDATE proposals SET status = ?, updated_at = ? WHERE id = ? AND project_id = ?', [post_raw('status'), now(), (int)post_raw('rid'), (int)$p['id']]);
        flash('提案の状態を「' . proposal_statuses()[post_raw('status')][0] . '」に変更しました。' . (post_raw('status') === 'accepted' ? '「契約を登録」から契約の条件を登録してください。' : ''));
    }
    if ($a === 'prop_delete') {
        q('DELETE FROM proposals WHERE id = ? AND project_id = ?', [(int)post_raw('rid'), (int)$p['id']]);
        flash('提案の記録を削除しました。');
    }
    redirect('project', ['id' => $p['id']]);
}

function page_project_edit()
{
    $id = gi('id');
    $p = $id ? project_or_404($id) : ['client_id' => gi('client') ?: null, 'title' => '', 'contract_type' => 'ses', 'status' => 'open', 'skills' => '', 'description' => '', 'location' => '', 'rate_min' => null, 'rate_max' => null,
        'headcount' => 1, 'start_date' => null, 'end_date' => null, 'end_user' => '', 'sales_user_id' => my_id(), 'memo' => ''];
    $errs = [];
    if (is_post()) {
        if (post_raw('action') === 'delete' && $id) {
            if ((int)val('SELECT COUNT(*) FROM assignments WHERE project_id = ?', [$id])) { flash('契約があるため削除できません。状態を「終了」にしてください。', 'ng'); redirect('project_edit', ['id' => $id]); }
            q('DELETE FROM projects WHERE id = ?', [$id]);
            log_action('案件の削除', $p['title']);
            flash('案件を削除しました。');
            redirect('projects');
        }
        $p['client_id'] = (int)post_raw('client_id');
        $p['title'] = inl('title', 200); $p['location'] = inl('location', 200); $p['end_user'] = inl('end_user', 200);
        $p['skills'] = inp('skills', 5000); $p['description'] = inp('description', 10000); $p['memo'] = inp('memo', 10000);
        $p['contract_type'] = isset(contract_types()[post_raw('contract_type')]) ? post_raw('contract_type') : 'ses';
        $p['status'] = isset(project_statuses()[post_raw('status')]) ? post_raw('status') : 'open';
        $p['rate_min'] = num_in('rate_min', null); $p['rate_max'] = num_in('rate_max', null);
        $p['headcount'] = max(1, num_in('headcount', 1));
        $p['start_date'] = date_in('start_date') ?: null; $p['end_date'] = date_in('end_date') ?: null;
        $p['sales_user_id'] = (int)post_raw('sales_user_id') ?: null;
        if (!$p['client_id'] || !val('SELECT 1 FROM clients WHERE id = ?', [$p['client_id']])) { $errs[] = '顧客を選択してください。'; }
        if ($p['title'] === '') { $errs[] = '案件名を入力してください。'; }
        if ($p['start_date'] && $p['end_date'] && $p['end_date'] < $p['start_date']) { $errs[] = '終了日は開始日より後にしてください。'; }
        if (!$errs) {
            $f = ['client_id', 'title', 'contract_type', 'status', 'skills', 'description', 'location', 'rate_min', 'rate_max', 'headcount', 'start_date', 'end_date', 'end_user', 'sales_user_id', 'memo'];
            $vals = array_map(function ($k) use ($p) { return $p[$k]; }, $f);
            if ($id) {
                q('UPDATE projects SET ' . implode(' = ?, ', $f) . ' = ?, updated_at = ? WHERE id = ?', array_merge($vals, [now(), $id]));
                log_action('案件の変更', $p['title']);
            } else {
                q('INSERT INTO projects(' . implode(', ', $f) . ', created_at, updated_at) VALUES(' . str_repeat('?, ', count($f)) . '?, ?)', array_merge($vals, [now(), now()]));
                $id = (int)db()->lastInsertId();
                log_action('案件の登録', $p['title']);
            }
            flash('案件「' . $p['title'] . '」を保存しました。');
            redirect('project', ['id' => $id]);
        }
    }
    $title = $id ? '案件の編集' : '案件の登録';
    layout_start($title, 'projects');
    echo page_head(h($title));
    foreach ($errs as $e) { echo '<div class="flash ng">' . h($e) . '</div>'; }
    $customers = clients_map('customer', (int)$p['client_id']);
    if (!$customers) { echo '<div class="flash info">先に<a href="' . h(url('client_edit')) . '">顧客を取引先として登録</a>してください。</div>'; }
    echo '<form method="post" action="' . h(url('project_edit', $id ? ['id' => $id] : [])) . '" class="grid2">' . csrf_field();
    echo '<div class="card"><h2>基本情報</h2>';
    echo '<label class="field"><span>顧客</span><select name="client_id" required>' . options($customers, $p['client_id'], '選択してください') . '</select></label>';
    echo '<label class="field"><span>案件名</span><input type="text" name="title" value="' . h($p['title']) . '" required maxlength="200" placeholder="例:損保会社向け 契約管理システム改修"></label>';
    echo '<div class="row2"><label class="field"><span>契約形態</span><select name="contract_type">' . options(contract_types(), $p['contract_type']) . '</select></label>'
        . '<label class="field"><span>状態</span><select name="status">' . options(array_map(function ($x) { return $x[0]; }, project_statuses()), $p['status']) . '</select></label></div>';
    echo '<div class="row2"><label class="field"><span>単価の下限(月額・円)</span><input type="text" name="rate_min" value="' . h($p['rate_min']) . '" inputmode="numeric"></label>'
        . '<label class="field"><span>単価の上限(月額・円)</span><input type="text" name="rate_max" value="' . h($p['rate_max']) . '" inputmode="numeric"></label></div>';
    echo '<div class="row2"><label class="field"><span>開始日</span><input type="date" name="start_date" value="' . h($p['start_date']) . '"></label>'
        . '<label class="field"><span>終了日(予定)</span><input type="date" name="end_date" value="' . h($p['end_date']) . '"></label></div>';
    echo '<div class="row2"><label class="field"><span>人数</span><input type="number" name="headcount" value="' . (int)$p['headcount'] . '" min="1" max="999" class="short"></label>'
        . '<label class="field"><span>営業担当</span><select name="sales_user_id">' . options(users_map(), $p['sales_user_id'], '未設定') . '</select></label></div>';
    echo '<label class="field"><span>場所(最寄り駅・リモートの可否)</span><input type="text" name="location" value="' . h($p['location']) . '" maxlength="200"></label>';
    echo '<label class="field"><span>エンドユーザー・商流</span><input type="text" name="end_user" value="' . h($p['end_user']) . '" maxlength="200" placeholder="例:エンド → 元請 A 社 → 当社"></label>';
    echo '</div><div class="card"><h2>内容</h2>';
    echo '<label class="field"><span>必要なスキル(候補の人材の検索に使います)</span><textarea name="skills" rows="4" maxlength="5000" placeholder="Java / Spring / PostgreSQL / 詳細設計の経験">' . h($p['skills']) . '</textarea></label>';
    echo '<label class="field"><span>業務内容</span><textarea name="description" rows="6" maxlength="10000">' . h($p['description']) . '</textarea></label>';
    echo '<label class="field"><span>メモ</span><textarea name="memo" rows="4" maxlength="10000">' . h($p['memo']) . '</textarea></label>';
    echo '</div><div class="actions span2"><button type="submit" class="btn primary">保存する</button><a class="btn" href="' . h($id ? url('project', ['id' => $id]) : url('projects')) . '">戻る</a></div></form>';
    if ($id) {
        echo '<form method="post" action="' . h(url('project_edit', ['id' => $id])) . '" class="danger-zone" data-confirm="この案件を削除しますか?(提案の記録も削除されます)">' . csrf_field()
            . '<input type="hidden" name="action" value="delete"><button type="submit" class="btn danger small">この案件を削除</button><span class="muted small">契約がある場合は削除できません。</span></form>';
    }
    layout_end();
}
