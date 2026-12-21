# Tasks

## 1. Persistencia y ajustes administrativos

- [x] 1.1 Añadir a `Settings` la lectura, escritura y resolución de runtimes desactivados/habilitados según D1-D2, con pruebas de clave ausente, selección parcial/vacía, JSON defensivo y runtime futuro habilitado; verificar con `cd orchestrator && php artisan test --filter=RuntimeAvailability`.
- [x] 1.2 Crear la tarjeta de checkboxes y su guardado independiente en `Settings\Index`, generar opciones desde el registro y añadir traducciones es/en/eu; cubrir acceso admin/no admin, persistencia, selección vacía e identificadores inválidos en `SystemSettingsTest` y verificar con `cd orchestrator && php artisan test tests/Feature/Settings/SystemSettingsTest.php`.

## 2. Contrato de API y preservación de agentes

- [x] 2.1 Filtrar `RuntimeController@index` por habilitados conservando el payload actual, ampliar `RuntimesTest` para defaults, runtimes desactivados y lista vacía, y verificar con `cd orchestrator && php artisan test tests/Feature/Api/RuntimesTest.php`.
- [x] 2.2 Validar `AgentController@store` contra habilitados sin cambiar `update` ni `ModelController@index`; añadir pruebas de rechazo 422 sin persistencia/provisión, formulario obsoleto, edición de un agente desactivado y filtro de modelos todavía válido, y verificar con `cd orchestrator && php artisan test tests/Feature/Api --filter='(Agent|Runtime|Model)'`.

## 3. Creación web y plantillas

- [x] 3.1 Aplicar disponibilidad a opciones, selección inicial, compatibilidad de modelos y validación final de `Agents\Create`, incluido el estado vacío explicativo; ampliar `CreateFormTest` para desactivación antes/durante el envío y ausencia total de runtimes, y verificar con `cd orchestrator && php artisan test tests/Feature/Agents/CreateFormTest.php`.
- [x] 3.2 Ocultar plantillas desactivadas y volver a validar su runtime al aplicarlas sin modificar el CRUD; ampliar `AgentTemplateWebTest` para ocultación, reactivación y formulario obsoleto, y verificar con `cd orchestrator && php artisan test tests/Feature/AgentTemplateWebTest.php`.

## 4. Cliente iOS

- [x] 4.1 Filtrar plantillas por los runtimes recibidos, proteger la aplicación de una selección obsoleta y mantener la carga inicial sobre habilitados en `NewAgentSheet`; añadir pruebas unitarias de la lógica extraída y verificar con `cd mobile/ios && xcodebuild -project Taap.xcodeproj -scheme Taap -destination 'platform=iOS Simulator,name=iPhone 17' test -only-testing:TaapUnitTests`.
- [x] 4.2 Distinguir lista vacía válida de error de carga, mostrar el estado sin runtimes y deshabilitar la creación con textos es/en/eu; ampliar las pruebas de localización/estado y verificar con el mismo target `TaapUnitTests`.

## 5. Verificación integrada

- [x] 5.1 Validar la coherencia de los artefactos con `openspec validate configure-agent-runtime-availability --strict` y comprobar manualmente que desactivar un runtime no altera la lista, el chat, el reinicio ni la edición de un agente existente.
- [x] 5.2 Ejecutar `cd orchestrator && composer test` y la suite `TaapUnitTests`; revisar también los flujos web e iOS con un runtime desactivado y con todos desactivados, dejando constancia de los resultados.
