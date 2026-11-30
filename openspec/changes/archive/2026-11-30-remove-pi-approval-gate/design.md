# Design

## Context

Ver proposal.md — «Why». Pi (`pi --mode rpc`) no tiene sistema nativo de aprobaciones;
TAAP lo inventa con un gate (extension `taap-approval.ts`: cada `bash` → `ctx.ui.select`
→ `extension_ui_request` → `approval.request` → tarjeta de la web). El grant «siempre» es
match exacto normalizado persistido en `agent_approval_grants` (BD) y re-renderizado como
`/data/approvals.json` (leído por la extension en cada `tool_call`). Además un fs-policy
auto-aprueba los comandos dentro de los paths montados (`/fs/...`). Los otros runtimes ya
usan su sistema nativo configurado por TAAP; Hermes corre sin superficie de aprobaciones
en el gateway (`approvals.mode` del default del gateway, implícito).

## Goals / Non-Goals

**Goals:**

- Pi: sin gate TAAP — sin extension, sin grants, sin timeouts, sin dialogs; aislamiento
  = contenedor + binds ro/rw + red egress + FS compartido (kernel-enforced).
- Hermes: `approvals.mode: smart` declarado explícitamente en el renderer (mismo valor
  efectivo que hoy).
- Eliminar el código muerto de grants/gate de Pi por completo (BD, UI, API, auditoría,
  tests, docs).

**Non-Goals:**

- No se introduce ningún gate de alternativas para Pi (ni patterns, ni prefijos de
  comando) — el gate entero se retira.
- No se toca el comportamiento de Claude/Codex/OpenCode (nativo + config TAAP, ya bueno).
- No se cambia la superficie de aprobaciones de los demás runtimes (UI/iOS/API).
- No se reescribe el change `agent-approval-grants` (su delta queda superado, ver
  Decisión D6); no se configura `approvals.mode` para Hermes por admin (requiere config
  nueva: fuera de scope).

## Decisions

- **D1 — Quitamos el gate de Pi entero, no lo suavizamos.** La alternativa (patterns +
  prefijos + match más laxo) recrea la carga de mantener una capa que Pi no conoce, y
  match por prefijo/regex sobre bash es difícil de razonar sobre peligro (ref.: design de
  `agent-approval-grants`, que lo rechaza por defecto). Con el gate fuera, el única
  frontera es el contenedor — equivalente al comportamiento nativo de Hermes.
- **D2 — Superficie de código al quitar el gate.** Extension `taap-approval.ts` (y sus
  imports `taap-fs-policy.ts`/`taap-grants.ts`) se borra de `resources/agents/pi/`; el
  `ConfigRenderer` deja de copiarlas y de exportar `TAAP_APPROVE_*`/`TAAP_FS_RW/RO`; el
  entrypoint deja de copiar `/config/taap-approval.ts`. El `PiAdapter` pierde:
  normalización de `extension_ui_request` → `approval.request` (con `risk`?), el set
  `approvals` + timeout en `drain()`, y `resolveApproval` (ya no hay superficie — el
  método del contrato se conserva como no-op defensivo para que el contrato del adapter
  siga intacto; el llamador no lo invoca para Pi). `ApprovalGrants::add/revoke/writeFile`,
  el model `AgentApprovalGrant`, `Agent::approvalGrants()`, la UI de grants (Detail +
  blade + traducción), la API (`approval-grants` routes/controller/auditoría) y los tests
  de grants se borran. `ChatService::persistGrant` y su llamada se borran.
- **D3 — `agent_approval_grants` se dropea (migración nueva).** Los grants son datos
  derivables (comandos exactos + almacén temporal); no son históricos críticos. El down
  recrea la tabla (los grants perdidos son re-derivables al aprobar el comando de nuevo).
  Alternativa descartada: dejar la tabla muerta — factura de migración eterno, cero
  valor.
- **D4 — `approval_timeout_seconds` solo para Claude/Codex/OpenCode.** El renderer de Pi
  deja de emitir `TAAP_APPROVE_TIMEOUT`; el adapter de Pi deja de leer el timeout. La
  config clave sigue existiendo en `agents.config` para los otros runtimes (sin form
  propia hoy; se mantiene pasividad del config existente).
- **D5 — Hermes: `approvals.mode: smart` explícito.** El `config.yaml` renderizado pasa a
  llevar `approvals:\n  mode: smart` (+ `timeout` y `cron_mode` si los llevaba el default,
  si no se emite el bloque entero solo con `mode`). Valor = el de hoy (smart, default del
  gateway); explicitarlo evita que una actualización de imagen del gateway cambie el
  valor en silencio. Alternativa: `off` — descartada (más permisivo que hoy; la tarea es
  documentar, no relajar). Configurar por agente queda para una tarea futura.

  **Pendiente honesto (no bloqueante):** cómo se escribe el bloque `approvals` en
  `config.yaml` depende del formato exacto esperado por el gateway (la doc del tool dice
  `approvals: {mode, timeout, cron_mode}`). Verificar el shape en la implementación
  (config.yaml existente del contenedor Hermes como fuente de verdad) antes de fijar el
  YAML exacto.
- **D6 — `agent-approval-grants` queda superado, no borrado.** Su delta («Persistent
  approval grants») no se debe sync a specs principales; su implementación se elimina
  por completo. El change se deja en disco como historia del progreso (no se muta su
  contenido). Si el equipo quiere cancelarlo explícitamente, eso es decisión aparte de
  la implementación.
- **D7 — `PiAdapter::resolveApproval` se conserva como no-op, no se borra.** El contrato
  `AgentRuntimeAdapter` exige el método; el llamador (`BridgeResolveApproval`) ya no lo
  invoca para Pi (ChatService no persiste grants para Pi y no dispatcha para Pi con
  opciones `always`). Conservarlo como no-op deja intacto el contrato y la simetría con
  otros adapters.
- **D8 — Docs en el mismo change.** `deployment.md` y la tabla de runtimes en los release
  notes existentes no se reescriben retroactivamente; `deployment.md` se actualiza, y
  el release note del release siguiente recoge el cambio.

## Risks / Trade-offs

- [Pi sin barrera de approvals: el modelo ejecuta cualquier bash como el usuario del
  contenedor] → Aceptado (comportamiento nativo de Pi y el de Hermes). El aislamiento lo
  aportan: contenedor propio, binds ro/rw, red egress con allowlist, FS compartido
  montado con modos, sesion con system prompt explícito. Un modelo malicioso o dañado
  no más peligroso que el runtime nativo.
- [Grants perdidos al dropear la tabla] → Mitigación: grants son derivables (un comando
  exacto se re-aprueba en el futuro — aunque no se pregunte — no tienen valor de
  auditoría). Auditoría de grants deja de emitirse en este cambio (D2).
- [El delta de `agent-approval-grants` aún no synced en specs principales] → Documentado
  en D6; el equipo decide si archiva/cancela ese change antes de la implementación.
  Invalidante: el delta de grants NO se debe aplicar a main.
- [El YAML `approvals.mode` del gateway puede diferir de la documentación del tool] →
  D5: la implementación verifica el formato contra el contenedor Hermes real.
- [La tarjeta de aprobación del UI puede mostrar stale pending approvals de Pi antes del
  cambio] → El chat ya solo muestra tarjetas de aprobaciones que el runtime emite; al
  borrarlo de Pi no hay más que emitir. Sin UI nueva.

## Migration Plan

1. Código: extender el renderer + adapters + borrado (Pi).
2. Migración: dropear `agent_approval_grants`.
3. Tests: eliminar los de grants/Pi timeout y ajustar a la nueva superficie.
4. Docs + release note siguiente.
5. Rollback: revertir el commit y re-crear la tabla con el down de la migración (grants
   perdidos no se recupera, ver Risks).

## Open Questions

(Ninguna — todo lo pendiente está resuelto o es no bloqueante en D5.)
