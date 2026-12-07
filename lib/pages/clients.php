<?php
// 取引先(顧客・仕入先)
if (!defined('IPCAS')) { http_response_code(403); exit; }

function site_label($months, $day) { return '月末締め・' . ((int)$months === 0 ? '当月' : ((int)$months === 1 ? '翌月' : (int)$months . 'か月後')) . ((int)$day <= 0 ? '末日' : (int)$day . '日'); }

function page_clients()
{
    $kw = trim(g('q'));
    $kind = g('kind');
    $where = ['1 = 1']; $args = [];
    if ($kw !== '') { $where[] = '(name LIKE ? OR kana LIKE ? OR person_in_charge LIKE ?)'; $l = '%' . $kw . '%'; array_push($args, $l, $l, $l); }
    if ($kind === 'customer') { $where[] = 'is_customer = 1'; } elseif ($kind === 'supplier') { $where[] = 'is_supplier = 1'; }
    if (!g('all')) { $where[] = 'is_active = 1'; }
    $t = today();
    $list = rows('SELECT c.*, (SELECT COUNT(*) FROM assignments a WHERE a.client_id = c.id AND a.ended = 0 AND a.start_date <= ? AND a.end_date >= ?) AS active_sell,
                  (SELECT COUNT(*) FROM assignments a WHERE a.supplier_id = c.id AND a.ended = 0 AND a.start_date <= ? AND a.end_date >= ?) AS active_buy
                  FROM clients c WHERE ' . implode(' AND ', $where) . ' ORDER BY kana, name', array_merge([$t, $t, $t, $t], $args));
    layout_start('取引先', 'clients');
    echo page_head('取引先', '顧客(請求先)と仕入先(BP 会社・個人事業主などの支払先)を登録します。', '<a class="btn primary" href="' . h(url('client_edit')) . '">+ 取引先を登録</a>');
    echo '<form method="get" class="filters"><input type="hidden" name="p" value="clients"><input type="search" name="q" value="' . h($kw) . '" placeholder="名前・担当者で検索">'
        . '<select name="kind" data-autosubmit>' . options(['customer' => '顧客', 'supplier' => '仕入先'], $kind, 'すべて') . '</select>'
        . '<label class="check"><input type="checkbox" name="all" value="1"' . (g('all') ? ' checked' : '') . ' data-autosubmit> 取引のない取引先も表示</label><button class="btn">検索</button></form>';
    echo '<div class="card table-wrap"><table class="list"><thead><tr><th>取引先</th><th>区分</th><th>先方の担当者</th><th>入金・支払の条件</th><th class="r">稼働中</th></tr></thead><tbody>';
    foreach ($list as $c) {
        $kinds = ((int)$c['is_customer'] ? tag('顧客', 'navy') : '') . ((int)$c['is_supplier'] ? tag('仕入先', 'green') : '');
        $cond = ((int)$c['is_customer'] ? '入金:' . site_label($c['recv_months'], $c['recv_day']) : '') . ((int)$c['is_customer'] && (int)$c['is_supplier'] ? '<br>' : '') . ((int)$c['is_supplier'] ? '支払:' . site_label($c['pay_months'], $c['pay_day']) : '');
        echo '<tr' . ((int)$c['is_active'] ? '' : ' class="dim"') . '><td><a href="' . h(url('client', ['id' => $c['id']])) . '"><b>' . h($c['name']) . '</b></a>' . ($c['invoice_no'] !== '' ? '<div class="muted small">' . h($c['invoice_no']) . '</div>' : '') . '</td>'
            . '<td class="nowrap">' . $kinds . '</td><td>' . h($c['person_in_charge']) . '</td><td class="small">' . $cond . '</td>'
            . '<td class="r nowrap">' . ((int)$c['active_sell'] ? '請求 ' . (int)$c['active_sell'] . '名' : '') . ((int)$c['active_buy'] ? ' 支払 ' . (int)$c['active_buy'] . '名' : '') . '</td></tr>';
    }
    if (!$list) { echo '<tr><td colspan="5" class="muted">取引先が登録されていません。</td></tr>'; }
    echo '</tbody></table></div>';
    layout_end();
}

function client_or_404($id) { $c = row('SELECT * FROM clients WHERE id = ?', [(int)$id]); if (!$c) { error_page('取引先が見つかりません。', 404); } return $c; }

function page_client()
{
    $c = client_or_404(gi('id'));
    $t = today();
    $sell = rows('SELECT a.*, p.name AS person_name FROM assignments a JOIN people p ON p.id = a.person_id WHERE a.client_id = ? ORDER BY a.end_date DESC LIMIT 100', [(int)$c['id']]);
    $buy = rows('SELECT a.*, p.name AS person_name, c.name AS client_name FROM assignments a JOIN people p ON p.id = a.person_id JOIN clients c ON c.id = a.client_id WHERE a.supplier_id = ? ORDER BY a.end_date DESC LIMIT 100', [(int)$c['id']]);
    $projects = rows('SELECT * FROM projects WHERE client_id = ? ORDER BY id DESC LIMIT 50', [(int)$c['id']]);
    $members = rows('SELECT * FROM people WHERE company_id = ? ORDER BY is_active DESC, kana, name', [(int)$c['id']]);
    $inv = rows('SELECT * FROM invoices WHERE client_id = ? ORDER BY ym DESC, id DESC LIMIT 24', [(int)$c['id']]);
    $pay = rows('SELECT * FROM payments WHERE supplier_id = ? ORDER BY ym DESC, id DESC LIMIT 24', [(int)$c['id']]);
    layout_start($c['name'], 'clients');
    echo page_head(h($c['name']), ((int)$c['is_customer'] ? '顧客' : '') . ((int)$c['is_customer'] && (int)$c['is_supplier'] ? '・' : '') . ((int)$c['is_supplier'] ? '仕入先' : '') . ((int)$c['is_active'] ? '' : '(取引なし)'),
        '<a class="btn" href="' . h(url('client_edit', ['id' => $c['id']])) . '">編集</a>' . ((int)$c['is_customer'] ? '<a class="btn primary" href="' . h(url('project_edit', ['client' => $c['id']])) . '">+ 案件を登録</a>' : ''));
    echo '<div class="grid2"><div class="card"><h2>基本情報</h2><table class="kv">'
        . '<tr><th>先方の担当者</th><td>' . h($c['person_in_charge']) . '</td></tr>'
        . '<tr><th>メール・電話</th><td>' . h($c['email']) . ($c['email'] !== '' && $c['tel'] !== '' ? ' / ' : '') . h($c['tel']) . '</td></tr>'
        . '<tr><th>住所</th><td>' . ($c['zip'] !== '' ? '〒' . h($c['zip']) . ' ' : '') . h($c['address']) . '</td></tr>'
        . '<tr><th>登録番号</th><td>' . h($c['invoice_no']) . '</td></tr>'
        . ((int)$c['is_customer'] ? '<tr><th>入金の条件</th><td>' . h(site_label($c['recv_months'], $c['recv_day'])) . '</td></tr>' : '')
        . ((int)$c['is_supplier'] ? '<tr><th>支払の条件</th><td>' . h(site_label($c['pay_months'], $c['pay_day'])) . '</td></tr><tr><th>振込先</th><td>' . text_html($c['bank']) . '</td></tr>' : '')
        . '</table>' . ($c['memo'] !== '' ? '<div class="memo">' . text_html($c['memo']) . '</div>' : '') . '</div>';
    echo '<div class="card"><h2>請求・支払</h2>';
    if ($inv) { echo '<table class="list compact"><thead><tr><th>請求書</th><th>対象月</th><th class="r">金額</th><th>状態</th></tr></thead><tbody>'; foreach ($inv as $i) { echo '<tr><td><a href="' . h(url('invoice', ['id' => $i['id']])) . '">' . h($i['number']) . '</a></td><td>' . h(ym_label($i['ym'])) . '</td><td class="r">' . yen($i['total']) . '</td><td>' . status_tag(doc_statuses('invoice'), $i['status']) . '</td></tr>'; } echo '</tbody></table>'; }
    if ($pay) { echo '<table class="list compact"><thead><tr><th>支払通知書</th><th>対象月</th><th class="r">金額</th><th>状態</th></tr></thead><tbody>'; foreach ($pay as $i) { echo '<tr><td><a href="' . h(url('payment', ['id' => $i['id']])) . '">' . h($i['number']) . '</a></td><td>' . h(ym_label($i['ym'])) . '</td><td class="r">' . yen($i['total']) . '</td><td>' . status_tag(doc_statuses('payment'), $i['status']) . '</td></tr>'; } echo '</tbody></table>'; }
    if (!$inv && !$pay) { echo '<p class="muted">まだありません。</p>'; }
    echo '</div></div>';
    if ($projects) {
        echo '<div class="card"><h2>案件</h2><table class="list"><thead><tr><th>案件</th><th>状態</th><th>期間</th></tr></thead><tbody>';
        foreach ($projects as $p) { echo '<tr><td><a href="' . h(url('project', ['id' => $p['id']])) . '">' . h($p['title']) . '</a></td><td>' . status_tag(project_statuses(), $p['status']) . '</td><td class="nowrap">' . h(d($p['start_date'])) . ' 〜 ' . h(d($p['end_date'])) . '</td></tr>'; }
        echo '</tbody></table></div>';
    }
    foreach ([['この取引先に請求する契約', $sell, false], ['この取引先に支払う契約', $buy, true]] as $blk) {
        if (!$blk[1]) { continue; }
        echo '<div class="card"><h2>' . h($blk[0]) . '</h2><table class="list"><thead><tr><th>人材</th>' . ($blk[2] ? '<th>請求先</th>' : '') . '<th>期間</th><th>条件</th></tr></thead><tbody>';
        foreach ($blk[1] as $a) {
            $live = !(int)$a['ended'] && $a['start_date'] <= $t && $a['end_date'] >= $t;
            echo '<tr' . ($live || $a['start_date'] > $t ? '' : ' class="dim"') . '><td><a href="' . h(url('assign', ['id' => $a['id']])) . '">' . h($a['person_name']) . '</a></td>' . ($blk[2] ? '<td>' . h($a['client_name']) . '</td>' : '')
                . '<td class="nowrap">' . h(d($a['start_date'])) . ' 〜 ' . h(d($a['end_date'])) . '</td><td class="small">' . h(side_summary($a, $blk[2] ? 'b' : 's')) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    if ($members) {
        echo '<div class="card"><h2>所属する人材</h2><ul class="chips">';
        foreach ($members as $m) { echo '<li><a href="' . h(url('person', ['id' => $m['id']])) . '"' . ((int)$m['is_active'] ? '' : ' class="dim"') . '>' . h($m['name']) . '</a></li>'; }
        echo '</ul></div>';
    }
    layout_end();
}

function page_client_edit()
{
    $id = gi('id');
    $c = $id ? client_or_404($id) : ['name' => '', 'kana' => '', 'is_customer' => g('supplier') ? 0 : 1, 'is_supplier' => g('supplier') ? 1 : 0, 'person_in_charge' => '', 'email' => '', 'tel' => '', 'zip' => '', 'address' => '',
        'invoice_no' => '', 'recv_months' => 1, 'recv_day' => 0, 'pay_months' => 1, 'pay_day' => 0, 'bank' => '', 'memo' => '', 'is_active' => 1];
    $errs = [];
    if (is_post()) {
        if (post_raw('action') === 'delete' && $id) {
            $used = (int)val('SELECT COUNT(*) FROM projects WHERE client_id = ?', [$id]) + (int)val('SELECT COUNT(*) FROM assignments WHERE client_id = ? OR supplier_id = ?', [$id, $id])
                + (int)val('SELECT COUNT(*) FROM people WHERE company_id = ?', [$id]) + (int)val('SELECT COUNT(*) FROM invoices WHERE client_id = ?', [$id]) + (int)val('SELECT COUNT(*) FROM payments WHERE supplier_id = ?', [$id]);
            if ($used) { flash('案件・契約・人材・請求などで使われているため削除できません。取引がなくなった場合は「取引なし」にしてください。', 'ng'); redirect('client_edit', ['id' => $id]); }
            q('DELETE FROM clients WHERE id = ?', [$id]);
            log_action('取引先の削除', $c['name']);
            flash('取引先を削除しました。');
            redirect('clients');
        }
        foreach (['name' => 100, 'kana' => 100, 'person_in_charge' => 100, 'email' => 200, 'tel' => 30, 'zip' => 10, 'address' => 200, 'invoice_no' => 20] as $k => $max) { $c[$k] = inl($k, $max); }
        $c['bank'] = inp('bank', 500); $c['memo'] = inp('memo', 5000);
        $c['is_customer'] = isset($_POST['is_customer']) ? 1 : 0; $c['is_supplier'] = isset($_POST['is_supplier']) ? 1 : 0;
        $c['is_active'] = isset($_POST['is_active']) ? 1 : 0;
        foreach (['recv_months', 'pay_months'] as $k) { $c[$k] = max(0, min(6, num_in($k, 1))); }
        foreach (['recv_day', 'pay_day'] as $k) { $c[$k] = max(0, min(31, num_in($k, 0))); }
        if ($c['name'] === '') { $errs[] = '取引先の名前を入力してください。'; }
        if (!$c['is_customer'] && !$c['is_supplier']) { $errs[] = '「顧客」「仕入先」の少なくとも一方を選択してください。'; }
        if ($c['invoice_no'] !== '' && !preg_match('/^T\d{13}$/', $c['invoice_no'])) { $errs[] = '登録番号は「T」と13桁の数字で入力してください。'; }
        if (!$errs) {
            $f = ['name', 'kana', 'is_customer', 'is_supplier', 'person_in_charge', 'email', 'tel', 'zip', 'address', 'invoice_no', 'recv_months', 'recv_day', 'pay_months', 'pay_day', 'bank', 'memo', 'is_active'];
            $vals = array_map(function ($k) use ($c) { return $c[$k]; }, $f);
            if ($id) {
                q('UPDATE clients SET ' . implode(' = ?, ', $f) . ' = ?, updated_at = ? WHERE id = ?', array_merge($vals, [now(), $id]));
                log_action('取引先の変更', $c['name']);
            } else {
                q('INSERT INTO clients(' . implode(', ', $f) . ', created_at, updated_at) VALUES(' . str_repeat('?, ', count($f)) . '?, ?)', array_merge($vals, [now(), now()]));
                $id = (int)db()->lastInsertId();
                log_action('取引先の登録', $c['name']);
            }
            flash('取引先「' . $c['name'] . '」を保存しました。');
            redirect('client', ['id' => $id]);
        }
    }
    $title = $id ? '取引先の編集' : '取引先の登録';
    layout_start($title, 'clients');
    echo page_head(h($title));
    foreach ($errs as $e) { echo '<div class="flash ng">' . h($e) . '</div>'; }
    $months = [0 => '当月', 1 => '翌月', 2 => '翌々月', 3 => '3か月後', 4 => '4か月後'];
    $days = [0 => '末日']; for ($i = 1; $i <= 30; $i++) { $days[$i] = $i . '日'; }
    echo '<form method="post" action="' . h(url('client_edit', $id ? ['id' => $id] : [])) . '" class="grid2">' . csrf_field();
    echo '<div class="card"><h2>基本情報</h2>';
    echo '<label class="field"><span>取引先の名前(正式名称)</span><input type="text" name="name" value="' . h($c['name']) . '" required maxlength="100" placeholder="株式会社〇〇"></label>';
    echo '<label class="field"><span>よみがな(並び順に使用)</span><input type="text" name="kana" value="' . h($c['kana']) . '" maxlength="100"></label>';
    echo '<div class="field"><span>区分</span><label class="check"><input type="checkbox" name="is_customer" value="1"' . ((int)$c['is_customer'] ? ' checked' : '') . '> 顧客(請求先)</label>'
        . '<label class="check"><input type="checkbox" name="is_supplier" value="1"' . ((int)$c['is_supplier'] ? ' checked' : '') . '> 仕入先(BP 会社・個人事業主などの支払先)</label></div>';
    echo '<label class="field"><span>先方の担当者</span><input type="text" name="person_in_charge" value="' . h($c['person_in_charge']) . '" maxlength="100"></label>';
    echo '<div class="row2"><label class="field"><span>メール</span><input type="text" name="email" value="' . h($c['email']) . '" maxlength="200"></label>'
        . '<label class="field"><span>電話番号</span><input type="text" name="tel" value="' . h($c['tel']) . '" maxlength="30"></label></div>';
    echo '<div class="row2"><label class="field"><span>郵便番号</span><input type="text" name="zip" value="' . h($c['zip']) . '" maxlength="10"></label>'
        . '<label class="field"><span>登録番号(適格請求書)</span><input type="text" name="invoice_no" value="' . h($c['invoice_no']) . '" maxlength="14" placeholder="T1234567890123"></label></div>';
    echo '<label class="field"><span>住所</span><input type="text" name="address" value="' . h($c['address']) . '" maxlength="200"></label>';
    echo '</div><div class="card"><h2>入金・支払の条件(月末締め)</h2>';
    echo '<div class="field"><span>入金(顧客から)</span><div class="inline"><select name="recv_months">' . options($months, $c['recv_months']) . '</select><select name="recv_day">' . options($days, $c['recv_day']) . '</select></div></div>';
    echo '<div class="field"><span>支払(仕入先へ)</span><div class="inline"><select name="pay_months">' . options($months, $c['pay_months']) . '</select><select name="pay_day">' . options($days, $c['pay_day']) . '</select></div></div>';
    echo '<label class="field"><span>振込先(仕入先の口座。支払通知書に記載)</span><textarea name="bank" rows="2" maxlength="500">' . h($c['bank']) . '</textarea></label>';
    echo '<label class="field"><span>メモ</span><textarea name="memo" rows="4" maxlength="5000">' . h($c['memo']) . '</textarea></label>';
    echo '<label class="check"><input type="checkbox" name="is_active" value="1"' . ((int)$c['is_active'] ? ' checked' : '') . '> 取引中(外すと選択肢に表示しません)</label>';
    echo '</div><div class="actions span2"><button type="submit" class="btn primary">保存する</button><a class="btn" href="' . h($id ? url('client', ['id' => $id]) : url('clients')) . '">戻る</a></div></form>';
    if ($id) {
        echo '<form method="post" action="' . h(url('client_edit', ['id' => $id])) . '" class="danger-zone" data-confirm="この取引先を削除しますか?">' . csrf_field()
            . '<input type="hidden" name="action" value="delete"><button type="submit" class="btn danger small">この取引先を削除</button><span class="muted small">案件・契約などで使われている場合は削除できません。</span></form>';
    }
    layout_end();
}
