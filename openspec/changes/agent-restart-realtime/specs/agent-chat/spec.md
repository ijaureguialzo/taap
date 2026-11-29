# Spec Delta

## ADDED Requirements

### Requirement: Pending approval resolved on restart
Cuando un agente se reinicia — por cambio de configuración, comando manual o recreación —, el sistema SHALL resolver las aprobaciones pendientes del agente (igual que al detenerse) y los clientes SHALL dejar de mostrar la tarjeta de aprobación fantasma en el chat.

#### Scenario: Approval card disappears on restart
- **WHEN** el agente está esperando aprobación, el usuario aplica un cambio de configuración que provoca restart, y el agente vuelve a su ciclo normal
- **THEN** la web y la app muestran el chat sin la tarjeta de aprobación pendiente

#### Scenario: Approval survives restart of idle agent
- **WHEN** el agente está esperando aprobación y el usuario NO aplica ningún cambio
- **THEN** la tarjeta de aprobación sigue visible hasta que el usuario la resuelva o el turno termine
