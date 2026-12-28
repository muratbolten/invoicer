<?php
// Platform oyunları: platformun faturalanan oyunları ve bağlı oldukları fatura modeli; seçilen ayda trafik yapıp
// henüz listede olmayan (yeni) oyunlar platformun varsayılan modeliyle onaya gelir. Ayın açık bahisleri ve
// dahil edilmeyen (kolonları eksik) bahis tabloları bilgi olarak gösterilir.
require __DIR__ . '/lib.php';
require __DIR__ . '/store.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/data.php';
$user = requireUser();
require __DIR__ . '/layout.php';

$active = array_values(array_filter(platforms(), fn($p) => $p['status'] === 'active'));
$orgId = (int)($_GET['org'] ?? ($active[0]['org_id'] ?? 0));
$month = validMonth((string)($_GET['month'] ?? '')) ? (string)$_GET['month'] : defaultMonth();
$p = $orgId ? platform($orgId) : null;
$note = null;
$self = 'games.php?org=' . $orgId . '&month=' . $month;

if ($p && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    checkCsrf();
    $models = $_POST['model'] ?? [];
    $names = $_POST['name'] ?? [];
    $games = [];
    foreach (is_array($models) ? $models : [] as $gid => $mid) {
        $games[(int)$gid] = ['model_id' => (int)$mid, 'name' => mb_substr((string)($names[$gid] ?? "#$gid"), 0, 255)];
    }
    try {
        $n = savePlatformGames($orgId, $games, $user['username']);
        header('Location: ' . $self . '&ok=' . urlencode(isset($_POST['approve']) ? "$n yeni oyun eklendi." : "$n oyunun modeli değişti."), true, 303);
        exit;
    } catch (InvalidArgumentException $e) {
        $note = ['error', $e->getMessage()];
    }
}
if (!$note && isset($_GET['ok'])) {
    $note = ['ok', mb_substr((string)$_GET['ok'], 0, 200)];
}

$wxError = null;
$rows = $pending = $skipped = [];
$queried = false;
if ($p && $p['status'] === 'active') {
    [$wx, $wxError] = wholexOrError();
    if ($wx) {
        ['rows' => $rows, 'skipped' => $skipped] = monthRows($wx, $orgId, $month);
        $pending = pendingBets($wx, $orgId, $month);
        $queried = true;
    }
}
$known = $p ? platformGames($orgId) : [];
$models = $p ? billingModels($orgId) : [];
$traffic = [];  // game_id => [sell, ggr] (tüm para birimleri; yalnızca bilgi, para birimleri karışık)
foreach ($rows as $r) {
    $t = &$traffic[(int)$r['game_id']];
    $t['bets'] = ($t['bets'] ?? 0) + (int)$r['bets'];
    $t['currencies'][$r['currency']] = true;
}
unset($t);
$newGames = array_diff_key(rowGames($rows), $known);

function modelSelect(array $models, int $gameId, int $selected): string {
    $o = '';
    foreach ($models as $m) {
        $o .= '<option value="' . (int)$m['id'] . '"' . ((int)$m['id'] === $selected ? ' selected' : '') . '>'
            . h($m['nickname']) . ' · ' . BASIS_LABELS[$m['basis']] . ' ' . fmtRate((float)$m['rate']) . '</option>';
    }
    return '<select name="model[' . $gameId . ']">' . $o . '</select>';
}

layoutStart('Oyunlar', 'games');
?>
<div class="page-head"><div><h1>Platform oyunları</h1>
  <p>Oyunlar bir fatura modeline bağlıdır. Yeni oyun platformun varsayılan modeliyle önünüze gelir.</p></div></div>

<form method="get" class="card toolbar">
  <label class="field"><span>Platform</span><select name="org">
    <?php foreach ($active as $a): ?><option value="<?= (int)$a['org_id'] ?>"<?= (int)$a['org_id'] === $orgId ? ' selected' : '' ?>><?= h($a['name']) ?> (<?= (int)$a['org_id'] ?>)</option><?php endforeach; ?>
  </select></label>
  <label class="field"><span>Ay</span><input type="month" name="month" value="<?= h($month) ?>"></label>
  <div class="actions"><button type="submit" class="btn primary">Göster</button></div>
</form>
<?= noticeBox($note) ?>
<?php if (!$active): ?><div class="notice">Faturalanır platform yok. Önce <a href="platforms.php">Platformlar</a>'dan ekleyin.</div><?php layoutEnd(); exit; endif; ?>
<?php if (!$p || $p['status'] !== 'active'): ?><div class="notice error">Platform faturalanır değil.</div><?php layoutEnd(); exit; endif; ?>
<?php if ($wxError): ?><div class="notice error">Wholex verisi okunamadı: <?= h($wxError) ?></div><?php endif; ?>

<?php if ($newGames): ?>
<form method="post" class="card tbl-card">
  <?= csrfField() ?>
  <div class="card-h"><h3><?= h($month) ?> ayında yeni oyun (<?= count($newGames) ?>)</h3>
    <button type="submit" name="approve" value="1" class="btn small primary">Onayla ve ekle</button></div>
  <p class="empty">Bu oyunlar <?= h($month) ?> ayında trafik yapmış ama listede yok. Modeli gerekirse değiştirip onaylayın.</p>
  <table class="tbl">
    <thead><tr><th>Oyun ID</th><th>Oyun</th><th class="r">Bahis</th><th>Para birimleri</th><th>Model</th></tr></thead>
    <tbody>
    <?php foreach ($newGames as $gid => $name): ?>
      <tr><td class="num"><?= (int)$gid ?></td><td><?= h($name) ?><input type="hidden" name="name[<?= (int)$gid ?>]" value="<?= h($name) ?>"></td>
        <td class="r num"><?= number_format($traffic[$gid]['bets'] ?? 0, 0, ',', '.') ?></td>
        <td><?= h(implode(', ', array_keys($traffic[$gid]['currencies'] ?? []))) ?></td>
        <td><?= modelSelect($models, (int)$gid, (int)$p['default_model_id']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</form>
<?php elseif (!$wxError): ?>
<div class="notice ok"><?= h($month) ?> ayında listede olmayan oyun yok.</div>
<?php endif; ?>

<form method="post" class="card tbl-card">
  <?= csrfField() ?>
  <div class="card-h"><h3><?= h($p['name']) ?> oyunları (<?= count($known) ?>)</h3>
    <?php if ($known): ?><button type="submit" name="save" value="1" class="btn small">Kaydet</button><?php endif; ?></div>
  <?php if (!$known): ?><p class="empty">Henüz oyun yok.</p><?php else: ?>
  <table class="tbl">
    <thead><tr><th>Oyun ID</th><th>Oyun</th><th class="r"><?= h($month) ?> bahis</th><th>Model</th></tr></thead>
    <tbody>
    <?php foreach ($known as $gid => $g): ?>
      <tr><td class="num"><?= (int)$gid ?></td><td><?= h($g['game_name']) ?><input type="hidden" name="name[<?= (int)$gid ?>]" value="<?= h($g['game_name']) ?>"></td>
        <td class="r num"><?= isset($traffic[$gid]) ? number_format($traffic[$gid]['bets'], 0, ',', '.') : '<span class="muted">-</span>' ?></td>
        <td><?= modelSelect($models, (int)$gid, (int)$g['model_id']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</form>

<?php if ($pending): ?>
<div class="card tbl-card">
  <div class="card-h"><h3><?= h($month) ?> ayında sonuçlanmamış bahisler</h3></div>
  <p class="empty">Sonucu won, lost, cancelled ya da rollback olmayan bahisler. Bunlar faturaya girmez. Bahis oluşturulduğu aya sayılır: "pending" olanlar fatura kesilmeden sonuçlanırsa bu ayın faturasına girer, sonra sonuçlanırsa hiçbir faturaya girmez.</p>
  <table class="tbl">
    <thead><tr><th>Tablo</th><th>Sonuç</th><th>Para birimi</th><th class="r">Adet</th><th class="r">Tutar</th></tr></thead>
    <tbody>
    <?php foreach ($pending as $r): ?>
      <tr><td><?= h($r['bet_table']) ?></td><td><?= h($r['result']) ?></td><td><?= h($r['currency']) ?></td>
        <td class="r num"><?= number_format((int)$r['bets'], 0, ',', '.') ?></td><td class="r num"><?= number_format((float)$r['sell'], 2, ',', '.') ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php elseif ($queried): ?>
<?= noticeBox(['ok', "$month ayında sonuçlanmamış bahis yok."]) ?>
<?php endif; ?>

<?php if ($skipped): ?>
<div class="card tbl-card">
  <div class="card-h"><h3>Dahil edilmeyen tablolar</h3></div>
  <p class="empty">Adı _bets ile bitiyor ama gereken kolonlar yok. Yeni bir provider'ın bahis tablosuysa haber verin.</p>
  <table class="tbl"><thead><tr><th>Tablo</th><th>Eksik kolonlar</th></tr></thead><tbody>
  <?php foreach ($skipped as $t => $miss): ?><tr><td><?= h($t) ?></td><td><?= h(implode(', ', $miss)) ?></td></tr><?php endforeach; ?>
  </tbody></table>
</div>
<?php endif; ?>
<?php layoutEnd();
