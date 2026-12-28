<?php
// Kurlar: seçilen ayın kayıtlı kurları (Frankfurter'den çekilen ya da elle girilen). Faturada gereken kurlar fatura
// kesilirken kendiliğinden çekilir; burada bakılır, elle düzeltilir ya da elle kur silinip Frankfurter'e dönülür.
require __DIR__ . '/lib.php';
require __DIR__ . '/store.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/data.php';
require __DIR__ . '/fx.php';
$user = requireUser();
require __DIR__ . '/layout.php';

$month = validMonth((string)($_GET['month'] ?? '')) ? (string)$_GET['month'] : defaultMonth();
$self = 'rates.php?month=' . $month;
$note = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    checkCsrf();
    $base = strtoupper(trim((string)($_POST['base'] ?? '')));
    $quote = strtoupper(trim((string)($_POST['quote'] ?? '')));
    if (!validCurrency($base) || !validCurrency($quote) || $base === $quote) {
        $note = ['error', 'Para birimleri 3 harfli ve farklı olmalı (ör. EUR → TRY).'];
    } elseif (isset($_POST['delete'])) {
        store()->prepare('DELETE FROM fx_rates WHERE month = ? AND base = ? AND quote = ?')->execute([$month, $base, $quote]);
        logChange($user['username'], 'fx_rate', null, 'delete', ['month' => $month, 'base' => $base, 'quote' => $quote]);
        header('Location: ' . $self . '&ok=' . urlencode("$base → $quote silindi; gerektiğinde Frankfurter'den yeniden çekilir."), true, 303);
        exit;
    } elseif (isset($_POST['fetch'])) {
        $r = monthRates($month, $base, [$quote], $user['username']);
        $note = isset($r['rates'][$quote]) ? ['ok', "$base → $quote: " . fmtFx($r['rates'][$quote]['rate']) . " ({$r['rates'][$quote]['source']})"]
            : ['error', $r['error'] ?? "$base → $quote kuru Frankfurter'de bulunamadı; elle girin."];
    } elseif (($rate = parseFx((string)($_POST['rate'] ?? ''))) === null) {
        $note = ['error', 'Kur 0\'dan büyük bir sayı olmalı (ör. 55,4297).'];
    } else {
        saveRate($month, $base, $quote, $rate, 'manual', $user['username']);
        header('Location: ' . $self . '&ok=' . urlencode("$base → $quote elle kaydedildi."), true, 303);
        exit;
    }
}
if (!$note && isset($_GET['ok'])) {
    $note = ['ok', mb_substr((string)$_GET['ok'], 0, 200)];
}
$rates = storedRates($month);

layoutStart('Kurlar', 'rates');
?>
<div class="page-head"><div><h1>Kurlar</h1>
  <p>Fatura ayının ortalama kuru: 1 fatura para birimi = kur × diğer para birimi. Kaynak Frankfurter (sağlayıcılar harmanlanmış, aylık ortalama).</p></div></div>
<form method="get" class="card toolbar">
  <label class="field"><span>Ay</span><input type="month" name="month" value="<?= h($month) ?>"></label>
  <div class="actions"><button type="submit" class="btn primary">Göster</button></div>
</form>
<?= noticeBox($note) ?>

<div class="card tbl-card">
  <div class="card-h"><h3><?= h($month) ?> kurları</h3></div>
  <?php if (!$rates): ?><p class="empty">Bu ay için kayıtlı kur yok. Fatura kesilirken gerekenler kendiliğinden çekilir.</p><?php else: ?>
  <table class="tbl">
    <thead><tr><th>Fatura para birimi</th><th>Para birimi</th><th class="r">Kur</th><th>Kaynak</th><th>Güncelleyen</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rates as $r): ?>
      <tr><td><?= h($r['base']) ?></td><td><?= h($r['quote']) ?></td><td class="r num"><?= fmtFx((float)$r['rate']) ?></td>
        <td><?= $r['source'] === 'manual' ? '<span class="tag admin">Elle</span>' : 'Frankfurter' ?></td>
        <td class="muted"><?= h($r['updated_by']) ?> · <?= h(str_replace(['T', 'Z'], [' ', ''], $r['updated_at'])) ?></td>
        <td class="r"><form method="post" class="row-act"><?= csrfField() ?><input type="hidden" name="base" value="<?= h($r['base']) ?>"><input type="hidden" name="quote" value="<?= h($r['quote']) ?>">
          <button type="submit" name="delete" value="1" data-confirm="<?= h($r['base'] . ' → ' . $r['quote']) ?> kuru silinsin mi?">Sil</button></form></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<form method="post" class="card form-card stack">
  <h3>Kur ekle / düzelt</h3>
  <?= csrfField() ?>
  <label class="field"><span>Fatura para birimi</span><input name="base" maxlength="3" value="EUR" style="text-transform:uppercase"></label>
  <label class="field"><span>Para birimi</span><input name="quote" maxlength="3" placeholder="TRY" style="text-transform:uppercase"></label>
  <label class="field"><span>Kur</span><input name="rate" inputmode="decimal" placeholder="55,4297"></label>
  <p class="help muted">Elle girilen kur Frankfurter'in yerine geçer. Kur boşken "Frankfurter'den çek" ayın ortalamasını getirir.</p>
  <button type="submit" class="btn primary">Elle kaydet</button>
  <button type="submit" name="fetch" value="1" class="btn">Frankfurter'den çek</button>
</form>
<?php layoutEnd(['assets/confirm.js']);
