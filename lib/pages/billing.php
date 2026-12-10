<?php
// 請求・支払(稼働・精算から請求書・支払通知書を作成し、入金・支払を消し込む)
if (!defined('IPCAS')) { http_response_code(403); exit; }

// 請求(invoice)と支払(payment)で異なる部分
function doc_conf($kind)
{
    return $kind === 'invoice'
        ? ['table' => 'invoices', 'lines' => 'invoice_lines', 'fk' => 'invoice_id', 'party' => 'client_id', 'side' => 's', 'label' => '請求書', 'party_label' => '顧客', 'prefix' => setting('inv_prefix'),
            'months' => 'recv_months', 'day' => 'recv_day', 'paid' => '入金', 'page' => 'invoice']
        : ['table' => 'payments', 'lines' => 'payment_lines', 'fk' => 'payment_id', 'party' => 'supplier_id', 'side' => 'b', 'label' => '支払通知書', 'party_label' => '支払先', 'prefix' => setting('pay_prefix'),
            'months' => 'pay_months', 'day' => 'pay_day', 'paid' => '支払', 'page' => 'payment'];
}

// 未作成の稼働(相手先ごと) [party_id => [件数, 金額]]
function doc_pending($kind, $ym)
{
    $c = doc_conf($kind);
    $out = [];
    $sql = 'SELECT a.' . $c['party'] . ' AS party, COUNT(*) AS n, SUM(w.' . $c['side'] . '_amount + w.' . $c['side'] . '_adj) AS amt
            FROM worklogs w JOIN assignments a ON a.id = w.assignment_id WHERE w.ym = ? AND w.' . $c['fk'] . ' IS NULL AND a.' . $c['party'] . ' IS NOT NULL GROUP BY a.' . $c['party'];
    foreach (rows($sql, [$ym]) as $r) { if ((int)$r['amt'] !== 0) { $out[(int)$r['party']] = [(int)$r['n'], (int)$r['amt']]; } }
    return $out;
}

function doc_next_number($kind, $ym)
{
    $c = doc_conf($kind);
    $head = ($c['prefix'] !== '' ? $c['prefix'] . '-' : '') . str_replace('-', '', $ym) . '-';
    $last = val('SELECT number FROM ' . $c['table'] . ' WHERE number LIKE ? ORDER BY number DESC LIMIT 1', [$head . '%']);
    $n = $last ? (int)substr($last, strlen($head)) + 1 : 1;
    return $head . sprintf('%03d', $n);
}

// 相手先・月の稼働から請求書(支払通知書)を作成する
function doc_create($kind, $ym, $partyId)
{
    $c = doc_conf($kind);
    $party = row('SELECT * FROM clients WHERE id = ?', [(int)$partyId]);
    if (!$party) { return 0; }
    $ws = rows('SELECT w.*, p.name AS person_name, pj.title AS project_title, a.start_date, a.end_date FROM worklogs w JOIN assignments a ON a.id = w.assignment_id JOIN people p ON p.id = a.person_id
                LEFT JOIN projects pj ON pj.id = a.project_id WHERE w.ym = ? AND w.' . $c['fk'] . ' IS NULL AND a.' . $c['party'] . ' = ? ORDER BY p.kana, p.name', [$ym, (int)$partyId]);
    if (!$ws) { return 0; }
    db()->beginTransaction();
    try {
        $sub = 0;
        foreach ($ws as $w) { $sub += (int)$w[$c['side'] . '_amount'] + (int)$w[$c['side'] . '_adj']; }
        $tax = tax_of($sub);
        $number = doc_next_number($kind, $ym);
        $issue = today();
        $due = due_date($ym, $party[$c['months']], $party[$c['day']]);
        q('INSERT INTO ' . $c['table'] . '(number, ' . ($kind === 'invoice' ? 'client_id' : 'supplier_id') . ', ym, issue_date, due_date, subtotal, tax, total, status, note, created_by, created_at, updated_at) VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$number, (int)$partyId, $ym, $issue, $due, $sub, $tax, $sub + $tax, 'draft', '', my_id() ?: null, now(), now()]);
        $docId = (int)db()->lastInsertId();
        $i = 0;
        foreach ($ws as $w) {
            $from = max($w['start_date'], ym_first($ym)); $to = min($w['end_date'], ym_last($ym));
            $title = $w['person_name'] . ' 様 ' . ($w['project_title'] ? $w['project_title'] . ' ' : '') . '作業代金(' . d($from) . '〜' . d($to) . ')';
            $detail = $w[$c['side'] . '_detail'] . ((int)$w[$c['side'] . '_adj'] ? ' / 調整 ' . ((int)$w[$c['side'] . '_adj'] > 0 ? '+' : '▲') . num(abs((int)$w[$c['side'] . '_adj'])) . '円' . ($w['note'] !== '' ? '(' . $w['note'] . ')' : '') : '');
            q('INSERT INTO ' . $c['lines'] . '(' . $c['fk'] . ', worklog_id, sort, title, detail, amount) VALUES(?, ?, ?, ?, ?, ?)',
                [$docId, (int)$w['id'], ++$i, $title, $detail, (int)$w[$c['side'] . '_amount'] + (int)$w[$c['side'] . '_adj']]);
            q('UPDATE worklogs SET ' . $c['fk'] . ' = ? WHERE id = ?', [$docId, (int)$w['id']]);
        }
        db()->commit();
    } catch (Throwable $e) { db()->rollBack(); throw $e; }
    log_action($c['label'] . 'の作成', $number . ' ' . $party['name']);
    return $docId;
}

function doc_recalc($kind, $id)
{
    $c = doc_conf($kind);
    $sub = (int)val('SELECT COALESCE(SUM(amount), 0) FROM ' . $c['lines'] . ' WHERE ' . $c['fk'] . ' = ?', [(int)$id]);
    $tax = tax_of($sub);
    q('UPDATE ' . $c['table'] . ' SET subtotal = ?, tax = ?, total = ?, updated_at = ? WHERE id = ?', [$sub, $tax, $sub + $tax, now(), (int)$id]);
}

function doc_or_404($kind, $id)
{
    $c = doc_conf($kind);
    $d = row('SELECT d.*, c.name AS party_name, c.zip AS party_zip, c.address AS party_address, c.person_in_charge AS party_person, c.invoice_no AS party_invoice_no, c.bank AS party_bank
              FROM ' . $c['table'] . ' d JOIN clients c ON c.id = d.' . ($kind === 'invoice' ? 'client_id' : 'supplier_id') . ' WHERE d.id = ?', [(int)$id]);
    if (!$d) { error_page($c['label'] . 'が見つかりません。', 404); }
    return $d;
}

function page_billing()
{
    $ym = valid_ym(g('ym')) ? g('ym') : add_months_ym(date('Y-m'), -1);
    $tab = g('tab') === 'payment' ? 'payment' : 'invoice';
    $c = doc_conf($tab);
    $t = today();
    $docs = rows('SELECT d.*, c.name AS party_name FROM ' . $c['table'] . ' d JOIN clients c ON c.id = d.' . ($tab === 'invoice' ? 'client_id' : 'supplier_id') . ' WHERE d.ym = ? ORDER BY d.number', [$ym]);
    $open = rows('SELECT d.*, c.name AS party_name FROM ' . $c['table'] . " d JOIN clients c ON c.id = d." . ($tab === 'invoice' ? 'client_id' : 'supplier_id') . " WHERE d.status <> 'paid' AND d.ym <> ? ORDER BY d.due_date LIMIT 200", [$ym]);
    $pending = doc_pending($tab, $ym);
    if (g('csv')) {
        $all = array_merge($docs, $open);
        send_csv($c['label'] . '一覧_' . str_replace('-', '', $ym) . '.csv', ['番号', $c['party_label'], '対象月', '発行日', '期日', '小計', '消費税', '合計', '状態', $c['paid'] . '日', $c['paid'] . '額'],
            array_map(function ($d) use ($tab) { return [$d['number'], $d['party_name'], $d['ym'], $d['issue_date'], $d['due_date'], $d['subtotal'], $d['tax'], $d['total'], doc_statuses($tab)[$d['status']][0], $d['paid_date'], $d['paid_amount']]; }, $all));
    }
    layout_start('請求・支払', 'billing');
    $nav = '<div class="month-nav"><a class="btn" href="' . h(url('billing', ['ym' => add_months_ym($ym, -1), 'tab' => $tab])) . '">‹ 前月</a>'
        . '<form method="get" class="inline"><input type="hidden" name="p" value="billing"><input type="hidden" name="tab" value="' . h($tab) . '"><input type="month" name="ym" value="' . h($ym) . '" data-autosubmit></form>'
        . '<a class="btn" href="' . h(url('billing', ['ym' => add_months_ym($ym, 1), 'tab' => $tab])) . '">翌月 ›</a></div>';
    echo page_head('請求・支払 ' . h(ym_label($ym)), '「稼働・精算」で確定した金額から、顧客ごとの請求書と支払先ごとの支払通知書を作成します。', $nav);
    echo '<nav class="tabs"><a href="' . h(url('billing', ['ym' => $ym])) . '"' . ($tab === 'invoice' ? ' class="on"' : '') . '>請求(売上)</a><a href="' . h(url('billing', ['ym' => $ym, 'tab' => 'payment'])) . '"' . ($tab === 'payment' ? ' class="on"' : '') . '>支払(仕入)</a></nav>';
    $miss = count(work_missing($ym));
    if ($miss) { echo '<div class="flash info">' . h(ym_label($ym)) . 'は稼働が未入力の契約が ' . $miss . ' 件あります。<a href="' . h(url('work', ['ym' => $ym])) . '">稼働・精算で入力</a>してから作成してください。</div>'; }

    if ($pending) {
        echo '<div class="card"><h2>作成待ち</h2><form method="post" action="' . h(url('billing_action', ['kind' => $tab, 'ym' => $ym])) . '">' . csrf_field() . '<input type="hidden" name="action" value="create">';
        echo '<table class="list"><thead><tr><th class="chk"><input type="checkbox" data-checkall checked></th><th>' . h($c['party_label']) . '</th><th class="r">件数</th><th class="r">金額(税抜)</th></tr></thead><tbody>';
        foreach ($pending as $pid => $x) { echo '<tr><td class="chk"><input type="checkbox" name="party[]" value="' . (int)$pid . '" checked></td><td>' . h(client_name($pid)) . '</td><td class="r">' . $x[0] . '件</td><td class="r">' . yen($x[1]) . '</td></tr>'; }
        echo '</tbody></table><div class="actions"><button class="btn primary">選択した' . h($c['party_label']) . 'の' . h($c['label']) . 'を作成</button></div></form></div>';
    }

    echo '<div class="card table-wrap"><h2>' . h(ym_label($ym)) . 'の' . h($c['label']) . '</h2>';
    doc_table($tab, $docs, $t);
    echo '</div>';
    if ($open) {
        echo '<div class="card table-wrap"><h2>' . ($tab === 'invoice' ? '入金待ち(他の月)' : '支払待ち(他の月)') . '</h2>';
        doc_table($tab, $open, $t);
        echo '</div>';
    }
    echo '<div class="actions"><a class="btn" href="' . h(url('billing', ['ym' => $ym, 'tab' => $tab, 'csv' => 1])) . '">↓ CSV(この月と未完了分)</a></div>';
    layout_end();
}

function doc_table($kind, array $docs, $t)
{
    $c = doc_conf($kind);
    if (!$docs) { echo '<p class="muted">まだありません。</p>'; return; }
    echo '<table class="list"><thead><tr><th>番号</th><th>' . h($c['party_label']) . '</th><th>対象月</th><th class="r">合計(税込)</th><th>期日</th><th>状態</th></tr></thead><tbody>';
    $sum = 0;
    foreach ($docs as $d) {
        $sum += (int)$d['total'];
        $late = $d['status'] !== 'paid' && $d['due_date'] < $t;
        echo '<tr><td><a href="' . h(url($c['page'], ['id' => $d['id']])) . '"><b>' . h($d['number']) . '</b></a></td><td>' . h($d['party_name']) . '</td><td class="nowrap">' . h(ym_label($d['ym'])) . '</td>'
            . '<td class="r nowrap">' . yen($d['total']) . '</td><td class="nowrap' . ($late ? ' warn' : '') . '">' . h(d($d['due_date'])) . ($late ? ' 期日超過' : '') . '</td>'
            . '<td>' . status_tag(doc_statuses($kind), $d['status']) . ($d['status'] === 'paid' && (int)$d['paid_amount'] !== (int)$d['total'] ? '<div class="small warn">差額 ' . yen((int)$d['paid_amount'] - (int)$d['total']) . '</div>' : '') . '</td></tr>';
    }
    echo '</tbody><tfoot><tr><th colspan="3">合計 ' . count($docs) . '件</th><th class="r">' . yen($sum) . '</th><th colspan="2"></th></tr></tfoot></table>';
}

function page_invoice() { doc_page('invoice'); }
function page_payment() { doc_page('payment'); }

function doc_page($kind)
{
    $c = doc_conf($kind);
    $d = doc_or_404($kind, gi('id'));
    $lines = rows('SELECT * FROM ' . $c['lines'] . ' WHERE ' . $c['fk'] . ' = ? ORDER BY sort, id', [(int)$d['id']]);
    $act = url('billing_action', ['kind' => $kind, 'id' => $d['id']]);
    $paid = $d['status'] === 'paid';
    layout_start($c['label'] . ' ' . $d['number'], 'billing');
    echo page_head(h($c['label']) . ' ' . h($d['number']) . ' ' . status_tag(doc_statuses($kind), $d['status']), '<a href="' . h(url('client', ['id' => $d[$kind === 'invoice' ? 'client_id' : 'supplier_id']])) . '">' . h($d['party_name']) . '</a> · ' . h(ym_label($d['ym'])) . '分',
        '<a class="btn primary" href="' . h(url('doc_print', ['kind' => $kind, 'id' => $d['id']])) . '" target="_blank" rel="noopener">印刷・PDF</a><a class="btn" href="' . h(url('billing', ['ym' => $d['ym'], 'tab' => $kind])) . '">一覧へ</a>');
    echo '<div class="grid2"><div class="card"><h2>明細</h2><table class="list"><thead><tr><th>品目</th><th class="r">金額</th>' . ($paid ? '' : '<th></th>') . '</tr></thead><tbody>';
    foreach ($lines as $l) {
        echo '<tr><td>' . h($l['title']) . ($l['detail'] !== '' ? '<div class="muted small">' . h($l['detail']) . '</div>' : '') . '</td><td class="r nowrap">' . yen($l['amount']) . '</td>'
            . ($paid ? '' : '<td>' . ($l['worklog_id'] ? '' : '<form method="post" action="' . h($act) . '" data-confirm="この明細を削除しますか?">' . csrf_field() . '<input type="hidden" name="action" value="line_delete"><input type="hidden" name="line" value="' . (int)$l['id'] . '"><button class="btn small">削除</button></form>') . '</td>') . '</tr>';
    }
    echo '</tbody><tfoot><tr><th>小計</th><th class="r">' . yen($d['subtotal']) . '</th>' . ($paid ? '' : '<th></th>') . '</tr><tr><th>消費税(' . h(setting('tax_rate')) . '%)</th><th class="r">' . yen($d['tax']) . '</th>' . ($paid ? '' : '<th></th>') . '</tr>'
        . '<tr class="total"><th>合計</th><th class="r">' . yen($d['total']) . '</th>' . ($paid ? '' : '<th></th>') . '</tr></tfoot></table>';
    if (!$paid) {
        echo '<details class="mt"><summary class="small">明細を追加する(交通費・値引きなど)</summary><form method="post" action="' . h($act) . '" class="mt">' . csrf_field() . '<input type="hidden" name="action" value="line_add">'
            . '<div class="row2"><label class="field"><span>品目</span><input type="text" name="title" maxlength="200" required></label><label class="field"><span>金額(税抜・値引きはマイナス)</span><input type="text" name="amount" inputmode="numeric" required></label></div>'
            . '<button class="btn small">追加する</button></form></details>';
    }
    echo '</div><div class="card"><h2>' . h($c['paid']) . 'の消し込み</h2>';
    if ($paid) {
        echo '<table class="kv"><tr><th>' . h($c['paid']) . '日</th><td>' . h(d($d['paid_date'])) . '</td></tr><tr><th>' . h($c['paid']) . '額</th><td>' . yen($d['paid_amount'])
            . ((int)$d['paid_amount'] !== (int)$d['total'] ? ' <span class="warn">(差額 ' . yen((int)$d['paid_amount'] - (int)$d['total']) . ')</span>' : '') . '</td></tr></table>'
            . '<form method="post" action="' . h($act) . '" class="mt" data-confirm="' . h($c['paid']) . '済みを取り消しますか?">' . csrf_field() . '<input type="hidden" name="action" value="unpaid"><button class="btn small">' . h($c['paid']) . '済みを取り消す</button></form>';
    } else {
        echo '<form method="post" action="' . h($act) . '">' . csrf_field() . '<input type="hidden" name="action" value="paid">'
            . '<div class="row2"><label class="field"><span>' . h($c['paid']) . '日</span><input type="date" name="paid_date" value="' . h(min(today(), $d['due_date'])) . '" required></label>'
            . '<label class="field"><span>' . h($c['paid']) . '額(税込)</span><input type="text" name="paid_amount" value="' . h($d['total']) . '" inputmode="numeric" required></label></div>'
            . '<p class="muted small">振込手数料を差し引かれた場合などは、実際の金額を入力してください。差額を表示します。</p><button class="btn primary">' . h($c['paid']) . '済みにする</button></form>';
    }
    echo '<h2 class="mt">書類の情報</h2><form method="post" action="' . h($act) . '">' . csrf_field() . '<input type="hidden" name="action" value="meta">'
        . '<div class="row2"><label class="field"><span>発行日</span><input type="date" name="issue_date" value="' . h($d['issue_date']) . '" required></label>'
        . '<label class="field"><span>' . ($kind === 'invoice' ? 'お支払期限' : '支払予定日') . '</span><input type="date" name="due_date" value="' . h($d['due_date']) . '" required></label></div>'
        . '<label class="field"><span>備考(書類に記載)</span><textarea name="note" rows="3" maxlength="1000">' . h($d['note']) . '</textarea></label>'
        . ($paid ? '<div class="field"><span>状態</span><div>' . h(doc_statuses($kind)['paid'][0]) . ' <span class="muted small">(変更する場合は、上の「' . h($c['paid']) . '済みを取り消す」を使用してください)</span></div><input type="hidden" name="status" value="paid"></div>'
            : '<label class="field"><span>状態</span><select name="status">' . options(['draft' => '作成中', 'issued' => $kind === 'invoice' ? '発行済み' : '通知済み'], $d['status']) . '</select></label>')
        . '<button class="btn">保存する</button></form>';
    if (!$paid) {
        echo '<form method="post" action="' . h($act) . '" class="danger-zone" data-confirm="この' . h($c['label']) . 'を削除しますか?(稼働の記録は残り、もう一度作成できます)">' . csrf_field()
            . '<input type="hidden" name="action" value="delete"><button class="btn danger small">この' . h($c['label']) . 'を削除</button><span class="muted small">金額を直す場合は、削除して稼働を修正し、作成し直してください。</span></form>';
    }
    echo '</div></div>';
    layout_end();
}

function page_billing_action()
{
    if (!is_post()) { redirect('billing'); }
    $kind = g('kind') === 'payment' ? 'payment' : 'invoice';
    $c = doc_conf($kind);
    $act = post_raw('action');
    if ($act === 'create') {
        $ym = valid_ym(g('ym')) ? g('ym') : '';
        $ids = isset($_POST['party']) && is_array($_POST['party']) ? array_map('intval', $_POST['party']) : [];
        if ($ym === '' || !$ids) { flash('作成する' . $c['party_label'] . 'を選択してください。', 'ng'); redirect('billing', ['ym' => $ym, 'tab' => $kind]); }
        $n = 0;
        foreach ($ids as $pid) { if (doc_create($kind, $ym, $pid)) { $n++; } }
        flash($c['label'] . 'を ' . $n . ' 件作成しました。内容を確認し、「印刷・PDF」から出力してください。');
        redirect('billing', ['ym' => $ym, 'tab' => $kind]);
    }
    $d = doc_or_404($kind, gi('id'));
    $id = (int)$d['id'];
    $back = function () use ($c, $id) { redirect($c['page'], ['id' => $id]); };
    if ($act === 'paid') {
        $pd = date_in('paid_date');
        if ($pd === '') { flash($c['paid'] . '日を入力してください。', 'ng'); $back(); }
        q("UPDATE " . $c['table'] . " SET status = 'paid', paid_date = ?, paid_amount = ?, updated_at = ? WHERE id = ?", [$pd, num_in('paid_amount', (int)$d['total']), now(), $id]);
        log_action($c['paid'] . 'の消し込み', $d['number']);
        flash($c['paid'] . '済みにしました。');
    } elseif ($act === 'unpaid') {
        q("UPDATE " . $c['table'] . " SET status = 'issued', paid_date = NULL, paid_amount = NULL, updated_at = ? WHERE id = ?", [now(), $id]);
        log_action($c['paid'] . 'の取り消し', $d['number']);
        flash($c['paid'] . '済みを取り消しました。');
    } elseif ($act === 'meta') {
        $is = date_in('issue_date'); $du = date_in('due_date');
        // 入金(支払)済みの状態は、ここでは変えない(入金日・入金額が残ったまま明細を変更できてしまうため。取り消しは unpaid で行う)
        $st = $d['status'] === 'paid' ? 'paid' : (in_array(post_raw('status'), ['draft', 'issued'], true) ? post_raw('status') : $d['status']);
        if ($is === '' || $du === '') { flash('発行日と期日を入力してください。', 'ng'); $back(); }
        q('UPDATE ' . $c['table'] . ' SET issue_date = ?, due_date = ?, note = ?, status = ?, updated_at = ? WHERE id = ?', [$is, $du, inp('note', 1000), $st, now(), $id]);
        flash('保存しました。');
    } elseif ($act === 'line_add' && $d['status'] !== 'paid') {
        $title = inl('title', 200); $amt = num_in('amount', 0);
        if ($title === '' || !$amt) { flash('品目と金額を入力してください。', 'ng'); $back(); }
        q('INSERT INTO ' . $c['lines'] . '(' . $c['fk'] . ', worklog_id, sort, title, detail, amount) VALUES(?, NULL, ?, ?, ?, ?)', [$id, 900, $title, '', $amt]);
        doc_recalc($kind, $id);
        flash('明細を追加しました。');
    } elseif ($act === 'line_delete' && $d['status'] !== 'paid') {
        q('DELETE FROM ' . $c['lines'] . ' WHERE id = ? AND ' . $c['fk'] . ' = ? AND worklog_id IS NULL', [(int)post_raw('line'), $id]);
        doc_recalc($kind, $id);
        flash('明細を削除しました。');
    } elseif ($act === 'delete' && $d['status'] !== 'paid') {
        q('UPDATE worklogs SET ' . $c['fk'] . ' = NULL WHERE ' . $c['fk'] . ' = ?', [$id]);
        q('DELETE FROM ' . $c['table'] . ' WHERE id = ?', [$id]);
        log_action($c['label'] . 'の削除', $d['number']);
        flash($c['label'] . ' ' . $d['number'] . ' を削除しました。');
        redirect('billing', ['ym' => $d['ym'], 'tab' => $kind]);
    }
    $back();
}

// 印刷用の書類(ブラウザーの印刷から PDF に保存できる)
function page_doc_print()
{
    $kind = g('kind') === 'payment' ? 'payment' : 'invoice';
    $c = doc_conf($kind);
    $d = doc_or_404($kind, gi('id'));
    $lines = rows('SELECT * FROM ' . $c['lines'] . ' WHERE ' . $c['fk'] . ' = ? ORDER BY sort, id', [(int)$d['id']]);
    $inv = $kind === 'invoice';
    echo '<!DOCTYPE html><html lang="ja"><head><meta charset="UTF-8"><meta name="robots" content="noindex"><title>' . h($c['label'] . '_' . $d['number'] . '_' . $d['party_name']) . '</title>'
        . '<link rel="stylesheet" href="assets/as.css?v=' . APP_VERSION . '"><script src="assets/as.js?v=' . APP_VERSION . '" defer></script></head><body class="print-doc">';
    echo '<div class="print-bar"><button type="button" class="btn primary" data-print>印刷する(PDF に保存する場合は、印刷先で「PDF に保存」を選択)</button></div>';
    echo '<div class="sheet"><h1>' . ($inv ? '請 求 書' : '支 払 通 知 書') . '</h1>';
    echo '<div class="doc-meta"><div>No. ' . h($d['number']) . '</div><div>発行日 ' . h(date('Y年n月j日', strtotime($d['issue_date']))) . '</div></div>';
    echo '<div class="doc-parties"><div class="to"><div class="to-name">' . h($d['party_name']) . ' 御中</div>'
        . ($d['party_person'] !== '' ? '<div>' . h(preg_replace('/\s*(様|殿)$/u', '', $d['party_person'])) . ' 様</div>' : '')
        . ($d['party_address'] !== '' ? '<div class="small">' . ($d['party_zip'] !== '' ? '〒' . h($d['party_zip']) . ' ' : '') . h($d['party_address']) . '</div>' : '')
        . '<p class="lead">' . ($inv ? '下記のとおりご請求申し上げます。' : '下記のとおりお支払いいたします。') . '</p>'
        . '<table class="doc-total"><tr><th>' . ($inv ? 'ご請求金額' : 'お支払金額') . '(税込)</th><td>' . yen($d['total']) . '</td></tr></table>'
        . '<div class="small">' . ($inv ? 'お支払期限' : '支払予定日') . ':' . h(date('Y年n月j日', strtotime($d['due_date']))) . '</div></div>';
    echo '<div class="from">' . (setting('logo') !== '' ? '<img src="' . h(logo_url()) . '" alt="" class="doc-logo">' : '')
        . '<div class="from-name">' . h(setting('company_name')) . '</div>'
        . (setting('company_address') !== '' ? '<div class="small">' . (setting('company_zip') !== '' ? '〒' . h(setting('company_zip')) . ' ' : '') . h(setting('company_address')) . '</div>' : '')
        . (setting('company_tel') !== '' ? '<div class="small">TEL ' . h(setting('company_tel')) . '</div>' : '')
        . ($inv && setting('invoice_no') !== '' ? '<div class="small">登録番号 ' . h(setting('invoice_no')) . '</div>' : '')
        . (!$inv && $d['party_invoice_no'] !== '' ? '<div class="small">貴社登録番号 ' . h($d['party_invoice_no']) . '</div>' : '') . '</div></div>';
    echo '<table class="doc-lines"><thead><tr><th class="no">No.</th><th>品目・内容</th><th class="amt">金額</th></tr></thead><tbody>';
    $i = 0;
    foreach ($lines as $l) { echo '<tr><td class="no">' . (++$i) . '</td><td>' . h($l['title']) . ($l['detail'] !== '' ? '<div class="small">' . h($l['detail']) . '</div>' : '') . '</td><td class="amt">' . yen($l['amount']) . '</td></tr>'; }
    for ($j = $i; $j < 6; $j++) { echo '<tr class="blank"><td class="no"></td><td></td><td class="amt"></td></tr>'; }
    echo '</tbody><tfoot><tr><th colspan="2">小計</th><td class="amt">' . yen($d['subtotal']) . '</td></tr>'
        . '<tr><th colspan="2">消費税(' . h(setting('tax_rate')) . '%対象 ' . yen($d['subtotal']) . ')</th><td class="amt">' . yen($d['tax']) . '</td></tr>'
        . '<tr class="total"><th colspan="2">合計</th><td class="amt">' . yen($d['total']) . '</td></tr></tfoot></table>';
    $bank = $inv ? setting('bank') : $d['party_bank'];
    if ($bank !== '') { echo '<div class="doc-box"><div class="box-title">' . ($inv ? 'お振込先' : 'お振込先(貴社口座)') . '</div>' . nl2br(h($bank), false) . ($inv ? '<div class="small">※ 振込手数料は貴社にてご負担くださいますようお願い申し上げます。</div>' : '') . '</div>'; }
    if ($d['note'] !== '') { echo '<div class="doc-box"><div class="box-title">備考</div>' . nl2br(h($d['note']), false) . '</div>'; }
    echo '</div></body></html>';
}
