# Spec Delta

## MODIFIED Requirements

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
