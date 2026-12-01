# Design

## Context

See proposal.md — Why. La ficha del agente (`orchestrator/resources/views/livewire/agents/detail.blade.php`) renderiza el textarea «Sitios permitidos» con `disabled` según `$internet_enabled` en servidor, y el toggle de Internet usa `wire:model` **sin** `.live`: Livewire 4 mantiene `internet_enabled` en estado **efímero** en el cliente (sin round-trip hasta el guardado). El efecto se dispara al cambiar el checkbox, pero la etiqueta `disabled` del textarea solo cambia con un re-render de servidor, que no llega hasta el «Guardar».

Evidencia técnica (Livewire 4.x):
- `wire:model` sin `.live`/`.lazy`: la expresión se escribe en el objeto reactivo del componente (`$wire` → `this.reactive`, un proxy Alpine `reactive(this.ephemeral)`) y los updates solo se envían al servidor en `$commit()` (al pulsar «Guardar» o cuando Livewire dispara la acción).
- El proxy `$wire` lee/escribe `this.reactive`: cualquier expresión Alpine que lea `$wire.internet_enabled` se evalúa reactivamente y se re-evalúa al cambiar el valor — exactamente lo que hace falta para la reacción inmediata del toggle.
- La ficha ya usa directivas Alpine en el blade (`x-on:change`), así que Alpine está activo y con su sistema de reactividad disponible.
- El morph de Livewire (`@alpinejs/morph`) preserva elementos que se mantienen entre renders (misma etiqueta y misma key) y re-evalúa directivas cuando sus atributos cambian; elementos nuevos se inicializan con Alpine. Los textarea/note no son nuevos: existen desde el primer render.

## Goals / Non-Goals

**Goals:**
- Toggle de Internet → cuadro «Sitios permitidos» habilita/deshabilita **al instante**, sin guardar ni recargar.
- Nota «Internet desactivado: la lista se ignora» aparece/desaparece en la misma reacción.
- El primer paint (SSR) mantiene el estado persistido correcto: sin flash de cuadro habilitado cuando Internet está apagado.

**Non-Goals:**
- Sin cambios en guardado, validación, auditoría, egress sync ni API (`Detail.php` intacto).
- Sin cambios en iOS (ya hace la reacción correcta con `.disabled(!internet)`).
- Sin cambios en la tabla de estilos más allá de una regla `[x-cloak]`.

## Decisions

1. **Textoarea: `x-bind:disabled="!$wire.internet_enabled"` + mantener el `@if (! $internet_enabled) disabled @endif` del SSR.**
   - Justificación: el `disabled` del SSR garantiza el primer paint correcto (no hay cuadro editable en un agente sin Internet); el binding reactivo mantiene el `disabled` sincronizado al cambiar el toggle efímero y después del guardado (el morph lo mantiene alineado). Es el patrón Alpine estándar ya usado en la ficha (`x-on:change`).
   - Alternativa rechazada: `wire:model.live="internet_enabled"` en el checkbox. Forzaría un round-trip y re-render de cada toggle — carga innecesaria para una reacción puramente cliente — sin beneficio sobre el binding reactivo (el toggle no persiste nada; el commit sigue siendo el único punto de guardado).

2. **Nota «Internet desactivado»: elemento siempre presente con `x-show="!$wire.internet_enabled"` + `x-cloak` y regla `[x-cloak] { display: none !important; }` en `app.css`.**
   - Justificación: la hidratación de Alpine elimina el flash (el `x-cloak` lo mantiene oculto hasta que Alpine inicializa; su efecto corre de forma síncrona en el init). La notación `x-show` ya es comportamiento estándar de Alpine y funciona con el morph de Livewire (el morph preserva el elemento y su efecto Alpine vive en el nodo, no en el árbol de render; la reacción la da el efecto reactivo, no el morph). El `x-cloak` se añade solo al HTML inicial; en el morph el elemento se preserva tal cual (sin `x-cloak`, como muestra el `isCloning` de Alpine), así que no queda atrapado oculto.
   - Alternativa rechazada: mantener el `@if` en servidor y añadir `x-show`. El elemento desaparece en el DOM cuando Internet está activo, así que al desactivar el toggle no volvería a existir y la nota no aparecería.
   - Alternativa rechazada: `x-bind:hidden="$wire.internet_enabled"`. `hidden` no es un atributo booleano de Alpine, por lo que el resultado es `hidden="true"` con semántica menos limpia que `display:none` gestionado por `x-show`.

3. **CSS mínima:** añadir la regla `[x-cloak]` a `resources/css/app.css` (una línea). Sin otras dependencias nuevas.

## Risks / Trade-offs

- [El binding reactivo no se verifica en el render de servidor] → el primer paint se prueba en el navegador (smoke manual o screenshot); la lógica reactiva queda fuera de los tests Livewire (que verifican HTML SSR), así que la verificación del toggle se hace en el navegador durante la implementación.
- [Morph de Livewire re-añade atributos del SSR] → el `x-bind:disabled` y el `@if` se mantienen en el mismo atributo y con la misma fuente de verdad (`$wire.internet_enabled`), por lo que no hay conflictos (el morph y Alpine calculan el mismo estado).
- [Nota visible un instante antes de que Alpine inicialice] → mitigado con `x-cloak` + regla CSS.
- [`x-show` en elementos preservados por el morph] → el efecto vive en el nodo preservado; el morph no lo destruye (mismo tag/key). Si el elemento no cumple el mismo match del morph, el caso se cubre al verificar en el navegador.

## Migration Plan

Despliegue interno, sin migración de datos. Rollback: revertir el commit; el estado persistido (`internet_enabled` / `allowed_sites`) no se toca.

## Open Questions

- Ninguna: el alcance y la verificación están resueltos.
