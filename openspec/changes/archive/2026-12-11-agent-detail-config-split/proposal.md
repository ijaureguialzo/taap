# Proposal

## Why

El panel lateral de configuración de la ficha del agente (`/agents/{agent}`) es demasiado largo: apila la ficha, el visor de logs, la línea de tiempo, la configuración completa (modelo, prompt de sistema, Internet, sitios permitidos, auto-restart, botón Guardar), las carpetas del FS compartido (lista + picker + añadir) y el botón de borrado. El panel no cabe en el viewport y obliga a un scroll largo en toda la columna, alejando el botón Guardar y la configuración del chat.

## What Changes

- Reorganizar la pantalla de detalle en dos niveles de configuración:
  - **Panel lateral (simple)**: modelo, prompt de sistema, toggle de Internet y listado de solo lectura de las carpetas permitidas (FS compartido), botón «Guardar» y enlace a la configuración avanzada.
  - **Vista avanzada**: nueva página dedicada `/agents/{agent}/configuracion` (ruta `agents.settings`) con toda la configuración completa: modelo, prompt, Internet, sitios permitidos (editor), auto-restart, «Guardar», carpetas del FS compartido (lista + picker + añadir + modos + borrar) y borrado del agente.
- La línea de tiempo y el visor de logs se mantienen en el panel lateral (la línea de tiempo sigue con scroll interno propio).
- El borrado del agente y la edición de carpetas salen del panel lateral hacia la vista avanzada.
- **BREAKING**: el escenario «Internet toggle reflects immediately in the web UI» de `agent-lifecycle` pasa de referenciar la ficha a la vista avanzada (el editor de sitios vive allí).
- La app iOS queda explícitamente fuera de alcance.

## Capabilities

### New Capabilities
- `agent-configuration`: panel lateral simple y vista avanzada dedicada de configuración para agentes en web.

### Modified Capabilities
- `agent-lifecycle`: el scenario del toggle de Internet en la web referencia la vista avanzada en lugar de la ficha.

## Impact

- `orchestrator/app/Livewire/Agents/Detail.php` y `orchestrator/resources/views/livewire/agents/detail.blade.php`: reorganizar el panel lateral.
- Nuevo `orchestrator/app/Livewire/Agents/Settings.php` y `orchestrator/resources/views/livewire/agents/settings.blade.php`.
- `orchestrator/routes/web.php`: nueva ruta `agents.settings`.
- Tests: `DetailFsTest` y `DetailAllowedSitesTest` movidos/adaptados a `Settings`; nuevos tests para el panel simple.
- Keys i18n existentes reutilizadas; textos nuevos solo para el título/enlace de la vista avanzada y la etiqueta de la sección de carpetas en solo lectura.
