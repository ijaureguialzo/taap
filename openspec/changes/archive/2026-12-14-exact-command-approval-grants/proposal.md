# Proposal

## Why

El agente Claude de tipo `claude` (p. ej. el agente 3) pide demasiadas confirmaciones de aprobación: la política `ask` por defecto atrapa `Bash`, `Edit`, `Write`, `WebFetch` y `mcp__*`, y la única palanca "permitir siempre" que ofrece el sidecar persiste el grant a nivel de herramienta (`always_allowed` en `/data/session-state.json`), no como comando exacto: el usuario no ve qué se está auto-aprobando, no puede revocarlo desde la web, y el grant de «siempre» con `Bash` significa «todos los comandos Bash» sin límite visible. El spec `agent-chat` ya promete grants de «permitir siempre» persistidos como **comandos exactos**, revocables desde la web o la API — la implementación no lo cumple (la tabla `agent_approval_grants` fue eliminada por la retirada del gate de Pi y el spec quedó colgado). Este cambio cierra la brecha spec↔implementación y hace la aprovación utilizable en la práctica.

## What Changes

- **Grants de comando exacto (Claude)**: al elegir «permitir siempre», el lado del orquestador deriva el grant a partir del payload del `approval.request` (`grant_key` + `display` que emite el sidecar) y lo persiste en una tabla `agent_approval_grants` (agent_id, grant_key, display, created_by, created_at), único por `(agent_id, grant_key)`.
- **Fichero `/data/approvals.json` regenerado** en cada grant/revoke (escritura atómica tmp+rename), leído por el sidecar en cada `canUseTool` (fail-closed: fichero ausente o inválido = cero grants).
- **Sidecar Claude**: emite `grant_key`/`display` en el `approval.request`, y en `canUseTool` chequea primero el fichero de grants (match exacto normalizado) antes de emitir el dialog; si hay match, auto-aprueba.
- **Gestión de grants en la web**: lista de grants del agente (con su `display`) y botón de revocar, en la ficha del agente (página de detalle o avanzada según el layout existente).
- **API v1**: `GET` y `DELETE /api/v1/agents/{id}/approval-grants` (lista y revocar, con acceso de propietario/admin).
- **Auditoría**: `agent.approval.granted` y `agent.approval.revoked` registrados para los actores que lo hacen (visibles al admin en el log unificado).
- **Spec**: `agent-chat` (re-semantizar persistencia de grants como comando exacto + gestión visible) y `admin-audit` (acciones de grant/revoke) actualizados; `ios-client` queda fuera de alcance (los grants se persisten del lado del servidor: la app móvil beneficia sin cambio).
- **Migración**: tabla nueva; datos heredados de `always_allowed` a nivel de tool quedan obsoletos (se documenta: los grants actuales de tool se descartan y el usuario puede re-otorgar).

**BREAKING**: ninguno en la API pública; el comportamiento de «permitir siempre» cambia de granularidad (tool → comando exacto) — es un cambio de semántica deliberado, no una supresión de dialog.

## Capabilities

### New Capabilities
- _Ninguna._

### Modified Capabilities
- `agent-chat`: la persistencia de grants de «permitir siempre» se re-semantiza a grants de **comando exacto normalizado** con gestión visible (lista + revocar) desde la web y la API; los scenarios de grant pasan de «comando exacto» genérico a una implementación exacta (payload del approval, fichero, fail-closed).
- `admin-audit`: las acciones `agent.approval.granted` y `agent.approval.revoked` se registran en el log de auditoría.

## Impact

- Código: `agents/claude/sidecar/src/{approvals,session,turn,protocol}.mjs`, `orchestrator/app/Agents/*` (ClaudeAdapter, ChatService, EventSink), nuevo `AgentApprovalGrant` model + `ApprovalGrantService`, `ConfigRenderer` (regenerado de grants al render? no — los grants vive en el volumen, no en config renderizada), rutas web/API, vistas de la ficha del agente, migración nueva, tests unitarios/feature.
- API: nuevos endpoints `GET/DELETE /agents/{id}/approval-grants`.
- Specs: `agent-chat` y `admin-audit`.
- iOS: sin cambio; usa la API existente (`resolveApproval`) ya soportada; los grants persistidos son del lado del servidor.
- Riesgo principal: un grant de tool → comando exacto cambia el comportamiento de auto-aprobación existente (los tool-level grants actuales desaparecen); se documenta en la migración.
