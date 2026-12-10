# Design

## Context

Ver proposal.md (Why) y las specs (`agent-lifecycle`). La tabla principal (`/agents`) vive en `orchestrator/app/Livewire/Agents/Index.php` + `orchestrator/resources/views/livewire/agents/index.blade.php`. La caché de estado en vivo viaja en la propiedad pública `$liveStatus` actualizada por `receiveAgentEvent()` (canal Reverb, sin recarga). El ciclo de vida de los contenedores lo gobierna `App\Agents\AgentManager` con `start()` (re-provisiona si falta el contenedor), `stop()` y `restart()` (recrea si cambian los mounts; emite «starting»). La cuota la define `AgentManager::assertQuota()` / `User::agentQuota()` (default de configuración).

## Goals / Non-Goals

**Goals:**
- Columna de controles por fila y fila masiva en el pie, reusando el patrón de la ficha (botones symmetric con el estado en vivo).
- Selección por fila y «Seleccionar todos» en cabecera; los botones masivos actúan sobre la selección y están deshabilitados cuando está vacía.
- Operaciones por fila y masivas sobre los mismos métodos de `AgentManager` ya probados.
- Respeto de la cuota en las operaciones de arranque (por fila y masivas), con aviso visible.
- Alcance por rol: no admins solo ven y operan sus propios agentes (la consulta de la lista ya filtra).

**Non-Goals:**
- Sin borrado/eliminación de agentes en la tabla (queda en la vista avanzada).
- Sin nuevas rutas, APIs ni servicios; sin refactor de la ficha ni de la API.
- Sin jobas en background: las operaciones son síncronas en el request de Livewire (el arranque de un contenedor tarda segundos; aceptable a escala de flota típica y documentado como riesgo).

## Decisions

**1. Solución en el componente Livewire `Agents/Index`, no en rutas ni API.**
La tabla ya es un componente Livewire con estado en vivo; las operaciones masivas son métodos del mismo componente (`startAgent($id)`, `stopAgent($id)`, `restartAgent($id)`, `toggleSelect(int $id)`, `toggleSelectAll()`, `startSelected()`, `stopSelected()`, `restartSelected()`). Alternativa descartada: añadir rutas HTTP/API — son innecesarias para una acción de UI y duplicarían la lógica de autorización y cuota.

**2. Alcance masivo = subconjunto seleccionado; «Seleccionar todos» = conjunto filtrado completo.**
La selección vive en el componente como `$selected` (array de ids). Los botones masivos iteran `$selected` validado contra el alcance de la lista (admin: todos; no admin: sus propios), no la página en pantalla. «Seleccionar todos» (checkbox de cabecera) selecciona/deselecciona todo el conjunto que el filtro de búsqueda deja visible, incluidas las páginas no mostradas; el pie muestra el contador «N seleccionados» y los tres botones se deshabilitan mientras `$selected` esté vacío. La selección persiste al cambiar de página y se poda automáticamente en `updatedSearch()`, descartando los ids que ya no aparecen; los métodos masivos re-validan cada id contra el alcance antes de operar. Alternativa descartada: selección solo por página visible o solo en cliente — el estado vive en Livewire porque las acciones masivas necesitan los ids validados server-side, y un `$selected` de ids simples colapsa la complejidad de los toggles y del corte por filtro (y evita duplicar la lógica de alcance en JS).

**3. Cuota reutilizada y aplicable también a arranques «disfrazados».**
`AgentManager::assertQuota($user)` se lanza siempre que una operación mueva un agente de estado no-en-ejecución a uno en ejecución (`start` y `restart` sobre un agente parado). Por fila: el error se atrapa y se muestra (`session()->flash('error', …)`) sin abortar. Masivo: se itera con `assertQuota` por agente, los que fallan se recogen como «omitidos por cuota» y el resultado se resume en un `session()->flash` (p. ej. «Arrancados 4, omitidos 2 por cuota»). Reinicio de un agente en ejecución no consume cuota. `stop` nunca consume cuota.

**4. Estado en vivo en render, mismo patrón que el badge.**
El render de la columna computa el estado por fila como hoy (`liveStatus[$id] ?? $agent->status->value`) y decide el botón de alternancia y los atributos (clases/iconos/etiquetas) según ese estado; el re-render del componente ya ocurre ante cada evento `status.change` (propiedad pública `liveStatus`). Alternativa descartada: aplicar los cambios del botón por JS sin round-trip (como la ficha de detalle) — la tabla cambia su re-render completo en cada evento de estado y mezclar ambos enfoques complicaría el código para un comportamiento ya consistente.

**5. Fila masiva como `<tfoot>` en la misma tabla.**
Una fila final dentro de la tabla (visible solo cuando hay agentes) en vez de una barra fuera de ella: mantiene el ancho de columnas y es semánticamente una fila del conjunto de datos. Botón por acción (iniciar/parar/reiniciar seleccionados), no un único botón de alternancia. Los tres botones están deshabilitados mientras la selección esté vacía.

**6. Deshabilitar «Reiniciar» sin contenedor.**
Mismas reglas que el detalle (deshabilitado si no hay `container_name`). Los botones por fila que requieran contenedor («Parar»/«Reiniciar») están deshabilitados cuando no existe; «Arrancar» siempre disponible.

**7. Checkbox de cabecera con estado indeterminado y columna de fila.**
La primera columna de la tabla lleva el checkbox por fila (antes de «Nombre»); la fila de cabecera añade el checkbox «Seleccionar todos», cuya semántica es la del conjunto filtrado completo, no la de la página. El estado indeterminado se computa en render (`selectedCount` vs `visibleCount`, donde `visibleCount` es el conteo del filtro sin paginar), sin JS aparte. Alternativa descartada: gestionar el estado por JS local — rompería el round-trip idempotente con `$liveStatus` y duplicaría el cálculo.

## Risks / Trade-offs

- [Arranque masivo síncrono lento] → Cada arranque puede re-crear un contenedor (segundos a decenas de segundos por agente); si la flota es grande, el usuario espera en el request. Mitigación: reportar resultado al terminar y, si esto se vuelve un problema, mover lo masivo a una job cola — fuera de alcance.
- [Race de cuota entre verificar y arrancar] → Entre el `assertQuota` y el `start` otro request del mismo usuario podría arrancar otro agente. Mitigación: las operaciones son secuenciales en un mismo request; el riesgo residual es mínimo y no hay locks en el dominio (misma postura que `Create`).
- [Estado en vivo vs. estado de la BD durante la acción] → Un evento puede llegar justo después de la acción y el botón puede re-renderizar sobre un estado obsoleto. Mitigación: al terminar cada operación se hace `refresh()` del agente afectado y la re-renderización es idempotente.
- [Admin con muchos agentes] → La selección puede cubrir un conjunto grande y la iteración masiva es síncrona; el contador «N seleccionados» mantiene al usuario informado. Aceptable mientras la flota sea típica; si crece, mover la operación masiva a una job — fuera de alcance.
- [Selección con ids obsoletos] → Un agente seleccionado puede desaparecer de la vista (filtro cambiado, borrarlo por otra vía); los métodos masivos re-validan cada id contra el alcance y la selección se poda al cambiar el filtro. Aceptable.

## Migration Plan

Sin cambios de datos: los botones operan sobre el estado actual de la BD y de Docker. Rollback = revertir el PR (los componentes no persisten estado propio nuevo).

## Open Questions

(ninguno — la ambigüedad de alcance masivo/selección/paginación/filtro ya fue resuelta con el usuario)
