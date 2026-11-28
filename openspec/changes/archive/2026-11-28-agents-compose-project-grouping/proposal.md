# Proposal

## Why

Los contenedores de agentes se crean con `docker run` plano desde el orquestador (`AgentManager::specFor()`), sin etiquetas compose, así que en Docker Desktop aparecen sueltos, fuera de la clave `taap` en la que viven los contenedores del orquestador, la BD, etc. Arrancando, parando o borrando la flota de agentes exige hacerlo contenedor a contenedor en el interfaz gráfico (o a mano), lo que no encaja con la operación diaria. El objetivo es agrupar todos los contenedores de agentes bajo su propia carpeta (`taap-agents`) y operarlos —y borrarlos— con una sola acción.

## What Changes

- Los contenedores de agentes se crean con las etiquetas compose `com.docker.compose.project=taap-agents` y `com.docker.compose.service=agent` (añadidas a las `taap.*` existentes en `specFor()`; no se cambia ninguna otra parte del orquestador).
- Nuevos targets de `make`: `agents-start`, `agents-stop` y `agents-delete`, que operan sobre todos los contenedores cuyo etiquete es `com.docker.compose.project=taap-agents` (una acción única, sin selección individual).
- `make down` borra los contenedores de agentes (mismos filtros) además de la pila; los volúmenes y las rutas de datos del host se conservan.
- `make clean` pide confirmación, borra los contenedores de agentes, ejecuta `docker compose down -v` y elimina las rutas de datos del host (`TAAP_SQUID_DIR`, `TAAP_AGENT_DATA_DIR`, `TAAP_FS_ROOT`, leídas de `deploy/.env`). `make clean` deja todo eliminado sin dejar datos.
- La documentación (`README.md`, `docs/deployment.md`) registra los nuevos targets y la semántica de `down`/`clean`.

**Sin cambios de comportamiento del ciclo de vida de la app:** las operaciones docker-level no tocan la base de datos ni los eventos del agente; el reconciler del bridge (cada ~60 s y al arrancar) re-arranca los agentes que deberían estar vivos (`auto_restart=true`), así que `agents-stop`/`agents-delete` son transitorios. La creación de agentes existentes no cambia: los agentes que ya existen no ganan la etiqueta hasta recrearse (la eliminación manual queda documentada).

## Capabilities

### New Capabilities
- `agent-container-operations`: agrupación de contenedores de agentes en la carpeta compose `taap-agents` de Docker Desktop y operación docker-level de la flota de agentes (start/stop/delete, integración con `make down` y `make clean`, con retención de datos y confirmación en `clean`).

### Modified Capabilities
- Ninguna: no cambian los requisitos de capabilities existentes (el ciclo de vida app-level de agentes y las operaciones de la pila mantienen su comportamiento actual).

## Impact

- Código: `orchestrator/app/Agents/AgentManager.php` (`specFor()` — etiquetas nuevas).
- Operación: `Makefile` (nuevos targets `agents-start`/`agents-stop`/`agents-delete`; `down` y `clean` actualizados).
- Datos: `make down` conserva `taap_pgdata` y los binds de datos; `make clean` elimina la BD, los datos de agentes, el FS compartido y el fragmento ACL de squid (se eliminan SOLO en `clean`, con confirmación).
- Documentación: `README.md` y `docs/deployment.md` (nuevos targets, semántica de `down`/`clean`, eliminación manual de agentes preexistentes).
