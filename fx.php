<?php
// Kurlar: fatura ayının ortalama kuru, Frankfurter v2'den (https://api.frankfurter.dev, sağlayıcılar harmanlanmış,
// group=month = ayın günlük kurlarının ortalaması). 1 base = rate quote; base = platformun fatura para birimi.
// Tutar (quote cinsinden) / rate = fatura para birimi cinsinden tutar. Aynı para biriminde kur 1.
// Kurlar invoicer DB'sine (fx_rates) yazılır; elle girilen kur (source = manual) Frankfurter'den gelenin yerine geçer
// ve bir daha üzerine yazılmaz. Frankfurter'de olmayan para birimi yedek kaynaktan, currency-api'den
// (github.com/fawazahmed0/exchange-api, günlük kur dosyaları) ayın günlerinin ortalaması olarak alınır.
// İkisinde de yoksa fatura çıkmaz (missing listesi); elle girilir.

function fxApiBase(): string {
    global $config;
    return rtrim((string)($config['fx_url'] ?? 'https://api.frankfurter.dev'), '/');
}

// currency-api günlük dosyası: {date} ve {base} yerine yazılır. Birincisi olmazsa ikincisi denenir.
function fxBackupUrls(): array {
    global $config;
    $u = trim((string)($config['fx_backup_url'] ?? ''));
    return $u !== '' ? [$u] : [
        'https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api@{date}/v1/currencies/{base}.min.json',
        'https://{date}.currency-api.pages.dev/v1/currencies/{base}.min.json',
    ];
}

function fxGetJson(string $url): ?array {
    $ctx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true, 'header' => "Accept: application/json\r\n"]]);
    $body = @file_get_contents($url, false, $ctx);
    $status = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s?/', $http_response_header[0], $m) ? (int)$m[1] : 0;
    $data = $body !== false && $status === 200 ? json_decode($body, true) : null;
    return is_array($data) ? $data : null;
}

// currency-api'den ayın günlük kurlarının ortalaması (ay sürüyorsa düne kadar).
// Döner: [quote => ['rate' => ortalama, 'days' => gün sayısı]]; hiçbir gün okunamazsa istisna.
function fetchDailyAverage(string $month, string $base, array $quotes): array {
    [$start, $end] = monthRange($month);
    $last = min((new DateTimeImmutable($end))->modify('-1 day'), new DateTimeImmutable('yesterday', new DateTimeZone('UTC')));
    $b = strtolower($base);
    $sum = $cnt = [];
    $read = $tried = 0;
    for ($d = new DateTimeImmutable($start); $d <= $last; $d = $d->modify('+1 day')) {
        $data = null;
        foreach (fxBackupUrls() as $tpl) {
            $data = fxGetJson(str_replace(['{date}', '{base}'], [$d->format('Y-m-d'), $b], $tpl));
            if ($data) {
                break;
            }
        }
        $tried++;
        if (!isset($data[$b]) || !is_array($data[$b])) {
            if (!$read && $tried >= 3) {
                break;  // ilk 3 gün hiç okunamadı: kaynak kapalı, ayın tamamını beklemeden vazgeç
            }
            continue;
        }
        $read++;
        foreach ($quotes as $q) {
            $r = $data[$b][strtolower($q)] ?? null;
            if (is_numeric($r) && $r > 0) {
                $sum[$q] = ($sum[$q] ?? 0) + (float)$r;
                $cnt[$q] = ($cnt[$q] ?? 0) + 1;
            }
        }
    }
    if (!$read) {
        throw new RuntimeException('currency-api yanıt vermedi.');
    }
    $out = [];
    foreach ($sum as $q => $s) {
        $out[$q] = ['rate' => $s / $cnt[$q], 'days' => $cnt[$q]];
    }
    return $out;
}

// Frankfurter'den ay ortalaması. Döner: [quote => rate]; ulaşılamazsa istisna.
function fetchMonthRates(string $month, string $base, array $quotes): array {
    [$start, $end] = monthRange($month);
    $last = (new DateTimeImmutable($end))->modify('-1 day')->format('Y-m-d');
    $url = fxApiBase() . '/v2/rates?' . http_build_query(['from' => $start, 'to' => $last, 'base' => $base,
        'quotes' => implode(',', $quotes), 'group' => 'month']);
    $ctx = stream_context_create(['http' => ['timeout' => 15, 'ignore_errors' => true, 'header' => "Accept: application/json\r\n"]]);
    $body = @file_get_contents($url, false, $ctx);
    $status = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s?/', $http_response_header[0], $m) ? (int)$m[1] : 0;
    if ($body === false || $status !== 200) {
        throw new RuntimeException("Frankfurter yanıt vermedi (HTTP $status): " . mb_substr((string)$body, 0, 200));
    }
    $data = json_decode($body, true);
    if (!is_array($data)) {
        throw new RuntimeException('Frankfurter yanıtı okunamadı.');
    }
    $rates = [];
    foreach ($data as $r) {
        if (($r['base'] ?? '') === $base && isset($r['quote'], $r['rate']) && str_starts_with((string)($r['date'] ?? ''), $month)) {
            $rates[$r['quote']] = (float)$r['rate'];
        }
    }
    return $rates;
}

// Ay için gereken kurlar. Önce kayıtlı (elle ya da daha önce çekilmiş) kur, eksikler Frankfurter'den çekilip kaydedilir.
// Döner: ['rates' => [quote => ['rate' => , 'source' => ]], 'missing' => [quote], 'error' => ?string]
function monthRates(string $month, string $base, array $quotes, string $username): array {
    $quotes = array_values(array_unique(array_filter($quotes, fn($q) => $q !== $base)));
    $rates = [$base => ['rate' => 1.0, 'source' => 'aynı para birimi']];
    foreach (storedRates($month) as $r) {
        if ($r['base'] === $base && in_array($r['quote'], $quotes, true)) {
            $rates[$r['quote']] = ['rate' => (float)$r['rate'], 'source' => $r['source']];
        }
    }
    $need = array_values(array_filter($quotes, fn($q) => !isset($rates[$q]) && validCurrency($q)));
    $error = null;
    if ($need) {
        try {
            foreach (fetchMonthRates($month, $base, $need) as $q => $rate) {
                if (in_array($q, $need, true) && $rate > 0) {
                    saveRate($month, $base, $q, $rate, 'frankfurter', $username);
                    $rates[$q] = ['rate' => $rate, 'source' => 'frankfurter'];
                }
            }
        } catch (Throwable $e) {
            error_log('invoicer: kur: ' . $e->getMessage());
            $error = 'Kurlar Frankfurter\'den alınamadı: ' . $e->getMessage();
        }
    }
    // Frankfurter'de olmayanlar (ya da Frankfurter'e ulaşılamadıysa hepsi) currency-api'den
    $need = array_values(array_filter($quotes, fn($q) => !isset($rates[$q]) && validCurrency($q)));
    if ($need) {
        try {
            foreach (fetchDailyAverage($month, $base, $need) as $q => $v) {
                saveRate($month, $base, $q, $v['rate'], 'currency-api', $username, $v['days']);
                $rates[$q] = ['rate' => $v['rate'], 'source' => 'currency-api'];
            }
        } catch (Throwable $e) {
            error_log('invoicer: kur (currency-api): ' . $e->getMessage());
            $error = trim(($error ? $error . ' ' : '') . 'Yedek kaynak currency-api\'ye de ulaşılamadı.');
        }
    }
    $missing = array_values(array_filter($quotes, fn($q) => !isset($rates[$q])));
    return ['rates' => $rates, 'missing' => $missing, 'error' => $error];
}

// Kur değeri: "55,4297" ya da "55.4297"; 0'dan büyük, en çok 8 ondalık
function parseFx(string $raw): ?float {
    $s = str_replace(',', '.', trim($raw));
    return preg_match('/^\d{1,9}(\.\d{1,8})?$/', $s) && (float)$s > 0 ? (float)$s : null;
}

function fmtFx(float $v): string {
    return rtrim(rtrim(number_format($v, 8, ',', '.'), '0'), ',');
}
