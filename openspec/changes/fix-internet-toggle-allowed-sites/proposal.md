# Proposal

## Why

En la ficha del agente (web), el cuadro «Sitios permitidos» renderiza `disabled` en servidor cuando Internet está apagado (`@if (! $internet_enabled) disabled @endif`, `detail.blade.php`). El toggle de Internet usa `wire:model` sin `.live`, así que al cambiarlo solo se actualiza el modelo **efímero** del cliente: no hay round-trip al servidor ni re-render, y el cuadro sigue desactivado aunque el usuario active Internet. El usuario no puede escribir sitios hasta recargar la página o guardar. La app iOS ya hace lo correcto (`.disabled(!internet)`, reacción inmediata); la web diverge.

## What Changes

- Web (ficha del agente): el `disabled` del cuadro «Sitios permitidos» queda **ligado reactivo** al estado del toggle de Internet (`$wire.internet_enabled`), no solo al render de servidor. Activar el toggle habilita el cuadro al instante; desactivarlo lo deshabilita (y la nota «Internet está desactivado…» se muestra/oculta en la misma reacción).
- El render de servidor inicial sigue reflejando el estado persistido (sin flash de cuadro habilitado cuando Internet está apagado).
- Sin cambios de comportamiento de guardado, validación, egress o API: el guardado sigue persistiendo `allowed_sites`, el toggle y sincronizando egress.

No se cambia la lógica de guardado ni el resto de la sección Configuración.

## Capabilities

### New Capabilities

(Ninguna — el comportamiento vive en la capacidad existente de acceso a Internet por agente.)

### Modified Capabilities

- `agent-lifecycle`: el requisito «Per-agent Internet access» gana un escenario que exige que la interfaz web reaccione al toggle de Internet (habilitar/deshabilitar el cuadro de sitios permitidos y la nota «lista ignorada» al instante), como ya hace la app iOS.

## Impact

- Frontend: `orchestrator/resources/views/livewire/agents/detail.blade.php` (textarea de sitios permitidos + nota «Internet desactivado»).
- Tests: `orchestrator/tests/Feature/Agents/DetailAllowedSitesTest.php` (tests de render de la reacción al toggle).
- Sin cambios de API, base de datos, egress ni iOS.
