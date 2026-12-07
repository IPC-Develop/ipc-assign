<?php
// 自分のパスワードの変更
if (!defined('IPCAS')) { http_response_code(403); exit; }

function page_account()
{
    $m = me();
    $errs = [];
    if (is_post()) {
        $cur = post_raw('current');
        $pw = post_raw('password');
        if (!password_verify($cur, $m['password_hash'])) { $errs[] = '今のパスワードが違います。'; }
        if (!password_ok($pw)) { $errs[] = '新しいパスワードは8文字以上にしてください。'; }
        elseif ($pw !== post_raw('password2')) { $errs[] = '確認用のパスワードが一致しません。'; }
        if (!$errs) {
            q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $m['id']]);
            session_regenerate_id(true);
            // ほかのパソコン・スマホに保存されたログインは無効にする。この端末で保存していれば作り直す
            $hadSaved = remember_cookie_parts() !== null;
            remember_revoke_user((int)$m['id']);
            if ($hadSaved) { remember_issue((int)$m['id']); }
            flash('パスワードを変更しました。');
            redirect('home');
        }
    }

    layout_start('パスワードの変更');
    echo '<h1>パスワードの変更</h1>';
    echo '<div class="card narrow">';
    echo '<p class="muted">' . h($m['name']) . ' さん(ログインID:' . h($m['login_id']) . ')</p>';
    foreach ($errs as $e) { echo '<div class="flash ng">' . h($e) . '</div>'; }
    echo '<form method="post" action="' . h(url('account')) . '">' . csrf_field();
    echo '<label class="field"><span>今のパスワード</span><input type="password" name="current" required autocomplete="current-password"></label>';
    echo '<label class="field"><span>新しいパスワード(8文字以上)</span><input type="password" name="password" required minlength="8" autocomplete="new-password"></label>';
    echo '<label class="field"><span>新しいパスワード(確認)</span><input type="password" name="password2" required minlength="8" autocomplete="new-password"></label>';
    echo '<button type="submit" class="btn primary">変更する</button>';
    echo '</form></div>';
    layout_end();
}
