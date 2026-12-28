<?php
// Ortak çerçeve (reporter'ın arayüzü): üst çubuk, telefonda alt menü, açık/koyu tema. Stil: assets/app.css.
// Kullanım: layoutStart('Başlık', 'platforms'); ...; layoutEnd();
// Menü öğeleri: [etiket, adres, kısa ad (telefon), ikon]

const NAV_ITEMS = [
    'invoice' => ['Fatura kes', 'invoice.php', 'Fatura', '<path d="M6 2h9l5 5v15H6z"/><path d="M14 2v6h6M9 13h8M9 17h8"/>'],
    'invoices' => ['Faturalar', 'invoices.php', 'Faturalar', '<path d="M4 6h16M4 12h16M4 18h10"/>'],
    'platforms' => ['Platformlar', 'platforms.php', 'Platformlar', '<rect x="3" y="4" width="18" height="6" rx="1.5"/><rect x="3" y="14" width="18" height="6" rx="1.5"/>'],
    'games' => ['Oyunlar', 'games.php', 'Oyunlar', '<circle cx="8" cy="12" r="3"/><path d="M15 9h4M17 7v4"/><rect x="2" y="5" width="20" height="14" rx="4"/>'],
    'rates' => ['Kurlar', 'rates.php', 'Kurlar', '<path d="M4 7h13l-3-3M20 17H7l3 3"/>'],
];
const ACCOUNT_ICON = '<circle cx="12" cy="8" r="4"/><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6"/>';

function navIcon(string $paths): string {
    return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
        . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths . '</svg>';
}

function brandLabel(): string {
    global $config;
    return (string)($config['brand'] ?? '');
}

function layoutStart(string $title, string $active): void {
    $tabs = '';
    $bottom = '';
    $user = currentUser();
    foreach (NAV_ITEMS as $key => [$label, $href, $short, $icon]) {
        $cls = $key === $active ? ' class="active" aria-current="page"' : '';
        $tabs .= "<a href=\"$href\"$cls>$label</a>";
        $bottom .= "<a href=\"$href\"$cls>" . navIcon($icon) . "<span>$short</span></a>";
    }
    ?><!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="format-detection" content="telephone=no, date=no, email=no, address=no">
<meta name="robots" content="noindex">
<title><?= h($title) ?> · Invoicer</title>
<script>try { var t = localStorage.getItem('theme'); if (t) document.documentElement.dataset.theme = t; } catch (e) {}</script>
<link rel="stylesheet" href="<?= asset('assets/app.css') ?>">
</head>
<body>
<header class="topbar"><div class="topbar-in">
  <a class="brand" href="platforms.php"><span class="logo">I</span>Invoicer <small><?= h(brandLabel()) ?></small></a>
  <nav class="tabs"><?= $tabs ?></nav>
  <div class="top-right">
    <?php if ($dbInfo = $GLOBALS['wholexDb'] ?? null): $dbNo = $dbInfo['index'] + 1; ?>
      <span class="db-lamp db-<?= $dbInfo['primary'] ? 'primary' : $dbInfo['index'] ?>" title="Wholex DB <?= $dbNo ?>/<?= $dbInfo['count'] ?>: <?= h($dbInfo['host']) ?> (<?= $dbInfo['primary'] ? 'PRIMARY' : 'replica' ?>)"><i></i><span>DB<?= $dbNo ?></span></span>
    <?php endif; ?>
    <?php if ($user): ?><a class="user-btn<?= $active === 'account' ? ' active' : '' ?>" href="account.php" title="Hesabım: parola, çıkış"><?= navIcon(ACCOUNT_ICON) ?><span><?= h($user['username']) ?></span></a><?php endif; ?>
    <button type="button" class="icon-btn" id="theme-toggle" title="Açık / koyu tema" aria-label="Açık / koyu tema"><?= navIcon('<path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/>') ?></button>
  </div>
</div></header>
<main>
<?php
    $GLOBALS['layoutBottomNav'] = $bottom;
}

function layoutEnd(array $scripts = []): void {
    ?>
</main>
<nav class="bottom-nav"><?= $GLOBALS['layoutBottomNav'] ?? '' ?></nav>
<script src="<?= asset('assets/app.js') ?>"></script>
<?php foreach ($scripts as $s): ?>
<script src="<?= asset($s) ?>"></script>
<?php endforeach; ?>
</body>
</html>
<?php
}

function noticeBox(?array $note): string {
    return $note ? '<div class="notice ' . h($note[0]) . '" role="status">' . h($note[1]) . '</div>' : '';
}
