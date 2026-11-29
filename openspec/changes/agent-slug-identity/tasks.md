# Tasks

## 1. Data model and generation

- [x] 1.1 Migración: `agents.slug` (nullable) + índice único parcial (deleted_at IS NULL) + backfill determinista por id + drop del índice global `agents_name_active` — verificar que `php artisan migrate` aplica y los agentes existentes tienen slug único
- [x] 1.2 Slug generator: slug del nombre transliterado + desambiguación (`-2`, `-3`…) en la creación, estable al renombrar (hook `creating`) — test unitario: mismo nombre en dos cuentas → slugs distintos; rename no regenera el slug
- [x] 1.3 Modelo `Agent`: fillable + cast + asignación en `booted()` — test: `Agent::create()` con nombre duplicado guarda y devuelve slug

## 2. Validation and API parity

- [x] 2.1 Web `Create` + API `store`/`update`: unicidad de `slug` global + nombre libre — test Livewire/API: dos usuarios, mismo nombre → ambos creados; slug repetido → 422
- [x] 2.2 Payload API `slug` aditivo en index/show — test API: payload incluye `slug` estable

## 3. Verification and docs

- [x] 3.1 Suite completa `php artisan test` — todos los tests existentes y nuevos pasan (incl. validaciones update con `whereNull` consistente)
- [x] 3.2 Documentación: ficha del agente/slug en API — verificar en la doc que el contrato del payload coincide con el código

## Workflow follow-up

- Tras la implementación, archivar el cambio siguiendo el workflow del proyecto.
