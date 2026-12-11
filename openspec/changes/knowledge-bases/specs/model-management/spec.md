# Spec Delta

## ADDED Requirements

### Requirement: Embedding model capability
El sistema SHALL admitir una capability `embedding` en el catálogo: un modelo con `embedding` SHALL ser utilizable solo en el ajuste global `knowledge.embedding_model` y SHALL quedar excluido de la selección de agentes. Los modelos `embedding` SHALL ser de proveedores OpenAI-compatible (la API de embeddings no existe en Anthropic).

#### Scenario: Embedding model created
- **WHEN** el admin crea un modelo con capability `embedding` sobre un proveedor OpenAI-compatible
- **THEN** el modelo aparece en el catálogo con la capability `embedding` y no en los selectores de agentes

#### Scenario: Embedding model excluded from agent selection
- **WHEN** un usuario abre el selector de modelo para un agente
- **THEN** los modelos con capability `embedding` no aparecen en el selector

#### Scenario: Anthropic provider cannot carry embedding
- **WHEN** el admin intenta marcar un modelo de un proveedor Anthropic con la capability `embedding`
- **THEN** el sistema rechaza la operación con un mensaje claro

### Requirement: Model discovery capability hints
El descubrimiento automático de modelos SHALL registrar en la fila del modelo, en su lista de `capabilities`, las capacidades que el proveedor reporta de forma estructurada (p. ej. `vision` vía `architecture.vision` de la respuesta del endpoint de modelos) cuando el endpoint las incluya. Las filas ya creadas manualmente (con capabilities explícitas) SHALL no ser modificadas por el descubrimiento.

#### Scenario: Discovery with vision hint
- **WHEN** el admin guarda un proveedor cuyo endpoint devuelve `architecture.vision: true` para un modelo ausente
- **THEN** el modelo se crea con capability `vision` en el catálogo

#### Scenario: Existing row untouched
- **WHEN** el descubrimiento encuentra un modelo ya existente con capabilities explícitas
- **THEN** el discovery no modifica sus capabilities ni los campos curados a mano
