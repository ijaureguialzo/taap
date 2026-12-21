# agent-lifecycle Specification

## Purpose

Gestiona el ciclo de vida completo de los agentes de IA: creación en contenedores aislados, disponibilidad 24/7 con auto-reinicio, y recursos por agente (sistemas de archivos, red, CPU y memoria).

## Requirements

### Requirement: Agent creation
El sistema SHALL permitir a cualquier usuario autenticado crear un agente especificando: un nombre de visualización libre, un runtime habilitado del registro, un directorio de trabajo (workspace), un modelo, el conjunto de servidores MCP conectados, el acceso a Internet y los límites de recursos. El servidor SHALL rechazar runtimes deshabilitados y SHALL arrancar el contenedor del agente tras una creación válida.

#### Scenario: Successful creation
- **WHEN** un usuario crea un agente con parámetros válidos y un runtime habilitado
- **THEN** el sistema crea el agente, arranca su contenedor y el agente aparece en la lista del usuario con estado «starting» que evoluciona a «idle»

#### Scenario: Disabled runtime rejected
- **GIVEN** un runtime deshabilitado en los ajustes del sistema
- **WHEN** un usuario intenta crear un agente con ese runtime desde cualquier cliente o mediante la API
- **THEN** el servidor rechaza la creación con un error claro y no crea ni provisiona el agente

#### Scenario: Runtime disabled while the form is open
- **GIVEN** un formulario de creación abierto con un runtime seleccionado
- **WHEN** un administrador deshabilita ese runtime antes del envío y el usuario intenta confirmar
- **THEN** el servidor rechaza la creación y el agente no queda persistido

#### Scenario: No runtimes enabled
- **GIVEN** que todos los runtimes están deshabilitados
- **WHEN** un usuario abre la creación de agentes
- **THEN** no hay runtimes seleccionables, la creación queda deshabilitada y se muestra una explicación

#### Scenario: Duplicate name
- **WHEN** un usuario crea un agente con un nombre ya usado por uno de sus agentes u otro usuario
- **THEN** el sistema crea el agente igualmente si el runtime está habilitado y desambigua el slug con un sufijo numérico

### Requirement: Stable agent slug
Cada agente SHALL tener un slug global único, derivado de su nombre en la creación y estable: el slug no cambia al renombrar y los agentes existentes reciben uno en el backfill determinista. El nombre SHALL ser display puro (dos agentes pueden compartirlo).

#### Scenario: Same name across users
- **WHEN** dos usuarios distintos crean un agente con el mismo nombre
- **THEN** ambos agentes se crean, con slugs distintos, y ninguna validación rechaza la creación

#### Scenario: Rename keeps slug
- **WHEN** el dueño renombra un agente
- **THEN** el slug del agente permanece igual y los contenedores existen sin cambios

#### Scenario: Backfill assigns slugs deterministically
- **WHEN** la migración se ejecuta sobre agentes existentes
- **THEN** cada agente existente recibe un slug único (`<nombre>`, `<nombre>-2`, …) en orden de id y las consultas reflejan los slugs asignados

#### Scenario: Slug visible in API payload
- **WHEN** la API devuelve un agente (index o show)
- **THEN** el payload incluye el slug estable del agente

### Requirement: Real-time agent status
El sistema SHALL exponer el estado actual de cada agente (offline, starting, idle, working, waiting-approval, error, stopped) a los clientes autorizados en tiempo real: toda transición de estado que el sistema produce o detecta SHALL notificarse a través del canal de eventos del agente, sin que los clientes necesiten recargar o reconsultar.

#### Scenario: Agent starts working
- **WHEN** un agente empieza a procesar un trabajo encolado
- **THEN** los clientes conectados del usuario (web y móvil) muestran el cambio a «working» sin necesidad de refrescar

#### Scenario: Start transition visible
- **WHEN** un usuario arranca un agente detenido y un cliente está conectado
- **THEN** el cliente ve la transición a «starting» y, cuando el agente queda listo, a «idle», sin refrescar la página

#### Scenario: Status change while no client is open
- **WHEN** el estado del agente cambia mientras ningún cliente está conectado
- **THEN** al abrirse un cliente, el estado mostrado es el actual (coherencia por consulta inicial, no por eventos perdidos)

### Requirement: 24/7 availability with auto-restart
Los agentes en ejecución SHALL reiniciarse automáticamente cuando su proceso
o contenedor falle, cuando su contenedor exista sin haberse arrancado
(estado `created`, p. ej. por un fallo de arranque transitorio) o cuando el
host se reinicie, y SHALL reanudar su sesión y workspace persistidos. Los
agentes SHALL seguir trabajando aunque ningún cliente esté conectado.

#### Scenario: Container crash
- **WHEN** el contenedor de un agente termina de forma inesperada
- **THEN** el sistema lo reinicia, el agente reanuda su sesión anterior y
  el historial de estados registra el incidente

#### Scenario: Container created but never started
- **WHEN** el contenedor de un agente que debe estar vivo existe en estado
  `created` (creado sin arrancar, por ejemplo por un error transitorio de
  red en el arranque)
- **THEN** el sistema lo arranca y el agente vuelve a su ciclo normal de
  estados

#### Scenario: Host reboot
- **WHEN** el host se reinicia y Docker arranca
- **THEN** todos los agentes que estaban en ejecución vuelven a funcionar
  con su estado intacto

### Requirement: Per-agent filesystem access
El usuario SHALL poder definir por agente múltiples carpetas del sistema de archivos compartido (capacidad `shared-filesystem`) con modo `desactivada`, `solo lectura` o `lectura/escritura`, montadas en el contenedor del agente. El workspace del agente y su directorio de datos de runtime SHALL persistir en volúmenes Docker que sobrevivan a la recreación del contenedor.

#### Scenario: Read-write mount
- **WHEN** un agente con una carpeta en lectura/escritura modifica un fichero dentro de ella
- **THEN** el cambio es visible en el almacenamiento físico del host y en el explorador de ficheros del usuario

#### Scenario: Read-only mount
- **WHEN** un agente intenta escribir dentro de una carpeta en solo lectura
- **THEN** la escritura falla y el agente reporta el error en el chat

### Requirement: Per-agent Internet access
El usuario SHALL poder activar o desactivar el acceso a Internet de cada agente, que actúa como puerta maestra de la lista de sitios permitidos: con Internet desactivado, el agente ignora la lista y alcanza únicamente hosts de modelo a través del proxy de egress. Un agente sin Internet SHALL poder alcanzar el Model Proxy a través de la red interna.

#### Scenario: Agent without Internet
- **WHEN** un agente sin Internet intenta conectar con un dominio externo
- **THEN** la conexión falla, mientras que sus llamadas al modelo a través del Model Proxy tienen éxito

#### Scenario: NAT route unavailable
- **WHEN** un agente intenta alcanzar un host externo saltándose el proxy de egress (p. ej. sin usar `http_proxy`)
- **THEN** la conexión falla: no hay ruta NAT disponible para los agentes

#### Scenario: Allowlist still enforced with Internet enabled
- **WHEN** un agente con Internet activado intenta conectar con un sitio fuera de su allowlist a través del proxy
- **THEN** la conexión falla, mientras que los sitios listados y los hosts de modelo siguen accesibles

#### Scenario: Internet as master gate
- **WHEN** un usuario guarda el toggle de Internet de un agente con una lista de sitios definida y lo desactiva/activa
- **THEN** con Internet desactivado el agente alcanza únicamente hosts de modelo; con Internet activado, el agente alcanza hosts de modelo y los sitios listados (o cualquier sitio si la lista contiene `*` como única entrada)

#### Scenario: Internet toggle reflects immediately in the web UI
- **WHEN** un usuario activa el toggle de Internet de un agente en la vista avanzada de configuración web
- **THEN** el cuadro de sitios permitidos se habilita de inmediato (sin guardar ni recargar), y al desactivarlo el cuadro se deshabilita de nuevo y la nota «Internet desactivado» se muestra

### Requirement: Per-agent allowed sites
El usuario SHALL definir por agente una lista de sitios permitidos (hostnames) en la configuración del agente (web, API e iOS, validada en servidor); los sitios son accesibles al agente a través del proxy de egress en adición a los hosts de modelo, siempre accesibles. Una entrada literal `*` como única entrada otorga acceso a cualquier sitio. Los cambios en la lista o en el toggle de Internet SHALL reconfigurar el proxy de egress sin recrear ni reiniciar el contenedor del agente.

#### Scenario: Allowed sites reachable
- **WHEN** un agente con Internet activado y `example.com` en su lista intenta conectar con `example.com` a través del proxy
- **THEN** la conexión tiene éxito y el agente puede acceder al sitio

#### Scenario: Site not in the list
- **WHEN** un agente con Internet activado intenta conectar con un host que no está en su lista
- **THEN** la conexión falla y sus llamadas al modelo siguen funcionando

#### Scenario: Wildcard grants any site
- **WHEN** un agente con Internet activado y `*` como única entrada de su lista intenta conectar con cualquier host externo
- **THEN** la conexión tiene éxito

#### Scenario: Empty allowlist
- **WHEN** un agente con Internet activado y lista vacía intenta conectar con un host externo
- **THEN** la conexión falla y sus llamadas al modelo siguen funcionando

#### Scenario: Save triggers egress reconfigure
- **WHEN** un usuario modifica la lista de sitios de un agente y guarda
- **THEN** el proxy de egress se reconfigura con la nueva lista sin reiniciar ni recrear el contenedor del agente

#### Scenario: Validation rejects non-hostname entries
- **WHEN** un usuario intenta guardar una entrada que no sea un hostname válido (esquema, ruta, puerto, IP literal, `localhost` o `*` combinado con otros hosts)
- **THEN** el sistema rechaza la operación con un error claro y la lista queda sin cambios

#### Scenario: Admin audit trail
- **WHEN** un admin modifica la lista de sitios permitidos de un agente
- **THEN** una entrada de auditoría registra la acción `agent.sites.changed` con el valor anterior y el nuevo, en la misma transacción que el cambio

### Requirement: Bot-detection feedback
Cuando un destino rechazó la conexión porque detecta un cliente automático (challenge de Cloudflare, página 403 de bot-detection o equivalente), el sistema SHALL informar al usuario de qué pasó — que la página rechazó la petición como bot y no se pudo leer el contenido — en lugar de mostrar el HTML bruto del challenge o un error genérico. El sistema SHALL conservar el detalle técnico para depuración, pero la respuesta observable del agente SHALL explicar la situación.

#### Scenario: Bot challenge surfaced to the agent
- **WHEN** el agente intenta leer una página que responde con un challenge de anti-bot
- **THEN** el agente reporta al usuario que el sitio rechazó la conexión por reconocerlo como bot, en vez de pegar el HTML del challenge

#### Scenario: Normal page unaffected
- **WHEN** el agente lee una página que responde normalmente
- **THEN** el contenido recibido se presenta al usuario sin transformación

### Requirement: Per-agent resource limits
El usuario SHALL poder definir por agente límites de CPU y memoria que se aplicarán a su contenedor.

#### Scenario: Memory limit applied
- **WHEN** un usuario establece un límite de memoria y guarda el agente
- **THEN** el contenedor queda reconfigurado con el límite y el límite es visible en los detalles del agente

### Requirement: Resource limits editable across surfaces
El usuario SHALL poder definir los límites de CPU (decimal, rango [0, 32]) y de memoria (cadena con formato de Docker, p. ej. `512m` o `1g`) del agente en la vista avanzada de configuración web, en la creación de agentes (valores de la plantilla seleccionada pre-rellenados y modificables), en la API v1 y en la app iOS. Los límites son opcionales (null = sin límite).

#### Scenario: API payload carries limits
- **WHEN** un cliente llama a la API v1 de actualización del agente con `cpu` y `memory`
- **THEN** los valores quedan persistidos y el payload del agente los incluye

#### Scenario: Editable on the advanced web page
- **WHEN** un usuario modifica el límite de memoria en la vista avanzada de configuración web y guarda
- **THEN** el agente queda con ese límite y la ficha del agente lo muestra

#### Scenario: Editable on iOS
- **WHEN** un usuario modifica los límites de CPU y memoria en la hoja de ajustes de la app iOS y guarda
- **THEN** el agente queda reconfigurado con los nuevos límites

#### Scenario: Limits pre-filled from a template
- **WHEN** un usuario aplica una plantilla con `cpu` y `memory` en la creación de un agente
- **THEN** el formulario se rellena con esos valores y el agente se crea con los valores modificados

### Requirement: Resource limits validated on save
La validación SHALL rechazar con un error claro los valores de límite fuera de rango (CPU en [0, 32]) o con formato inválido (memoria) y SHALL no aplicar cambios parciales.

#### Scenario: Invalid limits rejected
- **WHEN** un usuario guarda un límite de CPU fuera de [0, 32] o una memoria con formato inválido
- **THEN** el guardado se rechaza con un error claro y el agente queda sin cambios

### Requirement: Resource limits applied on save
Guardar límites modificados SHALL reconfigurar el contenedor del agente (recreación, sin perder la sesión persistida) y SHALL hacer visibles los límites en los detalles del agente (ficha web, payload de la API v1 y app iOS).

#### Scenario: Save triggers container recreation
- **WHEN** un usuario cambia el límite de CPU o de memoria y guarda en la vista avanzada de configuración web
- **THEN** el contenedor del agente se recrea con los nuevos límites y la sesión se reanuda

#### Scenario: Limits visible in web detail
- **WHEN** un usuario abre la ficha de un agente en la web
- **THEN** la ficha muestra el límite de CPU y el de memoria del agente (o «—» si no hay límite)

#### Scenario: Limits visible in iOS detail
- **WHEN** un usuario abre la ficha de un agente en la app iOS
- **THEN** la ficha muestra los límites de CPU y de memoria del agente

### Requirement: Agent stop, start, recreate and destroy
El usuario SHALL poder detener, arrancar, reiniciar, recrear y borrar sus propios agentes. Recrear un agente SHALL conservar su estado persistido (workspace, sesión, memorias). Borrar un agente SHALL eliminar su contenedor y, con confirmación explícita del usuario, sus volúmenes. Cada transición de vida SHALL emitir su notificación en tiempo real («starting», «stopped», «offline», «error»); el reinicio SHALL resolver las aprobaciones pendientes y emitir la transición a «starting» de modo que los clientes la vean en vivo.

#### Scenario: Stop and start
- **WHEN** un usuario detiene un agente en ejecución y más tarde lo arranca de nuevo
- **THEN** el agente vuelve con su sesión y workspace anteriores intactos

#### Scenario: Destroy with confirmation
- **WHEN** un usuario borra un agente y confirma la eliminación de volúmenes
- **THEN** el contenedor y sus volúmenes se eliminan y el agente desaparece de la lista

#### Scenario: Restart emits starting and resolves pending approvals
- **WHEN** un usuario reinicia un agente en ejecución
- **THEN** los clientes ven la transición a «starting» en tiempo real y la aprobación pendiente (si existe) desaparece de la web

### Requirement: Visible restart on config change
Cuando un usuario aplica un cambio de configuración que afecta a la config renderizada o al spec del contenedor, el sistema SHALL reiniciar el contenedor apropiado y SHALL notificar a los clientes la transición a «starting» en tiempo real.

#### Scenario: Restart from web on model change
- **WHEN** un usuario cambia el modelo de un agente desde la web y guarda
- **THEN** el sistema reinicia el contenedor y los clientes conectados ven la transición a «starting» y luego a «idle», sin recargar la página

#### Scenario: Restart from iOS settings on auto_restart change
- **WHEN** un usuario alterna `auto_restart` en la hoja de ajustes de la app
- **THEN** el contenedor se recrea con la nueva política de restart y los clientes ven la transición

### Requirement: Approvals resolved on restart
Cuando un agente se reinicia por aplicación de configuración, la aprobación pendiente del turno que moría SHALL quedar resuelta y la tarjeta desaparece de los clientes.

#### Scenario: Stale approval card disappears on restart
- **WHEN** un agente está esperando aprobación y aplica un cambio de configuración que reinicia el contenedor
- **THEN** la aprobación pendiente se marca resuelta y desaparece de la web, sin persistir como tarjeta fantasma

### Requirement: Agent listing
Cada usuario SHALL poder listar sus agentes con nombre, runtime, estado y modelo actual.

#### Scenario: List own agents
- **WHEN** un usuario abre la pantalla de agentes
- **THEN** ve únicamente sus propios agentes con su estado en vivo

### Requirement: Direccionamiento de red único y estable por agente
Cada agente con IP fija en la red interna SHALL recibir una dirección que
no esté reservada por ningún otro agente: la asignación SHALL excluir,
además de las IPs en uso por contenedores conectados a la red, las
direcciones ya asignadas en la base de datos a agentes existentes (sus
contenedores pueden estar creados sin arrancar y no aparecer en la red).
Ninguna IP SHALL estar asignada simultáneamente a dos agentes.

#### Scenario: Dos agentes, una red
- **WHEN** se provisiona un segundo agente mientras el primero tiene IP
  asignada pero su contenedor no está conectado a la red (estado `Created`)
- **THEN** el segundo agente recibe una dirección distinta de la del
  primero y ambos pueden arrancar sin conflicto

#### Scenario: IP reservada no se duplica
- **WHEN** el asignador evalúa el rango de direcciones disponibles
- **THEN** descarta las IPs en vivo de la red y las IPs ya guardadas en
  agentes de la base de datos

### Requirement: Failure notification webhook
El sistema SHALL disparar una notificación HTTP saliente (webhook) cuando un agente transiciona a estado «error», con la configuración del webhook (URL y secreto HMAC) persistida en la configuración del admin. El payload SHALL incluir agente, runtime, causa, timestamp y URL de detalle. La notificación SHALL ser best-effort: si falla, no bloqueará la transición del agente, pero SHALL mostrarse en el panel admin.

#### Scenario: Agent failure triggers webhook
- **WHEN** un agente transiciona a «error» con el webhook habilitado
- **THEN** el sistema envía POST al webhook con el payload estructurado y el secreto HMAC en cabeceras

#### Scenario: Disabled webhook does not fire
- **WHEN** el webhook está desactivado (URL ausente) y un agente transiciona a error
- **THEN** no se envía ninguna notificación y la transición procede normalmente

#### Scenario: Retry on transient failure
- **WHEN** el webhook responde con un error transitorio (5xx o timeout)
- **THEN** el sistema reintenta con backoff acotado (máx. 3 intentos) y registra el desenlace sin afectar al agente

#### Scenario: Webhook secret never leaks
- **WHEN** el webhook falla o se loguea cualquier error
- **THEN** el secreto HMAC nunca aparece en logs o payloads

### Requirement: Agent templates
El sistema SHALL permitir a cada usuario crear, editar y borrar plantillas de agente (nombre, runtime, modelo sugerido, servidores MCP precargados, Internet, límites de CPU/memoria) y SHALL ofrecerlas como punto de partida en el flujo de creación de agentes (web y iOS) solo cuando su runtime esté habilitado. Las plantillas de runtimes desactivados SHALL conservarse. Al usar una plantilla, el formulario se rellena con los valores de la plantilla; el usuario SHALL poder modificarlos antes de crear. Las validaciones de creación de agente (runtime, modelo, MCP) SHALL seguir aplicándose tal cual.

#### Scenario: Create from template
- **WHEN** un usuario abre la creación y selecciona una plantilla cuyo runtime está habilitado
- **THEN** el formulario se rellena con sus valores y el usuario puede confirmar o modificar antes de crear

#### Scenario: Template with disabled runtime hidden
- **GIVEN** una plantilla cuyo runtime está deshabilitado
- **WHEN** un usuario abre un selector de plantillas en la creación de agentes
- **THEN** esa plantilla no aparece, pero sigue almacenada

#### Scenario: Template runtime reenabled
- **GIVEN** una plantilla oculta porque su runtime estaba deshabilitado
- **WHEN** un administrador vuelve a habilitar ese runtime y el usuario reabre la creación
- **THEN** la plantilla vuelve a aparecer y puede aplicarse

#### Scenario: Template disabled while the form is open
- **GIVEN** una plantilla disponible en un formulario abierto
- **WHEN** su runtime se deshabilita antes de aplicarla o confirmar la creación
- **THEN** el sistema impide crear con ella y muestra un error claro sin borrar la plantilla

#### Scenario: Modify from template
- **WHEN** el usuario modifica un campo pre-relleno y crea el agente con un runtime habilitado
- **THEN** el agente se crea con los valores modificados

#### Scenario: Template validation
- **WHEN** el usuario crea una plantilla cuyo modelo es incompatible con el runtime elegido
- **THEN** la plantilla se rechaza con un error claro en el momento de la creación de la plantilla

#### Scenario: Template deletion
- **WHEN** el usuario borra una plantilla
- **THEN** la plantilla deja de estar disponible en el flujo de creación

### Requirement: Agentes existentes tras desactivar su runtime
La desactivación de un runtime SHALL afectar únicamente a nuevas creaciones. Los agentes existentes SHALL conservar su runtime y todas sus operaciones de ciclo de vida y configuración.

#### Scenario: Editar un agente con runtime desactivado
- **GIVEN** un agente existente cuyo runtime ha sido deshabilitado
- **WHEN** su propietario cambia el modelo u otra configuración y guarda
- **THEN** el cambio se aplica con las reglas habituales y el runtime permanece inmutable

#### Scenario: Operar un agente con runtime desactivado
- **GIVEN** un agente existente cuyo runtime ha sido deshabilitado
- **WHEN** el usuario lo lista, conversa con él, lo detiene, lo arranca o lo reinicia
- **THEN** esas operaciones siguen disponibles con el mismo comportamiento que antes de la desactivación

### Requirement: Agent list container controls
La tabla principal de agentes SHALL mostrar, en una nueva columna inmediatamente a la derecha de «Estado», un botón de alternancia «Arrancar»/«Detener» según el estado en vivo del agente y un botón «Reiniciar». Los controles operan sobre el contenedor del agente (misma semántica que la ficha) y son visibles a no admins y admins; los no admins operan solo sus propios agentes.

#### Scenario: Stop a running agent from the row
- **WHEN** un usuario observa una fila cuyo agente está en ejecución y pulsa «Detener»
- **THEN** el contenedor del agente se detiene y los clientes conectados ven la transición a «stopped» sin recargar

#### Scenario: Start a stopped agent from the row
- **WHEN** un usuario observa una fila cuyo agente está detenido y pulsa «Arrancar»
- **THEN** el contenedor arranca (re-provisión si falta) y el badge y el botón reflejan el nuevo estado

#### Scenario: Start refused by quota
- **WHEN** un usuario pulsa «Arrancar» en una fila y su cuota de agentes en ejecución está agotada
- **THEN** el arranque se rechaza con un mensaje de error visible y el agente permanece detenido

#### Scenario: Restart from the row
- **WHEN** un usuario pulsa «Reiniciar» en una fila cuyo agente tiene contenedor
- **THEN** el contenedor se reinicia y los clientes ven la transición a «starting» en vivo

#### Scenario: Restart does not require quota
- **WHEN** un usuario pulsa «Reiniciar» en una fila cuyo agente no está en ejecución y su cuota de agentes en ejecución está agotada
- **THEN** el reinicio procede sin exigir cuota y el agente se reinicia

#### Scenario: Restart disabled without container
- **WHEN** el agente de una fila no tiene contenedor
- **THEN** el botón «Reiniciar» de la fila está deshabilitado

#### Scenario: Non-admins only act on their own agents
- **WHEN** un usuario no admin abre la tabla
- **THEN** la lista contiene solo sus propios agentes y todos los controles de su tabla operan exclusivamente sobre ellos

### Requirement: Row checkbox selection in the agent list
La tabla principal de agentes SHALL mostrar un checkbox al comienzo de cada fila (antes de «Nombre») para seleccionar o deseleccionar el agente de esa fila. Los no admins solo SHALL poder seleccionar sus propios agentes.

#### Scenario: Toggle a row checkbox
- **WHEN** un usuario pulsa el checkbox de una fila
- **THEN** el agente de esa fila queda seleccionado o deseleccionado y el pie refleja el nuevo contador de selección

### Requirement: Select all checkbox in the agent list header
La tabla principal de agentes SHALL incluir un checkbox «Seleccionar todos» en la fila de cabecera. «Seleccionar todos» SHALL seleccionar o deseleccionar todos los agentes que el filtro de búsqueda actual deja visibles para el usuario (todas las páginas), y SHALL mostrar estado indeterminado cuando solo una parte del conjunto seleccionable está seleccionada.

#### Scenario: Select all covers the filtered set
- **WHEN** la lista está paginada y un usuario activa el checkbox «Seleccionar todos»
- **THEN** todos los agentes que el filtro actual deja visibles (incluidos los de páginas no mostradas) quedan seleccionados

#### Scenario: Partial selection shows indeterminate state
- **WHEN** solo una parte del conjunto seleccionable está seleccionada
- **THEN** el checkbox de cabecera muestra estado indeterminado (no «marcado»)

### Requirement: Selection persistence and pruning
La selección de la tabla de agentes SHALL persistir al cambiar de página, y SHALL quedar podada automáticamente a los ids que siguen siendo visibles cuando el filtro de búsqueda cambia. La selección SHALL operar solo sobre agentes del alcance del usuario (no admins: sus propios agentes).

#### Scenario: Selection persists across pagination
- **WHEN** un usuario selecciona agentes en una página y navega a otra página
- **THEN** la selección persiste y los botones masivos siguen operando sobre los agentes seleccionados

#### Scenario: Search filter prunes the selection
- **WHEN** un usuario cambia el filtro de búsqueda a otro valor
- **THEN** la selección queda reducida a los agentes que siguen apareciendo con el nuevo filtro

### Requirement: Bulk container controls in the agent list footer
La tabla principal SHALL incluir un pie con «Iniciar seleccionados», «Parar seleccionados», «Reiniciar seleccionados» y «Eliminar seleccionados». Los cuatro SHALL estar deshabilitados sin selección. Los arranques SHALL respetar la cuota; parada, reinicio y borrado SHALL no requerirla. El borrado SHALL exigir confirmación, continuar tras fallos individuales y resumir eliminados y fallidos.

#### Scenario: Bulk start inside quota
- **WHEN** un usuario pulsa «Iniciar seleccionados» y la cuota permite arrancar todos los agentes seleccionados no en ejecución
- **THEN** todos esos agentes arrancan y la lista refleja su estado

#### Scenario: Bulk start exceeds quota
- **WHEN** un usuario pulsa «Iniciar seleccionados» y la cuota solo permite un subconjunto de los agentes seleccionados no en ejecución
- **THEN** se arrancan tantos agentes como quepan, el resto permanece detenido y el sistema reporta cuántos se arrancaron y cuántos se omitieron por cuota

#### Scenario: Bulk stop
- **WHEN** un usuario pulsa «Parar seleccionados» con al menos un agente seleccionado en ejecución
- **THEN** los agentes seleccionados en ejecución quedan detenidos

#### Scenario: Bulk restart
- **WHEN** un usuario pulsa «Reiniciar seleccionados»
- **THEN** los agentes seleccionados con contenedor quedan reiniciados

#### Scenario: Bulk actions operate on the selected subset only
- **WHEN** un usuario tiene un subconjunto de agentes seleccionados
- **THEN** la operación masiva se aplica solo a esos agentes, incluidos los de páginas no mostradas

#### Scenario: Bulk deletion requires confirmation
- **WHEN** un usuario pulsa «Eliminar seleccionados» con agentes seleccionados en una o varias páginas
- **THEN** no se borra ninguno hasta que confirma el aviso con el número de agentes y la pérdida de datos persistentes

#### Scenario: Bulk deletion cancelled
- **WHEN** un usuario cancela la confirmación de «Eliminar seleccionados»
- **THEN** todos los agentes y sus recursos permanecen intactos

#### Scenario: Bulk deletion continues after an individual failure
- **WHEN** el borrado de un agente seleccionado falla y quedan otros por procesar
- **THEN** el sistema continúa con los restantes y muestra un resumen con los totales de eliminados y fallidos

#### Scenario: Admin bulk deletion audit
- **WHEN** un admin borra varios agentes mediante «Eliminar seleccionados»
- **THEN** se registra una entrada `agent.destroyed` por cada agente eliminado y ninguna por los que fallaron

#### Scenario: Non-admin bulk deletion is limited to owned agents
- **WHEN** un usuario no admin intenta incluir un agente ajeno en la selección enviada al servidor
- **THEN** ese agente no se borra y la operación solo se aplica a los agentes propios válidos

#### Scenario: Bulk buttons disabled without selection
- **WHEN** no hay ningún agente seleccionado
- **THEN** los cuatro botones masivos están deshabilitados

### Requirement: Row deletion action in the agent list
La tabla principal SHALL mostrar «Eliminar» en cada fila. Todo usuario SHALL poder borrar sus agentes y el admin cualquiera, previa confirmación explícita. El servidor SHALL impedir el borrado fuera de ese alcance y aplicar la limpieza irreversible habitual.

#### Scenario: User deletes an own agent from the row
- **WHEN** un usuario pulsa «Eliminar» en una fila propia y confirma
- **THEN** el contenedor y el área persistente se eliminan y el agente desaparece de la lista

#### Scenario: Admin deletes another user's agent from the row
- **WHEN** un admin confirma el borrado de la fila de un agente ajeno
- **THEN** el agente queda eliminado y se registra una entrada `agent.destroyed` para ese agente

#### Scenario: Non-admin attempts to delete another user's agent
- **WHEN** un usuario no admin intenta invocar el borrado sobre el id de un agente ajeno
- **THEN** el servidor rechaza la operación sin borrar el agente ni sus recursos

### Requirement: Accurate deletion confirmation
Las confirmaciones web de borrado de agentes SHALL indicar que se eliminan el agente, su contenedor y su área persistente, y SHALL NOT afirmar que la conversación se conserva.

#### Scenario: Individual deletion warning
- **WHEN** un usuario abre la confirmación de borrado desde la lista o desde la configuración avanzada
- **THEN** el aviso describe la pérdida del área persistente antes de permitir confirmar

#### Scenario: Bulk deletion warning
- **WHEN** un usuario abre la confirmación de «Eliminar seleccionados»
- **THEN** el aviso indica cuántos agentes se borrarán y advierte de la pérdida de sus áreas persistentes

### Requirement: Agent list state after deletion
Tras borrar desde la lista, el sistema SHALL retirar de la selección los agentes eliminados, conservar seleccionados los que fallaron y evitar dejar una página vacía fuera de rango.

#### Scenario: Partial bulk deletion failure
- **WHEN** una selección contiene agentes que se borran y otros cuyo borrado falla
- **THEN** los eliminados desaparecen de la lista y de la selección, y los fallidos permanecen seleccionados para poder reintentar

#### Scenario: Last agent on a page is deleted
- **WHEN** el borrado deja sin elementos la página actual y existen agentes en páginas anteriores
- **THEN** la lista vuelve a una página válida con resultados
