<?php
// Faturalar: kesilen faturaların listesi; ?id= ile tek fatura (donmuş satırlar, model ara toplamları, kullanılan kurlar),
// muhasebe fatura no, Excel/PDF indirme ve iptal (iptal edilen kayıtta kalır, platform + ay yeniden kesilebilir).
require __DIR__ . '/lib.php';
require __DIR__ . '/store.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/fx.php';
require __DIR__ . '/calc.php';
require __DIR__ . '/invoice_lines.php';
$user = requireUser();
require __DIR__ . '/layout.php';

$id = (int)($_GET['id'] ?? 0);
$inv = $id ? invoice($id) : null;
if ($id && !$inv) {
    http_response_code(404);
    exit('Fatura bulunamadı.');
}
$note = null;

if ($inv && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    checkCsrf();
    $db = store();
    $back = fn(string $m) => header('Location: invoices.php?id=' . $id . '&ok=' . urlencode($m), true, 303);
    if (isset($_POST['accounting'])) {
        $no = mb_substr(trim((string)($_POST['accounting_no'] ?? '')), 0, 100);
        $db->prepare('UPDATE invoices SET accounting_no = ? WHERE id = ?')->execute([$no !== '' ? $no : null, $id]);
        logChange($user['username'], 'invoice', $id, 'accounting_no', ['old' => $inv['accounting_no'], 'new' => $no]);
        $back('Muhasebe fatura no kaydedildi.');
        exit;
    }
    if (isset($_POST['cancel']) && $inv['status'] === 'issued') {
        $reason = mb_substr(trim((string)($_POST['reason'] ?? '')), 0, 500);
        if ($reason === '') {
            $note = ['error', 'İptal nedeni yazın.'];
        } else {
            $db->prepare("UPDATE invoices SET status = 'cancelled', cancelled_at = strftime('%Y-%m-%dT%H:%M:%SZ', 'now'),
                cancelled_by = ?, cancel_reason = ? WHERE id = ?")->execute([$user['username'], $reason, $id]);
            logChange($user['username'], 'invoice', $id, 'cancel', ['reason' => $reason]);
            $back('Fatura iptal edildi; bu platform ve ay yeniden kesilebilir.');
            exit;
        }
    }
}
if (!$note && isset($_GET['ok'])) {
    $note = ['ok', mb_substr((string)$_GET['ok'], 0, 200)];
}
$ts = fn(?string $t) => h(str_replace(['T', 'Z'], [' ', ''], (string)$t));

if (!$inv):
    $list = invoices();
    layoutStart('Faturalar', 'invoices');
?>
<div class="page-head"><div><h1>Faturalar</h1><p>Kesilen faturalar. Ek dosyalar (Excel, PDF) faturanın donmuş hâlinden üretilir.</p></div></div>
<?= noticeBox($note) ?>
<div class="card tbl-card">
  <?php if (!$list): ?><p class="empty">Henüz fatura yok. <a href="invoice.php">Fatura kes</a>.</p><?php else: ?>
  <table class="tbl">
    <thead><tr><th>Ay</th><th>Platform</th><th class="r">Toplam</th><th>Durum</th><th>Muhasebe no</th><th>Kesen</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($list as $i): ?>
      <tr<?= $i['status'] === 'cancelled' ? ' class="muted"' : '' ?>><td><?= h($i['month']) ?></td><td><?= h($i['org_name']) ?> <span class="muted"><?= (int)$i['org_id'] ?></span></td>
        <td class="r num"><?= money((float)$i['total']) ?> <?= h($i['currency']) ?></td>
        <td><?= $i['status'] === 'issued' ? '<span class="tag admin">Kesildi</span>' : '<span class="tag off">İptal</span>' ?></td>
        <td><?= h($i['accounting_no'] ?? '') ?></td><td class="muted"><?= h($i['issued_by']) ?> · <?= $ts($i['issued_at']) ?></td>
        <td class="r"><span class="row-act"><a class="btn" href="invoices.php?id=<?= (int)$i['id'] ?>">Aç</a>
          <a class="btn" href="export.php?id=<?= (int)$i['id'] ?>&fmt=xlsx">Excel</a><a class="btn" href="export.php?id=<?= (int)$i['id'] ?>&fmt=pdf">PDF</a></span></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php
    layoutEnd();
    exit;
endif;

$sum = json_decode($inv['summary'], true) ?: [];
$lines = invoiceLines($id);
layoutStart($inv['org_name'] . ' ' . $inv['month'], 'invoices');
?>
<div class="page-head"><div><h1><?= h($inv['org_name']) ?> · <?= h($inv['month']) ?></h1>
  <p><a href="invoices.php">Faturalar</a> · Kesen <?= h($inv['issued_by']) ?>, <?= $ts($inv['issued_at']) ?> UTC</p></div>
  <div class="actions"><a class="btn primary" href="export.php?id=<?= $id ?>&fmt=xlsx">Excel indir</a> <a class="btn primary" href="export.php?id=<?= $id ?>&fmt=pdf">PDF indir</a></div></div>
<?= noticeBox($note) ?>
<?php if ($inv['status'] === 'cancelled'): ?>
  <div class="notice error">Bu fatura iptal edildi: <?= h($inv['cancelled_by']) ?>, <?= $ts($inv['cancelled_at']) ?>. Neden: <?= h($inv['cancel_reason']) ?></div>
<?php endif; ?>

<div class="card tbl-card">
  <div class="card-h"><h3>Toplam <?= money((float)$inv['total']) ?> <?= h($inv['currency']) ?></h3></div>
  <table class="tbl">
    <thead><tr><th>Model</th><th>Tip</th><th class="r">Oran</th><th class="r">Satır</th><th class="r">Tutar (<?= h($inv['currency']) ?>)</th></tr></thead>
    <tbody>
    <?php foreach ($sum['models'] ?? [] as $nick => $m): ?>
      <tr><td><?= h($nick) ?></td><td><?= BASIS_LABELS[$m['basis']] ?? h($m['basis']) ?></td><td class="r num"><?= fmtRate((float)$m['rate']) ?></td>
        <td class="r num"><?= (int)$m['lines'] ?></td><td class="r num"><?= money((float)$m['amount']) ?></td></tr>
    <?php endforeach; ?>
      <tr class="total"><td colspan="4"><strong>Toplam</strong></td><td class="r num"><strong><?= money((float)$inv['total']) ?></strong></td></tr>
    </tbody>
  </table>
  <p class="empty"><?= h(splitLabel((int)($sum['operator_split'] ?? 1))) ?></p>
</div>

<div class="card tbl-card">
  <div class="card-h"><h3>Kullanılan kurlar</h3></div>
  <table class="tbl">
    <thead><tr><th>Para birimi</th><th class="r">1 <?= h($inv['currency']) ?> =</th><th>Kaynak</th></tr></thead>
    <tbody>
    <?php foreach ($sum['fx'] ?? [] as $c => $f): ?>
      <tr><td><?= h($c) ?></td><td class="r num"><?= $c === $inv['currency'] ? '1' : fmtFx((float)$f['rate']) ?></td><td><?= h(fxSourceLabel($f['source'], $f['days'] ?? null)) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<form method="post" class="card form-card stack">
  <h3>Muhasebe</h3>
  <?= csrfField() ?>
  <label class="field"><span>Muhasebe fatura no</span><input name="accounting_no" maxlength="100" value="<?= h($inv['accounting_no'] ?? '') ?>"></label>
  <button type="submit" name="accounting" value="1" class="btn">Kaydet</button>
</form>

<?php renderInvoiceLines($lines, $inv['currency']); ?>

<?php if ($inv['status'] === 'issued'): ?>
<form method="post" class="card form-card stack">
  <h3>Faturayı iptal et</h3>
  <?= csrfField() ?>
  <p class="help muted">İptal edilen fatura kayıtta kalır; bu platform ve ay için yeniden fatura kesilebilir.</p>
  <label class="field"><span>Neden</span><input name="reason" maxlength="500" required></label>
  <button type="submit" name="cancel" value="1" class="btn danger" data-confirm="Fatura iptal edilsin mi?">İptal et</button>
</form>
<?php endif; ?>
<?php layoutEnd(['assets/confirm.js', 'assets/lines.js']);
