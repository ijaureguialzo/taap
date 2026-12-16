# agent-communication Specification

## Purpose

Agrega mensajes entre agentes del mismo usuario a través de un canal por usuario, con entrega síncrona cuando el destinatario está listo y encolado cuando está ocupado o offline. Cada mensaje persiste y se ve en el historial del chat del destinatario.

## Requirements

### Requirement: Canal por usuario
El sistema SHALL mantener un canal por usuario con mensajes de entrega persistidos (autor, destinatario, contenido y estado de entrega). Los mensajes SHALL ser visibles y enviables solo por el propietario del canal (y el administrador).

#### Scenario: Agente envía a otro agente del mismo usuario
- **WHEN** un agente del usuario envía un mensaje a otro agente del mismo usuario
- **THEN** el mensaje persiste con autor y destinatario y se entrega al destinatario según la política de entrega

### Requirement: Entrega síncrona con encolado de respaldo
El sistema SHALL procesar un mensaje de canal de forma síncrona si el destinatario está listo para recibirlo; si está ocupado o offline, el mensaje SHALL encolarse FIFO y procesarse al estar listo (arrancando el contenedor si hace falta).

#### Scenario: Destinatario en reposo
- **WHEN** un agente envía un mensaje a un destinatario en estado idle/listo
- **THEN** el mensaje se procesa de inmediato, sin espera

#### Scenario: Destinatario ocupado
- **WHEN** un agente envía un mensaje a un destinatario trabajando
- **THEN** el mensaje se encola y se procesa en orden FIFO al terminar el trabajo

#### Scenario: Destinatario offline
- **WHEN** un agente envía un mensaje a un destinatario detenido o offline
- **THEN** el mensaje se encola, el agente se arranca y el mensaje se procesa al estar el agente listo

### Requirement: Mensajes de agente en el historial del chat
Los mensajes de canal SHALL aparecer en el historial del chat del destinatario con autoría de agente.

#### Scenario: Mensaje recibido en el chat
- **WHEN** un mensaje se entrega de un agente a otro
- **THEN** el destinatario lo muestra en su chat como mensaje de autoría de agente, visible para el propietario y el administrador

### Requirement: Comunicación restringida al propietario
El sistema SHALL denegar el envío de un mensaje a un agente que pertenece a otro usuario.

#### Scenario: Mensaje a agente ajeno
- **WHEN** un agente intenta enviar un mensaje a un agente de otro usuario
- **THEN** el sistema rechaza la operación (403/404) y no entrega el mensaje

### Requirement: Comunicación solo por conexión explícita
El sistema SHALL rechazar todo mensaje del canal entre agentes cuyo par no tiene una
conexión explícita persistida (`agent_connections`). La conexión SHALL ser simétrica
(crearla entre A y B equivale a conectar A y B en ambas direcciones) y SHALL ser
permisible solo sobre pares de agentes visibles al solicitante (propietario o
administrador). Los destinos no conectados SHALL recibir una respuesta explícita
(error legible en la web; 403 por la API v1) y nada SHALL persistirse ni entregarse.

#### Scenario: Mensaje a par conectado
- **WHEN** un agente envía un mensaje a un par explícitamente conectado
- **THEN** el mensaje persiste y se entrega según la política de entrega existente

#### Scenario: Mensaje a par no conectado
- **WHEN** un agente envía un mensaje a un par sin conexión explícita
- **THEN** el mensaje se rechaza y no se crea mensaje de canal

#### Scenario: Conexión eliminada
- **WHEN** un usuario elimina la conexión entre dos agentes
- **THEN** el siguiente mensaje entre el par se rechaza y los mensajes ya
  entregados permanecen visibles en el historial del chat
