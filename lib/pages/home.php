<?php
// ホーム(今月の見込み・要対応)
if (!defined('IPCAS')) { http_response_code(403); exit; }
require_once __DIR__ . '/people.php';

// 月の見込み(稼働の記録があればその金額、無ければ契約の基本単価)
function month_forecast($ym)
{
    $s = $b = 0; $n = 0;
    $logs = [];
    foreach (rows('SELECT * FROM worklogs WHERE ym = ?', [$ym]) as $w) { $logs[(int)$w['assignment_id']] = $w; }
    foreach (month_assignments($ym) as $a) {
        $n++;
        if (isset($logs[(int)$a['id']])) { $w = $logs[(int)$a['id']]; $s += (int)$w['s_amount'] + (int)$w['s_adj']; $b += (int)$w['b_amount'] + (int)$w['b_adj']; continue; }
        foreach (['s', 'b'] as $x) {
            $amt = $a[$x . '_type'] === 'hourly' ? (int)$a[$x . '_rate'] * 160 : (int)$a[$x . '_rate'];
            if ($x === 's') { $s += $amt; } else { $b += $amt; }
        }
    }
    return ['s' => $s, 'b' => $b, 'n' => $n];
}

function page_home()
{
    $t = today(); $ym = date('Y-m'); $prev = add_months_ym($ym, -1);
    $f = month_forecast($ym);
    $alertTo = add_days($t, (int)setting('alert_days'));
    $ending = rows("SELECT a.*, p.name AS person_name, c.name AS client_name FROM assignments a JOIN people p ON p.id = a.person_id JOIN clients c ON c.id = a.client_id
                    WHERE a.ended = 0 AND a.end_date >= ? AND a.end_date <= ? AND a.renewal = 'undecided' AND NOT EXISTS(SELECT 1 FROM assignments n WHERE n.prev_id = a.id) ORDER BY a.end_date", [$t, $alertTo]);
    $conflict = rows("SELECT a.*, p.name AS person_name, c.name AS client_name FROM assignments a JOIN people p ON p.id = a.person_id JOIN clients c ON c.id = a.client_id
                      WHERE a.contract_type = 'dispatch' AND a.ended = 0 AND a.end_date >= ? AND a.conflict_date IS NOT NULL AND a.conflict_date <= ? ORDER BY a.conflict_date", [$t, add_days($t, (int)setting('conflict_days'))]);
    $missing = work_missing($prev);
    $overdue = rows("SELECT i.*, c.name AS party_name FROM invoices i JOIN clients c ON c.id = i.client_id WHERE i.status = 'issued' AND i.due_date < ? ORDER BY i.due_date", [$t]);
    $payDue = rows("SELECT d.*, c.name AS party_name FROM payments d JOIN clients c ON c.id = d.supplier_id WHERE d.status IN ('draft','issued') AND d.due_date <= ? ORDER BY d.due_date", [add_days($t, 7)]);
    $unbilled = count(doc_pending_simple($prev));
    $waiting = [];
    foreach (rows('SELECT * FROM people WHERE is_active = 1 ORDER BY kana, name') as $p) { $s = person_status($p['id']); if ($s['key'] === 'waiting' || $s['key'] === 'ending') { $p['st'] = $s; $waiting[] = $p; } }
    $openProjects = rows("SELECT p.*, c.name AS client_name FROM projects p JOIN clients c ON c.id = p.client_id WHERE p.status IN ('open','proposing') ORDER BY p.start_date, p.id DESC LIMIT 8");
    $working = (int)val('SELECT COUNT(DISTINCT person_id) FROM assignments WHERE ended = 0 AND start_date <= ? AND end_date >= ?', [$t, $t]);

    layout_start('ホーム', 'home');
    if (!(int)val('SELECT COUNT(*) FROM clients')) {
        echo '<div class="card welcome"><h2>はじめに</h2><ol><li>' . (is_admin() ? '<a href="' . h(url('settings')) . '">管理 › 設定</a>で、自社の情報(会社名・登録番号・振込先)を登録します。' : '管理者が自社の情報を設定します。') . '</li>'
            . '<li><a href="' . h(url('client_edit')) . '">取引先</a>に、顧客と仕入先(BP 会社・個人事業主)を登録します。</li>'
            . '<li><a href="' . h(url('person_edit')) . '">人材</a>を登録し、<a href="' . h(url('project_edit')) . '">案件</a>を登録します。</li>'
            . '<li>人材と案件を結ぶ<a href="' . h(url('assign_edit')) . '">契約</a>を登録します(売上・仕入の単価と精算幅)。</li>'
            . '<li>毎月、<a href="' . h(url('work')) . '">稼働・精算</a>で稼働時間を入力し、<a href="' . h(url('billing')) . '">請求・支払</a>で請求書と支払通知書を作成します。</li></ol></div>';
    }
    echo page_head('ホーム', h(date('Y年n月j日')) . '(' . wday($t) . ')');
    echo '<div class="kpis"><div class="kpi"><span>' . h(ym_label($ym)) . 'の売上見込み</span><b>' . yen($f['s']) . '</b><small>契約 ' . $f['n'] . '件</small></div>'
        . '<div class="kpi"><span>粗利見込み</span><b>' . yen($f['s'] - $f['b']) . '</b><small>粗利率 ' . pct($f['s'] - $f['b'], $f['s']) . '</small></div>'
        . '<div class="kpi"><span>稼働中の人材</span><b>' . $working . '名</b></div>'
        . '<div class="kpi' . ($waiting ? ' alert' : '') . '"><span>待機中・終了予定</span><b>' . count($waiting) . '名</b></div></div>';

    echo '<div class="grid2"><div class="card"><h2>要対応</h2><ul class="todo-list">';
    $any = false;
    if ($missing) { $any = true; echo '<li class="warn"><a href="' . h(url('work', ['ym' => $prev])) . '">' . h(ym_label($prev)) . 'の稼働が未入力:' . count($missing) . '件</a></li>'; }
    if ($unbilled) { $any = true; echo '<li><a href="' . h(url('billing', ['ym' => $prev])) . '">' . h(ym_label($prev)) . 'の請求書が未作成:' . $unbilled . '社</a></li>'; }
    foreach ($overdue as $i) { $any = true; echo '<li class="warn"><a href="' . h(url('invoice', ['id' => $i['id']])) . '">入金期日の超過:' . h($i['party_name']) . ' ' . yen($i['total']) . '(期日 ' . h(d($i['due_date'])) . ')</a></li>'; }
    foreach ($payDue as $i) { $any = true; echo '<li><a href="' . h(url('payment', ['id' => $i['id']])) . '">支払予定:' . h($i['party_name']) . ' ' . yen($i['total']) . '(' . h(d($i['due_date'])) . ')</a></li>'; }
    foreach ($ending as $a) { $any = true; echo '<li><a href="' . h(url('assign', ['id' => $a['id']])) . '">更新の確認:' . h($a['person_name']) . '(' . h($a['client_name']) . ')' . h(d($a['end_date'])) . ' 終了 · 残り ' . days_until($a['end_date']) . '日</a></li>'; }
    foreach ($conflict as $a) { $any = true; echo '<li class="warn"><a href="' . h(url('assign', ['id' => $a['id']])) . '">派遣の抵触日が近い:' . h($a['person_name']) . '(' . h($a['client_name']) . ')' . h(d($a['conflict_date'])) . '</a></li>'; }
    if (!$any) { echo '<li class="muted">対応が必要な事項はありません。</li>'; }
    echo '</ul></div>';
    echo '<div class="card"><h2>待機中・終了予定の人材</h2>';
    if ($waiting) {
        echo '<table class="list compact"><tbody>';
        foreach (array_slice($waiting, 0, 10) as $p) { echo '<tr><td><a href="' . h(url('person', ['id' => $p['id']])) . '">' . h($p['name']) . '</a></td><td>' . tag($p['st']['label'], $p['st']['color']) . '</td><td class="small">' . ($p['st']['key'] === 'ending' ? h(d($p['st']['until'])) . ' まで' : ($p['available_from'] ? '稼働可能 ' . h(d($p['available_from'])) : '')) . '</td><td class="small skills">' . h(mb_strimwidth($p['skills'], 0, 40, '…')) . '</td></tr>'; }
        echo '</tbody></table>' . (count($waiting) > 10 ? '<p class="small"><a href="' . h(url('people', ['st' => 'waiting'])) . '">すべて表示</a></p>' : '');
    } else { echo '<p class="muted">待機中の人材はいません。</p>'; }
    echo '<h2 class="mt">募集中・提案中の案件</h2>';
    if ($openProjects) {
        echo '<table class="list compact"><tbody>';
        foreach ($openProjects as $p) { echo '<tr><td><a href="' . h(url('project', ['id' => $p['id']])) . '">' . h($p['title']) . '</a><div class="muted small">' . h($p['client_name']) . '</div></td><td>' . status_tag(project_statuses(), $p['status']) . '</td><td class="small nowrap">' . h(d($p['start_date'])) . '</td></tr>'; }
        echo '</tbody></table>';
    } else { echo '<p class="muted">ありません。</p>'; }
    echo '</div></div>';
    layout_end();
}

// 請求書が未作成の顧客
function doc_pending_simple($ym)
{
    return rows('SELECT a.client_id FROM worklogs w JOIN assignments a ON a.id = w.assignment_id WHERE w.ym = ? AND w.invoice_id IS NULL GROUP BY a.client_id HAVING SUM(w.s_amount + w.s_adj) <> 0', [$ym]);
}
