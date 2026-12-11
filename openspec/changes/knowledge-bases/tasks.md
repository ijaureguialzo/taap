# Tasks

## 1. pgvector + migraciones

- [x] 1.1 Reemplazar la imagen `postgres:16` por `pgvector/pgvector:pg16` en `deploy/compose.yaml` y `deploy/Dockerfile` (sin tocar el volumen `taap_pgdata`) y verificar `docker compose config` + `pg_isready` OK
- [x] 1.2 Crear las migraciones `knowledge_bases`, `knowledge_base_shares`, `knowledge_base_files`, `knowledge_base_chunks` (con `embedding vector` y índice HNSW sobre `knowledge_base_chunks`) y `agent_knowledge_bases` (unique `agent_id`+`knowledge_base_id`) y verificar que `php artisan migrate:fresh` corre en sqlite (sin vector) y en postgres (con vector)
- [x] 1.3 Ejecutar `CREATE EXTENSION IF NOT EXISTS vector` vía migración en postgres y verificar `SELECT extname FROM pg_extension` en la BD
- [x] 1.4 Añadir el volumen de archivos originales (`TAAP_KB_ROOT`, por defecto `/var/lib/taap/kb`, montado en `/data/kb` en orquestador y cola) en `deploy/compose.yaml`, `deploy/env.example` y `docs/deployment.md` y verificar `docker compose config`

## 2. Catálogo de modelos: capability `embedding` y hints de descubrimiento

- [x] 2.1 Añadir la capability `embedding` a los modelos (formulario, validación: solo proveedores openai-compatible, filtrado del selector de agentes) y verificar con feature tests que los modelos embedding no aparecen en el selector de agentes
- [x] 2.2 Extender `discoverModels` para registrar hints de capabilities reportados por el proveedor (`architecture.vision`, `input_modalities`/`modalities`) en filas nuevas sin capacidades explícitas y verificar con tests de descubrimiento
- [x] 2.3 Migrar el catálogo desde la sesión actual: ninguna fila existente se toca y `php artisan migrate` no migra datos

## 3. Ajustes de sistema: `knowledge.embedding_model` + `knowledge.vision_model`

- [x] 3.1 Añadir los dos ajustes en `Support\Settings` (mismo patrón que `memory.curator_model`) con validación (`embedding`: solo openai+embedding; `vision`: solo models con vision) y auditoría
- [x] 3.2 Crear la sección "Bases de conocimiento" en `Settings\Index` con ambos selectors filtrados y tests de validación del guardado
- [x] 3.3 Verificar que el cambio de embeddings dispara el re-embedding y que el de visión no lo hace (tests del cambio de modelo y del disparo del re-embedding)

## 4. Servicios: pipeline de ingestión (convertir → chunk → embed)

- [x] 4.1 Implementar `EmbeddingClient` (HTTP `{base_url}/embeddings`, clave del proveedor, batch ~64) y verificar con test unitario mockeando la respuesta
- [x] 4.2 Implementar el paso de conversión MarkItDown (`Symfony Process`, CLI `markitdown`) para formatos documentales y read directo para texto/Markdown; verificar con tests sobre fixtures `.pdf`, `.docx`, `.md`
- [x] 4.3 Implementar el caption de imágenes (modelo de visión global, chat completions con `image_url` data-URL) y verificar con test mockeando el modelo de visión
- [x] 4.4 Implementar el chunking en `KnowledgePipeline` (~1500-1800 chars, solape ~15%) y los tests del chunker con texto y Markdown
- [x] 4.5 Implementar `KnowledgePipeline::ingest(file)` (original → convertir → chunk → embed → guardar → `ready`) y `KnowledgeReembed` (re-lectura de Markdown derivado → re-chunk → re-embed) y verificar con feature tests sobre la BD sqlite (sin pgvector) y la BD real

## 5. Web UI de KBs y agentes

- [ ] 5.1 Añadir las rutas `/kb` y `/kb/{kb}` (listado + detalle, subida y reprocesado, listado de archivos con estados, gestión de shares, agentes conectados) y verificar con feature tests de vistas
- [x] 5.2 Añadir la sección "Bases de conocimiento" en ajustes del agente con checkboxes de conexión (patrón FS mounts/MCP) y verificar con feature test de conexión/desconexión
- [x] 5.3 Añadir el bloque de prompt del agente con las bases conectadas (`promptWithFs`-style) y verificar con test del renderizado del prompt

## 6. API v1 de KBs

- [x] 6.1 Añadir `KnowledgeBaseController` para API v1 (CRUD KB, shares, archivos, conexiones de agentes) con permisos idénticos a web y verificar con feature tests API (mismos escenarios que la spec)
- [x] 6.2 Documentar los endpoints en la sección API de deployment docs (path + params + respuestas) y verificar que la documentación coincide con el código

## 7. Bridge MCP `base_conocimiento`

- [x] 7.1 Renderizar `base_conocimiento` en `mcp.json` de todos los runtimes (mismo patrón que los servidores de catálogo) y verificar el renderizado en los tests del ConfigRenderer (pi/hermes/claude/codex/opencode)
- [x] 7.2 Implementar el bridge (`McpBridgeController`) con los tools `list_bases` y `consultar_base_conocimiento(base_id, consulta, n)` y verificar con tests de la puerta (y de rechazar consultas sobre KBs no conectadas)
- [x] 7.3 Verificar que el bridge acepta consultas sobre KBs conectadas y rechaza las que no lo están (test de acceso de borde)

## 8. Job async de ingestión y re-embedding

- [x] 8.1 Implementar `KnowledgeIngest` (cola, job fuera de sesión, estados `pending` → `converting` → `ready`/`failed`) y verificar con test que la respuesta de subida es no-bloqueante y el estado se refleja
- [x] 8.2 Implementar `KnowledgeReembed` (re-embedding de todas las KBs al cambiar el modelo, job cola, estados) y verificar con test del disparo y su efecto
- [x] 8.3 Verificar que los jobs de ingestión/re-embedding aparecen en la cola y se procesan sin bloquear al orquestador

## 9. Backup extendido

- [ ] 9.1 Extender `taap:backup` para copiar `/data/kb/<slug>/` al bundle y añadir hashes sha256 al manifiesto y verificar con test del comando backup
- [ ] 9.2 Extender `taap:backup:restore` para restaurar los archivos originales de KB junto al resto del estado y verificar con test de restore con hashes válidos e inválidos

## 10. Verificación final

- [ ] 10.1 Ejecutar `php artisan test` completo + `vendor/bin/pint` y verificar que ningún test falla
- [ ] 10.2 Revisar la checklist de la spec con `openspec validate knowledge-bases --strict` y verificar que no hay warnings en la spec nueva ni en los del catálogo de modelos ni del backup
- [ ] 10.3 Documentar KB en `docs/deployment.md` (backup/restore, settings, volumen) y verificar que la documentación coincide con la implementación
