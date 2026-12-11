# knowledge-bases Specification

## Purpose

Bases de conocimiento: archivos (texto, Markdown, PDF, DOCX, PPTX, XLSX, imágenes JPEG/PNG, …) que una vez convertidos a texto se chunkean y se embedean en Postgres/pgvector para que los agentes lo consuman vía búsqueda vectorial, con compartición por usuario y conexión pluggable por agente.

## Requirements

### Requirement: Knowledge base catalog
El sistema SHALL mantener bases de conocimiento con nombre, slug estable, descripción y creador (owner). El owner SHALL poder crear, editar y borrar su base de conocimiento; el administrador SHALL poder administrar cualquier base.

#### Scenario: Owner creates a knowledge base
- **WHEN** el owner crea una KB con nombre válido
- **THEN** la KB persiste con su owner y aparece en la lista del owner

#### Scenario: Owner deletes a knowledge base
- **WHEN** el owner borra su KB
- **THEN** la KB, sus archivos, sus chunks, sus shares y sus conexiones de agentes desaparecen

#### Scenario: Admin oversight
- **WHEN** un administrador abre una KB de otro usuario
- **THEN** puede editar, borrar y gestionar sus shares y archivos

### Requirement: Knowledge base sharing
El sistema SHALL gestionar la compartición de cada KB en dos modos de alcance: **usuarios seleccionados** (un nivel `read` o `read_write` por usuario) y **todos los usuarios** (un único nivel `read` o `read_write` para todo el mundo salvo el owner, que es siempre full). El owner y el administrador SHALL tener control total.

#### Scenario: Selected users, read
- **WHEN** el owner comparte una KB con el usuario B en nivel `read`
- **THEN** B la ve en su lista y puede consultar sus archivos vía agentes, pero no puede subir ni borrar archivos

#### Scenario: Whole system, read/write
- **WHEN** el owner comparte una KB con todo el sistema en nivel `read_write`
- **THEN** todos los usuarios (menos el owner, que es full) la ven y pueden subir, borrar y reprocesar archivos

#### Scenario: No permission
- **WHEN** un usuario no-owner ni shareado abre la KB o consulta su contenido por la API u MCP
- **THEN** el sistema responde con error 403 o lo oculta, sin revelar contenido

### Requirement: File management with statuses
El sistema SHALL permitir al owner, al admin y a los usuarios con `read_write` subir, listar, borrar y reprocesar archivos de una KB, aplicando el mismo límite de subida que el FS compartido (`TAAP_FS_UPLOAD_MAX_SIZE`, 1 GiB por defecto) y el mismo error 413 sobre el límite. Cada archivo SHALL llevar un estado `pending`, `converting`, `ready` o `failed` con mensaje de error legible.

#### Scenario: Upload under the limit
- **WHEN** un usuario con `read_write` sube un archivo válido dentro del límite
- **THEN** el archivo queda con estado `pending` y se encola la ingesta

#### Scenario: Upload over the limit
- **WHEN** un usuario intenta subir un archivo que supera el límite
- **THEN** el sistema rechaza con error 413 y no crea el archivo

#### Scenario: File status transitions
- **WHEN** la ingesta procesa un archivo
- **THEN** el estado transita `pending` → `converting` → `ready` (o `failed` con causa) y queda visible en la KB

### Requirement: Text conversion pipeline
El sistema SHALL convertir archivos a texto: texto plano y Markdown se leen directamente; formatos documentales (PDF, DOCX, PPTX, XLSX, HTML, CSV, JSON, XML, EPUB, ZIP) se convertirán a Markdown vía MarkItDown; imágenes JPEG/PNG se procesarán con el modelo de visión global (captioning). El texto resultante SHALL ser el contenido consultable de la KB.

#### Scenario: Markdown passthrough
- **WHEN** una KB recibe un archivo `.md`
- **THEN** el pipeline lo lee directamente y sin invocar conversioners externos

#### Scenario: PDF conversion
- **WHEN** una KB recibe un `.pdf` y MarkItDown está disponible
- **THEN** el archivo se convierte a Markdown y queda listo para indexar

#### Scenario: Image captioning via global vision model
- **WHEN** una KB recibe un `.jpg` o `.png` y el modelo de visión está configurado
- **THEN** el caption generado por el modelo global de visión se guarda como el texto consultable de la imagen

#### Scenario: Conversion failure
- **WHEN** MarkItDown o el modelo de visión fallan
- **THEN** el archivo queda `failed` con un mensaje legible y la KB sigue utilizable con el resto de archivos

### Requirement: Chunks and embeddings
El sistema SHALL trocear el texto convertido en chunks (~500-800 tokens con solape de 10-15%), guardarlos con metadatos (archivo, orden, nombre original, MIME) y embeberlos con el modelo de plataforma global de embeddings. Los chunks SHALL persistir en pgvector con índice HNSW de coseno.

#### Scenario: Embedding produced
- **WHEN** la ingesta completa un archivo
- **THEN** cada chunk del archivo tiene vector almacenado y el archivo pasa a `ready`

#### Scenario: Embedding model change
- **WHEN** el admin cambia el modelo de embeddings en los ajustes del sistema
- **THEN** todos los chunks de todas las KBs se re-embeben con el modelo nuevo y no quedan chunks huérfanos del modelo anterior

### Requirement: Asynchronous ingestion
El sistema SHALL procesar la ingesta en segundo plano (cola), sin bloquear la respuesta de subida, y SHALL hacer visible el progreso por archivo en la interfaz de la KB.

#### Scenario: Non-blocking upload
- **WHEN** el usuario sube un archivo
- **THEN** la respuesta se devuelve de inmediato y la ingesta corre en cola

#### Scenario: Progress visibility
- **WHEN** la ingesta procesa un archivo
- **THEN** el estado `converting` y finalmente `ready`/`failed` se reflejan en la vista de la KB sin recargar la página

### Requirement: Pluggable agent connections
El sistema SHALL permitir conectar o desconectar una KB de un agente en cualquier momento (web y API). La conexión SHALL surtir efecto en el agente en ejecución sin perder su sesión, y el bloque de prompt del agente SHALL listar las KBs conectadas (nombre y descripción).

#### Scenario: Connect and use
- **WHEN** el owner conecta una KB a su agente y lo recrea/reinicia
- **THEN** el agente ve la KB en su lista de bases conectadas y la puede consultar por el bridge MCP

#### Scenario: Disconnect
- **WHEN** el owner desconecta una KB del agente
- **THEN** la KB deja de ser consultable por ese agente y desaparece del bloque de prompt

### Requirement: Agent query via MCP bridge
El sistema SHALL exponer a cada agente un servidor MCP `base_conocimiento` (servido por el bridge existente) cuyos tools consulten las KBs conectadas a ese agente: `list_bases` y `consultar_base_conocimiento(base_id, consulta, n)`. Las consultas SHALL aplicarse solo sobre las KBs conectadas y SHALL devolver los top-N chunks con nombre original, orden y score de similitud coseno.

#### Scenario: Agent lists connected bases
- **WHEN** el agente llama a `list_bases`
- **THEN** recibe la lista de KBs conectadas a él (id, nombre, descripción)

#### Scenario: Query returns ranked chunks
- **WHEN** el agente llama a `consultar_base_conocimiento` con una consulta
- **THEN** recibe los top-N chunks ordenados por similitud coseno sobre la KB consultada

#### Scenario: Query to an unconnected KB denied
- **WHEN** el agente llama a `consultar_base_conocimiento` con una KB no conectada a él
- **THEN** el sistema rechaza la consulta con un error legible

### Requirement: Knowledge base API v1
El sistema SHALL exponer la gestión completa de KBs por la API pública v1 con paridad web: CRUD de KB, shares, archivos (subida, listado, borrado, reprocesado) y conexiones de agentes. Autenticación por token; permisos idénticos a la web.

#### Scenario: Create KB via API
- **WHEN** el owner presenta datos válidos a la API de KBs
- **THEN** la KB se crea con los mismos permisos que por web

#### Scenario: Agent connection via API
- **WHEN** el owner conecta una KB a un agente por la API
- **THEN** el agente puede consultar la KB igual que por web

### Requirement: Global knowledge settings
El sistema SHALL exponer a los administradores dos ajustes globales en la página de ajustes del sistema: `knowledge.embedding_model` (solo proveedores tipo OpenAI, modelo con capability `embedding`) y `knowledge.vision_model` (modelo con capability `vision`). Ambos SHALL estar validados contra el registro de modelos y SHALL aplicarse a todas las KBs del sistema.

#### Scenario: Embedding model setting
- **WHEN** un admin selecciona un modelo OpenAI-compatible con capability `embedding` y guarda
- **THEN** todos los archivos nuevos de todas las KBs se embeben con ese modelo

#### Scenario: Vision model setting
- **WHEN** un admin selecciona un modelo con capability `vision` y guarda
- **THEN** las imágenes nuevas de todas las KBs se captionan con ese modelo

#### Scenario: Invalid model rejected
- **WHEN** un admin intenta guardar un modelo que no es válido para el ajuste (tipo/capability)
- **THEN** el sistema rechaza el guardado con mensaje claro y no modifica el ajuste
