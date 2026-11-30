# Tasks

## 1. Cabeceras de autenticación upstream compartidas (D1)

- [x] 1.1 Añadir a `App\Support\UpstreamIdentity` (o colaborador equivalente) la obtención de cabeceras de autenticación por formato de proveedor (`x-api-key` + `anthropic-version: 2023-06-01` para Anthropic, `Authorization: Bearer` para el resto), con test unitario en `tests/Unit/UpstreamIdentityTest.php` que cubra ambos formatos y el caso sin clave
- [x] 1.2 Migrar `ModelProxyController::upstreamHeaders()` a la fuente compartida y verificar que los tests existentes del proxy siguen pasando sin cambio de comportamiento

## 2. Sondeo alineado con el proxy

- [x] 2.1 Usar la fuente compartida en `Livewire/Providers/Index.php::probe()` en lugar del `Bearer` fijo; verificar con un test en `tests/Feature/Providers/IndexTest.php` (Http::fake con inspección de headers) que el sondeo a un proveedor Anthropic envía `x-api-key` y `anthropic-version` y no `Authorization`

## 3. Descubrimiento para todos los formatos (D2)

- [x] 3.1 Eliminar la condición `in_array($provider->type, ['openai', 'other'])` de `save()` para que `discoverModels()` corra también para Anthropic; invertir `test_save_does_not_discover_for_anthropic_provider` en un test que afirme que guardar un proveedor Anthropic con `data[]` válido crea sus modelos (merge no destructivo: no duplica ni toca los existentes)
- [x] 3.2 Verificar la suite completa de `tests/Feature/Providers` y `tests/Unit/UpstreamIdentityTest.php`
