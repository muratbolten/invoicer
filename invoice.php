<?php
// Fatura kes: platform + ay seçilir; kontroller (yeni oyun, kur, açık bahis), önizleme (operatör > oyun > para birimi,
// model ara toplamları, toplam) ve "Faturayı kes". Kesimde hesap sunucuda yeniden yapılır ve donmuş olarak kaydedilir.
require __DIR__ . '/lib.php';
require __DIR__ . '/store.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/data.php';
require __DIR__ . '/fx.php';
require __DIR__ . '/calc.php';
$user = requireUser();
require __DIR__ . '/layout.php';

$active = array_values(array_filter(platforms(), fn($p) => $p['status'] === 'active'));
$orgId = (int)($_GET['org'] ?? ($active[0]['org_id'] ?? 0));
$month = validMonth((string)($_GET['month'] ?? '')) ? (string)$_GET['month'] : defaultMonth();
$p = $orgId ? platform($orgId) : null;
$note = null;
$issued = $p ? issuedInvoice($orgId, $month) : null;
$calc = null;
$wxError = null;

if ($p && !$issued && $p['status'] === 'active') {
    [$wx, $wxError] = wholexOrError();
    if ($wx) {
        try {
            $calc = buildInvoice($wx, $p, $month, $user['username']);
        } catch (PDOException $e) {
            error_log('invoicer: fatura hesabı: ' . $e->getMessage());
            $wxError = 'Wholex sorgusu başarısız oldu.';
        }
    }
    if ($calc && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        checkCsrf();
        if ($calc['blocks']) {
            $note = ['error', 'Fatura kesilemedi: ' . implode(' ', $calc['blocks'])];
        } elseif (!$calc['lines']) {
            $note = ['error', 'Bu ay faturalanacak satır yok.'];
        } else {
            try {
                $id = saveInvoice($p, $month, $calc, $user['username']);
                header('Location: invoices.php?id=' . $id . '&ok=' . urlencode('Fatura kesildi.'), true, 303);
                exit;
            } catch (PDOException $e) {
                // Aynı anda başka bir sekmeden kesildiyse benzersiz indeks engeller
                error_log('invoicer: fatura kaydı: ' . $e->getMessage());
                $note = ['error', 'Fatura kaydedilemedi; bu platform ve ay için kesilmiş bir fatura olabilir.'];
            }
        }
    }
}

layoutStart('Fatura kes', 'invoice');
?>
<div class="page-head"><div><h1>Fatura kes</h1>
  <p>Platformun ay faturası: bütün operatörler, o ay trafik yapan oyunlar. Kesilen fatura rakam, oran ve kurlarıyla donar.</p></div></div>

<form method="get" class="card toolbar">
  <label class="field"><span>Platform</span><select name="org">
    <?php foreach ($active as $a): ?><option value="<?= (int)$a['org_id'] ?>"<?= (int)$a['org_id'] === $orgId ? ' selected' : '' ?>><?= h($a['name']) ?> (<?= (int)$a['org_id'] ?>)</option><?php endforeach; ?>
  </select></label>
  <label class="field"><span>Ay</span><input type="month" name="month" value="<?= h($month) ?>"></label>
  <div class="actions"><button type="submit" class="btn primary">Hazırla</button></div>
</form>
<?= noticeBox($note) ?>
<?php if (!$active): ?><div class="notice">Faturalanır platform yok. Önce <a href="platforms.php">Platformlar</a>'dan ekleyin.</div><?php layoutEnd(); exit; endif; ?>
<?php if (!$p || $p['status'] !== 'active'): ?><div class="notice error">Platform faturalanır değil.</div><?php layoutEnd(); exit; endif; ?>
<?php if ($issued): ?>
  <div class="notice"><?= h($p['name']) ?> için <?= h($month) ?> faturası <?= h(str_replace(['T', 'Z'], [' ', ''], $issued['issued_at'])) ?> tarihinde kesildi:
    <strong><?= money((float)$issued['total']) ?> <?= h($issued['currency']) ?></strong>.
    <a href="invoices.php?id=<?= (int)$issued['id'] ?>">Faturayı aç</a>. Yeniden kesmek için önce orada iptal edin.</div>
<?php layoutEnd(); exit; endif; ?>
<?php if ($wxError): ?><div class="notice error">Wholex verisi okunamadı: <?= h($wxError) ?></div><?php layoutEnd(); exit; endif; ?>

<?php if ($calc['fx_error']): ?><div class="notice error"><?= h($calc['fx_error']) ?></div><?php endif; ?>
<?php if ($calc['new_games']): ?>
  <div class="notice error"><?= count($calc['new_games']) ?> yeni oyun onay bekliyor (<?= h(implode(', ', $calc['new_games'])) ?>).
    <a href="games.php?org=<?= $orgId ?>&month=<?= h($month) ?>">Oyunlar'da onaylayın</a>.</div>
<?php endif; ?>
<?php if ($calc['missing_fx']): ?>
  <div class="notice error">Kuru bulunamayan para birimi: <?= h(implode(', ', $calc['missing_fx'])) ?>.
    <a href="rates.php?month=<?= h($month) ?>">Kurlar'da elle girin</a>.</div>
<?php endif; ?>
<?php if ($calc['pending']): $pc = array_sum(array_column($calc['pending'], 'bets')); ?>
  <div class="notice">Bu ay açılıp henüz sonuçlanmamış <?= number_format($pc, 0, ',', '.') ?> bahis var; faturaya girmez.
    Ayrıntı: <a href="games.php?org=<?= $orgId ?>&month=<?= h($month) ?>">Oyunlar</a>. Beklemek isteyebilirsiniz.</div>
<?php endif; ?>

<?php if (!$calc['blocks']): ?>
<?php if (!$calc['lines']): ?><div class="notice">Bu ay faturalanacak satır yok.</div><?php layoutEnd(); exit; endif; ?>
<form method="post" class="card tbl-card">
  <?= csrfField() ?>
  <div class="card-h"><h3><?= h($p['name']) ?> · <?= h($month) ?> · Toplam <?= money($calc['total']) ?> <?= h($p['currency']) ?></h3>
    <button type="submit" class="btn primary" data-confirm="<?= h($p['name'] . ' ' . $month) ?> faturası <?= money($calc['total']) ?> <?= h($p['currency']) ?> olarak kesilsin mi?">Faturayı kes</button></div>
  <table class="tbl">
    <thead><tr><th>Model</th><th>Tip</th><th class="r">Oran</th><th class="r">Satır</th><th class="r">Tutar (<?= h($p['currency']) ?>)</th></tr></thead>
    <tbody>
    <?php foreach ($calc['models'] as $nick => $m): ?>
      <tr><td><?= h($nick) ?></td><td><?= BASIS_LABELS[$m['basis']] ?></td><td class="r num"><?= fmtRate($m['rate']) ?></td>
        <td class="r num"><?= $m['lines'] ?><?= $m['clipped'] ? ' <span class="muted">(' . $m['clipped'] . ($calc['operator_split'] ? ' negatif satır' : ' negatif oyun') . ' → 0)</span>' : '' ?></td>
        <td class="r num"><?= money($m['amount']) ?></td></tr>
    <?php endforeach; ?>
      <tr class="total"><td colspan="4"><strong>Toplam</strong></td><td class="r num"><strong><?= money($calc['total']) ?></strong></td></tr>
    </tbody>
  </table>
  <p class="empty"><?= h(splitLabel($calc['operator_split'])) ?> <a href="platform.php?id=<?= $orgId ?>">Platform ayarı</a></p>
</form>

<div class="card tbl-card">
  <div class="card-h"><h3>Kullanılan kurlar</h3></div>
  <table class="tbl">
    <thead><tr><th>Para birimi</th><th class="r">1 <?= h($p['currency']) ?> =</th><th>Kaynak</th></tr></thead>
    <tbody>
    <?php foreach ($calc['fx'] as $c => $f): ?>
      <tr><td><?= h($c) ?></td><td class="r num"><?= $c === $p['currency'] ? '1' : fmtFx($f['rate']) ?></td><td><?= h(fxSourceLabel($f['source'], $f['days'])) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php require __DIR__ . '/invoice_lines.php'; renderInvoiceLines($calc['lines'], $p['currency']); ?>
<?php endif; ?>
<?php layoutEnd(['assets/confirm.js', 'assets/lines.js']);
