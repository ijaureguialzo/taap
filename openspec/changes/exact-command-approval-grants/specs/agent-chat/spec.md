# Spec Delta

## MODIFIED Requirements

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

## ADDED Requirements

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

