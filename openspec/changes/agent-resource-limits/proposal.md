# Proposal

## Why

La spec `agent-lifecycle` exige límites de CPU y memoria por agente aplicados al
contenedor («Per-agent resource limits») y ya declaraba que el reinicio de agentes
(por fila y masivo) SHALL no requerir cuota. El código actual no cumple ninguna de
las dos: no existe ningún límite de recursos — ni columnas en la BD, ni inputs en
la web, ni campos en la API v1 ni en la app iOS, ni argumentos de contenedor en
`AgentManager::specFor()` — y la fila/masivo de «Reiniciar» exigen cuota cuando el
agente no está en ejecución, contradiciendo la spec.

## What Changes

- **Modificar** `agent-lifecycle` («Per-agent resource limits»): definir los límites como
  valores por agente (CPU y memoria), opcionales (null = ilimitado), editables en la
  vista avanzada de configuración web, en la API v1 y en la app iOS, validados al guardado,
  aplicados al contenedor (recreate, sesión conservada) cuando cambian y visibles en los
  detalles del agente (web, API y iOS). Las plantillas siguen trayendo `cpu`/`memory` y
  esos valores se pre-rellenan en la creación.
- **Modificar** `agent-lifecycle` («Agent list container controls»): el reinicio (fila y
  masivo) SHALL no requerir cuota, igual que la parada; solo los arranques (fila y masivo)
  la exigen y reportan los que no quepan.
- **Fuera de alcance** (cambio separado): la gestión de plantillas sin UI web/iOS, los
  enlaces rotos del README y el resto de desviaciones menores de la auditoría.

## Capabilities

### New Capabilities

(ninguno — el área ya existe como capacidad)

### Modified Capabilities

- `agent-lifecycle`: «Per-agent resource limits» (detalles de definición, validación,
  aplicación y visibilidad) y «Agent list container controls» (reinicio sin cuota).

## Impact

- BD: migración de columnas `cpu` (decimal, nullable) y `memory` (string, nullable) en `agents`.
- Web: vista avanzada de configuración (inputs CPU/memoria + guardado con recreación del
  contenedor si cambian), formulario de creación (valores de plantilla pre-rellenados),
  ficha del agente (límites visibles).
- API v1: `agente.cpu`/`agente.memory` en store/update/show/index; validación de entrada.
- App iOS: DTO del agente con `cpu`/`memory`, hoja de ajustes con inputs, payload de updates.
- `AgentManager`/`DockerClient`: argumentos `--cpus`/`--memory` en `docker create`.
- Tests de PHP y (donde aplique) de iOS actualizados; documentación actualizada.
