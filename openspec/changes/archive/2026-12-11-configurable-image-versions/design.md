# Design

## Context

Las versiones actuales viven en dos niveles: bases de build y herramientas en
las Dockerfiles (vía ARG con default) y tags/imagenes derivadas en los YAML de
compose. El `.env` ya es la fuente de verdad del despliegue (puertos, URLs,
`TAAP_*_IMAGE` para las imágenes construidas), pero no declara ninguna
versión. Ver proposal.md — Why.

## Goals / Non-Goals

Goals:
- Una única sección agrupada en `deploy/.env` y `deploy/env.example` que
  declara todas las versiones de imágenes de contenedores de la pila.
- Compose y los builds los consumen sin tocar el repositorio (solo `.env`).
- `docker build` directo (CI, dev) conserva el comportamiento actual
  (defaults = mismos valores).

Non-goals:
- No se tocan comportamiento en runtime (config/taap.php, adapters).
- No se cambia `TAAP_VERSION` ni los tags de las imágenes construidas
  (`TAAP_*_IMAGE`, ya configurables).
- No se toca CI de GitHub.

## Decisions

### 1. Nombre y valor de las variables

Todas con prefijo `TAAP_`, mismo nombre que el ARG del Dockerfile / que la
interpolación del compose. Así no hay tabla de mapeos entre el `.env` y los
build-args:

| Variable | Tipo | Valor por defecto | Consumo |
|---|---|---|---|
| `TAAP_POSTGRES_VERSION` | versión de major | `16` | `pgvector/pgvector:pg<N>` |
| `TAAP_TRAEFIK_VERSION` | tag | `3` | `traefik:<N>` |
| `TAAP_ALPINE_VERSION` | tag de base | `3.20` | `FROM alpine:<N>` (egress) |
| `TAAP_COMPOSER_VERSION` | tag | `2` | `FROM composer:<N>` (vendor) |
| `TAAP_NODE_VERSION` | tag de major | `24` | `FROM node:<N>` (frontend) y `node:<N>-bookworm` (agentes) |
| `TAAP_PHP_VERSION` | tag | `8.4` | `FROM php:<N>` (runtime) |
| `TAAP_PI_VERSION` | tag de npm | `1.6.0` | `pi-coding-agent@<N>` |
| `TAAP_HERMES_BASE_IMAGE` | imagen base completa | `nousresearch/hermes-agent:stable` | `FROM <imagen>` (hermes) |
| `TAAP_CLAUDE_CODE_VERSION` | tag de npm | `2.1.329` | `@anthropic-ai/claude-code@<N>` |
| `TAAP_AGENT_SDK_VERSION` | tag de npm | `0.3.329` | `@anthropic-ai/claude-agent-sdk@<N>` |
| `TAAP_CODEX_VERSION` | tag de release | `0.171.0` | asset de codex app-server |
| `TAAP_OPENCODE_VERSION` | tag de npm | `1.19.6` | `opencode-ai@<N>` |

Decisiones específicas:
- **`TAAP_POSTGRES_VERSION` es una versión genérica de major** («`16`», no el
  tag de pgvector). El tag `pg16` se deriva en el compose
  (`pgvector/pgvector:pg${TAAP_POSTGRES_VERSION:-16}`). Así el nombre dice
  «versión de PostgreSQL», no «versión de pgvector»: si el despliegue cambia
  de la imagen pgvector a una `postgres` plana, la variable sigue siendo la
  correcta. Alternativa descartada: `TAAP_POSTGRES_VERSION=pg16` (menos
  genérica, y el valor `pg16` depende del esquema de tags de pgvector).
- **`TAAP_HERMES_BASE_IMAGE`** es la imagen base completa (`<ref>:<tag>`), no
  una versión de npm: Hermes no se distribuye como npm-package; la imagen de
  origen es `nousresearch/hermes-agent:stable`. Nombre distinto de
  `TAAP_HERMES_IMAGE`, que ya designa la imagen *construida* (`taap/hermes:local`)
  y la lee el registro de runtimes.
- **`TAAP_NODE_VERSION` única para todos**: los cuatro agentes y el stage
  `frontend` del orquestador usan la misma major de Node; un único ARG
  evita 5 variables casi idénticas. Alternativa descartada: un `TAAP_*_NODE_VERSION` por agente (complejidad sin beneficio medible).
- El ARG del Dockerfile lleva el mismo nombre que la variable `.env`, y el
  default en el ARG es **idéntico** al valor de `env.example`.

### 2. Traducción .env → build

- **Compose**: `image:` y `build.args:` interpolan de `.env` automáticamente
  (el `.env` vive junto a los YAML de compose en `deploy/`).
  - `compose.yaml`: `image: pgvector/pgvector:pg${TAAP_POSTGRES_VERSION:-16}`
    para postgres; `build.args` para orquestador (`TAAP_COMPOSER_VERSION`,
    `TAAP_NODE_VERSION`, `TAAP_PHP_VERSION`) y para egress
    (`TAAP_ALPINE_VERSION`).
  - `compose.traefik.yaml`: `image: traefik:${TAAP_TRAEFIK_VERSION:-3}`.
- **Agentes** (el Makefile, que no usa compose): `make images` fuente
  `deploy/.env` (patrón ya usado por `clean`) y pasa
  `--build-arg TAAP_*` a cada `docker build`, además de taggear con la
  variable `TAAP_*_IMAGE` del `.env`.

### 3. Defaults y CI

Los defaults de los Dockerfiles y de `build.args`/`image:` en compose son los
valores actuales. Por tanto `docker build` sin `.env` (p. ej. CI) sigue
construyendo las mismas imágenes; el cambio solo se nota cuando el `.env` lo
pide.

## Risks / Trade-offs

- [`${TAAP_HERMES_BASE_IMAGE}` con `:`/`/` en compose] → YAML plain scalar con
  `:`/`/` es válido; el compose interpola tal cual; el unificador en YAML se
  cubre con comillas en `env.example`.
- [El Makefile usa `sh`, no `bash`] → el patrón de source (`set -a; . file`)
  ya lo usa `clean`; se mantiene idéntico.
- [Divergencia `.env` vs `env.example`] → check en tasks: comparar la sección
  agrupada de ambos (test de consistencia o diff manual).
- [La CI construye sin args] → aceptado; defaults idénticos.
- [Compose `build.args` interpola `${VAR:-default}`] → los YAML de compose
  deben respetarlo en todos los sitios; un typo silencioso se detecta con
  `docker compose config --quiet` (ya en CI) y al reconstruir.

## Migration Plan

1. Actualizar `env.example` con la nueva sección agrupada (defaults = valores
   actuales).
2. Actualizar `deploy/.env` local (no commitear) con la misma sección
   (o copiar de `env.example` y ajustar).
3. Reconstruir imágenes de agente/egress/orquestador y recrear los servicios
   (`make build`, `make images`, `make up`); las sesiones de agentes se
   reanudan sola vía el puente.
4. Documentar en `docs/deployment.md`.

Rollback: revertir `env.example`/`.env` y volver a los valores originales.

## Open Questions

(ninguna — las decisiones anteriores cerraron toda incertidumbre de diseño)
