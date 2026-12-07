<?php
// 配布用の ZIP と SHA-256 を作る:php tools/build-release.php
// 利用者のデータ(data/ の中身)と lib/config.php は含めない
$root = dirname(__DIR__);
$src = file_get_contents($root . '/lib/app.php');
preg_match("/define\('APP_VERSION', '([\d.]+)'\)/", $src, $m) or exit("版が見つかりません\n");
$ver = $m[1];
@mkdir($root . '/dist');
$zipFile = $root . '/dist/ipc-assign-' . $ver . '.zip';
@unlink($zipFile);
$z = new ZipArchive();
$z->open($zipFile, ZipArchive::CREATE) or exit("ZIP を作れません\n");
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$n = 0;
foreach ($it as $f) {
    $rel = str_replace(DIRECTORY_SEPARATOR, '/', substr($f->getPathname(), strlen($root) + 1));
    if (!$f->isFile()) { continue; }
    if (preg_match('~^(\.git/|dist/|tools/|\.gitignore$|lib/config\.php$)~', $rel)) { continue; }
    if (strpos($rel, 'data/') === 0 && $rel !== 'data/.htaccess') { continue; }
    $z->addFile($f->getPathname(), 'ipc-assign/' . $rel);
    $n++;
}
$z->close();
$hash = hash_file('sha256', $zipFile);
file_put_contents($zipFile . '.sha256', $hash . '  ' . basename($zipFile) . "\n");
echo "dist/ipc-assign-$ver.zip ($n files)\nsha256: $hash\n";
