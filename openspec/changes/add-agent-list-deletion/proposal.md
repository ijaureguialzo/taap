# Proposal

## Why

La lista de agentes ya permite operar sobre filas y selecciones múltiples, pero obliga a entrar en la configuración avanzada de cada agente para borrarlo. Esto hace especialmente costosa la limpieza de varios agentes y deja fuera de la tabla una operación de ciclo de vida que ya existe en otras superficies.

## What Changes

- Añadir una acción «Eliminar» con confirmación explícita en cada fila de la tabla web de agentes.
- Añadir «Eliminar seleccionados» al pie de la tabla, deshabilitado cuando no haya selección y aplicado también a selecciones que abarquen varias páginas.
- Permitir que cada usuario borre únicamente sus propios agentes y que los administradores borren cualquier agente, validando el alcance en servidor.
- Reutilizar la terminación y el soft delete existentes, registrar una auditoría `agent.destroyed` por cada borrado realizado por un administrador y mostrar resultados comprensibles.
- Procesar el borrado masivo con mejor esfuerzo: continuar tras fallos individuales y resumir eliminados y fallidos.
- Actualizar la selección y la paginación tras borrar, las traducciones y las pruebas de la tabla.
- Aclarar en las confirmaciones de borrado que la operación elimina el área persistente, en coherencia con el comportamiento actual de `terminate()`.

## Capabilities

### New Capabilities

Ninguna.

### Modified Capabilities

- `agent-lifecycle`: amplía los controles de la lista web con borrado individual y masivo, su confirmación, autorización, tratamiento de errores y actualización de la selección.

## Impact

- Componente Livewire `App\Livewire\Agents\Index`, su vista Blade y las traducciones `es`, `en` y `eu`.
- Reutilización de `AgentManager::terminate()`, soft delete de `Agent` y `AuditLogger`; no se prevén migraciones ni dependencias nuevas.
- Limpieza de contenedores Docker, área persistente y tokens, con sincronización de egress según el flujo existente.
- Pruebas Feature de la tabla y del texto de confirmación existente en configuración avanzada.
- Sin cambios en los contratos de la API v1 ni en la aplicación iOS.
