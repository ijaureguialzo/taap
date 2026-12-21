# Tasks

## 1. Borrado individual desde la tabla

- [x] 1.1 Añadir al componente de la lista la acción autorizada de borrado por fila, reutilizando terminación, soft delete y auditoría; verificar con pruebas Feature que un usuario borra los suyos, un admin borra cualquiera con auditoría y un no admin no puede borrar un agente ajeno.
- [x] 1.2 Añadir el botón y la confirmación de fila, corregir los avisos de pérdida del área persistente en `es`, `en` y `eu`, y actualizar la selección/paginación; verificar el marcado y los textos mediante las pruebas de render de la lista y de configuración avanzada.

## 2. Borrado masivo de seleccionados

- [x] 2.1 Implementar el borrado masivo con mejor esfuerzo, resumen de eliminados/fallidos, auditoría por éxito y conservación de los fallidos en la selección; verificar con pruebas Feature selección en varias páginas, exclusión de ajenos, continuidad tras errores y limpieza de ids eliminados.
- [x] 2.2 Añadir «Eliminar seleccionados» al pie con estado deshabilitado sin selección y confirmación con recuento; verificar mediante pruebas de render el botón, su estado y el aviso en los tres idiomas.

## 3. Verificación integrada

- [x] 3.1 Ejecutar `cd orchestrator && php artisan test tests/Feature/Agents/IndexContainerControlsTest.php tests/Feature/Agents/SettingsPageTest.php` y comprobar que todas las pruebas de borrado y los controles previos pasan.
- [x] 3.2 Ejecutar `cd orchestrator && composer test` para comprobar formato, análisis estático y suite completa sin regresiones.
