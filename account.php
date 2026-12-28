<?php
// Hesabım: parola değiştirme ve çıkış.
require __DIR__ . '/lib.php';
require __DIR__ . '/store.php';
require __DIR__ . '/auth.php';
$user = requireUser();
require __DIR__ . '/layout.php';

$note = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    checkCsrf();
    if (isset($_POST['logout'])) {
        logout();
        header('Location: login.php', true, 303);
        exit;
    }
    $stmt = store()->prepare('SELECT password_hash FROM users WHERE id = ?');
    $stmt->execute([$user['id']]);
    $new = (string)($_POST['new'] ?? '');
    if (!password_verify((string)($_POST['current'] ?? ''), (string)$stmt->fetchColumn())) {
        $note = ['error', 'Mevcut parola hatalı.'];
    } elseif ($new !== (string)($_POST['repeat'] ?? '')) {
        $note = ['error', 'Yeni parolalar aynı değil.'];
    } else {
        try {
            setUserPassword((int)$user['id'], $new);
            $note = ['ok', 'Parolanız değiştirildi.'];
        } catch (InvalidArgumentException $e) {
            $note = ['error', $e->getMessage()];
        }
    }
}

layoutStart('Hesabım', 'account');
?>
<div class="page-head"><div><h1>Hesabım</h1><p><?= h($user['username']) ?></p></div></div>
<?= noticeBox($note) ?>
<form method="post" class="card form-card stack">
  <h3>Parola değiştir</h3>
  <?= csrfField() ?>
  <input type="text" name="username" value="<?= h($user['username']) ?>" autocomplete="username" hidden>
  <label class="field"><span>Mevcut</span><input type="password" name="current" autocomplete="current-password" required></label>
  <label class="field"><span>Yeni</span><input type="password" name="new" autocomplete="new-password" minlength="<?= AUTH_MIN_PASSWORD ?>" required></label>
  <label class="field"><span>Yeni (tekrar)</span><input type="password" name="repeat" autocomplete="new-password" minlength="<?= AUTH_MIN_PASSWORD ?>" required></label>
  <button type="submit" class="btn primary">Değiştir</button>
</form>
<form method="post" class="card form-card">
  <?= csrfField() ?>
  <button type="submit" name="logout" value="1" class="btn warn">Çıkış</button>
</form>
<?php layoutEnd();
