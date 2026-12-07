<?php
// 集計(月別・顧客別・営業担当別・人材別の売上・仕入・粗利)
if (!defined('IPCAS')) { http_response_code(403); exit; }

function page_reports()
{
    $view = g('view', 'month');
    if (!in_array($view, ['month', 'client', 'sales', 'person', 'supplier'], true)) { $view = 'month'; }
    $to = valid_ym(g('to')) ? g('to') : date('Y-m');
    $from = valid_ym(g('from')) ? g('from') : add_months_ym($to, -11);
    if ($from > $to) { list($from, $to) = [$to, $from]; }

    $base = 'FROM worklogs w JOIN assignments a ON a.id = w.assignment_id JOIN people p ON p.id = a.person_id JOIN clients c ON c.id = a.client_id LEFT JOIN clients s ON s.id = a.supplier_id WHERE w.ym >= ? AND w.ym <= ?';
    $sel = 'SUM(w.s_amount + w.s_adj) AS sales, SUM(w.b_amount + w.b_adj) AS cost, COUNT(*) AS n, SUM(COALESCE(w.hours, 0)) AS hours';
    $defs = [
        'month' => ['月', 'w.ym', 'w.ym'],
        'client' => ['顧客', 'c.name', 'c.id'],
        'sales' => ['営業担当', 'a.sales_user_id', 'a.sales_user_id'],
        'person' => ['人材', 'p.name', 'p.id'],
        'supplier' => ['支払先', "COALESCE(s.name, '自社社員')", 'a.supplier_id'],
    ];
    $def = $defs[$view];
    $list = rows('SELECT ' . $def[1] . ' AS k, ' . $sel . ' ' . $base . ' GROUP BY ' . $def[2] . ' ORDER BY ' . ($view === 'month' ? 'w.ym' : 'sales DESC'), [$from, $to]);
    foreach ($list as $i => $r) { if ($view === 'sales') { $list[$i]['k'] = $r['k'] ? user_name($r['k']) : '未設定'; } if ($view === 'month') { $list[$i]['k'] = ym_label($r['k']); } }

    if (g('csv')) {
        send_csv('集計_' . $def[0] . '別_' . str_replace('-', '', $from) . '-' . str_replace('-', '', $to) . '.csv', [$def[0], '売上', '仕入・原価', '粗利', '粗利率', '件数(人月)', '稼働時間'],
            array_map(function ($r) { return [$r['k'], (int)$r['sales'], (int)$r['cost'], (int)$r['sales'] - (int)$r['cost'], pct((int)$r['sales'] - (int)$r['cost'], (int)$r['sales']), (int)$r['n'], hrs($r['hours'])]; }, $list));
    }
    $tot = ['sales' => 0, 'cost' => 0, 'n' => 0, 'hours' => 0];
    $max = 1;
    foreach ($list as $r) { foreach ($tot as $k => $v) { $tot[$k] += $r[$k]; } $max = max($max, (int)$r['sales']); }

    layout_start('集計', 'reports');
    echo page_head('集計', '「稼働・精算」で入力した月の金額を集計します(未入力の月は含みません)。');
    echo '<nav class="tabs">';
    foreach ($defs as $k => $d) { echo '<a href="' . h(url('reports', ['view' => $k, 'from' => $from, 'to' => $to])) . '"' . ($view === $k ? ' class="on"' : '') . '>' . h($d[0]) . '別</a>'; }
    echo '</nav>';
    echo '<form method="get" class="filters"><input type="hidden" name="p" value="reports"><input type="hidden" name="view" value="' . h($view) . '">'
        . '<input type="month" name="from" value="' . h($from) . '"> 〜 <input type="month" name="to" value="' . h($to) . '"><button class="btn">表示</button>'
        . '<a class="btn" href="' . h(url('reports', ['view' => $view, 'from' => $from, 'to' => $to, 'csv' => 1])) . '">↓ CSV</a></form>';
    echo '<div class="kpis"><div class="kpi"><span>売上</span><b>' . yen($tot['sales']) . '</b></div><div class="kpi"><span>仕入・原価</span><b>' . yen($tot['cost']) . '</b></div>'
        . '<div class="kpi"><span>粗利</span><b>' . yen($tot['sales'] - $tot['cost']) . '</b><small>' . pct($tot['sales'] - $tot['cost'], $tot['sales']) . '</small></div><div class="kpi"><span>人月</span><b>' . num($tot['n']) . '</b></div></div>';
    echo '<div class="card table-wrap"><table class="list report"><thead><tr><th>' . h($def[0]) . '</th><th class="r">売上</th><th class="r">仕入・原価</th><th class="r">粗利</th><th class="r">粗利率</th><th class="r">人月</th><th class="bar-col"></th></tr></thead><tbody>';
    foreach ($list as $r) {
        $m = (int)$r['sales'] - (int)$r['cost'];
        $w = (int)round(max(0, (int)$r['sales']) * 100 / $max);
        $mw = (int)round(max(0, $m) * 100 / $max);
        echo '<tr><td>' . h($r['k']) . '</td><td class="r">' . yen($r['sales']) . '</td><td class="r">' . yen($r['cost']) . '</td><td class="r"><b>' . yen($m) . '</b></td><td class="r">' . pct($m, (int)$r['sales']) . '</td><td class="r">' . (int)$r['n'] . '</td>'
            . '<td class="bar-col"><span class="bar w' . $w . '"><span class="bar-in w' . ($w ? (int)round($mw * 100 / $w) : 0) . '"></span></span></td></tr>';
    }
    if (!$list) { echo '<tr><td colspan="7" class="muted">この期間の稼働の記録はありません。</td></tr>'; }
    echo '</tbody><tfoot><tr><th>合計</th><th class="r">' . yen($tot['sales']) . '</th><th class="r">' . yen($tot['cost']) . '</th><th class="r">' . yen($tot['sales'] - $tot['cost']) . '</th><th class="r">' . pct($tot['sales'] - $tot['cost'], $tot['sales']) . '</th><th class="r">' . (int)$tot['n'] . '</th><th></th></tr></tfoot></table></div>';
    echo '<p class="muted small">グラフの濃い部分は粗利、薄い部分は売上を表します。人月は、稼働の記録がある契約の件数(人数 × 月数)です。</p>';
    layout_end();
}
