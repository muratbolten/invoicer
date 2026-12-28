# Invoicer

Platformlara (Wholex `organizations`) aylık fatura hazırlar. Resmi fatura muhasebe programında elle kesilir;
invoicer tek satırlık tutarı ve müşteriye gidecek eki (Excel/PDF) üretir. İhtiyaç ve kararlar: proje dosyası
`invoicer/ihtiyac.md`. Önce Global, sonra State'e aynı kodla ayrı `.env` ile kurulur.

Ekranlar: Fatura kes, Faturalar, Platformlar, Oyunlar, Kurlar.

- **Fatura kes** (`invoice.php?org=&month=`): kontroller (onay bekleyen yeni oyun ve kuru bulunamayan para birimi
  faturayı durdurur; açık bahis uyarı verir), önizleme ve "Faturayı kes". Satır = operatör + oyun + para birimi;
  komisyon = (GGR ya da ciro) × oyunun modelindeki oran; tutar = komisyon / kur, negatifse 0 (satır bazında). Model ara
  toplamları ve toplam (2 hane). Kesimde hesap yeniden yapılır ve satırlar, model/oran, kurlar (kaynaklarıyla) donar.
- **Faturalar** (`invoices.php`, `?id=`): kesilen faturalar; muhasebe fatura no; Excel (Özet + Detay) ve PDF
  (`export.php?id=&fmt=xlsx|pdf`, PhpSpreadsheet/Dompdf); iptal (nedenle, kayıtta kalır). Platform + ay için tek geçerli fatura.
- **Platformlar** (`platforms.php`): invoicer'daki platformlar ve Wholex'te olup henüz eklenmemiş platformlar
  (`organizations.business_id IN INVOICER_BUSINESS_IDS`, silinmişler hariç). Yeni platform ya **Faturalanır**
  (fatura para birimi + ilk fatura modeli, bu model varsayılan olur) ya da **Faturalanmaz** (ör. test) olarak eklenir.
- **Platform** (`platform.php?id=`): durum, para birimi, varsayılan model, not; fatura modelleri (nickname, tip
  GGR/Turnover, oran %) ekle/düzenle/sil (varsayılan ve oyunlara bağlı model silinemez); değişiklik geçmişi.
- **Oyunlar** (`games.php?org=&month=`): platform + ay seçilir. Bahis tabloları `online_game_system` içinde adı
  `_bets` ile biten ve gereken kolonları (`user_id, game_variant_id, game_skin_id, currency_code, bet_amount,
  winning_amount, result, created_at`) taşıyan tablolardır; diğerleri "Dahil edilmeyen tablolar"da listelenir.
  O ay bahsi olup listede olmayan oyunlar platformun varsayılan modeliyle onaya gelir; bilinen oyunların modeli
  değiştirilebilir. Bahis `created_at` ayına sayılır, `FUN` hariç, yalnız `won`/`lost`; o ayın diğer sonuçları
  (pending, cancelled, push, boş) ayrı tabloda gösterilir. Oyun = `game_variant_skins.unique_game_id`.
- **Kurlar** (`rates.php?month=`): ayın ortalama kuru (1 fatura para birimi = kur × para birimi). Kaynak
  Frankfurter v2 (`/v2/rates?group=month`, `INVOICER_FX_URL`); orada olmayanlar currency-api'den (github.com/fawazahmed0/exchange-api, jsDelivr ya da pages.dev günlük dosyaları, ayın günlerinin ortalaması, `INVOICER_FX_BACKUP_URL`); ikisinde de yoksa elle girilir. Kurlar ay başına
  saklanır ve fatura bunları kullanır; kuru olmayan para birimi faturayı durdurur (1 varsayılmaz).

## Veri

| | |
|---|---|
| Wholex | Yalnızca okuma. `INVOICER_DB_HOST` virgüllü birden çok sunucu olabilir; `target_session_attrs=standby` ile yalnızca replica'ya bağlanılır, sunucu başına 3 sn bağlantı zaman aşımı. Her oturum `default_transaction_read_only = on` ve `statement_timeout` (`INVOICER_QUERY_TIMEOUT`, 300 sn) ile açılır. Replica değil primary çıkarsa sorgu çalışmaz (acil durumda `INVOICER_DB_ALLOW_PRIMARY=1`). Başlıkta DB ışığı: bağlanılan sunucunun sırası, primary ise kırmızı. |
| Invoicer DB | SQLite, `${DATA_DIR}/invoicer.sqlite` (container'da `/data`). Şema `store.php`'de, sürüm `PRAGMA user_version`. Her değişiklik `change_log`'a yazılır. Oturumlar `${DATA_DIR}/sessions`. |

## Docker kurulumu

GitHub'da `main`'e push → `.github/workflows/deploy.yml` kodu rsync ile `ci-deploy@HOST:invoicer/`
(`/home/projects/application/invoicer`) altına gönderir ve `deploy invoicer` (= `docker compose -f
docker-compose.prod.yml up -d --build`) çalıştırır. Environment `pglobal` (TAILSCALE_AUTHKEY, PROD_HOST, PROD_USER,
PROD_SSH_KEY, PROD_KNOWN_HOSTS).

İlk kurulumda sunucuda:

1. `sudo install -d -o 1000 -g 1000 -m 700 /home/projects/data/invoicer`
2. `.env`: `.env.example`'dan, `root:ci-deploy 640`.
3. Deploy sonrası ilk kullanıcı: `docker compose -f docker-compose.prod.yml exec app php tools/user.php add <kullanıcı>`
4. Caddy'de alan adı → `INVOICER_HTTP_PORT` (varsayılan 8084); nginx yalnızca `INVOICER_PROXY_IP`'den kabul eder.

İzleme: `/health` (girişsiz) 200 `healthy invoicer` ya da 503 `FAIL db|store|app`.

## Yerel deneme

PHP 8.3 (pdo_pgsql, pdo_sqlite): `.env.example`'daki değişkenleri ortama verip (`INVOICER_STORE`, `INVOICER_SESSION_DIR`
yerel bir klasöre) `php tools/user.php add <kullanıcı>` ve `php -S 127.0.0.1:8099`.
