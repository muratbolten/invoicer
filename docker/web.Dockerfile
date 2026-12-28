# Invoicer'ın nginx'i. Ayar şablonu image'a gömülü; INVOICER_PROXY_IP (Caddy'nin adresi) başlarken yerine yazılır
# (nginx imajının /etc/nginx/templates mekanizması). Değişince "up -d --build" container'ı yeniler.
FROM nginxinc/nginx-unprivileged:1.30.6-alpine
COPY --chmod=644 docker/nginx.conf.template /etc/nginx/templates/default.conf.template
COPY --chmod=755 assets/ /app/assets/
