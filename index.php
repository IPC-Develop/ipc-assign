<?php
// IPC アサイン の入口。画面はすべてこのファイルを通る(?p=ページ名)
define('IPCAS', 1);
require __DIR__ . '/lib/app.php';
app_run();
