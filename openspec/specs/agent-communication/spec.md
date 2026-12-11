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
