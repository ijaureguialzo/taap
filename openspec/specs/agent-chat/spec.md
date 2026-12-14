# agent-chat Specification

## Purpose

Permite a los usuarios chatear con sus agentes mediante texto, con streaming de la actividad del agente, cola de turnos, aprobación de acciones y línea de tiempo de actividad, de forma coherente en varios dispositivos.

## Requirements

### Requirement: Text chat with agent
El usuario SHALL poder enviar mensajes de texto a sus agentes y recibir las respuestas del agente con streaming en tiempo real (texto y razonamiento por separado). Todos los mensajes del usuario y las respuestas del agente SHALL persistirse y ser visibles como historial del chat, incluyendo el razonamiento del turno como sección asociada al mensaje.

#### Scenario: Send and receive
- **WHEN** un usuario envía un prompt a un agente en ejecución
- **THEN** la respuesta del agente se muestra con streaming en tiempo real y tanto el prompt como la respuesta aparecen en el historial persistido

#### Scenario: Reasoning visible in history
- **WHEN** el modelo del agente emite razonamiento durante el turno y el mensaje se asienta en el historial
- **THEN** el mensaje del agente muestra el razonamiento como sección diferenciada del texto final (colapsable por defecto), no fundida con él

### Requirement: Turn queueing
Mientras el agente está procesando trabajo, los nuevos mensajes del usuario SHALL encolarse y procesarse en orden FIFO al terminar el trabajo actual, sin pérdidas ni reordenados.

#### Scenario: Multiple messages while busy
- **WHEN** un usuario envía tres mensajes mientras el agente está trabajando
- **THEN** los tres se procesan en el orden enviado y el usuario ve un indicador de encolado para cada uno

### Requirement: Agent activity streaming
El sistema SHALL transmitir la actividad del agente (cambios de estado, invocaciones de herramientas con su resultado, errores y eventos relevantes) a los clientes autorizados conectados mientras ocurre, y el chat SHALL mostrar esa actividad como feed de interacción dentro del flujo de la conversación (no solo como indicador de estado).

#### Scenario: Tool invocation visible
- **WHEN** el agente ejecuta un comando o edita un fichero mientras trabaja
- **THEN** los clientes conectados muestran la actividad (qué herramienta y con qué resultado) en la vista del chat

#### Scenario: Activity recoverable after the run
- **WHEN** un turno termina y el usuario abre o refresca el chat
- **THEN** la actividad del turno (herramientas usadas y sus resultados, errores) sigue siendo visible en el mensaje correspondiente, reconstruida a partir de lo que el sistema persistió

#### Scenario: Error visible
- **WHEN** el agente o su modelo reporta un error durante un turno
- **THEN** el error se muestra como entrada de actividad en el chat y el estado del agente refleja el fallo

### Requirement: Action approval
Cuando el runtime solicite aprobación para una acción, el sistema SHALL presentar la solicitud en el chat con opciones de aceptar y rechazar (y «permitir siempre» cuando el runtime lo soporte). El agente SHALL continuar su trabajo según la decisión del usuario. Si la solicitud se emitió cuando ningún cliente estaba abierto, el sistema SHALL volver a presentarla al abrirse o re-sincronizarse el chat, de modo que nunca quede una espera sin forma de responder. El runtime Pi no tiene sistema nativo de aprobaciones: el sistema SHALL NO presentar solicitudes de aprobación para agentes Pi (ni dialogs, ni tarjetas, ni grants persistidos); el aislamiento de Pi la aportan el contenedor, los binds ro/rw y la red egress.

#### Scenario: Approval denied
- **WHEN** el agente solicita aprobación para ejecutar un comando y el usuario la rechaza
- **THEN** el agente continúa sin ejecutar la acción y reporta el desenlace en el chat

#### Scenario: Approve once
- **WHEN** el usuario selecciona «aceptar una vez»
- **THEN** el comando se ejecuta, el sistema no persiste ningún grant y el mismo comando vuelve a pedir dialog en el siguiente uso

#### Scenario: Approve always
- **WHEN** el usuario selecciona «permitir siempre»
- **THEN** el sistema persiste un grant de la invocación exacta (herramienta + input normalizado) para el agente y la misma invocación se auto-aprueba en usos posteriores

#### Scenario: Approve from mobile
- **WHEN** el usuario está en la aplicación móvil y el agente solicita una aprobación
- **THEN** el usuario puede aceptarla desde la app y el agente prosigue

#### Scenario: Pending approval recovered on open
- **WHEN** el agente pidió una aprobación con la web cerrada y el usuario abre después el chat
- **THEN** el chat muestra la tarjeta de la aprobación pendiente con sus opciones y el agente no queda bloqueado sin forma de resolverla

#### Scenario: Pi never prompts
- **WHEN** un agente Pi ejecuta un comando o cualquier acción (bash, escrituras, lectura)
- **THEN** no se presenta ninguna solicitud de aprobación en el chat y ningún grant es persistido ni auto-aprobado

### Requirement: Persistent approval grants
El sistema SHALL persistir los grants de «permitir siempre» como comandos exactos, por agente: un comando ya aprobado con «siempre» por el dueño del agente se auto-aprueba en turnos y arranques posteriores sin volver a presentar la solicitud, y cada grant puede revocarse. Los grants SHALL ser no aplicables entre agentes: aprobar un comando en un agente no lo auto-aprueba en otro.

#### Scenario: Grant survives restart
- **WHEN** un usuario aprueba «siempre» un comando en uno de sus agentes que soporta aprobaciones y el agente se reinicia después
- **THEN** el mismo comando se auto-aprueba sin volver a pedir dialog

#### Scenario: Grant revoked
- **WHEN** el usuario revoca un grant existente desde la web o la API
- **THEN** el comando vuelve a pedir dialog en el siguiente uso

#### Scenario: Grants file unreadable
- **WHEN** el agente arranca sin un fichero de grants legible o válido
- **THEN** el sistema presenta el dialog de aprobación como si no hubiera grants (nunca auto-aprueba a ciegas)

#### Scenario: Grants are per-agent
- **WHEN** un usuario tiene dos agentes y aprueba «siempre» el mismo comando en uno
- **THEN** el comando se auto-aprueba en el agente aprobado y sigue pidiendo dialog en el otro

### Requirement: Exact-call grants persistence
El sistema SHALL persistir cada grant como la **invocación exacta normalizada** que el runtime emitió en el `approval.request` (herramienta + input, tal como los emite el runtime en su payload), regenerándolo en `/data/approvals.json` en cada grant o revocación, y SHALL ser leído fail-closed por el runtime en cada `canUseTool`. Los agentes que no emitan `grant_key` en el `approval.request` (p. ej. runtime Pi) SHALL NOT persistir grants de este mecanismo.

#### Scenario: Grant key stable across formatting
- **WHEN** el usuario aprueba «siempre» «git status» y el agente ejecuta «git  status» (doble espacio)
- **THEN** la invocación se auto-aprueba sin volver a pedir dialog (la normalización colapsa los espacios internos)

#### Scenario: Grant distinct for different invocations
- **WHEN** el usuario aprueba «siempre» «git status» y el agente ejecuta «git log»
- **THEN** «git log» vuelve a pedir dialog

### Requirement: Grant visibility and revocation
Los grants SHALL ser visibles en la ficha del agente y en la API v1 (lista con la descripción legible guardada junto al grant), y revocables desde ambos.

#### Scenario: Grant visible in web
- **WHEN** un usuario aprueba «siempre» una invocación y abre después la ficha del agente
- **THEN** la lista de grants del agente muestra la descripción legible guardada junto al grant, con una acción de revocar

#### Scenario: Grant revoked via API
- **WHEN** el usuario llama a la API de grants del agente (revocar un grant existente)
- **THEN** la invocación deja de auto-aprobarse en el siguiente uso y la lista de grants del agente la refleja

### Requirement: Pending approval resolved on restart
Cuando un agente se reinicia — por cambio de configuración, comando manual o recreación —, el sistema SHALL resolver las aprobaciones pendientes del agente (igual que al detenerse) y los clientes SHALL dejar de mostrar la tarjeta de aprobación fantasma en el chat.

#### Scenario: Approval card disappears on restart
- **WHEN** el agente está esperando aprobación, el usuario aplica un cambio de configuración que provoca restart, y el agente vuelve a su ciclo normal
- **THEN** la web y la app muestran el chat sin la tarjeta de aprobación pendiente

#### Scenario: Approval survives restart of idle agent
- **WHEN** el agente está esperando aprobación y el usuario NO aplica ningún cambio
- **THEN** la tarjeta de aprobación sigue visible hasta que el usuario la resuelva o el turno termine

### Requirement: Activity timeline
El sistema SHALL registrar una línea de tiempo del trabajo del agente (cambios de estado, eventos clave, resúmenes de trabajo completado) para que un usuario ausente pueda revisar lo sucedido a su vuelta.

#### Scenario: Return after absence
- **WHEN** un usuario abre un agente tras dos horas de ausencia
- **THEN** ve un resumen de lo que hizo el agente mientras no estaba, rematando en el estado actual del agente

### Requirement: Multi-device coherence
Los mensajes enviados desde, y la actividad vista en, cualquier cliente (web o móvil) SHALL aparecer en todos los clientes conectados del usuario para ese agente, en el mismo orden.

#### Scenario: Sync across devices
- **WHEN** un usuario envía un mensaje desde la aplicación móvil
- **THEN** el mensaje y la respuesta del agente también aparecen en su cliente web abierto

### Requirement: Chat access control
Solo el propietario del agente y los administradores SHALL poder ver o enviar mensajes en el chat de un agente.

#### Scenario: Foreign user denied
- **WHEN** un usuario que no es el propietario ni admin intenta abrir el chat de un agente
- **THEN** el sistema deniega el acceso

### Requirement: Chat viewport layout
El editor de chat en la página de detalle del agente SHALL ajustarse a la altura del viewport del navegador: la página no SHALL hacer scroll vertical, el historial de mensajes SHALL expandirse dentro del espacio restante del viewport con scroll interno propio, y el área de entrada con su botón de envío SHALL permanecer siempre visible. La columna lateral (línea de tiempo) SHALL usar scroll interno propio.

#### Scenario: Conversación larga
- **WHEN** la conversación con el agente tiene suficientes mensajes como para exceder la altura del viewport
- **THEN** la página no hace scroll, el historial se desplaza internamente y el campo de entrada permanece visible en la parte inferior de la pantalla

#### Scenario: Columna lateral
- **WHEN** la línea de tiempo de actividad del agente excede la altura disponible
- **THEN** la línea de tiempo se desplaza dentro de su propia columna sin desplazar el resto de la página

### Requirement: Message send triggers
Un usuario autorizado del chat de un agente SHALL poder enviar un mensaje escribiéndolo en el campo y pulsando **Enter**, sin necesidad de pulsar el botón con el ratón. Tras un envío exitoso, el campo SHALL vaciarse y volver a enfocarse para permitir envíos consecutivos.

#### Scenario: Enviar con Enter
- **WHEN** el usuario escribe un mensaje y pulsa Enter con el agente en ejecución
- **THEN** el mensaje se envía, el campo queda vacío y enfocado, y el mensaje aparece en el historial

### Requirement: Message send states
El botón de envío SHALL estar activo si y solo si el campo tiene contenido y el agente puede aceptar mensajes; cuando el agente espera una aprobación, la interfaz SHALL deshabilitar el envío e indicarlo en lugar de aceptar mensajes que el sistema rechazaría. Cuando el usuario envíe a un agente detenido o desconectado, el sistema SHALL arrancarlo y encolar el mensaje para que se procese cuando el agente esté listo.

#### Scenario: Enviar a un agente detenido
- **WHEN** el agente está detenido y el usuario envía un mensaje
- **THEN** el agente se arranca, el mensaje queda encolado y, al estar el agente listo, se procesa y su respuesta se muestra en el chat

#### Scenario: Agente esperando aprobación
- **WHEN** el agente está en estado de espera de aprobación
- **THEN** el botón de envío está deshabilitado con un aviso explicativo y el usuario puede aprobar o denegar la acción pendiente desde el chat

### Requirement: Live events to web client
El cliente web SHALL recibir los eventos en vivo del agente a través del mismo canal que el orquestador emplea para difundirlos (canal público `agent.{id}`), el mismo que usan el resto de clientes: deltas de streaming (texto y razonamiento), cambios de estado, actividad de herramientas, aprobaciones y mensaje final, de modo que la respuesta del agente se muestre en el chat sin necesidad de recargar la página.

La entrega SHALL ser conforme a lo emitido: cada evento (delta, actividad, estado, aprobación, mensaje final) se difunde hacia los clientes **conforme el sistema lo emite**, sin esperar al mensaje final ni pasar por una cola con retardo. Los deltas de texto y razonamiento se coalescen en una cadencia acotada (un único evento por ventana de coalescencia, en el orden emitido), de modo que la tasa de eventos esté limitada por la cadencia y no por la tasa de tokens del modelo.

#### Scenario: Respuesta final sin recargar
- **WHEN** el agente termina de procesar un mensaje del usuario
- **THEN** el cliente web sustituye la burbuja «escribiendo…» por el mensaje finalizado y el historial se actualiza, sin que el usuario tenga que recargar la página

#### Scenario: Token streaming
- **WHEN** el agente está generando su respuesta
- **THEN** el texto (y el razonamiento) aparece progresivamente en la burbuja conforme se genera, sin esperar al mensaje final

#### Scenario: Delta visible apenas emitido
- **WHEN** el agente emite un delta de texto o de razonamiento
- **THEN** el cliente conectado lo muestra en la burbuja en el siguiente ciclo de render, sin acumulación previa en una cola y sin esperar a que termine el turno

#### Scenario: Coalescencia de deltas
- **WHEN** el agente emite varios deltas en la misma ventana de coalescencia
- **THEN** el sistema los publica como un único evento con el texto acumulado en el orden emitido, y el cliente lo pinta de una sola vez

#### Scenario: Status change without reload
- **WHEN** el agente cambia de estado (arrancar, trabajar, esperar aprobación, error, detenerse)
- **THEN** los clientes web conectados actualizan su indicador de estado (texto e icono) sin recargar la página, en la lista y en el detalle del agente

### Requirement: Client fallback without channel
Mientras hay un turno activo (hay una burbuja en streaming o el agente está trabajando), si el canal de eventos no está entregando, el cliente SHALL renovar la vista del chat por sondeo a una cadencia acotada, sin intervención del usuario: el estado del agente, la actividad de herramientas, el mensaje final y el **razonamiento del turno en un colapsable** deben seguir apareciendo en el chat aunque el websocket no entregue. El sondeo SHALL usar la misma regla de acceso que el chat (propietario o admin) y no SHALL exponer los deltas no persistidos (que solo existen en el canal en vivo): el razonamiento que pinta el respaldo es el del mensaje final ya persistido (`meta.thinking`), no un flujo en vivo.

#### Scenario: Canal caído durante un turno
- **GIVEN** un turno activo y el canal de eventos sin entregar (websocket caído o servidor de eventos inaccesible)
- **WHEN** pasa la cadencia de sondeo
- **THEN** el cliente renueva la vista por sondeo y muestra el estado, la actividad y el razonamiento del turno (en un colapsable) sin que el usuario recargue la página

#### Scenario: Razonamiento del turno en el respaldo
- **GIVEN** un turno cuyo mensaje final ya está persistido (con su `meta.thinking`)
- **WHEN** el cliente renueva la vista por sondeo
- **THEN** el razonamiento aparece en el colapsable del mensaje, igual que en la burbuja asentada, sin depender del canal

#### Scenario: Canal recuperado
- **WHEN** el canal de eventos vuelve a entregar
- **THEN** el cliente deja de sondar y vuelve al streaming por canal, sin duplicar mensajes

#### Scenario: Sin turno activo
- **WHEN** no hay ningún turno activo en el agente
- **THEN** el cliente no sondea (el historial ya está completo en el canal y en la BD)

### Requirement: Horas locales del visor
Las marcas de tiempo que la interfaz web muestra (mensajes del chat y ventanas
de la línea de tiempo) SHALL representarse en la zona horaria del visor: el
servidor transmite el instante como valor absoluto (ISO 8601 o Unix) y el
cliente lo formatea; el servidor NO SHALL formatear la hora en su propia zona
horaria como texto final. El instante nunca SHALL pintarse de forma visible en
su formato absoluto: el formateo local se aplica antes de la pintura o el
instante permanece oculto.

#### Scenario: Visor con UTC+1
- **WHEN** un visor en zona UTC+1 envía un mensaje a las 23:56 locales y
  ve el chat
- **THEN** la marca de tiempo de su propio mensaje muestra 23:56 (la hora
  de su reloj), no la hora UTC del servidor

#### Scenario: Dos visores en zonas distintas
- **WHEN** dos usuarios en zonas horarias distintas ven el mismo mensaje
- **THEN** cada uno ve la hora equivalente a su zona local para el mismo
  instante absoluto

#### Scenario: Cambio de zona horaria sin recargar el orquestador
- **WHEN** el visor cambia de zona horaria (viaje, cambio de sistema) y
  vuelve a abrir el chat
- **THEN** las marcas de tiempo se muestran en la nueva zona sin cambio
  alguno en el servidor

#### Scenario: Sin parpadeo al aparecer un mensaje
- **WHEN** un mensaje nuevo (usuario o agente) aparece en el chat
- **THEN** su marca de tiempo se muestra directamente formateada en zona local, sin un fotograma intermedio con el valor absoluto

### Requirement: Configuración del endpoint de streaming
El endpoint del websocket por el que los clientes se conectan al servidor de eventos (host, esquema TLS y puerto) SHALL ser configurable por despliegue mediante variables de entorno del orquestador, sin cambios de código. El orquestador SHALL comunicar ese endpoint al cliente web y al cliente móvil, y SHALL mantener los defectos de desarrollo local (host local, sin TLS, puerto del servidor de eventos) cuando no se configure nada.

#### Scenario: Despliegue con endpoint público configurado
- **GIVEN** el despliegue define en el entorno del orquestador el host público `ws.taap.test`, esquema `https` y puerto `443`
- **WHEN** un usuario autenticado abre el cliente web o la aplicación móvil
- **THEN** ambos reciben ese endpoint y se conectan a `wss://ws.taap.test:443` y no a la dirección interna del servidor de eventos

#### Scenario: Cambio a otro servidor
- **GIVEN** un despliegue reconfigurado por variables de entorno al host público `ws.taap.itlent.eus` (esquema `https`, puerto `443`)
- **WHEN** los clientes obtienen la configuración del orquestador
- **THEN** se conectan al nuevo endpoint sin ningún cambio de código en el orquestador ni en los clientes

#### Scenario: Desarrollo local sin proxy inverso
- **GIVEN** un arranque local del orquestador sin variables de endpoint público definidas
- **WHEN** un cliente local obtiene la configuración del orquestador
- **THEN** usa los defectos de desarrollo (host `127.0.0.1`, esquema sin TLS y puerto del servidor de eventos) y el streaming local sigue funcionando

### Requirement: Endpoint público de eventos con TLS
En el despliegue con proxy inverso, el servidor de eventos SHALL ser alcanzable públicamente a través de un host dedicado, distinto del del orquestador, sobre TLS en el puerto 443, usando el certificado del despliegue. Los clientes conectados al frontend HTTPS del orquestador SHALL poder establecer la conexión del websocket y recibir los eventos del agente sin bloqueo por contenido mixto.

#### Scenario: Streaming de eventos a través del host público
- **GIVEN** el despliegue por defecto con un certificado válido que cubre el host del websocket (`ws.taap.test`, vía comodín `*.taap.test`)
- **WHEN** un usuario abre el chat de un agente desde el cliente web o la aplicación móvil servidos por HTTPS
- **THEN** el cliente establece una conexión de websocket con TLS en el puerto 443 y recibe en tiempo real los eventos del agente (cambios de estado, actividad)

#### Scenario: Certificado para el nuevo host
- **GIVEN** un despliegue reconfigurado a un dominio nuevo cuyo certificado actual no cubre el nuevo host del websocket
- **WHEN** se regenera el certificado del despliegue incluyendo el nuevo host del websocket
- **THEN** los clientes logran establecer la conexión TLS y el streaming funciona en el dominio nuevo

### Requirement: Conversation auto-follow
El historial del chat SHALL seguir al final de la conversación en tiempo real (deltas del agente incluidos) mientras el usuario esté adherido al final. El sistema SHALL desactivar el seguimiento en cuanto el usuario desplaza el historial hacia arriba del final, y SHALL reactivarlo en cuanto el usuario regresa al extremo (o pulsa el botón "Ir al final"), sin mover la posición de lectura mientras el usuario está leyendo histórico.

#### Scenario: Streaming al final
- **WHEN** el agente produce contenido en streaming y el usuario está adherido al final de la conversación
- **THEN** el historial se desplaza de modo que el último contenido visible siempre queda dentro del área visible del chat

#### Scenario: Usuario leyendo histórico
- **WHEN** el usuario desplaza el historial hacia arriba (lejano del final) y el agente sigue produciendo contenido
- **THEN** el historial no se desplaza y el usuario puede leer el contenido sin interrupción

#### Scenario: Usuario regresa al final
- **WHEN** el usuario que estaba leyendo histórico desplaza el historial de nuevo al extremo
- **THEN** el seguimiento se reactiva y el historial vuelve a adherirse al final (incluido el contenido ya producido)

#### Scenario: Long history does not jump to top
- **WHEN** un mensaje largo llega a un historial que excede la altura del viewport y la vista estaba en el final
- **THEN** la vista no salta al principio del historial

### Requirement: "Ir al final" button
El chat SHALL ofrecer un botón visible «Ir al final» (con etiqueta legible y accesible) que muestra el mensaje más reciente cuando el usuario ha subido del final de la conversación. Al pulsarlo, la conversación SHALL desplazarse instantáneamente (sin animación) hasta el extremo inferior del historial, dejando el scrollbar apoyado en el extremo, y el botón SHALL ocultarse en cuanto el usuario está adherido al final.

#### Scenario: Botón visible al subir
- **WHEN** el usuario desplaza el historial hacia arriba del final
- **THEN** el botón «Ir al final» aparece y el historial no se mueve

#### Scenario: Pulsar el botón
- **WHEN** el usuario pulsa el botón «Ir al final»
- **THEN** el historial se desplaza instantáneamente hasta el extremo inferior y el scrollbar queda apoyado en el extremo, sin animación ni rebote

#### Scenario: Adherido al final
- **WHEN** el usuario está adherido al final de la conversación (al cargar, al enviar, al recibir el mensaje final o tras pulsar el botón)
- **THEN** el botón «Ir al final» está oculto

### Requirement: Markdown rendering in chat
El contenido de las burbujas del chat (agente y usuario) SHALL renderizarse como Markdown sanitizado (código, listas, tablas, enlaces, énfasis) en el historial y durante el streaming, en los dos temas. El contenido sin constructos Markdown se pintará como texto plano. El HTML resultante SHALL estar sanitizado: el contenido del agente no SHALL poder inyectar o ejecutar HTML (scripts, atributos de evento). La sección de razonamiento se mantiene como texto plano.

#### Scenario: Code block in an answer
- **WHEN** el agente responde con un bloque de código delimitado por triple tilde
- **THEN** la burbuja lo muestra como bloque de código formateado (no como texto con tildes), legible en tema claro y oscuro

#### Scenario: Plain text stays plain
- **WHEN** el agente responde con texto sin constructos de Markdown
- **THEN** la burbuja lo muestra idéntico al texto plano actual (saltos de línea y sangrías respetados)

#### Scenario: Sanitized output
- **WHEN** la respuesta del agente contiene HTML crudo (por ejemplo `<script>` o atributos de evento)
- **THEN** se muestra como texto escapado y nada se ejecuta en la interfaz

### Requirement: Chat search
El sistema SHALL permitir buscar los mensajes del chat de un agente (texto del mensaje, user y agent), con paginación y ranking por relevancia, sobre la web y vía API v1. Los resultados SHALL restringirse al propietario y a los admins (la misma regla de acceso que el chat) y SHALL no exponer otros datos del mensaje más allá del texto y la fecha.

#### Scenario: Search on web
- **WHEN** un usuario autorizado escribe un término en el buscador del chat
- **THEN** la lista de resultados muestra los mensajes que contienen el término (ranking por relevancia) con fecha y rol

#### Scenario: Search by API
- **WHEN** un usuario autorizado llama a `GET /api/v1/agents/{id}/messages?q=<término>`
- **THEN** la API responde con la paginación de los mensajes coincidentes, en orden de relevancia, y 403 para no autorizados

### Requirement: Chat export
El sistema SHALL exportar el historial completo de mensajes de un agente en Markdown y en JSON (`GET /api/v1/agents/{id}/messages/export?format=md|json`), para que el usuario autorizado lo revise o comparta fuera de la app. La exportación SHALL respetar la misma regla de acceso que el chat.

#### Scenario: Export Markdown
- **WHEN** un usuario autorizado solicita la exportación en Markdown
- **THEN** la respuesta es un archivo .md con título, autor, fecha y texto de cada mensaje en orden cronológico

#### Scenario: Export JSON
- **WHEN** un usuario autorizado solicita la exportación en JSON
- **THEN** la respuesta es un documento JSON con el historial completo (mensajes, roles, timestamps y razonamiento asociado) en orden cronológico

#### Scenario: Export restricted
- **WHEN** un usuario no autorizado solicita la exportación del chat de un agente
- **THEN** el sistema responde con error 403

### Requirement: Agent-authored messages in the chat
El sistema SHALL registrar en el historial del chat del destinatario los mensajes entregados desde otro agente del mismo usuario (el canal de comunicación), como mensajes de autoría de agente, visibles para el propietario y para el administrador.

#### Scenario: Mensajes entre agentes visibles en el chat
- **WHEN** un mensaje se entrega de un agente a otro agente del mismo usuario
- **THEN** el destinatario lo muestra en su chat como mensaje de autoría de agente, y el resto del historial se conserva

#### Scenario: Acceso al historial del canal
- **WHEN** un usuario abre el chat de un agente del mismo usuario que recibió mensajes del canal
- **THEN** ve el mensaje del canal si es el propietario o el admin; si no, no lo ve
