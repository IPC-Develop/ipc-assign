<?php
// IPC アサイン — SES・派遣会社向けの案件・人材・契約・稼働精算・請求・支払の管理(共通部分)
// 配布元:https://github.com/IPC-Develop/ipc-assign-release (無保証。利用規約.txt を参照)
// PHP 7.4 以上 + PDO SQLite で動く。データは data/assign.sqlite に保存する。
if (!defined('IPCAS')) { http_response_code(403); exit; }

ini_set('display_errors', '0');
date_default_timezone_set('Asia/Tokyo');

define('APP_NAME', 'IPC アサイン');
define('APP_VERSION', '1.0.4');
// 不具合報告・ご要望の受付ページ(アプリ名と版を入れた状態で開く)
function report_url() { return 'https://ipc-japan.com/report/?app=assign&ver=' . rawurlencode(APP_VERSION); }
define('APP_REPO', 'IPC-Develop/ipc-assign-release');   // 更新の確認先(GitHub Releases)
define('APP_ZIP', 'ipc-assign');                 // 配布 ZIP の名前(ipc-assign-1.0.0.zip)
define('DATA_DIR', dirname(__DIR__) . '/data');
define('DB_FILE', DATA_DIR . '/assign.sqlite');

// サーバー上の設定(lib/config.php があれば優先。無ければ既定値。配布物には含めない)
function config($key)
{
    static $c = null;
    if ($c === null) {
        $c = ['idle_timeout' => 8 * 3600];
        if (is_file(__DIR__ . '/config.php')) { $c = array_merge($c, (array)require __DIR__ . '/config.php'); }
    }
    if ($key === 'setup_key' && empty($c['setup_key'])) { return setup_key_file(); }
    return isset($c[$key]) ? $c[$key] : null;
}

// セットアップキー:lib/config.php に無ければ、初回に data/setup_key.txt を作る(サーバーに入れる人だけが読める)
function setup_key_file()
{
    $f = DATA_DIR . '/setup_key.txt';
    if (!is_file($f)) {
        if (!is_dir(DATA_DIR)) { @mkdir(DATA_DIR, 0700, true); }
        @file_put_contents($f, bin2hex(random_bytes(8)) . "\n");
        @chmod($f, 0600);
    }
    return trim((string)@file_get_contents($f));
}

/* ====================================================================
   文字列・数値
   ==================================================================== */

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

// 入力された文字列を整える(NUL を除き、改行をそろえ、最大 $max 文字に切る)
function clean($s, $max)
{
    $s = is_string($s) ? $s : '';
    $s = str_replace(["\0", "\r\n", "\r"], ['', "\n", "\n"], $s);
    if (!preg_match('//u', $s)) { return ''; }
    if (preg_match('/^.{0,' . (int)$max . '}/us', $s, $m)) { $s = $m[0]; }
    return trim($s);
}
function oneline($s, $max) { return clean(preg_replace('/[\r\n\t]+/', ' ', is_string($s) ? $s : ''), $max); }

function inp($key, $max) { return clean(isset($_POST[$key]) ? $_POST[$key] : '', $max); }
function inl($key, $max) { return oneline(isset($_POST[$key]) ? $_POST[$key] : '', $max); }
function post_raw($key) { return isset($_POST[$key]) && is_string($_POST[$key]) ? $_POST[$key] : ''; }
function g($key, $default = '') { return isset($_GET[$key]) && is_string($_GET[$key]) ? $_GET[$key] : $default; }
function gi($key) { return (int)g($key, '0'); }
function is_post() { return $_SERVER['REQUEST_METHOD'] === 'POST'; }

// 数値の文字列を整える(全角・カンマ・円を許す)。数値でなければ null
function num_str($s)
{
    $s = mb_convert_kana(trim((string)$s), 'as', 'UTF-8');   // 全角の数字・記号・空白を半角に
    $s = str_replace([',', '円', ' ', '¥', '\\', 'h', 'H'], '', $s);
    return $s !== '' && is_numeric($s) ? $s : null;
}
// 金額・数値の入力。空なら $default
function num_in($key, $default = 0, $float = false)
{
    $s = num_str(post_raw($key));
    if ($s === null) { return $default; }
    return $float ? round((float)$s, 2) : (int)round((float)$s);
}
function date_in($key) { $s = trim(post_raw($key)); return valid_date($s) ? $s : ''; }

// 1,234,567円
function yen($n) { return number_format((int)$n) . '円'; }
function num($n) { return number_format((int)$n); }
// 時間(182.5h → 182.5、180 → 180)
function hrs($h) { $h = (float)$h; return rtrim(rtrim(number_format($h, 2, '.', ''), '0'), '.'); }
function pct($a, $b) { return $b ? number_format($a * 100 / $b, 1) . '%' : '-'; }

// 本文を HTML にする(改行を <br> に、URL をリンクに)
function text_html($s)
{
    $html = nl2br(h($s), false);
    return preg_replace_callback('~https?://[^\s<>"]+~u', function ($m) {
        return '<a href="' . $m[0] . '" target="_blank" rel="noopener noreferrer">' . $m[0] . '</a>';
    }, $html);
}

/* ====================================================================
   日付
   ==================================================================== */

function now() { return date('Y-m-d H:i:s'); }
function today() { return date('Y-m-d'); }
function valid_date($s)
{
    if (!is_string($s) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) { return false; }
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s;
}
function valid_ym($s) { return is_string($s) && preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $s) === 1; }
function add_days($date, $n) { return date('Y-m-d', strtotime($date . ' ' . ($n >= 0 ? '+' : '') . (int)$n . ' day')); }
function add_months_ym($ym, $n) { return date('Y-m', strtotime($ym . '-01 ' . ($n >= 0 ? '+' : '') . (int)$n . ' month')); }
function ym_first($ym) { return $ym . '-01'; }
function ym_last($ym) { return date('Y-m-t', strtotime($ym . '-01')); }
function ym_label($ym) { return (int)substr($ym, 0, 4) . '年' . (int)substr($ym, 5, 2) . '月'; }
function wday($date) { $w = ['日', '月', '火', '水', '木', '金', '土']; return $w[(int)date('w', strtotime($date))]; }
// 2026-12-03 → 2026/12/3
function d($date) { return $date ? date('Y/n/j', strtotime($date)) : ''; }
function dt($s) { return $s ? date('Y/n/j H:i', strtotime($s)) : ''; }
function days_until($date) { return (int)floor((strtotime($date) - strtotime(today())) / 86400); }
// 日付の年に $n 年を足す(2/29 は 2/28 に)
function add_years($date, $n)
{
    $y = (int)substr($date, 0, 4) + $n; $md = substr($date, 5);
    if ($md === '02-29' && !checkdate(2, 29, $y)) { $md = '02-28'; }
    return $y . '-' . $md;
}

/* ====================================================================
   データベース
   ==================================================================== */

function db()
{
    static $pdo = null;
    if ($pdo) { return $pdo; }
    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        throw new RuntimeException('このサーバーの PHP では SQLite(pdo_sqlite)が使えません。');
    }
    if (!is_dir(DATA_DIR)) { @mkdir(DATA_DIR, 0700, true); }
    $isNew = !file_exists(DB_FILE);
    $pdo = new PDO('sqlite:' . DB_FILE, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    migrate($pdo);
    if ($isNew) { @chmod(DB_FILE, 0600); }
    return $pdo;
}

function migrate(PDO $pdo)
{
    $v = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    if ($v < 1) {
        $pdo->beginTransaction();
        $pdo->exec("
            CREATE TABLE users(
                id INTEGER PRIMARY KEY,
                login_id TEXT NOT NULL UNIQUE COLLATE NOCASE,
                name TEXT NOT NULL,
                password_hash TEXT NOT NULL,
                is_admin INTEGER NOT NULL DEFAULT 0,
                is_active INTEGER NOT NULL DEFAULT 1,
                sort INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL,
                last_login_at TEXT
            );
            CREATE TABLE remember_tokens(
                id INTEGER PRIMARY KEY,
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                selector TEXT NOT NULL UNIQUE,
                token_hash TEXT NOT NULL,
                expires_at INTEGER NOT NULL,
                created_at TEXT NOT NULL
            );
            CREATE TABLE login_failures(id INTEGER PRIMARY KEY, ip TEXT NOT NULL, login_id TEXT NOT NULL, at INTEGER NOT NULL);
            CREATE TABLE settings(k TEXT PRIMARY KEY, v TEXT NOT NULL);

            -- 取引先(顧客・仕入先。BP 会社や個人事業主も仕入先として登録する)
            CREATE TABLE clients(
                id INTEGER PRIMARY KEY,
                name TEXT NOT NULL,
                kana TEXT NOT NULL DEFAULT '',
                is_customer INTEGER NOT NULL DEFAULT 1,
                is_supplier INTEGER NOT NULL DEFAULT 0,
                person_in_charge TEXT NOT NULL DEFAULT '',
                email TEXT NOT NULL DEFAULT '',
                tel TEXT NOT NULL DEFAULT '',
                zip TEXT NOT NULL DEFAULT '',
                address TEXT NOT NULL DEFAULT '',
                invoice_no TEXT NOT NULL DEFAULT '',
                recv_months INTEGER NOT NULL DEFAULT 1,
                recv_day INTEGER NOT NULL DEFAULT 0,
                pay_months INTEGER NOT NULL DEFAULT 1,
                pay_day INTEGER NOT NULL DEFAULT 0,
                bank TEXT NOT NULL DEFAULT '',
                memo TEXT NOT NULL DEFAULT '',
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            );

            -- 人材(自社社員・BP 要員・個人事業主)
            CREATE TABLE people(
                id INTEGER PRIMARY KEY,
                name TEXT NOT NULL,
                kana TEXT NOT NULL DEFAULT '',
                kind TEXT NOT NULL DEFAULT 'employee',
                company_id INTEGER REFERENCES clients(id),
                skills TEXT NOT NULL DEFAULT '',
                years INTEGER,
                desired_rate INTEGER,
                cost_monthly INTEGER,
                available_from TEXT,
                station TEXT NOT NULL DEFAULT '',
                birth_year INTEGER,
                memo TEXT NOT NULL DEFAULT '',
                sales_user_id INTEGER REFERENCES users(id),
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            );

            -- 案件
            CREATE TABLE projects(
                id INTEGER PRIMARY KEY,
                client_id INTEGER NOT NULL REFERENCES clients(id),
                title TEXT NOT NULL,
                contract_type TEXT NOT NULL DEFAULT 'ses',
                status TEXT NOT NULL DEFAULT 'open',
                skills TEXT NOT NULL DEFAULT '',
                description TEXT NOT NULL DEFAULT '',
                location TEXT NOT NULL DEFAULT '',
                rate_min INTEGER,
                rate_max INTEGER,
                headcount INTEGER NOT NULL DEFAULT 1,
                start_date TEXT,
                end_date TEXT,
                end_user TEXT NOT NULL DEFAULT '',
                sales_user_id INTEGER REFERENCES users(id),
                memo TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            );

            -- 提案(案件に人材を提案した記録)
            CREATE TABLE proposals(
                id INTEGER PRIMARY KEY,
                project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
                person_id INTEGER NOT NULL REFERENCES people(id),
                status TEXT NOT NULL DEFAULT 'proposed',
                rate INTEGER,
                memo TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE(project_id, person_id)
            );

            -- 契約(人材 × 案件。売上側と仕入側の条件)
            CREATE TABLE assignments(
                id INTEGER PRIMARY KEY,
                person_id INTEGER NOT NULL REFERENCES people(id),
                project_id INTEGER REFERENCES projects(id),
                client_id INTEGER NOT NULL REFERENCES clients(id),
                supplier_id INTEGER REFERENCES clients(id),
                contract_type TEXT NOT NULL DEFAULT 'ses',
                start_date TEXT NOT NULL,
                end_date TEXT NOT NULL,
                hour_unit REAL NOT NULL DEFAULT 0.25,
                s_type TEXT NOT NULL DEFAULT 'monthly',
                s_rate INTEGER NOT NULL DEFAULT 0,
                s_min REAL NOT NULL DEFAULT 0,
                s_max REAL NOT NULL DEFAULT 0,
                s_calc TEXT NOT NULL DEFAULT 'updown',
                s_over INTEGER NOT NULL DEFAULT 0,
                s_under INTEGER NOT NULL DEFAULT 0,
                b_type TEXT NOT NULL DEFAULT 'monthly',
                b_rate INTEGER NOT NULL DEFAULT 0,
                b_min REAL NOT NULL DEFAULT 0,
                b_max REAL NOT NULL DEFAULT 0,
                b_calc TEXT NOT NULL DEFAULT 'updown',
                b_over INTEGER NOT NULL DEFAULT 0,
                b_under INTEGER NOT NULL DEFAULT 0,
                dispatch_unit TEXT NOT NULL DEFAULT '',
                conflict_date TEXT,
                renewal TEXT NOT NULL DEFAULT 'undecided',
                prev_id INTEGER REFERENCES assignments(id),
                sales_user_id INTEGER REFERENCES users(id),
                memo TEXT NOT NULL DEFAULT '',
                ended INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            );
            CREATE INDEX assignments_period ON assignments(start_date, end_date);
            CREATE INDEX assignments_person ON assignments(person_id);

            -- 月ごとの稼働と精算
            CREATE TABLE worklogs(
                id INTEGER PRIMARY KEY,
                assignment_id INTEGER NOT NULL REFERENCES assignments(id) ON DELETE CASCADE,
                ym TEXT NOT NULL,
                hours REAL,
                s_amount INTEGER NOT NULL DEFAULT 0,
                b_amount INTEGER NOT NULL DEFAULT 0,
                s_adj INTEGER NOT NULL DEFAULT 0,
                b_adj INTEGER NOT NULL DEFAULT 0,
                s_detail TEXT NOT NULL DEFAULT '',
                b_detail TEXT NOT NULL DEFAULT '',
                note TEXT NOT NULL DEFAULT '',
                invoice_id INTEGER,
                payment_id INTEGER,
                updated_by INTEGER REFERENCES users(id),
                updated_at TEXT NOT NULL,
                UNIQUE(assignment_id, ym)
            );

            -- 請求書(顧客 × 月)
            CREATE TABLE invoices(
                id INTEGER PRIMARY KEY,
                number TEXT NOT NULL,
                client_id INTEGER NOT NULL REFERENCES clients(id),
                ym TEXT NOT NULL,
                issue_date TEXT NOT NULL,
                due_date TEXT NOT NULL,
                subtotal INTEGER NOT NULL,
                tax INTEGER NOT NULL,
                total INTEGER NOT NULL,
                status TEXT NOT NULL DEFAULT 'draft',
                paid_date TEXT,
                paid_amount INTEGER,
                note TEXT NOT NULL DEFAULT '',
                created_by INTEGER REFERENCES users(id),
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            );
            CREATE TABLE invoice_lines(
                id INTEGER PRIMARY KEY,
                invoice_id INTEGER NOT NULL REFERENCES invoices(id) ON DELETE CASCADE,
                worklog_id INTEGER,
                sort INTEGER NOT NULL DEFAULT 0,
                title TEXT NOT NULL,
                detail TEXT NOT NULL DEFAULT '',
                amount INTEGER NOT NULL
            );

            -- 支払(仕入先 × 月。支払通知書)
            CREATE TABLE payments(
                id INTEGER PRIMARY KEY,
                number TEXT NOT NULL,
                supplier_id INTEGER NOT NULL REFERENCES clients(id),
                ym TEXT NOT NULL,
                issue_date TEXT NOT NULL,
                due_date TEXT NOT NULL,
                subtotal INTEGER NOT NULL,
                tax INTEGER NOT NULL,
                total INTEGER NOT NULL,
                status TEXT NOT NULL DEFAULT 'draft',
                paid_date TEXT,
                paid_amount INTEGER,
                note TEXT NOT NULL DEFAULT '',
                created_by INTEGER REFERENCES users(id),
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            );
            CREATE TABLE payment_lines(
                id INTEGER PRIMARY KEY,
                payment_id INTEGER NOT NULL REFERENCES payments(id) ON DELETE CASCADE,
                worklog_id INTEGER,
                sort INTEGER NOT NULL DEFAULT 0,
                title TEXT NOT NULL,
                detail TEXT NOT NULL DEFAULT '',
                amount INTEGER NOT NULL
            );

            -- 操作の記録
            CREATE TABLE logs(id INTEGER PRIMARY KEY, user_id INTEGER, action TEXT NOT NULL, target TEXT NOT NULL DEFAULT '', at TEXT NOT NULL);
            PRAGMA user_version = 1;
        ");
        $pdo->commit();
    }
}

function q($sql, array $params = []) { $st = db()->prepare($sql); $st->execute($params); return $st; }
function rows($sql, array $params = []) { return q($sql, $params)->fetchAll(); }
function row($sql, array $params = []) { $r = q($sql, $params)->fetch(); return $r ? $r : null; }
function val($sql, array $params = []) { return q($sql, $params)->fetchColumn(); }
function ids_sql(array $ids) { return implode(',', array_map('intval', $ids ? $ids : [0])); }

function log_action($action, $target = '')
{
    q('INSERT INTO logs(user_id, action, target, at) VALUES(?, ?, ?, ?)', [my_id() ?: null, $action, mb_substr((string)$target, 0, 300), now()]);
}

/* ---------- 設定(管理者が画面から変更) ---------- */

function setting_defaults()
{
    return [
        'site_name' => APP_NAME,
        'company_name' => '', 'company_zip' => '', 'company_address' => '', 'company_tel' => '',
        'invoice_no' => '',           // 自社の登録番号(適格請求書)
        'bank' => '',                 // 請求書に記載する振込先
        'tax_rate' => '10',
        'tax_round' => 'floor',       // floor / round / ceil
        'rate_round' => '10',         // 超過・控除単価の端数(1 / 10 / 100 円未満を切り捨て)
        'amount_round' => 'floor',    // 精算額の 1 円未満
        'inv_prefix' => 'INV', 'pay_prefix' => 'PAY',
        'alert_days' => '30',         // 契約終了の何日前から知らせるか
        'conflict_days' => '90',      // 抵触日の何日前から知らせるか
        'logo' => '',
        'update_check' => '1', 'update_checked_at' => '', 'update_latest' => '',
    ];
}
function setting($k)
{
    static $cache = null;
    if ($cache === null || $k === null) {
        $cache = setting_defaults();
        foreach (rows('SELECT k, v FROM settings') as $r) { $cache[$r['k']] = $r['v']; }
        if ($k === null) { return null; }
    }
    return isset($cache[$k]) ? (string)$cache[$k] : '';
}
function setting_set($k, $v) { q('INSERT OR REPLACE INTO settings(k, v) VALUES(?, ?)', [$k, (string)$v]); setting(null); }
function site_name() { $n = setting('site_name'); return $n !== '' ? $n : APP_NAME; }
function logo_url() { return setting('logo') !== '' ? url('logo') . '&v=' . substr(md5(setting('logo')), 0, 8) : 'assets/icon.png?v=1'; }

/* ====================================================================
   セッション・ログイン
   ==================================================================== */

function base_path() { $d = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])); return rtrim($d, '/') . '/'; }
function is_https()
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
}
function start_session()
{
    $dir = DATA_DIR . '/sessions';
    if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
    if (is_dir($dir) && is_writable($dir)) { session_save_path($dir); }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string)config('idle_timeout'));
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');
    session_name('IPCAS');
    session_set_cookie_params(['lifetime' => 0, 'path' => base_path(), 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}
function me()
{
    static $u = false;
    if ($u !== false) { return $u; }
    $u = null;
    if (!empty($_SESSION['uid']) && time() - (int)(isset($_SESSION['t']) ? $_SESSION['t'] : 0) > (int)config('idle_timeout')) { $_SESSION = []; }
    if (empty($_SESSION['uid']) && !remember_login()) { return null; }
    $r = row('SELECT * FROM users WHERE id = ? AND is_active = 1', [(int)$_SESSION['uid']]);
    if (!$r) { $_SESSION = []; remember_clear(); return null; }
    $_SESSION['t'] = time();
    return $u = $r;
}

/* ---------- ログインの保存(30日)。Cookie にはランダムな値だけを入れ、パスワードは保存しない ---------- */
define('REMEMBER_COOKIE', 'IPCAS_R');
define('LOGINID_COOKIE', 'IPCAS_ID');
define('REMEMBER_DAYS', 30);

function set_cookie($name, $value, $expires)
{
    setcookie($name, $value, ['expires' => $expires, 'path' => base_path(), 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax']);
}
function remember_issue($uid)
{
    $selector = bin2hex(random_bytes(9));
    $secret = bin2hex(random_bytes(32));
    $expires = time() + REMEMBER_DAYS * 86400;
    q('DELETE FROM remember_tokens WHERE expires_at < ?', [time()]);
    q('INSERT INTO remember_tokens(user_id, selector, token_hash, expires_at, created_at) VALUES(?, ?, ?, ?, ?)', [(int)$uid, $selector, hash('sha256', $secret), $expires, now()]);
    set_cookie(REMEMBER_COOKIE, $selector . ':' . $secret, $expires);
}
function remember_cookie_parts()
{
    $c = isset($_COOKIE[REMEMBER_COOKIE]) && is_string($_COOKIE[REMEMBER_COOKIE]) ? $_COOKIE[REMEMBER_COOKIE] : '';
    if (!preg_match('/^([a-f0-9]{18}):([a-f0-9]{64})$/', $c, $m)) { return null; }
    return [$m[1], $m[2]];
}
function remember_login()
{
    $parts = remember_cookie_parts();
    if (!$parts) { return false; }
    $t = row('SELECT * FROM remember_tokens WHERE selector = ? AND expires_at > ?', [$parts[0], time()]);
    if (!$t || !hash_equals($t['token_hash'], hash('sha256', $parts[1]))) { remember_clear(); return false; }
    if (!val('SELECT 1 FROM users WHERE id = ? AND is_active = 1', [(int)$t['user_id']])) { remember_clear(); return false; }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$t['user_id'];
    $_SESSION['t'] = time();
    q('UPDATE users SET last_login_at = ? WHERE id = ?', [now(), (int)$t['user_id']]);
    return true;
}
function remember_clear()
{
    $parts = remember_cookie_parts();
    if ($parts) { q('DELETE FROM remember_tokens WHERE selector = ?', [$parts[0]]); }
    if (isset($_COOKIE[REMEMBER_COOKIE])) { set_cookie(REMEMBER_COOKIE, '', time() - 3600); unset($_COOKIE[REMEMBER_COOKIE]); }
}
function remember_revoke_user($uid) { q('DELETE FROM remember_tokens WHERE user_id = ?', [(int)$uid]); }
function remembered_login_id()
{
    $v = isset($_COOKIE[LOGINID_COOKIE]) && is_string($_COOKIE[LOGINID_COOKIE]) ? $_COOKIE[LOGINID_COOKIE] : '';
    return login_id_ok($v) ? $v : '';
}
function my_id() { $m = me(); return $m ? (int)$m['id'] : 0; }
function is_admin() { $m = me(); return $m && (int)$m['is_admin'] === 1; }
function require_admin() { if (!is_admin()) { error_page('この画面は管理者のみ利用できます。', 403); } }

function csrf() { if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(32)); } return $_SESSION['csrf']; }
function csrf_field() { return '<input type="hidden" name="csrf" value="' . h(csrf()) . '">'; }
function check_csrf()
{
    $t = post_raw('csrf');
    if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $t)) {
        error_page('画面の有効期限が切れました。ページを再読み込みしてから、再度操作してください。', 400);
    }
}
function password_ok($pw) { return is_string($pw) && strlen($pw) >= 8 && strlen($pw) <= 200; }
function login_id_ok($id) { return preg_match('/^[A-Za-z0-9._@-]{3,50}$/', $id) === 1; }

/* ====================================================================
   画面
   ==================================================================== */

function url($p, array $args = []) { if ($p === 'home' && !$args) { return './'; } return './?' . http_build_query(array_merge(['p' => $p], $args)); }
function redirect($p, array $args = []) { header('Location: ' . url($p, $args)); exit; }
function flash($msg, $type = 'ok') { $_SESSION['flash'][] = [$type, $msg]; }

function send_headers()
{
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'");
}

// メニューの件数(要対応)
function badge_counts()
{
    static $b = null;
    if ($b !== null) { return $b; }
    $t = today();
    $alertTo = add_days($t, (int)setting('alert_days'));
    $b = [
        'assigns' => (int)val("SELECT COUNT(*) FROM assignments WHERE ended = 0 AND end_date >= ? AND end_date <= ? AND renewal = 'undecided'", [$t, $alertTo]),
        'work' => count(work_missing(add_months_ym(date('Y-m'), -1))),
        'billing' => (int)val("SELECT COUNT(*) FROM invoices WHERE status = 'issued' AND due_date < ?", [$t]) + (int)val("SELECT COUNT(*) FROM payments WHERE status IN ('draft','issued') AND due_date <= ?", [add_days($t, 7)]),
        'projects' => (int)val("SELECT COUNT(*) FROM projects WHERE status IN ('open','proposing')"),
    ];
    return $b;
}

function menu_items()
{
    $b = badge_counts();
    return [
        'home' => ['ホーム', '⌂', 0],
        'projects' => ['案件', '◆', $b['projects']],
        'people' => ['人材', '☺', 0],
        'assigns' => ['契約', '▤', $b['assigns']],
        'work' => ['稼働・精算', '⏱', $b['work']],
        'billing' => ['請求・支払', '¥', $b['billing']],
        'reports' => ['集計', '▥', 0],
        'clients' => ['取引先', '▣', 0],
    ];
}

function layout_start($title, $active = '', $bodyClass = '')
{
    $m = me();
    echo '<!DOCTYPE html><html lang="ja"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow">'
        . '<title>' . h($title) . ' | ' . h(site_name()) . '</title>'
        . '<link rel="icon" href="' . h(logo_url()) . '">'
        . '<link rel="stylesheet" href="assets/as.css?v=' . APP_VERSION . '">'
        . '<script src="assets/as.js?v=' . APP_VERSION . '" defer></script>'
        . '</head><body class="' . h(trim(($m ? 'in ' : 'out ') . $bodyClass)) . '">';
    if ($m) {
        echo '<header class="top"><button type="button" class="nav-btn" data-nav aria-label="メニュー">☰</button>'
            . '<a class="brand" href="./"><img src="' . h(logo_url()) . '" alt="" height="34">' . h(site_name()) . '</a>'
            . '<div class="me"><a href="' . h(url('account')) . '" title="パスワードの変更">' . h($m['name']) . '</a>'
            . '<form method="post" action="' . h(url('logout')) . '">' . csrf_field() . '<button type="submit" class="link">ログアウト</button></form></div></header>';
        echo '<div class="frame"><nav class="side" aria-label="メニュー">';
        foreach (menu_items() as $p => $it) {
            echo '<a href="' . h(url($p)) . '"' . ($active === $p ? ' class="on" aria-current="page"' : '') . '><span class="ico" aria-hidden="true">' . $it[1] . '</span>'
                . '<span class="lbl">' . h($it[0]) . '</span>' . ($it[2] > 0 ? '<span class="badge">' . ($it[2] > 99 ? '99+' : $it[2]) . '</span>' : '') . '</a>';
        }
        if (is_admin()) { echo '<div class="side-sep"></div><a href="' . h(url('users')) . '"' . ($active === 'admin' ? ' class="on"' : '') . '><span class="ico" aria-hidden="true">⚙</span><span class="lbl">管理</span></a>'; }
        echo '</nav><main class="main">';
        if (is_admin()) { echo update_banner(); }
    } else {
        echo '<main class="main solo">';
    }
    if (!empty($_SESSION['flash'])) {
        foreach ($_SESSION['flash'] as $f) { echo '<div class="flash ' . h($f[0]) . '">' . h($f[1]) . '</div>'; }
        unset($_SESSION['flash']);
    }
}

function layout_end()
{
    echo '<footer class="foot">' . (setting('company_name') !== '' ? h(setting('company_name')) . ' · ' : '')
        . '<a href="' . h(url('about')) . '">' . APP_NAME . ' ' . APP_VERSION . ' · 利用規約</a> · <a href="' . h(report_url()) . '" target="_blank" rel="noopener">不具合報告・ご要望</a></footer></main>';
    if (me()) { echo '</div>'; }
    echo '</body></html>';
}

function page_head($title, $sub = '', $actions = '')
{
    return '<div class="page-head"><div><h1>' . $title . '</h1>' . ($sub !== '' ? '<p class="sub">' . $sub . '</p>' : '') . '</div>'
        . ($actions !== '' ? '<div class="page-actions">' . $actions . '</div>' : '') . '</div>';
}

function error_page($msg, $code = 400)
{
    http_response_code($code);
    layout_start('エラー');
    echo '<div class="card narrow"><h1>処理を完了できませんでした</h1><p>' . h($msg) . '</p><p><a href="./">ホームへ戻る</a></p></div>';
    layout_end();
    exit;
}

function fatal_page($msg)
{
    http_response_code(500);
    echo '<!DOCTYPE html><html lang="ja"><head><meta charset="UTF-8"><meta name="robots" content="noindex"><title>' . APP_NAME . '</title></head><body><h1>' . APP_NAME . '</h1><p>' . h($msg) . '</p></body></html>';
    exit;
}

// 選択肢
function options(array $map, $cur, $empty = null)
{
    $h = $empty !== null ? '<option value="">' . h($empty) . '</option>' : '';
    foreach ($map as $k => $v) { $h .= '<option value="' . h($k) . '"' . ((string)$k === (string)$cur ? ' selected' : '') . '>' . h($v) . '</option>'; }
    return $h;
}
function tag($label, $color = 'gray') { return '<span class="tag ' . h($color) . '">' . h($label) . '</span>'; }

// CSV(Excel で開けるよう UTF-8 BOM 付き)
function send_csv($name, array $head, array $rowsData)
{
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="export.csv"; filename*=UTF-8\'\'' . rawurlencode($name));
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $head);
    foreach ($rowsData as $r) { fputcsv($out, array_map(function ($v) { $v = (string)$v; return preg_match('/^[=+\-@]/', $v) && !is_numeric($v) ? "'" . $v : $v; }, $r)); }
    fclose($out);
    exit;
}

/* ====================================================================
   区分・名前
   ==================================================================== */

function contract_types() { return ['ses' => '準委任(SES)', 'dispatch' => '派遣', 'contract' => '請負']; }
function contract_short($k) { $m = ['ses' => '準委任', 'dispatch' => '派遣', 'contract' => '請負']; return isset($m[$k]) ? $m[$k] : $k; }
function person_kinds() { return ['employee' => '自社社員', 'partner' => 'BP(協力会社)', 'freelance' => '個人事業主']; }
function project_statuses() { return ['open' => ['募集中', 'orange'], 'proposing' => ['提案中', 'navy'], 'active' => ['稼働中', 'green'], 'closed' => ['終了', 'gray'], 'lost' => ['見送り', 'gray']]; }
function proposal_statuses() { return ['proposed' => ['提案済み', 'navy'], 'interview' => ['面談', 'orange'], 'accepted' => ['決定', 'green'], 'declined' => ['見送り', 'gray']]; }
function rate_types() { return ['monthly' => '月額(精算あり)', 'hourly' => '時間単価', 'fixed' => '固定額']; }
function calc_types() { return ['updown' => '上下割', 'middle' => '中間割', 'manual' => '金額を指定']; }
function renewal_labels() { return ['undecided' => ['未定', 'orange'], 'renew' => ['更新予定', 'green'], 'end' => ['終了予定', 'gray']]; }
function doc_statuses($kind) { return $kind === 'invoice' ? ['draft' => ['作成中', 'gray'], 'issued' => ['発行済み', 'navy'], 'paid' => ['入金済み', 'green']] : ['draft' => ['作成中', 'gray'], 'issued' => ['通知済み', 'navy'], 'paid' => ['支払済み', 'green']]; }
function status_tag(array $map, $k) { return isset($map[$k]) ? tag($map[$k][0], $map[$k][1]) : h($k); }

function users_map($activeOnly = true)
{
    $m = [];
    foreach (rows('SELECT id, name FROM users' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY sort, id') as $r) { $m[$r['id']] = $r['name']; }
    return $m;
}
function user_name($id) { static $m = null; if ($m === null) { $m = users_map(false); } return isset($m[$id]) ? $m[$id] : ''; }
function clients_map($kind = null, $include = 0)
{
    $w = $kind === 'customer' ? ' AND is_customer = 1' : ($kind === 'supplier' ? ' AND is_supplier = 1' : '');
    $m = [];
    foreach (rows('SELECT id, name FROM clients WHERE (is_active = 1' . $w . ') OR id = ? ORDER BY kana, name', [(int)$include]) as $r) { $m[$r['id']] = $r['name']; }
    return $m;
}
function client_name($id) { static $c = []; if (!$id) { return ''; } if (!isset($c[$id])) { $c[$id] = (string)val('SELECT name FROM clients WHERE id = ?', [(int)$id]); } return $c[$id]; }

/* ====================================================================
   精算の計算
   ==================================================================== */

function round_by($v, $mode) { return $mode === 'ceil' ? (int)ceil($v - 1e-9) : ($mode === 'round' ? (int)round($v) : (int)floor($v + 1e-9)); }

// 超過・控除の単価 [超過, 控除]。$side は 's'(売上)または 'b'(仕入)
function side_rates(array $a, $side)
{
    $rate = (int)$a[$side . '_rate']; $min = (float)$a[$side . '_min']; $max = (float)$a[$side . '_max'];
    $calc = $a[$side . '_calc'];
    if ($calc === 'manual') { return [(int)$a[$side . '_over'], (int)$a[$side . '_under']]; }
    $unit = max(1, (int)setting('rate_round'));
    $f = function ($h) use ($rate, $unit) { return $h > 0 ? (int)(floor($rate / $h / $unit) * $unit) : 0; };
    if ($calc === 'middle') { $mid = ($min + $max) / 2; return [$f($mid), $f($mid)]; }
    return [$f($max), $f($min)];
}

// 稼働時間から金額を計算する [金額, 内訳の文]
function side_amount(array $a, $side, $hours)
{
    $type = $a[$side . '_type']; $rate = (int)$a[$side . '_rate'];
    $min = (float)$a[$side . '_min']; $max = (float)$a[$side . '_max'];
    $unit = (float)$a['hour_unit'];
    $h = $hours === null ? null : (float)$hours;
    if ($h !== null && $unit > 0) { $h = floor($h / $unit + 1e-9) * $unit; }
    $mode = setting('amount_round');
    if ($type === 'fixed') { return [$rate, '固定 ' . yen($rate)]; }
    if ($type === 'hourly') {
        if ($h === null) { return [0, '稼働時間が未入力']; }
        return [round_by($h * $rate, $mode), hrs($h) . 'h × ' . yen($rate)];
    }
    // 月額(精算あり)
    if ($min <= 0 && $max <= 0) { return [$rate, '月額 ' . yen($rate) . '(精算なし)']; }
    if ($h === null) { return [$rate, '月額 ' . yen($rate) . '(稼働時間が未入力)']; }
    list($over, $under) = side_rates($a, $side);
    $txt = '月額 ' . yen($rate) . ' / 稼働 ' . hrs($h) . 'h(精算幅 ' . hrs($min) . '〜' . hrs($max) . 'h)';
    if ($max > 0 && $h > $max) { $x = $h - $max; $add = round_by($x * $over, $mode); return [$rate + $add, $txt . ' / 超過 ' . hrs($x) . 'h × ' . yen($over) . ' = ' . yen($add)]; }
    if ($min > 0 && $h < $min) { $x = $min - $h; $sub = round_by($x * $under, $mode); return [$rate - $sub, $txt . ' / 控除 ' . hrs($x) . 'h × ' . yen($under) . ' = ▲' . yen($sub)]; }
    return [$rate, $txt];
}

// 契約の条件を1行で(一覧・明細用)
function side_summary(array $a, $side)
{
    $type = $a[$side . '_type']; $rate = (int)$a[$side . '_rate'];
    if ($type === 'fixed') { return '固定 ' . yen($rate); }
    if ($type === 'hourly') { return '時間 ' . yen($rate); }
    $min = (float)$a[$side . '_min']; $max = (float)$a[$side . '_max'];
    if ($min <= 0 && $max <= 0) { return '月額 ' . yen($rate) . '(精算なし)'; }
    list($o, $u) = side_rates($a, $side);
    return '月額 ' . yen($rate) . '(' . hrs($min) . '〜' . hrs($max) . 'h、超過 ' . num($o) . '円 / 控除 ' . num($u) . '円)';
}

// 稼働時間の入力が必要な契約か
function needs_hours(array $a)
{
    foreach (['s', 'b'] as $x) {
        if ($a[$x . '_type'] === 'hourly' || ($a[$x . '_type'] === 'monthly' && ((float)$a[$x . '_min'] > 0 || (float)$a[$x . '_max'] > 0))) { return true; }
    }
    return false;
}

// その月に稼働する契約(期間が月に重なるもの)
function month_assignments($ym)
{
    return rows('SELECT a.*, p.name AS person_name, p.kind AS person_kind, c.name AS client_name, s.name AS supplier_name, pj.title AS project_title
                 FROM assignments a JOIN people p ON p.id = a.person_id JOIN clients c ON c.id = a.client_id
                 LEFT JOIN clients s ON s.id = a.supplier_id LEFT JOIN projects pj ON pj.id = a.project_id
                 WHERE a.start_date <= ? AND a.end_date >= ? ORDER BY c.kana, c.name, p.kana, p.name, a.id', [ym_last($ym), ym_first($ym)]);
}

// 稼働の記録が無い、または稼働時間が未入力の契約
function work_missing($ym)
{
    $out = [];
    foreach (month_assignments($ym) as $a) {
        $w = row('SELECT hours FROM worklogs WHERE assignment_id = ? AND ym = ?', [(int)$a['id'], $ym]);
        if (!$w || (needs_hours($a) && $w['hours'] === null)) { $out[] = $a; }
    }
    return $out;
}

// 稼働を保存して金額を計算し直す
function worklog_save(array $a, $ym, $hours, $sAdj, $bAdj, $note)
{
    list($s, $sd) = side_amount($a, 's', $hours);
    list($b, $bd) = side_amount($a, 'b', $hours);
    $ex = row('SELECT id FROM worklogs WHERE assignment_id = ? AND ym = ?', [(int)$a['id'], $ym]);
    if ($ex) {
        q('UPDATE worklogs SET hours = ?, s_amount = ?, b_amount = ?, s_adj = ?, b_adj = ?, s_detail = ?, b_detail = ?, note = ?, updated_by = ?, updated_at = ? WHERE id = ?',
            [$hours, $s, $b, $sAdj, $bAdj, $sd, $bd, $note, my_id() ?: null, now(), (int)$ex['id']]);
        return (int)$ex['id'];
    }
    q('INSERT INTO worklogs(assignment_id, ym, hours, s_amount, b_amount, s_adj, b_adj, s_detail, b_detail, note, updated_by, updated_at) VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [(int)$a['id'], $ym, $hours, $s, $b, $sAdj, $bAdj, $sd, $bd, $note, my_id() ?: null, now()]);
    return (int)db()->lastInsertId();
}

// 締め・支払の条件から期日を出す(月末締め。N か月後の D 日、0 は月末)
function due_date($ym, $months, $day)
{
    $t = add_months_ym($ym, (int)$months);
    if ((int)$day <= 0) { return ym_last($t); }
    return $t . '-' . sprintf('%02d', min((int)$day, (int)date('t', strtotime($t . '-01'))));
}
function tax_of($subtotal) { return round_by($subtotal * (float)setting('tax_rate') / 100, setting('tax_round')); }

/* ====================================================================
   起動
   ==================================================================== */

function app_run()
{
    send_headers();
    try {
        db();
    } catch (Throwable $e) {
        error_log('IPC Assign: ' . $e->getMessage());
        fatal_page('データベースを開けませんでした。サーバーの PHP で SQLite が利用可能か、data フォルダーへの書き込み権限があるかをご確認ください。');
    }
    start_session();

    $pages = [
        'home' => 'home',
        'login' => 'login', 'logout' => 'login', 'setup' => 'setup', 'account' => 'account',
        'projects' => 'projects', 'project' => 'projects', 'project_edit' => 'projects', 'project_action' => 'projects',
        'people' => 'people', 'person' => 'people', 'person_edit' => 'people',
        'clients' => 'clients', 'client' => 'clients', 'client_edit' => 'clients',
        'assigns' => 'assigns', 'assign' => 'assigns', 'assign_edit' => 'assigns', 'assign_action' => 'assigns',
        'work' => 'work',
        'billing' => 'billing', 'invoice' => 'billing', 'payment' => 'billing', 'billing_action' => 'billing', 'doc_print' => 'billing',
        'reports' => 'reports',
        'users' => 'admin', 'user' => 'admin', 'settings' => 'admin', 'logs' => 'admin', 'update' => 'update',
        'logo' => 'about', 'about' => 'about',
    ];
    $p = g('p', 'home');
    if (!isset($pages[$p])) { $p = 'home'; }

    $hasUsers = (int)val('SELECT COUNT(*) FROM users') > 0;
    if (!$hasUsers && $p !== 'setup') { redirect('setup'); }
    if ($hasUsers && $p === 'setup') { redirect('home'); }
    if (!in_array($p, ['login', 'setup', 'logo', 'about'], true) && !me()) { redirect('login'); }
    if (is_post()) { check_csrf(); }

    require_once __DIR__ . '/pages/' . $pages[$p] . '.php';
    call_user_func('page_' . $p);
}

/* ====================================================================
   更新の確認(GitHub Releases。送るのは版の問い合わせのみで、利用者のデータは送らない)
   ==================================================================== */

function http_get($url, $timeout = 10)
{
    $ua = 'IPC-Assign-Updater/' . APP_VERSION;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        // Windows の PHP は CA 証明書の一覧を持たないことが多いため、Windows の証明書ストアで https の相手を確認する
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA') && (string)ini_get('curl.cainfo') === '' && (string)ini_get('openssl.cafile') === '') { curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA); }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_USERAGENT => $ua, CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json, */*']]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $body !== false && $code >= 200 && $code < 300 ? $body : null;
    }
    if (!ini_get('allow_url_fopen')) { return null; }
    $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'user_agent' => $ua, 'header' => "Accept: application/vnd.github+json, */*\r\n", 'follow_location' => 1]]);
    $body = @file_get_contents($url, false, $ctx);
    return $body === false ? null : $body;
}

function update_latest_release()
{
    $api = config('update_api') ?: 'https://api.github.com/repos/' . APP_REPO . '/releases/latest';
    $j = http_get($api, 8);
    $r = $j ? json_decode($j, true) : null;
    if (!is_array($r) || empty($r['tag_name'])) { return null; }
    $ver = ltrim((string)$r['tag_name'], 'vV');
    $zip = $sha = '';
    foreach (isset($r['assets']) && is_array($r['assets']) ? $r['assets'] : [] as $a) {
        $n = isset($a['name']) ? (string)$a['name'] : '';
        if (preg_match('/^' . preg_quote(APP_ZIP, '/') . '-[\d.]+\.zip$/', $n)) { $zip = (string)$a['browser_download_url']; }
        if (preg_match('/^' . preg_quote(APP_ZIP, '/') . '-[\d.]+\.zip\.sha256$/', $n)) { $sha = (string)$a['browser_download_url']; }
    }
    return ['version' => $ver, 'zip' => $zip, 'sha256' => $sha, 'notes' => isset($r['body']) ? (string)$r['body'] : '',
        'url' => isset($r['html_url']) ? (string)$r['html_url'] : '', 'published' => isset($r['published_at']) ? substr((string)$r['published_at'], 0, 10) : ''];
}

function update_check_daily()
{
    if (setting('update_check') === '0') { return; }
    $at = setting('update_checked_at');
    if ($at !== '' && time() - strtotime($at) < 86400) { return; }
    setting_set('update_checked_at', now());
    $r = update_latest_release();
    if ($r) { setting_set('update_latest', $r['version']); }
}

function update_banner()
{
    try { update_check_daily(); } catch (Throwable $e) { return ''; }
    $latest = setting('update_latest');
    if ($latest === '' || version_compare($latest, APP_VERSION, '<=') || g('p') === 'update') { return ''; }
    return '<div class="flash info">新しい版(' . h($latest) . ')が公開されています。<a href="' . h(url('update')) . '">更新の画面へ</a></div>';
}
