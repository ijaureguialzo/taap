# Tasks

## 1. Modelo de datos y modelos

- [x] 1.1 Crear las migraciones de `agent_memories`, `agent_memory_synthesis`, `user_memory_rooms` y `agent_channel_messages` (índices y FKs) y verificar que `php artisan migrate` aplica sin errores
- [x] 1.2 Crear los modelos Eloquent con relaciones, casts y factories de prueba y verificar que los factories se instancian en un test

## 2. Memoria ( largo plazo + sala)

- [x] 2.1 Construir la sección «Memoria» en ajustes del agente (lista, búsqueda, edición/borrado) con acceso propietario/admin y verificar con feature tests del acceso a la memoria
- [x] 2.2 Implementar el servidor MCP «memoria» en el bridge (`recordar`/`releer`/`olvidar`) y verificar con tests de la puerta que las herramientas leen/escriben solo la memoria del propio agente
- [ ] 2.3 Prefijar memoria + síntesis + sala compartida al prompt entregado al runtime (sin tocar el mensaje persistido) y verificar con tests que el contexto incluye la memoria y el historial guarda el mensaje original
- [ ] 2.4 Implementar el botón «Compartir recuerdos con el resto de agentes del usuario» (copiar memoria en la sala del usuario) y verificar con tests que la sala es de lectura y no permite ediciones por agentes

## 3. Curador y ajustes del sistema

- [ ] 3.1 Implementar el job `TaapMemoryCurate` (agrega eventos persistidos → LLM por Model Proxy → síntesis; fallback heurístico; salta en turnos activos) y verificar con tests unit y de job que escribe la síntesis y no falla al modelo
- [ ] 3.2 Construir la página admin «Ajustes del sistema» (después de «Salud») con la configuración del modelo del curador y validación contra el registro de modelos, y verificar con feature tests del acceso (403 no-admin) y de guardado/validación (422)

## 4. Comunicación entre agentes

- [ ] 4.1 Implementar el job `AgentChannelSend` (entrega inmediata si el destinatario está listo, encolado FIFO si ocupado, arranque si offline) y verificar con tests de los tres casos
- [ ] 4.2 Persistir el mensaje de canal en el chat del destinatario (`author='agent'`, `meta.kind='channel'`, `meta.sender_agent_id`) y renderizarlo en el chat con distintivo de agente emisor, y verificar con tests de historial y de renderizado
- [ ] 4.3 Exponer el envío entre agentes (servicio + API + UI del chat) con validación de propietario, y verificar con tests de envío (202/400 según el estado y el acceso)

## 5. Auditoría y cierre

- [ ] 5.1 Registrar en `audit_log` las acciones de compartir/editar/borrar memoria y sala y verificar con tests de auditoría
- [ ] 5.2 Ejecutar la suite de tests completa y verificar la navegación (página de ajustes del sistema tras «Salud») y la sección «Memoria» manualmente o con tests de integración

## Workflow follow-up

- Archive the change after the project's review requirements are satisfied.
- Verify the archived result.
