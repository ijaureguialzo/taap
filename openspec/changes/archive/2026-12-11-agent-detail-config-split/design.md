# Design

## Context

Ver proposal.md — Why. El estado actual: un único componente Livewire `Detail` (título, estado, botones de ciclo de vida, ficha, visor de logs toggleable, línea de tiempo, tarjeta «Configuración» (modelo, prompt, Internet, sitios permitidos, auto-restart, Guardar), tarjeta «Carpetas del FS compartido» (lista + picker + añadir, aplica al instante) y tarjeta «Borrar»). La columna lateral (`col-lg-4`) tiene scroll interno propio (spec `agent-chat`), la página no hace scroll y el chat es la columna principal.

Semántica actual que hay que conservar:
- **Guardar configuración** (tarjeta Configuración): modelo/prompt/auto-restart → `BridgeApplyConfig` (restart, sesión conservada); Internet/sitios/carpetas → `EgressSync` sin reiniciar (carpetas sí: restart, flujo 6.5).
- **Carpetas FS** (lista + picker + añadir + modos + borrado) se aplican al instante (restart + flash) al añadir/editar/borrar, no en un «Guardar».
- **Borrado**: confirmar + soft delete + auditoría (admins) + redirect a la lista.
- Confirm de borrado por delegación en `document` con flag por agente (`__taapDetailConfirm_<id>`); setup del detalle idempotente con flag de ventana (`__taapDetailSetup_<id>`).

## Goals / Non-Goals

**Goals:**
- Panel simple estable en la columna lateral de la ficha: modelo, prompt, toggle Internet, listado (solo lectura) de carpetas permitidas, Guardar, enlace a la configuración avanzada.
- Nueva página avanzada dedicada (`/agents/{agent}/advanced`) que concentra la configuración completa + carpetas FS + borrado, con la misma semántica de guardado que hoy.
- Conservar: chat, línea de tiempo, logs, ficha, botones de ciclo de vida y la semántica de guardado/restart.

**Non-Goals:**
- La app iOS (fuera de alcance, confirmado).
- Cambios de API públicas, de schema de BD, ni de navegación (no se re-ordena el menú).
- Rediseño visual de ficha/logs/timeline.

## Decisions

### 1. Página separada vs. acordeón/tabs
Nueva ruta `agents.advanced` → `/agents/{agent}/advanced` con componente Livewire nuevo (`App\Livewire\Agents\Settings`), en lugar de acordeón/pestañas en la columna lateral.
- **Acordeón**: rechaza — mezcla dos patrones de guardado (borrado/carpetas aplican al instante; la config actual usa un «Guardar») en un mismo plegable, y abrir todo vuelve a tener la misma altura.
- **Tabs**: rechaza — añade un segundo nivel de «más» por encima de la página y el contenido «avanzado» dentro del panel vuelve a ser largo; el acople entre panel y página queda de todos modos.
- **Página dedicada**: el panel simple siempre es corto (lo esencial visible a la vez) y la vista avanzada es navegable y testeable de forma aislada. Es la misma forma que usa la app iOS (hoja de configuración).

### 2. Realización técnica
- Nuevo componente `App\Livewire\Agents\Settings` (`settings.blade.php`) con la misma semántica de guardado que hoy: modelo/prompt/internet/sitios/auto-restart → `saveConfig` (mismo flujo que `Detail::saveConfig`); carpetas FS → mismo código de edición que hoy (picker, añadir, modo, borrar) con restart al instante; borrado con confirmación y redirect a la lista.
- El componente `Detail` queda con: ficha, visor de logs, línea de tiempo y tarjeta compacta de configuración (modelo, prompt, toggle Internet, listado solo lectura de carpetas, Guardar, `[Configuración avanzada →]`).
  - `Detail::saveConfig` se reduce a modelo/prompt/Internet (y `EgressSync` + `BridgeApplyConfig` cuando cambian modelo/prompt).
  - El listado de carpetas ya existe en `Detail::render` (`fsMounts`): pasa tal cual al panel, compacto (máximo altura con scroll propio, `fs_readonly_hint`).
  - Sin botón de borrado en el panel (pasa a la página avanzada).
- La ruta y el `settings.blade.php` siguen el patrón de `agents.create`/`agents.detail` (misma `container-fluid`, misma cabecera con título + back).
- i18n: se reutilizan las claves existentes (`agents.model`, `agents.system_prompt`, `agents.internet`, `agents.allowed_sites*`, `agents.auto_restart`, `agents.fs_*`, `actions.save`, `agents.delete_confirm`, `agents.delete`); se añaden `agents.advanced_title`, `agents.advanced_link` y la etiqueta del listado de lectura.
- El JS del detalle (flags de ventana, delegación de confirm, `applyStatus`) se mantiene intacto en `Detail`; en `Settings` se replica solo el setup mínimo (flags de ventana + delegación de confirm de borrado) — nada de canales en vivo ni MutationObserver de timeline, que no aplican ahí.

### 3. Guardado: dos llamadas, una semántica
- `Detail::saveSimpleConfig()` — modelo/prompt/Internet. `BridgeApplyConfig` solo si cambian modelo/prompt; `EgressSync` siempre (paridad con hoy).
- `Settings::saveConfig()` — modelo/prompt/Internet/sitios/auto-restart (mismo código que hoy).
- El listado solo lectura no tiene botón Guardar; refleja el estado actual.
- Los tests de `DetailFsTest` y `DetailAllowedSitesTest` se mueven a tests de `Settings` (misma semántica, nueva página); se añade un test de `Detail` para el panel simple.

## Risks / Trade-offs

- **[Risk]** Duplicación de la lógica de guardado entre `Detail` y `Settings`. → Mitigación: misma lógica, misma secuencia (`BridgeApplyConfig`/`EgressSync`); el guardado de la página avanzada reutiliza las secciones existentes; si hace falta, extraer un par de helpers compartidos (`saveModelPromptConfig`) — se deja para `tasks`, no se extrae ahora.
- **[Risk]** El script inline de `detail.blade.php` era frágil (flags de ventana, timers con `ready()`); replicarlo en `settings.blade.php` podría introducir bugs. → Mitigación: el setup en `Settings` es mínimo y no depende de `TaapAgents`; el código del detalle no cambia de semántica.
- **[Risk]** Queda en `Detail.php` código muerto (`fs*`, `delete`, `startCreate`-like). → Mitigación: los métodos de carpetas/borrado se borran de `Detail` (van a `Settings`); no se conserva código muerto.
- **[Risk]** El scenario «Internet toggle reflects immediately in the web UI» cambia de elemento (la ficha → la vista avanzada). → Mitigación: ya aplicado en `specs/agent-lifecycle/spec.md`; el panel de detalles no tiene editor de sitios (solo el toggle) para que el comportamiento se mantenga.

## Migration Plan

- Sin migraciones de BD; sin cambios en API. Despliegue incremental: el nuevo `Settings` y la ruta coexisten con el panel simple. Rollback: revertir el cambio (el panel queda como hoy).

## Open Questions

- Ninguno bloqueante. (La decisión de qué entra en el panel simple y qué en la vista avanzada quedó confirmada: modelo, prompt, Internet, listado de carpetas + Guardar + enlace; todo lo demás a la vista avanzada.)
