<?php
// このソフトについて(版・利用規約)と、ロゴの表示
if (!defined('IPCAS')) { http_response_code(403); exit; }

function page_about()
{
    $terms = @file_get_contents(dirname(__DIR__, 2) . '/利用規約.txt');
    layout_start('このソフトについて');
    echo '<div class="card narrow"><h1>' . APP_NAME . ' ' . h(APP_VERSION) . '</h1>'
        . '<p>SES・派遣会社向けの、案件・人材・契約・稼働精算・請求・支払の管理アプリです。株式会社アイ・ピー・コンサルタントが無料で提供しています。'
        . 'サポートは行っておりません。最新の版と説明は <a href="https://github.com/' . APP_REPO . '" target="_blank" rel="noopener">GitHub の公開ページ</a>をご覧ください。</p>'
        . '<h2 class="mt">不具合報告・ご要望</h2><p>不具合のご報告や機能のご要望は、<a href="' . h(report_url()) . '" target="_blank" rel="noopener">受付フォーム</a>から送信いただけます。アプリ名と版はあらかじめ入力されています。いただいた内容は今後の改善の参考にいたしますが、個別の回答や対応のお約束はいたしかねます。</p>'
        . '<h2 class="mt">利用規約</h2><pre class="terms">' . h($terms !== false ? $terms : '利用規約.txt が見つかりません。') . '</pre></div>';
    layout_end();
}

// 管理者が設定したロゴ(ログイン前の画面でも表示するため、ログイン不要)
function page_logo()
{
    $name = basename(setting('logo'));
    $file = DATA_DIR . '/' . $name;
    if ($name === '' || !preg_match('/^logo_[a-f0-9]+\.(png|jpg|gif)$/', $name) || !is_file($file)) { header('Location: assets/icon.png?v=1'); exit; }
    $ext = pathinfo($file, PATHINFO_EXTENSION);
    header('Content-Type: ' . ['png' => 'image/png', 'jpg' => 'image/jpeg', 'gif' => 'image/gif'][$ext]);
    header('Cache-Control: public, max-age=604800');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}
