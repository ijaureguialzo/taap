# Proposal

## Why

Las versiones de las imágenes de contenedores que usa la pila —Postgres,
Traefik, la base Alpine del egress, las bases composer/node/PHP del
orquestador, la base Node de los agentes y las versiones de las herramientas
(Pi, Hermes, Claude Code, Codex, OpenCode)— están fijas en los Dockerfiles y
en los YAML de compose. Actualizar cualquiera exige editar el repositorio y
reconstruir; no hay forma de fijarlas o actualizarlas desde la configuración
de despliegue. El `.env` ya es la fuente de verdad del despliegue (puertos,
URLs, imágenes construidas), pero no declara ninguna de esas versiones.

## What Changes

- **Nueva sección agrupada en `deploy/.env` y `deploy/env.example`** —
  `TAAP_POSTGRES_VERSION`, `TAAP_TRAEFIK_VERSION`, `TAAP_ALPINE_VERSION`,
  `TAAP_COMPOSER_VERSION`, `TAAP_NODE_VERSION`, `TAAP_PHP_VERSION`,
  `TAAP_PI_VERSION`, `TAAP_HERMES_BASE_IMAGE`, `TAAP_CLAUDE_CODE_VERSION`,
  `TAAP_AGENT_SDK_VERSION`, `TAAP_CODEX_VERSION` y `TAAP_OPENCODE_VERSION` —
  que gobierna todas las versiones de imágenes de contenedores de la pila.
- **compose.yaml / compose.traefik.yaml**: la imagen de Postgres pasa a
  `${TAAP_POSTGRES_VERSION}` y la de Traefik a `${TAAP_TRAEFIK_VERSION}`;
  `build.args` de orquestador y egress consumen las variables del `.env`.
- **Dockerfiles**: los ARG se renombran con prefijo `TAAP_` y usan el
  default igual al valor documentado en `env.example`, de modo que un
  `docker build` directo (CI incluido) mantiene el comportamiento actual.
- **Makefile `images`**: lee `deploy/.env` (igual que `clean`) y pasa los
  `--build-arg` correspondientes; el tag con el que construye las imágenes
  de agentes saldrá de las variables `TAAP_*_IMAGE` del `.env` (hoy el
  Makefile construye tags fijos que pueden divergir del `.env`).
- **Documentación** (`docs/deployment.md`, `env.example`): la sección
  agrupada queda documentada.

Sin cambios rompibles: los defaults de los Dockerfiles y de las compose
mantienen los valores actuales; la CI no pasa build-args y sigue igual.

## Capabilities

### New Capabilities

- `deployment-image-versions`: las versiones de todas las imágenes de
  contenedores de la pila se declaran en una sección única de la
  configuración de despliegue (`deploy/.env` + plantilla de
  `deploy/env.example`) y son consumidas por la pila y los builds sin
  tocar el repositorio.

### Modified Capabilities

(ninguna — el comportamiento de la app no cambia; solo la pila de
despliegue y el Makefile)

## Impact

- `deploy/.env`, `deploy/env.example`: nueva sección agrupada de versiones.
- `deploy/compose.yaml`: imagen Postgres + build args (orquestador, egress).
- `deploy/compose.traefik.yaml`: imagen Traefik con `${TAAP_TRAEFIK_VERSION}`.
- `deploy/Dockerfile`, `deploy/Dockerfile.egress`: ARG con prefijo `TAAP_`.
- `agents/*/Dockerfile`: ARG con prefijo `TAAP_` (base Node + herramienta).
- `Makefile`: objetivo `images` lee `.env` y pasa build-args + tag de imagen.
- `docs/deployment.md`: documentación de la sección.
