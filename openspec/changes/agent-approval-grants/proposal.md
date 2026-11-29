# Proposal

## Why

El flujo de aprobaciones de Pi no recuerda nada: cada comando `bash` sigue pidiendo dialog, incluso tras aprobarlo, porque `taap-approval.ts` no persiste ningún grant y `TAAP_APPROVE_PATTERNS` nunca se configura (el default `*` hace que todo se pregunte). Mientras tanto, Claude, Codex y OpenCode ya ofrecen «permitir siempre» (persistido en runtime/contexto de sesión). El usuario percibe el agente como intrínsecamente ruidoso y se ve obligado a responder la misma aprobación una y otra vez.

## What Changes

- **New**: tabla `agent_approval_grants` (agent_id, command, created_by, created_at) — grants persistidos por agente, con opción «permitir siempre» y revocación desde web/API.
- `taap-approval.ts` pasa de `ui.confirm` a `ui.select` con las tres opciones (`once`/`always`/`deny`), espejo de los demás runtimes.
- La extensión consulta un fichero regenerado por el orquestador (`/data/approvals.json`, fail-closed) y auto-aprueba comandos que matchean grants.
- Paridad de UI: la web usa las opciones que ya soporta `chat.blade.php`; iOS extiende `PendingApproval` con opciones y opción «siempre».
- `PiAdapter` paridad con los demás adapters: opciones `once`/`always`/`deny` en `approval.request` + soporte de timeout por agente (`approval_timeout_seconds`, como Codex).
- Auditoría opcional (admin): `agent.approval.granted` / `agent.approval.revoked`.
- Scope: **solo Pi** — los demás runtimes ya soportan «siempre» nativamente.

## Capabilities

### New Capabilities

(Ninguna — se extienden requisitos existentes de approval en `agent-chat`.)

### Modified Capabilities

- `agent-chat`: el requisito «Action approval» pasa de «aceptar/rechazar» a aceptar/rechazar + «permitir siempre» con persistencia y revocación (paridad con los demás runtimes).

## Impact

- Web: tarjeta de aprobación con las tres opciones; gestión de grants (lista + revocar) en la ficha del agente.
- API v1: payload de grants en show/payload + endpoints de grant/revoke (paridad con el flujo de aprobación existente).
- iOS: `PendingApproval` con opciones; acción «siempre».
- `PiAdapter.php`: opciones en `approval.request` + respuesta con la opción elegida.
- `taap-approval.ts`: `ui.select` + lectura de grants + auto-aprobación; `/data/approvals.json` generado por el orquestador.
- Migración: tabla `agent_approval_grants`.
- Tests: grants persistidos/revocados, match exacto, fail-closed, paridad iOS/web.
