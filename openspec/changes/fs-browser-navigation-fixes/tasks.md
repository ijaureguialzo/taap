# Tasks

## 1. Explorador web: solo carpetas navegables

- [ ] 1.1 En `resources/views/livewire/files/index.blade.php`, renderizar el enlace `wire:click="open(...)"` solo cuando `$e['type'] === 'dir'`; para ficheros, mostrar icono y nombre como texto plano, conservando las acciones de descargar/renombrar/borrar; verificar con un test Livewire del explorador que la fila de un fichero no contiene la acción `open` y la de una carpeta sí

## 2. Selector de carpetas del agente: solo carpetas

- [ ] 2.1 En `app/Livewire/Agents/Detail.php::fsRefreshBrowse()`, filtrar `$listing['entries']` a solo `type === 'dir'` antes de asignar `fsEntries`; verificar con un test Livewire que, en una ruta con ficheros y carpetas, `fsEntries` contiene únicamente las carpetas
- [ ] 2.2 Simplificar la rama de fichero de la tabla del selector en `resources/views/livewire/agents/detail.blade.php` (las entradas ya son siempre carpetas) y verificar que la suite de tests de agentes sigue pasando

## 3. Lista de carpetas conectadas: notación de la vista

- [ ] 3.1 En `app/Livewire/Agents/Detail.php` (mapa de `fsMounts` en `render()`), calcular `display` en la notación de la vista — para el propietario, relativa a su directorio de usuario (su home como `/`); para el administrador, relativa a la raíz física; las externas conservan su ruta completa con la marca existente — y usar `$m['display']` en la vista en lugar del `/fs{{ $m['path'] }}` fijo de `detail.blade.php`; verificar con un test Livewire que la lista muestra `/administrador` (no `/fs/administrador`) y que los montajes del contenedor siguen usando `/fs` internamente (test de `ConfigRenderer` sin cambios)

## Workflow follow-up

- Archivar el change tras la revisión del proyecto.
