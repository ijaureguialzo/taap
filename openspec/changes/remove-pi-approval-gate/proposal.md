# Proposal

## Why

El agente Pi pide confirmación una y otra vez — cada `bash` pasa por un diálogo de
«once / siempre / denegar», y «siempre» solo recuerda el comando exacto normalizado, de modo
que cualquier variante (`npm test` vs `npm run test`) vuelve a preguntar. El agente
percibe el sistema como intrusivo y ruidoso. El problema de fondo: **Pi (`pi --mode rpc`)
no tiene sistema nativo de permisos** — su doc de seguridad dice que no pregunta antes de
ningún tool call. La capa de aprobación es totalmente inventada por TAAP (extension
`taap-approval.ts` + grants en BD + fichero `/data/approvals.json` + match exacto), así es
incoherente e inconsistente (solo gatéa `bash`; edits/reads nunca pregunta; rutas dentro del
FS auto-aprueban). Los demás runtimes ya usan su sistema nativo (Claude, Codex, OpenCode,
Hermes) y TAAP solo los configura — Pi es el único runtime al que se le impone una capa que
su runtime no conoce.

## What Changes

- **BREAKING** (para Pi): los agentes Pi dejan de pedir aprobaciones. Sin diálogo
  «once/always/deny», sin barra de aprobación en la web/iOS, sin grants persistidos, sin
  timeout de aprobación. El aislamiento real sigue siendo Docker + binds ro/rw + red egress
  + FS compartido (kernel-enforced).
- Pi: se elimina el gate completo de TAAP — extension `taap-approval.ts`/`taap-fs-policy.ts`/
  `taap-grants.ts` (y su copia en el entrypoint y `ConfigRenderer`), exports
  `TAAP_APPROVE_PATTERNS`/`TAAP_APPROVE_TIMEOUT`/`TAAP_FS_RW`/`TAAP_FS_RO`, el flujo
  `extension_ui_request` en `PiAdapter`, la tabla `agent_approval_grants` (BD), la UI de
  grants en la ficha del agente, la API de grants y la auditoría `agent.approval.granted/
  revoked`.
- Hermes: el renderer declara `approvals.mode: smart` explícitamente en
  `config.yaml` (mismo valor efectivo que hoy, ya no implícito en el default del gateway).
- `approval_timeout_seconds`: deja de aplicarse a Pi (código muerto del adapter), se
  conserva para Claude/Codex/OpenCode.
- Docs: `deployment.md` y referencias de grants se actualizan (`release-notes` no se
  reescribe retroactivamente; el cambio de versión lo cubre el release note siguiente).

## Capabilities

### New Capabilities

(Ninguna — el comportamiento de Pi no introduce una capacidad nueva: es la *ausencia*
del flujo de aprobación en Pi.)

### Modified Capabilities

- `agent-chat`: el requisito «Action approval» se modifica — el runtime Pi ya no solicita
  aprobaciones en el chat (no tiene sistema nativo). El delta de grants persistidos de
  `agent-approval-grants` (aún sin sincronizar a los specs principales) queda
  **superado** por este cambio y NO debe aplicarse.
- `agent-runtimes`: no requiere cambio de delta — el requisito «Pi adapter» (RPC, entrega
  de mensajes, reanudación de sesión) no cambia; la ausencia de aprobaciones está cubierta
  por el delta de `agent-chat`.

## Impact

- Código: `PiAdapter`, `ConfigRenderer` (pi + hermes), `ChatService`, `Detail` (+ blade),
  `AgentController`, rutas API, `Agent`, `ApprovalGrants` (model/support/migration),
  `agents/pi/entrypoint.sh`, resources `agents/pi/*.ts`.
- Tests: `PiAdapterApprovalTimeoutTest`, `PiGrantsNodeTest`, `ApprovalGrantsTest`,
  `DetailGrantsTest`, `ApprovalGrantsApiTest` — eliminados o reescritos para la
  ausencia de grants.
- iOS: sin cambios (la tarjeta de aprobación ya es condicional a que el runtime emita
  `approval.request`).
- BD: `agent_approval_grants` se dropea en una migración nueva (el down recrea la tabla;
  los grants son datos derivables de comandos exactos, no registros críticos).
- Docs: `deployment.md` (sección de aprobaciones de Pi, grants y timeout).
