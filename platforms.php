<?php
// Platformlar: invoicer'daki platformlar ve Wholex'te olup henüz eklenmemiş (yeni) platformlar.
// Yeni platform: faturalanacaksa para birimi ve ilk (varsayılan) fatura modeli sorulur; faturalanmayacaksa
// (ör. test platformu) "Faturalanmaz" olarak eklenir ve bir daha sorulmaz.
require __DIR__ . '/lib.php';
require __DIR__ . '/store.php';
require __DIR__ . '/auth.php';
$user = requireUser();
require __DIR__ . '/layout.php';

[$wx, $wxError] = wholexOrError();
$new = $wx ? newPlatforms(wholexPlatforms($wx)) : [];
$note = null;
$form = [];  // hatalı gönderilen formun değerleri (org_id => POST)

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['add'])) {
    checkCsrf();
    $orgId = (int)$_POST['org_id'];
    $target = array_values(array_filter($new, fn($p) => (int)$p['id'] === $orgId))[0] ?? null;
    $status = ($_POST['status'] ?? '') === 'ignored' ? 'ignored' : 'active';
    $currency = strtoupper(trim((string)($_POST['currency'] ?? '')));
    [$model, $err] = $status === 'active' ? parseModelForm($_POST) : [null, null];
    if (!$target) {
        $err = 'Platform Wholex\'te bulunamadı ya da zaten eklenmiş.';
    } elseif ($status === 'active' && !validCurrency($currency)) {
        $err = 'Fatura para birimi 3 harfli kod olmalı (ör. EUR).';
    }
    if ($err) {
        $note = ['error', $target ? "{$target['name']}: $err" : $err];
        $form[$orgId] = $_POST;
    } else {
        addPlatform($target, $status, $currency, $model, $user['username']);
        header('Location: platforms.php?added=' . $orgId, true, 303);
        exit;
    }
}
if (isset($_GET['added']) && ($p = platform((int)$_GET['added']))) {
    $note = ['ok', "{$p['name']} eklendi" . ($p['status'] === 'ignored' ? ' (faturalanmaz).' : '.')];
}
if (!$note && isset($_GET['ok'])) {
    $note = ['ok', mb_substr((string)$_GET['ok'], 0, 200)];
}

$list = platforms();
layoutStart('Platformlar', 'platforms');
?>
<div class="page-head"><div><h1>Platformlar</h1>
  <p>Fatura platform (organization) bazında kesilir. Business ID: <?= h(implode(', ', businessIds()) ?: '-') ?></p></div></div>
<?= noticeBox($note) ?>
<?php if ($wxError): ?><div class="notice error">Yeni platform kontrolü yapılamadı: <?= h($wxError) ?></div><?php endif; ?>

<?php if ($new): ?>
<div class="card tbl-card">
  <div class="card-h"><h3>Wholex'te yeni platform (<?= count($new) ?>)</h3></div>
  <p class="empty">Faturalanacaksa para birimini ve varsayılan fatura modelini girin. Platformun yeni oyunları bu modelle önünüze gelir; sonra oyun bazında değiştirebilirsiniz.</p>
  <table class="tbl">
    <thead><tr><th>ID</th><th>Platform</th><th>Durum</th><th>Para birimi</th><th>Model adı</th><th>Tip</th><th>Oran (%)</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($new as $p): $f = $form[(int)$p['id']] ?? []; $fid = 'add-' . (int)$p['id']; ?>
      <tr>
        <td class="num"><?= (int)$p['id'] ?></td>
        <td><?= h($p['name']) ?></td>
        <td><select name="status" form="<?= $fid ?>">
          <option value="active">Faturalanır</option>
          <option value="ignored"<?= ($f['status'] ?? '') === 'ignored' ? ' selected' : '' ?>>Faturalanmaz</option>
        </select></td>
        <td><input name="currency" form="<?= $fid ?>" size="4" maxlength="3" value="<?= h($f['currency'] ?? 'EUR') ?>" style="text-transform:uppercase"></td>
        <td><input name="nickname" form="<?= $fid ?>" size="12" maxlength="32" value="<?= h($f['nickname'] ?? 'Standart') ?>"></td>
        <td><select name="basis" form="<?= $fid ?>">
          <?php foreach (BASIS_LABELS as $k => $l): ?><option value="<?= $k ?>"<?= ($f['basis'] ?? 'ggr') === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
        </select></td>
        <td><input name="rate" form="<?= $fid ?>" size="6" inputmode="decimal" value="<?= h($f['rate'] ?? '') ?>" placeholder="8"></td>
        <td class="r"><button type="submit" name="add" value="1" form="<?= $fid ?>" class="btn small primary">Ekle</button></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php foreach ($new as $p): ?><form method="post" id="add-<?= (int)$p['id'] ?>" hidden><?= csrfField() ?><input type="hidden" name="org_id" value="<?= (int)$p['id'] ?>"></form><?php endforeach; ?>
</div>
<?php elseif ($wx): ?>
<div class="notice ok">Wholex'te eklenmemiş platform yok.</div>
<?php endif; ?>

<div class="card tbl-card">
  <div class="card-h"><h3>Invoicer'daki platformlar</h3></div>
  <?php if (!$list): ?><p class="empty">Henüz platform eklenmedi.</p><?php else: ?>
  <table class="tbl">
    <thead><tr><th>ID</th><th>Platform</th><th>Durum</th><th>Para birimi</th><th>Varsayılan model</th><th class="r">Model sayısı</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($list as $p): ?>
      <tr>
        <td class="num"><?= (int)$p['org_id'] ?></td>
        <td><?= h($p['name']) ?></td>
        <td><?= $p['status'] === 'active' ? 'Faturalanır' : '<span class="tag off">Faturalanmaz</span>' ?></td>
        <td><?= h($p['currency'] ?? '-') ?></td>
        <td><?= $p['default_nickname'] !== null ? h($p['default_nickname']) . ' <span class="muted">· ' . BASIS_LABELS[$p['default_basis']] . ' ' . fmtRate((float)$p['default_rate']) . '</span>' : '-' ?></td>
        <td class="r num"><?= (int)$p['model_count'] ?></td>
        <td class="r"><span class="row-act"><a href="platform.php?id=<?= (int)$p['org_id'] ?>">Düzenle</a></span></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php layoutEnd();
