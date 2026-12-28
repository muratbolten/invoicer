# Invoicer

Platformlara (Wholex `organizations`) aylık fatura hazırlar. Resmi fatura muhasebe programında elle kesilir;
invoicer tek satırlık tutarı ve müşteriye gidecek eki (Excel/PDF) üretir. İhtiyaç ve kararlar: proje dosyası
`invoicer/ihtiyac.md`. Önce Global, sonra State'e aynı kodla ayrı `.env` ile kurulur.

Bu sürüm (1. adım): iskelet, giriş, Wholex bağlantısı ve **Platformlar** ekranı.

- **Platformlar** (`platforms.php`): invoicer'daki platformlar ve Wholex'te olup henüz eklenmemiş platformlar
  (`organizations.business_id IN INVOICER_BUSINESS_IDS`, silinmişler hariç). Yeni platform ya **Faturalanır**
  (fatura para birimi + ilk fatura modeli, bu model varsayılan olur) ya da **Faturalanmaz** (ör. test) olarak eklenir.
- **Platform** (`platform.php?id=`): durum, para birimi, varsayılan model, not; fatura modelleri (nickname, tip
  GGR/Turnover, oran %) ekle/düzenle/sil (varsayılan silinemez); değişiklik geçmişi.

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
