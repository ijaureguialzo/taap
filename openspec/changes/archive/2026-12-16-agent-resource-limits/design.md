# Design

## Context

Ver proposal.md — Why. Estado actual: `agents` no tiene columnas de límites; `.openspec.yaml` de specs
(`agent-lifecycle`, «Per-agent resource limits» y «Agent list container controls») ya describe el
comportamiento deseado pero es incumplido por el código. Los límites usados por las plantillas existen
(`agent_templates.cpu` decimal, `.memory` string) pero nunca se aplican al agente creado desde una plantilla.

Restricciones del estado actual que influyen en la forma de la solución:

- Los mounts, la política de restart y la config renderizada son spec inmutable post-create: cualquier
  cambio a nivel de spec (mounts, restart policy, límites) exige recrear el contenedor (`docker create`
  nuevo). La sesión del agente vive en el volumen y se reanuda en la recreación.
- `restart()` decide recrear vía `needsMountRecreate()` (mounts + política de restart). Ese punto es el
  lugar natural para que un cambio de límites dispare la recreación sin ningún otro cambio.
- `DockerClient::createContainer()` solo pasa lo que el spec declara: añadir `--cpus`/`--memory` es un
  paso más en el mismo método.
- La web usa Livewire (controla creación `Agents/Create`, configuración avanzada `Agents/Settings`,
  ficha `Agents/Detail`); la API v1 (`AgentController`) valida y serializa el payload; la app iOS tiene
  `AgentDTO`/`AgentUpdate` en `Dtos.swift` y hojas de ajustes/creación.

## Goals / Non-Goals

**Goals:**

- Límites de CPU y memoria por agente, opcionales (null = ilimitado), aplicados al contenedor vía
  `docker create` (`--cpus`, `--memory`).
- Misma fuente de verdad (el modelo `Agent`), mismas validaciones en web, API v1 y app iOS.
- Visibilidad en los detalles del agente (web, API y iOS).
- Reinicio (fila y masivo) sin exigir cuota, alineado con la spec.
- Plantillas: `cpu`/`memory` pre-rellenados y aplicados al crearse el agente.

**Non-Goals:**

- Que las plantillas ganen un editor de gestión en la web/iOS (cambio separado).
- Límites en memoria del sistema (PHP/CLI) o quotas de disco.
- Cambio de la regla de arranque/cuota (los arranques siguen exigiéndola).

## Decisions

### 1. Columnas `agents.cpu` y `agents.memory`

- `cpu`: `decimal(5,2)` nullable, espejo de `agent_templates.cpu`.
- `memory`: `string(32)` nullable, espejo de `agent_templates.memory`; formato de Docker
  (`512m`, `1g`, `1024k`, `512mb`, `1gb`). El CLI de Docker lo entiende tal cual → evita una capa de
  conversión bytes↔cadena y una vía extra de bugs.
- Alternativas consideradas: columna `memory_bytes` (eliminación de ambigüedad a la lectura) —
  descartada por complejidad innecesaria: la cadena se lee tal cual se escribe y se valida con regex.

### 2. Validación en el guardado

- CPU: `nullable|numeric|min:0|max:32` (mismo tope que las plantillas, 32 núcleos).
- Memory: `nullable|string|max:32` + regex `/^\d+(\.\d+)?(b|kb|mb|gb|kib|mib|gib)$/i`.
- Consistencia: la misma regla en web (Settings + Create), API v1 (store/update) e iOS (payload de
  creación/actualización; servidor sigue aplicando la regla en todo caso).

### 3. Recreación al cambiar límites

- Extender `needsMountRecreate()` (comparación actual de mounts + restart policy) con límites: lee
  `docker inspect` (`HostConfig.NanoCpus` → CPU y `HostConfig.Memory` → memoria) y compara contra la
  spec esperada. Si difieren → recrear. Así, web (BridgeApplyConfig → applyConfig → restart), API
  (mismos caminos) y reconcile (arranque del agente) absorben automáticamente la comparación.
- Alternativa descartada: reaccionar solo en el handler del guardado — funciona pero duplica la regla
  y deja fuera el arranque/reconcile cuando el contenedor deje de reflejar la DB.

### 4. Visibilidad

- Web ficha del agente: fila «Límites» (`CPU 2 · MEM 1G`, `—` si null).
- API payload: campos `cpu` y `memory` en index/show/update/store.
- iOS: `AgentDTO` y `AgentUpdate`; hoja de ajustes con dos inputs; ficha del agente
  muestra ambos.

### 5. Arranque/recreación (no spec)

- `AgentManager::specFor()` añade `'cpu'`/`'memory'`; `DockerClient::createContainer()` añade los
  flags. El provision (agente nuevo) los aplica automáticamente.

### 6. Plantillas

- El web create aplica los límites de la plantilla seleccionada (pre-relleno modificable por el
  usuario) y los guarda en el agente → se aplican en `provision()`.
- iOS: el picker de plantilla de `NewAgentSheet` pre-rellena CPU/memoria igual que runtime/modelo/Internet.

### 7. Reinicio sin cuota

- `Index::restartAgent()` y `Index::restartSelected()` dejan de llamar a `assertQuota()` (igual que
  `stopAgent()`/`stopSelected()`). Los arranques (fila y masivo) siguen exigiéndola y reportan los
  omitidos por cuota.

## Risks / Trade-offs

- [docker inspect no disponible (modo test/sin daemon)] → la comparación de límites falla a «no recrear»
  (degradación segura: el valor se mantiene en la DB; el próximo restart explícito decide). Igual que
  la comparación de mounts, que se protege con «no recrear si el inspect falla».
- [Formato de memoria ambiguo (mes vs bytes vs GB)] → la regex ya excluye valores no válidos en el
  guardado; la recreación con `--memory` es atómica en docker create.
- [Cambios de límites rechazan agentes nuevos al provisionar si la imagen no tiene límites] → no hay:
  los flags son aplicables a cualquier imagen (solo agregan restricciones).

## Migration Plan

1. Migración nueva (`agents`: `cpu`, `memory` nullable). Backfill no necesario (null = ilimitado).
2. Modelo + `specFor()` + `DockerClient`.
3. API v1 (payload + store/update + validaciones).
4. Web: creación (plantilla → modelo) + ajustes avanzados (inputs + guardado con recreación) + ficha.
5. iOS: DTOs + ajustes + creación (plantilla) + ficha.
6. Reinicio sin cuota en fila y masivo.
7. Tests de PHP (unit + feature) y actualización de docs/i18n (claves no nuevas si se reutilizan).

Rollback: revertir código; las columnas se quedan pero no afectan (null = sin límite).

## Open Questions

- Ninguna que cambie el spec o el diseño. (La iOS ya no cambia el runtime; los detalles finos de los
  inputs van en tasks.)
