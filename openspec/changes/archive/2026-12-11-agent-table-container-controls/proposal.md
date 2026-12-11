# Proposal

## Why

La tabla principal de agentes (`/agents`) lista nombre, runtime, modelo, estado e IP, pero no permite actuar sobre los contenedores sin entrar en cada detalle o configuración avanzada. El operador/admin (y el propio propietario de sus agentes) debe abrir la ficha de cada agente para arrancar, parar o reiniciar su contenedor. Añadiendo controles directamente en la tabla, la operación masiva (arrancar/parar/reiniciar por selección) deja de requerir una visita por agente.

## What Changes

- Nueva columna en la tabla principal, inmediatamente a la derecha de la de «Estado», con los controles de ciclo de vida del contenedor de la fila: arrancar/detener (un mismo botón que alterna según el estado en vivo) y reiniciar.
- Primera columna (antes de «Nombre») con un checkbox por fila para seleccionar/deseleccionar el agente, y un checkbox «Seleccionar todos» en la fila de cabecera que selecciona **todos los agentes que el filtro actual deja visibles** (no solo la página en pantalla). El checkbox de cabecera muestra estado indeterminado cuando solo una parte del conjunto seleccionable está seleccionada. La selección persiste al cambiar de página y se poda automáticamente a los agentes que siguen apareciendo al cambiar el filtro de búsqueda.
- Nueva fila (pie de tabla) con tres botones masivos — «Iniciar seleccionados», «Parar seleccionados» y «Reiniciar seleccionados» — aplicados al subconjunto seleccionado; los botones están deshabilitados mientras no haya ningún agente seleccionado.
- Los controles se muestran tanto a usuarios no admin como a admins; los no admins solo ven/operan sus propios agentes (el alcance ya lo fija la consulta de la lista).
- Las operaciones de arranque (por fila y masivas) respetan la cuota de agentes en ejecución: una acción de arranque que superaría la cuota se rechaza con error visible; el arranque masivo arranca tantos agentes como quepan y reporta cuántos se arrancaron y cuántos se omitieron por cuota.
- Los botones operan con las mismas operaciones de `AgentManager` que la ficha (start/stop/restart): recreación automática si el contenedor falta, resolución de aprobaciones colgadas en el reinicio y notificación en vivo por el canal Reverb existente.
- Sin borrado/eliminación: la eliminación de agentes queda exclusivamente en la vista avanzada (y en la API), sin cambios.

## Capabilities

### New Capabilities
- (ninguna)

### Modified Capabilities
- `agent-lifecycle`: añade dos nuevos requisitos en el listado de agentes — selección por fila y «Seleccionar todos» en cabecera, y controles masivos sobre la selección (pie) — sin modificar requisitos existentes.

## Impact

- `orchestrator/app/Livewire/Agents/Index.php`: estado de selección (`$selected`), toggles (fila/cabecera) y operaciones por fila y masivas sobre la selección (con cuota en las de arranque), reutilizando `AgentManager`.
- `orchestrator/resources/views/livewire/agents/index.blade.php`: primera columna con checkboxes + checkbox «Seleccionar todos» en cabecera (estado indeterminado) y fila masiva (`<tfoot>`) con contador de selección; botones con el mismo patrón de badge en vivo (`liveStatus`).
- `orchestrator/lang/es/agents.php` y `orchestrator/lang/en/agents.php`: nuevas claves para la columna, el pie masivo (selección) y los mensajes de resultado/error.
- Tests: nuevos Feature tests para las operaciones por fila y masivas (alcance por rol, cuota en arranque, reinicio sin cuota, selección por fila y por cabecera, botones masivos sobre la selección), junto a los existentes de la lista.
