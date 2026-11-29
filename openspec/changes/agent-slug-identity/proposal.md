# Proposal

## Why

El nombre de agente es único global (índice parcial `agents_name_active` sobre `(name)` + validación en web y API), lo que bloquea a dos usuarios distintos de crear dos agentes llamados «Pi». El sistema necesita un identificador global único distinto del nombre de visualización: el slug, igual que ya se hace con los contenedores (`taap-agent-<id>-<slug>`) y con `fs_slug` de usuario.

## What Changes

- **New**: columna `agents.slug` — slug estable al crear (slug del nombre desambiguado con sufijo `-2`/`-3`...), UNIQUE global, idéntica a la regla de `fs_slug` en usuarios. Backfill determinístico por id.
- `name` queda como **display puro**: sin restricción global ni por cuenta. Dos usuarios pueden tener «Pi» sin conflicto.
- API payload: añade `slug` aditivo (lo usan list/show; web e iOS mantienen `name` como título hoy).
- Validaciones idénticas web/API (incluido `update`, que hoy omite `whereNull` en `deleted_at`).
- Los contenedores NO se renombran (ya están provisionados con nombres estables basados en id+slug; el slug persiste como identificador, no como renombre).

## Capabilities

### New Capabilities

(Ninguna — se extiende el requisito de creación de agente en `agent-lifecycle`.)

### Modified Capabilities

- `agent-lifecycle`: el requisito «Agent creation» pasa de «un nombre único» a «un nombre de visualización libre + un slug único estable»; el scenario «Duplicate name» cambia de semántica (conflicto por slug, ya no por nombre).

## Impact

- Migración: columna `slug` + índice único parcial (`deleted_at IS NULL`) + backfill determinista + drop del índice global `agents_name_active`.
- Validaciones: web `Create` y API `store`/`update` — mismo criterio (`slug` único), y update con `whereNull` consistente.
- `User::slugifyName`/`resolveFsSlug` son el patrón a imitar (mismo idiom).
- iOS: sin cambio (no hay restricción cliente hoy); payload lleva `slug`.
- Tests: slug único por cuenta y global, rename no re-genera slug, backfill determinista, payload con slug.
