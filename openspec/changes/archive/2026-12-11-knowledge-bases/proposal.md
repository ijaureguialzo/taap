# Proposal

## Why

Hoy los agentes no tienen una forma controlada de consultar documentación de referencia: todo el contexto del agente llega por chat o por el prompt, y el contenido de ficheros (PDF, DOCX, Markdown, imágenes) no es consultable de forma eficiente desde el agente. Hace falta una **base de conocimiento** que invite archivos a un flujo RAG local y la exponga a los agentes de forma pluggable (conectar/desconectar en cualquier momento), con permisos por usuario.

Esto es la última pieza del ciclo de contenido de TAAP: agentes que pueden leer fuentes, con aislamiento y trazabilidad, en el modelo de despliegue local que ya existe.

## What Changes

- Capacidad nueva **`knowledge-bases`**: bases de conocimiento creadas por el usuario, con archivos convertidos a Markdown (MarkItDown) y/o captioning visual (modelo de visión global), chunkeados y embedeados en Postgres/pgvector.
- **Pluggable por agente**: tabla `agent_knowledge_bases` + servidor MCP `base_conocimiento` renderizado en `mcp.json` y servido por el bridge de MCP existente, con bloque de prompt que lista las bases conectadas. Connect/disconnect sin perder la sesión del agente.
- **Reparto de permisos**: owner + admin con control total; compartir con **usuarios seleccionados** (`read` | `read_write`) o con **todos** (un nivel `read` | `read_write`). Escritura solo web/API; los agentes solo consultan.
- **Ingesta asíncrona** en cola (`pending → converting → ready/failed`) con mismo límite de subida que el FS compartido.
- **Ajustes de sistema globales**: `knowledge.embedding_model` (solo OpenAI-compatible, capability `embedding`) y `knowledge.vision_model` (capability `vision`).
- **API v1** con paridad de web para CRUD/archivos/shares/agentes.
- **Backup**: el bundle incluye los archivos originales de KB (extensión del manifiesto de hashes).

**BREAKING**: ninguno — cambio aditivo.

## Capabilities

### New Capabilities

- `knowledge-bases`: bases de conocimiento con archivos, ingesta async, búsqueda vectorial y conexión pluggable por agente.

### Modified Capabilities

- `model-management`: capability `embedding` en el catálogo; modelo global de plataforma restringido a OpenAI-compatible; los modelos embedding quedan excluidos de la selección de agentes; el descubrimiento de modelos registra hints de capacidades reportados por el proveedor.
- `backup-restore`: el bundle incluye el directorio de archivos originales de las bases de conocimiento y sus hashes.

## Impact

- **Base de datos**: 5 tablas nuevas + extensión `pgvector` (`pgvector/pgvector:pg16` en lugar de `postgres:16`).
- **Catálogo de modelos**: nueva capability `embedding`; filtros y gestión de capacidades.
- **Ajustes del sistema**: nueva sección "Bases de conocimiento" con dos ajustes globales.
- **Bridge MCP**: servidor `base_conocimiento` (inline-as-catalog).
- **Contenedor**: `python3` + MarkItDown (extras PDF/DOCX/PPTX/XLSX/HTML) en la imagen del orquestador.
- **API v1**: nuevos endpoints para KB/archivos/shares/agentes.
- **Backup**: directorio de archivos originales de KB en manifest.
- **iOS**: paridad API sin cambios de UI en esta versión.
