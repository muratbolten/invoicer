<?php
// Platform ayrıntısı: durum, fatura para birimi, varsayılan model, not; fatura modelleri (ekle / düzenle / sil);
// değişiklik geçmişi. Model değişiklikleri yalnızca bundan sonra kesilecek faturaları etkiler (kesilen faturalar dondurulur).
require __DIR__ . '/lib.php';
require __DIR__ . '/store.php';
require __DIR__ . '/auth.php';
$user = requireUser();
require __DIR__ . '/layout.php';

$orgId = (int)($_GET['id'] ?? 0);
$p = platform($orgId);
if (!$p) {
    http_response_code(404);
    exit('Platform bulunamadı.');
}
$note = null;
$db = store();
$back = function (string $msg) use ($orgId): never {
    header('Location: platform.php?id=' . $orgId . '&ok=' . urlencode($msg), true, 303);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    checkCsrf();
    $action = (string)($_POST['action'] ?? '');
    $models = billingModels($orgId);
    $modelIds = array_map('intval', array_column($models, 'id'));

    if ($action === 'platform') {
        $status = ($_POST['status'] ?? '') === 'ignored' ? 'ignored' : 'active';
        $currency = strtoupper(trim((string)($_POST['currency'] ?? '')));
        $default = (int)($_POST['default_model_id'] ?? 0);
        $pnote = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 500);
        $split = isset($_POST['operator_split']) ? 1 : 0;
        if ($status === 'active' && !$models) {
            $note = ['error', 'Faturalanır yapmak için önce aşağıdan bir fatura modeli ekleyin.'];
        } elseif ($status === 'active' && !validCurrency($currency)) {
            $note = ['error', 'Fatura para birimi 3 harfli kod olmalı (ör. EUR).'];
        } elseif ($status === 'active' && !in_array($default, $modelIds, true)) {
            $note = ['error', 'Varsayılan modeli seçin.'];
        } else {
            $new = ['status' => $status, 'currency' => $currency !== '' ? $currency : null,
                'default_model_id' => in_array($default, $modelIds, true) ? $default : null, 'note' => $pnote,
                'operator_split' => $split];
            $old = array_intersect_key($p, $new);
            $db->beginTransaction();
            $db->prepare("UPDATE platforms SET status = ?, currency = ?, default_model_id = ?, note = ?, operator_split = ?,
                updated_at = strftime('%Y-%m-%dT%H:%M:%SZ', 'now') WHERE org_id = ?")
                ->execute([$new['status'], $new['currency'], $new['default_model_id'], $new['note'], $split, $orgId]);
            logChange($user['username'], 'platform', $orgId, 'update', ['old' => $old, 'new' => $new]);
            $db->commit();
            $back('Platform kaydedildi.');
        }
    } elseif ($action === 'delete_platform') {
        // Yanlış eklenen platform: modelleri ve oyunlarıyla silinir, Wholex'te duruyorsa yeni platformlar listesine döner.
        $games = platformGames($orgId);
        $db->beginTransaction();
        $db->prepare('DELETE FROM platform_games WHERE org_id = ?')->execute([$orgId]);
        $db->prepare('UPDATE platforms SET default_model_id = NULL WHERE org_id = ?')->execute([$orgId]);
        $db->prepare('DELETE FROM billing_models WHERE org_id = ?')->execute([$orgId]);
        $db->prepare('DELETE FROM platforms WHERE org_id = ?')->execute([$orgId]);
        logChange($user['username'], 'platform', $orgId, 'delete', ['old' => $p, 'models' => $models,
            'games' => count($games)]);
        $db->commit();
        header('Location: platforms.php?ok=' . rawurlencode("{$p['name']} silindi."), true, 303);
        exit;
    } elseif ($action === 'add_model') {
        [$m, $err] = parseModelForm($_POST);
        if (!$err && nicknameTaken($orgId, $m['nickname'])) {
            $err = "Bu platformda \"{$m['nickname']}\" adlı bir model zaten var.";
        }
        if ($err) {
            $note = ['error', $err];
        } else {
            $db->beginTransaction();
            $id = insertModel($orgId, $m);
            logChange($user['username'], 'billing_model', $id, 'add', ['org_id' => $orgId] + $m);
            $db->commit();
            $back("{$m['nickname']} modeli eklendi.");
        }
    } elseif ($action === 'edit_model' || $action === 'delete_model') {
        $id = (int)($_POST['model_id'] ?? 0);
        $old = in_array($id, $modelIds, true) ? billingModel($id) : null;
        if (!$old) {
            $note = ['error', 'Model bulunamadı.'];
        } elseif ($action === 'delete_model') {
            if ((int)$p['default_model_id'] === $id) {
                $note = ['error', 'Varsayılan model silinemez; önce başka bir modeli varsayılan yapın.'];
            } elseif ($n = modelInUse($id)) {
                $note = ['error', "{$old['nickname']} modeli $n oyunda kullanılıyor; önce oyunları başka modele bağlayın."];
            } else {
                $db->beginTransaction();
                $db->prepare('DELETE FROM billing_models WHERE id = ?')->execute([$id]);
                logChange($user['username'], 'billing_model', $id, 'delete', ['org_id' => $orgId, 'old' => $old]);
                $db->commit();
                $back("{$old['nickname']} modeli silindi.");
            }
        } else {
            [$m, $err] = parseModelForm($_POST);
            if (!$err && nicknameTaken($orgId, $m['nickname'], $id)) {
                $err = "Bu platformda \"{$m['nickname']}\" adlı bir model zaten var.";
            }
            if ($err) {
                $note = ['error', $err];
            } else {
                $db->beginTransaction();
                $db->prepare('UPDATE billing_models SET nickname = ?, basis = ?, rate = ? WHERE id = ?')
                    ->execute([$m['nickname'], $m['basis'], $m['rate'], $id]);
                logChange($user['username'], 'billing_model', $id, 'update', ['org_id' => $orgId,
                    'old' => array_intersect_key($old, $m), 'new' => $m]);
                $db->commit();
                $back("{$m['nickname']} modeli kaydedildi.");
            }
        }
    }
}
if (!$note && isset($_GET['ok'])) {
    $note = ['ok', mb_substr((string)$_GET['ok'], 0, 200)];
}

$p = platform($orgId);
$models = billingModels($orgId);
$stmt = $db->prepare("SELECT * FROM change_log WHERE (entity = 'platform' AND entity_id = :o)
    OR (entity = 'billing_model' AND json_extract(detail, '$.org_id') = :o) ORDER BY id DESC LIMIT 50");
$stmt->execute(['o' => $orgId]);
$history = $stmt->fetchAll();

const HISTORY_FIELDS = ['status' => 'durum', 'currency' => 'para birimi', 'default_model_id' => 'varsayılan model', 'note' => 'not',
    'operator_split' => 'operatör kırılımlı hesap'];

function historyValue(string $key, mixed $v): string {
    return match (true) {
        $v === null || $v === '' => '-',
        $key === 'status' => $v === 'active' ? 'faturalanır' : 'faturalanmaz',
        $key === 'operator_split' => (int)$v ? 'açık' : 'kapalı',
        $key === 'default_model_id' => (billingModel((int)$v)['nickname'] ?? "#$v"),
        default => (string)$v,
    };
}

function historyText(array $row): string {
    $d = json_decode($row['detail'], true) ?: [];
    $m = fn(array $x) => ($x['nickname'] ?? '') . ' ' . (BASIS_LABELS[$x['basis'] ?? ''] ?? '') . ' ' . (isset($x['rate']) ? fmtRate((float)$x['rate']) : '');
    return match ($row['entity'] . '.' . $row['action']) {
        'platform.add' => 'Platform eklendi: ' . ($d['status'] === 'active' ? "faturalanır, {$d['currency']}, model " . $m($d['model'] ?? []) : 'faturalanmaz'),
        'platform.update' => 'Platform güncellendi: ' . implode(', ', array_map(fn($k) => (HISTORY_FIELDS[$k] ?? $k) . ' '
            . historyValue($k, $d['old'][$k] ?? null) . ' → ' . historyValue($k, $d['new'][$k] ?? null), array_keys(array_filter($d['new'] ?? [],
            fn($v, $k) => ($d['old'][$k] ?? null) != $v, ARRAY_FILTER_USE_BOTH)))),
        'platform.delete' => 'Platform silindi',
        'billing_model.add' => 'Model eklendi: ' . $m($d),
        'billing_model.update' => 'Model değişti: ' . $m($d['old'] ?? []) . ' → ' . $m($d['new'] ?? []),
        'billing_model.delete' => 'Model silindi: ' . $m($d['old'] ?? []),
        default => $row['entity'] . ' ' . $row['action'],
    };
}

layoutStart($p['name'], 'platforms');
?>
<div class="page-head"><div><h1><?= h($p['name']) ?></h1>
  <p>Platform ID <?= (int)$p['org_id'] ?> · <a href="platforms.php">Platformlar</a></p></div></div>
<?= noticeBox($note) ?>

<form method="post" class="card form-card stack">
  <h3>Platform</h3>
  <?= csrfField() ?><input type="hidden" name="action" value="platform">
  <label class="field"><span>Durum</span><select name="status">
    <option value="active">Faturalanır</option>
    <option value="ignored"<?= $p['status'] === 'ignored' ? ' selected' : '' ?>>Faturalanmaz</option>
  </select></label>
  <label class="field"><span>Fatura para birimi</span><input name="currency" maxlength="3" value="<?= h($p['currency'] ?? '') ?>" placeholder="EUR" style="text-transform:uppercase"></label>
  <label class="field"><span>Varsayılan model</span><select name="default_model_id">
    <option value="">-</option>
    <?php foreach ($models as $m): ?><option value="<?= (int)$m['id'] ?>"<?= (int)$p['default_model_id'] === (int)$m['id'] ? ' selected' : '' ?>><?= h($m['nickname']) ?> · <?= BASIS_LABELS[$m['basis']] ?> <?= fmtRate((float)$m['rate']) ?></option><?php endforeach; ?>
  </select></label>
  <label class="field"><span>Not</span><input name="note" maxlength="500" value="<?= h($p['note']) ?>"></label>
  <label class="check"><input type="checkbox" name="operator_split" value="1"<?= (int)$p['operator_split'] ? ' checked' : '' ?>> Operatör kırılımlı hesapla</label>
  <p class="help muted">Açık: negatif tutar her operatör + oyun + para birimi satırında 0'a kesilir, operatörler mahsuplaşmaz.
    Kapalı: negatif tutar oyun + para birimi toplamında 0'a kesilir, aynı oyunda operatörlerin negatifi diğerlerinden düşülür
    (eski Excel/query hesabı). Ekte operatör kırılımı her iki durumda da görünür.</p>
  <p class="help muted">Yeni gelen oyunlar varsayılan modelle önünüze gelir.</p>
  <button type="submit" class="btn primary">Kaydet</button>
</form>

<div class="card tbl-card">
  <div class="card-h"><h3>Fatura modelleri</h3></div>
  <p class="empty">Her model bir nickname, tip ve orandır (ör. VCH · GGR %8). Oyunlar bir modele bağlanır; faturada model bazında ara toplam çıkar. Değişiklik yalnızca bundan sonra kesilecek faturaları etkiler.</p>
  <table class="tbl">
    <thead><tr><th>Model adı</th><th>Tip</th><th>Oran (%)</th><th></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($models as $m): $fid = 'm-' . (int)$m['id']; $isDefault = (int)$p['default_model_id'] === (int)$m['id']; ?>
      <tr>
        <td><input name="nickname" form="<?= $fid ?>" size="14" maxlength="32" value="<?= h($m['nickname']) ?>"></td>
        <td><select name="basis" form="<?= $fid ?>"><?php foreach (BASIS_LABELS as $k => $l): ?><option value="<?= $k ?>"<?= $m['basis'] === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></td>
        <td><input name="rate" form="<?= $fid ?>" size="7" inputmode="decimal" value="<?= h(rtrim(rtrim(number_format((float)$m['rate'], 4, ',', ''), '0'), ',')) ?>"></td>
        <td><?= $isDefault ? '<span class="tag admin">Varsayılan</span>' : '' ?></td>
        <td class="r"><span class="row-act">
          <button type="submit" form="<?= $fid ?>" name="action" value="edit_model">Kaydet</button>
          <?php if (!$isDefault): ?><button type="submit" form="<?= $fid ?>" name="action" value="delete_model" data-confirm="<?= h($m['nickname']) ?> modeli silinsin mi?">Sil</button><?php endif; ?>
        </span></td>
      </tr>
    <?php endforeach; ?>
      <tr>
        <td><input name="nickname" form="m-new" size="14" maxlength="32" placeholder="Yeni model"></td>
        <td><select name="basis" form="m-new"><?php foreach (BASIS_LABELS as $k => $l): ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach; ?></select></td>
        <td><input name="rate" form="m-new" size="7" inputmode="decimal" placeholder="8"></td>
        <td></td>
        <td class="r"><span class="row-act"><button type="submit" form="m-new" name="action" value="add_model">Ekle</button></span></td>
      </tr>
    </tbody>
  </table>
  <?php foreach ($models as $m): ?><form method="post" id="m-<?= (int)$m['id'] ?>" hidden><?= csrfField() ?><input type="hidden" name="model_id" value="<?= (int)$m['id'] ?>"></form><?php endforeach; ?>
  <form method="post" id="m-new" hidden><?= csrfField() ?></form>
</div>

<div class="card tbl-card">
  <div class="card-h"><h3>Değişiklik geçmişi</h3></div>
  <?php if (!$history): ?><p class="empty">Kayıt yok.</p><?php else: ?>
  <table class="tbl">
    <thead><tr><th>Zaman (UTC)</th><th>Kullanıcı</th><th>Değişiklik</th></tr></thead>
    <tbody>
    <?php foreach ($history as $r): ?>
      <tr><td class="nw num"><?= h(str_replace(['T', 'Z'], [' ', ''], $r['at'])) ?></td><td><?= h($r['username']) ?></td><td><?= h(historyText($r)) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<form method="post" class="card form-card stack">
  <h3>Platformu sil</h3>
  <?= csrfField() ?>
  <p class="help muted">Yanlış eklenen platform içindir. Modelleri ve oyun listesi de silinir; platform Wholex'te duruyorsa
    Platformlar sayfasında yeniden "yeni platform" olarak görünür. Faturalamak istemediğiniz bir platform için silmek yerine
    durumunu Faturalanmaz yapın.</p>
  <button type="submit" name="action" value="delete_platform" class="btn danger"
    data-confirm="<?= h($p['name']) ?> modelleri ve oyun listesiyle birlikte silinsin mi?">Platformu sil</button>
</form>
<?php layoutEnd(['assets/confirm.js']);
