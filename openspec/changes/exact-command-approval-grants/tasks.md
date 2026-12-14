# Tasks

## 1. Backend de grants (modelo, tabla, regeneración)

- [x] 1.1 Migración `agent_approval_grants` (`agent_id`, `grant_key`, `display`, `created_by`, `created_at`, UNIQUE `(agent_id, grant_key)`, FK `agents` cascadeOnDelete) + modelo `AgentApprovalGrant` — `php artisan migrate` la crea y test de modelo pasan
- [x] 1.2 Servicio `ApprovalGrantService`: `persist(agent, grant_key, display, actor)` (upsert idempotente) + `revoke(agent, grant_key, actor)` + regeneración atómica de `/data/approvals.json` (tmp + rename) en cada operación — test unitario: fichero regenerado solo con grants del agente, revocación surte efecto, fichero en root del volumen creado

## 2. Protocolo y sidecar Claude

- [x] 2.1 Sidecar: nuevo `grant_key`/`display` en el payload de `approval.request` (`approvals.mjs`; normalización D2 — `toolName\n` + canonical JSON) — test node: el evento lleva `grant_key`/`display` y la normalización es estable (`git  status` == `git status`)
- [x] 2.2 Sidecar: `canUseTool` lee `/data/approvals.json` en cada llamada (fail-closed), calcula el `grant_key` y auto-aprueba si hay match; si no, cae en el flujo de aprobación existente (`approvals.mjs` + `turn.mjs`) — test node: grant presente ⇒ `behavior: allow`; fichero ausente/corrupto ⇒ dialog; grant exacto para «git status» no aprueba «git log»
- [x] 2.3 Estado de sesión: eliminar la lectura/persistencia de `always_allowed` (`session.mjs`, `index.mjs`, `turn.mjs`); `session_id` persiste — test node: legacy `always_allowed` ignorado, `session_id` sobrevive
- [x] 2.4 Adaptador PHP (`ClaudeAdapter.php`): pasar `grant_key`/`display` del payload al `AgentEvent::approvalRequest` (extensión opcional de la fábrica) — test unitario del adapter con los nuevos campos

## 3. Orquestador (persistencia, UI, API)

- [x] 3.1 `ChatService::resolveApproval`: con opción `always`, lee el `approval.request` pendiente (por id), persiste el grant vía `ApprovalGrantService` (+ regenera fichero), audita `agent.approval.granted` — test unitario: approve-always persiste; approve-once no persiste
- [x] 3.2 API v1: `GET /api/v1/agents/{id}/approval-grants` (lista) y `DELETE .../approval-grants/{grantId}` (revocar con auditoría `agent.approval.revoked`) — test API: propietario/admin listan y revocan; 403/404 para no autorizados; fichero regenerado tras revocación
- [x] 3.3 Web: tarjeta «Grants «siempre»» en la ficha del agente (columna lateral de detalle) con lista (`display` + fecha) y botón de revocar (confirmado) — test Livewire: listado visible, revocación persiste y refresca, tarjeta vacía si no hay grants

## 4. Documentación y verificación

- [x] 4.1 Actualizar `docs/` (ficha del agente / grants) — el cambio se documenta en la doc de despliegue — test: la doc renderiza/indica la semántica «comando exacto» y el cambio de tool-level a exact-match
- [ ] 4.2 Suite completa: `php artisan test` + `node --test` del sidecar — todos los tests del repo pasan

## Workflow follow-up

- Tras la implementación, archivar el cambio siguiendo el workflow del proyecto (`openspec validate` + archive).
- Verificar el spec archived en `agent-chat` y `admin-audit`.
