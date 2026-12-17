# Spec Delta

## ADDED Requirements

### Requirement: Decision model capability
El sistema SHALL admitir una capability `decision` en el catálogo de modelos. Un modelo con `decision` SHALL ser un modelo que acepta una entrada estructurada y solo devuelve una respuesta estructurada. La capability SHALL ser un marcador libre: sin restricción de proveedor y sin exclusión de la selección de agentes (misma disciplina que `vision`). El admin SHALL poder marcarla manualmente (UI y API) y el descubrimiento SHALL registrarla cuando el endpoint la reporta.

#### Scenario: Admin marks decision
- **WHEN** un administrador crea o edita un modelo marcando la capability «Decisión»
- **THEN** el modelo queda en el catálogo con la capability `decision` visible y sigue siendo seleccionable para agentes

#### Scenario: Decision models remain selectable for agents
- **WHEN** un usuario abre el selector de modelo de un agente
- **THEN** los modelos con capability `decision` aparecen junto a los demás modelos compatibles

#### Scenario: Discovery records decision
- **WHEN** el admin guarda o comprueba un proveedor cuyo endpoint devuelve para un modelo la señal estructurada de salida estructurada (`capabilities.structured_outputs.supported: true` en Anthropic, o `supported_parameters` con `response_format` en OpenAI-compatible)
- **THEN** el modelo — creado o ya existente — queda en el catálogo con la capability `decision`

## MODIFIED Requirements

### Requirement: Model list discovery
Para todo proveedor, cualquiera que sea el formato de su API (compatible con OpenAI o con Anthropic), el sistema SHALL obtener la lista de modelos desde la ruta de modelos del endpoint cuando el admin lo guarda o comprueba la conectividad, permitiendo al admin editar manualmente la lista obtenida.

#### Scenario: Auto-discovery
- **WHEN** el admin guarda un proveedor OpenAI-compatible
- **THEN** los modelos disponibles se pueblan desde el endpoint y el admin puede añadir o quitar modelos de la lista

#### Scenario: Auto-discovery Anthropic
- **WHEN** el admin guarda un proveedor de formato Anthropic con endpoint y clave válidos
- **THEN** los modelos disponibles se pueblan desde la ruta de modelos del endpoint Anthropic y el admin puede añadir o quitar modelos de la lista

#### Scenario: Comprobar la conectividad
- **WHEN** el admin pulsa «comprobar conectividad» de un proveedor cuyo endpoint responde con una lista de modelos válida
- **THEN** los modelos ausentes se crean en el catálogo y los existentes se actualizan de forma aditiva (capacidades detectadas y campos vacíos, sin eliminar ni sobrescribir valores curados), y el sistema lo muestra al admin distinguiendo entre modelos creados y modelos actualizados

### Requirement: Model discovery capability hints
El descubrimiento SHALL registrar en la fila del modelo las capacidades estructuradas que el endpoint reporta (`vision`, `decision`), y rellenar los campos vacíos sugeridos (`name`, `context_window`, `max_tokens`). En las filas existentes el refresco SHALL ser aditivo: conservar siempre las capabilities y campos curados a mano.

#### Scenario: Discovery with vision hint
- **WHEN** el admin guarda un proveedor cuyo endpoint devuelve `architecture.vision: true` para un modelo ausente
- **THEN** el modelo se crea con capability `vision` en el catálogo

#### Scenario: Discovery with Anthropic image hint
- **WHEN** el admin comprueba un proveedor cuyo endpoint devuelve `capabilities.image_input.supported: true` para un modelo ausente
- **THEN** el modelo se crea con capability `vision` en el catálogo

#### Scenario: Discovery with decision hint
- **WHEN** el admin guarda o comprueba un proveedor cuyo endpoint devuelve para un modelo la señal estructurada de salida estructurada (`capabilities.structured_outputs.supported: true` en Anthropic, o `supported_parameters` con `response_format` en OpenAI-compatible)
- **THEN** el modelo se crea con capability `decision` en el catálogo

#### Scenario: Discovery fills empty fields
- **WHEN** el admin comprueba un proveedor y un modelo existente no tiene `name` sugerido, `context_window` o `max_tokens` rellenado
- **THEN** el refresco rellena solo los campos vacíos del modelo

#### Scenario: Existing row untouched
- **WHEN** el descubrimiento encuentra un modelo ya existente con capabilities o campos curados a mano
- **THEN** el refresco no modifica ni elimina sus capabilities manuales ni sus campos curados; únicamente añade lo detectado de forma aditiva
