# Spec Delta

## ADDED Requirements

### Requirement: Row deletion action in the agent list
La tabla principal SHALL mostrar «Eliminar» en cada fila. Todo usuario SHALL poder borrar sus agentes y el admin cualquiera, previa confirmación explícita. El servidor SHALL impedir el borrado fuera de ese alcance y aplicar la limpieza irreversible habitual.

#### Scenario: User deletes an own agent from the row
- **WHEN** un usuario pulsa «Eliminar» en una fila propia y confirma
- **THEN** el contenedor y el área persistente se eliminan y el agente desaparece de la lista

#### Scenario: Admin deletes another user's agent from the row
- **WHEN** un admin confirma el borrado de la fila de un agente ajeno
- **THEN** el agente queda eliminado y se registra una entrada `agent.destroyed` para ese agente

#### Scenario: Non-admin attempts to delete another user's agent
- **WHEN** un usuario no admin intenta invocar el borrado sobre el id de un agente ajeno
- **THEN** el servidor rechaza la operación sin borrar el agente ni sus recursos

### Requirement: Accurate deletion confirmation
Las confirmaciones web de borrado de agentes SHALL indicar que se eliminan el agente, su contenedor y su área persistente, y SHALL NOT afirmar que la conversación se conserva.

#### Scenario: Individual deletion warning
- **WHEN** un usuario abre la confirmación de borrado desde la lista o desde la configuración avanzada
- **THEN** el aviso describe la pérdida del área persistente antes de permitir confirmar

#### Scenario: Bulk deletion warning
- **WHEN** un usuario abre la confirmación de «Eliminar seleccionados»
- **THEN** el aviso indica cuántos agentes se borrarán y advierte de la pérdida de sus áreas persistentes

### Requirement: Agent list state after deletion
Tras borrar desde la lista, el sistema SHALL retirar de la selección los agentes eliminados, conservar seleccionados los que fallaron y evitar dejar una página vacía fuera de rango.

#### Scenario: Partial bulk deletion failure
- **WHEN** una selección contiene agentes que se borran y otros cuyo borrado falla
- **THEN** los eliminados desaparecen de la lista y de la selección, y los fallidos permanecen seleccionados para poder reintentar

#### Scenario: Last agent on a page is deleted
- **WHEN** el borrado deja sin elementos la página actual y existen agentes en páginas anteriores
- **THEN** la lista vuelve a una página válida con resultados

## MODIFIED Requirements

### Requirement: Bulk container controls in the agent list footer
La tabla principal SHALL incluir un pie con «Iniciar seleccionados», «Parar seleccionados», «Reiniciar seleccionados» y «Eliminar seleccionados». Los cuatro SHALL estar deshabilitados sin selección. Los arranques SHALL respetar la cuota; parada, reinicio y borrado SHALL no requerirla. El borrado SHALL exigir confirmación, continuar tras fallos individuales y resumir eliminados y fallidos.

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

#### Scenario: Bulk deletion requires confirmation
- **WHEN** un usuario pulsa «Eliminar seleccionados» con agentes seleccionados en una o varias páginas
- **THEN** no se borra ninguno hasta que confirma el aviso con el número de agentes y la pérdida de datos persistentes

#### Scenario: Bulk deletion cancelled
- **WHEN** un usuario cancela la confirmación de «Eliminar seleccionados»
- **THEN** todos los agentes y sus recursos permanecen intactos

#### Scenario: Bulk deletion continues after an individual failure
- **WHEN** el borrado de un agente seleccionado falla y quedan otros por procesar
- **THEN** el sistema continúa con los restantes y muestra un resumen con los totales de eliminados y fallidos

#### Scenario: Admin bulk deletion audit
- **WHEN** un admin borra varios agentes mediante «Eliminar seleccionados»
- **THEN** se registra una entrada `agent.destroyed` por cada agente eliminado y ninguna por los que fallaron

#### Scenario: Non-admin bulk deletion is limited to owned agents
- **WHEN** un usuario no admin intenta incluir un agente ajeno en la selección enviada al servidor
- **THEN** ese agente no se borra y la operación solo se aplica a los agentes propios válidos

#### Scenario: Bulk buttons disabled without selection
- **WHEN** no hay ningún agente seleccionado
- **THEN** los cuatro botones masivos están deshabilitados
