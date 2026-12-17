# Tasks

## 1. Extensión del descubrimiento

- [x] 1.1 Extender `discoveredCapabilities()` (o añadir un método hermano) para registrar en filas nuevas: `decision` (Anthropic `capabilities.structured_outputs.supported === true`; OpenAI-compatible/other `supported_parameters` con `response_format`, case-insensitive) y `vision` (Anthropic `capabilities.image_input.supported === true`, además de los hints existentes). Verificar: `php artisan test --filter=DiscoveryHintsTest` en verde con casos nuevos por señal.
- [x] 1.2 Extender `discoverModels()` para rellenar campos vacíos desde el endpoint: `name` (desde `display_name`/`name`), `context_window` (desde `max_input_tokens`/`context_length`), `max_tokens` (desde `max_tokens`). Verificar: tests de descubrimiento con name/context_window/max_tokens vacíos → se rellenan; no vacíos → no se tocan.
- [x] 1.3 Añadir el merge aditivo de filas existentes al refresco (`save()` y `check()`): caps detectadas añadidas, campos vacíos rellenados, capabilities manuales conservadas, campos curados intactos, filas sin señal de endpoint conservadas. El flash de «comprobar conectividad» (y el de guardar, mismo camino) distingue los modelos creados de los actualizados. Verificar: `php artisan test --filter=ProviderIndexTest` / DiscoveryHintsTest con filas existentes (con caps explícitas y con valores curados): se actualizan aditivamente y nadie pierde datos; el flash distingue creados vs actualizados.

## 2. UI y API

- [x] 2.1 Añadir el checkbox «Decisión» (`cap_decision`) al formulario de modelos (`Models/Index.blade.php` + `Models/Index.php`), con lang es/en/eu (es «Decisión», en «Decision», eu «Erabakitzeko gai»), sin restricción de proveedor y sin exclusión del selector de agentes. Verificar: `php artisan test --filter=ModelsIndexTest` con create/edit de modelo `decision`; el precargado del formulario conserva capabilities explícitas.
- [x] 2.2 Confirmar el payload de la API v1 (`ModelController`): `decision` viaja intacta en `capabilities` (sin cambios de contrato). Verificar: `php artisan test --filter=ModelControllerTest` / suite de modelos.

## 3. Verificación

- [x] 3.1 Correr la suite completa del orquestador y pint (`php artisan test`, `./vendor/bin/pint`) y dejarla en verde. Verificar: salida de los comandos sin fallos ni warnings nuevos.

## Workflow follow-up

- Archive the change after review (`openspec archive add-decision-model-capability`).
