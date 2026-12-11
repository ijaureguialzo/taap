# Tasks

## 1. Ruta y vista avanzada (setup)

- [x] 1.1 Añadir la ruta `GET /agents/{agent}/advanced` (`agents.advanced`) apuntando a `App\Livewire\Agents\Settings` en `orchestrator/routes/web.php`; verificar con `php artisan route:list` en `orchestrator/` que aparece `agents.advanced`
- [x] 1.2 Crear `orchestrator/app/Livewire/Agents/Settings.php` (modelo, prompt, Internet, sitios permitidos, auto-restart, Guardar + carpetas FS + borrado) con la misma semántica de guardado que hoy en `Detail` (`BridgeApplyConfig` en cambios de modelo/prompt/auto-restart, `EgressSync` en Internet/sitios, restart al instante en carpetas, soft delete + auditoría + redirect en borrado); verificar con los tests existentes adaptados en la tarea 4

## 2. Blade y panel simple

- [x] 2.1 Crear `orchestrator/resources/views/livewire/agents/settings.blade.php` (cabecera con título/volver, formulario de configuración, carpetas FS con picker/añadir/modo/borrar, botón de borrado con confirmación), reutilizando las claves `agents.*` existentes (`agents.fs_folders`, `agents.fs_add`, `agents.fs_select`, `agents.fs_path_ph`, `agents.fs_remove`, `agents.delete_confirm`, `agents.delete`, `actions.save`…) y añadiendo `agents.advanced_title`, `agents.advanced_link`; verificar que el blade compila (`php artisan test --filter=Settings`)
- [x] 2.2 Reducir `Detail::saveConfig()` a modelo/prompt/Internet (`BridgeApplyConfig` si cambian modelo/prompt, `EgressSync` siempre, `session()->flash` de éxito); verificar con `php artisan test --filter=DetailSimplePanel`
- [x] 2.3 Borrar de `Detail` los métodos de carpetas FS y de borrado (van a `Settings`); mantener `fsMounts` en `render()` para el listado de solo lectura; verificar con `php artisan test --filter=Detail`
- [x] 2.4 Reescribir `detail.blade.php`: ficha y línea de tiempo intactas, visor de logs intacto, tarjeta «Configuración» compacta (modelo, prompt, toggle Internet, listado de solo lectura de carpetas con badge de modo y `max-height` con scroll interno, «Guardar», enlace «Configuración avanzada →» a `agents.advanced`); fuera la tarjeta de carpetas y la de borrar; verificar que la página carga y el estado en vivo (badge + botones) sigue funcionando

## 3. Tests

- [x] 3.1 Reubicar `orchestrator/tests/Feature/Agents/DetailFsTest.php` → `SettingsFsTest.php` (vista avanzada), adaptando el componente y la semántica; verificar con `php artisan test --filter=SettingsFs`
- [x] 3.2 Reubicar `orchestrator/tests/Feature/Agents/DetailAllowedSitesTest.php` → `SettingsSitesTest.php` (vista avanzada: guardar sitios, auditoría para admin, reconfiguración de egress); verificar con `php artisan test --filter=SettingsSites`
- [x] 3.3 Añadir `orchestrator/tests/Feature/Agents/SettingsPageTest.php`: render de la vista avanzada (ficha + formulario + carpetas + borrado), guardado completo (modelo/prompt/Internet/sitios/auto-restart → `BridgeApplyConfig` + `EgressSync`), borrado con redirect a la lista; verificar con `php artisan test --filter=SettingsPage`
- [x] 3.4 Añadir `orchestrator/tests/Feature/Agents/DetailSimplePanelTest.php`: guardado de modelo/prompt/Internet desde el panel (`BridgeApplyConfig` solo si cambian modelo/prompt, `EgressSync` siempre), listado de carpetas en solo lectura (sin botones de edición), enlace a la vista avanzada; verificar con `php artisan test --filter=DetailSimplePanel`

## 4. Verificación global

- [x] 4.1 Correr la suite completa en `orchestrator/` (`php artisan test`); verificar que todo pasa y que `openspec validate agent-detail-config-split` sigue en verde

## Workflow follow-up

- Archivar el change (`openspec archive agent-detail-config-split`) una vez que la revisión del proyecto lo permita.
