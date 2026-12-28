<?php
// Wholex'ten fatura verisi (salt okuma). Bugünkü elle çalışan query'nin (mbs_invoice_sub_totals.sql) karşılığı:
// online_game_system şemasındaki bahis tabloları UNION ALL ile birleştirilir; platform = organizations,
// operatör = subscribers, oyun = game_variant_skins.unique_game_id.
//
// Bahis tabloları: adı _bets ile biten ve BET_COLUMNS'un hepsine sahip tablolar (ör. crash_game_bets, avanti_bets).
// Kolonları eksik olanlar (ör. free_bets) dahil edilmez, "atlanan tablolar" olarak gösterilir: yeni bir provider tablosu
// ya kendiliğinden girer ya da listede görünür, sessizce kaybolmaz.
//
// Filtre (bugünkü query ile aynı): created_at fatura ayı içinde (UTC), currency_code <> 'FUN', result IN ('won','lost').
// Bir bahis oynandığı (created_at) ayın faturasına girer; o ay açılıp henüz sonuçlanmamış bahisler pendingBets() ile gösterilir.

const BET_COLUMNS = ['user_id', 'game_variant_id', 'game_skin_id', 'currency_code', 'bet_amount', 'winning_amount', 'result', 'created_at'];

// Döner: ['tables' => [dahil edilen tablolar], 'skipped' => [tablo => eksik kolonlar]]
function betTables(PDO $pdo): array {
    $rows = $pdo->query("SELECT table_name, column_name FROM information_schema.columns
        WHERE table_schema = 'online_game_system' AND table_name LIKE '%\\_bets' ESCAPE '\\'")->fetchAll();
    $cols = [];
    foreach ($rows as $r) {
        $cols[$r['table_name']][] = $r['column_name'];
    }
    ksort($cols);
    $tables = [];
    $skipped = [];
    foreach ($cols as $table => $have) {
        $missing = array_values(array_diff(BET_COLUMNS, $have));
        if ($missing) {
            $skipped[$table] = $missing;
        } elseif (preg_match('/^[a-z0-9_]+$/', $table)) {
            $tables[] = $table;
        }
    }
    return ['tables' => $tables, 'skipped' => $skipped];
}

// 'YYYY-MM' -> [ayın 1'i 00:00 UTC, sonraki ayın 1'i] ('Y-m-d' metin)
function monthRange(string $month): array {
    $start = DateTimeImmutable::createFromFormat('!Y-m', $month, new DateTimeZone('UTC'));
    if (!$start || $start->format('Y-m') !== $month) {
        throw new InvalidArgumentException("Geçersiz ay: $month");
    }
    return [$start->format('Y-m-d'), $start->modify('+1 month')->format('Y-m-d')];
}

function validMonth(string $m): bool {
    return (bool)preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m);
}

// Fatura ekranlarında varsayılan ay: bir önceki ay
function defaultMonth(): string {
    return (new DateTimeImmutable('first day of last month', new DateTimeZone('UTC')))->format('Y-m');
}

// Ortak UNION ALL alt sorgusu. $select: her tablodan seçilecek kolonlar ({table} tablo adıyla değişir);
// $where: ek koşullar ("AND ..." ile).
// Parametreler: :start, :end, :org
function betUnion(array $tables, string $select, string $where, string $groupBy): string {
    $bids = implode(',', businessIds() ?: [-1]);
    $parts = [];
    foreach ($tables as $t) {
        $parts[] = 'SELECT ' . str_replace('{table}', $t, $select) . "
    FROM online_game_system.$t b
    JOIN subscriber_system.users u ON b.user_id = u.id
    JOIN subscriber_system.subscribers s ON u.subscriber_id = s.id
    JOIN subscriber_system.organizations o ON o.id = s.organization_id
    JOIN online_game_system.game_variant_skins g ON g.game_variant_id = b.game_variant_id AND g.game_skin_id = b.game_skin_id
    WHERE b.created_at >= :start AND b.created_at < :end
      AND b.currency_code <> 'FUN'
      AND o.id = :org AND o.business_id IN ($bids)
      $where
    GROUP BY $groupBy";
    }
    return implode("\n  UNION ALL\n  ", $parts);
}

// Platformun fatura ayındaki satırları: operatör + oyun + para birimi başına bets, sell, paid.
// Döner: ['rows' => [...], 'skipped' => [...]]
function monthRows(PDO $pdo, int $orgId, string $month): array {
    $bt = betTables($pdo);
    if (!$bt['tables']) {
        return ['rows' => [], 'skipped' => $bt['skipped']];
    }
    [$start, $end] = monthRange($month);
    $union = betUnion($bt['tables'],
        's.id AS subscriber_id, max(s.subscriber_name) AS subscriber_name, g.unique_game_id AS game_id, max(g.name) AS game_name,
        b.currency_code, count(*) AS bets, sum(b.bet_amount::numeric) AS sell, sum(b.winning_amount::numeric) AS paid',
        "AND b.result IN ('lost','won')", 's.id, g.unique_game_id, b.currency_code');
    $stmt = $pdo->prepare("SELECT subscriber_id, max(subscriber_name) AS subscriber_name, game_id, max(game_name) AS game_name,
        currency_code AS currency, sum(bets)::bigint AS bets, round(sum(sell), 2)::text AS sell, round(sum(paid), 2)::text AS paid
        FROM ($union) x GROUP BY subscriber_id, game_id, currency_code
        ORDER BY subscriber_name, game_name, game_id, currency_code");
    $stmt->execute(['start' => $start, 'end' => $end, 'org' => $orgId]);
    return ['rows' => $stmt->fetchAll(), 'skipped' => $bt['skipped']];
}

// Fatura ayında açılıp henüz sonuçlanmamış bahisler: won/lost dışında, bilinen kapanışlar (cancelled, rollback) hariç.
// Örn. pending (henüz sonuçlanmamış), cancelled. Fatura kesmeden önce gösterilir.
function pendingBets(PDO $pdo, int $orgId, string $month): array {
    $bt = betTables($pdo);
    if (!$bt['tables']) {
        return [];
    }
    [$start, $end] = monthRange($month);
    $union = betUnion($bt['tables'],
        "'{table}' AS t, coalesce(b.result::text, '(boş)') AS result, b.currency_code, count(*) AS bets, sum(b.bet_amount::numeric) AS sell",
        "AND (b.result IS NULL OR b.result NOT IN ('lost','won','cancelled','rollback'))", "b.result, b.currency_code");
    $stmt = $pdo->prepare("SELECT t AS bet_table, result, currency_code AS currency, sum(bets)::bigint AS bets, round(sum(sell), 2)::text AS sell
        FROM ($union) x GROUP BY t, result, currency_code ORDER BY t, result, currency_code");
    $stmt->execute(['start' => $start, 'end' => $end, 'org' => $orgId]);
    return $stmt->fetchAll();
}

// Satırlardaki oyunlar: [game_id => game_name]
function rowGames(array $rows): array {
    $games = [];
    foreach ($rows as $r) {
        $games[(int)$r['game_id']] ??= (string)$r['game_name'];
    }
    return $games;
}

// Ayın para birimleri: bu kurulumun bütün platformlarında (business_id) won/lost bahis yapılan para birimleri, FUN hariç.
// Döner: [currency => ['bets' => , 'sell' => ]] (bahis sayısına göre azalan)
function monthCurrencies(PDO $pdo, string $month): array {
    [$start, $end] = monthRange($month);
    $bids = implode(',', businessIds() ?: [-1]);
    $parts = [];
    foreach (betTables($pdo)['tables'] as $t) {
        $parts[] = "SELECT b.currency_code AS currency, COUNT(*) AS bets, SUM(b.bet_amount::numeric) AS sell
    FROM online_game_system.$t b
    JOIN subscriber_system.users u ON b.user_id = u.id
    JOIN subscriber_system.subscribers s ON u.subscriber_id = s.id
    JOIN subscriber_system.organizations o ON o.id = s.organization_id
    WHERE b.created_at >= :start AND b.created_at < :end
      AND b.currency_code <> 'FUN' AND b.result IN ('lost','won') AND o.business_id IN ($bids)
    GROUP BY b.currency_code";
    }
    if (!$parts) {
        return [];
    }
    $stmt = $pdo->prepare('SELECT currency, SUM(bets) AS bets, SUM(sell) AS sell FROM (' . implode("\n  UNION ALL\n  ", $parts)
        . ') x GROUP BY currency ORDER BY SUM(bets) DESC');
    $stmt->execute(['start' => $start, 'end' => $end]);
    $out = [];
    foreach ($stmt as $r) {
        $out[$r['currency']] = ['bets' => (int)$r['bets'], 'sell' => (float)$r['sell']];
    }
    return $out;
}
