# Spec Delta

## ADDED Requirements

### Requirement: Resource limits editable across surfaces
El usuario SHALL poder definir los límites de CPU (decimal, rango [0, 32]) y de memoria (cadena con formato de Docker, p. ej. `512m` o `1g`) del agente en la vista avanzada de configuración web, en la creación de agentes (valores de la plantilla seleccionada pre-rellenados y modificables), en la API v1 y en la app iOS. Los límites son opcionales (null = sin límite).

#### Scenario: API payload carries limits
- **WHEN** un cliente llama a la API v1 de actualización del agente con `cpu` y `memory`
- **THEN** los valores quedan persistidos y el payload del agente los incluye

#### Scenario: Editable on the advanced web page
- **WHEN** un usuario modifica el límite de memoria en la vista avanzada de configuración web y guarda
- **THEN** el agente queda con ese límite y la ficha del agente lo muestra

#### Scenario: Editable on iOS
- **WHEN** un usuario modifica los límites de CPU y memoria en la hoja de ajustes de la app iOS y guarda
- **THEN** el agente queda reconfigurado con los nuevos límites

#### Scenario: Limits pre-filled from a template
- **WHEN** un usuario aplica una plantilla con `cpu` y `memory` en la creación de un agente
- **THEN** el formulario se rellena con esos valores y el agente se crea con los valores modificados

### Requirement: Resource limits validated on save
La validación SHALL rechazar con un error claro los valores de límite fuera de rango (CPU en [0, 32]) o con formato inválido (memoria) y SHALL no aplicar cambios parciales.

#### Scenario: Invalid limits rejected
- **WHEN** un usuario guarda un límite de CPU fuera de [0, 32] o una memoria con formato inválido
- **THEN** el guardado se rechaza con un error claro y el agente queda sin cambios

### Requirement: Resource limits applied on save
Guardar límites modificados SHALL reconfigurar el contenedor del agente (recreación, sin perder la sesión persistida) y SHALL hacer visibles los límites en los detalles del agente (ficha web, payload de la API v1 y app iOS).

#### Scenario: Save triggers container recreation
- **WHEN** un usuario cambia el límite de CPU o de memoria y guarda en la vista avanzada de configuración web
- **THEN** el contenedor del agente se recrea con los nuevos límites y la sesión se reanuda

#### Scenario: Limits visible in web detail
- **WHEN** un usuario abre la ficha de un agente en la web
- **THEN** la ficha muestra el límite de CPU y el de memoria del agente (o «—» si no hay límite)

#### Scenario: Limits visible in iOS detail
- **WHEN** un usuario abre la ficha de un agente en la app iOS
- **THEN** la ficha muestra los límites de CPU y de memoria del agente

## MODIFIED Requirements

### Requirement: Per-agent resource limits
El usuario SHALL poder definir por agente límites de CPU y memoria que se aplicarán a su contenedor.

#### Scenario: Memory limit applied
- **WHEN** un usuario establece un límite de memoria y guarda el agente
- **THEN** el contenedor queda reconfigurado con el límite y el límite es visible en los detalles del agente

### Requirement: Agent list container controls
La tabla principal de agentes SHALL mostrar, en una nueva columna inmediatamente a la derecha de «Estado», un botón de alternancia «Arrancar»/«Detener» según el estado en vivo del agente y un botón «Reiniciar». Los controles operan sobre el contenedor del agente (misma semántica que la ficha) y son visibles a no admins y admins; los no admins operan solo sus propios agentes.

#### Scenario: Stop a running agent from the row
- **WHEN** un usuario observa una fila cuyo agente está en ejecución y pulsa «Detener»
- **THEN** el contenedor del agente se detiene y los clientes conectados ven la transición a «stopped» sin recargar

#### Scenario: Start a stopped agent from the row
- **WHEN** un usuario observa una fila cuyo agente está detenido y pulsa «Arrancar»
- **THEN** el contenedor arranca (re-provisión si falta) y el badge y el botón reflejan el nuevo estado

#### Scenario: Start refused by quota
- **WHEN** un usuario pulsa «Arrancar» en una fila y su cuota de agentes en ejecución está agotada
- **THEN** el arranque se rechaza con un mensaje de error visible y el agente permanece detenido

#### Scenario: Restart from the row
- **WHEN** un usuario pulsa «Reiniciar» en una fila cuyo agente tiene contenedor
- **THEN** el contenedor se reinicia y los clientes ven la transición a «starting» en vivo

#### Scenario: Restart does not require quota
- **WHEN** un usuario pulsa «Reiniciar» en una fila cuyo agente no está en ejecución y su cuota de agentes en ejecución está agotada
- **THEN** el reinicio procede sin exigir cuota y el agente se reinicia

#### Scenario: Restart disabled without container
- **WHEN** el agente de una fila no tiene contenedor
- **THEN** el botón «Reiniciar» de la fila está deshabilitado

#### Scenario: Non-admins only act on their own agents
- **WHEN** un usuario no admin abre la tabla
- **THEN** la lista contiene solo sus propios agentes y todos los controles de su tabla operan exclusivamente sobre ellos
