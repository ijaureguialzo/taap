# Spec Delta

## MODIFIED Requirements

### Requirement: Per-agent Internet access
El usuario SHALL poder activar o desactivar el acceso a Internet de cada agente, que actúa como puerta maestra de la lista de sitios permitidos: con Internet desactivado, el agente ignora la lista y alcanza únicamente hosts de modelo a través del proxy de egress. Un agente sin Internet SHALL poder alcanzar el Model Proxy a través de la red interna.

#### Scenario: Agent without Internet
- **WHEN** un agente sin Internet intenta conectar con un dominio externo
- **THEN** la conexión falla, mientras que sus llamadas al modelo a través del Model Proxy tienen éxito

#### Scenario: Internet as master gate
- **WHEN** un usuario guarda el toggle de Internet de un agente con una lista de sitios definida y lo desactiva/activa
- **THEN** con Internet desactivado el agente alcanza únicamente hosts de modelo; con Internet activado, el agente alcanza hosts de modelo y los sitios listados (o cualquier sitio si la lista contiene `*` como única entrada)

## ADDED Requirements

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
