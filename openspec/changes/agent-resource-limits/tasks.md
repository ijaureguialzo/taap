# Tasks

## 1. Modelo y migración

- [x] 1.1 Crear una migración nueva añadiendo `cpu` (decimal(5,2) nullable) y `memory` (string(32) nullable) a `agents`; verificar que `php artisan migrate:fresh` corre sin error y que las tablas existentes siguen con nullables
- [x] 1.2 Añadir `cpu` y `memory` a fillable/casts de `App\Models\Agent` (float / string); verificar con el test unitario del modelo/slug que el modelo puede crear agentes con límites y que los payloads incluyen ambos campos

## 2. Orquestador: `docker create` con límites

- [x] 2.1 Extender `AgentManager::specFor()` con `'cpu'`/`'memory'` y hacer que `DockerClient::createContainer()` añada `--cpus` y `--memory` cuando el spec los declara; verificar que el spec generado incluye ambos flags (unit test del builder o inspect del spec)
- [x] 2.2 Extender `needsMountRecreate()` para comparar límites actuales (`docker inspect` → `HostConfig.NanoCpus` → CPU y `HostConfig.Memory` → memoria) contra la spec esperada (null = sin límite); verificar con test: límites sin cambios → no recrear; límites distintos → recrear
- [x] 2.3 Asegurarse de que `AgentManager::start()`/`provision()` ya aplican los límites (vía specFor); verificar que el payload del `docker ps`/inspect de un agente creado con límites lo refleja

## 3. API v1

- [x] 3.1 Incluir `cpu` y `memory` en el payload de index/show/update/store (`AgentController::payload()`); verificar con test de feature que el payload los contiene
- [x] 3.2 Añadir validación en el store y update (`cpu`: numeric min:0 max:32; `memory`: regex de formato Docker, p. ej. `512m`/`1g`/`1024k`); verificar que los valores inválidos responden 422 con mensaje claro
- [x] 3.3 Al guardar límites modificados (update), reconfigurar el contenedor vía `restart()`/`needsMountRecreate()`; verificar que el cambio de límite recrea el contenedor y que el payload vuelve con los valores nuevos
- [x] 3.4 Tests: actualizar los tests de feature de `AgentController` (index/show/store/update) y añadir casos de 422 para CPU/memoria inválidos

## 4. Web

- [x] 4.1 Vista avanzada de configuración (`Agents/Settings`): inputs de CPU y memoria (placeholder/hint), validación en guardado y recreación del contenedor cuando cambian (mismo patrón que auto_restart: `BridgeApplyConfig`/restart); verificar con test de la vista avanzada que el guardado refleja los nuevos límites y que la recreación llama a `BridgeApplyConfig`
- [x] 4.2 Formulario de creación (`Agents/Create`): inputs de CPU y memoria opcionales; al aplicar una plantilla, pre-rellenar `cpu`/`memory` desde la plantilla; verificar con test que la creación con plantilla persiste los límites y que la recreación los aplica
- [x] 4.3 Ficha del agente (`Detail`): fila «Límites» con `CPU n · MEM X` (o «—» si null); verificar con test del render de la ficha
- [x] 4.4 i18n: añadir las claves de etiquetas (`agents.limits_cpu`, `agents.limits_memory`, unidades) en `lang/es`, `lang/en` y `lang/eu`; verificar con el test de localización que no faltan traducciones para las nuevas claves

## 5. iOS

- [x] 5.1 `Dtos.swift`: `AgentDTO` con `cpu` (Double?)/`memory` (String?) y `AgentUpdate` con el mismo formato (keys `cpu`/`memory`); verificar que el decodificar del payload con límites se parsea (test unitario existente de DTO o `xcodebuild test` del target iOS)
- [x] 5.2 `AgentSettingsSheet`: inputs para CPU y memoria (mismo rango/regex de la web), guardado vía API; verificar que el test unitario del sheet/ajustes lo cubre o que la compilación (`xcodebuild build`) pasa
- [x] 5.3 En la creación (`NewAgentSheet`): al aplicar una plantilla, pre-rellenar CPU y memoria desde la plantilla (valores modificables por el usuario); verificar con test/compilación
- [x] 5.4 Ficha del agente (`AgentDetailView`): mostrar los límites de CPU/memoria; verificar en compilación/preview

## 6. Reinicio sin cuota (fila y masivo)

- [x] 6.1 `Agents/Index::restartAgent()` y `restartSelected()` dejan de exigir cuota (igual que parada; los arranques siguen exigiéndola); verificar con tests de feature que: reiniciar un agente parado/detenido sin cuota no falla por cuota; arrancar un agente parado con cuota agotada sí falla

## 7. Documentación

- [x] 7.1 Actualizar la documentación afectada (p. ej. `docs/release-notes-*.md` o `docs/deployment.md` si aplica) y la nota sobre límites de recursos; verificar que el comando descrito corre tal como se documenta (o que la guía es fiel al código)

## Workflow follow-up

- Correr la suite completa (`php artisan test`) antes de archivar.
- Archivar el change (`openspec archive agent-resource-limits`) una vez que la revisión del proyecto lo permita.
