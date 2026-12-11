# Spec Delta

## Purpose

Permite fijar y actualizar todas las versiones de las imágenes de contenedores
de la pila (Postgres, Traefik, egress, orquestador y agentes) desde la
configuración de despliegue, sin editar el repositorio.

## ADDED Requirements

### Requirement: Sección única de versiones de imágenes
La configuración de despliegue (`deploy/.env`) SHALL declarar todas las
versiones de imágenes de contenedores en una única sección agrupada, como
variables con prefijo `TAAP_`: `TAAP_POSTGRES_VERSION`,
`TAAP_TRAEFIK_VERSION`, `TAAP_ALPINE_VERSION`, `TAAP_COMPOSER_VERSION`,
`TAAP_NODE_VERSION`, `TAAP_PHP_VERSION`, `TAAP_PI_VERSION`,
`TAAP_HERMES_BASE_IMAGE`, `TAAP_CLAUDE_CODE_VERSION`,
`TAAP_AGENT_SDK_VERSION`, `TAAP_CODEX_VERSION` y `TAAP_OPENCODE_VERSION`.

#### Scenario: El .env declara la sección agrupada
- **WHEN** se inspecciona `deploy/.env`
- **THEN** declara las doce variables anteriores con valores coherentes con la pila

### Requirement: Plantilla de variables con valores por defecto
`deploy/env.example` SHALL incluir la sección agrupada de versión de imágenes
con los valores por defecto de la pila (los mismos que los defaults de los
Dockerfiles) y SHALL documentar cada variable con un comentario.

#### Scenario: La plantilla documenta la sección agrupada
- **WHEN** se inspecciona `deploy/env.example`
- **THEN** la sección existe y declara las doce variables anteriores con sus valores por defecto y un comentario cada una

### Requirement: Consumo de las versiones por compose y Dockerfiles
El compose de despliegue y los Dockerfiles SHALL consumir las variables de
versión sin requerir cambios en el repositorio: la imagen de Postgres SHALL
derivar de `TAAP_POSTGRES_VERSION`, la de Traefik de `TAAP_TRAEFIK_VERSION`, y
las imágenes construidas SHALL consumir `TAAP_COMPOSER_VERSION`,
`TAAP_NODE_VERSION`, `TAAP_PHP_VERSION`, `TAAP_ALPINE_VERSION` y las variables
de herramienta correspondientes.

#### Scenario: El compose y los build-args usan las variables del .env
- **WHEN** se ejecuta `docker compose build`
- **THEN** postgres, orquestador y egress usan las versiones declaradas en el `.env` (o sus defaults si la variable falta)

#### Scenario: Build sin build-args conserva los valores actuales
- **WHEN** se construye cualquier imagen sin pasar build-args (p. ej. en CI)
- **THEN** los ARGs de los Dockerfiles entran con defaults iguales a los valores documentados en `env.example`

### Requirement: Consumo de las versiones por el Makefile
El objetivo `images` del Makefile SHALL leer `deploy/.env` y construir las
imágenes de agentes con `--build-arg` que transmitan las variables de versión,
taggeándolas con las variables `TAAP_*_IMAGE` del `.env`.

#### Scenario: El build de agentes consume las variables del .env
- **WHEN** se ejecuta `make images`
- **THEN** las imágenes de agentes se construyen con los `--build-arg`
  correspondientes y con los tags declarados en las variables `TAAP_*_IMAGE` del `.env`

### Requirement: Documentación de la sección
`docs/deployment.md` SHALL documentar la sección agrupada de versiones de
imágenes, su significado y las variables que declara.

#### Scenario: La documentación describe la sección única
- **WHEN** se inspecciona `docs/deployment.md`
- **THEN** existe una entrada sobre las versiones de imágenes configurables en la sección agrupada de `deploy/.env`

## REMOVED Requirements

(ninguna)
