<?php
// Kurlar: fatura ayının ortalama kuru, Frankfurter v2'den (https://api.frankfurter.dev, sağlayıcılar harmanlanmış,
// group=month = ayın günlük kurlarının ortalaması). 1 base = rate quote; base = platformun fatura para birimi.
// Tutar (quote cinsinden) / rate = fatura para birimi cinsinden tutar. Aynı para biriminde kur 1.
// Kurlar invoicer DB'sine (fx_rates) yazılır; elle girilen kur (source = manual) Frankfurter'den gelenin yerine geçer
// ve bir daha üzerine yazılmaz. Kuru bulunamayan para birimi varsa fatura çıkmaz (missing listesi).

function fxApiBase(): string {
    global $config;
    return rtrim((string)($config['fx_url'] ?? 'https://api.frankfurter.dev'), '/');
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
