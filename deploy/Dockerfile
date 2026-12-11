# --- Versiones de imagen (defaults = los de env.example; build-args del compose) ---
ARG TAAP_COMPOSER_VERSION=2
ARG TAAP_NODE_VERSION=24
ARG TAAP_PHP_VERSION=8.4

# Orquestador TAAP (Laravel 13 + Reverb + bridge).
#
# Fases:
#   vendor   - dependencias PHP (composer)
#   frontend - build de assets (Vite: CSS/JS de la UI)
#   runtime  - php-cli + docker CLI + extensiones
#
# El contenedor es dual-homed (taap-egress + taap-internal, ver compose):
# los agentes lo alcanzan como taap-orchestrator:8000 (Model Proxy/MCP/bridge).

# --- Dependencias PHP (sin el codigo, para cache de capas) ---
FROM composer:${TAAP_COMPOSER_VERSION} AS vendor
WORKDIR /app
COPY orchestrator/composer.json orchestrator/composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --ignore-platform-reqs --prefer-dist --no-progress
COPY orchestrator ./
RUN composer dump-autoload --optimize

# --- Frontend (build de Vite: UI web) ---
# node:24 (glibc): las dependencias nativas (rollup/oxdide) son variantes -gnu.
FROM node:${TAAP_NODE_VERSION} AS frontend
WORKDIR /app
COPY orchestrator/package.json orchestrator/package-lock.json* ./
RUN npm install --no-audit --no-fund
COPY orchestrator/vite.config.js ./
COPY orchestrator/artisan artisan
COPY orchestrator/bootstrap ./bootstrap
COPY orchestrator/public ./public
COPY orchestrator/resources ./resources
COPY orchestrator/routes ./routes
COPY orchestrator/config ./config
RUN npm run build

# --- Runtime ---
# php:8.4 (no -cli): incluye phpize para las extensiones desde fuente.
FROM php:${TAAP_PHP_VERSION}
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends git unzip zip libzip-dev libxml2-utils ca-certificates curl gnupg libpq-dev; \
    # CLI de Docker (el DockerClient habla por CLI: contenedores, redes, logs)
    curl -fsSL https://download.docker.com/linux/debian/gpg | gpg --dearmor -o /usr/share/keyrings/docker.gpg; \
    echo "deb [arch=amd64 signed-by=/usr/share/keyrings/docker.gpg] https://download.docker.com/linux/debian bookworm stable" > /etc/apt/sources.list.d/docker.list; \
    apt-get update; \
    apt-get install -y --no-install-recommends docker-cli python3 python3-pip python3-venv; \
    rm -rf /var/lib/apt/lists/*
# MarkItDown (pipeline de ingesta de bases de conocimiento, design D3):
# conversion de formatos documentales a Markdown via CLI `markitdown`.
RUN pip3 install --break-system-packages "markitdown[all]"

# Solo las extensiones que no trae la imagen base (posix/openssl/curl/
# mbstring/fileinfo ya van compiladas; reinstalarlas rompe los sources).
# zip: empaquetado de carpetas en el explorador (shared-filesystem 3.3).
RUN docker-php-ext-install pdo_pgsql pcntl opcache zip

COPY --from=vendor /app /app
COPY --from=frontend /app/public/build /app/public/build
COPY deploy/entrypoint.sh /usr/local/bin/taap-entrypoint
COPY deploy/entrypoint-queue.sh /usr/local/bin/taap-entrypoint-queue
RUN chmod +x /usr/local/bin/taap-entrypoint /usr/local/bin/taap-entrypoint-queue && \
    mkdir -p /app/storage/framework/{cache,sessions,views} /app/bootstrap/cache /data/agents /data/fs /data/kb && \
    chown -R www-data:www-data /app/storage /app/bootstrap/cache /data/agents /data/fs /data/kb && \
    cp /app/.env.example /app/.env && rm /app/.env.example

ENV PHP_CLI_SERVER_WORKERS=8 \
    TAAP_AGENT_DATA_BASE=/data/agents \
    TAAP_RPC_BASE=/tmp/taap-rpc

WORKDIR /app
EXPOSE 8000 8080
# Sin USER: el entrypoint baja a www-data con setpriv tras soltar el socket.
CMD ["/usr/local/bin/taap-entrypoint"]
