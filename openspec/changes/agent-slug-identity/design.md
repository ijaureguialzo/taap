# Design

## Context

Los agentes hoy llevan `name` como identificador único global: índice parcial `agents_name_active` (name, deleted_at IS NULL), validación `Rule::unique('agents','name')->whereNull('deleted_at')` en web y API store, `unique:agents,name,{id}` (sin `whereNull`) en API update. Esto bloquea a dos usuarios de crear un agente «Pi». El idiom ya existe en el sistema: `fs_slug` en usuarios (estable, único global, backfill determinista por id, patrón clonado en `User::resolveFsSlug()`).

## Goals / Non-Goals

**Goals:**
- Slug global único por agente, estable al crear (no al renombrar), independiente de la cuenta.
- Nombre como display puro (sin validación de unicidad).
- Paridad web/API/iOS; slug aditivo en payloads API.
- Contenedores NO se renombran (ya provisionados con nombres estables).

**Non-Goals:**
- No se cambia el contenedor (`defaultContainerName()` sigue usando id+slug de nombre al provisionar — los existentes no se tocan).
- No se introduce una URL/slug enrutable (las rutas usan `id`).
- No se añade slug a `name` en iOS — el titulo sigue siendo `name`.

## Decisions

- **D1 — Slug de una sola vez, estable.** Mismo idiom que `fs_slug`: se asigna en `booted()`/creating, no se regenera al renombrar. Alternativa descartada: slug regenerable — complica contenedores y backups.
- **D2 — Backfill determinista.** Migración: `agents.slug` nullable, luego backfill por id (`orderBy('id')`), luego UNIQUE parcial `deleted_at IS NULL`. Mismo patrón que `User::backfillFsSlugs()`.
- **D3 — Slug desde la BD, validado en store/update.** El slug se calcula en la creación (vía hook `creating` o en la validación del form); el update no cambia el slug (no hay endpoint de regenerar slug — el slug es estable). Los checks de unicidad pasan a ser **slug único global** en vez de name único global.
- **D4 — Nombre display puro.** No hay validación de unicidad de `name` en ningún flujo. Se mantiene max:64 + cualquier nombre no vacío. La web muestra el agente con `name` (sin cambios para el usuario); la API añade `slug` al payload.
- **D5 — Validación paridad web/API.** Nueva validación obligatoria `slug` en store; `whereNull` en update. La web y la API usan la misma regla.
- **D6 — No tocar contenedores ni volúmenes.** `defaultContainerName()` sigue estable (id + slug de nombre al provisionar). Los contenedores existen ya; el `slug` es una identificador de BD/API, no un renaming.

## Risks / Trade-offs

- [El nombre en BD no está normalizado (espacios, mayúsculas) — el slug se genera desde el nombre crudo] → Mitigación: usar `Str::slug()` transliterado como en `fs_slug`; errores de legibilidad se capturan en la creación con un nombre no válido.
- [Backfill puede colisionar con nombres existentes previamente slug-uniqued globalmente (agente con nombre slugificado «pi» y otro agente con nombre «pi 2»)] → Mitigación: el backfill desambigua con sufijo numérico (patrón idéntico al fs_slug); validado en los tests.
- [Slug no se regenera al renombrar puede parecer «bug» para el usuario — pero es intencional (estable)] → Mitigación: frontend no muestra el slug; API documenta su estabilidad.

## Migration Plan

1. Migración: `agents.slug` nullable + backfill + UNIQUE parcial + drop índice `agents_name_active`.
2. Validación web/API: slug (único), nombre libre.
3. Payload API: `slug` aditivo.
4. Web/iOS: sin cambios visibles; iOS no usa restricción cliente (sigue siendo puro display).
5. Rollback: DROP `slug` + revertir índice + rehabilitar `agents_name_active` (no re-verifica datos ya creados).

## Open Questions

- ¿Exponer `slug` en la UI web o solo por API? — decisión de diseño de UX, no bloquea las specs. Defecto: display `name` en la web; `slug` en API payload.
