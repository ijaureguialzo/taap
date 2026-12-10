# Design

## Context

See `proposal.md` - Why. Hoy el scroll funciona con un flag `pinned` capturado antes de cada morph (umbral 80 px), un `MutationObserver` sobre `#chat-box` con guarda `isNearBottom()` y un `$refresh()` por sondeo cada 2 s (`5defb02`) que re-renderiza TODA la conversación (hasta 200 mensajes) en cada poll. Además cada morph borra `md-ready`/`data-raw` de cada `.message-content` y `afterMorph` re-renderiza el Markdown de todo el DOM (`.md-target:not(.md-ready)`), convirtiendo cada actualización en un re-parseo completo del historial. El usuario reporta que el chat ya no sigue al final y la vista "salta" a puntos anteriores.

## Goals / Non-Goals

**Goals:**
- Scroll auto-follow robusto (sin rebote) que respete la lectura del usuario en histórico.
- Botón flotante «Ir al final» visible cuando el usuario ha subido del extremo.
- Eliminar el re-render masivo de Markdown en cada morph.

**Non-Goals:**
- No cambia el modelo de datos, el backend, el canal de eventos ni la BD.
- No se toca la lógica de streaming (deltas, `wire:ignore`, skeleton).
- No añade indicador de "N mensajes nuevos" (fuera de alcance).

## Decisions

### D1 — Estado explícito `followLive` en vez de flag por morph

`followLive` (boolean) es la ÚNICA fuente de verdad para el auto-follow. Se cambia solo en eventos de usuario o acciones del sistema:

```
usuario sube        scroll -> !atEnd        followLive = false, botón visible
usuario baja al final  scroll -> atEnd        followLive = true, botón oculto
clic «Ir al final»     click                followLive = true, scrollToBottom()
enviar / message.final    sistema          followLive = true, scrollToBottom()
mount                  sistema          followLive = true, scrollToBottom() (1x)
```

Alternativa descartada: re-derivar `pinned` en el hook `morph` (lo que hoy hace `nearBottom < 80 px`). El problema es que un morph tarda en completarse respecto al movimiento real del usuario, y el flag queda desactualizado → rebote. Un estado explícito cambia de valor solo por evento, sin medición intermedia.

El hook `morph` de hoy queda retirado: no se re-deriva nada por morph.

### D2 — Un único punto de fijación, throttled con `requestAnimationFrame`

```js
const maybeScrollToBottom = () => {
    if (!followLive) return;
    if (rafId !== null) return;
    rafId = requestAnimationFrame(() => {
        rafId = null;
        const box = chatBox();
        if (box && followLive) box.scrollTop = box.scrollHeight;
    });
};
```

Llamado desde: observer (crecimiento de contenido), `morphed`/`island.morphed` (tras el morph), `message-sent` y mount. Instantáneo (`scrollTop = scrollHeight`, sin `behavior: 'smooth'`) → sin rebote.

El `MutationObserver` en `#chat-box` se conserva como detector de crecimiento, pero su callback solo llama a `maybeScrollToBottom()` (no fija scrollTop directamente).

### D3 — Umbral estricto de "al final"

`atEnd = (scrollHeight - scrollTop - clientHeight) <= 2` (no 80 px). "Al final" debe significar «en el extremo»: con 80 px el botón y el seguimiento quedan desfasados del extremo real.

### D4 — Botón «Ir al final» flotante

Estructura: `#chat-box` envuelto en un div `.chat-box-wrap` (`position: relative; flex: 1 1 auto; min-height: 0; display: flex; flex-direction: column;`) con el botón absoluto en `bottom: 0.75rem; right: 0.75rem`. El botón no mueve layout (`position: absolute`).

```html
<div class="chat-box-wrap">
    <div class="chat-scroll overflow-auto ..." id="chat-box" style="flex-grow: 1">...</div>
    <button id="chat-to-end" class="chat-to-end" type="button" aria-label="{{ __('chat.go_to_end') }}" hidden>
        <i class="bi bi-chevron-double-down" aria-hidden="true"></i>
        {{ __('chat.go_to_end') }}
    </button>
</div>
```

- `hidden` mientras `followLive`; `hidden` eliminado por `updateButton()` cuando `!followLive`.
- Listener `scroll` en `#chat-box` re-adjuntado en `attachAutoScroll()` (el nodo puede ser sustituido; la guarda `box === observedBox` evita doble listener).
- Click → `followLive = true` → `maybeScrollToBottom()` (o `scrollToBottom()` directo instantáneo) → el `scroll` posterior confirma y oculta el botón.

### D5 — `.md-target` con `wire:ignore`

Los contenedores `.message-content.md-target` pasan a `wire:ignore` (mismo patrón que los de streaming). El morph **no** tocará esos nodos: `md-ready`, `data-raw` y el innerHTML renderizado sobreviven a cada morph (sin borrado de atributos, sin re-render masivo).

- Nuevo mensaje (`morph.added` o mount inicial): el `afterMorph`/`morph.added` renderiza el Markdown solo de los nodos nuevos (`.md-target:not(.md-ready)`), idéntico al mecanismo actual.
- El contenido de un mensaje nunca cambia tras enviarse, así que ignorar el morph es seguro.

### D6 — `renderMarkdownInto` con `textContent` como fuente de verdad

```js
const raw = el.textContent || '';   // no data-raw (puede quedar desactualizado)
if (el.classList.contains('md-ready') && el.getAttribute('data-raw') === raw) return; // sin cambio
el.setAttribute('data-raw', raw);
...
```

Elimina la staleness de `data-raw` en streaming (que hoy impide que el Markdown del streaming re-renderice) y hace al render robusto ante cualquier morph que toque el texto.

### D7 — Sondeo sin efectos secundarios de scroll

El sondeo (`$refresh()` cada 2 s cuando el canal calla) se conserva tal cual. Con D5/D6 deja de causar churn de Markdown masivo; el scroll se maneja por `maybeScrollToBottom()` y no por el morph.

## Risks / Trade-offs

- **[Riesgo] `wire:ignore` en `.md-target` y contenido que cambie** si un mensaje se edita en algún futuro → Mitigación: chat actual no edita mensajes; spec del requerimiento lo documenta como propiedad del comportamiento actual. Se reevaluaría con cualquier cambio de requisito de edición de mensajes.
- **[Riesgo] Listener `scroll` re-adjuntado en cada morph si el nodo cambia** → Mitigación: `attachAutoScroll()` ya es idempotente por nodo (`box === observedBox`) y desconecta/re-ancla sin duplicados.
- **[Riesgo] `followLive` inicial en mount con histórico largo → el chat salta al final instantáneo al cargar** → Mitigación: es el comportamiento deseado ("mostrar el mensaje más actual"); si el usuario quiere leer histórico, sube y el botón aparece. Se documenta en specs/tasks.
- **[Trade-off] El botón se muestra siempre que el usuario haya subido** (no solo con nuevos mensajes) → Mitigación: es el comportamiento pedido explícitamente.

## Migration Plan

Sin migración de datos ni despliegue de backend. Es un cambio de solo frontend (blade + CSS + JS + i18n). Requiere `npm run build` y recarga; rollback vía `git revert` del cambio.

## Open Questions

(ninguna - la única cuestión abierta era el comportamiento del botón y el tipo de scroll, decidida en la propuesta: siempre visible al subir, instantáneo.)
