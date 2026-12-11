# Tasks

## 1. Plantilla de despliegue (env.example + .env)

- [x] 1.1 En `deploy/env.example`, añadir la sección agrupada "Versiones de imágenes de contenedores" con las doce variables y sus valores por defecto (`TAAP_POSTGRES_VERSION=16`, `TAAP_TRAEFIK_VERSION=3`, `TAAP_ALPINE_VERSION=3.20`, `TAAP_COMPOSER_VERSION=2`, `TAAP_NODE_VERSION=24`, `TAAP_PHP_VERSION=8.4`, `TAAP_PI_VERSION=1.6.0`, `TAAP_HERMES_BASE_IMAGE=nousresearch/hermes-agent:stable`, `TAAP_CLAUDE_CODE_VERSION=2.1.329`, `TAAP_AGENT_SDK_VERSION=0.3.329`, `TAAP_CODEX_VERSION=0.171.0`, `TAAP_OPENCODE_VERSION=1.19.6`), documentando cada una con un comentario. Verificación: el bloque aparece en la plantilla y `deploy/.env` (si existe) contiene las mismas variables.
- [x] 1.2 Comprobar que `deploy/.env` (no commitear) contiene la sección; si falta, copiarla desde `env.example` y anotar los valores ajustados. Verificación: `grep '^TAAP_' deploy/.env | sort` muestra las doce variables.

## 2. Compose y Dockerfiles

- [x] 2.1 En `deploy/compose.yaml`: imagen de postgres pasa a `pgvector/pgvector:pg${TAAP_POSTGRES_VERSION:-16}` y añadir `build.args` para orquestador (`TAAP_COMPOSER_VERSION`, `TAAP_NODE_VERSION`, `TAAP_PHP_VERSION`) y egress (`TAAP_ALPINE_VERSION`). Verificación: `docker compose -f deploy/compose.yaml -f deploy/compose.traefik.yaml config --quiet` pasa y `config` muestra las imágenes/build-args resueltos.
- [x] 2.2 En `deploy/compose.traefik.yaml`: imagen de traefik pasa a `traefik:${TAAP_TRAEFIK_VERSION:-3}`. Verificación: `docker compose config` muestra la imagen resuelta con el valor del `.env`.
- [x] 2.3 En `deploy/Dockerfile`: ARG `TAAP_COMPOSER_VERSION=2`, `TAAP_NODE_VERSION=24`, `TAAP_PHP_VERSION=8.4`; las tres `FROM` usan esas variables. En `deploy/Dockerfile.egress`: ARG `TAAP_ALPINE_VERSION=3.20` y `FROM alpine:${TAAP_ALPINE_VERSION}`. Verificación: `docker build --no-cache -f deploy/Dockerfile .` (o `-f deploy/Dockerfile.egress .`) produce la imagen con los valores por defecto.
- [x] 2.4 En `agents/pi|claude|codex|opencode/Dockerfile`: ARG `TAAP_NODE_VERSION=24` + ARG de herramienta (`TAAP_PI_VERSION`, `TAAP_CLAUDE_CODE_VERSION`/`TAAP_AGENT_SDK_VERSION`, `TAAP_CODEX_VERSION`, `TAAP_OPENCODE_VERSION`); `FROM node:${TAAP_NODE_VERSION}-bookworm`. En `agents/hermes/Dockerfile`: ARG `TAAP_HERMES_BASE_IMAGE=nousresearch/hermes-agent:stable` y `FROM ${TAAP_HERMES_BASE_IMAGE}`. Verificación: `docker build --no-cache agents/<runtime>` por runtime sin `--build-arg` produce las imágenes con los defaults actuales.

## 3. Makefile y documentación

- [x] 3.1 En `Makefile` (objetivo `images`): source `deploy/.env` (patrón `set -a; . ./deploy/.env; set +a`, como `clean`) y pasar `--build-arg TAAP_*` a cada `docker build`; el tag de cada imagen construida se toma de la variable `TAAP_*_IMAGE` del `.env` (defaults actuales `taap/*:local`). Verificación: `make images` sin `.env` construye los mismos tags; con un `TAAP_*_IMAGE=<tag>` en el `.env`, la imagen queda etiquetada con ese tag.
- [x] 3.2 Actualizar `docs/deployment.md` con la sección agrupada de versiones (qué prefijo, valores por defecto y cómo actualizarlas). Verificación: la doc se lee y coincide con `env.example`.

## 4. Verificación final

- [x] 4.1 `docker compose -f deploy/compose.yaml -f deploy/compose.traefik.yaml config --quiet` y `make up` tras rebuild; los contenedores arrancan healthy. Verificación: `docker compose ... ps`.
- [x] 4.2 Cambiar una variable de versión (p. ej. `TAAP_NODE_VERSION=25`) en `.env`, reconstruir y confirmar que `config`/`docker inspect` reflejan el valor; revertir al default. Verificación: `docker inspect taap-postgres` (o el build que corresponda) muestra la imagen actualizada.

## Workflow follow-up

- Archive the change after implementation and review pass.
