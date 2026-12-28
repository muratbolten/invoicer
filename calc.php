<?php
// Fatura hesabı (Excel'deki toInvoice formüllerinin karşılığı), satır = operatör + oyun + para birimi:
//   GGR = ciro - ödeme; komisyon = (GGR ya da ciro) × oyunun modelindeki oran;
//   tutar = komisyon / kur (1 fatura para birimi = kur × satır para birimi).
// Negatif kesme platformun operator_split ayarına göre:
//   açık (1): her operatör + oyun + para birimi satırı ayrı ayrı 0'a kesilir (operatörler arası mahsup yok);
//   kapalı (0): oyun + para birimi toplamı 0'a kesilir; toplam pozitifse operatör satırları olduğu gibi (negatifler
//   dahil) girer, negatifse o oyunun bütün satırları 0 olur (eski Excel/query hesabı, show_subscriber = false).
// Toplam = satır tutarlarının toplamı, 2 haneye yuvarlanır. Model ara toplamları aynı satırlardan.
// Engeller (fatura kesilmez): platform faturalanmaz, onay bekleyen yeni oyun, kuru bulunamayan para birimi.

function buildInvoice(PDO $pdo, array $p, string $month, string $username): array {
    $out = ['operator_split' => (int)($p['operator_split'] ?? 1), 'blocks' => [], 'lines' => [], 'models' => [], 'fx' => [], 'pending' => [], 'skipped' => [],
        'total' => 0.0, 'fx_error' => null, 'new_games' => [], 'missing_fx' => []];
    if ($p['status'] !== 'active' || !$p['currency']) {
        $out['blocks'][] = 'Platform faturalanmaz olarak işaretli.';
        return $out;
    }
    $orgId = (int)$p['org_id'];
    ['rows' => $rows, 'skipped' => $out['skipped']] = monthRows($pdo, $orgId, $month);
    $out['pending'] = pendingBets($pdo, $orgId, $month);

    $known = platformGames($orgId);
    $out['new_games'] = array_diff_key(rowGames($rows), $known);
    if ($out['new_games']) {
        $out['blocks'][] = count($out['new_games']) . ' yeni oyun onay bekliyor.';
    }

    $currencies = array_values(array_unique(array_column($rows, 'currency')));
    $fx = monthRates($month, $p['currency'], $currencies, $username);
    $out['fx_error'] = $fx['error'];
    $out['missing_fx'] = $fx['missing'];
    if ($fx['missing']) {
        $out['blocks'][] = 'Kuru bulunamayan para birimi: ' . implode(', ', $fx['missing']) . '.';
    }
    $sources = [];
    foreach (storedRates($month) as $r) {
        if ($r['base'] === $p['currency']) {
            $sources[$r['quote']] = $r;
        }
    }
    foreach ($currencies as $c) {
        if (isset($fx['rates'][$c])) {
            $out['fx'][$c] = ['rate' => $fx['rates'][$c]['rate'], 'source' => $c === $p['currency'] ? 'aynı para birimi'
                : ($sources[$c]['source'] ?? $fx['rates'][$c]['source']), 'days' => isset($sources[$c]['days']) ? (int)$sources[$c]['days'] : null];
        }
    }
    if ($out['blocks']) {
        return $out;
    }

    $commissionOf = function (array $r) use ($known): float {
        $g = $known[(int)$r['game_id']];
        return ((float)($g['basis'] === 'turnover' ? $r['sell'] : (float)$r['sell'] - (float)$r['paid'])) * (float)$g['rate'] / 100;
    };
    $gameSum = [];  // "oyun|para birimi" => komisyon toplamı (operator_split kapalıyken kesme buna göre)
    foreach ($rows as $r) {
        $k = $r['game_id'] . '|' . $r['currency'];
        $gameSum[$k] = ($gameSum[$k] ?? 0.0) + $commissionOf($r);
    }
    $clippedGames = [];
    $total = 0.0;
    foreach ($rows as $r) {
        $g = $known[(int)$r['game_id']];
        $sell = (float)$r['sell'];
        $paid = (float)$r['paid'];
        $commission = $commissionOf($r);
        $f = $out['fx'][$r['currency']];
        $k = $r['game_id'] . '|' . $r['currency'];
        if ($out['operator_split']) {
            $amount = max(0.0, $commission / $f['rate']);
            $clipped = $commission < 0;
        } else {
            $amount = $gameSum[$k] < 0 ? 0.0 : $commission / $f['rate'];
            $clipped = $gameSum[$k] < 0 && !isset($clippedGames[$k]);
            $clippedGames[$k] = true;
        }
        $out['lines'][] = ['subscriber_id' => (int)$r['subscriber_id'], 'subscriber_name' => (string)$r['subscriber_name'],
            'game_id' => (int)$r['game_id'], 'game_name' => (string)$r['game_name'], 'currency' => $r['currency'],
            'bets' => (int)$r['bets'], 'sell' => $sell, 'paid' => $paid, 'model' => $g['nickname'], 'basis' => $g['basis'],
            'rate' => (float)$g['rate'], 'commission' => $commission, 'fx_rate' => $f['rate'], 'fx_source' => $f['source'],
            'amount' => $amount];
        $m = &$out['models'][$g['nickname']];
        $m ??= ['basis' => $g['basis'], 'rate' => (float)$g['rate'], 'amount' => 0.0, 'lines' => 0, 'clipped' => 0];
        $m['amount'] += $amount;
        $m['lines']++;
        $m['clipped'] += $clipped ? 1 : 0;
        unset($m);
        $total += $amount;
    }
    foreach ($out['models'] as &$m) {
        $m['amount'] = round($m['amount'], 2);
    }
    unset($m);
    ksort($out['models']);
    usort($out['lines'], fn($a, $b) => [$a['subscriber_name'], $a['subscriber_id'], $a['game_name'], $a['currency']]
        <=> [$b['subscriber_name'], $b['subscriber_id'], $b['game_name'], $b['currency']]);
    $out['total'] = round($total, 2);
    return $out;
}

// Para birimi tutarı (Türkçe biçim)
function money(float $v, int $dec = 2): string {
    return number_format($v, $dec, ',', '.');
}

function fxSourceLabel(string $source, ?int $days = null): string {
    return match ($source) {
        'frankfurter' => 'Frankfurter (aylık ort.)',
        'currency-api' => 'currency-api (' . ($days ?? '?') . ' gün ort.)',
        'manual' => 'Elle',
        default => $source,
    };
}

function splitLabel(int $split): string {
    return $split ? 'Operatör kırılımlı: negatif her operatör + oyun + para birimi satırında 0\'a kesildi.'
        : 'Oyun bazında: negatif oyun + para birimi toplamında 0\'a kesildi, aynı oyunda operatörler mahsuplaştı.';
}
