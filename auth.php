<?php
// Invoicer'ın kendi girişi (reporter'dan sadeleştirildi): tek rol, kullanıcılar store.php'deki SQLite'ta.
// İlk kullanıcı ve unutulan parola: tools/user.php. Sayfalar: $user = requireUser(); formlar: csrfField() + checkCsrf().
// Hatalı giriş kilidi: 15 dk içinde kullanıcı adı başına 5, IP başına 20 deneme. Oturum: INVOICER_SESSION_IDLE_HOURS (12).

const AUTH_MIN_PASSWORD = 10;
const AUTH_LOCK_WINDOW = 900;
const AUTH_LOCK_USER = 5;
const AUTH_LOCK_IP = 20;

// İstemcinin IP'si: önde Caddy var (nginx yalnızca ondan kabul eder), gerçek IP X-Forwarded-For'un ilk elemanı
function clientIp(): string {
    $fwd = trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0]);
    return filter_var($fwd, FILTER_VALIDATE_IP) ? $fwd : (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

function startSession(): void {
    global $config;
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $idle = max(1, (int)($config['session_idle_hours'] ?? 12)) * 3600;
    $dir = (string)($config['session_dir'] ?? '/data/sessions');
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    session_save_path($dir);
    ini_set('session.gc_maxlifetime', (string)$idle);
    ini_set('session.use_strict_mode', '1');
    $https = ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || !empty($_SERVER['HTTPS']);
    session_name('invoicer_sid');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
    if (isset($_SESSION['seen']) && time() - $_SESSION['seen'] > $idle) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['seen'] = time();
}

function currentUser(): ?array {
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    startSession();
    $user = null;
    if (!empty($_SESSION['uid'])) {
        $stmt = store()->prepare('SELECT id, username FROM users WHERE id = ? AND active = 1');
        $stmt->execute([$_SESSION['uid']]);
        $user = $stmt->fetch() ?: null;
    }
    return $user;
}

function requireUser(): array {
    $user = currentUser();
    if (!$user) {
        $next = (string)($_SERVER['REQUEST_URI'] ?? '');
        header('Location: login.php' . (safeNext($next) ? '?next=' . urlencode($next) : ''));
        exit;
    }
    header('Cache-Control: private, no-store');
    header('X-Frame-Options: DENY');
    return $user;
}

// Girişten sonra dönülecek adres: yalnızca bu sitedeki bir sayfa (açık yönlendirme olmasın)
function safeNext(string $next): bool {
    return (bool)preg_match('~^/(?!/)[A-Za-z0-9_./?=&%+\-:,]*$~', $next) && !str_starts_with($next, '/login.php');
}

function csrfToken(): string {
    startSession();
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function csrfField(): string {
    return '<input type="hidden" name="csrf" value="' . csrfToken() . '">';
}

function checkCsrf(): void {
    if (!hash_equals(csrfToken(), (string)($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Form süresi doldu, sayfayı yenileyip tekrar deneyin.');
    }
}

// Giriş denemesi. Dönen: kullanıcı satırı ya da hata metni.
function attemptLogin(string $username, string $password): array|string {
    $db = store();
    $ip = clientIp();
    $since = time() - AUTH_LOCK_WINDOW;
    $db->prepare('DELETE FROM login_failures WHERE at < ?')->execute([$since]);
    $count = function (string $col, string $val) use ($db, $since): int {
        $stmt = $db->prepare("SELECT COUNT(*) FROM login_failures WHERE $col = ? AND at >= ?");
        $stmt->execute([$val, $since]);
        return (int)$stmt->fetchColumn();
    };
    if ($count('username', $username) >= AUTH_LOCK_USER || $count('ip', $ip) >= AUTH_LOCK_IP) {
        return 'Çok fazla hatalı deneme. ' . (AUTH_LOCK_WINDOW / 60) . ' dakika sonra tekrar deneyin.';
    }
    $stmt = $db->prepare('SELECT id, username, password_hash, active FROM users WHERE username = ?');
    $stmt->execute([$username]);
    $row = $stmt->fetch();
    // Kullanıcı yoksa da hash doğrulanır: yanıt süresinden kullanıcı adının varlığı anlaşılmasın
    $ok = password_verify($password, $row['password_hash'] ?? '$2y$10$19f6ko4QsLq.lBeJIIbf8efmgd96zvIWgnEzs9UcPBKM94Htw4mPC');
    if (!$row || !$ok || !$row['active']) {
        $db->prepare('INSERT INTO login_failures (username, ip, at) VALUES (?, ?, ?)')->execute([$username, $ip, time()]);
        error_log('invoicer: giriş başarısız: kullanıcı=' . preg_replace('/[^A-Za-z0-9._@-]/', '', $username) . " ip=$ip");
        return 'Kullanıcı adı veya parola hatalı.';
    }
    if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
        $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $row['id']]);
    }
    $db->prepare('DELETE FROM login_failures WHERE username = ?')->execute([$username]);
    $db->prepare("UPDATE users SET last_login_at = strftime('%Y-%m-%dT%H:%M:%SZ', 'now') WHERE id = ?")->execute([$row['id']]);
    startSession();
    session_regenerate_id(true);
    $_SESSION = ['uid' => (int)$row['id'], 'seen' => time()];
    return $row;
}

function logout(): void {
    startSession();
    $_SESSION = [];
    $p = session_get_cookie_params();
    setcookie(session_name(), '', ['expires' => time() - 3600] + array_intersect_key($p, array_flip(['path', 'secure', 'httponly', 'samesite'])));
    session_destroy();
}

function validUsername(string $u): bool {
    return (bool)preg_match('/^[A-Za-z0-9._@-]{3,64}$/', $u);
}

function passwordProblem(string $p): ?string {
    return mb_strlen($p) < AUTH_MIN_PASSWORD ? 'Parola en az ' . AUTH_MIN_PASSWORD . ' karakter olmalı.' : null;
}

function createUser(string $username, string $password): int {
    if (!validUsername($username)) {
        throw new InvalidArgumentException('Kullanıcı adı 3–64 karakter olmalı; harf, rakam ve . _ - @ kullanılabilir.');
    }
    if ($p = passwordProblem($password)) {
        throw new InvalidArgumentException($p);
    }
    $stmt = store()->prepare('SELECT 1 FROM users WHERE username = ?');
    $stmt->execute([$username]);
    if ($stmt->fetchColumn()) {
        throw new InvalidArgumentException('Bu kullanıcı adı zaten var.');
    }
    store()->prepare('INSERT INTO users (username, password_hash) VALUES (?, ?)')->execute([$username, password_hash($password, PASSWORD_DEFAULT)]);
    return (int)store()->lastInsertId();
}

function setUserPassword(int $userId, string $password): void {
    if ($p = passwordProblem($password)) {
        throw new InvalidArgumentException($p);
    }
    store()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
}
