<?php
// Fatura satırları tablosu (önizleme ve kesilmiş fatura): operatör başına ara toplam, satırda oyun + para birimi.

function renderInvoiceLines(array $lines, string $currency): void {
    $groups = [];
    foreach ($lines as $l) {
        $groups[$l['subscriber_id']]['name'] = $l['subscriber_name'];
        $groups[$l['subscriber_id']]['lines'][] = $l;
    }
    ?>
<div class="card tbl-card">
  <div class="card-h"><h3>Operatör › Oyun (<?= count($groups) ?> operatör, <?= count($lines) ?> satır)</h3>
    <button type="button" class="btn" data-toggle-all>Tümünü aç</button></div>
  <table class="tbl lines">
    <thead><tr><th>Oyun</th><th>Para birimi</th><th class="r">Bahis</th><th class="r">Ciro</th><th class="r">Ödeme</th><th class="r">GGR</th>
      <th>Model</th><th class="r">Komisyon</th><th class="r">Kur</th><th class="r">Tutar (<?= h($currency) ?>)</th></tr></thead>
    <tbody>
    <?php foreach ($groups as $sid => $g): $sum = array_sum(array_column($g['lines'], 'amount')); ?>
      <tr class="group"><td colspan="9"><button type="button" class="tgl" data-group="g<?= (int)$sid ?>" aria-expanded="false">+</button>
        <strong><?= h($g['name']) ?></strong> <span class="muted">#<?= (int)$sid ?> · <?= count($g['lines']) ?> satır</span></td>
        <td class="r num"><strong><?= money($sum) ?></strong></td></tr>
      <?php foreach ($g['lines'] as $l): $ggr = (float)$l['sell'] - (float)$l['paid']; ?>
        <tr class="g<?= (int)$sid ?>" hidden><td class="indent"><?= h($l['game_name']) ?> <span class="muted"><?= (int)$l['game_id'] ?></span></td><td><?= h($l['currency']) ?></td>
          <td class="r num"><?= number_format((int)$l['bets'], 0, ',', '.') ?></td><td class="r num"><?= money((float)$l['sell']) ?></td>
          <td class="r num"><?= money((float)$l['paid']) ?></td><td class="r num<?= $ggr < 0 ? ' neg' : '' ?>"><?= money($ggr) ?></td>
          <td><?= h($l['model']) ?> · <?= BASIS_LABELS[$l['basis']] ?? h($l['basis']) ?> <?= fmtRate((float)$l['rate']) ?></td>
          <td class="r num<?= $l['commission'] < 0 ? ' neg' : '' ?>"><?= money((float)$l['commission']) ?></td>
          <td class="r num"><?= $l['currency'] === $currency ? '1' : fmtFx((float)$l['fx_rate']) ?></td>
          <td class="r num"><?= money((float)$l['amount']) ?></td></tr>
      <?php endforeach; ?>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php
}
