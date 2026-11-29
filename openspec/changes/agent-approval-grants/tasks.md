# Tasks

## 1. Data model and backend

- [x] 1.1 Migración `agent_approval_grants` (agent_id, command, created_by, created_at) + UNIQUE (agent_id, command) — verificar que `php artisan migrate` la crea y la tabla tiene la constraint
- [x] 1.2 Modelo `AgentApprovalGrant` + helper de normalización de comando (trim + espacios colapsados) — test unitario cubre normalización y unicidad por agente
- [x] 1.3 Regeneración atómica de `/data/approvals.json` en el volumen del agente (grant/revoke) — test unitario: el fichero se reescribe tras grant/revoke y contiene solo grants del agente
- [x] 1.4 `PiAdapter`: `approval.request` con opciones `once`/`always`/`deny` (paridad con Claude/Codex/OpenCode) + `resolveApproval` con la opción (`note=once|always|deny`) — test unitario de payload y de la escritura de respuesta
- [x] 1.5 Endpoints API `POST/DELETE /agents/{id}/approval-grants` + auditoría `agent.approval.granted`/`agent.approval.revoked` para admins — test API: grant persiste, revoke elimina, admin audita
- [x] 1.6 Timeout por agente (`approval_timeout_seconds` en `agents.config`, como Codex) — test: una aprobación sin responder se auto-resuelve como deny al expirar

## 2. Extension and UI

- [x] 2.1 `taap-approval.ts`: `ui.select` (once/always/deny) + lectura fail-closed de `/data/approvals.json` + auto-aprobación de comandos matcheados — test con node ejecuta el extension y verifica auto-aprobación, solicitud y fail-closed
- [x] 2.2 Web: tarjeta con las tres opciones (blade existente) + gestión de grants en la ficha del agente — test Livewire: guardado/revoke de grants reflejan persistencia
- [x] 2.3 iOS: `PendingApproval` con opciones + opción «siempre» en la app — build de la app + test unitario de ChatSession con opciones

## 3. Verification and docs

- [ ] 3.1 Suite completa (php artisan test + Swift tests) y documentación (ficha del agente, despliegue) — todos los tests existentes y nuevos pasan

## Workflow follow-up

- Tras la implementación, archivar el cambio siguiendo el workflow del proyecto (openspec validate + archive).
