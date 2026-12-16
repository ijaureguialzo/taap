# Spec Delta

## ADDED Requirements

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
