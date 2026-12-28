<?php
// Kurlar: seçilen ayın kayıtlı kurları (Frankfurter, yedek currency-api ya da elle). Faturada gereken kurlar fatura
// kesilirken kendiliğinden çekilir; burada bakılır, elle düzeltilir ya da elle kur silinip otomatiğe dönülür.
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
    if (isset($_POST['fetch_all'])) {
        // Ayın para birimleri için, kullanılan her fatura para biriminden eksik kurları çek
        $cur = array_map(fn($c) => strtoupper(trim($c)), (array)($_POST['cur'] ?? []));
        $cur = array_values(array_filter($cur, 'validCurrency'));
        $got = $miss = 0;
        $err = null;
        foreach (invoiceBases() as $b) {
            $r = monthRates($month, $b, $cur, $user['username']);
            $got += count($r['rates']) - 1;
            $miss += count($r['missing']);
            $err ??= $r['error'];
        }
        $note = $err ? ['error', $err] : ($miss ? ['error', "$miss kur Frankfurter'de de currency-api'de de bulunamadı; aşağıda \"yok\" görünenleri elle girin."]
            : ['ok', 'Ayın bütün kurları hazır.']);
    } elseif (!validCurrency($base) || !validCurrency($quote) || $base === $quote) {
        $note = ['error', 'Para birimleri 3 harfli ve farklı olmalı (ör. EUR → TRY).'];
    } elseif (isset($_POST['delete'])) {
        store()->prepare('DELETE FROM fx_rates WHERE month = ? AND base = ? AND quote = ?')->execute([$month, $base, $quote]);
        logChange($user['username'], 'fx_rate', null, 'delete', ['month' => $month, 'base' => $base, 'quote' => $quote]);
        header('Location: ' . $self . '&ok=' . urlencode("$base → $quote silindi; gerektiğinde yeniden çekilir."), true, 303);
        exit;
    } elseif (isset($_POST['fetch'])) {
        $r = monthRates($month, $base, [$quote], $user['username']);
        $note = isset($r['rates'][$quote]) ? ['ok', "$base → $quote: " . fmtFx($r['rates'][$quote]['rate']) . " ({$r['rates'][$quote]['source']})"]
            : ['error', $r['error'] ?? "$base → $quote kuru Frankfurter'de de currency-api'de de bulunamadı; elle girin."];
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
$bases = invoiceBases();
$have = [];  // base => quote => row
foreach ($rates as $r) {
    $have[$r['base']][$r['quote']] = $r;
}
$currencies = [];
[$wx, $wxError] = wholexOrError();
if ($wx) {
    try {
        $currencies = monthCurrencies($wx, $month);
    } catch (PDOException $e) {
        error_log('invoicer: para birimleri: ' . $e->getMessage());
        $wxError = 'Ayın para birimleri okunamadı.';
    }
}
$missingCount = 0;
foreach ($currencies as $c => $_) {
    foreach ($bases as $b) {
        if ($c !== $b && !isset($have[$b][$c])) {
            $missingCount++;
        }
    }
}

layoutStart('Kurlar', 'rates');
?>
<div class="page-head"><div><h1>Kurlar</h1>
  <p>Fatura ayının ortalama kuru: 1 fatura para birimi = kur × diğer para birimi. Kaynak Frankfurter (aylık ortalama); orada olmayanlar currency-api (github.com/fawazahmed0/exchange-api, günlük kurların ortalaması).</p></div></div>
<form method="get" class="card toolbar">
  <label class="field"><span>Ay</span><input type="month" name="month" value="<?= h($month) ?>"></label>
  <div class="actions"><button type="submit" class="btn primary">Göster</button></div>
</form>
<?= noticeBox($note) ?>
<?php if ($wxError): ?><?= noticeBox(['error', 'Wholex verisi okunamadı: ' . $wxError]) ?><?php endif; ?>

<?php if ($wx && !$wxError): ?>
<form method="post" class="card tbl-card">
  <?= csrfField() ?>
  <div class="card-h"><h3><?= h($month) ?> ayında kullanılan para birimleri (<?= count($currencies) ?>)</h3>
    <?php if ($missingCount): ?><button type="submit" name="fetch_all" value="1" class="btn primary">Eksik <?= $missingCount ?> kuru çek</button><?php endif; ?></div>
  <p class="empty">Bütün platformlarda won/lost bahis yapılan para birimleri (FUN hariç). Kur sütunları, platformların fatura para birimleri.</p>
  <?php if (!$currencies): ?><p class="empty">Bu ay bahis yok.</p><?php else: ?>
  <table class="tbl">
    <thead><tr><th>Para birimi</th><th class="r">Bahis</th><th class="r">Ciro</th>
      <?php foreach ($bases as $b): ?><th class="r">1 <?= h($b) ?> =</th><?php endforeach; ?></tr></thead>
    <tbody>
    <?php foreach ($currencies as $c => $v): ?>
      <tr><td><?= h($c) ?><input type="hidden" name="cur[]" value="<?= h($c) ?>"></td>
        <td class="r num"><?= number_format($v['bets'], 0, ',', '.') ?></td><td class="r num"><?= number_format($v['sell'], 2, ',', '.') ?></td>
        <?php foreach ($bases as $b): $r = $have[$b][$c] ?? null; ?>
          <td class="r num"><?php if ($c === $b): ?>1<?php elseif ($r): ?><?= fmtFx((float)$r['rate']) ?><?= $r['source'] === 'manual' ? ' <span class="tag admin">Elle</span>' : ($r['source'] === 'currency-api' ? ' <span class="tag">currency-api</span>' : '') ?><?php else: ?><span class="tag off">yok</span><?php endif; ?></td>
        <?php endforeach; ?></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</form>
<?php endif; ?>

<div class="card tbl-card">
  <div class="card-h"><h3><?= h($month) ?> kurları</h3></div>
  <?php if (!$rates): ?><p class="empty">Bu ay için kayıtlı kur yok. Fatura kesilirken gerekenler kendiliğinden çekilir.</p><?php else: ?>
  <table class="tbl">
    <thead><tr><th>Fatura para birimi</th><th>Para birimi</th><th class="r">Kur</th><th>Kaynak</th><th>Güncelleyen</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rates as $r): ?>
      <tr><td><?= h($r['base']) ?></td><td><?= h($r['quote']) ?></td><td class="r num"><?= fmtFx((float)$r['rate']) ?></td>
        <td><?= match ($r['source']) { 'manual' => '<span class="tag admin">Elle</span>', 'currency-api' => 'currency-api (' . (int)$r['days'] . ' gün ort.)', default => 'Frankfurter' } ?></td>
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
  <p class="help muted">Elle girilen kur otomatiğin yerine geçer. "Otomatik çek" ayın ortalamasını önce Frankfurter'den, yoksa currency-api'den (günlük kurların ortalaması) getirir.</p>
  <button type="submit" class="btn primary">Elle kaydet</button>
  <button type="submit" name="fetch" value="1" class="btn">Otomatik çek</button>
</form>
<?php layoutEnd(['assets/confirm.js']);
