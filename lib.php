<?php
// Invoicer: ortak ayarlar, Wholex (canlı Postgres) bağlantısı ve yardımcılar.
// Ayarlar INVOICER_<ANAHTAR> ortam değişkenlerinden gelir (Docker'da .env; şablon .env.example).
// Wholex DB'ye yalnızca okumak için bağlanılır (reporter'daki koruma deseni); invoicer'ın kendi verisi SQLite'ta (store.php).
$config = [];
foreach (getenv() as $name => $value) {
    if (preg_match('/^INVOICER_([A-Z_]+)$/', $name, $m)) {
        $config[strtolower($m[1])] = $value;
    }
}

// Fatura ayları UTC'ye göre kesilir (bugünkü elle çalışan query ile aynı: created_at >= ayın 1'i 00:00)
date_default_timezone_set('UTC');

error_reporting(E_ALL);
ini_set('display_errors', configFlag('debug') ? '1' : '0');
ini_set('log_errors', '1');

set_exception_handler(function (Throwable $e) {
    error_log('invoicer: ' . $e);
    $timeout = $e instanceof PDOException && $e->getCode() === '57014';
    if (!headers_sent()) {
        http_response_code($timeout ? 503 : 500);
    }
    if ($timeout) {
        echo 'Wholex sorgusu zaman aşımına uğradı (INVOICER_QUERY_TIMEOUT).';
        return;
    }
    echo configFlag('debug') ? '<pre>' . htmlspecialchars((string)$e) . '</pre>' : 'Beklenmeyen bir hata oluştu. Ayrıntılar sunucu logunda.';
});

function configFlag(string $key): bool {
    global $config;
    return in_array(strtolower((string)($config[$key] ?? '')), ['1', 'true', 'yes'], true);
}

// Bu kurulumun brand'i (ör. Global): business_id listesi. Global: 0,1. Boşsa hiçbir platform görünmez.
function businessIds(): array {
    global $config;
    return array_values(array_unique(array_map('intval', array_filter(array_map('trim',
        explode(',', (string)($config['business_ids'] ?? ''))), 'is_numeric'))));
}

// ---- Wholex (canlı DB) ----
// INVOICER_DB_HOST virgüllü birden çok sunucu olabilir (primary + replica'lar, aynı kullanıcı/parola).
// target_session_attrs=standby ile yalnızca replica'ya bağlanılır; INVOICER_DB_ALLOW_PRIMARY=1 ise any.
function wholexHosts(): array {
    global $config;
    $hosts = array_values(array_filter(array_map('trim', explode(',', (string)($config['db_host'] ?? '')))));
    $ports = array_values(array_filter(array_map('trim', explode(',', (string)($config['db_port'] ?? '5432')))));
    return array_map(fn($h, $i) => [$h, count($ports) === count($hosts) ? $ports[$i] : ($ports[0] ?? '5432')], $hosts, array_keys($hosts));
}

// Sunucular sırayla (INVOICER_DB_LOAD_BALANCE=1 ise rastgele) denenir. Döner: [PDO, sıra]; hiçbiri olmazsa son hata.
function wholexConnect(int $timeout): array {
    global $config;
    $order = array_keys(wholexHosts());
    if (configFlag('db_load_balance')) {
        shuffle($order);
    }
    $error = new PDOException('INVOICER_DB_HOST tanımlı değil');
    foreach ($order as $i) {
        [$host, $port] = wholexHosts()[$i];
        try {
            $pdo = new PDO("pgsql:host=$host;port=$port;dbname=" . ($config['db_name'] ?? '') . ';target_session_attrs='
                . (configFlag('db_allow_primary') ? 'any' : 'standby'), $config['db_user'] ?? '', $config['db_pass'] ?? '',
                [PDO::ATTR_TIMEOUT => $timeout, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
            return [$pdo, $i];
        } catch (PDOException $e) {
            if (!str_contains($e->getMessage(), 'hot standby')) {  // primary'nin atlanması olağan
                error_log("invoicer: Wholex DB $host:$port atlandı: " . $e->getMessage());
            }
            $error = $e;
        }
    }
    throw $error;
}

// Bu istekte bağlanılan Wholex sunucusu (başlıktaki DB ışığı)
$GLOBALS['wholexDb'] = null;

// Wholex bağlantısı: salt okunur oturum, sorgu zaman aşımı, primary'de durur. Hata sayfası yerine istisna atar;
// sayfalar wholexOrError() ile kullanıcıya anlaşılır mesaj gösterir.
function wholex(): PDO {
    static $cached = null;
    if ($cached) {
        return $cached;
    }
    [$pdo, $index] = wholexConnect(3);
    $seconds = max(1, (int)($GLOBALS['config']['query_timeout'] ?? 300));
    $pdo->exec("SET default_transaction_read_only = on; SET statement_timeout = '{$seconds}s'");
    $primary = !$pdo->query('SELECT pg_is_in_recovery()')->fetchColumn();
    // target_session_attrs bağlanırken sağlar; bu ikinci güvence (ör. failover sonrası)
    if ($primary && !configFlag('db_allow_primary')) {
        error_log('invoicer: Wholex DB primary (pg_is_in_recovery = false); sorgu durduruldu');
        throw new RuntimeException('Wholex veritabanı okuma kopyası (replica) değil, ana sunucu (primary) görünüyor. Canlı sistemi yormamak için durduruldu.');
    }
    $GLOBALS['wholexDb'] = ['index' => $index, 'count' => count(wholexHosts()), 'host' => wholexHosts()[$index][0], 'primary' => $primary];
    return $cached = $pdo;
}

// Wholex'e bağlanmayı dener; olmazsa [null, kullanıcıya gösterilecek mesaj]
function wholexOrError(): array {
    try {
        return [wholex(), null];
    } catch (Throwable $e) {
        error_log('invoicer: Wholex bağlantı hatası: ' . $e->getMessage());
        $msg = !$e instanceof PDOException ? $e->getMessage() : 'Wholex veritabanının okuma kopyasına (replica) bağlanılamadı.';
        return [null, configFlag('debug') ? $msg . ' (' . $e->getMessage() . ')' : $msg];
    }
}

// Bu kurulumun business_id'lerine ait platformlar (organizations), silinmişler hariç
function wholexPlatforms(PDO $pdo): array {
    $ids = businessIds();
    if (!$ids) {
        return [];
    }
    $in = implode(',', $ids);
    return $pdo->query("SELECT id, name, business_id FROM subscriber_system.organizations
        WHERE business_id IN ($in) AND deleted_at IS NULL ORDER BY id")->fetchAll();
}

// ---- Yardımcılar ----
function h(mixed $s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES);
}

function asset(string $path): string {
    return $path . '?v=' . (@filemtime(__DIR__ . '/' . $path) ?: 0);
}

// Para birimi kodu: 3 büyük harf (ISO 4217)
function validCurrency(string $c): bool {
    return (bool)preg_match('/^[A-Z]{3}$/', $c);
}

// Oran: yüzde olarak girilir ("8", "0,65"); 0 < oran <= 100, en çok 4 ondalık. Geçersizse null.
function parseRate(string $raw): ?float {
    $s = str_replace(',', '.', trim($raw));
    if (!preg_match('/^\d{1,3}(\.\d{1,4})?$/', $s)) {
        return null;
    }
    $v = (float)$s;
    return $v > 0 && $v <= 100 ? $v : null;
}

// Yüzde gösterimi: 8 -> "%8", 0.65 -> "%0,65"
function fmtRate(float $v): string {
    return '%' . rtrim(rtrim(number_format($v, 4, ',', ''), '0'), ',');
}

const BASIS_LABELS = ['ggr' => 'GGR', 'turnover' => 'Turnover'];
