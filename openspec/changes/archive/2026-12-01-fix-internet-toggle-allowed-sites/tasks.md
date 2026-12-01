# Tasks

## 1. Reacción reactiva al toggle de Internet (ficha del agente)

- [x] 1.1 En `orchestrator/resources/views/livewire/agents/detail.blade.php`, cambiar el textarea «Sitios permitidos» a: mantener `@if (! $internet_enabled) disabled @endif` para el primer paint y añadir `x-bind:disabled="!$wire.internet_enabled"` — verificar que el HTML SSR sigue con `disabled` cuando Internet está apagado y sin `disabled` cuando está activado (tests de render), y que el binding está en la etiqueta.
- [x] 1.2 En el mismo blade, reemplazar el `@if (! $internet_enabled)` de la nota «Internet desactivado…» por `<small x-cloak x-show="!$wire.internet_enabled" class="text-muted d-block">` (la nota siempre presente en el DOM) — verificar que el HTML SSR contiene la nota con `x-cloak` y `x-show` y que no queda un `@if` de servidor.
- [x] 1.3 Añadir la regla `[x-cloak] { display: none !important; }` a `orchestrator/resources/css/app.css` — verificar que el CSS se incluye en la página (build + smoke).

## 2. Tests y verificación

- [x] 2.1 En `orchestrator/tests/Feature/Agents/DetailAllowedSitesTest.php`, añadir tests de render: con Internet desactivado el textarea renderiza `disabled` (y sin él cuando está activado), y la nota «Sitios permitidos ignorados» está presente con `x-cloak`/`x-show` (y el textarea lleva `x-bind:disabled`) — verificar que `php artisan test --filter=DetailAllowedSitesTest` pasa.
- [x] 2.2 Smoke manual en el navegador contra la ficha de un agente: toggle de Internet → cuadro habilitado de inmediato (sin guardar/recargar); desactivarlo → cuadro deshabilitado y nota visible; «Guardar» persiste el sitio y reconfigura egress sin errores (modo lectura — no reiniciar agentes de producción) — verificar visualmente.
- [x] 2.3 Ejecutar la suite completa `php artisan test` — verificar que todos los tests existentes y nuevos pasan.

## Workflow follow-up

- Validar el cambio antes de archivar: `openspec validate fix-internet-toggle-allowed-sites`.
- Después de la implementación, archivar el cambio siguiendo el workflow del proyecto.
