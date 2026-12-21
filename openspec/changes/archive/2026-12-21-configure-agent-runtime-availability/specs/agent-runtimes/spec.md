# Spec Delta

## MODIFIED Requirements

### Requirement: Runtime registry
El sistema SHALL mantener un registro de runtimes soportados con nombre, versión, imagen y capacidades. Esta versión SHALL incluir `pi`, `hermes`, `claude`, `codex` y `opencode`. El registro SHALL ser la fuente de verdad del soporte; los formularios SHALL ofrecer solo su subconjunto habilitado.

#### Scenario: Choose runtime at creation
- **WHEN** un usuario crea un nuevo agente
- **THEN** la selección ofrece exactamente los runtimes del registro que están habilitados en los ajustes del sistema

#### Scenario: Runtime desactivado
- **WHEN** un administrador desactiva un runtime del registro
- **THEN** ese runtime deja de ofrecerse al crear agentes, pero conserva su entrada, imagen, adaptador y capacidades en el registro

### Requirement: Registro expuesto a los clientes
El sistema SHALL exponer a los clientes la lista de runtimes habilitados para crear agentes, cada uno con identificador, nombre y formatos de alambre. La lista SHALL proceder del registro filtrado por la disponibilidad global.

#### Scenario: Un cliente consulta los runtimes
- **WHEN** un cliente autenticado consulta la lista de runtimes por la API
- **THEN** recibe exactamente los runtimes habilitados con identificador, etiqueta y formatos

#### Scenario: Runtime desactivado no expuesto para creación
- **GIVEN** un runtime desactivado en los ajustes del sistema
- **WHEN** un cliente consulta la lista de runtimes
- **THEN** ese runtime no aparece en la respuesta

#### Scenario: Runtime nuevo en el registro
- **WHEN** un runtime se añade al registro y queda habilitado por defecto
- **THEN** aparece en la lista que la API expone, sin cambios adicionales en los clientes

## ADDED Requirements

### Requirement: Compatibilidad con runtimes desactivados
El sistema SHALL seguir aceptando cualquier runtime soportado al consultar compatibilidad de modelos o gestionar agentes persistidos, aunque ese runtime esté deshabilitado para nuevas creaciones.

#### Scenario: Modelos de un agente con runtime desactivado
- **GIVEN** un agente existente cuyo runtime ha sido desactivado para nuevas creaciones
- **WHEN** un cliente consulta los modelos compatibles con el runtime de ese agente
- **THEN** la API acepta el filtro y devuelve los modelos compatibles con ese runtime

#### Scenario: Runtime desconocido
- **WHEN** un cliente consulta compatibilidad usando un identificador ausente del registro
- **THEN** la API rechaza el filtro como runtime no soportado
