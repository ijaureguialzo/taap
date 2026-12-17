# model-management Specification

## Purpose

Permite al administrador definir proveedores de modelos de IA (endpoints compatibles con la API de OpenAI o de Anthropic) y a cada usuario elegir el modelo de sus agentes, con un proxy de modelos como único punto de salida de la inferencia.

## Requirements

### Requirement: Provider definition
El administrador SHALL poder definir proveedores de modelos con nombre, URL base, clave API (secreta) y lista de modelos, declarando el formato de la API del endpoint (compatible con OpenAI o con Anthropic).

#### Scenario: Add provider
- **WHEN** el admin guarda un proveedor nuevo con endpoint y clave válidos
- **THEN** el proveedor y sus modelos quedan disponibles para la configuración de agentes

#### Scenario: Invalid endpoint
- **WHEN** el admin guarda un proveedor cuyo endpoint no supera la comprobación de conectividad del sistema
- **THEN** el sistema reporta el fallo y marca el proveedor como no sano

### Requirement: Model list discovery
Para todo proveedor, cualquiera que sea el formato de su API (compatible con OpenAI o con Anthropic), el sistema SHALL obtener la lista de modelos desde la ruta de modelos del endpoint cuando el admin lo guarda o comprueba la conectividad, permitiendo al admin editar manualmente la lista obtenida.

#### Scenario: Auto-discovery
- **WHEN** el admin guarda un proveedor OpenAI-compatible
- **THEN** los modelos disponibles se pueblan desde el endpoint y el admin puede añadir o quitar modelos de la lista

#### Scenario: Auto-discovery Anthropic
- **WHEN** el admin guarda un proveedor de formato Anthropic con endpoint y clave válidos
- **THEN** los modelos disponibles se pueblan desde la ruta de modelos del endpoint Anthropic y el admin puede añadir o quitar modelos de la lista

#### Scenario: Comprobar la conectividad
- **WHEN** el admin pulsa «comprobar conectividad» de un proveedor cuyo endpoint responde con una lista de modelos válida
- **THEN** los modelos ausentes se crean en el catálogo y los existentes se actualizan de forma aditiva (capacidades detectadas y campos vacíos, sin eliminar ni sobrescribir valores curados), y el sistema lo muestra al admin distinguiendo entre modelos creados y modelos actualizados

### Requirement: Per-agent model selection
El usuario SHALL poder elegir por agente un modelo de entre los proveedores cuyo formato sea compatible con el runtime del agente según las capacidades declaradas en el registro; el sistema SHALL excluir de la selección los modelos de proveedores con formato incompatible en todas las superficies de selección (web, app y API). El modelo seleccionado SHALL mostrarse en el agente. Cambiar el modelo SHALL surtir efecto en el agente sin perder su sesión.

#### Scenario: Switch model
- **WHEN** un usuario cambia el modelo de un agente y guarda
- **THEN** el agente usa el modelo nuevo a partir de la siguiente interacción conservando su sesión

#### Scenario: Incompatible format filtered
- **WHEN** un usuario elige modelo para un agente cuyo runtime consume solo el formato Anthropic y existen proveedores disponibles en ambos formatos
- **THEN** el selector ofrece únicamente los modelos de los proveedores de formato Anthropic

#### Scenario: Dual-format runtime
- **WHEN** un usuario elige modelo para un agente cuyo runtime consume ambos formatos y existen proveedores en OpenAI y en Anthropic
- **THEN** el selector ofrece los modelos de todos los proveedores disponibles

### Requirement: Model proxy
El sistema SHALL enrutar las peticiones de inferencia de los agentes a través de un proxy dentro del orquestador, inyectando las credenciales del proveedor en la salida. Las claves API reales de los proveedores SHALL no ser visibles para los agentes, sus contenedores ni los usuarios.

#### Scenario: Key stays on the server
- **WHEN** un agente llama al Model Proxy
- **THEN** el proxy adjunta la clave del proveedor en la petición saliente y el contenedor del agente nunca ve la clave real

#### Scenario: Agent without Internet
- **WHEN** un agente sin acceso a Internet realiza una llamada de modelo
- **THEN** la llamada tiene éxito a través del proxy sobre la red interna

### Requirement: Responses wire passthrough
El Model Proxy SHALL servir passthrough del wire `responses` de la API OpenAI (`/v1/responses`): autenticar con el token del agente, registrar el request en el log, y reenviar la petición y la respuesta (JSON y `text/event-stream`) al proveedor sin transformación del cuerpo — el runtime Codex habla Responses nativo y el proxy no conoce su esquema. Los proveedores que no soportan `/v1/responses` devolverán un error claro del proxy (501/400) en lugar de silenciar el request.

#### Scenario: Codex streams through the proxy
- **WHEN** un agente con runtime Codex llama a `/v1/responses` con su token
- **THEN** el proxy reenvía al proveedor la petición intacta y regresa la respuesta (incluido el stream SSE) sin alterar el cuerpo

#### Scenario: Provider without Responses support
- **WHEN** un request `/v1/responses` llega a un proveedor cuyo upstream no implementa la ruta
- **THEN** el proxy devuelve un error legible (no un 200 vacío ni un hang) y lo registra en el log de peticiones

### Requirement: Per-agent entitlement
Cada agente SHALL poder llamar al Model Proxy únicamente con su propio token y únicamente para el proveedor y modelo configurados para ese agente.

#### Scenario: Foreign token rejected
- **WHEN** un agente presenta al Model Proxy el token de otro agente
- **THEN** la petición se rechaza

### Requirement: Provider failure surfacing
Cuando el proveedor configurado sea inalcanzable o devuelva errores, el sistema SHALL hacer visible el fallo al propietario del agente en su estado y en su chat.

#### Scenario: Provider down
- **WHEN** el endpoint del proveedor de un agente deja de responder
- **THEN** el agente muestra estado «error» y el siguiente mensaje del usuario muestra el error de proveedor en el chat

### Requirement: Catálogo compartido de proveedores y modelos
El sistema SHALL mostrar a todo usuario autenticado el catálogo completo de proveedores y modelos. Los usuarios no administradores verán el catálogo en solo lectura: podrán consultarlo, pero no crear, editar ni borrar. Solo los administradores SHALL poder crear, editar y borrar proveedores y modelos, y cada acción de escritura SHALL estar protegida en el servidor: un no-administrador que intente una escritura recibe un error claro sin modificación de datos.

#### Scenario: No-admin consulta el catálogo
- **WHEN** un usuario no administrador abre la página de proveedores
- **THEN** ve todos los proveedores del sistema con su estado, sin acciones de crear, editar, borrar ni comprobar

#### Scenario: No-admin intenta escribir
- **WHEN** un usuario no administrador intenta guardar o borrar un proveedor o un modelo
- **THEN** el sistema rechaza la acción con un error claro y no se modifica ningún dato

#### Scenario: Admin gestiona el catálogo
- **WHEN** un administrador abre la página de proveedores o de modelos
- **THEN** ve todos los elementos con las acciones de crear, editar, borrar y comprobar conectividad

### Requirement: Salud de proveedor visible en el catálogo
El sistema SHALL mostrar en el catálogo de proveedores el estado de salud de cada uno (sano o no sano) y la fecha y hora de la última comprobación de conectividad. El estado se persiste: el catálogo lo muestra sin exigir una nueva comprobación en cada visita.

#### Scenario: Proveedor no sano visible
- **WHEN** un proveedor no supera una comprobación de conectividad
- **THEN** el catálogo lo muestra marcado como no sano con la fecha y hora de la última comprobación

#### Scenario: Proveedor sano visible
- **WHEN** un proveedor supera una comprobación de conectividad
- **THEN** el catálogo lo muestra como sano con la fecha y hora de la comprobación

### Requirement: Edición de modelos
El administrador SHALL poder editar un modelo existente: identificador en el proveedor, nombre, ventana de contexto, tokens máximos y capabilities. El proveedor al que pertenece un modelo SHALL ser inmodificable desde la edición: para moverlo a otro proveedor se elimina el modelo y se crea el nuevo. La edición de un modelo en uso por agentes no interrumpirá la sesión de los agentes.

#### Scenario: Editar un modelo en uso
- **WHEN** un administrador edita el nombre o la ventana de contexto de un modelo asignado a un agente y guarda
- **THEN** los cambios quedan persistidos y el agente sigue operando con los nuevos datos sin perder su sesión

#### Scenario: Proveedor inamovible
- **WHEN** un administrador abre la edición de un modelo
- **THEN** el proveedor no es modificable en el formulario (moverlo a otro proveedor requiere borrarlo y crearlo allí)

### Requirement: Borrado con aviso de impacto
Al borrar un modelo o un proveedor, el sistema SHALL mostrar al administrador el impacto antes de confirmar: el número de agentes que usan ese modelo, o el número de modelos y de agentes afectados en el caso de un proveedor. Tras el borrado, los agentes afectados quedarán sin modelo y el sistema seguirá permitiendo gestionarlos; el Model Proxy rechazará sus llamadas de modelo hasta que se les asigne uno nuevo.

#### Scenario: Borrar un modelo en uso
- **WHEN** un administrador borra un modelo usado por tres agentes
- **THEN** la confirmación le avisa de que tres agentes quedarán sin modelo y, al confirmar, los agentes siguen existiendo y gestionables

#### Scenario: Borrar un proveedor con modelos en uso
- **WHEN** un administrador borra un proveedor cuyos modelos están en uso por agentes
- **THEN** el aviso incluye el número de modelos y de agentes afectados antes de confirmar

### Requirement: Marcado de modelos de proveedores no sanos en el selector
En el selector de modelos de la página de creación de agentes, el sistema SHALL marcar los modelos cuyo proveedor esté marcado como no sano, para que el usuario elija con conocimiento de su estado. Los modelos de proveedores sanos se muestran sin marca, y todos los modelos (sanos o no) siguen siendo seleccionables: la marca es informativa, no bloqueante.

#### Scenario: Modelo de proveedor no sano marcado
- **WHEN** un proveedor está marcado como no sano y un usuario abre la página de creación de agentes
- **THEN** los modelos de ese proveedor aparecen atenuados con la etiqueta «no sano» en el selector

#### Scenario: Selección no bloqueada
- **WHEN** un usuario selecciona un modelo cuyo proveedor está marcado no sano
- **THEN** el sistema permite crear el agente con ese modelo

### Requirement: Lista de modelos filtrable por runtime
La API de lista de modelos SHALL aceptar un filtro opcional por runtime, devolviendo solo los modelos de proveedores con formato compatible con ese runtime. Sin filtro, SHALL devolver todos los modelos.

#### Scenario: Filtrado por runtime
- **WHEN** un cliente consulta la lista de modelos con filtro por un runtime de solo formato Anthropic
- **THEN** la API devuelve únicamente los modelos de proveedores de formato Anthropic

#### Scenario: Sin filtro
- **WHEN** un cliente consulta la lista de modelos sin parámetro de runtime
- **THEN** la API devuelve todos los modelos

### Requirement: Compatibilidad modelo-runtime en la API
La creación o actualización de agentes SHALL validar el formato del modelo contra el runtime del agente. Si son incompatibles, la API SHALL devolver un error de validación claro y el agente no quedará con ese modelo.

#### Scenario: La API rechaza un par incompatible
- **WHEN** un cliente crea o actualiza un agente con un modelo cuyo proveedor tiene un formato incompatible con el runtime del agente
- **THEN** la API devuelve un error de validación claro y el agente no queda con ese modelo

### Requirement: Información de proveedor en la lista de modelos
La respuesta de la lista de modelos SHALL incluir, para cada modelo, el formato de su proveedor y el estado de salud del proveedor, para que los clientes puedan mostrarlos.

#### Scenario: El payload identifica formato y salud
- **WHEN** un cliente consulta la lista de modelos
- **THEN** cada modelo incluye el formato de su proveedor (OpenAI, Anthropic u otro) y su estado de salud

### Requirement: El sondeo de salud presenta la misma identidad que el proxy
La comprobación de salud de un proveedor SHALL usar la misma identidad
upstream que el proxy de modelos hacia ese proveedor, tanto en la
autenticación como en el `Host`: con un `base_url` en
`host.docker.internal`, el sondeo SHALL presentar como `Host`
`127.0.0.1[:puerto]` — la dirección por la que el gateway se ve a sí mismo,
igual que el proxy; y SHALL autenticar con el esquema del formato del
proveedor — `x-api-key` y `anthropic-version` para Anthropic,
`Authorization: Bearer` para el resto. Un gateway que sirva el tráfico de
agentes a través del proxy SHALL marcarse sano: el veredicto no depende
del alias de red del contenedor orquestador ni de una autenticación
distinta de la que el proxy usa.

#### Scenario: Gateway con restricción de Host
- **WHEN** un gateway OpenAI-compatible (p. ej. llama.cpp con
  `--allowed-host`) solo acepta `Host: 127.0.0.1` y su `base_url` está
  declarada con `host.docker.internal`
- **THEN** la comprobación de salud presenta `Host: 127.0.0.1:puerto`,
  recibe 200 y el catálogo muestra el proveedor como sano

#### Scenario: Sincronía probe/proxy
- **WHEN** el proxy de modelos enruta peticiones de un agente al upstream
  con éxito
- **THEN** la comprobación de salud del mismo proveedor devuelve el mismo
  veredicto que el tráfico real (no sano solo si el gateway también falló
  para el proxy)

#### Scenario: Endpoint Anthropic con clave válida
- **WHEN** se comprueba la salud de un proveedor de formato Anthropic con
  clave válida
- **THEN** el sondeo envía `x-api-key` y `anthropic-version` (no
  `Authorization: Bearer`), recibe 200 y el proveedor queda marcado sano

### Requirement: Model usage persistence
El sistema SHALL persistir, por petición a través del Model Proxy, una entrada de uso con el agente, el proveedor, el modelo, los tokens de entrada/salida (cuando el upstream los declare), el código de estado upstream y la latencia, para consolidar costes y detectar comportamientos anómalos. La persistencia SHALL ser best-effort: si la escritura falla, la respuesta del proxy se sirve igualmente.

#### Scenario: Usage recorded per request
- **WHEN** un agente hace una petición al Model Proxy
- **THEN** se persiste una entrada con agente, proveedor, modelo, tokens entrada/salida, estado y latencia

#### Scenario: Usage write failure does not break inference
- **WHEN** la escritura de la entrada de uso falla
- **THEN** el proxy devuelve la respuesta al agente sin cambio

#### Scenario: Streaming response
- **WHEN** un cliente pide una respuesta en streaming y el upstream la devuelve
- **THEN** la entrada de uso refleja lo que el proxy sintetiza de la respuesta (tokens al final de stream = 0 si el upstream no lo declara)

### Requirement: Model usage aggregates (admin)
El sistema SHALL exponer agregados de uso por agente y por proveedor —requests, tokens entrada/salida, errores y latencia media— para el administrador, tanto en la vista web como vía API v1. Los agregados SHALL reproducirse por periodo y SHALL estar restringidos a admins.

#### Scenario: Aggregates by agent
- **WHEN** un admin consulta los agregados de uso de un agente
- **THEN** la respuesta muestra requests, tokens entrada/salida, errores y latencia media para ese agente en el periodo seleccionado

#### Scenario: Aggregates by provider
- **WHEN** un admin consulta los agregados de uso de un proveedor
- **THEN** la respuesta muestra los mismos agregados limitados a todas las peticiones de ese proveedor en el periodo seleccionado

#### Scenario: Non-admin denied
- **WHEN** un usuario no admin consulta los agregados de uso vía API v1
- **THEN** el sistema responde con error 403

### Requirement: Model usage endpoint (API v1)
El sistema SHALL exponer `GET /api/v1/usage` con filtros `agent_id`, `provider_id` y rangos de fechas, respondiendo con la forma `{ data, total, page, ... }` paginada, accesible solo para admins.

#### Scenario: Usage by API with filters
- **WHEN** un admin llama a `GET /api/v1/usage?agent_id=<id>&from=<fecha>&to=<fecha>`
- **THEN** la API responde con las entradas de uso coincidentes y sus agregados en el periodo

### Requirement: Embedding model capability
El sistema SHALL admitir una capability `embedding` en el catálogo: un modelo con `embedding` SHALL ser utilizable solo en el ajuste global `knowledge.embedding_model` y SHALL quedar excluido de la selección de agentes. Los modelos `embedding` SHALL ser de proveedores OpenAI-compatible (la API de embeddings no existe en Anthropic).

#### Scenario: Embedding model created
- **WHEN** el admin crea un modelo con capability `embedding` sobre un proveedor OpenAI-compatible
- **THEN** el modelo aparece en el catálogo con la capability `embedding` y no en los selectores de agentes

#### Scenario: Embedding model excluded from agent selection
- **WHEN** un usuario abre el selector de modelo para un agente
- **THEN** los modelos con capability `embedding` no aparecen en el selector

#### Scenario: Anthropic provider cannot carry embedding
- **WHEN** el admin intenta marcar un modelo de un proveedor Anthropic con la capability `embedding`
- **THEN** el sistema rechaza la operación con un mensaje claro

### Requirement: Model discovery capability hints
El descubrimiento SHALL registrar en la fila del modelo las capacidades estructuradas que el endpoint reporta (`vision`, `decision`), y rellenar los campos vacíos sugeridos (`name`, `context_window`, `max_tokens`). En las filas existentes el refresco SHALL ser aditivo: conservar siempre las capabilities y campos curados a mano.

#### Scenario: Discovery with vision hint
- **WHEN** el admin guarda un proveedor cuyo endpoint devuelve `architecture.vision: true` para un modelo ausente
- **THEN** el modelo se crea con capability `vision` en el catálogo

#### Scenario: Discovery with Anthropic image hint
- **WHEN** el admin comprueba un proveedor cuyo endpoint devuelve `capabilities.image_input.supported: true` para un modelo ausente
- **THEN** el modelo se crea con capability `vision` en el catálogo

#### Scenario: Discovery with decision hint
- **WHEN** el admin guarda o comprueba un proveedor cuyo endpoint devuelve para un modelo la señal estructurada de salida estructurada (`capabilities.structured_outputs.supported: true` en Anthropic, o `supported_parameters` con `response_format` en OpenAI-compatible)
- **THEN** el modelo se crea con capability `decision` en el catálogo

#### Scenario: Discovery fills empty fields
- **WHEN** el admin comprueba un proveedor y un modelo existente no tiene `name` sugerido, `context_window` o `max_tokens` rellenado
- **THEN** el refresco rellena solo los campos vacíos del modelo

#### Scenario: Existing row untouched
- **WHEN** el descubrimiento encuentra un modelo ya existente con capabilities o campos curados a mano
- **THEN** el refresco no modifica ni elimina sus capabilities manuales ni sus campos curados; únicamente añade lo detectado de forma aditiva

### Requirement: Decision model capability
El sistema SHALL admitir una capability `decision` en el catálogo de modelos. Un modelo con `decision` SHALL ser un modelo que acepta una entrada estructurada y solo devuelve una respuesta estructurada. La capability SHALL ser un marcador libre: sin restricción de proveedor y sin exclusión de la selección de agentes (misma disciplina que `vision`). El admin SHALL poder marcarla manualmente (UI y API) y el descubrimiento SHALL registrarla cuando el endpoint la reporta.

#### Scenario: Admin marks decision
- **WHEN** un administrador crea o edita un modelo marcando la capability «Decisión»
- **THEN** el modelo queda en el catálogo con la capability `decision` visible y sigue siendo seleccionable para agentes

#### Scenario: Decision models remain selectable for agents
- **WHEN** un usuario abre el selector de modelo de un agente
- **THEN** los modelos con capability `decision` aparecen junto a los demás modelos compatibles

#### Scenario: Discovery records decision
- **WHEN** el admin guarda o comprueba un proveedor cuyo endpoint devuelve para un modelo la señal estructurada de salida estructurada (`capabilities.structured_outputs.supported: true` en Anthropic, o `supported_parameters` con `response_format` en OpenAI-compatible)
- **THEN** el modelo — creado o ya existente — queda en el catálogo con la capability `decision`
