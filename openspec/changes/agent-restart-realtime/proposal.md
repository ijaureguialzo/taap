# Proposal

## Why

Los cambios de configuración de un agente (modelo, prompt de sistema, `auto_restart`, servidores MCP, timeout de aprobación) hoy aplican de forma silencioso-incoherente: el restart nunca emite la transición `starting`, las aprobaciones pendientes quedan muertas en la web, la web solo dispara el reinicio para algunos cambios (modelo/prompt) mientras la API reinicia siempre, y un toggle de `auto_restart` nunca se refleja en el contenedor (ni siquiera al recrear el contenedor). El usuario ve un badge estático o un reinicio invisible — ni la web ni iOS muestran el estado `starting` de forma fiable.

## What Changes

- **Reinicio visible**: `restart()` emite `status.change(starting)` + resuelve las aprobaciones pendientes (como ya hace `stop()`), de modo que web e iOS muestran el estado `starting` en vivo y la tarjeta de aprobación muerta desaparece.
- **Web y API coherentes**: el dispatch de `BridgeApplyConfig` pasa a cubrir cualquier cambio que afecte a la config renderizada o al spec del contenedor (modelo, prompt, `auto_restart`, MCP, timeout de aprobación); `internet_enabled`/`allowed_sites`/`working_dir` no reinician (EgressSync basta).
- **`auto_restart` efectivo**: el cambio de la política de restart recrea el contenedor (spec inmudable) — igual que los mounts.
- **iOS**: botón de restart (paridad con web) y estado `starting` en vivo.
- **Web**: durante el `starting`/`error` el input del chat avisa (no se envía durante el restart).

## Capabilities

### New Capabilities

(Ninguna — se extienden requisitos existentes de ciclo de vida.)

### Modified Capabilities

- `agent-lifecycle`: el requisito «Agent stop, start, recreate and destroy» pasa a exigir la visibilidad real-time del estado y la coherencia de los reinicios por configuración.
- `agent-chat`: el requisito «Pending approval recovered on open» gana el scenario de aprobación pendiente tras un restart (no debe persistir).
- `ios-client`: requisito de gestión de la vida del agente (start/stop/restart) con botón de restart.

## Impact

- `AgentManager::restart()` (emisión + limpieza de aprobaciones); `start()` ya emite starting; `stop()` ya resuelve.
- `Detail::saveConfig()` / `AgentController::update()`: un único criterio de dispatch (cambio de spec o config → reinicio vía BridgeApplyConfig).
- `Detail` lifecycle — botón de restart ya existe; se usa idéntico.
- iOS: botón de restart en `AgentDetailView` + `api/v1/agents/{id}/restart`.
- Tests: restart emite starting, aprobaciones resueltas, dispatch coherente web/API, restart en iOS.
