<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

// The app itself: the page from app/app.html plus the connector to api.php.

$u   = require_login();
$cfg = ['csrf' => csrf(), 'user' => ['id' => (string)$u['id'], 'name' => $u['name'], 'email' => $u['email']]];
header('Cache-Control: no-store');
?><!doctype html>
<html lang="sr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<style>:root{color-scheme:light;padding-top:env(safe-area-inset-top,0px);padding-bottom:env(safe-area-inset-bottom,0px)}body{margin:0;font:14px/1.4 system-ui,-apple-system,"Segoe UI",sans-serif}img{max-width:100%}[hidden]{display:none!important}</style>
<script>window.PAUSAL = <?= json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;</script>
<script src="assets/shim.js?v=<?= filemtime(__DIR__ . '/assets/shim.js') ?>"></script>
</head>
<body>
<?php readfile(__DIR__ . '/app/app.html'); ?>
</body>
</html>
