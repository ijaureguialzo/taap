# Design

## Context

See proposal.md — Why. TAAP ya tiene los patrones que esta funcionalidad reutiliza: el pipeline de chat (`ChatService` + `EventSink` + `BridgeSendMessage` + cola `taap-bridge`), la puerta MCP por agente (`/api/mcp/agents/{id}/bridge`, `McpBridgeController`), la tabla `settings` con defaults (`Support\Settings`), la página de salud y sus acciones sobre `audit_log`, y la navegación admin del layout. La sesión del runtime ya persiste y reanuda; lo que falta es la **memoria efectiva** entre peticiones y el **canal entre agentes**.

## Goals / Non-Goals

**Goals**
- Memoria persistente por agente (largo plazo) + síntesis entre turnos (curador) + sala de lectura compartida por usuario.
- Comunicación entre agentes del mismo usuario con entrega síncrona (encolada si el destinatario está ocupado/offline).
- Página admin «Ajustes del sistema» con el modelo del curador (base para ajustes generales futuros).
- Todo reusando el chat, el bridge MCP, la configuración y el patrón settings existentes.

**Non-Goals**
- Usar las memorias nativas de los runtimes (Hermes `memories/`, Codex `memories_1.sqlite`): quedo fuera; esa es la vía de un cambio futuro.
- Notificaciones push entre agentes no ligadas al chat.
- Cambios de sesión del runtime (Pi/Claude/Codex/OpenCode reanudan igual).

## Decisions

### D1 — Persistencia: tablas Postgres del orquestador
Tablas nuevas: `agent_memories` (agent_id, author_agent_id|null, body, created_by enum user|agent, timestamps), `agent_memory_synthesis` (agent_id, body, event_range, generated_at, hash), `user_memory_rooms` (user_id, entry_agent_id, entry_body, updated_at) y `agent_channel_messages` (id, sender_agent_id, recipient_agent_id, body, status enum pending|processed|failed, created_at).
*Alternativa:* ficheros en el volumen del agente o SQLite propio — descartada: la web y la API necesitan una vista común, consultas indexadas y escritura transaccional desde el orquestador como único dueño.

### D2 — Memoria inyectada en cada turno, no en el system prompt
El system prompt renderizado se fija en el arranque del contenedor y cambiarlo exige restart. En cambio, la memoria (largo plazo + síntesis + sala compartida) se prefija al **contenido entregado** al runtime en cada turno:
```
[Memoria del agente]
- ...
[Sala compartida del usuario]
- ...
[Mensaje recibido de <agente A>]
<mensaje original>
```
El mensaje persistido en chat se guarda **sin** el wrapper (historial limpio). Funciona idénticamente para los 5 runtimes (Pi, Hermes, Claude, Codex, OpenCode) porque todos reciben texto como prompt. La memoria entre turnos vive en `agent_memory_synthesis`; los recuerdos y la sala se leen en tiempo real.

*Alternativa:* reiniciar el contenedor para re-renderizar el prompt — descartada (metenña el coste del restart en cada turno y rompe la continuidad).

### D3 — Memoria como servidor MCP integrado en el bridge
Los agentes ya hablan MCP por `/api/mcp/agents/{id}/bridge?server=<nombre>`. El servidor «memoria» se resuelve **dentro del bridge** (no es un servidor catálogo, no se renderiza en la imagen del agente): las herramientas `recordar`/`releer`/`olvidar` se responden con las tablas `agent_memories` del agente y sus filas de sala. El agente tiene un token de agente (patrón existente); las herramientas solo leen/escriben la memoria del propio agente.
*Alternativas:* (a) MCP stdio en la imagen — descartada (exige reconstruir imágenes por turno de memoria y no cambia el aislamiento actual); (b) MCP por HTTP directo — no aporta nada sobre el bridge que ya cubre esto.

### D4 — Curador entre turnos: job del orquestador (no del runtime)
`TaapMemoryCurate` corre cada N minutos (por defecto 15, configurable por despliegue) y, después de que un turno termina, para los agentes en reposo: agrega los `agent_events`/`chat_messages` ventana del agente (últimos N min/horas), arma un prompt corto («resume qué pasó»), llama al modelo por el Model Proxy y persiste el resumen en `agent_memory_synthesis`. Si el modelo falla, se conserva el resumen anterior; el fallo se registra en logs y en el panel de salud.
*Alternativas:* síntesis inline en el bridge tras cada turno — descartada (coste por turno y riesgo de latencia); síntesis puramente heurística (sin LLM) — válida como *fallback* si el LLM no responde (resumen de herramientas + mensajes sin contenido de texto).

### D5 — Canal entre agentes: reutilizar el pipeline de chat
Nuevo job `AgentChannelSend` (cola `taap-bridge`) que encola el mensaje como si fuera un turno de chat normal:
- Resuelve al destinatario; si no está vivo, arranca el contenedor (`AgentManager::start`).
- Entrega el prompt (con memoria inyectada según D2) por la misma vía que los mensajes del usuario (Pi/Claude/Codex/OpenCode → cola del bridge; Hermes → coproceso de turno Hermes).
- El mensaje de usuario y el mensaje de respuesta del agente se persisten con `author='agent'` + `meta.kind='channel'` y `meta.sender_agent_id` (el esquema `chat_messages` ya admite `agent`; `user_id` queda null y se usa el `meta`).
«Síncrono» = el trabajo arranca de inmediato; la respuesta sigue fluyendo como siempre (el envío no espera al modelo).

*Alternativas:* websocket push directo — descartada (duplica el pipeline; no aporta nada sobre el chat ya existente).

### D6 — Sala de lectura compartida (copiar, no live)
La sala es por usuario (es decir, un conjunto de `user_memory_rooms`). «Compartir recuerdos» copia las filas actuales de `agent_memories` en la sala con `entry_agent_id` como clave. Los demás agentes releen la sala en cada turno (D2). La sala **no** se sincroniza en vivo (sin drift: cada agente mantiene su memoria privada).
*Alternativa:* sala «live» (lectura compartida en tiempo real) — descartada por riesgo de drift y de escritura no autorizada.

### D7 — Página «Ajustes del sistema» (admin)
Nueva página Livewire `Settings/Index` en la barra lateral (después de «Salud»), con middleware `role:admin`, usando la tabla `settings` existente y el patrón `Support\Settings` (clave `memory.curator_model` con default del despliegue). Validación de modelo contra el registro de modelos (422 con mensaje si el admin guarda un modelo no disponible).
*Extensibilidad:* la pestaña/página queda diseñada para alojar en el futuro otros ajustes generales del sistema (es la ubicación que fija el spec `system-settings`); en esta versión solo configuran los ajustes de memoria.

### D8 — Auditoría
Las acciones de compartir/editar-sala/borrar-memoria se registran en `audit_log` (patrón existente).

## Risks / Trade-offs

- [Coste/latencia del curador] → cadencia por defecto alta (15 min) + ejecuciones sólo en reposo + fallback heurístico; el curador nunca bloquea ni escala el chat.
- [Contenido almacenado entra al prompt de cada turno (prompt injection)] → la memoria es del propio agente y la sala es de solo lectura; el wrapper marca el contenido como datos, no como instrucciones; los recuerdos compartidos se etiquetan como «de otro agente, solo lectura».
- [Escritura concurrente de memoria (agente x humano)] → clave/filas con `updated_at`; el humano ve la copia tal cual; la edición del humano en ajustes es autoritativa respecto a sus reflejos (sin borrado automático).
- [Migración de datos] → tablas nuevas, sin datos existentes; rollback = reemplazar temporalmente el wrapper D2 por prompt sin memoria.
- [Carga del chat con mensajes de canal] → el wrapper se elimina antes de persistir; el historial y búsqueda se mantienen íntegros.

## Migration Plan

1. Migraciones de las 4 tablas nuevas.
2. Modelos + factories (tests).
3. MCP `memoria` en el bridge; herramientas `recordar`/`releer`/`olvidar`.
4. Job del curador + validación en «Ajustes del sistema».
5. Chat: persistencia de mensaje de canal + renderización del chat (autoría de agente + badge de «enviado por agente X»).
6. Sala compartida + botón de compartir en ajustes del agente.
7. Página «Ajustes del sistema» + entrada de menú.
Rollback: deshabilitar el wrapper D2 y las herramientas MCP; las tablas pueden permanecer vacías.

## Open Questions

(Ninguno bloqueante para los specs.) La cadencia exacta de la síntesis entre turnos y el tamaño del wrapper en el prompt son detalles de implementación ajustables sin cambiar specs.
