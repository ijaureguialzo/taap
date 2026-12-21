# Spec Delta

## MODIFIED Requirements

### Requirement: Agent creation
El sistema SHALL permitir a cualquier usuario autenticado crear un agente especificando nombre, un runtime habilitado del registro, workspace, modelo, servidores MCP, acceso a Internet y límites de recursos. El servidor SHALL rechazar runtimes deshabilitados y arrancar el contenedor tras una creación válida.

#### Scenario: Successful creation
- **WHEN** un usuario crea un agente con parámetros válidos y un runtime habilitado
- **THEN** el sistema crea el agente, arranca su contenedor y aparece en la lista del usuario con estado «starting» que evoluciona a «idle»

#### Scenario: Disabled runtime rejected
- **GIVEN** un runtime deshabilitado en los ajustes del sistema
- **WHEN** un usuario intenta crear un agente con ese runtime desde cualquier cliente o mediante la API
- **THEN** el servidor rechaza la creación con un error claro y no crea ni provisiona el agente

#### Scenario: Runtime disabled while the form is open
- **GIVEN** un formulario de creación abierto con un runtime seleccionado
- **WHEN** un administrador deshabilita ese runtime antes del envío y el usuario intenta confirmar
- **THEN** el servidor rechaza la creación y el agente no queda persistido

#### Scenario: No runtimes enabled
- **GIVEN** que todos los runtimes están deshabilitados
- **WHEN** un usuario abre la creación de agentes
- **THEN** no hay runtimes seleccionables, la creación queda deshabilitada y se muestra una explicación

#### Scenario: Duplicate name
- **WHEN** un usuario crea un agente con un nombre ya usado por uno de sus agentes u otro usuario
- **THEN** el sistema crea el agente igualmente si el runtime está habilitado y desambigua el slug con un sufijo numérico

### Requirement: Agent templates
El sistema SHALL permitir gestionar plantillas de agente y ofrecerlas en la creación web e iOS solo cuando su runtime esté habilitado. Las plantillas deshabilitadas SHALL conservarse. Las validaciones de creación SHALL aplicarse también al usar una plantilla.

#### Scenario: Create from template
- **WHEN** un usuario abre la creación y selecciona una plantilla cuyo runtime está habilitado
- **THEN** el formulario se rellena con sus valores y el usuario puede confirmar o modificar antes de crear

#### Scenario: Template with disabled runtime hidden
- **GIVEN** una plantilla cuyo runtime está deshabilitado
- **WHEN** un usuario abre un selector de plantillas en la creación de agentes
- **THEN** esa plantilla no aparece, pero sigue almacenada

#### Scenario: Template runtime reenabled
- **GIVEN** una plantilla oculta porque su runtime estaba deshabilitado
- **WHEN** un administrador vuelve a habilitar ese runtime y el usuario reabre la creación
- **THEN** la plantilla vuelve a aparecer y puede aplicarse

#### Scenario: Template disabled while the form is open
- **GIVEN** una plantilla disponible en un formulario abierto
- **WHEN** su runtime se deshabilita antes de aplicarla o confirmar la creación
- **THEN** el sistema impide crear con ella y muestra un error claro sin borrar la plantilla

#### Scenario: Modify from template
- **WHEN** el usuario modifica un campo pre-relleno y crea el agente con un runtime habilitado
- **THEN** el agente se crea con los valores modificados

#### Scenario: Template validation
- **WHEN** el usuario crea una plantilla cuyo modelo es incompatible con el runtime elegido
- **THEN** la plantilla se rechaza con un error claro en el momento de la creación de la plantilla

#### Scenario: Template deletion
- **WHEN** el usuario borra una plantilla
- **THEN** la plantilla deja de estar disponible en el flujo de creación

## ADDED Requirements

### Requirement: Agentes existentes tras desactivar su runtime
La desactivación de un runtime SHALL afectar únicamente a nuevas creaciones. Los agentes existentes SHALL conservar su runtime y todas sus operaciones de ciclo de vida y configuración.

#### Scenario: Editar un agente con runtime desactivado
- **GIVEN** un agente existente cuyo runtime ha sido deshabilitado
- **WHEN** su propietario cambia el modelo u otra configuración y guarda
- **THEN** el cambio se aplica con las reglas habituales y el runtime permanece inmutable

#### Scenario: Operar un agente con runtime desactivado
- **GIVEN** un agente existente cuyo runtime ha sido deshabilitado
- **WHEN** el usuario lo lista, conversa con él, lo detiene, lo arranca o lo reinicia
- **THEN** esas operaciones siguen disponibles con el mismo comportamiento que antes de la desactivación
