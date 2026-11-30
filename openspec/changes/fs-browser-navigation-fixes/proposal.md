# Proposal

## Why

Tres defectos de interfaz en el sistema de archivos compartido: en el explorador web, el nombre de un fichero es un enlace que llama a la navegación de carpetas y produce el error "La ruta no existe o no es un directorio"; el selector de carpetas compartidas de la ficha del agente lista también los ficheros, cuando su propósito es elegir carpetas; y la lista de carpetas ya conectadas muestra las rutas con el prefijo `/fs` (p. ej. `/fs/administrador`), que es la convención de montaje interna del contenedor del agente, no la notación de la vista del usuario.

## What Changes

- Explorador web (`livewire/files/index.blade.php`): el nombre de un fichero deja de ser un enlace — solo las carpetas son navegables. Las acciones de fichero (descargar, renombrar, borrar) no cambian.
- Selector de carpetas de la ficha del agente (`Livewire/Agents/Detail.php` + vista): la lista del navegador del selector muestra únicamente carpetas; los ficheros ya no aparecen.
- Lista de carpetas conectadas de la ficha del agente: cada ruta se presenta en la notación de la vista (relativa al directorio del propietario, o a la raíz física para el administrador), sin el prefijo `/fs` del punto de montaje del agente — como ya exige el requisito "Formato de rutas Unix".
- Sin cambios de API ni de servicio: el listado del `FilesystemService` sigue devolviendo ficheros y carpetas, y los montajes del contenedor siguen usando `/fs` internamente; los cambios ocurren en la capa de presentación.

## Capabilities

### New Capabilities

(ninguna)

### Modified Capabilities

- `shared-filesystem`: el requisito "Explorador web de ficheros" precisa que solo las carpetas son navegables; el requisito "Configuración de carpetas por agente" precisa que el selector lista solo carpetas; el requisito "Formato de rutas Unix" gana un escenario explícito para la lista de carpetas conectadas (sin prefijo de montaje del agente).

## Impact

- **Código**: `orchestrator/resources/views/livewire/files/index.blade.php` (enlace condicional por tipo) y `orchestrator/app/Livewire/Agents/Detail.php` (`fsRefreshBrowse()` filtra entradas a solo carpetas) con su vista `agents/detail.blade.php` (simplificar la rama de fichero).
- **Tests**: ajustar/añadir tests de Livewire del explorador y del selector de carpetas.
- **Sin migraciones ni cambios de configuración.**
