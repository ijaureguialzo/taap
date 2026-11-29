# Spec Delta

## ADDED Requirements

### Requirement: Stable agent slug
Cada agente SHALL tener un slug global único, derivado de su nombre en la creación y estable: el slug no cambia al renombrar y los agentes existentes reciben uno en el backfill determinista. El nombre SHALL ser display puro (dos agentes pueden compartirlo).

#### Scenario: Same name across users
- **WHEN** dos usuarios distintos crean un agente con el mismo nombre
- **THEN** ambos agentes se crean, con slugs distintos, y ninguna validación rechaza la creación

#### Scenario: Rename keeps slug
- **WHEN** el dueño renombra un agente
- **THEN** el slug del agente permanece igual y los contenedores existen sin cambios

#### Scenario: Backfill assigns slugs deterministically
- **WHEN** la migración se ejecuta sobre agentes existentes
- **THEN** cada agente existente recibe un slug único (`<nombre>`, `<nombre>-2`, …) en orden de id y las consultas reflejan los slugs asignados

#### Scenario: Slug visible in API payload
- **WHEN** la API devuelve un agente (index o show)
- **THEN** el payload incluye el slug estable del agente

## MODIFIED Requirements

### Requirement: Agent creation
El sistema SHALL permitir a cualquier usuario autenticado crear un agente especificando: un nombre de visualización libre, un runtime del registro, un directorio de trabajo (workspace), un modelo, el conjunto de servidores MCP conectados, el acceso a Internet y los límites de recursos. El sistema SHALL arrancar el contenedor del agente tras su creación.

#### Scenario: Successful creation
- **WHEN** un usuario crea un agente con parámetros válidos
- **THEN** el sistema crea el agente, arranca su contenedor y el agente aparece en la lista del usuario con estado «starting» que evoluciona a «idle»

#### Scenario: Duplicate name
- **WHEN** un usuario crea un agente con un nombre ya usado por uno de sus agentes u otro usuario
- **THEN** el sistema crea el agente igualmente: el nombre es libre y el slug se desambigua automáticamente con un sufijo numérico
