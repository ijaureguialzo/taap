# Design

## Context

Ver proposal.md - Why. `ModelProxyController::upstreamHeaders()` (líneas 603-621) ya implementa la autenticación por formato: `x-api-key` + `anthropic-version: 2023-06-01` para Anthropic, `Bearer` para el resto. `Livewire/Providers/Index.php::probe()` (línea 222) envía siempre `Bearer`, y `save()` (líneas 136-143) solo llama a `discoverModels()` para `openai`/`other`. El parseo del sondeo (`data[]` → `id`) ya es compatible con la respuesta de `GET /v1/models` de Anthropic, que usa el mismo shape.

## Goals / Non-Goals

**Goals:**
- Sondeo y proxy comparten una única fuente para las cabeceras de autenticación upstream.
- Descubrimiento de modelos para los tres tipos de proveedor (`openai`, `anthropic`, `other`).

**Non-Goals:**
- Cambiar el parseo del descubrimiento ni el merge no destructivo (ya funcionan).
- Sondear capacidades adicionales de Anthropic (context window, etc.): el descubrimiento crea el modelo con defaults editables, como hoy.
- Refactor del proxy: solo se extrae lo que el sondeo necesita compartir.

## Decisions

### D1: Extraer las cabeceras de autenticación upstream a un colaborador compartido

Crear un método/clase única (p. ej. extender `App\Support\UpstreamIdentity`, que ya centraliza el `Host` upstream con el mismo principio) que devuelva las cabeceras de autenticación por formato de proveedor. `ModelProxyController::upstreamHeaders()` y `Providers\Index::probe()` la consumen ambos.

Alternativa considerada: duplicar el `match` en el sondeo — rechazada porque reproduce exactamente la deriva que causa este bug (el proxy se corrigió para Anthropic y el sondeo no lo supo). Con fuente única, un futuro formato nuevo se añade en un solo sitio.

### D2: El descubrimiento se habilita para los tres tipos sin rama por formato

La condición `in_array($provider->type, ['openai', 'other'])` desaparece: el `data[]` del sondeo y el parseo por `id` son idénticos en ambos formatos, así que no hace falta una rama Anthropic distinta. Si un endpoint `other` no devuelve `data`, el comportamiento actual (lista vacía, "guardado") se mantiene.

## Risks / Trade-offs

- [Un endpoint Anthropic-compatible de terceros que acepte `Bearer` pero no `x-api-key` cambiaría de veredicto] → El esquema oficial Anthropic es `x-api-key`; alinear sondeo y proxy es la invariante correcta aunque un gateway raro discrepe.
- [Extraer el colaborador toca el proxy, código en el camino crítico de inferencia] → Extracción pura sin cambio de comportamiento, cubierta por los tests existentes del proxy.
