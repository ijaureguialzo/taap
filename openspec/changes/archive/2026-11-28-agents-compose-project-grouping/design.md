# Design

## Context

Estado actual (ver propuesta): los contenedores de agentes nacen con `docker run` desde `AgentManager::specFor()` (etiquetas propias `taap.*`, nada de `com.docker.compose.*`), pero no son servicios de `deploy/compose.yaml`. El Makefile ofrece `up`/`down`/`clean` para la pila; `down` no toca los contenedores de agentes (siguen vivos pero inalcanzables mientras la pila está abajo) y `clean` no borra los datos del host (los binds de datos, el FS compartido y el ACL de squid quedan huérfanos). Las rutas de datos vienen de `deploy/.env` (hoy `data/*` en dev, `/var/lib/taap/*` en producción).

## Goals / Non-Goals

**Goals:**
- Agrupar los contenedores de agentes en la carpeta `taap-agents` de Docker Desktop, separada de `taap`.
- Operar la flota con una sola acción (start/stop/delete) sin selección manual.
- `make down` elimina también los contenedores de agentes (sin volúmenes); `make clean` los elimina junto con la BD y los datos del host, con confirmación.

**Non-Goals:**
- Un proyecto compose real para agentes (`deploy/compose.agents.yaml`): los agentes se crean/eliminan dinámicamente (IP fija, config renderizada, arranque vía `AgentManager`) y un compose statico no los gestionaría bien.
- Comandos artisan / ciclo de vida app-level para stop/delete en bulk (las operaciones docker-level se consideran consistentes con el Makefile y no deshacen la BD).
- Cambios en `agent-lifecycle` u otro spec existente.
- Eliminación automática de los contenedores legacy (los borra el operador a mano).

## Decisions

**1. Etiquetas en `specFor()`, no en `DockerClient`** — la única fuente de verdad de la creación de contenedores de agentes es `specFor()`; allí añadir `com.docker.compose.project=taap-agents` y `com.docker.compose.service=agent` a las etiquetas existentes. DockerClient es genérico y no debe conocer la agrupación.

**2. Filtro único `com.docker.compose.project=taap-agents` para los targets** — es lo que hace la carpeta de Docker Desktop (legibilidad de un vistazo) y lo que requiere el operador (borrado manual de legacy). Alternativa descartada: filtrar por `taap.managed=1` (que también captaría contenedores legacy) — queda descartado porque la etiqueta está hecha a medida para la agrupación y es 1:1 con la carpeta.

**3. Operaciones docker-level (sin comandos artisan)** — el usuario pidió stop/delete a nivel contenedor. El bridge reconciler (cada ~60 s y al boot) arranca de nuevo agentes con `auto_restart=true` cuyo contenedor falta: `agents-stop`/`agents-delete` son transitorios por diseño (aceptado conscientemente). La pila sí permite que `down` borre contenedores sin dejar reconciler vivo.

**4. `make down` = `rm -f` de agentes + `docker compose down`** — consistencia con el flujo `down` existente (que ya borra los contenedores de la pila). Los volúmenes nombrados y los binds de datos permanecen. `clean` = `rm -f` de agentes + `docker compose down -v` + `rm -rf` de las rutas del host; previo, prompt con las rutas exactas (prompt muestra cada ruta en su línea para evitar sorpresas).

**5. Las rutas del host se leen de `deploy/.env`** — el Makefile no las sourcea hoy; `clean` debe sourcear `deploy/.env` (p. ej. con `set -a; . deploy/.env; set +a`) para borrar donde se apunta (en dev `data/*`, no `/var/lib/taap/*`). Caída de fallback a los valores por defecto de compose (`/var/lib/taap/*`). Guardia: nunca borrar una ruta vacía ni `/` — si el path no está disponible o no se puede resolver, el prompt avisa y no se borra.

**6. El `rm -f` de agentes es idempotente y no falla con flota vacía** — los filtros devuelven una lista vacía y el comando termina exitosamente con mensaje informativo (igual que hoy el `clean`/`down` con la pila sin servicios).

## Risks / Trade-offs

| Riesgo | Mitigación |
|--------|-----------|
| El reconciler re-arranca agentes tras `agents-stop`/`agents-delete` | Documentado; es intencionado (semántica 24/7 del orquestador). |
| `rm -rf` de rutas del host con path erróneo | Prompt con rutas exactas + guardas (no vacío, no `/`) + solo en `clean`, nunca en `down`. |
| Contenedores legacy sin etiqueta quedan huérfanos | Documentado (`README`/`docs/deployment`): el operador los borra a mano. |
| Docker Desktop no agrupa sin el flag correcto | Verificación tras el primer `make up` con agente nuevo (Inspector `cat`/`docker inspect` para las etiquetas). |
| `make clean` borra `taap_pgdata` + binds = pérdida total de datos | Prompt de confirmación explícito que nombra cada path y dice que es irreversible. |

## Migration Plan

1. Merge del cambio: los agentes **nuevos** nacen con etiquetas compose.
2. El operador borra los contenedores legacy a mano (los usa a su criterio; el `taap:agents:reprovision` ya existe para recrear desde cero).
3. Reinstalar la agrupación en Docker Desktop (recarga de la vista).

Rollback: revertir el commit revierte las etiquetas; los contenedores ya creados conservan las etiquetas (harmless) y el Makefile vuelve a `down`/`clean` sin agentes.

## Open Questions

Ninguna material — las decisiones clave (agrupación solo, targets make, docker-level, confirmación en `clean`, filtros únicos) se cerraron con el operador en la exploración.
