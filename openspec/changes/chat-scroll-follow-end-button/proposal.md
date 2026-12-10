# Proposal

## Why

El scroll del chat del agente ya no sigue correctamente al final de la conversación cuando el agente produce contenido: el usuario pierde la vista del final de la conversación y la vista "salta" a puntos anteriores, lo que lo hace incómodo de usar. La causa probable es la arquitectura actual del pin (un flag `pinned` capturado por morph + guarda near-bottom + observer, más re-render de Markdown de todos los mensajes en cada morph) y, en especial, el respaldo de sondeo (`$refresh()` cada 2 s) que convierte cada poll en un morph completo con re-render de todo el historial. Además no existe forma de saltar al final de la conversación desde la vista.

## What Changes

- **Scroll auto-follow rehecho**: el seguimiento del final de la conversación pasa a ser una gestión de estado explícita (`followLive`) que solo cambia por eventos de usuario o acciones del sistema (no por re-medición en cada morph). Un único punto de fijación (`scrollToBottom()`), llamado por eventos y por `requestAnimationFrame` throttled, con guarda estricta ("está al final" = distancia al extremo < 2 px).
- **Botón "Ir al final"**: botón flotante en la esquina inferior derecha de `#chat-box`, visible solo cuando el usuario ha subido del final. Pulsado → `scrollTo` instantáneo al final de la conversación (sin animación), con el scrollbar apoyado en el extremo y sin rebote.
- **Evitar el re-render masivo en cada morph**: los contenedores `.md-target` pasan a `wire:ignore` (mismo patrón que el streaming) y el Markdown se renderiza solo en `morph.added` (mensajes nuevos), no en `afterMorph` de todo el DOM. Elimina la re-parseo de hasta 200 mensajes por morph y la pérdida/recreación de `md-ready`/`data-raw` en cada morph.
- **i18n**: nueva clave `chat.go_to_end` (es/en/eu) con `aria-label` y etiqueta visible.

## Capabilities

### New Capabilities

(ninguna nueva)

### Modified Capabilities

- `agent-chat`: nueva obligación `Auto-scroll al final de la conversación` y nueva obligación `Botón "Ir al final"` (junto al requisito existente `Chat viewport layout`).

## Impact

- `orchestrator/resources/views/livewire/agents/chat.blade.php`: el script inline del chat (pin, observer, hooks de morph, listeners de scroll/click) y el HTML del chat (`#chat-box` con contenedor relativamente posicionado para el botón).
- `orchestrator/resources/css/app.css`: styles del botón flotante y del contenedor relative (`.chat-box-wrap`); ajuste de `.md-target` a `wire:ignore`.
- `orchestrator/resources/js/app.js`: guarda de `data-raw` en modo streaming (coherencia de `renderMarkdownInto` con `textContent` manual) y `render()` idempotente sin tocar atributos del servidor (`class` `md-ready`, `data-raw`).
- `orchestrator/lang/es/chat.php`, `en/chat.php`, `eu/chat.php`: nueva clave `go_to_end`.
- `openspec/specs/agent-chat/spec.md`: requisitos nuevos (delta en el spec de esta change).
- Sin cambios en el backend, en la BD ni en la API.
