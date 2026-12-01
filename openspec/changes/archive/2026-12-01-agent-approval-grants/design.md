# Design

## Context

El flujo de aprobación de Pi hoy: `taap-approval.ts` (`ctx.ui.confirm`) → `extension_ui_request` (method `confirm`, sin `options`) → `PiAdapter` lo normaliza con `options: []` → `EventSink` emite `approval.request` sin opciones → las tarjetas de la web muestran solo «Aprobar/Denegar» → `resolveApproval` escribe `extension_ui_response` con `confirmed`/`value`. El fichero de la extensión no persiste nada y `TAAP_APPROVE_PATTERNS` nunca se declara (el default `*` gatéa cada bash). Los otros runtimes (Claude/Codex/OpenCode) ya ofrecen `once`/`always`/`deny` — Claude persiste nada (delega al sidecar), Codex persiste un `execpolicy_amendment` en `CODEX_HOME`, OpenCode lo auto-aprueba en sesión.

## Goals / Non-Goals

**Goals:**
- Paridad con los demás runtimes para Pi: `once`/`always`/`deny` en tarjeta web/móvil + API.
- Grants persistidos por agente sobre comandos exactos (normalizados), revocables desde web/API, visibles a admins.
- Fail-closed siempre: un fichero de grants ausente/corrupto nunca auto-aprueba.
- Sin tocar el runtime de otros agentes ni la tabla `agents`.

**Non-Goals:**
- No se cambia el mecanismo de auto-aprobación del FS compartido (`taap-fs-policy.ts`) — es ortogonal y complementaria.
- No se cambia la lógica de timeout/gating de bash (`TAAP_APPROVE_TIMEOUT`) — solo se añade el timeout por agente (paridad con Codex).
- No se modifican los demás runtimes.

## Decisions

- **D1 — Fuente de verdad: BD + fichero derivado.** Tabla `agent_approval_grants` (agent_id, command, created_by, created_at) como fuente de verdad. El orquestador regenera `/data/approvals.json` en el volumen del agente (lectura del extension en cada `tool_call`). Alternativa descartada: persistir en el extension (pierde visibilidad/revocación desde la API y se duplica con el grant).
- **D2 — Match exacto normalizado.** El comando se normaliza (trim + espacios colapsados) y se compara por igualdad exacta. Alternativas descartadas: match por prefijo/regex (demostrado como difícil de razonar sobre peligro) — queda como nota futura.
- **D3 — Opciones por el extension, no por el orquestador.** El extension usa `ctx.ui.select({options: ['once','always','deny']})` — misma forma que los otros adapters. Alternativa descartada: orquestador detecta el dialog y decide — rompería el flujo RPC y añadiría estado.
- **D4 — Grants por agente, nunca por usuario.** Un grant en un agente no se aplica en otro (reforzar la frontera de seguridad del contenedor).
- **D5 — UI: paridad con blade existente.** `chat.blade.php` ya renderiza opciones (`once`=btn-success, `always`=btn-outline-success, `deny`=danger). iOS extiende `PendingApproval` con `options` y un botón «Siempre». La API pasa `note=once|always|deny` (ya soportado).
- **D6 — Revocación y auditoría.** Acciones en web/API (`DELETE /agents/{id}/approval-grants`), auditoría `agent.approval.granted`/`agent.approval.revoked` para admins.
- **D7 — Timeout por agente.** `approval_timeout_seconds` en `agents.config` (como Codex); el extension auto-resuelve ante timeout (denegado) y el orquestador emite `approval.resolved` con outcome `timeout`.

## Risks / Trade-offs

- [Comando exacto muy frágil: el mismo binario con argumentos distintos pide dialog otra vez] → Mitigación: el usuario percibe la UI como honesta; el grant visible en la lista anima a revocar/decidir conscientemente.
- [El fichero de grants diverge de la BD (p. ej. escrituras manuales en el volumen)] → Mitigación: el fichero se trata como derivado — se reescribe en cada grant/revoke y se valida al leer (fail-closed).
- [Pi 1.6.0 puede no soportar `ui.select` con timeout] → Mitigación: verificar en spike antes de implementar; el diseño ya asume paridad documentada con los otros runtimes (Claude/Codex/OpenCode).
- [Revocación no propaga al extension hasta el siguiente `tool_call`] → Mitigación: el fichero se reescribe atómicamente en el revoked; el extension lee en cada `tool_call`.

## Migration Plan

1. Migración: tabla `agent_approval_grants` + índice (agent_id, command) UNIQUE.
2. Cambios en extension + adapter + sink + UI/API.
3. Toggle de grants para los agentes existentes: ninguno (la primer interacción es la primera decisión «siempre»).
4. Rollback: DROP tabla + revertir extension; los grants huérfanos en `/data/approvals.json` se ignoran (fail-closed).

## Open Questions

- La existencia del hook `tool_result` en Pi 1.6.0 (versión del contenedor) — verificable en spike pre-implementación; relevante para el cambio de red/bot-detection, pero no cambia las specs de este cambio.
