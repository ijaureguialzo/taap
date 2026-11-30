# Spec Delta

## MODIFIED Requirements

### Requirement: Action approval
Cuando el runtime solicite aprobación para una acción, el sistema SHALL presentar la solicitud en el chat con opciones de aceptar y rechazar (y «permitir siempre» cuando el runtime lo soporte). El agente SHALL continuar su trabajo según la decisión del usuario. Si la solicitud se emitió cuando ningún cliente estaba abierto, el sistema SHALL volver a presentarla al abrirse o re-sincronizarse el chat, de modo que nunca quede una espera sin forma de responder. El runtime Pi no tiene sistema nativo de aprobaciones: el sistema SHALL NO presentar solicitudes de aprobación para agentes Pi (ni dialogs, ni tarjetas, ni grants persistidos); el aislamiento de Pi la aportan el contenedor, los binds ro/rw y la red egress.

#### Scenario: Approval denied
- **WHEN** el agente solicita aprobación para ejecutar un comando y el usuario la rechaza
- **THEN** el agente continúa sin ejecutar la acción y reporta el desenlace en el chat

#### Scenario: Approve from mobile
- **WHEN** el usuario está en la aplicación móvil y el agente solicita una aprobación
- **THEN** el usuario puede aceptarla desde la app y el agente prosigue

#### Scenario: Pending approval recovered on open
- **WHEN** el agente pidió una aprobación con la web cerrada y el usuario abre después el chat
- **THEN** el chat muestra la tarjeta de la aprobación pendiente con sus opciones y el agente no queda bloqueado sin forma de resolverla

#### Scenario: Pi never prompts
- **WHEN** un agente Pi ejecuta un comando o cualquier acción (bash, escrituras, lectura)
- **THEN** no se presenta ninguna solicitud de aprobación en el chat y ningún grant es persistido ni auto-aprobado
