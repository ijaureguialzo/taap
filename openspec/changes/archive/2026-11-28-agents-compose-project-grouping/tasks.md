# Tasks

## 1. Etiquetas compose en `specFor()`

- [x] 1.1 Añadir `com.docker.compose.project=taap-agents` y `com.docker.compose.service=agent` a los `labels` de `specFor()` (`orchestrator/app/Agents/AgentManager.php`), manteniendo las etiquetas `taap.*` existentes. Verificación: contenedor recién creado (agente nuevo o fixture) lleva ambas etiquetas y las `taap.*` intactas (`docker inspect`), y la suite unitaria de `AgentManager`/`ConfigRenderer` sigue verde.

## 2. Targets Makefile y su integración

- [x] 2.1 Añadir `agents-start` / `agents-stop` / `agents-delete` al Makefile (y filtro único `com.docker.compose.project=taap-agents`). `agents-delete` elimina solo los contenedores; `agents-stop` los detiene; `agents-start` los arranca; ambos terminan con exit 0 y mensaje informativo aunque la flota esté vacía; no deben tocar contenedores sin esa etiqueta. Verificación: contenedor desechable con la etiqueta (`docker run --label ... test`) pasando por los tres targets sin ambigüedades, y `make agents-delete` con flota vacía; no debe tocarse ningún agente real del dev.
- [x] 2.2 Actualizar `down`: `rm -f` de los contenedores de agentes etiquetados (mismo filtro) antes de `$(COMPOSE) down`, conservando volúmenes y rutas de datos. Verificación (operador, en dev): `make down` deja la pila y los agentes fuera de `docker ps -a`, con `taap_pgdata` y los binds de datos intactos (`ls` de `data/agents`, `data/fs` y `data/squid`).
- [x] 2.3 Actualizar `clean`: prompt de confirmación nombrándo las rutas exactas y el alcance (rotación de contenedores + `down -v` + `rm -rf` de `TAAP_SQUID_DIR`, `TAAP_AGENT_DATA_DIR`, `TAAP_FS_ROOT` leídos de `deploy/.env` con fallback a `/var/lib/taap/*`); guardar guardas (no vaciar, no borrar `/`); si se rechaza, no se borra nada. Verificación (operador, entorno desechable/con backups): el prompt muestra `SQUID_DIR`/`AGENT_DATA_DIR`/`FS_ROOT` reales y motivos de borrado; respuesta `n` no elimina nada; respuesta `y` elimina pila+agentes+BD+binds; y `make up` deja la pila en estado limpio.

## 3. Documentación

- [x] 3.1 Actualizar `README.md` y `docs/deployment.md`: nuevos targets (`agents-start`/`agents-stop`/`agents-delete`), semántica de `down` (elimina agentes, conserva datos) y `clean` (elimina todo, con confirmación), y la eliminación manual de los contenedores legacy sin etiqueta. Verificación: los comandos documentados existen en el Makefile y las secciones hacen referencia a lo implementado (grep de los targets en los docs).

## Workflow follow-up

- Commits al terminar cada funcionalidad con Conventional Commits y el trailer de coautoría del LLM (regla de `openspec/config.yaml`).
- Ejecutar `deploy/audit-agents.sh` tras el rollout y confirmar que los agentes siguen auditables (sin socket, sin puertos, sin privileged).
- Archivar el change cuando la implementación esté completa y verificada.
