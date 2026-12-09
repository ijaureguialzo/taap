# Tasks

Cadencia de coalescencia y de sondeo en **constante de código** (no configurable por
despliegue): el objetivo del change es la latencia, no la flexibilidad. El respaldo
de sondeo muestra estado, actividad, mensaje final **y el razonamiento del turno en
un colapsable** (pintado desde el `meta.thinking` del mensaje final ya persistido;
los deltas de razonamiento son efímeros, así que durante el turno el colapsable aún
no tiene contenido que mostrar).

## 1. EventSink: publicación directa + coalescencia de deltas (núcleo)

- [x] 1.1 Añadir a `EventSink` un buffer de deltas por agente (`message.delta` /
  `thinking.delta`) con flush en cadencia fija (~150 ms, constante de código): los
  deltas se acumulan y se publican como un único evento con el texto en el orden
  emitido. Verificación: `EventSinkTest` cubre que N deltas en la misma ventana se
  publican como un solo evento con el texto acumulado.
- [x] 1.2 Forzar flush inmediato del buffer ante cualquier evento no-delta
  (`run.end`, `message.final`, `status.change`, `approval.*`, `error`) para
  preservar el orden: el cliente nunca ve un `message.final` antes que los deltas que
  lo componen. Verificación: test de orden (delta → final) en `EventSinkTest`.
- [x] 1.3 Sustituir el `Bus::dispatch(new BroadcastEvent(...))` por publicación
  **directa** al servidor de eventos desde el proceso emisor, con timeout corto (~2 s)
  y `try/catch`: si Reverb está caído, se registra el fallo y el turno continúa. La
  cola se mantiene solo para webhooks de fallo (`SendAgentFailureNotification`).
  Verificación: test que afirma que un delta **no** se encola (ya no hay salto de
  worker) y que la publicación directa se intenta con timeout.
- [x] 1.4 Ejecutar la suite de PHP (`cd orchestrator && php artisan test`) y confirmar
  que `EventSinkTest`, `ChatComponentTest` y `ChatSendTest` pasan con la nueva
  tubería (actualizar los asserts que aún esperen un job `BroadcastEvent` en cola).

## 2. Sidecar de Claude: streaming real de tokens

- [x] 2.1 Activar `includePartialMessages: true` en las opciones de `query()` de
  `agents/claude/sidecar/src/turn.mjs`, para que el SDK emita los `stream_event`
  (mensajes parciales) además del mensaje completo.
- [x] 2.2 En `agents/claude/sidecar/src/mapping.mjs`, mapear los `stream_event`
  (`content_block_delta` con `delta.type === 'text_delta'` → `message.delta`;
  `delta.type === 'thinking_delta'` → `thinking.delta`) a eventos TAAP, acumulando el
  razonamiento en el `ctx` del turno como ya hace con el mensaje completo.
- [x] 2.3 Evitar la doble emisión: marcar en el `ctx` los bloques ya emitidos como
  parciales y, al recibir el mensaje completo (`assistant`), **no** volver a emitir
  `message.delta`/`thinking.delta` (usarlo solo para correlacionar
  `tool_use`/`tool_result`, como ya hace).
- [x] 2.4 Ejecutar la suite del sidecar (`cd agents/claude/sidecar && node --test
  test/`) y confirmar que cubre: (a) el mapeo de `stream_event` a
  `message.delta`/`thinking.delta`; (b) que el mensaje completo no reproduce los
  deltas ya emitidos.

## 3. Cliente web: respaldo de sondeo sin canal

- [x] 3.1 Añadir al componente del chat un temporizador en el cliente que, mientras
  haya un turno activo (burbuja en streaming o agente trabajando) **y** el canal de
  eventos no esté entregando (sin evento recibido en ~3 s), fuerce la renovación de la
  vista por sondeo (~2 s de cadencia, constante de código), sin endpoint nuevo: el
  componente ya reconstruye historial + actividad + razonamiento (`meta.thinking` del
  mensaje final, en su colapsable) desde la BD en cada `render()`.
- [x] 3.2 Cuando el canal vuelve a entregar, el cliente deja de sondar y vuelve al
  streaming por canal, sin duplicar mensajes (el `message.final` del canal cierra la
  burbuja y sustituye el historial). Verificación: test de componente que simule un
  turno activo sin eventos del canal y confirme que la vista se renueva, incluyendo el
  colapsable de razonamiento del mensaje final persistido.

## 4. Verificación de integración (end-to-end)

- [ ] 4.1 Levantar la pila (`make up`) y enviar un mensaje a un agente **Hermes**:
  confirmar con las herramientas de desarrollo del navegador que los deltas aparecen
  progresivamente en la burbuja (no todos de golpe al final del turno).
- [ ] 4.2 Repetir con un agente **Claude**: confirmar que el texto y el razonamiento
  aparecen a nivel de token (flujo continuo), no por bloques.
- [ ] 4.3 Detener Reverb (`docker exec taap-orchestrator pkill reverb` o equivalente)
  durante un turno activo y confirmar que la interfaz sigue actualizándose por sondeo
  (estado, actividad, mensaje final) sin intervención del usuario; al relanzar
  Reverb, el cliente vuelve al streaming sin duplicar mensajes.