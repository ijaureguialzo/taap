# Design

## Context

La tubería de eventos del chat tiene tres eslabones (§ ver `proposal.md` - Why):

```
[sidecar/CLI en contenedor]  --JSONL/std-->  [EventSink]  --job-->  [cola default]
                                                     |                        |
                                                     v                        v
                                              [agent_events]            [worker --sleep=1, serial]
                                                     |                        |
                                                     v                        v
                                              [chat_messages]           [HTTP POST a Reverb]
                                                                              |
                                                                              v
                                                                       [WSS al cliente]
```

Hoy `EventSink::dispatch()` encola un job `BroadcastEvent` por **cada** evento
(incluido cada delta) y un worker serial lo procesa. Bajo una ráfaga de tokens la
cola se atrasa y los deltas llegan tarde y en lote. Además, el sidecar de Claude
solo emite el mensaje completo por vuelta del modelo (no tokens), a diferencia de
Hermes, Pi, Codex y OpenCode, que emiten deltas.

Restricciones duras:

- Los **deltas no se persisten** (diseño actual de `agent-chat`: solo el final se
  guarda en `chat_messages`; los deltas son efímeros por canal). El respaldo de
  sondeo por lo tanto no puede reconstruir un flujo de tokens en vivo: solo pinta
  actividad, estado y el razonamiento del mensaje final ya persistido (`meta.thinking`).
- El proceso emisor ya está vivo (bucle del bridge, coproceso de Hermes, worker de
  cola): cualquier publicación directa añade latencia a **ese** proceso, no al
  turno del modelo.
- El cliente ya tiene un buffer de deltas y un throttle de render de ~100 ms
  (`chat.blade.php`): la cadencia de coalescencia debe quedar por encima de ese
  throttle para no desperdiciar eventos.

## Goals / Non-Goals

**Goals:**

- Que un delta emitido por un runtime llegue al cliente en el siguiente ciclo de
  render, sin acumulación previa en una cola.
- Que la tasa de eventos al canal esté limitada por una cadencia acotada, no por la
  tasa de tokens del modelo.
- Paridad de granularidad entre runtimes: todos emiten deltas a nivel de token
  (incluido Claude).
- Que la interfaz nunca quede "colgada" mientras hay un turno activo: si el canal no
  entrega, el cliente renueva la vista por sondeo.

**Non-Goals:**

- No se persisten los deltas (se mantiene el diseño actual: solo el final).
- No se cambia el modelo de seguridad del canal (mismo `agent.{id}`, misma autorización).
- No se introduce un canal SSE nuevo ni se sustituye Reverb.
- No se rediseña la UI del chat (burbujas, secciones de razonamiento/actividad):
  solo cambia la latencia con la que se pueblan.

## Decisions

### D1. Publicación directa desde el proceso emisor (bypass de la cola)

`EventSink` deja de enrutar los eventos por la cola `default` y los publica de forma
síncrona al servidor de eventos (Reverb) desde el proceso emisor.

**Por qué:** la cola añadía un salto de worker (`--sleep=1` + serialización) sin
beneficio en la ruta crítica. El proceso emisor ya está vivo y solo hace un HTTP
POST a Reverb (localhost, ~ms). La cola se mantiene para lo que **no** es
tiempo-real: webhooks de fallo (`SendAgentFailureNotification`) y notificaciones.

**Alternativa considerada:** mantener la cola pero con un worker dedicado y de alta
prioridad para la cola `default`. Descartada: sigue añadiendo un salto de worker y
un `--sleep`, y la latencia de cola es inherentemente mayor que la de un POST
directo.

**Mitigación de bloqueo:** publicación con timeout corto (p. ej. 2 s) y
`try/catch`: si Reverb está caído, se registra el fallo y el turno continúa (el
cliente tiene el respaldo de sondeo, ver D4).

### D2. Coalescencia de deltas en cadencia fija (~150 ms)

Los deltas de texto/razonamiento se acumulan en un buffer por agente y se publican
como un **único** evento cada ~150 ms (o antes, si llega un evento no-delta, para
preservar el orden).

**Por qué:** acota la tasa de eventos (~7/s por agente) independientemente de la
tasa de tokens, y reduce el número de publicaciones a Reverb. La cadencia queda
alineada con el throttle de render del cliente (~100 ms): el cliente nunca recibe
dos flushes antes de poder pintar el anterior.

**Dónde vive el buffer:** en la instancia de `EventSink` (por proceso, por agente).
Cada proceso emisor (bucle del bridge, coproceso de Hermes, worker de cola) tiene su
propia instancia; no hay estado compartido entre procesos, así que no hace falta
ningún almacén externo.

**Orden:** los deltas se publican **antes** que cualquier evento no-delta posterior
(`run.end`, `message.final`, `status.change`…). Un evento no-delta fuerza un flush
inmediato del buffer antes de publicarse, de modo que el cliente nunca ve un
`message.final` antes que los deltas que lo componen.

**Alternativa considerada:** coalescer en el cliente (el buffer de deltas ya existe
en `chat.blade.php`). Descartada: el cliente ya coalesce en el render; el
cuello está **antes** de la red (cola de jobs), no en el pintado.

### D3. Streaming real de tokens en el runtime Claude

El sidecar de Claude activa `includePartialMessages` del Claude Agent SDK y mapea
los `stream_event` (`content_block_delta` con `text_delta` → `message.delta`,
`thinking_delta` → `thinking.delta`) a eventos TAAP.

**Por qué:** es el único runtime cuya superficie nativa no expone tokens; los
demás (Hermes SSE, Pi RPC, Codex/OpenCode app-server) ya emiten deltas. Sin esto,
aunque la tubería fuera instantánea, el usuario solo vería el mensaje completo
aparecer de golpe por vuelta del modelo.

**Doble emisión:** el SDK emite **tanto** los `stream_event` (parciales) **como** el
mensaje completo (`assistant`) al final. El sidecar debe marcar los deltas ya
emitidos por bloque (en el `ctx` del turno) y, al recibir el mensaje completo,
**no** volver a emitir `message.delta`/`thinking.delta` (solo usarlo para
correlacionar `tool_use`/`tool_result`, como ya hace).

**Alternativa considerada:** no activar `includePartialMessages` y esperar a que la
tubería rápida sea suficiente. Descartada: la queja del usuario es precisamente que
"no ve nada hasta que el turno termina"; sin tokens, la experiencia sigue siendo
por bloques.

### D4. Respaldo del cliente sin canal (sondeo)

Mientras hay un turno activo (burbuja en streaming o agente trabajando), si el canal
de eventos no está entregando, el cliente renueva la vista del chat por sondeo a
una cadencia acotada (~2 s, **constante de código**, no configurable por
despliegue).

**Por qué:** el usuario pidió que la aplicación "no parezca colgada". El sondeo es
la red de seguridad cuando el websocket cae: muestra estado, actividad, mensaje
final **y el razonamiento del turno en un colapsable**, aunque no los deltas (que
no se persisten).

**Implementación:** el componente Livewire del chat ya reconstruye historial +
actividad desde la BD en cada `render()`. El respaldo es un temporizador en el
cliente que, mientras haya turno activo y el canal no entregue, fuerza un
redondeo del componente (`$this->refresh()` o equivalente), sin endpoint nuevo.
El razonamiento que pinta el respaldo es el del **mensaje final ya persistido**
(`chat_messages.meta.thinking`): los deltas de razonamiento son efímeros, así que
durante el turno el respaldo solo muestra estado y actividad; el colapsable de
razonamiento aparece en cuanto el mensaje final queda persistido (y se mantiene en
cada renovación posterior).

**Recuperación:** cuando el canal vuelve a entregar, el cliente deja de sondar y
vuelve al streaming por canal, sin duplicar mensajes (el `message.final` del canal
cierra la burbuja y sustituye el historial).

## Risks / Trade-offs

- **[Publicación directa bloquea el bucle emisor si Reverb está lento]** → timeout
  corto (2 s) + `try/catch`; el fallo se registra y el turno continúa. El cliente
  tiene el respaldo de sondeo (D4).
- **[Coalescencia añade hasta ~150 ms de latencia al delta]** → aceptable: el
  throttle de render del cliente ya es ~100 ms; 150 ms queda por encima y el usuario
  percibe flujo, no token a token.
- **[El sondeo de respaldo no muestra tokens (los deltas no se persisten)]** →
  aceptable: el sondeo es la red de seguridad cuando el canal cae, no la vía
  principal. La vía principal (canal) sigue mostrando tokens.
- **[Doble emisión en el sidecar de Claude si no se deduplica]** → el sidecar marca
  los bloques ya emitidos en el `ctx` del turno y no los reproduce al recibir el
  mensaje completo.
- **[Reverb caído durante un turno largo]** → el cliente sondea (D4) y el usuario ve
  actividad y el mensaje final; al recuperarse el canal, el cliente vuelve al
  streaming sin duplicar.

## Migration Plan

1. **Desplegar el orquestador** (EventSink + adaptadores): la publicación directa y
   la coalescencia son retrocompatibles (el cliente actual sigue recibiendo los
   mismos eventos, solo que más rápido).
2. **Desplegar el sidecar de Claude** (imagen `taap/agent-claude`): activar
   `includePartialMessages` y el mapeo de `stream_event`. Los clientes actuales
   siguen funcionando (el sidecar emite los mismos tipos de evento, solo que a
   nivel de token).
3. **Desplegar el cliente web** (temporizador de sondeo): el respaldo es aditivo
   (solo actúa cuando el canal no entrega).
4. **Rollback:** cada parte se puede revertir por separado. La publicación directa
   vuelve a la cola si se desactiva; el sidecar vuelve a no pedir mensajes parciales;
   el cliente deja de sondar.

## Open Questions

(ninguna: cadencia de coalescencia y de sondeo en constante de código, y el
respaldo muestra el razonamiento del turno en un colapsable — decisiones
confirmadas por el usuario.)