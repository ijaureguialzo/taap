# Spec Delta

## MODIFIED Requirements

### Requirement: Creación de agentes desde la aplicación
La aplicación SHALL permitir crear agentes ofreciendo exactamente los runtimes habilitados por el servicio, consultados a la API, y filtrando modelos según el runtime elegido. SHALL descartar modelos incompatibles con aviso, restaurarlos al volver a un runtime compatible y ocultar plantillas no habilitadas.

#### Scenario: Runtimes desde el servicio
- **WHEN** un usuario abre el formulario de creación de agentes
- **THEN** el selector ofrece exactamente los runtimes habilitados que devuelve el servicio

#### Scenario: Runtime desactivado no seleccionable
- **GIVEN** un runtime desactivado por el administrador
- **WHEN** la aplicación carga el formulario de creación
- **THEN** ese runtime no aparece en el selector y no se usa como valor inicial

#### Scenario: Sin runtimes habilitados
- **GIVEN** que el servicio devuelve una lista de runtimes vacía porque todos están desactivados
- **WHEN** la aplicación abre la creación de agentes
- **THEN** muestra una explicación localizada y mantiene deshabilitada la acción de crear

#### Scenario: Plantilla con runtime desactivado
- **GIVEN** una plantilla del usuario cuyo runtime está desactivado
- **WHEN** la aplicación carga las plantillas y los runtimes para crear un agente
- **THEN** la plantilla se conserva en el servicio, pero no aparece en el selector de la creación

#### Scenario: Modelos filtrados por el runtime elegido
- **WHEN** el usuario elige un runtime habilitado de un solo formato en el formulario de creación
- **THEN** el selector de modelos ofrece únicamente los modelos de proveedores de ese formato

#### Scenario: Descarte con aviso al cambiar de runtime
- **WHEN** el usuario cambia a un runtime habilitado con el que el modelo seleccionado es incompatible
- **THEN** la aplicación descarta el modelo avisando al usuario y lo restaura si vuelve a un runtime compatible
