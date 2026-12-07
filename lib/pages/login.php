<?php
// ログイン・ログアウト
if (!defined('IPCAS')) { http_response_code(403); exit; }

function page_login()
{
    if (me()) { redirect('home'); }
    $err = '';
    $loginId = remembered_login_id();
    $save = $loginId !== '';          // 前回保存した人は、最初からチェックを入れておく
    if (is_post()) {
        $loginId = inl('login_id', 100);
        $save = isset($_POST['save']);
        $pw = post_raw('password');
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '';
        $since = time() - 900;   // 15分
        q('DELETE FROM login_failures WHERE at < ?', [time() - 86400]);
        $failId = (int)val('SELECT COUNT(*) FROM login_failures WHERE login_id = ? COLLATE NOCASE AND at >= ?', [$loginId, $since]);
        $failIp = (int)val('SELECT COUNT(*) FROM login_failures WHERE ip = ? AND at >= ?', [$ip, $since]);
        if ($failId >= 5 || $failIp >= 20) {
            $err = 'ログインに続けて失敗したため、しばらくログインできません。15分ほど待ってから、もう一度お試しください。';
        } else {
            $u = $loginId === '' ? null : row('SELECT * FROM users WHERE login_id = ? AND is_active = 1', [$loginId]);
            if ($u && password_verify($pw, $u['password_hash'])) {
                session_regenerate_id(true);
                $_SESSION['uid'] = (int)$u['id'];
                $_SESSION['t'] = time();
                if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
                    q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
                }
                q('UPDATE users SET last_login_at = ? WHERE id = ?', [now(), $u['id']]);
                q('DELETE FROM login_failures WHERE login_id = ? COLLATE NOCASE', [$loginId]);
                remember_clear();
                if ($save) {
                    // ログインIDを覚え、このブラウザでは30日間ログインしたままにする(パスワードは保存しない)
                    remember_issue((int)$u['id']);
                    set_cookie(LOGINID_COOKIE, $u['login_id'], time() + 365 * 86400);
                } else {
                    set_cookie(LOGINID_COOKIE, '', time() - 3600);
                }
                redirect('home');
            }
            if (!$u) { password_hash($pw, PASSWORD_DEFAULT); }   // ID があるかどうかを応答時間で推測されないように
            q('INSERT INTO login_failures(ip, login_id, at) VALUES(?, ?, ?)', [$ip, $loginId, time()]);
            $err = 'ログインIDまたはパスワードが違います。';
        }
    }

    layout_start('ログイン');
    echo '<div class="login-box card">';
    echo '<h1 class="login-title"><img src="' . h(logo_url()) . '" alt="" height="60">' . h(site_name()) . '</h1>';
    echo '<p class="muted">案件・人材・契約・稼働精算・請求・支払の管理</p>';
    if ($err) { echo '<div class="flash ng">' . h($err) . '</div>'; }
    echo '<form method="post" action="' . h(url('login')) . '">' . csrf_field();
    echo '<label class="field"><span>ログインID</span><input type="text" name="login_id" value="' . h($loginId) . '" autocomplete="username" autocapitalize="off" required' . ($loginId === '' ? ' autofocus' : '') . '></label>';
    echo '<label class="field"><span>パスワード</span><input type="password" name="password" autocomplete="current-password" required' . ($loginId !== '' ? ' autofocus' : '') . '></label>';
    echo '<label class="check save-check"><input type="checkbox" name="save" value="1"' . ($save ? ' checked' : '') . '> IDとパスワードを保存する</label>';
    echo '<p class="muted small save-note">チェックを入れると、このパソコン・スマホでは次回から入力なしで使えます(30日間)。共用のパソコンでは外してください。</p>';
    echo '<button type="submit" class="btn primary wide">ログイン</button>';
    echo '</form>';
    echo '<p class="muted small">ログインIDやパスワードがわからないときは、管理者にお問い合わせください。</p>';
    echo '</div>';
    layout_end();
}

function page_logout()
{
    if (is_post()) {
        remember_clear();   // 保存したログインも消す(ログインIDの記憶は残す)
        $_SESSION = [];
        session_regenerate_id(true);
        flash('ログアウトしました。');
        redirect('login');
    }
    redirect('home');
}
