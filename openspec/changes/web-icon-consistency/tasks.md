# Tasks

## 1. Encabezados con icono (páginas sin icono)

- [x] 1.1 Añadir icono `robot` junto al `<h1>` de `agents` (listado, creación y detalle), verificar con grep + los tests de vistas existentes que siguen en verde (CreateFormTest, SettingsPageTest)
- [x] 1.2 Añadir icono `gear` junto al `<h1>` de `agents` (ajustes avanzados) y verificar en el renderizado incluye `bi-gear`
- [x] 1.3 Añadir icono `plug` junto al `<h1>` de `mcp` y verificar el renderizado incluye `bi-plug` (grep en la vista + build de las páginas)
- [x] 1.4 Añadir icono `box-seam` junto al `<h1>` de `models` y verificar el renderizado incluye `bi-box-seam`
- [x] 1.5 Añadir icono `cloud-arrow-down` junto al `<h1>` de `providers` y verificar el renderizado incluye `bi-cloud-arrow-down`
- [x] 1.6 Añadir icono `people` junto al `<h1>` de `users` y verificar el renderizado incluye `bi-people`

## 2. Corrección del icono de bases de conocimiento

- [x] 2.1 Cambiar `book-open` → `book` en las vistas de KB (listado y detalle, h1 + estado vacío) y en el ítem de navegación de KB y verificar con grep que `book-open` ya no aparece en todo el árbol y `bi-book` en su lugar
- [x] 2.2 Cambiar `book-open` → `book` en la cabecera y filas de la sección KB del agente (`agents/settings`) y verificar el renderizado incluye `bi-book` y `php artisan test` sobre SettingsKnowledgeBaseTest en verde

## 3. Verificación final

- [x] 3.1 `vendor/bin/pint --test` sobre los archivos Blade tocados + `php artisan test` sobre las vistas afectadas y confirmar que no hay errores
