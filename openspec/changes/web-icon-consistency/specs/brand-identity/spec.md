# Spec Delta

## ADDED Requirements

### Requirement: Encabezado de página con icono
Cada página de la web SHALL mostrar su título (`h1`) con un icono semántico
coherente con la sección: el mismo que lleva el ítem de navegación de esa
sección (y, para bases de conocimiento, `bi-book`).

#### Scenario: Encabezado de sección sin icono
- **WHEN** un usuario abre una página de sección (p. ej. lista de agentes,
  detalle de agente, creación de agente, ajustes avanzados, MCP, modelos,
  proveedores, usuarios)
- **THEN** el encabezado lleva el icono semántico junto al título

### Requirement: Iconos válidos (sin fallidos)
Los iconos empleados por la web SHALL existir en el set Bootstrap Icons
incluido: `book-open` no existe (`bi-book` sí); la sección KB usa `bi-book`
en todas sus vistas y su navegación.

#### Scenario: Bases de conocimiento usa bi-book
- **WHEN** un usuario abre una página de bases de conocimiento (listado o
  detalle) o la barra de navegación
- **THEN** el icono mostrado es `bi-book`

#### Scenario: Cabecera KB del agente usa bi-book
- **WHEN** un usuario abre «Ajustes avanzados» de un agente y ve la sección
  «Bases de conocimiento»
- **THEN** la cabecera de la sección y las filas de bases conectadas usan
  `bi-book`
