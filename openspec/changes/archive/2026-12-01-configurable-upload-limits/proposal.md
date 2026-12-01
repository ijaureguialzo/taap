# Proposal

## Why

Hoy no se pueden subir ficheros de más de 2 MB: la imagen PHP no define `upload_max_filesize` ni `post_max_size` (valores de fábrica 2M/8M), la subida temporal de Livewire aplica su límite por defecto de 12 MB y la aplicación impone un tope propio de 100 MiB fijado en código. El límite efectivo debería ser una decisión de despliegue, no una constante enterrada en tres capas distintas.

## What Changes

- Límite de tamaño de subida configurable por despliegue vía `.env`, con un único valor fuente (objetivo por defecto: 1 GB) que se propaga de forma coherente a todas las capas:
  - PHP (`upload_max_filesize`, `post_max_size`, `max_input_time`), generado en el arranque del contenedor desde variables de entorno.
  - Subida temporal de Livewire (regla `temporary_file_upload`), publicando su configuración.
  - Tope de aplicación `TAAP_FS_UPLOAD_MAX_SIZE` (respuesta 413 al superarlo), cuyo valor por defecto pasa de 100 MiB a 1 GiB.
- Documentación de las nuevas variables en `deploy/env.example` y `.env.example`.
- Sin cambios de contrato de API: la respuesta 413 al superar el tope se mantiene.

## Capabilities

### New Capabilities

(ninguna)

### Modified Capabilities

- `shared-filesystem`: nuevo requisito de límite de tamaño de subida configurable por despliegue y aplicado de forma coherente en explorador web y API.

## Impact

- **Código**: `deploy/Dockerfile` y/o `deploy/entrypoint.sh` (ini de PHP desde env), `orchestrator/config/livewire.php` (nuevo, publicado), `orchestrator/config/taap.php` (default de `upload_max_size`), `orchestrator/app/Livewire/Files/Index.php` y `orchestrator/app/Services/FilesystemService.php` (solo si la validación no lee ya la config).
- **Configuración**: `deploy/env.example`, `orchestrator/.env.example`, `deploy/compose.yaml` (paso de variables).
- **Tests**: ajustar los tests de subida que dependen del tope de 100 MiB y cubrir la coherencia del límite configurado.
- **Operación**: quien despliegue podrá fijar el tope con una sola variable; valores grandes implican ~2x de disco transitorio (temporal de Livewire + destino) en el contenedor del orquestador.
