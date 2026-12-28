<?php
// Giriş sayfası. Başarılı girişte ?next ile gelinen sayfaya (yalnızca bu sitedeki), yoksa Platformlar'a.
require __DIR__ . '/lib.php';
require __DIR__ . '/store.php';
require __DIR__ . '/auth.php';

header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
$next = (string)($_POST['next'] ?? $_GET['next'] ?? '');
$next = safeNext($next) ? $next : 'platforms.php';
$error = '';
$username = '';

if (currentUser()) {
    header('Location: ' . $next, true, 303);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    checkCsrf();
    $username = trim((string)($_POST['username'] ?? ''));
    $result = attemptLogin($username, (string)($_POST['password'] ?? ''));
    if (is_array($result)) {
        header('Location: ' . $next, true, 303);
        exit;
    }
    $error = $result;
}
?><!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex">
<title>Giriş · Invoicer</title>
<script>try { var t = localStorage.getItem('theme'); if (t) document.documentElement.dataset.theme = t; } catch (e) {}</script>
<link rel="stylesheet" href="<?= asset('assets/app.css') ?>">
</head>
<body>
<div class="auth-wrap">
  <form method="post" class="card auth-card stack" autocomplete="on">
    <div class="brand"><span class="logo">I</span>Invoicer <small><?= h($config['brand'] ?? '') ?></small></div>
    <?php if ($error): ?><div class="notice error" role="alert"><?= h($error) ?></div><?php endif; ?>
    <?= csrfField() ?>
    <input type="hidden" name="next" value="<?= h($next) ?>">
    <label class="field"><span>Kullanıcı</span><input name="username" autocomplete="username" autocapitalize="none" spellcheck="false" required value="<?= h($username) ?>" <?= $username === '' ? 'autofocus' : '' ?>></label>
    <label class="field"><span>Parola</span><input name="password" type="password" autocomplete="current-password" required <?= $username !== '' ? 'autofocus' : '' ?>></label>
    <button type="submit" class="btn primary">Giriş</button>
  </form>
</div>
</body>
</html>
