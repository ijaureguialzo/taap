# Proposal

## Why

El chat se siente colgado: el usuario envía un mensaje y **no ve nada hasta que el turno termina entero**. La causa no es el modelo, sino la tubería de entrega: cada delta de texto se encola como un job `BroadcastEvent` en la cola `default`, procesada en serie por un worker con `--sleep=1`. Bajo una ráfaga de tokens la cola se atrasa y los deltas llegan **tarde y en lote** al final del turno. Además, el sidecar de Claude solo emite el mensaje completo por vuelta del modelo (no tokens), así que ni siquiera con una tubería rápida habría streaming real a nivel de token.

## What Changes

- **Publicación directa, sin cola, para eventos de chat**: `EventSink` deja de enrutar los eventos por la cola `default` y los publica de forma síncrona al servidor de eventos (Reverb) desde el proceso emisor (bucle del bridge, coproceso de Hermes, worker de cola). La cola añadía latencia (sleep + serialización) sin beneficio en la ruta crítica.
- **Coalescencia de deltas en cadencia fija**: los deltas de texto/razonamiento se acumulan por agente y se publican como un único evento cada ~150 ms (cadencia alineada con el throttle de render del cliente). Esto acota la tasa de eventos (~7/s por agente) independientemente de la tasa de tokens, y reduce el número de publicaciones a Reverb.
- **Streaming real de tokens en el runtime Claude**: el sidecar activa `includePartialMessages` del Claude Agent SDK y mapea los `stream_event` (`content_block_delta` con `text_delta`/`thinking_delta`) a `message.delta`/`thinking.delta`, al nivel que ya tienen Hermes, Pi, Codex y OpenCode.
- **Respaldo del cliente cuando el canal cae**: mientras hay un turno activo, el cliente sondea un endpoint REST (cadencia ~2 s) para que la interfaz siga mostrando actividad y el mensaje final aunque el websocket no entregue. Los deltas no se persisten (diseño actual), así que el respaldo muestra actividad y estado, no tokens.

## Capabilities

### New Capabilities

(ninguna)

### Modified Capabilities

- `agent-chat`: el requisito «Live events to web client» ya exige que el texto aparezca progresivamente «sin esperar al mensaje final», pero la implementación lo incumple por la tubería de entrega. El change añade dos requisitos de nivel de especificación:
  - **Entrega de eventos con latencia acotada**: los eventos (deltas, actividad, estado, mensaje final) se entregan al cliente conforme se emiten, con una cadencia de coalescencia acotada para los deltas, sin esperar al mensaje final ni pasar por una cola con retardo.
  - **Respaldo del cliente sin canal**: mientras hay un turno activo, si el canal de eventos no entrega, el cliente renueva la vista del chat por sondeo REST sin intervención del usuario.

## Impact

- **`orchestrator/app/Agents/EventSink.php`**: publicación directa al servidor de eventos (bypass de la cola) + buffer de deltas por agente con cadencia de coalescencia.
- **`orchestrator/app/Agents/HermesAdapter.php`** (y adaptadores que emiten deltas): los deltas se acumulan en el buffer del `EventSink` antes de publicarse.
- **`agents/claude/sidecar/src/turn.mjs` + `mapping.mjs`**: activar `includePartialMessages` y mapear `stream_event` a deltas; evitar la doble emisión (el mensaje completo ya no reproduce los deltas).
- **`orchestrator/resources/js/app.js` + `chat.blade.php`**: respaldo de sondeo cuando el canal no entrega (mientras haya turno activo).
- **Sin cambios de esquema de BD**: los deltas no se persisten (diseño actual); el respaldo de sondeo lee `agent_events` y `chat_messages` ya existentes.