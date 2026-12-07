<?php
// 管理(管理者のみ):ユーザー・設定・操作の記録
if (!defined('IPCAS')) { http_response_code(403); exit; }

function admin_tabs($on)
{
    $t = ['users' => 'ユーザー', 'settings' => '設定', 'logs' => '操作の記録', 'update' => '更新'];
    $h = '<nav class="tabs">';
    foreach ($t as $p => $l) { $h .= '<a href="' . h(url($p)) . '"' . ($on === $p ? ' class="on"' : '') . '>' . h($l) . '</a>'; }
    return $h . '</nav>';
}

function page_users()
{
    require_admin();
    $list = rows('SELECT * FROM users ORDER BY is_active DESC, sort, id');
    layout_start('ユーザー管理', 'admin');
    echo page_head('管理', '', '<a class="btn primary" href="' . h(url('user')) . '">+ ユーザーを登録</a>') . admin_tabs('users');
    echo '<div class="card table-wrap"><table class="list">';
    echo '<thead><tr><th>名前</th><th>ログインID</th><th>権限</th><th>状態</th><th>最終ログイン</th><th></th></tr></thead><tbody>';
    foreach ($list as $u) {
        echo '<tr' . ((int)$u['is_active'] ? '' : ' class="dim"') . '><td>' . h($u['name']) . '</td><td>' . h($u['login_id']) . '</td>'
            . '<td>' . ((int)$u['is_admin'] ? tag('管理者', 'navy') : '一般') . '</td>'
            . '<td>' . ((int)$u['is_active'] ? '有効' : tag('無効')) . '</td>'
            . '<td class="nowrap">' . ($u['last_login_at'] ? h(dt($u['last_login_at'])) : '<span class="muted">なし</span>') . '</td>'
            . '<td><a class="btn small" href="' . h(url('user', ['id' => $u['id']])) . '">編集</a></td></tr>';
    }
    echo '</tbody></table></div>';
    echo '<p class="muted small">ユーザーは、営業担当として案件・人材・契約に割り当てられます。退職などで使わなくなったユーザーは「無効」にしてください(登録した内容は残ります)。</p>';
    layout_end();
}

function page_user()
{
    require_admin();
    $id = gi('id');
    $u = $id ? row('SELECT * FROM users WHERE id = ?', [$id]) : null;
    if ($id && !$u) { error_page('ユーザーが見つかりません。', 404); }
    $v = $u ? $u : ['login_id' => '', 'name' => '', 'is_admin' => 0, 'is_active' => 1, 'sort' => 0];
    $errs = [];
    if (is_post()) {
        $v['login_id'] = inl('login_id', 50);
        $v['name'] = inl('name', 50);
        $v['is_admin'] = isset($_POST['is_admin']) ? 1 : 0;
        $v['is_active'] = isset($_POST['is_active']) ? 1 : 0;
        $v['sort'] = num_in('sort', 0);
        $pw = post_raw('password');
        if (!login_id_ok($v['login_id'])) { $errs[] = 'ログインIDは、半角英数字と「. _ @ -」で3〜50文字にしてください。'; }
        elseif (val('SELECT 1 FROM users WHERE login_id = ? AND id <> ?', [$v['login_id'], $id])) { $errs[] = 'このログインIDは既に使用されています。'; }
        if ($v['name'] === '') { $errs[] = '名前を入力してください。'; }
        if ((!$u || $pw !== '') && !password_ok($pw)) { $errs[] = 'パスワードは8文字以上にしてください。'; }
        if ($u && $id === my_id() && !$v['is_active']) { $errs[] = 'ご自身を無効にすることはできません。'; }
        if ($u && (int)$u['is_admin'] && (int)$u['is_active'] && (!$v['is_admin'] || !$v['is_active'])
            && (int)val('SELECT COUNT(*) FROM users WHERE is_admin = 1 AND is_active = 1 AND id <> ?', [$id]) === 0) {
            $errs[] = '管理者が不在になるため、このユーザーの管理者権限は外せません。';
        }
        if (!$errs) {
            if ($u) {
                q('UPDATE users SET login_id = ?, name = ?, is_admin = ?, is_active = ?, sort = ? WHERE id = ?', [$v['login_id'], $v['name'], $v['is_admin'], $v['is_active'], $v['sort'], $id]);
                if ($pw !== '') { q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $id]); }
                if ($pw !== '' || !$v['is_active']) { remember_revoke_user($id); }
                log_action('ユーザーの変更', $v['name']);
                flash($v['name'] . ' さんの情報を保存しました。' . ($pw !== '' ? '新しいパスワードをご本人にお伝えください。' : ''));
            } else {
                q('INSERT INTO users(login_id, name, password_hash, is_admin, is_active, sort, created_at) VALUES(?, ?, ?, ?, ?, ?, ?)',
                    [$v['login_id'], $v['name'], password_hash($pw, PASSWORD_DEFAULT), $v['is_admin'], $v['is_active'], $v['sort'], now()]);
                log_action('ユーザーの登録', $v['name']);
                flash($v['name'] . ' さんを登録しました。ログインIDとパスワードをご本人にお伝えください。');
            }
            redirect('users');
        }
    }
    $title = $u ? 'ユーザーの編集' : 'ユーザーの登録';
    layout_start($title, 'admin');
    echo page_head(h($title));
    echo '<div class="card narrow">';
    foreach ($errs as $e) { echo '<div class="flash ng">' . h($e) . '</div>'; }
    echo '<form method="post" action="' . h(url('user', $id ? ['id' => $id] : [])) . '">' . csrf_field();
    echo '<label class="field"><span>名前</span><input type="text" name="name" value="' . h($v['name']) . '" required maxlength="50"></label>';
    echo '<label class="field"><span>ログインID(半角英数字と . _ @ -)</span><input type="text" name="login_id" value="' . h($v['login_id']) . '" required maxlength="50" autocapitalize="off" autocomplete="off"></label>';
    echo '<label class="field"><span>' . ($u ? '新しいパスワード(変更する場合のみ入力。8文字以上)' : 'パスワード(8文字以上)') . '</span>'
        . '<input type="text" name="password" ' . ($u ? '' : 'required ') . 'minlength="8" autocomplete="off" autocapitalize="off" spellcheck="false"></label>';
    echo '<label class="field"><span>並び順(小さい数ほど上)</span><input type="number" name="sort" value="' . (int)$v['sort'] . '" class="short"></label>';
    echo '<label class="check"><input type="checkbox" name="is_admin" value="1"' . ((int)$v['is_admin'] ? ' checked' : '') . '> 管理者(ユーザーの登録・設定の変更ができる)</label>';
    echo '<label class="check"><input type="checkbox" name="is_active" value="1"' . ((int)$v['is_active'] ? ' checked' : '') . '> 有効(チェックを外すとログインできなくなります)</label>';
    echo '<div class="actions"><button type="submit" class="btn primary">' . ($u ? '保存する' : '登録する') . '</button><a class="btn" href="' . h(url('users')) . '">戻る</a></div>';
    echo '</form></div>';
    layout_end();
}

// 設定(自社の情報・計算の決まり・お知らせ・ロゴ・更新の確認)
function page_settings()
{
    require_admin();
    $errs = [];
    $text = ['site_name' => 40, 'company_name' => 100, 'company_zip' => 10, 'company_address' => 200, 'company_tel' => 30, 'invoice_no' => 20, 'inv_prefix' => 10, 'pay_prefix' => 10];
    if (is_post()) {
        $vals = [];
        foreach ($text as $k => $max) { $vals[$k] = inl($k, $max); }
        $vals['bank'] = inp('bank', 500);
        if ($vals['site_name'] === '') { $errs[] = '名称を入力してください。'; }
        if ($vals['invoice_no'] !== '' && !preg_match('/^T\d{13}$/', $vals['invoice_no'])) { $errs[] = '登録番号は「T」と13桁の数字で入力してください(例:T1234567890123)。'; }
        foreach (['inv_prefix', 'pay_prefix'] as $k) { if (!preg_match('/^[A-Za-z0-9-]{0,10}$/', $vals[$k])) { $errs[] = '番号の頭文字は、半角英数字とハイフンで10文字までにしてください。'; break; } }
        $vals['tax_rate'] = (string)max(0, min(30, num_in('tax_rate', 10)));
        $vals['tax_round'] = in_array(post_raw('tax_round'), ['floor', 'round', 'ceil'], true) ? post_raw('tax_round') : 'floor';
        $vals['amount_round'] = in_array(post_raw('amount_round'), ['floor', 'round', 'ceil'], true) ? post_raw('amount_round') : 'floor';
        $vals['rate_round'] = in_array(post_raw('rate_round'), ['1', '10', '100'], true) ? post_raw('rate_round') : '10';
        $vals['alert_days'] = (string)max(1, min(180, num_in('alert_days', 30)));
        $vals['conflict_days'] = (string)max(1, min(365, num_in('conflict_days', 90)));
        $vals['update_check'] = isset($_POST['update_check']) ? '1' : '0';
        $logo = null;
        if (!empty($_FILES['logo']) && (int)$_FILES['logo']['error'] !== UPLOAD_ERR_NO_FILE) {
            $f = $_FILES['logo'];
            $info = (int)$f['error'] === UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name']) && (int)$f['size'] <= 1024 * 1024 ? @getimagesize($f['tmp_name']) : false;
            $types = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_GIF => 'gif'];
            $ext = $info && isset($types[$info[2]]) ? $types[$info[2]] : '';
            if ($ext === '') { $errs[] = 'ロゴは 1MB 以下の PNG・JPEG・GIF 画像を指定してください。'; }
            else {
                $name = 'logo_' . bin2hex(random_bytes(4)) . '.' . $ext;
                if (@move_uploaded_file($f['tmp_name'], DATA_DIR . '/' . $name)) { $logo = $name; } else { $errs[] = 'ロゴを保存できませんでした。data フォルダーの書き込み権限をご確認ください。'; }
            }
        }
        if (!$errs) {
            foreach ($vals as $k => $v) { setting_set($k, $v); }
            if ($logo !== null || isset($_POST['logo_reset'])) {
                if (setting('logo') !== '') { @unlink(DATA_DIR . '/' . basename(setting('logo'))); }
                setting_set('logo', $logo !== null ? $logo : '');
            }
            log_action('設定の変更');
            flash('設定を保存しました。');
            redirect('settings');
        }
    }
    $rnd = ['floor' => '切り捨て', 'round' => '四捨五入', 'ceil' => '切り上げ'];
    layout_start('設定', 'admin');
    echo page_head('管理') . admin_tabs('settings');
    foreach ($errs as $e) { echo '<div class="flash ng">' . h($e) . '</div>'; }
    echo '<form method="post" action="' . h(url('settings')) . '" enctype="multipart/form-data" class="grid2">' . csrf_field();
    echo '<div class="card"><h2>自社の情報(請求書・支払通知書に記載)</h2>';
    echo '<label class="field"><span>会社名</span><input type="text" name="company_name" value="' . h(setting('company_name')) . '" maxlength="100"></label>';
    echo '<div class="row2"><label class="field"><span>郵便番号</span><input type="text" name="company_zip" value="' . h(setting('company_zip')) . '" maxlength="10"></label>'
        . '<label class="field"><span>電話番号</span><input type="text" name="company_tel" value="' . h(setting('company_tel')) . '" maxlength="30"></label></div>';
    echo '<label class="field"><span>住所</span><input type="text" name="company_address" value="' . h(setting('company_address')) . '" maxlength="200"></label>';
    echo '<label class="field"><span>登録番号(適格請求書発行事業者)</span><input type="text" name="invoice_no" value="' . h(setting('invoice_no')) . '" maxlength="14" placeholder="T1234567890123"></label>';
    echo '<label class="field"><span>振込先(請求書に記載)</span><textarea name="bank" rows="3" maxlength="500" placeholder="〇〇銀行 〇〇支店 普通 1234567 カ)〇〇">' . h(setting('bank')) . '</textarea></label>';
    echo '<div class="row2"><label class="field"><span>請求書番号の頭文字</span><input type="text" name="inv_prefix" value="' . h(setting('inv_prefix')) . '" maxlength="10"></label>'
        . '<label class="field"><span>支払通知書番号の頭文字</span><input type="text" name="pay_prefix" value="' . h(setting('pay_prefix')) . '" maxlength="10"></label></div>';
    echo '</div>';
    echo '<div class="card"><h2>計算の決まり</h2>';
    echo '<div class="row2"><label class="field"><span>消費税率(%)</span><input type="number" name="tax_rate" value="' . h(setting('tax_rate')) . '" min="0" max="30" class="short"></label>'
        . '<label class="field"><span>消費税の1円未満</span><select name="tax_round">' . options($rnd, setting('tax_round')) . '</select></label></div>';
    echo '<div class="row2"><label class="field"><span>超過・控除単価の端数</span><select name="rate_round">' . options(['1' => '1円未満を切り捨て', '10' => '10円未満を切り捨て', '100' => '100円未満を切り捨て'], setting('rate_round')) . '</select></label>'
        . '<label class="field"><span>精算額の1円未満</span><select name="amount_round">' . options($rnd, setting('amount_round')) . '</select></label></div>';
    echo '<p class="muted small">超過単価・控除単価は、契約ごとに「上下割」(月額 ÷ 上限時間、月額 ÷ 下限時間)・「中間割」(月額 ÷ 上下限の中間)・「金額を指定」から選べます。</p>';
    echo '<h2 class="mt">お知らせ</h2>';
    echo '<div class="row2"><label class="field"><span>契約終了の何日前から知らせるか</span><input type="number" name="alert_days" value="' . h(setting('alert_days')) . '" min="1" max="180" class="short"></label>'
        . '<label class="field"><span>抵触日(派遣)の何日前から知らせるか</span><input type="number" name="conflict_days" value="' . h(setting('conflict_days')) . '" min="1" max="365" class="short"></label></div>';
    echo '<h2 class="mt">画面</h2>';
    echo '<label class="field"><span>名称(画面の左上に表示)</span><input type="text" name="site_name" value="' . h(setting('site_name')) . '" maxlength="40" required></label>';
    echo '<div class="field"><span>ロゴ(PNG・JPEG・GIF、1MB まで)</span><div class="logo-row"><img src="' . h(logo_url()) . '" alt="" height="40">'
        . '<input type="file" name="logo" accept="image/png,image/jpeg,image/gif">'
        . (setting('logo') !== '' ? '<label class="check"><input type="checkbox" name="logo_reset" value="1"> 既定のロゴに戻す</label>' : '') . '</div></div>';
    echo '<div class="field"><span>更新の確認</span><label class="check"><input type="checkbox" name="update_check" value="1"' . (setting('update_check') !== '0' ? ' checked' : '') . '> 1日1回、新しい版が公開されているかを確認する</label>'
        . '<p class="muted small">確認のため GitHub に接続します。送信するのは版の問い合わせのみで、登録された内容は送信しません。</p></div>';
    echo '</div>';
    echo '<div class="actions span2"><button type="submit" class="btn primary">保存する</button></div></form>';
    layout_end();
}

function page_logs()
{
    require_admin();
    $list = rows('SELECT * FROM logs ORDER BY id DESC LIMIT 500');
    layout_start('操作の記録', 'admin');
    echo page_head('管理') . admin_tabs('logs');
    echo '<div class="card table-wrap"><table class="list"><thead><tr><th>日時</th><th>ユーザー</th><th>操作</th><th>対象</th></tr></thead><tbody>';
    foreach ($list as $l) { echo '<tr><td class="nowrap">' . h(dt($l['at'])) . '</td><td class="nowrap">' . h(user_name($l['user_id'])) . '</td><td>' . h($l['action']) . '</td><td>' . h($l['target']) . '</td></tr>'; }
    if (!$list) { echo '<tr><td colspan="4" class="muted">記録はありません。</td></tr>'; }
    echo '</tbody></table></div><p class="muted small">最新の500件を表示しています。</p>';
    layout_end();
}
