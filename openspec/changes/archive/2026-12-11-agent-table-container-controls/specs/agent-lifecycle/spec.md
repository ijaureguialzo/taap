# Spec Delta

## ADDED Requirements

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

#### Scenario: Restart disabled without container
- **WHEN** el agente de una fila no tiene contenedor
- **THEN** el botón «Reiniciar» de la fila está deshabilitado

#### Scenario: Non-admins only act on their own agents
- **WHEN** un usuario no admin abre la tabla
- **THEN** la lista contiene solo sus propios agentes y todos los controles de su tabla operan exclusivamente sobre ellos

### Requirement: Row checkbox selection in the agent list
La tabla principal de agentes SHALL mostrar un checkbox al comienzo de cada fila (antes de «Nombre») para seleccionar o deseleccionar el agente de esa fila. Los no admins solo SHALL poder seleccionar sus propios agentes.

#### Scenario: Toggle a row checkbox
- **WHEN** un usuario pulsa el checkbox de una fila
- **THEN** el agente de esa fila queda seleccionado o deseleccionado y el pie refleja el nuevo contador de selección

### Requirement: Select all checkbox in the agent list header
La tabla principal de agentes SHALL incluir un checkbox «Seleccionar todos» en la fila de cabecera. «Seleccionar todos» SHALL seleccionar o deseleccionar todos los agentes que el filtro de búsqueda actual deja visibles para el usuario (todas las páginas), y SHALL mostrar estado indeterminado cuando solo una parte del conjunto seleccionable está seleccionada.

#### Scenario: Select all covers the filtered set
- **WHEN** la lista está paginada y un usuario activa el checkbox «Seleccionar todos»
- **THEN** todos los agentes que el filtro actual deja visibles (incluidos los de páginas no mostradas) quedan seleccionados

#### Scenario: Partial selection shows indeterminate state
- **WHEN** solo una parte del conjunto seleccionable está seleccionada
- **THEN** el checkbox de cabecera muestra estado indeterminado (no «marcado»)

### Requirement: Selection persistence and pruning
La selección de la tabla de agentes SHALL persistir al cambiar de página, y SHALL quedar podada automáticamente a los ids que siguen siendo visibles cuando el filtro de búsqueda cambia. La selección SHALL operar solo sobre agentes del alcance del usuario (no admins: sus propios agentes).

#### Scenario: Selection persists across pagination
- **WHEN** un usuario selecciona agentes en una página y navega a otra página
- **THEN** la selección persiste y los botones masivos siguen operando sobre los agentes seleccionados

#### Scenario: Search filter prunes the selection
- **WHEN** un usuario cambia el filtro de búsqueda a otro valor
- **THEN** la selección queda reducida a los agentes que siguen apareciendo con el nuevo filtro

### Requirement: Bulk container controls in the agent list footer
La tabla principal de agentes SHALL incluir una fila final (pie de tabla) con tres botones — «Iniciar seleccionados», «Parar seleccionados» y «Reiniciar seleccionados» — aplicados solo a los agentes seleccionados. Los botones masivos SHALL estar deshabilitados mientras no haya ningún agente seleccionado. Los arranques (por fila y masivos) SHALL respetar la cuota de agentes en ejecución y SHALL reportar los que no quepan; las operaciones de parada y reinicio SHALL no requerir cuota.

#### Scenario: Bulk start inside quota
- **WHEN** un usuario pulsa «Iniciar seleccionados» y la cuota permite arrancar todos los agentes seleccionados no en ejecución
- **THEN** todos esos agentes arrancan y la lista refleja su estado

#### Scenario: Bulk start exceeds quota
- **WHEN** un usuario pulsa «Iniciar seleccionados» y la cuota solo permite un subconjunto de los agentes seleccionados no en ejecución
- **THEN** se arrancan tantos agentes como quepan, el resto permanece detenido y el sistema reporta cuántos se arrancaron y cuántos se omitieron por cuota

#### Scenario: Bulk stop
- **WHEN** un usuario pulsa «Parar seleccionados» con al menos un agente seleccionado en ejecución
- **THEN** los agentes seleccionados en ejecución quedan detenidos

#### Scenario: Bulk restart
- **WHEN** un usuario pulsa «Reiniciar seleccionados»
- **THEN** los agentes seleccionados con contenedor quedan reiniciados

#### Scenario: Bulk actions operate on the selected subset only
- **WHEN** un usuario tiene un subconjunto de agentes seleccionados
- **THEN** la operación masiva se aplica solo a esos agentes, incluidos los de páginas no mostradas

#### Scenario: Bulk buttons disabled without selection
- **WHEN** no hay ningún agente seleccionado
- **THEN** los tres botones masivos están deshabilitados
