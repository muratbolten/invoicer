<?php
// Invoicer'ın kendi veritabanı (SQLite, varsayılan /data/invoicer.sqlite). Wholex'e hiçbir şey yazılmaz.
// Şema sürümü PRAGMA user_version ile tutulur; yeni sürümde storeMigrate() eksik adımları sırayla uygular.
//
// Tablolar:
//   users, login_failures   giriş (auth.php)
//   platforms               Wholex organizations'tan eklenen platformlar: fatura para birimi, varsayılan fatura modeli,
//                           durum (active: faturalanır, ignored: faturalanmaz, ör. test platformu). active için para birimi
//                           ve varsayılan model zorunluluğu uygulamada (addPlatform, platform.php) denetlenir.
//   billing_models          platformun fatura modelleri: nickname (ör. VCH), tip (ggr|turnover), oran (yüzde, ör. 8)
//   change_log              her değişiklik: kim, ne zaman, ne (eski/yeni değer JSON)

const STORE_MIGRATIONS = [
    1 => "
        CREATE TABLE users (
            id INTEGER PRIMARY KEY,
            username TEXT NOT NULL UNIQUE COLLATE NOCASE,
            password_hash TEXT NOT NULL,
            active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now')),
            last_login_at TEXT
        );
        CREATE TABLE login_failures (
            username TEXT NOT NULL COLLATE NOCASE,
            ip TEXT NOT NULL,
            at INTEGER NOT NULL
        );
        CREATE INDEX login_failures_at ON login_failures(at);
        CREATE TABLE platforms (
            org_id INTEGER PRIMARY KEY,
            name TEXT NOT NULL,
            business_id INTEGER,
            status TEXT NOT NULL CHECK (status IN ('active', 'ignored')),
            currency TEXT CHECK (currency IS NULL OR length(currency) = 3),
            default_model_id INTEGER REFERENCES billing_models(id) DEFERRABLE INITIALLY DEFERRED,
            note TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now')),
            updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now'))
        );
        CREATE TABLE billing_models (
            id INTEGER PRIMARY KEY,
            org_id INTEGER NOT NULL REFERENCES platforms(org_id) ON DELETE CASCADE,
            nickname TEXT NOT NULL COLLATE NOCASE,
            basis TEXT NOT NULL CHECK (basis IN ('ggr', 'turnover')),
            rate REAL NOT NULL CHECK (rate > 0 AND rate <= 100),
            created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now')),
            UNIQUE (org_id, nickname)
        );
        CREATE TABLE change_log (
            id INTEGER PRIMARY KEY,
            at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now')),
            username TEXT NOT NULL,
            entity TEXT NOT NULL,
            entity_id INTEGER,
            action TEXT NOT NULL,
            detail TEXT NOT NULL DEFAULT '{}'
        );
        CREATE INDEX change_log_entity ON change_log(entity, entity_id);",
];

function store(): PDO {
    global $config;
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $path = (string)($config['store'] ?? '/data/invoicer.sqlite');
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA journal_mode = WAL; PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000;');
    storeMigrate($pdo);
    return $pdo;
}

function storeMigrate(PDO $pdo): void {
    $version = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    foreach (STORE_MIGRATIONS as $v => $sql) {
        if ($v <= $version) {
            continue;
        }
        $pdo->beginTransaction();
        $pdo->exec($sql);
        $pdo->exec("PRAGMA user_version = $v");
        $pdo->commit();
    }
}

function logChange(string $username, string $entity, ?int $id, string $action, array $detail = []): void {
    store()->prepare('INSERT INTO change_log (username, entity, entity_id, action, detail) VALUES (?, ?, ?, ?, ?)')
        ->execute([$username, $entity, $id, $action, json_encode($detail, JSON_UNESCAPED_UNICODE)]);
}

// ---- Platformlar ----

function platforms(): array {
    return store()->query('
        SELECT p.*, m.nickname AS default_nickname, m.basis AS default_basis, m.rate AS default_rate,
               (SELECT COUNT(*) FROM billing_models b WHERE b.org_id = p.org_id) AS model_count
        FROM platforms p LEFT JOIN billing_models m ON m.id = p.default_model_id
        ORDER BY p.status, p.org_id')->fetchAll();
}

function platform(int $orgId): ?array {
    $stmt = store()->prepare('SELECT * FROM platforms WHERE org_id = ?');
    $stmt->execute([$orgId]);
    return $stmt->fetch() ?: null;
}

function billingModels(int $orgId): array {
    $stmt = store()->prepare('SELECT * FROM billing_models WHERE org_id = ? ORDER BY nickname');
    $stmt->execute([$orgId]);
    return $stmt->fetchAll();
}

function billingModel(int $id): ?array {
    $stmt = store()->prepare('SELECT * FROM billing_models WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

// Wholex'te olup invoicer'da henüz kaydı olmayan platformlar (sorulacaklar)
function newPlatforms(array $wholexPlatforms): array {
    $known = array_flip(array_map('intval', store()->query('SELECT org_id FROM platforms')->fetchAll(PDO::FETCH_COLUMN)));
    return array_values(array_filter($wholexPlatforms, fn($p) => !isset($known[(int)$p['id']])));
}

// Platform ekler: active ise para birimi ve ilk (varsayılan) fatura modeliyle, ignored ise yalnızca adıyla.
function addPlatform(array $wx, string $status, ?string $currency, ?array $model, string $username): void {
    $db = store();
    $db->beginTransaction();
    try {
        $db->prepare('INSERT INTO platforms (org_id, name, business_id, status, currency) VALUES (?, ?, ?, ?, ?)')
            ->execute([(int)$wx['id'], $wx['name'], $wx['business_id'], $status, $status === 'active' ? $currency : null]);
        $modelId = null;
        if ($status === 'active') {
            $modelId = insertModel((int)$wx['id'], $model);
            $db->prepare('UPDATE platforms SET default_model_id = ? WHERE org_id = ?')->execute([$modelId, (int)$wx['id']]);
        }
        logChange($username, 'platform', (int)$wx['id'], 'add', ['name' => $wx['name'], 'status' => $status,
            'currency' => $currency, 'model' => $model]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

function insertModel(int $orgId, array $m): int {
    store()->prepare('INSERT INTO billing_models (org_id, nickname, basis, rate) VALUES (?, ?, ?, ?)')
        ->execute([$orgId, $m['nickname'], $m['basis'], $m['rate']]);
    return (int)store()->lastInsertId();
}

function nicknameTaken(int $orgId, string $nickname, ?int $exceptId = null): bool {
    $stmt = store()->prepare('SELECT 1 FROM billing_models WHERE org_id = ? AND nickname = ? AND id IS NOT ?');
    $stmt->execute([$orgId, $nickname, $exceptId]);
    return (bool)$stmt->fetchColumn();
}

// Form alanlarından fatura modeli; [model, hata]
function parseModelForm(array $post, string $prefix = ''): array {
    $nickname = trim((string)($post[$prefix . 'nickname'] ?? ''));
    $basis = (string)($post[$prefix . 'basis'] ?? '');
    $rate = parseRate((string)($post[$prefix . 'rate'] ?? ''));
    if (!preg_match('/^[\p{L}\p{N} ._\-\/%]{1,32}$/u', $nickname)) {
        return [null, 'Model adı (nickname) 1–32 karakter olmalı: harf, rakam, boşluk ve . _ - / %.'];
    }
    if (!isset(BASIS_LABELS[$basis])) {
        return [null, 'Fatura tipi seçin (GGR ya da Turnover).'];
    }
    if ($rate === null) {
        return [null, 'Oran yüzde olarak girilmeli: 0\'dan büyük, en çok 100, en çok 4 ondalık (ör. 8 ya da 0,65).'];
    }
    return [['nickname' => $nickname, 'basis' => $basis, 'rate' => $rate], null];
}
