# Proposal

## Why

El catálogo de modelos tiene hoy cuatro marcadores (`tools`, `vision`, `streaming`, `embedding`), pero nada identifica los modelos que aceptan una entrada estructurada y solo devuelven una respuesta estructurada. Al mismo tiempo, el descubrimiento al guardar o refrescar el proveedor ignora gran parte de la información estructurada que el endpoint ya reporta por modelo (p. ej. `capabilities.structured_outputs` en Anthropic, `supported_parameters` con `response_format` en gateways OpenAI-compatible como OpenRouter), y no persiste ni un nombre sugerido ni los límites de contexto/salida que esos endpoints comunican.

## What Changes

- **Nueva capability `decision`** («Decisión» / euskera «Erabakitzeko gai»): marcador puro para modelos que aceptan una entrada estructurada y solo devuelven una respuesta estructurada. Sin restricción de proveedor y sin exclusión del selector de agentes (misma disciplina que `vision`).
- **Extensión del descubrimiento** (`discoverModels`): además de crear filas nuevas, el refresco registra en las filas existentes — de forma aditiva y nunca sobrescribiendo valores curados — las capacidades detectadas (`vision` vía `capabilities.image_input` o los hints existentes, `decision` vía `capabilities.structured_outputs` o `supported_parameters` con `response_format`) y rellena campos vacíos (`name` desde `display_name`/`name`, `context_window` desde `max_input_tokens`/`context_length`, `max_tokens` desde `max_tokens`).
- **UI y API**: checkbox «Decisión» en el formulario de modelos, validación sin restricción especial, lenguajes es/en/eu, y el payload de la API v1 conserva la capability tal cual.
- **Refresco del catálogo**: el sondeo de salud/guardado actualiza también las filas existentes (capacidades detectadas + campos vacíos), no solo las ausentes.

## Capabilities

### New Capabilities
- (ninguna)

### Modified Capabilities
- `model-management`: se añade la capability `decision` como marcador de catálogo y se extiende el requisito de descubrimiento de capacidades a las filas existentes (refresco del catálogo), junto a los nuevos campos de contexto/salida y nombre sugerido.

## Impact

- **Código**: `orchestrator/app/Livewire/Providers/Index.php` (sondeo/descubrimiento), `app/Livewire/Models/Index.php` (formulario), `app/Models/Model.php` (helper si hace falta), `app/Http/Controllers/Api/ModelController.php` (validación y payload).
- **Lang**: `orchestrator/lang/{es,en,eu}/models.php`.
- **Tests**: `tests/Feature/Providers/` (hints del descubrimiento), `tests/Feature/Models/` (formulario/payload).
- **Docs de specs**: delta en `openspec/specs/model-management/`.
- Sin migraciones ni cambios de configuración.
