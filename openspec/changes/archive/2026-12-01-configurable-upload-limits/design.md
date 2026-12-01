# Design

## Context

Ver proposal.md - Why. Estado actual: la imagen `php:8.4` no define `upload_max_filesize`/`post_max_size` (defectos 2M/8M, `deploy/Dockerfile`), no existe `config/livewire.php` (defecto Livewire 12 MB en la subida temporal) y la app impone `TAAP_FS_UPLOAD_MAX_SIZE` con default 100 MiB (`config/taap.php:217`, 413 en `FilesystemService::upload()`). El servidor HTTP es `php -S` multiworker (`PHP_CLI_SERVER_WORKERS=8`, `deploy/entrypoint.sh`), que lee `conf.d` al arrancar. Delante hay Traefik, que no limita el body por defecto.

## Goals / Non-Goals

**Goals:**
- Una sola variable de despliegue gobierna el límite efectivo en las tres capas (PHP, Livewire, app).
- Default coherente de 1 GiB; cambiar el límite solo requiere editar `.env` y recrear el contenedor.

**Non-Goals:**
- Subidas chunking/resumables (tus, multipart S3-style): no necesarias para 1 GiB en LAN.
- Límites por usuario o por rol: el límite es global del despliegue.
- Cambiar el mecanismo de subida (Livewire temp + streaming del servicio se mantienen).

## Decisions

### D1: `TAAP_FS_UPLOAD_MAX_SIZE` (bytes) como fuente única de verdad

Ya existe y la app la consume. Se reutiliza para gobernar también PHP y Livewire, en lugar de introducir variables paralelas (`PHP_UPLOAD_MAX_FILESIZE`, …) que puedan divergir y recrear el problema actual (tres topes incoherentes). Alternativa considerada: variables independientes por capa — rechazada porque el fallo de hoy es precisamente la incoherencia entre capas.

### D2: El entrypoint genera el ini de PHP en el arranque

`deploy/entrypoint.sh` (y `entrypoint-queue.sh` si aplica) escribe `/usr/local/etc/php/conf.d/taap-uploads.ini` antes de lanzar procesos, convirtiendo bytes a shorthand de PHP:

- `upload_max_filesize` = `TAAP_FS_UPLOAD_MAX_SIZE`
- `post_max_size` = mismo valor (debe ser ≥ upload; el cuerpo es un solo fichero)
- `max_input_time` = 600 fijo (conexiones lentas; el parseo del POST sí cuenta contra este límite)

Alternativa considerada: fijar el ini en el Dockerfile (`RUN echo …`) — rechazada porque exigiría reconstruir la imagen para cambiar el límite. El entrypoint corre como root antes de bajar a `www-data`, así que puede escribir en `conf.d`. Coste: el cambio de límite requiere recrear el contenedor, no solo `config:clear` — aceptable y documentado.

### D3: Publicar `config/livewire.php` con la regla derivada de la misma config

`temporary_file_upload.rules` pasa a `['required', 'file', 'max:'.K]`, donde `K = TAAP_FS_UPLOAD_MAX_SIZE / 1024` (la regla `max` trabaja en KB). El resto de la config publicada queda en valores por defecto de Livewire. Alternativa: regla a nivel de propiedad en el componente — rechazada porque la petición de subida temporal se valida con las reglas globales antes de llegar al componente.

### D4: Default de la app sube a 1 GiB

`config/taap.php`: `upload_max_size` por defecto `1024 * 1024 * 1024`. `deploy/env.example` y `orchestrator/.env.example` documentan la variable y su default. Sin cambios en `compose.yaml` (ya propaga el env del despliegue).

## Risks / Trade-offs

- [Disco transitorio ~2x: temporal de Livewire en `storage/app/livewire-tmp` + destino en `/data/fs`] → Documentar en `env.example` que el contenedor necesita ~2x el límite de espacio libre; el cleanup periódico de Livewire ya existe.
- [`post_max_size` por debajo de `upload_max_filesize` descartaría el POST silenciosamente] → D2 los deriva del mismo valor, imposible que diverjan.
- [El ini solo se escribe al arrancar: un `.env` editado sin recreate no tiene efecto en PHP] → Documentado en `env.example`; la app y Livewire sí releen con deploy normal.
- [Subidas de 1 GiB ocupan un worker de `php -S` durante minutos] → `PHP_CLI_SERVER_WORKERS=8` ya absorbe concurrencia; riesgo aceptado (Non-Goal: chunking).

## Migration Plan

1. Desplegar la nueva imagen: sin cambios en `.env`, el límite efectivo sube de 2 MB a 1 GiB.
2. Quien quiera otro valor fija `TAAP_FS_UPLOAD_MAX_SIZE` (bytes) en el `.env` del despliegue y recrea el contenedor.
3. Rollback: revertir imagen; ningún dato migrado ni irreversible.
