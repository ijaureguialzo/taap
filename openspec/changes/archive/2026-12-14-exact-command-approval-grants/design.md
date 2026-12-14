# Design

## Context

Estado de hoy: el sidecar de Claude persiste grants a nivel de tool en `/data/session-state.json` (`always_allowed: ["Bash","Write"]`) y `effectivePermissions()` mueve el tool de `ask` a `allow` en el siguiente turno; dentro del turno en curso, `canUseTool` auto-aprueba lo que ya está en el set. No hay UI ni API de grants, no hay fichero de grants, no hay auditoría. La migración real de vuelta de la tabla `agent_approval_grants` (retirada con el gate de Pi) nunca se aplicó, y el spec quedó prometiendo grants de comandos exactos. See proposal.md — Why.

## Goals / Non-Goals

**Goals:**
- Grants de «permitir siempre» como invocaciones exactas normalizadas (herramienta + input), por agente, persistidos en BD, regenerados en `/data/approvals.json` y re-leyéndose fail-closed por el sidecar en cada `canUseTool`.
- Visible y revocable desde la web (ficha del agente) y la API v1 (`GET/DELETE /agents/{id}/approval-grants`).
- Auditoría `agent.approval.granted` / `agent.approval.revoked` (actor, acción, objetivo, metadata).
- Specs `agent-chat` y `admin-audit` re-sincronizados.

**Non-Goals:**
- Codex/OpenCode: conservan su semántica nativa de «permitir siempre» (execptionalmente sin el mecanismo de grants exactos; su spec queda igual). Este change no los toca.
- Pi: sin cambios (nunca persiste grants).
- iOS: sin cambios de código — los grants los persiste el servidor (la app móvil usa el mismo endpoint de resolución); la lista de grants no aparece todavía en la app.
- UI de «permitir siempre» en Codex/OpenCode para exact-match: no — scope de este change es Claude + infraestructura.

## Decisions

### D1 — Quién calcula el grant key: el sidecar

El `grant_key` se calcula en el sidecar (donde vive la invocación exacta) y se emite en el payload del `approval.request` junto a `display`. El orquestador persiste tal cual, sin re-derivar nada.

- Alternativa descartada: hacer que el orquestador re-derive el key desde `tool`+`args` (duplica la normalización en dos intérpretes — PHP y Node — y arriesga divergencia).
- Consecuencia: el payload crece de `{run_id,id,prompt,options,resolved,at}` a `{..., tool, args?, grant_key, display}`. Para que la compatibilidad con clientes que ignoren los nuevos campos no se rompa, los nuevos campos son opcionales; si el runtime no los emite, el orquestador no persiste el grant.

### D2 — Normalización (exact-match)

```
normalizeString(s): trim + colapsar cualquier run de whitespace a un único espacio
canonicalize(v):
  - string  → normalizeString(v)
  - array   → [canonicalize(x) for x in v]
  - object  → { claves ordenadas: canonicalize(valor) }   (claves undefined se omiten; null se conserva)
  - demás   → v (number, boolean, null)

display:
  - Bash → command normalizado (prefijo "Bash: " opcional en UI)
  - resto → tool + ": " + primer arg útil (command/path/name/pattern/query) truncado a ~120 chars

grant_key = toolName + "\n" + JSON.stringify(canonicalize(input))
```

- Patrón: mismo día. Alternativa descartada: match por prefijo/regex sobre el comando (menos explicable y más difícil de razonar sobre peligro) — queda como nota futura. Alternativa descartada: normalizar solo la cadena de Bash y dejar el resto como "tool name" — rompería la semántica «comando exacto» para Edit/WebFetch/mcp.

### D3 — Almacenamiento: tabla nueva `agent_approval_grants` + fichero derivado

- Tabla: `id`, `agent_id` (FK agents, cascadeOnDelete), `grant_key` (text), `display` (text), `created_by` (FK users, nullable), `created_at` (timestamps), UNIQUE `(agent_id, grant_key)`.
- Origen de verdad: la BD. El fichero `/data/approvals.json` es **derivado** — se reescribe atómicamente (tmp + rename) en cada grant/revoke dentro de la misma operación.
- Formato del fichero: `{ "version": 1, "agent_id": <id>, "grants": [ { "grant_key", "display" } ] }`.
- Alternativa descartada: persistir solo en el fichero (pierde visibilidad desde la API, revocación y auditoría — es la opción que evitó el diseño original del cambio de grants archivado).

### D4 — Fail-closed read

El sidecar lee el fichero en **cada** `canUseTool` (archivo diminuto; no requiere caché de mtime y garantiza que la revocación surte efecto inmediatamente). Fichero ausente, corrupto, parseo inválido, formato malo o `agent_id` distinto del del proceso → conjunto vacío (cero grants), nunca un fallo opaco ni auto-aprobación.

### D5 — Dónde persiste el grant

En `ChatService::resolveApproval` (misma regla que el resto de acciones del chat) cuando la opción es `always`: lee la fila `approval.request` pendiente (por `id`), persiste el grant (upsert por `(agent_id, grant_key)`, idempotente), regenera el fichero, registra auditoría. La revocación (web/API/UI) reutiliza el mismo flujo.

### D6 — UI: grants en la ficha del agente (col-lg-4)

Una tarjeta «Grants «siempre»» en la columna lateral de la ficha del agente (detalle): lista de `display` + fecha + botón de revocar (con confirmación). Reutiliza el patrón existente de tarjetas de la página. La acción de aprobación siempre se hace desde la tarjeta de aprobación del chat (sin cambio).

### D7 — Auditoría

`agent.approval.granted` (grant persistido) y `agent.approval.revoked` (grant eliminado) — mismo patrón `AuditLogger` que las acciones admin. Actor = usuario que ejecuta la acción. Snapshot de `display` y `grant_key` en metadata (no el input raw completo: evita meter datos sensibles — el prompt ya expone ese contenido en el chat).

### D8 — Compatibilidad de estado existente

Los `always_allowed` tool-level en `/data/session-state.json` quedan **obsoletos**: el sidecar deja de leerlos (el fichero de grants lo reemplaza). Se reporta una vez al log del sidecar (no al chat) y el usuario puede re-otorgar una vez. Documentado en la migración y el changelog.

## Risks / Trade-offs

- [Grant key malnormalizado → matches parciales imposibles] → fijar el algoritmo con tests unitarios en ambos lados (sidecar + PHP).
- [Un tool con input grande (diff de Edit) → `grant_key` muy largo] → `display` como salida legible de la UI; el key puede truncarse a un hash si hace falta (decisión en tasks: si el key supera N chars, almacenamos el hash del canonical + display).
- [Revocar mientras un turno espera un grant en vuelo] → el sidecar re-lee el fichero en cada `canUseTool`: la revocación surte efecto en la siguiente invocación, no mid-tool-use.
- [Grants fichero y BD divergen (escritura manual en el volumen)] → el fichero es derivado; la BD es la fuente de verdad; se regeneran solo en grant/revoke. El sidecar trata el fichero como referencia, pero nunca persiste grants por su cuenta.
- [Migración de `always_allowed`] → se pierden los grants tool-level existentes (se documenta); el usuario re-otorga una vez por tool.
- [`agent_id` mismatch en el fichero (otro agente lo ha escrito)] → fail-closed: conjunto vacío.

## Migration Plan

1. Migración de tabla + modelos (`AgentApprovalGrant`) + helper de regeneración.
2. Sidecar: emitir `grant_key`/`display` + leer el fichero en cada `canUseTool`; borrar la lectura de `always_allowed`.
3. Orquestador: persistencia + API + web UI + auditoría.
4. Specs: agent-chat + admin-audit (esta change).
5. Rollback: DROP tabla + revertir el commit; los `always_allowed` históricos en los ficheros de estado se ignoran también tras el rollback de la BD (el sidecar nuevo no los lee).

## Open Questions

- Si `display` debe truncarse a un largo fijo o mantener el comando completo en la UI (decisión menor en tasks; la UI trunca con CSS).
- Si el `grant_key` debe ser el plain como tal (hoy el formato es `toolName\n\nJSON`) o un hash corto de él (si crece mucho — p. ej. diffs de Edit). Decidir durante la implementación según el tamaño observado; el diseño de la BD no cambia.
