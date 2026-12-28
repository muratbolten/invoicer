# Invoicer'ın nginx'i. Ayar şablonu image'a gömülü; INVOICER_PROXY_IP (Caddy'nin adresi) başlarken yerine yazılır
# (nginx imajının /etc/nginx/templates mekanizması). Değişince "up -d --build" container'ı yeniler.
FROM nginxinc/nginx-unprivileged:1.30.6-alpine
# Şablon klasörü önceden 755 açılır: COPY --chmod klasörü de 644 yaparsa nginx kullanıcısı içine bakamaz
# ("find: ... Permission denied") ve nginx varsayılan ayarla açılır.
USER root
RUN install -d -m 755 /etc/nginx/templates
USER 101
COPY --chmod=644 docker/nginx.conf.template /etc/nginx/templates/default.conf.template
COPY --chmod=755 assets/ /app/assets/
