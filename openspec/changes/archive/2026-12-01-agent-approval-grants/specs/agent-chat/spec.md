# Spec Delta

## ADDED Requirements

### Requirement: Persistent approval grants
El sistema SHALL persistir los grants de «permitir siempre» como comandos exactos, por agente: un comando ya aprobado con «siempre» por el dueño del agente se auto-aprueba en turnos y arranques posteriores sin volver a presentar la solicitud, y cada grant puede revocarse. Los grants SHALL ser no aplicables entre agentes: aprobar un comando en un agente no lo auto-aprueba en otro.

#### Scenario: Grant survives restart
- **WHEN** un usuario aprueba «siempre» un comando en el agente Pi de su propiedad y el agente se reinicia después
- **THEN** el mismo comando se auto-aprueba sin volver a pedir dialog

#### Scenario: Grant revoked
- **WHEN** el usuario revoca un grant existente desde la web o la API
- **THEN** el comando vuelva a pedir dialog en el siguiente uso

#### Scenario: Grants file unreadable
- **WHEN** el agente arranca sin un fichero de grants legible o válido
- **THEN** el sistema presenta el dialog de aprobación como si no hubiera grants (nunca auto-aprueba a ciegas)

#### Scenario: Grants are per-agent
- **WHEN** un usuario tiene dos agentes y aprueba «siempre» el mismo comando en uno
- **THEN** el comando se auto-aprueba en el agente aprobado y sigue pidiendo dialog en el otro

## MODIFIED Requirements

### Requirement: Action approval
Cuando el agente solicite aprobación para una acción, el sistema SHALL presentar la solicitud en el chat con opciones de aceptar y rechazar y, cuando el runtime lo soporte, «permitir siempre». El agente SHALL continuar su trabajo según la decisión del usuario. Si la solicitud se emitió cuando ningún cliente estaba abierto, el sistema SHALL volver a presentarla al abrirse o re-sincronizarse el chat, de modo que nunca quede una espera sin forma de responder.

#### Scenario: Approval denied
- **WHEN** el agente solicita aprobación para ejecutar un comando y el usuario la rechaza
- **THEN** el agente continúa sin ejecutar la acción y reporta el desenlace en el chat

#### Scenario: Approve once
- **WHEN** el usuario selecciona «aceptar una vez»
- **THEN** el comando se ejecuta, el sistema no persiste ningún grant y el mismo comando vuelva a pedir dialog en el siguiente uso

#### Scenario: Approve always
- **WHEN** el usuario selecciona «permitir siempre»
- **THEN** el sistema persiste un grant de comando exacto para el agente y el mismo comando se auto-aprueba en usos posteriores

#### Scenario: Approve from mobile
- **WHEN** el usuario está en la aplicación móvil y el agente solicita una aprobación
- **THEN** el usuario puede aceptarla desde la app y el agente prosigue

#### Scenario: Pending approval recovered on open
- **WHEN** el agente pidió una aprobación con la web cerrada y el usuario abre después el chat
- **THEN** el chat muestra la tarjeta de la aprobación pendiente con sus opciones y el agente no queda bloqueado sin forma de resolverla
