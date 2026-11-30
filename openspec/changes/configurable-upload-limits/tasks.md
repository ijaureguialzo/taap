# Tasks

## 1. Límite de aplicación y configuración

- [ ] 1.1 Subir el default de `upload_max_size` a 1 GiB en `orchestrator/config/taap.php` y verificar con `php artisan tinker --execute='echo config("taap.fs.upload_max_size");'` que devuelve 1073741824
- [ ] 1.2 Documentar `TAAP_FS_UPLOAD_MAX_SIZE` (bytes, default 1 GiB, requiere recreate del contenedor, ~2x de disco transitorio) en `deploy/env.example` y `orchestrator/.env.example`, verificando que los valores documentados coinciden con los defaults del código

## 2. PHP: ini generado desde env en el arranque

- [ ] 2.1 Añadir a `deploy/entrypoint.sh` la generación de `/usr/local/etc/php/conf.d/taap-uploads.ini` (`upload_max_filesize` y `post_max_size` desde `TAAP_FS_UPLOAD_MAX_SIZE` en bytes→shorthand, `max_input_time=600`) antes de lanzar procesos; verificar en el contenedor que `php -i | grep upload_max_filesize` refleja el valor configurado
- [ ] 2.2 Aplicar la misma generación en `deploy/entrypoint-queue.sh` si ejecuta peticiones de subida o subidas temporales; si no, dejar constancia en comentario de por qué no aplica

## 3. Livewire: regla de subida temporal coherente

- [ ] 3.1 Publicar `orchestrator/config/livewire.php` y fijar `temporary_file_upload.rules` como `['required', 'file', 'max:'.K]` con K derivado de `taap.fs.upload_max_size` (bytes/1024); verificar con tinker que la regla efectiva corresponde al límite configurado

## 4. Tests

- [ ] 4.1 Ajustar los tests que asumen el tope de 100 MiB (`tests/Feature/Files/ActionsTest.php`, incluida la doble asignación de `upload_max_size` 1→5) y verificar que la suite de `Files` pasa
- [ ] 4.2 Añadir test de coherencia: con `TAAP_FS_UPLOAD_MAX_SIZE` fijado en test, la regla Livewire derivada y el 413 del servicio usan el mismo umbral; verificar que falla antes del cambio y pasa después

## 5. Verificación de despliegue

- [ ] 5.1 Reconstruir la imagen y levantar el compose: subir un PDF > 2 MB desde el explorador web y verificar que aparece en `/data/fs` del host
- [ ] 5.2 Subir un fichero que supere el límite configurado (p. ej. con `TAAP_FS_UPLOAD_MAX_SIZE` bajado a 10 MB en `.env` y recreate) por web y por API, verificando el error descriptivo y el 413 sin fichero parcial en destino
