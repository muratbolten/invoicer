<?php
// Sunucuda kullanıcı işlemleri. Parola sorulur, ekrana yazılmaz.
//   docker compose -f docker-compose.prod.yml exec app php tools/user.php add <kullanıcı>      kullanıcı ekler
//   docker compose -f docker-compose.prod.yml exec app php tools/user.php passwd <kullanıcı>   parola sıfırlar (ve aktif yapar)
//   docker compose -f docker-compose.prod.yml exec app php tools/user.php list
if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../lib.php';
require __DIR__ . '/../store.php';
require __DIR__ . '/../auth.php';

function askPassword(): string {
    $tty = function_exists('posix_isatty') ? posix_isatty(STDIN) : true;
    $read = function (string $prompt) use ($tty): string {
        fwrite(STDERR, $prompt);
        if ($tty) {
            shell_exec('stty -echo 2>/dev/null');
        }
        $line = rtrim((string)fgets(STDIN), "\r\n");
        if ($tty) {
            shell_exec('stty echo 2>/dev/null');
            fwrite(STDERR, "\n");
        }
        return $line;
    };
    $p = $read('Parola: ');
    if ($tty && $p !== $read('Parola (tekrar): ')) {
        fwrite(STDERR, "Parolalar aynı değil.\n");
        exit(1);
    }
    return $p;
}

[$cmd, $name] = [$argv[1] ?? '', $argv[2] ?? ''];
try {
    switch ($cmd) {
        case 'add':
            createUser($name, askPassword());
            echo "Kullanıcı eklendi: $name\n";
            break;
        case 'passwd':
            $stmt = store()->prepare('SELECT id FROM users WHERE username = ?');
            $stmt->execute([$name]);
            $id = (int)$stmt->fetchColumn() ?: throw new InvalidArgumentException("Kullanıcı yok: $name");
            setUserPassword($id, askPassword());
            store()->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$id]);
            store()->prepare('DELETE FROM login_failures WHERE username = ?')->execute([$name]);
            echo "Parola değiştirildi: $name\n";
            break;
        case 'list':
            foreach (store()->query('SELECT username, active, last_login_at FROM users ORDER BY username') as $u) {
                printf("%-24s %s  son giriş: %s\n", $u['username'], $u['active'] ? 'aktif' : 'PASİF', $u['last_login_at'] ?? '-');
            }
            break;
        default:
            fwrite(STDERR, "Kullanım: php tools/user.php add|passwd <kullanıcı> | list\n");
            exit(2);
    }
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
