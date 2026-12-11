# Spec Delta

## ADDED Requirements

### Requirement: Agent-authored messages in the chat
El sistema SHALL registrar en el historial del chat del destinatario los mensajes entregados desde otro agente del mismo usuario (el canal de comunicación), como mensajes de autoría de agente, visibles para el propietario y para el administrador.

#### Scenario: Mensajes entre agentes visibles en el chat
- **WHEN** un mensaje se entrega de un agente a otro agente del mismo usuario
- **THEN** el destinatario lo muestra en su chat como mensaje de autoría de agente, y el resto del historial se conserva

#### Scenario: Acceso al historial del canal
- **WHEN** un usuario abre el chat de un agente del mismo usuario que recibió mensajes del canal
- **THEN** ve el mensaje del canal si es el propietario o el admin; si no, no lo ve
