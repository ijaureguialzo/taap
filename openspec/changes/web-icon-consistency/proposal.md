# Proposal

## Why

La web muestra iconos junto al título de algunas secciones pero no de otras:
los encabezados de agentes (listado/crear/detalle/avanzado), MCP, modelos,
proveedores y usuarios no tienen icono, mientras que el resto (auditoría,
archivos, salud, inicio de KB, perfil, ajustes y uso) ya lo lleva. Además,
la sección de bases de conocimiento usa `book-open`, un nombre de icono
inexistente en Bootstrap Icons 1.13.2 (no hay `bi-book-open`), así que el
ico no se pinta en la web ni en la navegación. El resultado es una
consistencia visual rota y un icono roto en la sección KB.

## What Changes

- **Web: encabezados con icono** — cada página con `<h1>` (agentes, MCP,
  modelos, proveedores, usuarios, bases de conocimiento) tendrá un icono
  semántico junto al título, coherente con el de su sección en la barra de
  navegación.
- **Corrección del icono de bases de conocimiento** — `book-open`
  (inexistente) → `book` (`bi-book`), en el listado y detalle de KB, la
  navegación y las secciones KB del agente (cabecera y filas).
- **Corrección de estilo en vistas** — mismo patrón de icono `<x-icon>…`
  que el resto de páginas.

**BREAKING**: ninguno — cambio cosmético/unitario, sin impacto en datos,
API ni en la navegación.

## Capabilities

### New Capabilities

(Ninguna nueva)

### Modified Capabilities

- `brand-identity`: el encabezado de cada página de la web lleva un
  icono junto al título; los nombres de icono empleados existen en el set
  Bootstrap Icons incluido (`book-open` → `book`).

## Impact

- `orchestrator/resources/views/livewire/*/*.blade.php` — los encabezados de
  página y los iconos de la sección de bases de conocimiento.
- `orchestrator/resources/views/layouts/app.blade.php` — el ítem de
  navegación de bases de conocimiento.
- `orchestrator/resources/views/livewire/agents/settings.blade.php` —
  cabecera/filas de la sección KB del agente.
- `orchestrator/resources/views/livewire/knowledge-bases/*.blade.php` —
  encabezados y estado vacío de KB.
- Tests de vistas existentes que verifiquen el renderizado (solo si
  añaden asertos de regresión de iconos).
