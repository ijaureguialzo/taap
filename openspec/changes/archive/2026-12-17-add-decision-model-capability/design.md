# Design

## Context

Ver proposal.md — Why. El catálogo de modelos vive en `models` (`app/Models/Model.php`): `capabilities` es un array jsonb de strings (`tools`/`vision`/`streaming`/`embedding`) editado en `app/Livewire/Models/Index.php`. El descubrimiento se dispara en `app/Livewire/Providers/Index.php` (`save()` y `check()`, mismo `probe()` → `discoverModels()`), que hoy solo crea filas ausentes con `vision` (hints de `architecture`/`input_modalities`/`modalities`) y nombre = `model_id`. Las capabilities viajan intactas en el payload de la API v1 (`app/Http/Controllers/Api/ModelController.php`).

## Goals / Non-Goals

**Goals**
- Nueva capability `decision` («Decisión» / euskera «Erabakitzeko gai») como marcador puro.
- Detección al refrescar (guardado / comprobación) de `vision`, `decision` y de campos estructurales (`name`, `context_window`, `max_tokens`), tanto en filas nuevas como en filas existentes.
- Extensión del merge aditivo: refresco del catálogo sin destructividad.

**Non-Goals**
- `tools`/`streaming`: no detectables desde `/models` — quedan marcadores manuales.
- Detección de capacidades nuevas para otros formatos (Anthropic `code_execution`/`thinking`/`effort`/`pdf_input`, etc.) — solo las dos señaladas aquí.
- Validación de `decision` por proveedor (la capability es libre).
- Migraciones: ninguna (el array jsonb no cambia de forma).

## Decisions

### D1 — `decision` como marcador puro, análogo a `vision`
La capability `decision` usa la misma disciplina que `vision`: check-box en el formulario, validación heredada (`capabilities` array de strings), payload de la API sin cambio, iOS sin conocimiento de capabilities (no se toca). Sin restricción de proveedor y sin exclusión del selector de agentes: `pickableForAgent()` y los filtros de la API no se modifican. Alternativa descartada: semántica forzada tipo `embedding` (exclusión de la selección, validación por proveedor) — `decision` no es de plataforma; es un marcador de catálogo.

### D2 — Detección por formato, con una sola fuente para las dos señales
En `Providers/Index::discoverModels()` se añaden dos hints junto a los existentes:

- **`decision`**: Anthropic (`capabilities.structured_outputs.supported === true`) y OpenAI-compatible/other (`supported_parameters` contiene `response_format`, case-insensitive). En OpenAI estándar no hay señal → sin detección (marcador manual).
- **`vision`**: además de los hints existentes (`architecture.vision`, `architecture.input_modalities`/`modalities`, `input_modalities`/`modalities` del entry), `capabilities.image_input.supported === true` (Anthropic).

Los hints actuales (`architecture.vision`, `.input_modalities`...) se conservan tal cual; el merge de caps en la fila final es la unión aditiva de lo manual y lo detectado. Mismo principio que `agent-runtime-reliability` (fuente única para el sondeo: nada de duplicar la semántica en el probe y en la página).

### D3 — Campos estructurales: rellenar solo vacíos, nunca sobrescribir
El descubrimiento registra también, cuando el endpoint los reporta:

- `name` ← `display_name` (Anthropic) o `name` (OpenAI-compatible/other) — solo si la fila NO tiene nombre curado (si `name` es el default técnico o vacío, se propone el del endpoint).
- `context_window` ← `max_input_tokens` (Anthropic) o `context_length` (OpenAI-compatible/other, entero > 0) — solo si está vacío.
- `max_tokens` ← `max_tokens` (Anthropic) — solo si está vacío.

Regla de oro, también al refrescar filas existentes: **lo existente es sagrado** — filas con capabilities explícitas conservan sus capacidades (el descubrimiento únicamente añade las nuevas detectadas); campos ya rellenos no se tocan. Esto preserva el merge no destructivo del requisito actual («Las filas ya creadas manualmente SHALL no ser modificadas») convertido en «el refresco actualiza de forma aditiva».

### D4 — Refresco de filas existentes = merge aditivo, en el mismo punto de entrada
`save()` y `check()` (el «refresco») llaman a la misma `discoverModels()`; la lógica de detección queda en una sola función. La diferencia es el segundo paso de D3: para filas **existentes**, después de insertar las ausentes se recorre el conjunto de modelos ya existentes y se les aplica el merge aditivo (capacidades faltantes + campos vacíos). Nada se borra ni se renombra. Si un modelo no aparece en el endpoint (p. ej. retirado), la fila se conserva — quitar modelos es acción manual del admin (como hoy).

El flash de «comprobar conectividad» (y el de guardar, mismo camino) distingue los creados (`:n creados`) de los actualizados (`:m actualizados`), usando los contadores del merge aditivo.

### D5 — Preparación del formulario y lang
El formulario (`Models/Index.blade.php` + `Models/Index.php`) añade «Decisión» con la etiqueta `cap_decision` (es «Decisión», en «Decision», eu «Erabakitzeko gai») junto a los otros check-boxes, con las claves en los tres lang files. Validación: sin restricción especial (el array `capabilities` ya se valida). El payload de la API v1 conserva `decision` sin cambio del contrato.

### D6 — Testability
La detección es una función pura sobre `data[]` del endpoint (`discoveredCapabilities()` ya existe — se extiende con `discoveredFields()` o se refactoriza `discoveredCapabilities()` para que retorne también campos). Los tests de `DiscoveryHintsTest` cubren la nueva señal en Anthropic y en OpenAI-compatible; los tests de `IndexTest`/`Models/IndexTest` cubren el merge aditivo de filas existentes.

## Risks / Trade-offs

- [Un gateway devuelve `endpoints`/`supported_parameters` con valores desconocidos] → el merge es aditivo y siempre de copia suave; campos desconocidos no se leen (solo los tres claves de forma estricta).
- [`supported_parameters` ausente/asintáctico en un gateway raro] → hints ausentes = sin detección; el marcador manual sigue disponible (no hay bloqueo).
- [Relleno de campos vacíos puede “sorprender” (p. ej. un nombre automático)] → solo para campos sin valor y con origen claro; se avisa en el flash que distingue creados vs actualizados.
- [Detección de `decision` confundida con tools/streaming] → capa explícita: `tools`/`streaming` no se tocan; la señal `response_format`/`structured_outputs` se documenta como la única fuente de `decision`.
- [Refresco masivo de filas existentes sin aviso] → el refresco es la acción de admin del «comprobar conectividad» actual; el flash distingue creados vs actualizados y no hay nueva superficie ni migración.

## Migration Plan

1. Extensión del descubrimiento + del merge de filas existentes (D2/D3/D4).
2. UI/lang/API (D5).
3. Tests.
Sin migraciones; rollback = revertir el commit (ningún dato se sobrescribe de forma destructiva).

