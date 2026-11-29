# Design

## Context

Reinicio actual: `BridgeApplyConfig` job → render → `applyConfig()` → `restart()` → `docker restart` (o recreate si mounts cambiaron) → status = starting (DB). El web/API dispatch difiere: la web solo dispara si `model_id`/`system_prompt` cambian; la API dispara siempre. Falta: emisión del `starting`, resolución de aprobaciones tras restart, recreate por cambio de política de restart (`auto_restart`).

## Goals / Non-Goals

**Goals:**
- El restart (manual o por configuración) emite `status.change(starting)` y resuelve las aprobaciones pendientes.
- Web y API comparten el mismo criterio de dispatch (cualquier cambio que afecte a config renderizada o al spec del contenedor).
- `auto_restart` aplica re-spec sin necesidad de mounts (p. ej. vial recreate o `docker update`).
- iOS gana el botón de restart (paridad con web).
- Feedback visible en web (badge «starting» + estado del chat en vivo).

**Non-Goals:**
- No se cambia la semántica de los mounts ni el modo `next-turn` de Claude.
- No se cambia el comportamiento de `stop()`.
- No se cambia el reconciler ni el bridge.

## Decisions

- **D1 — `restart()` es el único sitio de emisión del starting.** `restart()` emite `AgentEvent::statusChange('starting')` + `resolvePendingApprovals('agent-restarted')` después de arrancar el contenedor, igual que `start()`/`stop()` emiten su evento. El bridge ya no necesita duplicarlo (el force-start solo avisa si el estado no es `starting`).
- **D2 — Dispatch compartido web/API.** Web y API invocan `BridgeApplyConfig` cuando algo que afecta a la config renderizada o al spec del contenedor cambie: `model_id`, `system_prompt`, `auto_restart`, `mcp_server_ids`, `system_prompt` + timeout de aprobación (config). Lo que no lo afecta (`internet_enabled`, `allowed_sites`, `working_dir`, `name`) dispara solo `EgressSync::sync()` (+ syncFsMounts para mounts).
- **D3 — `auto_restart` como spec inmutable.** El cambio de la política entra en el set de recreación: `needsMountRecreate()` pasa a considerar la política de restart (`unless-stopped` vs `no`) como un cambio de spec y recrea el contenedor.
- **D4 — iOS paridad.** Botón de restart con `POST /api/v1/agents/{id}/restart`; el badge refleja el canal.
- **D5 — No cambiar el comportamiento de `stop()`:** ya resuelve aprobaciones y emite stopped; el restart toma el mismo patrón.

## Risks / Trade-offs

- [Recreate extra por toggle de `auto_restart` (aunque el restart sola no lo requiere)] → mitigación: el recreate es el camino seguro para cambiar la spec del contenedor; aceptamos el coste de un restart de 1-5s.
- [Edge: restart mientras el agente está esperando aprobación — las aprobaciones quedan resueltas en el restart] → mitigación: es el comportamiento esperado (el turno muere).

## Migration Plan

1. `restart()` emite + resuelve (sin tocar el bridge ni el reconciler).
2. Web y API: criterio de dispatch compartido (mismo filtro de fields).
3. `needsMountRecreate()` considera política de restart.
4. iOS: botón + endpoint.
5. Tests: restart emite starting; aprobaciones resolubas; dispatch web/API con los mismos fields; iOS paridad.

## Open Questions

- N/A — los puntos abiertos (emisión, dispatches, coherencia) están resueltos en las specs.
