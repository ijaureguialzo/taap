# Proposal

## Why

Los proveedores de formato Anthropic nunca enumeran sus modelos: al guardar, el descubrimiento solo corre para `openai`/`other` (`Livewire/Providers/Index.php`), aunque el sondeo ya recibe el `data[]` de `GET /v1/models`. Además, el sondeo de salud autentica siempre con `Authorization: Bearer`, mientras que el proxy usa `x-api-key` + `anthropic-version` para Anthropic (`ModelProxyController::upstreamHeaders`): un endpoint Anthropic real rechaza el sondeo y el proveedor queda marcado como no sano aunque el tráfico del proxy funcione.

## What Changes

- El sondeo de salud autentica con el mismo esquema que el proxy según el formato del proveedor: `x-api-key` + `anthropic-version` para Anthropic, `Authorization: Bearer` para el resto.
- El descubrimiento de modelos al guardar se extiende a los proveedores de formato Anthropic, con el mismo merge no destructivo ya vigente (crea solo los `(provider_id, model_id)` ausentes, sin tocar los curados a mano).
- Sin cambios de contrato de API ni de interfaz: la lista descubierta se sigue pudiendo editar manualmente.

## Capabilities

### New Capabilities

(ninguna)

### Modified Capabilities

- `model-management`: el requisito "Model list discovery" deja de limitarse a OpenAI-compatible; el requisito "El sondeo de salud presenta la misma identidad que el proxy" se extiende del `Host` a la autenticación por formato.

## Impact

- **Código**: `orchestrator/app/Livewire/Providers/Index.php` (`probe()` y la condición de formato que gobierna `discoverModels()` en `save()`).
- **Tests**: `orchestrator/tests/Feature/Providers/IndexTest.php` — el test `test_save_does_not_discover_for_anthropic_provider` codifica el comportamiento defectuoso y debe invertirse; añadir cobertura de headers de autenticación Anthropic en el sondeo.
- **Sin migraciones ni cambios de configuración.**
