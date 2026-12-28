<?php
// Fatura eki: kesilmiş faturanın donmuş hâlinden Excel (Özet + Detay sayfası) ya da PDF. ?id=&fmt=xlsx|pdf
require __DIR__ . '/lib.php';
require __DIR__ . '/store.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/fx.php';
require __DIR__ . '/calc.php';
require __DIR__ . '/vendor/autoload.php';
$user = requireUser();

use Dompdf\Dompdf;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

$inv = invoice((int)($_GET['id'] ?? 0));
$fmt = ($_GET['fmt'] ?? '') === 'pdf' ? 'pdf' : 'xlsx';
if (!$inv) {
    http_response_code(404);
    exit('Fatura bulunamadı.');
}
$sum = json_decode($inv['summary'], true) ?: [];
$lines = invoiceLines((int)$inv['id']);
$cur = $inv['currency'];
$title = $inv['org_name'] . ' · ' . $inv['month'];
$filename = preg_replace('/[^A-Za-z0-9._-]+/', '-', $inv['org_name']) . '-' . str_replace('-', '', $inv['month'])
    . ($inv['status'] === 'cancelled' ? '-IPTAL' : '') . '.' . $fmt;
$issued = str_replace(['T', 'Z'], [' ', ''], $inv['issued_at']) . ' UTC';
$basis = fn(string $b) => BASIS_LABELS[$b] ?? $b;

if ($fmt === 'xlsx') {
    $ss = new Spreadsheet();
    $ss->getProperties()->setTitle($title);
    $head = function ($sheet, string $range) {
        $st = $sheet->getStyle($range);
        $st->getFont()->setBold(true);
        $st->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('D9D9D9');
    };
    $num = function ($sheet, string $cell, float $v, string $format) {
        $sheet->setCellValueExplicit($cell, $v, DataType::TYPE_NUMERIC);
        $sheet->getStyle($cell)->getNumberFormat()->setFormatCode($format);
    };

    // Özet
    $s = $ss->getActiveSheet();
    $s->setTitle('Özet');
    $s->setCellValue('A1', $title);
    $s->getStyle('A1')->getFont()->setBold(true)->setSize(14);
    $info = [['Platform', $inv['org_name'] . ' (' . $inv['org_id'] . ')'], ['Dönem', $inv['month']], ['Fatura para birimi', $cur],
        ['Kesim', $issued], ['Muhasebe fatura no', (string)($inv['accounting_no'] ?? '')],
        ['Hesap', splitLabel((int)($sum['operator_split'] ?? 1))]];
    if ($inv['status'] === 'cancelled') {
        $info[] = ['Durum', 'İPTAL: ' . $inv['cancel_reason']];
    }
    $r = 3;
    foreach ($info as [$k, $v]) {
        $s->setCellValue("A$r", $k);
        $s->setCellValueExplicit("B$r", $v, DataType::TYPE_STRING);
        $s->getStyle("A$r")->getFont()->setBold(true);
        $r++;
    }
    $r++;
    $s->fromArray(['Model', 'Tip', 'Oran %', 'Satır', "Tutar ($cur)"], null, "A$r");
    $head($s, "A$r:E$r");
    $r++;
    foreach ($sum['models'] ?? [] as $nick => $m) {
        $s->setCellValueExplicit("A$r", (string)$nick, DataType::TYPE_STRING);
        $s->setCellValue("B$r", $basis($m['basis']));
        $num($s, "C$r", (float)$m['rate'], '0.00##');
        $num($s, "D$r", (int)$m['lines'], '#,##0');
        $num($s, "E$r", (float)$m['amount'], '#,##0.00');
        $r++;
    }
    $s->setCellValue("A$r", 'Toplam');
    $num($s, "E$r", (float)$inv['total'], '#,##0.00');
    $s->getStyle("A$r:E$r")->getFont()->setBold(true);
    $s->getStyle("A$r:E$r")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E2EFDA');
    $r += 2;
    $s->fromArray(['Para birimi', "1 $cur =", 'Kaynak'], null, "A$r");
    $head($s, "A$r:C$r");
    $r++;
    foreach ($sum['fx'] ?? [] as $c => $f) {
        $s->setCellValue("A$r", $c);
        $num($s, "B$r", $c === $cur ? 1.0 : (float)$f['rate'], '#,##0.000000');
        $s->setCellValue("C$r", fxSourceLabel($f['source'], $f['days'] ?? null));
        $r++;
    }
    foreach (range('A', 'E') as $col) {
        $s->getColumnDimension($col)->setAutoSize(true);
    }

    // Detay
    $d = $ss->createSheet();
    $d->setTitle('Detay');
    $d->fromArray(['Operatör', 'Operatör ID', 'Oyun', 'Oyun ID', 'Para birimi', 'Bahis', 'Ciro', 'Ödeme', 'GGR', 'Model', 'Tip',
        'Oran %', 'Komisyon', "Kur (1 $cur =)", "Tutar ($cur)"], null, 'A1');
    $head($d, 'A1:O1');
    $r = 2;
    foreach ($lines as $l) {
        $d->setCellValueExplicit("A$r", $l['subscriber_name'], DataType::TYPE_STRING);
        $num($d, "B$r", (int)$l['subscriber_id'], '0');
        $d->setCellValueExplicit("C$r", $l['game_name'], DataType::TYPE_STRING);
        $num($d, "D$r", (int)$l['game_id'], '0');
        $d->setCellValue("E$r", $l['currency']);
        $num($d, "F$r", (int)$l['bets'], '#,##0');
        $num($d, "G$r", (float)$l['sell'], '#,##0.00');
        $num($d, "H$r", (float)$l['paid'], '#,##0.00');
        $num($d, "I$r", (float)$l['sell'] - (float)$l['paid'], '#,##0.00');
        $d->setCellValueExplicit("J$r", $l['model'], DataType::TYPE_STRING);
        $d->setCellValue("K$r", $basis($l['basis']));
        $num($d, "L$r", (float)$l['rate'], '0.00##');
        $num($d, "M$r", (float)$l['commission'], '#,##0.00');
        $num($d, "N$r", (float)$l['fx_rate'], '#,##0.000000');
        $num($d, "O$r", (float)$l['amount'], '#,##0.00');
        $r++;
    }
    $d->setCellValue("A$r", 'Toplam');
    $num($d, "O$r", (float)$inv['total'], '#,##0.00');
    $d->getStyle("A$r:O$r")->getFont()->setBold(true);
    $d->setAutoFilter('A1:O' . ($r - 1));
    $d->freezePane('A2');
    foreach (range('A', 'O') as $col) {
        $d->getColumnDimension($col)->setAutoSize(true);
    }
    $ss->setActiveSheetIndex(0);

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header("Content-Disposition: attachment; filename=\"$filename\"");
    header('Cache-Control: no-store');
    (new Xlsx($ss))->save('php://output');
    exit;
}

// PDF
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
ob_start();
?>
<html><head><meta charset="utf-8"><style>
  body { font-family: 'DejaVu Sans'; font-size: 8.5pt; color: #222; }
  h1 { font-size: 14pt; margin: 0 0 6px; }
  table { border-collapse: collapse; width: 100%; margin: 8px 0 14px; }
  th, td { padding: 3px 5px; border-bottom: 1px solid #ddd; text-align: left; }
  th { background: #e6e6e6; }
  .r { text-align: right; }
  .info td { border: none; padding: 1px 8px 1px 0; }
  .total td { font-weight: bold; background: #e2efda; }
  .group td { font-weight: bold; background: #f3f3f3; }
  .cancel { color: #c62828; font-weight: bold; }
</style></head><body>
<h1><?= $e($title) ?></h1>
<?php if ($inv['status'] === 'cancelled'): ?><p class="cancel">İPTAL EDİLDİ: <?= $e($inv['cancel_reason']) ?></p><?php endif; ?>
<table class="info">
  <tr><td><b>Platform</b></td><td><?= $e($inv['org_name']) ?> (<?= (int)$inv['org_id'] ?>)</td><td><b>Dönem</b></td><td><?= $e($inv['month']) ?></td></tr>
  <tr><td><b>Fatura para birimi</b></td><td><?= $e($cur) ?></td><td><b>Kesim</b></td><td><?= $e($issued) ?></td></tr>
  <tr><td><b>Hesap</b></td><td colspan="3"><?= $e(splitLabel((int)($sum['operator_split'] ?? 1))) ?></td></tr>
  <?php if ($inv['accounting_no']): ?><tr><td><b>Muhasebe fatura no</b></td><td colspan="3"><?= $e($inv['accounting_no']) ?></td></tr><?php endif; ?>
</table>
<table style="width:60%">
  <tr><th>Model</th><th>Tip</th><th class="r">Oran</th><th class="r">Tutar (<?= $e($cur) ?>)</th></tr>
  <?php foreach ($sum['models'] ?? [] as $nick => $m): ?>
    <tr><td><?= $e($nick) ?></td><td><?= $e($basis($m['basis'])) ?></td><td class="r"><?= $e(fmtRate((float)$m['rate'])) ?></td><td class="r"><?= money((float)$m['amount']) ?></td></tr>
  <?php endforeach; ?>
  <tr class="total"><td colspan="3">Toplam</td><td class="r"><?= money((float)$inv['total']) ?> <?= $e($cur) ?></td></tr>
</table>
<table style="width:60%">
  <tr><th>Para birimi</th><th class="r">1 <?= $e($cur) ?> =</th><th>Kaynak</th></tr>
  <?php foreach ($sum['fx'] ?? [] as $c => $f): ?>
    <tr><td><?= $e($c) ?></td><td class="r"><?= $c === $cur ? '1' : $e(fmtFx((float)$f['rate'])) ?></td><td><?= $e(fxSourceLabel($f['source'], $f['days'] ?? null)) ?></td></tr>
  <?php endforeach; ?>
</table>
<table>
  <tr><th>Oyun</th><th>Para b.</th><th class="r">Bahis</th><th class="r">Ciro</th><th class="r">Ödeme</th><th class="r">GGR</th><th>Model</th><th class="r">Komisyon</th><th class="r">Kur</th><th class="r">Tutar (<?= $e($cur) ?>)</th></tr>
  <?php $groups = [];
  foreach ($lines as $l) { $groups[$l['subscriber_id']]['name'] = $l['subscriber_name']; $groups[$l['subscriber_id']]['lines'][] = $l; }
  foreach ($groups as $sid => $g): ?>
    <tr class="group"><td colspan="9"><?= $e($g['name']) ?> (#<?= (int)$sid ?>)</td><td class="r"><?= money(array_sum(array_column($g['lines'], 'amount'))) ?></td></tr>
    <?php foreach ($g['lines'] as $l): ?>
      <tr><td><?= $e($l['game_name']) ?> (<?= (int)$l['game_id'] ?>)</td><td><?= $e($l['currency']) ?></td><td class="r"><?= number_format((int)$l['bets'], 0, ',', '.') ?></td>
        <td class="r"><?= money((float)$l['sell']) ?></td><td class="r"><?= money((float)$l['paid']) ?></td><td class="r"><?= money((float)$l['sell'] - (float)$l['paid']) ?></td>
        <td><?= $e($l['model'] . ' ' . $basis($l['basis']) . ' ' . fmtRate((float)$l['rate'])) ?></td><td class="r"><?= money((float)$l['commission']) ?></td>
        <td class="r"><?= $l['currency'] === $cur ? '1' : $e(fmtFx((float)$l['fx_rate'])) ?></td><td class="r"><?= money((float)$l['amount']) ?></td></tr>
    <?php endforeach; ?>
  <?php endforeach; ?>
  <tr class="total"><td colspan="9">Toplam</td><td class="r"><?= money((float)$inv['total']) ?></td></tr>
</table>
</body></html>
<?php
$html = ob_get_clean();
$pdf = new Dompdf(['defaultFont' => 'DejaVu Sans']);
$pdf->loadHtml($html, 'UTF-8');
$pdf->setPaper('A4', 'landscape');
$pdf->render();
header('Content-Type: application/pdf');
header("Content-Disposition: attachment; filename=\"$filename\"");
header('Cache-Control: no-store');
echo $pdf->output();
