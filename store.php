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
//   platform_games          platformun faturalanan oyunları (unique_game_id) ve bağlı oldukları fatura modeli
//   fx_rates                ay ortalaması kurlar: 1 base = rate quote (ör. 2026-10 EUR→TRY 55,43); kaynak Frankfurter ya da elle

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
    2 => "
        CREATE TABLE platform_games (
            org_id INTEGER NOT NULL REFERENCES platforms(org_id) ON DELETE CASCADE,
            game_id INTEGER NOT NULL,
            game_name TEXT NOT NULL,
            model_id INTEGER NOT NULL REFERENCES billing_models(id),
            created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now')),
            updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now')),
            PRIMARY KEY (org_id, game_id)
        );
        CREATE INDEX platform_games_model ON platform_games(model_id);
        CREATE TABLE fx_rates (
            month TEXT NOT NULL,
            base TEXT NOT NULL,
            quote TEXT NOT NULL,
            rate REAL NOT NULL CHECK (rate > 0),
            source TEXT NOT NULL CHECK (source IN ('frankfurter', 'manual')),
            updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now')),
            updated_by TEXT NOT NULL,
            PRIMARY KEY (month, base, quote)
        );",
    // Yedek kur kaynağı currency-api (fawazahmed0/exchange-api): source'a eklenir, days = ortalamaya giren gün sayısı
    3 => "
        CREATE TABLE fx_rates_new (
            month TEXT NOT NULL,
            base TEXT NOT NULL,
            quote TEXT NOT NULL,
            rate REAL NOT NULL CHECK (rate > 0),
            source TEXT NOT NULL CHECK (source IN ('frankfurter', 'currency-api', 'manual')),
            days INTEGER,
            updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now')),
            updated_by TEXT NOT NULL,
            PRIMARY KEY (month, base, quote)
        );
        INSERT INTO fx_rates_new (month, base, quote, rate, source, updated_at, updated_by)
            SELECT month, base, quote, rate, source, updated_at, updated_by FROM fx_rates;
        DROP TABLE fx_rates;
        ALTER TABLE fx_rates_new RENAME TO fx_rates;",
    // Kesilen faturalar: kesim anındaki her şey donmuş hâlde (platform adı, para birimi, satırlar, model, oran, kur).
    // Platform + ay için tek geçerli (issued) fatura; yeniden kesmek için önce iptal (cancelled kayıtta kalır).
    4 => "
        CREATE TABLE invoices (
            id INTEGER PRIMARY KEY,
            org_id INTEGER NOT NULL,
            org_name TEXT NOT NULL,
            month TEXT NOT NULL,
            currency TEXT NOT NULL,
            total REAL NOT NULL,
            status TEXT NOT NULL DEFAULT 'issued' CHECK (status IN ('issued', 'cancelled')),
            accounting_no TEXT,
            summary TEXT NOT NULL DEFAULT '{}',
            issued_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now')),
            issued_by TEXT NOT NULL,
            cancelled_at TEXT,
            cancelled_by TEXT,
            cancel_reason TEXT
        );
        CREATE UNIQUE INDEX invoices_one_issued ON invoices(org_id, month) WHERE status = 'issued';
        CREATE TABLE invoice_lines (
            invoice_id INTEGER NOT NULL REFERENCES invoices(id),
            subscriber_id INTEGER NOT NULL,
            subscriber_name TEXT NOT NULL,
            game_id INTEGER NOT NULL,
            game_name TEXT NOT NULL,
            currency TEXT NOT NULL,
            bets INTEGER NOT NULL,
            sell REAL NOT NULL,
            paid REAL NOT NULL,
            model TEXT NOT NULL,
            basis TEXT NOT NULL,
            rate REAL NOT NULL,
            commission REAL NOT NULL,
            fx_rate REAL NOT NULL,
            fx_source TEXT NOT NULL,
            amount REAL NOT NULL
        );
        CREATE INDEX invoice_lines_invoice ON invoice_lines(invoice_id);",
    // Operatör kırılımlı hesap: 1 = negatif operatör + oyun + para birimi satırında 0'a kesilir (operatörler arası mahsup yok);
    // 0 = oyun + para birimi toplamında kesilir (aynı oyunda operatörler mahsuplaşır; eski Excel/query davranışı).
    5 => "ALTER TABLE platforms ADD COLUMN operator_split INTEGER NOT NULL DEFAULT 1;",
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

function modelInUse(int $modelId): int {
    $stmt = store()->prepare('SELECT COUNT(*) FROM platform_games WHERE model_id = ?');
    $stmt->execute([$modelId]);
    return (int)$stmt->fetchColumn();
}

// ---- Platform oyunları ----

function platformGames(int $orgId): array {
    $stmt = store()->prepare('SELECT g.*, m.nickname, m.basis, m.rate FROM platform_games g
        JOIN billing_models m ON m.id = g.model_id WHERE g.org_id = ? ORDER BY g.game_name, g.game_id');
    $stmt->execute([$orgId]);
    return array_column($stmt->fetchAll(), null, 'game_id');
}

// Oyunları ekler ya da modelini değiştirir. $games: [game_id => ['name' => ..., 'model_id' => ...]]. Değişen sayısı döner.
function savePlatformGames(int $orgId, array $games, string $username): int {
    $db = store();
    $models = array_flip(array_map('intval', array_column(billingModels($orgId), 'id')));
    $current = platformGames($orgId);
    $changed = 0;
    $db->beginTransaction();
    try {
        foreach ($games as $gameId => $g) {
            $modelId = (int)$g['model_id'];
            if (!isset($models[$modelId])) {
                throw new InvalidArgumentException("Oyun $gameId için geçersiz model.");
            }
            $old = $current[$gameId] ?? null;
            if ($old && (int)$old['model_id'] === $modelId) {
                continue;
            }
            if ($old) {
                $db->prepare("UPDATE platform_games SET model_id = ?, updated_at = strftime('%Y-%m-%dT%H:%M:%SZ', 'now') WHERE org_id = ? AND game_id = ?")
                    ->execute([$modelId, $orgId, $gameId]);
            } else {
                $db->prepare('INSERT INTO platform_games (org_id, game_id, game_name, model_id) VALUES (?, ?, ?, ?)')
                    ->execute([$orgId, $gameId, $g['name'], $modelId]);
            }
            logChange($username, 'platform_game', $orgId, $old ? 'update' : 'add', ['org_id' => $orgId, 'game_id' => (int)$gameId,
                'game_name' => $old['game_name'] ?? $g['name'], 'old_model' => $old['nickname'] ?? null,
                'new_model' => billingModel($modelId)['nickname']]);
            $changed++;
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return $changed;
}

// ---- Kurlar ----

// Faturalanan platformların fatura para birimleri (kur bunlardan diğerlerine); hiç yoksa EUR.
function invoiceBases(): array {
    $b = store()->query("SELECT DISTINCT currency FROM platforms WHERE status = 'active' AND currency IS NOT NULL ORDER BY currency")
        ->fetchAll(PDO::FETCH_COLUMN);
    return $b ?: ['EUR'];
}

function storedRates(string $month): array {
    $stmt = store()->prepare('SELECT * FROM fx_rates WHERE month = ? ORDER BY base, quote');
    $stmt->execute([$month]);
    return $stmt->fetchAll();
}

function saveRate(string $month, string $base, string $quote, float $rate, string $source, string $username, ?int $days = null): void {
    $stmt = store()->prepare('SELECT rate, source FROM fx_rates WHERE month = ? AND base = ? AND quote = ?');
    $stmt->execute([$month, $base, $quote]);
    $old = $stmt->fetch() ?: null;
    store()->prepare("INSERT INTO fx_rates (month, base, quote, rate, source, days, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?)
        ON CONFLICT (month, base, quote) DO UPDATE SET rate = excluded.rate, source = excluded.source, days = excluded.days,
        updated_at = strftime('%Y-%m-%dT%H:%M:%SZ', 'now'), updated_by = excluded.updated_by")
        ->execute([$month, $base, $quote, $rate, $source, $days, $username]);
    if (!$old || (float)$old['rate'] !== $rate || $old['source'] !== $source) {
        logChange($username, 'fx_rate', null, $old ? 'update' : 'add', ['month' => $month, 'base' => $base, 'quote' => $quote,
            'old' => $old, 'new' => ['rate' => $rate, 'source' => $source]]);
    }
}

// ---- Faturalar ----

function invoices(?int $orgId = null): array {
    $sql = 'SELECT * FROM invoices' . ($orgId ? ' WHERE org_id = ?' : '') . ' ORDER BY month DESC, org_name, id DESC';
    $stmt = store()->prepare($sql);
    $stmt->execute($orgId ? [$orgId] : []);
    return $stmt->fetchAll();
}

function invoice(int $id): ?array {
    $stmt = store()->prepare('SELECT * FROM invoices WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function issuedInvoice(int $orgId, string $month): ?array {
    $stmt = store()->prepare("SELECT * FROM invoices WHERE org_id = ? AND month = ? AND status = 'issued'");
    $stmt->execute([$orgId, $month]);
    return $stmt->fetch() ?: null;
}

function invoiceLines(int $id): array {
    $stmt = store()->prepare('SELECT * FROM invoice_lines WHERE invoice_id = ? ORDER BY subscriber_name, subscriber_id, game_name, game_id, currency');
    $stmt->execute([$id]);
    return $stmt->fetchAll();
}

// Hesaplanmış faturayı (buildInvoice sonucu) dondurarak kaydeder. Döner: fatura id.
function saveInvoice(array $p, string $month, array $calc, string $username): int {
    $db = store();
    $db->beginTransaction();
    try {
        $db->prepare('INSERT INTO invoices (org_id, org_name, month, currency, total, summary, issued_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([(int)$p['org_id'], $p['name'], $month, $p['currency'], $calc['total'],
                json_encode(['operator_split' => $calc['operator_split'], 'models' => $calc['models'], 'fx' => $calc['fx'], 'pending' => $calc['pending'],
                    'skipped' => array_keys($calc['skipped'])], JSON_UNESCAPED_UNICODE), $username]);
        $id = (int)$db->lastInsertId();
        $ins = $db->prepare('INSERT INTO invoice_lines (invoice_id, subscriber_id, subscriber_name, game_id, game_name, currency,
            bets, sell, paid, model, basis, rate, commission, fx_rate, fx_source, amount) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($calc['lines'] as $l) {
            $ins->execute([$id, $l['subscriber_id'], $l['subscriber_name'], $l['game_id'], $l['game_name'], $l['currency'],
                $l['bets'], $l['sell'], $l['paid'], $l['model'], $l['basis'], $l['rate'], $l['commission'],
                $l['fx_rate'], $l['fx_source'], $l['amount']]);
        }
        logChange($username, 'invoice', $id, 'issue', ['org_id' => (int)$p['org_id'], 'month' => $month,
            'currency' => $p['currency'], 'total' => $calc['total']]);
        $db->commit();
        return $id;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}
