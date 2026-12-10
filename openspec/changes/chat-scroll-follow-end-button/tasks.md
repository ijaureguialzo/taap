# Tasks

## 1. Scroll auto-follow + botón «Ir al final» (blade + CSS)

- [x] 1.1 En `orchestrator/resources/views/livewire/agents/chat.blade.php`: envolve el `#chat-box` en `<div class="chat-box-wrap">` (`position: relative; flex: 1 1 auto; min-height: 0; display: flex; flex-direction: column;`) con el botón `<button id="chat-to-end" class="chat-to-end" type="button" aria-label="{{ __('chat.go_to_end') }}" hidden>` absoluto en la esquina inferior derecha. El botón incluye icono Bootstrap (`bi-chevron-double-down`) y la etiqueta i18n. Verificar que el blade compila sin errores (`php artisan view:cache` o re-render a través del servidor) y que el resto de elementos se mantienen dentro del envoltorio.
- [x] 1.2 En el mismo blade: sustituir la arquitectura de scroll actual (`pinned` en hook `morph` + `isNearBottom()` + `MutationObserver` + re-anclaje en `morphed`/`island.morphed`) por el estado explícito `followLive` de design D1/D2/D3 (estado inicial `true` en mount; listener `scroll` que marca `followLive` por `atEnd` estricto ≤2 px; `maybeScrollToBottom()` rAF-throttled como único punto de fijación; sin `behavior: 'smooth'`). Llamadas desde observer, `morphed`/`island.morphed`, `message-sent`, mount. Eliminar el hook `morph` antiguo que re-deriva `pinned`. Verificar por lectura del script y en dev que no hay referencias a `pinned`/`isNearBottom` restantes.
- [x] 1.3 En el mismo blade: botón «Ir al final» — `updateButton()` que oculta el botón cuando `followLive` y lo muestra cuando `!followLive` (siempre visible al subir, design D4); listener `click` en el botón → `followLive = true` + `scrollToBottom()` instantáneo + `updateButton()`; `scroll` posterior oculta el botón al llegar al extremo. Verificar por lectura que el botón se muestra/oculta conforme al estado y que el handler es robusto ante morphs (listener por delegación/re-anclaje, no en el nodo original).
- [x] 1.4 En `.message-content` con clase `md-target` (y los contenedores de streaming), añadir `wire:ignore`; `afterMorph` pasa a renderizar solo nodos nuevos (`.md-target:not(.md-ready)`); eliminar el re-render completo de Markdown por morph. Verificar por lectura del blade que ningún `.md-target` queda fuera de `wire:ignore` y que `afterMorph` sigue pintando nodos nuevos en `morph.added`.
- [x] 1.5 En `orchestrator/resources/css/app.css`: añadir `.chat-box-wrap` (position: relative, flex column, min-height: 0) y `.chat-to-end` (posición absoluta bottom/right, icono + etiqueta, fondo/borde con tokens de marca, hover, `:focus-visible` accesible, `[hidden] { display: none }` y `border-radius`/sombra que no tapen contenido; verificar contraste AA con ambos temas). Verificar build (`npm run build`) sin errores.

## 2. Fix `renderMarkdownInto` y i18n

- [ ] 2.1 En `orchestrator/resources/js/app.js`: `renderMarkdownInto` lee `textContent` como fuente de verdad (no `data-raw`), idempotente contra `md-ready`+`data-raw` con ese `raw`, y setea `data-raw` antes de inyectar HTML. Verificar por lectura que el streaming (`renderStream`) y el render fresco de mensajes/`afterMorph` usan este contrato; `npm run build` en verde.
- [ ] 2.2 Nuevas claves `chat.go_to_end` en `orchestrator/lang/es/chat.php`, `en/chat.php` y `eu/chat.php` (ES: "Ir al final", EN: "Go to end", EU: "Amaierara jo" o equivalencia natural). Verificar que las tres traducciones renderizan y que `aria-label`/etiqueta usan la clave cargada por el locale activo (`php artisan tinker` o re-render en navegador).

## 3. Prueba y verificación del scroll

- [ ] 3.1 Verificación E2E en navegador del chat con historial largo: el scroll sigue el streaming al final; el usuario que sube no es arrastrado; volver al final reactiva el seguimiento; el botón aparece/oculta correctamente; clic en «Ir al final» lleva al extremo sin animación ni rebote y deja el scrollbar en el extremo. Verificar en ambos temas (light/dark). Registrar el resultado en tasks.md o en la nota del cambio.

  > Registro (E2E en navegador, historial de 200 mensajes, ambos temas):
  > ✅ Mount: scroll al final, botón oculto, sin flash de contenido crudo (el markdown se renderiza tras el primer morph).
  > ✅ Subir al final (scrollTop=0): botón «Ir al final» visible, seguimiento desactivado.
  > ✅ Usuario leyendo histórico + crecimiento de contenido (+300px): position de lectura intacta, botón visible (no arrastrado).
  > ✅ Volver al final: botón oculto, scrollTop al extremo (distToBottom=0), seguimiento reactivado.
  > ✅ Clic en «Ir al final»: scroll instantáneo al extremo (scrollTop = scrollHeight - clientHeight), botón oculto.
  > ✅ Ambos temas: botón legible en light y dark (screenshots).
  > ⚠️ No verificado: el scroll sigue el streaming de un agente EN VIVO (requiere un agente corriendo en Docker; no se inició uno para no crear contenedores sin permiso). El mecanismo de streaming usa el mismo observer → rAF → scrollToBottom, verificado por la mutación manual del contenido. en navegador del chat con historial largo: el scroll sigue el streaming al final; el usuario que sube no es arrastrado; volver al final reactiva el seguimiento; el botón aparece/oculta correctamente; clic en «Ir al final» lleva al extremo sin animación ni rebote y deja el scrollbar en el extremo. Verificar en ambos temas (light/dark). Registrar el resultado en tasks.md o en la nota del cambio.

## Workflow follow-up

- Verificar que la implementación coincide con el spec de esta change (`openspec validate` o revisión manual de escenarios) antes de archivar.
- Archivar la change cuando el usuario lo pida.
