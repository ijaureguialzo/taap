# Design

## Context

Ver propuesta — Why. La consistencia visual de las secciones web depende de
una sola fuente de verdad: el texto de los encabezados (`h1`) y el icono que
lo acompaña. El componente `<x-icon>` (`resources/views/components/icon.blade.php`)
renderiza `<i class="bi bi-<name>">` directamente desde bootstrap-icons 1.13.2
(`@import 'bootstrap-icons/font/bootstrap-icons.css'`), sin CDN. Un nombre
inexistente renderiza un icono vacío: `book-open` no existe en el paquete
(solo `book`), así que la sección de bases de conocimiento muestra un espacio
en blanco y la navegación queda con un ítem sin icono.

## Goals / Non-Goals

**Goals**
- Cada página con `<h1>` lleva un icono semántico junto al título, en
  coherencia con el de su sección de navegación.
- Corregir el icono de bases de conocimiento (`book-open` → `book`) en
  todas sus vistas y su ítem de navegación.

**Non-Goals**
- Rediseño visual de páginas (colores, espaciado, tipografía).
- Iconos nuevos para páginas que ya los tienen correctamente.
- Cambios en el set de iconos de marca o en iOS.
- Refactor del componente `<x-icon>`.

## Decisions

### D1 — Icono por página = icono del nav de la sección
El icono de cada `<h1>` de sección se alinea con el icono que usa el ítem de
navegación de esa misma sección (los nav já están bien elegidos). Así la
consistencia se resuelve con un único criterio, no con iconos a medida.
Tabla de mapeo propuesto:

| Página (h1) | Icono propuesto | Nav de referencia |
|---|---|---|
| `agents` (listado, crear, detalle) | `robot` | robot |
| `agents` (ajustes avanzados) | `gear` | gear (settings) |
| `mcp` | `plug` | plug |
| `models` | `box-seam` | box-seam |
| `providers` | `cloud-arrow-down` | cloud-arrow-down |
| `users` | `people` | people |
| `knowledge-bases` (listado + detalle + estado vacío + nav + sección KB del agente) | `book` | book |

Para bases de conocimiento el icono elegido por el usuario explícito es
`bi-book` en todas sus vistas (h1 del listado y del detalle, estado vacío,
ítem de navegación, cabecera KB del agente y filas) en lugar del `book-open`
roto, que no existe en bootstrap-icons.

### D2 — Solo vistas Blade, sin cambios de código/servicio
Las vistas son el límite natural del cambio. No se modifica el componente
`<x-icon>` ni el set de iconos. Se tocan exclusivamente los archivos Blade
listados en la propuesta; los tests de vistas no cambian (siguen verdes).

### D3 — Cambio mecánico acotado
Las vistas son archivos pequeños, editados a mano. No se introduce abstracción
ni se rehace el layout. Los archivos de los tests existentes se mantienen;
a lo sumo se añaden asertos de regresión si el test ya cubre el archivo
(p. ej. `SettingsPageTest`) — opcional, y solo si aporta señal.

## Risks / Trade-offs

- [Ítem de navegación re-renderiza con nuevo icono] → mismo `<x-icon>`,
  no-op visualmente para las secciones ya correctas (resto de páginas).
- [Escritura errónea (p. ej. `book-open` re-introducido)] → verificación por
  Grep post-cambio: `book-open` debe ser cero ocurrencias en el árbol.
- [Iconos nuevos mal elegidos] → se mantiene el mapeo nav de la tabla D1;
  ajustes avanzados usa `gear` porque es una página de configuración.
