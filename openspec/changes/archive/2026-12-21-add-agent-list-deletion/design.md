# Design

## Context

`Agents\Index` ya concentra la selección, el alcance por rol y las acciones de ciclo de vida por fila y masivas. El borrado existe en `Agents\Settings` y en la API: primero termina los recursos externos y después realiza el soft delete y, para admins, la auditoría dentro de una transacción. La confirmación web actual afirma conservar la conversación, pero el área persistente se elimina.

## Goals / Non-Goals

**Goals:**

- Extender el patrón actual de la tabla sin introducir otro contrato de borrado.
- Mantener la autorización en servidor y los efectos por agente independientes en un lote.
- Hacer que selección, paginación, mensajes y avisos reflejen el resultado real.

**Non-Goals:**

- No añadir borrado masivo a la API o a iOS.
- No introducir colas, restauración de agentes ni cambios de esquema.
- No refactorizar los flujos existentes de API y configuración avanzada, salvo sus textos de confirmación.

## Decisions

### D1. Extender `Agents\Index` con un helper de borrado por agente

Añadir acciones por fila y para seleccionados que compartan un helper privado. Este invocará `AgentManager::terminate()` y después una transacción con soft delete y auditoría admin, reproduciendo la semántica vigente.

Se descarta extraer ahora un servicio transversal: obligaría a migrar también API y configuración avanzada para obtener beneficio, ampliando el cambio sin alterar el comportamiento solicitado.

### D2. Resolver siempre los objetivos mediante las consultas con alcance

La acción por fila buscará el id en `scopedAgentsQuery()` y la masiva reutilizará `selectedAgents()`. Los ids enviados por el navegador no constituyen autorización; un agente ajeno se ignora sin invocar la terminación.

Se mantiene el comportamiento de las demás acciones de la tabla frente a una alternativa con endpoints HTTP o políticas nuevas, innecesarias para este componente Livewire.

### D3. Reutilizar la confirmación JavaScript delegada

Los botones llevarán `data-confirm`, con el nombre en el borrado individual y el número de seleccionados en el masivo. Un listener delegado en la vista cancelará el evento si el usuario rechaza el aviso.

Los textos `es`, `en` y `eu` describirán la pérdida del área persistente. También se corregirá `agents.delete_confirm` usado por configuración avanzada; no se afirmará que la conversación se conserva.

### D4. Aplicar mejor esfuerzo y aislar cada resultado

El lote recorrerá los agentes autorizados y capturará errores individualmente. Un fallo se registrará, incrementará el total de fallidos y no impedirá procesar los siguientes. La transacción de base de datos seguirá ejecutándose solo después de terminar correctamente los recursos del agente correspondiente.

No se intentará una transacción global: Docker y el sistema de archivos no participan en ella y una reversión de base de datos no restauraría esos recursos. El resumen distinguirá eliminados y fallidos.

### D5. Reconciliar el estado visual tras cada lote

Los ids eliminados se retirarán de `selected` y de `liveStatus`; los fallidos permanecerán seleccionados para reintentar. Tras al menos un borrado se volverá a la primera página para evitar una página fuera de rango. El botón masivo seguirá la misma regla de deshabilitado que los controles existentes.

Se prefieren selección conservadora y primera página frente a mantener ids eliminados o calcular manualmente la página anterior.

## Risks / Trade-offs

- [La confirmación del navegador puede eludirse] → La consulta con alcance en servidor vuelve a validar cada id antes de borrar.
- [`terminate()` puede fallar tras una limpieza externa parcial] → No se marca el agente como eliminado, se reporta el error y permanece seleccionado para inspección o reintento.
- [Un lote grande puede alargar la petición Livewire] → Se mantiene el patrón síncrono de las acciones masivas existentes; cada agente completado queda persistido y un reintento no selecciona de nuevo los eliminados.
- [Varios borrados sincronizan egress repetidamente] → Se conserva la encapsulación y seguridad del flujo actual en lugar de optimizar prematuramente el lote.

## Migration Plan

No hay migración de datos ni dependencias nuevas. El despliegue solo actualiza código y traducciones. Revertir el código retira los nuevos controles, pero no recupera agentes o datos ya eliminados, ya que el borrado es irreversible.
