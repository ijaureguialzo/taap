# Design

## Context

`AgentRuntime::supported()` deriva los cinco runtimes del registro `taap.runtimes` y actualmente se usa tanto para crear agentes como para validar compatibilidad de modelos. La web crea mediante Livewire; iOS obtiene el picker de `GET /api/v1/runtimes` y crea mediante la API. En ambos clientes el runtime queda inmutable tras la creación. Las plantillas persisten un runtime y se ofrecen al crear.

`App\Support\Settings` ya resuelve valores ausentes sin depender de filas iniciales en la tabla `settings`. La página administrativa de ajustes tiene acciones de guardado que también pueden validar modelos o encolar re-embedding.

## Goals / Non-Goals

**Goals:**

- Mantener una única interpretación de “soportado” y otra de “habilitado para crear”.
- Aplicar la disponibilidad en servidor y dejar que iOS herede la lista sin desplegar una versión nueva.
- Conservar la gestión de agentes y plantillas existentes.
- Hacer que los runtimes incorporados en el futuro estén habilitados por defecto.

**Non-Goals:**

- Convertir agentes entre runtimes ni modificar sus datos, contenedores o sesiones.
- Cambiar el CRUD de plantillas o impedir guardar plantillas de runtimes desactivados.
- Filtrar el catálogo de modelos por la disponibilidad administrativa.
- Añadir una tabla o una dependencia externa.

## Decisions

### D1. Persistir desactivados, no habilitados

Guardar en `settings` una clave `agents.disabled_runtimes` con una lista JSON de identificadores. Una clave ausente equivale a `[]`; los habilitados se calculan como `AgentRuntime::supported()` menos los desactivados.

`Settings` encapsulará lectura, escritura y cálculo. Al guardar se validarán los identificadores contra el registro y al leer se ignorarán valores desconocidos o una estructura JSON inválida, de modo que nunca oculten runtimes válidos ni introduzcan valores nuevos.

**Alternativa:** persistir habilitados. Se descarta porque una selección guardada antes de añadir un runtime lo dejaría desactivado implícitamente y exigiría migraciones o lógica adicional.

### D2. Mantener intacto el registro soportado

`AgentRuntime::supported()` seguirá devolviendo todos los runtimes registrados. La disponibilidad se consultará mediante los métodos específicos de `Settings`, sin convertir el enum en una consulta a base de datos.

`ModelController@index`, `AgentController@update`, la configuración web y los adaptadores continuarán usando el runtime soportado actual del agente. Solo los puntos de creación y el catálogo de runtimes para clientes usarán la lista habilitada.

**Alternativa:** hacer que `supported()` devuelva únicamente habilitados. Se descarta porque impediría filtrar modelos y validar actualizaciones de agentes existentes con runtimes desactivados.

### D3. Guardado administrativo independiente

La nueva tarjeta generará checkboxes desde el registro y tendrá una acción de guardado propia. Su validación aceptará arrays vacíos y rechazará identificadores ajenos al registro.

No se reutilizará el guardado del curador y las bases de conocimiento: un ajuste de disponibilidad no debe quedar bloqueado por esos modelos ni disparar re-embedding. Se añadirán textos en castellano, inglés y euskera.

### D4. Cerrar la creación en todos los puntos de entrada

- `RuntimeController@index` serializará la lista habilitada con el mismo formato de respuesta.
- `AgentController@store` validará contra habilitados antes de persistir o provisionar.
- El componente web de creación usará habilitados tanto para las opciones como para la validación final.
- La selección inicial se recalculará si el valor actual ya no está habilitado. El estado sin runtimes usará una selección nula y una lista de modelos vacía, evitando resolver un runtime vacío.
- Un envío con un runtime deshabilitado después de abrir el formulario devolverá error de validación; no se creará una fila parcial.

El contrato de error será el habitual de validación (HTTP 422 en API y error asociado al campo runtime en Livewire).

### D5. Filtrar plantillas sin cambiar su persistencia

La web consultará solo plantillas del propietario cuyo runtime esté habilitado y volverá a comprobarlo al aplicar una plantilla, cubriendo formularios obsoletos o llamadas directas al componente.

iOS filtrará la respuesta del CRUD de plantillas usando los identificadores habilitados recibidos del servicio y repetirá la comprobación antes de aplicar una selección previa. `TemplateController` y `TemplateValidator` conservarán el registro completo como regla de validación: crear o editar una plantilla no equivale a crear un agente.

### D6. Estado vacío explícito en clientes

Cuando no haya habilitados, la web y iOS mostrarán que no hay runtimes disponibles y que un administrador debe habilitarlos. La acción de crear quedará deshabilitada. iOS no usará un fallback hardcodeado: una lista vacía válida se distinguirá de un error de carga, que conservará su mensaje actual.

### D7. Pruebas por contrato

Las pruebas cubrirán el default sin clave, persistencia y validación del ajuste, API filtrada, rechazo de creación web/API, plantillas ocultas y reactivadas, estado vacío y edición/filtrado de modelos de agentes existentes. Las pruebas existentes que asumen cinco runtimes visibles seguirán usando el default y se añadirán casos explícitos con disponibilidad modificada.

## Risks / Trade-offs

- [Un cliente antiguo interpreta la lista como el registro completo] → El endpoint se define específicamente como catálogo de creación; el registro interno y los filtros de modelos conservan todos los soportados.
- [Un formulario abierto conserva un runtime o plantilla ya deshabilitado] → Validación final en servidor y comprobación al aplicar plantillas.
- [La selección vacía provoca errores al calcular modelos compatibles] → Representar ausencia de runtime explícitamente y omitir la consulta de compatibilidad en ese estado.
- [Un valor persistido contiene un runtime retirado del registro] → Intersección defensiva con `supported()` en cada lectura.
- [Desactivar todos impide crear cualquier agente] → Es una decisión administrativa válida; los clientes muestran una explicación y los agentes existentes siguen operativos.

## Migration Plan

No se requiere migración de esquema ni backfill. Al desplegar, la ausencia de la clave mantiene habilitados los cinco runtimes y preserva el comportamiento previo hasta que un administrador guarde cambios.

Para revertir, se retira el filtrado y la sección administrativa; la clave puede permanecer en `settings` sin efecto. Una restauración posterior recupera la selección guardada.
