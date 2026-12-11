# Design

## Context

See proposal.md - Why. TAAP ya tiene los patrones que esta funcionalidad reutiliza: el pipeline de chat (`ChatService` + `EventSink` + cola `taap-bridge`), la puerta MCP por agente (`/api/mcp/agents/{id}/bridge`, `McpBridgeController`), el bloque de prompt FS (`ConfigRenderer::fsPromptBlock`), la página de ajustes de sistema (`Settings\Index`), el patrón de settings (`Support\Settings`), el backup (`taap:backup`). Todo lo nuevo se construye sobre esos patrones sin introducir servicios nuevos.

## Goals / Non-Goals

**Goals**
- Base de conocimiento (KB) por usuario con archivos convertidos a texto, chunkeados y embedeados en pgvector.
- Compartición por usuario con dos niveles (`read` / `read_write`) y dos alcances (`selected` / `all`).
- Agentes conectables de forma pluggable (conexión/desconexión en caliente) que consultan la KB vía MCP.
- Ingesta async con estados visibles por archivo.
- Backup que incluye los archivos originales.

**Non-Goals**
- Escritura de la KB por el agente (solo web/API).
- Ranking híbrido BM25+vector (fase futura).
- OCR Tesseract local o parsing layout-aware (docling/liteparse): MarkItDown + modelo de visión cubren PDF/DOCX/PPTX/XLSX/HTML/EPUB y JPEG/PNG.
- UI específica iOS de KBs (solo paridad API).
- Modelo de embeddings por KB (un modelo global por plataforma).

## Decisions

### D1 — pgvector en el Postgres existente (no un contenedor nuevo)
`postgres:16` → `pgvector/pgvector:pg16` (image swap, mismo `/var/lib/postgresql/data`, mismo `pg_dump` y backup). Tablas nuevas en migraciones normales; `CREATE EXTENSION IF NOT EXISTS vector` como parte de la migración inicial.
*Alternativa descartada:* contenedor dedicado (Qdrant/Weaviate/Milvus) — añade servicio stateful, volumen, backup y un segundo origen de verdad, sin beneficio a la escala de KB (miles a decenas de miles de chunks). El acceso al vector pasa por un `KnowledgeRepository` que se puede cambiar detrás de interfaz si el volumen lo exige (migración documentada, no en esta versión).

### D2 — Directorio de archivos originales: `/data/kb/<slug>/`
Estado de la KB y sus archivos viven en un volumen nuevo (`TAAP_KB_ROOT`, por defecto `/var/lib/taap/kb`, montado en `/data/kb` en orquestador y cola) — paralelo a `TAAP_FS_ROOT`. Los archivos originales y el Markdown derivado se guardan ahí con la misma disciplina de backup; nunca bajo el FS compartido (la compartición es por KB, no por ruta).

### D3 — Pipeline de ingestión async (job cola)
`KnowledgeIngest` en la cola `taap-queue` (mismas imágenes y contenedor que el orquestador):
1. Guarda el archivo original en `/data/kb/<slug>/` (hash sha256).
2. Convierte a texto: texto plano/Markdown read directo; formatos documentales vía MarkItDown (CLI `markitdown <file> -o <out>.md`, vía Symfony Process); **JPEG/PNG vía el modelo de visión global** (chat-completions con `content: [{type: "text", ...}, {type: "image_url", ...}]`, image en data-URL base64).
3. Chunking en PHP (~1500-1800 chars ≈ 400-450 tokens por chunk, solape ~15%).
4. Embebe batches (~64 por llamada) vía `{base_url}/embeddings` (OpenAI-compatible) con la clave del proveedor (el job corre dentro del orquestador; la clave nunca sale).
5. Guarda chunks + `vector` en pgvector; `status: ready | failed` (con mensaje).

*Alternativa descartada:* pipeline Python completo — obligaría a que el proceso PHP o el job cola invocaran Python para todo (incluye el paso de embedding). La conversión MarkItDown es el único paso Python; chunking y embeddings son PHP retenidos (sin pérdida de rendimiento).

### D4 — Chunk embedding: modelo global, dimension libre
El modelo de plataforma (abajo, D9) es único → dimensión fija por configuración; la columna `embedding vector` es sin dimensión (`vector` no declarado con `(N)`), así el cambio de modelo no exige migraciones de tipo y es el cambio natural en `ALTER TABLE` en caso de incoherencia. Índice HNSW con `vector_cosine_ops`.

### D5 — Cambio de modelo de embeddings: re-embedding de toda la KB
Cambiar `knowledge.embedding_model` invalida todos los vectores. El job `KnowledgeReembed` corre en cola: relee el Markdown derivado de cada archivo (no vuelve a correr MarkItDown ni el modelo de visión), vuelve a chunkear y re-embebe. El archivo queda `converting` a nivel de KB, luego `ready`.

### D6 — Pluggable: servidor MCP `base_conocimiento` en el bridge
- `mcp.json` del agente renderiza `base_conocimiento` como HTTP server apuntando a `?server=base_conocimiento` (mismo patrón que los servidores de catálogo). El agente lo ve en su lista de tools en cada turno.
- El bridge (`McpBridgeController`) resuelve `base_conocimiento` inline (igual que `memoria`):
  - `list_bases`: KBs conectadas a ese agente (id, nombre, descripción).
  - `consultar_base_conocimiento(kb_id, consulta, n)`: valida conexión → embed(consulta) → `ORDER BY embedding <=> q LIMIT n` → chunks con `original_name`, `ord`, `score`.
- El bloque de prompt del agente (`promptWithFs`-style) lista las KBs conectadas.
- `agent_knowledge_bases` (`agent_id`, `knowledge_base_id`, unique) — sync desde la vista de ajustes del agente (mismo patrón que `agent_mcp_servers`).

*Alternativas descartadas:* un servidor MCP por KB en el render (ruido en `mcp.json` y re-render frecuente para N KBs; el sync es equivalente pero introduce N server names por agente); memoria-style (no registrada en `mcp.json` → el agente no la ve; descartada por no llegar a la superficie de los agentes).

### D7 — Permisos: owner + admin + shares
- Owner y admin: control total (CRUD, archivos, shares). No listado en `shares`; owner es siempre `read_write+`.
- Shares: tabla `knowledge_base_shares` (`knowledge_base_id`, `user_id`, `level: read | read_write`) para alcance `selected`.
- Scope `all`: columna `share_level: read | read_write` en la KB; aplica a todos los usuarios excepto al owner (owner siempre full).
- Los agentes conectados solo pueden consultar (`read`). Conexión requiere nivel `read` o `read_write` en la KB.
- Auditoría en `audit_log` para crear/editar/borrar/share/archivos/conexiones (mismo patrón que memoria).

### D8 — Web UI + API v1
- `/kb` + `/kb/{kb}` (listado, detalle, subida, reproceso, borrado, shares, agentes conectados) — Livewire siguiendo el patrón de `/files` y `/mcp`.
- `agent settings`: nueva sección "Bases de conocimiento" con checkboxes de conexión (igual que MCP/FS mounts).
- API v1: `/api/v1/knowledge-bases` (CRUD, shares, archivos, conexiones) con paridad web (mismo contrato para iOS en v2).

### D9 — Settings globales (`Settings\Index`)
Nuevo bloque en la página de ajustes del sistema con dos selectors:
- `knowledge.embedding_model`: solo proveedores tipo `openai` con modelos con capability `embedding`.
- `knowledge.vision_model`: modelos con capability `vision`.
Ambos siguen el patrón de `memory.curator_model` (BD gana sobre config; validación; auditoría).

**Embedding dimension**: validación en guardado (provider type `openai` + capability `embedding`).

### D10 — Backup extendido
`taap:backup` añade la copia de `/data/kb/<slug>/` al bundle y al manifiesto sha256; restore la reinserta en el mismo orden y verifica hashes (D1/D2).

### D11 — Catálogo de modelos: capability `embedding` + hints de descubrimiento
- Capability `embedding` (check-box en el formulario de modelos). Validación: solo proveedores OpenAI-compatible. Exclusión del selector de agentes por capability.
- Discovery (`discoverModels`): si la respuesta del endpoint de modelos trae hints de capacidades estructurados (`architecture.vision` de OpenRouter, `modalities`/`input_modalities` de OpenAI-compatible, etc.), se guardan en la fila **si no tiene capabilities explícitas** (nunca se sobrescribe la cura manual).

### D12 — Esquema garantizado por migraciones
Tablas nuevas: `knowledge_bases`, `knowledge_base_shares`, `knowledge_base_files`, `knowledge_base_chunks`, `agent_knowledge_bases`. Todas bajo el FTSIndex existente (none). Foreign keys con `cascadeOnDelete` (FK `agent_id` en shares en cascada).

## Risks / Trade-offs

- [Ratio de fallo de MarkItDown en formatos complejos] → el pipeline marca el archivo `failed` con causa legible y la KB sigue utilizable con el resto de archivos; los errores van a logs.
- [Dimensiones de vector desconocidas al crear la columna] → columna sin dimensión (`vector`); los chunks de un embedding distinto se re-embeben antes de servir (D5); si cambia el modelo el esquema no se toca.
- [Cambio de modelo de embeddings invalida vectores] → job async de re-embedding con confirmación explícita; la KB sigue sirviendo el contenido previo hasta que la re-embed corre (chunks antiguos siguen disponibles en la búsqueda; solo se sobrescribe al completarse).
- [Fricción de vision LLM por imagen] → captioning es asíncrono y solo al archivo; el job cola tiene timeout de 10 min por archivo; archivos grandes quedan `failed` con causa clara.
- [Arquitectura sin Python en la imagen actual] → se añade `python3` + MarkItDown a la imagen del orquestador (+~150-300 MB). Alternativa descartada: servicio Python separado (más operaciones, más volumen).
- [Provider sin embeddings] (Anthropic) → el ajuste de embeddings solo permite OpenAI-compatible; si no hay un proveedor OpenAI-compatible configurado, el ajuste queda vacío y la KB no admite ingesta con error claro.

## Migration Plan

1. Imagen `postgres:16` → `pgvector/pgvector:pg16` + `CREATE EXTENSION IF NOT EXISTS vector` (migración de datos, no de esquema).
2. Cinco migraciones nuevas + tests de contrato.
3. Modelo de embeddings en el catálogo (capability `embedding`) + settings.
4. Web UI + API v1 + bridge MCP.
5. Backup/restore extendido.
6. E2E + actualización de docs.
Rollback: remover tablas + revertir `postgres:16` (los datos del volumen se conservan; el downgrade explícito requiere restaurar desde bundle).

## Open Questions

(Ninguno bloqueante.) Detalles de chunking (tamaño exacto de chunk, overlap) son ajustes de implementación y no cambian specs.
