<?php
// 最初の管理者の登録(ユーザーが1人もいないときだけ開ける)
if (!defined('IPCAS')) { http_response_code(403); exit; }

function page_setup()
{
    $errs = [];
    $loginId = '';
    $name = '';
    if (is_post()) {
        $key = post_raw('setup_key');
        $loginId = inl('login_id', 50);
        $name = inl('name', 50);
        $pw = post_raw('password');
        if (!hash_equals((string)config('setup_key'), $key)) { $errs[] = 'セットアップキーが違います。'; }
        if (!login_id_ok($loginId)) { $errs[] = 'ログインIDは、半角英数字と「. _ @ -」で3〜50文字にしてください。'; }
        if ($name === '') { $errs[] = '名前を入力してください。'; }
        if (!password_ok($pw)) { $errs[] = 'パスワードは8文字以上にしてください。'; }
        elseif ($pw !== post_raw('password2')) { $errs[] = '確認用のパスワードが一致しません。'; }
        if (!$errs && (int)val('SELECT COUNT(*) FROM users') === 0) {
            q('INSERT INTO users(login_id, name, password_hash, is_admin, is_active, created_at) VALUES(?, ?, ?, 1, 1, ?)',
                [$loginId, $name, password_hash($pw, PASSWORD_DEFAULT), now()]);
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)db()->lastInsertId();
            $_SESSION['t'] = time();
            flash('管理者を登録しました。「管理」の「設定」で自社の情報(請求書に記載する会社名・振込先など)を登録してください。');
            @unlink(DATA_DIR . '/setup_key.txt');
            redirect('settings');
        }
    }

    layout_start('はじめての設定');
    echo '<div class="login-box card">';
    echo '<h1 class="login-title"><img src="' . h(logo_url()) . '" alt="" height="60">はじめての設定</h1>';
    echo '<p>最初の管理者を登録します。セットアップキーは、サーバーの <code>' . (is_file(dirname(__DIR__) . '/config.php') ? 'lib/config.php' : 'data/setup_key.txt') . '</code> に記載しています。FTP などでファイルを開いてご確認ください。</p>';
    config('setup_key');   // data/setup_key.txt を作成しておく
    foreach ($errs as $e) { echo '<div class="flash ng">' . h($e) . '</div>'; }
    echo '<form method="post" action="' . h(url('setup')) . '">' . csrf_field();
    echo '<label class="field"><span>セットアップキー</span><input type="password" name="setup_key" required autocomplete="off"></label>';
    echo '<label class="field"><span>ログインID(半角英数字)</span><input type="text" name="login_id" value="' . h($loginId) . '" required autocapitalize="off" autocomplete="username"></label>';
    echo '<label class="field"><span>名前</span><input type="text" name="name" value="' . h($name) . '" required></label>';
    echo '<label class="field"><span>パスワード(8文字以上)</span><input type="password" name="password" required minlength="8" autocomplete="new-password"></label>';
    echo '<label class="field"><span>パスワード(確認)</span><input type="password" name="password2" required minlength="8" autocomplete="new-password"></label>';
    echo '<button type="submit" class="btn primary wide">管理者を登録する</button>';
    echo '</form></div>';
    layout_end();
}
