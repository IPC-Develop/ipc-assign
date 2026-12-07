<?php
// 更新(管理者だけ)。GitHub Releases の最新版を取得し、data/ と lib/config.php 以外を置き換える
if (!defined('IPCAS')) { http_response_code(403); exit; }
require_once __DIR__ . '/admin.php';   // admin_tabs

// 置き換えの対象外(利用者のデータと設定)
function update_is_protected($rel)
{
    return $rel === 'lib/config.php' || $rel === 'data' || strpos($rel, 'data/') === 0;
}

function update_requirements()
{
    $ng = [];
    if (!class_exists('ZipArchive')) { $ng[] = 'PHP の zip 拡張機能(ZipArchive)'; }
    if (!function_exists('curl_init') && !ini_get('allow_url_fopen')) { $ng[] = 'インターネットへの接続(curl 拡張機能、または allow_url_fopen)'; }
    if (!is_writable(dirname(__DIR__, 2)) || !is_writable(dirname(__DIR__)) || !is_writable(__DIR__)) { $ng[] = 'プログラムのフォルダーへの書き込み権限'; }
    return $ng;
}

function page_update()
{
    require_admin();
    $root = dirname(__DIR__, 2);
    $info = null;
    $err = '';
    if (is_post() && post_raw('action') === 'check' || g('check') === '1') {
        $info = update_latest_release();
        setting_set('update_checked_at', now());
        if ($info) { setting_set('update_latest', $info['version']); } else { $err = '更新情報を取得できませんでした。時間をおいて再度お試しいただくか、サーバーがインターネットに接続できるかをご確認ください。'; }
    }
    if (is_post() && post_raw('action') === 'apply') {
        list($ok, $msg) = update_apply($root);
        flash($msg, $ok ? 'ok' : 'ng');
        redirect('update');
    }

    $latest = $info ? $info['version'] : setting('update_latest');
    $newer = $latest !== '' && version_compare($latest, APP_VERSION, '>');
    $ng = update_requirements();
    layout_start('更新', 'admin');
    echo page_head('管理') . admin_tabs('update');
    echo '<div class="card narrow">';
    if ($err !== '') { echo '<div class="flash ng">' . h($err) . '</div>'; }
    echo '<table class="kv"><tr><th>現在の版</th><td>' . h(APP_VERSION) . '</td></tr>'
        . '<tr><th>公開されている最新の版</th><td>' . ($latest !== '' ? h($latest) . ($newer ? ' <span class="tag orange">更新があります</span>' : ' <span class="tag green">最新です</span>') : '<span class="muted">未確認</span>') . '</td></tr>'
        . '<tr><th>最後に確認した日時</th><td>' . (setting('update_checked_at') !== '' ? h(dt(setting('update_checked_at'))) : '<span class="muted">なし</span>') . '</td></tr></table>';
    echo '<form method="post" action="' . h(url('update')) . '" class="actions">' . csrf_field() . '<input type="hidden" name="action" value="check"><button type="submit" class="btn">今すぐ確認</button></form>';
    if ($info && $info['notes'] !== '') { echo '<h2 class="mt">' . h($info['version']) . ' の変更内容</h2><div class="body notes">' . text_html($info['notes']) . '</div>'; }
    if ($newer) {
        if ($ng) {
            echo '<div class="flash ng">このサーバーでは画面から更新できません(不足:' . h(implode('、', $ng)) . ')。下記の手動での更新方法をご利用ください。</div>';
        } else {
            echo '<form method="post" action="' . h(url('update')) . '" class="actions" data-confirm="' . h($latest) . ' に更新しますか?更新前のプログラムは data/backup に保存します。">' . csrf_field()
                . '<input type="hidden" name="action" value="apply"><button type="submit" class="btn primary">' . h($latest) . ' に更新する</button></form>'
                . '<p class="muted small">登録された内容(data フォルダー)と設定ファイル(lib/config.php)は変更しません。更新前のプログラムは data/backup に ZIP で保存します。</p>';
        }
    }
    echo '<h2 class="mt">手動での更新方法</h2><ol class="small"><li><a href="https://github.com/' . APP_REPO . '/releases/latest" target="_blank" rel="noopener">GitHub の公開ページ</a>から最新の ZIP をダウンロードします。</li>'
        . '<li>ZIP を展開し、<b>data フォルダーと lib/config.php を除いて</b>サーバーに上書きでアップロードします。</li><li>画面を開くと、必要なデータベースの変更が自動で行われます。</li></ol>';
    echo '</div>';
    layout_end();
}

// [成功したか, メッセージ]
function update_apply($root)
{
    if (update_requirements()) { return [false, 'このサーバーでは画面から更新できません。手動での更新方法をご利用ください。']; }
    $r = update_latest_release();
    if (!$r || $r['zip'] === '' || $r['sha256'] === '') { return [false, '更新ファイルの情報を取得できませんでした。']; }
    if (!version_compare($r['version'], APP_VERSION, '>')) { return [false, '既に最新の版です。']; }
    $zipData = http_get($r['zip'], 60);
    $shaText = http_get($r['sha256'], 15);
    if ($zipData === null || $shaText === null) { return [false, '更新ファイルをダウンロードできませんでした。']; }
    if (!preg_match('/\b([a-f0-9]{64})\b/i', $shaText, $m) || !hash_equals(strtolower($m[1]), hash('sha256', $zipData))) {
        return [false, '更新ファイルの検証(SHA-256)に失敗したため、更新を中止しました。'];
    }
    $work = DATA_DIR . '/update';
    if (!is_dir($work)) { @mkdir($work, 0700, true); }
    $zipFile = $work . '/' . APP_ZIP . '-' . preg_replace('/[^0-9.]/', '', $r['version']) . '.zip';
    file_put_contents($zipFile, $zipData);
    $z = new ZipArchive();
    if ($z->open($zipFile) !== true) { return [false, '更新ファイルを開けませんでした。']; }

    // ZIP 内の「index.php と lib/app.php がある階層」をプログラムの最上位とみなす
    $prefix = null;
    for ($i = 0; $i < $z->numFiles; $i++) {
        $n = str_replace('\\', '/', $z->getNameIndex($i));
        if (preg_match('~^(.*?)lib/app\.php$~', $n, $mm) && $z->locateName($mm[1] . 'index.php') !== false) { $prefix = $mm[1]; break; }
    }
    if ($prefix === null) { $z->close(); return [false, '更新ファイルの構成が正しくありません。']; }
    $files = [];
    for ($i = 0; $i < $z->numFiles; $i++) {
        $n = str_replace('\\', '/', $z->getNameIndex($i));
        if (substr($n, -1) === '/' || strpos($n, $prefix) !== 0) { continue; }
        $rel = substr($n, strlen($prefix));
        if ($rel === '' || strpos($rel, '..') !== false || $rel[0] === '/' || update_is_protected($rel)) { continue; }
        $files[$rel] = $i;
    }

    // 更新前のプログラムを保存する
    $bk = DATA_DIR . '/backup';
    if (!is_dir($bk)) { @mkdir($bk, 0700, true); }
    $b = new ZipArchive();
    $bkFile = $bk . '/' . APP_ZIP . '-' . APP_VERSION . '_' . date('Ymd_His') . '.zip';
    if ($b->open($bkFile, ZipArchive::CREATE) !== true) { $z->close(); return [false, 'バックアップを作成できなかったため、更新を中止しました。']; }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
        if ($f->isFile() && !update_is_protected($rel)) { $b->addFile($f->getPathname(), $rel); }
    }
    $b->close();

    // 置き換え(一時ファイルに書いてから入れ替える)
    $done = 0;
    foreach ($files as $rel => $i) {
        $dest = $root . '/' . $rel;
        if (!is_dir(dirname($dest))) { @mkdir(dirname($dest), 0755, true); }
        $data = $z->getFromIndex($i);
        $ok = $data !== false && @file_put_contents($dest . '.new', $data) !== false;
        // 一時ファイルから入れ替える。入れ替えられない環境(使用中のファイルなど)では直接書き込む
        if ($ok && !@rename($dest . '.new', $dest)) { $ok = @file_put_contents($dest, $data) !== false; @unlink($dest . '.new'); }
        if (!$ok) {
            $z->close();
            return [false, 'ファイル「' . $rel . '」を書き込めませんでした。途中まで更新された可能性があります。data/backup の ZIP(' . basename($bkFile) . ')から元に戻せます。'];
        }
        $done++;
    }
    $z->close();
    @unlink($zipFile);
    if (function_exists('opcache_reset')) { @opcache_reset(); }
    return [true, $r['version'] . ' に更新しました(' . $done . 'ファイル)。更新前のプログラムは data/backup に保存しています。'];
}
